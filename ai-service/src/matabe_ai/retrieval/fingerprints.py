"""Tells if Laravel and this service speak about the same passages.

GuidelineIndex.php does the same. contracts/guideline_ask_v1.json has examples for both sides."""

import hashlib
from collections.abc import Iterable


def _sha256(text: str) -> str:
    return hashlib.sha256(text.encode()).hexdigest()


def sha256_of_entry(
    *,
    text: str,
    section: str | None,
    title: str,
    year: int,
    language: str,
    kind: str,
    population: str,
    guideline_population: str,
    trust_level: int,
) -> str:
    """The free texts are hashed first, so that no line break in them can look like the next field."""
    fields = [
        "matabe-ai-guideline-entry-v1",
        _sha256(text),
        "-" if section is None else _sha256(section),
        _sha256(title),
        str(year),
        language,
        kind,
        population,
        guideline_population,
        str(trust_level),
    ]
    return _sha256("\n".join(fields))


def version_of(entries: Iterable[tuple[int, str]]) -> str:
    lines = [f"{number}:{sha256}" for number, sha256 in sorted(entries)]
    return _sha256("\n".join(["matabe-ai-guideline-index-v1", *lines]))
