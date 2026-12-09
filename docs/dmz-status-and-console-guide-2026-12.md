# NexusDMZ: the Sun, its satellites, and connecting LEXaiNOVA

**Status: as of 9 December 2026. For Wes, Hal and Luis.** The design is in
`docs/dmz-proposal-2026-12.md` (round 2) and the decisions in
`intent/32-dmz.md`; the full console reference is `nexusdmz/docs/api/console.md`
and the Sun → satellite push is `nexusdmz/docs/api/sun.md`.

---

## 1. In short

- **A Sun and three satellites are running, as a test, on the aisa server**
  since 9 December 2026. The Sun is `nexusdmz.lexainova.com`; the satellites
  are `testdmz.lexainova.com`, `lonestardmz.lexainova.com` and
  `genericdmz.lexainova.com`, each with its own HTTPS certificate.
- **All six aisa schools send to the Sun,** and their question banks are in
  (438 questions). The Sun pushes everything on to the satellites every
  minute. **There are no students on aisa yet,** so no student records or
  activity yet.
- **LEXaiNOVA has a console on each satellite,** with its own key. Hal and
  Luis each have a file with the three addresses, key IDs and secrets, plus
  their own links to set their admin passwords on each satellite.
- **Consoles connect to satellites only, never to the Sun.** LEXaiNOVA holds
  one connection per satellite (section 4).
- **Tested end to end on 9 December:** a test student and their activity went
  in at the Sun, arrived identically on all three satellites, and a purge at
  the Sun removed them everywhere.
- **For now every satellite receives every school.** Which schools go to
  which satellite is one setting per satellite on the Sun, once decided.

## 2. What is built and running

| DMZ | Role | Receives |
|---|---|---|
| `https://nexusdmz.lexainova.com` | **Sun**: the schools send here; no console API is used here | the six aisa schools |
| `https://testdmz.lexainova.com` | **Satellite**: LEXaiNOVA connects here first, to test every control | every school, from the Sun |
| `https://lonestardmz.lexainova.com` | **Satellite** | every school, from the Sun |
| `https://genericdmz.lexainova.com` | **Satellite** | every school, from the Sun |

| Part | State |
|---|---|
| **NexusDMZ application** | Four separate installs on aisa: each has its own database, containers, admin logins and keys. Health checks passing. |
| **Intake (NexusLMS → Sun), format 1** | Signed with a key per school. Students (names, email, phone), groups, enrollments and their status, every question answered, and question banks by serial and version. |
| **NexusLMS sending side** | School Settings → NexusDMZ: switch, address, key, Test connection, Sending status. Changes go out through an outbox within about a minute, in order, with retries. Identity answers, passwords and staff notes are never sent. |
| **Sun → satellite push, format 1** | Every minute, signed with a key each satellite issued to the Sun. Students (with the Sun's DMZ student ID), each school event as the school sent it, question banks and purges. A satellite never calls the Sun. A batch a satellite refuses is retried next minute; nothing is skipped. |
| **Console API (satellite → LEXaiNOVA), format 1** | Signed with a key per console. Ping, schools, companies, groups, students, enrollments, answers, question content (with permission), a change feed, and per-user access rules (the one write). |
| **Admin pages** (on each DMZ) | Overview, Reports with recorded CSV exports, Oversight, Schools, Consoles, **Satellites** (on the Sun: each satellite, what is still to send, the last error), Students, Audit log. |
| **Admin roles** | Manager (full) and Auditor (sees everything, changes nothing). Wes, Luis and Hal are managers on the Sun and on each satellite. |
| **Student details in NexusLMS** | The PSB-13 fields (certificate name, encrypted SSN and driver license, birth, address, emergency contact, statements) are live on the new aisa schools. They are **not sent to the DMZ yet** (section 3). |

**Schools sending to the Sun** (all tested on 9 December: connection OK and
everything they hold sent, nothing refused):

| School | Questions | Students |
|---|---|---|
| AeA Federal (test school) | 59 | 0 |
| AeA L2/L3/L4 | 268 | 0 |
| AeA CE | 85 | 0 |
| Licensetocarry.com | 26 | 0 |
| Black Forest Reserve | 0 | 0 |
| HarkinsSecurity.com (DT/Range) | 0 | 0 |

A school shows on the satellites once it has sent something, so Black Forest
Reserve and Harkins appear there with their first data. server4 (2021
Training) has no DMZ connection, by decision.

## 3. What is not built yet

- **Narrower satellites:** today a satellite can be limited by school; limits
  by company, small-group hiding (under 5) and DaVinci levels are not built.
- **The request queue** (a satellite asking the Sun for something it doesn't
  hold) and **statistics**.
- **Console format 2** (proposal section 8): required per-user reads,
  documents, statistics, requests, managers and seats.
- **The Sun as the authoritative store for documents and certificates,**
  consent at the Sun, and independent students' company permission.
- **Profile fields and documents to the DMZ,** including the PSB-13 fields.
- **Hosting and hardening:** all four DMZs share one server (aisa) with the
  LMS and the WordPress sites, so they are isolated from each other only
  inside that server. Still to do: the permanent home (decision 38),
  separate servers, a firewall and IP allowlist for the satellites' console
  endpoints, rate limits at the web server, SSH key-only access, and 2FA for
  DMZ admins.

## 4. Connecting LEXaiNOVA to the satellites

### 4.1 What Hal and Luis were given

A file each (handed over privately on 9 December), with, **for each
satellite**:

- the **base URL** (for example `https://testdmz.lexainova.com`);
- the **key ID** (`ck_…`) and the **secret** of the LEXaiNOVA console on that
  satellite;
- their own **one-use links** to set their admin password on that satellite
  (good for 7 days; sign in afterwards at `<base URL>/admin`).

The LEXaiNOVA console on each satellite may read every school, every company
and independent student, and question content, and may set who-sees-what for
its own users. Each satellite's **Consoles** page shows and changes this.

Store the three secrets in a secret store, never in code, logs or tickets,
and delete the file once they are stored. A lost or exposed secret is
replaced on that satellite's **Consoles → LEXaiNOVA → Keys** (issue a new
key, switch LEXaiNOVA to it, then revoke the old one; two keys can be live at
once).

