"""Writes the invented guidelines as PDF, Word and text files: uv run python -m evaluation.generate

The same bytes on every computer: no date, no random number and nothing compressed. The files are written by hand here,
because the libraries that write PDFs need packages with open advisories."""

import io
import re
import zipfile
from pathlib import Path
from xml.sax.saxutils import escape

from evaluation.corpus import GUIDELINES, LABEL, Guideline, Heading, Items, NextPage, Table, Text

FOLDER = Path(__file__).parent / "fixtures"

_LEFT = 60
_TOP = 780
_LETTERS_IN_A_LINE = 84
_WIDTH_OF_TEXT = 475
_POWER = re.compile(r"\^(\d+)")


def build(guideline: Guideline) -> bytes:
    kind = guideline.file_name.rsplit(".", 1)[1]
    return {"pdf": _pdf_of, "docx": _docx_of, "txt": _txt_of}[kind](guideline)


def main(folder: Path = FOLDER) -> None:
    folder.mkdir(exist_ok=True)
    for guideline in GUIDELINES:
        (folder / guideline.file_name).write_bytes(build(guideline))


class _Page:
    def __init__(self) -> None:
        self.commands: list[str] = []
        self.y: float = _TOP
        self.write(LABEL, _LEFT, 40, 8)

    def write(self, text: str, x: float, y: float, size: float = 10, font: str = "F1") -> None:
        # Printed letters and brackets of PDF: only ( ) and \ have a meaning there
        content = text.replace("\\", r"\\").replace("(", r"\(").replace(")", r"\)")
        self.commands.append(f"BT /{font} {size:g} Tf 1 0 0 1 {x:g} {y:g} Tm ({content}) Tj ET")

    def write_line(self, text: str, x: float) -> None:
        """A power such as 10^9 becomes a small raised number, as in a printed guideline."""
        power = _POWER.search(text)
        if power is None:
            return self.write(text, x, self.y)
        before, after = text[: power.start()], text[power.end() :]
        self.write(before, x, self.y)
        x += _width_of(before)
        self.write(power[1], x, self.y + 4, 7)
        self.write(after, x + 0.7 * _width_of(power[1]), self.y)
        return None


def _width_of(text: str) -> float:
    """With the widths of Helvetica at 10 points, for the letters in front of the only power in the texts."""
    narrow, middle = "ijl.,:;'|!I/ ft", "rckszvxyJ-()"
    return sum(2.78 if letter in narrow else 5 if letter in middle else 5.56 for letter in text)


def _lines_of(text: str) -> list[str]:
    lines = [""]
    for word in text.split(" "):
        if lines[-1] and len(lines[-1]) + 1 + len(word) > _LETTERS_IN_A_LINE:
            lines.append("")
        lines[-1] += (" " if lines[-1] else "") + word
    return lines


def _pages_of(guideline: Guideline) -> list[_Page]:
    page = _Page()
    pages = [page]
    page.write(guideline.title, _LEFT, page.y, 16, "F2")
    page.y -= 36
    for part in guideline.parts:
        match part:
            case Heading():
                page.write(part.text, _LEFT, page.y, 12, "F2")
                page.y -= 20
            case Text():
                for line in _lines_of(part.text):
                    page.write_line(line, _LEFT)
                    page.y -= 13
                page.y -= 12
            case Items():
                for text in part.texts:
                    page.write("\u2022", _LEFT + 10, page.y)
                    page.write(text, _LEFT + 24, page.y)
                    page.y -= 13
                page.y -= 12
            case Table():
                _write_table(page, part)
            case NextPage():
                page = _Page()
                pages.append(page)
    return pages


def _write_table(page: _Page, table: Table) -> None:
    width = _WIDTH_OF_TEXT / len(table.rows[0])
    for number, row in enumerate(table.rows):
        page.commands.append(f"0.5 w {_LEFT - 4:g} {page.y - 5:g} {_WIDTH_OF_TEXT:g} 18 re S")
        for column, text in enumerate(row):
            page.write(text, _LEFT + column * width, page.y, font="F1" if number else "F2")
        page.y -= 18
    page.y -= 14


def _pdf_of(guideline: Guideline) -> bytes:
    return pdf_of(["\n".join(page.commands) for page in _pages_of(guideline)])


