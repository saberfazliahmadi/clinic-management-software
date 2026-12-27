"""Draws the invented photos that measure the photo check: good ones, bad ones, and pictures that the shape model
never learned.

They show shapes and no patients. Some of them look a little like a radiograph, a scan or an ultrasound picture, but
nobody should take them for one."""

from collections.abc import Callable
from dataclasses import dataclass

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.photo import Pixels

type Box = tuple[int, int, int, int]


@dataclass(frozen=True)
class Drawing:
    pixels: Pixels
    # Left, top, width and height of the part that stands out
    box: Box


def spot(seed: int = 1, width: int = 800, height: int = 600) -> Drawing:
    """A dark spot on a plain and slightly rough background, brighter on one side."""
    random = np.random.default_rng(seed)
    pixels = np.empty((height, width, 3), np.float32)
    pixels[:] = (150, 175, 215)
    pixels *= np.linspace(0.92, 1.08, width, dtype=np.float32)[None, :, None]
    radius = int(min(width, height) * random.uniform(0.1, 0.16))
    x = int(random.integers(2 * radius, width - 2 * radius))
    y = int(random.integers(2 * radius, height - 2 * radius))
    mask = np.zeros((height, width), np.uint8)
    cv2.ellipse(mask, (x, y), (radius, int(radius * 0.8)), 0, 0, 360, 255, -1)
    pixels[mask > 0] *= (0.45, 0.45, 0.6)
    return Drawing(_finish(pixels, random, 3), (x - radius, y - int(radius * 0.8), 2 * radius, 2 * int(radius * 0.8)))


def page(seed: int = 1, width: int = 800, height: int = 1000) -> Drawing:
    """A white page with lines of invented words on a dark table."""
    random = np.random.default_rng(seed)
    pixels = np.empty((height, width, 3), np.float32)
    pixels[:] = (60, 70, 80)
    left, top = int(width * random.uniform(0.1, 0.2)), int(height * random.uniform(0.08, 0.15))
    right, bottom = width - left, height - top
    pixels[top:bottom, left:right] = 238
    words_in_a_line = (right - left - 50) // 80
    for y in range(top + 60, bottom - 30, 34):
        words = " ".join("".join(random.choice(list("abdehnorst"), 5)) for _ in range(words_in_a_line))
        _write(pixels, words, (left + 25, y), 0.65, 35)
    return Drawing(_finish(pixels, random, 2), (left, top, right - left, bottom - top))


def film(seed: int = 1, width: int = 900, height: int = 900) -> Drawing:
    """Bright bars in a grey shape on black, as on a radiograph, with small signs in a corner."""
    random = np.random.default_rng(seed)
    pixels = np.zeros((height, width, 3), np.float32)
    left, top = int(width * random.uniform(0.22, 0.3)), int(height * random.uniform(0.15, 0.25))
    right, bottom = width - left, height - top
    cv2.rectangle(pixels, (left, top), (right, bottom), (62, 62, 62), -1)
    for number in range(3):
        x = left + (right - left) * (number + 1) // 4
        cv2.line(pixels, (x, top + 40), (x + int(random.integers(-25, 25)), bottom - 40), (175, 175, 175), 34)
    # A radiograph is softer than a photo
    pixels = cv2.GaussianBlur(pixels, (0, 0), 1.2).astype(np.float32)
    _write(pixels, "L 12", (30, 60), 1.1, 230)
    return Drawing(_finish(pixels, random, 2), (left, top, right - left, bottom - top))


def blurred(pixels: Pixels, sigma: float) -> Pixels:
    return cv2.GaussianBlur(pixels, (0, 0), sigma).astype(np.uint8)


def exposed(pixels: Pixels, factor: float, offset: float = 0) -> Pixels:
    changed: Pixels = np.clip(pixels.astype(np.float32) * factor + offset, 0, 255).astype(np.uint8)
    return changed


def noisy(pixels: Pixels, strength: float, seed: int = 1) -> Pixels:
    noise = np.random.default_rng(seed).normal(0, strength, pixels.shape)
    changed: Pixels = np.clip(pixels + noise, 0, 255).astype(np.uint8)
    return changed


def encoded(pixels: Pixels, extension: str = ".jpg") -> bytes:
    done, content = cv2.imencode(extension, pixels)
    assert done  # noqa: S101
    return content.tobytes()


