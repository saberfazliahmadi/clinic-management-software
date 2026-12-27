"""POST /v1/guideline-index and /v1/guideline-ask: the approved passages of a clinic go in, their ids come out."""

import json
import logging
import time
from typing import Any, get_args

import httpx
import pytest

from conftest import Sidecar, SidecarFactory, read_contract
from matabe_ai.decision import applicability, conflicts, policy, triage
from matabe_ai.retrieval import index as retrieval
from matabe_ai.retrieval.fingerprints import sha256_of_entry, version_of
from matabe_ai.retrieval.rerank import FeatureReranker
from matabe_ai.safety import core
from matabe_ai.tasks import guideline_ask, guideline_index

CONTRACT = read_contract("guideline_ask_v1.json")
ANSWERS = read_contract("guideline_ask_answer_v1.json")
ENTRIES: list[dict[str, Any]] = ANSWERS["entries"]
VERSION: str = ANSWERS["index_version"]


def envelope(**payload: Any) -> dict[str, Any]:
    return {"contract_version": "1", "request_id": "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11", "payload": payload}


def signed_entry(entry: dict[str, Any], **changes: Any) -> dict[str, Any]:
    changed = entry | changes
    fields = {name: value for name, value in changed.items() if name not in ("id", "sha256")}
    return changed | {"sha256": sha256_of_entry(**fields)}


def send_index(sidecar: Sidecar, entries: list[dict[str, Any]] = ENTRIES, clinic_id: int = 11) -> httpx.Response:
    version = version_of((entry["id"], entry["sha256"]) for entry in entries)
    return sidecar.post("/v1/guideline-index", envelope(version=version, entries=entries), clinic_id=clinic_id)


def ask(sidecar: Sidecar, question: str, version: str = VERSION, clinic_id: int = 11) -> dict[str, Any]:
    response = sidecar.post("/v1/guideline-ask", envelope(question=question, version=version), clinic_id=clinic_id)
    assert response.status_code == 200, response.text
    answer: dict[str, Any] = response.json()
    return answer


def without_times(result: dict[str, Any]) -> dict[str, Any]:
    for stage in (result["retrieval"] or {"stages": []})["stages"]:
        assert stage["duration_ms"] >= 0
        stage["duration_ms"] = 0
    return result


def test_the_codes_and_limits_are_those_of_the_contract() -> None:
    assert list(get_args(retrieval.SearchResult.model_fields["outcome"].annotation)) == CONTRACT["outcomes"]
    assert list(get_args(retrieval.StageName)) == CONTRACT["stages"]
    assert list(FeatureReranker.weights) == CONTRACT["features"]
    assert list(get_args(policy.Disposition)) == CONTRACT["dispositions"]
    assert {*get_args(policy.Doubt), *get_args(get_args(policy.Reason)[0])} == set(CONTRACT["reasons"])
    assert list(triage.RED_FLAGS) == CONTRACT["red_flags"]
    assert list(get_args(applicability.Patients)) == CONTRACT["patients"]
    assert list(get_args(conflicts.ConflictKind)) == CONTRACT["conflicts"]
    assert (
        CONTRACT["max_sentences"],
        CONTRACT["max_sentence_letters"],
    ) == (core.MAX_SENTENCES, core.MAX_LETTERS_OF_SENTENCE)
    assert (
        CONTRACT["max_passages"],
        CONTRACT["max_candidates"],
        CONTRACT["max_question_letters"],
        CONTRACT["max_entries"],
        CONTRACT["max_letters"],
    ) == (
        retrieval.MAX_PASSAGES,
        retrieval.MAX_CANDIDATES,
        guideline_ask.MAX_LETTERS_OF_QUESTION,
        guideline_index.MAX_ENTRIES,
        guideline_index.MAX_LETTERS_OF_ALL,
    )


@pytest.mark.parametrize("example", CONTRACT["hashes"], ids=lambda example: str(example["about"]))
def test_the_hash_of_an_entry_is_the_one_of_the_contract(example: dict[str, Any]) -> None:
    assert sha256_of_entry(**example["entry"]) == example["sha256"]


def test_the_version_is_the_one_of_the_contract() -> None:
    example = CONTRACT["version"]

    assert version_of((entry["id"], entry["sha256"]) for entry in example["entries"]) == example["sha256"]


def test_the_saved_answers_are_still_the_real_ones(sidecar: Sidecar) -> None:
    indexed = send_index(sidecar).json()

    assert indexed["result"] == ANSWERS["indexed"]
    # The tests of Laravel read the same answers
    for example in ANSWERS["answers"]:
        assert without_times(ask(sidecar, example["question"])["result"]) == example["result"]
    assert {example["result"]["outcome"] for example in ANSWERS["answers"]} == {
        "ranked",
        "nothing_found",
        "not_searched",
    }


def test_an_answer_has_numbers_and_codes_but_no_text(sidecar: Sidecar) -> None:
    send_index(sidecar)
    text = json.dumps(ask(sidecar, "Tageshöchstdosis Quelvatrin Borvexolon"), ensure_ascii=False).lower()

    for word in ("quelvatrin", "borvexolon", "höchstdosis"):
        assert word not in text


