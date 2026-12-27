"""The sizes that all steps share."""

import cv2
import numpy as np
from numpy.typing import NDArray

type Pixels = NDArray[np.uint8]

# The measures belong to this size, so that a large photo and a small one of the same thing get the same numbers
WORKING_SIDE = 1024
PREVIEW_SIDE = 480
MAX_PREVIEW_BYTES = 200_000


def shrink(pixels: Pixels, longest_side: int) -> Pixels:
    """Never larger than before."""
    height, width = pixels.shape[:2]
    if max(height, width) <= longest_side:
        return pixels
    return cv2.resize(pixels, size_within(width, height, longest_side), interpolation=cv2.INTER_AREA).astype(np.uint8)


def size_within(width: int, height: int, longest_side: int) -> tuple[int, int]:
    """In whole numbers, because Laravel calculates the same."""
    longest = max(width, height)
    if longest <= longest_side:
        return width, height
    return max(1, width * longest_side // longest), max(1, height * longest_side // longest)