def stripes(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    random = np.random.default_rng(seed)
    across, down = np.meshgrid(np.arange(width), np.arange(height))
    angle, length = random.uniform(0, np.pi), random.uniform(18, 60)
    wave = np.sin((np.cos(angle) * across + np.sin(angle) * down) * 2 * np.pi / length) > 0
    return _in_two_colors(wave, random)


def checkerboard(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    random = np.random.default_rng(seed)
    side = int(random.integers(20, 70))
    across, down = np.meshgrid(np.arange(width) // side, np.arange(height) // side)
    return _in_two_colors((across + down) % 2 > 0, random)


def many_spots(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    random = np.random.default_rng(seed)
    mask = np.zeros((height, width), np.uint8)
    for _ in range(int(random.integers(12, 40))):
        place = (int(random.integers(40, width - 40)), int(random.integers(40, height - 40)))
        cv2.circle(mask, place, int(random.integers(8, 30)), 1, -1)
    return _in_two_colors(mask > 0, random)


def fan(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    """A speckled fan on black."""
    random = np.random.default_rng(seed)
    across, down = np.meshgrid(np.arange(width) - width / 2, np.arange(height) + 60.0)
    far, angle = np.hypot(across, down), np.arctan2(across, down)
    speckle = random.rayleigh(1, (height, width)).astype(np.float32)
    speckle = np.asarray(cv2.GaussianBlur(speckle, (0, 0), 1.6), np.float32)
    slow = cv2.GaussianBlur(random.normal(0, 1, (height, width)).astype(np.float32), (0, 0), 35)
    light = 55 * speckle * (1 + 0.5 * np.asarray(slow, np.float32) / slow.std())
    is_inside = (np.abs(angle) < random.uniform(0.45, 0.7)) & (far > 110) & (far < height * random.uniform(0.85, 0.98))
    return _finish(np.where(is_inside, light, 0)[:, :, None].repeat(3, axis=2).astype(np.float32), random, 1)


def clouds(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    """Soft and rough patches of many sizes, as in many photos of nature."""
    random = np.random.default_rng(seed)
    total = np.zeros((height, width, 3), np.float32)
    for size in (2, 4, 8, 16, 32, 64):
        layer = random.normal(0, 1, (height, width, 3)).astype(np.float32)
        layer = np.asarray(cv2.GaussianBlur(layer, (0, 0), size), np.float32)
        total += layer / layer.std() * size**0.6
    return _finish(np.asarray(125 + total / total.std() * 42, np.float32), random, 1)


def table(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    """A form with lines and invented numbers."""
    random = np.random.default_rng(seed)
    pixels = np.full((height, width, 3), 235, np.float32)
    rows, columns = int(random.integers(6, 12)), int(random.integers(3, 7))
    for row in range(rows + 1):
        cv2.line(
            pixels, (30, 30 + row * (height - 60) // rows), (width - 30, 30 + row * (height - 60) // rows), (60,) * 3, 2
        )
    for column in range(columns + 1):
        x = 30 + column * (width - 60) // columns
        cv2.line(pixels, (x, 30), (x, height - 30), (60,) * 3, 2)
        for row in range(rows if column < columns else 0):
            place = (x + 12, 30 + row * (height - 60) // rows + 28)
            _write(pixels, str(random.integers(10, 999)), place, 0.7, 40)
    return _finish(pixels, random, 2)


def star(seed: int = 1, width: int = 800, height: int = 600) -> Pixels:
    """One shape on a calm background, but none of the four."""
    random = np.random.default_rng(seed)
    corners = 2 * int(random.integers(4, 8))
    radius = min(width, height) * random.uniform(0.15, 0.35)
    turns = np.arange(corners) * 2 * np.pi / corners + random.uniform(0, 1)
    far = np.where(np.arange(corners) % 2, radius * random.uniform(0.3, 0.45), radius)
    points = np.stack([width / 2 + far * np.cos(turns), height / 2 + far * np.sin(turns)], axis=1)
    mask = np.zeros((height, width), np.uint8)
    cv2.fillPoly(mask, [np.round(points).astype(np.int32)], (1,))
    return _in_two_colors(mask > 0, random)


# Nobody taught the shape model any of these. The first ones were looked at while it was built. The others only measure
STRANGE_WHILE_BUILDING: dict[str, Callable[[int], Pixels]] = {
    "film": lambda seed: film(seed).pixels,
    "page": lambda seed: page(seed).pixels,
    "stripes": stripes,
    "checkerboard": checkerboard,
    "many_spots": many_spots,
}
STRANGE_FOR_MEASUREMENT: dict[str, Callable[[int], Pixels]] = {
    "fan": fan,
    "clouds": clouds,
    "table": table,
    "star": star,
}


def _in_two_colors(mask: NDArray[np.bool_], random: np.random.Generator) -> Pixels:
    dark, bright = random.uniform(30, 90, 3), random.uniform(140, 225, 3)
    colors = (dark, bright) if random.random() < 0.5 else (bright, dark)
    pixels = np.where(mask[:, :, None], *colors).astype(np.float32)
    return _finish(np.asarray(cv2.GaussianBlur(pixels, (0, 0), 0.8), np.float32), random, 2)


def _write(pixels: NDArray[np.float32], text: str, place: tuple[int, int], size: float, brightness: int) -> None:
    # Only the rows with the text, because a page has many lines
    top = max(0, place[1] - round(40 * size))
    rows = pixels[top : place[1] + round(20 * size)]
    # OpenCV writes only on whole numbers
    ink = np.zeros(rows.shape[:2], np.uint8)
    cv2.putText(ink, text, (place[0], place[1] - top), cv2.FONT_HERSHEY_SIMPLEX, size, 255, 2, cv2.LINE_AA)
    rows += (brightness - rows) * (ink[:, :, None].astype(np.float32) / 255)


def _finish(pixels: NDArray[np.float32], random: np.random.Generator, roughness: float) -> Pixels:
    finished: Pixels = np.clip(pixels + random.normal(0, roughness, pixels.shape), 0, 255).astype(np.uint8)
    return finished
