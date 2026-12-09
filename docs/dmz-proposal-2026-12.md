# NexusDMZ: proposal for round 2

**Status: PROPOSAL for review (revised 2026-12-08). Nothing here is built.**
It collects the DMZ discussions of 7 and 8 December 2026 between Wes and the
NexusLMS team. Points marked **Decided** were settled by Wes in that
discussion; points marked **Proposed** are the team's suggestions, still to
be agreed. **The Decided points are recorded in `intent/32-dmz.md` as
decisions 39–51 (2026-12-08); `intent/32` is the authority.** Proposed
points move there as they are agreed.

The 8 December revision replaces the earlier "three levels and linked DMZs"
model with the **planetary model** (a central Sun DMZ and satellite DMZs),
and adds how Hal's two AeA specs fit (section 13).

Shared copy for people: https://claude.ai/artifact/GZ39FhaMMZhc16c4M5ojBx
(private until shared). This file is the copy for agents and the
repositories; keep the two in step.

---

## 1. Summary

NexusDMZ today is a one-way store: NexusLMS schools send student activity
in, and management consoles (LEXaiNOVA first) read it. This proposal turns
it into a **planetary** system:

1. **A Sun DMZ per provider and field of study.** The authorized provider
   (the holder of the state certification and government credentials,
   usually the school owner, who may own many schools) has one Sun for
   each field it trains in. An insurance Sun is separate from a security
   Sun. Every school of that provider in that field feeds that Sun.
2. **The Sun is the central, authoritative store** of each student's
   record in the field: identity and contacts, profile fields,
   enrollments, completions, scores, certificates and documents. It is
   where auditors and credentialing look.
3. **Satellite DMZs** receive a **mirror, filtered by students and data
   type**, pushed by the Sun. A company has its own satellite and sees
   only its people. A licensing or credentialing agency has its own
   satellite.
4. **No console ever connects to the Sun.** LEXaiNOVA consoles read
   satellites only. One console may read several satellites, and each
   user's **level** decides what they see.
