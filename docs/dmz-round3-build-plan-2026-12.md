# NexusDMZ round 3: build plan for the distributed DMZ cluster

**NexusLMS team, 9 December 2026. For Wes, Hal, Luis and the development
partner.** The decisions are NexusLMS `intent/32` decisions 52–75 (round 3,
user, 9 December 2026). How an onboarding site uses the new enrollment API
is in its own document: `nexusdmz/docs/api/enrollments.md` (also
`docs/dmz-enrollment-api-for-onboarding-2026-12.md` in NexusLMS).

---

## 1. What we are building

The DMZ cluster becomes a **distributed database**. Two flows run through
it:

```
Classroom data:  NexusLMS ──► Sun DMZ ──► satellite DMZ ──► LEXaiNOVA consoles
Enrollments:     LEXaiNOVA console ──► onboarding site ──► satellite ──► Sun ──► NexusLMS
                 WooCommerce site ───────────────────────► satellite ──► Sun ──► NexusLMS
```

**Every call still goes one way** (decision 52). NexusLMS calls the Sun,
the Sun calls the satellites, consoles and platforms call the satellites.
Data going the other way rides on those calls:

| Call (as today) | What comes back on it (new) |
|---|---|
| Platform → satellite: `POST /v1/enroll/orders` | a receipt |
| Sun → satellite: the push every minute | the satellite's answer hands over queued enrollments and report resolutions |
| NexusLMS → Sun: each school's cycle every minute | the Sun's answer says what is waiting; NexusLMS fetches it with follow-up calls in the same cycle and reports the results |
| Sun → satellite: the next push | each enrollment's result, the new student and their activity |
| Console → satellite: reads | reports to review; the console writes notes and resolutions |

**What stays:** NexusLMS works on its own and keeps its own order API
(decision 60); server4 (2021 Training) is not connected to any DMZ; the
classroom flow and the console read API are unchanged.

## 2. Timing

With the default one-minute cycles. **Each cycle is configurable** (decision 77): the Sun's push to each satellite, and each school's cycle with the Sun. The satellite's receipt and lookups tell the platform when to ask again (`check_again_after`, decision 78), worked out from the current settings:

