# NexusDMZ intake API (format 1)

For NexusLMS schools only. NexusLMS calls NexusDMZ; NexusDMZ never calls out
(NexusLMS intent/32 decision 28). Consoles read with the console API,
`docs/api/console.md`.

Base URL: the DMZ's address, for example `http://localhost:8090` in
development. Every path starts `/v1`. Every body is JSON and carries
`"format_version": "1"`.

## Signing

Each request carries four headers:

| Header | Value |
|---|---|
| `X-NexusDMZ-Key` | The school's key ID (from the DMZ admin pages, School → Keys). |
| `X-NexusDMZ-Timestamp` | Unix seconds. Refused when more than 300 seconds from the DMZ's clock. |
| `X-NexusDMZ-Nonce` | 16–64 random characters, never reused (replays are refused). |
| `X-NexusDMZ-Signature` | Lower-case hex HMAC-SHA256, keyed with the school's secret, over the string below. |

The signed string is these five parts joined by a newline (`\n`):

```
<timestamp>
<nonce>
<METHOD>          e.g. POST
<path>            e.g. /v1/events (no host, no query string)
<body>            the exact bytes sent; empty for GET
```

Refusals are `401` with `{"error": "unsigned" | "stale_timestamp" |
"bad_nonce" | "unknown_key" | "bad_signature" | "replayed"}`. A revoked
key, or a suspended school, is `unknown_key`.

**Keys:** a school may hold two live keys. To rotate, issue a new key, put it
in NexusLMS, then revoke the old one. A secret is shown once, when issued.

## `GET /v1/ping`

Checks the connection. `200 {"ok": true, "school": "<school uid>"}`.

## `POST /v1/students/register` (decision 21)

```json
{ "format_version": "1", "lms_user_id": 5896, "first_name": "Jordan", "last_name": "Madore",
  "email": "jordan@example.com", "phones": ["(713) 555-0101"] }
```

Answer:

```json
{ "dmz_student_id": "dmz_01kx…", "match": "new", "possible_duplicate": false }
```

- `match: "known"` means the DMZ already knew this person, from this school
  or another one on the DMZ.
- A known person arriving on a **new** NexusLMS login is
  `possible_duplicate: true`. NexusLMS clarifies it (decisions 22–24); the
  DMZ never merges or refuses logins.
- Registering the same login again refreshes the names and contacts and
  returns the same ID.

**Matching rules** (decision 32):

1. First name, last name, email and phone all the same: the same person.
2. First name, last name and phone the same, email different: also the same
   person.

Names ignore case and spacing. Emails are compared lower-case. Phones are
compared as digits, with `1` added to 10-digit numbers. Any of a person's
phones or emails may match. No phone means no match.

**Linked accounts** (NexusLMS conjoined schools, intent/34 stage 3,
2026-12-10): a student at conjoined schools has one login per school, all
one account. Their registrations add:

```json
{ "account_link": "01kx…", "linked_logins": [ { "school_uid": "01ab…", "lms_user_id": 812 } ] }
```

A new login with a link is the person of any login already registered with
the same `account_link`, or of any of its `linked_logins`, whatever its
names, email or phone, and is **never a possible duplicate**. Logins of one
person with the same link clear each other's duplicate flag. Without a
link the matching rules above are unchanged.

## `POST /v1/events`

Up to 500 events per request:

```json
{ "format_version": "1",
  "events": [
    { "id": "lms-evt-000123", "type": "question.answered", "occurred_at": "2026-11-28T15:04:05Z",
      "payload": { "dmz_student_id": "dmz_01kx…", "lms_user_id": 5896, "lms_enrollment_id": 19430,
                   "serial": "GCC-Q-000123", "version": 2, "correct": true, "seconds": 14, "kind": "exam" } }
  ] }
```

- `id` is the sender's own event ID, unique per school. Sending an event
  again is answered `duplicate` and changes nothing, so retries are safe.
