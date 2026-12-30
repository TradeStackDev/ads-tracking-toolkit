"""Event delivery orchestration: dedup, parallel fan-out, retries and logging."""
from __future__ import annotations

import asyncio
import logging
from dataclasses import dataclass
from typing import Any, Awaitable, Callable

from sqlalchemy import select
from sqlalchemy.exc import IntegrityError
from sqlalchemy.ext.asyncio import AsyncSession, async_sessionmaker

from .capi import MetaCAPIClient
from .config import Settings, get_settings
from .database import SessionLocal
from .dedup import DedupCache
from .google import GoogleEnhancedConversions
from .models import EventLog, utcnow
from .schemas import IncomingEvent
from .transformers import build_google_conversion, build_meta_event, google_enabled_for_event

logger = logging.getLogger("app.dispatcher")


@dataclass
class PlatformOutcome:
    platform: str
    status: str  # delivered | failed | skipped
    attempts: int = 0
    response: dict[str, Any] | None = None
    error: str | None = None


class EventDispatcher:
    """Processes incoming events and delivers them to Meta and Google."""

    def __init__(
        self,
        settings: Settings | None = None,
        meta_client: Any | None = None,
        google_client: Any | None = None,
        session_factory: async_sessionmaker[AsyncSession] | None = None,
        dedup: DedupCache | None = None,
    ) -> None:
        self.settings = settings or get_settings()
        self.session_factory = session_factory or SessionLocal
        self.meta_client = meta_client if meta_client is not None else self._default_meta_client()
        self.google_client = (
            google_client if google_client is not None else self._default_google_client()
        )
        self.dedup = dedup or DedupCache(ttl_seconds=self.settings.dedup_ttl_seconds)
        self.dedup_hits = 0

    def _default_meta_client(self) -> MetaCAPIClient | None:
        if not self.settings.meta_configured:
            return None
        return MetaCAPIClient(
            pixel_id=self.settings.meta_pixel_id,
            access_token=self.settings.meta_capi_token,
            api_version=self.settings.meta_api_version,
            timeout=self.settings.request_timeout_seconds,
            test_event_code=self.settings.meta_test_event_code or None,
        )

    def _default_google_client(self) -> GoogleEnhancedConversions | None:
        if not self.settings.google_configured:
            return None
        return GoogleEnhancedConversions(
            customer_id=self.settings.google_ads_customer_id,
            conversion_action_id=self.settings.google_ads_conversion_action_id,
            developer_token=self.settings.google_ads_developer_token,
            client_id=self.settings.google_ads_client_id,
            client_secret=self.settings.google_ads_client_secret,
            refresh_token=self.settings.google_ads_refresh_token,
            login_customer_id=self.settings.google_ads_login_customer_id or None,
            api_version=self.settings.google_ads_api_version,
            timeout=self.settings.request_timeout_seconds,
        )

    async def aclose(self) -> None:
        for client in (self.meta_client, self.google_client):
            if client is not None and hasattr(client, "aclose"):
                await client.aclose()

    @staticmethod
    async def _find_by_event_id(session: AsyncSession, event_id: str) -> EventLog | None:
        result = await session.execute(select(EventLog).where(EventLog.event_id == event_id))
        return result.scalar_one_or_none()

    async def _run_platform(
        self,
        platform: str,
        sender: Callable[[], Awaitable[Any]],
        configured: bool,
        skip_reason: str = "not configured",
    ) -> PlatformOutcome:
        if not configured:
            return PlatformOutcome(
                platform=platform,
                status="skipped",
                attempts=0,
                response={"reason": skip_reason},
            )

        max_attempts = max(1, int(self.settings.max_retries))
        last_response: dict[str, Any] | None = None
        last_error: str | None = None

        for attempt in range(1, max_attempts + 1):
            try:
                result = await sender()
            except Exception as exc:  # defensive: clients normally return a result object
                success = False
                last_response = {"exception": repr(exc)}
                last_error = f"{platform} client raised: {exc}"
            else:
                success = bool(getattr(result, "success", False))
                if hasattr(result, "as_dict"):
                    last_response = result.as_dict()
                elif isinstance(result, dict):
                    last_response = result
                else:
                    last_response = {"raw": repr(result)}
                last_error = getattr(result, "error", None)
                if not success and not last_error:
                    last_error = f"{platform} delivery failed"

            if success:
                return PlatformOutcome(
                    platform=platform,
                    status="delivered",
                    attempts=attempt,
                    response=last_response,
                )

            logger.warning(
                "delivery attempt failed platform=%s attempt=%s/%s error=%s",
                platform,
                attempt,
                max_attempts,
                last_error,
            )
            if attempt < max_attempts:
                delay = self.settings.retry_base_delay_seconds * (2 ** (attempt - 1))
                if delay > 0:
                    await asyncio.sleep(delay)

        return PlatformOutcome(
            platform=platform,
            status="failed",
            attempts=max_attempts,
            response=last_response,
            error=last_error or f"{platform} delivery failed after {max_attempts} attempts",
        )

    async def _deliver(self, session: AsyncSession, log: EventLog, event: IncomingEvent) -> None:
        meta_event = build_meta_event(event, self.settings)
        google_conversion = build_google_conversion(event)

        async def send_meta() -> Any:
            return await self.meta_client.send_event(meta_event)

        async def send_google() -> Any:
            return await self.google_client.upload_conversion(google_conversion)

        google_allowed = google_enabled_for_event(event.event_name, self.settings)
        google_skip_reason = (
            "not configured" if self.google_client is None else "event name not in allow-list"
        )

        meta_outcome, google_outcome = await asyncio.gather(
            self._run_platform("meta", send_meta, self.meta_client is not None),
            self._run_platform(
                "google",
                send_google,
                self.google_client is not None and google_allowed,
                skip_reason=google_skip_reason,
            ),
        )

        log.meta_status = meta_outcome.status
        log.google_status = google_outcome.status
        log.meta_response = meta_outcome.response
        log.google_response = google_outcome.response
        log.retry_count = (log.retry_count or 0) + max(0, meta_outcome.attempts - 1) + max(
            0, google_outcome.attempts - 1
        )

        failed = [o for o in (meta_outcome, google_outcome) if o.status == "failed"]
        if len(failed) == 2:
            log.status = "failed"
        elif failed:
            log.status = "partial"
        else:
            log.status = "delivered"

        errors = [f"{o.platform}: {o.error}" for o in failed if o.error]
        log.error_message = "; ".join(errors) if errors else None
        log.updated_at = utcnow()
        await session.commit()
        await session.refresh(log)

    async def process_event(self, event: IncomingEvent) -> tuple[EventLog, bool]:
        """Process an event. Returns ``(log, deduplicated)``."""
        async with self.session_factory() as session:
            existing = await self._find_by_event_id(session, event.event_id)
            if existing is not None:
                self.dedup_hits += 1
                self.dedup.remember(event.event_id)
                return existing, True

            acquired = await self.dedup.acquire(event.event_id)
            if not acquired:
                existing = await self._find_by_event_id(session, event.event_id)
                if existing is not None:
                    self.dedup_hits += 1
                    return existing, True

            log = EventLog(
                event_id=event.event_id,
                event_name=event.event_name,
                order_id=event.order_id or event.custom_data.order_id,
                status="pending",
                meta_status="pending",
                google_status="pending",
                retry_count=0,
                payload=event.model_dump(mode="json"),
            )
            session.add(log)
            try:
                await session.commit()
            except IntegrityError:
                await session.rollback()
                existing = await self._find_by_event_id(session, event.event_id)
                if existing is None:
                    raise
                self.dedup_hits += 1
                self.dedup.remember(event.event_id)
                return existing, True
            except Exception:
                await session.rollback()
                self.dedup.forget(event.event_id)
                raise

            await session.refresh(log)
            await self._deliver(session, log, event)
            return log, False

    async def retry_event(self, log_id: str) -> EventLog | None:
        """Re-deliver a previously logged event using its stored payload."""
        async with self.session_factory() as session:
            log = await session.get(EventLog, log_id)
            if log is None:
                return None
            event = IncomingEvent.model_validate(log.payload)
            log.status = "pending"
            log.error_message = None
            await session.commit()
            await self._deliver(session, log, event)
            return log
