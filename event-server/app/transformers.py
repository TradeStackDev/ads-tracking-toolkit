"""Translate canonical incoming events into platform-specific payloads."""
from __future__ import annotations

import time
from datetime import datetime, timezone
from typing import Any

from .config import Settings
from .hashing import hash_email, hash_phone, hash_user_data
from .schemas import IncomingEvent


def _event_time(event: IncomingEvent) -> int:
    return int(event.event_time or time.time())


def build_meta_event(event: IncomingEvent, settings: Settings) -> dict[str, Any]:
    """Build the Meta CAPI event object (hashes all supported PII)."""
    raw_user_data = event.user_data.model_dump(exclude_none=True)
    user_data = hash_user_data(raw_user_data)

    custom_data = event.custom_data.model_dump(exclude_none=True)
    contents = [item for item in custom_data.get("contents", []) if item.get("id")]
    custom_data["contents"] = contents
    if not custom_data.get("content_ids") and contents:
        custom_data["content_ids"] = [item["id"] for item in contents]
    if event.order_id and not custom_data.get("order_id"):
        custom_data["order_id"] = event.order_id

    meta_event: dict[str, Any] = {
        "event_name": event.event_name,
        "event_time": _event_time(event),
        "event_id": event.event_id,
        "action_source": event.action_source or "website",
        "user_data": user_data,
        "custom_data": custom_data,
    }
    if event.event_source_url:
        meta_event["event_source_url"] = event.event_source_url
    test_code = event.test_event_code or settings.meta_test_event_code
    if test_code:
        meta_event["test_event_code"] = test_code
    return meta_event


def build_google_conversion(event: IncomingEvent) -> dict[str, Any]:
    """Build the conversion input expected by GoogleEnhancedConversions.upload_conversion."""
    user = event.user_data
    data = event.custom_data
    timestamp = _event_time(event)
    conversion_time = datetime.fromtimestamp(timestamp, tz=timezone.utc).strftime(
        "%Y-%m-%d %H:%M:%S+00:00"
    )

    identifiers: dict[str, Any] = {}
    email_hash = hash_email(user.email)
    phone_hash = hash_phone(user.phone)
    if email_hash:
        identifiers["hashed_email"] = email_hash
    if phone_hash:
        identifiers["hashed_phone_number"] = phone_hash

    conversion: dict[str, Any] = {
        "order_id": event.order_id or data.order_id or event.event_id,
        "conversion_value": float(data.value or 0.0),
        "currency_code": data.currency or "USD",
        "conversion_date_time": conversion_time,
        "user_identifier": identifiers,
    }
    for key in ("gclid", "wbraid", "gbraid"):
        value = getattr(user, key)
        if value:
            conversion[key] = value
    return conversion


def google_enabled_for_event(event_name: str, settings: Settings) -> bool:
    """Optionally restrict Google conversion uploads to specific event names.

    ``GOOGLE_CONVERSION_EVENTS`` is a comma-separated allow-list. When empty
    (the default), every event is forwarded to Google if credentials are set.
    """
    allow_list = [
        name.strip().lower()
        for name in settings.google_conversion_events.split(",")
        if name.strip()
    ]
    return not allow_list or event_name.strip().lower() in allow_list
