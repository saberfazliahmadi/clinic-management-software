"""The measurements of the search, and the gate of CI that stops a change which makes it worse."""

import json
from collections import Counter
from pathlib import Path

import pytest

from conftest import read_contract
from evaluation.corpus import GUIDELINES
from matabe_ai.evaluation import metrics, run
from matabe_ai.evaluation.golden import QUESTIONS, golden_entries
from matabe_ai.retrieval.index import ClinicIndex


def test_hit_and_rank_count_the_first_relevant_passage() -> None:
    assert metrics.hit_at([3, 1, 2], {1}, 1) == 0
    assert metrics.hit_at([3, 1, 2], {1}, 2) == 1
    assert metrics.reciprocal_rank([3, 1, 2], {1, 2}) == 0.5
    assert metrics.reciprocal_rank([3], {1}) == 0
    assert metrics.mean([1, 0, 0.5]) == 0.5


@pytest.mark.parametrize(
    "measure", [lambda: metrics.mean([]), lambda: metrics.hit_at([1], set(), 1), lambda: metrics.hit_at([1], {1}, 0)]
)
def test_a_measure_without_a_meaning_is_an_error(measure: object) -> None:
    with pytest.raises(ValueError, match="needs"):
        measure()  # type: ignore[operator]


def test_the_golden_set_is_complete() -> None:
    keys = {entry.key for entry in golden_entries()}
    count = Counter((question.split, question.type) for question in QUESTIONS)

    assert len(keys) == len(golden_entries()) == 105
    assert 60 <= len(QUESTIONS) <= 70
    assert len({question.question for question in QUESTIONS}) == len(QUESTIONS)
    for split in ("tuning", "held_out"):
        assert all(count[split, kind] >= 4 for kind in ("same", "compound", "cross", "none"))
    for question in QUESTIONS:
        assert set(question.relevant) <= keys
        assert bool(question.relevant) == (question.type != "none")


def test_a_question_of_the_other_language_has_no_passage_in_its_own() -> None:
    languages = {entry.key: entry.entry.language for entry in golden_entries()}

    for question in QUESTIONS:
        if question.type == "cross":
            assert question.language not in {languages[key] for key in question.relevant}


def test_the_search_is_not_worse_than_its_floors(capsys: pytest.CaptureFixture[str]) -> None:
    assert run.main(["--check"]) == 0

    printed = capsys.readouterr().out
    assert "held_out" in printed
    assert "tuning" in printed


def test_the_gate_closes_when_the_search_gets_worse(
    capsys: pytest.CaptureFixture[str], monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    floors = json.loads(run.FLOORS.read_text(encoding="utf-8"))
    floors["held_out"]["mrr"] = 1.01
    changed = tmp_path / "floors.json"
    changed.write_text(json.dumps(floors), encoding="utf-8")
    monkeypatch.setattr(run, "FLOORS", changed)

    assert run.main(["--check"]) == 1
    assert "held_out mrr" in capsys.readouterr().out


def test_two_guidelines_that_contradict_each_other_are_both_shown() -> None:
    entries = golden_entries()
    key_of = {entry.entry.id: entry.key for entry in entries}
    index = ClinicIndex([entry.entry for entry in entries], "0" * 64)

    shown = {key_of[p.id] for p in index.search("Tageshöchstdosis Quelvatrin Erwachsene").passages}

    assert {"quelvatrin_2019_de.pdf#2", "quelvatrin_2025_de.pdf#2"} <= shown


def test_the_passages_of_the_invented_guidelines_are_those_that_the_service_reads() -> None:
    results = read_contract("guideline_answer_v1.json")["results"]
    expected = [
        (f"{guideline.file_name}#{entry['position']}", guideline.title, guideline.year, entry["quote"], entry["kind"])
        for guideline in GUIDELINES
        for entry in results[guideline.file_name]["entries"]
    ]
    golden = [(e.key, e.entry.title, e.entry.year, e.entry.text, e.entry.kind) for e in golden_entries()]

    assert golden[: len(expected)] == expected
