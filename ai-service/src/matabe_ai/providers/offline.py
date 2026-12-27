"""The default provider: fixed rules of the tasks, no network, always the same answer."""

from collections.abc import Callable, Mapping, Sequence
from typing import Any

from pydantic import BaseModel

from matabe_ai.providers.base import ProviderError, ProviderState, Question

OfflineRule = Callable[[Question], BaseModel]


class OfflineProvider:
    has_model = False
    has_embeddings = False

    def __init__(self, rules: Mapping[str, OfflineRule]) -> None:
        self._rules = rules

    async def state(self) -> ProviderState:
        return ProviderState(name="offline", mode="offline", ready=True)

    async def complete(self, question: Question, json_schema: dict[str, Any]) -> str:
        return self._rules[question.task](question).model_dump_json()

    async def embed(self, texts: Sequence[str]) -> list[list[float]]:
        raise ProviderError("model_not_found")

    async def close(self) -> None:
        pass
