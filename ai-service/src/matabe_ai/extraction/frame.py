"""The form in which the texts reach the reasoning: codes of the knowledge base with the number of the part they are
from, and for every part how well it was understood."""

from typing import Annotated, Literal

from pydantic import Field, StringConstraints

from matabe_ai.schemas.envelope import StrictModel

Kind = Literal["prescribed", "medication_history", "allergies", "conditions", "note"]
Age = Literal["adult", "child", "unknown"]
Coverage = Literal["checked", "redacted", "unknown_drug", "unclear", "dose_not_checked"]
FoundBy = Literal["rules", "model"]
UsageCode = Literal[
    "daily",
    "every_night",
    "on_the_skin_three_times_daily",
    "on_the_skin_twice_daily",
    "once_now",
    "before_breakfast",
    "after_lunch",
    "after_dinner",
    "after_breakfast_and_dinner",
    "after_every_meal",
    "every_4_hours",
    "every_6_hours",
    "after_breakfast_and_lunch",
    "when_needed",
    "every_second_day",
    "three_times_a_week",
    "weekly",
    "monthly",
    "every_6_months",
    "every_45_days",
    "every_2_months",
]

PartId = Annotated[int, Field(ge=1, le=100_000)]
MAX_TEXT_LENGTH = 2_000


class Part(StrictModel):
    """One prescribed drug or one sentence. Laravel gives the numbers and keeps the original text."""

    id: PartId
    kind: Kind
    text: Annotated[str, StringConstraints(max_length=MAX_TEXT_LENGTH)]
    usage: UsageCode | None = None
    # Laravel removed something from this part, so nobody here knows what it said
    redacted: bool = False


class DrugMention(StrictModel):
    part: PartId
    substance: str
    # "recorded" is a drug that a text about the patient names: nobody knows if it is still taken
    role: Literal["prescribed", "recorded"]
    found_by: FoundBy = "rules"


class AllergyMention(StrictModel):
    part: PartId
    substance: str
    found_by: FoundBy = "rules"


class ConditionMention(StrictModel):
    part: PartId
    condition: str
    found_by: FoundBy = "rules"


class DailyDose(StrictModel):
    part: PartId
    substance: str
    milligrams: float


class ClinicalPrescriptionFrame(StrictModel):
    drugs: tuple[DrugMention, ...] = ()
    allergies: tuple[AllergyMention, ...] = ()
    conditions: tuple[ConditionMention, ...] = ()
    daily_doses: tuple[DailyDose, ...] = ()
    coverage: dict[int, Coverage]
    has_allergy_entry: bool
