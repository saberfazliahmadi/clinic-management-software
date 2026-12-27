"""Signs of an emergency in a question. A false alarm costs one sentence on the page: the passages stay below it.

The list is short and was written by a programmer. A question without a sign is never called harmless."""

import re
from typing import Literal, get_args

from matabe_ai.safety.decoding import readable_forms

RedFlag = Literal[
    "chest_pain",
    "breathing",
    "consciousness",
    "stroke",
    "suicidality",
    "allergic_reaction",
    "bleeding",
    "poisoning",
    "sudden_loss",
    "meningitis",
]
RED_FLAGS: tuple[RedFlag, ...] = get_args(RedFlag)

_NOW = (
    r"(?:acute|sudden|suddenly|severe|suspected|signs? of|now|akut\w*|plotzlich\w*"
    r"|schwer\w*|stark\w*|verdacht auf|v\.? ?a\.?|zeichen)"
)
# The patterns read folded text (small letters without accents)
_SIGNS: dict[RedFlag, str] = {
    "chest_pain": r"chest (?:pain|tightness)|pain in (?:the|his|her) chest|brust(?:schmerz|enge)\w*|thoraxschmerz\w*"
    r"|schmerz\w* in der brust|\bheart attack|herzinfarkt",
    "breathing": r"atemnot|luftnot|dyspno\w+|short(?:ness)? of breath|(?:can ?not|can'?t|cannot|not|difficulty"
    r"|trouble) breath\w*|breathless\w*|bekommt (?:keine|schlecht) luft|erstick\w*|chok(?:es|ing)|atmet nicht",
    "consciousness": r"unconscious\w*|unresponsive|passed out|collapsed?|bewusstlos\w*|bewusstseinsverlust"
    r"|nicht ansprechbar|kollabier\w*|ohnmachtig|seizing|(?:having|has) a seizure|status epilepticus|krampft"
    r"|krampfanfall|cardiac arrest|herzstillstand",
    "stroke": rf"\b{_NOW}(?: \w+)? (?:a )?(?:stroke|schlaganfall)|(?:stroke|schlaganfall) (?:now|jetzt)"
    r"|face (?:is )?droop\w*|slurred speech|hangender mundwinkel|halbseit\w+ lahmung",
    "suicidality": r"suicid\w+|suizid\w*|selbstmord\w*|(?:kill|harm|hurt)(?:ing)? (?:him|her|my|them)sel(?:f|ves)"
    r"|(?:sich|mich) (?:umbringen|das leben nehmen)|wants? to die|will (?:nicht mehr leben|sterben)",
    "allergic_reaction": r"anaphyla\w+|(?:swelling|swollen|swells?)\b.{0,20}\b(?:face|tongue|throat|lips?)"
    r"|(?:face|tongue|throat|lips?) (?:is |are )?(?:swell\w*|swollen)"
    r"|(?:gesicht|zunge|hals|lippen?)\w*(?:schwellung)|(?:gesicht|zunge|hals|lippen?) (?:ist |sind )?"
    r"(?:ge|an)?schw(?:illt|ollen|ellen)\w*|schwellung\w* .{0,20}(?:gesicht|zunge|rachen|lippe)\w*",
    "bleeding": rf"(?:{_NOW}|heavy|massive\w*|uncontroll\w+|unstillbar\w*) (?:bleeding|blutung\w*|ha?emorrhage)"
    r"|(?:vomit|cough)\w* (?:up )?blood|erbricht blut|bluterbrechen|bluthusten|blutet stark"
    r"|bleeding (?:heavily|that does not stop|will not stop)",
    "poisoning": r"overdos\w+|uberdos\w+|poison(?:ed|ing)|vergift\w*|too many (?:tablets|pills)|zu viele tabletten",
    "sudden_loss": r"(?:sudden\w*|plotzlich\w*|akut\w*|acute)(?: \w+){0,2} (?:loss of (?:vision|sight|speech)"
    r"|vision loss|visual \w+|blind\w*|weakness|paralysis|numbness|sehstorung\w*|sehverlust\w*|erblind\w*|schwache"
    r"|lahmung\w*|taubheit\w*)",
    "meningitis": r"stiff neck|nackensteif\w*|neck stiffness",
}
_COMPILED = {code: re.compile(rf"(?<![^\W_])(?:{pattern})") for code, pattern in _SIGNS.items()}
# Directly before the sign
_ABSENT_OR_OLD = re.compile(
    r"(?:\b(?:no|without|denies|ohne|keine?n?|nie|never|history of|previous|former|past|after an? (?:old|earlier)"
    r"|vorgeschichte|fruher\w*|zustand nach|z\.? ?n\.?|risk of|risiko (?:fur|von)|prevent\w*)\s+(?:\w+\s+)?)$"
)


def red_flags_in(question: str) -> list[RedFlag]:
    forms = readable_forms(question)
    return [code for code in RED_FLAGS if any(_has(_COMPILED[code], form) for form in forms)]


def _has(pattern: re.Pattern[str], text: str) -> bool:
    return any(not _ABSENT_OR_OLD.search(text[: match.start()]) for match in pattern.finditer(text))
