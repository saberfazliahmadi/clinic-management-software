"""The shape model in PyTorch. network.py calculates the same without it.

A small MobileNet with squeeze-and-excitation: 46,220 numbers to learn, then the mean of each map, a normalization
(BNNeck) and one linear layer. Because nothing else follows the last maps, Grad-CAM can be written down directly."""

from collections.abc import Sequence
from typing import Any

import numpy as np
import torch
from torch import Tensor, nn

from matabe_ai.vision.network import FEATURES, LAYERS, SHAPES, Numbers, Weights
from matabe_ai.vision.photo import Pixels


class _Filters(nn.Module):
    def __init__(self, maps_in: int, maps_out: int, side: int, step: int, groups: int = 1) -> None:
        super().__init__()
        self.filters = nn.Parameter(torch.empty(maps_out, maps_in // groups, side, side))
        nn.init.kaiming_normal_(self.filters, mode="fan_out", nonlinearity="relu")
        self.normal = nn.BatchNorm2d(maps_out)
        self.step, self.groups = step, groups

    def forward(self, maps: Tensor) -> Tensor:
        padding = self.filters.shape[-1] // 2
        found = nn.functional.conv2d(maps, self.filters, stride=self.step, padding=padding, groups=self.groups)
        return torch.relu(self.normal(found))


class _Separable(nn.Module):
    """Each map alone, then all maps mixed. That needs far fewer numbers than one step for both."""

    def __init__(self, maps_in: int, maps_out: int, step: int) -> None:
        super().__init__()
        self.each = _Filters(maps_in, maps_in, 3, step, groups=maps_in)
        self.mix = _Filters(maps_in, maps_out, 1, 1)

    def forward(self, maps: Tensor) -> Tensor:
        mixed: Tensor = self.mix(self.each(maps))
        return mixed


class _Squeeze(nn.Module):
    def __init__(self, maps: int) -> None:
        super().__init__()
        self.down = nn.Linear(maps, maps // 8)
        self.up = nn.Linear(maps // 8, maps)

    def forward(self, maps: Tensor) -> Tensor:
        strength = torch.sigmoid(self.up(torch.relu(self.down(maps.mean((2, 3))))))
        return maps * strength[:, :, None, None]


class ShapeNetwork(nn.Module):
    def __init__(self) -> None:
        super().__init__()
        layers: list[nn.Module] = []
        for kind, maps_in, maps_out, step in LAYERS:
            if kind == "convolution":
                layers.append(_Filters(maps_in, maps_out, 3, step))
            elif kind == "separable":
                layers.append(_Separable(maps_in, maps_out, step))
            else:
                layers.append(_Squeeze(maps_in))
        self.layers = nn.Sequential(*layers)
        self.neck = nn.BatchNorm1d(FEATURES)
        self.head = nn.Linear(FEATURES, len(SHAPES))

    def features(self, views: Tensor) -> Tensor:
        maps: Tensor = self.layers(views)
        return maps

    def forward(self, views: Tensor) -> Tensor:
        logits: Tensor = self.head(self.neck(self.features(views).mean((2, 3))))
        return logits


def tensor_of(views: Sequence[Pixels] | Pixels) -> Tensor:
    numbers = torch.from_numpy(np.ascontiguousarray(views)).permute(0, 3, 1, 2).float()
    return (numbers / 255 - 0.5) / 0.25


def arrays_of(network: ShapeNetwork) -> dict[str, Numbers]:
    return {
        name: np.array(numbers.detach().numpy(), np.float32)
        for name, numbers in network.state_dict().items()
        # Only a counter of the training
        if not name.endswith("num_batches_tracked")
    }


def network_of(weights: Weights) -> ShapeNetwork:
    """Ready to be used, not to be trained."""
    network = ShapeNetwork()
    state: dict[str, Any] = {
        name: torch.from_numpy(np.array(numbers)) for name, numbers in weights.items() if not name.startswith("known.")
    }
    unknown = network.load_state_dict(state, strict=False)
    if unknown.unexpected_keys or not all(name.endswith("num_batches_tracked") for name in unknown.missing_keys):
        raise ValueError("these are not the weights of this model")
    return network.eval()
