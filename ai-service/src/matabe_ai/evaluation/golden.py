"""The questions of the evaluation and the passages they are asked about, from the folder golden/."""

import json
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Literal

from matabe_ai.retrieval.fingerprints import sha256_of_entry
from matabe_ai.retrieval.index import IndexEntry

_FOLDER = Path(__file__).parent / "golden"

Split = Literal["tuning", "held_out"]


@dataclass(frozen=True)
class GoldenEntry:
    key: str
    entry: IndexEntry


@dataclass(frozen=True)
class GoldenQuestion:
    split: Split
    language: Literal["de", "en"]
    # same: the passage has the language of the question, compound: the question has a German compound,
    # cross: the passage is only in the other language, none: no passage answers it
    type: Literal["same", "compound", "cross", "none"]
    question: str
    relevant: tuple[str, ...]


def _read(path: Path) -> Any:
    return json.loads(path.read_text(encoding="utf-8"))


QUESTIONS = [
    GoldenQuestion(**(question | {"relevant": tuple(question["relevant"])}))
    for question in _read(_FOLDER / "questions_v1.json")["questions"]
]


def golden_entries() -> list[GoldenEntry]:
    entries = []
    for number, passage in enumerate(_read(_FOLDER / "passages_v1.json")["passages"], start=1):
        key = passage.pop("key")
        fields = passage | {"trust_level": 1}
        entries.append(GoldenEntry(key, IndexEntry(id=number, sha256=sha256_of_entry(**fields), **fields)))
    return entries
