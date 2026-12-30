# NexusDMZ instructor API: guide for the field kiosk

**Format 1. Draft written 12 December 2026 for review by Hal and Luis.
Built (12 Dec, nexusdmz, not deployed): sections 2–4.7: client keys,
instructor accounts and sign-in (stage 1), enrollments from the Sun
(stage 2), lookup, claims, sessions, the package, results, files and status
(stage 3), dispatch (4.8, stage 4), results and class notices up to the
Sun and NexusLMS with its answer back (`at_sun`, `recorded`, stage 6). The
NexusLMS side (recording results in the course) is not built yet.** Decisions behind it: NexusLMS `intent/36` (practical lessons and
the instructor DMZ) and `intent/32` round 9 (moving files), with Hal's
`AEA-SPEC-INST-001 v2.1` decisions Q1–Q13. Anything marked *proposed* is
ours to settle with you before it is built.

**For:** the 4-mode field kiosk and portal (Luis), and any other app a field
instructor uses. The instructor DMZ's own web pages use the same rules.

---

## 1. Where you connect

- **One instructor DMZ for all field instructors:**
  `https://instructordmz.lexainova.com` (test host on aisa until it moves
  with the other DMZs). Never the Sun, a satellite or NexusLMS.
- **NexusLMS defines what is assessed.** A practical course is made of
  **practical lessons**; each lesson lists its **items** (what is scored)
  and its rule for passing. When a student is enrolled, the Sun sends the
  enrollment and its practical lessons to the instructor DMZ.
- **The instructor finds the enrollment, claims lessons, assesses, and
  uploads results.** The results go to the Sun, and NexusLMS records them
  against the student's course. Passing completes the lesson; course
  completion and certificates follow in NexusLMS.
- **Not here:** sessions, rosters, relays, bulk check-in stamps, sales,
  walk-in payment and ADA stay in your app (Hal Q11). A walk-in becomes an
  enrollment first, through the onboarding API (`enrollments.md`), and is
  then found here like any other.

## 2. Two keys: your app and the instructor

Every call carries **both**:

| Header | What it is | Issued by |
|---|---|---|
| `Authorization: Bearer <client key>` | Your **app** (one key per kind of device) | The DMZ administrator, privately |
| `X-Field-Session: <session token>` | The **instructor** signed in on it | This API, at sign-in (section 4) |

**Client keys say what the device may keep** (*proposed*):

| Client key kind | Hal's mode | Offline packages |
|---|---|---|
| `aea_kiosk` | Mode 2, AeA's own laptops | Allowed (internal instructors only) |
| `web_portal` | Modes 1 and 3, any browser | Never stored |
| `phone` | Mode 4, internal phone app | Never stored; upload queue only |

Keep the client key on your server or in the device's secure store, never
in page source, logs or tickets. HTTPS only. A lost key is revoked on the
instructor DMZ's **Clients** page.

## 3. Instructors

- **Every instructor has their own account** (no shared accounts, Hal Q2),
  created by EXEC-OPS on the instructor DMZ with: name, email, TX DPS
  licence numbers (PSB, and LTC since 2026-12-29), **internal or external**
  (Hal Q1), and status. Both licence numbers are stamped on every result
  they upload. Accounts normally come from the governance suite's Kiosk
  dashboard through the provisioning API (docs/api/provisioning.md).
- **Sign-in is email, password and an authenticator app code (TOTP).**
  An instructor sets up the authenticator on their first sign-in to the
  instructor DMZ's web pages.
- **External instructors** see only enrollments they have claimed, and
  cannot use `aea_kiosk` or `phone` clients (Hal Mode 3 and 4 rules).
- **An instructor sees nothing about a student beyond the enrollment:**
  name, enrollment code, school, company code, course, its practical
  lessons. Never SSN, driver's licence number, date of birth, contact
  details, ADA or costs (Hal Q4, Q7).

## 4. Endpoints

