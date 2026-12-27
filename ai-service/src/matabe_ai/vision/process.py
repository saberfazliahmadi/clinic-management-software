"""Looks at a photo in another process and stops it when it takes too long."""

import sys
from typing import Any

from matabe_ai.ingestion import process
from matabe_ai.vision.header import MAX_PIXELS

# -I: neither the folder nor the environment can bring in other code
_COMMAND = [sys.executable, "-I", "-m", "matabe_ai.vision.worker"]


def look_in_own_process(content: bytes, seconds: float) -> dict[str, Any]:
    return process.run_worker(_COMMAND, content, seconds, environment())


def environment() -> dict[str, str]:
    """The decoder has the limit of the pixels too, if a file says something else at another place."""
    return process.environment() | {
        "OPENCV_IO_MAX_IMAGE_PIXELS": str(MAX_PIXELS),
        "OPENCV_LOG_LEVEL": "SILENT",
        # Every thread takes a part of the memory that the process may use
        "OPENBLAS_NUM_THREADS": "1",
    }
