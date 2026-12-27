"""Looks for one real schedule in whole minutes. It goes through all ways the entries leave open, so when it finds
nothing there is no such schedule.

Every way is a set of limits like "at least 30 minutes later", which either contradict each other or have a solution."""

import itertools
from collections.abc import Iterable, Sequence
from dataclasses import dataclass

from matabe_ai.reasoning.findings import VerificationError
from matabe_ai.temporal.allen import ALL, Block, blocks_of, inverse, relation_between
from matabe_ai.temporal.entries import ClockTime, Entry, MinimumLength, Relation

Schedule = dict[int, tuple[int, int]]

# For a step without a length, because a visit of one minute looks like a mistake
EXAMPLE_MINUTES = 15
# More than all limits together
_NEVER = 10**9
_MIDNIGHT = 0


class BudgetUsedUpError(Exception):
    """There are too many ways to try all of them."""


@dataclass
class Budget:
    """Counts limits and not seconds, so the same request has the same answer on every computer."""

    left: int

    def spend(self) -> None:
        if self.left <= 0:
            raise BudgetUsedUpError
        self.left -= 1


@dataclass(frozen=True, slots=True)
class LongestLength:
    """Only for the question if a step could be shorter. A clinic has no such entry."""

    step: int
    minutes: int


class _Limits:
    """The largest possible number of minutes from every moment to every other one, always complete."""

    def __init__(self, rows: list[list[int]]) -> None:
        self._rows = rows

    @classmethod
    def without_any(cls, moments: int) -> "_Limits":
        return cls([[0 if one == other else _NEVER for other in range(moments)] for one in range(moments)])

    def copy(self) -> "_Limits":
        return _Limits([row[:] for row in self._rows])

    def allows(self, earlier: int, later: int, gap: int) -> bool:
        return self._rows[earlier][later] >= gap

    def ensures(self, earlier: int, later: int, gap: int) -> bool:
        return self._rows[later][earlier] <= -gap

    def add(self, earlier: int, later: int, gap: int, budget: Budget) -> bool:
        """The later moment is at least `gap` minutes after the earlier one. Says if this is possible."""
        budget.spend()
        rows = self._rows
        if rows[earlier][later] < gap:
            return False
        if self.ensures(earlier, later, gap):
            return True
        from_earlier = rows[earlier]
        for row in rows:
            if row[later] < _NEVER:
                through = row[later] - gap
                for moment, distance in enumerate(from_earlier):
                    if distance < _NEVER and through + distance < row[moment]:
                        row[moment] = through + distance
        return True

    def earliest(self, moment: int) -> int | None:
        distance = self._rows[moment][_MIDNIGHT]
        return None if distance == _NEVER else -distance

    def latest(self, moment: int) -> int | None:
        distance = self._rows[_MIDNIGHT][moment]
        return None if distance == _NEVER else distance


def find_schedule(steps: Iterable[int], entries: Sequence[Entry | LongestLength], budget: Budget) -> Schedule | None:
    steps = sorted(steps)
    start = {step: 1 + 2 * place for place, step in enumerate(steps)}
    limits = _Limits.without_any(1 + 2 * len(steps))
    if not all(limits.add(*limit, budget) for limit in _fixed_limits(start, entries)):
        return None

    choices = _choices(start, entries)
    solution = None if choices is None else _search(limits, choices, budget)
    if solution is None:
        return None
    schedule = _place(solution, start, budget)
    if not fits(schedule, entries):
        raise VerificationError
    return schedule


def _fixed_limits(start: dict[int, int], entries: Sequence[Entry | LongestLength]) -> Iterable[tuple[int, int, int]]:
    for moment in start.values():
        yield moment, moment + 1, 1
    for entry in entries:
        if isinstance(entry, ClockTime):
            moment = start[entry.step] + (entry.end == "ends_at")
            yield _MIDNIGHT, moment, entry.minute
            yield moment, _MIDNIGHT, -entry.minute
        elif isinstance(entry, MinimumLength):
            yield start[entry.step], start[entry.step] + 1, entry.minutes
        elif isinstance(entry, LongestLength):
            yield start[entry.step] + 1, start[entry.step], -entry.minutes


