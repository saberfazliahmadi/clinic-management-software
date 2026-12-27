"""Word files. What python-docx leaves out without a word is reported here, or the file is refused."""

import io
import zipfile
from collections.abc import Iterator

import docx
from docx.oxml.xmlchemy import BaseOxmlElement
from docx.table import Table
from docx.text.hyperlink import Hyperlink
from docx.text.paragraph import Paragraph
from docx.text.run import Run

from matabe_ai.ingestion.document import Block, Document, RefusedDocumentError, clean, level_of, raise_digits, row_text

MAX_FILES = 2_000
MAX_BYTES_INSIDE = 50_000_000

_W = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
_OPEN_CHANGES = [_W + tag for tag in ("ins", "del", "moveFrom", "moveTo")]


def read_word(content: bytes) -> Document:
    _check_archive(content)
    try:
        document = docx.Document(io.BytesIO(content))
        body = document.element.body
        has_doctype = bool(body.getroottree().docinfo.doctype)
        content_blocks = list(document.iter_inner_content())
    except Exception:  # noqa: BLE001
        # python-docx has no error of its own for most broken files
        raise RefusedDocumentError("unreadable") from None
    if has_doctype:
        raise RefusedDocumentError("unreadable")
    if next(body.iter(*_OPEN_CHANGES), None) is not None:
        raise RefusedDocumentError("tracked_changes")

    left_out: set[str] = _parts_left_out(body)
    blocks: list[Block] = []
    for item in content_blocks:
        if isinstance(item, Table):
            blocks += _rows_of(item, left_out)
        else:
            text = _text_of(item, left_out)
            if text:
                blocks.append(_block_of(item, text))
    return Document(blocks, parts_not_read=sorted(left_out))


def _check_archive(content: bytes) -> None:
    """The sizes come from the list of the archive. Python stops there, so a wrong size is no way in."""
    try:
        with zipfile.ZipFile(io.BytesIO(content)) as archive:
            files = archive.infolist()
    except (zipfile.BadZipFile, ValueError, NotImplementedError, OSError):
        raise RefusedDocumentError("unreadable") from None
    if any(file.flag_bits & 1 for file in files):
        raise RefusedDocumentError("encrypted")
    if len(files) > MAX_FILES or sum(file.file_size for file in files) > MAX_BYTES_INSIDE:
        raise RefusedDocumentError("too_large_inside")


def _parts_left_out(body: BaseOxmlElement) -> set[str]:
    codes = {
        "text_boxes": body.iter(_W + "txbxContent"),
        "footnotes": body.iter(_W + "footnoteReference", _W + "endnoteReference"),
        "pictures": body.iter(_W + "drawing"),
        "nested_tables": (table for cell in body.iter(_W + "tc") for table in cell.iterchildren(_W + "tbl")),
        "content_controls": (control for control in body.iter(_W + "sdt") if not _is_table_of_contents(control)),
    }
    return {code for code, elements in codes.items() if next(iter(elements), None) is not None}


def _is_table_of_contents(control: BaseOxmlElement) -> bool:
    return any(gallery.get(_W + "val") == "Table of Contents" for gallery in control.iter(_W + "docPartGallery"))


def _runs_of(paragraph: Paragraph) -> Iterator[Run]:
    for item in paragraph.iter_inner_content():
        if isinstance(item, Hyperlink):
            yield from item.runs
        else:
            yield item


def _text_of(paragraph: Paragraph, left_out: set[str]) -> str:
    text = ""
    for run in _runs_of(paragraph):
        if not run.text:
            continue
        if run.font.hidden:
            left_out.add("hidden_text")
        elif run.font.strike or run.font.double_strike:
            left_out.add("struck_text")
        else:
            text += raise_digits(run.text) if run.font.superscript else run.text
    return clean(text)


def _block_of(paragraph: Paragraph, text: str) -> Block:
    # python-docx gives the English names also for a file of a German Word
    style = (paragraph.style.name or "").lower() if paragraph.style is not None else ""
    if style == "title":
        return Block("heading", text, level=1)
    if style.startswith("heading"):
        number = style.removeprefix("heading").strip()
        return Block("heading", text, level=max(int(number) if number.isdigit() else 1, level_of(text)))
    is_item = style.startswith("list") or paragraph._p.find(f"{_W}pPr/{_W}numPr") is not None
    return Block("list_item" if is_item else "paragraph", text)


def _rows_of(table: Table, left_out: set[str]) -> list[Block]:
    names: list[str] | None = None
    blocks: list[Block] = []
    for number, row in enumerate(table.rows):
        # A merged cell comes once for every column
        cells = list({id(cell._tc): cell for cell in row.cells}.values())
        texts = [clean(" ".join(_text_of(paragraph, left_out) for paragraph in cell.paragraphs)) for cell in cells]
        if number == 0 and row._tr.find(f"{_W}trPr/{_W}tblHeader") is not None:
            names = texts
        elif any(texts):
            blocks.append(Block("table_row", row_text(texts, names)))
    return blocks
