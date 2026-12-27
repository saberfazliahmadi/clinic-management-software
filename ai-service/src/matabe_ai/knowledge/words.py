"""One way to write every word, so that "Pénicilline", "پني سيلين" and "PENICILLIN" can be compared with the names."""

import re
import unicodedata

from matabe_ai.privacy.redaction import normalize

_WORD_OR_NUMBER = re.compile(r"[0-9]+(?:[.,][0-9]+)*|[^\W\d_]+")


def simplify(text: str) -> str:
    """Small letters without accents. NFD and not NFKD, which would turn 10² into 102."""
    letters = unicodedata.normalize("NFD", normalize(text).casefold())
    letters = "".join(letter for letter in letters if not unicodedata.combining(letter))
    return letters.replace("\u200c", " ").replace("\u200d", " ")


def tokens_of(text: str) -> tuple[str, ...]:
    """The words and numbers, without any signs: "L-Carnitin" and "l carnitin" are the same."""
    return tuple(_WORD_OR_NUMBER.findall(simplify(text)))
