# Student Removal through NexusDMZ: How Command Center Reaches It

**For:** Hal (Command Center and the client portals)
**From:** the NexusLMS / NexusDMZ team
**Date:** 2026-12-17
**Matches:** *LEXaiNOVA Student Removal & Audit Instructions v1.0*

**Status:** built and tested on our development system. It goes live after
we deploy the Sun, the satellites and the NexusLMS update on aisa. We'll
tell you when, and confirm your console key and permissions at the same
time.

---

## 1. What changes in your procedure

Your SOP v1.0 has Operations remove the student **by hand in NexusLMS
Admin**, then click **Confirm LMS Removal** in Command Center.

With this feature, Command Center sends the removal to NexusLMS itself:

| SOP step | With the API |
|---|---|
| Group Leader submits the request in the portal (`REM-…` serial) | No change. |
| Ops removes the student by hand in NexusLMS Admin | Command Center calls **revoke** (section 4). NexusLMS removes the courses, and deactivates the student if asked. |
| Ops clicks **Confirm LMS Removal** | Command Center reads the **receipt** (section 5) and sees each course's result. |
| Portal: *Pending Ops LMS Removal* → *Removed from School* | Set it from the receipt's status, instead of a manual confirm. |
| Blanket PO action, emails to notifications@, Export Audit CSV | Still yours. We don't touch billing. |
| Pre-onboarding Delete / Recall Approval | Still yours. |

Your audit serial **`REM-YYYYMMDD-NNNN` becomes our `request_id`**.
NexusLMS writes it into its audit log next to every course removed and
every login switched off, with your reason category, your justification,
the Command Center user and the console's name. A search by serial on
either side finds the same event.

## 2. What you need from us (one time)

1. **A console key on a satellite DMZ.** This is the base URL, a key ID
   and a secret, sent privately and never by email. Command Center has no
   console key today. Tell us which satellite Command Center should use
   (for Lone Star students that is `https://lonestardmz.lexainova.com`),
   or whether you want one key per satellite.
2. **The console allowed to remove students.** We switch this on for
   your console (`dmz:console:students`).
