"""Similar photos: only the numbers that came with the request are compared, and nothing is kept."""

import hashlib
from typing import Any

import numpy as np
import pytest

from conftest import read_contract
from matabe_ai.vision import network, similar

CONTRACT = read_contract("photo_v1.json")["similar"]


def packed(numbers: list[int]) -> bytes:
    """The contract leaves out the zeros at the end."""
    return np.array(numbers + [0] * (CONTRACT["numbers"] - len(numbers)), np.int8).tobytes()


def test_the_limits_are_those_of_the_contract() -> None:
    assert (CONTRACT["numbers"], CONTRACT["strongest"]) == (similar.NUMBERS, similar.STRONGEST)
    assert (CONTRACT["max_candidates"], CONTRACT["most_shown"]) == (similar.MAX_CANDIDATES, similar.MOST_SHOWN)
    assert CONTRACT["least_permille"] == similar.LEAST_PERMILLE
    assert similar.NUMBERS == network.FEATURES


@pytest.mark.parametrize("example", CONTRACT["examples"], ids=lambda example: example["why"])
def test_the_examples_of_the_contract(example: dict[str, Any]) -> None:
    candidates = {photo: packed(numbers) for photo, numbers in example["candidates"]}

    found = similar.most_similar(packed(example["embedding"]), candidates)

    assert found == [tuple(pair) for pair in example["similar"]]


def test_the_order_of_the_candidates_does_not_matter() -> None:
    random = np.random.default_rng(1)
    middle = random.normal(size=128).astype(np.float32)
    others = random.normal(scale=0.6, size=(60, 128)).astype(np.float32)
    photos = {number: similar.packed(middle + other) for number, other in enumerate(others, 1)}
    question = similar.packed(middle)

    found = similar.most_similar(question, photos)

    assert len(found) == similar.MOST_SHOWN
    assert found == similar.most_similar(question, dict(reversed(photos.items())))
    assert [share for _, share in found] == sorted((share for _, share in found), reverse=True)


def test_the_small_numbers_say_the_same_as_the_large_ones() -> None:
    random = np.random.default_rng(2)
    for _ in range(50):
        first, second = random.normal(size=(2, 128)).astype(np.float32)
        second = first + second * np.float32(random.uniform(0, 1.5))
        exact = float(first @ second / np.linalg.norm(first) / np.linalg.norm(second))

        found = similar.most_similar(similar.packed(first), {1: similar.packed(second)})

        if exact > 0.51:
            assert found[0][1] / 1000 == pytest.approx(exact, abs=0.01)


def test_the_packed_numbers_are_small_and_use_the_whole_range() -> None:
    content = similar.packed(np.linspace(-0.2, 0.1, 128, dtype=np.float32))

    assert similar.is_packed(content)
    assert np.frombuffer(content, np.int8)[[0, -1]].tolist() == [-127, 64]


@pytest.mark.parametrize(
    "content",
    [b"", packed([127])[:-1], packed([127]) + b"\0", packed([]), packed([126]), packed([127, -128])],
    ids=["empty", "too short", "too long", "only zeros", "not the whole range", "a number that is never written"],
)
def test_other_bytes_are_no_numbers_of_a_photo(content: bytes) -> None:
    assert not similar.is_packed(content)


def test_new_weights_need_a_new_name() -> None:
    """The application compares only photos with the same name of the model. Numbers of other weights mean something
    else, so whoever changes the weights has to change the name, this line and the model card."""
    checksum = hashlib.sha256(network.WEIGHTS.read_bytes()).hexdigest()

    assert (network.VERSION, checksum) == (
        "shapes-v1",
        "ca780668e46dcf27a3f3be816f8a8ec61c035fca5f414586ea1438bf1bded81f",
    )
    assert checksum in (network.WEIGHTS.parent / "training" / "MODEL_CARD.md").read_text(encoding="utf-8")
