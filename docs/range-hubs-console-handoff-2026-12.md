# Range hubs: what the LEXaiNOVA console needs to do

**For:** the LEXaiNOVA console team
**From:** NexusDMZ / NexusLMS
**Date:** 2026-12-13
**Status:** built and tested on dev, not deployed yet. We'll tell you when
it's live on the aisa DMZs.

---

## 1. What this is

A practical course asks the student **when and where** they want to do
their live range practical. "Where" is a list of **range hubs** that the
student's company has approved by MSA.

- The **EAN** on the enrollment decides which list the student sees. Its
  first 3 letters are the **company code** (`LNS-20261213-0001` → `LNS`).
- Each company's list is kept **in its own satellite DMZ**, and **your
  console maintains it** through the API below.
- Students with no company code (RETAIL / independent), and students
  whose code has no list yet, see the **RETAIL** list. The DMZ
  administrator keeps that list at the Sun, not your console.

```
LEXaiNOVA console ──writes──▶ company's satellite ──hand-up──▶ Sun (authoritative)
                                                               │
                                     ┌─────────────────────────┴───────────────┐
                                     ▼                                         ▼
                            NexusLMS (student's                     Instructor DMZ (dispatch:
                            "When and where" dropdown)              classes per company's hubs)
```

Your console only ever talks to the **satellite** it's connected to.
Consoles never connect to the Sun.

---

## 2. Before you can write: three switches (the DMZ administrator sets these)

| What | Who sets it | How you see it |
|---|---|---|
| The satellite is designated to your company code(s) | DMZ admin: `dmz:satellite:codes <satellite> LNS` (at the Sun) | `ping` → `hub_lists.company_codes: ["LNS"]` |
| Your console may keep hubs | DMZ admin: `dmz:console:hubs <console>` (on the satellite) | `ping` → `"hubs": true` |
| The user you act for may keep hubs | Your console, through the access rules: `"hubs": true`, or a level with the task `console.hubs` ("Keep range hubs") | `GET /v1/console/access` |

The designation reaches the satellite on the Sun's next push, about a
minute.

Check with ping:

```
GET /v1/console/ping
```
```json
{ "format_version": "1", "console": "LEXaiNOVA", "manages_access": true,
  "hubs": true,
  "hub_lists": { "sun": false, "company_codes": ["LNS"] },
  "scopes": [ ... ], "as": null }
```

- `hubs: false`: ask the DMZ administrator to allow your console.
- `company_codes: []` or `null`: the satellite isn't designated yet, and
  every write will answer `code_not_designated`.

Setting the user's rule (the existing access call; add `hubs`):

```
PUT /v1/console/access/ops@yourcompany.example
{ "format_version": "1", "companies": null, "see_questions": false, "hubs": true,
  "changed_by": "admin@yourcompany.example" }
```

---

## 3. The API

Every request is signed exactly as today (console key, `X-NexusDMZ-*`
headers; see `docs/api/console.md` §3). **Writes** must name the acting
user with `?as=<email>`. That user's access rule must allow hubs, and the
name is recorded in the audit log.

| Call | Purpose |
|---|---|
| `GET /v1/console/hubs` | List the hubs on this satellite. Filters: `company_code`, `status=active\|removed`. Paging: `after`, `limit`; the answer's `next` is the next `after`, or null. |
| `GET /v1/console/hubs/{hub_id}` | One hub. |
| `POST /v1/console/hubs?as=` | Add a hub. Answers `201`. |
| `PATCH /v1/console/hubs/{hub_id}?as=` | Change a hub's details (send only what changes). |
| `POST /v1/console/hubs/{hub_id}/remove?as=` | The company dropped the hub. `reason` is required. |

### Add

```
POST /v1/console/hubs?as=ops@yourcompany.example
```
```json
{ "format_version": "1",
  "company_code": "LNS",
  "name": "Eagle Gun Range",
  "town": "Lewisville",
  "kind": "local",
  "address": "100 Range Rd, Dallas TX 75201",
  "msa_reference": "MSA-2027-01",
  "note": "Weekends only" }
```

