"""The signature itself, compared with vectors that openssl made. PHPUnit reads the same file."""

from typing import Any

import pytest

from conftest import read_contract
from matabe_ai.security.signing import (
    MalformedRequestError,
    SignedRequest,
    is_same_signature,
    signature_of,
    text_of_answer,
    text_of_request,
)

CONTRACT = read_contract("hmac_v1.json")
KEY = bytes.fromhex(CONTRACT["secret"])


def request_from(vector: dict[str, Any], **changes: str) -> SignedRequest:
    fields = {name: str(vector[name]) for name in ("key_id", "method", "path", "timestamp", "nonce", "clinic_id")}
    return SignedRequest(**(fields | changes))


@pytest.mark.parametrize("vector", CONTRACT["requests"], ids=lambda vector: vector["name"])
def test_a_request_has_the_signature_of_the_contract(vector: dict[str, Any]) -> None:
    text = text_of_request(request_from(vector), vector["body"].encode())

    assert text == vector["signed_text"]
    assert signature_of(text, KEY) == vector["signature"]


@pytest.mark.parametrize("vector", CONTRACT["responses"], ids=lambda vector: vector["name"])
def test_an_answer_has_the_signature_of_the_contract(vector: dict[str, Any]) -> None:
    text = text_of_answer(vector["key_id"], vector["nonce"], vector["status"], vector["body"].encode())

    assert text == vector["signed_text"]
    assert signature_of(text, KEY) == vector["signature"]


@pytest.mark.parametrize("malformed", CONTRACT["malformed_requests"], ids=lambda malformed: malformed["name"])
def test_a_malformed_value_is_refused_before_the_text_is_built(malformed: dict[str, str]) -> None:
    with pytest.raises(MalformedRequestError) as error:
        request_from(CONTRACT["requests"][0], **{malformed["field"]: malformed["value"]})

    # The value comes from outside, so the error only names the field
    assert str(error.value) == malformed["field"]


def test_signatures_are_compared_completely() -> None:
    signature = CONTRACT["requests"][0]["signature"]

    assert is_same_signature(signature, signature)
    assert not is_same_signature(signature, signature[:-1] + ("0" if signature[-1] != "0" else "1"))
    assert not is_same_signature(signature, "")
    # hmac.compare_digest raises a TypeError for text that is not ASCII
    assert not is_same_signature(signature, "é" * 64)
