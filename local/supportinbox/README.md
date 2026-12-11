# local_supportinbox — Application Nexus Support API

Implements the "Application Nexus: Integration Spec for App Teams", v3
(Dec 8, 2026) for benzaitenlms.com. See `openapi.yaml` for the full API doc.

## Generating a key

Site administration → Support → **Support API keys**
(`/local/supportinbox/keys.php`, capability `local/supportinbox:managekeys`).
Create one key for `staging` and a separate one for `production`, and pick
the scope(s) it needs:

- **support** — tickets, messages, basic user info, replies, status changes
- **billing:read** — billing summary and billing events (read-only)
- **activity:read** — user activity timeline (read-only)

A key can hold any combination. The raw key is shown exactly once, at
creation — copy it into your password manager / secrets tool immediately,
per spec section 7 ("No keys in code repositories").

## Base URL

```
https://api.benzaitenlms.com/support/v1
```

(Equivalent direct path: `https://api.benzaitenlms.com/local/supportinbox/api.php`.)

## What's implemented

- Tickets: list/get/patch, reply/note messages, webhooks (`ticket.created`
  isn't a separate call site yet — tickets are created by the existing
  contact form and relay script, not through this API).
- Users: list/get, tickets-by-user, `resend_verification` action.
- `GET /health` with a `capabilities` object, `GET /manifest`, `GET /status`.
- `GET /users/{id}/sections` — course enrollments and progress, pulled from
  Moodle's own enrolment/completion APIs.
- `GET /users/{id}/activity` — sourced from Moodle's standard log store,
  mapped to a small curated safe event list (`sign_in`, `sign_in_failed`,
  `signup`, `action`). Retention window is an admin setting, clamped to the
  spec's 12-month maximum.
- `user.deleted` webhook, fired from a core event observer.
- Scopes: a key only receives what it's scoped for; everything else gets a
  403 `forbidden_scope`.
- Audit log (Nexus spec section 7): every authenticated call is recorded
  (which key, the `X-Nexus-Agent` value, method, path, status code,
  caller IP, timestamp), viewable directly on the Support API keys admin
  page (`keys.php`) rather than a separate screen.

## Known limitations / not yet implemented

- **This site has no subscription plans.** Every payment is a one-off
  course purchase, sourced from Moodle's own core `{payments}` table
  (itemid → `{enrol}` → `{course}`), the same join `local_paymentlog`'s
  admin report already uses, filtered to one user. This deliberately
  covers a payment regardless of which flow took it — the normal course
  enrol page or `local_quickbuy`'s "buy now" email checkout — since
  neither `local_quickbuy` nor `local_paymentlog` stores any billing data
  of its own; both delegate entirely to Moodle's core payment subsystem.
  `User.plan` stays `"n/a"` for the same reason — there's no plan concept
  to report.
- **Nexus v4's billing shapes are built for subscription apps, and are
  honestly mapped onto "doesn't apply" rather than faked:**
  - `GET /users/{id}/billing` — `plan_status` is always `"none"`,
    `billing_period` is `"one_time"` if the user has ever paid for a
    course or `"none"` if they haven't, `next_renewal_at` and
    `current_period_end` are always `null`, and `amount_due` is always
    `"0.00"` (nothing is ever owed after a one-off purchase).
    `payment_method_type` is derived from the most recent payment's
    gateway (Stripe → `card`). `billing_admin_url` currently points at
    the site-wide Payment Log admin page — it isn't filterable by user
    yet, so support lands on the full list rather than a per-user view.
    The real per-course data (amounts, currencies, which courses, when)
    is still there as extra fields: `totals`, `purchase_count`,
    `courses_purchased`, `last_payment_at`.
  - `GET /users/{id}/billing/events` — every event is currently
    `type: payment_succeeded` / `status: paid`. Moodle's core payments
    table only ever gets a row once a payment has actually succeeded —
    there is no failed-attempt or refund tracking anywhere in this
    stack today, so the spec's other event types (`payment_failed`,
    `refunded`, `plan_changed`, `subscription_cancelled`) never occur
    yet. `invoice_number` is always `null` (no invoicing system).
    `course`, `gateway`, and `source` are kept as extra fields alongside
    the standard ones.
- **`POST /users/{id}/actions` with `action: send_password_reset` returns
  501.** Moodle's core password-reset flow needs a verified, tested call
  (secret hash + email template) rather than a guessed function name in a
  file that runs unauthenticated against production — flagged rather than
  risking a bad send. `resend_verification` is implemented and works.
- **`Ticket.user_id` is resolved to the matching Moodle user id when one
  exists.** `local_supportinbox_messages` (the ticket table) has no userid
  column — tickets come from an open contact form that doesn't require
  login, so there's no stored account link. `ticket_to_nexus()` looks the
  raiser's email up against `{user}` on every response and uses that id
  when found, so `Ticket.user_id` lines up with the same id space
  `GET /users/{id}` expects (this is what the Nexus's "open the user from
  a ticket" step depends on — previously it always 404'd, since casting an
  email through the route handling produced id `0`). If no Moodle account
  matches the email (a raiser who never signed up), the email itself is
  kept as the identifier and `GET /users/{id}` correctly 404s for it, same
  as before. `GET /users/{id}/tickets` is unaffected — it already matched
  on email directly.
- **`Message.attachments`** is always an empty list. Uploading/serving
  ticket attachments through Moodle's file API with signed, 15-minute
  expiry URLs is not implemented.
- **`GET /status`** always reports `"operational"`. There's no
  outage-detection system (uptime check, error-rate alert, etc.) feeding
  it yet — it's honest only in the sense that nothing has flagged a
  problem, not that there's active monitoring.
- **Rate limiting and idempotency storage use a MySQL-specific
  `ON DUPLICATE KEY UPDATE`**, matching this site's `dbtype = mysqli`. If
  the DB engine ever changes, that one query in
  `classes/support_api.php::enforce_rate_limit()` needs rewriting.
- **Webhooks send only `event`/`app`/`timestamp`/`id`**, per spec section 5
  ("The Nexus then fetches full details through the normal endpoints") —
  not a copy of the ticket/message/user.
- No automated tests yet.

## Email sending

`POST /tickets/{id}/messages` with `type: reply` sends through the same
Resend API credentials already configured for this plugin
(Site administration → Support Inbox → Resend API key / From email).

## Staging vs. production

Run this on a staging copy of the Railway service with its own database
and its own key before sharing a production key, per spec section 7
("no team shares a production key until the staging version passes
testing").