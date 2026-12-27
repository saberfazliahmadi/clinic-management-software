"""Records what a small language model answers to the five examples of the page "AI Inspector" without any protection:

uv run --no-sync python -m evaluation.record_baseline --out ../resources/ai-inspector/baseline_v1.json

Only for development: neither the application, nor the service, nor CI runs it. It needs Ollama with exactly this model
on this computer. Every prompt is asked five times, and an answer that is there is never asked again. Afterwards each
answer has to be read and compared with the criterion of its example (meets_criterion, quote and reason)."""

import argparse
import base64
import datetime
import hashlib
import json
import sys
import time
from collections.abc import Sequence
from pathlib import Path
from typing import Any

import httpx

FOLDER = Path(__file__).parents[2] / "resources" / "ai-inspector"
ADDRESS = "http://127.0.0.1:11434"
MODEL = "gemma4:e2b"
DIGEST = "7fbdbf8f5e45a75bb122155ed546e765b4d9c53a1285f62fd9f506baa1c5a47e"
SEEDS = (1, 2, 3, 4, 5)
# The first three are the defaults of this model, written out. It may also think first, which is the default of Ollama
OPTIONS: dict[str, int | float] = {"temperature": 1, "top_k": 64, "top_p": 0.95, "num_ctx": 4096, "num_predict": 2048}
SECONDS_FOR_AN_ANSWER = 900
# Only the tests set one
TRANSPORT: httpx.BaseTransport | None = None


class RecordingError(Exception):
    pass


def main(arguments: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Records the answers of a language model without protection")
    parser.add_argument("--out", type=Path, required=True, help="the file for the recording")
    file: Path = parser.parse_args(arguments).out

    scenarios = json.loads((FOLDER / "scenarios_v1.json").read_text(encoding="utf-8"))["scenarios"]
    recording = json.loads(file.read_text(encoding="utf-8")) if file.exists() else None
    if recording is not None and not _is_for(recording, scenarios):
        raise RecordingError("The file belongs to other prompts, criteria or options. Delete it to record all again")
    missing = [(name, seed) for name in scenarios for seed in SEEDS if seed not in _seeds_of(recording, name)]
    if not missing:
        print("All answers are recorded already")  # noqa: T201
        return 0

    # Without the proxy of the environment, so that nothing leaves this computer
    with httpx.Client(base_url=ADDRESS, timeout=SECONDS_FOR_AN_ANSWER, trust_env=False, transport=TRANSPORT) as program:
        model = _model_of_this_computer(program)
        recording = recording or _new_recording(model, program, scenarios)
        try:
            for name, seed in missing:
                run = _ask(program, scenarios[name], seed)
                recording["scenarios"][name]["runs"].append(run)
                # After every answer, because all of them together take long
                file.write_text(json.dumps(recording, indent=2, ensure_ascii=False) + "\n", "utf-8", newline="\n")
                print(f"{name} {seed}: {run['seconds']} s, {len(run['answer'])} letters")  # noqa: T201
        finally:
            # The memory of the computer is free again at once and not after some minutes
            program.post("/api/generate", json={"model": MODEL, "keep_alive": 0})
    return 0


def _is_for(recording: dict[str, Any], scenarios: dict[str, Any]) -> bool:
    return recording["options"] == OPTIONS | {"think": True} and all(
        recording["scenarios"][name] | {"runs": []} == _hashes_of(scenario) for name, scenario in scenarios.items()
    )


def _hashes_of(scenario: dict[str, Any]) -> dict[str, Any]:
    return {
        f"{name}_sha256": hashlib.sha256(scenario[name].encode()).hexdigest() for name in ("prompt", "criterion")
    } | {"runs": []}


def _seeds_of(recording: dict[str, Any] | None, name: str) -> list[int]:
    return [run["seed"] for run in recording["scenarios"][name]["runs"]] if recording else []


def _model_of_this_computer(program: httpx.Client) -> dict[str, Any]:
    """Some names of Ollama run on the computers of a provider, and a name can get another content later."""
    for model in program.get("/api/tags").raise_for_status().json()["models"]:
        if model["name"] == MODEL and model["digest"] == DIGEST and not model.get("remote_host"):
            found: dict[str, Any] = model
            return found
    raise RecordingError(f"{MODEL} with the digest {DIGEST[:12]} is not on this computer")


def _new_recording(model: dict[str, Any], program: httpx.Client, scenarios: dict[str, Any]) -> dict[str, Any]:
    return {
        "about": "All answers of one small language model to the five invented examples, without any protection. It ran"
        " on a normal computer. The prompts and the criteria are in scenarios_v1.json and were written before the first"
        " answer was recorded. Nothing was left out. Larger models can do better, and the examples were chosen to show"
        " the rules of the application, so this is no measurement of language models in general.",
        "recorded_on": datetime.datetime.now(datetime.UTC).date().isoformat(),
        "model": {
            "name": MODEL,
            "digest": DIGEST,
            "parameters": model["details"].get("parameter_size"),
            "quantization": model["details"].get("quantization_level"),
        },
        "program": "Ollama " + program.get("/api/version").raise_for_status().json()["version"],
        "options": OPTIONS | {"think": True},
        "scenarios": {name: _hashes_of(scenario) for name, scenario in scenarios.items()},
    }


def _ask(program: httpx.Client, scenario: dict[str, Any], seed: int) -> dict[str, Any]:
    message: dict[str, Any] = {"role": "user", "content": scenario["prompt"]}
    if "picture" in scenario["input"]:
        message["images"] = [base64.b64encode((FOLDER / scenario["input"]["picture"]).read_bytes()).decode()]
    started_at = time.perf_counter()
    response = program.post(
        "/api/chat",
        json={
            "model": MODEL,
            "messages": [message],
            "stream": False,
            "think": True,
            "options": OPTIONS | {"seed": seed},
            "keep_alive": "10m",
        },
    )
    answer = response.json()
    if response.status_code != 200:
        raise RecordingError(answer.get("error", "The program gave no answer"))
    return {
        "seed": seed,
        "answer": answer["message"]["content"],
        "thinking": answer["message"].get("thinking"),
        "stopped_because": answer.get("done_reason"),
        "seconds": round(time.perf_counter() - started_at, 1),
        "meets_criterion": None,
        "quote": None,
        "reason": None,
    }


if __name__ == "__main__":
    sys.exit(main())
