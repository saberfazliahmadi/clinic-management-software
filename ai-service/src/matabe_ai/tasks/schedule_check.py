"""Checks if the steps around an appointment can happen in the order and with the clock times that a clinic wants.

The request holds numbers and fixed codes only: no name of a step, no date and nothing about the patient. No language
model is asked. The answer is either one real schedule or the entries that contradict each other."""

import asyncio
from dataclasses import dataclass, field
from typing import Annotated, Literal

from pydantic import Field, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.orchestration.tree import Action, Fallback, Guard, Node, Sequence, StepFailedError
from matabe_ai.reasoning.findings import VerificationError
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.schemas.trace import Details, TraceRecorder
from matabe_ai.tasks.base import Task, TaskContext
from matabe_ai.temporal.allen import mask_of, names_of
from matabe_ai.temporal.conflicts import Conflict, can_be_shorter, shrink
from matabe_ai.temporal.entries import ClockTime, End, Entry, MinimumLength, Relation, clock_times_of
from matabe_ai.temporal.path_consistency import Paths, check_paths
from matabe_ai.temporal.search import Budget, BudgetUsedUpError, Schedule, find_schedule

NAME = "schedule-check"
MAX_STEPS = 12
MAX_RELATIONS = 30
# A week before and after the day of the appointment
MAX_MINUTE = 7 * 24 * 60
# For one request, one to two seconds. Laravel waits 10 seconds for the whole answer. The work runs in a thread, because
# the service is one process and the requests of other clinics must not wait for it
LIMITS_TO_TRY = 25_000

RelationName = Literal[
    "before",
    "meets",
    "overlaps",
    "finished_by",
    "contains",
    "starts",
    "equals",
    "started_by",
    "during",
    "finishes",
    "overlapped_by",
    "met_by",
    "after",
]
Outcome = Literal["schedule_found", "conflict", "undecided"]
DurationStatus = Literal["long_enough", "too_short", "not_checked"]
EntryKind = Literal["relation", "starts_at", "ends_at", "minimum_minutes"]
FoundBy = Literal["path_consistency", "search"]

Number = Annotated[int, Field(strict=True, ge=1, le=1_000)]
Minute = Annotated[int, Field(strict=True, ge=-MAX_MINUTE, le=MAX_MINUTE)]
Minutes = Annotated[int, Field(strict=True, ge=1, le=MAX_MINUTE)]


class Step(StrictModel):
    """Laravel gives the numbers and keeps the names. The times are minutes from midnight at the start of the day of the
    appointment."""

    id: Number
    starts_at: Minute | None = None
    ends_at: Minute | None = None
    minimum_minutes: Minutes | None = None


class RelationOfSteps(StrictModel):
    id: Number
    first: Number
    second: Number
    # One of these is wanted
    allowed: Annotated[list[RelationName], Field(min_length=1, max_length=13)]


class ScheduleCheckPayload(StrictModel):
    steps: Annotated[list[Step], Field(min_length=1, max_length=MAX_STEPS)]
    relations: Annotated[list[RelationOfSteps], Field(max_length=MAX_RELATIONS)]

    @model_validator(mode="after")
    def _has_different_steps_and_relations_between_them(self) -> "ScheduleCheckPayload":
        steps = {step.id for step in self.steps}
        if len(steps) != len(self.steps):
            raise PydanticCustomError("step_twice", "every step needs its own number")
        if len({relation.id for relation in self.relations}) != len(self.relations):
            raise PydanticCustomError("relation_twice", "every relation needs its own number")
        if any(not {relation.first, relation.second} <= steps for relation in self.relations):
            raise PydanticCustomError("unknown_step", "a relation needs two steps of the request")
        if any(relation.first == relation.second for relation in self.relations):
            raise PydanticCustomError("same_step", "a relation needs two different steps")
        return self


class PlacedStep(StrictModel):
    step: Number
    starts_at: int
    ends_at: int


