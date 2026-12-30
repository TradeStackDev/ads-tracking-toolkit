from app.hashing import (
    hash_city,
    hash_country,
    hash_email,
    hash_name,
    hash_phone,
    hash_state,
    hash_user_data,
    hash_zip,
    normalize_email,
    normalize_phone,
    normalize_zip,
    sha256,
)


def test_normalize_email_and_hash() -> None:
    assert normalize_email("  Customer@Example.COM ") == "customer@example.com"
    assert normalize_email(None) == ""
    assert hash_email("Customer@Example.COM") == sha256("customer@example.com")
    assert hash_email("") == ""


def test_normalize_phone_variants() -> None:
    assert normalize_phone("+1 (555) 123-4567") == "15551234567"
    assert normalize_phone("555-123-4567") == "15551234567"
    assert normalize_phone("001 555 123 4567") == "15551234567"
    assert normalize_phone("+44 20 7946 0958") == "442079460958"
    assert normalize_phone("") == ""
    assert normalize_phone(None) == ""


def test_hash_phone_uses_normalized_digits() -> None:
    expected = sha256("15551234567")
    assert hash_phone("+1 (555) 123-4567") == expected
    assert hash_phone("555.123.4567") == expected


def test_text_field_normalization() -> None:
    assert hash_name("  Ada   LOVELACE ") == sha256("ada lovelace")
    assert hash_city("Ponte Vedra Beach") == sha256("ponte vedra beach")
    assert hash_state("FL") == sha256("fl")
    assert hash_zip("32082-1234") == sha256("32082")
    assert normalize_zip("32082") == "32082"
    assert hash_country("US") == sha256("us")


def test_hash_user_data_maps_meta_fields() -> None:
    raw = {
        "email": "Customer@Example.com",
        "phone": "+1 (555) 123-4567",
        "first_name": "Ada",
        "last_name": "Lovelace",
        "city": "Ponte Vedra Beach",
        "state": "FL",
        "zip": "32082",
        "country": "US",
        "external_id": "user-42",
        "client_ip_address": "203.0.113.10",
        "client_user_agent": "Mozilla/5.0",
        "fbp": "fb.1.1716830400.123",
        "fbc": "fb.1.1716830400.abc",
        "gclid": "ignored-by-meta-helper",
    }
    result = hash_user_data(raw)

    assert result["em"] == hash_email(raw["email"])
    assert result["ph"] == hash_phone(raw["phone"])
    assert result["fn"] == hash_name("Ada")
    assert result["ln"] == hash_name("Lovelace")
    assert result["ct"] == hash_city("Ponte Vedra Beach")
    assert result["st"] == hash_state("FL")
    assert result["zp"] == hash_zip("32082")
    assert result["country"] == hash_country("US")
    assert result["external_id"] == [sha256("user-42")]
    assert result["client_ip_address"] == "203.0.113.10"
    assert result["client_user_agent"] == "Mozilla/5.0"
    assert result["fbp"] == raw["fbp"]
    assert result["fbc"] == raw["fbc"]
    assert "gclid" not in result


def test_hash_user_data_omits_empty_values() -> None:
    assert hash_user_data({"email": "", "phone": None}) == {}
