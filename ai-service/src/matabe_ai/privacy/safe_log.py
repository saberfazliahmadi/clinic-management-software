"""The only way to write to the log. It takes facts from a fixed list and no free text, as LogTypes in Laravel does."""

import json
import logging
import re
import sys
import traceback
from pathlib import Path
from typing import Any, Literal

from matabe_ai.security.signing import NONCE_PATTERN, PATH_PATTERN

_logger = logging.getLogger("matabe_ai")
_PACKAGE = Path(__file__).parent.parent

_FORMATS = {
    "method": r"[A-Z]{3,7}",
    "path": PATH_PATTERN,
    "nonce": NONCE_PATTERN,
    "reason": r"[a-z]+(?:_[a-z]+)*",
    "exception": r"[A-Za-z_][A-Za-z0-9_]*",
    "location": r"[A-Za-z0-9_]+\.py:[0-9]+",
    "provider": r"[a-z_]+",
}
_NUMBERS = {"status", "clinic_id", "duration_ms", "port"}


def log_event(event: str, *, level: Literal["info", "warning"] = "info", **facts: Any) -> None:
    line: dict[str, Any] = {"event": event, "level": level}
    for name, value in facts.items():
        if name in _NUMBERS:
            line[name] = value if isinstance(value, int | float) else "invalid"
        elif name in _FORMATS:
            line[name] = value if re.fullmatch(_FORMATS[name], str(value)) else "invalid"
        else:
            raise ValueError("unknown field of the log: " + name)
    _logger.log(logging.WARNING if level == "warning" else logging.INFO, json.dumps(line))


def location_of(exception: BaseException) -> str:
    """The last place in our own code."""
    for frame in reversed(traceback.extract_tb(exception.__traceback__)):
        if _PACKAGE in Path(frame.filename).parents:
            return f"{Path(frame.filename).name}:{frame.lineno}"
    return "outside.py:0"


def write_log_to_stderr() -> None:
    handler = logging.StreamHandler(sys.stderr)
    handler.setFormatter(logging.Formatter("%(message)s"))
    _logger.addHandler(handler)
    _logger.setLevel(logging.INFO)
    _logger.propagate = False
