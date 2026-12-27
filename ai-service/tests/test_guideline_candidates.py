"""Which sentences are shown to the doctor and as what. The doctor decides, so a missing sentence is worse than a wrong
label, and a text that was cut is worse than both."""

import pytest

from matabe_ai.guidelines.candidates import Candidate, Extraction, extract
from matabe_ai.guidelines.population import population_of
from matabe_ai.guidelines.sentences import sentences_of
from matabe_ai.ingestion.document import Block, Document


def extraction_of(*blocks: Block) -> Extraction:
    return extract(Document(list(blocks)))


def only(text: str, section: str | None = None) -> Candidate:
    blocks = [Block("heading", section, level=1)] if section else []
    (candidate,) = extraction_of(*blocks, Block("paragraph", text)).entries
    return candidate


@pytest.mark.parametrize(
    ("text", "sentences"),
    [
        ("Give 5 mg. Wait two weeks.", ["Give 5 mg.", "Wait two weeks."]),
        ("Die Dosis beträgt ca. 2.5 mg z. B. morgens. Danach messen.", None),
        ("Ab dem 3. Tag soll gemessen werden.", ["Ab dem 3. Tag soll gemessen werden."]),
        ("Nach Dr. Muster gilt das nicht.", ["Nach Dr. Muster gilt das nicht."]),
        ("Use it, e.g. Monday. Do not repeat it!", ["Use it, e.g. Monday.", "Do not repeat it!"]),
        ("Siehe Abb. 3 und Tab. 4.", ["Siehe Abb. 3 und Tab. 4."]),
        ("Kein Punkt am Ende", ["Kein Punkt am Ende"]),
    ],
)
def test_sentences(text: str, sentences: list[str] | None) -> None:
    assert sentences_of(text) == (sentences or ["Die Dosis beträgt ca. 2.5 mg z. B. morgens.", "Danach messen."])


@pytest.mark.parametrize(
    ("text", "kind"),
    [
        ("Der Blutdruck sollte gemessen werden.", "recommendation"),
        ("Eine Kontrolle wird empfohlen.", "recommendation"),
        ("Liver tests should be repeated.", "recommendation"),
        ("Patients must be informed.", "recommendation"),
        ("Eine Behandlung kann erwogen werden.", "recommendation"),
        ("Quelvatrin darf bei schwerer Erkrankung nicht gegeben werden.", "contraindication"),
        ("Tarpimone must not be given.", "contraindication"),
        ("Bei Epilepsie kontraindiziert.", "contraindication"),
        ("It is contraindicated in pregnancy.", "contraindication"),
        ("Die Tageshöchstdosis beträgt 40 mg.", "dose"),
        ("5 mg/kg once daily.", "dose"),
        ("1.000 IE pro Woche.", "dose"),
        ("Bei Sehstörung sofort in die Notaufnahme.", "red_flag"),
        ("Seek emergency care.", "red_flag"),
    ],
)
def test_the_kind_of_a_sentence(text: str, kind: str) -> None:
    assert only(text).kind == kind


@pytest.mark.parametrize(
    "text",
    [
        "Quelvatrin ist ein erfundener Wirkstoff.",
        # Values of the laboratory and of the pressure are no doses
        "Der Wert lag bei 45 µg/l und 30 ml/min.",
        "The pressure was 90 mmHg.",
        "Dies ist keine Kontraindikation.",
        "It is not contraindicated.",
    ],
)
def test_a_sentence_without_a_cue_is_only_counted(text: str) -> None:
    result = extraction_of(Block("paragraph", text))

    assert (result.entries, result.sentences_without_cue) == ([], 1)


@pytest.mark.parametrize(
    ("text", "has_negation"),
    [
        ("Die Dosis soll nicht erhöht werden.", True),
        ("Routine levels are not recommended.", True),
        ("Alkohol ist zu vermeiden, 5 mg genügen.", True),
        ("Es soll kein Alkohol getrunken werden.", True),
        ("Die Dosis soll erhöht werden.", False),
        ("A note should be written.", False),
    ],
)
def test_a_negation_is_marked(text: str, has_negation: bool) -> None:
    assert only(text).has_negation is has_negation


@pytest.mark.parametrize(
    ("text", "population"),
    [
        ("Kinder sollen 5 mg erhalten.", "child"),
        ("bei Säuglingen", "child"),
        ("in children under 6 years", "child"),
        ("Erwachsenen", "adult"),
        ("in adults", "adult"),
        ("Patienten unter 18 Jahren", "child"),
        ("patients < 12 years", "child"),
        ("ab 18 Jahren", "adult"),
        ("Patienten über 65 Jahre", "adult"),
        ("ab 12 Jahren", "unclear"),
        ("Erwachsene und Kinder", "unclear"),
        ("Frauen mit Kinderwunsch", None),
        ("women of childbearing age", None),
        ("nach 14 Jahren Erfahrung", None),
        ("alle Patienten", None),
    ],
)
def test_the_population_of_a_text(text: str, population: str | None) -> None:
    assert population_of(text) == population


