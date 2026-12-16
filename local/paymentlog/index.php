<?php
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// admin_externalpage_setup() does require_login(), checks the capability
// declared on the 'local_paymentlog_view' externalpage in settings.php, and
// wires in the breadcrumb + admin navigation. Unlike some admin pages in
// this codebase, this file explicitly requires adminlib.php first rather
// than assuming it's already loaded, since that assumption is what caused
// "Call to undefined function admin_externalpage_setup()" the first time
// this page was visited.
admin_externalpage_setup('local_paymentlog_view');

global $DB;

$perpage = 50;
$page = optional_param('page', 0, PARAM_INT);

$PAGE->set_title('Payment Log');
$PAGE->set_heading('Payment Log — All Courses');
$PAGE->set_url(new moodle_url('/local/paymentlog/index.php', ['page' => $page]));

// Every payment on this site writes a row into the core {payments} table
// regardless of which part of the site took the money (enrol_fee's native
// course purchase, or local_quickbuy's own service_provider for the Buy Now
// flow) — so a single query here covers both without needing to know
// anything about local_quickbuy's internals.
//
// Course-name resolution is itemid -> {enrol}.id -> {course}.id, deliberately
// NOT filtered by p.component. This mirrors the join local_paymentreceipt
// used successfully (see claude/benzaiten-transactional-emails-status.md in
// the project notes): Quick Buy purchases go through local_quickbuy's own
// service_provider rather than enrol_fee's, but both were found to share the
// same itemid -> enrol.id relationship. If some other payment area doesn't
// follow that pattern, its rows still appear below with a blank course name
// rather than disappearing — check the Source column if a course name looks
// wrong or missing.
$total = $DB->count_records('payments');

$sql = "SELECT p.id,
               u.firstname,
               u.lastname,
               u.email,
               c.fullname AS coursename,
               p.component,
               p.paymentarea,
               p.amount,
               p.currency,
               p.gateway,
               p.timecreated
          FROM {payments} p
          JOIN {user} u ON u.id = p.userid
     LEFT JOIN {enrol} e ON e.id = p.itemid
     LEFT JOIN {course} c ON c.id = e.courseid
      ORDER BY p.timecreated DESC";

$payments = $DB->get_records_sql($sql, null, $page * $perpage, $perpage);

$totalssql = "SELECT currency, SUM(amount) AS total, COUNT(1) AS cnt
                FROM {payments}
            GROUP BY currency";
$totals = $DB->get_records_sql($totalssql);

// Failed/attempted payments never reach {payments} at all (core only writes
// a row once a checkout actually succeeds), so these come from a separate
// table fed by webhook.php — a dedicated, additive Stripe webhook destination
// that logs every attempt regardless of outcome. See webhook.php's header
// comment for the Stripe-side setup this depends on.
$failedtable = $DB->get_manager()->table_exists('local_paymentlog_events');
$failed = [];
$paymentlogdebugerror = null;
if ($failedtable) {
    try {
        $failed = $DB->get_records('local_paymentlog_events', ['status' => 'failed'], 'timecreated DESC', '*', 0, 100);
    } catch (\Throwable $e) {
        // Temporary (2026-12-16): the CLI test returned the row correctly,
        // but the web request was showing empty — this catch plus the
        // ?debug=1 block below exist only to surface what differs in the
        // real request context. Remove once resolved.
        $paymentlogdebugerror = $e->getMessage() . ' | ' . (property_exists($e, 'debuginfo') ? $e->debuginfo : '');
    }
}

// TEMPORARY debug block (2026-12-16) — visit ?debug=1 to see raw diagnostics.
// Remove once the failed-payments display mismatch is resolved.
if (optional_param('debug', 0, PARAM_BOOL)) {
    echo $OUTPUT->header();
    echo html_writer::tag('pre', s(
        "failedtable=" . var_export($failedtable, true) . "\n" .
        "count(failed)=" . count($failed) . "\n" .
        "error=" . var_export($paymentlogdebugerror, true) . "\n" .
        "raw get_records_sql test:\n" .
        var_export($DB->get_records_sql(
            "SELECT * FROM {local_paymentlog_events} WHERE status = :status ORDER BY timecreated DESC",
            ['status' => 'failed']
        ), true)
    ));
    echo $OUTPUT->footer();
    die();
}

