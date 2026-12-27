"""Measures how well a photo can be judged. Only numbers: policy.py decides what they mean.

Everything is measured where the photo shows something. A radiograph is mostly black and a scan mostly white, and both
are right."""

from dataclasses import dataclass

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.photo import WORKING_SIDE, Pixels, shrink

type _Numbers = NDArray[np.float32]

_TILE = 32
# A tile with less difference than this is background
_LEAST_DIFFERENCE = 3
# The photo is smoothed a little before the edges are measured, otherwise noise looks like sharpness
_SMOOTHING = 1.5
_MOST_BLUR = 20.0
_BLACK, _WHITE = 3, 252


@dataclass(frozen=True)
class Measures:
    # The share of the tiles that show something
    content: float
    # How far an edge is spread, in pixels of a photo with a longest side of 1024
    blur: float | None
    # The brightness, from 0 to 255, below which 5 % and 95 % of the content are
    shadow: int | None
    highlight: int | None
    # The shares of the whole photo without any detail
    black: float
    white: float


def measure(pixels: Pixels) -> Measures:
    small = shrink(pixels, WORKING_SIDE)
    grey = np.asarray(cv2.cvtColor(small, cv2.COLOR_BGR2GRAY), np.float32)
    black, white = (round(float(share), 4) for share in ((grey <= _BLACK).mean(), (grey >= _WHITE).mean()))
    if min(grey.shape) < _TILE:
        return Measures(0.0, None, None, None, black, white)

    smooth = _smooth(grey)
    shows_something = _tiles_of(smooth).std(axis=1) > _LEAST_DIFFERENCE
    content = round(float(shows_something.mean()), 4)
    if not shows_something.any():
        return Measures(content, None, None, None, black, white)
    shadow, highlight = np.percentile(_tiles_of(grey)[shows_something], (5, 95))
    blur = _blur_of(grey, smooth, shows_something) * WORKING_SIDE / max(grey.shape)
    return Measures(content, round(blur, 2), round(float(shadow)), round(float(highlight)), black, white)


def _blur_of(grey: _Numbers, smooth: _Numbers, shows_something: NDArray[np.bool_]) -> float:
    """For an edge spread by s pixels, the squares of the first and the second derivative differ by 2 * s * s."""
    first, second = _derivatives_of(smooth)
    noise = float(np.percentile(_tiles_of((grey - smooth) ** 2).mean(axis=1), 10)) / _NOISE_LEFT
    slopes = np.maximum(_tiles_of(first).mean(axis=1)[shows_something] - noise * _NOISE_IN_FIRST, 0)
    bends = _tiles_of(second).mean(axis=1)[shows_something] - noise * _NOISE_IN_SECOND
    bends = np.maximum(bends, slopes / (2 * _MOST_BLUR**2) + 1e-9)
    spread = slopes / (2 * bends) - _SMOOTHING**2
    return float(np.median(np.sqrt(np.maximum(spread, 0))))


def _smooth(numbers: _Numbers) -> _Numbers:
    return np.asarray(cv2.GaussianBlur(numbers, (0, 0), _SMOOTHING), np.float32)


def _derivatives_of(smooth: _Numbers) -> tuple[_Numbers, _Numbers]:
    """The squares of the first and of the second derivative."""
    across = np.asarray(cv2.Sobel(smooth, cv2.CV_32F, 1, 0, ksize=3, scale=1 / 8), np.float32)
    down = np.asarray(cv2.Sobel(smooth, cv2.CV_32F, 0, 1, ksize=3, scale=1 / 8), np.float32)
    second = np.asarray(cv2.Laplacian(smooth, cv2.CV_32F), np.float32)
    return across**2 + down**2, second**2


def _tiles_of(numbers: _Numbers) -> _Numbers:
    """One row for each square. The rest at the right and at the bottom is left out."""
    rows, columns = numbers.shape[0] // _TILE, numbers.shape[1] // _TILE
    squares = numbers[: rows * _TILE, : columns * _TILE].reshape(rows, _TILE, columns, _TILE)
    return squares.swapaxes(1, 2).reshape(-1, _TILE * _TILE)


def _shares_of_noise() -> tuple[float, float, float]:
    """How much of even noise is left after each step, measured with a single point."""
    point = np.zeros((41, 41), np.float32)
    point[20, 20] = 1
    smooth = _smooth(point)
    first, second = _derivatives_of(smooth)
    return float(((point - smooth) ** 2).sum()), float(first.sum()), float(second.sum())


_NOISE_LEFT, _NOISE_IN_FIRST, _NOISE_IN_SECOND = _shares_of_noise()
