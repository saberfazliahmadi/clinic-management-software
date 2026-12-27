"""Draws invented photos for the tests: uv run python -m evaluation.photos writes the files in fixtures/photos

They show shapes and no patients. A JPEG can differ by a few bytes between computers, so the saved files are the ones
that count, and the tests compare only their pixels with a new drawing."""

from collections.abc import Callable
from dataclasses import dataclass
from pathlib import Path

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.photo import Pixels

FOLDER = Path(__file__).parent / "fixtures" / "photos"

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


# The photos that the tests of Laravel use too
PHOTOS: dict[str, Callable[[], Pixels]] = {
    "spot.jpg": lambda: spot().pixels,
    "page.png": lambda: page(width=400, height=500).pixels,
    "film.jpg": lambda: film().pixels,
    "blurred.jpg": lambda: blurred(spot().pixels, 9),
    "dark.jpg": lambda: exposed(film().pixels, 0.2),
}


def _write(pixels: NDArray[np.float32], text: str, place: tuple[int, int], size: float, brightness: int) -> None:
    # OpenCV writes only on whole numbers
    ink = np.zeros(pixels.shape[:2], np.uint8)
    cv2.putText(ink, text, place, cv2.FONT_HERSHEY_SIMPLEX, size, 255, 2, cv2.LINE_AA)
    share = ink[:, :, None].astype(np.float32) / 255
    pixels += (brightness - pixels) * share


def _finish(pixels: NDArray[np.float32], random: np.random.Generator, roughness: float) -> Pixels:
    finished: Pixels = np.clip(pixels + random.normal(0, roughness, pixels.shape), 0, 255).astype(np.uint8)
    return finished


if __name__ == "__main__":
    FOLDER.mkdir(parents=True, exist_ok=True)
    for name, draw in PHOTOS.items():
        (FOLDER / name).write_bytes(encoded(draw(), "." + name.rsplit(".", 1)[1]))