All paths start `/v1/field`. Bodies are JSON unless stated.

| Call | Purpose |
|---|---|
| `POST /session` | Sign in: email, password, TOTP code. Returns a session token. |
| `DELETE /session` | Sign out. |
| `GET /me` | The signed-in instructor and what their client may do. |
| `POST /enrollments/lookup` | Find an enrollment by its code (and last name). |
| `POST /claims` | Claim one or more lessons; returns the package (course bundle). |
| `GET /claims` | My claims (EXEC-OPS: everyone's). |
| `GET /claims/{claim_id}/package` | Download the package again. |
| `DELETE /claims/{claim_id}` | Release a claim. |
| `POST /sessions` | Claim lessons for a whole class at once; returns one session package. |
| `GET /sessions/{session_id}/package` | Download the session package again. |
| `DELETE /sessions/{session_id}` | Release every claim the session still holds. |
| `GET /offers` | Proposed classes at my locations (dispatch, 4.8). |
| `POST /offers/{offer_id}/claim` | Claim a proposed class: the first to claim gets it. |
| `POST /results` | Send results, one or many (an offline laptop sends its batch). |
| `PUT /files/{file_id}` | Upload an attachment the DMZ asked for. |
| `GET /results/{result_id}` | Where a result is: received, filed, recorded in NexusLMS. |

### 4.1 Sign in: `POST /session`

```json
{ "email": "instructor@example.com", "password": "…", "totp": "123456" }
```

Answer:

```json
{
  "session_token": "fs_…",
  "expires_at": "2026-12-12T23:00:00Z",
  "idle_minutes": 15,
  "instructor": { "id": "ins_01…", "name": "Sam Instructor",
                  "licence_no": "F0000000", "ltc_licence_no": "0000000", "type": "internal" },
  "client": { "kind": "aea_kiosk", "offline_packages": true }
}
```

- A session lasts **12 hours**, and ends after **15 minutes** without a
  call (Hal Mode 3). *Proposed.*
- Five wrong attempts lock the account for 15 minutes; EXEC-OPS can unlock.
- An external instructor on an `aea_kiosk` or `phone` client is refused
  (`403 client_not_allowed`).

### 4.2 Find an enrollment: `POST /enrollments/lookup`

```json
{ "code": "K7M4-9X2P-QR8D", "last_name": "Example" }
```

- `code` is the student's **enrollment code**, on their NexusLMS dashboard
  (with a QR code) and in their welcome email (Hal Q3). Codes are 12
  letters and digits in groups of four; case and dashes don't matter.
- `last_name` is **required when the code is typed** and may be left out
  when it was **scanned** from the QR code (`"scanned": true`). *Proposed:*
  this keeps a typed guess from finding anyone.
- A wrong code and a wrong last name give **the same answer**
  (`404 not_found`), so neither can be guessed one at a time. Ten misses in
  an hour lock the instructor's lookups (`423 locked`) until EXEC-OPS
  unlocks them. Every lookup is audited.

Answer:

```json
{
  "code": "K7M4-9X2P-QR8D",
  "student": { "first_name": "Jordan", "last_name": "Example" },
  "school": { "id": "01m9b3wwqg82chmfcjnc1b3eg9", "name": "HarkinsSecurity.com (DT/Range)" },
  "customer_id": "cust-41",
  "course": { "id": 41, "title": "Level III Live Practicals" },
  "lessons": [
    { "lesson_id": 9001, "version": 3, "title": "Live-fire range (B-27)",
      "status": "available" },
    { "lesson_id": 9002, "version": 1, "title": "Defensive tactics",
      "status": "claimed", "claimed_by": "Pat Instructor" },
    { "lesson_id": 9003, "version": 2, "title": "Handcuffing and restraints",
      "status": "passed" }
  ]
}
```

`status` is `available`, `claimed` (by someone, name only), `mine`,
`awaiting_record` (uploaded, not yet in NexusLMS), `retest_needed`,
`held` (a safety dismissal waiting for the school), or `passed`.

### 4.3 Claim lessons: `POST /claims`

```json
{ "code": "K7M4-9X2P-QR8D", "last_name": "Example", "lesson_ids": [9001, 9002] }
```

- The enrollment is found as in a lookup (4.2): the last name, or
  `"scanned": true`; misses count toward the same lock.
- `lesson_ids` is a list, or `"all_available"`. Add `"session_id"` to put
  the claims in a session you opened (4.3a), for a walk-in.

- **One active claim per lesson** (Hal Q5). An instructor doing the whole
  course claims every lesson. Each lesson is claimed or refused on its
  own: the answer lists both.
- A claim **expires** after **7 days** unless results arrive (*proposed*;
  EXEC-OPS can change it), and is released by its instructor or EXEC-OPS.
- Claiming a `retest_needed` lesson starts the next attempt.

Answer (`201`, or `409` when nothing could be claimed): `refused`, each
with `lesson_id` and `code` (`already_claimed` with `claimed_by`,
`no_such_lesson`, `lesson_passed`, `lesson_held`, `lesson_awaiting_record`,
`enrollment_closed`), and **`package`** (4.4) for the lessons claimed.
Claiming a lesson you already hold gives the same claim back.

- `GET /claims`: your live claims and those with results sent.
- `DELETE /claims/{id}`: `204`, or `409 claim_has_results` once results
  have arrived. Optional body `{"reason": "no_show" | "rescheduled" |
  "released"}` (default `released`): neutral words only, never a medical
  or ADA reason. When it was the student's last open lesson in a
  dispatched class, NexusLMS is told (`class_done`, 4.8).
- A claim is released by itself **7 days after the session date** if no
  result came (checked every 15 minutes), with the same notice
  (`reason: "expired"`).

### 4.3a Claim a whole session: `POST /sessions`

For Hal's Stage 1 (planning): the instructor claims lessons for every
student on the class roster in one call, and downloads one package for the
whole class before leaving for the range. The rules for a single claim
apply to every student in it; nothing here lets an instructor see more.

```json
{
  "label": "DFW range day",
  "session_date": "2026-12-14",
  "students": [
    { "code": "K7M4-9X2P-QR8D", "last_name": "Example", "lessons": "all_available" },
    { "code": "B2H8-6T4M-WQ3C", "scanned": true, "lessons": [9001, 9002] },
    { "code": "M5R2-8C7N-JP4X", "last_name": "Sample", "lessons": "all_available" }
  ]
}
```

- Up to **40 students** per session.
- Each student needs their **code and last name** (or `"scanned": true`),
  exactly as a single lookup does. Misses count toward the same lock (ten
  in an hour), so a roster can't be used to try codes.
- `lessons` is a list of lesson IDs, or `"all_available"` for every lesson
  of that enrollment nobody else holds.
- Each student and each lesson is claimed or refused **on its own**; one
  refusal never stops the rest. A student who isn't found is reported as
  `not_found` at their position in the list, without saying why.
- The claims expire together, 7 days after the session date (*proposed*).
- Walk-ins on the day are added with `POST /claims` once their enrollment
  exists, and join the session if the call names it
  (`"session_id": "ses_01…"`).

Answer:

```json
{
  "session_id": "ses_01…",
  "label": "DFW range day",
  "session_date": "2026-12-14",
  "expires_at": "2026-12-21T23:59:59Z",
  "store_offline": true,
  "students": [
    { "position": 0, "status": "claimed", "package": { "…": "as in 4.4" } },
    { "position": 1, "status": "partly_claimed",
      "refused": [ { "lesson_id": 9002, "code": "already_claimed", "claimed_by": "Pat Instructor" } ],
      "package": { "…": "as in 4.4, the claimed lessons only" } },
    { "position": 2, "status": "not_found" }
  ]
}
```

- The **session package** is the packages of its students side by side,
  each as in 4.4. Offline storage and wiping follow 4.4 for every student;
  a student's data is wiped 24 hours after their last result is recorded.
- `DELETE /sessions/{session_id}` releases the claims the session still
  holds (results already sent stay). EXEC-OPS can release any session.
- Results are still sent per student and lesson (4.5), with
  `"session_id"` added so the DMZ can show the session's progress. A
  session closeout from the kiosk is split into those results.

### 4.3b Preferred date and locations (from NexusLMS)

This doesn't come from the kiosk: it reaches the instructor DMZ from
NexusLMS through the Sun, to feed dispatch (KIOSK-001 v1.1 §6). The student
fills in a **"When and where" panel on the practical course's card** in
NexusLMS (intent/36 decisions 27–28):

- a preferred date and an alternate date;
- one or more locations, in order, from the school's list of practical
  locations (School Settings);
- staff can enter or change it for the student from the gradebook.

The record is sent when it's first filled in and again on every change:

```json
{
  "enrollment_code": "K7M4-9X2P-QR8D",
  "school_id": "01m9…",
  "customer_id": "…",
  "course": { "id": 41, "title": "Live Practicals: Level III" },
  "student": { "first_name": "Jordan", "last_name": "Example" },
  "preferred_date": "2026-12-19",
  "alternate_date": "2026-12-20",
  "locations": ["DFW Local", "Waco / Central TX"],
  "entered_by": "student",
  "updated_at": "2026-12-12T17:20:00Z"
}
```

- The email may go out with it (decision 25). Nothing else about the
  student does.
- The customer comes from the course (`customer_id`); there is no
  3-letter company code in practical data (decision 26).
- **Locking:** the student can change it until an instructor claims a
  class with them in it. The instructor DMZ tells NexusLMS (through the
  Sun) when that happens, and the panel locks, showing the claimed date
  and place. It opens again when a retest is needed, the class is
  cancelled, or staff reschedule.
- A claimed proposed class (dispatch) gives the instructor the roster
  directly; a whole-session claim (4.3a) by codes is then only for classes
  set up by hand.

**Readiness (2026-12-29).** The lookup (4.2), each claimed student (4.3,
4.3a) and the desk's claims list carry `readiness`:

```json
"readiness": {
  "availability": "Weekends Only (Sat-Sun)",
  "gear": { "firearm_provider": "SCHOOL_LOANER", "ammo_provider": "SCHOOL_PROVIDED", "eye_provider": "STUDENT", "ear_provider": "SCHOOL" },
  "notes": "First time on a range.",
  "rsvp": { "status": "confirmed", "class_date": "2026-12-19", "answered_at": "…", "reminder_confirmed_at": "…" }
}
```

- The values are Hal's `/live-ready` values (intake.md has the lists).
  `gear` is `{}` and the others `null` when the student hasn't said.
- `rsvp` is the student's answer to the class email, for `class_date`
  only. "I can't attend" doesn't release the class; that stays the
  instructor's or the school's decision.
- The notes reach you only once you've claimed the student.

### 4.4 The package (course bundle)

The package is the course bundle of intent/32 decision 125, the one thing
the cluster sends without being asked for, and only here.

```json
{
  "package_id": "pkg_01…",
  "issued_at": "2026-12-12T15:00:00Z",
  "expires_at": "2026-12-19T15:00:00Z",
  "store_offline": true,
  "wipe_hours_after_recorded": 24,
  "code": "K7M4-9X2P-QR8D",
  "student": { "first_name": "Jordan", "last_name": "Example" },
  "school": { "id": "01m9b3wwqg82chmfcjnc1b3eg9", "name": "HarkinsSecurity.com (DT/Range)" },
  "customer_id": "cust-41",
  "course": { "id": 41, "title": "Level III Live Practicals" },
  "claims": [
    {
      "claim_id": "clm_01…",
      "lesson_id": 9001,
      "version": 3,
      "attempt": 1,
      "title": "Live-fire range (B-27)",
      "template": "range_b27",
      "pass_rule": "Every required item met; no safety dismissal.",
      "required_documents": ["release_rel_001", "host_range_waiver", "b27_target"],
      "items": [
        { "key": "b27_score", "label": "B-27 score", "kind": "score",
          "max": 250, "pass_mark": 175, "required_to_pass": true, "client_visible": true },
        { "key": "rounds", "label": "Rounds fired", "kind": "number",
          "required_to_pass": false, "client_visible": false },
        { "key": "grip_stance", "label": "Grip and stance", "kind": "rating",
          "min": 1, "max": 5, "pass_min": null, "required_to_pass": false, "client_visible": false },
        { "key": "range_safety", "label": "Range safety", "kind": "pass_fail",
          "required_to_pass": true, "client_visible": false },
        { "key": "b27_target", "label": "B-27 target photo", "kind": "attachment",
          "document_type": "b27_target", "required_to_pass": true, "client_visible": false },
        { "key": "notes", "label": "Instructor notes", "kind": "note",
          "required_to_pass": false, "client_visible": false }
      ]
    }
  ]
}
```

- **Item kinds:** `pass_fail`, `rating` (min–max, optional `pass_min`),
  `score` (max, `pass_mark`), `number`, `hours` (optional `min_hours`),
  `attachment` (a document type), `note`. Item `key`s are fixed per lesson
  version, so your screens can rely on them; a template's keys
  (`range_b27`, `live_dt`, `baton`, `handcuff`, `oc_practical`) stay the
  same across versions.
- **Draw the items from the package** where you can: a school may define
  practicals beyond Hal's five. If a screen is fixed to a template, check
  `template` and the keys.
- **Offline storage** (`store_offline: true` only for `aea_kiosk` clients
  and internal instructors): encrypt the package and any results at rest
  (AES-GCM, key not stored beside the data), and wipe them
  `wipe_hours_after_recorded` hours after `GET /results/{id}` says
  `recorded`, or at `expires_at`, whichever comes first (Hal Q4). Other
  clients keep it in memory only.
- The package never contains SSN, licence number, date of birth, contact
  details, ADA or costs.

### 4.5 Send results: `POST /results`

One result per lesson attempt. Send one, or a batch of up to 50 (an
offline laptop coming back online).

```json
{
  "results": [
    {
      "result_id": "7d0f6a2e-4b1c-4f0e-9a51-2f0c8d5e1a10",
      "claim_id": "clm_01…",
      "lesson_id": 9001,
      "version": 3,
      "kind": "attempt",
      "assessed_at": "2026-12-14T16:40:00-06:00",
      "values": {
        "b27_score": 212,
        "rounds": 50,
        "grip_stance": 4,
        "range_safety": "pass",
        "notes": "Strong second string."
      },
      "grade": "pass",
      "safety_dismissal": false,
      "files": [
        { "file_ref": "b27_target", "document_type": "b27_target",
          "filename": "target.jpg", "content_type": "image/jpeg",
          "size": 1834221, "sha256": "9f2c…" },
        { "file_ref": "rel1", "document_type": "release_rel_001",
          "filename": "REL-001.pdf", "content_type": "application/pdf",
          "size": 211004, "sha256": "41aa…" }
      ]
    }
  ]
}
```

- **`result_id`** is yours (a UUID made on the device). Sending the same
  `result_id` again with the same body is harmless; with a different body
  it is refused (`409 result_conflict`).
- **`kind`:** `attempt` (first try or a retest on a newly claimed attempt)
  or `correction` (replaces values of an earlier result: add
  `"corrects": "<result_id>"` and `"reason"`, required). After a
  certificate has been issued, a correction waits for a school admin to
  approve it in NexusLMS (Hal Q6).
- **The kiosk grades** (user, 2026-12-12). Send the instructor's
  `grade` for the lesson: `pass`, `retest_needed` or `dismissed` (with
  `safety_dismissal: true` for a range safety officer's dismissal).
  NexusLMS **accepts** the grade once the result is complete (every
  required item has a value, every required document has arrived); it
  never changes it. A grade that contradicts the lesson's rule (a `pass`
  with a B-27 under its pass mark) is accepted and flagged to staff
  (*proposed*).
- **`files` are notices, not files** (intent/32 decision 122): type,
  size and SHA-256. Strip location data (EXIF GPS) from photos **before**
  taking the SHA-256.
- A result for an older `version` is accepted and recorded against that
  version.

Answer: per result, whether it was accepted, what is still missing, the
mismatches between the values and the grade (reported, never changed), and
**the files the DMZ asks for**. One result: `201` or its error status. A
batch: `200` with each result's own answer (an `error` in place of a
`status`), so one refusal never hides the rest.

