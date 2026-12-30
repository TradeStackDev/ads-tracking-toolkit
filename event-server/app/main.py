"""FastAPI application for the ads-tracking-toolkit event server."""
from __future__ import annotations

import hmac
import logging
from contextlib import asynccontextmanager
from typing import Any

from fastapi import APIRouter, Depends, FastAPI, HTTPException, Query, Request, status
from fastapi.middleware.cors import CORSMiddleware
from sqlalchemy import case, func, or_, select

from .config import Settings, get_settings
from .database import SessionLocal, init_db
from .dispatcher import EventDispatcher
from .models import EventLog
from .schemas import (
    EventLogList,
    EventLogOut,
    EventResponse,
    HealthOut,
    IncomingEvent,
    StatsOut,
)

logger = logging.getLogger("app.main")


def _settings_from_request(request: Request) -> Settings:
    return request.app.state.settings


def _dispatcher_from_request(request: Request) -> EventDispatcher:
    return request.app.state.dispatcher


async def verify_secret(request: Request) -> None:
    """Validate the shared secret when EVENT_SERVER_SECRET is configured."""
    settings: Settings = _settings_from_request(request)
    expected = settings.event_server_secret
    if not expected:
        return

    provided = request.headers.get("x-att-secret", "")
    if not provided:
        authorization = request.headers.get("authorization", "")
        if authorization.lower().startswith("bearer "):
            provided = authorization[7:].strip()

    if not hmac.compare_digest(provided, expected):
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Invalid or missing event server secret",
            headers={"WWW-Authenticate": "Bearer"},
        )


events_router = APIRouter(prefix="/events", tags=["events"], dependencies=[Depends(verify_secret)])


def _message_for(log: EventLog) -> str:
    if log.status == "delivered":
        if log.meta_status == "skipped" and log.google_status == "skipped":
            return "No ad platforms configured; event logged only."
        return "Event delivered."
    if log.status == "partial":
        return "Event delivered to one platform; the other failed or was skipped."
    if log.status == "failed":
        return "Event delivery failed after retries."
    return "Event is still pending."


def _to_response(
    log: EventLog, *, deduplicated: bool = False, message: str | None = None
) -> EventResponse:
    return EventResponse(
        id=log.id,
        event_id=log.event_id,
        event_name=log.event_name,
        order_id=log.order_id,
        status=log.status,
        deduplicated=deduplicated,
        meta_status=log.meta_status,
        google_status=log.google_status,
        retry_count=log.retry_count,
        error_message=log.error_message,
        message=message if message is not None else _message_for(log),
    )


def _to_log_out(log: EventLog) -> EventLogOut:
    return EventLogOut(
        id=log.id,
        event_name=log.event_name,
        event_id=log.event_id,
        order_id=log.order_id,
        status=log.status,
        meta_status=log.meta_status,
        google_status=log.google_status,
        retry_count=log.retry_count,
        error_message=log.error_message,
        created_at=log.created_at,
        updated_at=log.updated_at,
    )


async def _find_log(identifier: str) -> EventLog | None:
    async with SessionLocal() as session:
        result = await session.execute(
            select(EventLog).where(or_(EventLog.id == identifier, EventLog.event_id == identifier))
        )
        return result.scalar_one_or_none()


@events_router.post("", response_model=EventResponse)
async def ingest_event(
    event: IncomingEvent,
    request: Request,
) -> EventResponse:
    dispatcher: EventDispatcher = _dispatcher_from_request(request)
    log, deduplicated = await dispatcher.process_event(event)
    if deduplicated:
        return _to_response(
            log,
            deduplicated=True,
            message="Duplicate event_id: returned the existing delivery record without re-sending.",
        )
    return _to_response(log, deduplicated=False)