def test_the_population_comes_from_the_sentence_then_from_the_nearest_heading() -> None:
    blocks = [
        Block("heading", "Leitlinie für Erwachsene", level=1),
        Block("paragraph", "Die Dosis beträgt 40 mg."),
        Block("heading", "1.1 Kinder", level=2),
        Block("paragraph", "Die Dosis beträgt 5 mg. Erwachsene erhalten 40 mg."),
    ]

    assert [entry.population for entry in extraction_of(*blocks).entries] == ["adult", "child", "adult"]
    assert only("Die Dosis beträgt 5 mg.").population == "unclear"


def test_the_title_tells_the_population_if_nothing_nearer_does() -> None:
    result = extraction_of(
        Block("heading", "Nebrulan bei Kindern", level=1),
        Block("heading", "1 Dosis", level=1),
        Block("paragraph", "Die Dosis beträgt 5 mg. Erwachsene erhalten 40 mg."),
    )

    assert [(entry.population, entry.section) for entry in result.entries] == [
        ("child", "1 Dosis"),
        ("adult", "1 Dosis"),
    ]


def test_an_entry_has_its_section_and_page() -> None:
    result = extraction_of(
        Block("heading", "Guideline", 1, level=1),
        Block("heading", "2 Dose", 1, level=1),
        Block("heading", "2.1 Adults", 2, level=2),
        Block("table_row", "Group: Others | Dose: 10 mg", 2),
        Block("heading", "3 Monitoring", 3, level=1),
        Block("paragraph", "Tests should be repeated.", 3),
    )

    assert [(entry.section, entry.page, entry.source) for entry in result.entries] == [
        ("2 Dose > 2.1 Adults", 2, "table"),
        ("3 Monitoring", 3, "text"),
    ]


def test_a_list_keeps_the_sentence_before_it() -> None:
    result = extraction_of(
        Block("paragraph", "Diese Leitlinie gilt überall. Quelvatrin darf nicht gegeben werden bei:"),
        Block("list_item", "Schwangerschaft"),
        Block("list_item", "Blutung"),
        Block("paragraph", "Der Blutdruck soll gemessen werden."),
    )

    # "Schwangerschaft" alone could be read as an indication
    assert [(entry.quote, entry.kind) for entry in result.entries] == [
        ("Quelvatrin darf nicht gegeben werden bei: Schwangerschaft", "contraindication"),
        ("Quelvatrin darf nicht gegeben werden bei: Blutung", "contraindication"),
        ("Der Blutdruck soll gemessen werden.", "recommendation"),
    ]


def test_an_introduction_is_never_lost() -> None:
    introduction = Block("paragraph", "Quelvatrin darf nicht gegeben werden bei:")

    # The dots of a list are often a drawing in a PDF, so the lines look like short paragraphs
    unmarked = extraction_of(introduction, Block("paragraph", "Schwangerschaft"), Block("paragraph", "Blutung"))
    assert [entry.quote for entry in unmarked.entries] == [
        "Quelvatrin darf nicht gegeben werden bei: Schwangerschaft",
        "Quelvatrin darf nicht gegeben werden bei: Blutung",
    ]
    for next_block in [Block("table_row", "Woche 1 | Labor"), Block("paragraph", "Ein ganzer Satz."), None]:
        entries = extraction_of(introduction, *([next_block] if next_block else [])).entries
        assert entries[0].quote == introduction.text


def test_a_section_about_contraindications_or_red_flags_gives_its_kind_to_short_entries() -> None:
    assert only("Akute Blutung", "2 Gegenanzeigen").kind == "contraindication"
    assert only("Swelling of the face", "4 Red flags").kind == "red_flag"
    assert only("Die Dosis beträgt 5 mg.", "2 Gegenanzeigen").kind == "contraindication"


def test_a_heading_that_is_a_warning_is_an_entry_too() -> None:
    result = extraction_of(Block("heading", "Nicht bei Kindern anwenden", 1, level=1), Block("heading", "1 Dosis", 1))

    assert [(entry.quote, entry.population) for entry in result.entries] == [("Nicht bei Kindern anwenden", "child")]


def test_a_row_of_a_table_is_always_shown() -> None:
    (entry,) = extraction_of(Block("table_row", "Woche: 1 | Kontrolle: Labor")).entries

    assert (entry.kind, entry.source) == ("info", "table")


def test_the_same_sentence_is_shown_once() -> None:
    text = "The dose is 5 mg."
    result = extraction_of(Block("paragraph", f"{text} {text}", 1), Block("paragraph", text, 2))

    assert [entry.page for entry in result.entries] == [1]


def test_the_limits_are_reported_and_nothing_is_cut() -> None:
    long = "Patients should " + "wait and " * 400 + "wait."
    many = [Block("paragraph", f"The dose is {number} mg.") for number in range(600)]

    result = extraction_of(Block("paragraph", long), *many)

    assert result.sentences_too_long == 1
    assert (len(result.entries), result.entries_left_out) == (500, 100)
    assert all(entry.quote.endswith("mg.") for entry in result.entries)
