"""Loads the approved passages of one clinic into the memory. The database of Laravel stays the only place that keeps
them: after a restart they are gone, and Laravel sends them again."""

import asyncio
from typing import Annotated, Literal

from pydantic import Field, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.retrieval.embeddings import EmbeddedPassages, embed
from matabe_ai.retrieval.fingerprints import sha256_of_entry, version_of
from matabe_ai.retrieval.index import ClinicIndex, IndexEntry, Sha256
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.tasks.base import Task, TaskContext

NAME = "guideline-index"
MAX_ENTRIES = 2_000
# Of all passages with their sections and titles. More would take too long: Laravel waits 10 seconds for the answer
MAX_LETTERS_OF_ALL = 600_000
MAX_BODY_BYTES = 4_000_000
AT_ONCE = 2
SECONDS_FOR_EMBEDDINGS = 4


class GuidelineIndexPayload(StrictModel):
    version: Sha256
    entries: Annotated[list[IndexEntry], Field(min_length=1, max_length=MAX_ENTRIES)]

    @model_validator(mode="after")
    def _is_what_laravel_has(self) -> "GuidelineIndexPayload":
        if sum(len(e.text) + len(e.section or "") + len(e.title) for e in self.entries) > MAX_LETTERS_OF_ALL:
            raise PydanticCustomError("too_much_text", "the passages are too long together")
        if len({entry.id for entry in self.entries}) != len(self.entries):
            raise PydanticCustomError("duplicate_entry", "a passage is there twice")
        for entry in self.entries:
            if sha256_of_entry(**entry.model_dump(exclude={"id", "sha256"})) != entry.sha256:
                raise PydanticCustomError("wrong_checksum", "a passage is not the one of its checksum")
        if version_of((entry.id, entry.sha256) for entry in self.entries) != self.version:
            raise PydanticCustomError("wrong_version", "the passages are not those of the version")
        return self


class GuidelineIndexResult(StrictModel):
    outcome: Literal["indexed"] = "indexed"
    index_version: Sha256
    entries: Annotated[int, Field(ge=1)]
    # A real model gave its vectors too
    embeddings: bool


async def run(context: TaskContext, payload: GuidelineIndexPayload) -> GuidelineIndexResult:
    entries = sorted(payload.entries, key=lambda entry: entry.id)
    vectors = await embed(
        context.provider,
        [f"{entry.title}. {entry.text}" for entry in entries],
        "embed_passages",
        SECONDS_FOR_EMBEDDINGS,
        context.trace,
    )
    with context.trace.step("build_index") as details:
        embedded = EmbeddedPassages(vectors) if vectors else None
        index = await asyncio.to_thread(ClinicIndex, entries, payload.version, embedded)
        # The clinic is the one of the signature. The old index answers until the new one is ready
        context.indexes.put(context.clinic_id, index)
        details.update(entries=len(entries))
    return GuidelineIndexResult(index_version=payload.version, entries=len(entries), embeddings=index.has_embeddings)


GUIDELINE_INDEX = Task(
    name=NAME,
    payload=GuidelineIndexPayload,
    result=GuidelineIndexResult,
    run=run,
    max_body_bytes=MAX_BODY_BYTES,
    at_once=AT_ONCE,
)
