"""Trains the router with Q-learning in the simulation and saves the result: uv run python -m matabe_ai.routing.train

It never runs while the service answers requests, and it never sees a text."""

import json
import random
from pathlib import Path
from typing import Any

from matabe_ai.routing.simulation import (
    COST_UNITS,
    FIRST_STATES,
    STATES,
    TIERS,
    UNITS_FOR_AN_ANSWER,
    State,
    Tier,
    chance_of_an_answer,
    next_state,
    simulate,
)

SEED = 6
EPISODES = 60_000
_EXPLORE = 0.3


def train() -> dict[str, Any]:
    # Not for a secret: the same seed has to give the same file on every computer
    dice = random.Random(SEED)  # noqa: S311
    values: dict[State, dict[Tier, float]] = {state: dict.fromkeys(TIERS, 0.0) for state in STATES}
    visits: dict[tuple[State, Tier], int] = {}
    for _ in range(EPISODES):
        state: State | None = FIRST_STATES[int(dice.random() * len(FIRST_STATES))]
        while state:
            known = values[state]
            explores = dice.random() < _EXPLORE
            tier = TIERS[int(dice.random() * len(TIERS))] if explores else max(TIERS, key=known.__getitem__)
            is_answered = dice.random() < chance_of_an_answer(state, tier)
            later = None if is_answered else next_state(state)
            reward = (UNITS_FOR_AN_ANSWER if is_answered else 0) - COST_UNITS[tier]
            expected = reward + (max(values[later].values()) if later else 0)
            visits[state, tier] = visits.get((state, tier), 0) + 1
            known[tier] += max(1 / visits[state, tier], 0.002) * (expected - known[tier])
            state = later

    tiers = {state: max(TIERS, key=values[state].__getitem__) for state in STATES}
    learned, largest = simulate(tiers), simulate(dict.fromkeys(STATES, "frontier_reasoning"))
    return {
        "version": "1",
        "about": "Learned in an invented world, see simulation.py. Units are not money and nothing was measured.",
        "training": {"seed": SEED, "episodes": EPISODES},
        "simulation": {
            "cost_units_of_the_policy": learned.average_cost_units,
            "cost_units_of_always_the_largest": largest.average_cost_units,
            "answered_by_the_policy": learned.answered,
            "answered_by_always_the_largest": largest.answered,
        },
        "tiers": {" ".join(map(str, state)): tier for state, tier in tiers.items()},
    }


if __name__ == "__main__":
    path = Path(__file__).with_name("policy_v1.json")
    path.write_text(json.dumps(train(), indent=2) + "\n", encoding="utf-8", newline="\n")
