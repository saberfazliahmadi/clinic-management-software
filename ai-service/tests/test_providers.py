"""The live provider, against a fake server only."""

import json
import threading
from collections.abc import Callable, Iterator
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any

import httpx
import pytest

from conftest import SidecarFactory

PATH = "/v1/connection-test"
BODY = {
    "contract_version": "1",
    "request_id": "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11",
    "payload": {"clinical_texts": {"note": "Rebif 44 µg"}},
}
LOCAL = {
    "provider": "openai_compatible",
    "provider_base_url": "http://127.0.0.1:11434/v1",
    "provider_model": "gemma:2b",
    "provider_api_key": "sk-private",
}
REMOTE = LOCAL | {"provider_base_url": "https://api.example.com/v1", "allow_remote": True}


class FakeServer:
    """An Ollama server, or with is_ollama=False another server with the API of OpenAI."""

    def __init__(self, *, content: Any = '{"reply": "ready"}', is_ollama: bool = True, **model: Any) -> None:
        self.content = content
        self.is_ollama = is_ollama
        self.model = model
        self.requests: list[httpx.Request] = []

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        match request.url.path:
            case "/api/version" if self.is_ollama:
                return httpx.Response(200, json={"version": "0.30.0"})
            case "/api/show" if self.is_ollama:
                known = json.loads(request.content)["model"] == "gemma:2b"
                return (
                    httpx.Response(200, json=self.model) if known else httpx.Response(404, json={"error": "not found"})
                )
            case "/v1/models":
                return httpx.Response(200, json={"data": [{"id": "gemma:2b"}]})
            case "/v1/chat/completions":
                if isinstance(self.content, httpx.Response):
                    return self.content
                return httpx.Response(200, json={"choices": [{"message": {"content": self.content}}]})
            case _:
                return httpx.Response(404)

    def paths(self) -> list[str]:
        return [request.url.path for request in self.requests]


def test_a_local_model_answers_through_the_openai_interface(make_sidecar: SidecarFactory) -> None:
    server = FakeServer()

    answer = make_sidecar(httpx.MockTransport(server), **LOCAL).post(PATH, BODY).json()

    assert answer["result"]["provider_reply"] == "ready"
    request = server.requests[-1]
    assert str(request.url) == "http://127.0.0.1:11434/v1/chat/completions"
    assert request.headers["Authorization"] == "Bearer sk-private"
    content = json.loads(request.content)
    assert (content["model"], content["temperature"], content["stream"]) == ("gemma:2b", 0, False)
    assert content["response_format"]["type"] == "json_schema"
    assert content["response_format"]["json_schema"]["schema"]["properties"]["reply"]
    # The text of the patient is not needed for this answer, so it stays in the sidecar
    assert "Rebif" not in request.content.decode()


@pytest.mark.parametrize("marker", [{"remote_host": "https://ollama.com"}, {"remote_model": "big"}])
def test_a_cloud_model_behind_a_local_address_is_refused(make_sidecar: SidecarFactory, marker: dict[str, Any]) -> None:
    server = FakeServer(**marker)
    sidecar = make_sidecar(httpx.MockTransport(server), **LOCAL)

    response = sidecar.post(PATH, BODY)
    status = sidecar.get("/v1/status").json()["provider"]

    assert (response.status_code, response.json()) == (503, {"error": "provider_is_remote"})
    assert "/v1/chat/completions" not in server.paths()
    assert (status["ready"], status["problem"]) == (False, "provider_is_remote")


def test_a_cloud_model_works_with_the_consent_of_the_operator(make_sidecar: SidecarFactory) -> None:
    sidecar = make_sidecar(
        httpx.MockTransport(FakeServer(remote_host="https://ollama.com")), **LOCAL, allow_remote=True
    )

    assert sidecar.post(PATH, BODY).status_code == 200
    assert sidecar.get("/v1/status").json()["provider"]["mode"] == "remote"


def test_a_model_that_moves_to_the_cloud_later_is_noticed(make_sidecar: SidecarFactory) -> None:
    server = FakeServer()
    sidecar = make_sidecar(httpx.MockTransport(server), **LOCAL)
    assert sidecar.post(PATH, BODY).status_code == 200

    # "ollama cp" can give the same name to another model while the sidecar runs
    server.model = {"remote_host": "https://ollama.com"}

    assert sidecar.post(PATH, BODY).json() == {"error": "provider_is_remote"}


