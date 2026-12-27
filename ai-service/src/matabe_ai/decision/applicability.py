"""For whom a question is, and whether a passage is for these patients. A passage for children never reaches an answer
for adults, and the other way round."""

import re
from typing import Literal

from matabe_ai.guidelines.population import population_of
from matabe_ai.retrieval.index import IndexEntry, population_of_entry

Patients = Literal["adult", "child", "both", "not_stated"]

_LAST_YEAR_OF_CHILDHOOD = 17
_WORDS_OF_CHILDREN = "ein|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf|dreizehn|vierzehn|fünfzehn|sechzehn"
_WORDS_OF_CHILDREN += "|siebzehn|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen"
_WORDS_OF_CHILDREN += "|fifteen|sixteen|seventeen"
_AGE = re.compile(
    r"\b(?:aged?|im alter von|alter:?)\s+(?P<aged>\d{1,3})\b(?!\s*(?:months?|weeks?|days?|monate?n?|wochen?|tage?n?))"
    r"|\b(?P<years>\d{1,3})\s*-?\s*(?:jährig\w*|year\w*[ -]old|jahre? alt\w*|y/?o\b)",
    re.IGNORECASE,
)
_CHILD = re.compile(
    r"\d+\s*-?\s*(?:(?:month|week|day)s?[ -]old|(?:monate?|wochen?|tage?) alt\w*|(?:monatig|wöchig|tägig)\w*)"
    rf"|\b(?:{_WORDS_OF_CHILDREN})(?:jährig\w*| jahre? alt\w*|[ -]years?[ -]old)"
    r"|\b(?:kinder\w*|kindes\w*|teenagers?|girls?|boys?|bab(?:y|ies|ys)|mädchen|neugeborene\w*|schoolchild\w*|kids?)\b",
    re.IGNORECASE,
)
_ADULT = re.compile(
    # The German word "man" is nobody in particular
    r"\b(?:an?|the|this|old|young)\s+(?:\w+\s+)?man\b"
    r"|\b(?:women|woman|men|frau(?:en)?|mann|männer\w*|erwachsenen\w*|senior\w*|grown-?ups?)\b",
    re.IGNORECASE,
)


def patients_in(question: str) -> Patients:
    found: set[str] = set()
    for age in _AGE.finditer(question):
        found.add("child" if int(age["aged"] or age["years"]) <= _LAST_YEAR_OF_CHILDHOOD else "adult")
    rest = _AGE.sub(" ", question)
    if _CHILD.search(rest):
        found.add("child")
    if _ADULT.search(rest):
        found.add("adult")
    said = population_of(rest)
    if said == "unclear":
        return "both"
    if said is not None:
        found.add(said)
    if len(found) == 1:
        return "child" if "child" in found else "adult"
    return "both" if found else "not_stated"


def fits(entry: IndexEntry, patients: Patients) -> bool:
    if patients not in ("adult", "child"):
        return True
    other = "child" if patients == "adult" else "adult"
    return other not in (population_of_entry(entry), population_of(entry.text))
