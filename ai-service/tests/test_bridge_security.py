"""What the sidecar accepts, seen from outside."""

import hashlib
import hmac
import json
from typing import Any

import httpx
import pytest

from conftest import SECRET, STARTED_AT, Clock, Sidecar, SidecarFactory

STATUS = "/v1/status"
TEST = "/v1/connection-test"
BODY = {
    "contract_version": "1",
    "request_id": "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11",
    "payload": {"clinical_texts": {"note": "Penicillin allergy"}},
}


def assert_refused_without_a_reason(response: httpx.Response) -> None:
    assert response.status_code == 401
    assert response.json() == {"error": "unauthorized"}
    assert "X-Matabe-Signature" not in response.headers


def assert_signed(response: httpx.Response, nonce: str, secret: str = SECRET, key_id: str = "k1") -> None:
    body_hash = hashlib.sha256(response.content).hexdigest()
    text = "\n".join(["matabe-ai-response-v1", key_id, nonce, str(response.status_code), body_hash])
    assert response.headers["X-Matabe-Key-Id"] == key_id
    assert (
        response.headers["X-Matabe-Signature"] == hmac.new(bytes.fromhex(secret), text.encode(), "sha256").hexdigest()
    )


def test_a_signed_request_gets_a_signed_answer(sidecar: Sidecar) -> None:
    response = sidecar.get(STATUS, nonce="ab" * 16)

    assert response.status_code == 200
    assert_signed(response, "ab" * 16)
    assert response.headers["Cache-Control"] == "no-store"


def test_the_health_check_needs_no_signature_and_tells_nothing(sidecar: Sidecar) -> None:
    response = sidecar.send("GET", "/healthz")

    assert response.status_code == 200
    assert response.json() == {"status": "ok"}


@pytest.mark.parametrize(
    "path", [STATUS, "/", "/docs", "/redoc", "/openapi.json", "/healthz/", "/v1", "/v2/status", "/anything"]
)
def test_everything_else_needs_a_signature(sidecar: Sidecar, path: str) -> None:
    assert_refused_without_a_reason(sidecar.send("GET", path))


@pytest.mark.parametrize("header", ["Key-Id", "Timestamp", "Nonce", "Clinic-Id", "Signature"])
def test_every_header_is_needed_exactly_once(sidecar: Sidecar, header: str) -> None:
    headers = sidecar.headers("GET", STATUS)
    name = "X-Matabe-" + header

    assert_refused_without_a_reason(
        sidecar.send("GET", STATUS, headers={k: v for k, v in headers.items() if k != name})
    )
    # Two values: one server could read the first and another one the last
    assert_refused_without_a_reason(sidecar.send("GET", STATUS, headers=[*headers.items(), (name, headers[name])]))


@pytest.mark.parametrize(
    ("header", "value"),
    [
        ("Key-Id", "k2"),
        ("Timestamp", str(STARTED_AT + 1)),
        ("Nonce", "cd" * 16),
        ("Clinic-Id", "12"),
        ("Signature", "0" * 64),
        ("Signature", ""),
        ("Clinic-Id", "11 "),
        ("Clinic-Id", "11,12"),
        ("Timestamp", "1e9"),
        ("Nonce", "AB" * 16),
    ],
)
def test_a_changed_header_is_refused(sidecar: Sidecar, header: str, value: str) -> None:
    headers = sidecar.headers("GET", STATUS) | {"X-Matabe-" + header: value}

    # h11 removes the space around a value on a real server, here it arrives as it is
    assert_refused_without_a_reason(sidecar.send("GET", STATUS, headers=headers))


def test_a_changed_body_method_or_path_is_refused(sidecar: Sidecar) -> None:
    body = json.dumps(BODY).encode()

    changed_body = body.replace(b"Penicillin", b"Penicillen")
    assert_refused_without_a_reason(sidecar.send("POST", TEST, changed_body, sidecar.headers("POST", TEST, body)))
    assert_refused_without_a_reason(sidecar.send("POST", STATUS, body, sidecar.headers("POST", TEST, body)))
    assert_refused_without_a_reason(sidecar.send("POST", STATUS, b"", sidecar.headers("GET", STATUS)))


def test_a_query_is_refused_because_it_is_not_signed(sidecar: Sidecar) -> None:
    assert_refused_without_a_reason(
        sidecar.send("GET", STATUS + "?clinic_id=12", headers=sidecar.headers("GET", STATUS))
    )


def test_a_request_with_another_secret_is_refused(sidecar: Sidecar) -> None:
    assert_refused_without_a_reason(sidecar.get(STATUS, secret="b2" * 32))


def test_the_previous_key_works_while_the_secret_is_changed(make_sidecar: SidecarFactory) -> None:
    sidecar = make_sidecar(secret="c3" * 32, key_id="k2", previous_secret=SECRET, previous_key_id="k1")

    old = sidecar.get(STATUS, nonce="01" * 16)
    new = sidecar.get(STATUS, nonce="02" * 16, key_id="k2", secret="c3" * 32)

    assert old.status_code == new.status_code == 200
    # With the key of the request, because the other side may know only this one
    assert_signed(old, "01" * 16)
    assert_signed(new, "02" * 16, "c3" * 32, "k2")
    assert_refused_without_a_reason(sidecar.get(STATUS, key_id="k2"))


