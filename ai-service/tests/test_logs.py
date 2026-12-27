"""The log is for the operator of the server and holds no patient data, no secret and no text of an error."""

import json
import logging
from typing import Any

import pytest

from conftest import SECRET, Sidecar, SidecarFactory
from matabe_ai.privacy.safe_log import log_event

PATH = "/v1/connection-test"
BODY = {
    "contract_version": "1",
    "request_id": "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11",
    "payload": {"clinical_texts": {"note": "Zimmermann 09359998877 has multiple sclerosis"}},
}


def lines(caplog: pytest.LogCaptureFixture) -> list[dict[str, Any]]:
    return [json.loads(record.getMessage()) for record in caplog.records if record.name == "matabe_ai"]


def assert_nothing_personal(text: str) -> None:
    for private in ["Zimmermann", "0935", "sclerosis", SECRET, SECRET[:8]]:
        assert private not in text


def test_a_request_is_logged_with_its_facts_only(sidecar: Sidecar, caplog: pytest.LogCaptureFixture) -> None:
    caplog.set_level(logging.DEBUG)

    sidecar.post(PATH, BODY, nonce="ab" * 16)

    (line,) = lines(caplog)
    assert line.pop("duration_ms") >= 0
    assert line == {
        "event": "request",
        "method": "POST",
        "path": PATH,
        "status": 200,
        "clinic_id": 11,
        "nonce": "ab" * 16,
        "level": "info",
    }
    assert_nothing_personal(caplog.text)


def test_a_refusal_is_logged_with_its_reason(sidecar: Sidecar, caplog: pytest.LogCaptureFixture) -> None:
    caplog.set_level(logging.DEBUG)

    sidecar.send("GET", "/v1/Zimmermann")
    sidecar.get("/v1/status", secret="b2" * 32)
    sidecar.get("/v1/status", timestamp=1_700_000_000)

    assert [line["reason"] for line in lines(caplog)] == ["malformed", "wrong_signature", "clock_difference"]
    # Not the whole log, because the client of the test writes the address there too
    assert_nothing_personal(json.dumps(lines(caplog)))


def test_an_error_in_the_code_is_answered_and_logged_without_its_message(
    sidecar: Sidecar,
    caplog: pytest.LogCaptureFixture,
    monkeypatch: pytest.MonkeyPatch,
    capsys: pytest.CaptureFixture[str],
) -> None:
    caplog.set_level(logging.DEBUG)

    def fail(text: str) -> None:
        raise ValueError("can not read " + text)

    monkeypatch.setattr("matabe_ai.tasks.connection_test.redact", fail)

    # The exception does not reach the web server, which would print it with its message
    response = sidecar.post(PATH, BODY)

    assert (response.status_code, response.json()) == (500, {"error": "internal_error"})
    assert "X-Matabe-Signature" in response.headers
    (line,) = lines(caplog)
    assert (line["event"], line["exception"], line["status"]) == ("request", "ValueError", 500)
    assert line["location"].startswith("connection_test.py:")
    output = capsys.readouterr()
    assert_nothing_personal(caplog.text + output.out + output.err + response.text)


def test_the_log_refuses_unknown_fields_and_free_text(caplog: pytest.LogCaptureFixture) -> None:
    caplog.set_level(logging.DEBUG)

    with pytest.raises(ValueError, match="unknown field"):
        log_event("request", patient_name="Zimmermann")
    log_event("request", path="/v1/x y Zimmermann\n", reason="has multiple sclerosis", status=200)

    (line,) = lines(caplog)
    assert line == {"event": "request", "path": "invalid", "reason": "invalid", "status": 200, "level": "info"}


def test_the_provider_problem_is_logged(make_sidecar: SidecarFactory, caplog: pytest.LogCaptureFixture) -> None:
    import httpx

    caplog.set_level(logging.DEBUG)
    sidecar = make_sidecar(
        httpx.MockTransport(lambda request: httpx.Response(500, text="Zimmermann")),
        provider="openai_compatible",
        provider_base_url="http://127.0.0.1:11434/v1",
        provider_model="small",
        provider_api_key="sk-" + SECRET,
    )

    sidecar.post(PATH, BODY)

    assert [line.get("reason") for line in lines(caplog)] == ["provider_error"]
    assert_nothing_personal(caplog.text)
