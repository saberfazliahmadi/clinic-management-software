"""How the pieces of text on a page become headings, paragraphs and rows of a table."""

import time

from matabe_ai.ingestion.document import Block
from matabe_ai.ingestion.layout import Piece, read_pages


def piece(text: str, x: float, y: float, *, size: float = 10, bold: bool = False, width: float | None = None) -> Piece:
    return Piece(text=text, x=x, y=y, width=len(text) * size * 0.5 if width is None else width, size=size, bold=bold)


def texts(*pages: list[Piece]) -> list[tuple[str, str]]:
    return [(block.kind, block.text) for block in read_pages(list(pages))]


def test_lines_become_one_paragraph_and_a_gap_ends_it() -> None:
    page = [
        piece("The dose should be reduced in patients", 50, 700),
        piece("with severe disease.", 50, 688),
        piece("Another paragraph.", 50, 660),
    ]

    assert texts(page) == [
        ("paragraph", "The dose should be reduced in patients with severe disease."),
        ("paragraph", "Another paragraph."),
    ]


def test_a_word_that_was_divided_at_the_end_of_a_line_is_joined() -> None:
    page = [
        piece("Bei schwerer Nierenin-", 50, 700),
        piece("suffizienz und Blut-", 50, 688),
        piece("oder Leberkrankheiten der Stufe 5-", 50, 676),
        piece("mal messen und Quelvatrin-", 50, 664),
        piece("Tabletten meiden.", 50, 652),
    ]

    # "Blut- oder" and the number keep the hyphen, because both would get another meaning
    assert texts(page) == [
        (
            "paragraph",
            "Bei schwerer Niereninsuffizienz und Blut- oder Leberkrankheiten der Stufe 5- mal messen und "
            "Quelvatrin-Tabletten meiden.",
        )
    ]


def test_a_raised_number_stays_a_power_and_does_not_become_a_part_of_the_number() -> None:
    page = [
        piece("below 3 x 10", 50, 700, width=60),
        piece("9", 110, 704, size=7),
        piece("/l stop", 113.5, 700),
    ]

    assert texts(page) == [("paragraph", "below 3 x 10⁹/l stop")]


def test_ligatures_and_other_spaces_become_normal_letters() -> None:
    assert texts([piece("Insu\ufb03zienz\u00a0und\u2009Ei\ufb01", 50, 700)]) == [("paragraph", "Insuffizienz und Eifi")]


def test_two_columns_are_read_one_after_the_other() -> None:
    left = [piece(f"left {n} of the first long column", 50, 700 - 12 * n) for n in range(5)]
    right = [piece(f"right {n} of the second long column", 320, 700 - 12 * n) for n in range(5)]

    ((_, first),) = texts([*left, *right])

    assert first.index("left 4") < first.index("right 0")


def test_a_narrow_column_under_wide_text_keeps_its_sentences() -> None:
    page = [
        piece(
            "A line over the whole width of the page, which is much longer than the lines of the column below.", 50, 730
        ),
        piece("Bei Werten unter 90 mmHg darf", 50, 700),
        piece("Quelvatrin nicht gegeben", 50, 688),
        piece("werden.", 50, 676),
    ]

    # Without the second line the first one would allow what the guideline forbids
    assert texts(page)[1] == ("paragraph", "Bei Werten unter 90 mmHg darf Quelvatrin nicht gegeben werden.")


def test_short_lines_without_dots_are_separate() -> None:
    page = [
        piece("First point", 50, 700),
        piece("Second point, which is much longer than the first one", 50, 688),
    ]

    assert len(texts(page)) == 2


def test_a_table_gives_one_row_with_the_names_of_the_columns() -> None:
    page = [
        *(piece("Group", 100, 700, bold=True), piece("Dose", 250, 700, bold=True)),
        piece("Maximum", 400, 700, bold=True),
        *(piece("Adults with severe", 50, 680), piece("disease", 50, 668)),
        *(piece("5 mg", 250, 680), piece("not more than", 400, 680), piece("10 mg", 400, 668)),
        *(piece("Others", 50, 648), piece("10 mg", 250, 648), piece("40 mg", 400, 648)),
        piece("Text after the table.", 50, 610),
    ]

    assert texts(page) == [
        ("table_row", "Group: Adults with severe disease | Dose: 5 mg | Maximum: not more than 10 mg"),
        ("table_row", "Group: Others | Dose: 10 mg | Maximum: 40 mg"),
        ("paragraph", "Text after the table."),
    ]


