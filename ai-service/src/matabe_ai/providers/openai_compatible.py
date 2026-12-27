"""Ollama or another server with the chat interface of OpenAI."""

import math
from collections.abc import Sequence
from typing import Any, Literal

import httpx

from matabe_ai.providers.base import ProviderError, ProviderState, Question
from matabe_ai.settings import Settings

_MAX_TOKENS = 1024


class OpenAiCompatibleProvider:
    has_model = True

    def __init__(self, settings: Settings, transport: httpx.AsyncBaseTransport | None = None) -> None:
        if not settings.provider_base_url or not settings.provider_model:
            raise ValueError("the settings of the provider are not complete")
        self._model = settings.provider_model
        self._embedding_model = settings.provider_embedding_model
        self.has_embeddings = self._embedding_model is not None
        self._is_private = settings.provider_is_private
        self._allow_remote = settings.allow_remote
        self._base_url = settings.provider_base_url.rstrip("/")
        api_key = settings.provider_api_key
        self._client = httpx.AsyncClient(
            headers={"Authorization": "Bearer " + api_key.get_secret_value()} if api_key else {},
            timeout=httpx.Timeout(settings.provider_timeout_seconds, connect=2),
            follow_redirects=False,
            # A proxy in the environment would take the texts out of the private network
            trust_env=False,
            transport=transport,
        )

    async def close(self) -> None:
        await self._client.aclose()

    async def state(self) -> ProviderState:
        mode: Literal["local", "remote"] = "local" if self._is_private else "remote"
        try:
            mode = await self._locate()
            await self._find_model()
        except ProviderError as error:
            return self._state(mode if error.problem != "provider_is_remote" else "remote", error)
        return self._state(mode)

    async def complete(self, question: Question, json_schema: dict[str, Any]) -> str:
        # Every time, because the same name can stand for another model later
        await self._locate()
        response = await self._send(
            "POST",
            self._base_url + "/chat/completions",
            {
                "model": self._model,
                "messages": [
                    {"role": "system", "content": question.instructions},
                    {"role": "user", "content": question.text},
                ],
                "temperature": 0,
                "max_tokens": _MAX_TOKENS,
                "stream": False,
                "response_format": {
                    "type": "json_schema",
                    "json_schema": {"name": question.task, "strict": True, "schema": json_schema},
                },
            },
        )
        if response.status_code != 200:
            raise ProviderError("provider_error")
        try:
            content = _json_of(response)["choices"][0]["message"]["content"]
        except (KeyError, IndexError, TypeError):
            raise ProviderError("provider_answer_invalid") from None
        if not isinstance(content, str):
            raise ProviderError("provider_answer_invalid")
        return content

    async def embed(self, texts: Sequence[str]) -> list[list[float]]:
        if self._embedding_model is None:
            raise ProviderError("model_not_found")
        await self._locate(self._embedding_model)
        response = await self._send(
            "POST", self._base_url + "/embeddings", {"model": self._embedding_model, "input": list(texts)}
        )
        if response.status_code != 200:
            raise ProviderError("provider_error")
        try:
            rows = {row["index"]: row["embedding"] for row in _json_of(response)["data"]}
            vectors = [[float(value) for value in rows[place]] for place in range(len(texts))]
        except (KeyError, TypeError, ValueError):
            raise ProviderError("provider_answer_invalid") from None
        if not all(vector and all(math.isfinite(value) for value in vector) for vector in vectors):
            raise ProviderError("provider_answer_invalid")
        return vectors

    def _state(self, mode: Literal["local", "remote"], error: ProviderError | None = None) -> ProviderState:
        return ProviderState(
            name="openai_compatible",
            mode=mode,
            model=self._model,
            ready=error is None,
            problem=error.problem if error else None,
        )

    async def _locate(self, name: str | None = None) -> Literal["local", "remote"]:
        """Ollama on this computer can pass texts on to a model in the cloud, so the address alone proves nothing."""
        if not self._is_private:
            return "remote"
        model = await self._show_ollama_model(name or self._model)
        if model is None or not (model.get("remote_host") or model.get("remote_model")):
            return "local"
        if not self._allow_remote:
            raise ProviderError("provider_is_remote")
        return "remote"

    async def _show_ollama_model(self, name: str) -> dict[str, Any] | None:
        """Gives None when the server is not Ollama."""
        root = self._base_url.removesuffix("/v1")
        version = await self._send("GET", root + "/api/version")
        if version.status_code >= 500:
            raise ProviderError("provider_error")
        if version.status_code != 200 or "version" not in _json_of(version):
            return None
        model = await self._send("POST", root + "/api/show", {"model": name})
        if model.status_code == 404:
            raise ProviderError("model_not_found")
        if model.status_code != 200:
            raise ProviderError("provider_error")
        return _json_of(model)

    async def _find_model(self) -> None:
        response = await self._send("GET", self._base_url + "/models")
        if response.status_code != 200:
            raise ProviderError("provider_error")
        models = _json_of(response).get("data")
        if not isinstance(models, list):
            raise ProviderError("provider_answer_invalid")
        if self._model not in [model.get("id") for model in models if isinstance(model, dict)]:
            raise ProviderError("model_not_found")

    async def _send(self, method: str, url: str, content: dict[str, Any] | None = None) -> httpx.Response:
        try:
            return await self._client.request(method, url, json=content)
        except httpx.TimeoutException:
            raise ProviderError("provider_timeout") from None
        except httpx.HTTPError:
            raise ProviderError("provider_unreachable") from None


def _json_of(response: httpx.Response) -> dict[str, Any]:
    """An empty result for everything that is not a JSON object."""
    try:
        content = response.json()
    except ValueError:
        return {}
    return content if isinstance(content, dict) else {}
