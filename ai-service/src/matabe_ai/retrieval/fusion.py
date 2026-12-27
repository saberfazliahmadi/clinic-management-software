"""Reciprocal rank fusion: only the places in the lists count, because their scores can not be compared."""

from collections.abc import Sequence

# The usual value. A larger one makes the first places less special
RRF_K = 60


def reciprocal_rank_fusion(lists: Sequence[Sequence[int]]) -> list[tuple[int, float]]:
    scores: dict[int, float] = {}
    for places in lists:
        for rank, place in enumerate(places, start=1):
            scores[place] = scores.get(place, 0) + 1 / (RRF_K + rank)
    return sorted(scores.items(), key=lambda entry: (-entry[1], entry[0]))
