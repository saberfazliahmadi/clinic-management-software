"""An invented world to train the router in: how often each size of model gives a useful answer and what it costs.

The numbers are assumptions and not measurements. They are in units, not in money, and no patient is behind them. The
world is small enough to work out the best choices exactly, which the tests compare with the training."""

import itertools
from collections.abc import Mapping
from dataclasses import dataclass
from typing import Literal, NamedTuple

Tier = Literal["small_local", "mid_tier", "frontier_reasoning"]
Unclear = Literal["one", "some", "many"]
Length = Literal["short", "medium", "long"]

TIERS: tuple[Tier, ...] = ("small_local", "mid_tier", "frontier_reasoning")
UNCLEAR: tuple[Unclear, ...] = ("one", "some", "many")
LENGTHS: tuple[Length, ...] = ("short", "medium", "long")
ATTEMPTS = (1, 2, 3)

COST_UNITS: dict[Tier, int] = {"small_local": 1, "mid_tier": 5, "frontier_reasoning": 25}
UNITS_FOR_AN_ANSWER = 60

# The chance of a useful answer in the easiest case, and what every step of difficulty and every failure takes away
_CHANCE: dict[Tier, tuple[float, float, float]] = {
    "small_local": (0.85, 0.16, 0.30),
    "mid_tier": (0.93, 0.07, 0.10),
    "frontier_reasoning": (0.98, 0.01, 0.02),
}


class State(NamedTuple):
    unclear: Unclear
    length: Length
    attempt: int


@dataclass(frozen=True)
class Figures:
    average_value: float
    average_cost_units: float
    answered: float


STATES = [State(*values) for values in itertools.product(UNCLEAR, LENGTHS, ATTEMPTS)]
FIRST_STATES = [state for state in STATES if state.attempt == 1]


def chance_of_an_answer(state: State, tier: Tier) -> float:
    start, by_difficulty, by_failure = _CHANCE[tier]
    difficulty = UNCLEAR.index(state.unclear) + LENGTHS.index(state.length)
    return max(0.02, start - by_difficulty * difficulty - by_failure * (state.attempt - 1))


def next_state(state: State) -> State | None:
    """After a failure. Without a next attempt the offline rules answer alone."""
    return state._replace(attempt=state.attempt + 1) if state.attempt < ATTEMPTS[-1] else None


def simulate(tiers: Mapping[State, Tier]) -> Figures:
    """The average over all first states, calculated and not drawn."""
    all_figures = [_figures_from(state, tiers) for state in FIRST_STATES]
    count = len(all_figures)
    return Figures(*(round(sum(figure[place] for figure in all_figures) / count, 3) for place in range(3)))


def best_policy() -> dict[State, Tier]:
    """From the last attempt back to the first one."""
    best: dict[State, Tier] = {}
    for state in sorted(STATES, key=lambda state: -state.attempt):
        best[state] = max(TIERS, key=lambda tier: _figures_from(state, best | {state: tier})[0])
    return best


def _figures_from(state: State, tiers: Mapping[State, Tier]) -> tuple[float, float, float]:
    tier = tiers[state]
    chance = chance_of_an_answer(state, tier)
    later = next_state(state)
    value, cost, answered = _figures_from(later, tiers) if later else (0.0, 0.0, 0.0)
    return (
        chance * UNITS_FOR_AN_ANSWER - COST_UNITS[tier] + (1 - chance) * value,
        COST_UNITS[tier] + (1 - chance) * cost,
        chance + (1 - chance) * answered,
    )