```json
{
  "results": [
    {
      "result_id": "7d0f6a2e-…",
      "status": "received",
      "items_missing": [],
      "mismatches": [ { "key": "b27_score", "value": 150,
                        "note": "Graded pass, but this required item does not meet its rule." } ],
      "files_wanted": [
        { "file_ref": "b27_target", "file_id": "fil_01…", "upload": "/v1/field/files/fil_01…" },
        { "file_ref": "rel1", "file_id": "fil_02…", "upload": "/v1/field/files/fil_02…" }
      ]
    }
  ]
}
```

A file the cluster already holds with the same SHA-256 (a release signed
once for two lessons) is not asked for again.

Refusals per result: `422 invalid` (with `errors` by field, such as
`values.b27_score`), `404 claim_not_found`, `409 claim_expired`,
`409 attempt_already_sent` (send a correction), `409 result_conflict`.
A grade of `dismissed` always comes with `safety_dismissal: true`.

#### The activity list (2026-12-13)

Send what your apps saw, and when, with each result as an optional
`activity` list. It goes into the student's **audit trail in NexusLMS**,
step by step, with the DMZ's own times (the class offered and claimed,
the lesson claimed, the instructor's sign-in and app, the result and each
file received, at the Sun, collected by NexusLMS). LEXaiNOVA consoles
see it with the result.

