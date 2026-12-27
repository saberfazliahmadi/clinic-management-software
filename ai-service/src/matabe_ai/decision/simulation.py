"""An invented model that prefers the first option and is too sure of itself. Nothing here was measured on a real one.

It shows that the two corrections do what they should, for a mistake that is known because it was built in."""

import random
from collections.abc import Sequence
from dataclasses import dataclass

from matabe_ai.decision.calibration import logit_of, share_of, soften, without_order

TOO_SURE = 2.5
PREFERS_THE_FIRST = 0.8
_BINS = 10


@dataclass(frozen=True)
class SimulatedAnswer:
    # The score for "supported" when it is the first option, and when it is the second
    first: float
    second: float
    is_supported: bool


@dataclass(frozen=True)
class Measured:
    # How often the choice changes when only the order of the options changes
    changed_by_order_before: float
    changed_by_order_after: float
    # Expected calibration error
    error_before: float
    error_after: float


def answers(seed: int, count: int) -> list[SimulatedAnswer]:
    # Not for a secret: the same seed has to give the same numbers on every computer
    dice = random.Random(seed)  # noqa: S311
    found = []
    for _ in range(count):
        true_share = 0.02 + 0.96 * dice.random()
        known = logit_of(true_share)
        found.append(
            SimulatedAnswer(
                first=share_of(TOO_SURE * (known + PREFERS_THE_FIRST)),
                second=share_of(TOO_SURE * (known - PREFERS_THE_FIRST)),
                is_supported=dice.random() < true_share,
            )
        )
    return found


def measure(cases: Sequence[SimulatedAnswer], temperature: float) -> Measured:
    corrected = [soften(without_order(case.first, case.second), temperature) for case in cases]
    flipped = [soften(without_order(case.second, case.first), temperature) for case in cases]
    return Measured(
        changed_by_order_before=sum((c.first > 0.5) != (c.second > 0.5) for c in cases) / len(cases),
        changed_by_order_after=sum((a > 0.5) != (b > 0.5) for a, b in zip(corrected, flipped, strict=True))
        / len(cases),
        error_before=calibration_error([case.first for case in cases], cases),
        error_after=calibration_error(corrected, cases),
    )


def calibration_error(shares: Sequence[float], cases: Sequence[SimulatedAnswer]) -> float:
    bins: list[list[tuple[float, bool]]] = [[] for _ in range(_BINS)]
    for share, case in zip(shares, cases, strict=True):
        bins[min(_BINS - 1, int(share * _BINS))].append((share, case.is_supported))
    return sum(abs(sum(share - is_right for share, is_right in found)) for found in bins) / len(cases)
