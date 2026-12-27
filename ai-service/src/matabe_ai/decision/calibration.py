"""Two corrections for the score of a language model that compares an answer with its passages.

- The options are asked in both orders, because a model can prefer the first one. The mean of both has no order.
- A temperature makes the score softer, because models are too sure of themselves.

The temperature comes from an invented model (simulation.py) and says nothing about a real one. That is why a score can
only add a doubt: the fixed rules have to agree first."""

import json
import math
from pathlib import Path
from typing import Literal

PATH = Path(__file__).parent / "calibration_v1.json"
TEMPERATURE: float = json.loads(PATH.read_text(encoding="utf-8"))["temperature"]

MAX_ORDER_DIFFERENCE = 0.2
LOWEST_SCORE = 0.7
_EDGE = 0.001


def logit_of(share: float) -> float:
    share = min(1 - _EDGE, max(_EDGE, share))
    return math.log(share / (1 - share))


def share_of(logit: float) -> float:
    return 1 / (1 + math.exp(-logit))


def order_difference(first: float, second: float) -> float:
    return abs(first - second)


def without_order(first: float, second: float) -> float:
    return share_of((logit_of(first) + logit_of(second)) / 2)


def soften(share: float, temperature: float) -> float:
    return share_of(logit_of(share) / temperature)


def score_of(first: float, second: float) -> float:
    return soften(without_order(first, second), TEMPERATURE)


def doubts_of(first: float, second: float) -> set[Literal["order_unstable", "score_too_low"]]:
    doubts: set[Literal["order_unstable", "score_too_low"]] = set()
    if order_difference(first, second) > MAX_ORDER_DIFFERENCE:
        doubts.add("order_unstable")
    if score_of(first, second) < LOWEST_SCORE:
        doubts.add("score_too_low")
    return doubts
