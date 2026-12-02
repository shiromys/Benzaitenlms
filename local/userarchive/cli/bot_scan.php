<?php
// This file is part of Moodle - http://moodle.org/
//
// Benzaiten LMS — local_userarchive bot scan.
//
// Read-only report. Scores every user created in a given window against
// several bot-likelihood signals and prints a ranked CSV (or writes it to
// a file). It changes NOTHING in the database — it is purely for deciding
// which accounts to suspend/delete through Moodle's own admin tools
// afterwards.
//
// Usage (from the Railway console, inside the container):
//   php local/userarchive/cli/bot_scan.php --from=2026-11-20 --to=2026-11-23
//   php local/userarchive/cli/bot_scan.php --from=2026-11-20 --to=2026-11-23 --output=/tmp/botscan.csv
//
// Scoring is additive, capped at 100. There is no single "correct" cutoff —
// read the flags column, not just the number, before acting on any one row.

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    [
        'from'      => null,
        'to'        => null,
        'output'    => null,
        'help'      => false,
    ],
    ['h' => 'help']
);

if ($options['help'] || empty($options['from']) || empty($options['to'])) {
    echo "Benzaiten bot-likelihood scan (read-only)\n\n"
        . "Options:\n"
        . "  --from=YYYY-MM-DD   start of the signup window to scan (required)\n"
        . "  --to=YYYY-MM-DD     end of the signup window to scan (required)\n"
        . "  --output=PATH       write CSV to this path instead of stdout\n\n"
        . "Example:\n"
        . "  php local/userarchive/cli/bot_scan.php --from=2026-11-20 --to=2026-11-23\n";
    exit($options['help'] ? 0 : 1);
}

$from = strtotime($options['from'] . ' 00:00:00');
$to   = strtotime($options['to'] . ' 23:59:59');
if (!$from || !$to || $from > $to) {
    cli_error('Invalid --from/--to date range.');
}

// A short, extendable list of known disposable/throwaway email domains.
// Not exhaustive by design — it only needs to catch the common, lazy cases;
// anything cleverer gets caught by the other signals anyway.
$disposabledomains = [
    'mailinator.com', 'guerrillamail.com', 'guerrillamail.info', '10minutemail.com',
    'tempmail.com', 'temp-mail.org', 'throwawaymail.com', 'yopmail.com',
    'getnada.com', 'trashmail.com', 'fakeinbox.com', 'sharklasers.com',
    'dispostable.com', 'mintemail.com', 'mohmal.com', 'maildrop.cc',
];

// Reverse-DNS substrings that typically indicate a datacenter/hosting
// provider rather than a residential ISP — a strong signal for scripted
// signups, since real visitors browse from home/mobile networks.
$datacenterhints = [
    'amazonaws.com', 'googleusercontent.com', 'ovh.net', 'hetzner.com',
    'digitalocean.com', 'linode.com', 'vultr.com', 'azure.com',
    'cloudprovider', 'colo', 'datacenter', 'hosting',
];

echo "Fetching users created between {$options['from']} and {$options['to']}...\n";

$sql = "SELECT id, username, email, firstname, lastname, confirmed, suspended,
               auth, timecreated, lastaccess, lastip
          FROM {user}
         WHERE deleted = 0
           AND timecreated BETWEEN :from AND :to
         ORDER BY timecreated ASC";
$users = $DB->get_records_sql($sql, ['from' => $from, 'to' => $to]);

if (!$users) {
    echo "No users found in that window.\n";
    exit(0);
}

echo "Found " . count($users) . " candidate(s). Scoring...\n";

// Pass 1: collect IPs for clustering check.
$ipcounts = [];
foreach ($users as $u) {
    $ip = $u->lastip ?: null;
    if ($ip) {
        $ipcounts[$ip] = ($ipcounts[$ip] ?? 0) + 1;
    }
}

// Pass 2: count real post-signup activity per user (anything beyond
// user_created / user_loggedin / user_loggedout implies a real session).
$activitycounts = [];
if ($users) {
    list($insql, $inparams) = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED);
    $activitysql = "SELECT userid, COUNT(*) AS cnt
                       FROM {logstore_standard_log}
                      WHERE userid $insql
                        AND eventname NOT IN (
                            '\\\\core\\\\event\\\\user_created',
                            '\\\\core\\\\event\\\\user_loggedin',
                            '\\\\core\\\\event\\\\user_loggedout'
                        )
                   GROUP BY userid";
    $rs = $DB->get_records_sql($activitysql, $inparams);
    foreach ($rs as $row) {
        $activitycounts[$row->userid] = $row->cnt;
    }
}