- Each event is answered on its own: `accepted`, `duplicate`, or `rejected`
  with `reason`: `unknown_type`, `forbidden_field` (see below), or
  `invalid_payload` with the field errors.
- `occurred_at` is when it happened in NexusLMS. Events are applied in that
  order, so a late arrival never moves an enrollment back.

Every event's payload carries `dmz_student_id` and `lms_user_id`.

| Type | Payload (besides the student) |
|---|---|
| `group.joined` | `lms_group_id`, `group_name`, `company_id` (none = independent). Joining closes the student's previous group. |
| `group.left` | `lms_group_id` |
| `enrollment.created` | `lms_enrollment_id`, `lms_course_id`, `course_code`, `course_title`, `company_id`, `ean`, `status`, `enrolled_at`, `expires_at`, `shared` (null when the school does not ask for consent, else false until the student shares it) |
| `enrollment.status_changed` | `lms_enrollment_id`, `status`, `final_score` (0–100), `expires_at`, `ean`, `shared`, `steps_completed`, `steps_total` (2026-12-19; also on `enrollment.created`) |
| `enrollment.progress` | `lms_enrollment_id`, `steps_completed` (no more than `steps_total`), `steps_total`: the course's top-level steps done (2026-12-19); `progress_pct` (0–100, optional, 2026-12-20): the percentage the student sees, by lesson play time (also on `enrollment.created` and `enrollment.status_changed`); the latest `occurred_at` wins |
| `enrollment.sharing_changed` | `lms_enrollment_id`, `shared` (true/false), `agreement_version`: the student's consent on one course (NexusLMS intent/34 stage 5); a later decision wins, an older one arriving late changes nothing |
| `question.answered` | `lms_enrollment_id`, `serial`, `version`, `correct`, `seconds`, `kind` (`exam`, `practice` or `quiz`) |

**Never sent** (refused as `forbidden_field` at any depth): identity-check
answers, passwords and sign-in secrets, and staff notes.

## `PUT /v1/bank/questions`

Up to 500 questions per request, by serial and version:

```json
{ "format_version": "1",
  "questions": [
    { "serial": "GCC-Q-000123", "version": 2, "objective_code": "POL-01", "concentration_code": "POL",
      "content": { "type": "multichoice", "text": "Which page…", "options": [ … ], "answer": "…",
                   "translations": { … }, "explanation": "…" } }
  ] }
```

A version already held is left unchanged: versions never change, and a
change is a new version number. Answer: `{"received": n, "new_versions": n}`.
Only privileged console accounts will see question content (decision 19).

## `GET /v1/companies`

The companies on this DMZ, for NexusLMS to cache (decision 34):
`{"companies": [{"company_id": "HARBOR", "name": "Harbor Insurance"}]}`.

## Round 3: catalog, enrollment inbox, profile values (Sun)

Signed with the school's key like everything above. NexusLMS calls these in
its cycle (`dmz:cycle`); the Sun never calls in.

- `PUT /v1/catalog` with `{"catalog": {"courses": [...], "packages": [...],
  "fields": [...], "groups": [...], "unpublished_course_ids": [...],
  "unpublished_package_ids": [...]}}` → `{"changed": true|false}`. Pushed on
  to the satellites, which check enrollment lines against it.
- `GET /v1/inbox?cycle_seconds=60` → `{"items": [{"ref": "inb_…",
  "order_id", "purchaser", "source", "platform", "satellite", "lines":
  [...]}]}`. Lines carry their profile values, sensitive ones included,
  and the company's name. An item is offered again on each cycle until its
  results arrive. `cycle_seconds` tells the Sun this school's cycle (for
  `check_again_after`).
