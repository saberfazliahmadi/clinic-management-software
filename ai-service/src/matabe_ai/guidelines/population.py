"""For whom a sentence is: adults, children, or not clear because it names both or an age between them."""

import re
from functools import lru_cache
from typing import Literal

import snowballstemmer

Population = Literal["adult", "child", "unclear"]

_STEMMERS = {language: snowballstemmer.stemmer(language) for language in ("german", "english")}
_WORDS = {
    "german": {
        "child": ("Kinder", "Säugling", "Neugeborene", "Kleinkind", "Jugendliche", "pädiatrisch", "Schulkind"),
        "adult": ("Erwachsene", "geriatrisch", "Senioren"),
    },
    "english": {
        "child": (
            "child",
            "children",
            "infant",
            "neonate",
            "newborn",
            "toddler",
            "adolescent",
            "pediatric",
            "paediatric",
        ),
        "adult": ("adult", "elderly", "geriatric"),
    },
}
_AGE = re.compile(
    r"(?P<below>\b(?:unter|under|below|jünger als|younger than|bis)\s+|[<≤]\s*)?"
    r"(?P<above>\b(?:ab|über|from|over|above|älter als|older than|aged)\s+|[>≥]\s*)?"
    r"(?P<years>\d{1,3})\s*(?:Jahren?|Lebensjahre?s?|years?)\b",
    re.IGNORECASE,
)


@lru_cache(maxsize=20_000)
def _stem(language: str, word: str) -> str:
    stem: str = _STEMMERS[language].stemWord(word.lower())
    return stem


_STEMS = {
    group: {(language, _stem(language, word)) for language in _WORDS for word in _WORDS[language][group]}
    for group in ("child", "adult")
}


def population_of(text: str) -> Population | None:
    """None: the text says nothing about it."""
    words = re.findall(r"[^\W\d_]+", text)
    found = {
        group
        for group, stems in _STEMS.items()
        if any((language, _stem(language, word)) in stems for word in words for language in _WORDS)
    }
    for age in _AGE.finditer(text):
        years = int(age["years"])
        if age["below"] and years <= 18:
            found.add("child")
        elif age["above"] and years >= 18:
            found.add("adult")
        elif age["above"]:
            # From 12 years on: some of the children and all adults
            found |= {"child", "adult"}
    if not found:
        return None
    if len(found) > 1:
        return "unclear"
    return "child" if "child" in found else "adult"
