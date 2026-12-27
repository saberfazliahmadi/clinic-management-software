"""Checks a prescription against the allergies, the conditions and the other drugs of a patient.

The offline rules always run. A language model may add to them, but the findings come from the curated rules alone, and
no answer leaves without a proof that was checked twice."""

from collections import Counter
from dataclasses import dataclass, field
from typing import Annotated, Literal

from pydantic import Field, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.extraction.frame import Age, ClinicalPrescriptionFrame, Coverage, Part, PartId
from matabe_ai.extraction.live import ModelAnswer, add_mentions, parts_to_ask, question_for
from matabe_ai.extraction.offline import read_parts
from matabe_ai.knowledge.base import KNOWLEDGE
from matabe_ai.orchestration.tree import Action, Fallback, Guard, Node, Retry, Sequence
from matabe_ai.privacy.redaction import redact
from matabe_ai.providers.base import Provider, validate_answer
from matabe_ai.reasoning.findings import Conflicts, Finding, find_conflicts, verify
from matabe_ai.routing.policy import ATTEMPTS, load_policy, state_of
from matabe_ai.routing.simulation import COST_UNITS, Tier
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.schemas.trace import Details, TraceRecorder
from matabe_ai.tasks.base import Task, TaskContext

NAME = "medication-safety"
MAX_PARTS = 100
MAX_PRESCRIBED = 40
# For all attempts together. Laravel waits 10 seconds for the whole answer
SECONDS_FOR_THE_MODEL: float = 8

Outcome = Literal["conflict", "incomplete", "no_rule_matched"]


class MedicationSafetyPayload(StrictModel):
    parts: Annotated[list[Part], Field(min_length=1, max_length=MAX_PARTS)]
    # Instead of the date of birth, which would say more than the rules need
    age: Age

    @model_validator(mode="after")
    def _has_different_parts_and_a_drug(self) -> "MedicationSafetyPayload":
        kinds = Counter(part.kind for part in self.parts)
        if len({part.id for part in self.parts}) != len(self.parts):
            raise PydanticCustomError("part_twice", "every part needs its own number")
        if not kinds["prescribed"] and not kinds["medication_history"]:
            raise PydanticCustomError("no_medication", "at least one part about drugs is needed")
        if kinds["prescribed"] > MAX_PRESCRIBED:
            raise PydanticCustomError("too_many_prescribed", "too many prescribed drugs")
        return self


class PartCoverage(StrictModel):
    part: PartId
    status: Coverage


class MedicationSafetyResult(StrictModel):
    outcome: Outcome
    findings: list[Finding]
    # Every part of the request, in its order
    coverage: list[PartCoverage]
    allergies_recorded: bool
    knowledge_version: str


@dataclass
class _Board:
    provider: Provider
    trace: TraceRecorder
    parts: list[Part]
    age: Age
    attempt: int = 0
    frame: ClinicalPrescriptionFrame = field(init=False)
    asked: list[Part] = field(init=False)
    tier: Tier = field(init=False)
    content: str = field(init=False)
    answer: ModelAnswer = field(init=False)
    conflicts: Conflicts = field(init=False)
    result: MedicationSafetyResult = field(init=False)


async def _redact_again(board: _Board, details: Details) -> None:
    counts: Counter[str] = Counter()
    parts = []
    for part in board.parts:
        redaction = redact(part.text)
        counts.update(redaction.counts)
        is_redacted = part.redacted or bool(redaction.counts)
        parts.append(part.model_copy(update={"text": redaction.text, "redacted": is_redacted}))
    board.parts = parts
    details.update(sorted(counts.items()))


async def _extract_offline(board: _Board, details: Details) -> None:
    board.frame = read_parts(board.parts, board.age, KNOWLEDGE)
    board.asked = parts_to_ask(board.parts, board.frame)
    details.update(parts=len(board.parts), not_understood=len(board.asked))


async def _route(board: _Board, details: Details) -> None:
    state = state_of(len(board.asked), sum(len(part.text) for part in board.asked), board.attempt)
    board.tier = load_policy().tier_for(state)
    details.update(attempt=board.attempt, tier=board.tier)


async def _ask_model(board: _Board, details: Details) -> None:
    details.update(attempt=board.attempt, simulated_cost_units=COST_UNITS[board.tier])
    question = question_for(NAME, board.asked, KNOWLEDGE)
    board.content = await board.provider.complete(question, ModelAnswer.model_json_schema())


async def _read_answer(board: _Board, details: Details) -> None:
    board.answer = validate_answer(board.content, ModelAnswer)
    details.update(mentions=len(board.answer.mentions))


async def _check_the_words(board: _Board, details: Details) -> None:
    before = _names_in(board.frame)
    board.frame, dropped = add_mentions(board.frame, board.answer, board.asked, KNOWLEDGE)
    details.update(added=_names_in(board.frame) - before, dropped=dropped)


async def _use_rules_only(board: _Board, details: Details) -> None:
    """What the rules read is already on the board."""


async def _reason_forward(board: _Board, details: Details) -> None:
    board.conflicts = find_conflicts(board.frame, KNOWLEDGE)
    details.update(findings=len(board.conflicts.findings))


async def _verify_backward(board: _Board, details: Details) -> None:
    verify(board.conflicts, board.frame, KNOWLEDGE)
    details.update(proofs=len(board.conflicts.proofs))


async def _report(board: _Board, details: Details) -> None:
    coverage = [PartCoverage(part=part.id, status=board.frame.coverage[part.id]) for part in board.parts]
    is_complete = board.frame.has_allergy_entry and all(entry.status == "checked" for entry in coverage)
    findings = board.conflicts.findings
    board.result = MedicationSafetyResult(
        outcome="conflict" if findings else "no_rule_matched" if is_complete else "incomplete",
        findings=findings,
        coverage=coverage,
        allergies_recorded=board.frame.has_allergy_entry,
        knowledge_version=KNOWLEDGE.version,
    )
    details.update(outcome=board.result.outcome)


def _names_in(frame: ClinicalPrescriptionFrame) -> int:
    return len(frame.drugs) + len(frame.allergies) + len(frame.conditions)


def _tree() -> Node[_Board]:
    ask_the_model = Sequence(
        Action("route", _route),
        Guard("has_a_model", lambda board: None if board.provider.has_model else "offline"),
        Action("ask_model", _ask_model),
        Action("read_answer", _read_answer),
        Action("check_the_words", _check_the_words),
    )
    return Sequence(
        Action("redact_again", _redact_again),
        Action("extract_offline", _extract_offline),
        Fallback(
            Sequence(
                Guard("something_is_unclear", lambda board: None if board.asked else "nothing_to_ask"),
                Retry(ask_the_model, attempts=len(ATTEMPTS), seconds=SECONDS_FOR_THE_MODEL),
            ),
            Action("use_rules_only", _use_rules_only),
        ),
        # After every way through the tree, so no router and no model can leave them out
        Action("reason_forward", _reason_forward),
        Action("verify_backward", _verify_backward),
        Action("report", _report),
    )


async def run(context: TaskContext, payload: MedicationSafetyPayload) -> MedicationSafetyResult:
    board = _Board(provider=context.provider, trace=context.trace, parts=payload.parts, age=payload.age)
    await _tree().run(board)
    return board.result


MEDICATION_SAFETY = Task(name=NAME, payload=MedicationSafetyPayload, result=MedicationSafetyResult, run=run)
