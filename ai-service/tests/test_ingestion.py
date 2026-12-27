"""Reading PDF, Word and text files, also those that try to do harm or that would lose a part of the text."""

import io
import zipfile

import pytest
from pypdf import PdfReader, PdfWriter

from evaluation.generate import FOLDER, pdf_of, zip_of
from matabe_ai.ingestion.document import Block, Document, RefusedDocumentError, clean
from matabe_ai.ingestion.reader import MAX_PAGES, read_document

W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'


def fixture(name: str) -> bytes:
    return (FOLDER / name).read_bytes()


def problem_of(kind: str, content: bytes) -> str:
    with pytest.raises(RefusedDocumentError) as error:
        read_document(kind, content)
    return error.value.problem


def line(text: str, x: int = 50, y: int = 700, matrix: str = "1 0 0 1") -> str:
    return f"BT /F1 10 Tf {matrix} {x} {y} Tm ({text}) Tj ET"


def word_of(body: str, **files: str) -> bytes:
    with zipfile.ZipFile(io.BytesIO(fixture("nebrulan_kinder_2023_de.docx"))) as archive:
        content = {name: archive.read(name).decode() for name in archive.namelist()}
    content["word/document.xml"] = f"<w:document {W}><w:body>{body}</w:body></w:document>"
    return zip_of(content | {name.replace("__", "/").replace("_xml", ".xml"): text for name, text in files.items()})


def run(text: str, properties: str = "") -> str:
    return f'<w:r><w:rPr>{properties}</w:rPr><w:t xml:space="preserve">{text}</w:t></w:r>'


def test_a_pdf_with_sections_and_a_table() -> None:
    document = read_document("pdf", fixture("quelvatrin_2025_de.pdf"))

    assert (document.page_count, document.pages_not_read, document.parts_not_read) == (2, [], [])
    assert document.blocks[:5] == [
        Block("heading", "Beispielleitlinie Quelvatrin 2025", 1, level=1),
        Block("heading", "1 Dosierung", 1, level=1),
        Block(
            "paragraph",
            "Erwachsene sollen Quelvatrin mit einer Startdosis von 5 mg täglich erhalten. Die Tageshöchstdosis für "
            "Erwachsene beträgt 20 mg. Die frühere Höchstdosis von 40 mg soll nicht mehr verwendet werden.",
            1,
        ),
        Block("heading", "1.1 Niereninsuffizienz", 1, level=2),
        Block("table_row", "Filtrationsrate: über 60 ml/min | Startdosis: 5 mg | Höchstdosis pro Tag: 20 mg", 1),
    ]
    assert any("unter 3 x 10⁹/l soll" in block.text for block in document.blocks)
    assert Block("list_item", "Schwangerschaft", 2) in document.blocks


def test_a_word_file_with_sections_a_list_and_a_table() -> None:
    document = read_document("docx", fixture("nebrulan_erwachsene_2023_de.docx"))

    assert (document.page_count, document.pages_not_read, document.parts_not_read) == (None, [], [])
    assert document.blocks[2:] == [
        Block("heading", "1 Dosierung", level=1),
        Block("paragraph", "Erwachsene sollen einmal täglich 30 mg Nebrulan erhalten."),
        # The names of the columns are not marked as such in this file
        Block("table_row", "Woche | Dosis"),
        Block("table_row", "1 bis 2 | 15 mg"),
        Block("table_row", "ab 3 | 30 mg"),
        Block("heading", "2 Gegenanzeigen", level=1),
        Block("list_item", "Akute Blutung"),
        Block("list_item", "Behandlung mit Quelvatrin in den letzten 14 Tagen"),
    ]


def test_a_text_file() -> None:
    document = read_document("txt", fixture("quelvatrin_2025_en.txt"))

    assert Block("heading", "2 Contraindications", level=1) in document.blocks
    assert document.blocks[-1].text == "Quelvatrin must not be given to patients with severe liver disease."
    assert read_document(
        "txt", "\ufeff# Dose\r\n\r\nGive 5 mg\r\ndaily.\r\n\r\n- First\r\n- Second".encode()
    ).blocks == [
        Block("heading", "Dose", level=1),
        Block("paragraph", "Give 5 mg daily."),
        Block("list_item", "First"),
        Block("list_item", "Second"),
    ]


