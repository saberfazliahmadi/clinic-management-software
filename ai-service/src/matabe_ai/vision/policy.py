"""Decides with fixed limits, the first rule that fits wins. Laravel works out the same decision again.

The limits were chosen with invented pictures. No photo of a patient was used and nobody compared them with the eye of a
doctor."""

from collections.abc import Sequence
from typing import Literal

from matabe_ai.vision.quality import Measures

Disposition = Literal["REFUSED", "RETAKE_OR_MANUAL_REVIEW", "NOT_LIKE_TRAINING_IMAGES", "ADVISORY_ONLY"]
Reason = Literal["too_small", "no_content", "blurry", "too_dark", "too_bright", "low_contrast"]
Note = Literal["clipped", "region_at_edge"]

SMALLEST_SIDE = 200
LEAST_CONTENT = 0.005
MOST_BLUR = 2.5
DARKEST_HIGHLIGHT = 70
BRIGHTEST_SHADOW = 195
LEAST_CONTRAST = 25
MUCH_CLIPPING = 0.3
# 1 is the distance that nearly all new drawings of the training keep, see training/train.py
MOST_DISTANCE = 1


def decide(problem: str | None, reasons: Sequence[Reason], distance: float | None = None) -> Disposition:
    """The distance comes from the shape model. It is asked last, so it can only make a decision stricter."""
    if problem is not None:
        return "REFUSED"
    if reasons:
        return "RETAKE_OR_MANUAL_REVIEW"
    # Without a distance, or with one that is no number, the picture counts as strange
    is_known = distance is not None and distance <= MOST_DISTANCE
    return "ADVISORY_ONLY" if is_known else "NOT_LIKE_TRAINING_IMAGES"


def reasons_to_retake(measures: Measures, smaller_side: int) -> list[Reason]:
    reasons: list[Reason] = ["too_small"] if smaller_side < SMALLEST_SIDE else []
    if (
        measures.blur is None
        or measures.shadow is None
        or measures.highlight is None
        or measures.content < LEAST_CONTENT
    ):
        return [*reasons, "no_content"]
    if measures.blur > MOST_BLUR:
        reasons.append("blurry")
    if measures.highlight < DARKEST_HIGHLIGHT:
        reasons.append("too_dark")
    if measures.shadow > BRIGHTEST_SHADOW:
        reasons.append("too_bright")
    if measures.highlight - measures.shadow < LEAST_CONTRAST:
        reasons.append("low_contrast")
    return reasons


def is_clipped(measures: Measures) -> bool:
    """Only a note, because it is normal for a scan of a page and for a radiograph."""
    return measures.black + measures.white >= MUCH_CLIPPING