| Step | Typical | At most |
|---|---|---|
| Platform → satellite | at once (receipt) | at once |
| Satellite → Sun (collected on the Sun's next push) | 30 s | 1 min |
| Sun → NexusLMS (the school's next cycle) | 30 s | 1 min |
| NexusLMS enrolls and reports the result to the Sun | seconds | seconds |
| Result back to the satellite (the Sun's next push) | 30 s | 1 min |
| **Platform sees the result** | **about 2 minutes** | **about 3–4 minutes** |

The student's welcome email with the set-password link is sent by NexusLMS
as soon as it enrolls them, so it usually arrives before the platform's
lookup shows "enrolled". A student's own change to their details goes to
the Sun at once (decision 71).

## 3. Stages

Each stage is built with tests, deployed to the aisa test cluster (Sun +
three satellites + `class.ai-securityacademy.com`), and checked end to end
before the next. Nothing goes to server4.

### Stage 0: NexusLMS order API fixes (prerequisites)

- **Company on course lines.** Today `company` is used only on `group_seats`
  lines. A course line with a company puts the student into that company's
  group at the school (created if missing), so the DMZ knows the student's
  company and company filtering can work.
- **Company by ID.** A line may carry `company_id` (the DMZ company list,
  decision 34); the group gets that company ID. Groups created from a name
  alone keep working as today.
- **Independent students** (decision 76). `INDEPENDENT` is a reserved
  company ID meaning no sponsoring company: a line with it (or with no
  company) puts the student in no company group. NexusLMS refuses it as a
  group's company ID.
- **School manager source.** The order path records where an enrollment
  came from (`store`, `dmz`) so the audit trail and reports can say so.

### Stage 1: catalogs and field definitions to the cluster (decision 62)

- NexusLMS sends each connected school's **catalog** to the Sun: published
  courses and packages (ID, title, state course number), the school's
  **profile field definitions** (key, label, type, options, required,
  format, sensitive, acknowledgement, certificate part), and its groups
  with company IDs. Sent on change and once a day. Every catalog the
  satellites serve lists `INDEPENDENT` among its companies.
- The Sun stores it and pushes it to the satellites (new push item
  `catalog`, filtered like everything else by the satellite's schools).
- Satellites keep the latest catalog per school.

### Stage 2: the enrollment API on satellites (decisions 53, 61, 63–67)

- **Platform keys:** a key per platform per satellite, Bearer over HTTPS,
  stored hashed; each key lists the **schools it may enroll into**
  (decision 66). Admin page **Platforms** (add, issue, revoke, schools) and
  `dmz:platform:*` commands.
- **Endpoints** (full contract in the onboarding document):
  `GET /v1/enroll/ping`, `GET /v1/enroll/catalog`,
  `POST /v1/enroll/orders`, `GET /v1/enroll/orders/{idempotency_key}`.
- The order payload is NexusLMS's `/orders/process` payload with a
  **`school_id` on every line** (decision 63).
- **Checked at the satellite:** signature/key, allowed schools, the course
  or package exists and is published in that school's catalog, required
  fields present, formats (dates, SSN, ZIP, phone, choices).
  Lines that fail are refused at once with a reason.
- **Stored** as an enrollment request with a receipt. Sensitive values are
  encrypted, held only until the Sun has collected the request, then
  deleted (decision 64).
- Repeating an idempotency key returns the same receipt; reusing it with a
  different body is refused.
- The receipt and every lookup carry `check_again_after` (seconds), from
  the configured cycles.

### Stage 3: satellite → Sun (the push answer carries enrollments)

- The satellite's answer to the Sun's push batch includes up to 100 queued
  enrollment requests.
- The Sun stores each one in its **enrollment inbox**, per school, with the
  values encrypted (decision 40), and confirms them in its next push
  (`ack`). Only then does the satellite delete its sensitive values and
  mark the request **collected**.
- The Sun **merges** the request into its known students (decision 32
  matching on names, email and phone): known student or new.

### Stage 4: Sun → NexusLMS (follow-up calls in each cycle)

- Each connected school's cycle **always** contacts the Sun once a minute,
  even with nothing to send (today it calls only when its outbox has
  something): `GET /v1/inbox` with the school's key answers with what is
  waiting for that school.
- NexusLMS fetches the waiting enrollments, applies each through the same
  code as the order API (source `dmz`, idempotency on the Sun's request ID),
  and posts the results back: `POST /v1/inbox/results` (per line: enrolled
  with user and enrollment IDs, seats added, or refused with reason; and the
  values skipped because the field was already filled).
- Enrollment values **fill blanks only** (decision 68).

### Stage 5: results back down

- The Sun pushes each result to the satellite the request came from (new
  push item `enrollment_result`).
- The platform's lookup now shows the final status. The new student and
  their activity reach the satellite through the classroom flow as today.

### Stage 6: student details to the Sun (decisions 56, 71)

- After enrollment, NexusLMS sends the student's **profile values** to the
  Sun (sensitive ones encrypted in the DMZ's own store), and later their
  documents (decision 40).
- A student's **own edit** on their dashboard is sent to the Sun **at
  once**, retrying through the outbox if the Sun can't be reached.
- Satellites receive masked values only (last 4 for sensitive fields), if
  and when profile data is shown to consoles (decision 64).

### Stage 7: the reporting channel (decisions 68, 69, 72–75)

- **The Sun raises reports:**
  - **never-change mismatches:** the Sun's DMZ manager designates which
    field keys never change (a setting on the Sun, decision 72); an
    enrollment or update with a different value raises a report;
  - **refused enrollments** (from the satellite, the Sun or the school);
  - **possible duplicates** (a known person on a new login, decision 22);
  - **skipped values** (enrollment values not saved because the field was
    filled).
- Reports are pushed to the satellites that hold the student, and read by
  consoles: `GET /v1/console/reports` (with `as=`). They reach only
  consoles whose scope holds the student, and only users whose access rule
  allows reports (decision 74; levels replace this later).
- **Open until resolved** (decision 73): the admin adds notes and resolves
  with a **required reason** (why it is different, or why it was changed):
  `POST /v1/console/reports/{id}/notes`, `POST /v1/console/reports/{id}/resolve`.
  The satellite hands these to the Sun on its next push; the Sun's admin
  pages show every report and its **audit trail** (raised, viewed, noted,
  resolved, by whom, when). Correcting the student's record itself happens
  in NexusLMS: the student dashboard is authoritative (decision 57).

### Stage 8: WooCommerce plugin, school manager mode (plugin 3.5)

- The plugin connects either to **one school** (NexusLMS, as today) or to a
  **school manager** (a satellite's enrollment API).
- In school manager mode, product mapping picks **school and course** from
  the satellite's catalog; checkout fields come from the catalog's field
  definitions for the schools in the cart; orders go to
  `POST /v1/enroll/orders`; order notes show the result from the lookup.

### Stage 9: before any client goes live

Scheduled when needed, not a gate on building or testing the earlier
stages (decision 79). Until real enrollments flow, the cluster carries test
values only (decision 80).

- **Company filtering on the push** (from the onboarding spec v1.0 review):
  a satellite can be limited to companies as well as schools, so a client's
  satellite never holds other companies' or retail students.
- **Hardening:** firewall on aisa, an IP allowlist for each satellite's
  enrollment and console endpoints, rate limits at the web server, SSH
  key-only.

## 3a. Build status (2026-12-09)

Stages 0–8 and stage 9's company filtering are **built**; the hardening
part of stage 9 waits for the go-ahead (it touches all of aisa).

| Stage | Where | What was built |
|---|---|---|
| 0 | NexusLMS | `line_items.*.company_id` (INDEPENDENT reserved, decision 76); company groups found or made by company ID; `source` on the order log (store / dmz); results carry `index`, `user_id`, `enrollment_ids`, `company_id`; skipped profile values say whether they `differs` |
| 1 | both | `PUT /v1/catalog` on the Sun (published courses, offered packages, field definitions, groups with company IDs, unpublished IDs); NexusLMS sends it on change and daily; the Sun pushes it to satellites |
| 2 | NexusDMZ | `/v1/enroll/{ping,catalog,orders,orders/{key}}` with Bearer platform keys; line checks; idempotency (409 on a different body); `check_again_after`; commands `dmz:platform:add/key/revoke/status/list` |
| 3 | NexusDMZ | the push answer hands up waiting requests (sensitive values included) and console report steps; the Sun collects, splits per school, reports refused lines |
| 4 | both | `GET /v1/inbox?cycle_seconds=` and `POST /v1/inbox/results` on the Sun; NexusLMS `dmz:cycle` (every 15 s, each school on its own cycle, default 60 s) applies each item through the order code (source dmz, key `dmz:<ref>`) |
| 5 | NexusDMZ | the Sun pushes `enrollment_update` (status and every line) to the satellite holding the request; the satellite deletes the sensitive values and answers lookups from it |
| 6 | both | `PUT /v1/students/profile`; NexusLMS sends a student's whole profile after a DMZ enrollment and at once on any change (the outbox entry holds no values) |
| 7 | NexusDMZ | reports (refused enrollment, skipped value, never-change mismatch, possible duplicate) with steps; pushed to satellites; console `GET /v1/console/reports`, `GET …/{uid}` (records "viewed"), `POST …/notes`, `POST …/resolve` (reason required); `see_reports` on access rules; `dmz:never-change` on the Sun |
| 8 | plugin 3.5 | a destination can be a school through a school manager (address, platform key, school ID); catalog and checkout fields from the satellite; receipt, then the lookup until finished |
| 9 (part) | NexusDMZ | `dmz:satellite:companies` limits a satellite to companies; `dmz:satellite:cycle` sets its push interval |

Admin pages added: **Enrollments** (platforms, requests, the Sun's inbox)
and **Reports to review**; Satellites shows each one's companies and push
interval. Tests: NexusDMZ `Round3Test`, NexusLMS `DmzCycleTest` and
`OrderCompanyTest`.

## 4. Who does what

| Work | Who |
|---|---|
| Stages 0–9 (NexusLMS, NexusDMZ, store plugin) | NexusLMS team |
| The onboarding site's EAN ledger, identity proofing, gates, and calls to the satellite's enrollment API | Luis and the development partner (onboarding document) |
| Console: reading reports, notes and resolutions; per-user report access | Luis (LEXaiNOVA), after stage 7 |
| Which schools and companies each satellite and platform key gets; the never-change fields | Wes, with Hal (DMZ manager settings) |

## 5. Still open

- DaVinci levels for reports and profile data (decision 48), replacing the
  per-user report flag.
- Documents to the Sun (stage 6, later part) and certificates.
- The onboarding spec (AEA-SPEC-ONBOARD-001 v1.0) needs updating: the
  onboarding site calls a **satellite**, not NexusLMS (supersedes its
  Pattern A). The v1.0 → v1.1 change list (28 items, by section) is the
  appendix of the onboarding guide. v1.1 made them; the corrections for v1.2
(items 29–34) follow them there.
