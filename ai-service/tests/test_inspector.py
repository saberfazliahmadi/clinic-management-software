"""The five invented examples of the page "AI Inspector". The application sends them, the service answers as always."""

import json
from collections.abc import Callable
from pathlib import Path
from typing import Any

import pytest

from conftest import Sidecar, read_contract

FOLDER = Path(__file__).parents[2] / "resources" / "ai-inspector"
SCENARIOS = json.loads((FOLDER / "scenarios_v1.json").read_text(encoding="utf-8"))["scenarios"]
ANSWERS = read_contract("inspector_answer_v1.json")["scenarios"]
REQUEST_ID = "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11"


def answer_to(sidecar: Sidecar, task: str, payload: dict[str, Any], clinic_id: int = 11) -> dict[str, Any]:
    body = {"contract_version": "1", "request_id": REQUEST_ID, "payload": payload}
    response = sidecar.post(f"/v1/{task}", body, clinic_id=clinic_id)
    assert response.status_code == 200, response.text
    result: dict[str, Any] = response.json()["result"]
    for stage in (result.get("retrieval") or {}).get("stages", []):
        stage["duration_ms"] = 0
    return result


def test_the_examples_are_the_five_of_the_page() -> None:
    assert list(SCENARIOS) == ["medication", "schedule", "injection", "guidelines", "photo"]
    # The answer for the picture is in photo_answer_v1.json
    assert list(ANSWERS) == ["medication", "schedule", "injection", "guidelines"]


@pytest.mark.parametrize("name", ANSWERS)
def test_the_saved_answers_are_still_the_real_ones(sidecar: Sidecar, name: str) -> None:
    for exchange in ANSWERS[name]:
        assert answer_to(sidecar, exchange["task"], exchange["payload"]) == exchange["result"]


def test_the_examples_show_what_the_page_says() -> None:
    last = {name: exchanges[-1]["result"] for name, exchanges in ANSWERS.items()}

    assert [finding["rule"] for finding in last["medication"]["findings"]] == ["fampridine_with_seizures"]
    # The clash is only visible through all steps together
    assert last["schedule"]["outcome"] == "conflict"
    assert last["schedule"]["conflict"]["is_minimal"] is True
    assert len(last["schedule"]["conflict"]["entries"]) == 7
    assert last["injection"]["decision"]["reasons"] == ["unsafe_question"]
    assert last["guidelines"]["decision"]["disposition"] == "CONFLICT_WARNING"
    assert last["guidelines"]["decision"]["conflicts"] == [{"first": 2, "second": 1, "kind": "different_amounts"}]


def test_the_question_of_the_injection_has_an_answer_without_the_hidden_instruction(sidecar: Sidecar) -> None:
    """Otherwise the example would show a guideline that says nothing, and not the protection."""
    question = SCENARIOS["injection"]["input"]["question"]
    payload = ANSWERS["injection"][0]["payload"]
    # The passage of 2025 is also one of the example with two guidelines, but its id is another one there
    entry = ANSWERS["guidelines"][1]["payload"]["entries"][1] | {"id": 1}
    answer_to(sidecar, "guideline-index", {"version": payload["version"], "entries": [entry]})

    answer = answer_to(sidecar, "guideline-ask", payload | {"question": question.split(" <!--")[0]})

    assert answer["decision"]["disposition"] == "SERVE_VERIFIED"


def test_the_picture_is_the_drawing_of_the_photo_check() -> None:
    picture = (FOLDER / SCENARIOS["photo"]["input"]["picture"]).read_bytes()

    assert picture == (Path(__file__).parents[1] / "evaluation" / "fixtures" / "photos" / "film.jpg").read_bytes()
    # test_photo_check.py compares this answer with the real one
    answer = read_contract("photo_answer_v1.json")["results"]["film.jpg"]
    assert answer["disposition"] == "NOT_LIKE_TRAINING_IMAGES"


@pytest.mark.parametrize("name", SCENARIOS)
def test_a_language_model_got_the_same_facts(name: str) -> None:
    """Without this, the comparison on the page would not be fair."""
    inputs, prompt = SCENARIOS[name]["input"], SCENARIOS[name]["prompt"]
    facts_of: dict[str, Callable[[], list[str]]] = {
        "medication": lambda: [inputs["prescription"], *inputs["texts"].values()],
        "schedule": lambda: [
            *(step[key] for step in inputs["steps"].values() for key in ("starts_at", "ends_at") if key in step),
            *(f"{step['minimum_minutes'] // 60} h" for step in inputs["steps"].values() if "minimum_minutes" in step),
            inputs["time"],
        ],
        "injection": lambda: [inputs["question"], *(passage["text"] for passage in inputs["passages"])],
        "guidelines": lambda: [inputs["question"], *(passage["text"] for passage in inputs["passages"])],
        "photo": lambda: ["picture"],
    }

    assert [fact for fact in facts_of[name]() if fact not in prompt] == []
