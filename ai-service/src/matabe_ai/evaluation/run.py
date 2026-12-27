"""Measures the search with the invented questions.

uv run python -m matabe_ai.evaluation.run                   prints the tables
uv run python -m matabe_ai.evaluation.run --split tuning    only the questions that may be used to change the search
uv run python -m matabe_ai.evaluation.run --check           as CI does: fails if a number is below floors_v1.json

It needs no network and no model, and every run gives the same numbers."""

import argparse
import json
import sys
from collections.abc import Mapping, Sequence
from pathlib import Path
from typing import get_args

from matabe_ai.evaluation.golden import QUESTIONS, GoldenQuestion, Split, golden_entries
from matabe_ai.evaluation.metrics import Measured, hit_at, mean, reciprocal_rank
from matabe_ai.retrieval.fingerprints import version_of
from matabe_ai.retrieval.index import ClinicIndex, SearchResult

FLOORS = Path(__file__).parent / "floors_v1.json"
_STAGES = ("bm25", "vectors", "fusion", "rerank", "trust")
_PLACES = (1, 3, 5)

type Ranked = list[tuple[GoldenQuestion, list[str]]]


def main(arguments: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Measures the search with the invented questions")
    parser.add_argument("--check", action="store_true", help="fail if a number is below its floor")
    parser.add_argument("--split", choices=get_args(Split), help="only this part of the questions")
    parser.add_argument("--json", type=Path, help="write the numbers into this file, for the report")
    options = parser.parse_args(arguments)
    if options.split and (options.check or options.json):
        parser.error("--check and --json need both parts")

    entries = golden_entries()
    key_of = {entry.entry.id: entry.key for entry in entries}
    index = ClinicIndex(
        [entry.entry for entry in entries], version_of((entry.entry.id, entry.entry.sha256) for entry in entries)
    )
    results = [(question, index.search(question.question)) for question in QUESTIONS]
    measured: dict[str, Measured] = {}
    for split in [options.split] if options.split else get_args(Split):
        measured[split] = _report(split, [(q, result) for q, result in results if q.split == split], key_of)
    if options.json:
        values = {f"{split} {name}": value for split, numbers in measured.items() for name, value in numbers.items()}
        questions = {split: numbers.counts["questions"]["all"] for split, numbers in measured.items()}
        by_stage = {
            f"{split} hit@5 after each step": numbers.counts["hit@5 after each step"]
            for split, numbers in measured.items()
        }
        Measured(values, {"questions": questions} | by_stage).write(options.json)
    return _check(measured) if options.check else 0


def _report(split: str, results: list[tuple[GoldenQuestion, SearchResult]], key_of: dict[int, str]) -> Measured:
    answerable = [(question, result) for question, result in results if question.type != "none"]
    unanswerable = [result for question, result in results if question.type == "none"]
    print(f"\n{split}: {len(answerable)} questions with an answer, {len(unanswerable)} without\n")  # noqa: T201
    _print_row("", *(f"Hit@{k}" for k in _PLACES), "MRR")
    found_after: dict[str, tuple[int, int]] = {}
    for stage in _STAGES:
        ranked = [(question, _keys_of(result, stage, key_of)) for question, result in answerable]
        found_after[stage] = sum(hit_at(keys, question.relevant, 5) for question, keys in ranked), len(ranked)
        _print_row("shown" if stage == "trust" else stage, *_measure(ranked).values())
    shown = [(question, _keys_of(result, "trust", key_of)) for question, result in answerable]
    for kind in ("same", "compound", "cross"):
        _print_row("  " + kind, *_measure([entry for entry in shown if entry[0].type == kind]).values())
    refused = mean([result.outcome == "nothing_found" for result in unanswerable])
    print(f"questions without an answer that got none: {refused:.3f}")  # noqa: T201
    for question, keys in shown:
        if not hit_at(keys, question.relevant, 1):
            print(f"  not first: {question.question} -> {', '.join(keys[:3]) or 'nothing'}")  # noqa: T201
    return Measured(
        _measure(shown) | {"no_answer": refused},
        {"questions": {"all": (len(answerable), len(results))}, "hit@5 after each step": found_after},
    )


def _keys_of(result: SearchResult, stage: str, key_of: dict[int, str]) -> list[str]:
    assert result.retrieval is not None  # noqa: S101
    return [key_of[hit.id] for found in result.retrieval.stages if found.name == stage for hit in found.hits]


def _measure(ranked: Ranked) -> dict[str, float]:
    measures = {f"hit@{k}": mean([hit_at(keys, question.relevant, k) for question, keys in ranked]) for k in _PLACES}
    return measures | {"mrr": mean([reciprocal_rank(keys, question.relevant) for question, keys in ranked])}


def _print_row(name: str, *values: object) -> None:
    cells = (f"{value:.3f}" if isinstance(value, float) else str(value) for value in values)
    print(f"{name:<12}" + "".join(f"{cell:>8}" for cell in cells))  # noqa: T201


def _check(measured: Mapping[str, Mapping[str, float]]) -> int:
    floors = json.loads(FLOORS.read_text(encoding="utf-8"))
    failed = [
        f"{split} {name}: {measured[split][name]:.3f} is below {floor:.3f}"
        for split in measured
        for name, floor in floors[split].items()
        if measured[split][name] < floor
    ]
    print("\n" + ("\n".join(["The search got worse:", *failed]) if failed else "All floors are kept"))  # noqa: T201
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
