"""Trains the shape model with invented drawings: uv run --group train python -m matabe_ai.vision.training.train

It takes about half an hour and needs no network and no graphics card. It writes weights_v1.npz and prints the numbers
for MODEL_CARD.md. The same computer gives the same weights again, another one gives slightly different numbers."""

import argparse
import hashlib
import multiprocessing
import os
import time
from collections.abc import Sequence
from dataclasses import dataclass, field
from pathlib import Path

import cv2
import numpy as np
import torch
from numpy.typing import NDArray
from torch import nn

from matabe_ai.vision.network import SHAPES, WEIGHTS, Numbers, Weights, view_of
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.policy import reasons_to_retake
from matabe_ai.vision.quality import measure
from matabe_ai.vision.roi import find_region, section_of
from matabe_ai.vision.training.model import ShapeNetwork, arrays_of, tensor_of
from matabe_ai.vision.training.shapes import SEEDS_FOR_LIMIT, SEEDS_FOR_TRAINING, draw

SEED = 6
_FASTEST = 0.004
_THREADS = 4
# So much of the spread is taken as the same in every direction, because some directions were hardly seen
_EVEN_SPREAD = 0.05
# So many new drawings are nearer than the limit. A stricter limit stops more strange pictures, but also more drawings
_NEARER_THAN_LIMIT = 0.98


@dataclass(frozen=True)
class Plan:
    pictures: int = 9_600
    epochs: int = 14
    batch: int = 64
    pictures_for_limit: int = 2_400
    processes: int = max(1, (os.cpu_count() or 2) - 2)


@dataclass(frozen=True)
class Trained:
    weights: dict[str, Numbers]
    losses: list[float] = field(default_factory=list)
    limit: float = 0


def train(plan: Plan) -> Trained:
    torch.manual_seed(SEED)
    torch.use_deterministic_algorithms(True)
    torch.set_num_threads(_THREADS)
    views, shapes = _views(SEEDS_FOR_TRAINING, plan.pictures, plan.processes, only_good=False)
    network, losses = _learn(views, shapes, plan)
    means, whitening = _spread_of(_necks_of(network, views), shapes)
    limit = _limit_of(network, means, whitening, plan)
    known = {"known.means": means, "known.whitening": whitening, "known.limit": np.array(limit, np.float32)}
    return Trained(arrays_of(network) | known, losses, limit)


def save(weights: Weights, file: Path = WEIGHTS) -> None:
    np.savez_compressed(file, allow_pickle=False, **{name: weights[name] for name in sorted(weights)})


def _learn(views: Pixels, shapes: NDArray[np.int64], plan: Plan) -> tuple[ShapeNetwork, list[float]]:
    network = ShapeNetwork()
    # A little doubt in every answer, so that the scores do not all become 0 and 1
    loss_of = nn.CrossEntropyLoss(label_smoothing=0.05)
    optimizer = torch.optim.AdamW(network.parameters(), lr=_FASTEST, weight_decay=0.01)
    steps = plan.epochs * (len(views) // plan.batch)
    speed = torch.optim.lr_scheduler.OneCycleLR(optimizer, max_lr=_FASTEST, total_steps=steps)
    dice = np.random.default_rng(SEED)
    losses = []
    for _ in range(plan.epochs):
        network.train()
        total = 0.0
        order = dice.permutation(len(views))
        batches = len(views) // plan.batch
        for chosen in order[: batches * plan.batch].reshape(batches, plan.batch):
            batch = tensor_of(_turned(views[chosen], dice))
            optimizer.zero_grad()
            loss = loss_of(network(batch), torch.from_numpy(shapes[chosen]))
            loss.backward()
            optimizer.step()
            speed.step()
            total += float(loss.detach())
        losses.append(total / batches)
    return network.eval(), losses


def _turned(views: Pixels, dice: np.random.Generator) -> Pixels:
    """A turned shape is still the same shape."""
    turned = np.rot90(views, int(dice.integers(4)), axes=(1, 2))
    return turned[:, :, ::-1] if dice.random() < 0.5 else turned


def _necks_of(network: ShapeNetwork, views: Pixels) -> Numbers:
    with torch.no_grad():
        parts = [network.neck(network.features(tensor_of(part)).mean((2, 3))) for part in np.array_split(views, 40)]
    return np.asarray(torch.cat(parts).numpy(), np.float32)


def _spread_of(necks: Numbers, shapes: NDArray[np.int64]) -> tuple[Numbers, Numbers]:
    """The middle of each shape, and the numbers that make the spread around it the same in every direction."""
    means = np.stack([necks[shapes == number].mean(axis=0) for number in range(len(SHAPES))])
    around = (necks - means[shapes]).astype(np.float64)
    spread = around.T @ around / len(around)
    spread = (1 - _EVEN_SPREAD) * spread + _EVEN_SPREAD * np.eye(len(spread)) * np.trace(spread) / len(spread)
    return means, np.linalg.cholesky(np.linalg.inv(spread)).astype(np.float32)


def _limit_of(network: ShapeNetwork, means: Numbers, whitening: Numbers, plan: Plan) -> float:
    """With new drawings, because those of the training are nearer than any other picture."""
    views, _ = _views(SEEDS_FOR_LIMIT, plan.pictures_for_limit, plan.processes, only_good=True)
    differences = (_necks_of(network, views)[:, None] - means) @ whitening
    return float(np.quantile(np.sqrt((differences**2).sum(axis=2).min(axis=1)), _NEARER_THAN_LIMIT))


def _views(first_seed: int, pictures: int, processes: int, only_good: bool) -> tuple[Pixels, NDArray[np.int64]]:
    tasks = [(first_seed + number // len(SHAPES), number % len(SHAPES)) for number in range(pictures)]
    if processes == 1:
        found: Sequence[tuple[Pixels, bool]] = [_view_and_quality(task) for task in tasks]
    else:
        with multiprocessing.get_context("spawn").Pool(processes, initializer=cv2.setNumThreads, initargs=(1,)) as pool:
            found = pool.map(_view_and_quality, tasks, chunksize=32)
    used = [number for number, (_, is_good) in enumerate(found) if is_good or not only_good]
    return np.stack([found[number][0] for number in used]), np.array([tasks[number][1] for number in used], np.int64)


def _view_and_quality(task: tuple[int, int]) -> tuple[Pixels, bool]:
    """Exactly what the service would do with this picture."""
    seed, number = task
    pixels = draw(SHAPES[number], seed).pixels
    height, width = pixels.shape[:2]
    region, _ = find_region(pixels)
    is_good = not reasons_to_retake(measure(pixels), min(width, height))
    return view_of(pixels, section_of(region, width, height)), is_good


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--to", type=Path, default=WEIGHTS, help="another file, to compare it with the saved one")
    file: Path = parser.parse_args().to
    started = time.monotonic()
    trained = train(Plan())
    save(trained.weights, file)
    print("Loss of each round:", " ".join(f"{loss:.3f}" for loss in trained.losses))  # noqa: T201
    print(f"Limit of the distance: {trained.limit:.3f}")  # noqa: T201
    print("SHA-256 of the weights:", hashlib.sha256(file.read_bytes()).hexdigest())  # noqa: T201
    print(f"{time.monotonic() - started:.0f} s")  # noqa: T201


if __name__ == "__main__":
    main()
