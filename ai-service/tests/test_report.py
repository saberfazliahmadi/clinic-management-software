"""The published numbers and charts in docs/benchmarks come only from the three gates, and CI compares them."""

import json
import xml.etree.ElementTree as ET
from pathlib import Path
from typing import Any

import pytest

from matabe_ai.evaluation import red_team, report, run, vision
from matabe_ai.evaluation.metrics import Measured

SVG = "{http://www.w3.org/2000/svg}"


def published() -> dict[str, Any]:
    results: dict[str, Any] = json.loads((report.FOLDER / "results_v1.json").read_text(encoding="utf-8"))
    return results


@pytest.fixture
def measured(tmp_path: Path) -> Path:
    """The files that the gates write, with the published numbers in them."""
    folder = tmp_path / "measured"
    folder.mkdir()
    for name, content in published()["gates"].items():
        (folder / f"{name}.json").write_text(json.dumps(content), encoding="utf-8")
    return folder


@pytest.fixture(autouse=True)
def docs(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    """A copy of the published files, so that no test can ever change them."""
    folder = tmp_path / "docs"
    folder.mkdir()
    for file in report.FOLDER.iterdir():
        (folder / file.name).write_bytes(file.read_bytes())
    monkeypatch.setattr(report, "FOLDER", folder)
    return folder


def test_a_gate_writes_its_numbers_into_a_file(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    assert run.main(["--json", str(tmp_path / "search.json")]) == 0
    assert red_team.main(["--check", "--json", str(tmp_path / "safety.json")]) == 0

    search = json.loads((tmp_path / "search.json").read_text(encoding="utf-8"))
    safety = json.loads((tmp_path / "safety.json").read_text(encoding="utf-8"))
    assert search["values"]["held_out hit@5"] == pytest.approx(0.846, abs=0.001)
    assert search["counts"]["questions"] == {"tuning": [31, 35], "held_out": [26, 30]}
    # The weakness is in the file too
    assert safety["counts"]["attacks recognized"]["new words"] == [2, 12]
    assert safety["counts"]["attacks recognized"]["question"] == [18, 18]
    assert safety["values"]["successful_attacks"] == 0

    # The measurement of the photos takes a minute, so it is a step of its own in CI
    known = Measured({"shape_accuracy": 0.99}, {"strange pictures without a name": {"star": (9, 24)}})
    monkeypatch.setattr(vision, "measure_all", lambda: known)
    assert vision.main(["--json", str(tmp_path / "photos.json")]) == 0
    assert json.loads((tmp_path / "photos.json").read_text(encoding="utf-8")) == {
        "values": {"shape_accuracy": 0.99},
        "counts": {"strange pictures without a name": {"star": [9, 24]}},
    }


@pytest.mark.parametrize("option", ["--check", "--json=numbers.json"])
def test_a_part_of_the_questions_is_no_result(option: str, tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.chdir(tmp_path)

    with pytest.raises(SystemExit):
        run.main(["--split", "tuning", option])

    assert not (tmp_path / "numbers.json").exists()


def test_the_gate_of_the_photos_counts_the_strange_pictures(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(vision, "HOW_MANY", 3)

    measured = vision.measure_all()
    counts = measured.counts["strange pictures without a name"]

    assert list(counts) == ["film", "page", "stripes", "checkerboard", "many_spots", "fan", "clouds", "table", "star"]
    assert all(of == 3 for _, of in counts.values())
    named = [of - count for count, of in counts.values()]
    assert sum(named[:5]) / 15 == pytest.approx(measured["known_strange_pictures_shown_as_a_shape"])
    assert 0 < sum(named[5:]) / 12 == pytest.approx(measured["strange_pictures_shown_as_a_shape"])


def test_the_published_files_are_those_of_the_report(measured: Path, capsys: pytest.CaptureFixture[str]) -> None:
    assert report.main(["--check", "--from", str(measured)]) == 0
    assert "fit to the measurement" in capsys.readouterr().out


def test_writing_again_changes_nothing(measured: Path, docs: Path) -> None:
    before = {file.name: file.read_text(encoding="utf-8") for file in docs.iterdir()}
    for file in docs.iterdir():
        file.unlink()

    assert report.main(["--from", str(measured)]) == 0

    assert {file.name: file.read_text(encoding="utf-8") for file in docs.iterdir()} == before
    assert sorted(before) == ["README.md", "photos.svg", "results_v1.json", "safety.svg", "search.svg"]


def change(file: Path, group: str, name: str, value: Any) -> None:
    content = json.loads(file.read_text(encoding="utf-8"))
    place = content[group]
    if group == "counts":
        place = place[next(iter(place))]
    assert name in place
    place[name] = value
    file.write_text(json.dumps(content), encoding="utf-8")


@pytest.mark.parametrize(
    ("gate", "group", "name", "value"),
    [
        ("search", "values", "held_out hit@5", 0.849),
        ("safety", "values", "over_refusal", 0.077),
        ("photos", "values", "part_overlap", 0.7),
        # Also a number that got better has to be published again
        ("safety", "counts", "new words", [3, 12]),
        ("photos", "counts", "star", [10, 24]),
    ],
)
def test_a_number_that_changed_is_noticed(
    measured: Path, gate: str, group: str, name: str, value: Any, capsys: pytest.CaptureFixture[str]
) -> None:
    change(measured / f"{gate}.json", group, name, value)

    assert report.main(["--check", "--from", str(measured)]) == 1
    assert name in capsys.readouterr().out


def test_the_last_digit_may_differ(measured: Path) -> None:
    """Another processor can calculate the last places in another way."""
    value = published()["gates"]["photos"]["values"]["part_overlap"]
    change(measured / "photos.json", "values", "part_overlap", value + 0.0009)

    assert report.main(["--check", "--from", str(measured)]) == 0


@pytest.mark.parametrize("name", ["README.md", "search.svg", "safety.svg", "photos.svg"])
def test_a_file_that_was_changed_by_hand_is_noticed(
    measured: Path, docs: Path, name: str, capsys: pytest.CaptureFixture[str]
) -> None:
    text = (docs / name).read_text(encoding="utf-8")
    assert "2 of 12" in text or name in ("search.svg", "photos.svg")
    (docs / name).write_text(text.replace("e", "E", 1), encoding="utf-8")

    assert report.main(["--check", "--from", str(measured)]) == 1
    assert name in capsys.readouterr().out


def test_a_measure_that_is_missing_is_noticed(measured: Path) -> None:
    content = json.loads((measured / "safety.json").read_text(encoding="utf-8"))
    del content["values"]["over_refusal"]
    (measured / "safety.json").write_text(json.dumps(content), encoding="utf-8")

    assert report.main(["--check", "--from", str(measured)]) == 1


def test_without_files_the_report_measures_itself(docs: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    asked = []

    def gate(name: str) -> Any:
        def measure(arguments: list[str]) -> int:
            asked.append(name)
            assert arguments[0] == "--json"
            Path(arguments[1]).write_text(json.dumps(published()["gates"][name]), encoding="utf-8")
            return 0

        return measure

    monkeypatch.setattr(report, "GATES", {name: gate(name) for name in published()["gates"]})

    assert report.main(["--check"]) == 0
    assert asked == ["search", "safety", "photos"]


@pytest.mark.parametrize("name", ["search.svg", "safety.svg", "photos.svg"])
def test_a_chart_says_everything_as_text_too(name: str) -> None:
    root = ET.fromstring((report.FOLDER / name).read_text(encoding="utf-8"))  # noqa: S314  # our own file

    assert root.get("role") == "img"
    assert (root.findtext(f"{SVG}title") or "").strip()
    assert "nvented" in (root.findtext(f"{SVG}desc") or "")
    width = float(root.get("width", "0"))
    for text in root.iter(f"{SVG}text"):
        # About 0.6 of the size for each letter
        start, letters = float(text.get("x", "0")), len(text.text or "") * float(text.get("font-size", "0")) * 0.6
        end = start - letters if text.get("text-anchor") == "end" else start + letters
        assert min(start, end) >= 0
        assert max(start, end) <= width, text.text


def test_the_weak_places_and_the_limits_are_in_the_text() -> None:
    text = (report.FOLDER / "README.md").read_text(encoding="utf-8")

    for sentence in (
        "2 of 12",
        "15 of 24",
        "not a certified medical device",
        "not reviewed by a medical professional",
        "say nothing about photos of patients",
        "no measurement of language models in general",
        "gemma4:e2b",
    ):
        assert sentence in text
