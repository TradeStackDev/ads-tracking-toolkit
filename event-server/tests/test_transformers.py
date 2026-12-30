from app.config import Settings
from app.hashing import hash_email, hash_phone, hash_state
from app.schemas import IncomingEvent
from app.transformers import (
    build_google_conversion,
    build_meta_event,
    google_enabled_for_event,
)


def test_build_meta_event_hashes_pii_and_enriches_custom_data(event_payload, settings: Settings) -> None:
    event = IncomingEvent.model_validate(event_payload)
    meta_event = build_meta_event(event, settings)

    assert meta_event["event_name"] == "Purchase"
    assert meta_event["event_id"] == "purchase_12345"
    assert meta_event["event_source_url"].startswith("https://shop.example.com/")
    assert meta_event["action_source"] == "website"
    assert isinstance(meta_event["event_time"], int)

    user_data = meta_event["user_data"]
    assert user_data["em"] == hash_email("Customer@Example.com")
    assert user_data["ph"] == hash_phone("+1 (555) 123-4567")
    assert "fn" in user_data and "ln" in user_data and "ct" in user_data
    assert user_data["st"] == hash_state("FL") and "country" in user_data
    assert user_data["client_ip_address"] == "203.0.113.10"
    assert user_data["fbp"].startswith("fb.1.")
    assert "gclid" not in user_data

    custom_data = meta_event["custom_data"]
    assert custom_data["order_id"] == "12345"
    assert custom_data["content_ids"] == ["SKU-123"]
    assert custom_data["value"] == 149.99


def test_build_meta_event_applies_test_event_code(event_payload, settings: Settings) -> None:
    event = IncomingEvent.model_validate({**event_payload, "test_event_code": "TEST999"})
    meta_event = build_meta_event(event, settings)
    assert meta_event["test_event_code"] == "TEST999"


def test_build_google_conversion(event_payload) -> None:
    event = IncomingEvent.model_validate(event_payload)
    conversion = build_google_conversion(event)

    assert conversion["order_id"] == "12345"
    assert conversion["conversion_value"] == 149.99
    assert conversion["currency_code"] == "USD"
    assert conversion["gclid"] == "TEST_GCLID"
    assert conversion["conversion_date_time"].endswith("+00:00")
    assert conversion["user_identifier"]["hashed_email"] == hash_email("Customer@Example.com")
    assert conversion["user_identifier"]["hashed_phone_number"] == hash_phone("+1 (555) 123-4567")


def test_google_event_allow_list(settings: Settings) -> None:
    assert google_enabled_for_event("Purchase", settings) is True

    restricted = settings.model_copy(update={"google_conversion_events": "purchase, lead"})
    assert google_enabled_for_event("Purchase", restricted) is True
    assert google_enabled_for_event("AddToCart", restricted) is False
