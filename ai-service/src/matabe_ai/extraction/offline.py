"""Reads the parts with fixed rules and without a language model. It always runs, also next to a language model.

A word that it does not know makes the part "unclear". When it is not sure if a "no" belongs to a condition, it takes
the condition as true and reports the part as unclear: a warning too many is better than a missing one."""

import re
from collections.abc import Iterable, Iterator, Sequence
from dataclasses import dataclass, field
from typing import Literal

from matabe_ai.extraction import vocabulary
from matabe_ai.extraction.doses import MARK, take_doses_a_day, take_strengths
from matabe_ai.extraction.frame import (
    Age,
    AllergyMention,
    ClinicalPrescriptionFrame,
    ConditionMention,
    Coverage,
    DailyDose,
    DrugMention,
    Part,
    UsageCode,
)
from matabe_ai.knowledge.base import KnowledgeBase, Meaning
from matabe_ai.knowledge.words import simplify

# How often a drug is taken on a day on which it is taken. None: it can not be known, or it is for the skin
USAGES_A_DAY: dict[UsageCode, int | None] = {
    "daily": 1,
    "every_night": 1,
    "on_the_skin_three_times_daily": None,
    "on_the_skin_twice_daily": None,
    "once_now": 1,
    "before_breakfast": 1,
    "after_lunch": 1,
    "after_dinner": 1,
    "after_breakfast_and_dinner": 2,
    "after_every_meal": 3,
    "every_4_hours": 6,
    "every_6_hours": 4,
    "after_breakfast_and_lunch": 2,
    "when_needed": None,
    "every_second_day": 1,
    "three_times_a_week": 1,
    "weekly": 1,
    "monthly": 1,
    "every_6_months": 1,
    "every_45_days": 1,
    "every_2_months": 1,
}

_TOKEN = re.compile(rf"(?P<number>[0-9]+(?:[.,][0-9]+)*)|(?P<word>[^\W\d_]+)|(?P<comma>[,،])|(?P<end>[;؛.!?\n])|{MARK}")
_YEAR = re.compile(r"1[3489][0-9]{2}|20[0-9]{2}")

_Role = Literal["name", "comma", "filler", "no_before", "no_after", "stopped", "person", "allergy", "takes", "unknown"]


@dataclass(frozen=True)
class _Item:
    role: _Role
    meaning: Meaning | None = None


@dataclass
class _Reading:
    substances: list[str] = field(default_factory=list)
    allergies: list[str] = field(default_factory=list)
    conditions: list[str] = field(default_factory=list)
    is_understood: bool = True
    has_name: bool = False
    denies_allergies: bool = False


def read_parts(parts: Iterable[Part], age: Age, knowledge: KnowledgeBase) -> ClinicalPrescriptionFrame:
    drugs: list[DrugMention] = []
    allergies: list[AllergyMention] = []
    conditions: list[ConditionMention] = []
    daily_doses: list[DailyDose] = []
    coverage: dict[int, Coverage] = {}
    has_allergy_entry = False
    for part in parts:
        text, doses_a_day = take_doses_a_day(simplify(part.text))
        text, strengths = take_strengths(text)
        reading = _read(part, text, knowledge)
        if part.kind == "prescribed" and len(strengths) > 1:
            reading.is_understood = False

        for substance in dict.fromkeys(reading.substances):
            role: Literal["prescribed", "recorded"] = "prescribed" if part.kind == "prescribed" else "recorded"
            drugs.append(DrugMention(part=part.id, substance=substance, role=role))
        allergies += [AllergyMention(part=part.id, substance=code) for code in dict.fromkeys(reading.allergies)]
        conditions += [ConditionMention(part=part.id, condition=code) for code in dict.fromkeys(reading.conditions)]
        has_allergy_entry |= part.kind == "allergies" or reading.denies_allergies or bool(reading.allergies)

        dose: DailyDose | None = None
        if age == "adult" and reading.is_understood and not part.redacted:
            dose = _daily_dose(part, reading.substances, strengths, doses_a_day, knowledge)
        if dose:
            daily_doses.append(dose)
        has_maximum = any(substance in knowledge.daily_maximums for substance in reading.substances)
        coverage[part.id] = _coverage(part, reading, needs_dose=has_maximum and dose is None)

    return ClinicalPrescriptionFrame(
        drugs=tuple(drugs),
        allergies=tuple(allergies),
        conditions=tuple(conditions),
        daily_doses=tuple(daily_doses),
        coverage=coverage,
        has_allergy_entry=has_allergy_entry,
    )


def _coverage(part: Part, reading: _Reading, needs_dose: bool) -> Coverage:
    if part.redacted:
        return "redacted"
    if not reading.is_understood:
        # A name that is not known is the usual case, so it has its own word
        return "unknown_drug" if part.kind == "prescribed" and not reading.has_name else "unclear"
    return "dose_not_checked" if needs_dose else "checked"


def _daily_dose(
    part: Part, substances: list[str], strengths: list[float], doses_a_day: list[int], knowledge: KnowledgeBase
) -> DailyDose | None:
    by_usage = USAGES_A_DAY[part.usage] if part.usage else None
    counts = doses_a_day if part.usage is None else [*doses_a_day, by_usage]
    if len(substances) != 1 or substances[0] not in knowledge.daily_maximums or len(strengths) != 1 or len(counts) != 1:
        return None
    count = counts[0]
    if not count:
        return None
    return DailyDose(part=part.id, substance=substances[0], milligrams=round(strengths[0] * count, 3))


