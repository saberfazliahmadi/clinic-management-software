# MatabeOnline Clinic Management Software

[![CI](https://github.com/saberfazliahmadi/clinic-management-software/actions/workflows/ci.yml/badge.svg)](https://github.com/saberfazliahmadi/clinic-management-software/actions/workflows/ci.yml)

MatabeOnline is a web application for the daily work of a medical clinic: patients, appointments, payments and patient visit records. It is built with Laravel, and several clinics can use one installation without seeing each other's data.

<p align="center">
  <img src="images/Architecting_the_Intelligent_Clinic_Slide_1.png" width="100%" alt="MatabeOnline title slide: Architecting the Intelligent Clinic" />
</p>

> The title slide shows where the project is going. AI-powered clinical decision support is **planned** and there is no AI code in this repository yet. This README keeps the two apart: [what is implemented](#what-is-currently-implemented) and [what is planned](#planned-roadmap).

## Contents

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

- Each clinic has its own log of who did what and when: added, changed and deleted records, canceled, restored and sent appointments, messages to patients, new staff, settings, passwords and sign-ins.
- Opening the health records of a patient is recorded too. Opening a single photo is not.
- The clinic owner reads it in the menu under **Activity Log**, newest first, 50 entries on a page. Records are shown only with their number, for example "Patient #12".
- Entries are kept forever. There is no automatic cleanup.

### Access levels

| Level | Name | Access |
|---|---|---|
| 0 | Guest | No clinic pages. Not used for new accounts |
| 1 | User | Patients, appointments, financials, own password |
| 2 | Admin | Level 1, plus health records, messages to patients and own settings |
| 3 | SuperAdmin | Level 2, plus adding staff, changing their settings and reading the activity log. Given at registration |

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
```

| Part | Technology |
|---|---|
| Backend | PHP 8.3 or newer, Laravel 13, `laravel/ui` for sign-in |
| Database | MySQL 8 or MariaDB 10.4 |
| Views | PHP templates, Blade for the sign-in pages |
| Front end | Bootstrap and jQuery, ready to use in `public/back` (no build step) |
| Tests | PHPUnit 12 with in-memory SQLite |

```text
app/
  Http/Controllers/     patients, appointments, financials, users, EHR photos
  Http/Middleware/      access level, banned users, ownership of ids, rollback
  Http/Requests/        validation of each form
  Models/  Rules/       data access limited to the clinic, validation rules
  LogTypes/             logging without patient data
AppEHR/src/             EHR package: Routes, Http, Services, Drivers, Repositories, Models, Views, Database
database/               migrations, factories and seeders
public/back/            styles and scripts of the dashboard
resources/views/back/   pages of the dashboard
tests/Feature/          test suite
```

Tables: `users` (accounts and clinic settings), `patients_general_infos`, `patients_appointments`, `financial_transactions`, `patients_e_h_r_documents`, `patients_photos`, `activity_logs`.

## Security and Privacy

| Protection | How it works |
|---|---|
| Changes need a CSRF token | Everything that changes data is a POST, PUT, PATCH or DELETE request with a token. Without one, only a request that the browser marks as coming from the application itself is accepted. A test fails if one of these actions gets a GET route. |
| Escaped output | Text is saved as typed and escaped in the views. A test opens the pages with hostile data in the fields. |
| Clinic isolation | Ids in addresses and forms are checked against the clinic of the signed-in user, and queries are limited to that clinic. |
| Registration can be closed | With `ALLOW_REGISTRATION=false` the registration page and its form answer with 403 and the link disappears. Any unclear value also closes it. |
| Access levels | Pages above the level of the user answer with 403. Banned accounts are signed out. |
| Private EHR photos | Stored outside the public folder with random names, one folder for each clinic and patient. They open only for level 2 or higher of the same clinic. |
| Messages to patients | Sent only on a click by level 2 or higher of the same clinic, with a CSRF token and at most 10 requests a minute. Medications are left out unless the sender adds them. |
| Activity log without patient data | The table has no column for free text: only the ids of the clinic, the user and the record, an action from a fixed list, the route name, the method and the time. An entry is saved after the change is confirmed. If it cannot be saved, the change stays and the error goes to the log file. |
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

The suite has 724 tests. It uses only an in-memory SQLite database and stops if another database is configured, so it cannot change your data. It sends no real messages. It covers registration, staff accounts, access levels, isolation between clinics, CSRF, output escaping, signing out and password reset, mail settings, payments, appointment times and cancellation, time zones, EHR records and photos, messages to patients, the activity log, and logging.

GitHub Actions runs the same suite on PHP 8.4 for every push and pull request to `developing` and `master` ([ci.yml](.github/workflows/ci.yml)). It also checks the packages with `composer audit` and fails on PHP deprecations, which Laravel hides in a normal test run. To see them on your computer:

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
- The interface is in English. Only a few texts are translated into Persian, and the language cannot be changed.

## Planned Roadmap

Nothing in this list is implemented yet.

1. **Bale:** connect patients to the bot of the clinic, so that they can get their messages there.
2. **AI clinical decision support:** suggestions for the doctor during a visit. The doctor makes the decision.

## License

This repository does not have a license file yet. Please contact the owner before you use the code.
