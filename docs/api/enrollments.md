# NexusDMZ enrollment API: guide for student onboarding sites

**Format 1. Contract written 9 December 2026; not live yet.** The NexusLMS
team builds it in stages (`docs/dmz-round3-build-plan-2026-12.md` in
NexusLMS): stage 2 makes the endpoints answer (receipt and checks), stages
3–5 make results come back. Build against this document; test on
`https://testdmz.lexainova.com` first. Decisions behind it: NexusLMS
`intent/32` decisions 52–80.

**For:** the student onboarding site (`ai-securityacademy.com/student-onboarding/`)
and any other enrollment platform. The WooCommerce plugin uses the same API.

---

## 1. Where you connect

- **You send enrollments to a satellite DMZ** (for example
  `https://lonestardmz.lexainova.com`). Never to the Sun
  (`nexusdmz.lexainova.com`), never to NexusLMS directly.
- The satellite is a **school manager**: one connection enrolls into any of
  the schools your key allows. Every course line says which school it is
  for.
- The satellite passes the enrollment to the Sun, the Sun to the school in
  NexusLMS. NexusLMS creates the student's login (one per school), enrolls
  them and emails them a link to set their own password. The result comes
  back to the satellite, where you look it up (section 6).
- **A LEXaiNOVA console never calls this API.** A console asks the
  onboarding site to start an onboarding; the onboarding site calls this
  API.

## 2. Your key

The DMZ administrator gives you, **per satellite**, privately:

- the **base URL**, for example `https://lonestardmz.lexainova.com`;
- a **platform key** (a long random token), sent on every request as
  `Authorization: Bearer <key>`;
- the list of **schools** the key may enroll into.

Keep the key in your server's secret store or environment, never in
browser code, the database, logs or tickets. HTTPS only. The administrator
can also limit the key to your server's IP addresses. A lost key is revoked
and replaced on the satellite's **Platforms** page.

## 3. Endpoints

| Call | Purpose |
|---|---|
| `GET /v1/enroll/ping` | Check the key; shows the platform name and the schools it may enroll into. |
| `GET /v1/enroll/catalog` | The schools you may enroll into: courses, packages, companies and the student fields each school needs. |
| `POST /v1/enroll/orders` | Send an enrollment. Answers at once with a receipt. |
| `GET /v1/enroll/orders/{idempotency_key}` | The enrollment's status and, once back, its result. |
| `POST /v1/enroll/invitations/verify` | Round 5: check that the student holds an invitation, and read it (section 12). |

All bodies are JSON (`Content-Type: application/json`,
`Accept: application/json`). Times are UTC, ISO 8601 with `Z`.

## 4. The catalog

`GET /v1/enroll/catalog`

```json
{
  "format_version": "1",
  "updated_at": "2026-12-09T15:00:00Z",
  "schools": [
    {
      "school_id": "01m9b3wtp7zw793vtrxhef50a5",
      "name": "AeA Security and Training (L2/L3/L4)",
      "courses":  [ { "id": 42, "title": "Level III Commissioned Security Officer", "state_course_id": "..." } ],
      "packages": [ { "id": 7,  "title": "Level II + Level III", "course_ids": [41, 42] } ],
      "fields": [
        { "key": "birth_date", "label": "Date of birth", "type": "date", "required": true,
          "format": null, "sensitive": false, "acknowledgement": false, "options": null, "help_text": null },
        { "key": "ssn", "label": "Social Security number", "type": "text", "required": true,
          "format": "ssn", "sensitive": true, "acknowledgement": false, "options": null, "help_text": "..." },
        { "key": "ack_confirmed", "label": "I confirm the information above is true and correct.", "type": "yes_no",
          "required": true, "format": null, "sensitive": false, "acknowledgement": true, "options": null, "help_text": "..." }
      ]
    }
  ],
  "companies": [ { "company_id": "LONESTAR", "name": "Lone Star Security" },
                 { "company_id": "RETAIL", "name": "Retail (no sponsoring company)" } ]
}
```

- Only **published** courses and packages appear. Enroll by their `id`
  within that school.
- Cache the catalog for up to 15 minutes; it changes when a school
  publishes a course or edits its student fields.
- `school_id` is permanent (26 characters). Names can change; never key
  anything on a name.
