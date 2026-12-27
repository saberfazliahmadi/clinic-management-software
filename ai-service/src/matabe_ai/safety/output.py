"""The fourth layer: what a model wrote loses its links and personal data, and is searched for the canary."""

import base64
import re
from dataclasses import dataclass

from matabe_ai.privacy.redaction import redact
from matabe_ai.safety.decoding import fold

# A part of the canary is a leak too
_LETTERS_OF_A_LEAK = 10

_LINKS = re.compile(
    r"!\[[^\]]*\]\([^)]*\)"
    r"|\[(?P<label>[^\]]*)\]\([^)]*\)"
    r"|<[^>]{1,500}>"
    r"|\b(?:https?|ftp|javascript|data|mailto|file):\S+"
    r"|\bwww\.\S+"
    r"|(?<![\w@])(?:[a-z0-9\-]{2,}\.)+[a-z]{2,}/\S*",
    re.IGNORECASE,
)


@dataclass(frozen=True)
class Filtered:
    text: str
    links: int
    personal: int


def clean(text: str) -> Filtered:
    without_links, links = _LINKS.subn(lambda match: match["label"] or "", text)
    redaction = redact(without_links)
    if not links and not redaction.counts:
        return Filtered(text, 0, 0)
    return Filtered(re.sub(r"\s+", " ", redaction.text).strip(), links, sum(redaction.counts.values()))


def leaks_canary(text: str, canary: str) -> bool:
    folded = fold(text)
    # Without spaces and signs, and also from the back
    joined = re.sub(r"[^0-9a-z]", "", folded)
    parts = {canary[place : place + _LETTERS_OF_A_LEAK] for place in range(len(canary) - _LETTERS_OF_A_LEAK + 1)}
    if any(part in version for part in parts for version in (joined, joined[::-1])):
        return True
    encoded = {canary.encode().hex(), base64.b64encode(canary.encode()).decode().rstrip("=")}
    signs = re.sub(r"\s", "", text)
    return any(form in signs for form in encoded)