@pytest.mark.parametrize("content", [b"\xff\xfe\x00a", "Dosis für".encode("cp1252"), b"a\x00b"])
def test_a_text_file_in_another_encoding_is_refused(content: bytes) -> None:
    assert problem_of("txt", content) == "unreadable"


@pytest.mark.parametrize("kind", ["pdf", "docx", "txt"])
def test_an_empty_or_broken_file_is_refused(kind: str) -> None:
    assert problem_of(kind, b" \n ") in {"no_text", "unreadable"}
    if kind != "txt":
        assert problem_of(kind, fixture("quelvatrin_2025_en.txt")) == "unreadable"
        assert problem_of(kind, fixture("quelvatrin_2019_de.pdf")[:300]) in {"unreadable", "no_text"}


def test_a_pdf_with_a_password_is_refused_also_if_it_opens_without_one() -> None:
    writer = PdfWriter(clone_from=PdfReader(io.BytesIO(fixture("quelvatrin_2019_de.pdf"))))
    writer.encrypt(user_password="", owner_password="secret", algorithm="RC4-128")
    file = io.BytesIO()
    writer.write(file)

    assert problem_of("pdf", file.getvalue()) == "encrypted"


def test_a_pdf_with_pictures_only_is_refused_and_a_single_picture_is_reported() -> None:
    assert problem_of("pdf", pdf_of(["0 0 10 10 re f", "0 0 10 10 re f"])) == "scan_only"

    document = read_document("pdf", pdf_of([line("Adults should receive 5 mg."), "0 0 10 10 re f"]))

    assert document.pages_not_read == [2]
    assert [block.text for block in document.blocks] == ["Adults should receive 5 mg."]


def test_turned_text_is_reported_and_a_turned_page_is_read() -> None:
    turned = line("Do not use in children.", 300, 300, "0 1 -1 0")

    assert read_document("pdf", pdf_of([line("First text."), line("Second.") + " " + turned])).pages_not_read == [2]
    document = read_document("pdf", pdf_of([turned], extra="/Rotate 90 "))
    assert (document.pages_not_read, [block.text for block in document.blocks]) == ([], ["Do not use in children."])


def test_a_font_that_does_not_tell_the_width_of_a_space() -> None:
    """As in the PDFs of Chrome. With a wrong width the raised 9 would be far away from its 10."""
    widths = " ".join(["500"] * 90)
    font = f"/F3 << /Type /Font /Subtype /TrueType /BaseFont /X /FirstChar 33 /LastChar 122 /Widths [{widths}] >>"
    text = "Stop below 3 x 10"
    x = 50 + 13 * 5 + 4 * 2.5
    content = f"BT /F3 10 Tf 1 0 0 1 50 700 Tm ({text}) Tj ET BT /F3 7 Tf 1 0 0 1 {x} 704 Tm (9) Tj ET"
    file = pdf_of([content]).replace(b"/F1 3 0 R", font.encode())

    assert [block.text for block in read_document("pdf", file).blocks] == ["Stop below 3 x 10⁹"]


