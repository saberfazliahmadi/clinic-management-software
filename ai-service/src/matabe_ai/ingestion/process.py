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


def read_in_own_process(kind: str, content: bytes, seconds: float) -> dict[str, Any]:
    try:
        finished = subprocess.run(  # noqa: S603
            _COMMAND,
            input=kind.encode() + b"\n" + content,
            stdout=subprocess.PIPE,
            # A library could print a part of the file
            stderr=subprocess.DEVNULL,
            env=environment(),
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