@pytest.mark.parametrize(
    ("settings", "server", "expected"),
    [
        (LOCAL, FakeServer(), {"mode": "local", "ready": True, "problem": None}),
        (LOCAL, FakeServer(is_ollama=False), {"mode": "local", "ready": True, "problem": None}),
        (
            LOCAL | {"provider_model": "x"},
            FakeServer(),
            {"mode": "local", "ready": False, "problem": "model_not_found"},
        ),
        (
            LOCAL | {"provider_model": "x"},
            FakeServer(is_ollama=False),
            {"mode": "local", "ready": False, "problem": "model_not_found"},
        ),
        (REMOTE, FakeServer(is_ollama=False), {"mode": "remote", "ready": True, "problem": None}),
    ],
)
def test_the_status_says_whether_the_model_can_be_used(
    make_sidecar: SidecarFactory, settings: dict[str, Any], server: FakeServer, expected: dict[str, Any]
) -> None:
    provider = make_sidecar(httpx.MockTransport(server), **settings).get("/v1/status").json()["provider"]

    assert provider == {"name": "openai_compatible", "model": settings["provider_model"]} | expected
    assert "/v1/chat/completions" not in server.paths()


def fail_with(error: type[httpx.TransportError]) -> Callable[[httpx.Request], httpx.Response]:
    def answer(request: httpx.Request) -> httpx.Response:
        raise error("can not reach 127.0.0.1 with sk-private", request=request)

    return answer


@pytest.mark.parametrize(
    ("server", "problem"),
    [
        (fail_with(httpx.ConnectError), "provider_unreachable"),
        (fail_with(httpx.ReadTimeout), "provider_timeout"),
        (FakeServer(content=httpx.Response(500, text="sk-private")), "provider_error"),
        (FakeServer(content=httpx.Response(302, headers={"Location": "https://example.com"})), "provider_error"),
        (FakeServer(content=httpx.Response(200, text="<html>")), "provider_answer_invalid"),
        (FakeServer(content=httpx.Response(200, json={"choices": []})), "provider_answer_invalid"),
        (FakeServer(content=httpx.Response(200, json=[1])), "provider_answer_invalid"),
        (FakeServer(content=None), "provider_answer_invalid"),
        (FakeServer(content="I am ready"), "provider_answer_invalid"),
        (FakeServer(content='{"reply": "Zimmermann"}'), "provider_answer_invalid"),
        (FakeServer(content='{"reply": "ready", "advice": "stop Rebif"}'), "provider_answer_invalid"),
    ],
)
def test_a_provider_that_fails_or_does_not_keep_the_schema_gives_no_result(
    make_sidecar: SidecarFactory, server: Any, problem: str
) -> None:
    response = make_sidecar(httpx.MockTransport(server), **LOCAL).post(PATH, BODY)

    assert (response.status_code, response.json()) == (503, {"error": problem})
    assert "X-Matabe-Signature" in response.headers


def test_a_question_is_not_sent_on_to_another_address(make_sidecar: SidecarFactory) -> None:
    location = {"Location": "https://example.com/v1/chat/completions"}
    server = FakeServer(content=httpx.Response(307, headers=location))

    assert make_sidecar(httpx.MockTransport(server), **LOCAL).post(PATH, BODY).json() == {"error": "provider_error"}
    assert {request.url.host for request in server.requests} == {"127.0.0.1"}


def test_a_status_without_a_provider_is_still_an_answer(make_sidecar: SidecarFactory) -> None:
    provider = (
        make_sidecar(httpx.MockTransport(fail_with(httpx.ConnectError)), **LOCAL).get("/v1/status").json()["provider"]
    )

    assert (provider["ready"], provider["problem"]) == (False, "provider_unreachable")


@pytest.fixture
def server_on_this_computer() -> Iterator[int]:
    """A real server, because a fake transport would never use a proxy."""

    class Handler(BaseHTTPRequestHandler):
        def do_GET(self) -> None:
            self.send_error(404)

        def do_POST(self) -> None:
            self.rfile.read(int(self.headers["Content-Length"]))
            content = json.dumps({"choices": [{"message": {"content": '{"reply": "ready"}'}}]}).encode()
            self.send_response(200)
            self.send_header("Content-Length", str(len(content)))
            self.end_headers()
            self.wfile.write(content)

        def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
            pass

    with ThreadingHTTPServer(("127.0.0.1", 0), Handler) as server:
        thread = threading.Thread(target=server.serve_forever, args=(0.05,))
        thread.start()
        yield server.server_port
        server.shutdown()
        thread.join()


@pytest.mark.parametrize("name", ["HTTP_PROXY", "ALL_PROXY", "http_proxy"])
def test_a_proxy_of_the_computer_is_not_used(
    make_sidecar: SidecarFactory, monkeypatch: pytest.MonkeyPatch, server_on_this_computer: int, name: str
) -> None:
    monkeypatch.setenv(name, "http://proxy.example.com:3128")
    url = f"http://127.0.0.1:{server_on_this_computer}/v1"

    # Through the proxy the test would try to reach its name and fail
    assert make_sidecar(**(LOCAL | {"provider_base_url": url})).post(PATH, BODY).status_code == 200
