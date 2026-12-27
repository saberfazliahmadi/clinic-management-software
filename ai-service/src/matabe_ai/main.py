"""Puts the application together."""

import math
import time
from collections.abc import AsyncIterator, Callable
from contextlib import asynccontextmanager

import httpx
from fastapi import FastAPI, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse
from starlette.exceptions import HTTPException

from matabe_ai import __version__
from matabe_ai.api.routes import make_router
from matabe_ai.providers.base import Provider, ProviderError
from matabe_ai.providers.offline import OfflineProvider
from matabe_ai.providers.openai_compatible import OpenAiCompatibleProvider
from matabe_ai.reasoning.findings import TooManyNamesError, VerificationError
from matabe_ai.security.middleware import BridgeMiddleware, LargeBodies
from matabe_ai.security.nonces import NoncesInMemory
from matabe_ai.settings import Settings
from matabe_ai.tasks import TASKS


def create_app(
    settings: Settings,
    *,
    clock: Callable[[], float] = time.time,
    provider_transport: httpx.AsyncBaseTransport | None = None,
) -> FastAPI:
    provider: Provider
    if settings.provider == "offline":
        provider = OfflineProvider({task.name: task.offline_rule for task in TASKS if task.offline_rule})
    else:
        provider = OpenAiCompatibleProvider(settings, provider_transport)

    @asynccontextmanager
    async def lifespan(_: FastAPI) -> AsyncIterator[None]:
        yield
        await provider.close()

    # Without the pages of the documentation: they would need the signature too
    app = FastAPI(version=__version__, lifespan=lifespan, docs_url=None, redoc_url=None, openapi_url=None)
    app.include_router(make_router(provider, TASKS))
    app.add_exception_handler(RequestValidationError, _answer_invalid_request)
    app.add_exception_handler(HTTPException, _answer_unknown_address)
    app.add_exception_handler(ProviderError, _answer_without_provider)
    app.add_exception_handler(TooManyNamesError, _answer_too_many_names)
    app.add_exception_handler(VerificationError, _answer_without_proof)
    app.add_middleware(
        BridgeMiddleware,
        keys=settings.keys,
        nonces=NoncesInMemory(settings.nonce_capacity),
        max_body_bytes=settings.max_body_bytes,
        large_bodies={
            "/v1/" + task.name: LargeBodies(task.max_body_bytes, task.at_once) for task in TASKS if task.max_body_bytes
        },
        clock=clock,
        # Whole seconds, because a request in the second of the start has a time before it
        started_at=math.floor(clock()),
    )
    return app


async def _answer_invalid_request(request: Request, error: Exception) -> JSONResponse:
    """Only the kinds of the problems. The answer of FastAPI repeats the input, which can be a text about a patient."""
    errors = error.errors() if isinstance(error, RequestValidationError) else []
    problems = sorted({problem["type"] for problem in errors})
    request.state.reason = "invalid_request"
    return JSONResponse({"error": "invalid_request", "problems": problems}, 422)


async def _answer_unknown_address(request: Request, error: Exception) -> JSONResponse:
    status = error.status_code if isinstance(error, HTTPException) else 500
    names = {404: "not_found", 405: "method_not_allowed"}
    request.state.reason = names.get(status, "invalid_request")
    return JSONResponse({"error": names.get(status, "invalid_request")}, status)


async def _answer_without_provider(request: Request, error: Exception) -> JSONResponse:
    problem = error.problem if isinstance(error, ProviderError) else "provider_error"
    request.state.reason = problem
    return JSONResponse({"error": problem}, 503)


async def _answer_too_many_names(request: Request, error: Exception) -> JSONResponse:
    request.state.reason = TooManyNamesError.problem
    return JSONResponse({"error": TooManyNamesError.problem}, 422)


async def _answer_without_proof(request: Request, error: Exception) -> JSONResponse:
    request.state.reason = VerificationError.problem
    return JSONResponse({"error": VerificationError.problem}, 500)
