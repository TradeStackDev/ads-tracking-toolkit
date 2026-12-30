from typing import Any

import pytest

from app.capi import MetaSendResult
from app.config import Settings
from app.dedup import DedupCache
from app.dispatcher import EventDispatcher
from app.google import GoogleSendResult
from app.schemas import IncomingEvent


class FakeMetaClient:
    def __init__(self, results: list[MetaSendResult] | None = None) -> None:
        self.results = list(results or [])
        self.calls: list[dict[str, Any]] = []
        self.closed = False

    async def send_event(self, event: dict[str, Any]) -> MetaSendResult:
        self.calls.append(event)
        if self.results:
            return self.results.pop(0)
        return MetaSendResult(success=True, status_code=200, response={"events_received": 1})

    async def aclose(self) -> None:
        self.closed = True


class FakeGoogleClient:
    def __init__(self, results: list[GoogleSendResult] | None = None) -> None:
        self.results = list(results or [])
        self.calls: list[dict[str, Any]] = []
        self.closed = False

    async def upload_conversion(self, conversion: dict[str, Any]) -> GoogleSendResult:
        self.calls.append(conversion)
        if self.results:
            return self.results.pop(0)
        return GoogleSendResult(success=True, status_code=200, response={"results": [{}]})

    async def aclose(self) -> None:
        self.closed = True


def _dispatcher(settings: Settings, meta=None, google=None) -> EventDispatcher:
    # Passing explicit clients (or None with unconfigured settings) keeps tests hermetic.
    return EventDispatcher(
        settings=settings,
        meta_client=meta,
        google_client=google,
        dedup=DedupCache(ttl_seconds=60),
    )


@pytest.mark.asyncio
async def test_process_event_delivers_to_both_platforms(settings: Settings, event_payload) -> None:
    meta = FakeMetaClient()
    google = FakeGoogleClient()
    dispatcher = _dispatcher(settings, meta, google)
    event = IncomingEvent.model_validate(event_payload)

    log, deduplicated = await dispatcher.process_event(event)

    assert deduplicated is False
    assert log.status == "delivered"
    assert log.meta_status == "delivered"
    assert log.google_status == "delivered"
    assert log.error_message is None
    assert log.retry_count == 0
    assert log.payload["event_id"] == "purchase_12345"

    assert len(meta.calls) == 1
    assert meta.calls[0]["event_name"] == "Purchase"
    assert meta.calls[0]["user_data"]["em"]
    assert len(google.calls) == 1
    assert google.calls[0]["order_id"] == "12345"
    assert google.calls[0]["gclid"] == "TEST_GCLID"


@pytest.mark.asyncio
async def test_duplicate_event_id_returns_existing_without_resending(
    settings: Settings, event_payload
) -> None:
    meta = FakeMetaClient()
    google = FakeGoogleClient()
    dispatcher = _dispatcher(settings, meta, google)
    event = IncomingEvent.model_validate(event_payload)

    first, first_dup = await dispatcher.process_event(event)
    second, second_dup = await dispatcher.process_event(event)

    assert first_dup is False
    assert second_dup is True
    assert second.id == first.id
    assert len(meta.calls) == 1
    assert len(google.calls) == 1
    assert dispatcher.dedup_hits == 1


@pytest.mark.asyncio
async def test_retry_with_exponential_backoff_succeeds(settings: Settings, event_payload) -> None:
    meta = FakeMetaClient(
        [
            MetaSendResult(success=False, status_code=500, error="temporary 500"),
            MetaSendResult(success=False, status_code=502, error="bad gateway"),
            MetaSendResult(success=True, status_code=200, response={"events_received": 1}),
        ]
    )
    google = FakeGoogleClient()
    dispatcher = _dispatcher(settings, meta, google)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))

    assert log.status == "delivered"
    assert log.meta_status == "delivered"
    assert log.google_status == "delivered"
    assert log.retry_count == 2
    assert len(meta.calls) == 3
    assert log.meta_response["success"] is True


@pytest.mark.asyncio
async def test_permanent_failure_marks_event_failed(settings: Settings, event_payload) -> None:
    failing_meta = MetaSendResult(success=False, status_code=500, error="meta down")
    failing_google = GoogleSendResult(success=False, status_code=503, error="google down")
    meta = FakeMetaClient([failing_meta, failing_meta, failing_meta])
    google = FakeGoogleClient([failing_google, failing_google, failing_google])
    dispatcher = _dispatcher(settings, meta, google)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))

    assert log.status == "failed"
    assert log.meta_status == "failed"
    assert log.google_status == "failed"
    assert log.retry_count == 4
    assert "meta: meta down" in (log.error_message or "")
    assert "google: google down" in (log.error_message or "")
    assert len(meta.calls) == 3
    assert len(google.calls) == 3


@pytest.mark.asyncio
async def test_failed_meta_with_skipped_google_is_partial(settings: Settings, event_payload) -> None:
    meta = FakeMetaClient(
        [
            MetaSendResult(success=False, error="boom"),
            MetaSendResult(success=False, error="boom"),
            MetaSendResult(success=False, error="boom"),
        ]
    )
    dispatcher = _dispatcher(settings, meta, None)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))

    assert log.status == "partial"
    assert log.meta_status == "failed"
    assert log.google_status == "skipped"
    assert log.google_response == {"reason": "not configured"}


@pytest.mark.asyncio
async def test_google_allow_list_skips_non_matching_events(
    settings: Settings, event_payload
) -> None:
    restricted = settings.model_copy(update={"google_conversion_events": "Lead,Subscribe"})
    meta = FakeMetaClient()
    google = FakeGoogleClient()
    dispatcher = _dispatcher(restricted, meta, google)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))

    assert log.status == "delivered"
    assert log.meta_status == "delivered"
    assert log.google_status == "skipped"
    assert len(google.calls) == 0


@pytest.mark.asyncio
async def test_unconfigured_platforms_are_logged_only(settings: Settings, event_payload) -> None:
    dispatcher = _dispatcher(settings, None, None)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))

    assert log.status == "delivered"
    assert log.meta_status == "skipped"
    assert log.google_status == "skipped"
    assert log.meta_response == {"reason": "not configured"}


@pytest.mark.asyncio
async def test_retry_event_replays_stored_payload(settings: Settings, event_payload) -> None:
    limited = settings.model_copy(update={"max_retries": 2})
    fail = MetaSendResult(success=False, error="temporary")
    meta = FakeMetaClient([fail, fail, MetaSendResult(success=True, response={"events_received": 1})])
    google = FakeGoogleClient()
    dispatcher = _dispatcher(limited, meta, google)

    log, _ = await dispatcher.process_event(IncomingEvent.model_validate(event_payload))
    assert log.status == "partial"
    assert log.meta_status == "failed"
    assert log.retry_count == 1

    retried = await dispatcher.retry_event(log.id)
    assert retried is not None
    assert retried.status == "delivered"
    assert retried.meta_status == "delivered"
    assert len(meta.calls) == 3
    assert await dispatcher.retry_event("missing-id") is None
