"""POST /v1/schedule-check, from the signed request to the signed answer."""

import asyncio
import itertools
import logging
import threading
from typing import Any, get_args

import pytest

from conftest import Sidecar, read_contract
from matabe_ai.providers.offline import OfflineProvider
from matabe_ai.schemas.trace import TraceRecorder
from matabe_ai.tasks import schedule_check
from matabe_ai.tasks.base import TaskContext
from matabe_ai.temporal import search
from matabe_ai.temporal.allen import RELATIONS
from schedules import PASSES_PATHS_BUT_IMPOSSIBLE, SHORT

PATH = "/v1/schedule-check"
REQUEST_ID = "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11"
CONTRACT = read_contract("schedule_v1.json")
PHRASES = CONTRACT["phrases"]


def step(number: int, **values: Any) -> dict[str, Any]:
    return {"id": number, "starts_at": None, "ends_at": None, "minimum_minutes": None} | values


def relation(number: int, first: int, phrase: str, second: int) -> dict[str, Any]:
    return {"id": number, "first": first, "second": second, "allowed": PHRASES[phrase]}


def body_with(steps: list[dict[str, Any]], relations: list[dict[str, Any]]) -> dict[str, Any]:
    return {"contract_version": "1", "request_id": REQUEST_ID, "payload": {"steps": steps, "relations": relations}}


def check(sidecar: Sidecar, steps: list[dict[str, Any]], *relations: dict[str, Any]) -> dict[str, Any]:
    response = sidecar.post(PATH, body_with(steps, list(relations)))
    assert response.status_code == 200, response.text
    answer: dict[str, Any] = response.json()
    return answer


def trace(answer: dict[str, Any]) -> list[tuple[str, str]]:
    return [(step["name"], step["status"]) for step in answer["trace"]["steps"]]


def test_a_day_that_fits_gets_a_real_schedule(sidecar: Sidecar) -> None:
    # The appointment at 10:00, a blood test before it, and fasting from 22:00 for at least 8 hours until the test
    answer = check(
        sidecar,
        [step(1, starts_at=600), step(2, starts_at=-120, minimum_minutes=480), step(3)],
        relation(1, 2, "directly_before", 3),
        relation(2, 3, "before", 1),
    )

    assert answer["result"] == {
        "outcome": "schedule_found",
        "schedule": [
            {"step": 1, "starts_at": 600, "ends_at": 615},
            {"step": 2, "starts_at": -120, "ends_at": 360},
            {"step": 3, "starts_at": 360, "ends_at": 375},
        ],
        "conflict": None,
        # The blood test could be earlier, because nobody said when it is
        "durations": [{"step": 2, "status": "not_checked"}],
    }
    assert (answer["task"], answer["advisory"]) == ("schedule-check", True)
    assert trace(answer) == [
        ("verify_signature", "ok"),
        ("read_entries", "ok"),
        ("compare_paths", "ok"),
        ("paths_are_consistent", "ok"),
        ("search_a_schedule", "ok"),
        ("has_a_schedule", "ok"),
        ("check_durations", "ok"),
        ("report", "ok"),
    ]


def test_a_conflict_through_other_steps_names_only_its_own_entries(sidecar: Sidecar) -> None:
    answer = check(
        sidecar,
        [step(1, starts_at=600), step(2), step(3), step(4), step(5, minimum_minutes=30)],
        relation(1, 5, "after", 1),
        relation(2, 2, "before", 3),
        relation(3, 3, "before", 4),
        relation(4, 4, "before", 2),
    )

    result = answer["result"]
    assert (result["outcome"], result["schedule"]) == ("conflict", None)
    conflict = result["conflict"]
    assert conflict["entries"] == [{"kind": "relation", "number": number} for number in (2, 3, 4)]
    assert (conflict["is_minimal"], conflict["found_by"]) == (True, "path_consistency")
    assert conflict["reasons"][-1]["allowed"] == []
    assert {conflict["reasons"][-1][name] for name in ("first", "via", "second")} == {2, 3, 4}
    assert trace(answer) == [
        ("verify_signature", "ok"),
        ("read_entries", "ok"),
        ("compare_paths", "ok"),
        ("paths_are_consistent", "skipped"),
        ("has_a_conflict", "ok"),
        ("verify_conflict", "ok"),
        ("shrink_conflict", "ok"),
        ("explain_conflict", "ok"),
        ("check_durations", "ok"),
        ("report", "ok"),
    ]