def pdf_of(pages: list[str], extra: str = "") -> bytes:
    """A PDF with these commands on its pages."""
    first_page = 5
    kids = " ".join(f"{first_page + 2 * number} 0 R" for number in range(len(pages)))
    objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        f"<< /Type /Pages /Kids [{kids}] /Count {len(pages)} >>",
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>",
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>",
    ]
    for number, content in enumerate(pages):
        objects += [
            f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] {extra}/Resources "
            "<< /Font << /F1 3 0 R /F2 4 0 R >> >> "
            f"/Contents {first_page + 2 * number + 1} 0 R >>",
            f"<< /Length {len(content.encode('cp1252'))} >>\nstream\n{content}\nendstream",
        ]
    file = bytearray(b"%PDF-1.4\n%\xe2\xe3\xcf\xd3\n")
    places = []
    for number, text in enumerate(objects, start=1):
        places.append(len(file))
        file += f"{number} 0 obj\n{text}\nendobj\n".encode("cp1252")
    start = len(file)
    table = "".join(f"{place:010d} 00000 n \n" for place in places)
    file += f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n{table}".encode()
    file += f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{start}\n%%EOF\n".encode()
    return bytes(file)


_WORD = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
_RELATIONS = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
_PACKAGE = "http://schemas.openxmlformats.org/package/2006"
_MAIN_TYPE = "application/vnd.openxmlformats-officedocument.wordprocessingml"
_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n'


def _docx_of(guideline: Guideline) -> bytes:
    body = _word_paragraph(guideline.title, "Title") + _word_paragraph(LABEL)
    for part in guideline.parts:
        match part:
            case Heading():
                body += _word_paragraph(part.text, "Heading1")
            case Text():
                body += _word_paragraph(part.text)
            case Items():
                body += "".join(_word_paragraph(text, "ListBullet") for text in part.texts)
            case Table():
                rows = ("".join(f"<w:tc>{_word_paragraph(cell)}</w:tc>" for cell in row) for row in part.rows)
                body += "<w:tbl>" + "".join(f"<w:tr>{row}</w:tr>" for row in rows) + "</w:tbl>"
            case NextPage():
                body += '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'
    names = {"Title": "Title", "Heading1": "heading 1", "ListBullet": "List Bullet"}
    styles = "".join(
        f'<w:style w:type="paragraph" w:styleId="{key}"><w:name w:val="{name}"/></w:style>'
        for key, name in names.items()
    )
    return zip_of(
        {
            "[Content_Types].xml": f'{_XML}<Types xmlns="{_PACKAGE}/content-types">'
            f'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            f'<Override PartName="/word/document.xml" ContentType="{_MAIN_TYPE}.document.main+xml"/>'
            f'<Override PartName="/word/styles.xml" ContentType="{_MAIN_TYPE}.styles+xml"/>'
            f'<Override PartName="/word/header1.xml" ContentType="{_MAIN_TYPE}.header+xml"/></Types>',
            "_rels/.rels": f'{_XML}<Relationships xmlns="{_PACKAGE}/relationships"><Relationship Id="rId1" '
            f'Type="{_RELATIONS}/officeDocument" Target="word/document.xml"/></Relationships>',
            "word/_rels/document.xml.rels": f'{_XML}<Relationships xmlns="{_PACKAGE}/relationships">'
            f'<Relationship Id="rId1" Type="{_RELATIONS}/styles" Target="styles.xml"/>'
            f'<Relationship Id="rId2" Type="{_RELATIONS}/header" Target="header1.xml"/></Relationships>',
            "word/document.xml": f'{_XML}<w:document {_WORD} xmlns:r="{_RELATIONS}"><w:body>{body}<w:sectPr>'
            '<w:headerReference w:type="default" r:id="rId2"/></w:sectPr></w:body></w:document>',
            "word/styles.xml": f"{_XML}<w:styles {_WORD}>{styles}</w:styles>",
            "word/header1.xml": f"{_XML}<w:hdr {_WORD}>{_word_paragraph(LABEL)}</w:hdr>",
        }
    )


def _word_paragraph(text: str, style: str | None = None) -> str:
    properties = f'<w:pPr><w:pStyle w:val="{style}"/></w:pPr>' if style else ""
    return f'<w:p>{properties}<w:r><w:t xml:space="preserve">{escape(text)}</w:t></w:r></w:p>'


def zip_of(files: dict[str, str]) -> bytes:
    file = io.BytesIO()
    with zipfile.ZipFile(file, "w", zipfile.ZIP_STORED) as archive:
        for name, content in files.items():
            entry = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
            # Otherwise the file says on which system it was made
            entry.create_system = 0
            archive.writestr(entry, content.encode())
    return file.getvalue()


def _txt_of(guideline: Guideline) -> bytes:
    paragraphs = [guideline.title, LABEL]
    for part in guideline.parts:
        match part:
            case Heading() | Text():
                paragraphs.append(part.text)
            case Items():
                paragraphs += [f"- {text}" for text in part.texts]
            case _:
                raise ValueError("not in a text file")
    return ("\n\n".join(paragraphs) + "\n").encode()


if __name__ == "__main__":
    main()
