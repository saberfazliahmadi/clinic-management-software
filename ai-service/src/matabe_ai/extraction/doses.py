"""Strengths and the number of doses a day, as far as they are written without any doubt."""

import re

# Stands for a dose that was understood. It is no letter, so it can not become a part of a name
MARK = "§"

_MILLIGRAMS = {
    "mg": 1.0,
    "milligram": 1.0,
    "milligrams": 1.0,
    "milligramm": 1.0,
    "g": 1000.0,
    "gram": 1000.0,
    "grams": 1000.0,
    "gramm": 1000.0,
    "mcg": 0.001,
    "μg": 0.001,
    "ug": 0.001,
    "microgram": 0.001,
    "micrograms": 0.001,
    "mikrogramm": 0.001,
    "میلی گرم": 1.0,
    "میلیگرم": 1.0,
    "گرم": 1000.0,
}
_UNITS = "|".join(sorted(_MILLIGRAMS, key=len, reverse=True))
_STRENGTH = re.compile(rf"(?<![0-9.,])([0-9]+(?:[.,][0-9]+)?) ?({_UNITS})(?!\w)")
# 1.000 is a thousand in German and one in English
_THOUSAND_OR_ONE = re.compile(r"[0-9]{1,3}[.,][0-9]{3}")

_INTAKE = re.compile(r"(?<![0-9.,\-])([0-9])-([0-9])-([0-9])(?:-([0-9]))?(?![0-9.,\-])")
_A_DAY = "(?:daily|a day|per day|taglich|am tag|pro tag)"
_WORDS = {"once": 1, "twice": 2, "three times": 3, "four times": 4, "einmal": 1, "zweimal": 2, "dreimal": 3}
_SHORT = {"od": 1, "bd": 2, "bid": 2, "tds": 3, "tid": 3, "qid": 4, "daily": 1, "taglich": 1, "روزانه": 1}
_TIMES = [
    re.compile(rf"(?<![\w.,])([0-9]) ?(?:x|times|mal) ?{_A_DAY}(?!\w)"),
    re.compile(rf"(?<!\w)({'|'.join(_WORDS)}) {_A_DAY}(?!\w)"),
    re.compile(r"(?<!\w)روزی ([0-9]) بار(?!\w)"),
    re.compile(r"(?<![\w.,])([0-9]) بار در روز(?!\w)"),
    re.compile(rf"(?<!\w)({'|'.join(_SHORT)})(?!\w)"),
]


def take_strengths(text: str) -> tuple[str, list[float]]:
    """The text without the strengths, and the strengths in milligrams."""
    found: list[float] = []

    def take(match: re.Match[str]) -> str:
        if _THOUSAND_OR_ONE.fullmatch(match[1]):
            return match[0]
        found.append(float(match[1].replace(",", ".")) * _MILLIGRAMS[match[2]])
        return MARK

    return _STRENGTH.sub(take, text), found


def take_doses_a_day(text: str) -> tuple[str, list[int]]:
    """The text without its schedule, and the number of doses a day, for example 2 for 1-0-1."""
    found: list[int] = []

    def take_intake(match: re.Match[str]) -> str:
        found.append(sum(int(number) for number in match.groups() if number))
        return MARK

    def take_times(match: re.Match[str]) -> str:
        word = match[1]
        found.append(int(word) if word.isdigit() else (_WORDS | _SHORT)[word])
        return MARK

    text = _INTAKE.sub(take_intake, text)
    for pattern in _TIMES:
        text = pattern.sub(take_times, text)
    return text, found
