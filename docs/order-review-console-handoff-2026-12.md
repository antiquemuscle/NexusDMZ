# Order review: hand-off for Command Center and the onboarding tool (2026-12-19)

## Why

On 2026-12-17 and 12-18, 7 of LoneStar's 92 onboarding orders were refused
whole for one field each: `SR` for `Sr`, `TEXAS` for `TX`, `TE` for an
address state, and emergency phones with 9 or 11 digits. The DMZ answered
`202 Accepted` with the refusal inside, the onboarding tool didn't read it,
and two students (orders TTA1 and TIXE, 5 courses) are still not enrolled.

## What changes in NexusDMZ

- **Best guess first.** The DMZ now puts values in their field's form when
  it can do so without guessing between two answers: case, spaces and dots
  in options, full state names to codes, phones, SSNs, ZIPs and dates in
  their shapes. `SR`, `TEXAS` and `+1 (555) 010-0123` all go through now.
- **Nothing is refused for a line's data any more.** A line that still has
  a problem, or that NexusLMS refuses (with its reason), is **held for
  review** at the DMZ where it arrived. The order's other lines go on.
- **Sensitive values:** never shown. A correct one is "on file" and goes
  with the resubmission; a wrong one is cleared and marked "needs to be
  re-entered", and staff type it in on the resubmission.

## For Command Center: the review screen

Console API on each satellite (docs/api/console.md, "Order review"):

1. `GET /v1/console/reviews?status=open&as=<user>`: the list.
2. `GET /v1/console/reviews/{uid}?as=<user>`: problems, the line as received,
   the sensitive fields' status, and the school's `fields` (labels, types,
   options) to build the correction form.
3. `POST /v1/console/reviews/{uid}/resubmit?as=<user>` with
   `{"line": {...}, "profile": {...}, "note": "..."}`: only the values to
   change; `null` clears one. If something's still wrong you get `422` with
   every problem, and nothing is sent.
4. `POST /v1/console/reviews/{uid}/reject?as=<user>` with `{"reason": "..."}`.

It needs the console's "students" permission (`dmz:console:students`, the
same one as change orders and revokes), and an access rule for the user
that allows students. The Sun's `refused_enrollment` reports now say "held
for review (rvw_...)" and resolve themselves when the review closes.

Until the screen is ready, our DMZ admins work held lines on each DMZ's
own **Admin → Order reviews** page, with the same checks and audit.

## For the onboarding tool

- **Read the answer to `POST /v1/enroll/orders`**, or look the order up
  with `GET /v1/enroll/orders/{idempotency_key}`. Lines come back
  `accepted`, or `held` with their problems.
- A `held` line needs **no resend**: it waits for Command Center. If the
  tool corrects the data itself, send it again with a **new**
  `idempotency_key`; the review closes on its own (`superseded`).
- New order statuses: `held` (every line waits for review) and `reviewed`.
  New line statuses: `held`, `resubmitted`, `superseded`, `rejected`.
- `422` now means only that the order itself is malformed (no `order_id`,
  `idempotency_key` or `line_items`).

## Email (optional)

The Sun can email addresses whenever lines go to review. It's off unless
it's switched on with `dmz:review-alerts <addresses>`.