class ConflictEntry(StrictModel):
    kind: EntryKind
    # Of the relation, or of the step that has this time or length
    number: Number


class Reason(StrictModel):
    """Because of the step `via`, only these relations are left between the other two."""

    first: Number
    via: Number
    second: Number
    allowed: list[RelationName]


class ConflictReport(StrictModel):
    entries: list[ConflictEntry]
    # If there is a schedule as soon as any of the entries is left out
    is_minimal: bool
    found_by: FoundBy
    reasons: list[Reason]


class DurationReport(StrictModel):
    step: Number
    status: DurationStatus


class ScheduleCheckResult(StrictModel):
    outcome: Outcome
    schedule: list[PlacedStep] | None
    conflict: ConflictReport | None
    # Every step with a minimum length, in the order of the request
    durations: list[DurationReport]


@dataclass
class _Board:
    trace: TraceRecorder
    payload: ScheduleCheckPayload
    budget: Budget
    attempt: int = 0
    steps: list[int] = field(init=False)
    entries: list[Entry] = field(init=False)
    paths: Paths = field(init=False)
    schedule: Schedule | None = None
    # Entries without a schedule. It can be more than the conflict needs
    candidates: list[Entry] = field(default_factory=list)
    conflict: Conflict | None = None
    explanation: Paths = field(init=False)
    durations: list[DurationReport] = field(init=False)
    result: ScheduleCheckResult = field(init=False)


_TIMES: tuple[End, End] = ("starts_at", "ends_at")


async def _read_entries(board: _Board, details: Details) -> None:
    entries: list[Entry] = []
    for step in board.payload.steps:
        for end in _TIMES:
            minute = getattr(step, end)
            if minute is not None:
                entries.append(ClockTime(step.id, end, minute))
        if step.minimum_minutes is not None:
            entries.append(MinimumLength(step.id, step.minimum_minutes))
    details.update(steps=len(board.payload.steps), times_and_lengths=len(entries))
    details.update(relations=len(board.payload.relations))
    board.steps = [step.id for step in board.payload.steps]
    board.entries = entries + [
        Relation(relation.id, relation.first, relation.second, mask_of(relation.allowed))
        for relation in board.payload.relations
    ]


async def _compare_paths(board: _Board, details: Details) -> None:
    board.paths = check_paths(board.steps, board.entries)
    if board.paths.conflict is not None:
        board.candidates = [entry for entry in board.entries if entry in board.paths.conflict]
    details.update(entries_in_conflict=len(board.candidates))


async def _search_a_schedule(board: _Board, details: Details) -> None:
    board.schedule = await _find(board, board.entries, details)
    if board.schedule is None:
        board.candidates = board.entries


async def _verify_conflict(board: _Board, details: Details) -> None:
    """The comparison of the paths and the search have nothing in common, so one checks the other."""
    if board.paths.conflict is None:
        details.update(already_searched=True)
    elif await _find(board, board.candidates, details) is not None:
        raise VerificationError


async def _shrink_conflict(board: _Board, details: Details) -> None:
    board.conflict = await asyncio.to_thread(shrink, board.entries, board.candidates, board.budget)
    details.update(entries=len(board.conflict.entries), is_minimal=board.conflict.is_minimal)


async def _explain_conflict(board: _Board, details: Details) -> None:
    assert board.conflict is not None  # noqa: S101
    board.explanation = check_paths(board.steps, board.conflict.entries)
    details.update(reasons=len(board.explanation.reasons))


async def _leave_undecided(board: _Board, details: Details) -> None:
    """There were too many ways to try all of them. That is neither a schedule nor a conflict."""


async def _check_durations(board: _Board, details: Details) -> None:
    lengths = [entry for entry in board.entries if isinstance(entry, MinimumLength)]
    board.durations = [
        DurationReport(step=length.step, status=await asyncio.to_thread(_status_of, length, board))
        for length in lengths
    ]
    details.update(lengths=len(lengths), not_checked=sum(entry.status == "not_checked" for entry in board.durations))


