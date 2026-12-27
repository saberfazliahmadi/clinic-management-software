"""What every kind of file is turned into."""

import re
import unicodedata
from dataclasses import dataclass, field
from typing import Literal

BlockKind = Literal["heading", "paragraph", "list_item", "table_row"]

_LETTERS = str.maketrans(
    {
        "\ufb00": "ff",
        "\ufb01": "fi",
        "\ufb02": "fl",
        "\ufb03": "ffi",
        "\ufb04": "ffl",
        "\ufb05": "st",
        "\ufb06": "st",
        # Marks where a word may be divided, and signs without a width
        "\u00ad": None,
        "\u200b": None,
        "\ufeff": None,
    }
)
_RAISED = str.maketrans("0123456789+-\u2212", "⁰¹²³⁴⁵⁶⁷⁸⁹⁺⁻⁻")


class RefusedDocumentError(Exception):
    """The file can not be read. Only a fixed code, because a message of a parser can hold a part of the file."""

    def __init__(self, problem: str) -> None:
        super().__init__(problem)
        self.problem = problem


@dataclass(frozen=True)
class Block:
    kind: BlockKind
    text: str
    # Counted from 1. Word and text files have no fixed pages
    page: int | None = None
    level: int = 0


@dataclass
class Document:
    blocks: list[Block]
    page_count: int | None = None
    # Pages with a picture, turned text or signs that nobody can read
    pages_not_read: list[int] = field(default_factory=list)
    # Codes of the parts of a Word file that are not in the blocks
    parts_not_read: list[str] = field(default_factory=list)


def clean(text: str) -> str:
    """The letters stay, only the ways to print them and the spaces become the usual ones."""
    text = re.sub(r"\s+", " ", text.translate(_LETTERS)).strip()
    return text if text.isascii() and text.isprintable() else "".join(map(_visible, text))


def _visible(letter: str) -> str:
    """Laravel saves only signs up to U+FFFF. A sign that is lost there or that nobody can see leaves a mark."""
    if letter > "\uffff":
        letter = unicodedata.normalize("NFKC", letter)
    if any(part > "\uffff" or unicodedata.category(part) == "Cc" for part in letter):
        return "\ufffd"
    return "" if unicodedata.category(letter[0]) == "Cf" else letter


def raise_digits(text: str) -> str:
    """10 with a raised 9 is not 109. A raised text without digits only gets a sign."""
    text = text.strip()
    return text.translate(_RAISED) if re.fullmatch(r"[0-9+\-\u2212]+", text) else "^" + text if text else ""


def level_of(heading: str) -> int:
    """2.1 is one level below 2."""
    number = re.match(r"\d+(?:\.\d+)*", heading)
    return number[0].count(".") + 1 if number else 1


def row_text(cells: list[str], names: list[str] | None) -> str:
    if names is not None and len(names) == len(cells):
        return " | ".join(f"{name}: {cell}" if name else cell for name, cell in zip(names, cells, strict=True) if cell)
    return " | ".join(cell for cell in cells if cell)
