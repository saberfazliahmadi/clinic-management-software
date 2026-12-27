"""Finds two approved passages of different guidelines that contradict each other.

Only simple contradictions: another amount, another time, or one forbids what the other one allows. It never picks the
right one, and finding nothing does not mean that the passages agree."""

import re
from dataclasses import dataclass
from functools import lru_cache
from typing import Literal

from matabe_ai.decision.statements import AMOUNT_UNITS, TIME_UNITS, Statement, read
from matabe_ai.retrieval.index import IndexEntry, population_of_entry

_Role = Literal["maximum", "start", "dose", "time"]
ConflictKind = Literal["different_amounts", "different_times", "one_forbids"]

# They say how something is done, not what it is about
_WITHOUT_TOPIC = frozenset(
    {
        "dose",
        "maximum",
        "start",
        "not_allowed",
        "allowed",
        "monitoring",
        "often",
        "adult",
        "child",
        "duration",
        "observation",
        "tablet",
    }
)

_NO_SUBJECT = re.compile("leitlin|guidelin|^(?:exampl|beispiel|version|practic|clinic)")


@dataclass(frozen=True)
class _Claim:
    role: _Role
    unit: str
    values: frozenset[float]
    is_negated: bool
    # Conditions, and numbers that are a condition, such as an age
    only_for: frozenset[object]
    topics: frozenset[str]


@lru_cache(maxsize=20_000)
def _claims_of(text: str) -> tuple[_Claim, ...]:
    whole = read(text)
    claims = []
    # A row of a table has one claim in each cell, and its conditions count for all of them
    for part in text.split(" | "):
        said = read(part)
        for unit in sorted({unit for _, unit in said.quantities}):
            values = frozenset(value for value, other in said.quantities if other == unit)
            if unit in AMOUNT_UNITS:
                role = _role_of(said)
            elif unit in TIME_UNITS and not any(other in AMOUNT_UNITS for _, other in whole.quantities):
                role = "time"
            else:
                continue
            claims.append(
                _Claim(role, unit, values, said.is_negated, _only_for(whole), whole.concepts - _WITHOUT_TOPIC)
            )
    return tuple(claims)


def _role_of(said: Statement) -> _Role:
    if "maximum" in said.concepts:
        return "maximum"
    return "start" if "start" in said.concepts else "dose"


def _only_for(whole: Statement) -> frozenset[object]:
    numbers = {quantity for quantity in whole.quantities if quantity[1] == "year" or quantity[1].endswith("/min")}
    return whole.conditions | numbers


def conflict_between(first: IndexEntry, second: IndexEntry) -> ConflictKind | None:
    if (first.title, first.year) == (second.title, second.year) or not _have_same_patients(first, second):
        return None
    if not _have_same_subject(first, second):
        return None
    for one in _claims_of(first.text):
        for other in _claims_of(second.text):
            if (one.role, one.unit, one.only_for) != (other.role, other.unit, other.only_for):
                continue
            if one.role == "time" and (not one.topics or one.topics != other.topics):
                continue
            if one.is_negated != other.is_negated:
                if one.values & other.values:
                    return "one_forbids"
            elif not one.is_negated and not one.values & other.values:
                return "different_times" if one.role == "time" else "different_amounts"
    return "one_forbids" if _one_forbids(read(first.text), read(second.text)) else None


def _one_forbids(first: Statement, second: Statement) -> bool:
    topics = first.concepts - _WITHOUT_TOPIC
    return (
        first.is_negated != second.is_negated
        and not first.quantities | second.quantities
        and bool(topics)
        and topics == second.concepts - _WITHOUT_TOPIC
    )


def _have_same_patients(first: IndexEntry, second: IndexEntry) -> bool:
    # A passage that names no patients is usually about adults
    return (population_of_entry(first) == "child") == (population_of_entry(second) == "child")


def _have_same_subject(first: IndexEntry, second: IndexEntry) -> bool:
    in_texts = read(first.text).names, read(second.text).names
    names = [found or _names_in_title(entry.title) for found, entry in zip(in_texts, (first, second), strict=True)]
    shared = names[0] & names[1]
    if any(in_texts):
        return bool(shared)
    # Two titles share a common word more easily than two sentences
    return 2 * len(shared) >= len(names[0] | names[1]) > 0


def _names_in_title(title: str) -> frozenset[str]:
    return frozenset(name for name in read(title).names if not _NO_SUBJECT.search(name))