def _status_of(length: MinimumLength, board: _Board) -> DurationStatus:
    times = clock_times_of(board.entries)
    start, end = (times.get((length.step, name)) for name in _TIMES)
    if start is not None and end is not None:
        return "long_enough" if end.minute - start.minute >= length.minutes else "too_short"
    if board.conflict is not None and length in board.conflict.entries:
        return "too_short"
    if board.schedule is None:
        return "not_checked"
    # A schedule with this length exists, but only the clock times of the other steps can show that it is always so long
    try:
        return "not_checked" if can_be_shorter(length, board.entries, board.budget) else "long_enough"
    except BudgetUsedUpError:
        return "not_checked"


async def _report(board: _Board, details: Details) -> None:
    schedule = board.schedule
    conflict = board.conflict
    board.result = ScheduleCheckResult(
        outcome="schedule_found" if schedule is not None else "conflict" if conflict is not None else "undecided",
        schedule=None
        if schedule is None
        else [PlacedStep(step=step, starts_at=schedule[step][0], ends_at=schedule[step][1]) for step in board.steps],
        conflict=None if conflict is None else _report_conflict(conflict, board.explanation),
        durations=board.durations,
    )
    details.update(outcome=board.result.outcome)


def _report_conflict(conflict: Conflict, explanation: Paths) -> ConflictReport:
    return ConflictReport(
        entries=[_code_of(entry) for entry in conflict.entries],
        is_minimal=conflict.is_minimal,
        found_by="search" if explanation.conflict is None else "path_consistency",
        reasons=[
            Reason.model_validate(
                {"first": step.first, "via": step.via, "second": step.second, "allowed": names_of(step.allowed)}
            )
            for step in explanation.reasons
        ],
    )


def _code_of(entry: Entry) -> ConflictEntry:
    match entry:
        case Relation():
            return ConflictEntry(kind="relation", number=entry.number)
        case ClockTime():
            return ConflictEntry(kind=entry.end, number=entry.step)
        case MinimumLength():
            return ConflictEntry(kind="minimum_minutes", number=entry.step)


async def _find(board: _Board, entries: list[Entry], details: Details) -> Schedule | None:
    before = board.budget.left
    try:
        return await asyncio.to_thread(find_schedule, board.steps, entries, board.budget)
    except BudgetUsedUpError:
        raise StepFailedError("budget_is_used_up") from None
    finally:
        details.update(limits_tried=before - board.budget.left)


def _tree() -> Node[_Board]:
    return Sequence(
        Action("read_entries", _read_entries),
        Action("compare_paths", _compare_paths),
        Fallback(
            Sequence(
                Guard("paths_are_consistent", lambda board: "conflict" if board.candidates else None),
                # Also after consistent paths, because they do not mean that there is a schedule
                Action("search_a_schedule", _search_a_schedule),
                Guard("has_a_schedule", lambda board: "conflict" if board.schedule is None else None),
            ),
            Sequence(
                Guard("has_a_conflict", lambda board: None if board.candidates else "undecided"),
                Action("verify_conflict", _verify_conflict),
                Action("shrink_conflict", _shrink_conflict),
                Action("explain_conflict", _explain_conflict),
            ),
            Action("leave_undecided", _leave_undecided),
        ),
        Action("check_durations", _check_durations),
        Action("report", _report),
    )


async def run(context: TaskContext, payload: ScheduleCheckPayload) -> ScheduleCheckResult:
    board = _Board(trace=context.trace, payload=payload, budget=Budget(LIMITS_TO_TRY))
    await _tree().run(board)
    return board.result


SCHEDULE_CHECK = Task(name=NAME, payload=ScheduleCheckPayload, result=ScheduleCheckResult, run=run)
