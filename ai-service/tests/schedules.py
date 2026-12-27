"""Small helpers of the tests about schedules: a second and very simple way to find out what is possible."""

import itertools
from collections.abc import Iterable, Sequence
from functools import lru_cache

from matabe_ai.temporal.allen import RELATIONS, inverse, mask_of, relation_between
from matabe_ai.temporal.entries import ClockTime, Entry, Relation

SHORT = {
    "b": "before",
    "m": "meets",
    "o": "overlaps",
    "fi": "finished_by",
    "di": "contains",
    "s": "starts",
    "eq": "equals",
    "si": "started_by",
    "d": "during",
    "f": "finishes",
    "oi": "overlapped_by",
    "mi": "met_by",
    "bi": "after",
}

# Found with 1,806 random networks: every three of its spans fit together, but all five do not
PASSES_PATHS_BUT_IMPOSSIBLE = {
    (0, 1): "fi d",
    (0, 2): "b bi m f di",
    (0, 3): "b bi m si f",
    (0, 4): "m s si fi di",
    (1, 2): "b mi d oi eq",
    (1, 3): "mi d oi",
    (1, 4): "d di",
    (2, 3): "bi fi di o",
    (2, 4): "m fi d di eq",
    (3, 4): "mi si d o",
}


def network(relations: dict[tuple[int, int], str]) -> list[Relation]:
    """Steps from 0 become steps from 1, as in a request."""
    return [
        Relation(number, first + 1, second + 1, mask_of(SHORT[name] for name in names.split()))
        for number, ((first, second), names) in enumerate(relations.items(), start=1)
    ]


def steps_of(entries: Iterable[Entry]) -> list[int]:
    steps: set[int] = set()
    for entry in entries:
        steps |= {entry.first, entry.second} if isinstance(entry, Relation) else {entry.step}
    return sorted(steps)


Span = tuple[int, int]


@lru_cache(maxsize=8)
def _table(moments: range) -> tuple[list[Span], dict[int, list[int]]]:
    """For every relation and every first span: the second spans that fit, as a number with one bit for each of them."""
    spans = list(itertools.combinations(moments, 2))
    fitting = {1 << place: [0] * len(spans) for place in range(len(RELATIONS))}
    for (row, first), (column, second) in itertools.product(enumerate(spans), repeat=2):
        fitting[relation_between(first, second)][row] |= 1 << column
    return spans, fitting


def is_possible(entries: Sequence[Entry], moments: range) -> bool:
    """Tries every span of every step."""
    spans, fitting = _table(moments)
    left = dict.fromkeys(steps_of(entries), (1 << len(spans)) - 1)
    relations: list[tuple[int, int, int]] = []
    for entry in entries:
        if isinstance(entry, Relation):
            relations.append((entry.first, entry.second, entry.allowed))
            relations.append((entry.second, entry.first, inverse(entry.allowed)))
        elif isinstance(entry, ClockTime):
            place = 0 if entry.end == "starts_at" else 1
            left[entry.step] &= sum(1 << number for number, span in enumerate(spans) if span[place] == entry.minute)
        else:
            left[entry.step] &= sum(
                1 << number for number, (start, end) in enumerate(spans) if end - start >= entry.minutes
            )

    def place_next(left: dict[int, int]) -> bool:
        if not left:
            return True
        step = min(left)
        for number in range(len(spans)):
            if left[step] >> number & 1:
                others = {other: spans_left for other, spans_left in left.items() if other != step}
                for first, second, allowed in relations:
                    if first == step and second in others:
                        others[second] &= sum(rows[number] for relation, rows in fitting.items() if relation & allowed)
                if all(others.values()) and place_next(others):
                    return True
        return False

    return place_next(left)