- **`RETAIL`** (was `INDEPENDENT`) is always in `companies`: a student with no sponsoring
  company. It is reserved; no real company can use that ID.

## 5. Sending an enrollment

### 5.1 Build the form from the catalog's fields

For the schools in the student's authorization (the EAN's courses):

1. Take the `fields` of every school involved and **merge them by `key`**:
   the same key in two schools is **one** question (the schools share the
   PSB-13 keys). A field is required if any of those schools requires it.
2. Show each field once, in the order given.
3. Check values before sending, using these rules (the DMZ checks them
   again):

| `type` / `format` | Send |
|---|---|
| `text` | a string, at most 500 characters |
| `text`, format `ssn` | `"123-45-6789"` |
| `text`, format `zip` | `"75034"` or `"75034-1234"` |
| `text`, format `phone` | `"(972)555-0142"` |
| `date` | `"YYYY-MM-DD"` |
| `choice` | one of `options`, exactly as written |
| `multi_choice` | an array of `options` |
| `yes_no` | `true` or `false` |

4. **Acknowledgement fields** (`acknowledgement: true`) are statements the
   student confirms. Show the label and help text in full; send `true`
   **only** when the student ticked it themselves. Once confirmed in
   NexusLMS they lock; a later enrollment never asks again.
5. **Sensitive fields** (`sensitive: true`, for example SSN and driver's
   license): never store them in WordPress or your database, never log
   them, never put them in a URL. Send them in the enrollment body only.

### 5.2 The request

`POST /v1/enroll/orders`, `Authorization: Bearer <key>`

```json
{
  "format_version": "1",
  "order_id": "LNS-2026-8K4M-9X2P",
  "idempotency_key": "LNS-2026-8K4M-9X2P",
  "source": "onboarding",
  "purchaser": { "name": "Lone Star group manager", "email": "manager@lonestar.example" },
  "line_items": [
    {
      "school_id": "01m9b3wtp7zw793vtrxhef50a5",
      "type": "course",
      "course_id": 42,
      "email": "jordan.officer@example.com",
      "first_name": "Jordan",
      "last_name": "Officer",
      "phone": "(972)555-0142",
      "state": "TX",
      "company_id": "LONESTAR",
      "profile": {
        "birth_date": "1991-06-15",
        "birth_state": "TX",
        "dl_number": "12345678",
        "dl_state": "TX",
        "ssn": "123-45-6789",
        "ack_confirmed": true
      }
    },
    {
      "school_id": "01m8yewm2p9q5r05zm9qq8fx7x",
      "type": "course",
      "course_id": 12,
      "email": "jordan.officer@example.com",
      "first_name": "Jordan",
      "last_name": "Officer",
      "company_id": "LONESTAR",
      "profile": { "birth_date": "1991-06-15" }
    }
  ]
}
```

- **One request per authorization** (per EAN), with a line per course,
  across schools. Use the EAN as `order_id` and `idempotency_key`.
- A `course` or `group_seats` line names its course by `course_id`, **or by
  `course_code` (and `language`)**: see section 14. Routing by code is the
  preferred way for onboarding orders (AEA-REF-ROUTE-001).
