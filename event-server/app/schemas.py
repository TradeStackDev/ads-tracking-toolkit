"""Pydantic request / response schemas for the event server."""
from __future__ import annotations

from datetime import datetime
from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator


class ContentItem(BaseModel):
    model_config = ConfigDict(extra="allow")

    id: str
    quantity: int = 1
    item_price: float | None = None
    title: str | None = None
    brand: str | None = None
    category: str | None = None


class UserData(BaseModel):
    model_config = ConfigDict(extra="allow")

    email: str | None = None
    phone: str | None = None
    first_name: str | None = None
    last_name: str | None = None
    city: str | None = None
    state: str | None = None
    zip: str | None = None
    country: str | None = None
    external_id: str | None = None
    client_ip_address: str | None = None
    client_user_agent: str | None = None
    fbp: str | None = None
    fbc: str | None = None
    fb_login_id: str | None = None
    gclid: str | None = None
    wbraid: str | None = None
    gbraid: str | None = None


class CustomData(BaseModel):
    model_config = ConfigDict(extra="allow")

    currency: str = "USD"
    value: float | None = None
    order_id: str | None = None
    contents: list[ContentItem] = Field(default_factory=list)
    content_ids: list[str] = Field(default_factory=list)
    content_type: str | None = None
    content_name: str | None = None
    num_items: int | None = None


class IncomingEvent(BaseModel):
    """Canonical event accepted from the WordPress plugin or GTM."""

    model_config = ConfigDict(extra="allow")

    event_name: str = Field(min_length=1, max_length=80)
    event_id: str = Field(min_length=1, max_length=160)
    event_time: int | None = None
    event_source_url: str | None = None
    action_source: str = "website"
    order_id: str | None = None
    user_data: UserData = Field(default_factory=UserData)
    custom_data: CustomData = Field(default_factory=CustomData)
    test_event_code: str | None = None

    @field_validator("event_name")
    @classmethod
    def _strip_event_name(cls, value: str) -> str:
        cleaned = value.strip()
        if not cleaned:
            raise ValueError("event_name must not be blank")
        return cleaned


class EventResponse(BaseModel):
    id: str
    event_id: str
    event_name: str
    order_id: str | None = None
    status: str
    deduplicated: bool = False
    meta_status: str
    google_status: str
    retry_count: int = 0
    error_message: str | None = None
    message: str | None = None


class EventLogOut(BaseModel):
    id: str
    event_name: str
    event_id: str
    order_id: str | None = None
    status: str
    meta_status: str
    google_status: str
    retry_count: int
    error_message: str | None = None
    created_at: datetime
    updated_at: datetime


class EventLogList(BaseModel):
    events: list[EventLogOut]
    total: int
    limit: int
    offset: int


class StatsOut(BaseModel):
    total: int
    delivered: int
    partial: int
    failed: int
    pending: int
    meta_delivered: int
    google_delivered: int
    deduplicated_hits: int


class RetryResponse(EventResponse):
    pass


class HealthOut(BaseModel):
    status: Literal["ok"] = "ok"
    app: str
    environment: str
    meta_configured: bool
    google_configured: bool
