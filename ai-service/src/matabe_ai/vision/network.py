"""The small shape model without PyTorch: only NumPy, so the process for a photo starts fast and stays small.

training/model.py has the same model in PyTorch, and the tests compare every step of both. The weights are made by
training/train.py from invented drawings, see MODEL_CARD.md."""

from collections.abc import Mapping
from dataclasses import dataclass
from functools import cache
from pathlib import Path
from typing import Literal, get_args

import cv2
import numpy as np
from numpy.typing import NDArray

from matabe_ai.vision.photo import Pixels

type Numbers = NDArray[np.float32]
type Weights = Mapping[str, Numbers]

# Invented shapes. They are no names of diseases, and the model knows nothing else
Shape = Literal["plain", "round_spot", "line", "ring"]
SHAPES: tuple[Shape, ...] = get_args(Shape)

VERSION = "shapes-v1"
WEIGHTS = Path(__file__).parent / "weights_v1.npz"
VIEW_SIDE = 128
FEATURES = 128
# A normalization never divides by nothing. The same number as in PyTorch
TINY = 1e-5

Kind = Literal["convolution", "separable", "squeeze"]
# What each layer does, how many maps go in and come out, and the size of its step
LAYERS: tuple[tuple[Kind, int, int, int], ...] = (
    ("convolution", 3, 16, 2),
    ("separable", 16, 32, 1),
    ("separable", 32, 64, 2),
    ("squeeze", 64, 64, 1),
    ("separable", 64, 64, 1),
    ("separable", 64, 128, 2),
    ("squeeze", 128, 128, 1),
    ("separable", 128, 128, 1),
    ("squeeze", 128, 128, 1),
)


@dataclass(frozen=True)
class Seen:
    shape: Shape
    scores: dict[Shape, float]
    # How far the picture is from the drawings of the training: 1 is the limit
    distance: float
    # 128 numbers with a length of 1, to compare pictures with each other
    embedding: Numbers
    # 16 x 16 numbers from 0 to 1: which places counted for the shape
    heatmap: Numbers


class ShapeModel:
    def __init__(self, weights: Weights) -> None:
        self._weights = weights

    def look(self, view: Pixels) -> Seen:
        features = self.features(view)
        neck = self.neck(features)
        logits = self.logits(neck)
        shares = np.exp(logits - logits.max())
        shares /= shares.sum()
        shape = SHAPES[int(shares.argmax())]
        heatmap = self.gradcam(features, shape)
        return Seen(
            shape=shape,
            scores=dict(zip(SHAPES, map(float, shares), strict=True)),
            distance=self.distance(neck),
            embedding=np.asarray(neck / max(float(np.linalg.norm(neck)), TINY), np.float32),
            heatmap=np.asarray(heatmap / max(float(heatmap.max()), TINY), np.float32),
        )

    def features(self, view: Pixels) -> Numbers:
        """The last maps of the model, 128 of 16 x 16."""
        maps: Numbers = np.asarray((view.transpose(2, 0, 1) / 255 - 0.5) / 0.25, np.float32)
        for number, (kind, _, _, step) in enumerate(LAYERS):
            name = f"layers.{number}"
            if kind == "convolution":
                maps = self._normalized(f"{name}.normal", _convolution(maps, self._weights[f"{name}.filters"], step))
            elif kind == "separable":
                maps = _each_map_alone(maps, self._weights[f"{name}.each.filters"], step)
                maps = self._normalized(f"{name}.each.normal", maps)
                maps = _mixed(maps, self._weights[f"{name}.mix.filters"])
                maps = self._normalized(f"{name}.mix.normal", maps)
            else:
                maps = self._squeezed(name, maps)
        return maps

    def neck(self, features: Numbers) -> Numbers:
        """The mean of each map, normalized."""
        return self._scaled("neck", features.mean(axis=(1, 2)))

    def logits(self, neck: Numbers) -> Numbers:
        return np.asarray(self._weights["head.weight"] @ neck + self._weights["head.bias"], np.float32)

    def gradcam(self, features: Numbers, shape: Shape) -> Numbers:
        """Grad-CAM without gradients. Behind the last maps are only a mean, a normalization and a sum, so the gradient
        of a score is the same number at every place of a map and can be written down."""
        maps, height, width = features.shape
        spread = np.sqrt(self._weights["neck.running_var"] + TINY)
        gradients = self._weights["head.weight"][SHAPES.index(shape)] * self._weights["neck.weight"] / spread
        places = (gradients / (height * width)) @ features.reshape(maps, -1)
        return np.asarray(np.maximum(places, 0).reshape(height, width), np.float32)

    def distance(self, neck: Numbers) -> float:
        """To the nearest of the four shapes, measured with the usual spread of the drawings (Mahalanobis)."""
        differences = (neck - self._weights["known.means"]) @ self._weights["known.whitening"]
        return float(np.sqrt((differences**2).sum(axis=1).min()) / self._weights["known.limit"])

    def _normalized(self, name: str, maps: Numbers) -> Numbers:
        """With the cut at 0 that follows every normalization between the layers."""
        return np.asarray(np.maximum(self._scaled(name, maps), 0), np.float32)

    def _scaled(self, name: str, numbers: Numbers) -> Numbers:
        mean, spread, scale, shift = (
            self._weights[f"{name}.{part}"].reshape(-1, *[1] * (numbers.ndim - 1))
            for part in ("running_mean", "running_var", "weight", "bias")
        )
        return np.asarray((numbers - mean) / np.sqrt(spread + TINY) * scale + shift, np.float32)

    def _squeezed(self, name: str, maps: Numbers) -> Numbers:
        """Makes whole maps weaker, depending on the mean of all of them."""
        hidden = self._weights[f"{name}.down.weight"] @ maps.mean(axis=(1, 2)) + self._weights[f"{name}.down.bias"]
        strength = self._weights[f"{name}.up.weight"] @ np.maximum(hidden, 0) + self._weights[f"{name}.up.bias"]
        return np.asarray(maps / (1 + np.exp(-strength))[:, None, None], np.float32)


