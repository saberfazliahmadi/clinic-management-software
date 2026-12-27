"""What the sidecar did for an answer, step by step. It holds codes and numbers, never a text about a patient."""

import time
from collections.abc import Iterator
from contextlib import contextmanager
from typing import Literal

from pydantic import BaseModel

Details = dict[str, int | str | bool]


class TraceStep(BaseModel):
    name: str
    status: Literal["ok", "skipped", "failed"] = "ok"
    duration_ms: float
    details: Details = {}


class AuditTrace(BaseModel):
    steps: list[TraceStep]


class TraceRecorder:
    def __init__(self) -> None:
        self._steps: list[TraceStep] = []

    def add(self, name: str, duration_ms: float) -> None:
        self._steps.append(TraceStep(name=name, duration_ms=duration_ms))

    @contextmanager
    def step(self, name: str) -> Iterator[Details]:
        started_at = time.perf_counter()
        details: Details = {}
        yield details
        duration_ms = round((time.perf_counter() - started_at) * 1000, 3)
        self._steps.append(TraceStep(name=name, duration_ms=duration_ms, details=details))

    def finish(self) -> AuditTrace:
        return AuditTrace(steps=self._steps)