def test_a_row_with_a_missing_cell_gets_no_names_of_columns() -> None:
    page = [
        *(piece("Group", 50, 700, bold=True), piece("Dose", 250, 700, bold=True)),
        piece("Maximum", 400, 700, bold=True),
        *(piece("Adults", 50, 680), piece("5 mg", 250, 680), piece("20 mg", 400, 680)),
        *(piece("Others", 50, 660), piece("40 mg", 400, 660)),
    ]

    # The 40 mg could be the dose or the maximum. The doctor sees the cells and opens the file
    assert texts(page)[-1] == ("table_row", "Others | 40 mg")


def test_the_first_row_is_only_a_header_if_all_of_it_is_bold() -> None:
    page = [
        *(piece("Adults", 50, 700, bold=True), piece("not to be used", 250, 700)),
        *(piece("Others", 50, 680, bold=True), piece("5 mg", 250, 680)),
    ]

    # As on the second page of a table, where the names are not printed again
    assert texts(page) == [("table_row", "Adults | not to be used"), ("table_row", "Others | 5 mg")]


def test_a_numbered_list_is_not_a_table() -> None:
    page = [
        *(piece("1.", 50, 700), piece("Measure the pressure.", 80, 700)),
        *(piece("2.", 50, 688), piece("Give the first dose.", 80, 688)),
        *(piece("•", 50, 676), piece("Write it down.", 80, 676)),
    ]

    assert texts(page) == [
        ("list_item", "Measure the pressure."),
        ("list_item", "Give the first dose."),
        ("list_item", "Write it down."),
    ]


def test_headings_have_a_level_and_the_page() -> None:
    first = [
        piece("Guideline", 50, 750, size=18, bold=True),
        piece("2 Dose", 50, 700, size=13, bold=True),
        piece("2.1 Adults", 50, 680, bold=True),
        piece("A long paragraph with the normal size of the letters of this file.", 50, 660),
    ]
    second = [piece("And one more paragraph on the next page.", 50, 750)]

    assert read_pages([first, second]) == [
        Block("heading", "Guideline", 1, level=1),
        Block("heading", "2 Dose", 1, level=1),
        Block("heading", "2.1 Adults", 1, level=2),
        Block("paragraph", "A long paragraph with the normal size of the letters of this file.", 1),
        Block("paragraph", "And one more paragraph on the next page.", 2),
    ]


def test_a_sentence_that_goes_on_after_the_end_of_the_page_stays_whole() -> None:
    first = [piece("Quelvatrin must", 50, 60)]
    second = [piece("not be given to children.", 50, 750)]

    assert read_pages([first, second]) == [Block("paragraph", "Quelvatrin must not be given to children.", 1)]


def test_lines_at_the_top_and_the_bottom_that_repeat_are_left_out() -> None:
    def page(number: int, text: str) -> list[Piece]:
        return [
            piece("Clinic of the example", 50, 800),
            piece(text, 50, 700),
            piece(f"Page {number} of 3", 50, 30),
        ]

    blocks = read_pages([page(1, "First text."), page(2, "Second text."), page(3, "Third text.")])

    assert [block.text for block in blocks] == ["First text.", "Second text.", "Third text."]


def test_a_very_long_paragraph_does_not_take_longer_for_every_line() -> None:
    text = "patients with severe disease and a long line of text that goes on"
    page = [piece(text, 50, 700_000 - 12 * n) for n in range(20_000)]

    started_at = time.perf_counter()
    blocks = read_pages([page])

    assert len(blocks) == 1
    # Reading all lines before again for each new line needs minutes
    assert time.perf_counter() - started_at < 5