- `type`: `course` (`course_id` = a course ID), `curriculum` (`course_id` =
  a package ID), `extension` (`extension_days`; `course_id` optional), or
  `group_seats` (`quantity`; seats for the company's group at that school;
  `email` is the group manager's).
- `company_id`: from the catalog's `companies`. It puts the student in that
  company's group at the school. For a student with no company send
  `RETAIL` (no company group); a line without `company_id` is treated
  as `RETAIL`, **unless the line has an EAN** (round 8, below): then it is
  kept with no company and its company code. (`RETAIL` replaced
  `INDEPENDENT` on 2026-12-10; the old spelling is still accepted and read
  as `RETAIL`.) **Onboarding orders need not send `company_id`:** the
  EAN's company code designates the company.
- `ean` (2026-12-10): the EAN the enrollment comes with, up to 32 letters,
  digits, `.`, `_` or `-`. Send it on the order (every line's) or on a line
  (that line's own). **Left out, on an order whose `source` is
  `onboarding`, every line takes the order's `order_id` as its EAN**
  (round 8, 2026-12-11: the EAN is the `order_id` on onboarding orders,
  whatever the line's company; the onboarding tools answer for their
  order IDs). An order from any other source never does (a walk-in's or
  the store's order number is not an EAN: send `ean` if it has one). It is
  stored with the student's enrollment in NexusLMS and at the DMZ.
- **Company code (round 8, 2026-12-11):** the first 3 characters of the
  EAN, when they are letters, upper-cased (`LNS-20261211-UN8Q` carries
  `LNS`). The code designates the company: the Sun keeps which
  `company_id` each code stands for, set by the DMZ administrator or an
  allowed console (`docs/api/console.md`, Company codes), and that company
  sees every enrollment carrying the code. Nothing about the code is sent
  to NexusLMS: no company group is joined or created for it. **No EAN means the course is RETAIL**: a course
  the student pays for themselves. An EAN is the sponsoring company's
  consent to see that course; other companies see a course only with the
  student's consent (NexusLMS intent/34).
- `profile` holds only the keys that school's `fields` lists; send each
  school's line the values for its own fields (the merged form fills them).
- **Values fill blanks only.** For a student the schools already know,
  anything they entered themselves stays; differences are reported to the
  administrators (section 7).

### 5.3 The answer: a receipt

`202 Accepted`

```json
{
  "receipt": "enr_01m9c8k2...",
  "idempotency_key": "LNS-2026-8K4M-9X2P",
  "status": "received",
  "check_again_after": 60,
  "lines": [
    { "index": 0, "status": "accepted" },
    { "index": 1, "status": "accepted" }
  ]
}
```

- **Every line either goes on or waits for review** (section 15,
  2026-12-19). Values are first put in their field's form where that can
  be worked out (`"SR"` → `"Sr"`, `"TEXAS"` → `"TX"`, phones in any
  punctuation); an accepted line lists what was reformatted in `adjusted`.
  A line that still has a problem comes back `"status": "held"` with its
  first problem's `code` and `key`, every problem in `problems`, and the
  `review` it waits in. The other lines still go ahead.
- **Sending the same `idempotency_key` again returns the same receipt**:
  safe to retry after a timeout. The same key with a different body is
  refused (`409 idempotency_conflict`).

## 6. Looking up the result

`GET /v1/enroll/orders/LNS-2026-8K4M-9X2P`

```json
{
  "receipt": "enr_01m9c8k2...",
  "status": "completed",
  "check_again_after": null,
  "received_at": "2026-12-09T15:02:10Z",
  "collected_at": "2026-12-09T15:02:41Z",
  "completed_at": "2026-12-09T15:03:30Z",
  "lines": [
    { "index": 0, "status": "enrolled", "login": "new", "lms_user_id": 812,
      "enrollment_ids": [5531], "welcome_email": true,
      "skipped_values": [] },
    { "index": 1, "status": "enrolled", "login": "existing", "lms_user_id": 377,
      "enrollment_ids": [5532], "welcome_email": true,
      "skipped_values": [ { "key": "birth_date", "reason": "Already filled in; left as it was." } ] }
  ]
}
```

**Order status**

| `status` | Meaning |
|---|---|
| `received` | At the satellite. |
| `collected` | The Sun has it; sensitive values are gone from the satellite. |
| `at_school` | Sent to the school(s) in NexusLMS. |
| `completed` | Every line has its result. |
| `partial` | Some lines done, some held for review (or refused). |
| `held` | Every line waits for review at Command Center (section 15); look again after `check_again_after` (900 s). |
| `reviewed` | Every held line has been dealt with: see each line. |
| `refused` | Every line refused (only lines that are not enrollments, from consoles). |

**Line status:** `accepted` (waiting), `enrolled`, `seats_added`,
`extended`, `held` (waiting for review, with `code`, `message`, `problems`,
`review`), and once a review closes `resubmitted` (Command Center corrected
it: `receipt` is the new order's), `superseded` (you sent the student and
course again: `receipt` is that order's) or `rejected` (`message` is the
reason).

**How to wait:** the receipt and every lookup carry **`check_again_after`**
(seconds): wait that long before asking again (`null` once the order is
finished). Don't hard-code an interval. The cycles between satellites, the
Sun and NexusLMS are configurable, and `check_again_after` follows the
current settings. With the default one-minute cycles the result usually
arrives in about **2 minutes**, at most 3–4. Show the student "Setting up
your courses…". If nothing has come back after 10 minutes, tell the student
they will receive an email from each school, and keep checking in the
background. Each school emails the student its own set-password link (one
login per school, the same email address).

## 7. What happens behind the API (for your support staff)

- The Sun matches the student with those it already knows (name, email,
  phone) so the same person has one DMZ student ID across schools.
- **Reports** go to the LEXaiNOVA console for the right admin, and stay
  open until resolved with a reason: a value that should never change
  (for example date of birth) that differs from what the school holds, a
  refused enrollment, a possible duplicate, or a value skipped because the
  field was already filled.
- The student manages their own details on their NexusLMS dashboard; that
  is the authoritative copy.

## 8. Errors

| Answer | Meaning |
|---|---|
| `401 unauthenticated` | Missing or wrong key, or the key was revoked. |
| `403 school_not_allowed` | A line names a school your key may not enroll into (line-level `refused` with this code when other lines are fine). |
| `409 idempotency_conflict` | The key was used before with a different body. |
| `422 invalid` | The order itself is malformed (no `order_id`, `idempotency_key` or `line_items`); `errors` lists fields. A line's own fields never refuse the order: that line is held (section 15). |
| `429` | Too many requests; wait for `Retry-After`. |

Line codes (on `held` lines, and in `problems`): `invalid` (a line field, with `key`), `unknown_invitation` and the other invitation errors (`key` `invitation_id`), `unknown_school`, `school_not_allowed`,
`unknown_course`, `course_not_published`, `wrong_school` (`school_id`, `course_id`),
`code_mismatch` (`course_id`), `requires_course` (`requires_any`), `not_with` (`excludes_any`) (section 14), `missing_field` (`key`),
`invalid_value` (`key`, reason), `unknown_company` (seat lines only since round 5; `RETAIL` is never unknown), `not_invited` (round 5: the line is not one its invitation names, or is for another email), and from the school
itself `school_refused` (with its message).

## 9. Example (Python)

```python
import json, os, time, urllib.request

BASE = os.environ["DMZ_ENROLL_URL"]          # e.g. https://testdmz.lexainova.com
KEY = os.environ["DMZ_ENROLL_KEY"]           # never in code or logs

def call(method, path, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(BASE + path, data=data, method=method, headers={
        "Authorization": f"Bearer {KEY}", "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.load(r)

catalog = call("GET", "/v1/enroll/catalog")
receipt = call("POST", "/v1/enroll/orders", order)      # order built as in 5.2
wait = receipt["check_again_after"] or 30
for _ in range(40):
    time.sleep(wait)
    result = call("GET", f"/v1/enroll/orders/{order['idempotency_key']}")
    if result["status"] in ("completed", "partial", "refused", "held", "reviewed"):
        break
    wait = result["check_again_after"] or 30
```

## 10. Checklist for the onboarding site

- [ ] Key per satellite in the server's secret store; HTTPS only.
- [ ] Form built from the catalog's fields, merged by key across schools.
- [ ] Acknowledgements sent `true` only when the student ticked them.
- [ ] No sensitive value stored, logged or put in a URL.
- [ ] One request per EAN; EAN as `idempotency_key`; safe retries.
- [ ] Result looked up until `completed`, `partial`, `held`, `reviewed`
      or `refused`; held lines told to staff ("waiting for review"), not
      sent again unless corrected.
- [ ] Waits `check_again_after` seconds between lookups (no fixed interval).
- [ ] `company_id` on every line; `RETAIL` for a student with no company.
- [ ] `source: "onboarding"` with the EAN as `order_id` (sponsored lines take it as their `ean`), or `ean` sent explicitly; walk-ins and other sources send `ean` themselves; RETAIL lines have no company.
- [ ] Test values only (section 11) until real enrollments start.
- [ ] Tested on `testdmz.lexainova.com` before any client satellite.

## 11. Test data

Until real students are enrolled through the cluster, send **test values
only**:

- SSNs with an area number of **900–999** (for example `900-12-3456`);
  these are never issued, so a test SSN can never be a real person's;
- names and emails that are plainly tests (for example last name
  `Testcase`, emails at a test domain);
- driver's licence and other ID numbers starting `TEST`.

Use AeA Federal (a test school) for test enrollments.

---

## Appendix: changes for AEA-SPEC-ONBOARD-001 v1.0 → v1.1

v1.0 (dated 2026-12-09, "Reconciled Active Baseline") was written before
round 3 (NexusLMS `intent/32` decisions 52–75), which sends onboarding
enrollments through a satellite instead of to NexusLMS directly. These are
the changes to make in v1.1, by v1.0 section.

**Header**
1. "Reconciled Against": add `intent/32` decisions 52–75 (round 3) and this
   guide (`nexusdmz/docs/api/enrollments.md`, format 1).

**Section 1.1 (boundaries)**
2. Replace "Pattern A confirmed: the Onboarding Service calls the existing
   NexusLMS Order API" with: **the onboarding service sends enrollments to
   a satellite DMZ's enrollment API** (`POST /v1/enroll/orders`). The
   satellite passes them to the Sun, the Sun to NexusLMS. NexusLMS's own
   order API stays for stores connected directly to a school.
3. Replace "Satellites are strictly read-only mirrors … never write student
   data or enrollments upstream" with: **satellites take enrollments from
   enrollment platforms** (decisions 53–54) and pass them up on the Sun's
   push cycle; for classroom data they remain mirrors. They stay
   **invisible to students** and send **no email**. Decisions 5, 30 and 41
   are changed by round 3; don't cite them as preserved.
4. Keep "EAN Ledger Lives in the Onboarding Service" (unchanged).
5. Diagram: the onboarding service's arrows go to the **satellite**
   (`GET /v1/enroll/catalog`, `POST /v1/enroll/orders`,
   `GET /v1/enroll/orders/{EAN}`), not to `class.ai-securityacademy.com`;
   add satellite → Sun → NexusLMS for enrollments, and the results coming
   back down Sun → satellite. The WooCommerce plugin may connect to a
   satellite too (decision 53) or, as today, directly to a school.

**Section 1.2 (schools)**
6. Keep the six-school table. Black Forest Reserve stays out of corporate
   EAN scope, and is also kept out by the **list of schools on the
   onboarding key** at each satellite (decision 66).

**Section 2 (decisions table)**
7. Decision 1 (ledger): unchanged.
8. Decision 2 (API security): **a Bearer platform key per satellite** (not
   per school), HTTPS, IP allowlist **on each satellite**; signed requests
   later as an option (decision 67).
9. Decision 3 (fields): NexusLMS profile fields remain the single source,
   but onboarding reads them from the satellite's **`GET /v1/enroll/catalog`**
   (all allowed schools in one call), not from each school's
   `/orders/profile-fields`.
10. Decision 4 (Black Forest Reserve): add "enforced by the key's school
    list".
11. Decision 5 (consents): unchanged in principle. Note that **there is no
    way yet to send the signed PDF**: the enrollment API carries field
    values and acknowledgements only. Until documents reach the Sun
    (NexusLMS build plan stage 6), keep the signed PDF in the onboarding
    service's audit store.
12. Decision 6 (WordPress): unchanged. For corporate onboarding, sensitive
    values are sent only in the enrollment body; the satellite holds them
    encrypted until the Sun collects them, then deletes them (decision 64).

**Section 3 (workflow)**
13. Step 1: SKUs are validated against the satellite's catalog (published
    courses and packages only).
14. Step 3: fetch **one** catalog from the satellite and merge the
    `fields` of the schools involved by `key` (unchanged idea, new source).
15. Step 5, replace the per-school loop with: **one `POST /v1/enroll/orders`
    per EAN**, a line per course with **`school_id`** (the 26-character
    school ID) on every line, `order_id` and `idempotency_key` = the EAN.
16. Step 5, replace "Partial-Failure Safety" (instant links, onboarding's
    own 1m/5m/15m retries per school) with: the answer is a **receipt**
    (`202`); onboarding **polls `GET /v1/enroll/orders/{EAN}`** every 20–30
    seconds; the result usually arrives in about **2 minutes** (at most
    3–4). The cluster delivers and retries; a timed-out POST is simply sent
    again (same EAN = same receipt). Show "Setting up your courses…"; show
    each school's result as it arrives; `partial` means some lines were
    refused, with a code and message per line.
17. Step 5: the student can no longer be unlocked instantly. Each school
    still emails its own set-password link as soon as it enrolls them,
    usually before the lookup shows "enrolled".
18. Pass **`company_id`** (from the catalog's `companies`) instead of
    `company = client_short_code`.

**Section 4 (API contract)**
19. Replace the whole section with a reference to this guide: endpoint
    `POST https://<satellite>/v1/enroll/orders`, `Authorization: Bearer
    <platform key>`, the request in section 5.2, the receipt in 5.3, the
    lookup in section 6, errors in section 8.
20. Example values: `phone` in the profile's format is `(972)555-0142`;
    the line gains `school_id`; `company` becomes `company_id`.
21. "Adding a course later": a new enrollment request with a **new**
    `idempotency_key` (for example `<EAN>-2`); locked acknowledgements stay
    locked.

**Section 5 (schema)**
22. `school_api_registry`: replace per-school `api_base_url` and
    `bearer_key_env_ref` with a **satellite registry**: satellite name,
    base URL, platform key env reference, allowed school IDs; keep the
    school table for `nexus_school_id`, slug, name and
    `corporate_ean_enabled`.
23. `sku_to_nexus_course_map`: synced from the satellite's catalog
    (`schools[].courses` / `packages`), keyed on `school_id` + course ID.
24. `ean_authorizations`: add `receipt`, keep `school_receipts_json` as the
    per-line results from the lookup (status, `lms_user_id`,
    `enrollment_ids`, `login` new/existing, `skipped_values`, refusal
    code); statuses become AUTHORIZED, IN_PROGRESS, **SUBMITTED** (receipt
    held), PROVISIONED, PARTIAL, REFUSED, EXPIRED, REVOKED (`PARTIAL_RETRY`
    goes: the cluster retries, not onboarding).

**Section 6 (live vs planned)**
25. Order provisioning: "LIVE" stays true for NexusLMS's own order API;
    add a row **"DMZ enrollment API (satellites): PLANNED, NexusLMS build
    plan stages 0–5; test on testdmz first"**.
26. Add a row **"Reporting channel to LEXaiNOVA consoles: PLANNED (stage
    7)"**: never-change mismatches (fields designated at the Sun), refused
    enrollments, possible duplicates and skipped values; open until
    resolved with a reason; audit trail (decisions 68–75).
27. Satellite tenant isolation: unchanged (mandatory company filtering
    before client launch, stage 9).

**Document control**
28. Version `v1.1`; reconciled against round 3 (decisions 52–75) and this
    guide.

### After v1.1 (for v1.2)

v1.1 (2026-12-09, "Round 3 Reconciled Baseline") makes all 28 changes
above. From its review and NexusLMS `intent/32` decisions 76–80:

29. **Retail students** (decision 76; named `INDEPENDENT` until
    2026-12-10): `company_id` is always set; `RETAIL` (listed in every
    catalog's `companies`) means no sponsoring company. `ean_authorizations.company_id NOT NULL` is then
    correct as written; store `RETAIL` for a student with no company.
30. **Decision 3 wording:** the catalog lists **field definitions** (the
    SSN field included, marked `sensitive`), never anyone's values. Replace
    "incl. full encrypted SSN".
31. **Polling** (decisions 77–78): replace "every 20–30 seconds" with
    "wait `check_again_after` seconds from the receipt and each lookup";
    "about 2 minutes" becomes "about 2 minutes with the default one-minute
    cycles; the cycles are configurable".
32. **Test data** (decision 80): add the test-value rule of section 11.
33. **Section 6 and the caution box** (decision 79): building and testing go
    ahead now; hardening and company filtering are scheduled when needed.
    Keep them listed, but not as a gate on building or testing.
34. **Release forms and Harkins:** where REL-001..004 are signed (at
    onboarding or at the range) and Harkins' practical courses are open in
    the range training proposal (`docs/rangeschool/` in NexusLMS); decision
    5's note stays until that is settled.

## 12. Invitations (round 5, 2026-12-10)

A LEXaiNOVA console writes an **invitation** to the satellite when it
emails a student about an enrollment. **The invitation ID is the EAN.** It
carries the company ID, the student's name and email, the courses (school
ID, type, course ID) and any non-sensitive values from the schools'
student dashboard fields, to pre-fill your form. The console decides how
long it lives and may revoke it. The Sun keeps every invitation and passes
it to each satellite carrying its schools, so you can redeem it through
another satellite too (after that satellite's next push).

### 12.1 Check the invitation: `POST /v1/enroll/invitations/verify`

Send it **before showing any pre-filled value**, after your own email code
check. The body never goes in a URL.

```json
{ "invitation_id": "LNS-2026-8K4M-9X2P", "email": "dana.test@example.test", "last_name": "Test" }
```

| Answer | Meaning |
|---|---|
| `200` | It matches. The body is the invitation: `invitation_id`, `status`, `company_id`, `email`, `first_name`, `last_name`, `lines`, `values`, `expires_at`, and `student.returning` (true when the DMZ already knows this email). The first check marks it `opened`. |
| `404 not_found` | No such invitation, **or the email or last name don't match** (the answer never says which). Each mismatch counts. |
| `423 locked` | Five failed checks: the invitation is locked. The console must write a new one. |
| `410 revoked` / `410 expired` | The console revoked it, or its time ran out. |
| `403 school_not_allowed` | Your key may not enroll into every school it names. |

### 12.2 Send the order with the invitation

Add `"invitation_id"` to the order (section 5.2). Use the EAN as
`order_id` and `idempotency_key`, as before.

- Every line must be one the invitation names (same school, type and
  course) and for the invitation's email; any other line is refused with
  `not_invited`.
- Lines take the invitation's company; a `company_id` you send is replaced.
- An unknown or unusable invitation refuses the whole order:
  `422 unknown_invitation`, or `422 invitation_not_usable` with its `status`.
- Sensitive values (SSN, driver license number) are never in an
  invitation: the student gives them on your form, in the order, as today.

The invitation then follows the order: `submitted`, and once the result is
back `enrolled`, `partial` or `refused`. Look the order up as in section 6.

### 12.3 Company IDs

Since round 5, company IDs come from LEXaiNOVA and need no matching group in
NexusLMS. A course or package line takes any company ID; only
`group_seats` lines still need the company's group at the school
(`unknown_company`). NexusLMS records the company with the enrollment and
places the student in no NexusLMS group.

## 13. A group and its seat (round 6, 2026-12-10)

A course or package line may name the NexusLMS group whose seat the
enrollment takes, `lms_group_id`, and optionally the seat, `seat_id`
(decision 88). An invitation that names them gives them to the order.

- The group must be one this DMZ knows at the school; otherwise the line is
  refused with `unknown_group`. A `seat_id` needs its group
  (`group_required`).
- NexusLMS uses the seat named if it is still unused, else the group's
  oldest unused seat for that course.
- **No seat free: the enrollment still goes ahead** (decision 89). The
  student finishes onboarding and the identity questions; the course shows
  on their dashboard, locked as if by a prerequisite, until the group gets a
  seat for it. The school's admins are emailed. The line's result lists the
  seat (`seats`: `seat_id`, `status` `used` or `owed`).

## 14. Routing by code (AEA-REF-ROUTE-001, 2026-12-13)

Hal's routing table (AEA-REF-ROUTE-001) names every course by a SKU such as
`AEA-L3-CLASS-EN` and every school by a slug such as `aea-f31084201`. The
catalog now carries both, so an onboarding tool routes from the table
without keeping its own list of course IDs.

**In the catalog**, each school has `slug`, and each course may have:

| Field | Meaning |
|---|---|
| `code` | The course's routing code (SKU), unique within the school. `null` if the school has not set one. |
| `language` | `en` or `es`. |
| `pair_id` | The other-language version of this course (same school), if there is one. |
| `requires_any` | Codes, one of which must be in the same order (the bundled MMPI-3 only with Level III, L3 Renewal or L4 Renewal). |
| `excludes_any` | Codes that may not be in the same order (the retail MMPI-3 never with those). |

**On a line**, instead of `course_id` send:

- `course_code`: the SKU as in the table, for example `AEA-L3-CLASS-EN`; or
  the base code with `language`, for example `AEA-L3-CLASS` + `"language": "es"`
  (the DMZ tries `AEA-L3-CLASS-ES`). Case does not matter.
- `language`: `en` or `es` (optional; English-only codes need none).

The line is checked against the `school_id` it names:

| Result | When |
|---|---|
| accepted | The code is a published course at that school. The line is stored with its `course_id`. |
| `wrong_school` | The code is taught at another school your key may enroll into. The refusal gives that school's `school_id` and the `course_id`: fix the line and resend under a new idempotency key. A student never lands in the wrong school. |
| `course_not_published` | The code is a course that is not published yet (for example `AEA-BATON-CLASS`, pending). |
| `unknown_course` | No such code (in that language) at the school. |
| `code_mismatch` | The line sends both `course_id` and `course_code` and they disagree. |

**Order rules** are checked over the accepted lines of the whole order
(across schools): a line whose course has `requires_any` is refused with
`requires_course` if none of those codes is in the order; a line whose course
has `excludes_any` is refused with `not_with` if any of them is. Example: an
order with `AEA-MMPI-EN` alone is refused (the bundled MMPI-3 goes with
Level III or a renewal); `AEA-MMPI-RETAIL-EN` with `AEA-L3-CLASS-EN` is
refused (the retail one is sold alone, through genericdmz).

A split order (section 6 of the table) is one request with a line per
school, for example L3 Initial:

```json
"line_items": [
  { "school_id": "<aea-f31084201>", "type": "course", "course_code": "AEA-L3-CLASS", "language": "es", "email": "..." },
  { "school_id": "<aea-f31084201>", "type": "course", "course_code": "AEA-MMPI", "language": "es", "email": "..." },
  { "school_id": "<hs-f09380201>",  "type": "course", "course_code": "AEA-L3-ONLY", "language": "es", "email": "..." }
]
```

Never route to the `licensetocarry` school (Black Forest Reserve); the online
LTC is `ltc-classroom`.

## 15. Order review (2026-12-19)

Onboarding orders were being refused for one field ("SR" for "Sr", "TEXAS"
for "TX", a phone in another shape) and the whole enrollment was lost.
Now:

1. **Best guess first.** Before checking, the satellite puts each value in
   its field's form when that can be worked out without choosing between
   two answers:
   - options matched without regard to case, spaces or dots (`SR.` → `Sr`);
     a full state name for its code (`Texas`, `TEXAS` → `TX`) when the
     options are codes;
   - phones in any punctuation, a leading 1 dropped → `(###)###-####`;
   - SSNs → `###-##-####`; ZIPs → `#####` or `#####-####` (a 4- or 8-digit
     ZIP that lost its leading zero gets it back);
   - dates → `YYYY-MM-DD` from that form, `YYYY/MM/DD`, a date-time, or US
     `MM/DD/YYYY` (two-digit years are not guessed);
   - yes/no fields from `yes`/`no`/`true`/`false`/`y`/`n`/`1`/`0`;
     acknowledgements still only from the student's tick;
   - on the line: email trimmed and lower-cased, `state` as its code,
     `language` from `English`/`Spanish`, numbers sent as text.
   Anything ambiguous (`TE` could be Texas or Tennessee) is not guessed.
   An accepted line lists the keys it reformatted in `adjusted`.
2. **Held for review.** A line that still has a problem, of any kind (a
   value, a missing field, an unknown course or school, an invitation that
   can't be used, an order rule), is **held** at this satellite with every
   problem, for Command Center to correct and resubmit or reject. Its other
   lines go ahead. A sensitive value that was wrong is not kept: it shows as
   "needs to be re-entered".
3. **Refused at the school.** A line NexusLMS refuses comes back held for
   review too, with the school's reason. Its sensitive values went to the
   school and are not kept: they are entered again.
4. **Closing.** A held line closes when Command Center resubmits it (a new
   order for you, `idempotency_key` `review:<review id>`, same `order_id`),
   when **you send the same student and course again** and it is accepted
   (the review closes as `superseded`), or when Command Center rejects it
   with a reason. Look the order up to see which.

What to do on your side: read the answer. A `held` line needs no resend;
staff can see it is waiting. If you correct the data yourself, send the
order again with a new `idempotency_key`; the review closes on its own.
Only a key that may enroll into none of the schools named is still refused
outright (`403 school_not_allowed`).
