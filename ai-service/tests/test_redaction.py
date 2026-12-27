"""The second layer: patterns only, because the sidecar never learns who the patient is."""

from typing import Any

import pytest

from conftest import read_contract
from matabe_ai.privacy.redaction import redact

PATTERNS = read_contract("redaction_v1.json")["patterns"]


@pytest.mark.parametrize("vector", PATTERNS, ids=lambda vector: vector["name"])
def test_a_text_is_redacted_as_the_contract_says(vector: dict[str, Any]) -> None:
    redaction = redact(vector["text"])

    assert redaction.text == vector["expected"]
    assert redaction.counts == vector["counts"]


@pytest.mark.parametrize("vector", PATTERNS, ids=lambda vector: vector["name"])
def test_redacting_twice_changes_nothing_more(vector: dict[str, Any]) -> None:
    once = redact(vector["text"]).text

    assert redact(once).text == once
    assert redact(once).counts == {}


@pytest.mark.parametrize("text", ["0" * 100_000, "09 " * 30_000, "a@" * 50_000, "+1 " * 30_000, "IR12 " * 20_000])
def test_a_hostile_text_does_not_block_the_sidecar(text: str) -> None:
    import time

    started_at = time.perf_counter()
    redact(text)

    assert time.perf_counter() - started_at < 2
