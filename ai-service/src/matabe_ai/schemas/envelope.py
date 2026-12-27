"""The frame around every task, the same for all phases."""

from typing import Annotated, Literal
from uuid import UUID

from pydantic import BaseModel, ConfigDict, StringConstraints, model_validator
from pydantic_core import PydanticCustomError

from matabe_ai.schemas.trace import AuditTrace

CONTRACT_VERSION: Literal["1"] = "1"


class StrictModel(BaseModel):
    model_config = ConfigDict(extra="forbid", frozen=True)


class Envelope[PayloadT: BaseModel](StrictModel):
    contract_version: Literal["1"]
    request_id: UUID
    payload: PayloadT


class Answer[ResultT: BaseModel](StrictModel):
    contract_version: Literal["1"] = CONTRACT_VERSION
    request_id: UUID
    task: str
    # The doctor decides. Nothing in an answer is an instruction to the application
    advisory: Literal[True] = True
    result: ResultT
    trace: AuditTrace


ClinicalText = Annotated[str, StringConstraints(max_length=20_000)]


class ClinicalTexts(StrictModel):
    """The only fields for texts about a patient, as in ScrubbedPayload of Laravel. None is for a name or a number."""

    note: ClinicalText | None = None
    surgery_history: ClinicalText | None = None
    disease_background: ClinicalText | None = None
    medication_history: ClinicalText | None = None
    allergies_history: ClinicalText | None = None
    more_description: ClinicalText | None = None

    @model_validator(mode="after")
    def _has_a_text(self) -> "ClinicalTexts":
        if not self.as_dict():
            raise PydanticCustomError("no_text", "at least one text is needed")
        return self

    def as_dict(self) -> dict[str, str]:
        return self.model_dump(exclude_none=True)