@pytest.mark.parametrize(("difference", "status"), [(-61, 409), (-60, 200), (0, 200), (60, 200), (61, 409)])
def test_a_request_is_valid_for_a_minute(sidecar: Sidecar, clock: Clock, difference: int, status: int) -> None:
    clock.now = STARTED_AT + 1000

    response = sidecar.get(STATUS, timestamp=STARTED_AT + 1000 + difference, nonce="ef" * 16)

    assert response.status_code == status
    # The sender knows the secret, so it may learn that the clocks differ
    assert_signed(response, "ef" * 16)
    if status == 409:
        assert response.json() == {"error": "clock_difference"}


def test_a_request_is_accepted_only_once(sidecar: Sidecar, clock: Clock) -> None:
    headers = sidecar.headers("GET", STATUS)

    assert sidecar.send("GET", STATUS, headers=headers).status_code == 200
    replayed = sidecar.send("GET", STATUS, headers=headers)
    assert (replayed.status_code, replayed.json()) == (409, {"error": "replayed"})

    clock.now += 60
    assert sidecar.send("GET", STATUS, headers=headers).json() == {"error": "replayed"}
    clock.now += 1
    assert sidecar.send("GET", STATUS, headers=headers).json() == {"error": "clock_difference"}


def test_a_request_from_the_future_stays_known_until_it_is_too_old(sidecar: Sidecar, clock: Clock) -> None:
    headers = sidecar.headers("GET", STATUS, timestamp=STARTED_AT + 60)

    assert sidecar.send("GET", STATUS, headers=headers).status_code == 200
    clock.now += 120
    # Another request, so that the sidecar has a reason to clean up
    assert sidecar.get(STATUS).status_code == 200
    assert sidecar.send("GET", STATUS, headers=headers).json() == {"error": "replayed"}


def test_the_same_request_twenty_times_at_once_is_accepted_once(sidecar: Sidecar) -> None:
    headers = sidecar.headers("GET", STATUS)

    responses = sidecar.send_together([("GET", STATUS, b"", headers)] * 20)

    assert sorted(response.status_code for response in responses) == [200] + [409] * 19


def test_an_unsigned_request_does_not_use_up_a_nonce(sidecar: Sidecar) -> None:
    headers = sidecar.headers("GET", STATUS)

    assert_refused_without_a_reason(sidecar.send("GET", STATUS, headers=headers | {"X-Matabe-Signature": "0" * 64}))

    assert sidecar.send("GET", STATUS, headers=headers).status_code == 200


def test_a_restart_does_not_allow_a_replay(make_sidecar: SidecarFactory, clock: Clock) -> None:
    before = make_sidecar()
    headers = before.headers("GET", STATUS)
    assert before.send("GET", STATUS, headers=headers).status_code == 200

    clock.now += 5
    after = make_sidecar()

    # The nonces of the first process are gone
    assert after.send("GET", STATUS, headers=headers).json() == {"error": "clock_difference"}


def test_a_request_in_the_second_of_the_start_is_accepted(make_sidecar: SidecarFactory, clock: Clock) -> None:
    # Laravel signs with whole seconds, so its time lies before the start although the request came after it
    clock.now = STARTED_AT + 0.9
    sidecar = make_sidecar()
    clock.now = STARTED_AT + 0.95

    assert sidecar.get(STATUS, timestamp=STARTED_AT).status_code == 200
    assert sidecar.get(STATUS, timestamp=STARTED_AT - 1).json() == {"error": "clock_difference"}


def test_a_full_memory_refuses_requests_instead_of_forgetting_old_ones(
    make_sidecar: SidecarFactory, clock: Clock
) -> None:
    sidecar = make_sidecar(nonce_capacity=2)
    first = sidecar.headers("GET", STATUS)
    assert sidecar.send("GET", STATUS, headers=first).status_code == 200
    assert sidecar.get(STATUS).status_code == 200

    refused = sidecar.get(STATUS, nonce="aa" * 16)
    assert (refused.status_code, refused.json()) == (503, {"error": "busy"})
    assert_signed(refused, "aa" * 16)
    assert sidecar.send("GET", STATUS, headers=first).json() == {"error": "replayed"}

    clock.now += 61
    assert sidecar.get(STATUS).status_code == 200


@pytest.mark.parametrize("announced", [True, False])
def test_a_body_that_is_too_large_is_refused_before_it_is_read(make_sidecar: SidecarFactory, announced: bool) -> None:
    sidecar = make_sidecar(max_body_bytes=1000)
    chunks_read = 0

    async def body() -> Any:
        nonlocal chunks_read
        for _ in range(100):
            chunks_read += 1
            yield b"x" * 100

    headers = sidecar.headers("POST", TEST, b"x" * 10_000) | ({"Content-Length": "10000"} if announced else {})
    response = sidecar.send("POST", TEST, body(), headers)

    assert (response.status_code, response.json()) == (413, {"error": "too_large"})
    assert chunks_read < 15


def test_a_body_of_exactly_the_largest_size_is_read(make_sidecar: SidecarFactory) -> None:
    body = json.dumps(BODY).encode()

    assert make_sidecar(max_body_bytes=len(body)).post(TEST, body).status_code == 200
    assert make_sidecar(max_body_bytes=len(body) - 1).post(TEST, body).status_code == 413


def test_a_web_socket_is_closed(sidecar: Sidecar) -> None:
    import asyncio

    sent: list[Any] = []

    async def receive() -> dict[str, str]:
        return {"type": "websocket.connect"}

    async def send(message: Any) -> None:
        sent.append(message)

    asyncio.run(sidecar.app({"type": "websocket", "path": STATUS, "headers": []}, receive, send))

    assert [message["type"] for message in sent] == ["websocket.close"]