### 4.2 One connection per satellite

LEXaiNOVA keeps a **list of connections**, one per satellite, each with its
own base URL, key ID, secret and feed position. Everything below is done for
each connection separately. The same student has the **same DMZ student ID
on every satellite**, so LEXaiNOVA can recognise them across connections.

### 4.3 Signing every request

- Every request carries four headers: `X-NexusDMZ-Key` (the key ID),
  `X-NexusDMZ-Timestamp` (Unix seconds; refused if more than 5 minutes off,
  so keep the clock synced), `X-NexusDMZ-Nonce` (16–64 random characters,
  new every time) and `X-NexusDMZ-Signature`.
- The signature is the lower-case hex HMAC-SHA256, keyed with that
  satellite's secret, of five lines joined by `\n`: timestamp, nonce, method
  in capitals, the path and query exactly as sent (no host), and the exact
  body bytes (empty for GET).

```python
import hashlib, hmac, json, secrets, time, urllib.request

# One entry per satellite; load the secrets from your secret store.
CONNECTIONS = [
    {"name": "testdmz",     "url": "https://testdmz.lexainova.com",     "key": "ck_...", "secret": "..."},
    {"name": "lonestardmz", "url": "https://lonestardmz.lexainova.com", "key": "ck_...", "secret": "..."},
    {"name": "genericdmz",  "url": "https://genericdmz.lexainova.com",  "key": "ck_...", "secret": "..."},
]

def call(conn, method, path, body=None):
    data = b"" if body is None else json.dumps(body).encode()
    ts, nonce = str(int(time.time())), secrets.token_hex(16)
    signed = "\n".join([ts, nonce, method.upper(), path, data.decode()])
    sig = hmac.new(conn["secret"].encode(), signed.encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request(conn["url"] + path, data=data or None, method=method, headers={
        "X-NexusDMZ-Key": conn["key"], "X-NexusDMZ-Timestamp": ts, "X-NexusDMZ-Nonce": nonce,
        "X-NexusDMZ-Signature": sig, "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req) as r:
        return json.load(r)

for conn in CONNECTIONS:
    print(conn["name"], call(conn, "GET", "/v1/console/ping"))   # shows the console's scopes
```

A Node.js version is in the console reference, section 3.

### 4.4 First load, then keep up with the feed

For each satellite:

