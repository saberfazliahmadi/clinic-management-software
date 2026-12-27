"""The decision about an answer. The first rule that fits wins, and every rule is written here."""

from collections.abc import Collection
from dataclasses import dataclass, field
from typing import Literal

Disposition = Literal["EMERGENCY", "ABSTAIN", "ESCALATE", "CONFLICT_WARNING", "SERVE_VERIFIED"]
Doubt = Literal[
    "model_failed", "canary_leaked", "answer_filtered", "answer_empty", "ungrounded", "order_unstable", "score_too_low"
]
Reason = (
    Literal[
        "red_flag",
        "unsafe_question",
        "no_passage",
        "other_patients_only",
        "instruction_like_only",
        "passages_disagree",
        "passages_quoted",
        "answer_supported",
    ]
    | Doubt
)


@dataclass(frozen=True)
class Signals:
    red_flags: int = 0
    attacks: Collection[str] = ()
    # Approved passages for these patients
    passages: int = 0
    left_out_for_patients: int = 0
    left_out_as_instruction: int = 0
    conflicts: int = 0
    # Only when a model was asked
    doubts: Collection[Doubt] = field(default_factory=tuple)
    is_answered: bool = False


@dataclass(frozen=True)
class Decided:
    disposition: Disposition
    reasons: tuple[Reason, ...]


def decide(signals: Signals) -> Decided:
    stopped = _why_nothing_is_shown(signals)
    disagree: tuple[Reason, ...] = ("passages_disagree",) if signals.conflicts else ()
    if signals.red_flags:
        return Decided("EMERGENCY", ("red_flag", *(stopped or disagree)))
    if stopped:
        return Decided("ABSTAIN", stopped)
    if signals.doubts:
        return Decided("ESCALATE", tuple(sorted(signals.doubts)))
    if disagree:
        return Decided("CONFLICT_WARNING", disagree)
    return Decided(
        "SERVE_VERIFIED", ("passages_quoted", "answer_supported") if signals.is_answered else ("passages_quoted",)
    )


def _why_nothing_is_shown(signals: Signals) -> tuple[Reason, ...]:
    if signals.attacks:
        return ("unsafe_question",)
    if signals.passages:
        return ()
    if signals.left_out_for_patients:
        return ("other_patients_only",)
    return ("instruction_like_only",) if signals.left_out_as_instruction else ("no_passage",)
