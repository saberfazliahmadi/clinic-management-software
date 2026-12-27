"""The signature of requests and answers. contracts/hmac_v1.json holds examples that Laravel checks too."""

import hashlib
import hmac
import re
from dataclasses import dataclass, fields

REQUEST_CONTEXT = "matabe-ai-request-v1"
ANSWER_CONTEXT = "matabe-ai-response-v1"

PATH_PATTERN = r"/v1(?:/[a-z0-9]+(?:-[a-z0-9]+)*)+"
NONCE_PATTERN = r"[0-9a-f]{32}"

# The values are joined with line breaks, so a value with a line break could move text from one field to the next.
# "fullmatch" is needed: "$" would accept a line break at the end
_FORMATS = {
    "key_id": re.compile(r"[A-Za-z0-9_-]{1,32}"),
    "method": re.compile(r"[A-Z]{3,7}"),
    "path": re.compile(PATH_PATTERN),
    "timestamp": re.compile(r"[1-9][0-9]{9}"),
    "nonce": re.compile(NONCE_PATTERN),
    "clinic_id": re.compile(r"[1-9][0-9]{0,18}"),
}


class MalformedRequestError(ValueError):
    """Names only the field, because the value comes from outside."""


@dataclass(frozen=True)
class SignedRequest:
    key_id: str
    method: str
    path: str
    timestamp: str
    nonce: str
    clinic_id: str

    def __post_init__(self) -> None:
        for field in fields(self):
            if not _FORMATS[field.name].fullmatch(getattr(self, field.name)):
                raise MalformedRequestError(field.name)


def text_of_request(request: SignedRequest, body: bytes) -> str:
    return "\n".join(
        [
            REQUEST_CONTEXT,
            request.key_id,
            request.method,
            request.path,
            request.timestamp,
            request.nonce,
            request.clinic_id,
            hashlib.sha256(body).hexdigest(),
        ]
    )


def text_of_answer(key_id: str, nonce: str, status: int, body: bytes) -> str:
    """With the nonce of the request, so that an old answer does not fit a new request."""
    return "\n".join([ANSWER_CONTEXT, key_id, nonce, str(status), hashlib.sha256(body).hexdigest()])


def signature_of(text: str, key: bytes) -> str:
    return hmac.new(key, text.encode(), hashlib.sha256).hexdigest()


def is_same_signature(expected: str, received: str) -> bool:
    # As bytes, because compare_digest accepts text only in ASCII
    return hmac.compare_digest(expected.encode(), received.encode())
