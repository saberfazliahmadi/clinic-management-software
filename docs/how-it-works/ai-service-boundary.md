# The Signed Border Between Laravel and Python

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and every patient, number and secret on this page is invented.

**In one sentence:** Laravel removes the known personal data from a text, signs the request so that nobody can change or repeat it, and uses an answer only after it has checked the signature and worked the result out again.

*About 7 minutes. New to the topic? Start with the [plain-English version](../plain-english/ai-service-boundary.md).*

## How the pieces connect

```mermaid
flowchart TB
    subgraph before["Laravel, before the request"]
        direction LR
        task["Task class"] --> scrub["PhiScrubber"] --> sign["AiClient and<br/>RequestSigner"]
    end
    subgraph service["AI service, one process"]
        direction LR
        bridge["Bridge<br/>Middleware"] --> redact["redaction.py"] --> rules["Task in<br/>Python"]
    end
    subgraph after["Laravel, after the answer"]
        direction LR
        verify["AiClient"] --> report["Report class"] --> page["Page"]
    end
    nonces[("Memory:<br/>used nonces")]
    pause[("Cache:<br/>30 s pause")]
    before -- "signed request" --> service
    service -- "signed answer" --> after
    service -.- nonces
    after -.- pause
```

`AiClient` is the only class that talks to the service. It never throws. Its caller gets either a checked answer or one fixed reason why there is none, so a page of the clinic cannot break because of the service.

All five checks on the next pages use this border. That is why it comes first.

## What crosses the wire

Every request has five headers. These are the values of the first example in [`hmac_v1.json`](../../ai-service/contracts/hmac_v1.json), a file that the tests of both languages read. Its secret is public, so it must never be used on a server.

```http
GET /v1/status HTTP/1.1
X-Matabe-Key-Id: k1
X-Matabe-Timestamp: 1798700000
X-Matabe-Nonce: 00112233445566778899aabbccddeeff
X-Matabe-Clinic-Id: 11
X-Matabe-Signature: 462c8252590adc2310c1911691d17928251e777ab0c88b4303604134cc25a024
```

The signature is an HMAC-SHA256: a checksum that only somebody with the shared secret can calculate. It covers these eight lines:

```text
matabe-ai-request-v1               the format and its version
k1                                 which key, so that a key can be replaced
GET                                the method
/v1/status                         the address
1798700000                         the time in seconds
00112233445566778899aabbccddeeff   the nonce, a random number for one use
11                                 the clinic
e3b0c44298fc1c149afbf4c8996fb924   SHA-256 of the body (first half shown,
...                                here the body is empty)
```

A task is a POST that is signed in the same way. This is the built-in connection test with its invented patient, shortened with `...`:

```json
{
  "contract_version": "1",
  "request_id": "0b9c7a52-6f1e-4c1d-9a3e-5d2f8c4b7e10",
  "payload": {
    "clinical_texts": {
      "note": "[NAME], [PHONE], [EMAIL], ... seit [DATE:2019]. Metformin 500 mg 1-0-1. ..."
    }
  }
}
```

```js
{
  "contract_version": "1",
  "request_id": "0b9c7a52-6f1e-4c1d-9a3e-5d2f8c4b7e10",
  "task": "connection-test",
  "advisory": true,
  "result": {
    "texts_sha256": { "note": "2075e0a3..." },
    "second_layer_redactions": 0,
    "provider_reply": "ready"
  },
  "trace": {
    "steps": [
      { "name": "verify_signature", "status": "ok", "duration_ms": 0.15, "details": {} },
      ...
    ]
  }
}
```

| Field | Why it exists |
|---|---|
| `X-Matabe-Clinic-Id` | Keeps clinics apart. Laravel takes it from the signed-in account and never from the browser. The body has no such field. |
| `X-Matabe-Nonce` | Makes every request different, so that a copy can be recognized. |
| `request_id` | Has to come back unchanged. An answer to another question is refused. |
| `advisory` | Always `true`. An answer is advice and never an order to the application. |
| `second_layer_redactions` | How often the second scrubbing found something that the first one missed. Laravel expects `0` here. |
| `trace` | What the service did, as names, codes and numbers. It never holds a text of the patient. |

## Under the hood, step by step

We follow the invented note of the connection test. It starts with `Erika Musterfrau, 0912 000 0000, erika@example.com` and goes on with `Penicillin-Allergie seit 02.03.2019. Metformin 500 mg 1-0-1.`

**1. Remove personal data.** `PhiScrubber` knows the data of this patient: names, phone numbers, email, address and id numbers. It first writes every digit in the same way, because `۰۹۱۲` and `0912` are the same number. Then it replaces email and web addresses, after them the known data, and at the end everything that looks like a bank account, a date, a phone number or an id. The order matters: a date would otherwise be taken for a phone number.

The date becomes `[DATE:2019]`. The year can be important for a doctor, the exact day only helps to recognize the person. `500 mg` stays, because a number with a unit is a dose.

There is one trap in PHP. A text that is too difficult for a pattern gives `null` and no error, so the text would quietly become empty. The code checks for this, throws a `ScrubbingFailedException`, and nothing is sent.

**2. Check the format, then build the text.** The signed text puts each value on its own line. If a value could contain a line break, it could push text into the next line, and two different requests would have the same signature. So every value has to fit its pattern first. The patterns end with `\z`, because the more common `$` also accepts a line break at the end.

**3. Send it once.** Laravel waits 1 second for the connection and at most 10 seconds for a task. It follows no redirect, uses no proxy and never tries again on its own.