- `POST /v1/inbox/results` with `{"results": [{"ref": "inb_…", "lines":
  [{"index": 0, "status": "enrolled|seats_added|extended|refused",
  "message", "login": "new|existing", "lms_user_id", "enrollment_ids",
  "welcome_email", "company_id", "skipped_values": [{"key", "reason",
  "differs"}]}]}]}` → `{"done": 1}`. The Sun then deletes the item's
  sensitive values and raises reports for refusals and skipped values.
- `PUT /v1/students/profile` with `{"lms_user_id": 501, "dmz_student_id":
  "dmz_…", "values": {"ssn": {"value": "…", "sensitive": true}}}`: the
  student's whole profile; sensitive values are kept encrypted; an empty
  value removes it. Since 2026-12-26 it also carries `qc`, the profile
  check: `{"status": "clean"|"needs_correction", "flags": [...],
  "warnings": [...]}`, flags only, or `null` when the school has none of its
  fields. The Sun keeps it on the login and passes it to satellites with the
  student.
- Inbox lines `certificate_fields` and `profile_correction` (2026-12-26) are
  answered `ready` (with `fields`, which the Sun strips from the result and
  keeps encrypted for at most five minutes), `blocked_profile_qc`,
  `correction_requested` or `refused`. See the console doc.

The path is signed without the query string.

## Round 5: groups and seats (decision 93)

Two event types in `POST /v1/events` concern a group, not a student, so they
carry no `dmz_student_id` or `lms_user_id`:

| Type | Payload |
|---|---|
| `group.updated` | `lms_group_id`, `group_name`, `company_id` (or null), `sharing`, `status` (`active` or `removed`), `managers` |
| `group.seats` | `lms_group_id`, `lms_course_id`, `course_code`, `course_title`, `total`, `used`, `remaining` (summed over the group's seat pools for that course) |

NexusLMS sends them when a group is created, renamed or removed and when its
seats change (seats added or taken back, a seat used or given back), and
`dmz:load` sends the current state. `enrollment.created` now also carries
`lms_group_id`: the group that paid for it, else the student's group.

A company link made on the Sun (`dmz:group:company`, decision 94) is kept
when NexusLMS sends the group again.

## Round 6: seats by ID (decisions 82, 87-91, 104-110)

`group.seats` also carries `owed` (seats the group owes for held
enrollments). Each seat is sent as it changes:

| Type | Payload |
|---|---|
| `seat.changed` | `seat_id`, `lms_group_id`, `lms_course_id`, `course_code`, `status` (`available`, `used`, `owed`, `filled`, `revoked`), `source`, `issued_from`, `issued_by`, `order_id`, `lms_enrollment_id`, `lms_user_id`, `used_at`, `revoked_at`, `revoked_by`, `reason`, `issued_at` |

No `dmz_student_id`: the DMZ finds the student from `lms_user_id`. The
school's inbox may also hold console seat lines: `seats` (`lms_group_id`,
`course_id`, `quantity`, `seat_ids`, `by`, `console`, `note`) answered
`seats_added`, and `seat_revoke` (`seat_id`, `reason`, `by`, `console`)
answered `seat_revoked`, or `refused` with a message.


## Instructor DMZ: practical enrollments (intent/36, stage 2, 2026-12-12)

Practical courses are graded in the field. NexusLMS sends each practical
enrollment, with its course bundle, and the student's "When and where"
choices to the **Sun**. The Sun keeps them apart from everything else and
pushes them **only to instructor DMZs** (`dmz:satellite:add … --instructor`),
never to a satellite (intent/32 decision 125). Instructor API: 4.3b and 4.4.

### `PUT /v1/practical/enrollments`

Up to 100 per call; send one again whenever its lessons, status or student
name change. Keyed by the school and `lms_enrollment_id`.

