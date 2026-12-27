"""An optional third list from a real embedding model. Without a model the search works with the other two lists."""

import asyncio
import math
from collections.abc import Sequence

from matabe_ai.providers.base import Provider, ProviderError
from matabe_ai.schemas.trace import TraceRecorder

_TEXTS_IN_A_REQUEST = 64


class EmbeddedPassages:
    def __init__(self, vectors: Sequence[Sequence[float]]) -> None:
        self._vectors = [_normalized(vector) for vector in vectors]

    def search(self, question: Sequence[float]) -> list[tuple[int, float]]:
        wanted = _normalized(question)
        scores = [
            (place, max(0.0, math.sumprod(vector, wanted)))
            for place, vector in enumerate(self._vectors)
            if len(vector) == len(wanted)
        ]
        return sorted(scores, key=lambda entry: (-entry[1], entry[0]))


async def embed(
    provider: Provider, texts: Sequence[str], step: str, seconds: float, trace: TraceRecorder
) -> list[list[float]] | None:
    """All vectors or none. A model that is missing, slow or wrong never stops the search, but the trace says so."""
    if not provider.has_embeddings:
        return None
    vectors: list[list[float]] = []
    try:
        async with asyncio.timeout(seconds):
            for start in range(0, len(texts), _TEXTS_IN_A_REQUEST):
                vectors += await provider.embed(texts[start : start + _TEXTS_IN_A_REQUEST])
    except TimeoutError:
        trace.skip(step, "provider_timeout")
        return None
    except ProviderError as error:
        trace.skip(step, error.problem)
        return None
    if len({len(vector) for vector in vectors}) != 1:
        trace.skip(step, "provider_answer_invalid")
        return None
    with trace.step(step) as details:
        details.update(texts=len(texts))
    return vectors


def _normalized(vector: Sequence[float]) -> list[float]:
    length = math.hypot(*vector)
    return [value / length for value in vector] if length else list(vector)
