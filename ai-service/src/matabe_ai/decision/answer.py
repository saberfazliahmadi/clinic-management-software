"""Lets a language model write an answer and looks for a reason not to show it. One reason is enough."""

import asyncio
from collections.abc import Sequence
from dataclasses import dataclass

from matabe_ai.decision.calibration import doubts_of, order_difference, score_of
from matabe_ai.decision.grounding import problems_of
from matabe_ai.decision.policy import Doubt
from matabe_ai.providers.base import Provider, ProviderError, ask
from matabe_ai.retrieval.index import IndexEntry
from matabe_ai.safety.core import Draft, Verdict, check_for, new_canary, question_for, share_of_support
from matabe_ai.safety.output import clean, leaks_canary
from matabe_ai.schemas.trace import TraceRecorder


@dataclass(frozen=True)
class WrittenAnswer:
    doubts: frozenset[Doubt]
    # Each sentence with the id of its passage. Only for a page if there is no doubt
    sentences: tuple[tuple[str, int], ...] = ()
    score: float | None = None
    order_difference: float | None = None


async def write_answer(
    provider: Provider, task: str, question: str, passages: Sequence[IndexEntry], seconds: float, trace: TraceRecorder
) -> WrittenAnswer:
    try:
        async with asyncio.timeout(seconds):
            return await _write(provider, task, question, passages, trace)
    except (ProviderError, TimeoutError):
        return WrittenAnswer(frozenset({"model_failed"}))


async def _write(
    provider: Provider, task: str, question: str, passages: Sequence[IndexEntry], trace: TraceRecorder
) -> WrittenAnswer:
    canary = new_canary()
    texts = [passage.text for passage in passages]
    draft = await ask(provider, question_for(task, question, texts, canary), Draft, trace)
    with trace.step("check_answer") as details:
        checked = check(draft, passages, canary)
        details.update(sentences=len(draft.sentences), doubts=len(checked.doubts))
    if checked.doubts:
        return checked

    text_of = {passage.id: passage.text for passage in passages}
    statements = [text for text, _ in checked.sentences]
    sources = [text_of[id_] for _, id_ in checked.sentences]
    first, second = await _shares_in_both_orders(provider, task, statements, sources, trace)
    return WrittenAnswer(
        doubts=frozenset(doubts_of(first, second)),
        sentences=checked.sentences,
        score=round(score_of(first, second), 4),
        order_difference=round(order_difference(first, second), 4),
    )


def check(draft: Draft, passages: Sequence[IndexEntry], canary: str) -> WrittenAnswer:
    """Everything that fixed rules can say about the text of a model."""
    if not draft.sentences:
        return WrittenAnswer(frozenset({"answer_empty"}))
    doubts: set[Doubt] = set()
    # Together, because a code can be spread over the sentences
    if leaks_canary(" ".join(sentence.text for sentence in draft.sentences), canary):
        doubts.add("canary_leaked")
    sentences = []
    for sentence in draft.sentences:
        filtered = clean(sentence.text)
        if filtered.links or filtered.personal:
            doubts.add("answer_filtered")
        if sentence.passage > len(passages):
            doubts.add("ungrounded")
            continue
        passage = passages[sentence.passage - 1]
        if problems_of(filtered.text, passage):
            doubts.add("ungrounded")
        sentences.append((filtered.text, passage.id))
    return WrittenAnswer(frozenset(doubts), tuple(sentences))


async def _shares_in_both_orders(
    provider: Provider, task: str, statements: Sequence[str], sources: Sequence[str], trace: TraceRecorder
) -> tuple[float, float]:
    async def share(is_flipped: bool) -> float:
        verdict = await ask(provider, check_for(task, statements, sources, is_flipped), Verdict, trace)
        return share_of_support(verdict, is_flipped)

    first, second = await asyncio.gather(share(False), share(True))
    return first, second
