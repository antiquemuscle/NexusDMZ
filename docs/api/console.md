# NexusDMZ console API for LEXaiNOVA (format 1)

This document is for the people building **LEXaiNOVA**, the management
console. It describes everything LEXaiNOVA can read from **NexusDMZ**, and
the one thing it can write there, and how to connect.

## 1. How the parts fit

```
 NexusLMS school ─┐                          ┌──── LEXaiNOVA
 NexusLMS school ─┼──▶  NexusDMZ  ◀──────────┤
 NexusLMS school ─┘   (central store)        └──── another console
      schools send to the DMZ        consoles ask the DMZ
```

- **NexusLMS schools send** student activity to NexusDMZ, usually within
  a minute of it happening. They send:
  - students;
  - group membership;
  - enrollments and their status;
  - every question answered;
  - their question banks.
- **NexusDMZ is the central store.** It's the authoritative place for
  consoles to get this data. Consoles never talk to NexusLMS.
- **LEXaiNOVA asks NexusDMZ for what it needs.** NexusDMZ never calls out:
  there are no webhooks. LEXaiNOVA needs no open inbound port, and it can
  sit behind any firewall that allows outbound HTTPS.
- **To stay current,** LEXaiNOVA reads the feed (section 7) as often as it
  likes. Every few seconds is fine, and each read returns only what's new.
- **Everything NexusLMS sends to NexusDMZ is available to LEXaiNOVA,**
  including students' names, emails and phone numbers. Scopes and access
  rules (section 6) decide which records you see, never which fields.
- **LEXaiNOVA never writes into NexusLMS directly.** Every write is a
  request that NexusDMZ hands to NexusLMS on its next cycle, answered with a
  receipt (`202`) you read back for the result. The writes, each switched on
  per console and per user by the administrator:
  - who-sees-what rules for its own users (section 9; `manages_access`);
  - invitations, seats, company links and codes (`invitations`, `seats`,
    `links`);
  - range hubs (`hubs`);
  - student enrollments: enroll, revoke, switch off and on, change orders,
    duplicate resolution (`students`);
  - order reviews.

  The sections after section 11 describe each, in the order they were added.

## 2. Getting connected

The NexusDMZ administrator sets LEXaiNOVA up and sends you three things by
a private channel:

| You receive | Example | Notes |
|---|---|---|
| Base URL | `https://dmz.example.com` | HTTPS only in production. |
| Key ID | `ck_7q2m…` | Sent with every request. Not secret on its own. |
| Secret | 48 characters | Shown once, when issued. Keep it in your secret store, never in code or logs. |

The administrator also sets what LEXaiNOVA may have, called its **scopes**
(section 6). Until it has at least one scope, every list comes back empty.

**Rotating keys:** a console can hold two live keys at once. To rotate, ask
for a new key, switch LEXaiNOVA to it, and then ask for the old one to be
revoked. Nothing is refused while you switch.

Check the connection with `GET /v1/console/ping` (section 8.1).

## 3. Signing every request

Every request carries four headers:

| Header | Value |
|---|---|
| `X-NexusDMZ-Key` | Your key ID. |
| `X-NexusDMZ-Timestamp` | The current time in Unix seconds. Refused if more than 300 seconds off NexusDMZ's clock, so keep your clock synced (NTP). |
| `X-NexusDMZ-Nonce` | 16 to 64 random characters, new for every request. A nonce seen before is refused as a replay. |
| `X-NexusDMZ-Signature` | Lower-case hex HMAC-SHA256 of the string below, keyed with your secret. |

The signed string is five parts joined by a single newline (`\n`):

```
<timestamp>
<nonce>
<METHOD>                 GET, PUT or DELETE, upper case
<path and query>         exactly as sent, e.g. /v1/console/feed?after=1200&limit=500
<body>                   the exact bytes sent; empty for GET and DELETE
```

The query string is part of what's signed, so sign the URL exactly as you
send it: same parameter order, same encoding. Leave the host out.

When a request is refused, the answer is `401` with
`{"error": "<code>"}`:

| Code | Meaning |
|---|---|
| `unsigned` | A header is missing. |
| `stale_timestamp` | The timestamp is more than 300 seconds from NexusDMZ's clock. |
| `bad_nonce` | The nonce isn't 16 to 64 characters. |
| `unknown_key` | The key doesn't exist, has been revoked, or the console is suspended. |
| `bad_signature` | The signature doesn't match. Check the path, the query and the body bytes. |
| `replayed` | That nonce has been used already. |

### Example: Python (standard library only)

```python
import hashlib, hmac, json, os, secrets, time, urllib.request

BASE = os.environ["DMZ_URL"]        # e.g. https://dmz.example.com
KEY_ID = os.environ["DMZ_KEY"]      # ck_...
SECRET = os.environ["DMZ_SECRET"]

def call(method, path_and_query, body=None):
    data = b"" if body is None else json.dumps(body).encode()
    ts, nonce = str(int(time.time())), secrets.token_hex(16)
    signed = "\n".join([ts, nonce, method.upper(), path_and_query, data.decode()])
    sig = hmac.new(SECRET.encode(), signed.encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request(BASE + path_and_query, data=data or None, method=method, headers={
        "X-NexusDMZ-Key": KEY_ID, "X-NexusDMZ-Timestamp": ts, "X-NexusDMZ-Nonce": nonce,
        "X-NexusDMZ-Signature": sig, "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req) as r:
        return json.load(r)

print(call("GET", "/v1/console/ping"))
```

### Example: Node.js 18+

```js
import crypto from "node:crypto";

const BASE = process.env.DMZ_URL, KEY_ID = process.env.DMZ_KEY, SECRET = process.env.DMZ_SECRET;

export async function call(method, pathAndQuery, body) {
  const data = body === undefined ? "" : JSON.stringify(body);
  const ts = String(Math.floor(Date.now() / 1000));
  const nonce = crypto.randomBytes(16).toString("hex");
  const signed = [ts, nonce, method.toUpperCase(), pathAndQuery, data].join("\n");
  const sig = crypto.createHmac("sha256", SECRET).update(signed).digest("hex");
  const res = await fetch(BASE + pathAndQuery, {
    method, body: data || undefined,
    headers: { "X-NexusDMZ-Key": KEY_ID, "X-NexusDMZ-Timestamp": ts, "X-NexusDMZ-Nonce": nonce,
               "X-NexusDMZ-Signature": sig, "Content-Type": "application/json", "Accept": "application/json" },
  });
  if (!res.ok) throw new Error(`${res.status} ${await res.text()}`);
  return res.json();
}
```

## 4. Conventions

- **Format version:** every answer carries `"format_version": "1"`, and
  every body you send must carry it too. When the format changes, NexusDMZ
  will accept the current version and the one before for a while, so the
  parts can be upgraded at different times.
- **Times:** UTC, ISO 8601, ending in `Z`, for example
  `2026-11-28T15:04:05Z`.
- **Lists page by ID:**
  - send `after` (default 0) and `limit` (default 500, at most 1000);
  - the answer gives `data` and `next`;
  - pass `next` as `after` to get the following page;
  - `next` is `null` on the last page.
- **Rate limit:** 600 requests a minute per console. Over that, the answer
  is `429` with a `Retry-After` header.
- **Other errors:** `{"format_version": "1", "error": "<code>"}`, with
  - `403` for not allowed (codes below);
  - `404` `not_found`;
  - `422` `invalid`, with `errors` by field.
- **Unknown fields:** ignore fields you don't recognise. New fields may be
  added within format 1. Removing or renaming a field means a new format.

## 5. Identifiers

| Thing | Identifier | Notes |
|---|---|---|
| Student | `dmz_student_id`, e.g. `dmz_01kx…` | Issued by NexusDMZ and permanent. One person enrolled at several schools on the same DMZ is one student here, as far as the DMZ can match them (names plus phone number). |
| School | `school`, a 26-character school ID | Permanent, never reused. `GET /v1/console/schools` gives the names. |
| Company | `company_id`, e.g. `HARBOR` | Set on groups in NexusLMS. `null` on a student's record means the student is **independent**: not enrolled through a company. |
| Group | `school` + `lms_group_id` | |
| Enrollment | `school` + `lms_enrollment_id` | Use the pair as your key. |
| Course | `course.lms_course_id`, `course.code` | The code is the stable one across schools. |
| Question | `serial` + `version` | A serial is unique within a school. A version never changes once sent: a change to a question is a new version. Every answer names the version that was asked. |

## 6. What LEXaiNOVA may see

Three layers decide this.

**1. The console's scopes**, set by the NexusDMZ administrator. They're
the outer limit. Each scope is:

- a **school**, or every school;
- a **company**, or every company plus every independent student;
- whether the console may read **question content**.

A company scope also covers independent students who have given that
company permission. NexusLMS doesn't send permissions yet (section 10), so
for now a company scope covers only that company's own records. A
whole-school scope also shows students who have no enrollment or group
yet.

