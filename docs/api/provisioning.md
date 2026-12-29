# Provisioning API (instructor DMZ, format 1)

User 2026-12-29: the **Kiosk dashboard in the digital governance suite** is
the only place instructors sign in. Instructors never sign in to the DMZ,
have no password or authenticator there and get no setup link. The suite
does two things here:

1. it keeps the DMZ's list of instructors up to date (`/v1/provision`);
2. after signing an instructor in itself, it asks for that instructor's
   field session (`POST /v1/field/session/delegated`) and then uses the
   field API (docs/api/instructor.md) as before.

## Keys

- **Provisioning key** `pv_….…`, issued on the DMZ with
  `php artisan dmz:provision:key --label="governance suite"` (printed once),
  revoked with `dmz:provision:revoke pv_…`. Server to server only: keep it
  in the suite's server settings, never in a browser or on a kiosk.
- **Field client key** `fc_….…` (`dmz:field:key`), as today. The device
  rules stay: an external instructor can't get a session on an `aea_kiosk`
  or `phone` key.

## The instructor

| Field | Notes |
|---|---|
| `ref` (in the path) | the suite's own id for the person (`governance_users.id`); letters, digits, `. _ : -`, up to 80 |
| `name` | required |
| `email` | required; unique |
| `type` | `internal` (AeA's own) or `external` (1099 subcontractor) |
| `psb_licence` | PSB instructor licence number, optional |
| `ltc_licence` | LTC instructor licence number, optional |
| `status` | optional: `active` or `suspended` (suspending ends their sessions) |

Answers carry `id` (the DMZ's `ins_…`), `ref`, the fields above, `locked`
and `last_signed_in_at`.

## Calls

- `PUT /v1/provision/instructors/{ref}` (`Authorization: Bearer pv_…`):
  create (**201**) or update (**200**). An account made on the DMZ before
  the suite managed it is linked by email the first time. **409** when the
  email belongs to another instructor; **422** for a missing or wrong field.
- `GET /v1/provision/instructors`: everyone, for the dashboard.
- `POST /v1/field/session/delegated` (`Authorization: Bearer fc_…`,
  `X-Provisioning-Key: pv_…`, body `{"instructor_ref": "3"}`): the
  instructor's field session, the same answer as `POST /v1/field/session`
  (201, `session_token`, `instructor`, `client`). **401** without both
  keys; **404** `unknown_instructor`; **403** `suspended` or
  `client_not_allowed`. Call it only after the instructor has signed in to
  the dashboard. Sign-out is `DELETE /v1/field/session` as before.

Every change and every session is in the DMZ audit log (actors
`provisioning` and `kiosk dashboard`).
