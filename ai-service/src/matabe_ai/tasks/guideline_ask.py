"""Finds the approved passages that fit a question and decides what a page may show.

Without a language model the result has only ids, numbers and codes, and Laravel prints the passages from its own
database. With a model it can also hold a short answer, if every check agreed with it."""

import asyncio
from typing import Annotated

from pydantic import Field, StringConstraints

from matabe_ai.decision.answer import WrittenAnswer, write_answer
from matabe_ai.decision.applicability import Patients, patients_in
from matabe_ai.decision.conflicts import ConflictKind
from matabe_ai.decision.policy import Decided, Disposition, Reason, Signals, decide
from matabe_ai.decision.selection import Selection
from matabe_ai.decision.triage import RedFlag, red_flags_in
from matabe_ai.privacy.redaction import redact
from matabe_ai.retrieval.embeddings import embed
from matabe_ai.retrieval.index import EntryId, SearchResult, Sha256
from matabe_ai.safety.core import MAX_LETTERS_OF_SENTENCE, MAX_SENTENCES
from matabe_ai.safety.decoding import attacks_in
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.tasks.base import Task, TaskContext

NAME = "guideline-ask"
MAX_LETTERS_OF_QUESTION = 500
SECONDS_FOR_EMBEDDING = 3
# For the answer and its checks together. Laravel stops waiting after 10 seconds
SECONDS_FOR_ANSWER = 6

Share = Annotated[float, Field(ge=0, le=1)]
Number = Annotated[int, Field(ge=0)]


class GuidelineAskPayload(StrictModel):
    question: Annotated[str, StringConstraints(max_length=MAX_LETTERS_OF_QUESTION, pattern=r"\S")]
    # The passages that Laravel has now
    version: Sha256


class LeftOut(StrictModel):
    other_patients: Number
    instruction_like: Number


class Conflict(StrictModel):
    first: EntryId
    second: EntryId
    kind: ConflictKind


class AnswerSentence(StrictModel):
    text: Annotated[str, StringConstraints(min_length=1, max_length=MAX_LETTERS_OF_SENTENCE)]
    passage: EntryId


class Check(StrictModel):
    """What a model said about the answer. It can only add a doubt."""

    score: Share
    order_difference: Share


class Decision(StrictModel):
    disposition: Disposition
    reasons: Annotated[list[Reason], Field(min_length=1)]
    red_flags: list[RedFlag]
    patients: Patients
    left_out: LeftOut
    conflicts: list[Conflict]
    answer: Annotated[list[AnswerSentence], Field(min_length=1, max_length=MAX_SENTENCES)] | None
    check: Check | None


class GuidelineAskResult(SearchResult):
    index_version: Sha256
    decision: Decision | None = None


async def run(context: TaskContext, payload: GuidelineAskPayload) -> GuidelineAskResult:
    with context.trace.step("redact_again") as details:
        redaction = redact(payload.question)
        details.update(redaction.counts)
    with context.trace.step("check_question") as details:
        # The question as it came, because the redaction could cut a hidden text into pieces
        attacks, red_flags = attacks_in(payload.question), red_flags_in(payload.question)
        selection = Selection(patients_in(redaction.text))
        details.update(attacks=len(attacks), red_flags=len(red_flags))
    if attacks:
        context.trace.skip("search", "unsafe_question")
        decided = decide(Signals(red_flags=len(red_flags), attacks=attacks))
        return GuidelineAskResult(
            outcome="not_searched",
            index_version=payload.version,
            decision=_decision_of(decided, red_flags, selection, None),
        )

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
        found = await asyncio.to_thread(index.search, redaction.text, vectors[0] if vectors else None, selection.choose)
        details.update(outcome=found.outcome, passages=len(found.passages))

    signals = Signals(
        red_flags=len(red_flags),
        passages=len(found.passages),
        left_out_for_patients=selection.left_out_for_patients,
        left_out_as_instruction=selection.left_out_as_instruction,
        conflicts=len(selection.conflicts()),
    )
    decided, written = decide(signals), None
    if decided.disposition != "SERVE_VERIFIED":
        context.trace.skip("write_answer", "not_needed")
    elif not context.provider.has_model:
        context.trace.skip("write_answer", "offline")
    else:
        written = await write_answer(
            context.provider, NAME, redaction.text, selection.shown, SECONDS_FOR_ANSWER, context.trace
        )
        decided = decide(Signals(passages=signals.passages, doubts=written.doubts, is_answered=not written.doubts))

    retrieval = found.retrieval
    if retrieval is not None and redaction.text != payload.question:
        # The places belong to the redacted text, which Laravel does not have
        retrieval = retrieval.model_copy(update={"unknown_words": []})
    return GuidelineAskResult(
        outcome=found.outcome,
        index_version=payload.version,
        passages=found.passages,
        retrieval=retrieval,
        decision=_decision_of(decided, red_flags, selection, written),
    )


def _decision_of(
    decided: Decided, red_flags: list[RedFlag], selection: Selection, written: WrittenAnswer | None
) -> Decision:
    is_answered = decided.disposition == "SERVE_VERIFIED" and written is not None
    check = None
    if written is not None and written.score is not None and written.order_difference is not None:
        check = Check(score=written.score, order_difference=written.order_difference)
    return Decision(
        disposition=decided.disposition,
        reasons=list(decided.reasons),
        red_flags=red_flags,
        patients=selection.patients,
        left_out=LeftOut(
            other_patients=selection.left_out_for_patients, instruction_like=selection.left_out_as_instruction
        ),
        conflicts=[Conflict(first=first, second=second, kind=kind) for first, second, kind in selection.conflicts()],
        answer=[AnswerSentence(text=text, passage=id_) for text, id_ in written.sentences]
        if is_answered and written is not None
        else None,
        check=check,
    )


GUIDELINE_ASK = Task(name=NAME, payload=GuidelineAskPayload, result=GuidelineAskResult, run=run)
