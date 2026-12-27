"""PC-2 (Alan Mackworth, "Consistency in networks of relations", 1977): compares every two steps through every third
one until nothing changes any more.

Every result remembers the entries it comes from. What is left without a relation is a real conflict. The other way
round is not true: some impossible networks pass, so search.py has to look for a real schedule afterwards."""

import itertools
from collections import deque
from collections.abc import Iterable, Sequence
from dataclasses import dataclass, field

from matabe_ai.temporal.allen import ALL, compose, inverse, relations_with
from matabe_ai.temporal.entries import End, Entry, Relation, clock_times_of

_ENDS: tuple[End, End] = ("starts_at", "ends_at")


@dataclass(frozen=True, slots=True)
class Narrowing:
    """Because of the step `via`, only these relations are left between the other two."""

    first: int
    via: int
    second: int
    allowed: int


@dataclass(frozen=True, slots=True, eq=False)
class _Known:
    first: int
    second: int
    allowed: int = ALL
    entries: frozenset[Entry] = frozenset()
    via: int | None = None
    because: tuple["_Known", ...] = ()

    def seen_from(self, step: int) -> int:
        return self.allowed if step == self.first else inverse(self.allowed)


@dataclass(frozen=True, slots=True)
class Paths:
    allowed: dict[tuple[int, int], int]
    conflict: frozenset[Entry] | None = None
    # The way to the conflict. It is empty when two entries about the same two steps contradict each other
    reasons: list[Narrowing] = field(default_factory=list)


def check_paths(steps: Iterable[int], entries: Sequence[Entry]) -> Paths:
    steps = sorted(steps)
    known = {pair: _Known(*pair) for pair in itertools.combinations(steps, 2)}
    for pair, allowed, sources in _given(steps, entries):
        old = known[pair]
        if old.allowed & ~allowed:
            known[pair] = _Known(*pair, old.allowed & allowed, old.entries | sources)
        if not known[pair].allowed:
            return _conflict(known, known[pair])

    # (one, via, other) for every path through a step that is somewhere else
    paths = deque((one, via, other) for one, other in known for via in steps if via not in (one, other))
    waiting = set(paths)
    while paths:
        path = paths.popleft()
        waiting.discard(path)
        one, via, other = path
        new = _narrow(known, one, via, other)
        if new is None:
            continue
        known[one, other] = new
        if not new.allowed:
            return _conflict(known, new)
        for step in steps:
            if step not in (one, other):
                # The two paths that go over the pair that has changed
                for start, middle, end in ((one, other, step), (other, one, step)):
                    related = (min(start, end), middle, max(start, end))
                    if related not in waiting:
                        waiting.add(related)
                        paths.append(related)
    return Paths({pair: fact.allowed for pair, fact in known.items()})


def _given(steps: list[int], entries: Sequence[Entry]) -> Iterable[tuple[tuple[int, int], int, frozenset[Entry]]]:
    for entry in entries:
        if isinstance(entry, Relation):
            if entry.first < entry.second:
                yield (entry.first, entry.second), entry.allowed, frozenset([entry])
            else:
                yield (entry.second, entry.first), inverse(entry.allowed), frozenset([entry])

    times = clock_times_of(entries)
    for one, other in itertools.combinations(steps, 2):
        for place, (end, end_of_other) in enumerate(itertools.product(_ENDS, repeat=2)):
            time, time_of_other = times.get((one, end)), times.get((other, end_of_other))
            if time is not None and time_of_other is not None:
                comparison = (time.minute > time_of_other.minute) - (time.minute < time_of_other.minute)
                yield (one, other), relations_with(place, comparison), frozenset([time, time_of_other])


def _narrow(known: dict[tuple[int, int], _Known], one: int, via: int, other: int) -> _Known | None:
    old = known[one, other]
    first = known[min(one, via), max(one, via)]
    second = known[min(via, other), max(via, other)]
    through = compose(first.seen_from(one), second.seen_from(via))
    if not old.allowed & ~through:
        return None
    # What was known before is a reason only if it says more than the path does
    because = (first, second, old) if through & ~old.allowed else (first, second)
    entries = frozenset[Entry]().union(*(fact.entries for fact in because))
    return _Known(one, other, old.allowed & through, entries, via, because)


def _conflict(known: dict[tuple[int, int], _Known], end: _Known) -> Paths:
    reasons: list[Narrowing] = []
    seen: set[int] = set()

    def explain(fact: _Known) -> None:
        if id(fact) in seen:
            return
        seen.add(id(fact))
        for earlier in fact.because:
            explain(earlier)
        if fact.via is not None:
            reasons.append(Narrowing(fact.first, fact.via, fact.second, fact.allowed))

    explain(end)
    return Paths({pair: fact.allowed for pair, fact in known.items()}, end.entries, reasons)
