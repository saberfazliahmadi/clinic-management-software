# 0003: Personal data is removed on both sides

Status: accepted, December 2026

## Problem

A check of a prescription needs the text of the doctor, and doctors write names, phone numbers and dates into it. A service does not need them.

## Decision

- Laravel removes first, because only Laravel knows the patient: the names, numbers and address of this patient, and everything that looks like an email address, a phone number, an id, a bank account or a full date. Instead of the date of birth the service gets "adult", "child" or "unknown".
- The service checks the same patterns again before it reads the text. Both sides are tested with the same examples in `ai-service/contracts/redaction_v1.json`.
- A pattern that fails stops the request. PHP reports such a failure only with an empty result, so it is asked for.
- A drug or sentence that was changed in this way is reported as not checked. An answer that leaves this out is not used.
- The schedule check sends only times, numbers and codes.
- The logs of both sides have fixed codes, ids and durations, never a text or an error message.

## What it costs

- **A text is not anonymous after this.** Names of other people in free text, such as relatives, can not be found reliably.
- Files of guidelines, confirmed passages and photos are sent without any change. Photos go only to a private address. This is written on the pages and in the README instead of calling it scrubbed.
- A name that is also a normal word is removed everywhere, so some parts are not checked.

## Where

`app/Services/AI/Privacy/` and `ai-service/src/matabe_ai/privacy/`.