def _choices(start: dict[int, int], entries: Sequence[Entry | LongestLength]) -> list[tuple[Block, ...]] | None:
    """For every two steps with an entry the blocks of limits, one of which has to be true."""
    allowed: dict[tuple[int, int], int] = {}
    for entry in entries:
        if isinstance(entry, Relation):
            pair, mask = (entry.first, entry.second), entry.allowed
            if entry.first > entry.second:
                pair, mask = (entry.second, entry.first), inverse(mask)
            allowed[pair] = allowed.get(pair, ALL) & mask
    if not all(allowed.values()):
        return None

    choices = []
    for (first, second), mask in allowed.items():
        moments = (start[first], start[first] + 1, start[second], start[second] + 1)
        choices.append(
            tuple(
                tuple((moments[earlier], moments[later], gap) for earlier, later, gap in block)
                for block in blocks_of(mask)
            )
        )
    return choices


def _search(limits: _Limits, choices: list[tuple[Block, ...]], budget: Budget) -> _Limits | None:
    # Nothing is left to choose when one of the blocks is true anyway. Blocks that are impossible already are not tried,
    # and the choice with the fewest ways comes first
    open_choices = [
        tuple(block for block in blocks if all(limits.allows(*limit) for limit in block))
        for blocks in choices
        if not any(all(limits.ensures(*limit) for limit in block) for block in blocks)
    ]
    if not open_choices:
        return limits
    place = min(range(len(open_choices)), key=lambda number: len(open_choices[number]))
    others = open_choices[:place] + open_choices[place + 1 :]
    for block in open_choices[place]:
        narrower = limits.copy()
        if all(narrower.add(*limit, budget) for limit in block):
            solution = _search(narrower, others, budget)
            if solution is not None:
                return solution
    return None


def _place(limits: _Limits, start: dict[int, int], budget: Budget) -> Schedule:
    """Complete limits can be filled one moment after the other without going back."""
    limits = limits.copy()
    for moment in start.values():
        if limits.allows(moment, moment + 1, EXAMPLE_MINUTES):
            limits.add(moment, moment + 1, EXAMPLE_MINUTES, budget)

    schedule = {}
    known = [time for moment in start.values() if (time := limits.earliest(moment)) is not None]
    anchor = known[0] if known else 0
    for step, moment in start.items():
        times = []
        for place in (moment, moment + 1):
            earliest, latest = limits.earliest(place), limits.latest(place)
            time = earliest if earliest is not None else latest if latest is not None else anchor
            limits.add(_MIDNIGHT, place, time, budget)
            limits.add(place, _MIDNIGHT, -time, budget)
            times.append(time)
        schedule[step] = (times[0], times[1])
    return schedule


def fits(schedule: Schedule, entries: Sequence[Entry | LongestLength]) -> bool:
    """Reads only the finished times, so a mistake of the search can not hide here."""
    steps = itertools.chain.from_iterable(
        (entry.first, entry.second) if isinstance(entry, Relation) else (entry.step,) for entry in entries
    )
    if not all(step in schedule for step in steps) or any(end <= start for start, end in schedule.values()):
        return False
    for entry in entries:
        match entry:
            case Relation():
                if not relation_between(schedule[entry.first], schedule[entry.second]) & entry.allowed:
                    return False
            case ClockTime():
                if schedule[entry.step][entry.end == "ends_at"] != entry.minute:
                    return False
            case MinimumLength():
                if schedule[entry.step][1] - schedule[entry.step][0] < entry.minutes:
                    return False
            case LongestLength():
                if schedule[entry.step][1] - schedule[entry.step][0] > entry.minutes:
                    return False
    return True
