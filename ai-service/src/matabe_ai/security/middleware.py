"""Lets only signed requests through and signs every answer to them.

It is ASGI middleware and not a FastAPI dependency, because FastAPI parses the body before it calls dependencies."""

import asyncio
import json
import time
from collections.abc import Callable, Mapping
from dataclasses import dataclass
from typing import Any

from starlette.types import ASGIApp, Message, Receive, Scope, Send

from matabe_ai.privacy.safe_log import location_of, log_event
from matabe_ai.security.nonces import NonceState, NonceStore
from matabe_ai.security.signing import (
    MalformedRequestError,
    SignedRequest,
    is_same_signature,
    signature_of,
    text_of_answer,
    text_of_request,
)

HEALTH_CHECK = "/healthz"
VALID_SECONDS = 60
# Laravel gives up after 10 seconds
SECONDS_FOR_A_LARGE_BODY = 10


@dataclass(frozen=True)
class Caller:
    """Who sent the request. The id of the clinic comes from here and never from the body."""

    clinic_id: int
    verified_in_ms: float


@dataclass
class LargeBodies:
    """The limits of an address that gets whole files, so that they can not fill the memory."""

    max_bytes: int
    at_once: int
    being_read: int = 0
    running: int = 0


class _BodyIsTooLargeError(Exception):
    pass


class _SenderIsGoneError(Exception):
    pass


class BridgeMiddleware:
    def __init__(
        self,
        app: ASGIApp,
        *,
        keys: Mapping[str, bytes],
        nonces: NonceStore,
        max_body_bytes: int,
        large_bodies: Mapping[str, LargeBodies],
        clock: Callable[[], float],
        started_at: int,
    ) -> None:
        self._app = app
        self._keys = keys
        self._nonces = nonces
        self._max_body_bytes = max_body_bytes
        self._large_bodies = large_bodies
        self._clock = clock
        self._started_at = started_at

    async def __call__(self, scope: Scope, receive: Receive, send: Send) -> None:
        if scope["type"] == "lifespan":
            await self._app(scope, receive, send)
        elif scope["type"] != "http":
            await send({"type": "websocket.close", "code": 1008})
        elif scope["path"] == HEALTH_CHECK:
            await self._app(scope, receive, send)
        else:
            await self._handle(scope, receive, send)

    async def _handle(self, scope: Scope, receive: Receive, send: Send) -> None:
        started_at = time.perf_counter()
        try:
            signed, signature = _signed_request_of(scope)
        except MalformedRequestError:
            return await _refuse(send, 401, "unauthorized", "malformed")
        key = self._keys.get(signed.key_id)
        if key is None:
            return await _refuse(send, 401, "unauthorized", "unknown_key")
        large = self._large_bodies.get(signed.path)
        # Nobody knows yet who sends this body. Twice as many as can run, so that two clinics never see this answer
        if large is not None and large.being_read >= 2 * large.at_once:
            return await _refuse(send, 503, "busy", "busy")
        try:
            body = await self._read_body(scope, receive, large)
        except _BodyIsTooLargeError:
            return await _refuse(send, 413, "too_large", "too_large")
        except _SenderIsGoneError:
            return None
        if not is_same_signature(signature_of(text_of_request(signed, body), key), signature):
            return await _refuse(send, 401, "unauthorized", "wrong_signature")

        # From here on the sender knows the secret and gets signed answers
        facts: dict[str, Any] = {}
        problem = self._problem_with(signed)
        if problem:
            status, content = (503 if problem == "busy" else 409), _json({"error": problem})
            facts["reason"] = problem
        elif large is not None and large.running >= large.at_once:
            # 4xx, because the service works: a 5xx would make Laravel leave it alone for a while
            status, content = 429, _json({"error": "busy"})
            facts["reason"] = "busy"
        else:
            caller = Caller(int(signed.clinic_id), _milliseconds_since(started_at))
            if large is None:
                status, content = await self._run_app(scope, receive, body, caller, facts)
            else:
                large.running += 1
                try:
                    status, content = await self._run_app(scope, receive, body, caller, facts)
                finally:
                    large.running -= 1
        log_event(
            "request",
            method=signed.method,
            path=signed.path,
            status=status,
            clinic_id=int(signed.clinic_id),
            nonce=signed.nonce,
            duration_ms=_milliseconds_since(started_at),
            **facts,
        )
        answer_signature = signature_of(text_of_answer(signed.key_id, signed.nonce, status, content), key)
        await _send(send, status, content, {"X-Matabe-Key-Id": signed.key_id, "X-Matabe-Signature": answer_signature})

    async def _read_body(self, scope: Scope, receive: Receive, large: LargeBodies | None) -> bytes:
        if large is None:
            return await self._read_chunks(scope, receive, self._max_body_bytes)
        large.being_read += 1
        try:
            async with asyncio.timeout(SECONDS_FOR_A_LARGE_BODY):
                return await self._read_chunks(scope, receive, large.max_bytes)
        except TimeoutError:
            raise _SenderIsGoneError from None
        finally:
            large.being_read -= 1

    async def _read_chunks(self, scope: Scope, receive: Receive, max_bytes: int) -> bytes:
        announced = _headers_of(scope).get("content-length", ["0"])[0]
        if announced.isascii() and announced.isdigit() and int(announced) > max_bytes:
            raise _BodyIsTooLargeError
        chunks: list[bytes] = []
        size = 0
        while True:
            message = await receive()
            if message["type"] == "http.disconnect":
                raise _SenderIsGoneError
            chunk = message.get("body", b"")
            size += len(chunk)
            if size > max_bytes:
                raise _BodyIsTooLargeError
            chunks.append(chunk)
            if not message.get("more_body", False):
                return b"".join(chunks)

    def _problem_with(self, signed: SignedRequest) -> str | None:
        now = self._clock()
        timestamp = int(signed.timestamp)
        # The nonces of the time before the start are lost. The start is a whole second, as the time of the request
        if abs(now - timestamp) > VALID_SECONDS or timestamp < self._started_at:
            return "clock_difference"
        state = self._nonces.remember(f"{signed.key_id}:{signed.nonce}", timestamp + VALID_SECONDS, now)
        return {NonceState.NEW: None, NonceState.SEEN: "replayed", NonceState.FULL: "busy"}[state]

    async def _run_app(
        self, scope: Scope, receive: Receive, body: bytes, caller: Caller, facts: dict[str, Any]
    ) -> tuple[int, bytes]:
        status = 500
        content: list[bytes] = []
        is_body_sent = False
        state = scope.setdefault("state", {})
        state["caller"] = caller

        async def receive_again() -> Message:
            nonlocal is_body_sent
            if is_body_sent:
                return await receive()
            is_body_sent = True
            return {"type": "http.request", "body": body, "more_body": False}

        async def keep(message: Message) -> None:
            nonlocal status
            if message["type"] == "http.response.start":
                status = message["status"]
            elif message["type"] == "http.response.body":
                content.append(message.get("body", b""))

        try:
            await self._app(scope, receive_again, keep)
        except Exception as exception:  # noqa: BLE001
            # The web server would print the exception with its message, which can hold a text about a patient
            facts |= {"exception": type(exception).__name__, "location": location_of(exception)}
            return 500, _json({"error": "internal_error"})
        if "reason" in state:
            facts["reason"] = state["reason"]
        return status, b"".join(content)


