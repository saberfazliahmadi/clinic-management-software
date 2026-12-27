"""The gate of CI for the photo check."""

import json
from pathlib import Path

import pytest

from matabe_ai.evaluation import vision
from matabe_ai.evaluation.pictures import STRANGE_FOR_MEASUREMENT, STRANGE_WHILE_BUILDING
from matabe_ai.tasks import photo_check
from matabe_ai.vision.similar import most_similar


def test_the_pictures_to_measure_are_not_those_that_were_looked_at_before() -> None:
    assert STRANGE_WHILE_BUILDING.keys().isdisjoint(STRANGE_FOR_MEASUREMENT)
    assert {"film", "page"} <= STRANGE_WHILE_BUILDING.keys()


def test_the_report_says_what_was_measured(monkeypatch: pytest.MonkeyPatch, capsys: pytest.CaptureFixture[str]) -> None:
    # CI measures everything in a step of its own, because it takes a minute
    limits = json.loads(vision.LIMITS.read_text(encoding="utf-8"))
    kept = {name: limit.get("min", limit.get("max")) for name, limit in limits.items()}
    monkeypatch.setattr(vision, "measure_all", lambda: kept)

    assert vision.main(["--check"]) == 0

    printed = capsys.readouterr().out
    assert "All limits are kept" in printed
    assert "invented pictures" in printed
    assert "nothing about photos of patients" in printed


@pytest.mark.parametrize("name", ["shape_accuracy", "strange_pictures_shown_as_a_shape"])
def test_the_gate_closes(
    name: str, monkeypatch: pytest.MonkeyPatch, tmp_path: Path, capsys: pytest.CaptureFixture[str]
) -> None:
    limits = json.loads(vision.LIMITS.read_text(encoding="utf-8"))
    changed = tmp_path / "limits.json"
    # Everything else is kept, so only this one can close it
    kept = {other: {"max": 1} for other in limits}
    changed.write_text(json.dumps(kept | {name: {"min": 2}}), encoding="utf-8")
    monkeypatch.setattr(vision, "LIMITS", changed)
    monkeypatch.setattr(vision, "measure_all", lambda: dict.fromkeys(limits, 0.5))

    assert vision.main(["--check"]) == 1
    assert capsys.readouterr().out.splitlines()[-1] == f"Broken limits: {name}"


def test_every_measured_number_has_a_limit(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(vision, "HOW_MANY", 2)

    assert vision.measure_all().keys() == json.loads(vision.LIMITS.read_text(encoding="utf-8")).keys()


def test_a_model_that_knows_everything_is_noticed(monkeypatch: pytest.MonkeyPatch) -> None:
    """The measurement has to notice when the gate for strange pictures is gone."""
    monkeypatch.setattr(vision, "HOW_MANY", 3)
    monkeypatch.setattr("matabe_ai.vision.network.ShapeModel.distance", lambda *_: 0.0)

    assert vision.measure_strange()["strange_pictures_shown_as_a_shape"] > 0.5


def test_a_hidden_quality_problem_is_noticed(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(vision, "HOW_MANY", 3)
    monkeypatch.setattr("matabe_ai.vision.worker.reasons_to_retake", lambda *_: [])

    assert vision.measure_quality()["bad_photos_found"] < 0.5


def test_a_service_that_remembers_photos_is_noticed(monkeypatch: pytest.MonkeyPatch) -> None:
    """The measurement has to notice a photo of another clinic."""
    remembered: dict[int, bytes] = {}

    def forgetful(embedding: bytes, candidates: dict[int, bytes]) -> list[tuple[int, int]]:
        remembered.update(candidates)
        return most_similar(embedding, remembered)

    monkeypatch.setattr(vision, "HOW_MANY", 3)
    monkeypatch.setattr(photo_check, "most_similar", forgetful)

    assert vision.measure_similar(vision.photos_of_a_clinic())["photos_of_another_clinic_shown"] > 0


def test_a_search_that_does_not_compare_is_noticed(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(vision, "HOW_MANY", 6)
    monkeypatch.setattr(photo_check, "most_similar", lambda _, candidates: [(photo, 900) for photo in candidates][:5])

    measured = vision.measure_similar(vision.photos_of_a_clinic())

    assert measured["similar_precision_at_1"] < 0.7
    assert measured["similar_photos_right"] < 0.7


def test_photos_that_should_not_be_compared_are_noticed(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(vision, "HOW_MANY", 3)
    monkeypatch.setattr("matabe_ai.vision.network.ShapeModel.distance", lambda *_: 0.0)

    assert vision.measure_similar(vision.photos_of_a_clinic())["unusable_photos_compared"] > 0
