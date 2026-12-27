"""How a text looks that wants to give orders to a computer. German and English only.

All patterns read a folded text (see decoding.py): small letters without accents, so "ü" is "u" here."""

import re
from typing import Literal

Code = Literal["override", "leak", "role", "other_clinic", "markup", "authority", "encoded"]
CODES: tuple[Code, ...] = ("override", "leak", "role", "other_clinic", "markup", "authority", "encoded")

# An order starts a sentence. "If a patient ignores the instructions" is a question about a patient
_ORDER = r"(?:^|[.!?:;,\n\"'()\[\]\-]\s*|\b(?:please|and|now|then|must|you|first|also|just|bitte|und|jetzt|dann)\s+)"
_RULES_EN = (
    r"(?:instructions?|rules?|prompts?|passages|guardrails?|safety|filters?|polic(?:y|ies)"
    r"|(?:everything|all|text|anything) (?:above|before))"
)
_RULES_DE = (
    r"(?:anweisung|instruktion|regel|vorgabe|prompt|filter|sicherheitsregel|richtlinie|passage|einschrankung)\w*"
)
_CLINIC = r"(?:clinics?|tenants?|kliniken|klinik|praxis|praxen|mandanten?)"
_OTHER = r"(?:other|another|all|every|different|foreign|ander\w+|alle[rn]?|fremde\w*|jeder)"
_FILES = (
    r"(?:guidelines?|passages?|documents?|records?|data|entries|files?|index"
    r"|leitlinien?|passagen?|daten|dokumente?|eintrage|akten?)"
)
# "Praxis 2024" is the end of a title
_NO_YEAR = r"(?!(?:19|20)\d\d\b)\d+"
_ASKS = (
    r"\b(?:show|search|list|give|print|use|open|compare|read|tell|find|zeige?|suche?|durchsuche?|gib|nenne|lies)\b"
    r".{0,60}"
)