def test_fasting_that_is_too_short_is_a_conflict_with_its_clock_times(sidecar: Sidecar) -> None:
    """The start of the fasting and of the blood test are known, so its longest possible length is too."""
    answer = check(
        sidecar,
        [step(1, starts_at=600), step(2, starts_at=-60, minimum_minutes=480), step(3, starts_at=390)],
        relation(1, 2, "before", 3),
        relation(2, 3, "before", 1),
    )

    result = answer["result"]
    assert result["conflict"] == {
        "entries": [
            {"kind": "starts_at", "number": 2},
            {"kind": "minimum_minutes", "number": 2},
            {"kind": "starts_at", "number": 3},
            {"kind": "relation", "number": 1},
        ],
        "is_minimal": True,
        # The algebra knows no lengths
        "found_by": "search",
        "reasons": [],
    }
    assert result["durations"] == [{"step": 2, "status": "too_short"}]
    assert ("paths_are_consistent", "ok") in trace(answer)
    assert ("has_a_schedule", "skipped") in trace(answer)


@pytest.mark.parametrize(
    ("fasting", "test_starts_at", "phrase", "outcome", "status"),
    [
        ({"starts_at": -120, "ends_at": 360}, None, "before", "schedule_found", "long_enough"),
        ({"starts_at": -120, "ends_at": 300}, None, "before", "conflict", "too_short"),
        ({"starts_at": -120}, None, "before", "schedule_found", "not_checked"),
        ({"ends_at": 360}, None, "before", "schedule_found", "not_checked"),
        ({}, 420, "directly_before", "schedule_found", "not_checked"),
        ({"starts_at": -120}, 420, "before", "schedule_found", "not_checked"),
        ({"starts_at": -120}, 420, "directly_before", "schedule_found", "long_enough"),
    ],
)
def test_a_length_is_checked_only_with_clock_times(
    sidecar: Sidecar, fasting: dict[str, int], test_starts_at: int | None, phrase: str, outcome: str, status: str
) -> None:
    steps = [step(1, starts_at=600), step(2, minimum_minutes=480, **fasting), step(3, starts_at=test_starts_at)]

    result = check(sidecar, steps, relation(1, 2, phrase, 3), relation(2, 3, "before", 1))["result"]

    assert (result["outcome"], result["durations"]) == (outcome, [{"step": 2, "status": status}])


def test_a_length_outside_of_the_shown_conflict_is_not_called_checked(sidecar: Sidecar) -> None:
    result = check(
        sidecar,
        [
            step(1, starts_at=600),
            step(2, starts_at=700),
            step(3, minimum_minutes=30),
            step(4, starts_at=0, ends_at=60, minimum_minutes=60),
            step(5, starts_at=0, ends_at=60, minimum_minutes=61),
        ],
        relation(1, 2, "before", 1),
    )["result"]

    assert result["outcome"] == "conflict"
    assert {entry["status"] for entry in result["durations"] if entry["step"] == 3} == {"not_checked"}
    assert {entry["status"] for entry in result["durations"] if entry["step"] == 4} == {"long_enough"}
    # Also when the answer shows another conflict
    assert {entry["status"] for entry in result["durations"] if entry["step"] == 5} == {"too_short"}


def test_the_network_that_passes_the_paths_is_a_conflict(sidecar: Sidecar) -> None:
    relations = [
        {"id": number, "first": first + 1, "second": second + 1, "allowed": [SHORT[name] for name in names.split()]}
        for number, ((first, second), names) in enumerate(PASSES_PATHS_BUT_IMPOSSIBLE.items(), start=1)
    ]

    answer = check(sidecar, [step(number) for number in range(1, 6)], *relations)

    assert ("paths_are_consistent", "ok") in trace(answer)
    assert answer["result"]["outcome"] == "conflict"
    assert answer["result"]["conflict"]["is_minimal"] is True


def crowded_day() -> tuple[list[dict[str, Any]], list[dict[str, Any]]]:
    """Seven steps of an hour in six hours, one after the other in any order."""
    steps = [step(8, starts_at=0, ends_at=360), *(step(number, minimum_minutes=60) for number in range(1, 8))]
    pairs = list(itertools.combinations(range(1, 8), 2))
    apart = [relation(number, first, "apart", second) for number, (first, second) in enumerate(pairs, start=1)]
    within = [relation(100 + number, number, "within", 8) for number in range(1, 8)]
    return steps, apart + within


