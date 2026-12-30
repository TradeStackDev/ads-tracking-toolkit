import os
from pathlib import Path
from typing import AsyncIterator

import pytest
import pytest_asyncio
from httpx import ASGITransport, AsyncClient

TEST_DB = Path(__file__).parent / "test_events.db"
os.environ["DATABASE_URL"] = f"sqlite+aiosqlite:///{TEST_DB.as_posix()}"
os.environ["EVENT_SERVER_SECRET"] = "test-secret"
os.environ["MAX_RETRIES"] = "3"
os.environ["RETRY_BASE_DELAY_SECONDS"] = "0"
os.environ["META_PIXEL_ID"] = ""
os.environ["META_CAPI_TOKEN"] = ""
os.environ["GOOGLE_ADS_DEVELOPER_TOKEN"] = ""
os.environ["GOOGLE_ADS_CUSTOMER_ID"] = ""

from app.config import Settings  # noqa: E402
from app.database import Base, engine  # noqa: E402
from tests import make_event as build_event  # noqa: E402  (re-exported for tests)
from app.dispatcher import EventDispatcher  # noqa: E402
from app.main import create_app  # noqa: E402


@pytest_asyncio.fixture(autouse=True)
async def clean_database() -> AsyncIterator[None]:
    async with engine.begin() as conn:
        await conn.run_sync(Base.metadata.drop_all)
        await conn.run_sync(Base.metadata.create_all)
    yield
    async with engine.begin() as conn:
        await conn.run_sync(Base.metadata.drop_all)


@pytest.fixture
def settings() -> Settings:
    return Settings(
        database_url=os.environ["DATABASE_URL"],
        event_server_secret="test-secret",
        max_retries=3,
        retry_base_delay_seconds=0,
        meta_pixel_id="",
        meta_capi_token="",
        google_ads_developer_token="",
        google_ads_customer_id="",
        google_ads_conversion_action_id="",
        google_ads_client_id="",
        google_ads_client_secret="",
        google_ads_refresh_token="",
    )


@pytest.fixture
def event_payload() -> dict:
    return {
        "event_name": "Purchase",
        "event_id": "purchase_12345",
        "event_source_url": "https://shop.example.com/checkout/order-received/12345/",
        "action_source": "website",
        "order_id": "12345",
        "user_data": {
            "email": "Customer@Example.com",
            "phone": "+1 (555) 123-4567",
            "first_name": "Ada",
            "last_name": "Lovelace",
            "city": "Ponte Vedra Beach",
            "state": "FL",
            "zip": "32082",
            "country": "US",
            "client_ip_address": "203.0.113.10",
            "client_user_agent": "Mozilla/5.0 Test",
            "fbp": "fb.1.1716830400.123456789",
            "fbc": "fb.1.1716830400.abcdef",
            "gclid": "TEST_GCLID",
        },
        "custom_data": {
            "currency": "USD",
            "value": 149.99,
            "order_id": "12345",
            "contents": [{"id": "SKU-123", "quantity": 1, "item_price": 149.99, "title": "Widget"}],
            "num_items": 1,
        },
    }


@pytest.fixture
def make_event():
    return build_event


@pytest_asyncio.fixture
async def api_client_factory(settings: Settings) -> AsyncIterator:
    clients: list[AsyncClient] = []

    async def _make(dispatcher: EventDispatcher | None = None, custom_settings: Settings | None = None) -> AsyncClient:
        resolved_settings = custom_settings or settings
        app = create_app(
            settings=resolved_settings,
            dispatcher=dispatcher or EventDispatcher(settings=resolved_settings),
        )
        client = AsyncClient(transport=ASGITransport(app=app), base_url="http://test")
        clients.append(client)
        return client

    yield _make
    for client in clients:
        await client.aclose()
