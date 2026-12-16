<?php
/* =====================================================================
   local_paymentlog — Stripe webhook (logging only)

   This is a SEPARATE, ADDITIVE Stripe webhook destination. It does not
   replace or interfere with paygw_stripe's own webhook (the one that
   actually enrols the student) — that keeps working exactly as before.
   This one's only job is to record EVERY payment attempt, success or
   failure, into local_paymentlog_events, because core {payments} only
   ever gets a row once a checkout fully succeeds.

   Set up in Stripe Dashboard -> Webhooks as a SECOND destination:
     Endpoint URL: https://<this-backend>/local/paymentlog/webhook.php
     Events to send (minimum):
       checkout.session.completed
       checkout.session.async_payment_succeeded
       checkout.session.async_payment_failed
       payment_intent.payment_failed   <-- needed for ordinary card declines;
                                            the async_* events only cover
                                            delayed payment methods (e.g. bank
                                            debits), not instant card failures.

   Required Railway variable on this Backend service:
     PAYMENTLOG_STRIPE_WEBHOOK_SECRET = whsec_...
     (copy from THIS webhook destination's own "Signing secret" in Stripe —
     it is different from whatever secret paygw_stripe's destination uses)

   IMPORTANT (found 2026-12-16): this endpoint must NEVER let an exception
   escape uncaught. A properly-signed request (unlike a hand-rolled curl
   test) reaches the $DB calls below, and Moodle has no page context set up
   here — if something throws (a transient DB hiccup, a schema mismatch,
   anything), Moodle's *global* exception handler takes over and renders
   the full site homepage instead of clean JSON, while still sending a
   plain 404 status no matter what actually failed. That looked exactly
   like "the endpoint doesn't exist" from Stripe's side even though the
   file was present and working — it wasn't a routing problem, it was an
   uncaught exception in the DB lookup below. Everything from here on is
   wrapped so that can never happen again: any failure becomes a clean
   JSON response with an honest status code, and a 500 tells Stripe to
   retry automatically rather than Stripe concluding the endpoint is dead.
   ===================================================================== */

define('NO_MOODLE_COOKIES', true);
require_once(__DIR__ . '/../../config.php');

header('Content-Type: application/json');

function local_paymentlog_fail(int $httpcode, string $error, ?\Throwable $e = null): void {
    if ($e) {
        // Moodle's dml_read_exception::getMessage() returns a generic
        // localized string ("Error reading from database") regardless of
        // what actually went wrong — the real driver-level error (e.g. the
        // literal MySQL error text, or a PHP TypeError/schema mismatch
        // message for other exception types) is in ->debuginfo. Logging
        // only getMessage() previously hid the real cause; log both.
        $debuginfo = property_exists($e, 'debuginfo') ? (string) $e->debuginfo : '(no debuginfo property)';
        error_log('local_paymentlog webhook error: ' . get_class($e) . ': ' . $e->getMessage()
            . ' | debuginfo: ' . $debuginfo
            . "\n" . $e->getTraceAsString());
    }
    http_response_code($httpcode);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

// Everything below is wrapped — no exception, from any cause, is allowed
// to escape this script and fall through to Moodle's page renderer.
try {
    $payload   = file_get_contents('php://input');
    $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $secret    = getenv('PAYMENTLOG_STRIPE_WEBHOOK_SECRET');

    if (empty($secret)) {
        local_paymentlog_fail(500, 'PAYMENTLOG_STRIPE_WEBHOOK_SECRET not configured.');
    }

    // ---- Verify Stripe's signature manually (no Stripe SDK vendored here) ----
    $verified = false;
    $parts = [];
    foreach (explode(',', $sigHeader) as $part) {
        $kv = explode('=', $part, 2);
        if (count($kv) === 2) {
            $parts[$kv[0]][] = $kv[1];
        }
    }
    if (!empty($parts['t']) && !empty($parts['v1'])) {
        $signedPayload = $parts['t'][0] . '.' . $payload;
        $expected = hash_hmac('sha256', $signedPayload, $secret);
        foreach ($parts['v1'] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                $verified = true;
                break;
            }
        }
    }

    if (!$verified) {
        local_paymentlog_fail(400, 'Invalid Stripe signature.');
    }

    $event = json_decode($payload, true);
    if (!is_array($event) || empty($event['type']) || empty($event['id'])) {
        local_paymentlog_fail(400, 'Malformed event.');
    }

    // ---- Map event type -> our status ------------------------------------------
    $statusmap = [
        'checkout.session.completed'               => 'completed',
        'checkout.session.async_payment_succeeded' => 'completed',
        'checkout.session.async_payment_failed'    => 'failed',
        'payment_intent.payment_failed'            => 'failed',
        'charge.failed'                            => 'failed',
    ];

    $eventtype = $event['type'];
    if (!isset($statusmap[$eventtype])) {
        // Not an event we track (e.g. customer.subscription.updated) — ack and ignore.
        http_response_code(200);
        echo json_encode(['ok' => true, 'ignored' => true]);
        exit;
    }

    $status = $statusmap[$eventtype];
    $object = $event['data']['object'] ?? [];

    global $DB;

    // Idempotency: Stripe retries on any non-2xx/timeout, so a duplicate event
    // id must never create a second row. If this read itself fails (the
    // original bug), we now fall into the catch block below instead of
    // crashing out to Moodle's page renderer.
    if ($DB->record_exists('local_paymentlog_events', ['stripeeventid' => $event['id']])) {
        http_response_code(200);
        echo json_encode(['ok' => true, 'duplicate' => true]);
        exit;
    }

    // Field extraction differs slightly by object type (checkout.session vs
    // payment_intent vs charge) — pull what's present, leave the rest null
    // rather than failing the whole webhook over one missing field.
    // CONFIRMED from a real payment_intent.payment_failed payload
    // (2026-12-16): Checkout's metadata key is 'itemid', NOT 'courseid'.
    $email         = $object['customer_details']['email'] ?? $object['receipt_email']
                   ?? $object['billing_details']['email'] ?? null;
    $name          = $object['customer_details']['name'] ?? null;
    $amount        = isset($object['amount_total']) ? $object['amount_total'] / 100
                   : (isset($object['amount']) ? $object['amount'] / 100 : null);
    $currency      = $object['currency'] ?? null;
    $objectid      = $object['id'] ?? null;
    $courseid      = $object['metadata']['itemid'] ?? null;
    $failurereason = $object['last_payment_error']['message'] ?? ($object['failure_message'] ?? null);

    $record = new stdClass();
    $record->stripeeventid  = $event['id'];
    $record->eventtype      = $eventtype;
    $record->status         = $status;
    $record->stripeobjectid = $objectid;
    $record->email          = $email;
    $record->customername   = $name;
    $record->courseid       = $courseid ? (int) $courseid : null;
    $record->amount         = $amount;
    $record->currency       = $currency;
    $record->failurereason  = $failurereason;
    $record->rawevent       = $payload;
    $record->timecreated    = time();

    $DB->insert_record('local_paymentlog_events', $record);

    http_response_code(200);
    echo json_encode(['ok' => true]);

} catch (\Throwable $e) {
    // Catch-all: a DB hiccup, a schema mismatch, anything at all. 500 tells
    // Stripe this was a transient server failure and it should retry —
    // which is the honest signal, unlike the 404 Moodle's own handler would
    // have produced for the exact same underlying problem.
    local_paymentlog_fail(500, 'Internal error — see server logs.', $e);
}