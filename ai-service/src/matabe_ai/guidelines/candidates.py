"""Makes the list for the doctor. Every quote is text of the file, and what is not in the list is counted."""

from collections.abc import Iterator
from dataclasses import dataclass, field
from typing import Literal

from matabe_ai.guidelines.cues import Kind, has_negation, kind_of
from matabe_ai.guidelines.population import Population, population_of
from matabe_ai.guidelines.sentences import sentences_of
from matabe_ai.ingestion.document import Block, Document

MAX_ENTRIES = 500
MAX_LETTERS = 2_000
MAX_LETTERS_OF_SECTION = 250


@dataclass(frozen=True)
class Candidate:
    quote: str
    kind: Kind
    population: Population
    has_negation: bool
    source: Literal["text", "table"]
    section: str | None
    page: int | None


@dataclass
class Extraction:
    entries: list[Candidate] = field(default_factory=list)
    # Nobody sees these without the file, so the page has to say how many there are
    sentences_without_cue: int = 0
    sentences_too_long: int = 0
    entries_left_out: int = 0


def extract(document: Document) -> Extraction:
    result = Extraction()
    headings: list[Block] = []
    first = document.blocks[0] if document.blocks else None
    title = first.text if first is not None and first.kind == "heading" else ""
    known: set[str] = set()
    for block, text in _texts_of(document.blocks):
        if block.kind == "heading":
            headings = [heading for heading in headings if heading.level < block.level] + [block]
            # "Dose" is only a heading, but "Not for children" in bold letters is a warning
            if not has_negation(text) or (kind_of(text) == "contraindication" and len(text.split()) < 3):
                continue
        # First, because the search for words takes far longer in a very long text
        if len(text) > MAX_LETTERS:
            result.sentences_too_long += 1
            continue
        kind = _kind_in(headings, block, text)
        if kind is None:
            result.sentences_without_cue += 1
        elif text not in known:
            known.add(text)
            if len(result.entries) == MAX_ENTRIES:
                result.entries_left_out += 1
            else:
                result.entries.append(_candidate_of(title, headings, block, text, kind))
    return result


def _texts_of(blocks: list[Block]) -> Iterator[tuple[Block, str]]:
    introduction = ""
    for number, block in enumerate(blocks):
        if introduction and _is_item(block):
            # One entry for each item, because the words before the list say what an item means
            yield block, f"{introduction} {block.text}"
            continue
        introduction = ""
        if block.kind != "paragraph":
            yield block, block.text
            continue
        sentences = sentences_of(block.text)
        if sentences and sentences[-1].endswith(":") and number + 1 < len(blocks) and _is_item(blocks[number + 1]):
            introduction = sentences.pop()
        for sentence in sentences:
            yield block, sentence


def _is_item(block: Block) -> bool:
    """The dots of a list are often a drawing in a PDF, so an item can look like a short paragraph."""
    return block.kind == "list_item" or (
        block.kind == "paragraph" and len(block.text) <= 200 and not block.text.endswith((".", ":", "!", "?"))
    )


def _kind_in(headings: list[Block], block: Block, text: str) -> Kind | None:
    kind = kind_of(text)
    of_section = kind_of(headings[-1].text) if headings and block.kind != "heading" else None
    if kind != "red_flag" and of_section in {"contraindication", "red_flag"}:
        return of_section
    return kind or ("info" if block.kind in {"table_row", "heading"} else None)


def _candidate_of(title: str, headings: list[Block], block: Block, text: str, kind: Kind) -> Candidate:
    population = population_of(text)
    for heading in reversed(headings):
        population = population or population_of(heading.text)
    population = population or population_of(title)
    section = " > ".join(heading.text for heading in headings)
    return Candidate(
        quote=text,
        kind=kind,
        population=population or "unclear",
        has_negation=has_negation(text),
        source="table" if block.kind == "table_row" else "text",
        section=(section or None)
        if len(section) <= MAX_LETTERS_OF_SECTION
        else section[: MAX_LETTERS_OF_SECTION - 1] + "…",
        page=block.page,
    )
