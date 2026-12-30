import json

import httpx
import pytest

from app.google import GoogleEnhancedConversions


def _build_client(handler, **overrides) -> GoogleEnhancedConversions:
    http_client = httpx.AsyncClient(transport=httpx.MockTransport(handler))
    kwargs = {
        "customer_id": "123-456-7890",
        "conversion_action_id": "987654321",
        "developer_token": "dev-token",
        "client_id": "client-id",
        "client_secret": "client-secret",
        "refresh_token": "refresh-token",
        "login_customer_id": "111-222-3333",
        "api_version": "v17",
        "client": http_client,
    }
    kwargs.update(overrides)
    return GoogleEnhancedConversions(**kwargs)


def _conversion() -> dict:
    return {
        "order_id": "12345",
        "conversion_value": 149.99,
        "currency_code": "USD",
        "conversion_date_time": "2024-05-27 18:40:00+00:00",
        "user_identifier": {
            "hashed_email": "hashed-email",
            "hashed_phone_number": "hashed-phone",
        },
    }


@pytest.mark.asyncio
async def test_upload_conversion_exchanges_token_and_posts_payload() -> None:
    calls: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        calls.append(request)
        if str(request.url) == GoogleEnhancedConversions.TOKEN_URL:
            return httpx.Response(200, json={"access_token": "ya29.test", "expires_in": 3600})
        return httpx.Response(200, json={"results": [{"orderId": "12345"}]})

    client = _build_client(handler)
    result = await client.upload_conversion(_conversion())

    assert result.success is True
    assert len(calls) == 2

    token_request, upload_request = calls
    assert token_request.content.decode().count("grant_type=refresh_token") == 1
    assert upload_request.url.path == "/v17/customers/1234567890:uploadClickConversions"
    assert upload_request.headers["authorization"] == "Bearer ya29.test"
    assert upload_request.headers["developer-token"] == "dev-token"
    assert upload_request.headers["login-customer-id"] == "1112223333"

    body = json.loads(upload_request.content)
    assert body["partialFailure"] is True
    conversion = body["conversions"][0]
    assert conversion["conversionAction"] == "customers/1234567890/conversionActions/987654321"
    assert conversion["orderId"] == "12345"
    assert conversion["conversionValue"] == 149.99
    assert conversion["currencyCode"] == "USD"
    assert conversion["conversionDateTime"] == "2024-05-27 18:40:00+00:00"
    assert {"hashedEmail": "hashed-email"} in conversion["userIdentifiers"]
    assert {"hashedPhoneNumber": "hashed-phone"} in conversion["userIdentifiers"]


@pytest.mark.asyncio
async def test_access_token_is_cached_between_calls() -> None:
    token_calls = {"count": 0}

    def handler(request: httpx.Request) -> httpx.Response:
        if str(request.url) == GoogleEnhancedConversions.TOKEN_URL:
            token_calls["count"] += 1
            return httpx.Response(200, json={"access_token": "ya29.cached", "expires_in": 3600})
        return httpx.Response(200, json={"results": [{}]})

    client = _build_client(handler)
    first = await client.upload_conversion(_conversion())
    second = await client.upload_conversion(_conversion())

    assert first.success and second.success
    assert token_calls["count"] == 1


@pytest.mark.asyncio
async def test_gclid_is_included_when_present() -> None:
    captured: dict = {}

    def handler(request: httpx.Request) -> httpx.Response:
        if str(request.url) == GoogleEnhancedConversions.TOKEN_URL:
            return httpx.Response(200, json={"access_token": "ya29.test", "expires_in": 3600})
        captured["body"] = json.loads(request.content)
        return httpx.Response(200, json={"results": [{}]})

    client = _build_client(handler, access_token="ya29.static")
    conversion = _conversion()
    conversion["gclid"] = "TEST_GCLID"
    result = await client.upload_conversion(conversion)

    assert result.success is True
    assert captured["body"]["conversions"][0]["gclid"] == "TEST_GCLID"


@pytest.mark.asyncio
async def test_partial_failure_is_reported_as_failure() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        if str(request.url) == GoogleEnhancedConversions.TOKEN_URL:
            return httpx.Response(200, json={"access_token": "ya29.test", "expires_in": 3600})
        return httpx.Response(
            200,
            json={"results": [{}], "partialFailureError": {"code": 3, "message": "Invalid user identifier"}},
        )

    client = _build_client(handler, access_token="ya29.static")
    result = await client.upload_conversion(_conversion())

    assert result.success is False
    assert "partial failure" in (result.error or "").lower()


@pytest.mark.asyncio
async def test_oauth_error_is_reported() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(400, json={"error": "invalid_grant", "error_description": "Token expired"})

    client = _build_client(handler)
    result = await client.upload_conversion(_conversion())

    assert result.success is False
    assert "Token expired" in (result.error or "")


def test_requires_customer_conversion_action_and_developer_token() -> None:
    with pytest.raises(ValueError):
        GoogleEnhancedConversions("", "1", "dev", access_token="token")
    with pytest.raises(ValueError):
        GoogleEnhancedConversions("123", "", "dev", access_token="token")
    with pytest.raises(ValueError):
        GoogleEnhancedConversions("123", "1", "", access_token="token")
    with pytest.raises(ValueError):
        GoogleEnhancedConversions("123", "1", "dev")
