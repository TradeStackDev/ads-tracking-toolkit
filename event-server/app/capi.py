"""Meta Conversions API (CAPI) client."""
from __future__ import annotations

import time
from dataclasses import dataclass, field
from typing import Any

import httpx


@dataclass
class MetaSendResult:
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


class MetaCAPIClient:
    """Sends events to the Meta Conversions API.

    The ``event`` argument to :meth:`send_event` uses the same shape as the
    ``data[]`` entries in Meta's CAPI payload::

        {
            "event_name": "Purchase",
            "event_time": 1716830400,
            "event_id": "purchase_12345",
            "action_source": "website",
            "event_source_url": "https://shop.example.com/checkout/order-received/12345/",
            "user_data": {"em": "<sha256>", "ph": "<sha256>", ...},
            "custom_data": {"currency": "USD", "value": 149.99, "order_id": "12345"},
        }
    """

    def __init__(
        self,
        pixel_id: str,
        access_token: str,
        api_version: str = "v21.0",
        timeout: float = 10.0,
        test_event_code: str | None = None,
        client: httpx.AsyncClient | None = None,
    ) -> None:
        if not pixel_id:
            raise ValueError("pixel_id is required")
        if not access_token:
            raise ValueError("access_token is required")
        self.pixel_id = pixel_id
        self.access_token = access_token
        self.api_version = api_version
        self.timeout = timeout
        self.test_event_code = test_event_code or None
        self._client = client
        self._owns_client = client is None

    @property
    def endpoint(self) -> str:
        return f"https://graph.facebook.com/{self.api_version}/{self.pixel_id}/events"

    def _get_client(self) -> httpx.AsyncClient:
        if self._client is None:
            self._client = httpx.AsyncClient(timeout=self.timeout)
        return self._client

    async def aclose(self) -> None:
        if self._owns_client and self._client is not None:
            await self._client.aclose()
            self._client = None

    def _build_payload(self, event: dict[str, Any]) -> dict[str, Any]:
        event_data = {
            "event_name": event["event_name"],
            "event_time": int(event.get("event_time") or time.time()),
            "event_id": event["event_id"],
            "action_source": event.get("action_source") or "website",
            "user_data": event.get("user_data") or {},
            "custom_data": event.get("custom_data") or {},
        }
        if event.get("event_source_url"):
            event_data["event_source_url"] = event["event_source_url"]
        if event.get("original_event_data"):
            event_data["original_event_data"] = event["original_event_data"]

        payload: dict[str, Any] = {"data": [event_data]}
        test_code = event.get("test_event_code") or self.test_event_code
        if test_code:
            payload["test_event_code"] = test_code
        return payload

    async def send_event(self, event: dict[str, Any]) -> MetaSendResult:
        payload = self._build_payload(event)
        params = {"access_token": self.access_token}

        try:
            client = self._get_client()
            response = await client.post(self.endpoint, params=params, json=payload)
        except httpx.HTTPError as exc:
            return MetaSendResult(success=False, error=f"Meta CAPI request failed: {exc}")

        try:
            body = response.json()
        except ValueError:
            body = {"raw": response.text[:1000]}
        if not isinstance(body, dict):
            body = {"raw": body}

        if response.status_code >= 400 or "error" in body:
            error_body = body.get("error", body)
            if isinstance(error_body, dict):
                message = error_body.get("message") or str(error_body)
                code = error_body.get("code")
                error = f"Meta CAPI error ({response.status_code}): {message}" + (
                    f" [code {code}]" if code is not None else ""
                )
            else:
                error = f"Meta CAPI error ({response.status_code}): {error_body}"
            return MetaSendResult(
                success=False, status_code=response.status_code, response=body, error=error
            )

        received = body.get("events_received")
        if isinstance(received, int) and received < 1:
            return MetaSendResult(
                success=False,
                status_code=response.status_code,
                response=body,
                error="Meta CAPI accepted the request but reported 0 events received",
            )

        return MetaSendResult(success=True, status_code=response.status_code, response=body)
