"""Draws the pictures that the shape model learns from: one simple shape, or none, on a calm background.

Every picture is invented by a random number generator. None is a photo, and none comes from a clinic. The same seed
gives the same picture, so the training, the limit and the measurement can use different seeds on purpose."""

from dataclasses import dataclass

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.network import SHAPES, Shape
from matabe_ai.vision.photo import Pixels

type _Numbers = NDArray[np.float32]
type _Box = tuple[int, int, int, int]

# Each use has its own seeds, so that no picture of the measurement was in the training
SEEDS_FOR_TRAINING = 0
SEEDS_FOR_LIMIT = 1_000_000
SEEDS_FOR_MEASUREMENT = 2_000_000

_SHORTEST_SIDE, _LONGEST_SIDE = 320, 900


@dataclass(frozen=True)
class Example:
    pixels: Pixels
    shape: Shape
    # Left, top, width and height of the shape
    box: _Box | None


def draw(shape: Shape, seed: int) -> Example:
    random = np.random.default_rng([seed, SHAPES.index(shape)])
    width, height = (int(side) for side in random.integers(_SHORTEST_SIDE, _LONGEST_SIDE, 2))
    background = random.uniform(70, 225, 3).astype(np.float32) * 0.4 + np.float32(random.uniform(70, 225)) * 0.6
    pixels = np.empty((height, width, 3), np.float32)
    pixels[:] = background
    ink = _ink_of(shape, width, height, random)
    box = None
    if ink is not None:
        pixels += (_other_color(background, random) - pixels) * ink[:, :, None]
        left, top, box_width, box_height = cv2.boundingRect((ink > 0.5).astype(np.uint8))
        box = (int(left), int(top), int(box_width), int(box_height))
    pixels *= _light(width, height, random)
    pixels += _grain(width, height, random)
    finished: Pixels = np.clip(pixels, 0, 255).astype(np.uint8)
    return Example(finished, shape, box)


def _ink_of(shape: Shape, width: int, height: int, random: np.random.Generator) -> _Numbers | None:
    """Where the shape is, from 0 to 1, with a soft edge."""
    if shape == "plain":
        return None
    ink = np.zeros((height, width), np.uint8)
    side = min(width, height)
    if shape == "line":
        _draw_line(ink, side, random)
    else:
        radius = side * random.uniform(0.07, 0.3)
        axes = (round(radius), round(radius * random.uniform(0.7, 1)))
        x, y = (int(random.integers(axes[0] + 8, whole - axes[0] - 8)) for whole in (width, height))
        thickness = -1 if shape == "round_spot" else max(3, round(axes[1] * random.uniform(0.15, 0.4)))
        # The line of a ring is drawn half outside of its radius
        inner = axes if thickness < 0 else (axes[0] - thickness // 2, axes[1] - thickness // 2)
        cv2.ellipse(ink, (x, y), inner, float(random.uniform(0, 180)), 0, 360, 255, thickness, cv2.LINE_AA)
    softness = float(random.uniform(0.4, 1.8))
    return np.asarray(cv2.GaussianBlur(ink, (0, 0), softness), np.float32) / 255


def _draw_line(ink: NDArray[np.uint8], side: int, random: np.random.Generator) -> None:
    """A little bent, as if drawn by hand."""
    height, width = ink.shape
    half = side * random.uniform(0.12, 0.42)
    angle = random.uniform(0, np.pi)
    across, down = half * np.cos(angle), half * np.sin(angle)
    x = random.uniform(abs(across) + 8, width - abs(across) - 8)
    y = random.uniform(abs(down) + 8, height - abs(down) - 8)
    bend = random.uniform(-0.12, 0.12) * half
    steps = np.linspace(-1, 1, 24)
    points = np.stack(
        [
            x + across * steps - bend * np.sin(angle) * (1 - steps**2),
            y + down * steps + bend * np.cos(angle) * (1 - steps**2),
        ],
        axis=1,
    )
    thickness = max(3, round(half * random.uniform(0.04, 0.16)))
    cv2.polylines(ink, [np.round(points).astype(np.int32)], False, 255, thickness, cv2.LINE_AA)


def _other_color(background: _Numbers, random: np.random.Generator) -> _Numbers:
    """Clearly darker or brighter than the background, with a little tint."""
    middle = float(background.mean())
    is_darker = middle > 175 or (middle > 105 and random.random() < 0.6)
    strength = random.uniform(0.35, 0.75)
    color = background * (1 - strength) if is_darker else background + (255 - background) * strength
    return np.clip(color + random.uniform(-15, 15, 3), 0, 255).astype(np.float32)


def _light(width: int, height: int, random: np.random.Generator) -> _Numbers:
    """Brighter on one side."""
    strength, angle = random.uniform(0, 0.12), random.uniform(0, 2 * np.pi)
    across, down = np.meshgrid(np.linspace(-1, 1, width), np.linspace(-1, 1, height))
    light = 1 + strength * (np.cos(angle) * across + np.sin(angle) * down)
    return np.asarray(light[:, :, None], np.float32)


def _grain(width: int, height: int, random: np.random.Generator) -> _Numbers:
    """The noise of a camera, and sometimes a rough surface."""
    grain = random.normal(0, random.uniform(0.5, 4), (height, width, 3)).astype(np.float32)
    if random.random() < 0.5:
        size = float(random.uniform(0.8, 2.5))
        surface = cv2.GaussianBlur(random.normal(0, 1, (height, width)).astype(np.float32), (0, 0), size)
        grain += np.asarray(surface, np.float32)[:, :, None] * np.float32(random.uniform(3, 9) / surface.std())
    return grain