```json
"activity": [
  { "event": "student_checked_in", "at": "2026-12-14T08:02:11-06:00", "app": "aea_kiosk",
    "detail": { "station": "Lane 4", "check_in_method": "qr" } },
  { "event": "id_verified", "at": "2026-12-14T08:03:40-06:00", "detail": { "method": "visual" } },
  { "event": "release_signed", "at": "2026-12-14T08:05:02-06:00", "detail": { "form": "REL-001", "capture": "touchscreen" } },
  { "event": "string_scored", "at": "2026-12-14T10:41:00-06:00", "detail": { "string": 3, "score": 72 } },
  { "event": "target_photo_taken", "at": "2026-12-14T10:44:30-06:00" },
  { "event": "instructor_signed_off", "at": "2026-12-14T16:39:00-06:00" },
  { "event": "class_closed", "at": "2026-12-14T16:45:00-06:00", "app": "web_portal" },
  { "event": "release_scan_uploaded", "at": "2026-12-15T09:12:00-06:00", "detail": { "form": "REL-002" } }
]
```

- **`event`:** your name for the step, lower case: letters, digits, `_`
  and `.` (up to 60). Suggested names are above; use your own for
  anything else your apps record (sign-in and sign-out, a check-in, each
  segment scored, an upload, a sync after being offline).
