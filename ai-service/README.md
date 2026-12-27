# AI service of MatabeOnline

A small service that the [main application](../README.md) can ask for advice. **At the moment it is a connection bridge only, there are no clinical AI features yet**, and the application sends it only an invented text.

> Engineering and research prototype. It is not a certified medical device (no CE or MDR certification) and must not be used for diagnosis or treatment. Doctors decide on their own.

The service has no database and never changes anything in the application. It cannot save records, change appointments or send messages.

## Start

You need [uv](https://docs.astral.sh/uv/getting-started/installation/), which also installs Python 3.12.

```bash
cp .env.example .env      # set MATABE_AI_SECRET, for example from: openssl rand -hex 32
uv sync
uv run matabe-ai
```

The service listens on `http://127.0.0.1:8100` and does not start without a secret of at least 64 hexadecimal digits. The application needs the same secret in `AI_SERVICE_SECRET`.

## Addresses

| Address | Signature | Purpose |
|---|---|---|
| `GET /healthz` | No | Says only that the process runs |
| `GET /v1/status` | Yes | Version, provider, language model and tasks |
| `POST /v1/connection-test` | Yes | Checks the whole way from the application to the provider |

There are no documentation pages on the server. Every other address needs a signature too.

## Signature

Each request has five headers: `X-Matabe-Key-Id`, `X-Matabe-Timestamp` (whole seconds), `X-Matabe-Nonce` (32 hexadecimal digits), `X-Matabe-Clinic-Id` and `X-Matabe-Signature`. The signature is an HMAC-SHA256 over these lines, joined with `\n`:

```text
matabe-ai-request-v1
<key id>
<method>
<path>
<timestamp>
<nonce>
<clinic id>
<SHA-256 of the body, hexadecimal>
```

- The format of each value is checked before the text is built, so no value can hold a line break.
- A request is valid for 60 seconds and only once. Requests from before the start of the service are refused, because their nonces are not known any more.
- A request without a valid signature gets `401` and no reason. The log has the reason.
- Answers are signed too, together with the nonce of the request.
- To change the secret without a break, set the old one as `MATABE_AI_PREVIOUS_SECRET` and `MATABE_AI_PREVIOUS_KEY_ID`, change the application, then remove it.

[`contracts/hmac_v1.json`](contracts/hmac_v1.json) holds examples that were made with `openssl`. The tests of the application and of the service read the same file.

## Personal data

The application removes personal data before it sends a text. This service checks the text again with patterns for email and web addresses, phone numbers, ids, bank accounts and full dates (the year stays), in Persian, English and German. The examples are in [`contracts/redaction_v1.json`](contracts/redaction_v1.json).

Patterns cannot find the names of other people in a free text, so a redacted text is **not anonymous**. That is why a language model outside of the private network needs `MATABE_AI_ALLOW_REMOTE=true`.

The log has one line of JSON for each request, with method, path, status, clinic id, nonce, duration and a fixed code for the reason. It never has a text, an error message or a secret. An invalid request is answered only with the kind of the problem.

## Language models

| Setting | Meaning |
|---|---|
| `MATABE_AI_PROVIDER` | `offline` (default): fixed rules, always the same answer. `openai_compatible`: Ollama or another server with the OpenAI chat interface |
| `MATABE_AI_PROVIDER_BASE_URL` | For example `http://127.0.0.1:11434/v1` |
| `MATABE_AI_PROVIDER_MODEL` | Name of the model on this server |
| `MATABE_AI_PROVIDER_API_KEY` | Only if the server needs one |
| `MATABE_AI_PROVIDER_TIMEOUT_SECONDS` | `8`. The application waits 10 seconds |
| `MATABE_AI_ALLOW_REMOTE` | `false`: only this computer and private networks |

Ollama can pass a request on to a model in the cloud although its address is local. The service asks Ollama before every question where the model runs, and refuses such a model without `MATABE_AI_ALLOW_REMOTE=true`. An answer that does not keep the requested JSON schema is thrown away.

## Limits

- One process only, because the used nonces are in its memory.
- If the clock of the application is ahead, a request from the last seconds before a restart could be repeated after it. The two addresses change nothing, so this has no effect.
- The service does not encrypt the connection. Keep it on the computer of the application or in a private network, or put a server with HTTPS in front of it.

## Checks

```bash
uv run ruff check .
uv run ruff format --check .
uv run mypy
uv run pytest
uv run pip-audit --skip-editable
```

The tests need no network. The test of the application with the real service is in [`tests/Bridge`](../tests/Bridge) of the main application.
