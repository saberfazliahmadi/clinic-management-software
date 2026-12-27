"""Tells if a photo of a clinic can be judged, and which part of it stands out.

Fixed rules decide about the quality. After them a small shape model looks at the photo. It knows only four invented
shapes, and for a picture that is not like its drawings it gives no name. No language model gets the photo or anything
about it. The photo stays in the memory for this one answer and is not saved here. The answer says nothing about a
disease.

A photo that the model knows is compared with other photos of the same clinic. Their numbers come with the request,
because the application saves them and this service keeps nothing."""

import asyncio
import base64
import binascii
import hashlib
from collections.abc import Sequence
from typing import Annotated, Any, Literal

from pydantic import AfterValidator, Field, StringConstraints, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.schemas.envelope import StrictModel
from matabe_ai.tasks.base import Task, TaskContext
from matabe_ai.vision.header import PhotoType
from matabe_ai.vision.network import Shape
from matabe_ai.vision.photo import MAX_PREVIEW_BYTES
from matabe_ai.vision.policy import Disposition, Note, Reason, decide
from matabe_ai.vision.process import look_in_own_process
from matabe_ai.vision.roi import Method
from matabe_ai.vision.similar import MAX_CANDIDATES, MOST_SHOWN, is_packed, most_similar

NAME = "photo-check"
# As in the form of the application
MAX_FILE_BYTES = 10_048 * 1024
MAX_BODY_BYTES = 15_000_000
AT_ONCE = 2
# Laravel waits 10 seconds for the whole answer
SECONDS_FOR_A_PHOTO: float = 8

Problem = Literal["not_a_photo", "incomplete", "too_many_pixels", "unreadable", "too_slow"]
Share = Annotated[float, Field(ge=0, le=1)]
Brightness = Annotated[int, Field(ge=0, le=255)]
Count = Annotated[int, Field(ge=0)]
Side = Annotated[int, Field(ge=1)]
Preview = Annotated[str, StringConstraints(min_length=4, max_length=4 * (MAX_PREVIEW_BYTES // 3 + 1))]


def _numbers_of_a_photo(text: str) -> str:
    try:
        content = base64.b64decode(text, validate=True)
    except binascii.Error:
        content = b""
    if not is_packed(content) or base64.b64encode(content).decode() != text:
        raise PydanticCustomError("wrong_embedding", "these are not the numbers of a photo")
    return text


# 128 bytes, one for each number
Embedding = Annotated[str, StringConstraints(min_length=172, max_length=172), AfterValidator(_numbers_of_a_photo)]
PhotoId = Annotated[int, Field(gt=0, lt=2**63)]


class Candidate(StrictModel):
    """Another photo of the same clinic: its number in the application and what the shape model saw in it."""

    id: PhotoId
    embedding: Embedding


class PhotoCheckPayload(StrictModel):
    content_base64: Annotated[str, StringConstraints(min_length=4, max_length=4 * (MAX_FILE_BYTES // 3 + 1))]
    sha256: Annotated[str, StringConstraints(pattern=r"\A[0-9a-f]{64}\z")]
    candidates: Annotated[list[Candidate], Field(max_length=MAX_CANDIDATES)]

    @model_validator(mode="after")
    def _is_a_whole_file(self) -> "PhotoCheckPayload":
        try:
            content = self.content
        except binascii.Error:
            raise PydanticCustomError("wrong_base64", "the photo is not base64") from None
        if len(content) > MAX_FILE_BYTES:
            raise PydanticCustomError("too_large", "the photo is too large")
        if hashlib.sha256(content).hexdigest() != self.sha256:
            raise PydanticCustomError("wrong_checksum", "the photo is not the one of the checksum")
        if len({candidate.id for candidate in self.candidates}) != len(self.candidates):
            raise PydanticCustomError("repeated_photo", "every photo can be there only once")
        return self

    @property
    def content(self) -> bytes:
        return base64.b64decode(self.content_base64, validate=True)


class PhotoFacts(StrictModel):
    type: PhotoType
    # Upright, so they can be the other way round than in the file
    width: Side
    height: Side


class PhotoMeasures(StrictModel):
    content: Share
    blur: Annotated[float, Field(ge=0)] | None
    shadow: Brightness | None
    highlight: Brightness | None
    black: Share
    white: Share


class PhotoRegion(StrictModel):
    method: Method
    left: Count
    top: Count
    width: Side
    height: Side
    frame_tokens: Side
    region_tokens: Side
    saved_permille: Annotated[int, Field(ge=0, lt=1000)]


class PhotoShape(StrictModel):
    model: Literal["shapes-v1"]
    # 1 is the limit. Beyond it there is no name and there are no scores
    distance: Annotated[float, Field(ge=0, allow_inf_nan=False)]
    name: Shape | None
    scores: dict[Shape, Share] | None


class Previews(StrictModel):
    """JPEG as base64. The application makes its own address of them and takes none from here."""

    frame: Preview
    region: Preview
    # Only together with the name of a shape
    heatmap: Preview | None = None


class SimilarPhoto(StrictModel):
    id: PhotoId
    permille: Annotated[int, Field(ge=0, le=1000)]


class PhotoCheckResult(StrictModel):
    disposition: Disposition
    problem: Problem | None = None
    photo: PhotoFacts | None = None
    measures: PhotoMeasures | None = None
    reasons: list[Reason] = Field(default_factory=list)
    notes: list[Note] = Field(default_factory=list)
    region: PhotoRegion | None = None
    shape: PhotoShape | None = None
    previews: Previews | None = None
    # Both only for ADVISORY_ONLY. An empty list means that no photo is similar enough
    embedding: Embedding | None = None
    similar: Annotated[list[SimilarPhoto], Field(max_length=MOST_SHOWN)] | None = None


async def run(context: TaskContext, payload: PhotoCheckPayload) -> PhotoCheckResult:
    content = payload.content
    with context.trace.step("look_at_photo") as details:
        try:
            answer = await asyncio.to_thread(look_in_own_process, content, SECONDS_FOR_A_PHOTO)
        except RefusedDocumentError as refused:
            answer = {"disposition": decide(refused.problem, []), "problem": refused.problem}
        details.update(disposition=answer["disposition"], bytes=len(content))
    if answer.get("embedding"):
        with context.trace.step("compare_photos") as details:
            answer["similar"] = similar_photos(answer["embedding"], payload.candidates)
            details.update(candidates=len(payload.candidates), similar=len(answer["similar"]))
    return PhotoCheckResult.model_validate(answer)


def similar_photos(embedding: str, candidates: Sequence[Candidate]) -> list[dict[str, Any]]:
    photos = {candidate.id: base64.b64decode(candidate.embedding) for candidate in candidates}
    return [{"id": photo, "permille": share} for photo, share in most_similar(base64.b64decode(embedding), photos)]


PHOTO_CHECK = Task(
    name=NAME,
    payload=PhotoCheckPayload,
    result=PhotoCheckResult,
    run=run,
    max_body_bytes=MAX_BODY_BYTES,
    at_once=AT_ONCE,
)