def test_a_font_with_its_own_numbers_for_the_letters() -> None:
    """Word and Chrome number the letters of a file. The widths belong to these numbers and not to the letters."""
    letters = dict(enumerate(" 0139Sbelowtpx", start=1))
    widths = {number: 250 if letter == " " else 400 for number, letter in letters.items()}
    table = "\n".join(f"<{number:04x}> <{ord(letter):04x}>" for number, letter in letters.items())
    cmap = (
        "/CIDInit /ProcSet findresource begin 12 dict begin begincmap 1 begincodespacerange <0000> <ffff> "
        f"endcodespacerange {len(letters)} beginbfchar\n{table}\nendbfchar endcmap end end"
    )
    font = "<< /Type /Font /Subtype /Type0 /BaseFont /X /Encoding /Identity-H /ToUnicode 5 0 R /DescendantFonts [<< "
    font += "/Type /Font /Subtype /CIDFontType2 /BaseFont /X /DW 1000 /W ["
    font += " ".join(f"{number} [{width}]" for number, width in widths.items()) + "] >>] >>"

    def show(text: str, x: float, y: float, size: int) -> str:
        numbers = {letter: number for number, letter in letters.items()}
        return f"BT /F1 {size} Tf 1 0 0 1 {x} {y} Tm <{''.join(f'{numbers[t]:04x}' for t in text)}> Tj ET"

    content = show("Stop below 3 x 10", 50, 700, 10) + "\n" + show("9", 50 + 13 * 4 + 4 * 2.5, 704, 7)
    writer = PdfWriter(clone_from=PdfReader(io.BytesIO(pdf_of([content]))))
    from pypdf.generic import ContentStream, DecodedStreamObject, NameObject, read_object

    stream = DecodedStreamObject()
    stream.set_data(cmap.encode())
    reference = writer._add_object(stream)
    own_font = read_object(io.BytesIO(font.replace("5 0 R", "null").encode()), writer, None)  # type: ignore[arg-type]
    assert not isinstance(own_font, ContentStream)
    own_font[NameObject("/ToUnicode")] = reference  # type: ignore[index]
    writer.pages[0]["/Resources"]["/Font"][NameObject("/F1")] = own_font  # type: ignore[index]
    file = io.BytesIO()
    writer.write(file)

    assert [block.text for block in read_document("pdf", file.getvalue()).blocks] == ["Stop below 3 x 10⁹"]


def test_a_pdf_with_too_many_pages_is_refused() -> None:
    writer = PdfWriter()
    for _ in range(MAX_PAGES + 1):
        writer.add_blank_page(100, 100)
    file = io.BytesIO()
    writer.write(file)

    assert problem_of("pdf", file.getvalue()) == "too_many_pages"


def test_a_page_with_an_enormous_content_is_not_read() -> None:
    import zlib

    content = zlib.compress(line("x" * 1000).encode() * 20_000)
    writer = PdfWriter(clone_from=PdfReader(io.BytesIO(pdf_of([line("First text."), line("Second.")]))))
    from pypdf.generic import DecodedStreamObject, NameObject

    stream = DecodedStreamObject()
    stream.set_data(content)
    stream[NameObject("/Filter")] = NameObject("/FlateDecode")
    writer.pages[1][NameObject("/Contents")] = writer._add_object(stream)
    file = io.BytesIO()
    writer.write(file)

    assert read_document("pdf", file.getvalue()).pages_not_read == [2]


@pytest.mark.parametrize("tag", ["ins", "del", "moveFrom", "moveTo"])
def test_a_word_file_with_open_changes_is_refused(tag: str) -> None:
    change = f'<w:{tag} w:id="1" w:author="x">{run("not")}</w:{tag}>'

    # Nobody can say if the "not" belongs to the text
    assert problem_of("docx", word_of(f"<w:p>{run('Do ')}{change}{run(' use.')}</w:p>")) == "tracked_changes"


@pytest.mark.parametrize(
    ("body", "code"),
    [
        (f"<w:sdt><w:sdtContent><w:p>{run('Lost')}</w:p></w:sdtContent></w:sdt>", "content_controls"),
        (
            f"<w:p><w:r><w:pict><w:txbxContent><w:p>{run('Lost')}</w:p></w:txbxContent></w:pict></w:r></w:p>",
            "text_boxes",
        ),
        ('<w:p><w:r><w:footnoteReference w:id="2"/></w:r></w:p>', "footnotes"),
        (f"<w:p>{run('Lost', '<w:vanish/>')}</w:p>", "hidden_text"),
        (f"<w:p>{run('Lost', '<w:strike/>')}</w:p>", "struck_text"),
        ("<w:p><w:r><w:drawing/></w:r></w:p>", "pictures"),
    ],
)
def test_parts_of_a_word_file_that_are_left_out_are_reported(body: str, code: str) -> None:
    document = read_document("docx", word_of(f"<w:p>{run('Adults should receive 5 mg.')}</w:p>{body}"))

    assert document.parts_not_read == [code]
    assert [block.text for block in document.blocks] == ["Adults should receive 5 mg."]