| Field | Rules |
|---|---|
| `company_code` | Required. 3 letters, case ignored (`lns` → `LNS`). Must be one of this satellite's designated codes. `RETAIL` is refused (the Sun keeps it). |
| `name` | Required. 2–120 characters. **The facility's name.** |
| `town` | Required. 2–120 characters. **The town the facility is in.** The student sees "Facility, Town" (e.g. "Eagle Gun Range, Lewisville"). The facility and town together are unique among the code's **active** hubs, case ignored, so a chain with two sites in different towns is two hubs. |
| `kind` | `local` or `remote`. Optional, default `local`. Shown to the student as "Local" / "Remote". |
| `address` | Optional, up to 2000 characters. Shown to the student beside the name. |
| `msa_reference` | Optional, up to 120 characters. The MSA that approved the hub. Not shown to students. |
| `note` | Optional, up to 2000 characters. Internal; not shown to students. |

Answer (`201`):

```json
{ "format_version": "1", "data": {
  "hub_id": "hub_01jfz3k8w2v7c9q4m6n1p5r8t0",
  "company_code": "LNS", "name": "Eagle Gun Range", "town": "Lewisville", "kind": "local",
  "address": "100 Range Rd, Dallas TX 75201", "msa_reference": "MSA-2027-01", "note": "Weekends only",
  "status": "active", "console": "LEXaiNOVA", "origin": "lonestardmz",
  "created_by": "ops@yourcompany.example", "changed_by": "ops@yourcompany.example",
  "removed_by": null, "removed_reason": null, "removed_at": null,
  "created_at": "2026-12-13T18:00:00Z", "updated_at": "2026-12-13T18:00:00Z",
  "writable": true } }
```

**Keep the `hub_id`.** It's how every system refers to the hub: unique
across the whole cluster, and never reused or changed. It's `hub_`
followed by 26 lower-case letters and digits.

### Change

```
PATCH /v1/console/hubs/hub_01jfz3k8w2v7c9q4m6n1p5r8t0?as=ops@yourcompany.example
{ "format_version": "1", "kind": "remote", "address": "200 Range Rd, Dallas TX" }
```

You can change `name`, `town`, `kind`, `address`, `msa_reference` and `note`. **The
company code never changes**: a hub belongs to one company's list for good.
A renamed hub keeps its ID; students who chose it keep it and see the new
name.

### Remove (the company dropped the hub)

```
POST /v1/console/hubs/hub_01jfz3k8w2v7c9q4m6n1p5r8t0/remove?as=ops@yourcompany.example
{ "format_version": "1", "reason": "MSA ended 2027-01-31" }
```

- The hub disappears from students' choices and is no longer used for new
  classes.
- A student who had chosen it, and whose class isn't set yet, loses it
  from their choice. A quiet note on their course says it's no longer
  offered. **No email is sent:** a student's choice is only a suggestion,
  and the company decides where the class is held.
- A class an instructor **already set** at that hub stays; the instructor
  DMZ handles it.
- A removed hub can't be changed or brought back (`409 hub_removed`). If the
  company approves it again, add it again: it gets a new `hub_id`.

### List

```
GET /v1/console/hubs?company_code=LNS&status=active&limit=100
```
```json
{ "format_version": "1", "data": [ { "hub_id": "hub_01…", "company_code": "LNS", "name": "Eagle Gun Range", "town": "Lewisville", ..., "writable": true } ],
  "next": null }
```

- `writable: false` marks a hub you can see but not change on this
  satellite. One example is the RETAIL list, which the Sun sends to every
  satellite.
- The list includes removed hubs unless you filter with `status=active`.

### Errors

Every error is `{"format_version":"1","error":"<code>", ...}`.

