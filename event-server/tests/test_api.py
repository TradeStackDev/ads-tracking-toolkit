import pytest
from httpx import AsyncClient

from app.config import Settings
from app.dispatcher import EventDispatcher

AUTH = {"X-ATT-Secret": "test-secret"}


@pytest.mark.asyncio
async def test_health_is_public(api_client_factory) -> None:
    client: AsyncClient = await api_client_factory()
    response = await client.get("/health")
    assert response.status_code == 200
    body = response.json()
    assert body["status"] == "ok"
    assert body["meta_configured"] is False
    assert body["google_configured"] is False


@pytest.mark.asyncio
async def test_events_require_shared_secret(api_client_factory, event_payload) -> None:
    client: AsyncClient = await api_client_factory()
    missing = await client.post("/events", json=event_payload)
    assert missing.status_code == 401

    wrong = await client.post("/events", json=event_payload, headers={"X-ATT-Secret": "wrong"})
    assert wrong.status_code == 401

    bearer = await client.post(
        "/events", json=event_payload, headers={"Authorization": "Bearer test-secret"}
    )
    assert bearer.status_code == 200, bearer.text


@pytest.mark.asyncio
async def test_ingest_dedup_list_get_retry_and_stats(api_client_factory, event_payload) -> None:
    client: AsyncClient = await api_client_factory()

    first = await client.post("/events", json=event_payload, headers=AUTH)
    assert first.status_code == 200, first.text
    first_body = first.json()
    assert first_body["deduplicated"] is False
    assert first_body["status"] == "delivered"
    assert first_body["meta_status"] == "skipped"
    assert first_body["google_status"] == "skipped"
    assert "No ad platforms configured" in first_body["message"]

    duplicate = await client.post("/events", json=event_payload, headers=AUTH)
    assert duplicate.status_code == 200
    duplicate_body = duplicate.json()
    assert duplicate_body["deduplicated"] is True
    assert duplicate_body["id"] == first_body["id"]

    listing = await client.get("/events", headers=AUTH)
    assert listing.status_code == 200
    listing_body = listing.json()
    assert listing_body["total"] == 1
    assert listing_body["events"][0]["event_id"] == "purchase_12345"

    fetched = await client.get("/events/purchase_12345", headers=AUTH)
    assert fetched.status_code == 200
    assert fetched.json()["event_id"] == "purchase_12345"

    fetched_by_id = await client.get(f"/events/{first_body['id']}", headers=AUTH)
    assert fetched_by_id.status_code == 200

    retried = await client.post(f"/events/{first_body['id']}/retry", headers=AUTH)
    assert retried.status_code == 200, retried.text
    assert retried.json()["status"] == "delivered"
    assert "Retried event delivery" in retried.json()["message"]

    stats = await client.get("/events/stats", headers=AUTH)
    assert stats.status_code == 200
    stats_body = stats.json()
    assert stats_body["total"] == 1
    assert stats_body["delivered"] == 1
    assert stats_body["deduplicated_hits"] == 1


@pytest.mark.asyncio
async def test_validation_and_not_found(api_client_factory, make_event, event_payload) -> None:
    client: AsyncClient = await api_client_factory()

    invalid = await client.post(
        "/events", json=make_event(event_payload, event_name="   "), headers=AUTH
    )
    assert invalid.status_code == 422

    missing_event_id = await client.post(
        "/events", json={"event_name": "Purchase"}, headers=AUTH
    )
    assert missing_event_id.status_code == 422

    not_found = await client.get("/events/does-not-exist", headers=AUTH)
    assert not_found.status_code == 404

    missing_retry = await client.post("/events/does-not-exist/retry", headers=AUTH)
    assert missing_retry.status_code == 404


@pytest.mark.asyncio
async def test_status_filter_and_custom_settings(api_client_factory, event_payload, settings) -> None:
    custom = settings.model_copy(update={"event_server_secret": ""})
    client: AsyncClient = await api_client_factory(
        dispatcher=EventDispatcher(settings=custom), custom_settings=custom
    )

    created = await client.post("/events", json=event_payload)
    assert created.status_code == 200

    delivered = await client.get("/events", params={"status": "delivered"})
    assert delivered.json()["total"] == 1
    failed = await client.get("/events", params={"status": "failed"})
    assert failed.json()["total"] == 0

    health = await client.get("/health")
    assert health.json()["environment"] == custom.environment
