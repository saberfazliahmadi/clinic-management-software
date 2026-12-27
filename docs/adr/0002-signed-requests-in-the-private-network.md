# 0002: Requests and answers are signed, also inside the private network

Status: accepted, December 2026

## Problem

Several clinics use one installation, and the service keeps a search index for each of them. A private network alone does not show who sent a request, for which clinic it is, or if somebody sent it a second time.

## Decision

- Each request has an HMAC-SHA256 over the key id, the method, the path, the time, a one-time number, the clinic id and the SHA-256 of the body.
- The clinic id comes from the signed-in account in Laravel, never from the browser.
- A request is valid for 60 seconds and once. The service also refuses everything from before its own start, because it does not know the one-time numbers of that time any more.
- The format of every value is checked before the signed text is built, so that no value can hold a line break and move text into the next field.
- Answers are signed too, together with the one-time number of the request. Laravel does not use an answer without a valid signature.
- There is no default secret. The service does not start without one of at least 64 hexadecimal digits.

## What it costs

- The clocks of both sides may differ by one minute at most.
- One process only, because the one-time numbers are in its memory.
- A signature does not encrypt. Plain `http` is accepted only for this computer and private networks.

## Where

`app/Services/AI/Http/RequestSigner.php` and `ai-service/src/matabe_ai/security/`. Both test suites read the same examples in `ai-service/contracts/hmac_v1.json`.