5. **Data flows one way.** NexusLMS feeds the Sun; the Sun pushes to the
   satellites; consoles pull from satellites. A satellite that needs
   something (a credentialing agency asking for a student's documents)
   puts a **request in a queue**, and the Sun collects it on its next push.
6. **Students move freely** between the provider's schools, knowingly or
   not. Their dashboard shows what the Sun knows about them. They agree to
   the terms **once**, at the Sun; satellites are invisible to them.
7. **Every school stays autonomous.** NexusLMS keeps everything it holds
   today and works with no DMZ at all. It refreshes its copy of a student
   from the Sun, and only the school that recorded a grade can change it.
8. **Protection against misuse by school staff** is built in: schools
   reach only their own students, contact details belong to the student,
   temporary passwords are always reported to the student, and group
   managers can enroll but never edit students.

---

## 2. Current state (December 2026)

### 2.1 What runs, and where

- **NexusDMZ** is its own Laravel application and repository
  (`/var/projects/nexusdmz`, GitHub `antiquemuscle/NexusDMZ`), with its own
  database, queue and admin pages.
- It runs **as a test on aisa** at `https://nexusdmz.lexainova.com` since
  4 December 2026 (deploy notes: `nexusdmz/deploy/README.md`).
- **Two aisa schools send to it:** Black Forest Reserve and AeA Federal
  (the test school). AeA's 59 questions are in the DMZ; neither school has
  students yet, so there are no student records or activity.
- **No console is set up yet,** so LEXaiNOVA is not connected. Luis and Hal
  have DMZ admin logins (managers). How to connect a console, today and on
  satellites: `docs/dmz-status-and-console-guide-2026-12.md`. Hal's
  governance suite (gov.lexainova.com) is separate and has no DMZ
  connection.
- **server4** (2021 Training) has no DMZ connection, by decision.

### 2.2 The NexusLMS side

- **School Settings → NexusDMZ:** a switch (off by default), the DMZ
  address, and the school's key (stored encrypted, never shown again).
  **Test connection** checks the key belongs to the school. A Sending
  section shows last sent, waiting, refused and errors.
- **The outbox:** every change is written in the same database
  transaction as the change itself, then sent in order, every minute, with
  retries that back off from 1 to 60 minutes. An event the DMZ refuses is
  kept with its reason and doesn't hold up the rest.
- **What is sent today:**
  - student registration (names, email, phone), which returns the DMZ
    student ID;
  - group joined and left;
  - enrollment created, and its status, score or expiry changed;
  - each question answered (final exam, graded quiz or practice);
  - the question bank, by serial and version.

  Staff are never sent. Identity-question answers, passwords and staff
  notes are never sent.
- **`dmz:load {school}`** sends a school's whole history; it is the same
  routine for a first load and a rebuild.

### 2.3 The DMZ's data

People (with the DMZ student ID) and their contacts; school students
linked to people, with the possible-duplicate flag; companies; groups and
their history; enrollments and their history; questions and their
versions; answers; an append-only event store; independent students'
company permissions (table ready, not yet sent by NexusLMS); consoles,
console keys, scopes and per-user access rules; the console feed; admins;
the audit log.

### 2.4 The DMZ admin pages today

| Page | What it does |
|---|---|
| **Schools** | Connect a school, issue, rotate and revoke its keys, set its status, see its last event. |
| **Consoles** | Add a console, issue and revoke keys, set scopes (school, company, question content), allow it to manage access rules. |
| **People** | Search students, see a person across schools, purge a person (with a reason). |
| **Audit log** | Every admin and console change. |
| **My password** | Change your own password. Admins are invited with a one-use set-password link (`dmz:admin:invite`). |

### 2.5 The APIs today

**Intake (NexusLMS → DMZ), format 1** (`nexusdmz/docs/api/intake.md`),
signed with a key per school:

| Call | Purpose |
|---|---|
| `GET /v1/ping` | Check the connection and key. |
| `POST /v1/students/register` | Register or update a student; returns the DMZ student ID and new/known. |
| `POST /v1/events` | Batched events, each stored once. |
| `PUT /v1/bank/questions` | Questions by serial and version. |
| `GET /v1/companies` | The company list NexusLMS keeps locally. |

**Console (LEXaiNOVA → DMZ), format 1** (`nexusdmz/docs/api/console.md`),
signed with a key per console:

| Call | Purpose |
|---|---|
| `GET /v1/console/ping` | Check the key; returns the console's scopes. |
| `GET /v1/console/feed` | Everything that changed since the console's last position. |
| `GET /v1/console/schools`, `/companies`, `/groups` | Lists. |
| `GET /v1/console/students`, `/students/{id}` | Students; one with groups and enrollment history. |
| `GET /v1/console/enrollments`, `/answers` | Activity. |
| `GET /v1/console/questions` | Question content, only with the right scope. |
| `GET/PUT/DELETE /v1/console/access/{user}` | Per-user access rules (the console's one write). |

`as=<user email>` narrows any read to that LEXaiNOVA user's access rule.
Without it, LEXaiNOVA is trusted to filter for its users.

### 2.6 Ingestion today (intent/31)

These feed **NexusLMS**, not the DMZ:

- **The school spreadsheet:** check, then build a test school with its
  settings, people, groups (with company IDs), profile fields, document
  types, templates and terms.
- **The course package:** check, then build or replace a draft course,
  with its questions by serial and version, and English/Spanish pairs.
- **The drop folder:** both of the above by file drop, every minute, with
  a report beside each file.

### 2.7 Rules in force that this proposal touches

| Decision (intent/32) | Today |
|---|---|
| 5 | Enrollments are made only in NexusLMS (group managers, the stores), never by a console or the DMZ. |
| 7 | One DMZ per family of schools. |
| 22 | NexusLMS decides accounts; the DMZ decides people. A match is a *possible* duplicate, never acted on automatically. |
| 25 | Independent students give a company permission in their dashboard. |
| 27 | A student stays in a DMZ until an administrative purge. |
| 28 | The DMZ never calls out. NexusLMS gets nothing back except answers to its own calls. |
| 30 | NexusLMS stays the original; nothing in the DMZ writes back to NexusLMS records; a DMZ can be rebuilt from NexusLMS. |
| 33 | The DMZ holds who-sees-what. |
| 34 | The company list comes from the DMZ and is stored in NexusLMS. |

---

## 3. The planetary model

### 3.1 The shape

```
 NexusLMS school 1 ─┐
 NexusLMS school 2 ─┼──▶  SUN DMZ  (one per provider per field; no console access)
 NexusLMS school 3 ─┘       │
                            │  push: a mirror, filtered by students and data type
          ┌─────────────────┼──────────────────┬──────────────────────┐
          ▼                 ▼                  ▼                      ▼
   Company satellite  Company satellite  Credentialing satellite  Operations satellite
     (Sponsor X)        (Sponsor Y)       (licensing agency)       (provider staff)
          ▲                 ▲                  ▲                      ▲
          └──── LEXaiNOVA consoles pull; one console may read several satellites ────┘
```

### 3.2 Who owns a Sun (Decided)

- **The authorized provider owns the Sun:** the one holding the state
  certification and government-authorized credentials. That is usually
  the school owner, and one owner may own many schools.
- **One Sun per field of study.** A provider training in security and in
  insurance has two Suns. No competitor owns or reads another provider's
  Sun.
- **A school feeds exactly one Sun.** A student moving between two
  providers, or between fields, is rare and is handled case by case.

### 3.3 How data moves (Decided)

**Everything moves in one direction, through queues.** A system that is
offline delays an exchange but stops nothing.

| From → to | Who starts it | What |
|---|---|---|
| NexusLMS → Sun | The school | The outbox, as today, with new event types and document files (section 9). |
| Sun → NexusLMS | **NexusLMS collects** on its own calls | The returning-student record and its refreshes, new files, the shared field list and document types, setting overrides, and requests for the school. NexusLMS checks each against its own rules. |
| Sun → satellite | **The Sun** (push) | The satellite's filtered mirror, plus answers to its requests. |
| Satellite → Sun | Collected **by the Sun** during its push | The satellite's request queue. Satellites never call the Sun. |
| Console → satellite | The console (pull) | Reads, as today, within the user's level. Requests are placed in the satellite's queue. |

**The Sun accepts connections only from its registered schools** (and any
other registered source, open question 3). It makes the connections to
satellites itself, and no satellite or console can reach it.

### 3.4 What stays, and what changes

- **NexusLMS is autonomous (unchanged).** It never waits on a DMZ, keeps
  everything it holds today, and a school works fully with no DMZ.
- **Only NexusLMS changes NexusLMS (unchanged).** Anything from the Sun is
  collected by NexusLMS and checked before it is applied.
- **The Sun becomes the authoritative copy (changed).** Before, NexusLMS
  was "the original" and the DMZ held copies. Now the Sun is the central
  repository for the field: the reference copy of each record. Each piece
  of data still has **one owner** who alone can change it (section 4.1).

---

## 4. The Sun

### 4.1 The student record (Decided)

**On enrollment,** NexusLMS asks the Sun whether the student is new or
returning:

- **New:** the Sun issues the student ID and starts the record.
- **Returning:** the Sun sends the student's record, and NexusLMS places
  it in the student's dashboard.

**Afterwards,** each NexusLMS call to the Sun brings a fresh update of
that student's data. New files (certificates, documents) come by
**separate requests**, so large files never hold up the exchange. Copies
therefore spread across every school the student attends, and the
refreshes keep them current.

**Who may change what:**

| Data | Owner | Who can change it |
|---|---|---|
| Grades, attempts, scores, completions | The school where they happened | Only that school. Every other copy is read-only. Students can never change them. |
| Certificates | The issuing school; the Sun keeps the authoritative copy | Nobody, once issued (as today's frozen certificates). |
| Contact details (address, phone, email) | The student | The student's own login, or an update from the Sun or the API. The latest verified change wins, with history. School staff only through validated support (section 6). |
| Profile fields | The student or the school, per field | As the field's settings allow. |

### 4.2 Matching students (Decided, with proposed detail)

- A student may move between the provider's schools **knowingly or
  unknowingly**, so the Sun matches records automatically.
- **The DMZ manager sets the validation fields** that make a strong match
  (for example licence number and date of birth, or a verified email and
  phone).
- **Proposed:** a strong match links automatically; a weaker one goes to
  the DMZ manager for review. Data from other schools appears on the
  student's dashboard only after a link is confirmed, because a wrong
  match would show one person's record to another. The student's own
  school's data shows at once.

### 4.3 Documents and certificates (Decided, with proposed detail)

- **The Sun is the central store for student documents and certificates,**
  so auditors and credentialing agencies have one place to look. This
  replaces the earlier "originals stay in NexusLMS only".
- Documents reach the Sun by **separate file requests**, with their
  document type, school and a fingerprint (SHA-256). NexusLMS keeps its
  own copy.
- **Proposed:**
  - **document types decide access:** each satellite and each level is
    allowed certain types (a credentialing agency: licences, certificates,
    training records; not uploaded assignments);
  - each file stored encrypted; **every view recorded** (who, when, from
    which satellite or report), and shown to the student;
  - **retention set per type** by the DMZ manager, matching NexusLMS's
    retention rules and the state's minimums; a purge reaches every copy;
  - **identity-check answers never leave NexusLMS.** They are the
    student's security secrets, not documents. A picture of a driver's
    licence may go if credentialing needs it.

### 4.4 Consent (Decided)

- The student agrees to the disclosure terms **once, at the Sun**, and
  that approval covers every satellite.
- **Satellites are invisible to the student.** Their dashboard shows what
  the Sun knows about them, not who reads it.
- **Proposed:** the dashboard also shows the **access history** (which
  school, satellite or report looked at their record, and when).

### 4.5 The shared field list and shared document types

- **The DMZ manager writes a shared field list** for the Sun: key, labels
  in English and Spanish, type, options and help text. The same for
  **shared document types**.
- **NexusLMS collects the list on a schedule**, like the company list, and
  keeps the last copy if the Sun is offline.
- **In School Settings, shared fields are marked "Shared: from the DMZ".**
  Key, labels, type and options are locked; the school still sets whether
  students see a field, whether they can edit it, and its order.
- **Change rules:**
  - a field's key never changes (renaming changes only the label);
  - nothing is deleted, only retired, so old values still show;
  - only compatible type changes;
  - safe changes (a new field or option, a label) apply automatically;
    changes that affect existing data (a type change, removing an option,
    newly required) wait for the school admin to accept;
  - a newly required field applies to new students, or to existing ones at
    their next profile visit (a school setting);
  - every change has a version, and each school reports the version it
    has applied.
- **Schools keep their own fields** that aren't shared.

### 4.6 Setting overrides

- **A school opts in, setting by setting**, to let the Sun manage chosen
  School Settings (for example expiry defaults, campaign wording, profile
  fields and document types).
- **NexusLMS collects and applies overrides on its schedule.** Each change
  is in the school's audit log ("set by DMZ, version n"), and the setting
  shows as locked with its source. NexusLMS reports what it applied and
  what it refused.
- **Regulatory floors:** settings that exist because a state requires them
  (identity checks, final-exam rules, retention periods, certificate
  details) can be made stricter by the DMZ, never looser.
- **Never managed from outside:** the school's identity (name, address,
  UID), store and payment keys, email accounts, API keys, and any password
  or secret.
- **When a school leaves its Sun** or its switch is turned off, overridden
  settings **keep their last values and unlock** (Decided).
- Student data is never an override.

### 4.7 Groups, group managers and seats (Decided, with proposed detail)

- **Each group has a unique identifier tied to its school**, and so does
  each group manager's assignment. The Sun knows every group's school.
- **A group manager must be associated with each school** whose groups
  they manage.
- **Group managers can assign seats and enroll students, but cannot
  change student information.**
- NexusLMS sends group managers and the **seat ledger** (seats added,
  taken back, assigned, claimed, returned) as events. **NexusLMS stays the
  seat ledger of record.**
- **Proposed:** a permanent group UID (like the school UID); a manager
  with groups at two schools has an account at each, and the Sun links
  them as one person.

### 4.8 Reporting and exports (Decided, with open detail)

- **The DMZ manager configures and manages** the Sun's export and
  reporting features.
- **Auditors and regulators can see all of the Sun's data.** The way in is
  to be settled: a reporting dashboard on the Sun, and/or an auditor-type
  satellite using the request queue (open question 4). The mechanisms are
  the same either way.
- **Proposed:** every export is recorded with what it contained and a
  fingerprint, so an auditor can prove what was released.

### 4.9 Analytics (Proposed)

- The Sun is the one place where all of a provider's schools (and, if
  allowed, field sources such as the range and defensive-tactics scoring)
  meet, so **metrics that span schools or sources are calculated at the
  Sun**: end-to-end pass rates (RTY), question statistics across schools,
  learning gain, and alerts such as a question whose discrimination is
  negative.
- Results reach satellites as data like anything else, within each
  satellite's data types.

---

## 5. Satellites

### 5.1 What a satellite is

- A satellite holds a **mirror of part of the Sun**, set by its
  **subscription**: which students (by company, group, course or request)
  × which data types × what level of detail (named, masked, totals only).
- The DMZ manager sets each subscription according to the agreements.
- **Kinds of satellite (Decided):**
  - **company:** one company's own people; its data restricted to its view
    only;
  - **licensing or credentialing agency:** its own view.
- **Proposed:**
  - an **operations satellite** for the provider's own staff (Hal's
    "Command Center"), with full scope;
  - Hal's Governance Engine reads a satellite like any console.
