"""The words of concepts_de_en.json, which both the compounds and the concepts need."""

import json
from dataclasses import dataclass
from pathlib import Path


@dataclass(frozen=True)
class Concept:
    code: str
    de: tuple[str, ...]
    en: tuple[str, ...]
    broader: tuple[str, ...]


_CONTENT = json.loads((Path(__file__).parent / "concepts_de_en.json").read_text(encoding="utf-8"))
CONCEPTS = [
    Concept(entry["code"], tuple(entry["de"]), tuple(entry["en"]), tuple(entry["broader"]))
    for entry in _CONTENT["concepts"]
]
# Known German words that a compound can be made of
GERMAN_WORDS: tuple[str, ...] = (
    *_CONTENT["word_parts"],
    *(term for concept in CONCEPTS for term in concept.de if " " not in term),
)
