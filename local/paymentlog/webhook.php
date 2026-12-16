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
   ===================================================================== */

define('NO_MOODLE_COOKIES', true);
require_once(__DIR__ . '/../../config.php');

header('Content-Type: application/json');

$payload   = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
$secret    = getenv('PAYMENTLOG_STRIPE_WEBHOOK_SECRET');

if (empty($secret)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'PAYMENTLOG_STRIPE_WEBHOOK_SECRET not configured.']);
    exit;
}

// ---- Verify Stripe's signature manually (no Stripe SDK vendored here) ----
function local_paymentlog_verify_signature(string $payload, string $sigHeader, string $secret): bool {
    $parts = [];
    foreach (explode(',', $sigHeader) as $part) {
        $kv = explode('=', $part, 2);
        if (count($kv) === 2) {
            $parts[$kv[0]][] = $kv[1];
        }
    }
    if (empty($parts['t']) || empty($parts['v1'])) {
        return false;
    }
    $signedPayload = $parts['t'][0] . '.' . $payload;
    $expected = hash_hmac('sha256', $signedPayload, $secret);
    foreach ($parts['v1'] as $candidate) {
        if (hash_equals($expected, $candidate)) {
            return true;
        }
    }
    return false;
}

if (!local_paymentlog_verify_signature($payload, $sigHeader, $secret)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid Stripe signature.']);
    exit;
}

$event = json_decode($payload, true);
if (!is_array($event) || empty($event['type']) || empty($event['id'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Malformed event.']);
    exit;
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
// id must never create a second row.
if ($DB->record_exists('local_paymentlog_events', ['stripeeventid' => $event['id']])) {
    http_response_code(200);
    echo json_encode(['ok' => true, 'duplicate' => true]);
    exit;
}

// Field extraction differs slightly by object type (checkout.session vs
// payment_intent vs charge) — pull what's present, leave the rest null
// rather than failing the whole webhook over one missing field.
// NOTE: $object['metadata']['courseid'] assumes local_quickbuy/enrol_fee set
// a 'courseid' metadata key on the Checkout Session — confirm the actual key
// name against that plugin's checkout-creation code before relying on this
// column; until verified, treat courseid here as best-effort, not authoritative.
$email         = $object['customer_details']['email'] ?? $object['receipt_email'] ?? $object['billing_details']['email'] ?? null;
$name          = $object['customer_details']['name'] ?? null;
$amount        = isset($object['amount_total']) ? $object['amount_total'] / 100
               : (isset($object['amount']) ? $object['amount'] / 100 : null);
$currency      = $object['currency'] ?? null;
$objectid      = $object['id'] ?? null;
$courseid      = $object['metadata']['courseid'] ?? null;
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

try {
    $DB->insert_record('local_paymentlog_events', $record);
} catch (\dml_exception $e) {
    // Race with a concurrent retry of the same event — safe to ignore,
    // the unique index already protects us from a duplicate row.
    error_log('local_paymentlog webhook insert race: ' . $e->getMessage());
}

http_response_code(200);
echo json_encode(['ok' => true]);
