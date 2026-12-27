"""Measures the photo check with invented pictures: uv run python -m matabe_ai.evaluation.vision --check

Every picture is drawn, saved as a JPEG and goes through the same steps as a photo of a clinic. The numbers belong to
these invented pictures and say nothing about photos of patients. No picture was in the training of the shape model."""

import argparse
import base64
import json
import sys
from collections.abc import Callable, Iterable, Sequence
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import cv2

from matabe_ai.evaluation.metrics import Measured, mean
from matabe_ai.evaluation.pictures import (
    STRANGE_FOR_MEASUREMENT,
    STRANGE_WHILE_BUILDING,
    Box,
    Drawing,
    blurred,
    encoded,
    exposed,
    film,
    page,
    spot,
)
from matabe_ai.tasks.photo_check import Candidate, similar_photos
from matabe_ai.vision import worker
from matabe_ai.vision.network import SHAPES, Shape
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.similar import MOST_SHOWN
from matabe_ai.vision.training.shapes import SEEDS_FOR_MEASUREMENT, Example, draw

LIMITS = Path(__file__).parent / "vision_limits_v1.json"

# Of every kind of picture
HOW_MANY = 24
_KINDS: tuple[Callable[[int], Drawing], ...] = (spot, page, film)
# Blurry, too dark, too bright and nearly without contrast
_DAMAGES: tuple[Callable[[Pixels], Pixels], ...] = (
    lambda pixels: blurred(pixels, 8),
    lambda pixels: exposed(pixels, 0.2),
    lambda pixels: exposed(pixels, 0.15, 215),
    lambda pixels: exposed(pixels, 0.06, 110),
)


@dataclass(frozen=True)
class SavedPhoto:
    """What the application keeps of a photo that the shape model knows."""

    shape: Shape
    embedding: str


def measure_all() -> Measured:
    photos = photos_of_a_clinic()
    values = measure_quality() | measure_shapes()
    strange = measure_strange(photos)
    return Measured(values | strange | measure_similar(photos), strange.counts)


