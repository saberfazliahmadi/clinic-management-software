"""Shows that the bridge works: the text arrived unchanged, the second redaction ran and the provider answered."""

import hashlib
from collections import Counter
from typing import Literal

from matabe_ai.privacy.redaction import redact
from matabe_ai.providers.base import Question, ask
from matabe_ai.schemas.envelope import ClinicalTexts, StrictModel
from matabe_ai.tasks.base import Task, TaskContext

NAME = "connection-test"


class ConnectionTestPayload(StrictModel):
    clinical_texts: ClinicalTexts


class Reply(StrictModel):
    reply: Literal["ready"]


class ConnectionTestResult(StrictModel):
    texts_sha256: dict[str, str]
    second_layer_redactions: int
    provider_reply: Literal["ready"]


async def run(context: TaskContext, payload: ConnectionTestPayload) -> ConnectionTestResult:
    texts = payload.clinical_texts.as_dict()
    counts: Counter[str] = Counter()
    with context.trace.step("redact_again") as details:
        for text in texts.values():
            counts.update(redact(text).counts)
        details.update(sorted(counts.items()))

    # The question needs no text of the patient
    question = Question(task=NAME, instructions="This is a connection test.", text='Answer with {"reply": "ready"}.')
    reply = await ask(context.provider, question, Reply, context.trace)

    return ConnectionTestResult(
        texts_sha256={field: hashlib.sha256(text.encode()).hexdigest() for field, text in texts.items()},
        second_layer_redactions=counts.total(),
        provider_reply=reply.reply,
    )


CONNECTION_TEST = Task(
    name=NAME,
    payload=ConnectionTestPayload,
    result=ConnectionTestResult,
    run=run,
    offline_rule=lambda question: Reply(reply="ready"),
)