@events_router.get("", response_model=EventLogList)
async def list_events(
    limit: int = Query(default=50, ge=1, le=200),
    offset: int = Query(default=0, ge=0),
    status_filter: str | None = Query(default=None, alias="status"),
) -> EventLogList:
    async with SessionLocal() as session:
        query = select(EventLog)
        count_query = select(func.count(EventLog.id))
        if status_filter:
            query = query.where(EventLog.status == status_filter)
            count_query = count_query.where(EventLog.status == status_filter)
        query = query.order_by(EventLog.created_at.desc(), EventLog.id.desc()).limit(limit).offset(offset)
        rows = (await session.execute(query)).scalars().all()
        total = int((await session.execute(count_query)).scalar_one() or 0)
    return EventLogList(
        events=[_to_log_out(row) for row in rows], total=total, limit=limit, offset=offset
    )


@events_router.get("/stats", response_model=StatsOut)
async def event_stats(request: Request) -> StatsOut:
    async with SessionLocal() as session:
        row = (
            await session.execute(
                select(
                    func.count(EventLog.id),
                    func.sum(case((EventLog.status == "delivered", 1), else_=0)),
                    func.sum(case((EventLog.status == "partial", 1), else_=0)),
                    func.sum(case((EventLog.status == "failed", 1), else_=0)),
                    func.sum(case((EventLog.status == "pending", 1), else_=0)),
                    func.sum(case((EventLog.meta_status == "delivered", 1), else_=0)),
                    func.sum(case((EventLog.google_status == "delivered", 1), else_=0)),
                )
            )
        ).one()
    dispatcher: EventDispatcher = _dispatcher_from_request(request)
    return StatsOut(
        total=int(row[0] or 0),
        delivered=int(row[1] or 0),
        partial=int(row[2] or 0),
        failed=int(row[3] or 0),
        pending=int(row[4] or 0),
        meta_delivered=int(row[5] or 0),
        google_delivered=int(row[6] or 0),
        deduplicated_hits=dispatcher.dedup_hits,
    )


@events_router.get("/{identifier}", response_model=EventResponse)
async def get_event(identifier: str) -> EventResponse:
    log = await _find_log(identifier)
    if log is None:
        raise HTTPException(status_code=404, detail="Event not found")
    return _to_response(log)


@events_router.post("/{identifier}/retry", response_model=EventResponse)
async def retry_event(identifier: str, request: Request) -> EventResponse:
    log = await _find_log(identifier)
    if log is None:
        raise HTTPException(status_code=404, detail="Event not found")
    dispatcher: EventDispatcher = _dispatcher_from_request(request)
    updated = await dispatcher.retry_event(log.id)
    if updated is None:
        raise HTTPException(status_code=404, detail="Event not found")
    return _to_response(
        updated,
        deduplicated=False,
        message=f"Retried event delivery. {_message_for(updated)}",
    )


def create_app(
    settings: Settings | None = None,
    dispatcher: EventDispatcher | None = None,
) -> FastAPI:
    resolved_settings = settings or get_settings()
    owns_dispatcher = dispatcher is None

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        await init_db()
        yield
        if owns_dispatcher:
            app_dispatcher: EventDispatcher = app.state.dispatcher
            await app_dispatcher.aclose()

    app = FastAPI(
        title=resolved_settings.app_name,
        version="0.1.0",
        description=(
            "Server-side conversion delivery for Meta Conversions API and Google Ads "
            "Enhanced Conversions, with event_id deduplication, retries and a delivery log."
        ),
        lifespan=lifespan,
    )
    app.state.settings = resolved_settings
    app.state.dispatcher = dispatcher or EventDispatcher(settings=resolved_settings)

    origins = (
        ["*"]
        if resolved_settings.cors_origins.strip() == "*"
        else [origin.strip() for origin in resolved_settings.cors_origins.split(",") if origin.strip()]
    )
    app.add_middleware(
        CORSMiddleware,
        allow_origins=origins,
        allow_credentials=False,
        allow_methods=["*"],
        allow_headers=["*"],
    )

    app.include_router(events_router)

    @app.get("/health", response_model=HealthOut, tags=["system"])
    async def health() -> HealthOut:
        return HealthOut(
            app=resolved_settings.app_name,
            environment=resolved_settings.environment,
            meta_configured=resolved_settings.meta_configured,
            google_configured=resolved_settings.google_configured,
        )

    return app


app = create_app()
