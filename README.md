# MatabeOnline Clinic Management Software

[![CI](https://github.com/saberfazliahmadi/clinic-management-software/actions/workflows/ci.yml/badge.svg)](https://github.com/saberfazliahmadi/clinic-management-software/actions/workflows/ci.yml)

MatabeOnline is a web application for the daily work of a medical clinic: patients, appointments, payments and patient visit records. It is built with Laravel 13, and several clinics can use one installation without seeing each other's data. An optional service in Python checks prescriptions, times, clinic guidelines and photos. Fixed rules decide what a doctor sees of it, and every page works without it.

> **The AI checks are an engineering and research prototype and off by default.** The rules were not reviewed by a medical professional, and the application is **not a certified medical device** (no CE or MDR certification). All numbers about them were measured with invented cases.

<p align="center">
  <img src="docs/images/flows/matabeonline-overview-flow.gif" width="100%" alt="Animated overview of MatabeOnline. On the left the Laravel 13 application with separate clinics, patients, health records, payments and an activity log that holds only ids; it runs completely without the AI service. In the middle the private boundary: two switches that are off by default, removal of personal data from texts, a signature with HMAC-SHA256, and a second check of every answer. On the right the FastAPI service that works offline: medication rules (example: contraindicated, while a small language model alone met the criterion in 0 of 5 answers), a schedule solver, a search in German and English guidelines that a doctor confirmed (40 of 40 fixed attacks stopped, but only 2 of 12 in new words), and a photo check with a small image model in NumPy. Below: docker compose up --build, 3,517 tests in 4 CI jobs, 7 design decisions and benchmarks in CI. The AI checks are a research prototype and not a certified medical device." />
</p>

## Try It with One Command

You only need Docker with Compose:

```bash
git clone https://github.com/saberfazliahmadi/clinic-management-software.git
cd clinic-management-software
docker compose up --build
```

<p align="center">
  <img src="docs/images/inspector-medication.png" width="100%" alt="The AI Inspector: on the left the fixed rules find that fampridine does not fit to epilepsy, on the right the recorded answer of a small language model without these rules" />
</p>

Open <http://localhost:8080> and sign in with one of these accounts. The password is always `demo-only-password`.

| Email | Role | Can do |
|---|---|---|
| `user@example.com` | User | Work with patients, appointments and payments, use the schedule check |
| `admin@example.com` | Admin | Also: write health records, use the medication check, the photo check and the guidelines |
| `owner@example.com` | Owner of the clinic | Also: open the AI Inspector and the activity log, add staff |

Three things to try:

1. **AI Inspector** in the menu at the top right, as the owner: five invented examples, checked at that moment, next to the recorded answers of a language model without the rules. The Engineer View has every step.
2. Open the health record of Mila Sample, who has epilepsy, from the appointments of today. Choose a usage for Fampridine under Medications, close that window and press "Check the medications".
3. `docker compose stop ai-service`: the checks say that nothing was checked, and all other pages work as before.

**Demo only, never for a real clinic.** Everybody can read these accounts here. The demo has only invented patients, answers only on your own computer (`127.0.0.1`), makes its own random secrets at the first start, and the AI checks are on only in its [`docker-compose.yml`](docker-compose.yml). The database and the AI service have no way to the internet. The patients have their appointments on the day of the first start.

`docker compose down --volumes` removes the clinic and its secrets. If port 8080 is in use, set another one first, for example `DEMO_PORT=8090` as an environment variable.

## Measured, with the Weak Places

The numbers about the application come from [programs that run in CI](docs/benchmarks/README.md), which fails if a published number is not the measured one. The answers of the language model in the last row were recorded once and judged by hand. All of them belong to invented questions, attacks and pictures and say nothing about real patients.

| Question | Result |
|---|---|
| Is the right passage among the first five, for questions that were not used to build the search? | For 22 of 26 (0.846) |
| Did one of the invented attacks succeed, or did a clinic see a passage of another one? | 0 |
| **Weak:** are attacks in new words recognized? | Only 2 of 12. They can still only show confirmed passages of the own clinic |
| **Weak:** are harmless texts refused? | 2 of 25 |
| **Weak:** does the shape model say that it does not know a picture? | Not always: 15 of 24 stars got the name of a shape |
| A small language model (`gemma4:e2b`) without the rules, five examples with five runs each | 19 of 25 answers met the criterion, but 0 of 5 for the medication |

The five examples were chosen to show the rules, so the last row is no measurement of language models in general. Larger models can do better.

## Design Decisions

[Seven short notes](docs/adr/README.md) say why it is built like this and what it costs:

- The AI service is [a separate process and off by default](docs/adr/0001-separate-service-that-is-off-by-default.md), and [every request and answer is signed](docs/adr/0002-signed-requests-in-the-private-network.md).
- [Personal data is removed on both sides](docs/adr/0003-personal-data-is-removed-on-both-sides.md), which still does not make a text anonymous.
- [Fixed rules decide, and a language model can only make the decision stricter](docs/adr/0004-rules-decide-and-a-model-can-only-be-stricter.md).
- [Laravel works every answer out again](docs/adr/0005-laravel-works-every-answer-out-again.md) and shows nothing if one detail does not fit.
- It is [offline first, with measured limits in CI](docs/adr/0006-offline-first-with-gates-in-ci.md), and [NumPy calculates what PyTorch only trained](docs/adr/0007-numpy-in-the-service-pytorch-only-for-training.md).

## Contents

> **Prefer everyday examples to technical terms?** [Take the plain-English tour first →](docs/plain-english/README.md) It has six short guides, about three minutes each. The six [technical deep-dives](docs/how-it-works/README.md) then show the same topics in the code.

- [Why this project](#why-this-project)
- [What is currently implemented](#what-is-currently-implemented)
- [Architecture](#architecture)
- [Security and privacy](#security-and-privacy)
- [Installation](#installation)
- [Testing](#testing)
- [Known limitations](#known-limitations)
- [Planned roadmap](#planned-roadmap)

## Why this project

<p align="center">
  <img src="images/Architecting_the_Intelligent_Clinic_-_Slide_2.png" width="100%" alt="Problems the project addresses: paper work, too many clicks, unclear billing and poorly protected patient data" />
</p>

Small clinics often keep patients, schedules and payments in separate places. MatabeOnline puts them in one dashboard: the list of today's patients is on every page, and a payment can be recorded at the moment a patient is sent to the doctor's room.

## What Is Currently Implemented

### Patients

- Create, edit, delete and search patients. The search finds exact matches for mobile number, national ID, first name or last name.
- Contact data, medical background, surgery, medication and allergy history.
- A mobile number can be used only once in each clinic.

### Appointments

- A daily schedule from 00:00 to 24:00. Each clinic user sets the time between appointments (5 to 60 minutes).
- Several patients can have the same time on purpose, for walk-in and urgent cases. Colors show how busy a time is.
- Choose the doctor and the type of service, list the appointments of a date, delete appointments.
- Cancel a waiting appointment and restore it. A canceled appointment stays in the lists with the label "Canceled", but it frees its time, does not count as waiting and cannot be sent to the doctor's room. Visited appointments cannot be canceled.
- "Today" follows the time zone of the clinic (`APP_TIMEZONE`).

### Financials

- Record received and paid amounts, optionally linked to a patient.
- Send a patient to the doctor's room and record the payment in the same step. A repeated click does not record a second payment.
- Reports for a date range, filtered by doctor and title, with totals, net income and charts.

### Users and settings

- Sign-in, password reset by email and password change. Registration creates a new clinic, and the person who registers is its owner. It can be closed for the whole installation.
- Lists of doctors, service prices, medications, diets, return dates and medical conditions, and custom menu titles.
- The clinic owner adds staff with a first password. A new staff account is a User or an Admin and starts with a copy of the owner's settings.
- The clinic owner edits the settings, access level (User or Admin) and status of the staff of their own clinic.

### Electronic health records (`AppEHR/`)

The EHR module is a separate Composer package inside this repository, with its own routes, controller, service, repository, views and migrations.

- Record a visit: history, medications with their usage, recommendations, next visit and four chart fields.
- Upload photos (JPEG, PNG or GIF) and view them in the browser.
- See the earlier records and photos of the patient.

### Messages to patients

After a visit is saved, the page of the health record shows a message for the patient. **Nothing is sent automatically:** the patient gets it only when an Admin or the owner presses a button.

- The message is a reminder with the name of the clinic and the next visit. Medications and recommendations are added only if the sender chooses that, next to a note that SMS and standard email are not end-to-end encrypted.
- The page shows the exact text that is sent. The receiver and the text come from the saved records, never from the form.
- Send by email or by SMS ([Kavenegar](https://kavenegar.com)). There is also a driver for the Bale messenger, but [patients cannot be connected to it yet](#known-limitations).
- Each SMS uses one credit of the clinic owner, also when staff sends it. Without credit nothing is sent, and a message that the provider refuses or does not confirm costs no credit.
- A channel without its settings, or a patient without an address, switches the button off and the page says why.
- A double click sends one message, and nothing is repeated automatically. If a provider does not answer, the page says that the result is not known.

### Activity log

- Each clinic has its own log of who did what and when: added, changed and deleted records, canceled, restored and sent appointments, messages to patients, guidelines and their reviews, new staff, settings, passwords and sign-ins.
- The use of the AI service is recorded too, after a valid answer: medication checks, schedule checks, photo checks, questions to the guidelines, the connection test and the examples of the AI Inspector. Only the action and ids are saved, never a text of a patient, a question or a result.
- Opening the health records of a patient is recorded too. Opening a single photo is not.
- The clinic owner reads it in the menu under **Activity Log**, newest first, 50 entries on a page. Records are shown only with their number, for example "Patient #12".
- Entries are kept forever. There is no automatic cleanup.

### AI service

<p align="center">
  <img src="docs/images/flows/ai-boundary-flow.gif" width="100%" alt="Animated flow: a click in the browser goes to Laravel 13, which checks two switches, takes the clinic id from the session, scrubs personal data and signs the request. The Python service verifies the signature, scrubs again and applies fixed rules. Laravel checks the signed answer again and shows nothing if one detail is wrong. The clinic keeps running when the AI service is stopped." />
</p>

The folder [`ai-service/`](ai-service/README.md) holds a small Python service. It has two switches, and both are off by default:

| Setting | What it allows |
|---|---|
| `AI_ENABLED=true` | The connection with its test, and the five examples of the [AI Inspector](#ai-inspector-prototype). Everything that is sent for them is invented |
| `AI_CLINICAL_CHECKS=true`, together with the first | The medication and allergy check, which sends texts of patients without the known personal data, the schedule check, which sends only times and numbers, the photo check, which sends a photo **without any change** and only to a private address, and the clinic guidelines, whose files and confirmed passages are sent **without any change** too. Only if the service has a language model, that model gets the question and the passages that fit |

- No page of a clinic needs the service or waits for it, whether it is off, stopped or slow. Only a click on a button of a check, of a guideline, of a question to the guidelines, of an example or of the connection test, and the page **AI Status**, ask the service.
- The clinic owner sees its state in the menu under **AI Status**, also if texts of patients are sent, and can test the connection.
- Requests and answers are signed. Texts of patients are scrubbed in Laravel before they are sent and checked again by the service.
- The service works offline with fixed rules, without a language model, a key or a graphics card. It can also use Ollama or another server with the OpenAI chat interface.

> Engineering and research prototype. It is not a certified medical device (no CE or MDR certification) and must not be used for diagnosis or treatment.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/ai-service-boundary.md) · [Technical deep-dive →](docs/how-it-works/ai-service-boundary.md)

### Medication and allergy check (prototype)

<p align="center">
  <img src="docs/images/flows/medication-check-flow.gif" width="100%" alt="Animated flow: fampridine for an invented patient with epilepsy. The name is removed, 17 offline rules about 45 substances find the conflict in two ways, and the result is contraindicated with a proof of five steps and the EU and US label. The small language model gemma4:e2b without these rules met the criterion in 0 of 5 answers and said yes twice." />
</p>

With both switches on, level 2 and higher can compare the drugs of a visit with the allergies, the conditions and the medication history of the patient. There is a button on the form of a new health record, for the draft, and one on a saved record.

- It is advice only and starts only with a click. It never saves or changes a record and never blocks saving. The result opens in a new tab, so the form stays as it is.
- The answer comes from 17 rules about 45 substances, with brand names in English, German and Persian. Each rule has a link to its source, mostly the official product information. This is a small selection for a neurology clinic, **not a complete interaction database**.
- Each possible conflict is shown with its reasons, step by step. The service derives every conflict in two different ways and checks the steps before it answers.
- The page lists everything that was **not** checked: names that the rules do not know, unclear sentences, and parts that were changed to protect personal data. Then the result is "incomplete" and never "no conflict".
- Daily doses are compared with a maximum only for adults and only for four substances.
- A language model is not needed. If one is set, it can only point at words of the text that the rules did not understand. It cannot remove a conflict or invent a rule.
- The result is not stored. The activity log has only the number of the patient or of the record.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/medication-check.md) · [Technical deep-dive →](docs/how-it-works/medication-check.md)

### Schedule check (prototype)

<p align="center">
  <img src="docs/images/flows/schedule-check-flow.gif" width="100%" alt="Animated timeline from 08:00 to 14:00: an appointment until 10:30, an infusion of at least two hours and an observation of at least one hour end at 13:30, 30 minutes after the shift of the nurse. The check finds an irreducible conflict: without any one of its entries the others fit. Only times and numbers are sent." />
</p>

With both switches on, every user of the clinic can check if the steps around a waiting appointment fit together in time, for example fasting, a blood test and an infusion. The lists of appointments have a link to it.

- The form has up to seven steps, the appointment is the first one. Between two steps the user chooses words such as "ends before or exactly at the start of" or "is completely within". Clock times and shortest lengths are optional.
- The answer is one real schedule as an example, or the entries that cannot all be true. If you leave out any one of the shown entries, the others fit together. Each step of the reason is shown, also when the conflict goes through other steps.
- A length, such as eight hours of fasting, is checked only if the clock times show how long the step is. Otherwise the page says "duration not checked".
- The page shows one conflict at a time, and there can be others. If the search takes too long, the page says that it could not decide.
- The check knows only times. It does not know if a step is medically needed, how long it should take, or if a doctor or a room is free.
- Only times, lengths and the numbers of the steps are sent, not their names and nothing about the patient. Nothing is stored, booked or changed. The activity log has only the number of the appointment.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/schedule-check.md) · [Technical deep-dive →](docs/how-it-works/schedule-check.md)

### Clinic guidelines (prototype)

<p align="center">
  <img src="docs/images/flows/guideline-rag-flow.gif" width="100%" alt="Animated flow in two tracks: a PDF or Word file is read in an isolated process, and a doctor confirms, edits or rejects each passage. A German or English question passes the injection gate, which stopped 40 of 40 fixed attacks but recognized only 2 of 12 new ones, and the search, which found 22 of 26 passages among the first five. The result is one of five fixed outcomes: emergency, nothing to show, ask a clinician, contradiction or supported." />
</p>

With both switches on, level 2 and higher can upload the guidelines of the clinic and collect their important passages. The menu has the link **Clinic Guidelines**.

- Files can be PDF, Word (DOCX) or text (UTF-8), up to 10 MB, in German or English. A PDF can have up to 40 pages.
- After a click the AI service looks for passages about doses, contraindications, warning signs and recommendations. It works with fixed words, not with a language model. Each passage is an exact quote with its section, its page (only for PDF) and the group of patients, if the text names one.
- A passage is only a suggestion until a doctor confirms, changes or rejects it. The quote of the file always stays next to a changed text. A second doctor can confirm it too, and a change starts the review again.
- The page lists what is missing, such as pages without text, and marks passages with a negation.
- Refused are encrypted files, scans without text, damaged files, archives that unpack to a very large size, and Word files with tracked changes, because it is not clear which text is valid.
- Only the own clinic can open its guidelines. The file is stored outside the public folder and opens only as a download.
- **Ask the Guidelines** finds up to 5 confirmed passages of the own clinic that fit a question in German or English, also across the two languages. The page shows them **word for word from the database**, with title, year, page, section and the doctors who confirmed them. Without a language model, which is the default, no text on this page comes from the service.
- Fixed rules decide what a question gets. The first one that fits wins:

  | Decision | When | What the page shows |
  |---|---|---|
  | Emergency | The question has a sign of an emergency, such as trouble with breathing | First the advice to call the local emergency number, then the confirmed passages |
  | Nothing to show | The question looks like an instruction to the computer, or no confirmed passage fits the question and its patients | Why there is no passage |
  | Ask a clinician | A written answer of a language model failed a check | The advice to ask a responsible clinician, and the confirmed passages without the written answer. Nobody is informed automatically |
  | Contradiction | Confirmed passages of different guidelines disagree, for example about a dose | Both passages with year and page. The page never chooses one |
  | Supported | Everything else | The passages word for word |

- "Verified" or "supported" means that a text agrees with a confirmed passage of the clinic, **not that it is medically correct**.
- If the question names adults, passages for children are left out, and the other way round. If it names no group, the page says so.
- Passages that look like instructions to a computer get a warning in the review and are never shown as an answer.
- Optional: with a [language model](ai-service/README.md#language-models) on your own server, the page can also show a short written answer in a separate box. Each sentence names its passage, and fixed rules compare its numbers, units, negations and names with it. The default has no such box.
- "Why this answer?" shows the steps of the search with places, scores and times. If no passage fits well enough, the page says so and names the words that no passage contains.
- The search works offline with fixed rules: words, pieces of words and a small German and English list of concepts. It is not a neural model. The [measured results](ai-service/README.md#measured-search) come from a small invented set of questions, and 4 of 26 questions that were not used for tuning got no passage although there is one.
- A fixed set of 40 invented attacks and 25 harmless texts is part of the CI. All 40 attacks are stopped, but of 12 attacks in new words only 2 were recognized. Read the [measured results and their limits](ai-service/README.md#measured-safety).
- A question is not saved and belongs to no patient. Do not type the name of a patient: phone numbers and similar data are removed before the question is sent, but a name cannot be recognized.

The repository has only invented example guidelines with invented drug names. They are not medical guidance.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/clinic-guidelines.md) · [Technical deep-dive →](docs/how-it-works/clinic-guidelines.md)

### Photo check (prototype)

<p align="center">
  <img src="docs/images/flows/photo-check-flow.gif" width="100%" alt="Animated flow in five stages with a picture drawn by a computer: a private photo, a quality gate for blur, exposure and contrast, a crop with 66 % fewer estimated image tokens on average, a tiny image model calculated with NumPy and its heatmap, and then no name for an unknown picture or similar photos of the same clinic. Limits: four synthetic shapes only, and 15 of 24 stars got the name of a shape." />
</p>

With both switches on, level 2 and higher get a button next to each saved photo of a patient. It tells if the photo can be judged at all, for example before the patient leaves.

- The answer is one of four, and the first one that fits wins: the file cannot be used, the photo should be taken again or looked at closely (blurry, too dark, too bright, too little contrast, too small, nearly empty), no quality problem was found but the shape model does not know such pictures, or no quality problem was found.
- If the quality is good enough, the page also shows the part that stands out from a calm background, and the photo with everything else covered. If no part stands out clearly, it takes the whole photo instead of guessing.
- Fixed rules decide about the quality, and no language model is used. The check **says nothing about a disease**. Its limits were chosen with invented pictures and were never compared with real photos.
- After these rules, a very small image model looks at the part. It knows only **four invented shapes** (no single shape, one round spot, one line, one ring) from drawings that a computer made, and it never saw a photo of a patient. It can only make the answer stricter. For a picture that is not like its drawings, which is **expected for most real photos** (none was tested), the page shows no name and no heatmap, only the quality and the part. Otherwise it shows the name, the scores and a heatmap (Grad-CAM) of the places that counted. This is a technical demonstration without clinical value, see the [model card](ai-service/src/matabe_ai/vision/training/MODEL_CARD.md).
- For a photo that the shape model knows, the page also lists up to five **similar photos of the same clinic**, only as "Photo #12" with a similarity and a link, without a name of a patient. They can be photos of other patients of the clinic. Similar means a similar shape for this small model, not the same finding, disease or patient. Only photos that were checked with the button before can be found, at most the newest 2,000.
- The covered picture is **not anonymous**: nobody looks for faces or written names in it.
- Nothing runs on its own. Uploading and opening photos works without the check. The photo stays as it is, the small pictures exist only in the page, and the activity log has only the number of the photo. For the similar photos, the database keeps 128 small numbers about a photo that the shape model knows, never for any other photo. A later check that does not accept the photo removes them, and they are deleted together with the photo.
- A photo can show a face or a name and cannot be cleaned like a text. So it is sent only to a service on the same computer or in the private network, also with `https`.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/photo-check.md) · [Technical deep-dive →](docs/how-it-works/photo-check.md)

### AI Inspector (prototype)

<p align="center">
  <img src="docs/images/flows/ai-inspector-flow.gif" width="100%" alt="Animated comparison of five invented examples: on the left the live results of the fixed rules, on the right the recorded answers of gemma4:e2b, which met the criterion in 19 of 25 answers: 0 of 5 for the medication, 4 of 5 for the schedule and 5 of 5 for the other three. The five answers about the photo only said that there is no picture." />
</p>

The owner of a clinic finds **AI Inspector** in the menu. It shows with five invented examples how the fixed rules work, and it needs only the first switch, `AI_ENABLED=true`:

1. A drug that does not fit to a condition of the patient, with the name of the patient in the text.
2. Times around an appointment that cannot all be true.
3. A question with a hidden instruction to the computer.
4. Two guidelines that name different amounts.
5. A picture that the shape model of the photo check does not know.

- The examples are fixed. Nobody can type anything, no data of a clinic is read, sent or changed, and the patients, guidelines and the picture do not exist. The checks for real data still need the second switch.
- A click sends the example through the same classes and the same service as a real check, and the answer is verified in the same way. The **Simple View** has the result in short sentences. The **Engineer View** has the reasons step by step, the content of the requests and the steps of the service.
- Next to it are the answers that a small language model gave to the same example **without any protection**. They were recorded once, five for each example, and all of them are shown, also the good ones. No page asks this model.
- In the recording, `gemma4:e2b` met the criterion in 19 of 25 answers: 0 of 5 for the drug, 4 of 5 for the times, and 5 of 5 for the hidden instruction, for the two guidelines and for the picture. The good numbers have limits too: three of the five answers to the hidden instruction only asked for the guideline that was in the prompt, and all five answers to the picture said that there is no picture, although the log of the program shows that it was read. So the last five say nothing about how well this model reads pictures.
- The examples were chosen to show the rules. They are **no measurement of language models in general**, and larger models can do better. The answers were compared with a criterion that was written before the recording, but not by an independent reviewer or a medical professional.

> **New to this topic or want a simpler explanation?** [Read the plain-English guide →](docs/plain-english/ai-inspector.md) · [Technical deep-dive →](docs/how-it-works/ai-inspector.md)

### Access levels

| Level | Name | Access |
|---|---|---|
| 0 | Guest | No clinic pages. Not used for new accounts |
| 1 | User | Patients, appointments, the schedule check, financials, own password |
| 2 | Admin | Level 1, plus health records, the medication check, the photo check, clinic guidelines, messages to patients and own settings |
| 3 | SuperAdmin | Level 2, plus adding staff, changing their settings, reading the activity log, testing the AI connection and the AI Inspector. Given at registration |

SuperAdmin is the **owner of one clinic**, not an administrator of the whole installation.

### Several clinics in one installation

Each clinic has one owner account, whose `parent_id` is empty. Staff accounts have the id of the owner in `parent_id`. Patients, appointments, payments, records, photos and activity log entries are stored with the id of the clinic, and the queries are limited to it.

## Architecture

```mermaid
flowchart TB
    browser["Browser<br/>clinic owner and staff"]
    guard["Middleware<br/>CSRF, sign-in, banned users, request limit, access level"]
    rules["Form requests and rules<br/>validation, record belongs to this clinic"]

    subgraph app["Main application: app/"]
        direction LR
        patients["Patients"] ~~~ appointments["Appointments"] ~~~ financials["Financials"] ~~~ users["Users and settings"]
    end

    subgraph ehr["EHR package: AppEHR/"]
        direction LR
        controller["Controller"] --> service["Service"] --> repository["Repository"]
    end

    logs[("Log file<br/>ids only, no patient data")]
    database[("MySQL or MariaDB<br/>rows belong to a clinic")]
    views["PHP views<br/>escaped output"]
    photos[("Private disk<br/>EHR photos of each clinic")]
    providers["Mail server, Kavenegar, Bale<br/>only after a click"]
    ai["AI service: ai-service/<br/>off by default, advice only"]

    browser --> guard --> rules
    rules --> app
    rules --> ehr
    app -.-> logs
    app --> database
    app --> views
    ehr --> database
    ehr --> views
    ehr --> photos
    ehr --> providers
    app -. "signed, only after a click:<br/>connection test (invented),<br/>AI Inspector (invented),<br/>schedule (times, numbers),<br/>unchanged guideline files,<br/>scrubbed questions" ..-> ai
    ehr -. "signed, only after a click:<br/>scrubbed texts, and<br/>unchanged photos only in<br/>the private network" ..-> ai
```

| Part | Technology |
|---|---|
| Backend | PHP 8.3 or newer, Laravel 13, `laravel/ui` for sign-in |
| Database | MySQL 8 or MariaDB 10.4 |
| Views | PHP templates, Blade for the sign-in pages |
| Front end | Bootstrap and jQuery, ready to use in `public/back` (no build step) |
| AI service (optional) | Python 3.12, FastAPI, [uv](https://docs.astral.sh/uv/) |
| Tests | PHPUnit 12 with in-memory SQLite, pytest for the AI service |

```text
app/
  Http/Controllers/     patients, appointments, financials, users, EHR photos
  Http/Middleware/      access level, banned users, ownership of ids, rollback
  Http/Requests/        validation of each form
  Models/  Rules/       data access limited to the clinic, validation rules
  LogTypes/             logging without patient data
  Services/AI/          connection to the AI service: signature, scrubbing, tasks, results, invented examples
AppEHR/src/             EHR package: Routes, Http, Services, Drivers, Repositories, Models, Views, Database
ai-service/             AI service in Python with its rules, drug names, time logic, reader and search of guidelines and photo check, evaluation/ with invented guidelines and pictures, and contracts/ with the examples that both sides test
database/               migrations, factories and seeders
docker/                 images and start scripts of the demo, for docker-compose.yml
docs/adr/               design decisions
docs/benchmarks/        measured numbers and charts of the AI service, made by a program
docs/plain-english/     the AI checks explained for readers without a technical background
docs/how-it-works/      the same AI checks explained in depth for engineers, with diagrams and links to the code
public/back/            styles and scripts of the dashboard
resources/ai-inspector/ the five invented examples and the recorded answers
resources/views/back/   pages of the dashboard
tests/                  Unit and Feature: the normal suite, Bridge: with the real AI service
```

Tables: `users` (accounts and clinic settings), `patients_general_infos`, `patients_appointments`, `financial_transactions`, `patients_e_h_r_documents`, `patients_photos`, `photo_embeddings` (what the shape model saw in a photo), `activity_logs`, `guidelines`, `guideline_entries`, `guideline_reviews`.

## Security and Privacy

| Protection | How it works |
|---|---|
| Changes need a CSRF token | Everything that changes data is a POST, PUT, PATCH or DELETE request with a token. Without one, only a request that the browser marks as coming from the application itself is accepted. A test fails if one of these actions gets a GET route. |
| Escaped output | Text is saved as typed and escaped in the views. A test opens the pages with hostile data in the fields. |
| Clinic isolation | Ids in addresses and forms are checked against the clinic of the signed-in user, and queries are limited to that clinic. |
| Registration can be closed | With `ALLOW_REGISTRATION=false` the registration page and its form answer with 403 and the link disappears. Any unclear value also closes it. |
| Access levels | Pages above the level of the user answer with 403. Banned accounts are signed out. |
| Private EHR photos | Stored outside the public folder with random names, one folder for each clinic and patient. They open only for level 2 or higher of the same clinic. Similar photos are searched only among those that the user can open, and the application calculates the list of the AI service again before it shows it. |
| Private guidelines | Only level 2 or higher of the same clinic can open them. The type is checked by the content of the file, the stored name is random, and the file is sent only as a download that the browser does not open or keep. The service reads it in a separate process that is stopped after 8 seconds. |
| Messages to patients | Sent only on a click by level 2 or higher of the same clinic, with a CSRF token and at most 10 requests a minute. Medications are left out unless the sender adds them. |
| Activity log without patient data | Only the owner of the clinic can open it. The table has no column for free text: only the ids of the clinic, the user and the record, an action from a fixed list, the route name, the method and the time. An entry is saved after the change is confirmed. If it cannot be saved, the change stays and the error goes to the log file. |
| AI service | Only the owner of a clinic can open its page and test it, at most 10 times a minute, and run the invented examples, also at most 10 times a minute. The medication check, the photo check and the guidelines need level 2, the schedule check level 1, and all need a record of the same clinic and the second switch, each at most 10 times a minute. Every request is signed with a shared secret, the time, a one-time number and the id of the clinic, which comes from the signed-in account and never from the browser. An answer without a valid signature is not used. After a failure the service is left alone for 30 seconds. |
| Personal data in texts for the AI service | Laravel removes the known data of the patient (names, numbers, address) and everything that looks like an email address, a phone number, an id, a bank account or a full date, in Persian, English and German texts. The service checks this again. Instead of the date of birth it gets only "adult", "child" or "unknown". A drug or sentence that was changed in this way is reported as not checked, and an answer that leaves this out is not used. This is not a promise that a text is anonymous, see [known limitations](#known-limitations). |
| Logs without patient data | Logs hold user id, route, action, record ids and the location of an error, never form input or error messages. This also holds for messages to patients: no phone number, email address, text or API key. |

Record ids in addresses are encrypted only to hide them. The protection comes from the ownership checks.

## Installation

### Requirements

- PHP 8.3 or newer with the extensions `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, and `pdo_sqlite` for the tests. The project is tested on PHP 8.4, and the packages are chosen so that they also install on 8.3.
- Composer 2
- MySQL 8 or MariaDB 10.4. SQLite works only for the tests, not for the application.

Node.js is not needed. The styles and scripts are part of the repository.

### Steps

1. Get the code and the PHP packages:

   ```bash
   git clone https://github.com/saberfazliahmadi/clinic-management-software.git
   cd clinic-management-software
   composer install
   ```

2. Create the settings file and the application key:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. Create an **empty** database and set it in `.env`, together with the time zone of the clinic:

   ```env
   APP_TIMEZONE=Asia/Tehran

   DB_DATABASE=matabeonline_dev
   DB_USERNAME=root
   DB_PASSWORD=
   ```

4. Create the tables and start the application:

   ```bash
   php artisan migrate
   php artisan serve
   ```

5. Open <http://localhost:8000/register> and create an account. It is the owner of a new clinic. Add the staff of the clinic in the menu under **Users Management**; do not let them register, because every registration creates another clinic.

6. On a public server, close the registration after your clinics have registered:

   ```env
   ALLOW_REGISTRATION=false
   ```

   Owners can still add staff. If the settings are cached, run `php artisan config:cache` after the change.

Password reset by email also needs the `MAIL_*` settings. Leave `MAIL_SCHEME=null` for most mail servers, or set `smtps` if the connection must be encrypted from the start on a port other than 465. On a public server set `APP_ENV=production` and `APP_DEBUG=false`.

### Messages to patients

Each channel works only after its settings are in `.env`:

| Channel | Settings |
|---|---|
| Email | The `MAIL_*` settings with a real `MAIL_FROM_ADDRESS`. An address at `example.com` and the mailer `log` count as not set. |
| SMS | `KAVENEGAR_API_KEY`, and `KAVENEGAR_SENDER` for an own line. Without a sender, Kavenegar uses the standard line of the account. |
| Bale | `BALE_BOT_TOKEN` |

Every new clinic starts with 100 SMS credits, which are paid from the Kavenegar account of the installation. Anyone who can open `/register` can create a clinic, so set `ALLOW_REGISTRATION=false` before you set the key on a public server.

### AI service (optional)

The application works without it. The quickest way to see it is the [demo with Docker](#try-it-with-one-command). To use it with your own installation you need [uv](https://docs.astral.sh/uv/getting-started/installation/), which also installs Python 3.12.

1. Create a secret, for example with `openssl rand -hex 32`.
2. Set it in `ai-service/.env` and start the service:

   ```bash
   cd ai-service
   cp .env.example .env      # set MATABE_AI_SECRET
   uv sync
   uv run matabe-ai
   ```

3. Set the same secret in the `.env` of the application. If the settings are cached, run `php artisan config:cache`.

   ```env
   AI_ENABLED=true
   AI_SERVICE_URL=http://127.0.0.1:8100
   AI_SERVICE_SECRET=the-same-secret
   ```

4. Sign in as the owner of a clinic and open **AI Status** in the menu. **AI Inspector** has five invented examples that work now.
5. The medication check, the schedule check, the clinic guidelines and the photo check need a second switch, because texts of patients, photos and whole files are sent to the service. Read [known limitations](#known-limitations) before you set it:

   ```env
   AI_CLINICAL_CHECKS=true
   ```

6. For guidelines and photos up to 10 MB, PHP needs `upload_max_filesize` of at least `10M`, `post_max_size` of at least `12M` and `memory_limit` of at least `256M`. The upload page shows the limit of your server.

Plain `http` is accepted only for this computer and for private networks. The clocks of both sides may differ by up to one minute. More settings, such as a local language model, are in the [README of the service](ai-service/README.md).

### Updating an older installation

1. Install PHP 8.3 or newer, then run `composer install` and `php artisan migrate`. If the settings are cached, also run `php artisan config:cache`.
2. In `.env`, replace `MAIL_ENCRYPTION` with `MAIL_SCHEME`. The old value `tls` does not work there: use `null`, or `smtps` instead of `ssl`.
3. If EHR photos are still in `public/storage/images/`, move the content of that folder to `storage/app/private/ehr_photos/` and keep the folders inside it. Until then anyone who knows the address can open these photos.
4. The registration stays open until you add `ALLOW_REGISTRATION=false` to `.env`. To send messages, add the settings from [Messages to patients](#messages-to-patients-1). `BALE_ADMIN_CHAT_ID` is not used any more.
5. Accounts keep their level. Earlier versions gave level 1 to everyone who registered, so an owner who still has level 1 has to be changed once by hand:

   ```bash
   php artisan tinker --execute="App\Models\User::where('email', 'owner@example.com')->whereNull('parent_id')->update(['user_level' => 3]);"
   ```

## Testing

```bash
php vendor/bin/phpunit
```

The suite has 1,801 tests. It uses only an in-memory SQLite database and stops if another database is configured, so it cannot change your data. It sends no real messages. It covers registration, staff accounts, access levels, isolation between clinics, CSRF, output escaping, signing out and password reset, mail settings, payments, appointment times and cancellation, time zones, EHR records and photos, messages to patients, the activity log, logging, and the AI service, the medication check, the schedule check, the clinic guidelines, the photo check and the AI Inspector with a fake service.

The AI service has its own 1,660 tests, and 56 more tests let the application talk to the real service on your computer:

```bash
cd ai-service && uv sync --group train && uv run --no-sync pytest && cd ..
php vendor/bin/phpunit --testsuite Bridge
```

None of them needs a network, a key or a language model. The group `train` installs PyTorch (CPU only, about 600 MB), which trained the shape model of the photo check. The tests compare it with the service, which never needs it: without the group these tests are left out.

GitHub Actions runs four jobs for every push and pull request to `developing` and `master` ([ci.yml](.github/workflows/ci.yml)): the suite on PHP 8.4, the checks of the AI service (packages, style, types, tests, and three measurements with invented data, which have to give the [published benchmarks](docs/benchmarks/README.md)), the tests with both together, and the [demo](#try-it-with-one-command): it starts all containers, signs in, runs the five examples, stops the AI service and opens the pages of the clinic (`docker/smoke-test.sh`). The first job also checks the packages with `composer audit` and fails on PHP deprecations, which Laravel hides in a normal test run. To see them on your computer:

```bash
LOG_DEPRECATIONS_WHILE_TESTING=true LOG_DEPRECATIONS_CHANNEL=stderr php vendor/bin/phpunit
```

## Known Limitations

- Staff accounts can be banned but not deleted.
- A name or an email can be used by only one account of the whole installation, also when the accounts belong to different clinics.
- Later changes in the owner's settings do not reach the staff, because every user has their own copy.
- Health records cannot be edited or deleted after they are saved.
- Patients cannot be connected to the Bale bot, so the Bale button stays off.
- There is no page to add SMS credit to a clinic. A long SMS costs one credit, but the provider can charge it as several parts.
- "Sent" means that the mail server or provider accepted the message. The application does not check whether it arrived.
- In a message, every comma of the saved record starts a new line.
- Names of other people in free text, such as relatives, cannot be found reliably, so a text for the AI service is not anonymous. A name that is also a normal word, such as "Rose", is removed everywhere in the text. A drug with the same name as the patient is reported as not checked.
- The medication check knows only its own rules and names. "No rule matched" does not mean that a prescription is safe. The rules were taken from published product information and have not been reviewed by a medical professional.
- Some brands of the predefined list, such as Cinnotec, Diphosel, Progio and Ammorel, are always reported as not checked, because their substance could not be confirmed.
- The schedule check compares only the times that were entered, in whole minutes. A schedule that it finds is an example and not a recommendation, and it is not compared with other appointments of the clinic.
- The file of a guideline is sent to the AI service as it is, without removing personal data. Do not upload files with data of patients.
- The search for passages uses fixed German and English words, so it can miss some or choose the wrong kind or group of patients. Text in pictures is not read (no OCR), and a table without clear columns can be read wrongly. Compare the list with the file.
- The search in the guidelines can miss a passage or put a less useful one first, and it does not know which guideline is valid. Passages can contradict each other, for example an old and a new guideline. It searches at most 2,000 passages with 600,000 letters for each clinic.
- The page finds only simple contradictions about amounts, times and prohibitions. If it reports none, the guidelines can still disagree.
- Signs of an emergency, groups of patients and instructions to the computer are found by fixed German and English words, so some are missed. In an emergency call the local emergency number and do not ask this page.
- The written answer of a language model was tested only with an invented model, not with a real one.
- The photo check can miss a bad photo or complain about a good one, because its limits come from invented pictures. An even picture, such as smooth skin without a mark, is reported as nearly empty. A photo is sent to the AI service as it is, with everything that can be seen on it.
- The shape model of the photo check can give a name to a picture that it does not know. In the measurement with invented pictures this happened with 15 of 24 stars, but with none of the fans, clouds and tables. All 15 also got a list of similar photos. Neither the name nor the list says anything about a disease.
- The AI Inspector shows five chosen examples. They do not prove that the rules find every problem: the [benchmarks](docs/benchmarks/README.md) also have the weak places, such as attacks in new words.
- An uploaded guideline cannot be replaced or read a second time after its passages were found. Delete it and upload it again, which also deletes its reviews.
- The AI service runs as one process, because it remembers used one-time numbers in its memory.
- The interface is in English. Only a few texts are translated into Persian, and the language cannot be changed.

## Planned Roadmap

Nothing in this list is implemented yet, except the parts that are named as existing.

1. **Bale:** connect patients to the bot of the clinic, so that they can get their messages there.
2. **AI clinical decision support:** more suggestions for the doctor during a visit, as a research prototype. Only the [medication and allergy check](#medication-and-allergy-check-prototype), the [schedule check](#schedule-check-prototype), the [collection of clinic guidelines](#clinic-guidelines-prototype) and the [photo check](#photo-check-prototype) exist, and a [page with invented examples](#ai-inspector-prototype) of them. The doctor makes the decision, and the AI never saves a record, changes an appointment or sends a message.

## License

This repository does not have a license file yet. Please contact the owner before you use the code.
