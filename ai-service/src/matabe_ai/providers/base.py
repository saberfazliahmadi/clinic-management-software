"""What a task may expect from a provider of language models."""

from collections.abc import Sequence
from dataclasses import dataclass
from typing import Any, Literal, Protocol

from pydantic import BaseModel, ValidationError

from matabe_ai.schemas.trace import TraceRecorder

Problem = Literal[
    "provider_unreachable",
    "provider_timeout",
    "provider_error",
    "provider_answer_invalid",
    "provider_is_remote",
    "model_not_found",
]


class ProviderError(Exception):
    def __init__(self, problem: Problem) -> None:
        super().__init__(problem)
        self.problem: Problem = problem


class ProviderState(BaseModel):
    name: str
    mode: Literal["offline", "local", "remote"]
    model: str | None = None
    ready: bool
    problem: Problem | None = None


@dataclass(frozen=True)
class Question:
    task: str
    instructions: str
    text: str


class Provider(Protocol):
    # False: there are only the fixed rules of the tasks
    has_model: bool
    # Only with an own model for embeddings
    has_embeddings: bool

    async def state(self) -> ProviderState: ...

    async def complete(self, question: Question, json_schema: dict[str, Any]) -> str:
        """Gives the JSON text of the model, or raises a ProviderError."""
        ...

    async def embed(self, texts: Sequence[str]) -> list[list[float]]:
        """Gives one vector for each text in the same order, or raises a ProviderError."""
        ...

    async def close(self) -> None: ...


async def ask[AnswerT: BaseModel](
    provider: Provider, question: Question, schema: type[AnswerT], trace: TraceRecorder
) -> AnswerT:
    """An answer that does not keep the schema is no answer. The error does not hold the text of the model."""
    with trace.step("ask_provider"):
        content = await provider.complete(question, schema.model_json_schema())
    with trace.step("validate_answer"):
        return validate_answer(content, schema)


def validate_answer[AnswerT: BaseModel](content: str, schema: type[AnswerT]) -> AnswerT:
    try:
        return schema.model_validate_json(content)
    except ValidationError:
        raise ProviderError("provider_answer_invalid") from None
