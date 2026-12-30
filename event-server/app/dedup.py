"""Event de-duplication helpers.

The database's unique ``event_id`` constraint is the source of truth, so
de-duplication survives restarts and multiple worker processes. ``DedupCache``
adds a lightweight in-process TTL cache to avoid a database round-trip for
repeated deliveries of the same browser/server event.
"""
from __future__ import annotations

import asyncio
import time
from collections import OrderedDict


class DedupCache:
    def __init__(self, ttl_seconds: int = 86_400, max_entries: int = 10_000) -> None:
        self.ttl_seconds = ttl_seconds
        self.max_entries = max_entries
        self._entries: OrderedDict[str, float] = OrderedDict()
        self._lock: asyncio.Lock | None = None

    @property
    def lock(self) -> asyncio.Lock:
        # Lazily create the lock in the running event loop.
        if self._lock is None:
            self._lock = asyncio.Lock()
        return self._lock

    def _prune(self, now: float) -> None:
        expired = [key for key, expiry in self._entries.items() if expiry <= now]
        for key in expired:
            self._entries.pop(key, None)
        while len(self._entries) > self.max_entries:
            self._entries.popitem(last=False)

    def peek(self, event_id: str) -> bool:
        now = time.monotonic()
        expiry = self._entries.get(event_id)
        if expiry is None:
            return False
        if expiry <= now:
            self._entries.pop(event_id, None)
            return False
        self._entries.move_to_end(event_id)
        return True

    def remember(self, event_id: str) -> None:
        now = time.monotonic()
        self._entries[event_id] = now + self.ttl_seconds
        self._entries.move_to_end(event_id)
        self._prune(now)

    async def acquire(self, event_id: str) -> bool:
        """Atomically mark ``event_id`` as seen. Returns False if already present."""
        async with self.lock:
            if self.peek(event_id):
                return False
            self.remember(event_id)
            return True

    def forget(self, event_id: str) -> None:
        self._entries.pop(event_id, None)

    def clear(self) -> None:
        self._entries.clear()
