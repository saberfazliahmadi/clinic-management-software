"""Finds the approved passages that fit a question. It writes no answer: the result has only the ids of the passages,
and Laravel prints them from its own database."""

import asyncio
from typing import Annotated

from pydantic import StringConstraints

from matabe_ai.privacy.redaction import redact
from matabe_ai.retrieval.embeddings import embed
from matabe_ai.retrieval.index import SearchResult, Sha256
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.tasks.base import Task, TaskContext

NAME = "guideline-ask"
MAX_LETTERS_OF_QUESTION = 500
SECONDS_FOR_EMBEDDING = 3


class GuidelineAskPayload(StrictModel):
    question: Annotated[str, StringConstraints(max_length=MAX_LETTERS_OF_QUESTION, pattern=r"\S")]
    # The passages that Laravel has now
    version: Sha256


class GuidelineAskResult(SearchResult):
    index_version: Sha256


async def run(context: TaskContext, payload: GuidelineAskPayload) -> GuidelineAskResult:
    with context.trace.step("redact_again") as details:
        redaction = redact(payload.question)
        details.update(redaction.counts)
    index = context.indexes.find(context.clinic_id, payload.version)
    if index is None:
        context.trace.skip("search", "index_missing")
        return GuidelineAskResult(outcome="index_missing", index_version=payload.version)

    vectors = None
    if index.has_embeddings:
        vectors = await embed(
            context.provider, [redaction.text], "embed_question", SECONDS_FOR_EMBEDDING, context.trace
        )
    with context.trace.step("search") as details:
        found = await asyncio.to_thread(index.search, redaction.text, vectors[0] if vectors else None)
        details.update(outcome=found.outcome, passages=len(found.passages))
    retrieval = found.retrieval
    if retrieval is not None and redaction.text != payload.question:
        # The places belong to the redacted text, which Laravel does not have
        retrieval = retrieval.model_copy(update={"unknown_words": []})
    return GuidelineAskResult(
        outcome=found.outcome, index_version=payload.version, passages=found.passages, retrieval=retrieval
    )


GUIDELINE_ASK = Task(name=NAME, payload=GuidelineAskPayload, result=GuidelineAskResult, run=run)