| HTTP | `error` | Meaning / what to do |
|---|---|---|
| 403 | `hubs_not_allowed` | The console isn't allowed to keep hubs (ask the DMZ admin), or the `as` user's rule doesn't allow it (`user` is given). |
| 403 | `as_required` | Writes must name the acting user with `?as=`. |
| 403 | `code_not_designated` | This satellite isn't designated to that code, or the code is `RETAIL`. The answer includes `company_codes`, the satellite's designation. |
| 422 | `name_taken` | That code already has an active hub with this facility name in this town. |
| 422 | `invalid` | Validation failed. `errors` names each field. |
| 409 | `hub_removed` | The hub was removed; add a new one instead. |
| 404 | `not_found` | No such hub here. |

---

## 4. Rules to design around

1. **One company per list, one list per company code.** Hubs are not
   shared between companies. If two companies both approve the same range,
   that's **two hub records**, one in each company's list (each in its own
   satellite). An instructor who serves both is assigned to both, at the
   instructor DMZ.
2. **A console changes only the lists it has authority over**, meaning the
   codes its satellite is designated to. The Sun also checks this: a hub
   handed up from a satellite for a code it isn't designated to is refused
   and logged (`hub_refused`).
3. **No preload.** Lists start empty. Enter a company's hubs once the MSA
   is agreed. Until a code has a list, its students see RETAIL.
4. **RETAIL is the default** for students with no EAN code and for a code
   with no list. The DMZ administrator keeps it at the Sun (Admin → Range
   hubs). Your console can read it but can't change it.
5. **Each enrollment uses its own EAN's list.** A student with two
   enrollments under different codes sees a different list for each.
6. **Students see "Facility, Town".** Keep the facility name as people
   know it, put the town in `town`, and the street address in `address`.
7. **A student's choice is a suggestion.** The company (through the
   instructor DMZ's dispatch) decides where a class is actually held.

---

## 5. Timing: when a change reaches students and instructors

| Step | Usually |
|---|---|
| Console write → satellite | Immediate (the answer is the saved hub). |
| Satellite → Sun | On the Sun's next push to that satellite (about 1 minute). |
| Sun → NexusLMS (the student's dropdown) | On the school's next DMZ cycle (about 1 minute). |
| Sun → instructor DMZ (dispatch) | On the Sun's next push to it (about 1 minute). |

Plan for **a few minutes** end to end. Re-reading the hub on the satellite
shows its saved state right away.

---

## 6. Audit trail

Every write is in the satellite's audit log, with the console, the `as` user
and the change: `hub_added`, `hub_changed`, `hub_removed` (with the
reason). At the Sun: `hub_refused` (wrong code). In NexusLMS:
`practical_hub_dropped` (with each affected student's choice) and
`practical_hubs_received`.

---

## 7. What the console team needs to build

1. **A Range hubs screen per company:** list (`GET /v1/console/hubs?company_code=`),
   add, edit and remove, with a required reason on remove. Hide or disable
   editing where `writable` is false.
2. **Show `msa_reference`** and let users enter it, so each hub traces back
   to its MSA.
3. **A permission:** let your admins give users "Keep range hubs" (the
   access rule's `hubs: true`, or the level task `console.hubs`).
4. **Read `ping` on load.** If `hubs` is false or `company_codes` is empty,
   show "Range hubs aren't set up for this company yet. Contact the DMZ
   administrator" instead of the editor.
5. **Handle the errors** in section 3, especially `name_taken` (a field
   error on the name) and `code_not_designated`.

## 8. What you don't need to do

- You don't send lists to NexusLMS or the instructor DMZ. The Sun does.
- You don't track which students chose a hub, or notify them. NexusLMS
  updates their choices when a hub is removed (no email).
- You don't keep the RETAIL list.
- You don't assign instructors to hubs. That's done at the instructor DMZ.

---

**Full reference:** `docs/api/console.md` → "Range hubs (round 10)".
**Decisions:** intent/32 Round 10, decisions 126–140.
