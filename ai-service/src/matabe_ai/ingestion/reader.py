"""Chooses the reader for a kind of file."""

from matabe_ai.ingestion.document import Document, RefusedDocumentError
from matabe_ai.ingestion.pdf import MAX_PAGES, read_pdf
from matabe_ai.ingestion.plain import read_plain
from matabe_ai.ingestion.word import read_word

__all__ = ["MAX_PAGES", "read_document"]

_READERS = {"pdf": read_pdf, "docx": read_word, "txt": read_plain}


def read_document(kind: str, content: bytes) -> Document:
    document = _READERS[kind](content)
    if not document.blocks:
        raise RefusedDocumentError("no_text")
    return document