$rows = [];
foreach ($users as $u) {
    $score = 0;
    $flags = [];

    // Signal: never accessed beyond account creation.
    if (empty($u->lastaccess) || $u->lastaccess <= $u->timecreated) {
        $score += 25;
        $flags[] = 'never_logged_in';
    }

    // Signal: email never confirmed.
    if (empty($u->confirmed)) {
        $score += 15;
        $flags[] = 'unconfirmed';
    }

    // Signal: no real activity logged beyond the account-creation/login events.
    if (empty($activitycounts[$u->id])) {
        $score += 20;
        $flags[] = 'no_activity';
    }

    // Signal: disposable email domain.
    $emaildomain = strtolower(trim(strrchr($u->email, '@') ?: ''), '@');
    if ($emaildomain && in_array($emaildomain, $disposabledomains, true)) {
        $score += 25;
        $flags[] = 'disposable_email_domain';
    }

    // Signal: email domain has no MX record at all (can't actually receive mail).
    if ($emaildomain && !checkdnsrr($emaildomain, 'MX') && !checkdnsrr($emaildomain, 'A')) {
        $score += 20;
        $flags[] = 'no_mx_record';
    }

    // Signal: username or email-local-part looks auto-generated
    // (letters followed by 3+ digits, e.g. "user4821", "john8841").
    $localpart = strtolower(strstr($u->email, '@', true) ?: '');
    if (preg_match('/^[a-z]+\.?[a-z]*\d{3,}$/i', $u->username)
        || preg_match('/^[a-z]+\.?[a-z]*\d{3,}$/i', $localpart)) {
        $score += 10;
        $flags[] = 'generated_looking_identifier';
    }

    // Signal: reverse DNS on last-known IP suggests a datacenter/hosting
    // provider rather than a residential/mobile ISP.
    if (!empty($u->lastip)) {
        $ptr = @gethostbyaddr($u->lastip);
        if ($ptr && $ptr !== $u->lastip) {
            foreach ($datacenterhints as $hint) {
                if (stripos($ptr, $hint) !== false) {
                    $score += 20;
                    $flags[] = 'datacenter_ip';
                    break;
                }
            }
        }
    }

    // Signal: this IP is shared by several other candidates in the same window.
    if (!empty($u->lastip) && ($ipcounts[$u->lastip] ?? 0) >= 3) {
        $score += 15;
        $flags[] = 'shared_ip_cluster(' . $ipcounts[$u->lastip] . ')';
    }

    $score = min($score, 100);

    $rows[] = [
        'userid'      => $u->id,
        'username'    => $u->username,
        'email'       => $u->email,
        'firstname'   => $u->firstname,
        'lastname'    => $u->lastname,
        'created'     => userdate($u->timecreated, '%Y-%m-%d %H:%M'),
        'lastaccess'  => $u->lastaccess ? userdate($u->lastaccess, '%Y-%m-%d %H:%M') : 'never',
        'lastip'      => $u->lastip ?: '',
        'score'       => $score,
        'flags'       => implode(';', $flags),
    ];
}

// Highest-scoring (most bot-like) first.
usort($rows, function($a, $b) {
    return $b['score'] <=> $a['score'];
});

$headers = ['userid', 'username', 'email', 'firstname', 'lastname',
            'created', 'lastaccess', 'lastip', 'score', 'flags'];

$out = $options['output'] ? fopen($options['output'], 'w') : STDOUT;
if ($out === false) {
    cli_error('Could not open output file: ' . $options['output']);
}
fputcsv($out, $headers);
foreach ($rows as $row) {
    fputcsv($out, $row);
}
if ($options['output']) {
    fclose($out);
    echo "Wrote " . count($rows) . " row(s) to {$options['output']}\n";
} else {
    echo "\n(" . count($rows) . " row(s) above. Nothing in the database was changed.)\n";
}

echo "\nSuggested reading, not a rule: score >= 50 is usually safe to treat as a bot;\n"
    . "25-49 is worth a manual look before acting; below 25 is probably a real user.\n";
