"""Helpers of all tests: a sidecar that runs in the test process, and a clock that the test moves."""

import asyncio
import hashlib
import hmac
import itertools
import json
import os
import socket
from collections.abc import Callable
from pathlib import Path
from typing import Any

import httpx
import pytest
from hypothesis import settings

from matabe_ai.main import create_app
from matabe_ai.settings import Settings

CONTRACTS = Path(__file__).parent.parent / "contracts"
SECRET = "a1" * 32
STARTED_AT = 1_800_000_000

# The same cases in every run and no folder with old cases, so that CI finds the same as this computer. Without a limit
# of time for one case, because a busy computer would break it
settings.register_profile("matabe_ai", derandomize=True, database=None, deadline=None)
settings.load_profile("matabe_ai")


def read_contract(name: str) -> dict[str, Any]:
    contract: dict[str, Any] = json.loads((CONTRACTS / name).read_text(encoding="utf-8"))
    return contract


def make_settings(**values: Any) -> Settings:
    # Without _env_file=None a local .env would change the tests
    all_values: dict[str, Any] = {"_env_file": None, "secret": SECRET} | values
    return Settings(**all_values)


class Clock:
    def __init__(self, now: float) -> None:
        self.now = now

    def __call__(self) -> float:
        return self.now


class Sidecar:
    """Signs requests as Laravel does. It has its own copy of the signature on purpose, so that it does not
    repeat a mistake of the code under test."""

    def __init__(self, settings: Settings, clock: Clock, transport: httpx.AsyncBaseTransport | None = None) -> None:
        self.settings = settings
        self.clock = clock
        self.app = create_app(settings, clock=clock, provider_transport=transport)
        self._nonces = itertools.count(1)

    def headers(self, method: str, path: str, body: bytes = b"", **changes: Any) -> dict[str, str]:
        values = {
            "key_id": "k1",
            "timestamp": str(int(self.clock.now)),
            "nonce": f"{next(self._nonces):032x}",
            "clinic_id": "11",
            "secret": SECRET,
        } | {name: str(value) for name, value in changes.items()}
        text = "\n".join(
            [
                "matabe-ai-request-v1",
                values["key_id"],
                method,
                path,
                values["timestamp"],
                values["nonce"],
                values["clinic_id"],
                hashlib.sha256(body).hexdigest(),
            ]
        )
        return {
            "X-Matabe-Key-Id": values["key_id"],
            "X-Matabe-Timestamp": values["timestamp"],
            "X-Matabe-Nonce": values["nonce"],
            "X-Matabe-Clinic-Id": values["clinic_id"],
            "X-Matabe-Signature": hmac.new(bytes.fromhex(values["secret"]), text.encode(), "sha256").hexdigest(),
        }

    def send(self, method: str, path: str, body: Any = b"", headers: Any = None) -> httpx.Response:
        return self.send_together([(method, path, body, headers)])[0]

    def send_together(self, requests: list[tuple[str, str, Any, Any]]) -> list[httpx.Response]:
        async def run() -> list[httpx.Response]:
            transport = httpx.ASGITransport(app=self.app)
            async with httpx.AsyncClient(transport=transport, base_url="http://sidecar") as client:
                return await asyncio.gather(
                    *(
                        client.request(method, path, content=body, headers=headers)
                        for method, path, body, headers in requests
                    )
                )

        return asyncio.run(run())

    def get(self, path: str, **changes: Any) -> httpx.Response:
        return self.send("GET", path, b"", self.headers("GET", path, **changes))

    def post(self, path: str, content: Any, **changes: Any) -> httpx.Response:
        body = content if isinstance(content, bytes) else json.dumps(content, ensure_ascii=False).encode()
        headers = self.headers("POST", path, body, **changes) | {"Content-Type": "application/json"}
        return self.send("POST", path, body, headers)


SidecarFactory = Callable[..., Sidecar]


@pytest.fixture
def clock() -> Clock:
    return Clock(STARTED_AT)


@pytest.fixture
def make_sidecar(clock: Clock) -> SidecarFactory:
    def make(transport: httpx.AsyncBaseTransport | None = None, **settings: Any) -> Sidecar:
        return Sidecar(make_settings(**settings), clock, transport)

    return make


@pytest.fixture
def sidecar(make_sidecar: SidecarFactory) -> Sidecar:
    return make_sidecar()


@pytest.fixture(autouse=True)
def no_network(monkeypatch: pytest.MonkeyPatch) -> None:
    """Every test runs offline, only this computer can be reached."""
    create_connection = asyncio.BaseEventLoop.create_connection

    async def connect_to_this_computer(loop: Any, factory: Any, host: Any = None, *args: Any, **options: Any) -> Any:
        if host != "127.0.0.1":
            pytest.fail(f"The test tried to reach {host}")
        return await create_connection(loop, factory, host, *args, **options)

    def refuse_lookup(host: Any, *_: Any, **__: Any) -> Any:
        pytest.fail(f"The test tried to look up {host}")

    monkeypatch.setattr(asyncio.BaseEventLoop, "create_connection", connect_to_this_computer)
    monkeypatch.setattr(socket, "getaddrinfo", refuse_lookup)


@pytest.fixture(autouse=True)
def no_settings_of_this_computer(monkeypatch: pytest.MonkeyPatch) -> None:
    for name in list(os.environ):
        if name.upper().startswith("MATABE_AI_") or name.upper().endswith("_PROXY"):
            monkeypatch.delenv(name)