def _convolution(maps: Numbers, filters: Numbers, step: int) -> Numbers:
    padded = np.pad(maps, ((0, 0), (1, 1), (1, 1)))
    windows = np.lib.stride_tricks.sliding_window_view(padded, (3, 3), axis=(1, 2))[:, ::step, ::step]
    height, width = windows.shape[1:3]
    rows = windows.transpose(0, 3, 4, 1, 2).reshape(-1, height * width)
    return np.asarray((filters.reshape(len(filters), -1) @ rows).reshape(-1, height, width), np.float32)


def _each_map_alone(maps: Numbers, filters: Numbers, step: int) -> Numbers:
    padded = np.pad(maps, ((0, 0), (1, 1), (1, 1)))
    height, width = maps.shape[1:]
    total = np.zeros((len(maps), -(-height // step), -(-width // step)), np.float32)
    for down in range(3):
        for across in range(3):
            moved = padded[:, down : down + height : step, across : across + width : step]
            total += filters[:, 0, down, across, None, None] * moved
    return total


def _mixed(maps: Numbers, filters: Numbers) -> Numbers:
    mixed = filters[:, :, 0, 0] @ maps.reshape(len(maps), -1)
    return np.asarray(mixed.reshape(-1, *maps.shape[1:]), np.float32)


def read_weights(file: Path = WEIGHTS) -> dict[str, Numbers]:
    # Without allow_pickle a file can hold only numbers and no code
    with np.load(file, allow_pickle=False) as saved:
        return {name: np.asarray(saved[name], np.float32) for name in saved.files}


@cache
def shipped_model() -> ShapeModel:
    return ShapeModel(read_weights())


def view_of(pixels: Pixels, section: tuple[int, int, int, int]) -> Pixels:
    """The square that the model gets. A long section is squeezed, in the training too."""
    left, top, width, height = section
    part = pixels[top : top + height, left : left + width]
    # INTER_AREA is only good for a smaller picture
    how = cv2.INTER_AREA if max(width, height) > VIEW_SIDE else cv2.INTER_LINEAR
    return cv2.resize(part, (VIEW_SIDE, VIEW_SIDE), interpolation=how).astype(np.uint8)
