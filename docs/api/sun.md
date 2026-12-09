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

## Order and what is sent

Two streams per satellite, each with its own position on the Sun: the feed
(students, events, purges; positions are committed in order, so nothing is
skipped) and question versions. A satellite can be limited to some schools
(`dmz:satellite:schools`); students go with only their logins at those
schools. Every item is idempotent, so a batch sent twice changes nothing.

Not in format 1 yet (round 2 proposal): company filters, the request
queue from satellites, statistics, small-group hiding.
