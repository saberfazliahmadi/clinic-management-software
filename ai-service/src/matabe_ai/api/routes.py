"""The addresses of the sidecar."""

from typing import Any, Literal

from fastapi import APIRouter, Request
from pydantic import BaseModel

from matabe_ai import __version__
from matabe_ai.providers.base import Provider, ProviderState
from matabe_ai.retrieval.index import IndexStore
from matabe_ai.schemas.envelope import CONTRACT_VERSION, Answer, Envelope
from matabe_ai.schemas.trace import TraceRecorder
from matabe_ai.security.middleware import HEALTH_CHECK, Caller
from matabe_ai.tasks.base import Task, TaskContext


class Health(BaseModel):
    status: Literal["ok"] = "ok"


class Status(BaseModel):
    contract_version: Literal["1"] = CONTRACT_VERSION
    service_version: str = __version__
    advisory: Literal[True] = True
    provider: ProviderState
    tasks: list[str]


def make_router(provider: Provider, tasks: list[Task[Any, Any]]) -> APIRouter:
    router = APIRouter()
    indexes = IndexStore()

    @router.get(HEALTH_CHECK)
    async def health() -> Health:
        return Health()

    @router.get("/v1/status")
    async def status() -> Status:
        return Status(provider=await provider.state(), tasks=[task.name for task in tasks])

    for task in tasks:
        _add_task(router, provider, indexes, task)
    return router


def _add_task(router: APIRouter, provider: Provider, indexes: IndexStore, task: Task[Any, Any]) -> None:
    payload_type = task.payload

    async def run_task(request: Request, envelope: Envelope[payload_type]) -> Any:  # type: ignore[valid-type]
        caller: Caller = request.state.caller
        trace = TraceRecorder()
        trace.add("verify_signature", caller.verified_in_ms)
        result = await task.run(TaskContext(caller.clinic_id, provider, trace, indexes), envelope.payload)
        return Answer[Any](request_id=envelope.request_id, task=task.name, result=result, trace=trace.finish())

    router.add_api_route("/v1/" + task.name, run_task, methods=["POST"], response_model=Answer[task.result])  # type: ignore[name-defined]
