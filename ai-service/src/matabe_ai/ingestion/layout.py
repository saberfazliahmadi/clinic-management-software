"""Puts the pieces of text of a PDF together again. The file has only positions: no lines, no paragraphs, no tables.

The pieces stay in the order of the file, because it is the order of reading also for two columns. When it is not clear
if two lines belong together they are joined: a sentence that is too long can be read, but one without its "not" is
dangerous."""

import re
from collections import Counter
from dataclasses import dataclass, replace
from itertools import pairwise

from matabe_ai.ingestion.document import Block, clean, level_of, raise_digits, row_text

_MARKER = re.compile(r"(?:(\d{1,2})[.)]|[a-z]\)|[•▪◦‣*–-])(?=\s|$)")
_END_OF_SENTENCE = (".", "!", "?", ":", ";")
_LINES_OF_A_CELL = 8


@dataclass(frozen=True)
class Piece:
    text: str
    x: float
    # From the bottom of the page
    y: float
    width: float
    size: float
    bold: bool = False

    @property
    def end(self) -> float:
        return self.x + self.width


@dataclass
class _Paragraph:
    first: Piece
    last: Piece
    # The end of the widest line
    right: float
    texts: list[str]
    page: int
    kind: str = "paragraph"
    number: int | None = None


def read_pages(pages: list[list[Piece]]) -> list[Block]:
    lines = [_segments_of(page) for page in pages]
    lines = _without_running_lines(lines)
    body_size = _size_of_most_letters(lines)

    blocks: list[Block] = []
    paragraph: _Paragraph | None = None

    def finish() -> None:
        nonlocal paragraph
        if paragraph is not None and any(paragraph.texts):
            blocks.append(_block_of(paragraph, body_size))
        paragraph = None

    for number, page in enumerate(lines, start=1):
        spacing = _spacing_of(page)
        for item in _tables_and_lines(page):
            if isinstance(item, list):
                finish()
                blocks += [Block("table_row", text, number) for text in _rows_of(item)]
                continue
            marker = _MARKER.match(item.text)
            if paragraph is not None and _belongs_to(paragraph, item, marker, number, spacing, body_size):
                paragraph.texts.append(item.text)
                paragraph.last = item
                paragraph.right = max(paragraph.right, item.end)
                continue
            finish()
            paragraph = _Paragraph(item, item, item.end, [item.text], number)
            if marker and not _is_heading(item, body_size):
                paragraph.kind = "list_item"
                paragraph.texts = [item.text[marker.end() :].strip()]
                paragraph.number = int(marker[1]) if marker[1] else None
    finish()
    return blocks


def _segments_of(page: list[Piece]) -> list[Piece]:
    """Joins the pieces that follow each other in one line without a wide gap."""
    segments: list[Piece] = []
    for piece in page:
        if not piece.text.strip():
            continue
        last = segments[-1] if segments else None
        if last is not None:
            gap = piece.x - last.end
            is_raised = piece.size < 0.9 * last.size and 0.1 * last.size < piece.y - last.y < 0.7 * last.size
            if is_raised and abs(gap) < 0.4 * last.size:
                text = last.text.rstrip() + raise_digits(piece.text)
                segments[-1] = replace(last, text=text, width=piece.end - last.x)
                continue
            if abs(piece.y - last.y) < 0.2 * last.size and -0.5 * last.size < gap < last.size:
                text = last.text + (" " if gap > 0.15 * last.size else "") + piece.text
                segments[-1] = replace(last, text=text, width=piece.end - last.x, bold=last.bold and piece.bold)
                continue
        segments.append(piece)
    return [replace(segment, text=clean(segment.text)) for segment in segments]


def _without_running_lines(pages: list[list[Piece]]) -> list[list[Piece]]:
    """Leaves out what is printed at the top or the bottom of more than half of the pages, with any page number."""

    def keys_of(page: list[Piece]) -> dict[Piece, tuple[str, int]]:
        heights = sorted({round(piece.y) for piece in page})
        edges = {*heights[:2], *heights[-2:]}
        return {
            piece: (re.sub(r"\d+", "0", piece.text), round(piece.y / 3)) for piece in page if round(piece.y) in edges
        }

    keys = [keys_of(page) for page in pages]
    counts = Counter(key for page in keys for key in set(page.values()))
    repeated = {key for key, count in counts.items() if count >= 2 and count > len(pages) / 2}
    return [
        [piece for piece in page if page_keys.get(piece) not in repeated]
        for page, page_keys in zip(pages, keys, strict=True)
    ]


def _size_of_most_letters(pages: list[list[Piece]]) -> float:
    sizes: Counter[float] = Counter()
    for page in pages:
        for piece in page:
            sizes[round(piece.size, 1)] += len(piece.text)
    return sizes.most_common(1)[0][0] if sizes else 0


def _spacing_of(page: list[Piece]) -> float:
    """The usual distance of two lines, in sizes of the letters."""
    distances = Counter(
        round((above.y - below.y) / above.size, 1)
        for above, below in pairwise(page)
        if 0.8 * above.size < above.y - below.y < 3 * above.size
    )
    most = max(distances.values(), default=0)
    usual = min((distance for distance, count in distances.items() if count == most), default=1.2)
    return min(max(usual, 1.0), 2.1)


def _is_same_line(first: Piece, second: Piece) -> bool:
    return abs(first.y - second.y) < 0.2 * first.size


def _is_in_same_column(first: Piece, second: Piece) -> bool:
    return first.x < second.end and second.x < first.end


