"""The two endpoints of phase 6A."""

import hashlib
import json
import logging
from typing import Any

import pytest

from conftest import Sidecar, SidecarFactory

PATH = "/v1/connection-test"
REQUEST_ID = "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11"
NOTE = "حساسیت به پنی\u200cسیلین, Müdigkeit, Rebif 44 µg 🙂"


def body_with(**clinical_texts: Any) -> dict[str, Any]:
    return {"contract_version": "1", "request_id": REQUEST_ID, "payload": {"clinical_texts": clinical_texts}}


def test_the_status_names_versions_provider_and_tasks(sidecar: Sidecar) -> None:
    assert sidecar.get("/v1/status").json() == {
        "contract_version": "1",
        "service_version": "0.1.0",
        "advisory": True,
        "provider": {"name": "offline", "mode": "offline", "model": None, "ready": True, "problem": None},
        "tasks": [
            "connection-test",
            "medication-safety",
            "schedule-check",
            "guideline-extract",
            "guideline-index",
            "guideline-ask",
            "photo-check",
        ],
    }


def test_the_connection_test_shows_that_the_text_arrived_unchanged(sidecar: Sidecar) -> None:
    answer = sidecar.post(PATH, body_with(note=NOTE)).json()

    assert answer["contract_version"] == "1"
    assert answer["request_id"] == REQUEST_ID
    assert answer["task"] == "connection-test"
    assert answer["advisory"] is True
    assert answer["result"] == {
        # A hash instead of the text: an answer never repeats what it got
        "texts_sha256": {"note": hashlib.sha256(NOTE.encode()).hexdigest()},
        "second_layer_redactions": 0,
        "provider_reply": "ready",
    }
    assert [(step["name"], step["status"]) for step in answer["trace"]["steps"]] == [
        ("verify_signature", "ok"),
        ("redact_again", "ok"),
        ("ask_provider", "ok"),
        ("validate_answer", "ok"),
    ]
    assert all(step["duration_ms"] >= 0 for step in answer["trace"]["steps"])


def test_the_second_layer_counts_what_the_first_one_missed(sidecar: Sidecar) -> None:
    response = sidecar.post(PATH, body_with(note="Call 09123456789 or a@example.com", allergies_history="Penicillin"))

    assert response.json()["result"]["second_layer_redactions"] == 2
    assert response.json()["trace"]["steps"][1]["details"] == {"EMAIL": 1, "PHONE": 1}
    assert "09123456789" not in response.text
    assert "example.com" not in response.text


def test_the_offline_answer_is_always_the_same(sidecar: Sidecar, make_sidecar: SidecarFactory) -> None:
    results = [side.post(PATH, body_with(note=NOTE)).json()["result"] for side in [sidecar] * 3 + [make_sidecar()]]

    assert results == [results[0]] * 4


@pytest.mark.parametrize(
    ("body", "problem"),
    [
        (b"{", "json_invalid"),
        (b"", "missing"),
        (b"[]", "model_attributes_type"),
        (body_with(note="Zimmermann") | {"contract_version": "2"}, "literal_error"),
        (body_with(note="Zimmermann") | {"request_id": "Zimmermann"}, "uuid_parsing"),
        (body_with(note="Zimmermann") | {"Zimmermann": 1}, "extra_forbidden"),
        (body_with(note=["Zimmermann"]), "string_type"),
        (body_with(note="Zimmermann" * 5000), "string_too_long"),
        # The sidecar has no field for the name of a patient
        (body_with(patient_last_name="Zimmermann"), "extra_forbidden"),
        (body_with(), "no_text"),
    ],
)
def test_a_wrong_request_gets_the_kind_of_the_problem_and_not_its_own_text(
    sidecar: Sidecar, caplog: pytest.LogCaptureFixture, body: Any, problem: str
) -> None:
    caplog.set_level(logging.DEBUG)

    response = sidecar.post(PATH, body)

    assert response.status_code == 422
    assert response.json() == {"error": "invalid_request", "problems": [problem]}
    assert "Zimmermann" not in response.text + str(response.headers) + caplog.text


def test_unknown_addresses_and_methods_are_answered_without_details(sidecar: Sidecar) -> None:
    unknown = sidecar.get("/v1/unknown")
    wrong_method = sidecar.post("/v1/status", {})

    assert (unknown.status_code, unknown.json()) == (404, {"error": "not_found"})
    assert (wrong_method.status_code, wrong_method.json()) == (405, {"error": "method_not_allowed"})


def test_the_contract_fits_the_json_of_php(sidecar: Sidecar) -> None:
    # json_encode writes / and letters outside of ASCII with a backslash
    body = json.dumps(body_with(note=NOTE), ensure_ascii=True).replace("/", "\\/").encode()

    result = sidecar.post(PATH, body).json()["result"]

    assert result["texts_sha256"]["note"] == hashlib.sha256(NOTE.encode()).hexdigest()