```json
{ "format_version": "1", "enrollments": [ {
  "lms_enrollment_id": 501, "code": "K7M4-9X2P-QR8D", "status": "open",
  "customer_id": "cust-41",
  "student": { "first_name": "Jordan", "last_name": "Example" },
  "course": { "id": 41, "title": "Live Practicals: Level III" },
  "lessons": [ { "lesson_id": 9001, "version": 3, "title": "Live-fire range (B-27)",
    "template": "range_b27", "expected_hours": 2, "retests_allowed": ["7d0f6a2e-…"],
    "required_documents": ["release_rel_001", "host_range_waiver"],
    "items": [ { "key": "range_qualification.b27_score", "label": "B-27 score", "kind": "score",
                 "max": 250, "pass_mark": 175, "required_to_pass": true, "client_visible": true } ] } ],
  "updated_at": "2026-12-12T17:00:00Z" } ] }
```

- `code`: the practical code, `XXXX-XXXX-XXXX` (capitals and digits).
- `status`: `open`, `closed` (finished) or `withdrawn`.
- Item `kind`: `pass_fail`, `rating`, `score`, `number`, `hours`,
  `attachment`, `note`; optional `max`, `pass_mark`, `min`, `document_type`.
- **Only these fields are kept.** Anything else sent is dropped, so nothing
  about the student beyond name and email reaches the instructor DMZ.
- Answer, per enrollment: `created`, `updated`, `unchanged`, or
  `code_in_use` (another enrollment already has that code; nothing stored).

### `PUT /v1/practical/preferences`

The student's (or staff's) "When and where" choice, sent on every change.

```json
{ "format_version": "1", "preferences": [ {
  "lms_enrollment_id": 501, "preferred_date": "2026-12-19", "alternate_date": "2026-12-20",
  "locations": ["DFW Local", "Waco / Central TX"], "entered_by": "student",
  "updated_at": "2026-12-12T17:20:00Z" } ] }
```

Answer, per record: `stored`, `unchanged`, or `unknown_enrollment` (send the
enrollment first).

**Readiness and the answer to the class (2026-12-29).** Each record may
also carry the following. Each one is left out when empty, and the values
are Hal's `/live-ready` values, kept exactly:

| Field | Values |
|---|---|
| `availability` | `Any Day / Flexible`, `Weekdays Only (Mon-Fri)`, `Weekends Only (Sat-Sun)`, `Morning Preferred (08:00-12:00)`, `Afternoon Preferred (13:00-17:00)` |
| `gear.firearm_provider` | `STUDENT`, `SCHOOL_LOANER`, `RANGE_RENTAL`, `N/A` |
| `gear.firearm_caliber` | free text, up to 40 characters (only when `STUDENT`) |
| `gear.ammo_provider` | `STUDENT`, `SCHOOL_PROVIDED`, `RANGE_PURCHASE`, `N/A` |
| `gear.eye_provider`, `gear.ear_provider` | `STUDENT`, `SCHOOL`, `RANGE`, `N/A` |
| `notes` | the student's notes for the instructor, up to 500 characters. The form asks for no medical or disability details; accommodations never come this way. |
| `rsvp` | `{ "status": "confirmed" \| "cannot_attend", "class_date": "2026-12-19", "answered_at": "…", "reminder_confirmed_at": "…" \| null }`: the student's answer for the class now set. `reminder_confirmed_at` is set when they confirmed after the day-before reminder. |

Gear is asked only on a course with a live-fire lesson. An `rsvp` is only
for the class on `class_date`. When the class moves, is cancelled or ends,
NexusLMS sends the record again without it. "I can't attend" doesn't
release the class: the instructor or the school does.

```json
{ "lms_enrollment_id": 501, "preferred_date": "2026-12-19", "alternate_date": null,
  "locations": ["DFW Local"], "hubs": ["hub_dfw"], "entered_by": "student", "updated_at": "…",
  "availability": "Weekends Only (Sat-Sun)",
  "gear": { "firearm_provider": "STUDENT", "firearm_caliber": "9mm", "ammo_provider": "RANGE_PURCHASE", "eye_provider": "STUDENT", "ear_provider": "SCHOOL" },
  "notes": "Left-handed shooter.",
  "rsvp": { "status": "confirmed", "class_date": "2026-12-19", "answered_at": "2026-12-17T15:02:00Z", "reminder_confirmed_at": null } }
```

