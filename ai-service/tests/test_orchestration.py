"""The nodes of the behavior tree, without any medicine."""

import asyncio
import time

import pytest

from matabe_ai.orchestration.tree import Action, Fallback, Guard, Node, Retry, Sequence, StepFailedError
from matabe_ai.providers.base import Problem, ProviderError
from matabe_ai.schemas.trace import Details, TraceRecorder


class Board:
    def __init__(self) -> None:
        self.trace = TraceRecorder()
        self.attempt = 0
        self.done: list[str] = []


def does(name: str) -> Action[Board]:
    async def run(board: Board, details: Details) -> None:
        board.done.append(name)
        details["attempt"] = board.attempt

    return Action(name, run)


def fails(name: str, *problems: Problem | Exception) -> Action[Board]:
    """Fails once for every problem and then works."""
    left = list(problems)

    async def run(board: Board, details: Details) -> None:
        board.done.append(name)
        if left:
            problem = left.pop(0)
            raise problem if isinstance(problem, Exception) else ProviderError(problem)

    return Action(name, run)


def run(node: Node[Board]) -> Board:
    board = Board()
    asyncio.run(node.run(board))
    return board


def steps(board: Board) -> list[tuple[str, str]]:
    return [(step.name, step.status) for step in board.trace.finish().steps]


def test_a_sequence_runs_all_and_stops_at_a_failure() -> None:
    assert run(Sequence(does("a"), does("b"))).done == ["a", "b"]

    board = Board()
    with pytest.raises(ProviderError):
        asyncio.run(Sequence(does("a"), fails("b", "provider_error"), does("c")).run(board))
    assert board.done == ["a", "b"]
    assert steps(board) == [("a", "ok"), ("b", "failed")]


def test_a_fallback_takes_the_first_that_works() -> None:
    assert run(Fallback(does("a"), does("b"))).done == ["a"]

    board = run(Fallback(fails("a", "provider_error"), does("b"), does("c")))
    assert board.done == ["a", "b"]
    assert steps(board) == [("a", "failed"), ("b", "ok")]


def test_a_fallback_without_a_working_child_fails() -> None:
    with pytest.raises(ProviderError):
        run(Fallback(fails("a", "provider_timeout"), fails("b", "provider_error")))


def test_an_error_in_the_code_is_not_hidden_by_a_fallback() -> None:
    with pytest.raises(KeyError):
        run(Fallback(fails("a", KeyError("x")), does("b")))


def test_a_guard_lets_through_or_says_why_not() -> None:
    def guard(answer: str | None) -> Guard[Board]:
        return Guard("may_ask", lambda board: answer)

    assert run(Sequence(guard(None), does("a"))).done == ["a"]

    board = Board()
    with pytest.raises(StepFailedError):
        asyncio.run(Sequence(guard("offline"), does("a")).run(board))
    assert board.done == []
    (step,) = board.trace.finish().steps
    assert (step.name, step.status, step.details) == ("may_ask", "skipped", {"reason": "offline"})


def test_a_retry_counts_its_attempts_and_stops_when_it_works() -> None:
    child = fails("ask", "provider_error", "provider_answer_invalid")

    board = run(Retry(child, attempts=3, seconds=5))

    assert (board.done, board.attempt) == (["ask"] * 3, 3)
    assert steps(board) == [("ask", "failed"), ("ask", "failed"), ("ask", "ok")]


def test_a_retry_gives_up_after_its_last_attempt() -> None:
    board = Board()

    with pytest.raises(ProviderError):
        asyncio.run(
            Retry(
                fails("ask", "provider_error", "provider_error", "provider_error", "provider_error"),
                attempts=3,
                seconds=5,
            ).run(board)
        )

    assert board.done == ["ask"] * 3


@pytest.mark.parametrize("problem", ["provider_is_remote", "model_not_found", "provider_unreachable"])
def test_a_problem_that_stays_is_not_tried_again(problem: Problem) -> None:
    board = Board()

    with pytest.raises(ProviderError):
        asyncio.run(Retry(fails("ask", problem, problem), attempts=3, seconds=5).run(board))

    assert board.done == ["ask"]


def test_a_closed_guard_is_not_tried_again() -> None:
    board = Board()
    guard = Guard[Board]("may_ask", lambda board: "offline")

    with pytest.raises(StepFailedError):
        asyncio.run(Retry(guard, attempts=3, seconds=5).run(board))

    assert len(board.trace.finish().steps) == 1


def test_all_attempts_share_one_budget_of_time() -> None:
    async def wait(board: Board, details: Details) -> None:
        board.done.append("wait")
        await asyncio.sleep(0.06)
        raise ProviderError("provider_error")

    started_at = time.perf_counter()
    board = run(Fallback(Retry(Action("wait", wait), attempts=50, seconds=0.15), does("rules")))

    # Not 50 times
    assert 2 <= board.done.count("wait") <= 3
    assert board.done[-1] == "rules"
    assert time.perf_counter() - started_at < 2
    assert steps(board)[-3:] == [("wait", "failed"), ("time_budget", "failed"), ("rules", "ok")]


def test_someone_who_stops_the_whole_request_stops_the_tree() -> None:
    async def stop() -> None:
        async def wait(board: Board, details: Details) -> None:
            await asyncio.sleep(5)

        board = Board()
        async with asyncio.timeout(0.05):
            await Fallback(Retry(Action("wait", wait), attempts=3, seconds=4), does("rules")).run(board)

    with pytest.raises(TimeoutError):
        asyncio.run(stop())