**4. Let the service decide who may come in.** `BridgeMiddleware` runs before anything reads the JSON. It asks in this order:

1. Is every header there exactly once and in its format?
2. Do I know this key?
3. Is the body small enough? The normal limit is 262,144 bytes. Tasks that get whole files have their own limits.
4. Is the signature right?
5. Is the time at most 60 seconds away from mine, and not from before my own start?
6. Did I see this nonce before?

Up to question 4 the sender is a stranger and gets an unsigned answer such as `401`, without a word about what was wrong. From question 5 on the sender knows the secret, so the answers are signed and more helpful. Sent a second time, the same request gets `409 {"error": "replayed"}`. After 61 seconds it gets `409 {"error": "clock_difference"}`.

These two checks need each other. A nonce is remembered only until 60 seconds after the time of its request, because later the clock refuses the copy anyway. So the memory stays small, with at most 10,000 nonces. If it is full, a new request is refused. Forgetting an old nonce to make room would allow somebody to repeat that old request.

**5. Scrub again.** `redaction.py` runs the same patterns a second time, but it never learns who the patient is. Both sides test themselves with the examples in [`redaction_v1.json`](../../ai-service/contracts/redaction_v1.json).

**6. Sign the answer, too.** The signed text of the answer contains the nonce of the request. So an old answer, also a real one, does not fit to a new question.

**7. Do not trust a correct signature too much.** It proves who sent the answer and not that the answer is right. So every task has a class in Laravel that knows what was sent and works the result out again. For this test it compares the SHA-256 of the text. For the other checks it is much more, as the next pages show. One wrong detail, and the page says that nothing was checked.

**8. Leave a broken service alone.** After no answer, a wrong signature or a `5xx` error, Laravel saves a note in its cache and asks nothing for 30 seconds. This is often called a circuit breaker. Without it, every click would wait again for a service that is not there. "Busy" is answered with `429` on purpose: the service works, so there is no pause.

## What could go wrong and what catches it

| Failure mode | How the code handles it | Honest gap or limit |
|---|---|---|
| Somebody records a request and sends it again | The nonce is known (`replayed`), later the time is too old (`clock_difference`) | The nonces are in the memory of one process, so the service cannot run with several workers |
| The service restarts and forgets all nonces | It refuses every request with a time from before its start | A request that was on its way during the restart fails |
| A clock is wrong by more than a minute | Signed `409`, nothing is checked | The page only says that the service does not accept the requests. The log of the service has the reason |
| The service is down or slow | 1 second to connect, then a pause of 30 seconds | The pause counts for all clinics of this installation, and after it one click has to wait again |
| A request comes from outside | No valid signature, no answer that helps | A signature does not encrypt. Plain `http` is only accepted for private addresses |
| A name of another person is in the text, such as a sister | Neither side can find it, because nobody knows the name | A scrubbed text is never called anonymous |
| An error in the service holds a text of the patient | The log gets only the class and the place of the error, the answer only `internal_error` | Finding a bug takes longer without the message |

## Where this lives in the code

| Layer | File | Role |
|---|---|---|
| Laravel | [`AiClient.php`](../../app/Services/AI/Http/AiClient.php) | Sends, checks the answer, pauses |
| Laravel | [`RequestSigner.php`](../../app/Services/AI/Http/RequestSigner.php) | Formats and signed texts |
| Laravel | [`AiSettings.php`](../../app/Services/AI/AiSettings.php) | Both switches, private addresses, secret |
| Laravel | [`PhiScrubber.php`](../../app/Services/AI/Privacy/PhiScrubber.php), [`IdentifierPatterns.php`](../../app/Services/AI/Privacy/IdentifierPatterns.php) | First scrubbing |
| Laravel | [`AiResult.php`](../../app/Services/AI/Results/AiResult.php) | A checked answer or one reason |
| Python | [`middleware.py`](../../ai-service/src/matabe_ai/security/middleware.py) | The six questions, signed answers |
| Python | [`signing.py`](../../ai-service/src/matabe_ai/security/signing.py), [`nonces.py`](../../ai-service/src/matabe_ai/security/nonces.py) | The same signed text, used nonces |
| Python | [`redaction.py`](../../ai-service/src/matabe_ai/privacy/redaction.py), [`safe_log.py`](../../ai-service/src/matabe_ai/privacy/safe_log.py) | Second scrubbing, log with codes only |
| Both | [`hmac_v1.json`](../../ai-service/contracts/hmac_v1.json), [`redaction_v1.json`](../../ai-service/contracts/redaction_v1.json) | Examples that both test suites read |
| Tests | [`AiServiceTest.php`](../../tests/Feature/AiServiceTest.php), [`test_bridge_security.py`](../../ai-service/tests/test_bridge_security.py), [`AiServiceBridgeTest.php`](../../tests/Bridge/AiServiceBridgeTest.php) | Each side alone, then Laravel with the real service |
| Reasons | [0001](../adr/0001-separate-service-that-is-off-by-default.md), [0002](../adr/0002-signed-requests-in-the-private-network.md), [0003](../adr/0003-personal-data-is-removed-on-both-sides.md), [0004](../adr/0004-rules-decide-and-a-model-can-only-be-stricter.md), [0005](../adr/0005-laravel-works-every-answer-out-again.md) | Why it was built like this and what it costs |

---

[← Plain-English version](../plain-english/ai-service-boundary.md) · [All deep-dives](README.md) · [Next deep-dive: medication check →](medication-check.md) · [Main README](../../README.md#ai-service)
