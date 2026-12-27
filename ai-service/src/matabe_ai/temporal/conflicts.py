"""Makes a conflict as small as possible: when any of its entries is left out, there is a schedule for the others."""

from collections.abc import Iterable, Sequence
from dataclasses import dataclass

from matabe_ai.temporal.entries import Entry, MinimumLength, Relation
from matabe_ai.temporal.search import Budget, BudgetUsedUpError, LongestLength, find_schedule


@dataclass(frozen=True, slots=True)
class Conflict:
    # In the order of the request
    entries: list[Entry]
    # False if there was no time to try all of them
    is_minimal: bool


def shrink(entries: Sequence[Entry], candidates: Iterable[Entry], budget: Budget) -> Conflict:
    """The candidates already have no schedule. There can be other conflicts between the entries, also smaller ones."""
    candidates = set(candidates)
    conflict = [entry for entry in entries if entry in candidates]
    is_minimal = True
    for entry in list(conflict):
        others = [other for other in conflict if other != entry]
        try:
            if find_schedule(_steps_of(others), others, budget) is None:
                conflict = others
        except BudgetUsedUpError:
            is_minimal = False
    return Conflict(conflict, is_minimal)


def can_be_shorter(length: MinimumLength, entries: Sequence[Entry], budget: Budget) -> bool:
    """If the other entries leave room for a schedule in which this step is too short."""
    others = [entry for entry in entries if entry != length]
    shorter = [*others, LongestLength(length.step, length.minutes - 1)]
    return find_schedule({length.step, *_steps_of(others)}, shorter, budget) is not None


def _steps_of(entries: Iterable[Entry]) -> set[int]:
    steps: set[int] = set()
    for entry in entries:
        steps |= {entry.first, entry.second} if isinstance(entry, Relation) else {entry.step}
    return steps
