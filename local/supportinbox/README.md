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

## Known limitations / not yet implemented

- **This site has no subscription plans.** Every payment is a one-off
  course purchase, so `GET /users/{id}/billing` and
  `GET /users/{id}/billing/events` return per-course payment data (totals
  grouped by currency, and a paginated list of individual payments), not
  a subscription/plan summary. `User.plan` stays `"n/a"` for this reason —
  there's no plan concept to report. Both billing endpoints are sourced
  from Moodle's own core `{payments}` table (itemid → `{enrol}` →
  `{course}`), the same join `local_paymentlog`'s admin report already
  uses, filtered to one user. This deliberately covers a payment
  regardless of which flow took it — the normal course enrol page or
  `local_quickbuy`'s "buy now" email checkout — since neither
  `local_quickbuy` nor `local_paymentlog` stores any billing data of its
  own; both delegate entirely to Moodle's core payment subsystem.
- **`POST /users/{id}/actions` with `action: send_password_reset` returns
  501.** Moodle's core password-reset flow needs a verified, tested call
  (secret hash + email template) rather than a guessed function name in a
  file that runs unauthenticated against production — flagged rather than
  risking a bad send. `resend_verification` is implemented and works.
- **`Ticket.user_id` is the support email address, not a Moodle user id.**
  `local_supportinbox_messages` (the ticket table) has no userid column —
  tickets come from an open contact form that doesn't require login, so
  there's no reliable account to link to. `GET /users/{id}/tickets` works
  around this by matching on the user's email. Worth raising with the
  Nexus team if this causes problems on their end.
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