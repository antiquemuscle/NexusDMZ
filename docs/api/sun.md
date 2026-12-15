# Sun → satellite push (format 1)

The planetary model's first slice (NexusLMS intent/32 decisions 39–51).
Schools send to the **Sun** with the intake API (`intake.md`). The Sun
pushes on to each **satellite**; consoles read satellites with the console
API (`console.md`), never the Sun. Satellites never call the Sun.

## Keys

The satellite issues the key (`dmz:sun:key:issue`); the Sun stores it
(`dmz:satellite:add <name> <url> <key_id>`, secret on standard input,
kept encrypted). Requests are signed exactly like intake and console
requests (`X-NexusDMZ-Key`, `-Timestamp`, `-Nonce`, `-Signature`).

## Endpoints on a satellite

- `GET /v1/sun/ping`: `{"ok": true, "role": "satellite"}`.
- `POST /v1/sun/batch`: `{"format_version": "1", "items": [...]}`, at most
  500 items, applied in order in one transaction. Answer:
  `{"applied": n, "events": new_events}`. Anything but 2xx and the Sun keeps
  its position and tries again next minute.

## Items

Every item has `position` (the Sun's own, informational) and `kind`.
Schools are `{"uid", "name"}`; a school the satellite hasn't seen is created
(marked as arriving from the Sun, no keys).

| kind | fields | the satellite |
|---|---|---|
| `student` | `dmz_id`, `first_name`, `last_name`, `emails`, `phones`, `logins: [{school, lms_user_id, match, possible_duplicate_at}]` | keeps the Sun's DMZ ID (no matching of its own), adds contacts and logins |
| `event` | `school`, `id`, `type`, `format_version`, `occurred_at`, `payload` | stores it as if the school had sent it (once per school + id) and projects it |
| `question` | `school`, `serial`, `version`, `objective_code`, `concentration_code`, `content` | adds the version; the current version is the highest |
| `purge` | `dmz_id` | purges the student |
| `catalog` | `school`, `data` (the school's catalog, round 3) | keeps it for its platforms |
| `enrollment_update` | `receipt`, `status`, `lines` | updates the order it holds; finished orders lose their encrypted values |
| `report` | `uid`, `kind`, `school`, `status`, ... (round 3) | keeps the report and its steps |
| `invitation` | `data`: the invitation's whole state (round 5) | takes it if newer than its own copy; clears its hand-up mark when the Sun's copy is its own |
| `group_link` | `school`, `lms_group_id`, `name`, `company_id`, `company_source`, `sharing`, `status`, `managers`, `seats` (round 5) | creates or updates the group with its company and seat counts |
| `company_link` | `data`: the link's whole state (round 6) | takes it if newer; applies nothing itself (the Sun's `group_link` carries a group's company) |
| `practical_result` | `school`, `result_id`, `lms_enrollment_id`, `course`, `lesson`, `result_kind`, `corrects`, `reason`, `assessed_at`, `grade`, `safety_dismissal`, `values`, `items_missing`, `mismatches`, `instructor`, `timeline`, `answer` (NexusLMS's, or null), `files: [{file_id, document_type, filename, content_type, size, sha256, content_b64}]` (2026-12-13) | keeps the newest state per `result_id` and each file (checked against its size and SHA-256; a mismatch refuses the batch), for the console's practical results. `content_b64` is null for a file over 12 MB: it stays at the Sun (and in NexusLMS). Sent when the Sun has the result with every file, and again when NexusLMS answers it; its own stream (`practical_result_cursor`), at most 10 MB of files per batch |
| `certificate_file` | `school`, `dmz_student_id`, `lms_certificate_id`, `lms_enrollment_id`, `version`, `size`, `sha256`, `content_b64` (NexusLMS intent/37, 2026-12-15) | keeps the certificate's redacted copy (checked against its size and SHA-256; a mismatch refuses the batch), served to consoles that see its enrollment. Sent after the certificate's notice in the feed, to satellites whose company filter allows the student; its own stream (`certificate_file_cursor`), at most 10 MB per batch. A satellite that doesn't know this kind refuses the whole batch: update the satellites before the Sun |

The request body also carries `meta` (`push_seconds`, the schools' cycles),
which the satellite passes on to platforms as `check_again_after`.

**Every kind must be accepted.** A batch is applied in one transaction: if
the satellite refuses one item (an unknown kind, a missing field), it
answers 422 and the Sun keeps its position, so that satellite receives
nothing more until the fault is fixed. Nothing is lost; it catches up in
order afterwards. (Found in the round 6 live test, 2026-12-10: the kinds
`invitation`, `group_link` and `company_link` were missing from the
satellite's list and stopped every push for about 7 minutes.)

## The answer: the hand-up

The satellite's answer to each batch carries what waits there for the Sun:

| key | what | the Sun |
|---|---|---|
| `enrollments` | orders from platforms, and seat and revoke requests from consoles (round 6), up to 100 | records each request and places its lines in the school's inbox |
| `invitations` | invitations written or changed here (round 5) | keeps the newer state, sequences it for every satellite |
| `company_links` | company links made or removed here (round 6) | keeps the newer state, applies group links, sequences them |
| `report_events` | console steps on reports (round 3) | applies them to the report |

A DMZ holding no Sun key (`dmz:sun:key:issue`) is not a satellite: it is a
Sun, or stands alone. Console writes made there (invitations, seats, company
links) are applied and sequenced for the push at once, with nothing waiting
for a hand-up. Consoles connect only to satellites in the planetary design
(decision 42); this is what makes a single DMZ work on its own.

## Order and what is sent

Two streams per satellite, each with its own position on the Sun: the feed
(students, events, purges; positions are committed in order, so nothing is
skipped) and question versions. A satellite can be limited to some schools
(`dmz:satellite:schools`); students go with only their logins at those
schools. Every item is idempotent, so a batch sent twice changes nothing.

Rounds 3–6 added a third stream, changes with a cluster-wide sequence
number (enrollment updates, reports, invitations, company links); updates
from the last two minutes are sent again so a change committed late is never
skipped. A satellite limited to companies (`dmz:satellite:companies`)
receives only those companies' invitations, links and reports.

Not in format 1 yet: the request queue from satellites, statistics,
small-group hiding.

## Heartbeat (2026-12-10)

Every 15 seconds the Sun sends a signed `GET /v1/sun/ping` to each active
satellite, all at once (5-second timeout). The satellite answers
`{"ok": true, "role": "satellite"}`. The Sun counts each beat: answered,
missed, and missed in a row (reset by the next answer).

Thresholds are set on the Sun, in missed beats in a row, for every
satellite or for one satellite:

```
php artisan dmz:heartbeat:thresholds                      # show (default: alert 20 = 5 min, critical 240 = 1 hour)
php artisan dmz:heartbeat:thresholds --warning=8 --critical=120
php artisan dmz:heartbeat:thresholds --satellite=testdmz --warning=40 --critical=480
php artisan dmz:heartbeat:thresholds --satellite=testdmz --clear
```

For satellites these replace the 3-day and 7-day backlog levels: reaching
the alert threshold raises "Satellite unreachable (heartbeat)", reaching the
critical threshold raises it to critical, whether or not anything is
waiting. A satellite that answers the heartbeat but refuses pushes while
something waits for it is reported as "Satellite refusing pushes", measured
in beat-lengths since its last good push against the same thresholds. A
school that stops collecting, and a satellite noticing a silent Sun, keep
the 3-day and 7-day levels. Only the Sun emails; a satellite's alert
messages are handed up to the Sun. `dmz:satellite:list` shows each
satellite's last beat and counts. Every threshold change is audited.
