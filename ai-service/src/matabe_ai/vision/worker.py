"""Runs as a process of its own for one photo: python -I -m matabe_ai.vision.worker

The photo comes from outside, and a decoder can hang, crash or need a lot of memory. The service can stop this process
without any harm. It writes one line of JSON and nothing else."""

import base64
import json
import sys
from dataclasses import asdict
from typing import Any

import cv2
import numpy as np

from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.ingestion.process import limit_memory
from matabe_ai.privacy.safe_log import location_of
from matabe_ai.vision.header import Header, read_header
from matabe_ai.vision.photo import MAX_PREVIEW_BYTES, PREVIEW_SIDE, Pixels, shrink
from matabe_ai.vision.policy import Note, decide, is_clipped, reasons_to_retake
from matabe_ai.vision.quality import measure
from matabe_ai.vision.roi import Region, find_region

_GREY = 128


def look_at(content: bytes) -> dict[str, Any]:
    header = read_header(content)
    pixels = _decode(content, header)
    height, width = pixels.shape[:2]
    measures = measure(pixels)
    reasons = reasons_to_retake(measures, min(width, height))
    notes: list[Note] = ["clipped"] if is_clipped(measures) else []
    region = previews = None
    if not reasons:
        # Only then, because a region in a photo that can not be judged would be a guess
        region, is_at_edge = find_region(pixels)
        notes += ["region_at_edge"] if is_at_edge else []
        previews = _previews_of(pixels, region)
    return {
        "disposition": decide(None, reasons),
        "photo": {"type": header.type, "width": width, "height": height},
        "measures": asdict(measures),
        "reasons": reasons,
        "notes": notes,
        "region": asdict(region) if region else None,
        "previews": previews,
    }


def _decode(content: bytes, header: Header) -> Pixels:
    """Upright, as the camera noted it. Of a moving picture only the first frame."""
    try:
        pixels = cv2.imdecode(np.frombuffer(content, np.uint8), cv2.IMREAD_COLOR)
    except cv2.error:
        pixels = None
    if pixels is None or sorted(pixels.shape[:2]) != sorted((header.width, header.height)):
        raise RefusedDocumentError("unreadable")
    return pixels.astype(np.uint8, copy=False)


def _previews_of(pixels: Pixels, region: Region) -> dict[str, bytes]:
    """New small pictures without the hidden data of the file, such as the place of the camera.

    Everything outside of the region is covered. That can hide a name at the edge, but nobody looked for names."""
    rows, columns = slice(region.top, region.top + region.height), slice(region.left, region.left + region.width)
    frame = shrink(pixels, PREVIEW_SIDE)
    down, across = frame.shape[0] / pixels.shape[0], frame.shape[1] / pixels.shape[1]
    covered = np.full_like(frame, _GREY)
    inside = (
        slice(round(rows.start * down), max(1, round(rows.stop * down))),
        slice(round(columns.start * across), max(1, round(columns.stop * across))),
    )
    covered[inside] = frame[inside]
    return {"frame": _jpeg_of(covered), "region": _jpeg_of(shrink(pixels[rows, columns], PREVIEW_SIDE))}


def _jpeg_of(pixels: Pixels) -> bytes:
    for quality in (80, 50, 20):
        done, content = cv2.imencode(".jpg", pixels, [cv2.IMWRITE_JPEG_QUALITY, quality])
        if done and content.size <= MAX_PREVIEW_BYTES:
            return content.tobytes()
    raise RefusedDocumentError("unreadable")


def answer_to(content: bytes) -> dict[str, Any]:
    try:
        answer = look_at(content)
    except RefusedDocumentError as refused:
        return {"problem": refused.problem}
    except Exception as exception:  # noqa: BLE001
        # Without the message, as for the guidelines
        return {"failure": {"exception": type(exception).__name__, "location": location_of(exception)}}
    if answer["previews"]:
        answer["previews"] = {name: base64.b64encode(jpeg).decode() for name, jpeg in answer["previews"].items()}
    return answer


def main() -> None:
    limit_memory()
    # Every thread takes a part of the memory that the process may use
    cv2.setNumThreads(1)
    answer = answer_to(sys.stdin.buffer.read())
    sys.stdout.buffer.write(json.dumps(answer).encode())


if __name__ == "__main__":
    main()