def _read(part: Part, text: str, knowledge: KnowledgeBase) -> _Reading:
    reading = _Reading()
    is_prescription = part.kind == "prescribed"
    for clause in _clauses(text, knowledge, is_prescription):
        roles = {item.role for item in clause}
        denied, is_sure = _denied_places(clause)
        names = [place for place, item in enumerate(clause) if item.role == "name"]
        reading.has_name |= bool(names)
        if "unknown" in roles or not is_sure:
            reading.is_understood = False
        if is_prescription and roles & {"no_before", "no_after", "stopped"}:
            reading.is_understood = False
        if "person" in roles:
            # Something about a relative is not a condition of the patient, but a doctor should read it
            reading.is_understood = reading.is_understood and not names
            continue
        is_about_allergies = part.kind == "allergies" or "allergy" in roles
        if "allergy" in roles and not names:
            # Either there are no allergies, or there is one that the text does not name
            has_no = bool(roles & {"no_before", "no_after"})
            reading.denies_allergies |= has_no
            reading.is_understood &= has_no
        for place in names:
            if place in denied:
                continue
            meaning = clause[place].meaning or Meaning()
            if meaning.condition:
                reading.conditions.append(meaning.condition)
            is_taken = _is_taken(clause, place)
            if is_about_allergies and not is_prescription and not is_taken:
                reading.allergies.extend(meaning.substances)
                continue
            reading.substances.extend(meaning.substances)
            if meaning.substances and not is_taken and part.kind not in {"prescribed", "medication_history"}:
                # Only the name, in a text about something else: the patient may take it or may not tolerate it
                reading.is_understood = False
        if is_prescription and not names and roles - {"filler", "comma"}:
            reading.is_understood = False
    if is_prescription and not reading.substances:
        reading.is_understood = False
    return reading


def _is_taken(clause: Sequence[_Item], place: int) -> bool:
    """In "allergic to aspirin, takes Avonex" the second drug is no allergy."""
    start = place
    while start > 0 and clause[start - 1].role != "comma":
        start -= 1
    return any(item.role == "takes" for item in clause[start:place])


def _denied_places(clause: Sequence[_Item]) -> tuple[set[int], bool]:
    """The places of the names that the text denies, and if that is sure for all names of the clause."""
    names = [place for place, item in enumerate(clause) if item.role == "name"]
    before = [place for place, item in enumerate(clause) if item.role in {"no_before", "stopped"}]
    after = [place for place, item in enumerate(clause) if item.role == "no_after"]
    if not names or not (before or after):
        return set(), True
    if before and after:
        return set(), False

    signs = before or after
    denied: set[int] = set()
    used_signs: set[int] = set()
    is_sure = True
    for name in names:
        reachable = [sign for sign in signs if (sign < name if before else sign > name)]
        if not reachable:
            is_sure = is_sure and bool(before)
            continue
        sign = max(reachable) if before else min(reachable)
        between = clause[min(sign, name) + 1 : max(sign, name)]
        if all(item.role in {"name", "filler", "allergy"} for item in between):
            denied.add(name)
            used_signs.add(sign)
        else:
            is_sure = False
    return denied, is_sure and used_signs == set(signs)


def _clauses(text: str, knowledge: KnowledgeBase, is_prescription: bool) -> Iterator[list[_Item]]:
    clause: list[_Item] = []
    tokens = [(match.lastgroup, match[0]) for match in _TOKEN.finditer(text)]
    tokens = [part for token in tokens for part in _split_german_allergy(*token)]
    place = 0
    while place < len(tokens):
        kind, value = tokens[place]
        if kind == "end" or value in vocabulary.BUT:
            yield clause
            clause = []
            place += 1
            continue
        length, meaning = _longest_name(tokens, place, knowledge)
        if meaning:
            clause.append(_Item("name", meaning))
            place += length
            continue
        if value in vocabulary.NO_ALLERGY:
            clause += [_Item("no_before"), _Item("allergy")]
        else:
            clause.append(_Item(_role_of(kind, value, is_prescription)))
        place += 1
    yield clause


def _role_of(kind: str | None, value: str, is_prescription: bool) -> _Role:
    if kind == "comma":
        return "comma"
    if kind is None:
        return "filler"
    if kind == "number":
        return "filler" if _YEAR.fullmatch(value) and not is_prescription else "unknown"
    roles: list[tuple[frozenset[str], _Role]] = [
        (vocabulary.FILLERS, "filler"),
        (vocabulary.NO_BEFORE, "no_before"),
        (vocabulary.NO_AFTER, "no_after"),
        (vocabulary.STOPPED, "stopped"),
        (vocabulary.OTHER_PERSON, "person"),
        (vocabulary.ALLERGY, "unknown" if is_prescription else "allergy"),
        (vocabulary.TAKES, "takes"),
    ]
    return next((role for words, role in roles if value in words), "unknown")


def _longest_name(
    tokens: Sequence[tuple[str | None, str]], place: int, knowledge: KnowledgeBase
) -> tuple[int, Meaning | None]:
    words: list[str] = []
    for kind, value in tokens[place : place + knowledge.longest_name]:
        if kind not in {"word", "number"}:
            break
        words.append(value)
    for length in range(len(words), 0, -1):
        meaning = knowledge.lexicon.get(tuple(words[:length]))
        if meaning:
            return length, meaning
    return 0, None


def _split_german_allergy(kind: str | None, value: str) -> list[tuple[str | None, str]]:
    for ending in vocabulary.ALLERGY_ENDINGS:
        if kind == "word" and value.endswith(ending) and value != ending:
            return [(kind, value.removesuffix(ending)), (kind, ending)]
    return [(kind, value)]
