"""Test helper to build a canonical event dict."""
from __future__ import annotations

from typing import Any


def make_event(payload: dict[str, Any], **overrides: Any) -> dict[str, Any]:
    """Return a deep-ish copy of the fixture payload with top-level overrides applied."""
    import copy

    event = copy.deepcopy(payload)
    for key, value in overrides.items():
        if key in {"user_data", "custom_data"} and isinstance(value, dict):
            event[key].update(value)
        else:
            event[key] = value
    return event
