"""The invented pictures that the shape model learns from, and the part of a photo that it gets to see."""

from typing import Any

import numpy as np
import pytest

from conftest import read_contract
from matabe_ai.vision import roi
from matabe_ai.vision.network import SHAPES, VIEW_SIDE, Shape, view_of
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.training.shapes import draw

CONTRACT = read_contract("photo_v1.json")
WITH_A_SHAPE: list[Shape] = ["round_spot", "line", "ring"]


def color_at(pixels: Pixels, x: int, y: int) -> np.ndarray:
    # The middle value of some pixels, because the pictures are rough
    return np.median(pixels[max(0, y - 4) : y + 5, max(0, x - 4) : x + 5].reshape(-1, 3), axis=0)


def test_the_names_are_neutral_and_those_of_the_contract() -> None:
    assert list(SHAPES) == CONTRACT["shapes"] == ["plain", "round_spot", "line", "ring"]


@pytest.mark.parametrize("shape", SHAPES)
def test_the_same_seed_gives_the_same_picture(shape: Shape) -> None:
    first, again, other = draw(shape, 1), draw(shape, 1), draw(shape, 2)

    assert first.shape == shape
    assert np.array_equal(first.pixels, again.pixels)
    assert first.pixels.shape != other.pixels.shape or not np.array_equal(first.pixels, other.pixels)


@pytest.mark.parametrize("seed", range(20))
@pytest.mark.parametrize("shape", WITH_A_SHAPE)
def test_the_box_is_around_the_shape(shape: Shape, seed: int) -> None:
    example = draw(shape, seed)
    height, width = example.pixels.shape[:2]
    assert example.box is not None
    left, top, box_width, box_height = example.box

    assert left >= 0
    assert top >= 0
    assert left + box_width <= width
    assert top + box_height <= height
    # The largest difference from the color in the corners of the box is inside
    part = example.pixels[top : top + box_height, left : left + box_width].astype(int)
    assert np.abs(part - np.median(example.pixels.reshape(-1, 3), axis=0)).max() > 25


@pytest.mark.parametrize("seed", range(20))
def test_only_the_ring_is_empty_in_the_middle(seed: int) -> None:
    difference = {}
    for shape in ("round_spot", "ring"):
        example = draw(shape, seed)
        assert example.box is not None
        left, top, width, height = example.box
        middle = color_at(example.pixels, left + width // 2, top + height // 2)
        outside = color_at(example.pixels, max(2, left - 6), top + height // 2)
        difference[shape] = np.abs(middle - outside).max()

    assert difference["round_spot"] > 15
    assert difference["ring"] < 15


def test_a_plain_picture_has_no_box() -> None:
    assert draw("plain", 1).box is None


@pytest.mark.parametrize("case", CONTRACT["sections"])
def test_the_model_sees_the_part_with_a_little_around_it(case: dict[str, Any]) -> None:
    left, top, width, height = case["region"]
    region = roi.Region(case["method"], left, top, width, height, 1, 1, 0)

    assert roi.section_of(region, *case["photo"]) == tuple(case["section"])


@pytest.mark.parametrize("size", [(60, 40), (128, 128), (3000, 200)])
def test_the_view_has_always_the_same_size(size: tuple[int, int]) -> None:
    pixels = np.zeros((size[1] + 20, size[0] + 20, 3), np.uint8)
    pixels[10:-10, 10:-10] = (10, 100, 200)

    view = view_of(pixels, (10, 10, *size))

    assert view.shape == (VIEW_SIDE, VIEW_SIDE, 3)
    assert view.dtype == np.uint8
    # Only the section
    assert (view == (10, 100, 200)).all()
