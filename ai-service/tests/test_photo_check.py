"""POST /v1/photo-check: a photo of a clinic goes in, advice about its quality comes out."""

import base64
import hashlib
import json
import logging
import struct
import sys
import time
from typing import Any, get_args

import httpx
import pytest

from conftest import SECRET, Sidecar, SidecarFactory, read_contract
from evaluation.photos import FOLDER, PHOTOS
from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.tasks import photo_check as task
from matabe_ai.vision import process
from matabe_ai.vision.photo import MAX_PREVIEW_BYTES
from matabe_ai.vision.similar import most_similar

PATH = "/v1/photo-check"
CONTRACT = read_contract("photo_v1.json")
ANSWERS = read_contract("photo_answer_v1.json")
# The numbers of a photo in their shortest form: 127 and then only zeros
STRONG = base64.b64encode(b"\x7f" + b"\0" * 127).decode()


def envelope(content: bytes, /, **changes: Any) -> dict[str, Any]:
    payload = {
        "content_base64": base64.b64encode(content).decode(),
        "sha256": hashlib.sha256(content).hexdigest(),
        "candidates": [],
    }
    return {
        "contract_version": "1",
        "request_id": "0b8f7a5e-3c1d-4f7e-9a51-2f6f2f0c9d11",
        "payload": payload | changes,
    }


def check(sidecar: Sidecar, content: bytes, candidates: Any = (), clinic_id: int = 11) -> dict[str, Any]:
    response = sidecar.post(PATH, envelope(content, candidates=list(candidates)), clinic_id=clinic_id)
    assert response.status_code == 200, response.text
    answer: dict[str, Any] = response.json()
    return answer


def assert_almost_the_same(found: Any, saved: Any) -> None:
    """Another processor can round differently, and a preview has other bytes there."""
    if isinstance(saved, dict):
        assert found.keys() == saved.keys()
        for key in saved:
            if key in ("frame", "region", "heatmap") and isinstance(saved[key], str):
                assert base64.b64decode(found[key], validate=True)[:3] == b"\xff\xd8\xff"
            elif key == "embedding" and saved[key] is not None:
                [(_, permille)] = most_similar(base64.b64decode(found[key]), {1: base64.b64decode(saved[key])})
                assert permille > 990
            else:
                assert_almost_the_same(found[key], saved[key])
    elif isinstance(saved, float):
        assert found == pytest.approx(saved, abs=0.1)
    elif isinstance(saved, int) and not isinstance(saved, bool):
        assert found == pytest.approx(saved, abs=6)
    else:
        assert found == saved


def test_the_codes_and_limits_are_those_of_the_contract() -> None:
    assert list(get_args(task.Problem)) == CONTRACT["problems"]
    assert (CONTRACT["max_file_bytes"], CONTRACT["max_preview_bytes"]) == (task.MAX_FILE_BYTES, MAX_PREVIEW_BYTES)
    # As in the form of the application: 10048 KB
    assert task.MAX_FILE_BYTES == 10_048 * 1024
    assert (task.PHOTO_CHECK.max_body_bytes, task.PHOTO_CHECK.at_once) == (15_000_000, 2)


@pytest.mark.parametrize("name", PHOTOS)
def test_every_invented_photo_gives_the_saved_answer(sidecar: Sidecar, name: str) -> None:
    answer = check(sidecar, (FOLDER / name).read_bytes(), ANSWERS["candidates"])

    # The tests of Laravel read the same answers
    assert_almost_the_same(answer["result"], ANSWERS["results"][name])
    assert answer["advisory"] is True
    steps = {step["name"]: step["details"] for step in answer["trace"]["steps"]}
    if answer["result"]["disposition"] == "ADVISORY_ONLY":
        assert list(steps) == ["verify_signature", "look_at_photo", "compare_photos"]
        counts = {"candidates": len(ANSWERS["candidates"]), "similar": len(answer["result"]["similar"])}
        assert steps["compare_photos"] == counts
    else:
        assert list(steps) == ["verify_signature", "look_at_photo"]


def test_the_saved_answers_show_every_decision() -> None:
    dispositions = {name: result["disposition"] for name, result in ANSWERS["results"].items()}

    assert dispositions == {
        "spot.jpg": "ADVISORY_ONLY",
        "ring.jpg": "ADVISORY_ONLY",
        "page.png": "NOT_LIKE_TRAINING_IMAGES",
        "film.jpg": "NOT_LIKE_TRAINING_IMAGES",
        "blurred.jpg": "RETAKE_OR_MANUAL_REVIEW",
        "dark.jpg": "RETAKE_OR_MANUAL_REVIEW",
    }
    assert ANSWERS["refused"]["disposition"] == "REFUSED"


