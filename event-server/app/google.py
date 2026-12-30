"""Google Ads Enhanced Conversions client (REST API, no SDK dependency)."""
from __future__ import annotations

import time
from dataclasses import dataclass, field
from datetime import datetime, timezone
from typing import Any

import httpx


@dataclass
class GoogleSendResult:
    success: bool
    status_code: int | None = None
    response: dict[str, Any] = field(default_factory=dict)
    error: str | None = None

    def as_dict(self) -> dict[str, Any]:
        return {
            "success": self.success,
            "status_code": self.status_code,
            "response": self.response,
            "error": self.error,
        }


class GoogleAdsError(RuntimeError):
    """Raised when OAuth token exchange fails."""


class GoogleEnhancedConversions:
    """Uploads offline / enhanced conversions to the Google Ads API.

    Authentication uses an OAuth 2.0 refresh token belonging to a Google Ads
    developer account. Access tokens are cached in memory until shortly before
    they expire.
    """

    TOKEN_URL = "https://oauth2.googleapis.com/token"

    def __init__(
        self,
        customer_id: str,
        conversion_action_id: str,
        developer_token: str,
        client_id: str = "",
        client_secret: str = "",
        refresh_token: str = "",
        login_customer_id: str | None = None,
        api_version: str = "v17",
        timeout: float = 10.0,
        client: httpx.AsyncClient | None = None,
        access_token: str | None = None,
    ) -> None:
        if not customer_id:
            raise ValueError("customer_id is required")
        if not conversion_action_id:
            raise ValueError("conversion_action_id is required")
        if not developer_token:
            raise ValueError("developer_token is required")
        if not access_token and not (client_id and client_secret and refresh_token):
            raise ValueError(
                "Provide client_id, client_secret and refresh_token (or a static access_token)"
            )

        self.customer_id = customer_id.replace("-", "").strip()
        self.conversion_action_id = conversion_action_id.strip()
        self.developer_token = developer_token
        self.client_id = client_id
        self.client_secret = client_secret
        self.refresh_token = refresh_token
        self.login_customer_id = (login_customer_id or "").replace("-", "").strip() or None
        self.api_version = api_version
        self.timeout = timeout
        self._client = client
        self._owns_client = client is None
        self._access_token = access_token
        self._token_expires_at: float = 0.0

    @property
    def endpoint(self) -> str:
        return (
            f"https://googleads.googleapis.com/{self.api_version}/customers/"
            f"{self.customer_id}:uploadClickConversions"
        )

    def _get_client(self) -> httpx.AsyncClient:
        if self._client is None:
            self._client = httpx.AsyncClient(timeout=self.timeout)
        return self._client

    async def aclose(self) -> None:
        if self._owns_client and self._client is not None:
            await self._client.aclose()
            self._client = None

    async def get_access_token(self, force_refresh: bool = False) -> str:
        now = time.time()
        if (
            not force_refresh
            and self._access_token
            and (self._token_expires_at == 0.0 or now < self._token_expires_at - 60)
        ):
            return self._access_token

        try:
            response = await self._get_client().post(
                self.TOKEN_URL,
                data={
                    "client_id": self.client_id,
                    "client_secret": self.client_secret,
                    "refresh_token": self.refresh_token,
                    "grant_type": "refresh_token",
                },
            )
        except httpx.HTTPError as exc:
            raise GoogleAdsError(f"Google OAuth token request failed: {exc}") from exc

        try:
            body = response.json()
        except ValueError:
            body = {"raw": response.text[:1000]}

        if response.status_code >= 400 or "access_token" not in body:
            raise GoogleAdsError(
                f"Google OAuth error ({response.status_code}): "
                f"{body.get('error_description') or body.get('error') or body}"
            )

        self._access_token = str(body["access_token"])
        self._token_expires_at = now + int(body.get("expires_in", 3600))
        return self._access_token

    def _build_conversion(self, conversion: dict[str, Any]) -> dict[str, Any]:
        identifiers = conversion.get("user_identifier") or {}
        user_identifiers: list[dict[str, Any]] = []

        hashed_email = identifiers.get("hashed_email") or identifiers.get("email")
        if hashed_email:
            user_identifiers.append({"hashedEmail": hashed_email})

        hashed_phone = identifiers.get("hashed_phone_number") or identifiers.get("phone")
        if hashed_phone:
            user_identifiers.append({"hashedPhoneNumber": hashed_phone})

        address = identifiers.get("address_info")
        if isinstance(address, dict) and address:
            user_identifiers.append({"addressInfo": address})

        conversion_time = conversion.get("conversion_date_time")
        if not conversion_time:
            timestamp = float(conversion.get("timestamp") or time.time())
            conversion_time = datetime.fromtimestamp(timestamp, tz=timezone.utc).strftime(
                "%Y-%m-%d %H:%M:%S+00:00"
            )

        payload: dict[str, Any] = {
            "conversionAction": (
                f"customers/{self.customer_id}/conversionActions/{self.conversion_action_id}"
            ),
            "conversionDateTime": conversion_time,
            "conversionValue": float(conversion.get("conversion_value", 0.0)),
            "currencyCode": str(conversion.get("currency_code") or "USD"),
        }
        if conversion.get("order_id"):
            payload["orderId"] = str(conversion["order_id"])
        if user_identifiers:
            payload["userIdentifiers"] = user_identifiers

        # Click identifiers (at least one of gclid / wbraid / gbraid, or userIdentifiers).
        for key in ("gclid", "wbraid", "gbraid"):
            if conversion.get(key):
                payload[key] = str(conversion[key])

        return payload

    async def upload_conversion(self, conversion: dict[str, Any]) -> GoogleSendResult:
        try:
            access_token = await self.get_access_token()
        except GoogleAdsError as exc:
            return GoogleSendResult(success=False, error=str(exc))

        headers = {
            "Authorization": f"Bearer {access_token}",
            "developer-token": self.developer_token,
            "Content-Type": "application/json",
        }
        if self.login_customer_id:
            headers["login-customer-id"] = self.login_customer_id

        body = {
            "conversions": [self._build_conversion(conversion)],
            "partialFailure": True,
        }

        try:
            response = await self._get_client().post(self.endpoint, headers=headers, json=body)
        except httpx.HTTPError as exc:
            return GoogleSendResult(
                success=False, error=f"Google Ads API request failed: {exc}"
            )

        try:
            response_body = response.json()
        except ValueError:
            response_body = {"raw": response.text[:1000]}
        if not isinstance(response_body, dict):
            response_body = {"raw": response_body}

        if response.status_code >= 400:
            message = response_body.get("error", {})
            if isinstance(message, dict):
                message = message.get("message") or str(message)
            return GoogleSendResult(
                success=False,
                status_code=response.status_code,
                response=response_body,
                error=f"Google Ads API error ({response.status_code}): {message}",
            )

        partial = response_body.get("partialFailureError")
        if partial:
            return GoogleSendResult(
                success=False,
                status_code=response.status_code,
                response=response_body,
                error=f"Google Ads partial failure: {partial}",
            )

        return GoogleSendResult(
            success=True, status_code=response.status_code, response=response_body
        )
