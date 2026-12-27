# 0001: The AI service is a separate process and off by default

Status: accepted, December 2026

## Problem

The checks need Python packages for documents, pictures and numbers. A clinic works with the application all day, so an error, a slow answer or a missing package of a prototype must never stop a page.

## Decision

- The checks run in an own service in `ai-service/`. Laravel is the only one that talks to it, with 1 second to connect and at most 10 seconds for a task.
- There are two switches, and both are off by default. `AI_ENABLED` allows only invented texts. `AI_CLINICAL_CHECKS` also allows texts, files and photos of a clinic. A value that is not a clear yes counts as no.
- No page of a clinic asks the service while it loads. Only a click on a button starts a task, and the page AI Status asks for the state.
- The service gives advice only. It has no database and can not save a record, change an appointment or send a message.
- After a failure Laravel leaves the service alone for 30 seconds.

## What it costs

- Two programs in two languages have to be installed and updated.
- Rules that both sides need exist twice, see [0005](0005-laravel-works-every-answer-out-again.md).
- The service keeps nothing on the disk, but it is not free of state: the used one-time numbers and the search index of each clinic are in its memory. That is why it runs as one process.

## Where

`app/Services/AI/Http/AiClient.php`, `app/Services/AI/AiSettings.php`, `ai-service/src/matabe_ai/`. The demo stops the service and opens the pages of the clinic (`docker/smoke-test.sh`).