3. **Your users allowed.** Each Command Center user who may remove students
   needs `"students": true` in their access rule. Your console can set
   this itself (we'll give your console the right to manage access):

   ```
   PUT /v1/console/access/{user email}
   { "format_version": "1", "companies": null, "see_questions": false,
     "students": true, "changed_by": "hal@…" }
   ```

   Every removal names the user with `?as={user email}`.

   **Group Leaders in the portal should not have this.** They submit
   requests; Operations carries them out.

## 3. Signing requests

These calls use the same signing as every other NexusDMZ console call. The
full write-up, with Python and Node examples, is section 3 of
`nexusdmz/docs/api/console.md`, which you already have. In short:

- Headers: `X-NexusDMZ-Key`, `X-NexusDMZ-Timestamp` (Unix seconds, within
  5 minutes), `X-NexusDMZ-Nonce` (16–64 random characters, new each time)
  and `X-NexusDMZ-Signature`.
- The signature is the lower-case hex HMAC-SHA256, keyed with your
  secret, of these lines joined by `\n`: timestamp, nonce, METHOD,
  path **with the query string** exactly as sent (including `?as=…`), and
  the body bytes.
- Check the connection with `GET /v1/console/ping?as={user}`. The answer
  shows `"students": true` for the console, and for the user under `as`,
  when both are allowed.

## 4. The calls

### 4.1 Find the student

```
GET /v1/console/students?ean=LNS000123
GET /v1/console/students?email=officer@example.com
```

This returns the student's `dmz_student_id` (it starts `dmz_`). The search
only covers students your console may see.

### 4.2 See their enrollments and status

```
GET /v1/console/students/{dmz_student_id}
GET /v1/console/enrollments?student={dmz_student_id}
```

Each enrollment has `id`, `course.code` (your SKU), `ean`, `status`,
dates and certificates. The student read also has `logins`: one per school
in your scope, with `active` (false = switched off), `status_at`,
`status_source`, `status_reason` and `status_category`.

### 4.3 Remove (revoke)

```
POST /v1/console/students/{dmz_student_id}/revoke?as={ops user email}
```

**Full school / program removal:**

```json
{ "format_version": "1",
  "request_id": "REM-20261217-0001",
  "reason_category": "group_leader_request",
  "reason": "Separated 12/15/2026, HR notice 4471",
  "all": true,
  "deactivate": true }
```

**Specific course(s) only:**

```json
{ "format_version": "1",
  "request_id": "REM-20261217-0002",
  "reason_category": "course_not_required",
  "reason": "Reassigned to armed post; TX-UN-101 no longer required",
  "course_codes": ["TX-UN-101"] }
```

**Switch off only, no courses removed** (for example, a disciplinary hold):

```json
{ "format_version": "1", "request_id": "REM-20261217-0003",
  "reason_category": "suspended_disciplinary", "reason": "Hold pending review",
  "enrollments": [], "deactivate": true }
```

| Field | Rules |
|---|---|
| `request_id` | Your audit serial. 6–100 of `A-Z a-z 0-9 . _ -`. Sending the same serial with the same content returns the same receipt (safe to retry). The same serial with different content gets `409 idempotency_conflict`. |
| `reason_category` | Required. One of `group_leader_request`, `dropout_no_show`, `suspended_disciplinary`, `course_not_required`, `other`. These are your five SOP categories. |
| `reason` | Required. Your written justification, up to 2,000 characters. |
| Courses | Exactly one of `"all": true`, `"course_codes": [...]` (codes match regardless of upper or lower case) or `"enrollments": [ids]`. |
| `deactivate` | Optional, default `false`. |

The answer is **`202 Accepted`** with a **receipt** (`enr_…`). Store it
next to your `REM-` serial.

### 4.4 Reactivate

```
POST /v1/console/students/{dmz_student_id}/activate?as={ops user email}
{ "format_version": "1", "request_id": "REM-20261218-0004",
  "reason_category": "other", "reason": "Rehired 12/18/2026" }
```

## 5. Following the request (receipt)

```
GET /v1/console/student-requests/{receipt}
```

The request travels satellite → Sun → NexusLMS → back. This usually
takes **one to a few minutes**, so poll every minute or so.

```json
{ "format_version": "1", "data": {
  "receipt": "enr_01kx…", "request_id": "REM-20261217-0001",
  "status": "completed", "kind": "students",
  "reason": "Separated 12/15/2026, HR notice 4471", "reason_category": "group_leader_request",
  "lines": [
    { "index": 0, "type": "enrollment_revoke", "course_code": "TX-UN-101", "lms_enrollment_id": 19430,
      "result": { "status": "removed" } },
    { "index": 1, "type": "enrollment_revoke", "course_code": "LTC-EN", "lms_enrollment_id": 19431,
      "result": { "status": "objection", "message": "The student paid for this course (no EAN); it was not removed." } },
    { "index": 2, "type": "student_status", "active": false,
      "result": { "status": "deactivated", "schools": 4, "changed": 4 } } ] } }
```

**Request `status`:** `received` / `collected` / `at_school` while it is
on its way, then `completed` (every line answered), `partial` (some lines
were refused) or `refused` (every line was refused).

**Each line's `result.status`:**

| Result | Meaning | What Ops should see |
|---|---|---|
| `accepted` | Not answered yet. | Pending. |
| `removed` | The course was removed (cancelled; its record and history are kept). | Done. |
| `already_removed` | It had been removed before. | Done. |
| `objection` | **The student paid for this course themselves** (no EAN). It was **not removed**, and the objection is in the audit log. | Show it: this course stays. |
| `deactivated` / `activated` | The student was switched off / on. `schools` = how many of their logins switch together (the conjoined AeA schools act as one). | Done. |
| `unchanged` | The student was already in that state. | Done. |
| `refused` | Not done; `message` says why. | Show the message to Ops. |

Reasons you may see a `refused`:
- a **completed course whose certificate is still within the school's
  retention period** (the message gives the date it can go);
- an account that is **also staff** (only students are switched this way).

**Suggested portal status:**
- *Removed from School*: `completed`, with no `objection` or `refused` lines.
- *Removed (with exceptions)*: anything else, showing the line messages.

## 6. Rules to know

- **Only courses your console can see** can be removed.
- **Courses the student paid for are never removed** this way (`objection`).
- **Seats are not given back in NexusLMS.** LEXaiNOVA's seat and PO
  accounting is yours (Section 6, Blanket PO).
- **Deactivation applies to students only**, and switches the student
  off at **every conjoined AeA school at once**.
- **Every switch off or on is reported back**, whoever made it (Command
  Center, a school admin in NexusLMS, or the school's cleanup of students
  who no longer sign in). It arrives as a `student.status` item in
  `GET /v1/console/feed`, with `active`, `source`, `reason`, `category`
  and `by`. A removed course arrives as `enrollment.status_changed` with
  `status: "cancelled"`. Command Center and the portals can stay current
  from the feed, even for removals that didn't start with you.

## 7. Errors

| Code | Status | Meaning |
|---|---|---|
| `as_required` | 403 | No `?as=` user. |
| `students_not_allowed` | 403 | The console or that user is not allowed. |
| `not_found` | 404 | The student is outside your view. |
| `invalid` | 422 | A field is missing or wrong (`errors` lists them). |
| `unknown_course` | 422 | No open enrollment you can see in these `course_codes` (listed). |
| `unknown_enrollment` | 422 | These enrollment ids are not the student's, or are outside your view. |
| `nothing_to_do` | 422 | No courses and no login at a school in your scope. |
| `idempotency_conflict` | 409 | The `request_id` was already used with different content. |

## 8. Questions for you

1. Which satellite or satellites should Command Center's console key be
   on?
2. Which Command Center users should be allowed to remove students?
3. Do you want the Lone Star portal to call `GET /v1/console/students`
   and the receipt read (read-only) to show live status to Group Leaders?
   Their key would not have the remove permission.

The full reference is the "Students" section of
`nexusdmz/docs/api/console.md`.