- **`at`:** when it happened on the device, ISO 8601 with its offset.
- **`app`** (optional): which app saw it (`aea_kiosk`, `web_portal`,
  `phone`).
- **`detail`** (optional): up to 20 plain values (text up to 500
  characters, numbers, true/false). **Never** personal or sensitive data:
  keys naming ID or licence numbers, dates of birth, medical, health,
  disability or ADA matters, addresses, locations or GPS, biometrics,
  signatures as images, phone numbers, emails, passwords or tokens are
  refused (`422 invalid`, `errors` naming the key), and nothing in that
  batch is stored. ADA data never goes to a DMZ.
- Up to 300 entries per result. A correction carries its own list (the
  steps of the correction, such as the scan uploaded at the office).

### 4.6 Upload a file: `PUT /files/{file_id}`

The body is the file itself, with its `Content-Type`. The DMZ checks the
size and SHA-256 against the notice (`422 file_mismatch` if they differ).

- Types: PDF, JPEG, PNG. Up to **20 MB** each.
- A file can be uploaded until the claim expires.

The instructor DMZ then gives the Sun notice of the result and its files,
and the Sun fetches them (intent/32 round 9). Once the Sun has confirmed a
file (same SHA-256), the instructor DMZ deletes its copy.

### 4.7 Where is it: `GET /results/{result_id}`

