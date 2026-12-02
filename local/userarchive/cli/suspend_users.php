<?php
// This file is part of Moodle - http://moodle.org/
//
// Benzaiten LMS — local_userarchive bulk suspend/unsuspend.
//
// Moodle core's Bulk User Actions screen has no bulk Suspend action — only
// Confirm, Delete, Display on page, Download, Force password change, Add to
// cohort. This fills that gap safely: it only ever flips `suspended`
// (fully reversible, zero data loss), never deletes anything.
//
// Usage:
//   Dry run (always do this first):
//     php local/userarchive/cli/suspend_users.php --ids=81,80,79,86 --dry-run
//
//   From a bot_scan.php CSV, score >= 50, excluding known-safe ids:
//     php local/userarchive/cli/suspend_users.php --csv=/tmp/botscan.csv --minscore=50 --exclude=142
//
//   Actually apply it:
//     php local/userarchive/cli/suspend_users.php --csv=/tmp/botscan.csv --minscore=50 --exclude=142 --apply
//
//   Undo later (fully reversible):
//     php local/userarchive/cli/suspend_users.php --ids=81,80,79,86 --unsuspend --apply

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    [
        'ids'       => null,
        'csv'       => null,
        'minscore'  => 0,
        'exclude'   => null,
        'unsuspend' => false,
        'apply'     => false,
        'dry-run'   => false,
        'help'      => false,
    ],
    ['h' => 'help']
);

if ($options['help'] || (empty($options['ids']) && empty($options['csv']))) {
    echo "Benzaiten bulk suspend/unsuspend (safe, reversible — never deletes)\n\n"
        . "Options:\n"
        . "  --ids=1,2,3        comma-separated userids to act on\n"
        . "  --csv=PATH         instead of --ids, read userids from a bot_scan.php CSV\n"
        . "  --minscore=N       with --csv, only rows with score >= N (default 0 = all rows)\n"
        . "  --exclude=1,2      userids to skip even if matched (e.g. a known system account)\n"
        . "  --unsuspend        flip suspended=0 instead of 1 (to undo a previous run)\n"
        . "  --apply            actually write the change. Without this flag, nothing is\n"
        . "                     written — it only prints what WOULD happen. Always dry-run first.\n\n"
        . "Examples:\n"
        . "  php local/userarchive/cli/suspend_users.php --csv=/tmp/botscan.csv --minscore=50 --exclude=142\n"
        . "  php local/userarchive/cli/suspend_users.php --csv=/tmp/botscan.csv --minscore=50 --exclude=142 --apply\n";
    exit($options['help'] ? 0 : 1);
}

$targetids = [];

if (!empty($options['ids'])) {
    foreach (explode(',', $options['ids']) as $id) {
        $id = (int) trim($id);
        if ($id > 0) {
            $targetids[$id] = true;
        }
    }
}

if (!empty($options['csv'])) {
    if (!is_readable($options['csv'])) {
        cli_error('Cannot read CSV file: ' . $options['csv']);
    }
    $fh = fopen($options['csv'], 'r');
    $header = fgetcsv($fh);
    $useridcol = array_search('userid', $header);
    $scorecol  = array_search('score', $header);
    if ($useridcol === false || $scorecol === false) {
        cli_error("CSV must have 'userid' and 'score' columns (as bot_scan.php produces).");
    }
    $minscore = (int) $options['minscore'];
    while (($row = fgetcsv($fh)) !== false) {
        $id = (int) ($row[$useridcol] ?? 0);
        $score = (int) ($row[$scorecol] ?? 0);
        if ($id > 0 && $score >= $minscore) {
            $targetids[$id] = true;
        }
    }
    fclose($fh);
}

$excludeids = [];
if (!empty($options['exclude'])) {
    foreach (explode(',', $options['exclude']) as $id) {
        $id = (int) trim($id);
        if ($id > 0) {
            $excludeids[$id] = true;
        }
    }
}

foreach ($excludeids as $id => $true) {
    unset($targetids[$id]);
}

$targetids = array_keys($targetids);
sort($targetids);

if (!$targetids) {
    echo "Nothing to do — no userids matched after filtering/exclusions.\n";
    exit(0);
}

$newvalue = $options['unsuspend'] ? 0 : 1;
$verb = $options['unsuspend'] ? 'UNSUSPEND' : 'SUSPEND';
$apply = (bool) $options['apply'];

echo ($apply ? "APPLYING" : "DRY RUN (nothing will be written — pass --apply to actually do this)")
    . ": $verb on " . count($targetids) . " user(s)\n\n";

list($insql, $inparams) = $DB->get_in_or_equal($targetids, SQL_PARAMS_NAMED);
$users = $DB->get_records_select(
    'user',
    "id $insql",
    $inparams,
    'id ASC',
    'id, username, email, firstname, lastname, suspended, deleted'
);

foreach ($targetids as $id) {
    if (!isset($users[$id])) {
        echo "  [skip] id $id — not found (already deleted or never existed)\n";
        continue;
    }
    $u = $users[$id];
    if ($u->deleted) {
        echo "  [skip] id $id ($u->username) — already deleted, nothing to suspend\n";
        continue;
    }
    if ((int) $u->suspended === $newvalue) {
        echo "  [skip] id $id ($u->firstname $u->lastname, $u->email) — already "
            . ($newvalue ? 'suspended' : 'active') . "\n";
        continue;
    }

    echo "  [" . ($apply ? 'done' : 'would do') . "] id $id — $u->firstname $u->lastname <$u->email> : "
        . ($u->suspended ? 'suspended' : 'active') . ' -> ' . ($newvalue ? 'suspended' : 'active') . "\n";

    if ($apply) {
        $DB->set_field('user', 'suspended', $newvalue, ['id' => $id]);
        // Kill any active sessions immediately when suspending.
        if ($newvalue) {
            \core\session\manager::kill_user_sessions($id);
        }
    }
}

echo "\n" . ($apply ? "Done." : "Dry run complete — re-run with --apply to actually write this.") . "\n";
