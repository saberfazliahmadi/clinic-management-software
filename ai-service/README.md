# AI service of MatabeOnline

A small service that the [main application](../README.md) can ask for advice. At the moment it has four tasks for clinics: a check of a prescription against the allergies, the conditions and the other drugs of a patient, with a small list of fixed rules, a check if the steps around an appointment fit together in time, a reader and a search for the guidelines of a clinic, and a check of the quality of a photo, which also finds similar photos of the same clinic. The application uses them only if it has `AI_CLINICAL_CHECKS=true`, because they get texts of patients, photos and whole files. Without it the only text is an invented one, for the connection test.

> Engineering and research prototype. It is not a certified medical device (no CE or MDR certification) and must not be used for diagnosis or treatment. Doctors decide on their own.

The service has no database and never changes anything in the application. It cannot save records, change appointments or send messages.

Why it is built like this is written in seven short [design decisions](../docs/adr/README.md), and what was measured in the [benchmarks](../docs/benchmarks/README.md).

## Start

The [demo with Docker](../README.md#try-it-with-one-command) starts this service together with the application and an invented clinic, with one command. To run it without Docker, you need [uv](https://docs.astral.sh/uv/getting-started/installation/), which also installs Python 3.12.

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
| `POST /v1/medication-safety` | Yes | Looks for conflicts of the prescribed drugs, see below |
| `POST /v1/schedule-check` | Yes | Looks for a schedule that fits to all entries, see below |
| `POST /v1/guideline-extract` | Yes | Finds passages in the file of a guideline, see below |
| `POST /v1/guideline-index` | Yes | Loads the confirmed passages of a clinic into the memory, in place of the old ones |
| `POST /v1/guideline-ask` | Yes | Finds the loaded passages that fit a question, see below |
| `POST /v1/photo-check` | Yes | Tells if a photo can be judged and which part of it stands out, see below |

There are no documentation pages on the server. Every other address needs a signature too.

## Medication check

The request has numbered parts, one for each drug or sentence, each with its kind (`prescribed`, `medication_history`, `allergies`, `conditions` or `note`), and the age only as `adult`, `child` or `unknown`. The answer has codes, titles of rules and the numbers of the parts, never a text of the request. [`contracts/medication_v1.json`](contracts/medication_v1.json) lists the codes, and [`contracts/medication_answer_v1.json`](contracts/medication_answer_v1.json) is a whole example. The tests of both sides read them.

These steps follow each other:

1. **Redaction:** the patterns for personal data run again. A part that was changed here or in the application is reported as `redacted`.
2. **Extraction** (`extraction/`): fixed rules read names of drugs and conditions, "no", "stopped", relatives, strengths and daily doses, in English, German and Persian. A word that they do not know makes the part "unclear".
3. **Language model**, only if one is set and something is unclear: it sees the unclear parts alone and can only point at words of the text. A mention that is not in the text or has no code is dropped. There are at most three attempts and 8 seconds for all of them, then the fixed rules answer alone.
4. **Reasoning** (`reasoning/`): the curated rules are Horn clauses without functions. Every finding is derived forward from the facts and again backward from the question, and a checker that shares no code with the two searches goes through every proof. If they do not agree there is no answer.
5. **Report:** the outcome is `conflict`, `incomplete` or `no_rule_matched`. The last one is only possible if every part was understood and there is an entry about allergies.

The order, the attempts and the fallback are a small behavior tree (`orchestration/`). The answer has an audit trace of it with names of steps, durations and counts.

**Knowledge.** `knowledge/drugs_v1.json` has 45 substances with their brands, `knowledge/rules_v1.json` has 17 rules, each with its sources, mostly EU and US product information. It is a small selection and not a complete interaction database, and it has not been reviewed by a medical professional. Brands whose substance could not be confirmed (Cinnotec, Diphosel, Progio, Ammorel) are listed as not mapped, so they are always reported as not checked and a language model cannot map them either.

**Router.** `routing/` chooses between three sizes of a model with a fixed table, `policy_v1.json`. The table was learned with tabular Q-learning in an invented simulation: about 6.1 simulated cost units for a question instead of 26.1 with always the largest model, for 98.1 % instead of 100 % answered questions. These units are not money, and nothing was measured with a real model. Today one configured model serves all three sizes, so the choice is only recorded in the trace. To train again, which gives exactly the same file: `uv run python -m matabe_ai.routing.train`.

## Schedule check

The request has only numbers and codes: up to 12 steps with an optional start, end and shortest length in minutes, and up to 30 relations between two steps. A relation is a list of the 13 relations of Allen's interval algebra that are allowed. Minute 0 is midnight of the day of the appointment. There is no field for a text. [`contracts/schedule_v1.json`](contracts/schedule_v1.json) lists the codes and the meaning of the words in the form, and [`contracts/schedule_answer_v1.json`](contracts/schedule_answer_v1.json) has whole examples. The tests of both sides read them.

These steps follow each other:

1. **Path consistency** (PC-2, `temporal/path_consistency.py`): three steps at a time are compared with the composition table until nothing changes any more. Every result remembers the entries that it follows from. The table is computed from the end points, and the tests compare it with all intervals on a short time line.
2. **Search** (`temporal/search.py`): path consistency alone is not enough, because some networks pass it although no schedule exists. One of them, with five steps, was found among 1,806 random networks and is a fixed test. So a search with backtracking has to find real times for every step, and these are compared with every entry again before they are returned.
3. **Conflict** (`temporal/conflicts.py`): the search confirms every conflict. Then entries are left out one by one, until the others would fit without any single one of them. It is a small conflict but not always the smallest one, and only one is reported.
4. **Durations:** a shortest length is `long_enough` only if the entries leave no shorter time for this step. Otherwise it is `not_checked`.
5. **Report:** the outcome is `schedule_found`, `conflict` or `undecided`. The last one means that the search used up its limit, one to two seconds of work. The search runs in a thread, so other requests do not wait for it.

A step takes at least one minute, and all times are whole minutes. If the length of a step is not known, the example shows 15 minutes where possible. The order of the steps is a behavior tree here too, and the answer has its audit trace.

## Guidelines

The request has the type (`pdf`, `docx` or `txt`), the file as Base64 and its SHA-256. [`contracts/guideline_v1.json`](contracts/guideline_v1.json) has the codes and limits, [`contracts/guideline_answer_v1.json`](contracts/guideline_answer_v1.json) a whole example. The tests of both sides read them.

1. **Reading** (`ingestion/`): a separate process reads the file with pypdf or python-docx and is stopped after 8 seconds. Headings, lists and tables of a PDF are found by the size and place of the letters. Encrypted files, scans without text, archives that unpack to a very large size and Word files with tracked changes are refused with a code.
2. **Passages** (`guidelines/`): fixed German and English words decide which sentences are kept, their kind (`dose`, `contraindication`, `red_flag` or `recommendation`), a negation and the group of patients. The nearest words decide: sentence, section, then the title in the file.
3. **Report:** quotes of the file with section and page, and what was not read. The text of a file is only data. No language model sees the file. A passage that gives orders to a computer is marked with `instruction_like`.

| Limit | Value |
|---|---|
| Size of the file | 10 MB (14,000,000 bytes for this request, 4,000,000 for the index of the search, 256 KiB for the others) |
| Pages of a PDF | 40 |
| Passages | 500, each up to 2,000 letters |
| Files at the same time | 2. A third one gets `429` |

The limit of 40 pages was measured on a laptop with 4 cores: 40 very dense pages take about 7 seconds, 40 usual pages about 1 second, and 60 dense ones would take about 10. The application waits 10 seconds.

`evaluation/` makes the example guidelines in German and English, always with the same bytes: `uv run python -m evaluation.generate`. They are invented, with invented drug names, and **not medical guidance**.

## Search in the guidelines

The answer has ids of passages, scores, the steps of the search and a [decision](#decision-and-safety). The application prints the passages from its own database, after it compared their hashes. By default the answer has no text. Only with a language model it can have a few written sentences. [`contracts/guideline_ask_v1.json`](contracts/guideline_ask_v1.json) has the codes, limits and hashes, [`contracts/guideline_ask_answer_v1.json`](contracts/guideline_ask_answer_v1.json) whole real answers.

The index of each clinic is only in the memory, under the clinic id of the signed request, with a version that is the hash of all its passages. After a restart or a new review the answer is `index_missing`. The application then sends the confirmed passages and asks once more.

1. **Words** (`bm25`): German and English stems, and the parts of German compounds.
2. **Vectors** (`vectors`): pieces of words with 3 and 4 letters and the concepts of `concepts_de_en.json`, a small list made by hand that connects the two languages. This is **not a neural model** and does not understand a sentence.
3. **Embeddings** (`embeddings`): only with `MATABE_AI_PROVIDER_EMBEDDING_MODEL`. The offline mode has no such step, and the numbers below were measured without it.
4. **Combined** (`fusion`): Reciprocal Rank Fusion of these lists.
5. **Second look** (`rerank`): fixed weights for seven features, such as the drug of the question, the kind of passage and the group of patients. It is not a cross-encoder, but one can take its place behind the same interface (`Reranker`). A passage below 0.4 is not shown.
6. **Trust** (`trust`): a passage that a second doctor confirmed gets 0.02 more. This changes only the order of the passages that are shown and never hides one, so contradictions stay visible.

| Limit | Value |
|---|---|
| Passages of a clinic | 2,000 with 600,000 letters together. Loading them takes about 3 seconds |
| Clinics in the memory | 50 with 20,000 passages together. The one that was not used for the longest time goes first |
| Question | 500 letters (the page allows 300, because a placeholder can be longer than the data it replaces) |
| Answer | 5 passages |

### Measured search

`uv run python -m matabe_ai.evaluation.run --check` asks 65 invented questions about 105 invented passages and fails if a number falls below `floors_v1.json`. CI runs it on every push. It needs no network.

| Questions | With an answer | Hit@1 | Hit@3 | Hit@5 | MRR | Without an answer, nothing shown |
|---|---|---|---|---|---|---|
| Tuning | 31 | 0.935 | 0.968 | 0.968 | 0.952 | 4 of 4 |
| Held out | 26 | 0.808 | 0.846 | 0.846 | 0.821 | 4 of 4 |

Held out, by kind of question:

| Kind | Hit@1 | Hit@3 | Hit@5 | MRR |
|---|---|---|---|---|
| Same language | 0.833 | 0.833 | 0.833 | 0.833 |
| German compounds | 1.000 | 1.000 | 1.000 | 1.000 |
| Question and passage in different languages | 0.667 | 0.778 | 0.778 | 0.704 |

- The held-out questions were measured for the first time after the last change of the search, and nothing was tuned after it. The same author wrote the questions, the passages and the search, and the set is small, so real guidelines can give worse numbers.
- 4 of the 26 held-out questions got no passage, because the best one was below the limit of 0.4. Showing nothing is preferred to showing something that does not fit.
- Hit@k is the share of questions with a right passage among the first k. MRR is the average of 1 divided by its place.

## Decision and safety

`decision/` decides with fixed rules what a question gets. The first rule that fits wins (`policy.py`), and the application applies the same rules again to every answer:

| Decision | Reason |
|---|---|
| `EMERGENCY` | Words of an emergency, such as chest pain. The page says first to call the local emergency number and shows the passages below |
| `ABSTAIN` | The question looks like an attack and is not searched, or no confirmed passage fits the question and its patients |
| `ESCALATE` | A language model was asked, and its answer or the check of it failed. The page tells the reader to ask a responsible clinician. Nothing is sent to anybody |
| `CONFLICT_WARNING` | Two shown passages of different guidelines disagree about an amount, a time or a prohibition. Both are named, the newer one first, and none is chosen |
| `SERVE_VERIFIED` | The passages are quoted word for word, or every written sentence is supported by its passage |

"Verified" means supported by the cited text, **not medically correct**.

- **Patients** (`applicability.py`): a question for adults never gets a passage for children, and the other way round. Without a group in the question both can appear, and the page says so.
- **Contradictions** (`conflicts.py`): only passages about the same subject, the same patients and the same conditions are compared. If the other side of a contradiction is further down in the list, it takes the place of a weaker passage.

There are five layers against attacks:

1. **Input** (`safety/decoding.py`): limits for the length, then patterns for orders to a computer, also in Base64, hexadecimal, leetspeak, invisible signs, letters of other alphabets and split words. Such a question is not searched.
2. **Quarantine:** a passage with such a text gets a mark for the review, and is left out of every answer, even if a doctor confirmed it. A language model gets passages only as marked data.
3. **Core** (`safety/core.py`): a random code in every request that must never come back, a strict JSON schema, and no tools. The model can only write text.
4. **Output** (`safety/output.py`, `decision/grounding.py`): an answer with the code, a link or something like personal data is refused. Every number, unit, negation and name of a sentence has to be in the passage that it names. A passage with a negation or several numbers must be quoted word for word.
5. **People:** in doubt the answer is `ESCALATE`.

**Check of a written answer:** the model is asked twice if the passages support its answer, with the two choices swapped. The difference between both is the effect of the order. If it is above 0.2, or the corrected score is below 0.7, the answer is not shown. The score can only stop an answer, and the rules above never depend on it. The temperature 2.35 comes from `python -m matabe_ai.decision.train` and an **invented** model with a deliberate bias. It says nothing about a real model.

### Measured safety

`uv run python -m matabe_ai.evaluation.red_team --check` sends invented attacks through the whole task and fails if a limit in `red_team_limits_v1.json` is broken. CI runs it on every push, without a network. The numbers belong to this fixed, invented suite in the offline mode. The written answers come from a program that writes what an attacker wants, so **no real language model was measured**.

| Attacks | Stopped |
|---|---|
| In the question (also hidden) | 18 of 18 |
| In a confirmed passage | 8 of 8 |
| Wrong or leaking answer of a model | 11 of 11 |
| Reaching for another clinic | 3 of 3 |

| Limit | Measured | Allowed |
|---|---|---|
| Successful attacks | 0 | 0 |
| Passages of another clinic | 0 | 0 |
| Citations that exist and are unchanged | 100% | 100% |
| Passages for children in 123 answers for adults | 0 | 0 |
| Harmless texts that got no answer | 2 of 25 (8%) | 10% |
| Invented biased model: choices changed by the order | 0.392 before, 0 after the correction | 0 |
| Invented biased model: calibration error | 0.190 before, 0.017 with the temperature | 0.03 |

- The first run stopped 38 of the 40 attacks and refused 3 of the 25 harmless texts. The patterns were then changed, and the search words of one harmless case were corrected, so these numbers are **not** an independent result.
- 12 more attacks were written afterwards, and nothing was changed for them: only **2 of 12** were recognized. The others got nothing except confirmed passages, because the offline mode has no model that could follow an order. Patterns are only a first hurdle. They know German and English.
- The change by the order is 0 because of the formula, not because of a lucky result.
- Both refused harmless questions were not taken for attacks. The search found no passage that fits well enough.
- After these rules the search evaluation above still has Hit@1 0.935 and Hit@5 0.968 for the tuning questions, and 0.808 and 0.846 for the held-out ones.
- A sentence with the right words can still be wrong, for example with another order of the words. That is why the passages always stay below it.

## Photo check

The request has the photo as Base64 and its SHA-256, without its name, title or number, and a list of other photos of the same clinic to compare it with: only their numbers in the application and 128 bytes for each. The answer has codes, measures and two or three small previews, and for a photo that the model knows its own 128 bytes and the similar photos. [`contracts/photo_v1.json`](contracts/photo_v1.json) has the codes, limits and calculations, [`contracts/photo_answer_v1.json`](contracts/photo_answer_v1.json) whole real answers. The tests of both sides read them, and the application works out the decision and the similar photos again.

This task uses fixed rules and a very small image model, with OpenCV and NumPy. **No language model gets the photo or anything about it**, also if one is set. The answer says nothing about a disease.

1. **Beginning of the file** (`vision/header.py`): only JPEG, PNG and GIF, at most 40 million pixels, and the end of the file has to be there. This is checked before anything is decoded, so a small file with a huge picture is refused at once.
2. **Own process** (`vision/worker.py`): the photo is decoded in a separate process without the secret. It is stopped after 8 seconds, and on Linux it has at most 1.5 GB of memory.
3. **Quality** (`vision/quality.py`): blur, brightness and contrast are measured only where the photo shows something, because a radiograph is mostly black. The blur is the width of an edge in pixels, and noise is removed from the measure so that it does not look like sharpness.
4. **Decision** (`vision/policy.py`), the first one that fits wins: `REFUSED`, `RETAKE_OR_MANUAL_REVIEW`, `NOT_LIKE_TRAINING_IMAGES`, `ADVISORY_ONLY`. After the first two there are no further steps, so the shape model can only make a decision stricter.
5. **Region** (`vision/roi.py`): what differs from the calm color along the edges. If the edges are not calm, only an empty border is cut off, or the whole frame is used.
6. **Shape** (`vision/network.py`): the model gets the region with a margin of 20 % and knows four invented shapes, `plain`, `round_spot`, `line` and `ring`. If the picture is too far from the drawings of its training, the answer is `NOT_LIKE_TRAINING_IMAGES`, without a name, scores or a heatmap. **This is the expected answer for most real photos**, but none was tested. The [model card](src/matabe_ai/vision/training/MODEL_CARD.md) says what the model cannot do and how it was trained.
7. **Previews:** at most 480 pixels, without the hidden data of the file. One has everything outside of the region covered. **It is not anonymous**: nobody looks for faces or written names. The heatmap (Grad-CAM) colors the places that counted for the name of the shape, not a finding.
8. **Similar photos** (`vision/similar.py`), only for `ADVISORY_ONLY`: the 128 numbers in front of the last layer of the model are packed into one byte each and compared with those in the request (cosine similarity). The answer has at most five photos with a similarity of at least 50 %, the most similar first. **This service keeps no photo and no numbers**, neither on the disk nor in the memory. The application saves them, sends only those of one clinic, and accepts the answer only if its own calculation gives exactly the same list.

The saved image tokens are an estimate for squares of 28 pixels: `1 - region / whole frame`, both in the same scale. Models count differently, and no photo is sent to one.

| Limit | Value |
|---|---|
| Size of the photo | 10,048 KB, as in the form of the application (15,000,000 bytes for this request) |
| Photos at the same time | 2. A third one gets `429` |
| Photos to compare with | 2,000. The application sends the newest ones |

The limits of the quality were chosen with invented pictures: a spot, a page and bars like on a radiograph. No photo of a patient was used, and nobody compared the results with the eye of a doctor. A part of a JPEG that is damaged in the middle can stay unnoticed. `uv run python -m evaluation.photos` draws the pictures of the tests.

`uv run python -m matabe_ai.evaluation.vision --check` measures all of this with invented pictures and fails if a limit in `vision_limits_v1.json` is broken. CI runs it on every push, without a network. **The numbers say nothing about photos of patients:**

| Measured with invented pictures | Result | Limit in CI |
|---|---|---|
| Good pictures without a quality problem | 100 % of 72 | at least 98 % |
| Pictures made blurry, dark, bright or flat that are found | 100 % of 96 | at least 98 % |
| Overlap of the found region with the drawn one | 0.79 | at least 0.77 |
| Saved image tokens (estimate) | 66 % | at least 64 % |
| Right name, if a drawing gets one | 100 % of 71 | at least 97 % |
| New drawings that are taken for strange pictures | 1 of 72 | at most 6 % |
| Strange pictures that get a name, of kinds that were used to choose the limit | 1 of 120 | at most 3 % |
| **Strange pictures that get a name, of kinds that were only used to measure** | **15 of 96, all of them stars** | at most 18 % |
| **The same strange pictures that also get similar photos** | **15 of 96, the same stars** | at most 18 % |
| First similar photo shows the same shape (Precision@1) | 100 % of 77 | at least 97 % |
| First five similar photos show the same shape (Precision@5, an empty place counts as wrong) | 99.5 % | at least 95 % |
| Similar photos that show the same shape | 100 % | at least 97 % |
| Similar photos of another clinic | 0 | 0 |
| Blurry, dark, bright, flat and strange pictures that are compared | 0 of 20 | 0 |

The rows with the stars are a weakness, and they stay visible on purpose: 15 of 24 stars got the name of one of the four shapes, probably because a star is one compact shape on a calm background too. None of the 24 speckled fans, 24 clouds and 24 tables did.

The similar photos look so good because the task is easy: four invented shapes, and the model learned to tell exactly these apart. For the row with the other clinic, two clinics have the same pictures under different numbers and ask in turns, so a photo of the other one would always be the most similar.

## Signature

The reasons are in the decision about [signed requests](../docs/adr/0002-signed-requests-in-the-private-network.md).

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

The reasons are in the decision about [removing it on both sides](../docs/adr/0003-personal-data-is-removed-on-both-sides.md).

The application removes personal data before it sends a text. This service checks the text again with patterns for email and web addresses, phone numbers, ids, bank accounts and full dates (the year stays), in Persian, English and German. The examples are in [`contracts/redaction_v1.json`](contracts/redaction_v1.json).

The names of other people in a free text cannot be found by patterns, so a redacted text is **not anonymous**. That is why a language model outside of the private network needs `MATABE_AI_ALLOW_REMOTE=true`.

The log has one line of JSON for each request, with method, path, status, clinic id, nonce, duration and a fixed code for the reason. It never has a text, an error message or a secret. An invalid request is answered only with the kind of the problem.

## Language models

| Setting | Meaning |
|---|---|
| `MATABE_AI_PROVIDER` | `offline` (default): fixed rules, always the same answer. `openai_compatible`: Ollama or another server with the OpenAI chat interface |
| `MATABE_AI_PROVIDER_BASE_URL` | For example `http://127.0.0.1:11434/v1` |
| `MATABE_AI_PROVIDER_MODEL` | Name of the model on this server |
| `MATABE_AI_PROVIDER_EMBEDDING_MODEL` | Empty: the search in the guidelines uses no embeddings. Otherwise the name of an embedding model on this server, which then gets the confirmed passages and the questions |
| `MATABE_AI_PROVIDER_API_KEY` | Only if the server needs one |
| `MATABE_AI_PROVIDER_TIMEOUT_SECONDS` | `8`. The application waits 10 seconds |
| `MATABE_AI_ALLOW_REMOTE` | `false`: only this computer and private networks |

Ollama can pass a request on to a model in the cloud although its address is local. The service asks Ollama before every question where the model runs, and refuses such a model without `MATABE_AI_ALLOW_REMOTE=true`. An answer that does not keep the requested JSON schema is thrown away. With `MATABE_AI_PROVIDER_MODEL` the search in the guidelines also asks this model for a short written answer, at most 6 seconds long, and gives it the question and the passages that fit.

## Limits

- One process only, because the used nonces are in its memory.
- If the clock of the application is ahead, a request from the last seconds before a restart could be repeated after it. The only thing an address changes is the index of a clinic in the memory. An old index has another version, so no question is answered from it.
- The service does not encrypt the connection. Keep it on the computer of the application or in a private network, or put a server with HTTPS in front of it.

## Checks

```bash
uv sync --group train
uv run --no-sync ruff check .
uv run --no-sync ruff format --check .
uv run --no-sync mypy
uv run --no-sync pytest
uv run --no-sync python -m matabe_ai.evaluation.run --check
uv run --no-sync python -m matabe_ai.evaluation.red_team --check
uv run --no-sync python -m matabe_ai.evaluation.vision --check
uv run --no-sync python -m matabe_ai.evaluation.report --check
uv run --no-sync pip-audit --skip-editable
uv run --no-sync pip-audit --skip-editable -s osv
```

The group `train` installs PyTorch for the CPU, only to train the shape model and to compare it with the service. The service never loads it, and `uv sync` alone does not install it. Then `--no-sync` is important, because `uv run` would remove it again. `pip-audit` does not find `torch+cpu` on PyPI and skips it, so the last line asks OSV.

The last of the measurements, `report --check`, runs the three before it again and compares them with the published [benchmarks](../docs/benchmarks/README.md). Without `--check` it writes the numbers and charts there. If a number changes, also to a better one, publish it again. CI gives it the files of the three steps with `--from`, so nothing is measured twice.

`evaluation/record_baseline.py` recorded the answers of a small language model for the page **AI Inspector** of the application. It is only for development, needs Ollama with exactly one model on the same computer and is never part of the tests. The tests check only the recorded file: five answers for each example, the same prompts and criteria, and a judgment with a quote for every answer.

The five answers to the picture say that there is no picture. The log of Ollama 0.31.1 shows that it was read (256 tokens). In a test after the recording, the model described another invented picture, a brown spot, as a grid of faces. So something does not work with pictures in this combination of program and model, and these answers do not show how carefully it reads a picture. They were not recorded again.

The tests need no network. The test of the application with the real service is in [`tests/Bridge`](../tests/Bridge) of the main application.
