<?php
// This file is part of Moodle - http://moodle.org/

namespace local_userarchive;

defined('MOODLE_INTERNAL') || die();

/**
 * Event observer: archives the full original record of a deleted user.
 *
 * Moodle's delete_user() fetches the user row, does its cleanup (enrolments,
 * role assignments, file areas, etc.), THEN overwrites username/email with
 * scrambled values and sets deleted=1 — and only after that does it trigger
 * \core\event\user_deleted, attaching the pre-scramble row as a record
 * snapshot via add_record_snapshot('user', $user). That snapshot is what we
 * read here, so what lands in mdl_deleted_users is the real original data,
 * not the scrambled placeholder values core leaves behind in mdl_user.
 *
 * This fires for every path that ends in delete_user(): the single-user
 * "Delete" action, Bulk User Actions, CLI scripts, and any plugin or web
 * service call — there is no separate code path to miss.
 */
class observer {

    /**
     * @param \core\event\user_deleted $event
     */
    public static function user_deleted(\core\event\user_deleted $event) {
        global $DB;

        $snapshot = $event->get_record_snapshot('user', $event->objectid);
        if (!$snapshot) {
            // Core always attaches this snapshot for this event; if it's
            // ever missing (e.g. a future core change), fail safe rather
            // than writing a half-empty archive row.
            debugging('local_userarchive: no user snapshot available for deleted user id '
                . $event->objectid, DEBUG_DEVELOPER);
            return;
        }

        // Guard against double-archiving the same deletion (events can in
        // rare cases be re-dispatched, e.g. by a retried cron/ad-hoc task).
        $exists = $DB->record_exists_select(
            'deleted_users',
            'originaluserid = :uid AND deletedat > :recent',
            ['uid' => $snapshot->id, 'recent' => time() - 60]
        );
        if ($exists) {
            return;
        }

        $record = new \stdClass();
        $record->originaluserid    = $snapshot->id;
        $record->username          = $snapshot->username;
        $record->email             = $snapshot->email;
        $record->idnumber          = $snapshot->idnumber ?? '';
        $record->firstname         = $snapshot->firstname ?? '';
        $record->lastname          = $snapshot->lastname ?? '';
        $record->firstnamephonetic = $snapshot->firstnamephonetic ?? '';
        $record->lastnamephonetic  = $snapshot->lastnamephonetic ?? '';
        $record->middlename        = $snapshot->middlename ?? '';
        $record->alternatename     = $snapshot->alternatename ?? '';
        $record->auth              = $snapshot->auth ?? '';
        $record->confirmed         = $snapshot->confirmed ?? 0;
        $record->lang              = $snapshot->lang ?? '';
        $record->phone1            = $snapshot->phone1 ?? '';
        $record->phone2            = $snapshot->phone2 ?? '';
        $record->institution       = $snapshot->institution ?? '';
        $record->department        = $snapshot->department ?? '';
        $record->address           = $snapshot->address ?? '';
        $record->city              = $snapshot->city ?? '';
        $record->country           = $snapshot->country ?? '';
        $record->timezone          = $snapshot->timezone ?? '';
        $record->picture           = $snapshot->picture ?? 0;
        $record->firstaccess       = $snapshot->firstaccess ?? 0;
        $record->lastaccess        = $snapshot->lastaccess ?? 0;
        $record->timecreated_orig  = $snapshot->timecreated ?? 0;
        $record->timemodified_orig = $snapshot->timemodified ?? 0;
        $record->suspended         = $snapshot->suspended ?? 0;
        $record->mnethostid        = $snapshot->mnethostid ?? 0;
        $record->deletedby         = $event->userid ?? 0;
        $record->deletedat         = time();
        $record->deletereason      = '';
        // Safety net: every field Moodle had on this user, in case something
        // wasn't worth its own column but is still needed later.
        $record->rawdata           = json_encode($snapshot);

        $DB->insert_record('deleted_users', $record);
    }
}
