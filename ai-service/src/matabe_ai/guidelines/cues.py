"""The words that show what a sentence is. They only choose a label for the doctor, who reads the sentence itself."""

import re
from typing import Literal

Kind = Literal["recommendation", "contraindication", "dose", "red_flag", "info"]

_SAME_PART = r"[^.,;:]*"


def _any_of(*patterns: str) -> re.Pattern[str]:
    return re.compile(r"\b(?:" + "|".join(patterns) + r")\b", re.IGNORECASE)


_NO_CONTRAINDICATION = _any_of(
    r"kein\w*\s+(?:\w+\s+)?(?:Kontraindikation\w*|Gegenanzeige\w*)",
    r"nicht\s+kontraindiziert\w*",
    r"(?:not|no)\s+(?:a\s+)?contraindicat\w+",
)
_CONTRAINDICATION = _any_of(
    r"kontraindi\w+",
    r"Gegenanzeige\w*",
    r"contraindicat\w+",
    rf"d(?:arf|ürfen)\b{_SAME_PART}\b(?:nicht|kein\w*|nie\w*)",
    r"(?:must|may|do|can)\s*(?:not|never)",
    r"never",
    r"nicht\s+(?:anwenden|geben|verabreichen|einsetzen)",
)
_RED_FLAG = _any_of(
    r"Warnzeichen",
    r"Alarmzeichen",
    r"Notfall\w*",
    r"Notaufnahme",
    r"sofort\w*",
    r"umgehend\w*",
    r"unverzüglich\w*",
    r"red\s+flags?",
    r"warning\s+signs?",
    r"emergency",
    r"immediate(?:ly)?",
    r"urgent(?:ly)?",
)
_UNIT = r"(?:mg|µg|μg|mcg|g|ml|IE|I\.E\.|IU|Tropfen|drops|Tabletten?|tablets?)"
# "per litre" and "per minute" are values of the laboratory
_DOSE = re.compile(
    rf"\d\s*{_UNIT}(?!\s*(?:/|pro\s+|per\s+)\s*(?:d?l|ml|min|h\b|Liter|litre|liter))(?!\w)", re.IGNORECASE
)
_RECOMMENDATION = _any_of(
    r"soll(?:en|te|ten)?",
    r"m(?:uss|üssen)",
    r"empf(?:ohlen\w*|iehlt|ehlen|ehlung\w*)",
    r"erwogen",
    r"zu\s+vermeiden",
    r"should",
    r"must",
    r"recommend\w*",
    r"considered",
    r"avoid(?:ed)?",
)
_NEGATION = _any_of(
    *(r"nicht", r"kein\w*", r"nie", r"niemals", r"ohne", r"weder", r"vermeiden", r"vermieden", r"kontraindi\w+"),
    *(r"not", r"no", r"never", r"without", r"avoid(?:ed)?", r"cannot", r"contraindicat\w+"),
)


def kind_of(text: str) -> Kind | None:
    """The most dangerous one if there is more than one."""
    if _RED_FLAG.search(text):
        return "red_flag"
    if _CONTRAINDICATION.search(_NO_CONTRAINDICATION.sub("", text)):
        return "contraindication"
    if _DOSE.search(text):
        return "dose"
    if _RECOMMENDATION.search(text):
        return "recommendation"
    return None


def has_negation(text: str) -> bool:
    return _NEGATION.search(text) is not None
