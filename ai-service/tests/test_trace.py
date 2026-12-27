"""The trace has to show what really happened, also when a step failed."""

import asyncio

import pytest

from matabe_ai.providers.base import ProviderError
from matabe_ai.schemas.trace import TraceRecorder


def test_a_step_that_works_is_recorded_with_its_details() -> None:
    trace = TraceRecorder()

    with trace.step("read") as details:
        details["parts"] = 3

    step = trace.finish().steps[0]
    assert (step.name, step.status, step.details) == ("read", "ok", {"parts": 3})
    assert step.duration_ms >= 0


def test_a_step_that_fails_is_recorded_and_the_error_goes_on() -> None:
    trace = TraceRecorder()

    def ask() -> None:
        with trace.step("ask_provider") as details:
            details["attempt"] = 1
            raise ProviderError("provider_timeout")

    with pytest.raises(ProviderError):
        ask()

    step = trace.finish().steps[0]
    assert (step.name, step.status) == ("ask_provider", "failed")
    assert step.details == {"attempt": 1, "problem": "provider_timeout"}


def test_the_message_of_an_error_is_not_recorded() -> None:
    trace = TraceRecorder()

    with pytest.raises(ValueError, match="Zimmermann"), trace.step("read"):
        raise ValueError("Zimmermann has epilepsy")

    assert trace.finish().steps[0].details == {"problem": "ValueError"}


def test_a_step_that_was_stopped_from_outside_is_recorded_too() -> None:
    trace = TraceRecorder()

    async def run() -> None:
        with trace.step("ask_provider"):
            await asyncio.sleep(60)

    async def stop_it() -> None:
        async with asyncio.timeout(0.01):
            await run()

    with pytest.raises(TimeoutError):
        asyncio.run(stop_it())

    step = trace.finish().steps[0]
    assert (step.status, step.details) == ("failed", {"problem": "CancelledError"})


def test_a_step_that_was_not_needed_has_the_reason() -> None:
    trace = TraceRecorder()

    trace.skip("ask_provider", "provider_is_offline")

    step = trace.finish().steps[0]
    assert (step.name, step.status, step.details) == ("ask_provider", "skipped", {"reason": "provider_is_offline"})