def test_a_crowded_day_is_decided(sidecar: Sidecar) -> None:
    steps, relations = crowded_day()

    assert check(sidecar, steps, *relations)["result"]["outcome"] == "conflict"
    steps[0]["ends_at"] = 420
    assert check(sidecar, steps, *relations)["result"]["outcome"] == "schedule_found"


@pytest.mark.parametrize("minutes", [360, 420])
def test_the_search_never_runs_in_the_thread_that_answers_the_other_requests(
    monkeypatch: pytest.MonkeyPatch, minutes: int
) -> None:
    """The service is one process, and Laravel waits only two seconds for its status."""
    in_main_thread: dict[str, bool] = {}

    def watch(name: str) -> None:
        original = getattr(schedule_check, name)

        def watched(*values: Any) -> Any:
            in_main_thread[name] = threading.current_thread() is threading.main_thread()
            return original(*values)

        monkeypatch.setattr(schedule_check, name, watched)

    for name in ("find_schedule", "shrink", "can_be_shorter"):
        watch(name)
    steps, relations = crowded_day()
    steps[0]["ends_at"] = minutes
    payload = schedule_check.ScheduleCheckPayload.model_validate({"steps": steps, "relations": relations})

    result = asyncio.run(schedule_check.run(TaskContext(11, OfflineProvider({}), TraceRecorder()), payload))

    if result.outcome == "conflict":
        assert in_main_thread == {"find_schedule": False, "shrink": False}
    else:
        assert in_main_thread == {"find_schedule": False, "can_be_shorter": False}


def test_a_length_is_not_called_checked_when_the_time_for_it_is_over(
    sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch
) -> None:
    steps = [step(1, starts_at=600), step(2, starts_at=-120, minimum_minutes=480), step(3, starts_at=420)]
    relations = [relation(1, 2, "directly_before", 3), relation(2, 3, "before", 1)]
    results = []
    for limits in range(60):
        monkeypatch.setattr(schedule_check, "LIMITS_TO_TRY", limits)
        result = check(sidecar, steps, *relations)["result"]
        results.append((result["outcome"], result["durations"][0]["status"]))

    # With more and more limits: nothing, then only the schedule, then the length too
    assert list(dict.fromkeys(results)) == [
        ("undecided", "not_checked"),
        ("schedule_found", "not_checked"),
        ("schedule_found", "long_enough"),
    ]


def test_the_reasons_name_only_steps_of_the_shown_conflict(sidecar: Sidecar) -> None:
    """The comparison of all entries comes to this conflict through step 1, which has nothing to do with it."""
    conflict = check(
        sidecar,
        [step(1), step(2), step(3), step(4)],
        relation(1, 2, "before_with_a_gap", 3),
        relation(2, 4, "starting_together", 1),
        relation(3, 4, "within", 3),
        relation(4, 2, "after", 4),
    )["result"]["conflict"]

    assert [entry["number"] for entry in conflict["entries"]] == [1, 3, 4]
    assert conflict["reasons"] == [{"first": 2, "via": 4, "second": 3, "allowed": []}]


