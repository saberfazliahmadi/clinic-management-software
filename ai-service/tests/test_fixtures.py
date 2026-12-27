"""The guidelines for the tests are invented, look the same on every computer and say on every page what they are."""

import io
import zipfile
from pathlib import Path

import pytest
from pypdf import PdfReader

from evaluation.corpus import GUIDELINES, INVENTED_DRUGS, LABEL
from evaluation.generate import FOLDER, build, main

NAMES = [guideline.file_name for guideline in GUIDELINES]


def content_of(name: str) -> bytes:
    return (FOLDER / name).read_bytes()


def test_the_saved_files_are_exactly_what_the_generator_makes() -> None:
    assert sorted(file.name for file in FOLDER.iterdir() if file.is_file()) == sorted(NAMES)
    for guideline in GUIDELINES:
        assert build(guideline) == content_of(guideline.file_name), guideline.file_name


def test_the_generator_writes_all_files_again(tmp_path: Path) -> None:
    main(tmp_path)

    assert {file.name: file.read_bytes() for file in tmp_path.iterdir()} == {name: content_of(name) for name in NAMES}


@pytest.mark.parametrize("name", [name for name in NAMES if name.endswith(".pdf")])
def test_every_page_of_a_pdf_has_the_label(name: str) -> None:
    pages = PdfReader(io.BytesIO(content_of(name)), strict=True).pages

    assert len(pages) >= 2
    for page in pages:
        assert LABEL in page.extract_text()


@pytest.mark.parametrize("name", [name for name in NAMES if name.endswith(".docx")])
def test_every_page_of_a_word_file_has_the_label(name: str) -> None:
    with zipfile.ZipFile(io.BytesIO(content_of(name))) as archive:
        assert LABEL in archive.read("word/header1.xml").decode()
        assert LABEL in archive.read("word/document.xml").decode()


def test_the_corpus_has_the_pairs_that_the_later_checks_need() -> None:
    of = {guideline.file_name: guideline for guideline in GUIDELINES}

    old, new = of["quelvatrin_2019_de.pdf"], of["quelvatrin_2025_de.pdf"]
    assert (old.drug, old.year, new.year) == (new.drug, 2019, 2025)
    for language, suffix in [("en", "pdf"), ("de", "docx")]:
        pair = [g for g in GUIDELINES if g.language == language and g.population and g.file_name.endswith(suffix)]
        assert sorted(g.population or "" for g in pair) == ["adult", "child"]
        assert len({g.drug for g in pair}) == 1
    assert {guideline.drug for guideline in GUIDELINES} == set(INVENTED_DRUGS)
    assert any(guideline.file_name.endswith(".txt") for guideline in GUIDELINES)
    assert all(LABEL in content_of(name).decode() for name in NAMES if name.endswith(".txt"))
