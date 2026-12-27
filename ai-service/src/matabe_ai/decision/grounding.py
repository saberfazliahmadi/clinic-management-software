"""Checks a generated sentence against the one passage that it cites. In doubt the sentence is refused.

It allows a small change of the words only for a simple passage. A passage with a negation or with several numbers has
to be quoted, because a changed order can turn its meaning around."""

import re
from typing import Literal

from matabe_ai.decision.statements import GENERIC, plain, read
from matabe_ai.retrieval.concepts import concepts_of_words
from matabe_ai.retrieval.decompound import Decompounder
from matabe_ai.retrieval.index import IndexEntry
from matabe_ai.retrieval.normalize import is_little, stems_of, tokens_of

GroundingProblem = Literal["empty", "number", "negation", "direction", "condition", "word", "not_quoted"]

_COMPOUNDS = Decompounder()
_PATIENTS = frozenset({"adult", "child"})
_DIGITS = re.compile(r"[0-9]+(?:[.,][0-9]+)*")
_END_OF_SENTENCE = re.compile(r"(?<=[.!?;])\s+")


def problems_of(sentence: str, entry: IndexEntry) -> set[GroundingProblem]:
    if not tokens_of(sentence):
        return {"empty"}
    said, source = read(sentence), read(entry.text)
    problems: set[GroundingProblem] = set()
    # The application compares the digits again, so "2 weeks" for "zwei Wochen" would be refused there
    if not _digits_in(sentence) <= _digits_in(entry.text):
        problems.add("number")
    if source.is_negated or len(source.quantities) > 1:
        if not _is_quoted(sentence, entry.text):
            problems.add("not_quoted")
    elif source.quantities != said.quantities or source.frequencies != said.frequencies:
        problems.add("number")
    if not said.quantities <= source.quantities or not said.frequencies <= source.frequencies:
        problems.add("number")
    if said.is_negated and not source.is_negated:
        problems.add("negation")
    if not problems and _is_quoted(sentence, entry.text):
        return set()
    if said.directions != source.directions:
        problems.add("direction")
    if not source.conditions | (source.concepts & _PATIENTS) <= said.concepts:
        problems.add("condition")
    if _has_foreign_word(sentence, entry):
        problems.add("word")
    return problems


def _digits_in(text: str) -> set[str]:
    return {number.replace(",", ".") for number in _DIGITS.findall(text)}


def _is_quoted(sentence: str, text: str) -> bool:
    words = _words_of(sentence)
    # The whole passage or whole sentences of it. A part of a row would lose its condition
    parts = [_words_of(part) for part in _END_OF_SENTENCE.split(text)]
    return any(
        words == [word for part in parts[start:end] for word in part]
        for start in range(len(parts))
        for end in range(start + 1, len(parts) + 1)
    )


def _words_of(text: str) -> list[str]:
    return [word.text for word in tokens_of(text)]


def _has_foreign_word(sentence: str, entry: IndexEntry) -> bool:
    """A word that neither the passage nor its title has, for example another drug."""
    around = f"{entry.text}\n{entry.section or ''}\n{entry.title}"
    stems = {stem for word in tokens_of(plain(around)) for stem in stems_of(word.text)}
    concepts = read(entry.text).concepts
    words = tokens_of(plain(sentence))
    return any(
        not (word.text.isdigit() or word.text.replace(".", "").isdigit())
        and not is_little(word.text)
        and word.text not in GENERIC
        and (not codes <= concepts if codes else stems.isdisjoint(stems_of(word.text)))
        for word, codes in zip(words, concepts_of_words(words, _COMPOUNDS), strict=True)
    )
