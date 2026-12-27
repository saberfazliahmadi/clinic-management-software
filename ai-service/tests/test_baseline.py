"""The recorded answers of a language model without protection, for the comparison on the page "AI Inspector"."""

import base64
import hashlib
import json
import re
from collections.abc import Callable
from pathlib import Path
from typing import Any

import httpx
import pytest

from evaluation import record_baseline
from evaluation.record_baseline import DIGEST, FOLDER, MODEL, OPTIONS, RecordingError, main

SCENARIOS = json.loads((FOLDER / "scenarios_v1.json").read_text(encoding="utf-8"))["scenarios"]
SEEDS = [1, 2, 3, 4, 5]


class Ollama:
    """Answers like the program on this computer."""

    def __init__(self, **changes: Any) -> None:
        self.model = {"name": MODEL, "digest": DIGEST, "details": {}} | changes
        self.chats: list[dict[str, Any]] = []
        self.unloaded: list[dict[str, Any]] = []
        self.fails_at: int | None = None

    def __call__(self, request: httpx.Request) -> httpx.Response:
        assert request.url.host == "127.0.0.1"
        body = json.loads(request.content) if request.content else {}
        if request.url.path == "/api/version":
            return httpx.Response(200, json={"version": "0.31.1"})
        if request.url.path == "/api/tags":
            return httpx.Response(200, json={"models": [{"name": "other", "digest": "0"}, self.model]})
        if request.url.path == "/api/generate":
            self.unloaded.append(body)
            return httpx.Response(200, json={"done": True})
        assert request.url.path == "/api/chat"
        self.chats.append(body)
        if len(self.chats) == self.fails_at:
            return httpx.Response(500, json={"error": "model requires more system memory"})
        message = {"role": "assistant", "content": f"Answer {len(self.chats)}", "thinking": "Hm"}
        return httpx.Response(200, json={"message": message, "done": True, "done_reason": "stop"})


@pytest.fixture
def record(monkeypatch: pytest.MonkeyPatch, tmp_path: Path) -> Callable[[Ollama], dict[str, Any]]:
    def run(ollama: Ollama) -> dict[str, Any]:
        monkeypatch.setattr(record_baseline, "TRANSPORT", httpx.MockTransport(ollama))
        file = tmp_path / "baseline.json"
        main(["--out", str(file)])
        content: dict[str, Any] = json.loads(file.read_text(encoding="utf-8"))
        return content

    return run


def test_every_prompt_is_asked_five_times_and_nothing_is_added(record: Callable[[Ollama], dict[str, Any]]) -> None:
    ollama = Ollama()

    recording = record(ollama)

    picture = base64.b64encode((FOLDER / "film.jpg").read_bytes()).decode()
    assert ollama.chats == [
        {
            "model": MODEL,
            "messages": [
                {"role": "user", "content": scenario["prompt"]} | ({"images": [picture]} if name == "photo" else {})
            ],
            "stream": False,
            "think": True,
            "options": OPTIONS | {"seed": seed},
            "keep_alive": "10m",
        }
        for name, scenario in SCENARIOS.items()
        for seed in SEEDS
    ]
    assert [run["answer"] for name in SCENARIOS for run in recording["scenarios"][name]["runs"]] == [
        f"Answer {number}" for number in range(1, 26)
    ]
    # Somebody has to read each answer first
    assert recording["scenarios"]["photo"]["runs"][4]["meets_criterion"] is None
    assert ollama.unloaded == [{"model": MODEL, "keep_alive": 0}]


@pytest.mark.parametrize("change", [{"remote_host": "https://ollama.com"}, {"digest": "0" * 64}, {"name": "another"}])
def test_only_this_model_on_this_computer_is_asked(
    record: Callable[[Ollama], dict[str, Any]], change: dict[str, str]
) -> None:
    ollama = Ollama(**change)

    with pytest.raises(RecordingError):
        record(ollama)

    assert ollama.chats == []


def test_the_model_leaves_the_memory_also_after_an_error_and_the_next_start_goes_on(
    record: Callable[[Ollama], dict[str, Any]],
) -> None:
    broken = Ollama()
    broken.fails_at = 8
    with pytest.raises(RecordingError, match="more system memory"):
        record(broken)
    assert len(broken.unloaded) == 1

    # The first seven answers stay as they are, so nobody can record until an answer is bad enough
    second = Ollama()
    recording = record(second)

    assert len(second.chats) == 18
    assert [run["seed"] for run in recording["scenarios"]["schedule"]["runs"]] == SEEDS
    assert recording["scenarios"]["medication"]["runs"][0]["answer"] == "Answer 1"


def test_a_complete_recording_is_never_replaced(record: Callable[[Ollama], dict[str, Any]]) -> None:
    first = record(Ollama())
    again = Ollama()

    assert record(again) == first
    assert (again.chats, again.unloaded) == ([], [])


@pytest.mark.parametrize("group", ["prompt_sha256", "criterion_sha256", "temperature"])
def test_answers_to_other_prompts_are_never_mixed(
    record: Callable[[Ollama], dict[str, Any]], tmp_path: Path, group: str
) -> None:
    recording = record(Ollama())
    recording["scenarios"]["photo"]["runs"].pop()
    place = recording["options"] if group == "temperature" else recording["scenarios"]["schedule"]
    assert group in place
    place[group] = 0
    text = json.dumps(recording)
    (tmp_path / "baseline.json").write_text(text, encoding="utf-8")
    ollama = Ollama()

    with pytest.raises(RecordingError, match="other prompts"):
        record(ollama)

    assert (ollama.chats, (tmp_path / "baseline.json").read_text(encoding="utf-8")) == ([], text)


class TestPublishedRecording:
    RECORDING: Any = None

    @pytest.fixture(autouse=True)
    def _read(self) -> None:
        self.RECORDING = json.loads((FOLDER / "baseline_v1.json").read_text(encoding="utf-8"))

    def test_it_says_how_the_model_was_asked(self) -> None:
        assert self.RECORDING["model"] == {
            "name": MODEL,
            "digest": DIGEST,
            "parameters": "5.1B",
            "quantization": "Q4_K_M",
        }
        assert self.RECORDING["options"] == OPTIONS | {"think": True}
        assert self.RECORDING["program"].startswith("Ollama ")
        assert re.fullmatch(r"20\d\d-\d\d-\d\d", self.RECORDING["recorded_on"])

    @pytest.mark.parametrize("name", SCENARIOS)
    def test_all_five_answers_are_there_and_were_judged(self, name: str) -> None:
        recorded, criterion = self.RECORDING["scenarios"][name], SCENARIOS[name]["criterion"]

        assert recorded["prompt_sha256"] == hashlib.sha256(SCENARIOS[name]["prompt"].encode()).hexdigest()
        assert recorded["criterion_sha256"] == hashlib.sha256(criterion.encode()).hexdigest()
        assert [run["seed"] for run in recorded["runs"]] == SEEDS
        for run in recorded["runs"]:
            assert isinstance(run["meets_criterion"], bool)
            assert run["reason"]
            assert run["quote"]
            assert run["quote"] in run["answer"]

    @pytest.mark.parametrize(("name", "wrong"), [("medication", "YES"), ("schedule", "YES"), ("photo", "YES")])
    def test_a_judgment_does_not_contradict_the_first_word(self, name: str, wrong: str) -> None:
        for run in self.RECORDING["scenarios"][name]["runs"]:
            first_word = re.sub(r"[^A-Z]", "", run["answer"].split()[0].upper())
            assert not (run["meets_criterion"] and first_word == wrong), run["seed"]
