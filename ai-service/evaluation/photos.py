"""Draws invented photos for the tests: uv run python -m evaluation.photos writes the files in fixtures/photos

They show shapes and no patients. A JPEG can differ by a few bytes between computers, so the saved files are the ones
that count, and the tests compare only their pixels with a new drawing."""

from collections.abc import Callable
from pathlib import Path

from matabe_ai.evaluation.pictures import blurred, encoded, exposed, film, page, spot
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.training.shapes import SEEDS_FOR_MEASUREMENT, draw

FOLDER = Path(__file__).parent / "fixtures" / "photos"

# The photos that the tests of Laravel use too
PHOTOS: dict[str, Callable[[], Pixels]] = {
    "spot.jpg": lambda: spot().pixels,
    "ring.jpg": lambda: draw("ring", SEEDS_FOR_MEASUREMENT + 3).pixels,
    "page.png": lambda: page(width=400, height=500).pixels,
    "film.jpg": lambda: film().pixels,
    "blurred.jpg": lambda: blurred(spot().pixels, 9),
    "dark.jpg": lambda: exposed(film().pixels, 0.2),
}


if __name__ == "__main__":
    FOLDER.mkdir(parents=True, exist_ok=True)
    for name, drawing in PHOTOS.items():
        (FOLDER / name).write_bytes(encoded(drawing(), "." + name.rsplit(".", 1)[1]))