def measure_quality() -> dict[str, float]:
    # Other pictures than those of the tests, which use the seeds from 1 to 6
    pairs = [(draw_one, 100 + number) for number in range(HOW_MANY) for draw_one in _KINDS]
    drawings = _each(lambda pair: pair[0](pair[1]), pairs)
    good = _each(lambda drawing: _look(drawing.pixels), drawings)
    judged = [(result, drawing) for result, drawing in zip(good, drawings, strict=True) if result["region"]]
    # Each of these is damaged in every way, so a third of them is enough
    some = drawings[: max(len(_KINDS), len(drawings) // 3)]
    damaged = [(drawing, damage) for drawing in some for damage in _DAMAGES]
    bad = _each(lambda pair: _look(pair[1](pair[0].pixels)), damaged)
    return {
        "good_photos_passed": mean([not result["reasons"] for result in good]),
        "bad_photos_found": mean([result["disposition"] == "RETAKE_OR_MANUAL_REVIEW" for result in bad]),
        "part_overlap": mean([_overlap(_box_of(result), drawing.box) for result, drawing in judged]),
        "saved_tokens": mean([result["region"]["saved_permille"] / 1000 for result, _ in judged]),
    }


def measure_shapes() -> dict[str, float]:
    pairs = [(shape, SEEDS_FOR_MEASUREMENT + 100 + number) for shape in SHAPES for number in range(HOW_MANY)]
    examples = _each(lambda pair: draw(*pair), pairs)
    results = _each(lambda example: _look(example.pixels), examples)
    # A drawing with a bad quality never gets to the model
    asked: list[tuple[Example, dict[str, Any]]] = [
        (example, result["shape"]) for example, result in zip(examples, results, strict=True) if result["shape"]
    ]
    named = [(example.shape, shape["name"]) for example, shape in asked if shape["name"]]
    counts = ", ".join(f"{sum(example.shape == shape for example, _ in asked)} {shape}" for shape in SHAPES)
    print(f"Drawings with a good quality: {len(asked)} of {len(examples)} ({counts})")  # noqa: T201
    return {
        "shape_accuracy": mean([name == shape for shape, name in named]),
        "drawings_taken_for_strange": 1 - len(named) / len(asked),
    }


def photos_of_a_clinic() -> list[SavedPhoto]:
    """Drawings of all shapes that nobody looked at before. Those with a bad quality or a strange look are not saved."""
    pairs = [(shape, SEEDS_FOR_MEASUREMENT + 200 + number) for shape in SHAPES for number in range(HOW_MANY)]
    results = _each(lambda pair: _look(draw(*pair).pixels), pairs)
    return [
        SavedPhoto(shape, base64.b64encode(result["embedding"]).decode())
        for (shape, _), result in zip(pairs, results, strict=True)
        if result["embedding"]
    ]


def measure_similar(photos: Sequence[SavedPhoto]) -> dict[str, float]:
    """Two clinics have the same photos under other numbers. They ask in turns, about each of their photos.

    A photo of the other clinic would always be the first one, because one of them is the same as the photo in the
    question. So nothing hides it if the service would keep a photo or mix up two requests."""
    clinics = [{first + place: photo for place, photo in enumerate(photos)} for first in (1, 1_000_001)]
    right: dict[Shape, list[list[bool]]] = {}
    foreign = []
    for numbers in zip(*clinics, strict=True):
        for clinic, number in zip(clinics, numbers, strict=True):
            photo = clinic[number]
            shown = similar_photos(photo.embedding, _candidates(clinic, without=number))
            foreign += [found["id"] not in clinic for found in shown]
            right.setdefault(photo.shape, []).append(
                [found["id"] in clinic and clinic[found["id"]].shape == photo.shape for found in shown]
            )
    print("Similar photos of the same clinic, for each photo that was saved")  # noqa: T201
    for shape, lists in right.items():
        print(  # noqa: T201
            f"  {shape:<14}{len(lists) // 2:>3} photos, precision@1 {_precision(lists, 1):>6.1%},"
            f" precision@{MOST_SHOWN} {_precision(lists, MOST_SHOWN):>6.1%}"
        )
    everything = [shown for lists in right.values() for shown in lists]
    unusable = [damage(draw("ring", SEEDS_FOR_MEASUREMENT + 200).pixels) for damage in _DAMAGES]
    unusable += [draw_one(200 + number).pixels for draw_one in (page, film) for number in range(HOW_MANY // 3)]
    return {
        "similar_precision_at_1": _precision(everything, 1),
        f"similar_precision_at_{MOST_SHOWN}": _precision(everything, MOST_SHOWN),
        "similar_photos_right": mean([is_right for shown in everything for is_right in shown]),
        "photos_of_another_clinic_shown": mean(foreign),
        "unusable_photos_compared": mean([result["embedding"] is not None for result in _each(_look, unusable)]),
    }


def _precision(shown: Sequence[Sequence[bool]], places: int) -> float:
    """An empty place counts as a wrong photo, so a search that hides everything can not look good."""
    return mean([sum(photos[:places]) / places for photos in shown])


def _candidates(clinic: dict[int, SavedPhoto], without: int | None = None) -> list[Candidate]:
    return [Candidate(id=number, embedding=photo.embedding) for number, photo in clinic.items() if number != without]


def measure_strange(photos: Sequence[SavedPhoto] = ()) -> Measured:
    candidates = _candidates(dict(enumerate(photos, 1)))
    without_a_name: dict[str, tuple[int, int]] = {}
    with_similar: list[bool] = []

    def shown(kinds: dict[str, Callable[[int], Pixels]]) -> float:
        shares = {}
        with_similar.clear()
        for name, draw_one in kinds.items():
            results = _each(lambda pair: _look(pair[0](pair[1])), [(draw_one, 100 + seed) for seed in range(HOW_MANY)])
            with_similar.extend(
                bool(result["embedding"] and similar_photos(base64.b64encode(result["embedding"]).decode(), candidates))
                for result in results
            )
            named = [result["disposition"] == "ADVISORY_ONLY" for result in results]
            shares[name] = mean(named)
            without_a_name[name] = len(named) - sum(named), len(named)
            stopped = sum(bool(result["reasons"]) for result in results)
            print(f"  {name:<14}{shares[name]:>7.1%} shown as a shape, {stopped} stopped for quality")  # noqa: T201
        return mean(list(shares.values()))

    print("Strange pictures that were looked at while the model was built")  # noqa: T201
    known = shown(STRANGE_WHILE_BUILDING)
    print("Strange pictures only for the measurement")  # noqa: T201
    values = {
        "strange_pictures_shown_as_a_shape": shown(STRANGE_FOR_MEASUREMENT),
        "known_strange_pictures_shown_as_a_shape": known,
        "strange_pictures_with_similar_photos": mean(with_similar),
    }
    return Measured(values, {"strange pictures without a name": without_a_name})


def _look(pixels: Pixels) -> dict[str, Any]:
    return worker.look_at(encoded(pixels))


def _each[Item, Result](function: Callable[[Item], Result], items: Iterable[Item]) -> list[Result]:
    cv2.setNumThreads(1)
    with ThreadPoolExecutor(4) as pool:
        return list(pool.map(function, items))


def _box_of(result: dict[str, Any]) -> Box:
    region = result["region"]
    return region["left"], region["top"], region["width"], region["height"]


def _overlap(first: Box, second: Box) -> float:
    """The common area of both, divided by the area that they cover together."""
    across = min(first[0] + first[2], second[0] + second[2]) - max(first[0], second[0])
    down = min(first[1] + first[3], second[1] + second[3]) - max(first[1], second[1])
    common = max(0, across) * max(0, down)
    return common / (first[2] * first[3] + second[2] * second[3] - common)


def main(arguments: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true", help="fail if a limit is broken")
    parser.add_argument("--json", type=Path, help="write the numbers into this file, for the report")
    options = parser.parse_args(arguments)
    print("Measured with invented pictures. This says nothing about photos of patients.\n")  # noqa: T201
    measured = measure_all()
    if options.json:
        measured.write(options.json)
    print()  # noqa: T201
    limits = json.loads(LIMITS.read_text(encoding="utf-8"))
    broken = []
    for name, value in measured.items():
        limit = limits[name]
        is_kept = limit.get("min", value) <= value <= limit.get("max", value)
        print(f"{name:<44}{value:>7.3f}   {'kept' if is_kept else 'BROKEN'}: {limit}")  # noqa: T201
        if not is_kept:
            broken.append(name)
    print("\n" + (f"Broken limits: {', '.join(broken)}" if broken else "All limits are kept"))  # noqa: T201
    return 1 if options.check and broken else 0


if __name__ == "__main__":
    sys.exit(main())
