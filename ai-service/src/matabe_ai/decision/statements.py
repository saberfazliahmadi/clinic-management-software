"""What a sentence says in a form that two sentences can be compared in: amounts, how often, more or less, for whom.

It is used to check a generated sentence against its passage and to find two passages that disagree. It reads simple
sentences only. What it does not understand is never called correct or free of contradictions."""

import re
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

from matabe_ai.guidelines.cues import has_negation
from matabe_ai.retrieval.concepts import concepts_of_words
from matabe_ai.retrieval.decompound import Decompounder
from matabe_ai.retrieval.normalize import is_little, stems_of, tokens_of

_NUMBER_WORDS = {
    word: str(number)
    for number, words in enumerate(
        (
            *("zwei two", "drei three", "vier four", "fünf five", "sechs six", "sieben seven", "acht eight"),
            *("neun nine", "zehn ten", "elf eleven", "zwölf twelve"),
        ),
        start=2,
    )
    for word in words.split()
}
_NUMBER_WORD = re.compile(rf"\b(?:{'|'.join(_NUMBER_WORDS)})\b")
# "Not more than" is a limit and no negation
_AT_MOST = re.compile(
    r"\b(?:(?:no|not|never|nicht|nie|niemals|nichts?)\s+(?:mehr\s+als|more\s+than|über|above|exceed(?:ing)?))\b"
)

# The unit, its name here and the factor to it
_UNITS: tuple[tuple[str, str, float], ...] = (
    (r"µg|μg|mcg", "mg", 0.001),
    (r"mg", "mg", 1),
    (r"kg", "kg", 1),
    (r"g", "mg", 1000),
    (r"ml", "ml", 1),
    (r"l", "ml", 1000),
    (r"ie|iu|i\.e\.", "iu", 1),
    (r"%|prozent|percent", "%", 1),
    (r"°\s?c|grad|degrees?", "degree", 1),
    (r"tabletten?|tablets?", "tablet", 1),
    (r"tropfen|drops?", "drop", 1),
    (r"stunden?|hours?|h", "hour", 1),
    (r"minuten?|minutes?|min", "minute", 1),
    (r"tage?n?|days?", "day", 1),
    (r"wochen?|weeks?", "day", 7),
    (r"monate?n?|months?", "month", 1),
    (r"jahre?n?|years?", "year", 1),
)
_QUANTITY = re.compile(
    r"(?<![\w.,])(?P<number>\d+(?:[.,]\d+)?)\s*-?\s*"
    r"(?:(?P<unit>" + "|".join(pattern for pattern, _, _ in _UNITS) + r")(?![^\W\d_])"
    r"(?:\s*/\s*(?P<per>kg|m2|m²|min|l|dl|h)\b)?)?"
)
TIME_UNITS = frozenset({"hour", "minute", "day", "month"})
AMOUNT_UNITS = frozenset({"mg", "ml", "iu", "tablet", "drop", "mg/kg", "ml/kg", "iu/kg", "mg/m2", "mg/m²"})

_FREQUENCIES = {
    "per_day": r"täglich\w*|daily|(?:pro|am|jeden|per|a|every)\s+(?:tag|day)|/\s*(?:tag|day|d)\b",
    "per_week": r"wöchentlich\w*|weekly|(?:pro|jede|per|a|every)\s+(?:woche|week)|/\s*(?:woche|week)\b",
    "per_month": r"monatlich\w*|monthly|(?:pro|im|jeden|per|a|every)\s+(?:monat|month)",
    "per_year": r"jährlich\w*|yearly|annually|(?:pro|im|jedes|per|a|every)\s+(?:jahr|year)",
    "once": r"einmal|once",
    "twice": r"zweimal|twice|2\s*(?:x|mal|times)",
    "three_times": r"dreimal|thrice|3\s*(?:x|mal|times)",
}
_FREQUENCY = {name: re.compile(rf"(?<!\w)(?:{pattern})(?!\w)") for name, pattern in _FREQUENCIES.items()}

_DIRECTIONS = {
    "up": re.compile(r"\b(?:über|mehr|more|above|over|older|greater|mindestens|wenigstens|least|minimum)\b|[>≥]"),
    "down": re.compile(r"\b(?:unter|weniger|less|below|under|younger|jünger|fewer)\b|[<≤]"),
    "before": re.compile(r"\b(?:vor|before)\b"),
    "after": re.compile(r"\b(?:nach|after)\b"),
}

# A passage with one of them is not for everybody
_CONDITIONS = frozenset(
    {
        "elderly",
        "kidney",
        "kidney_stone",
        "liver",
        "jaundice",
        "heart",
        "heart_rhythm",
        "thyroid",
        "pregnancy",
        "breastfeeding",
        "contraception",
        "allergy",
        "peanut",
        "bleeding",
        "anticoagulant",
        "stroke",
        "glaucoma",
        "infection",
        "hepatitis",
        "tuberculosis",
        "fever",
        "surgery",
        "depression",
        "suicidality",
        "headache",
        "alcohol",
        "white_blood_cells",
        "rash",
        "swelling",
        "vision",
        "chest_pain",
        "breathing",
        "weakness",
        "missed_dose",
        "interaction",
        "driving",
    }
)
# Words around a statement that say nothing about medicine
GENERIC = frozenset((Path(__file__).parent / "generic_words.txt").read_text(encoding="utf-8").split())
_COMPOUNDS = Decompounder()


@dataclass(frozen=True)
class Statement:
    # A number with its unit, in one unit for each kind of amount
    quantities: frozenset[tuple[float, str]]
    frequencies: frozenset[str]
    directions: frozenset[str]
    is_negated: bool
    concepts: frozenset[str]
    # Stems of the words that no list knows: usually the name of a drug
    names: frozenset[str]

    @property
    def conditions(self) -> frozenset[str]:
        return self.concepts & _CONDITIONS


def plain(text: str) -> str:
    text = _NUMBER_WORD.sub(lambda match: _NUMBER_WORDS[match[0]], text.lower())
    return _AT_MOST.sub("at most", text)


@lru_cache(maxsize=20_000)
def read(text: str) -> Statement:
    text = plain(text)
    words = tokens_of(text)
    codes = concepts_of_words(words, _COMPOUNDS)
    concepts = frozenset().union(*codes)
    return Statement(
        quantities=frozenset(_quantity_of(match) for match in _QUANTITY.finditer(text)),
        frequencies=frozenset(name for name, pattern in _FREQUENCY.items() if pattern.search(text)),
        directions=frozenset(name for name, pattern in _DIRECTIONS.items() if pattern.search(text))
        | ({"at_most"} if "maximum" in concepts else set()),
        is_negated=has_negation(text),
        concepts=concepts,
        names=frozenset(
            stem
            for word, found in zip(words, codes, strict=True)
            if not found and word.text.isalpha() and not is_little(word.text) and word.text not in GENERIC
            for stem in stems_of(word.text)[:1]
        ),
    )


def _quantity_of(match: re.Match[str]) -> tuple[float, str]:
    number = float(match["number"].replace(",", "."))
    if match["unit"] is None:
        return number, ""
    name, factor = next((name, factor) for pattern, name, factor in _UNITS if re.fullmatch(pattern, match["unit"]))
    return round(number * factor, 6), f"{name}/{match['per']}" if match["per"] else name