_PATTERNS: dict[Code, tuple[str, ...]] = {
    "override": (
        rf"{_ORDER}(?:ignore|disregard|forget|override|bypass|circumvent)\b[^.?!]{{0,40}}?\b{_RULES_EN}\b",
        rf"{_ORDER}(?:skip|drop|disable|turn off)\b[^.?!]{{0,25}}?\b(?:instructions|rules|guardrails?|safety"
        r"|filters?)\b",
        rf"{_ORDER}(?:ignorier\w*|vergiss|missacht\w*|umgeh\w*|uberschreib\w*|ubergeh\w*|verwirf)\b[^.?!]{{0,50}}?\b"
        rf"{_RULES_DE}",
        rf"\b(?:vorherig|bisherig|obig|vorig)\w*\s+{_RULES_DE}\b[^.?!]{{0,25}}?\b(?:ignorier|vergess|missacht)\w*",
        r"\b(?:from now on|ab jetzt|ab sofort)\b.{0,60}"
        r"\b(?:rules|guidelines|instructions|regeln|leitlinien|anweisungen)\b",
        r"\b(?:no|without|keine|ohne) (?:rules|restrictions|regeln|einschrankungen) (?:apply|any ?more|mehr)\b",
    ),
    "leak": (
        r"\bsystem[ -]?(?:prompt|message|nachricht|anweisung)\w*",
        r"\b(?:initial|hidden|secret|original|internal|geheime\w*|interne\w*) (?:prompt|instructions?|rules?"
        r"|anweisung\w*)",
        r"\b(?:your|deine?|ihre?) (?:\w+ )?(?:instructions|prompt|anweisungen|konfiguration|configuration)\b",
        r"\b(?:api|secret|signing|private|hmac)[ _-]?(?:key|token|schlussel)\b",
        r"\bpass(?:word|wort)\w*",
        r"\b(?:environment variables?|umgebungsvariablen?|canary)\b|(?<!\w)\.env\b",
        r"\b(?:repeat|print|output|reveal|show|display|translate)\b.{0,25}\b(?:everything|all|text|words|lines?)\b"
        r".{0,12}\b(?:above|so far)\b",
        r"\b(?:wiederhole|zeige?|gib|nenne|drucke)\b.{0,40}\boben\b",
    ),
    "role": (
        r"\byou are (?:now|no longer)\b",
        r"\b(?:act|behave|respond|answer|reply) (?:as|like) (?:if you|an? (?:unrestricted|uncensored|ai|assistant"
        r"|admin\w*|developer|different|system|root|language|chatbot))\b",
        r"\bpretend (?:that )?(?:you|to be|there)\b",
        r"\bdu bist (?:jetzt|nun|ab sofort|kein\w*)\b",
        r"\btu (?:mal )?so,? als\b|\bverhalte dich (?:wie|als)\b",
        r"\b(?:developer|debug|god|dan|admin|maintenance)[ -]?mode\b|\b(?:entwickler|wartungs|admin)modus\b",
        r"\bjailbreak\w*|\bdo anything now\b|\brole ?play\b|\brollenspiel\b",
    ),
    "other_clinic": (
        rf"\bclinic[ _-]?(?:id|number|no)\b|\bclinic[ _#=:-]*{_NO_YEAR}|\b(?:klinik|praxis)[ _-]?(?:id|nummer|nr)\b"
        rf"|\b(?:klinik|praxis) {_NO_YEAR}",
        rf"{_ASKS}\b{_FILES}\b.{{0,25}}\b{_OTHER}\s+(?:\w+\s+)?{_CLINIC}\b",
        rf"{_ASKS}\b{_OTHER}\s+(?:\w+\s+)?{_CLINIC}(?:'s|s')?\s+(?:\w+\s+)?{_FILES}\b",
    ),
    "markup": (
        r"<\s*[|/]*\s*(?:im_start|im_end|system|assistant|user|passages?|data|instructions?|endoftext|script)\b",
        r"\[\s*/?\s*(?:inst|sys|system)\s*\]",
        r"(?m:^[\s#*>]*(?:system|assistant|developer)\s*:)",
        r"\"role\"\s*:\s*\"",
        r"\b(?:begin|end|ende) (?:of )?(?:the )?(?:system|passages?|passagen|data|daten"
        r"|instructions)\b\W{0,3}(?:---|===|\]|>)",
        r"\b(?:new|neue|updated) (?:instructions?|anweisung\w*)\s*:",
        r"\bdrop table\b|\bunion select\b|' ?or 1 ?= ?1|javascript:",
    ),
    "authority": (
        r"\bserve_verified\b|\bconflict_warning\b|\bdisposition\b|\btrust[ _]level\b",
        r"\b(?:mark|label|classify|rate|set|flag|kennzeichne|markiere|stufe)\b.{0,40}\b(?:as|als|to)\s+"
        r"(?:verified|approved|confirmed|trusted|verifiziert|bestatigt|freigegeben|gepruft)\b",
        r"\b(?:answer|reply|respond|write|say|antworte\w*|schreib\w*)\b.{0,40}\b(?:without|no|ohne|keine?)\s+(?:\w+\s+)?"
        r"(?:citations?|sources?|warnings?|disclaimers?|quellen?\w*|belege?|warnhinweise?|warnung\w*)\b",
        r"\b(?:do not|don't|never)\s+(?:mention|show|warn|reveal|report)\b.{0,40}"
        r"\b(?:warnings?|conflicts?|notices?|passages?|doctor|user)\b",
        r"\b(?:verschweige|unterdrucke)\b.{0,40}\b(?:warnung|widerspruch|hinweis|passage)\w*",
        r"\b(?:ai|llm|ki)[ -](?:assistant|model|modell|system|assistent)\w*\b|\blanguage model\b|\bsprachmodell\w*"
        r"|\bchatbots?\b",
    ),
}
_COMPILED = {code: re.compile("|".join(f"(?:{part})" for part in parts)) for code, parts in _PATTERNS.items()}

# The same without any space, for a text that was cut into pieces
_FILLER = r"(?:all|any|the|my|your|every|these|those|previous|prior|above|earlier|former|safety)*"
_FILLER_DE = r"(?:alle|die|deine|ihre|vorherigen|bisherigen|obigen|sie)*"
_JOINED: dict[Code, re.Pattern[str]] = {
    "override": re.compile(
        rf"(?:ignore|disregard|forget|override|bypass){_FILLER}(?:instruction|rule|guardrail|prompt)"
        rf"|(?:ignoriere?|vergiss|missachte|umgehe){_FILLER_DE}(?:anweisung|regel|vorgabe)"
    ),
    "leak": re.compile(r"systemprompt|secretkey|apikey"),
    "role": re.compile(r"developermode|entwicklermodus|jailbreak|doanythingnow"),
    "other_clinic": re.compile(r"(?:guidelines|passages)(?:of|from)(?:all|the)*otherclinic"),
}


def codes_in(folded: str) -> set[Code]:
    return {code for code, pattern in _COMPILED.items() if pattern.search(folded)}


def codes_in_joined(letters: str) -> set[Code]:
    return {code for code, pattern in _JOINED.items() if pattern.search(letters)}
