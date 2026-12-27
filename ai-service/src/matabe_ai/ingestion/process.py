"""Reads a file in another process and stops it when it takes too long."""

import json
import os
import subprocess
import sys
from typing import Any

from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.privacy.safe_log import log_event

# -I: neither the folder nor the environment can bring in other code
_COMMAND = [sys.executable, "-I", "-m", "matabe_ai.ingestion.worker"]
MAX_MEMORY_BYTES = 1_500_000_000


def read_in_own_process(kind: str, content: bytes, seconds: float) -> dict[str, Any]:
    return run_worker(_COMMAND, kind.encode() + b"\n" + content, seconds, environment())


def run_worker(command: list[str], request: bytes, seconds: float, variables: dict[str, str]) -> dict[str, Any]:
    try:
        finished = subprocess.run(  # noqa: S603
            command,
            input=request,
            stdout=subprocess.PIPE,
            # A library could print a part of the file
            stderr=subprocess.DEVNULL,
            env=variables,
            timeout=seconds,
            check=False,
        )
    except subprocess.TimeoutExpired:
        raise RefusedDocumentError("too_slow") from None
    return read_answer(finished.stdout)


def environment() -> dict[str, str]:
    """Only what Windows needs to start Python. The secret of the service is not for this process."""
    return {name: os.environ[name] for name in ("SYSTEMROOT",) if name in os.environ}


def read_answer(output: bytes) -> dict[str, Any]:
    try:
        answer = json.loads(output)
    except ValueError:
        answer = None
    if not isinstance(answer, dict):
        # Also when the system stopped the process because of its memory
        log_event("worker_failed", level="warning", reason="no_answer")
        raise RefusedDocumentError("unreadable")
    if "failure" in answer:
        log_event("worker_failed", level="warning", **answer["failure"])
        raise RefusedDocumentError("unreadable")
    if "problem" in answer:
        raise RefusedDocumentError(answer["problem"])
    return answer


def limit_memory() -> None:
    """The process calls this itself before it reads anything."""
    # Windows has no such limit. There only the size of the file and the time protect the computer
    if sys.platform != "win32":
        import resource

        resource.setrlimit(resource.RLIMIT_AS, (MAX_MEMORY_BYTES, MAX_MEMORY_BYTES))