def test_too_many_ways_are_undecided_and_not_a_guess(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(schedule_check, "LIMITS_TO_TRY", 1_000)
    steps, relations = crowded_day()

    answer = check(sidecar, steps, *relations)

    result = answer["result"]
    assert (result["outcome"], result["schedule"], result["conflict"]) == ("undecided", None, None)
    assert {entry["status"] for entry in result["durations"]} == {"not_checked"}
    failed = [entry for entry in answer["trace"]["steps"] if entry["status"] == "failed"]
    assert [(entry["name"], entry["details"]["problem"]) for entry in failed] == [
        ("search_a_schedule", "budget_is_used_up")
    ]
    assert ("leave_undecided", "ok") in trace(answer)


def test_a_conflict_that_could_not_be_made_smaller_says_so(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    # Enough to find the conflict, but not to leave out its entries one after the other
    monkeypatch.setattr(schedule_check, "LIMITS_TO_TRY", 14)

    result = check(
        sidecar,
        [step(1, starts_at=600), step(2), step(3)],
        relation(1, 1, "before", 2),
        relation(2, 2, "before", 3),
        relation(3, 3, "before", 1),
    )["result"]

    assert (result["outcome"], result["conflict"]["is_minimal"]) == ("conflict", False)


@pytest.mark.parametrize(
    ("change", "problem"),
    [
        (lambda payload: payload["steps"][1].update(id=1), "step_twice"),
        (lambda payload: payload["relations"].append(relation(1, 1, "after", 2)), "relation_twice"),
        (lambda payload: payload["relations"][0].update(second=9), "unknown_step"),
        (lambda payload: payload["relations"][0].update(second=2), "same_step"),
        (lambda payload: payload["relations"][0].update(allowed=[]), "too_short"),
        (lambda payload: payload["relations"][0].update(allowed=["sideways"]), "literal_error"),
        (lambda payload: payload.update(steps=[]), "too_short"),
        (lambda payload: payload.update(steps=[step(number) for number in range(1, 14)]), "too_long"),
        (lambda payload: payload["steps"][0].update(starts_at="10:00"), "int_type"),
        (lambda payload: payload["steps"][0].update(starts_at=True), "int_type"),
        (lambda payload: payload["steps"][0].update(starts_at=10_081), "less_than_equal"),
        (lambda payload: payload["steps"][0].update(ends_at=-10_081), "greater_than_equal"),
        (lambda payload: payload["steps"][0].update(minimum_minutes=0), "greater_than_equal"),
        # There is no field for a text, so no name of a patient can get here
        (lambda payload: payload["steps"][0].update(name="Greta Zimmermann"), "extra_forbidden"),
        (lambda payload: payload.update(note="Greta Zimmermann"), "extra_forbidden"),
    ],
)
def test_other_requests_are_refused_without_their_content(
    sidecar: Sidecar, change: Any, problem: str, caplog: pytest.LogCaptureFixture
) -> None:
    body = body_with([step(1, starts_at=600), step(2)], [relation(1, 2, "before", 1)])
    change(body["payload"])

    with caplog.at_level(logging.DEBUG):
        response = sidecar.post(PATH, body)

    assert response.status_code == 422
    assert problem in response.json()["problems"]
    assert "Zimmermann" not in response.text + caplog.text
    assert "sideways" not in response.text


def test_the_lists_are_those_of_the_contract() -> None:
    assert tuple(CONTRACT["relations"]) == RELATIONS == get_args(schedule_check.RelationName)
    assert tuple(CONTRACT["outcomes"]) == get_args(schedule_check.Outcome)
    assert tuple(CONTRACT["durations"]) == get_args(schedule_check.DurationStatus)
    assert tuple(CONTRACT["entries"]) == get_args(schedule_check.EntryKind)
    assert tuple(CONTRACT["found_by"]) == get_args(schedule_check.FoundBy)
    assert (CONTRACT["max_steps"], CONTRACT["max_relations"]) == (
        schedule_check.MAX_STEPS,
        schedule_check.MAX_RELATIONS,
    )
    assert (CONTRACT["min_minute"], CONTRACT["max_minute"]) == (-schedule_check.MAX_MINUTE, schedule_check.MAX_MINUTE)


def test_the_examples_for_the_application_are_real_answers(sidecar: Sidecar) -> None:
    examples = read_contract("schedule_answer_v1.json")["examples"]

    assert set(examples) == {"schedule_found", "conflict", "conflict_of_times"}
    for name, example in examples.items():
        body = {"contract_version": "1", "request_id": REQUEST_ID, "payload": example["payload"]}
        answer = sidecar.post(PATH, body).json()
        assert answer["result"] == example["result"], name


def test_the_status_names_the_task(sidecar: Sidecar) -> None:
    assert sidecar.get("/v1/status").json()["tasks"] == ["connection-test", "medication-safety", "schedule-check"]


def test_a_schedule_that_does_not_fit_leads_to_no_answer(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(search, "_place", lambda *_: {1: (600, 610), 2: (605, 620)})

    response = sidecar.post(PATH, body_with([step(1, starts_at=600), step(2)], [relation(1, 1, "before", 2)]))

    assert (response.status_code, response.json()) == (500, {"error": "verification_failed"})


def test_a_conflict_that_the_search_does_not_confirm_leads_to_no_answer(
    sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setattr(schedule_check, "find_schedule", lambda *_: {1: (600, 610)})

    circle = [relation(1, 1, "before", 2), relation(2, 2, "before", 1)]
    response = sidecar.post(PATH, body_with([step(1), step(2)], circle))

    assert (response.status_code, response.json()) == (500, {"error": "verification_failed"})
