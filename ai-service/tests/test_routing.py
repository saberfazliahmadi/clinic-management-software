"""The router was trained on invented cases. It only chooses who is asked first and never what is true."""

import itertools
import json
from importlib.resources import files

import pytest

from matabe_ai.routing.policy import ATTEMPTS, LENGTHS, UNCLEAR, State, load_policy, state_of
from matabe_ai.routing.simulation import COST_UNITS, TIERS, Tier, best_policy, simulate
from matabe_ai.routing.train import train

POLICY = load_policy()


def test_training_again_gives_exactly_the_saved_file() -> None:
    saved = files("matabe_ai.routing").joinpath("policy_v1.json").read_text(encoding="utf-8")

    assert json.dumps(train(), indent=2) + "\n" == saved.replace("\r\n", "\n")


def test_the_policy_knows_every_state() -> None:
    states = [State(*values) for values in itertools.product(UNCLEAR, LENGTHS, ATTEMPTS)]

    assert {POLICY.tier_for(state) for state in states} <= set(TIERS)
    assert len(states) == len(POLICY.tiers)


def test_the_training_found_what_can_be_calculated() -> None:
    """The simulation is small enough to work out the best choice exactly, so the training can be checked."""
    best = best_policy()

    assert simulate(POLICY.tiers).average_value == pytest.approx(simulate(best).average_value, rel=0.02)


def test_the_saved_figures_are_those_of_the_simulation() -> None:
    always_the_largest: dict[State, Tier] = dict.fromkeys(POLICY.tiers, "frontier_reasoning")

    learned = simulate(POLICY.tiers)
    largest = simulate(always_the_largest)

    assert POLICY.simulation["cost_units_of_the_policy"] == learned.average_cost_units
    assert POLICY.simulation["cost_units_of_always_the_largest"] == largest.average_cost_units
    assert learned.average_cost_units < largest.average_cost_units
    assert COST_UNITS == {"small_local": 1, "mid_tier": 5, "frontier_reasoning": 25}


@pytest.mark.parametrize(
    ("unclear_parts", "characters", "attempt", "state"),
    [
        (1, 20, 1, State("one", "short", 1)),
        (2, 201, 2, State("some", "medium", 2)),
        (4, 1000, 3, State("some", "medium", 3)),
        (5, 1001, 9, State("many", "long", 3)),
    ],
)
def test_the_state_holds_only_sizes(unclear_parts: int, characters: int, attempt: int, state: State) -> None:
    assert state_of(unclear_parts, characters, attempt) == state


def test_a_harder_case_never_starts_with_a_smaller_model() -> None:
    first = {
        unclear: [TIERS.index(POLICY.tier_for(State(unclear, length, 1))) for length in LENGTHS] for unclear in UNCLEAR
    }

    assert all(tiers == sorted(tiers) for tiers in first.values())