### Results and class notices back to NexusLMS (stage 6, 2026-12-12)

The instructor DMZ never calls the Sun, and the Sun never calls NexusLMS
(intent/32 decision 52). Results ride up on the answers to the Sun's pushes
to the instructor DMZ; the Sun fetches each file by request (decision 122)
and keeps it (decision 121). NexusLMS **collects** from the Sun:

`GET /v1/practical/inbox`: up to 100 items waiting for this school, oldest
first, each offered until it is answered.

```json
{ "format_version": "1", "items": [
  { "uid": "up_01…", "kind": "result", "lms_enrollment_id": 501,
    "payload": { "lms_enrollment_id": 501, "result_id": "7d0f6a2e-…", "kind": "attempt",
      "corrects": null, "reason": null, "lesson_id": 9001, "version": 3, "attempt": 1,
      "assessed_at": "2026-12-19T15:10:00Z", "values": { "b27_score": 212 },
      "grade": "pass", "safety_dismissal": false, "items_missing": [], "mismatches": [],
      "instructor": { "name": "Sam Instructor", "licence": "F123" },
      "files": [ { "file_id": "fil_01…", "document_type": "release_rel_001", "filename": "r.pdf",
                   "content_type": "application/pdf", "size": 48211, "sha256": "…",
                   "download": "/v1/practical/files/fil_01…" } ] } },
  { "uid": "up_02…", "kind": "class_set", "lms_enrollment_id": 502,
    "payload": { "lms_enrollment_id": 502, "session_date": "2026-12-19", "location": "DFW Local" } },
  { "uid": "up_03…", "kind": "class_cancelled", "lms_enrollment_id": 503,
    "payload": { "lms_enrollment_id": 503, "session_date": "2026-12-19" } },
  { "uid": "up_04…", "kind": "class_done", "lms_enrollment_id": 504,
    "payload": { "lms_enrollment_id": 504, "session_date": "2026-12-19", "reason": "no_show" } } ] }
```

- `result`: fill the practical step's fields, load the files into the
  student's documents, and accept the kiosk's grade once complete
  (intent/36 decisions 17-19, 23). A `correction` replaces the values of
  the result it `corrects`.
- `class_set`: lock the student's "When and where" panel on that date and
  place. `class_cancelled`: the whole session was released; open it again
  (decision 28). `class_done` (2026-12-26): the student's part of the
  class is over (`reason`: `finished`, `no_show`, `rescheduled`, `released`,
  `expired`); open it again, unless a dismissal waits for the school.
- No student email is kept (2026-12-26): one sent by an older NexusLMS is
  accepted and dropped. `lessons[].retests_allowed` lists the dismissals
  (`result_id`s) a school admin allowed a retest for.
- An item is offered only once all its files are at the Sun.

`GET /v1/practical/files/{file_id}`: the file's bytes (check the size and
SHA-256). Only files of this school's items.

`POST /v1/practical/inbox/answers`:

```json
{ "format_version": "1", "answers": [
  { "uid": "up_01…", "status": "recorded", "outcome": "passed",
    "recorded_at": "2026-12-19T17:02:11Z", "certificate_issued": true },
  { "uid": "up_02…", "status": "received" } ] }
```

- `status`: `received` (taken; a class notice, or a result not decided
  yet), `recorded` (needs `outcome`: `passed`, `retest_needed` or `held`),
  `awaiting_approval` (a correction after a certificate), `refused` (needs
  `reason`).
- A result can be answered again later (`received`, then `recorded`).
- Answers on results go back down to the instructor DMZ on the Sun's next
  push, where the instructor and the kiosk see them (instructor API 4.7).
- Answer: `accepted` and the `unknown` uids.

## Certificates: notice, then the redacted copy (NexusLMS intent/37, 2026-12-15)

