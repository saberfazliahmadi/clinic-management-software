"""A small behavior tree: the order of the steps of a task and what happens when one of them fails.

A node that works returns, a node that fails raises. Only the expected failures lead to another way: a mistake in the
code goes through to the caller, who then gets no result."""

import asyncio
from collections.abc import Awaitable, Callable
from typing import Protocol

from matabe_ai.providers.base import ProviderError
from matabe_ai.schemas.trace import Details, TraceRecorder


class StepFailedError(Exception):
    def __init__(self, problem: str) -> None:
        super().__init__(problem)
        self.problem = problem


_EXPECTED = (ProviderError, StepFailedError)
# The next second changes nothing about these
_STAYS = {"provider_is_remote", "provider_unreachable", "model_not_found"}


class Board(Protocol):
    """What the steps of one request share."""

    trace: TraceRecorder
    attempt: int


class Node[B: Board](Protocol):
    async def run(self, board: B) -> None: ...


class Action[B: Board]:
    def __init__(self, name: str, function: Callable[[B, Details], Awaitable[None]]) -> None:
        self._name = name
        self._function = function

    async def run(self, board: B) -> None:
        with board.trace.step(self._name) as details:
            await self._function(board, details)


class Guard[B: Board]:
    """Lets the next node run, or gives the reason why it may not."""

    def __init__(self, name: str, reason_against: Callable[[B], str | None]) -> None:
        self._name = name
        self._reason_against = reason_against

    async def run(self, board: B) -> None:
        reason = self._reason_against(board)
        if reason is not None:
            board.trace.skip(self._name, reason)
            raise StepFailedError(reason)
        board.trace.add(self._name, 0)


class Sequence[B: Board]:
    """All children, one after the other."""

    def __init__(self, *children: Node[B]) -> None:
        self._children = children

    async def run(self, board: B) -> None:
        for child in self._children:
            await child.run(board)


class Fallback[B: Board]:
    """The first child that works."""

    def __init__(self, first: Node[B], *others: Node[B]) -> None:
        self._children = (first, *others)

    async def run(self, board: B) -> None:
        for child in self._children[:-1]:
            try:
                return await child.run(board)
            except _EXPECTED:
                pass
        await self._children[-1].run(board)


class Retry[B: Board]:
    """Asks a provider again after a failure. All attempts together have one budget of time."""

    def __init__(self, child: Node[B], *, attempts: int, seconds: float) -> None:
        self._child = child
        self._attempts = attempts
        self._seconds = seconds

    async def run(self, board: B) -> None:
        try:
            async with asyncio.timeout(self._seconds):
                await self._try(board)
        except TimeoutError:
            with board.trace.step("time_budget"):
                raise StepFailedError("time_is_up") from None

    async def _try(self, board: B) -> None:
        for attempt in range(1, self._attempts + 1):
            board.attempt = attempt
            try:
                return await self._child.run(board)
            except ProviderError as error:
                if attempt == self._attempts or error.problem in _STAYS:
                    raise
