"""Finds the photos that are most similar for the shape model, only among those that came with the same request.

Nothing is kept here. The application saves the numbers of its photos, sends only those of one clinic, and works out
the result again. So everything after the packing is done with whole numbers or in a way that gives the same result in
PHP. Similar means: similar for a model that knows four invented shapes. It says nothing about a disease."""

from collections.abc import Mapping

import numpy as np

from matabe_ai.vision.network import Numbers

# One byte for each number, from -127 to 127
NUMBERS = 128
STRONGEST = 127
# The newest photos of a clinic. More would not fit into one request beside the largest photo
MAX_CANDIDATES = 2_000
MOST_SHOWN = 5
# Chosen with drawings that are not in the measurement: two different shapes never came above 450
LEAST_PERMILLE = 500


def packed(embedding: Numbers) -> bytes:
    """The strongest number becomes 127. The length does not matter, because only directions are compared."""
    numbers = np.rint(embedding / np.abs(embedding).max() * STRONGEST).astype(np.int8)
    return bytes(numbers.tobytes())


def is_packed(content: bytes) -> bool:
    numbers = np.frombuffer(content, np.int8).astype(np.int64)
    return numbers.size == NUMBERS and int(np.abs(numbers).max()) == STRONGEST


def most_similar(embedding: bytes, candidates: Mapping[int, bytes]) -> list[tuple[int, int]]:
    """The ids of the photos and how similar they are, at most 1000. The newest comes first if two are the same."""
    if not candidates:
        return []
    own = np.frombuffer(embedding, np.int8).astype(np.int64)
    others = np.frombuffer(b"".join(candidates.values()), np.int8).astype(np.int64).reshape(-1, NUMBERS)
    lengths = np.sqrt((others * others).sum(axis=1) * (own @ own))
    shares = np.floor(1000 * (others @ own) / lengths).astype(np.int64)
    pairs = [(photo, int(share)) for photo, share in zip(candidates, shares, strict=True) if share >= LEAST_PERMILLE]
    return sorted(pairs, key=lambda pair: (-pair[1], -pair[0]))[:MOST_SHOWN]