**2. A LEXaiNOVA user's access rule**, held in NexusDMZ (section 9). Add
`as=<user email>` to any read, and NexusDMZ narrows the answer to that
user's rule, inside the console's scopes:

- `companies: null` means everything the console has;
- a list means only those companies (and their permitted independents);
- `see_questions` says whether the user may read question content.

A user with no rule gets `403 no_access_rule`. Without `as`, you get
everything the console has. LEXaiNOVA is then responsible for limiting
what each of its users sees.

**3. Question content** (the wording, options and answer) is only for
privileged accounts. Students never use consoles. `GET /v1/console/questions`
answers `403 questions_not_allowed` unless both of these are true:
- a scope allows question content;
- if `as` names a user, that user's rule has `see_questions`.

Answers (right or wrong, and time taken) aren't question content, and are
readable within scope.

## 7. Keeping a copy up to date: the feed

`GET /v1/console/feed?after=<position>&limit=<n>` returns everything
LEXaiNOVA may see that changed after that position, oldest first.

```json
{
  "format_version": "1",
  "items": [
    { "position": 1201, "type": "enrollment.created", "occurred_at": "2026-11-28T09:30:00Z",
      "school": "01kx3v9q4m7d2s8a6h1c5e0r9t", "dmz_student_id": "dmz_01kx…", "company_id": "HARBOR",
      "data": { "lms_enrollment_id": 19430, "lms_course_id": 3, "course_code": "TX-AL-101",
                "course_title": "Texas All-Lines Adjuster", "status": "active",
                "enrolled_at": "2026-11-28T09:30:00Z", "expires_at": "2027-05-27T09:30:00Z" } }
  ],
  "position": 1201,
  "more": false
}
```

### How to read it

1. Start with `after=0`. Read until `more` is `false`.
2. Apply the items in order, then save `position`. That's where the next
   read starts.
3. Read again whenever you like. With nothing new, `items` is empty and
   `position` stays the same.

Items are given at least once. If LEXaiNOVA stops after applying items but
before saving the position, it will receive them again, so applying an
item twice must be harmless. Upserting on the identifiers in section 5
does that.

Positions only move forward. NexusDMZ never inserts an item behind a
position it has already handed out, so nothing is missed between reads.

### Item types

| `type` | `data` | What to do |
|---|---|---|
| `student.updated` | `first_name`, `last_name`, `emails`, `phones` (E.164, e.g. `+17135550101`) | A new student, or changed names or contacts. Upsert by `dmz_student_id`. |
| `student.purged` | (empty) | NexusDMZ's administrator has removed this student, for example after a privacy request. **Delete everything you hold about them.** Sent to every console. |
| `group.joined` | `lms_group_id`, `group_name` | The student joined the group. `company_id` on the item is the group's company. A student is in one group at a time per school, so joining closes their previous one. |
| `group.left` | `lms_group_id` | The student left the group. |
| `enrollment.created` | `lms_enrollment_id`, `lms_course_id`, `course_code`, `course_title`, `status`, `enrolled_at`, `expires_at` | A new enrollment. |
| `enrollment.status_changed` | `lms_enrollment_id`, `status`, `final_score` (0–100 or null), `expires_at`; since 2026-12-19 also `steps_completed`, `steps_total` | Keep the status with the latest `occurred_at`. An older change can arrive after a newer one. |
| `enrollment.progress` (2026-12-19) | `lms_enrollment_id`, `steps_completed`, `steps_total` | The student finished (or a reset undid) a step. Keep the counts with the latest `occurred_at`. See 8.7 for what a step is. |
| `question.answered` | `lms_enrollment_id`, `serial`, `version`, `correct`, `seconds`, `kind` | One question asked and answered. |
| `certificate.changed` (2026-12-14; details 2026-12-15) | `lms_certificate_id`, `lms_enrollment_id`, `number`, `issued_at`, `expires_at`, `cancelled_at`; from NexusLMS intent/37 also `version`, `certificate_name`, `course_code`, `course_title`, `completed_on`, `instructor`, `ean`, `official_sha256`, `redacted` (`sha256`, `size`, `content_type`, `fields_redacted`) | A certificate issued for an enrollment, or changed (for example cancelled). Upsert by `lms_certificate_id`; keep the latest `occurred_at`. Shown wherever its enrollment is. |
| `license.changed` (2026-12-14) | `lms_license_id`, `state`, `number`, `expires_on`, `is_home`, `shared`, `agreement_version` | A license the student shared with their employers. Upsert by `lms_license_id`. When the student stops sharing it, the item carries only `lms_license_id` and `withdrawn: true`: **delete the license you hold.** |
| `certificate.withdrawn` (2026-12-21) | `lms_certificate_id`, `lms_enrollment_id`, `withdrawn: true` | The school's certificates are now issued outside NexusLMS: this certificate is withdrawn. Delete it and any copy of its file you kept; its download link now answers `404`. |
| `student.merged` (2026-12-22) | `merged_into`, `request`, `investigation` | A duplicate was resolved: this record was retired in favour of the student `merged_into` (a DMZ ID). Point anything you hold for it at that student. |
| `student.unmerged` (2026-12-22) | `merged_into`, `request` | The resolution was rolled back: the record stands on its own again. |
| `license.removed` (2026-12-14) | `lms_license_id`, `withdrawn: true` | The student removed the license. Delete it. |

**Enrollment status:**

| `status` | Meaning |
|---|---|
| `active` | Enrolled, not begun. |
| `in_progress` | Begun. |
| `completed` | Finished and passed. |
| `failed` | Finished, not passed. |
| `expired` | Time ran out. |
| `blocked` | Held by the school. |
| `cancelled` | Cancelled. |

A school can reopen an enrollment, so a status can go back to `active` or
`in_progress`.

**Answer `kind`:**
- `exam`: the course's final exam;
- `quiz`: any other graded exam;
- `practice`: practice questions.

### When to use the lists instead

- **First load:** reading the whole feed from 0 works. For a large DMZ, the
  lists in section 8 are quicker. Load them, then read the feed from its
  current position: call the feed once with a large `after` such as
  `999999999999` and keep the `position` it returns.
- **An item names a student you don't have:** this happens when a student
  comes into your scope through a later change. Fetch
  `GET /v1/console/students/{dmz_student_id}`.
- **Your scopes change:** if the administrator widens them, older records
  in the new area aren't sent through the feed again. Reload from the
  lists. If they're narrowed, drop what you can no longer see.

## 8. Reads

All reads are `GET` and accept `as=<user email>` (section 6). Lists accept
`after` and `limit` (section 4).

### 8.1 `GET /v1/console/ping`

```json
{ "format_version": "1", "console": "LEXaiNOVA", "manages_access": true,
  "scopes": [ { "school": null, "company_id": "HARBOR", "see_questions": false } ],
  "as": null }
```

With `as`, `as` shows that user's rule.

### 8.2 `GET /v1/console/schools`

The schools in your scopes. Not paged.

```json
{ "format_version": "1", "data": [
  { "uid": "01kx3v9q4m7d2s8a6h1c5e0r9t", "name": "Gulf Coast Claims Institute", "status": "active",
    "last_event_at": "2026-11-28T21:25:02Z" } ] }
```

### 8.3 `GET /v1/console/companies`

The companies you may know about. Not paged.

```json
{ "format_version": "1", "data": [ { "company_id": "HARBOR", "name": "Harbor Insurance" } ] }
```

### 8.4 `GET /v1/console/groups`

A list. `members` counts the students in the group now. Since round 5 each
group also carries its status and its **seats per course as NexusLMS counts
them** (decision 93), and where its company link came from: `lms` (NexusLMS)
or `dmz` (linked on the Sun by the DMZ manager, decision 94; it stays).

```json
{ "format_version": "1", "next": null, "data": [
  { "school": "01kx…", "lms_group_id": 11, "name": "Harbor", "company_id": "HARBOR", "company_source": "dmz",
    "sharing": "shared", "status": "active", "managers": 1, "members": 25,
    "seats": [ { "lms_course_id": 2, "course_code": "FED-CORE", "course_title": "Federal Core",
                 "total": 25, "used": 3, "remaining": 22, "counted_at": "2026-12-10T18:00:00Z" } ] } ] }
```

### 8.5 `GET /v1/console/students`

A list of the students you may see: those with at least one visible
enrollment or group, plus, under a whole-school scope, that school's
students who have neither yet.

```json
{ "format_version": "1", "next": 3, "data": [
  { "dmz_student_id": "dmz_01kx…", "first_name": "Ana", "last_name": "Tester",
    "emails": ["ana@example.com"], "phones": ["+17135550101"], "updated_at": "2026-11-28T09:00:00Z" } ] }
```

### 8.6 `GET /v1/console/students/{dmz_student_id}`

One student, with the groups, enrollments and licenses you may see, and each
enrollment's status history and certificates. `404 not_found` if the student is outside your
view.