```json
{
  "result_id": "7d0f6a2e-…",
  "status": "recorded",
  "outcome": "passed",
  "files_missing": [],
  "files_wanted": [],
  "recorded_at": "2026-12-14T17:02:11Z",
  "certificate_issued": false
}
```

| `status` | Meaning |
|---|---|
| `received` | Here; files still wanted (`files_missing` by `file_ref`; `files_wanted` with each `file_id` and upload path, to resume after a dropped connection). Resending the identical `POST /results` body answers the same; a body that differs at all is `409 result_conflict`. |
| `filed` | All files here; waiting for the Sun. |
| `at_sun` | The Sun has it; waiting for NexusLMS. |
| `recorded` | NexusLMS accepted the grade and loaded the fields and files. `outcome` is the grade: `passed`, `retest_needed` or `held` (a dismissal). |
| `awaiting_approval` | A correction after a certificate, waiting for the school. |
| `refused` | NexusLMS refused it; `reason` says why. |

### 4.8 Dispatch: proposed classes (`GET /offers`, `POST /offers/{offer_id}/claim`)

From the students' "When and where" choices (4.3b), Operations groups the
students waiting for a class: first by course and **date**, then at the
**location** that fits the most of them (first choice 3 points, any other
choice 1).

**The alternate date fills classes** (user, 2026-12-26). Each student
starts on their preferred date (their alternate, if the preferred has
passed). A student with an alternate date moves to it when more students
are on that date than in the class they'd leave, and it isn't full. This
repeats until nobody moves.