def test_the_saved_answers_name_a_shape_only_for_a_picture_like_the_drawings() -> None:
    for result in ANSWERS["results"].values():
        is_known = result["disposition"] == "ADVISORY_ONLY"
        assert (result["shape"] is not None) is (result["reasons"] == [])
        assert ((result["shape"] or {}).get("name") is not None) is is_known
        assert ((result["shape"] or {}).get("scores") is not None) is is_known
        assert ((result["previews"] or {}).get("heatmap") is not None) is is_known
        assert (result["embedding"] is not None) is is_known
        assert (result["similar"] is not None) is is_known
    assert ANSWERS["results"]["ring.jpg"]["shape"]["name"] == "ring"
    assert ANSWERS["refused"]["shape"] is None


def test_the_saved_answers_show_similar_photos_of_the_same_shape() -> None:
    """The candidates are drawings: 31 is a round spot, 32 and 34 are rings, 33 is a line."""
    assert [candidate["id"] for candidate in ANSWERS["candidates"]] == [31, 32, 33, 34]
    assert [photo["id"] for photo in ANSWERS["results"]["spot.jpg"]["similar"]] == [31]
    assert {photo["id"] for photo in ANSWERS["results"]["ring.jpg"]["similar"]} == {32, 34}


def test_a_clinic_never_gets_a_photo_of_another_clinic(sidecar: Sidecar) -> None:
    content = (FOLDER / "ring.jpg").read_bytes()
    embedding = check(sidecar, content)["result"]["embedding"]
    # The same photo, so it would be the first one everywhere
    twin_of = {clinic: [{"id": clinic * 100, "embedding": embedding}] for clinic in (11, 12)}

    for clinic in (11, 12, 11):
        similar = check(sidecar, content, twin_of[clinic], clinic)["result"]["similar"]
        assert similar == [{"id": clinic * 100, "permille": 1000}]
    # The service kept nothing, also not for the clinic that sent it
    assert check(sidecar, content, [], 11)["result"]["similar"] == []
    assert check(sidecar, content, [], 13)["result"]["similar"] == []


def test_two_clinics_at_the_same_time_do_not_get_mixed_up(sidecar: Sidecar) -> None:
    content = (FOLDER / "ring.jpg").read_bytes()
    embedding = ANSWERS["results"]["ring.jpg"]["embedding"]
    requests = []
    for clinic in (11, 12):
        body = json.dumps(envelope(content, candidates=[{"id": clinic, "embedding": embedding}])).encode()
        headers = sidecar.headers("POST", PATH, body, clinic_id=clinic) | {"Content-Type": "application/json"}
        requests.append(("POST", PATH, body, headers))

    answers = [response.json()["result"]["similar"] for response in sidecar.send_together(requests)]

    assert [[photo["id"] for photo in similar] for similar in answers] == [[11], [12]]