echo $OUTPUT->header();

if ($totals) {
    $parts = [];
    foreach ($totals as $t) {
        $parts[] = $t->cnt . ' payment(s) totalling ' . number_format((float) $t->total, 2) . ' ' . s($t->currency);
    }
    echo html_writer::tag('p', implode(' &middot; ', $parts) . ' &mdash; ' . $total . ' transaction(s) in total.');
}

if (empty($payments)) {
    echo $OUTPUT->notification('No payments recorded yet.', 'info');
} else {
    echo html_writer::tag('h3', 'Completed payments');
    echo html_writer::start_tag('table', ['class' => 'generaltable']);
    echo html_writer::start_tag('thead');
    echo html_writer::tag('tr',
        html_writer::tag('th', 'Date') .
        html_writer::tag('th', 'First Name') .
        html_writer::tag('th', 'Last Name') .
        html_writer::tag('th', 'Email') .
        html_writer::tag('th', 'Course') .
        html_writer::tag('th', 'Amount') .
        html_writer::tag('th', 'Currency') .
        html_writer::tag('th', 'Gateway') .
        html_writer::tag('th', 'Source')
    );
    echo html_writer::end_tag('thead');
    echo html_writer::start_tag('tbody');

    foreach ($payments as $p) {
        echo html_writer::start_tag('tr');
        echo html_writer::tag('td', userdate($p->timecreated, '%d %b %Y %H:%M'));
        echo html_writer::tag('td', s($p->firstname));
        echo html_writer::tag('td', s($p->lastname));
        echo html_writer::tag('td', s($p->email));
        echo html_writer::tag('td', $p->coursename !== null ? s($p->coursename) : html_writer::tag('em', 'unresolved'));
        echo html_writer::tag('td', number_format((float) $p->amount, 2));
        echo html_writer::tag('td', s($p->currency));
        echo html_writer::tag('td', s($p->gateway));
        echo html_writer::tag('td', s($p->component) . ' / ' . s($p->paymentarea));
        echo html_writer::end_tag('tr');
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');

    echo $OUTPUT->paging_bar($total, $page, $perpage, $PAGE->url);
}

echo html_writer::tag('h3', 'Failed payment attempts', ['style' => 'margin-top: 2em;']);

if (!$failedtable) {
    echo $OUTPUT->notification(
        'local_paymentlog_events table not found yet — this appears after the next deploy runs the plugin upgrade (or visit Site administration → Notifications to trigger it manually).',
        'warning'
    );
} else if (empty($failed)) {
    echo $OUTPUT->notification('No failed payment attempts recorded yet.', 'info');
} else {
    echo html_writer::start_tag('table', ['class' => 'generaltable']);
    echo html_writer::start_tag('thead');
    echo html_writer::tag('tr',
        html_writer::tag('th', 'Date') .
        html_writer::tag('th', 'Email') .
        html_writer::tag('th', 'Name') .
        html_writer::tag('th', 'Amount') .
        html_writer::tag('th', 'Currency') .
        html_writer::tag('th', 'Event type') .
        html_writer::tag('th', 'Reason')
    );
    echo html_writer::end_tag('thead');
    echo html_writer::start_tag('tbody');

    foreach ($failed as $f) {
        echo html_writer::start_tag('tr', ['style' => 'background-color:#fde8e8;']);
        echo html_writer::tag('td', userdate($f->timecreated, '%d %b %Y %H:%M'));
        echo html_writer::tag('td', s($f->email));
        echo html_writer::tag('td', s($f->customername));
        echo html_writer::tag('td', $f->amount !== null ? number_format((float) $f->amount, 2) : '');
        echo html_writer::tag('td', s($f->currency));
        echo html_writer::tag('td', s($f->eventtype));
        echo html_writer::tag('td', s($f->failurereason));
        echo html_writer::end_tag('tr');
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');
}

echo $OUTPUT->footer();