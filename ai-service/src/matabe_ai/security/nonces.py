"""Remembers which requests were already accepted."""

import heapq
from enum import Enum
from typing import Protocol


class NonceState(Enum):
    NEW = "new"
    SEEN = "seen"
    FULL = "full"


class NonceStore(Protocol):
    def remember(self, nonce: str, valid_until: float, now: float) -> NonceState: ...


class NoncesInMemory:
    """For one process: a second worker would not know the requests of the first one.
    There is no "await" in here, so requests at the same moment are handled one after the other."""

    def __init__(self, capacity: int) -> None:
        self._capacity = capacity
        self._known: set[str] = set()
        self._by_end: list[tuple[float, str]] = []

    def remember(self, nonce: str, valid_until: float, now: float) -> NonceState:
        while self._by_end and self._by_end[0][0] < now:
            self._known.discard(heapq.heappop(self._by_end)[1])
        if nonce in self._known:
            return NonceState.SEEN
        if len(self._known) >= self._capacity:
            # Forgetting an old one would allow its replay
            return NonceState.FULL
        self._known.add(nonce)
        heapq.heappush(self._by_end, (valid_until, nonce))
        return NonceState.NEW