```json
{ "format_version": "1", "data": {
  "dmz_student_id": "dmz_01kx…", "first_name": "Ana", "last_name": "Tester",
  "emails": ["ana@example.com"], "phones": ["+17135550101"],
  "groups": [ { "school": "01kx…", "lms_group_id": 11, "name": "Harbor", "company_id": "HARBOR",
                "joined_at": "2026-11-28T09:00:00Z", "left_at": null } ],
  "enrollments": [ { "id": 52, "school": "01kx…", "lms_enrollment_id": 19430, "dmz_student_id": "dmz_01kx…",
                     "company_id": "HARBOR", "ean": "EAN000123", "retail": false,
                     "course": { "lms_course_id": 3, "code": "TX-AL-101", "title": "Texas All-Lines Adjuster" },
                     "status": "completed", "final_score": 88.5,
                     "enrolled_at": "2026-11-28T09:30:00Z", "expires_at": "2027-05-27T09:30:00Z",
                     "status_at": "2026-12-04T16:10:00Z",
                     "certificates": [ { "lms_certificate_id": 801, "number": "AEA-2026-000801",
                                         "issued_at": "2026-12-04T16:12:00Z", "expires_at": null, "cancelled_at": null } ],
                     "history": [ { "status": "active", "final_score": null, "at": "2026-11-28T09:30:00Z" },
                                  { "status": "completed", "final_score": 88.5, "at": "2026-12-04T16:10:00Z" } ] } ],
  "licenses": [ { "school": "01kx…", "lms_license_id": 31, "state": "TX", "number": "2512345",
                  "expires_on": "2028-01-31", "is_home": true, "shared": true } ] } }
```

**Certificates and licenses (2026-12-14):** the sharing agreement covers
only what a company didn't pay for: the student's own courses (no EAN),
with their certificates, and their licenses. A certificate is shown
wherever its enrollment is: to the course's own company, and to the
student's employers once the student shares the course. A license is
shown to the student's employers only while the student shares it (a
console scoped to a whole school sees every license there). Only the
certificate's number and dates come here, never the official PDF.

**Certificate details and the redacted copy (NexusLMS intent/37,
2026-12-15):** each certificate also carries `version`,
`certificate_name`, `course_code`, `completed_on`, `instructor` (the
instructor of record: `name`, `licence`), `ean`, and `redacted_copy` once
the file has reached this DMZ:

```json
"redacted_copy": { "version": 1, "sha256": "9f2c…", "size": 184233,
                   "fields_redacted": ["ce_cert_name_with_ssn6"],
                   "download": "/v1/console/certificates/01kx…/801/file" }
```

`GET` the `download` path (signed as every console call) for the PDF.
It is the certificate with every sensitive value (SSN digits, driver
licence, date of birth) blank and **"Redacted"** printed on it; the
official copy stays in NexusLMS. Check its SHA-256 (also in the
`X-Content-SHA256` header). `404 not_found` when the certificate's
enrollment is outside your scope; `404 file_not_here` before the file has
arrived. Every download is in the DMZ's audit log. A corrected
certificate comes again with a higher `version`.

### 8.7 `GET /v1/console/enrollments`

A list of enrollments, each shaped as in 8.6 but without `history` (with
`certificates`).

**`ean` and `retail` (2026-12-10):** the EAN the enrollment came with, and
`retail: true` when it has none (a course the student paid for). The EAN
is its company's consent to see the course.

**`company_code` and `mapped_company_id` (round 8, 2026-12-11):** the
EAN's first 3 letters, upper-cased (`null` without an EAN or when it does
not start with 3 letters), and the company the code stands for at the Sun
(`null` until it is mapped). A company sees the enrollments whose code is
mapped to it as its own, those that arrived before the mapping included.
Filters: `?company_code=LNS`, and `?company=LONESTAR` (its own enrollments
and those of every code mapped to it).

**`shared` (2026-12-10, NexusLMS intent/34 stage 5):** the student's
consent on this course. Since 2026-12-14 a student can only share a course
no company paid for (no EAN); a company's course is always its own. `null`: their school does not ask, and the earlier
rules apply (a RETAIL course shows to a company the student gave
permission or was linked to). `true` or `false`: the school asks per
course. A company then sees the course when it is the course's own
company, or when `shared` is `true` and the company is one of the
student's employers (a company of one of their EAN enrollments or of a
group they are in). An unshared course stays hidden from every other
company, whatever permission the student gave before. Answers and feed
items of a course follow the same rule. The flag changes with
`enrollment.sharing_changed` feed items.

**`school_name`, `progress_pct`, `steps_completed`, `steps_total`,
`progress_at` (2026-12-19):** the school's name beside its `school` ID,
and how far the student is. A **step** is one top-level item of the
course's path: a lesson, an exam, an assignment, an identity check or a
page. Course completion itself is not a step. A step on an exam path the
student didn't need to take counts as done, as the student sees it.
`progress_pct` is a whole number, 0–100: **the percentage the student
sees in NexusLMS (2026-12-20)**. By default that is the course's lesson
play time the student has covered: a finished lesson counts in full, a
video up to the furthest point played, a SCORM lesson once finished.
Exams, identity checks, assignments and pages add no time, but they are
still needed to finish the course, so 100 means every lesson watched,
not necessarily the course finished. A course set to count steps, or
with no lesson play times, uses `steps_completed` out of `steps_total`,
rounded. The step counts are still sent either way. From an older
NexusLMS that doesn't send the percentage, it is `steps_completed` out
of `steps_total`, rounded down. A course with `status: "completed"` is
always 100. It is `null` (with the step
counts) until NexusLMS has reported the enrollment's progress.
`progress_at` is when it last changed.

```json
{ "school": "01m8…", "school_name": "AeA Federal", "status": "in_progress",
  "progress_pct": 37, "steps_completed": 3, "steps_total": 8, "progress_at": "2026-12-19T15:02:11Z" }
```

### 8.8 `GET /v1/console/answers`

A list of every question answered, oldest first. This is the raw data for
statistics: school against school, and each question across schools.

```json
{ "format_version": "1", "next": 1000, "data": [
  { "id": 1, "school": "01kx…", "dmz_student_id": "dmz_01kx…", "company_id": "HARBOR",
    "lms_enrollment_id": 19430, "serial": "GCC-Q-000123", "version": 2,
    "correct": true, "seconds": 14, "kind": "exam", "answered_at": "2026-11-28T10:00:00Z" } ] }
```

### 8.9 `GET /v1/console/questions`

Question content, for privileged use only (section 6). It's a list, and
`serial=<serial>` narrows it to one question. Every version is included,
so you can look up any answer's version.

```json
{ "format_version": "1", "next": null, "data": [
  { "school": "01kx…", "serial": "GCC-Q-000123", "current_version": 2,
    "objective_code": "POL-01", "concentration_code": "POL",
    "versions": [
      { "version": 1, "content": { "type": "multichoice", "text": "…", "options": [ … ], "answer": "…" } },
      { "version": 2, "content": { "type": "multichoice", "text": "…", "options": [ … ], "answer": "…",
                                   "translations": { "es": { … } }, "explanation": "…" } } ] } ] }
```

`content` is the school's question as NexusLMS holds it. Treat its inner
shape as informational. Format 1 guarantees `type` and `text` only.

## 9. Who-sees-what rules

These rules are held in NexusDMZ, so a change applies the same way in
every console. Only a console the administrator has allowed to manage
access can change them (`"manages_access": true` in ping), and only on
behalf of one of its admin-level users, named in `changed_by`. Every change
is written to NexusDMZ's audit log with that name.

**`GET /v1/console/access`:** every rule.

```json
{ "format_version": "1", "data": [
  { "user": "manager@harbor.example", "companies": ["HARBOR"], "see_questions": false,
    "updated_by": "admin@lexainova.example", "updated_at": "2026-11-28T22:00:00Z" } ] }
```

**`PUT /v1/console/access/{user email}`:** set one user's rule. It creates
the rule or replaces it.

```json
{ "format_version": "1", "companies": ["HARBOR"], "see_questions": false,
  "changed_by": "admin@lexainova.example" }
```

- `companies: null` means everything the console has.
- `[]` means nothing.
- Emails are compared in lower case.
- The answer is the saved rule.

**Levels (2026-12-10).** A rule may name one of the Sun's admin levels
instead of setting the switches one by one:

```json
{ "format_version": "1", "companies": ["HARBOR"], "level": "C-L3",
  "changed_by": "admin@lexainova.example" }
```

- The seven levels, aligned with the DaVinci roles: `C-L1` Technician /
  Client Admin, `C-L2` External Auditor / Regulator (read-only), `C-L3`
  Group Manager, `C-L4` Corporate Sponsor, `AUX-INST` Instructors, `OPS`
  Ops Admin, `EXEC` Executive Directors. The list is set on the Sun and
  can grow.