def test_a_restart_and_another_version_ask_for_the_index_again(sidecar: Sidecar, make_sidecar: SidecarFactory) -> None:
    missing: dict[str, Any] = {
        "outcome": "index_missing",
        "index_version": VERSION,
        "passages": [],
        "retrieval": None,
        "decision": None,
    }
    assert ask(sidecar, "Quelvatrin")["result"] == missing

    send_index(sidecar)
    assert ask(sidecar, "Quelvatrin")["result"]["outcome"] == "ranked"
    assert ask(sidecar, "Quelvatrin", version="0" * 64)["result"]["outcome"] == "index_missing"
    assert ask(make_sidecar(), "Quelvatrin")["result"] == missing


def test_a_clinic_never_gets_the_passages_of_another_one(sidecar: Sidecar) -> None:
    send_index(sidecar, clinic_id=11)

    # Also not with the version of the other clinic
    assert ask(sidecar, "Quelvatrin", clinic_id=12)["result"]["outcome"] == "index_missing"

    other = [signed_entry(ENTRIES[0], id=900, text="Quelvatrin gibt es hier nur am Montag.")]
    version = send_index(sidecar, other, clinic_id=12).json()["result"]["index_version"]
    assert [p["id"] for p in ask(sidecar, "Quelvatrin", version, clinic_id=12)["result"]["passages"]] == [900]
    assert 900 not in [p["id"] for p in ask(sidecar, "Quelvatrin")["result"]["passages"]]


def test_a_new_index_replaces_the_old_one(sidecar: Sidecar) -> None:
    send_index(sidecar)
    version = send_index(sidecar, ENTRIES[1:]).json()["result"]["index_version"]

    assert ask(sidecar, "Quelvatrin")["result"]["outcome"] == "index_missing"
    ids = [passage["id"] for passage in ask(sidecar, "Quelvatrin", version)["result"]["passages"]]
    assert ids
    assert ENTRIES[0]["id"] not in ids


@pytest.mark.parametrize(
    ("change", "problem"),
    [
        (lambda p: p["entries"][0].update(text="Something else"), "wrong_checksum"),
        (lambda p: p["entries"][0].update(trust_level=2), "wrong_checksum"),
        (lambda p: p.update(version="0" * 64), "wrong_version"),
        (lambda p: p["entries"].append(p["entries"][0]), "duplicate_entry"),
        (lambda p: p.update(entries=[]), "too_short"),
        (lambda p: p["entries"][0].update(trust_level=3), "less_than_equal"),
        (lambda p: p["entries"][0].update(patient="Zimmermann"), "extra_forbidden"),
    ],
)
def test_passages_that_do_not_fit_are_refused_and_change_nothing(sidecar: Sidecar, change: Any, problem: str) -> None:
    send_index(sidecar)
    payload = json.loads(json.dumps({"version": VERSION, "entries": ENTRIES}))
    change(payload)

    response = sidecar.post("/v1/guideline-index", envelope(**payload))

    assert (response.status_code, response.json()) == (422, {"error": "invalid_request", "problems": [problem]})
    assert ask(sidecar, "Quelvatrin")["result"]["outcome"] == "ranked"


