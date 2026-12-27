"""The 13 relations between two spans of time (James F. Allen, "Maintaining knowledge about temporal intervals", 1983).

A list of relations is a number with one bit for each of them, so "one of these" is a union and "both" is a cut."""

import itertools
from collections.abc import Iterable, Sequence
from functools import cache, lru_cache

# In this order the relation from the other side is at the same place counted from the end
RELATIONS = (
    "before",
    "meets",
    "overlaps",
    "finished_by",
    "contains",
    "starts",
    "equals",
    "started_by",
    "during",
    "finishes",
    "overlapped_by",
    "met_by",
    "after",
)
ALL = (1 << len(RELATIONS)) - 1

# For every relation: is the start of the first span before (-1), at (0) or after (1) the start and the end of the
# second one, and then the same for the end of the first span
_ORDERS = {
    1 << place: order
    for place, order in enumerate(
        [
            (-1, -1, -1, -1),
            (-1, -1, 0, -1),
            (-1, -1, 1, -1),
            (-1, -1, 1, 0),
            (-1, -1, 1, 1),
            (0, -1, 1, -1),
            (0, -1, 1, 0),
            (0, -1, 1, 1),
            (1, -1, 1, -1),
            (1, -1, 1, 0),
            (1, -1, 1, 1),
            (1, 0, 1, 1),
            (1, 1, 1, 1),
        ]
    )
}
_BIT_OF_ORDER = {order: bit for bit, order in _ORDERS.items()}

# (earlier, later, gap): the later moment is at least so many minutes after the earlier one. The moments are the start
# and the end of the first span (0 and 1) and of the second one (2 and 3)
Limit = tuple[int, int, int]
Block = tuple[Limit, ...]


def mask_of(names: Iterable[str]) -> int:
    mask = 0
    for name in names:
        if name not in RELATIONS:
            raise ValueError(f"{name!r} is not a relation")
        mask |= 1 << RELATIONS.index(name)
    return mask


def names_of(mask: int) -> list[str]:
    return [name for place, name in enumerate(RELATIONS) if mask >> place & 1]


def _compare(one: int, other: int) -> int:
    return (one > other) - (one < other)


def relation_between(first: Sequence[int], second: Sequence[int]) -> int:
    (start, end), (other_start, other_end) = first, second
    return _BIT_OF_ORDER[
        _compare(start, other_start), _compare(start, other_end), _compare(end, other_start), _compare(end, other_end)
    ]


def relations_with(place: int, comparison: int) -> int:
    """All relations with this comparison of two ends. The places are those in the table above."""
    return sum(bit for bit, order in _ORDERS.items() if order[place] == comparison)


def inverse(mask: int) -> int:
    return int(f"{mask:013b}"[::-1], 2)


def _follow(one: int, other: int) -> set[int]:
    """What is known about a and c when a is compared with b, and b with c."""
    if one == 0 or other == 0 or one == other:
        return {one or other}
    return {-1, 0, 1}


@cache
def _compose_two(first: int, second: int) -> int:
    (ss, se, es, ee), (after_s, after_e) = _ORDERS[first], (_ORDERS[second][:2], _ORDERS[second][2:])
    possible = [
        _follow(to_start, after_s[place]) & _follow(to_end, after_e[place])
        for to_start, to_end in ((ss, se), (es, ee))
        for place in (0, 1)
    ]
    return sum(bit for bit, order in _ORDERS.items() if all(map(set.__contains__, possible, order)))


@lru_cache(maxsize=65_536)
def compose(first: int, second: int) -> int:
    """What can be true between a and c when a is `first` to b, and b is `second` to c."""
    if first == ALL and second == ALL:
        return ALL
    seconds = [bit for bit in _ORDERS if second & bit]
    found = 0
    for bit in _ORDERS:
        if first & bit:
            for other in seconds:
                found |= _compose_two(bit, other)
    return found


@lru_cache(maxsize=1)
def _all_blocks() -> dict[int, Block]:
    """Lists of relations that a few limits describe together, such as before or meets: "ends until the start of"."""
    ends = ((0, 2), (0, 3), (1, 2), (1, 3))
    blocks: dict[int, Block] = {}
    for allowed in itertools.product([{-1, 0, 1}, {-1, 0}, {0, 1}, {-1}, {0}, {1}], repeat=4):
        mask = sum(bit for bit, order in _ORDERS.items() if all(map(set.__contains__, allowed, order)))
        limits: list[Limit] = []
        for (one, other), comparisons in zip(ends, allowed, strict=True):
            if 1 not in comparisons:
                limits.append((one, other, 0 if 0 in comparisons else 1))
            if -1 not in comparisons:
                limits.append((other, one, 0 if 0 in comparisons else 1))
        if mask and (mask not in blocks or len(limits) < len(blocks[mask])):
            blocks[mask] = tuple(limits)
    return blocks


@lru_cache(maxsize=ALL + 1)
def blocks_of(mask: int) -> tuple[Block, ...]:
    """The same list as few blocks. A search then has two ways to go for "not at the same time", and not four."""
    fitting = sorted((block for block in _all_blocks() if not block & ~mask), key=lambda block: -block.bit_count())
    chosen = []
    missing = mask
    for block in fitting:
        if block & missing:
            chosen.append(_all_blocks()[block])
            missing &= ~block
    return tuple(chosen)
