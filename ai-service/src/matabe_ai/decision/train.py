"""Finds the temperature for the invented model and saves it: uv run python -m matabe_ai.decision.train"""

import json
import math
from pathlib import Path
from typing import Any

from matabe_ai.decision.calibration import soften, without_order
from matabe_ai.decision.simulation import SimulatedAnswer, answers, measure

SEED = 7
COUNT = 5_000
_PATH = Path(__file__).parent / "calibration_v1.json"
# Never below 1, which would make a model surer than it is
_TEMPERATURES = [1 + step / 20 for step in range(81)]


def _loss(cases: list[SimulatedAnswer], temperature: float) -> float:
    shares = [soften(without_order(case.first, case.second), temperature) for case in cases]
    return -sum(math.log(s if case.is_supported else 1 - s) for s, case in zip(shares, cases, strict=True))


def train() -> dict[str, Any]:
    cases = answers(SEED, COUNT)
    temperature = min(_TEMPERATURES, key=lambda value: _loss(cases, value))
    measured = measure(answers(SEED + 1, COUNT), temperature)
    return {
        "version": "1",
        "about": "Learned from an invented model, see simulation.py. It says nothing about a real one.",
        "training": {"seed": SEED, "answers": COUNT},
        "temperature": temperature,
        "simulation": {name: round(value, 4) for name, value in vars(measured).items()},
    }


if __name__ == "__main__":
    _PATH.write_text(json.dumps(train(), indent=2) + "\n", encoding="utf-8", newline="\n")