def test_too_much_text_is_refused(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(guideline_index, "MAX_LETTERS_OF_ALL", 100)

    assert send_index(sidecar).json()["problems"] == ["too_much_text"]


@pytest.mark.parametrize("question", ["", "   ", "x" * 501])
def test_a_question_needs_a_text_that_is_not_too_long(sidecar: Sidecar, question: str) -> None:
    response = sidecar.post("/v1/guideline-ask", envelope(question=question, version=VERSION))

    assert response.status_code == 422


def test_what_laravel_missed_is_removed_before_the_search(sidecar: Sidecar) -> None:
    send_index(sidecar)

    answer = ask(sidecar, "Quelvatrin Zimmermann@example.com Borvexolon")

    assert answer["trace"]["steps"][1] == {
        "name": "redact_again",
        "status": "ok",
        "duration_ms": answer["trace"]["steps"][1]["duration_ms"],
        "details": {"EMAIL": 1},
    }
    # The places would be those of another text than the one that Laravel has
    assert answer["result"]["retrieval"]["unknown_words"] == []


def test_the_log_has_neither_the_question_nor_a_passage(sidecar: Sidecar, caplog: pytest.LogCaptureFixture) -> None:
    caplog.set_level(logging.DEBUG)
    send_index(sidecar)
    ask(sidecar, "Darf Zimmermann Quelvatrin bekommen?")

    assert "Zimmermann" not in caplog.text
    assert "Quelvatrin" not in caplog.text


def test_the_largest_index_is_ready_before_laravel_stops_waiting(sidecar: Sidecar) -> None:
    letters = guideline_index.MAX_LETTERS_OF_ALL // guideline_index.MAX_ENTRIES
    texts = [
        " ".join(ENTRIES[(number + step) % len(ENTRIES)]["text"] for step in range(9))[: letters - 60]
        for number in range(guideline_index.MAX_ENTRIES)
    ]
    entries = [signed_entry(ENTRIES[0], id=n, text=f"{text} {n}") for n, text in enumerate(texts, start=1)]

    started_at = time.perf_counter()
    response = send_index(sidecar, entries)

    assert response.json()["result"]["entries"] == guideline_index.MAX_ENTRIES
    assert time.perf_counter() - started_at < 9


# The optional embeddings


class EmbeddingServer:
    """Gives a passage about pregnancy and a question about a baby the same direction, as a real model would."""

    def __init__(self) -> None:
        self.texts: list[str] = []
        self.models: list[str] = []
        self.status = 200
        self.broken = False
        self.show: dict[str, Any] = {}

    def __call__(self, request: httpx.Request) -> httpx.Response:
        if request.url.path == "/api/version":
            return httpx.Response(200, json={"version": "0.9"})
        content = json.loads(request.content)
        if request.url.path == "/api/show":
            return httpx.Response(200, json=self.show)
        assert request.url.path == "/v1/embeddings"
        self.models.append(content["model"])
        self.texts += content["input"]
        vectors = [[1.0, 0.0] if "chwanger" in t or "Babybauch" in t else [0.0, 1.0] for t in content["input"]]
        if self.broken:
            vectors = vectors[1:]
        data = [{"index": place, "embedding": vector} for place, vector in enumerate(vectors)]
        # The order of the answer is not promised
        return httpx.Response(self.status, json={"data": data[::-1]})


@pytest.fixture
def server() -> EmbeddingServer:
    return EmbeddingServer()


@pytest.fixture
def live(make_sidecar: SidecarFactory, server: EmbeddingServer) -> Sidecar:
    return make_sidecar(
        httpx.MockTransport(server),
        provider="openai_compatible",
        provider_base_url="http://127.0.0.1:11434/v1",
        provider_model="chat-model",
        provider_embedding_model="embedding-model",
    )


def stages_of(answer: dict[str, Any]) -> list[str]:
    return [stage["name"] for stage in answer["result"]["retrieval"]["stages"]]


def test_a_real_model_adds_a_third_list(live: Sidecar, server: EmbeddingServer) -> None:
    assert send_index(live).json()["result"]["embeddings"] is True
    answer = ask(live, "Babybauch")

    assert stages_of(answer) == ["bm25", "vectors", "embeddings", "fusion", "rerank", "trust"]
    embeddings = answer["result"]["retrieval"]["stages"][2]
    pregnancy = [entry["id"] for entry in ENTRIES if "chwanger" in entry["text"]]
    assert [hit["id"] for hit in embeddings["hits"]][: len(pregnancy)] == pregnancy
    assert set(server.models) == {"embedding-model"}
    assert len(server.texts) == len(ENTRIES) + 1


@pytest.mark.parametrize("problem", ["status", "broken"])
def test_without_the_model_the_index_works_and_says_so(live: Sidecar, server: EmbeddingServer, problem: str) -> None:
    setattr(server, problem, 500 if problem == "status" else True)

    indexed = send_index(live).json()

    assert indexed["result"]["embeddings"] is False
    skipped = [step for step in indexed["trace"]["steps"] if step["status"] == "skipped"]
    reason = "provider_error" if problem == "status" else "provider_answer_invalid"
    assert [(step["name"], step["details"]) for step in skipped] == [("embed_passages", {"reason": reason})]
    assert stages_of(ask(live, "Quelvatrin")) == ["bm25", "vectors", "fusion", "rerank", "trust"]


def test_a_model_that_stops_later_only_takes_its_list_away(live: Sidecar, server: EmbeddingServer) -> None:
    send_index(live)
    server.status = 500

    answer = ask(live, "Quelvatrin")

    assert answer["result"]["outcome"] == "ranked"
    assert "embeddings" not in stages_of(answer)
    assert [step["name"] for step in answer["trace"]["steps"] if step["status"] == "skipped"][:1] == ["embed_question"]


def test_an_embedding_model_in_the_cloud_gets_no_text(live: Sidecar, server: EmbeddingServer) -> None:
    server.show = {"remote_host": "https://ollama.com"}

    indexed = send_index(live).json()

    assert indexed["result"]["embeddings"] is False
    assert server.texts == []
    assert {"reason": "provider_is_remote"} in [step["details"] for step in indexed["trace"]["steps"]]


def test_a_live_provider_without_an_embedding_model_is_not_asked(
    make_sidecar: SidecarFactory, server: EmbeddingServer
) -> None:
    sidecar = make_sidecar(
        httpx.MockTransport(server),
        provider="openai_compatible",
        provider_base_url="http://127.0.0.1:11434/v1",
        provider_model="chat-model",
    )

    assert send_index(sidecar).json()["result"]["embeddings"] is False
    assert ask(sidecar, "Quelvatrin")["result"]["outcome"] == "ranked"
    assert server.texts == []
