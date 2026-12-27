"""Text files in UTF-8. An empty line ends a paragraph."""

import re

from matabe_ai.ingestion.document import Block, Document, RefusedDocumentError, clean, level_of

_HEADING = re.compile(r"(#+)\s+(.+)|(\d+(?:\.\d+)*\.?\s+\S.{0,100})")
_ITEM = re.compile(r"[-*•]\s+")


def read_plain(content: bytes) -> Document:
    try:
        text = content.decode("utf-8-sig")
    except UnicodeDecodeError:
        raise RefusedDocumentError("unreadable") from None
    if "\0" in text:
        raise RefusedDocumentError("unreadable")

    blocks: list[Block] = []
    for part in re.split(r"\n[ \t]*\n", text.replace("\r\n", "\n").replace("\r", "\n")):
        lines = [line.strip() for line in part.split("\n") if line.strip()]
        if not lines:
            continue
        heading = _HEADING.fullmatch(lines[0]) if len(lines) == 1 else None
        if heading and heading[1]:
            blocks.append(Block("heading", clean(heading[2]), level=len(heading[1])))
        elif heading and not lines[0].endswith((".", ",", ";", ":")):
            blocks.append(Block("heading", clean(lines[0]), level=level_of(lines[0])))
        else:
            blocks += _paragraphs_of(lines)
    return Document(blocks)


def _paragraphs_of(lines: list[str]) -> list[Block]:
    blocks: list[Block] = []
    for line in lines:
        item = _ITEM.match(line)
        if item:
            blocks.append(Block("list_item", clean(line[item.end() :])))
        elif blocks:
            blocks[-1] = Block(blocks[-1].kind, clean(f"{blocks[-1].text} {line}"))
        else:
            blocks.append(Block("paragraph", clean(line)))
    return blocks