- With a level, the level's console tasks decide `see_questions`
  (`console.questions`), `see_reports` (`console.reports`),
  `invitations`, `seats` and `links`; switches sent with it are ignored.
  Without a level (`"level": null` or never set) the switches work as
  before, and `see_questions` is then required.
- An unknown level code is `422 invalid`.
- The saved rule shows `level` and the switches as they apply.
- The console still enforces its own masking and step-up unmasking; the
  level here decides only what the DMZ lets that user do.

**`DELETE /v1/console/access/{user email}?changed_by=<admin email>`:**
removes the rule. That user then gets `403 no_access_rule` on reads made
with `as`.

| Error | When |
|---|---|
| `403 access_not_managed` | This console may not change rules. |
| `422 invalid` | A field is missing or wrong (see `errors`). |
| `404 not_found` | Deleting a rule that doesn't exist. |

## 10. Not in format 1 yet

- **More event types.** Format 1 carries the ones in section 7. Others,
  such as lesson progress and time spent, will come as new item types:
  ignore types you don't recognise.
- **Ready-made statistics.** For now LEXaiNOVA aggregates from `answers`
  and enrollments. Tell us which figures you want served directly.
- **Webhooks:** not planned. NexusDMZ doesn't call out. Read the feed as
  often as you need.

## 11. Quick start

1. Get the base URL, key ID and secret from the NexusDMZ administrator.
2. Call `GET /v1/console/ping` and check that your scopes are what you
   expect.
3. Load the lists: schools, companies, groups, students, enrollments and
   answers, plus questions if you're allowed.
4. Get the feed's current position (section 7, "When to use the lists
   instead") and save it.
5. Loop: read the feed from the saved position, apply the items, and save
   the new position.
6. If your users manage who sees what, set their rules with
   `PUT /v1/console/access/…`, and pass `as=<user>` on reads made for that
   user.

## Reports to review (round 3 stage 7)

Reports are raised on the Sun and pushed to the satellites: a refused
enrollment line, a profile value a school did not save, a field that never
changes arriving with a different value, a possible duplicate student. They
never carry a value, only the field's key.

Every report call needs `as=<user>`, and that user's access rule must allow
reports (`"see_reports": true` in `PUT /v1/console/access/{user}`; off by
default). Without `as`: 403 `as_required`; not allowed: 403
`reports_not_allowed`. Reports are limited to the console's scope and the
user's companies, as students are.

- `GET /v1/console/reports?as=…&status=open|resolved&after=&limit=`: the
  list, oldest first, each with its steps.
- `GET /v1/console/reports/{uid}?as=…`: one report; records a `viewed` step.
- `POST /v1/console/reports/{uid}/notes?as=…` with `{"note": "…"}`: adds a
  note.
- `POST /v1/console/reports/{uid}/resolve?as=…` with `{"reason": "…"}`:
  resolves it; the reason is required (422 without one; 409 if already
  resolved).

A report:

```json
{"uid": "rpt_…", "kind": "never_change_mismatch", "school": {"uid": "01…", "name": "…"},
 "dmz_student_id": "dmz_…", "lms_user_id": 501, "company_id": "ACME",
 "summary": "A field that never changes (ssn) arrived with a different value.",
 "details": {"receipt": "enr_…", "order_id": "…", "key": "ssn"},
 "status": "open", "resolution": null, "resolved_by": null, "resolved_at": null,
 "raised_at": "2026-12-09T20:00:00Z",
 "events": [{"uid": "rev_…", "action": "raised", "by": "Sun DMZ", "note": null, "at": "…"}]}
```

Notes and resolutions go up to the Sun on its next push and come back to
every satellite holding the report.

## Invitations (round 5, 2026-12-10)

When a console emails a student about an enrollment, it writes an
**invitation** to its satellite (decisions 97-103). **The invitation ID is
the EAN** (decision 98). The invitation waits for the student's onboarding;
the onboarding site checks it and sends the order with it, and the order
goes up to the school as any enrollment does. LEXaiNOVA is the final
authority over invitations: a console may revoke one and decides how long it
lives (decision 102). The Sun keeps every invitation and passes it to each
satellite carrying its schools (decision 99).

**Who may write.** The DMZ administrator allows a console to write
invitations (`dmz:console:invites <console>`); the console then names which
of its users may, with `"invitations": true` in their access rule (`PUT
/v1/console/access/{user}`). Writing, revoking and changing the lifetime
need `as=<user>` naming such a user. **Reading** needs neither: every
request sees the invitations in its scope (decision 103).

| Call | Purpose |
|---|---|
| `POST /v1/console/invitations?as=` | Write one. |
| `GET /v1/console/invitations` | List (`status`, `company`, `after`, `limit`). |
| `GET /v1/console/invitations/{id}` | One. |
| `PATCH /v1/console/invitations/{id}?as=` | `{"expires_at": "…" | null}`: how long it lives (null = until revoked). |
| `POST /v1/console/invitations/{id}/revoke?as=` | `{"reason": "…"}` (required). |

```json
POST /v1/console/invitations?as=manager@lexainova.example
{ "format_version": "1", "invitation_id": "LNS-2026-8K4M-9X2P", "company_id": "GWFS",
  "email": "dana.test@example.test", "first_name": "Dana", "last_name": "Test",
  "lines": [ { "school_id": "01kx…", "type": "course", "course_id": 2 } ],
  "values": { "employer": "Example Security Co." }, "expires_at": "2027-01-10T00:00:00Z" }
```

- `invitation_id`: 6-120 characters, letters, digits, `.`, `_`, `-`.
  `company_id` empty means `RETAIL` (named `INDEPENDENT` until 2026-12-10; still accepted).
- `lines`: courses or packages (`course`, `curriculum`, `bundle`) that are
  **published** in the catalog this satellite holds, at schools and for a
  company inside the console's scope (and the user's rule).
- `values`: any **non-sensitive** field of the invited schools' student
  dashboard fields, in its format. Sensitive fields (SSN, driver license)
  and acknowledgements are refused: the student gives those at onboarding.
- The same ID with the same content answers `200` with the invitation; with
  different content `409 invitation_exists`. A new invitation answers `201`.

**Statuses:** `waiting` → `opened` (the onboarding site checked it) →
`submitted` (its order was sent) → `enrolled`, `partial` or `refused` (the
order's result). Also `revoked`, `expired` (past `expires_at` while still
open) and `locked` (five failed onboarding checks). Each invitation also
shows `console`, `created_by`, `written_at` (the satellite), `opened_at`,
`failed_checks`, `receipt` (its order) and `dmz_student_id` once the student
is known.

## Seats (round 6, 2026-12-10)

NexusLMS keeps the truth about seats (decision 82). **Every seat has its own
permanent seat ID** (`seat_` + 26 characters, decision 87), always belongs to
a group (decision 110), and is reported to the DMZs each time it changes.

| Status | Meaning |
|---|---|
| `available` | Unused. |
| `used` | Pays for an enrollment (`lms_enrollment_id`, `dmz_student_id`). |
| `owed` | An enrollment came with its group when no seat was free: the course is held (locked as if by a prerequisite) and the group owes the seat (decisions 89, 90). |
| `filled` | An owed seat that a new seat paid for (decision 91): the new seat is `used` by the same enrollment. |
| `revoked` | Taken back unused, with the `reason` (decision 109). |
| `pending` | Issued from a console here; on its way to NexusLMS, counted nowhere yet. |
| `refused` | Issued from a console but refused by NexusLMS (`refusal` says why); it never existed. |

**Who may issue or revoke.** The DMZ administrator allows a console
(`dmz:console:seats <console>`); the console names which of its users may,
with `"seats": true` in their access rule. Reading needs neither.

| Call | Purpose |
|---|---|
| `GET /v1/console/seats` | List (`lms_group_id`, `course_id`, `status`, `after`, `limit`). |
| `GET /v1/console/seats/{seat_id}` | One, with its `history` (every state NexusLMS reported). |
| `POST /v1/console/seats?as=` | Issue seats to a group for a course. |
| `POST /v1/console/seats/{seat_id}/revoke?as=` | `{"reason": "…"}` (required): revoke an unused seat. |

```json
POST /v1/console/seats?as=manager@lexainova.example
{ "format_version": "1", "request_id": "MSA-2027-0001", "school_id": "01kx…",
  "lms_group_id": 11, "course_id": 2, "quantity": 25, "note": "MSA 2027" }
```

The answer is `202` with a `receipt`, its `status` and the `seat_ids` made
here. The same `request_id` with the same content answers the same receipt;
with different content `409 idempotency_conflict`. The request travels to
NexusLMS like an enrollment (decision 84): on the Sun's next push, then the
school's cycle. NexusLMS fills the group's owed seats first, which opens the
held courses, and the rest are available. Each seat then arrives back with
its status. Errors: `unknown_school`, `unknown_group`, `unknown_course`,
`outside_scope`, `seat_not_revocable` (409: not an unused seat NexusLMS has
applied).

