"""Runs as a process of its own for one file: python -I -m matabe_ai.ingestion.worker

The file comes from outside, and the libraries that read it can hang or need a lot of memory. The service can stop this
process without any harm. It writes one line of JSON and nothing else."""

import json
import sys
from dataclasses import asdict
from typing import Any

from matabe_ai.guidelines.candidates import extract
from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.ingestion.process import limit_memory
from matabe_ai.ingestion.reader import read_document
from matabe_ai.privacy.safe_log import location_of


def answer_to(request: bytes) -> dict[str, Any]:
    kind, _, content = request.partition(b"\n")
    try:
        document = read_document(kind.decode(), content)
        extraction = extract(document)
    except RefusedDocumentError as refused:
        return {"problem": refused.problem}
    except Exception as exception:  # noqa: BLE001
        # Without the message, which can hold a part of the file
        return {"failure": {"exception": type(exception).__name__, "location": location_of(exception)}}
    return {
        "page_count": document.page_count,
        "pages_not_read": document.pages_not_read,
        "parts_not_read": document.parts_not_read,
        **asdict(extraction),
    }


def main() -> None:
    limit_memory()
    answer = answer_to(sys.stdin.buffer.read())
    sys.stdout.buffer.write(json.dumps(answer).encode())


if __name__ == "__main__":
    main()
