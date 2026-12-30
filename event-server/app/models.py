"""SQLAlchemy ORM models for the event delivery log."""
from __future__ import annotations

import uuid
from datetime import datetime, timezone

from sqlalchemy import JSON, DateTime, Index, Integer, String, Text
from sqlalchemy.orm import Mapped, mapped_column

from .database import Base


def utcnow() -> datetime:
    return datetime.now(timezone.utc)


def new_event_id() -> str:
    return str(uuid.uuid4())


class EventLog(Base):
    """One row per unique incoming ``event_id`` (also acts as the dedup registry)."""

    __tablename__ = "event_logs"

    id: Mapped[str] = mapped_column(String(36), primary_key=True, default=new_event_id)
    event_id: Mapped[str] = mapped_column(String(160), unique=True, index=True, nullable=False)
    event_name: Mapped[str] = mapped_column(String(80), index=True, nullable=False)
    order_id: Mapped[str | None] = mapped_column(String(120), nullable=True, index=True)

    # pending | delivered | partial | failed
    status: Mapped[str] = mapped_column(String(20), default="pending", index=True)

    # pending | delivered | failed | skipped
    meta_status: Mapped[str] = mapped_column(String(20), default="pending")
    google_status: Mapped[str] = mapped_column(String(20), default="pending")

    retry_count: Mapped[int] = mapped_column(Integer, default=0)
    error_message: Mapped[str | None] = mapped_column(Text, nullable=True)

    payload: Mapped[dict] = mapped_column(JSON, default=dict)
    meta_response: Mapped[dict | None] = mapped_column(JSON, nullable=True)
    google_response: Mapped[dict | None] = mapped_column(JSON, nullable=True)

    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow)
    updated_at: Mapped[datetime] = mapped_column(
        DateTime(timezone=True), default=utcnow, onupdate=utcnow
    )

    __table_args__ = (
        Index("ix_event_logs_status_created", "status", "created_at"),
    )
