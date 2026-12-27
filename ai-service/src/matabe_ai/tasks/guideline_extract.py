"""Finds the sentences of a guideline that a doctor of the clinic has to confirm.

The file stays in the memory for this one answer and is not saved here. No language model reads it. The text of the file
is only data: nothing in it can change what this service does."""

import asyncio
import base64
import binascii
import hashlib
from typing import Annotated, Any, Literal

from pydantic import Field, StringConstraints, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.guidelines.candidates import MAX_ENTRIES, MAX_LETTERS, MAX_LETTERS_OF_SECTION
from matabe_ai.guidelines.cues import Kind
from matabe_ai.guidelines.population import Population
from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.ingestion.process import read_in_own_process
from matabe_ai.safety.quarantine import gives_orders
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.tasks.base import Task, TaskContext

NAME = "guideline-extract"
MAX_FILE_BYTES = 10 * 1024 * 1024
# base64 makes the largest file a third longer
MAX_BODY_BYTES = 14_000_000
AT_ONCE = 2
# Laravel waits 10 seconds for the whole answer
SECONDS_FOR_A_FILE = 8

FileType = Literal["pdf", "docx", "txt"]
Problem = Literal[
    "encrypted",
    "scan_only",
    "no_text",
    "unreadable",
    "tracked_changes",
    "too_large_inside",
    "too_many_pages",
    "too_slow",
]
PartNotRead = Literal[
    "content_controls",
    "footnotes",
    "hidden_text",
    "nested_tables",
    "pictures",
    "struck_text",
    "text_boxes",
]
Count = Annotated[int, Field(ge=0)]
Page = Annotated[int, Field(ge=1)]


class GuidelineExtractPayload(StrictModel):
    file_type: FileType
    content_base64: Annotated[str, StringConstraints(min_length=4, max_length=4 * (MAX_FILE_BYTES // 3 + 1))]
    sha256: Annotated[str, StringConstraints(pattern=r"\A[0-9a-f]{64}\z")]

    @model_validator(mode="after")
    def _is_a_whole_file(self) -> "GuidelineExtractPayload":
        try:
            content = self.content
        except binascii.Error:
            raise PydanticCustomError("wrong_base64", "the file is not base64") from None
        if hashlib.sha256(content).hexdigest() != self.sha256:
            raise PydanticCustomError("wrong_checksum", "the file is not the one of the checksum")
        return self

    @property
    def content(self) -> bytes:
        return base64.b64decode(self.content_base64, validate=True)


class Entry(StrictModel):
    # Counted from 1 in the order of the file
    position: Page
    quote: Annotated[str, StringConstraints(min_length=1, max_length=MAX_LETTERS)]
    kind: Kind
    population: Population
    has_negation: bool
    # It talks to a computer. A doctor should look at it closely, and a search leaves it out
    instruction_like: bool
    source: Literal["text", "table"]
    section: Annotated[str, StringConstraints(min_length=1, max_length=MAX_LETTERS_OF_SECTION)] | None
    page: Page | None


class GuidelineExtractResult(StrictModel):
    outcome: Literal["extracted", "refused"]
    problem: Problem | None = None
    page_count: Page | None = None
    # Not or only partly
    pages_not_read: list[Page] = Field(default_factory=list)
    parts_not_read: list[PartNotRead] = Field(default_factory=list)
    entries: list[Entry] = Field(default_factory=list, max_length=MAX_ENTRIES)
    sentences_without_cue: Count = 0
    sentences_too_long: Count = 0
    entries_left_out: Count = 0


async def run(context: TaskContext, payload: GuidelineExtractPayload) -> GuidelineExtractResult:
    content = payload.content
    with context.trace.step("read_file") as details:
        try:
            answer = await asyncio.to_thread(read_in_own_process, payload.file_type, content, SECONDS_FOR_A_FILE)
        except RefusedDocumentError as refused:
            result = GuidelineExtractResult.model_validate({"outcome": "refused", "problem": refused.problem})
        else:
            # Not in the loop, because a long file takes a moment
            result = await asyncio.to_thread(_result_of, answer)
        details.update(outcome=result.outcome, bytes=len(content), entries=len(result.entries))
    return result


def _result_of(answer: dict[str, Any]) -> GuidelineExtractResult:
    entries = [
        {"position": number, "instruction_like": gives_orders(entry["quote"], entry["section"])} | entry
        for number, entry in enumerate(answer.pop("entries"), start=1)
    ]
    return GuidelineExtractResult.model_validate({"outcome": "extracted", "entries": entries} | answer)


GUIDELINE_EXTRACT = Task(
    name=NAME,
    payload=GuidelineExtractPayload,
    result=GuidelineExtractResult,
    run=run,
    max_body_bytes=MAX_BODY_BYTES,
    at_once=AT_ONCE,
)