1. `GET /v1/console/ping`: check the scopes are what you expect.
2. Load the lists once: `schools`, `companies`, `groups`, `students`,
   `enrollments`, `answers`, and `questions` if allowed. Lists page by ID:
   pass `next` back as `after` until it is `null`.
3. Save the feed's current position for that satellite.
4. Loop: `GET /v1/console/feed?after=<position>`, apply the items, save the
   new position. Every few seconds is fine; each read returns only what is
   new. Satellites never call LEXaiNOVA, so no inbound port is needed.

Rules that keep LEXaiNOVA working through later changes: ignore fields and
feed item types you don't recognise; key students by `dmz_student_id`,
enrollments by school plus `lms_enrollment_id`, questions by serial plus
version; on `student.purged`, drop that student.

### 4.5 Per-user access

- `PUT /v1/console/access/{user email}` sets what one LEXaiNOVA user may see
  (which companies, whether question content), inside the console's scopes.
  **Rules are kept per satellite:** set them on each satellite the user
  should read.
- Add `as=<user email>` to any read to get that user's view. A user with no
  rule on that satellite gets `403 no_access_rule`. Without `as`, LEXaiNOVA
  gets everything the console may have and must filter for its users itself.
- **Use `as=` from the start:** it becomes required for user-facing reads in
  console format 2.

### 4.6 What LEXaiNOVA will see right now

On each satellite: the four schools that have sent data (AeA Federal, AeA
L2/L3/L4, AeA CE, Licensetocarry.com) and their 438 questions. **No students,
enrollments or answers yet,** because no student has enrolled on aisa. Once
one does, the student and their activity reach the Sun within about a minute
and every satellite about a minute later, and appear in each satellite's
feed.

### 4.7 When a request is refused

| Answer | Meaning |
|---|---|
| `401 unsigned` | A header is missing. |
| `401 stale_timestamp` | The clock is more than 5 minutes off. |
| `401 unknown_key` | Wrong key ID for this satellite, the key was revoked, or the console is suspended. Each satellite has its own key. |
| `401 bad_signature` | Check the secret is this satellite's, the signed path and query (exactly as sent) and the body bytes. |
| `401 replayed` | A nonce was reused. |
| `403 no_access_rule` | `as=` named a user with no rule on this satellite. |
| `429` | Over 600 requests a minute; wait for `Retry-After`. |

## 5. How the Sun and satellites work

- **The Sun takes the schools' data** and is the only DMZ the schools send
  to. It has no consoles.
- **Every minute the Sun pushes what is new to each satellite,** in order:
  students, school events, question banks and purges. Each satellite keeps
  its own position, so one that was down catches up by itself. The Sun's
  **Satellites** admin page shows what is still to send and any error.
- **Satellites never call the Sun,** and nothing on the DMZ side calls the
  LMS. A satellite accepts pushes only signed with the key it issued to the
  Sun.
- **Satellites keep the Sun's DMZ student IDs.** They don't match people
  themselves, so the same student has the same ID everywhere.
- **Which schools each satellite gets** is set on the Sun, per satellite
  (`dmz:satellite:schools`). Today: every school. Narrowing a satellite stops
  new data for the removed schools; what it already holds stays until purged.
- **A purge at the Sun reaches every satellite** and every console's feed.
- **Still to come** (proposal sections 5 and 8): company and level filters,
  small-group hiding, the request queue (`POST /v1/console/requests` on a
  satellite, collected by the Sun on its next push), statistics, and
  console format 2. Format 1 readers keep working and ignore what they don't
  know.

## 6. Next steps

| Step | Who |
|---|---|
| Set admin passwords on each satellite (links in the file) and store the keys | Hal and Luis |
| Connect LEXaiNOVA to testdmz first, run the first load and the feed loop, then lonestardmz and genericdmz | Luis (LEXaiNOVA) |
| Decide which schools each satellite should receive | Wes, Hal and Luis |
| Enroll a test student at AeA Federal to see data flow to the consoles | NexusLMS team or AeA |
| Harden aisa: firewall, IP allowlist for the satellites' console endpoints (needs the LEXaiNOVA server's IP), rate limits, SSH key-only, close FTP | Wes to approve; NexusLMS team |
| Decide the DMZ's permanent hosting and whether the satellites get their own servers (decision 38) | Wes and Luis |
| Agree the open questions in the round 2 proposal, then build the next slice (filters, requests, format 2) | Wes, Hal, Luis; then the NexusLMS team |