The groups list (`GET /v1/console/groups`) shows per course `owed` and
`pending` next to `total`, `used` and `remaining`.

## Company links (round 6, 2026-12-10)

LEXaiNOVA links a company to a **group** or to a **student** (decision 106).
A group has one company: its link replaces the company NexusLMS sent until
the link is removed. A student link lets the company see the student's
records that carry no company, as the student's own permission does
(decision 17). The DMZ administrator allows a console
(`dmz:console:links <console>`); the console names users with `"links": true`.

| Call | Purpose |
|---|---|
| `GET /v1/console/company-links` | List (`kind`, `company`, `status`). |
| `POST /v1/console/company-links?as=` | Link. |
| `POST /v1/console/company-links/{link_id}/remove?as=` | `{"reason": "…"}` (required). |

## Company codes (round 8, 2026-12-11)

The first 3 letters of an EAN are its company code (on onboarding orders
the `order_id` is the EAN, so `LNS-…` carries `LNS`). The Sun keeps which
`company_id` each code stands for; more than one code may stand for one
company. Mapping a code makes that company see every enrollment carrying
it, earlier ones included; removing it takes that away. The link is kept
at the Sun only (a satellite answers `409 sun_only`) and nothing is sent to
NexusLMS. Writing needs the same permission as company links: a console
allowed to link companies and a named user with `"links": true`. A request
limited to some companies sees and sets only their codes.

| Call | Purpose |
|---|---|
| `GET /v1/console/company-codes` | List (`company`): `code`, `company_id`, `note`, `set_by`, `console`, `enrollments`, `updated_at`. |
| `POST /v1/console/company-codes?as=` | Map a code: `201` when set or changed, `200` when already so. |
| `POST /v1/console/company-codes/{code}/remove?as=` | `{"reason": "…"}` (required). |

```json
{ "format_version": "1", "code": "LNS", "company_id": "LONESTAR", "note": "Project Lone Star" }
```

A code is 3 letters (`lns` is read as `LNS`); `RETAIL` is not a company.
Every change is in the audit log (`company_code_set`,
`company_code_removed`).

```json
{ "format_version": "1", "kind": "group", "school_id": "01kx…", "lms_group_id": 11, "company_id": "GWFS", "note": "Per MSA" }
{ "format_version": "1", "kind": "student", "dmz_student_id": "dmz_01…", "company_id": "GWFS" }
```

A link made on a satellite is handed up to the Sun, applied there and passed
to every satellite carrying its school or company. The same link again
answers `200` with it; a new one `201`.

**When a write takes effect.** On a satellite, every write (invitation,
seat issue or revoke, company link) is kept and handed up on the Sun's next
push; a group link changes the group's company only once it comes back from
the Sun (about a minute), so every DMZ shows the same company. Seats stay
`pending` until NexusLMS applies them and the seat comes back; measured on
aisa, a console seat request on a satellite came back applied in about 90
seconds. See `sun.md` for the hand-up.

## Range hubs (round 10, 2026-12-13)

The places a company approved (by MSA) for live range practicals, kept per
**company code** (the first 3 letters of the EAN; intent/32 decisions
126-140). The full guide for the console team is
`docs/range-hubs-console-handoff-2026-12.md`.

- A company's list lives in **its satellite**. The DMZ administrator
  designates each satellite to its code(s) (`dmz:satellite:codes`), and a
  console there may write only those codes. The **RETAIL** list (the
  default, for students with no code and for a code with no list) is kept
  at the Sun by the DMZ administrator (Admin → Range hubs).
- The DMZ administrator allows a console (`dmz:console:hubs <console>`); the
  console names a user whose access rule has `"hubs": true` (or a level
  with the task `console.hubs`, "Keep range hubs").
- `ping` adds `"hubs": true|false` (the console is allowed) and
  `"hub_lists": {"sun": false, "company_codes": ["LNS"]}` (what this DMZ
  keeps).

| Call | Purpose |
|---|---|
| `GET /v1/console/hubs` | The hubs held here (`company_code`, `status=active\|removed`, paging `after`/`limit`, `next`). Each has `writable`. |
| `GET /v1/console/hubs/{hub_id}` | One hub. |
| `POST /v1/console/hubs?as=` | Add a hub: `201`. |
| `PATCH /v1/console/hubs/{hub_id}?as=` | Change name, kind, address, MSA reference or note (never the code). |
| `POST /v1/console/hubs/{hub_id}/remove?as=` | The company dropped it: `{"format_version":"1","reason":"…"}` (required). |

```json
{ "format_version": "1", "company_code": "LNS", "name": "Eagle Gun Range", "town": "Lewisville", "kind": "local",
  "address": "100 Range Rd, Dallas TX", "msa_reference": "MSA-2027-01", "note": null }
```

A hub: `hub_id` (`hub_` + 26 characters, unique across the cluster),
`company_code`, `name` (the facility, 2-120), `town` (required, 2-120;
facility + town unique among a code's active hubs, case ignored; students
see "Facility, Town"), `kind` (`local`|`remote`), `address`, `msa_reference`, `note`,
`status`, `console`, `origin`, `created_by`, `changed_by`, `removed_by`,
`removed_reason`, `removed_at`, `created_at`, `updated_at`.