def test_a_raised_number_and_a_link_of_a_word_file() -> None:
    power = run("9", '<w:vertAlign w:val="superscript"/>')
    link = f"<w:hyperlink>{run('see here')}</w:hyperlink>"

    document = read_document("docx", word_of(f"<w:p>{run('below 3 x 10')}{power}{run('/l, ')}{link}</w:p>"))

    assert document.blocks == [Block("paragraph", "below 3 x 10⁹/l, see here")]


def test_a_table_of_a_word_file_uses_its_marked_header_and_no_header_for_merged_cells() -> None:
    def cell(text: str, span: int = 1) -> str:
        return f'<w:tc><w:tcPr><w:gridSpan w:val="{span}"/></w:tcPr><w:p>{run(text)}</w:p></w:tc>'

    header = f"<w:tr><w:trPr><w:tblHeader/></w:trPr>{cell('Group')}{cell('Dose')}{cell('Maximum')}</w:tr>"
    rows = f"<w:tr>{cell('Adults')}{cell('5 mg')}{cell('20 mg')}</w:tr><w:tr>{cell('Others')}{cell('none', 2)}</w:tr>"

    assert [block.text for block in read_document("docx", word_of(f"<w:tbl>{header}{rows}</w:tbl>")).blocks] == [
        "Group: Adults | Dose: 5 mg | Maximum: 20 mg",
        "Others | none",
    ]


def test_a_zip_bomb_is_refused_before_it_is_unpacked() -> None:
    file = io.BytesIO(fixture("nebrulan_kinder_2023_de.docx"))
    with zipfile.ZipFile(file, "a", zipfile.ZIP_DEFLATED) as archive:
        archive.writestr("word/media/large.bin", b"\0" * 60_000_000)

    assert len(file.getvalue()) < 100_000
    assert problem_of("docx", file.getvalue()) == "too_large_inside"


def test_a_zip_with_very_many_files_is_refused() -> None:
    assert problem_of("docx", word_of("", **{f"word__{n}_xml": "x" for n in range(2100)})) == "too_large_inside"


def test_a_word_file_can_not_read_files_or_grow_by_entities() -> None:
    entity = f'<!DOCTYPE w:document [<!ENTITY x SYSTEM "{(FOLDER / "quelvatrin_2025_en.txt").as_uri()}">]>'
    content = f"{entity}<w:document {W}><w:body><w:p>{run('Before &x;')}</w:p></w:body></w:document>"

    assert problem_of("docx", word_of("", word__document_xml=content)) == "unreadable"


def test_the_same_file_always_gives_the_same_document() -> None:
    def read() -> Document:
        return read_document("pdf", fixture("quelvatrin_2019_de.pdf"))

    assert read() == read()


@pytest.mark.parametrize(
    ("typed", "expected"),
    [
        ("5 \U0001d707g", "5 μg"),
        ("\U0001d5d7\U0001d5fc\U0001d600\U0001d5f2 5 mg", "Dose 5 mg"),
        ("Stop \U0001f6d1 now", "Stop \ufffd now"),
        ("20\u202e gm\u202c, 5\u200b mg\ufeff", "20 gm, 5 mg"),
        ("20\x00 mg\x07", "20\ufffd mg\ufffd"),
        ("Über 10⁹/l, ½ Tablette", "Über 10⁹/l, ½ Tablette"),
    ],
)
def test_signs_that_the_database_can_not_save_or_nobody_can_see(typed: str, expected: str) -> None:
    assert clean(typed) == expected