@pytest.mark.parametrize("name", ["page.png", "film.jpg", "blurred.jpg", "dark.jpg"])
def test_a_photo_that_the_model_does_not_know_is_never_compared(
    sidecar: Sidecar, name: str, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setattr(task, "most_similar", lambda *_: pytest.fail("The photo was compared"))

    result = check(sidecar, (FOLDER / name).read_bytes(), ANSWERS["candidates"])["result"]

    assert (result["embedding"], result["similar"]) == (None, None)


def test_a_file_that_is_no_photo_is_an_answer_and_no_error(sidecar: Sidecar) -> None:
    assert check(sidecar, b"<svg/>")["result"] == ANSWERS["refused"]


def test_no_language_model_is_ever_asked(make_sidecar: SidecarFactory) -> None:
    def fail(_: httpx.Request) -> httpx.Response:
        pytest.fail("The photo check asked the provider")

    sidecar = make_sidecar(
        transport=httpx.MockTransport(fail),
        provider="openai_compatible",
        provider_base_url="http://127.0.0.1:11434/v1",
        provider_model="any",
    )

    assert check(sidecar, (FOLDER / "spot.jpg").read_bytes())["result"]["disposition"] == "ADVISORY_ONLY"


@pytest.mark.parametrize(
    ("changes", "problem"),
    [
        ({"sha256": "0" * 64}, "wrong_checksum"),
        ({"content_base64": "Zimmermann!"}, "wrong_base64"),
        ({"content_base64": ""}, "string_too_short"),
        ({"patient": "Zimmermann"}, "extra_forbidden"),
        ({"candidates": None}, "list_type"),
        ({"candidates": [{"id": 0, "embedding": STRONG}]}, "greater_than"),
        ({"candidates": [{"id": 2**63, "embedding": STRONG}]}, "less_than"),
        ({"candidates": [{"id": 7, "embedding": STRONG[4:]}]}, "string_too_short"),
        ({"candidates": [{"id": 7, "embedding": "Zimmermann" + STRONG[10:]}]}, "wrong_embedding"),
        ({"candidates": [{"id": 7, "embedding": "?" + STRONG[1:]}]}, "wrong_embedding"),
        ({"candidates": [{"id": 7, "embedding": STRONG[:-2] + "B="}]}, "wrong_embedding"),
        ({"candidates": [{"id": 7, "embedding": STRONG, "patient": "Zimmermann"}]}, "extra_forbidden"),
        ({"candidates": [{"id": 7, "embedding": STRONG}] * 2}, "repeated_photo"),
        ({"candidates": [{"id": number, "embedding": STRONG} for number in range(1, 2_002)]}, "too_long"),
    ],
)
def test_an_invalid_request_is_refused_without_its_content(
    sidecar: Sidecar, changes: dict[str, Any], problem: str
) -> None:
    response = sidecar.post(PATH, envelope(b"text", **changes))

    assert (response.status_code, response.json()) == (422, {"error": "invalid_request", "problems": [problem]})


def test_a_request_without_the_list_of_photos_is_refused(sidecar: Sidecar) -> None:
    request = envelope(b"text")
    del request["payload"]["candidates"]

    assert sidecar.post(PATH, request).json() == {"error": "invalid_request", "problems": ["missing"]}


def test_the_limits_of_the_body(sidecar: Sidecar) -> None:
    largest = b"\0" * CONTRACT["max_file_bytes"]
    # As many photos as possible, with the largest ids
    candidates = [{"id": 2**63 - number, "embedding": STRONG} for number in range(1, 2_001)]

    assert len(json.dumps(envelope(largest, candidates=candidates))) < 15_000_000
    assert check(sidecar, largest, candidates)["result"]["problem"] == "not_a_photo"
    assert sidecar.post(PATH, envelope(largest + b"\0\0\0")).status_code == 422
    assert sidecar.post(PATH, b"x" * 15_000_001).status_code == 413


def test_only_two_photos_are_read_at_once(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    def look_slowly(*_: Any) -> Any:
        time.sleep(0.5)
        raise RefusedDocumentError("unreadable")

    monkeypatch.setattr(task, "look_in_own_process", look_slowly)
    body = json.dumps(envelope(b"text")).encode()
    requests = [
        ("POST", PATH, body, sidecar.headers("POST", PATH, body) | {"Content-Type": "application/json"})
        for _ in range(3)
    ]

    responses = sidecar.send_together(requests)

    assert sorted(response.status_code for response in responses) == [200, 200, 429]


def test_a_photo_that_takes_too_long_is_stopped(sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(process, "_COMMAND", [sys.executable, "-I", "-c", "import time; time.sleep(60)"])
    monkeypatch.setattr(task, "SECONDS_FOR_A_PHOTO", 0.5)
    started_at = time.perf_counter()

    assert check(sidecar, b"text")["result"]["problem"] == "too_slow"
    assert time.perf_counter() - started_at < 5
    # Laravel waits 10 seconds
    monkeypatch.undo()
    assert task.SECONDS_FOR_A_PHOTO == 8


@pytest.mark.parametrize("code", ["raise SystemExit(3)", "print('no json')", "print('[]')"])
def test_a_process_that_breaks_is_an_unreadable_photo(
    sidecar: Sidecar, monkeypatch: pytest.MonkeyPatch, code: str
) -> None:
    monkeypatch.setattr(process, "_COMMAND", [sys.executable, "-I", "-c", code])

    assert check(sidecar, b"text")["result"]["problem"] == "unreadable"


def test_the_process_does_not_get_the_secret(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("MATABE_AI_SECRET", SECRET)

    assert SECRET not in json.dumps(process.environment())
    assert process.environment()["OPENCV_IO_MAX_IMAGE_PIXELS"] == str(CONTRACT["max_pixels"])


def test_nothing_of_the_photo_is_in_the_log_or_the_trace(
    sidecar: Sidecar, caplog: pytest.LogCaptureFixture, capfd: pytest.CaptureFixture[str]
) -> None:
    caplog.set_level(logging.DEBUG)
    content = (FOLDER / "spot.jpg").read_bytes()
    comment = b"Zimmermann"
    content = content[:2] + b"\xff\xfe" + struct.pack(">H", len(comment) + 2) + comment + content[2:]

    answer = check(sidecar, content, ANSWERS["candidates"])
    check(sidecar, b"\xff\xd8\xff\xfeZimmermann")

    output = capfd.readouterr()
    log = caplog.text + output.out + output.err
    assert "Zimmermann" not in log + json.dumps(answer)
    for embedding in (answer["result"]["embedding"], *(photo["embedding"] for photo in ANSWERS["candidates"])):
        assert embedding[:20] not in log + json.dumps(answer["trace"])
    # Neither does a preview keep the hidden texts of the file
    assert comment not in b"".join(map(base64.b64decode, answer["result"]["previews"].values()))
    assert answer["trace"]["steps"][1]["details"] == {"disposition": "ADVISORY_ONLY", "bytes": len(content)}
