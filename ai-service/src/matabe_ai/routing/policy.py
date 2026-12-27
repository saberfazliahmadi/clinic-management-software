"""Chooses the size of the model for a question from a fixed table. It sees only sizes and the number of the attempt.

Today one configured model answers for all three tiers, so the choice is only recorded in the trace. It has no way to
skip the rules or the check of the proofs."""

from functools import cache
from importlib.resources import files
from typing import Literal

from matabe_ai.routing.simulation import ATTEMPTS, LENGTHS, STATES, UNCLEAR, State, Tier
from matabe_ai.schemas.envelope import StrictModel

__all__ = ["ATTEMPTS", "LENGTHS", "UNCLEAR", "Policy", "State", "Tier", "load_policy", "state_of"]


class Policy:
    def __init__(self, tiers: dict[State, Tier], simulation: dict[str, float]) -> None:
        if tiers.keys() != set(STATES):
            raise ValueError("the policy needs one tier for every state")
        self.tiers = tiers
        self.simulation = simulation

    def tier_for(self, state: State) -> Tier:
        return self.tiers[state]


class _SavedPolicy(StrictModel):
    version: Literal["1"]
    about: str
    training: dict[str, int]
    simulation: dict[str, float]
    tiers: dict[str, Tier]


def state_of(unclear_parts: int, characters: int, attempt: int) -> State:
    return State(
        unclear="one" if unclear_parts <= 1 else "some" if unclear_parts <= 4 else "many",
        length="short" if characters <= 200 else "medium" if characters <= 1000 else "long",
        attempt=min(attempt, ATTEMPTS[-1]),
    )


@cache
def load_policy() -> Policy:
    text = files(__package__).joinpath("policy_v1.json").read_text(encoding="utf-8")
    saved = _SavedPolicy.model_validate_json(text)
    by_name = {" ".join(map(str, state)): state for state in STATES}
    return Policy({by_name[name]: tier for name, tier in saved.tiers.items()}, saved.simulation)
