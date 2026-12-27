"""Measures of a ranked list. A list has no passage twice."""

import json
from collections.abc import Collection, Mapping, Sequence
from pathlib import Path


class Measured(dict[str, float]):
    """The numbers of a gate, and with them how many of how many cases are behind some of them."""

    def __init__(self, values: Mapping[str, float], counts: Mapping[str, Mapping[str, tuple[int, int]]]) -> None:
        super().__init__(values)
        self.counts = counts

    def write(self, file: Path) -> None:
        file.parent.mkdir(parents=True, exist_ok=True)
        content = json.dumps({"values": self, "counts": self.counts}, indent=2)
        file.write_text(content + "\n", "utf-8", newline="\n")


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