Each student is tagged with how well the class fits them:

| On their | First hub | Another hub they chose | A hub they didn't choose |
|---|---|---|---|
| preferred date | `EXACT_DATE_LOC1` | `EXACT_DATE_BACKUP_LOC` | `BEST_FIT_DATE_CONSOLIDATED` |
| alternate date | `ALT_DATE_LOC1` | `ALT_DATE_BACKUP_LOC` | `ALT_DATE_OTHER_LOC` |

Up to 40 students per class. Grouping again
replaces the classes nobody has claimed; claimed classes stay.

`GET /offers` lists the proposed classes at **your** locations (Operations
assigns them), from today on. Before you claim, students show as first name
and last initial:

```json
{ "offers": [ {
  "offer_id": "off_01…", "session_date": "2026-12-19", "location": "DFW Local",
  "school": { "id": "01m9…", "name": "HarkinsSecurity.com (DT/Range)" },
  "course": { "id": 41, "title": "Live Practicals: Level III" },
  "students": [ { "name": "Jordan E.", "fit": "EXACT_DATE_LOC1", "lessons": 4,
    "availability": "Any Day / Flexible", "gear": { "firearm_provider": "SCHOOL_LOANER" } } ],
  "school_supplies": { "loaner_firearms": 1, "ammo": 0, "eye_protection": 0, "ear_protection": 0 } } ] }
```

