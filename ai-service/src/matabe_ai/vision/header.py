"""Reads only the first facts of a photo. Nothing is decoded here, so a small file with a huge picture costs nothing."""

import struct
from collections.abc import Callable
from dataclasses import dataclass
from typing import Literal

from matabe_ai.ingestion.document import RefusedDocumentError

PhotoType = Literal["jpeg", "png", "gif"]

MAX_PIXELS = 40_000_000

_PNG = b"\x89PNG\r\n\x1a\n"
# All frame headers of JPEG. 0xC4, 0xC8 and 0xCC are something else
_JPEG_FRAMES = frozenset(range(0xC0, 0xD0)) - {0xC4, 0xC8, 0xCC}
_JPEG_SCAN = 0xDA


@dataclass(frozen=True)
class Header:
    type: PhotoType
    width: int
    height: int


def read_header(content: bytes) -> Header:
    """Refuses everything that the application does not accept as a photo, and files that end too early."""
    read: Callable[[bytes], tuple[int, int, bool]]
    kind: PhotoType
    if content.startswith(b"\xff\xd8\xff"):
        kind, read = "jpeg", _read_jpeg
    elif content.startswith(_PNG):
        kind, read = "png", _read_png
    elif content.startswith((b"GIF87a", b"GIF89a")):
        kind, read = "gif", _read_gif
    else:
        raise RefusedDocumentError("not_a_photo")
    try:
        width, height, is_complete = read(content)
    except (struct.error, IndexError):
        raise RefusedDocumentError("incomplete") from None
    if width < 1 or height < 1:
        raise RefusedDocumentError("unreadable")
    if width * height > MAX_PIXELS:
        raise RefusedDocumentError("too_many_pixels")
    if not is_complete:
        # The decoder would fill the rest with grey and not say so
        raise RefusedDocumentError("incomplete")
    return Header(kind, width, height)


def _read_jpeg(content: bytes) -> tuple[int, int, bool]:
    place = 2
    size: tuple[int, int] | None = None
    while True:
        if content[place] != 0xFF:
            raise RefusedDocumentError("unreadable")
        marker = content[place + 1]
        if marker == 0xFF:
            # Any number of these can stand before a marker
            place += 1
            continue
        (length,) = struct.unpack_from(">H", content, place + 2)
        if marker in _JPEG_FRAMES:
            height, width = struct.unpack_from(">HH", content, place + 5)
            size = (width, height)
        elif marker == _JPEG_SCAN:
            if size is None:
                raise RefusedDocumentError("unreadable")
            # Only here: a small picture in the first part of the file has an end of its own
            return *size, content.find(b"\xff\xd9", place) >= 0
        place += 2 + max(2, length)


def _read_png(content: bytes) -> tuple[int, int, bool]:
    length, name, width, height = struct.unpack_from(">I4sII", content, len(_PNG))
    if (length, name) != (13, b"IHDR"):
        raise RefusedDocumentError("unreadable")
    place = len(_PNG)
    while place + 12 <= len(content):
        length, name = struct.unpack_from(">I4s", content, place)
        if name == b"IEND":
            return width, height, True
        place += 12 + length
    return width, height, False


def _read_gif(content: bytes) -> tuple[int, int, bool]:
    width, height = struct.unpack_from("<HH", content, 6)
    return width, height, True
