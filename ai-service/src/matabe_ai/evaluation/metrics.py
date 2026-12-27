"""Measures of a ranked list. A list has no passage twice."""

from collections.abc import Collection, Sequence


def hit_at[T](ranked: Sequence[T], relevant: Collection[T], k: int) -> int:
    """1 if one of the first k passages answers the question."""
    if k < 1 or not relevant:
        raise ValueError("a hit needs a relevant passage and at least one place")
    return int(any(passage in relevant for passage in ranked[:k]))


def reciprocal_rank[T](ranked: Sequence[T], relevant: Collection[T]) -> float:
    """1 for the first place, 1/2 for the second, 0 if no passage answers the question."""
    return next((1 / rank for rank, passage in enumerate(ranked, start=1) if passage in relevant), 0)


def mean(values: Sequence[float]) -> float:
    if not values:
        raise ValueError("a mean needs values")
    return sum(values) / len(values)
