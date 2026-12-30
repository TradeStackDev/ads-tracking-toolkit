import json

import httpx
import pytest

from app.capi import MetaCAPIClient


def _client_with_handler(handler) -> MetaCAPIClient:
    transport = httpx.MockTransport(handler)
    http_client = httpx.AsyncClient(transport=transport)
    return MetaCAPIClient(
        pixel_id="1234567890",
        access_token="test-token",
        api_version="v21.0",
        client=http_client,
    )


@pytest.mark.asyncio
async def test_send_event_builds_expected_payload() -> None:
    captured: dict = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured["url"] = str(request.url)
        captured["params"] = dict(request.url.params)
        captured["body"] = json.loads(request.content)
        return httpx.Response(200, json={"events_received": 1, "messages": [], "fbtrace_id": "abc"})

    client = _client_with_handler(handler)
    result = await client.send_event(
        {
            "event_name": "Purchase",
            "event_time": 1716830400,
            "event_id": "purchase_12345",
            "action_source": "website",
            "event_source_url": "https://shop.example.com/order/12345",
            "user_data": {"em": "hashed-email", "ph": "hashed-phone"},
            "custom_data": {"currency": "USD", "value": 149.99, "order_id": "12345"},
        }
    )

    assert result.success is True
    assert result.status_code == 200
    assert captured["url"].startswith("https://graph.facebook.com/v21.0/1234567890/events")
    assert captured["params"]["access_token"] == "test-token"
    event = captured["body"]["data"][0]
    assert event["event_name"] == "Purchase"
    assert event["event_time"] == 1716830400
    assert event["event_id"] == "purchase_12345"
    assert event["event_source_url"] == "https://shop.example.com/order/12345"
    assert event["user_data"]["em"] == "hashed-email"
    assert event["custom_data"]["value"] == 149.99
    assert "test_event_code" not in captured["body"]


@pytest.mark.asyncio
async def test_send_event_defaults_event_time_and_includes_test_code() -> None:
    captured: dict = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured["body"] = json.loads(request.content)
        return httpx.Response(200, json={"events_received": 1})

    client = _client_with_handler(handler)
    result = await client.send_event(
        {
            "event_name": "Lead",
            "event_id": "lead_1",
            "test_event_code": "TEST123",
            "user_data": {"em": "x"},
            "custom_data": {},
        }
    )

    assert result.success is True
    assert isinstance(captured["body"]["data"][0]["event_time"], int)
    assert captured["body"]["test_event_code"] == "TEST123"
    assert captured["body"]["data"][0]["action_source"] == "website"


@pytest.mark.asyncio
async def test_send_event_surfaces_meta_error() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            400,
            json={"error": {"message": "Invalid OAuth access token", "code": 190}},
        )

    client = _client_with_handler(handler)
    result = await client.send_event(
        {"event_name": "Purchase", "event_id": "purchase_1", "user_data": {}, "custom_data": {}}
    )

    assert result.success is False
    assert result.status_code == 400
    assert "Invalid OAuth access token" in (result.error or "")
    assert "190" in (result.error or "")


@pytest.mark.asyncio
async def test_send_event_handles_network_failure() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("connection refused")

    client = _client_with_handler(handler)
    result = await client.send_event(
        {"event_name": "Purchase", "event_id": "purchase_1", "user_data": {}, "custom_data": {}}
    )

    assert result.success is False
    assert "request failed" in (result.error or "").lower()


def test_client_requires_credentials() -> None:
    with pytest.raises(ValueError):
        MetaCAPIClient(pixel_id="", access_token="token")
    with pytest.raises(ValueError):
        MetaCAPIClient(pixel_id="123", access_token="")
