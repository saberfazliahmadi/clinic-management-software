"""What a clinic says about its steps. Each entry can be a part of a conflict on its own."""

from collections.abc import Iterable
from dataclasses import dataclass
from typing import Literal

End = Literal["starts_at", "ends_at"]


@dataclass(frozen=True, slots=True)
class Relation:
    number: int
    first: int
    second: int
    # One of these is true, see allen.py
    allowed: int


@dataclass(frozen=True, slots=True)
class ClockTime:
    step: int
    end: End
    # From midnight at the start of the day of the appointment, so the evening before is negative
    minute: int


@dataclass(frozen=True, slots=True)
class MinimumLength:
    step: int
    minutes: int


Entry = Relation | ClockTime | MinimumLength


def clock_times_of(entries: Iterable[Entry]) -> dict[tuple[int, End], ClockTime]:
    return {(entry.step, entry.end): entry for entry in entries if isinstance(entry, ClockTime)}
