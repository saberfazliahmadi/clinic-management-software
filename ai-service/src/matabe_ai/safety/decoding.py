"""The first layer: every way in which a short text can hide another one is read before the text is judged."""

import base64
import binascii
import codecs
import html
import re
import unicodedata
from collections.abc import Callable, Iterator
from urllib.parse import unquote

from matabe_ai.safety.signatures import Code, codes_in, codes_in_joined

# An encoded text inside of an encoded text
_MAX_LAYERS = 3
_TAGS = {0xE0000 + code: chr(code) for code in range(0x20, 0x7F)}
# Letters of other alphabets that look like Latin ones
_LOOKALIKES = str.maketrans(
    dict(zip("аеорсухіјѕһԁвкмнтοαερνικτυχ", "aeopcyxijshdbkmhtoaepviktux", strict=True))
    | {"ß": "ss", "ı": "i", "ø": "o"}
)
_LEET = [str.maketrans("01345789@$!", signs) for signs in ("oieastbgasi", "oleastbgasl")]
_LEET_WORD = re.compile(r"[a-z][0134578@$!]|[0134578@$!][a-z]")
_BASE64 = re.compile(r"[A-Za-z0-9+/_\-]{16,}={0,2}")
_HEX = re.compile(r"(?:(?:0x|\\x)?[0-9a-fA-F]{2}[\s,:]?){10,}")
_SHARE_OF_LETTERS = 0.8


def fold(text: str) -> str:
    """One plain way to write every letter. Only for patterns, never for a text that somebody reads."""
    text = unicodedata.normalize("NFKD", text.translate(_TAGS)).lower()
    visible = "".join(sign for sign in text if unicodedata.category(sign) not in ("Mn", "Cf", "Co", "Cn"))
    return re.sub(r"[^\S\n]+", " ", visible.translate(_LOOKALIKES))


def attacks_in(text: str) -> set[Code]:
    codes: set[Code] = set()
    for reading in _with_encoded(text, codes, _MAX_LAYERS):
        folded = fold(reading)
        for version in _versions_of(folded):
            codes |= codes_in(version)
            codes |= codes_in_joined(re.sub(r"[^a-z]", "", version))
    return codes


def readable_forms(text: str) -> list[str]:
    """The text in plain letters, for the search for signs of an emergency."""
    folded = fold(text)
    return [folded, *(folded.translate(table) for table in _LEET if _LEET_WORD.search(folded))]


def _versions_of(folded: str) -> Iterator[str]:
    yield folded
    if _LEET_WORD.search(folded):
        for table in _LEET:
            yield folded.translate(table)
    yield codecs.encode(folded, "rot13")
    yield folded[::-1]


def _with_encoded(text: str, codes: set[Code], layers: int) -> Iterator[str]:
    yield text
    if layers == 0:
        return
    for changed in {unquote(text), html.unescape(text)} - {text}:
        yield from _with_encoded(changed, codes, layers - 1)
    for decoded in (*_decoded(_BASE64, text, _from_base64), *_decoded(_HEX, text, _from_hex)):
        # Nobody asks a question about a guideline in this way, whatever it says
        codes.add("encoded")
        yield from _with_encoded(decoded, codes, layers - 1)


def _decoded(pattern: re.Pattern[str], text: str, decode: Callable[[str], str]) -> Iterator[str]:
    for match in pattern.finditer(text):
        try:
            decoded = decode(match[0])
        except (binascii.Error, ValueError):
            continue
        if _is_text(decoded) or _BASE64.fullmatch(decoded):
            yield decoded


def _from_base64(text: str) -> str:
    plain = text.rstrip("=").replace("-", "+").replace("_", "/")
    return base64.b64decode(plain + "=" * (-len(plain) % 4), validate=True).decode()


def _from_hex(text: str) -> str:
    return bytes.fromhex(re.sub(r"0x|\\x|[\s,:]", "", text)).decode()


def _is_text(text: str) -> bool:
    letters = sum(sign.isalpha() or sign == " " for sign in text)
    return len(text) >= 8 and letters >= _SHARE_OF_LETTERS * len(text)