Each student shows when they're free and who brings their gear (no notes
before a claim). `school_supplies` counts what the school has to bring for
the class: students who chose `SCHOOL_LOANER`, `SCHOOL_PROVIDED` or `SCHOOL`.

`POST /offers/{offer_id}/claim`: **the first to claim gets the class.** It
opens a session (4.3a) for the date with every free lesson of every student
claimed, and answers like `POST /sessions` (`session_id`, `students` with
their packages, `location`). Later claims get `409 offer_taken`; an offer
not at your locations is `404 offer_not_found`. NexusLMS is told the
student's class is set (date and place), which locks their "When and
where" panel. Releasing the session (`DELETE /sessions/{id}`) cancels the
class and tells NexusLMS (`class_cancelled`), so the students choose again.

**The panel opens again per student** when their part of the class is over
(`class_done`): every lesson claimed for them in it has a final answer
from NexusLMS (`recorded` or `refused`), was released, or expired. Sent
once per student, with `reason` `finished`, `no_show`, `rescheduled`,
`released` or `expired`. One lesson's result alone doesn't open it.

**A dismissal stays closed.** After a `held` result the lesson can't be
claimed or dispatched until a school admin allows a retest in NexusLMS,
which sends the enrollment again with that result in the lesson's
`retests_allowed`.

## 5. Who sees what

- **The student** sees "Waiting for your practical", then "Passed" or
  "Retest needed" in NexusLMS. Never "dismissed", and nothing about
  accommodations.
- **The instructor DMZ only collects field data and talks to the kiosk**
  (user, 2026-12-12). It sends nothing to satellites or consoles.
- **Clients (satellites and LEXaiNOVA consoles)** learn the result the
  ordinary way: once NexusLMS has accepted the grade and loaded the fields
  and files, it reports the course **like any other course** to the Sun,
  which passes it to the satellites and on to the consoles. Of the
  practical's own fields, only those a lesson marks `client_visible` go
  with it, under the usual company and consent rules (Hal Q9); notes and
  individual ratings never do.
- **Files** stay at the Sun and in NexusLMS; satellites get them only on
  request (intent/32 decision 124).

## 6. Errors

| Answer | Meaning |
|---|---|
| `401 unauthenticated` | Missing or wrong client key, or revoked. |
| `401 session_expired` | Sign in again. |
| `403 client_not_allowed` | This instructor may not use this kind of client. |
| `403 not_your_claim` | The claim belongs to another instructor. |
| `404 not_found` | No enrollment for that code and last name. |
| `409 already_claimed` | Another instructor holds the lesson (`claimed_by`, name only). |
| `409 result_conflict` | The `result_id` was used with a different body. |
| `410 claim_expired` | Claim again. |
| `422 invalid` | The body is malformed; `errors` lists fields. |
| `422 file_mismatch` | The upload's size or SHA-256 differs from the notice. |
| `423 locked` | Too many failed sign-ins or lookups. |
| `429` | Too many requests; wait for `Retry-After`. |

## 7. Questions for Luis

1. Does the kiosk draw items from the package, or keep fixed screens per
   template? Either works; fixed screens only handle Hal's five lessons.
2. Is a batch of 50 results and 20 MB per file enough for a full range day?
3. Are 7-day claims and 15-minute idle sign-out right for the field?
4. Which client kinds do you need keys for first (`web_portal` for
   Phase 2A)?
5. Is typing the last name with a typed code acceptable at the range?
6. For a whole-session claim, where does your roster get each student's
   code: the student brings it (QR scan at check-in, which can't be done
   in advance), or the codes reach your Command Center ahead of time? The
   second needs us to decide who may see codes before the class.
7. Are 40 students per session and expiry 7 days after the session date
   right?
8. Is a preferred date, one alternate date and an ordered list of
   locations what dispatch needs, or should students give more dates?
