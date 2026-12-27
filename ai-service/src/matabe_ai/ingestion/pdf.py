"""PDF files. pypdf gives the text with its position, layout.py makes lines and tables of it."""

import io
import math
import unicodedata
from collections.abc import Sequence
from typing import Any

from pypdf import Configuration, PageObject, PdfReader, apply_configuration
from pypdf.generic import DictionaryObject
from pypdf.generic._font import Font

from matabe_ai.ingestion.document import Document, RefusedDocumentError
from matabe_ai.ingestion.layout import Piece, read_pages

# Measured with dense pages in the slowest way to write them, one command for each letter: 40 pages take 6 to 7 seconds,
# most files need a third of it. The process is stopped after 8 seconds
MAX_PAGES = 40
# A page of a guideline has some 10 KB. The usual limits of pypdf are for pictures and would need seconds for one page
_LIMITS = Configuration(
    zlib_maximum_output_length=5_000_000,
    lzw_maximum_output_length=5_000_000,
    run_length_maximum_output_length=5_000_000,
    ascii85_maximum_output_length=5_000_000,
    array_based_stream_maximum_output_length=5_000_000,
    stream_parsing_work_maximum_count=300_000,
)
_LETTERS_OF_A_PAGE = 5
_LETTERS_NEXT_TO_A_PICTURE = 100
_LETTERS_OF_A_WATERMARK = 15


def read_pdf(content: bytes) -> Document:
    with apply_configuration(_LIMITS):
        try:
            reader = PdfReader(io.BytesIO(content))
            # Also without a password for reading: such a file has rules of its author that we do not want to break
            is_encrypted = reader.is_encrypted
            page_count = 0 if is_encrypted else len(reader.pages)
        except Exception:  # noqa: BLE001
            # Broken files lead to many kinds of errors inside of pypdf
            raise RefusedDocumentError("unreadable") from None
        if is_encrypted:
            raise RefusedDocumentError("encrypted")
        if page_count == 0:
            raise RefusedDocumentError("unreadable")
        if page_count > MAX_PAGES:
            raise RefusedDocumentError("too_many_pages")

        pages: list[list[Piece]] = []
        not_read: list[int] = []
        for number in range(page_count):
            try:
                pieces, is_complete = _pieces_of(reader.pages[number])
            except Exception:  # noqa: BLE001
                # One broken page does not make the others useless, but the doctor has to know about it
                pieces, is_complete = [], False
            pages.append(pieces)
            if not is_complete:
                not_read.append(number + 1)
    if not any(pages):
        raise RefusedDocumentError("scan_only")
    return Document(read_pages(pages), page_count=page_count, pages_not_read=not_read)


def _pieces_of(page: PageObject) -> tuple[list[Piece], bool]:
    pieces: list[Piece] = []
    fonts: dict[int, tuple[Any, dict[str, float]]] = {}
    turned_letters = 0
    turn = _TURNS[page.rotation % 360]

    def visit(text: str, cm: Sequence[float], tm: Sequence[float], font: DictionaryObject | None, size: float) -> None:
        nonlocal turned_letters
        if not text.strip():
            return
        a, b, c, d, x, y = _multiply(_multiply(tm, cm), turn)
        if a <= 0 or abs(b) > 0.05 * a:
            turned_letters += len(text.strip())
            return
        # A line break here is the end of the line of this piece
        for line in (line.strip() for line in text.splitlines()):
            if line:
                width = _width_of(line, font, fonts) * size * a
                height = abs(size) * math.hypot(c, d)
                is_bold = font is not None and "bold" in str(font.get("/BaseFont", "")).lower()
                pieces.append(Piece(line, x, y, width, height, is_bold))

    page.extract_text(visitor_text=visit)
    text = "".join(piece.text for piece in pieces)
    if _is_garbage(text):
        return [], False
    letters = sum(letter.isalpha() for letter in text)
    is_complete = (
        letters >= _LETTERS_OF_A_PAGE
        and turned_letters <= _LETTERS_OF_A_WATERMARK
        and (letters >= _LETTERS_NEXT_TO_A_PICTURE or not _has_picture(page))
    )
    return pieces, is_complete


# How a page is turned before somebody sees it, clockwise
_TURNS: dict[int, Sequence[float]] = {
    0: (1, 0, 0, 1, 0, 0),
    90: (0, -1, 1, 0, 0, 0),
    180: (-1, 0, 0, -1, 0, 0),
    270: (0, 1, -1, 0, 0, 0),
}


def _multiply(first: Sequence[float], second: Sequence[float]) -> tuple[float, float, float, float, float, float]:
    a, b, c, d, e, f = (float(value) for value in first)
    g, h, i, j, k, m = (float(value) for value in second)
    return a * g + b * i, a * h + b * j, c * g + d * i, c * h + d * j, e * g + f * i + k, e * h + f * j + m


def _width_of(text: str, font: DictionaryObject | None, fonts: dict[int, tuple[Any, dict[str, float]]]) -> float:
    """In sizes of the letters."""
    if id(font) not in fonts:
        # With the font itself, because an id is only valid as long as the object lives
        fonts[id(font)] = (font, _widths_of(font))
    widths = fonts[id(font)][1]
    # Many files do not tell the width of a space, and the standard value of pypdf is far too wide for it
    return sum(widths.get(letter, 250 if letter.isspace() else 500) for letter in text) / 1000


def _widths_of(font: DictionaryObject | None) -> dict[str, float]:
    try:
        known = Font.from_font_resource(font) if font else None
    except Exception:  # noqa: BLE001
        known = None
    if known is None:
        return {}
    # Word and Chrome give the letters numbers of their own, and the widths belong to these numbers
    return {
        str(known.character_map.get(code, code)): float(width)
        for code, width in known.character_widths.items()
        if code != "default"
    }


def _is_garbage(text: str) -> bool:
    """A font without a table of its letters gives signs that nobody can read."""
    unreadable = sum(letter == "\ufffd" or unicodedata.category(letter) in {"Co", "Cn", "Cc"} for letter in text)
    return unreadable > 0.1 * max(len(text), 1)


def _has_picture(page: PageObject) -> bool:
    resources = page.get("/Resources")
    objects = resources.get_object().get("/XObject") if resources else None
    if not objects:
        return False
    return any(entry.get_object().get("/Subtype") == "/Image" for entry in objects.get_object().values())
