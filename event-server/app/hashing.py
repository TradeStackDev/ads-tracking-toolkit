"""Normalisation and SHA-256 hashing helpers for Meta CAPI and Google Enhanced Conversions.

Both platforms require customer-identifying fields to be normalised *before* hashing:
  - email: trimmed, lower-cased
  - phone: digits only, including country code (no "+", spaces, or punctuation)
  - names / city / state: trimmed, lower-cased
  - state: 2-letter US state code, lower-cased
  - zip: trimmed; US 5-digit ZIP code (strip +4 suffix)
  - country: ISO 3166-1 alpha-2, lower-cased

Values are hashed as lowercase hexadecimal SHA-256 digests.
"""
from __future__ import annotations

import hashlib
import re
from typing import Any

_NON_DIGITS = re.compile(r"\D+")
_SPACES = re.compile(r"\s+")


def sha256(value: str) -> str:
    """Return the lowercase hex SHA-256 digest of a UTF-8 string."""
    return hashlib.sha256(value.encode("utf-8")).hexdigest()


def normalize_email(email: str | None) -> str:
    if not email:
        return ""
    return email.strip().lower()


def normalize_phone(phone: str | None, default_country_code: str = "1") -> str:
    """Normalise a phone number to digits only, including the country code.

    Args:
        phone: Raw phone number, e.g. "+1 (555) 123-4567".
        default_country_code: Country code prepended when the number has no
            country code and is shorter than 11 digits (defaults to US "1").
    """
    if not phone:
        return ""
    digits = _NON_DIGITS.sub("", phone)
    if digits.startswith("00"):
        digits = digits[2:]
    if not digits:
        return ""
    # A US/CA number has 11 digits when it includes the leading "1"; local
    # 10-digit numbers are prefixed with the default country code.
    if len(digits) <= 10 and default_country_code:
        digits = f"{default_country_code}{digits}"
    return digits


def normalize_name(value: str | None) -> str:
    if not value:
        return ""
    return _SPACES.sub(" ", value.strip().lower())


def normalize_city(value: str | None) -> str:
    if not value:
        return ""
    return _SPACES.sub(" ", value.strip().lower()).replace(".", "")


def normalize_state(value: str | None) -> str:
    if not value:
        return ""
    cleaned = _SPACES.sub(" ", value.strip().lower()).replace(".", "")
    return cleaned


def normalize_zip(value: str | None) -> str:
    if not value:
        return ""
    cleaned = value.strip().lower()
    # US ZIP+4: keep only the first 5 digits.
    match = re.match(r"^(\d{5})-\d{4}$", cleaned)
    if match:
        return match.group(1)
    return cleaned


def normalize_country(value: str | None) -> str:
    if not value:
        return ""
    return value.strip().lower()


def hash_email(email: str | None) -> str:
    normalized = normalize_email(email)
    return sha256(normalized) if normalized else ""


def hash_phone(phone: str | None, default_country_code: str = "1") -> str:
    normalized = normalize_phone(phone, default_country_code=default_country_code)
    return sha256(normalized) if normalized else ""


def hash_name(value: str | None) -> str:
    normalized = normalize_name(value)
    return sha256(normalized) if normalized else ""


def hash_city(value: str | None) -> str:
    normalized = normalize_city(value)
    return sha256(normalized) if normalized else ""


def hash_state(value: str | None) -> str:
    normalized = normalize_state(value)
    return sha256(normalized) if normalized else ""


def hash_zip(value: str | None) -> str:
    normalized = normalize_zip(value)
    return sha256(normalized) if normalized else ""


def hash_country(value: str | None) -> str:
    normalized = normalize_country(value)
    return sha256(normalized) if normalized else ""


# Mapping from our canonical user_data keys to Meta CAPI field names.
_META_HASH_FIELDS: dict[str, tuple[str, Any]] = {
    "email": ("em", hash_email),
    "phone": ("ph", hash_phone),
    "first_name": ("fn", hash_name),
    "last_name": ("ln", hash_name),
    "city": ("ct", hash_city),
    "state": ("st", hash_state),
    "zip": ("zp", hash_zip),
    "country": ("country", hash_country),
}

# Fields passed through to Meta without hashing.
_META_PLAIN_FIELDS = (
    "client_ip_address",
    "client_user_agent",
    "fbp",
    "fbc",
    "fb_login_id",
    "external_id",
    "ig_user_id",
)


def hash_user_data(user_data: dict[str, Any]) -> dict[str, Any]:
    """Convert raw customer data into a Meta CAPI ``user_data`` object.

    ``external_id`` is hashed when present; all supported PII fields are
    normalized and hashed, while browser/cookie identifiers pass through.
    """
    result: dict[str, Any] = {}

    for source_key, (target_key, hasher) in _META_HASH_FIELDS.items():
        raw = user_data.get(source_key)
        if raw is None and source_key == "email":
            raw = user_data.get("em")
        if raw is None and source_key == "phone":
            raw = user_data.get("ph")
        if raw:
            hashed = hasher(str(raw))
            if hashed:
                result[target_key] = hashed

    # Meta expects a list of hashed external IDs.
    external_id = user_data.get("external_id")
    if external_id:
        result["external_id"] = [sha256(str(external_id).strip().lower())]

    for key in _META_PLAIN_FIELDS:
        if key == "external_id":
            continue
        value = user_data.get(key)
        if value:
            result[key] = str(value)

    return result