- **Cost and margin data never enters the Sun**, so no satellite can leak
  it (Hal's "zero cost leak").

### 5.2 The push

- **The Sun pushes; satellites never call the Sun (Decided).**
- **Proposed:**
  - the DMZ manager sets a **push interval per satellite**: short for a
    credentialing satellite waiting on requests, longer for a company
    reporting satellite; a waiting request can bring the next push
    forward;
  - the Sun's append-only event store is the feed; each satellite has its
    own position in it; a satellite is rebuilt from a snapshot plus the
    events since;
  - moving a student between sponsors is one change at the Sun (end one
    sponsorship period, start another); both satellites update on their
    next push; the old sponsor keeps what happened during its period, and
    the new one sees earlier history only as the student's consent
    allows.

### 5.3 Requests (Decided, with proposed detail)

- A satellite that needs more (for example a **credentialing agency
  asking for a student's licence and training record**) puts a **request
  in its queue**. The console shows it as pending.
- **On its next push the Sun collects the queue,** checks each request
  against the satellite's subscription and the student's consent, and
  sends what is allowed on that push or the next. Refusals go back with a
  reason.
- So a credentialing satellite holds documents **only for students it has
  asked about**, not the whole field.
- **Proposed:** the same queue carries management requests from consoles
  (for example "assign a seat in group G to this employee for course C").
  They travel satellite → Sun (collected on the push) → the school's
  NexusLMS (collected on its schedule), which checks and applies or
  refuses them; the answer flows back down. The list of allowed requests
  is **short, named and agreed**. Never through requests: grades,
  identity-check holds, anything about final exams, certificate details.

### 5.4 Consoles and levels (Decided, with proposed detail)

- **A LEXaiNOVA console may read more than one satellite at a time.**
- **The user's level decides what they can see.** The target is Hal's
  DaVinci tiers (L1 student/auditor, L2 sponsor manager, L3 instructor,
  L4 director/operations), and **levels are configurable** so more can be
  added.
- **The DMZ manager decides each operator's scope and view by level.**
- **Proposed:**
  - each satellite checks every request itself: which satellites this user
    may read, their level, and what that level sees (masked or unmasked,
    small groups hidden). A console can narrow access, never widen it;
  - **groups under 5 are hidden** on aggregated views below the operator
    tiers, and stay hidden when a console merges several satellites, so
    hidden numbers can't be worked out by adding or subtracting; totals
    across satellites, where allowed, are calculated at the Sun as a
    report;
  - one student ID per field lets a console recognise the same student in
    two satellites.

---

## 6. Protecting student records

The risk: a school admin at school B "becoming" a student (act-as, setting
their password, changing their email) to mine or corrupt the student's
whole record in the Sun.

| Safeguard | Status |
|---|---|
| **A school registers with the Sun** and can read or change only students associated with that school. | Decided |
| **Contact details belong to the student:** changed only by the student's own login or by a Sun/API update, never directly by school staff. | Decided |
| **An admin may set a temporary password; the student is always notified,** at their verified address. The change is recorded and reported to the Sun. | Decided |
| **Group managers enroll and assign seats, never change student information;** they are associated with the schools they manage. | Decided |
| **Account recovery:** the student uses their identity questions first; failing that, **school staff (support)** validate the student and give access, recording how and why. The change goes to the Sun and out; **the DMZ manager can see and reverse it**, and the student is notified at the old and new address. | Decided |
| **Act-as never shows Sun data:** an act-as session doesn't call the Sun or show other schools' records. | Proposed |
| **Sun data needs the student's proof:** after an admin-set password, Sun data stays closed until the student verifies from their verified contact or authenticator. | Proposed |
| **Questions only while enrolled:** the Sun answers about a student only while they have an active enrollment at the asking school, which blocks bulk look-ups. | Proposed |
| **Writes only from the owner:** grades and completions are accepted only from the school that owns them; anything else is refused and flagged. | Proposed |
| **Alerts:** the Sun alerts the DMZ manager on unusual patterns (many returning-student look-ups without new enrollments, repeated failed verifications, bursts of contact changes). | Proposed |

---

## 7. Changes to the DMZ admin pages

One NexusDMZ application, run in one of two roles. **Proposed:** the role
is set per installation.

| Page | Role | What it does |
|---|---|---|
| **Schools** | Sun | Register schools, keys, which fields and document types each sends, applied versions, override opt-ins, refusals. |
| **Students** | Sun | A student's record: schools, enrollments, certificates, documents (with view log), consent, match status. |
| **Match review** | Sun | Weaker matches to confirm or reject; the validation fields. |
| **Support changes** | Sun | Contact changes made by school support, with reasons; reverse a change. |
| **Satellites** | Sun | Register satellites, their subscriptions (students × data types × detail), push intervals, last push, errors. |
| **Requests** | Sun | Requests collected from satellites, their state and answers. |
| **Shared fields / document types** | Sun | Write and version the shared lists; see which schools applied which version. |
| **Setting overrides** | Sun | Override values per setting; opt-ins, applied or refused. |
| **Disclosure terms** | Sun | The versions students agree to; who agreed to which, when. |
| **Reports and exports** | Sun | Configure reports and exports; the auditor/regulator view; the export record. |
| **Levels** | Sun and satellite | The configurable level list (DaVinci L1–L4 to start) and what each sees. |
| **Consoles and operators** | Satellite | Consoles, keys, which operators may read this satellite, their level and scope. |
| **Request queue** | Satellite | Requests waiting for the next push, and their answers. |
| **Audit log** | Both | Every admin, console and support action, document view, consent, push and export. |

### 7.1 Dashboards

**Built on today's DMZ (8 December 2026, NexusDMZ, not yet deployed):**

| Dashboard | What it shows |
|---|---|
| **Overview** (the DMZ manager's home page) | Totals (schools sending, students, enrollments, completions in the last 30 days, answers, consoles); events received per day for 14 days; each school's health (events in 24 hours and 7 days, last event, key last used, flags for suspended, no key, refused events, quiet for 3 days); refused events and open possible duplicates; consoles and their last request; recent admin activity. |
| **Reports** | Enrollments, completions, students and question statistics, filtered by school, company, status, course and dates; shown on screen and **exported as CSV**. Every export is recorded with its filters, row count and SHA-256, and the **export record** lists them all. |
| **Oversight** (auditors and regulators) | Everything held, **by source school**; admin accounts and their roles; each console's scope; recent exports; which student records were opened, by whom; purges. |
| **Student record** | One student across schools: logins and duplicate flags, enrollments with their history and answer counts, groups, company permissions, recent events, and **who opened the record** (each opening is recorded). |
| **Auditor role** | A read-only admin (`dmz:admin:invite --role=auditor`): every page, report and export, no changes. |

**Proposed, as the Sun and satellite roles arrive:**

| Dashboard | Sun | Satellite |
|---|---|---|
| **Overview** | Adds satellites (last push, queue waiting, errors), requests waiting, match reviews, support changes to check, alerts on unusual patterns. | Its own health: last push received, data held by type, requests pending, consoles and operators. |
| **Reports** | All schools; the DMZ manager configures and schedules reports; cross-satellite totals where allowed; analytics (pass rates, question statistics, learning gain, signals). | Only what its subscription holds, with small groups hidden by level. |
| **Oversight** | The full view for auditors and regulators: all data with sources, document views, consent records, every export and push. | Who read what in this satellite. |
| **Student record** | The whole field record, including certificates and documents with their view log, consent and match history. | The part this satellite holds, shown by level (masked or unmasked). |
| **Student's own view** (in NexusLMS) | "What the Sun knows about me" on the student dashboard, with the access history. | Satellites are invisible to students. |

---

## 8. Changes to the LEXaiNOVA API (console format 2, on satellites)

| Change | Detail |
|---|---|
| **Per-user reads** | `as=<user>` becomes required for user-facing reads; the satellite enforces the user's level and scope. |
| **Student detail** | Profile field values, documents (facts, and short-lived links to the files the level allows), managed groups, certificates. |
| **Documents** | `GET /v1/console/documents`, `/documents/{id}` within the user's document types; every view recorded. |
| **Managers and seats** | `GET /v1/console/managers`; group detail adds seat counts and the ledger. |
| **Statistics** | Question, course and outcome statistics as the satellite holds them, small groups hidden. |
| **Requests** | `POST /v1/console/requests`, `GET /v1/console/requests/{id}`: placed in the satellite's queue, answered after the Sun's push. |
| **Feed** | New item types for the above. Format 1 readers keep working and ignore types they don't know. |

---

## 9. Changes to ingestion

### 9.1 Intake (NexusLMS → Sun), format 2

New event types in `POST /v1/events`:

| Event | Carries |
|---|---|
| `profile.changed` | The student's profile field values (shared keys where mapped), and contact changes made by the student. |
| `contact.support_changed` | A support change: who, how the student was validated, why. |
| `password.temporary_set` | That an admin set a temporary password (never the password). |
| `document.added`, `document.replaced`, `document.reviewed`, `document.deleted` | Type, facts and fingerprint; the file follows separately. |
| `certificate.issued` | The certificate's details and fingerprint; the file follows separately. |
| `manager.assigned`, `manager.removed` | Group managers and their groups. |
| `seat.added`, `seat.taken_back`, `seat.assigned`, `seat.claimed`, `seat.returned` | The seat ledger. |
| `consent.given`, `consent.withdrawn` | Disclosure terms version. |
| `settings.applied`, `settings.refused` | Which shared-field, document-type and override versions the school applied, and refusals with reasons. |

New calls:

| Call | Purpose |
|---|---|
| `POST /v1/students/lookup` | On enrollment: new or returning, and the record for a returning student. |
| `GET /v1/students/{id}/changes` | The refresh: what changed for a student since the school's last call. |
| `PUT /v1/files/{fingerprint}` | Upload a document or certificate file (resumable). |
| `GET /v1/files/{fingerprint}` | Fetch a file for a student enrolled at the school. |
| `GET /v1/shared/fields`, `/shared/document-types`, `/overrides` | NexusLMS collects the shared lists and its opted-in overrides. |
| `GET /v1/requests`, `POST /v1/requests/{id}/result` | NexusLMS collects requests for its school and reports results. |

### 9.2 Sun → satellite (new)

| Call (made by the Sun, on the satellite) | Purpose |
|---|---|
| `POST /v1/push` | The push: changes since the satellite's position, and answers to requests. Its response carries the satellite's request queue. |
| `PUT /v1/push/files/{fingerprint}` | Files the satellite is allowed. |

Signed with a key per satellite. Decision 28 changes so that a Sun may
call **its satellites only**, never NexusLMS or a console.

### 9.3 NexusLMS changes

- **School Settings → NexusDMZ:** which fields and document types go; the
  override opt-ins; applied versions and refusals.
- **Enrollment:** the new-or-returning look-up; a returning student's Sun
  record placed in their dashboard; refreshes on each call.
- **Student dashboard:** what the Sun knows about them, the disclosure
  terms, and (proposed) their access history.
- **Users → Edit:** contact details read-only for staff on Sun-connected
  schools, with a **support change** action that asks how and why; a
  temporary password always emails the student.
- **Act-as:** no Sun data (proposed).
- **Documents and certificates:** sent as files.
- **Groups:** a permanent group UID; managers and the seat ledger sent as
  events.
- **`dmz:load`:** also sends profile values, managers, seats, documents
  and certificates, in bulk.

### 9.4 File ingestion (intent/31)

- **School spreadsheet:** the Profile fields and Document types sheets can
  name the **shared key** each local field maps to.
- **Course packages:** unchanged. Questions keep their serials, which is
  what lets the Sun compare statistics across schools.

---

## 10. Features and benefits

| Feature | Benefit |
|---|---|
| One Sun per provider per field | All of a provider's schools add up to one record per student; competitors' data never mixes. |
| Sun as the central store | Auditors and credentialing agencies check one place, including certificates and documents; records outlive any one school. |
| Satellites as filtered mirrors | Each company or agency physically holds only what it may see. |
| No console on the Sun; one-way push | The Sun has no public read surface and accepts nothing from satellites or consoles. |
| Request queue | Agencies get exactly the students and documents they ask for, without breaking the one-way flow. |
| Students move freely | A returning student is recognised at any of the provider's schools; their history follows them. |
| Consent once, satellites invisible | Simple for students; the agreement covers every view. |
| NexusLMS autonomous | Schools never stop because the Sun or a satellite is down. |
| Owner-only changes | Grades can't be altered from another school; contact details stay the student's. |
| Staff-misuse safeguards | A school admin can't use a student's account to mine or corrupt the field record; the student is told of every password reset. |
| Configurable levels | Hal's DaVinci tiers out of the box, with room to add levels. |
| Queued exchange everywhere | Offline delays only delay; nothing is lost. |

---

## 11. Who manages what

| Who | Manages |
|---|---|
| **Authorized provider** | Owns the Sun for each field; the agreements with companies and agencies. |
| **DMZ manager** | Registering schools and satellites; subscriptions and push intervals; validation fields and match review; levels and operators' scope; shared fields, document types and overrides; disclosure terms; reports and exports; reversing support changes; purges. |
| **NexusLMS school admin** | The school's settings and fields; what the school sends; override opt-ins; temporary passwords (student notified). |
| **NexusLMS school staff (support)** | Students, grades, enrollments, identity checks, document review; validated account recovery. |
| **Group managers** (in NexusLMS) | Assigning seats and enrolling students in their groups; never editing students. |
| **Students** | Their contact details and own profile fields; their documents; agreeing to the terms; seeing what the Sun knows. |
| **Companies and agencies** | Their satellite's users, through LEXaiNOVA, within the levels the DMZ manager allows. |
| **Auditors and regulators** | All Sun data, through the reporting features (and/or an auditor satellite). |
| **LEXaiNOVA (Hal and Luis)** | The consoles, on the satellite API; DaVinci sign-in for console operators. |
| **The NexusLMS team** | Building NexusLMS and NexusDMZ (Sun and satellite roles); hosting arrangements. |

---

## 12. How this fits the AI agent blueprint

Hal's AI support and operations agent blueprint
(`docs/nexus_ai_agent_blueprint.md`; our review:
`docs/nexus_ai_agent_blueprint_review.md`) put the agent inside the DMZ
acting on NexusLMS. Under this proposal:

| Blueprint piece | Where it lands |
|---|---|
| **Sponsor (manager) copilot: questions** | A **LEXaiNOVA console feature** reading the sponsor's satellite. |
| **Tenant isolation for the copilot** | Enforced by the satellite: the copilot reads **as the signed-in user** (`as=` required), so no prompt can widen what it sees. |
| **Copilot actions** (cohort nudge, resend a link) | **Requests** through the satellite's queue, checked and applied by NexusLMS. |
| **"Actions the AI must never perform"** | The same list as "never through requests" (5.3), enforced by NexusLMS. |
| **Exam integrity** | Copilot accounts get no question-content data type, so question wording is never in reach. |
| **Learner support agent** | Stays in NexusLMS (Messages, intent/29). |
| **Complaints and CAPA** | Signals calculated at the Sun (4.9), read by the Governance Engine from a satellite. |
| **Student data sent to an AI model** | The agreement and the DMZ manager must allow it per satellite, like any other sharing. |

---

## 13. How this fits Hal's AeA specs

Hal sent two specs on 8 December 2026: **AEA-SPEC-ANALYTICS-001** (two
dashboards, Six Sigma telemetry, ISO 29993/29994/13053/20748-4) and
**AEA-SPEC-IAM-001** (DaVinci Cipher four-tier sign-in, masked personal
data, step-up unmasking). Both are in `docs/`.

| Spec point | Under this proposal |
|---|---|
| Internal Command Center + external Client/Sponsor portal | An **operations satellite** for the provider's staff; **company satellites** for sponsors. |
| NexusLMS calculates metrics and pushes CAPA to gov.lexainova.com | **Changed:** nothing in NexusLMS calls out. Metrics are calculated at the Sun (4.9); the Governance Engine reads signals from a satellite. (Decided data flow, 3.3.) |
| Live defensive-tactics and range data from a field app; surveys | Could feed the Sun as **registered sources** like schools (open question 3). Needed for end-to-end pass rates. |
| `client_short_code` tenant scoping | A satellite per company, plus each company's place in the Sun. |
| Zero cost leak | Cost and margin data never enters the Sun. |
| Small groups hidden (n < 5) | Enforced by each satellite, including across merged satellites (5.4). |
| Named roster for a sponsor's own employees | Allowed in the company satellite's subscription. |
| Export audit log with fingerprints | The Sun's export record (4.8). |
| DaVinci four tiers | The **configurable levels** (5.4). **Proposed:** DaVinci governs console operators on satellites; NexusLMS keeps its own sign-in for school staff and students. |
| Masked by default, step-up unmasking | Satellite-side display rules per level, with LEXaiNOVA handling the step-up. |
| Version stamps, objective mapping, attempt-integrity fields | **NexusLMS gaps** to send to the Sun: course and exam versions, a statute reference on objectives, how identity was checked, too-fast attempts, device. Pre-tests to measure learning gain. |
| ISO scope | Widened from the earlier ISO 29993 gap plan to 29994, 13053 and 20748-4. |

---

## 14. Decisions this would change

| Decision | Change |
|---|---|
| 7 | From "one DMZ per family of schools" to **one Sun per authorized provider per field of study**, with satellites. |
| 22 | A strong match on the DMZ manager's validation fields links students automatically; weaker matches are reviewed. |
| 28 | The Sun **pushes to its satellites** (never calls NexusLMS or a console). NexusLMS collects returning-student records, refreshes, files, shared lists, overrides and requests on its own calls. |
| 30 | **The Sun becomes the authoritative central store** (including documents and certificates). NexusLMS keeps all its data and stays autonomous; only the owning school changes a grade. |
| 33 | Extended: satellites enforce each operator's level and scope; levels are configurable. |
| 5 | Unchanged unless console requests (5.3) are approved, in which case a seat may *start* as a request, still made by NexusLMS. |
| 2026-12-07 draft | **Linked DMZs are replaced** by the Sun and satellites. "Originals stay in NexusLMS only" is replaced by the Sun as document store. |
| New | Consent once at the Sun; satellites invisible to students. |
| New | Contact details belong to the student; school support changes are validated, logged and reversible by the DMZ manager; temporary passwords always notify the student. |

---

## 15. Open questions

1. **Who writes the shared field list:** the DMZ manager (proposed) or a
   lead school?
2. **Regulatory floors:** set by each school admin, or fixed per state in
   NexusLMS?
3. **Other sources into the Sun:** may a field app (range,
   defensive-tactics) and survey tools feed the Sun as registered sources?
4. **Auditors and regulators:** a reporting dashboard on the Sun, an
   auditor-type satellite, or both?
5. **Cross-provider and cross-field moves:** how is a "case by case" move
   carried out (a one-off transfer between Suns, approved by both
   providers and the student)?
6. **Satellite push intervals:** defaults, and whether a waiting request
   brings a push forward.
7. **Console requests (5.3):** wanted at all? If so, which actions?
8. **Students with sponsors:** sponsorship periods and what a new sponsor
   sees of earlier history.
9. **Hosting:** where each Sun and satellite runs, and who operates them
   for the provider.
10. **DaVinci and NexusLMS sign-in:** DaVinci for console operators only
    (proposed), or adopted for NexusLMS staff too?
11. **The AI copilot:** may satellite data be sent to an AI model at all?
12. **Statistics:** per question only, or also per course, school, month,
    and the full AeA metric set?

---

## 16. Suggested build order

1. **The Sun's student record:** the new-or-returning look-up, refreshes,
   owner rules, matching with validation fields and review.
2. **Safeguards in NexusLMS:** contact details locked to the student,
   support changes, temporary-password notice, act-as without Sun data.
3. **Documents and certificates to the Sun** (file requests, types,
   encryption, view record, retention).
4. **Satellite role:** subscriptions, the push, rebuild, console format 2
   with per-user levels.
5. **The request queue** (credentialing first).
6. **Shared field list, document types and setting overrides.**
7. **Groups, managers and seats.**
8. **Reports and exports; analytics at the Sun.**

Each step ships to the aisa test DMZ first. server4 is untouched.
