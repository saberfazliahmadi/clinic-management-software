"""Finds the part of a photo that stands out from a calm background.

It knows nothing about bodies or diseases. If the background is not calm it does not guess and gives the whole frame."""

from dataclasses import dataclass
from typing import Literal

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.photo import WORKING_SIDE, Pixels, shrink

type _Numbers = NDArray[np.float32]
# The first column and row, and the first ones behind the box
type _Edges = tuple[int, int, int, int]

Method = Literal["stands_out", "border_trimmed", "full_frame"]

# Many vision models cut a picture into squares of about this size, after they made it smaller. Others count differently
PATCH_SIDE = 28
TOKEN_SIDE = 1568

_CALM = 8.0
_LEAST_DIFFERENCE = 15.0
_SMALLEST_PART = 0.0005
_SHARE_OF_LARGEST = 0.25
_PADDING = 0.02
# A part that fills nearly everything says nothing
_NEARLY_ALL = 0.95


@dataclass(frozen=True)
class Region:
    method: Method
    left: int
    top: int
    width: int
    height: int
    frame_tokens: int
    region_tokens: int
    # Of 1000 tokens
    saved_permille: int


def find_region(pixels: Pixels) -> tuple[Region, bool]:
    """Also says if the part touches the edge of the photo, because then a piece of it can be missing."""
    small = shrink(pixels, WORKING_SIDE)
    height, width = small.shape[:2]
    lab = np.asarray(cv2.GaussianBlur(cv2.cvtColor(small, cv2.COLOR_BGR2LAB), (0, 0), 1.5), np.float32)
    method: Method = "stands_out"
    found = _part_that_stands_out(lab)
    is_at_edge = found is not None and (found[0] == 0 or found[1] == 0 or found[2] == width or found[3] == height)
    if found is not None:
        padding = round(_PADDING * max(width, height))
        left, top, right, bottom = found
        found = (
            max(0, left - padding),
            max(0, top - padding),
            min(width, right + padding),
            min(height, bottom + padding),
        )
    else:
        method, found = "border_trimmed", _without_border(lab)
    if (found[2] - found[0]) * (found[3] - found[1]) > _NEARLY_ALL * width * height:
        method, found, is_at_edge = "full_frame", (0, 0, width, height), False
    return _in_the_photo(method, found, (width, height), (pixels.shape[1], pixels.shape[0])), is_at_edge


def estimate_tokens(frame: tuple[int, int], region: tuple[int, int]) -> tuple[int, int, int]:
    """In whole numbers, because Laravel calculates the same. Both parts keep the scale of the whole frame."""
    longest = max(*frame, TOKEN_SIDE)

    def tokens_of(size: tuple[int, int]) -> int:
        across, down = (-(-side * TOKEN_SIDE // (longest * PATCH_SIDE)) for side in size)
        return across * down

    all_tokens, tokens = tokens_of(frame), tokens_of(region)
    return all_tokens, tokens, (all_tokens - tokens) * 1000 // all_tokens


def _part_that_stands_out(lab: _Numbers) -> _Edges | None:
    height, width = lab.shape[:2]
    difference, unrest = _difference_from_background(lab)
    if unrest > _CALM:
        return None
    mask = (difference > max(_LEAST_DIFFERENCE, 4 * unrest)).astype(np.uint8)
    mask = np.asarray(cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((15, 15), np.uint8)), np.uint8)
    _, _, parts, _ = cv2.connectedComponentsWithStats(mask)
    # The first one is the background
    parts = parts[1:]
    if len(parts) == 0 or parts[:, cv2.CC_STAT_AREA].max() < _SMALLEST_PART * width * height:
        return None
    # Small signs in a corner do not belong to it
    parts = parts[parts[:, cv2.CC_STAT_AREA] >= _SHARE_OF_LARGEST * parts[:, cv2.CC_STAT_AREA].max()]
    left, top = parts[:, cv2.CC_STAT_LEFT], parts[:, cv2.CC_STAT_TOP]
    right, bottom = left + parts[:, cv2.CC_STAT_WIDTH], top + parts[:, cv2.CC_STAT_HEIGHT]
    return int(left.min()), int(top.min()), int(right.max()), int(bottom.max())


def _difference_from_background(lab: _Numbers) -> tuple[_Numbers, float]:
    """The background is the plane through the pixels along the four edges, so light from one side does not matter."""
    height, width = lab.shape[:2]
    across, down = np.meshgrid(np.linspace(-1, 1, width), np.linspace(-1, 1, height))
    planes = np.stack([np.ones_like(across), across, down], axis=-1).astype(np.float32)
    strip = max(2, round(0.02 * max(width, height)))
    is_edge = np.ones((height, width), np.bool_)
    is_edge[strip:-strip, strip:-strip] = False
    is_used = is_edge
    for _ in range(3):
        # A part that touches the edge must not pull the plane, so the pixels far from it are left out in the next round
        plane, *_ = np.linalg.lstsq(planes[is_used], lab[is_used], rcond=None)
        difference = np.abs(lab - planes @ plane).max(axis=-1)
        is_used = is_edge & (difference <= np.percentile(difference[is_edge], 75))
    return np.asarray(difference, np.float32), float(np.percentile(difference[is_edge], 75))


def _without_border(lab: _Numbers) -> _Edges:
    """Cuts off rows and columns of one color at the four sides."""
    left, right = _ends_of(lab)
    top, bottom = _ends_of(lab.swapaxes(0, 1))
    return left, top, right, bottom


def _ends_of(lab: _Numbers) -> tuple[int, int]:
    is_plain = (lab.max(axis=0) - lab.min(axis=0)).max(axis=-1) <= _CALM
    middle = np.median(lab, axis=0)

    def plain_columns(columns: NDArray[np.intp]) -> int:
        is_same = is_plain[columns] & (np.abs(middle[columns] - middle[columns[0]]).max(axis=-1) <= _CALM)
        return len(columns) if is_same.all() else int(np.argmin(is_same))

    columns = np.arange(lab.shape[1])
    first = plain_columns(columns)
    return (0, len(columns)) if first == len(columns) else (first, len(columns) - plain_columns(columns[::-1]))


def _in_the_photo(method: Method, found: _Edges, small: tuple[int, int], photo: tuple[int, int]) -> Region:
    left, top = (edge * large // side for edge, large, side in zip(found[:2], photo, small, strict=True))
    # Rounded up, so that nothing of the part is lost
    right, bottom = (-(-edge * large // side) for edge, large, side in zip(found[2:], photo, small, strict=True))
    width, height = right - left, bottom - top
    return Region(method, left, top, width, height, *estimate_tokens(photo, (width, height)))
