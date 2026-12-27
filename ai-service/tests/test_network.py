"""The shape model of the service against the same model in PyTorch, and the file with its weights."""

import os
from collections.abc import Iterator
from typing import Any

import numpy as np
import pytest

from matabe_ai.vision import network
from matabe_ai.vision.network import SHAPES, ShapeModel, view_of
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.training.shapes import SEEDS_FOR_MEASUREMENT, draw

# CI has to compare them. Without the group for the training only this file is left out
if "CI" not in os.environ:
    pytest.importorskip("torch", reason="needs PyTorch: uv sync --group train")

import torch

from matabe_ai.vision.training import model as training


def views() -> Iterator[Pixels]:
    random = np.random.default_rng(1)
    yield random.integers(0, 256, (128, 128, 3), np.uint8)
    yield np.zeros((128, 128, 3), np.uint8)
    yield np.full((128, 128, 3), 255, np.uint8)
    for number, shape in enumerate(SHAPES * 2):
        pixels = draw(shape, SEEDS_FOR_MEASUREMENT + number).pixels
        yield view_of(pixels, (0, 0, pixels.shape[1], pixels.shape[0]))


VIEWS = list(views())


def with_random_weights() -> dict[str, np.ndarray]:
    torch.manual_seed(5)
    fresh = training.ShapeNetwork()
    fresh.train()
    with torch.no_grad():
        # So that every normalization has numbers of its own, and not 0 and 1
        for _ in range(3):
            fresh(torch.randn(16, 3, 128, 128) * 0.8 + 0.3)
        for parameter in fresh.parameters():
            parameter.add_(torch.randn_like(parameter) * 0.05)
    return training.arrays_of(fresh) | {
        "known.means": np.zeros((4, 128), np.float32),
        "known.whitening": np.eye(128, dtype=np.float32),
        "known.limit": np.array(1, np.float32),
    }


@pytest.fixture(scope="module", params=["random", "shipped"])
def weights(request: pytest.FixtureRequest) -> dict[str, np.ndarray]:
    return with_random_weights() if request.param == "random" else network.read_weights()


@pytest.fixture(scope="module")
def ours(weights: dict[str, np.ndarray]) -> ShapeModel:
    return ShapeModel(weights)


@pytest.fixture(scope="module")
def theirs(weights: dict[str, np.ndarray]) -> training.ShapeNetwork:
    return training.network_of(weights)


def test_the_model_is_small(theirs: training.ShapeNetwork) -> None:
    assert sum(parameter.numel() for parameter in theirs.parameters()) == 46_220


@pytest.mark.parametrize("view", VIEWS)
def test_numpy_calculates_the_same_as_pytorch(ours: ShapeModel, theirs: training.ShapeNetwork, view: Pixels) -> None:
    with torch.no_grad():
        features = theirs.features(training.tensor_of([view]))
        neck = theirs.neck(features.mean((2, 3)))
        scores = theirs.head(neck)
    our_features = ours.features(view)
    our_neck = ours.neck(our_features)

    assert np.abs(our_features - features[0].numpy()).max() < 1e-4
    assert np.abs(our_neck - neck[0].numpy()).max() < 1e-4
    assert np.abs(ours.logits(our_neck) - scores[0].numpy()).max() < 1e-4


@pytest.mark.parametrize("shape", SHAPES)
@pytest.mark.parametrize("view", VIEWS)
def test_the_heatmap_is_the_one_of_the_gradients(
    ours: ShapeModel, theirs: training.ShapeNetwork, view: Pixels, shape: network.Shape
) -> None:
    features = theirs.features(training.tensor_of([view])).detach().requires_grad_()
    score = theirs.head(theirs.neck(features.mean((2, 3))))[0, SHAPES.index(shape)]
    (gradients,) = torch.autograd.grad(score, features)
    # As in the paper: the mean gradient of each map is its weight
    parts = (gradients.mean((2, 3), keepdim=True) * features).detach()[0]
    expected = torch.relu(parts.sum(0)).numpy()

    ours_before_scaling = ours.gradcam(ours.features(view), shape)

    assert ours_before_scaling.shape == expected.shape == (16, 16)
    # Compared with the size of the numbers that are added up, because the heatmaps of the random weights are very weak
    assert np.abs(ours_before_scaling - expected).max() < 1e-5 * float(parts.abs().sum(0).max())


@pytest.mark.parametrize("view", VIEWS)
def test_what_the_service_gets(ours: ShapeModel, view: Pixels) -> None:
    seen = ours.look(view)

    assert set(seen.scores) == set(SHAPES)
    assert sum(seen.scores.values()) == pytest.approx(1, abs=1e-5)
    assert seen.scores[seen.shape] == max(seen.scores.values())
    # Ready to be compared with others by a simple product
    assert seen.embedding.shape == (128,)
    assert float(np.linalg.norm(seen.embedding)) == pytest.approx(1, abs=1e-5)
    assert seen.heatmap.min() >= 0
    assert seen.heatmap.max() <= 1
    assert np.isfinite(seen.distance)
    assert seen.distance >= 0


def test_a_short_training_learns_and_gives_the_same_every_time() -> None:
    from matabe_ai.vision.training import train

    plan = train.Plan(pictures=48, epochs=3, batch=16, pictures_for_limit=16, processes=1)

    first, second = train.train(plan), train.train(plan)

    assert first.losses[-1] < first.losses[0]
    assert first.weights.keys() == second.weights.keys() == network.read_weights().keys()
    assert all(np.array_equal(first.weights[name], second.weights[name]) for name in first.weights)
    # What it gives can be used at once
    assert ShapeModel(first.weights).look(VIEWS[0]).distance >= 0


def test_the_saved_file_gives_the_same_weights(tmp_path: Any) -> None:
    from matabe_ai.vision.training import train

    weights = network.read_weights()
    train.save(weights, tmp_path / "weights.npz")

    again = network.read_weights(tmp_path / "weights.npz")
    assert all(np.array_equal(weights[name], again[name]) for name in weights)
