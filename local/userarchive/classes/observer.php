<?php
// This file is part of Moodle - http://moodle.org/

namespace local_userarchive;

defined('MOODLE_INTERNAL') || die();

/**
 * Event observer: archives the full original record of a deleted user.
 *
 * Moodle's delete_user() only ever overwrites username, email, idnumber,
 * picture and mnethostid on delete (plus setting deleted=1) — it NEVER
 * touches firstname, lastname, phone, institution, address, auth, lang,
 * timestamps, etc. Those fields are still sitting correctly in mdl_user
 * right now, even for a deleted user.
 *
 * So this observer uses two sources, deliberately:
 *   - the event's attached pre-scramble record snapshot, for the handful of
 *     fields core actually destroys (username/email/idnumber/picture) —
 *     those are only available from the snapshot, since they're gone from
 *     mdl_user by the time this observer runs;
 *   - a direct re-read of mdl_user by the original id, for everything else
 *     — this is reliable regardless of whether the snapshot core attached
 *     happened to carry every column (it may not, depending on exactly
 *     which internal code path called delete_user()).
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

        // The row still exists in mdl_user (soft delete) — read everything
        // core doesn't scramble straight from there, which is the reliable
        // source for these fields regardless of what the snapshot contains.
        $current = $DB->get_record('user', ['id' => $event->objectid]);

        if (!$snapshot && !$current) {
            // Neither source available — genuinely nothing to archive from.
            debugging('local_userarchive: no data available at all for deleted user id '
                . $event->objectid, DEBUG_DEVELOPER);
            return;
        }

        // Prefer the live row for "untouched" fields, falling back to the
        // snapshot only if the row has somehow disappeared entirely.
        $source = $current ?: $snapshot;

        // Guard against double-archiving the same deletion (events can in
        // rare cases be re-dispatched, e.g. by a retried cron/ad-hoc task).
        $exists = $DB->record_exists_select(
            'deleted_users',
            'originaluserid = :uid AND deletedat > :recent',
            ['uid' => $event->objectid, 'recent' => time() - 60]
        );
        if ($exists) {
            return;
        }

        $record = new \stdClass();
        $record->originaluserid = $event->objectid;

        // Fields core scrambles on delete: only the snapshot has the real
        // values; the live row would give us the scrambled placeholders.
        $record->username  = $snapshot->username ?? ($current->username ?? '');
        $record->email     = $snapshot->email ?? ($current->email ?? '');
        $record->idnumber  = $snapshot->idnumber ?? '';
        $record->picture   = $snapshot->picture ?? 0;

        // Fields core never touches: read from the live row (reliable),
        // falling back to the snapshot only if the row is gone.
        $record->firstname         = $source->firstname ?? '';
        $record->lastname          = $source->lastname ?? '';
        $record->firstnamephonetic = $source->firstnamephonetic ?? '';
        $record->lastnamephonetic  = $source->lastnamephonetic ?? '';
        $record->middlename        = $source->middlename ?? '';
        $record->alternatename     = $source->alternatename ?? '';
        $record->auth              = $source->auth ?? '';
        $record->confirmed         = $source->confirmed ?? 0;
        $record->lang              = $source->lang ?? '';
        $record->phone1            = $source->phone1 ?? '';
        $record->phone2            = $source->phone2 ?? '';
        $record->institution       = $source->institution ?? '';
        $record->department        = $source->department ?? '';
        $record->address           = $source->address ?? '';
        $record->city              = $source->city ?? '';
        $record->country           = $source->country ?? '';
        $record->timezone          = $source->timezone ?? '';
        $record->firstaccess       = $source->firstaccess ?? 0;
        $record->lastaccess        = $source->lastaccess ?? 0;
        $record->timecreated_orig  = $source->timecreated ?? 0;
        $record->timemodified_orig = $source->timemodified ?? 0;
        $record->suspended         = $source->suspended ?? 0;
        $record->mnethostid        = $snapshot->mnethostid ?? ($source->mnethostid ?? 0);
        $record->deletedby         = $event->userid ?? 0;
        $record->deletedat         = time();
        $record->deletereason      = '';
        // Safety net: every field available from whichever source we used,
        // in case something wasn't worth its own column but is still
        // needed later. Merge both sources so nothing is lost either way.
        $record->rawdata           = json_encode([
            'snapshot' => $snapshot,
            'live_row_at_delete' => $current,
        ]);

        $DB->insert_record('deleted_users', $record);
    }
}