`certificate.changed` (in `POST /v1/events`) describes the certificate:
`version`, `certificate_name`, `course_code`, `course_title`,
`completed_on`, `instructor` (`name`, `licence`), `ean`,
`official_sha256`, and `redacted` (`sha256`, `size`, `content_type`,
`fields_redacted`). No sensitive value is ever in it.

After the notice has been accepted, NexusLMS sends the redacted copy:

### `PUT /v1/certificates/{lms_certificate_id}/file`

Signed as every intake call (the signature covers the raw PDF bytes).
Header `X-Certificate-Version: 1`, body the PDF (`Content-Type:
application/pdf`, at most 20 MB).

- `200 {"status": "stored", "version": 1, "sha256": "…", "received_at": "…"}`:
  the receipt; sending the same file again gives it again.
- `409 {"status": "refused", "code": "notice_not_received"}`: send the
  notice first; `409 … "version_mismatch"`: the Sun has another version's
  notice; `422 … "file_mismatch"`: size or SHA-256 isn't what the notice said.

The Sun then pushes the file to the cluster satellites that may see the
student (`certificate_file` items), whose consoles download it
(console.md 8.6).

## Round 11: a student switched off or on (2026-12-17)

`student.status` (in `POST /v1/events`): a student's login at the school
switched off or on (NexusLMS intent/32 decision 148). Payload: the
student fields, `active` (boolean, required), `source` (`dmz`, `lms`,
`cleanup` or `load`), `reason`, `category` (the console's removal reason
category) and `by` (optional). NexusDMZ keeps it on
the school login (an older one arriving late is ignored), shows it on the
console student read and puts it in the feed. NexusLMS sends one for each
of the student's logins at the conjoined schools, since they switch
together.

The inbox (`GET /v1/inbox`) also carries the console's round 11 lines,
`enrollment_revoke` and `student_status`; NexusLMS answers them with
`removed`, `already_removed`, `objection`, `deactivated`, `activated`,
`unchanged` or `refused` (docs/api/console.md, "Students").

## Range hubs (round 10, 2026-12-13)

**`GET /v1/practical/hubs[?hash=]`** (school-signed, the Sun): every
company code's active hubs, and RETAIL. With the `hash` of the last answer
and nothing changed: `{"format_version":"1","hash":"…","unchanged":true}`.

```json
{ "format_version": "1", "unchanged": false, "hash": "…",
  "lists": { "LNS": [ { "hub_id": "hub_01…", "name": "DFW Local", "town": "Dallas", "kind": "local", "address": "…" } ] },
  "retail": [ { "hub_id": "hub_01…", "name": "Eagle Gun Range", "town": "Lewisville", "kind": "local", "address": null } ] }
```

NexusLMS offers the list of the enrollment's code (the first 3 letters of
its EAN), or RETAIL when it has none or the code has no list.

**Practical enrollments and choices.** `PUT /v1/practical/enrollments`
takes `company_code` (3 letters, or null for RETAIL); dispatch keeps each
class to one code and seats a student only at hubs of their code or
RETAIL. `PUT /v1/practical/preferences` takes `hubs`: the chosen hub IDs in
the order of `locations`. Choices from a school's own list (no hub IDs) are
still matched by name to the instructor DMZ's local locations. A `class_set`
notice back to NexusLMS carries `hub_id`.

**Instructor DMZ.** The Sun's batch carries `hubs` (every hub changed since
the last push, with `status`); they become the DMZ's locations (Admin →
Locations shows hub, company code and type; they can't be added or renamed
there). A removed hub is no longer used for new classes.

**Satellites.** The Sun's batch `meta.company_codes` designates the
satellite; its `hub` items carry the lists of those codes and RETAIL; the
satellite's answer hands up `hubs` changed there. Students go to a
designated satellite when they hold an enrollment with one of its codes,
or one with no code (RETAIL).