def _headers_of(scope: Scope) -> dict[str, list[str]]:
    headers: dict[str, list[str]] = {}
    for name, value in scope["headers"]:
        headers.setdefault(name.decode("latin-1").lower(), []).append(value.decode("latin-1"))
    return headers


def _signed_request_of(scope: Scope) -> tuple[SignedRequest, str]:
    headers = _headers_of(scope)

    def only_value_of(name: str) -> str:
        values = headers.get(name, [])
        if len(values) != 1:
            raise MalformedRequestError(name)
        return values[0]

    if scope.get("query_string"):
        raise MalformedRequestError("query")
    signed = SignedRequest(
        key_id=only_value_of("x-matabe-key-id"),
        method=scope["method"],
        path=scope["path"],
        timestamp=only_value_of("x-matabe-timestamp"),
        nonce=only_value_of("x-matabe-nonce"),
        clinic_id=only_value_of("x-matabe-clinic-id"),
    )
    return signed, only_value_of("x-matabe-signature")


def _milliseconds_since(started_at: float) -> float:
    return round((time.perf_counter() - started_at) * 1000, 3)


def _json(content: dict[str, str]) -> bytes:
    return json.dumps(content).encode()


async def _refuse(send: Send, status: int, error: str, reason: str) -> None:
    """An unsigned answer that does not tell a stranger what was wrong."""
    log_event("refused", level="warning", status=status, reason=reason)
    await _send(send, status, _json({"error": error}), {})


async def _send(send: Send, status: int, content: bytes, headers: dict[str, str]) -> None:
    all_headers = {
        "Content-Type": "application/json",
        "Content-Length": str(len(content)),
        "Cache-Control": "no-store",
    } | headers
    raw_headers = [(name.lower().encode(), value.encode()) for name, value in all_headers.items()]
    await send({"type": "http.response.start", "status": status, "headers": raw_headers})
    await send({"type": "http.response.body", "body": content})