def _starts_a_row(page: list[Piece], start: int) -> bool:
    """If a cell to the right begins at the same height, after the other lines of this cell."""
    first = page[start]
    last = first
    for piece in page[start + 1 : start + 1 + _LINES_OF_A_CELL]:
        if _is_same_line(first, piece) and piece.x > first.end:
            return True
        if not (_is_in_same_column(first, piece) and 0 < last.y - piece.y < 2 * last.size):
            return False
        last = piece
    return False


def _tables_and_lines(page: list[Piece]) -> list[Piece | list[list[list[Piece]]]]:
    """A table is a list of rows with cells with lines, everything else is one line."""
    items: list[Piece | list[list[list[Piece]]]] = []
    position = 0
    while position < len(page):
        rows, after = _table_at(page, position)
        if len(rows) >= 2 and not all(_MARKER.fullmatch(row[0][0].text) for row in rows):
            items.append(rows)
            position = after
            continue
        line = page[position]
        position += 1
        while position < len(page) and _is_same_line(line, page[position]) and page[position].x > line.x:
            more = page[position]
            line = replace(line, text=f"{line.text} {more.text}", width=more.end - line.x, bold=line.bold and more.bold)
            position += 1
        items.append(line)
    return items


def _table_at(page: list[Piece], start: int) -> tuple[list[list[list[Piece]]], int]:
    rows: list[list[list[Piece]]] = []
    position = start
    # The first row has cells of one line. Two columns of text never have two lines of the same height in a row
    if position + 1 >= len(page) or not (
        _is_same_line(page[position], page[position + 1]) and page[position + 1].x > page[position].end
    ):
        return rows, start
    while position < len(page) and _starts_a_row(page, position):
        if rows and not 0 < rows[-1][0][0].y - page[position].y < 20 * page[position].size:
            break
        row = [[page[position]]]
        position += 1
        while position < len(page):
            piece = page[position]
            last = row[-1][-1]
            if _is_same_line(row[0][0], piece) and piece.x > last.x:
                row.append([piece])
            elif (
                _is_in_same_column(row[-1][0], piece)
                and 0 < last.y - piece.y < 2 * last.size
                and not _starts_a_row(page, position)
            ):
                row[-1].append(piece)
            else:
                break
            position += 1
        rows.append(row)
    return rows, position


def _rows_of(table: list[list[list[Piece]]]) -> list[str]:
    def text_of(cell: list[Piece]) -> str:
        return _joined([line.text for line in cell])

    names = None
    # After the end of a page the first row can be a normal one, and wrong names would be worse than none
    if all(line.bold for cell in table[0] for line in cell):
        names = [text_of(cell) for cell in table[0]]
        table = table[1:]
    return [row_text([text_of(cell) for cell in row], names) for row in table]


def _is_heading(line: Piece, body_size: float) -> bool:
    if len(line.text) > 160:
        return False
    is_larger = line.size >= 1.12 * body_size
    return is_larger or (line.bold and len(line.text) <= 100 and not line.text.endswith((".", ",", ";")))


def _belongs_to(
    paragraph: _Paragraph,
    line: Piece,
    marker: re.Match[str] | None,
    page: int,
    spacing: float,
    body_size: float,
) -> bool:
    last = paragraph.last
    distance = last.y - line.y
    is_next_line = page == paragraph.page and 0 < distance <= 1.35 * spacing * last.size
    has_ended = last.text.endswith(_END_OF_SENTENCE)
    if abs(line.size - last.size) > 0.1 * last.size or line.bold != last.bold:
        # One word in bold letters at the start of a line changes nothing in the middle of a sentence
        if _is_heading(last, body_size) or _is_heading(line, body_size) or has_ended or not is_next_line:
            return False
    elif _is_heading(last, body_size):
        return is_next_line and not re.match(r"\d", line.text)
    if marker and (has_ended or not is_next_line or marker[1] is None):
        return False
    if marker and paragraph.kind == "list_item" and paragraph.number is not None:
        return int(marker[1]) != paragraph.number + 1
    if not is_next_line:
        # The next column or the next page. Anything else is a gap between two paragraphs
        return not has_ended and (page != paragraph.page or distance <= 0)
    if last.text.endswith(("-", ",")) or not line.text[:1].isupper():
        return True
    # The first word would have had enough room in the line before, so the line was ended on purpose
    first_word = line.width * (len(line.text.split(" ")[0]) + 1) / max(len(line.text), 1)
    # Only the lines next to it count: another part of the page can be wider
    room = max(paragraph.right, line.end) - last.end
    return first_word > 0.8 * room


def _joined(lines: list[str]) -> str:
    parts = lines[:1]
    for before, line in pairwise(lines):
        if not re.search(r"[^\W\d_]-$", before) or re.match(r"(?:und|oder|bzw|sowie|bis|and|or|to)\b", line):
            parts.append(" ")
        elif line[:1].islower():
            # A word that was divided. Quelvatrin-Tabletten keeps its hyphen
            parts[-1] = parts[-1][:-1]
        parts.append(line)
    return "".join(parts)


def _block_of(paragraph: _Paragraph, body_size: float) -> Block:
    text = clean(_joined(paragraph.texts))
    if paragraph.kind == "paragraph" and _is_heading(paragraph.first, body_size) and len(text) <= 300:
        return Block("heading", text, paragraph.page, level_of(text))
    return Block("list_item" if paragraph.kind == "list_item" else "paragraph", text, paragraph.page)