Errors: `hubs_not_allowed` (403), `as_required` (403), `code_not_designated`
(403, with this DMZ's `company_codes`), `name_taken` (422), `hub_removed`
(409, a removed hub can't be changed; add a new one), `invalid` (422),
`not_found` (404). Audit: `hub_added`, `hub_changed`, `hub_removed`, and
at the Sun `hub_refused` for a hub from a satellite not designated to its
code.

**Timing.** A change is handed up on the Sun's next push (about a minute),
NexusLMS takes the lists on its next cycle, and the instructor DMZ on the
Sun's next push to it. A dropped hub leaves every student choice not yet
set as a class, with a quiet note on the course and no email (a choice is
only a suggestion; the company decides). A class an instructor already set
stays. The Sun's DMZ administrator can also enter a list with
`dmz:hub:add <code> "<facility>" "<town>" [--kind=remote]`.

## Invitations: group, seat and parts (round 6)

An invitation line may name the NexusLMS group whose seat the enrollment
takes (`lms_group_id`) and, with it, an unused seat (`seat_id`; decision
88). The order made from the invitation carries them to NexusLMS. An
invitation may also carry `parts`: any named values (an object) kept with it
and returned on reads and to the onboarding site, for rules that may come
later (decision 108). Errors: `unknown_group`, `seat_not_available`,
`group_required`.

## Practical results (2026-12-13)

Range and other practical results from the field apps (the instructor
DMZ's kiosk), as NexusLMS answered them, with their files (the **TR-001
PDF**, a target photo, signed releases) and their **timeline**. The Sun
pushes them down to this DMZ (consoles never call the Sun, intent/32
decision 42). You see a result as far as your scopes (and the `as` user's
rule) let you see the enrollment it belongs to.

- **`GET /v1/console/practical-results`**: a page by id (`after`,
  `limit`), newest state of each result. Filters: `school` (UID),
  `dmz_student_id`, `lms_enrollment_id`, `since` (ISO 8601: changed
  since). Each: `result_id`, `school`, `lms_enrollment_id`,
  `dmz_student_id`, `course {id, title}`, `lesson {id, title, version,
  attempt}`, `kind` (attempt | correction), `corrects`, `grade` (pass |
  retest_needed | dismissed), `safety_dismissal`, `assessed_at`,
  `status` and `outcome` (NexusLMS's answer: `recorded` / `passed`,
  `retest_needed`, `held` for a dismissal; null until it answers),
  `instructor {name, licence}`, `items_missing`, `mismatches`, `files`
  (`file_id`, `document_type`, `filename`, `content_type`, `size`,
  `sha256`, `available`, `download`), `updated_at`.
- **`GET /v1/console/practical-results/{result_id}`**: the same, plus
  `values` (every item the instructor recorded), `reason` (a
  correction's), `answer`, and `timeline`: every step by time, each
  `{at, event, source, detail}` where `source` is `kiosk` (the field
  app's own activity list), `kioskdmz`, or `sun`. Steps include the class
  offered and claimed, the lesson claimed, the instructor's sign-in and
  app, the kiosk's check-in, ID check, releases, scoring and sign-off,
  the result and each file received, at the Sun, collected and answered
  by NexusLMS.
- **`GET /v1/console/practical-results/{result_id}/files/{file_id}`**:
  the file's bytes (`Content-Type` as sent, `X-Content-SHA256`, no
  caching). Every request is in this DMZ's audit log. `404 not_found`
  outside your scope; `404 file_not_here` for a file over 12 MB, which
  stays at the Sun and in NexusLMS.


## Students: revoke enrollments, switch off and on (round 11, 2026-12-17)

NexusLMS intent/32 decisions 141–150. A console can take a student off
their courses and, if needed, switch the student off (deactivate), or
switch them on again. Every request carries a **reason**, which goes into
the audit log here and in NexusLMS with the console user and the console.

**Who may.** The DMZ administrator allows the console
(`dmz:console:students <console>`); the console names which of its users
may, with `"students": true` in their access rule (or a level holding
`console.students`). Reading needs neither.

### Finding the student and their enrollments

- `GET /v1/console/students?ean={EAN}` or `?email={address}` finds the
  student (within your view): by an EAN on one of their enrollments, or
  by an email they registered with. Take `dmz_student_id` from the answer.
- `GET /v1/console/students/{dmz_student_id}` (8.6) lists the student's
  enrollments you may see, each with its `id`, status and history. It now
  also has **`logins`**: the student's login at each school in your scope,
  `{school, school_name, lms_user_id, active, status_at, status_source,
  status_reason, status_category}`. `active: false` means switched off at that school.
- `GET /v1/console/enrollments?student={dmz_student_id}` gives the same
  enrollments as a paged list (8.7).

### Calls

| Call | Purpose |
|---|---|
| `POST /v1/console/students/{dmz_student_id}/revoke?as=` | Revoke enrollments, and optionally switch the student off. |
| `POST /v1/console/students/{dmz_student_id}/activate?as=` | Switch the student on again. |
| `POST /v1/console/students/{dmz_student_id}/enroll?as=` | A change order (CCO) adds courses under the student's EAN (below). |
| `GET /v1/console/student-requests/{receipt}` | One of your console's requests, with each line's answer. |
| `POST /v1/console/students/{dmz_student_id}/request-profile-correction?as=` | Ask the student to correct their legal details (2026-12-26, below). |
| `POST /v1/console/enrollments/{lms_enrollment_id}/certificate-fields?as=` | A certificate's statutory fields, read once at `GET /v1/console/certificate-fields/{receipt}` (2026-12-26, below). |

```json
POST /v1/console/students/dmz_01kx…/revoke?as=manager@lexainova.example
{ "format_version": "1", "request_id": "REM-20261217-0001",
  "reason_category": "group_leader_request",
  "reason": "Separated 12/15/2026, HR notice 4471", "all": true, "deactivate": true }
```

- `request_id` (6–100 of `A-Z a-z 0-9 . _ -`): the same `request_id` with
  the same content answers the same receipt; with different content,
  `409 idempotency_conflict`.
  Use your audit serial (`REM-YYYYMMDD-NNNN`): NexusLMS records it with
  every removal and switch in its audit log.
- `reason_category` (required): `group_leader_request`,
  `dropout_no_show`, `suspended_disciplinary`, `course_not_required` or
  `other`.
- `reason` (required): the written justification.
- Which courses, one of:
  - `"all": true`: every enrollment you can see that isn't already removed;
  - `"course_codes": ["TX-AL-101", …]`: the student's open enrollments in
    those courses (codes are matched without regard to case; a code with
    none answers `422 unknown_course` with the codes);
  - `"enrollments": [id, …]`: the `id`s from the reads above;
    `"enrollments": []` with `"deactivate": true` only switches the student off.
- **Full school / program removal** is `"all": true, "deactivate": true`.
- `deactivate` (optional, default false).

`activate` takes `format_version`, `request_id`, `reason_category` and `reason`.

The answer is `202` with the request as `GET /v1/console/student-requests`
shows it:

```json
{ "format_version": "1", "data": {
  "receipt": "enr_01kx…", "request_id": "REM-20261217-0001", "status": "received", "kind": "students",
  "reason": "Separated 12/15/2026, HR notice 4471", "reason_category": "group_leader_request",
  "requested_by": "manager@lexainova.example", "created_at": "2027-01-05T15:00:00Z", "completed_at": null,
  "lines": [
    { "index": 0, "type": "enrollment_revoke", "school": "01kx…", "id": 52, "lms_enrollment_id": 19430,
      "course_code": "TX-AL-101", "lms_user_id": 812, "result": { "status": "accepted" } },
    { "index": 1, "type": "student_status", "school": "01kx…", "lms_user_id": 812, "active": false,
      "result": { "status": "accepted" } } ] } }
```

The request travels to NexusLMS like a seat request: on the Sun's next
push, then the school's cycle (usually a minute or two). Read it again by
its receipt for NexusLMS's answers. `status` becomes `completed` when
every school has answered (`partial` if a line was refused).

**Each line's answer (`result.status`):**

| Status | Meaning |
|---|---|
| `accepted` | Waiting for NexusLMS. |
| `removed` | The enrollment was removed (NexusLMS status `cancelled`; its record and history stay). |
| `already_removed` | It was removed before. |
| `objection` | The student paid for this course (no EAN), so it was **not removed**. `message` says so. The rest of the request still goes ahead. |
| `deactivated` / `activated` | The student was switched off / on. `schools` is how many of their logins (at the conjoined schools) switch together; `changed` how many changed. |
| `unchanged` | The student was already in that state. |
| `refused` | Not done; `message` says why (for example, a completed course whose certificate is still within the school's retention period, an account that is also staff, or no reason given). |

**Rules NexusLMS applies:**

- Only students are switched off or on; an account that is also staff is refused.
- A student's logins at the **conjoined schools** switch together, as one.
- Seats are **not** given back in NexusLMS: LEXaiNOVA keeps its own seat count.
- A completed course stays while one of its certificates is within the
  school's retention period.

Errors: `as_required`, `students_not_allowed` (403), `not_found` (404:
the student is outside your view), `unknown_enrollment` (422, with the
`enrollments` that aren't the student's or are outside your view),
`unknown_course` (422, with the `course_codes`),
`nothing_to_do` (422), `invalid` (422).

### Change orders: adding courses (2026-12-18)

```
POST /v1/console/students/{dmz_student_id}/enroll?as={ops user email}
{ "format_version": "1", "request_id": "CCO-20261218-0001", "ean": "LNS-20261201-AB12",
  "reason_category": "group_leader_request", "reason": "Group Leader added Level II",
  "course_codes": ["AEA-L2-EN"] }
```

Needs the same permission as revoke. `202` and an `enr_…` receipt, read
with `GET /v1/console/student-requests/{receipt}`; the same
`request_id` with the same content returns the same receipt.

- **`ean`** must be one of the student's EANs that you can see: a change
  order changes an existing order, it never opens one. Otherwise
  `422 unknown_ean`, and nothing is sent. The added course carries that
  EAN (and its company).
- **`course_codes`** are exact NexusLMS course codes (case doesn't
  matter), for example `AEA-L2-EN` or `AEA-L2-ES`; each finds its school
  among those you can see. A code that isn't there is `422 unknown_course`
  (listed), and nothing is sent.
- A school where the student has no login yet gets one from the
  student's name and email.

Each line's `result`:

| Status | Meaning |
|---|---|
| `enrolled` | Added. `lms_enrollment_id`, `login` (`new` or `existing`), `email_sent`, and `warnings`. |
| `already_enrolled` | The student is still in that course (active or in progress), so no second run is made; `warnings` says so. Treat it as done. |
| `refused` | Not done; `message` says why: the EAN isn't the student's in NexusLMS, or the course can't take students (draft or archived). |

**Warnings, never refusals.** Enrollment rules don't stop a change order;
each one becomes a line in `warnings`: an earlier run of the course
(removed, completed, expired), prerequisites not met (the course stays
locked until they are), the course's order rules (for example MMPI
without a Level III or IV class), and a new login made at that school.
Show them to Ops with the result.

**Email** is each school's choice (School Settings → Email → Emails to
students, **off** unless turned on). When it's off and the change order
made a new login, a warning says the student needs their sign-in details.

### Duplicate students: preview, resolve, roll back (2026-12-22)

One person registered twice (for example two onboarding orders with
addresses that reach the same inbox). Ops picks the record to **keep** and
the one to **retire**. Same permission as revoke.

```
GET  /v1/console/students/{keep}/duplicates/{retire}?as=…            preview (changes nothing)
POST /v1/console/students/{keep}/duplicates/{retire}/resolve?as=…    carry out the previewed plan
POST /v1/console/duplicate-resolutions/{receipt}/rollback?as=…       undo a resolution
```

**Preview** answers the plan:

```json
{ "keep": {"dmz_student_id": "dmz_01…", "name": "…", "open_courses": 4},
  "retire": {"dmz_student_id": "dmz_01…", "name": "…", "open_courses": 1},
  "merged_into": null,
  "enrollments": [ { "id": 352, "lms_enrollment_id": 352, "school": "01…", "school_name": "…",
                     "course_code": "AEA-L2-EN", "ean": "LNS-…", "status": "active", "progress_pct": 0,
                     "action": "remove_duplicate", "kept_enrollment_id": 354 } ],
  "logins": [ { "school": "01…", "school_name": "…", "lms_user_id": 531, "active": true, "action": "switch_off" } ],
  "blockers": [], "warnings": [], "plan_hash": "…64 hex…" }
```

- Each open course of the retired record is either `remove_duplicate` (the
  kept record has the same course at that school) or `move` (it doesn't: it
  is added to the kept record **under the retired record's EAN**, which the
  kept student has from then on, and removed from the retired one).
- **Blockers** stop the resolve. Nothing is moved that would lose a student's work:
  - `progress` / `progress_on_duplicate`: the retired record's course has progress. Moving progress is not supported.
  - `no_ean`: a course the student paid for.
  - `completed`.
  - `no_login`: no login of the retired record in your view.
- **Warnings** (`outside_view`, `login_outside_view`): parts outside your console's view are left alone.

**Resolve** body:

```json
{ "format_version": "1", "request_id": "DUP-20261222-0001", "reason": "Duplicate account: …",
  "reason_category": "other", "investigation": "AEA-AUD-INV-20261222-N1H0", "plan_hash": "…from the preview…" }
```

- **Refusals:**
  - `409 plan_changed` (with the new plan) if either record changed since the preview;
  - `422 blocked` (with the plan);
  - `422 already_merged`.
- **The answer** is `202` with a receipt, read with `GET /v1/console/student-requests/{receipt}`. Its `resolution` holds `keep`, `retire`, `investigation` and `plan_hash`.
- **Lines, applied in this order at NexusLMS:**
  1. `enrollment_add` for each move;
  2. `enrollment_revoke` for each of the retired record's courses;
  3. `student_status` off for its logins (every conjoined school as one);
  4. `duplicate_link`.
- **Line results:** `enrolled`, `removed`, `deactivated`, and `linked` (or `unchanged`); `refused` with a `message`.
- **Afterwards**, NexusLMS sends `student.merged` for each retired login. The retired student's record then shows `merged_into`.

**Roll back** body:

```json
{ "format_version": "1", "request_id": "DUP-20261222-0001-RB", "reason": "…", "reason_category": "other", "mode": "reverse" }
```

- **Mode `reverse`** undoes, in reverse order, every step whose result took effect:
  - unlink (`unlinked`);
  - switch the logins back on (`activated`);
  - restore each removed course to the status it had before (`restored`, or `unchanged` if it isn't removed);
  - remove each course the resolution added (`removed`).

  A course added by the resolution that has progress since is removed with that work. Check before rolling back.
- **Other modes are reserved.** Command Center defines how other rollbacks should work (for example keeping courses started since), and each is tested on development before it is offered.
- **Refusals:**
  - `409 not_finished` until NexusLMS has answered the resolution;
  - `409 already_rolled_back`;
  - `404` for an unknown receipt, or one that isn't a resolution.
- **Afterwards**, NexusLMS sends `student.unmerged`.

### When a student is switched off or on

Every switch, whoever makes it (a console, a school admin, or the
school's clean-up of students who no longer sign in), comes as a
**`student.status`** feed item for each school login:

```json
{ "type": "student.status", "school": "01kx…", "dmz_student_id": "dmz_01kx…",
  "data": { "active": false, "source": "dmz", "reason": "Separated 12/15/2026, HR notice 4471",
            "category": "group_leader_request", "by": "manager@lexainova.example" } }
```

`source`: `dmz` (a console), `lms` (a school admin), `cleanup` (no
sign-in since a date), or `load` (a rebuild of the DMZ). A course
removed comes as `enrollment.status_changed` with `status: "cancelled"`.

## Order review (2026-12-19)

Every platform order line either goes on to its school or **waits for
review** here, on the DMZ where the order arrived (nexusdmz
docs/api/enrollments.md section 15): a line whose values the DMZ could not
put right, or that names a course, school, company or invitation it can't
use (stage `intake`), and a line the school refused, with the school's
reason (stage `school`). The Sun's `refused_enrollment` report for the line
says "held for review" and names the review; it is resolved when the
review closes.

Needs a console the DMZ administrator allowed to add enrollments
(`dmz:console:students`) and a named user (`as`) whose access rule allows
students. Only reviews in the console's schools and companies are shown.

| Call | What it does |
|---|---|
| `GET /v1/console/reviews?status=open` | Open reviews (`status=closed` for closed ones), paged by `after`/`limit`. |
| `GET /v1/console/reviews/{uid}` | One review: `problems`, the line as received (`line`, `profile`), `adjusted`, `sensitive`, and the school's `fields` for a correction form. |
| `POST /v1/console/reviews/{uid}/resubmit` | `{"line": {…}, "profile": {…}, "note": "…"}`: the line with these changes (`null` clears a value), checked like any order line. |
| `POST /v1/console/reviews/{uid}/reject` | `{"reason": "…"}`: the line is not enrolled. |

```json
{"format_version": "1", "data": {
  "uid": "rvw_01m9…", "status": "open", "stage": "intake",
  "order_id": "LNS-20261218-TTA1", "receipt": "enr_01m9…", "platform": "AeA onboarding",
  "school": {"uid": "01…", "name": "AeA L2/L3/L4"}, "company_id": null,
  "email": "test.student@example.test", "first_name": "Test", "last_name": "Student",
  "problems": [{"code": "invalid_value", "key": "address_state", "message": "Address State must be one of its options."}],
  "line": {"school_id": "01…", "type": "course", "course_id": 10, "email": "…"},
  "profile": {"address_state": "TE", "cert_suffix": "Sr"},
  "adjusted": ["cert_suffix"],
  "sensitive": [{"key": "ssn", "label": "SSN", "status": "reenter", "note": "Needs to be re-entered."},
                {"key": "dl_number", "label": "Driver License Number", "status": "on_file", "note": "On file; not shown."}],
  "fields": [{"key": "address_state", "label": "Address State", "type": "choice", "options": ["AL", "…"], "required": true}]
}}
```

- **Sensitive values are never shown.** One that was right is "on file" and
  goes with the resubmission unless you send a new one; one that was wrong
  (or that went to the school before it refused the line) "needs to be
  re-entered": staff fill it in on the resubmission (user, 2026-12-19).
- **Resubmit** answers `202` with the review (`resubmitted`) and `order`, the
  new order's receipt, which goes on like any other. If the line still has
  a problem, nothing is sent: `422` with every problem in `problems`. A
  closed review answers `409 closed`.
- **The platform sending the same student and course again** (accepted)
  closes the review as `superseded`; nothing more to do.
- Every step is in the DMZ's audit log, under the console user.
- **Email (optional).** The Sun can email addresses when lines go to review:
  `dmz:review-alerts support@… ops@…` on the Sun; `dmz:review-alerts --off`
  stops it (off by default). Satellites never email.
- **Lines refused before 2026-12-19:** `dmz:reviews:backfill --days=30`
  opens reviews for them (sensitive values were never kept: re-entered);
  any the platform has sent again since close at once.
- **DMZ admin page.** The same reviews can be worked on the DMZ itself:
  Admin → **Order reviews** (area "Order reviews": See to read, Change to
  resubmit or reject; given to levels that manage levels, seen by levels
  that see Enrollments). Same checks and audit, under the admin's email.

## Certificates issued in the Command Center (2026-12-23)

The instructor issues the official certificate in the Command Center. The
console uploads it here, and NexusLMS attaches it to the student's
enrollment, shows it in the student's profile and tells the student. NexusLMS
issues no certificate of its own at these schools; what it files itself is
the Student Acknowledgement, which is not a certificate.

```
POST /v1/console/enrollments/{lms_enrollment_id}/certificates?as={ops_user_email}
```

```json
{ "format_version": "1",
  "issuance_serial": "CERT-20261221-F31084201-A9C2E1",
  "school": null,
  "ean": "LNS-20261218-XXXX", "dmz_student_id": "dmz_01…",
  "course_sku": "AEA-L2", "completion_date": "12/21/2026",
  "filename": "Doe_John_AEA-L2_20261221.pdf", "content_type": "application/pdf",
  "sha256": "…", "pdf_base64": "…",
  "redacted_sha256": "…", "redacted_pdf_base64": "…",
  "supersedes": null }
```

- **Who may send it:** a console with `students` switched on, and an `as`
  user whose rule allows students (the same as change orders).
- **`lms_enrollment_id`** is the enrollment's `lms_enrollment_id` from
  `GET /v1/console/enrollments`. Two schools can use the same number. If
  they do, the answer is `409 ambiguous_enrollment` listing the schools; send
  `school` (the enrollment's `school`) to pick one.
- **Checked before it travels.** Each failure is answered at once and
  nothing is sent:
  - `ean` must be the enrollment's EAN. A RETAIL enrollment takes none, or
    `"RETAIL"` (`ean_mismatch`).
  - `dmz_student_id`, when sent, must be the enrollment's student
    (`student_mismatch`).
  - Both files must be valid base64 (`invalid_base64`), start with `%PDF-`
    (`not_a_pdf`), match their SHA-256 (`sha256_mismatch`) and be at most
    5 MB each (`413 too_large`).
  - `filename` ends in `.pdf` and has no path characters.
  - A removed enrollment takes no certificate (`enrollment_cancelled`).
- **The redacted copy** is the same certificate without the SSN, license
  number and date of birth. Consoles and portals only ever get this copy.
- **Idempotent on `issuance_serial`.** The same serial with the same files
  returns the same receipt. The same serial with different files is
  `409 idempotency_conflict`. A serial another console already sent for the
  school is `409 serial_taken`.
- **Corrections:** send a new serial with `supersedes` set to the old one.
  NexusLMS keeps the old version, marked as superseded.
- **The answer is `202` with a receipt.** Read it back with
  `GET /v1/console/student-requests/{receipt}`. The line's `result.status`
  is one of:
  - `attached`, with `lms_certificate_id` and `version`;
  - `already_attached`;
  - `refused`, with a `message`.
- **The files don't stay on the DMZ.** Both PDFs travel encrypted, outside
  the request's lines, and are deleted once NexusLMS has them. The request
  keeps only the serial, filename and SHA-256s.
- **Downloading it afterwards.** Once attached, the certificate shows under
  `enrollments[].certificates[]` like any certificate: `number` is the
  issuance serial, `version` is set, and `cancelled_at` marks a superseded
  version. Its `redacted_copy.download` serves the redacted copy, once it
  has reached this DMZ.
- **NexusLMS tells the student.** The student gets a dashboard note and an
  email with a sign-in link, never the PDF, and every download is audited.
  The Command Center should not email the certificate to the student itself.

## Certificate fields for the Command Center (2026-12-26)

The Command Center draws the official Texas DPS forms itself. To print the
statutory values it asks NexusLMS for them, one certificate at a time. It
gets only what that certificate needs, never the full SSN, and the DMZ keeps
none of it for more than five minutes.

```
POST /v1/console/enrollments/{lms_enrollment_id}/certificate-fields?as={ops_user_email}
```

```json
{ "format_version": "1",
  "school": "01m9b3wtp7zw793vtrxhef50a5",
  "issuance_serial": "CERT-20261225-F31084201-A9C2E1",
  "course_sku": "AEA-L2",
  "requested_fields": ["legal_name", "ssn_last4", "dl_number", "dl_state"] }
```

- **Who may send it:** a console with `students` switched on, and an `as`
  user whose rule allows students, as for certificate uploads.
- **Only a completed enrollment.** Any other status is answered at once with
  `409 not_completed` and nothing travels. `school` picks between two schools
  that share an enrollment number, as for uploads.
- **`requested_fields`** come from `legal_name` (the four name parts),
  `legal_first_name`, `legal_middle_name`, `legal_last_name`, `legal_suffix`,
  `ssn_last4`, `ssn_last6`, `dl_number`, `dl_state` and `dob`. Leave the list
  out to get everything the certificate's family allows.
- **The families**, decided in NexusLMS (its
  `resources/certificate-field-sets.json`):

  | Family | SKUs | Fields |
  |---|---|---|
  | Level II / OC / Level III / Firearms | `AEA-L2`, `AEA-OC`, `AEA-L3-ONLY`, `AEA-L3-REN-RANGE`, `AEA-L4-REN-RANGE`, `AEA-SHOTGUN` | name parts, `ssn_last4`, `dl_number`, `dl_state` |
  | TX DPS Continuing Education (CE / PI) | `AEA-CE-CR`, `AEA-CE-IND`, `AEA-CE-PI-U15`, `AEA-CE-PI-O15` | name parts, `ssn_last6` |
  | TX DPS Level IV / LTC | `AEA-L4`, `AEA-LTC` | name parts, `ssn_last4`, `dl_number`, `dl_state`, `dob` |

  A course belongs to a SKU when its code is the SKU, or the SKU followed by a
  dash and more: `AEA-L2-EN` and `AEA-L2-ES` are `AEA-L2`. The longest
  matching SKU wins, so `AEA-L4-REN-RANGE-ES` is `AEA-L4-REN-RANGE`, not
  `AEA-L4`. `course_sku`, when sent, must be that SKU.
- **The answer is `202`** with a `cf_…` receipt. Every request is a new
  fetch with its own receipt; nothing is answered from an earlier one.
- **Reading the answer:**

  ```
  GET /v1/console/certificate-fields/{receipt}?as={ops_user_email}
  ```

  `GET /v1/console/student-requests/{receipt}` gives the same answer for a
  `cf_` receipt. It is sent with `Cache-Control: no-store`. `data.status`
  (also `data.result.status`) is one of:

  - `pending`: NexusLMS hasn't answered yet. It collects on its cycle,
    usually within a minute or two, so poll every 15 to 30 seconds.
  - `ready`, with `result.fields`. Empty parts, such as the suffix, are `""`.
    **The values are deleted as they are read**, so this answer comes only
    once:

    ```json
    { "status": "ready",
      "result": { "status": "ready", "profile_qc_ok": true, "profile_qc_flags": [], "profile_qc_warnings": [],
        "fields_released": ["legal_first_name", "legal_middle_name", "legal_last_name", "legal_suffix", "ssn_last4", "dl_number", "dl_state"],
        "fields": { "legal_first_name": "Melanie", "legal_middle_name": "Elizabeth", "legal_last_name": "Giron",
          "legal_suffix": "", "ssn_last4": "1234", "dl_number": "12345678", "dl_state": "TX" } } }
    ```

  - `blocked_profile_qc`, with `profile_qc_ok: false` and the
    `profile_qc_flags`. The student's profile failed its check, so hold the
    certificate. The student has been shown what to fix; to email them as
    well, send a profile correction (below).
  - `refused`, with `code` and `message`. The codes are `not_completed`,
    `unknown_course_sku` (no family for this course), `sku_mismatch` and
    `fields_not_allowed` (a field beyond the family).
  - `picked_up`: already read. The values are gone, so ask again.
  - `expired`: not read within five minutes of arriving, so deleted. Ask
    again.
- **Nothing is kept.** The values travel from NexusLMS over the signed
  connection and are kept encrypted, never in the request's results. They are
  deleted the first time they are read, or five minutes after they arrive.
  NexusLMS audits each release: who asked, the console, the enrollment, the
  serial and the field names, never the values. The DMZ audits each pickup
  the same way.

## The student's profile check (2026-12-26)

NexusLMS checks the student's legal details as soon as they are entered, so
mistakes are fixed while the student is still taking the course. A field
that fails is refused at entry. Details entered before the check existed are
flagged. The DMZ holds flags only, never the values:

- `students/{id}`: each of `logins[]` has `profile_qc_status`,
  `profile_qc_flags`, `profile_qc_warnings` and `profile_qc_at`.
- `enrollments[]` (both in a student and in `GET /v1/console/enrollments`)
  has `profile_qc_status` and `profile_qc_flags` for the student at that
  enrollment's school.

`profile_qc_status` is `clean` or `needs_correction`. It is `null` when the
school has none of these fields, or the student hasn't been checked yet.
`needs_correction` holds certificate fields (`blocked_profile_qc`).

| Flag | Meaning |
|---|---|
| `digits_in_first_name`, `digits_in_middle_name`, `digits_in_last_name` | numbers in a certificate name, usually an ID number typed in the wrong field |
| `placeholder_middle_name` | "NMN", "N/A", "None" and the like in the middle name |
| `missing_first_name`, `missing_last_name` | a required certificate name is empty |
| `missing_dob`, `invalid_dob` | date of birth empty, or not believable (under 18, before 1900, in the future) |
| `missing_ssn` | SSN empty |
| `missing_dl_number`, `invalid_dl_number` | driver license number empty, or not one number (letters, digits and dashes, 4 to 20, no spaces) |
| `dl_matches_pocket_card` | the driver license number is the TX DPS pocket card number |
| `missing_dl_state` | driver license issuing state empty |
| `correction_requested` | the school asked for a correction and the student hasn't confirmed their details again |

**Warnings** (`profile_qc_warnings`) are shown to the student and don't hold
anything. Today there is one, `first_equals_last`: the certificate first and
last names are the same. Ask for a correction if it's wrong.

### Asking the student to correct their profile

```
POST /v1/console/students/{dmz_student_id}/request-profile-correction?as={ops_user_email}
```

```json
{ "format_version": "1", "note": "Check the spelling of your first name.", "request_id": null }
```

- **Who may send it:** the same as above.
- **What it does:** one line goes to each of the student's logins at the
  schools in your scope. NexusLMS then:
  - clears the student's confirmations, so they can change their details;
  - shows on their dashboard what to fix;
  - emails them what to check, never a value;
  - holds certificate fields until they have corrected their details and
    confirmed them again.
- **`note`** is optional, at most 500 characters, and is shown to the student
  and put in the email. Use it for what the check can't see, such as a
  misspelt name. **Never put an SSN, license number or date of birth in it.**
- **The answer is `202`** with a receipt. Read it with
  `GET /v1/console/student-requests/{receipt}`. Each line's `result.status`
  is `correction_requested`, with `emailed` (false when the student has no
  enrollment or no address), or `refused`.
