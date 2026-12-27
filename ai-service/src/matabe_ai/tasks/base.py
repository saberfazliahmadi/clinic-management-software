"""A task is one kind of question to the sidecar. A new phase adds its tasks to the list in tasks/__init__.py."""

from collections.abc import Awaitable, Callable
from dataclasses import dataclass, field

from pydantic import BaseModel

from matabe_ai.providers.base import Provider
from matabe_ai.providers.offline import OfflineRule
from matabe_ai.retrieval.index import IndexStore
from matabe_ai.schemas.trace import TraceRecorder


@dataclass(frozen=True)
class TaskContext:
    clinic_id: int
    provider: Provider
    trace: TraceRecorder
    # Shared by all requests of the service. A task may only use the index of its own clinic
    indexes: IndexStore = field(default_factory=IndexStore)


@dataclass(frozen=True)
class Task[PayloadT: BaseModel, ResultT: BaseModel]:
    # Also the address: POST /v1/<name>
    name: str
    payload: type[PayloadT]
    result: type[ResultT]
    run: Callable[[TaskContext, PayloadT], Awaitable[ResultT]]
    # Only for a task that asks the provider also when it is offline
    offline_rule: OfflineRule | None = None
    # Only for a task that gets whole files. All others share the small limit of the settings
    max_body_bytes: int | None = None
    at_once: int = 1
