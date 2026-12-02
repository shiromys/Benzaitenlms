<?php
// This file is part of Moodle - http://moodle.org/

namespace local_userarchive\privacy;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy provider.
 *
 * Deliberately a null_provider: this plugin's entire purpose is to retain a
 * permanent record of users AFTER they are deleted, for admin lookup during
 * manual account recreation. Wiring it into the normal export/delete privacy
 * API would undermine the feature (a "right to erasure" request processed
 * here would erase the very record this plugin exists to keep).
 *
 * If this site is subject to GDPR or similar, treat mdl_deleted_users as
 * data under its own retention policy, decided deliberately (e.g. "N months
 * after deletion, purge rows older than that"), not through core's generic
 * privacy tooling. That purge, if wanted, should be a separate, explicit
 * decision — not bundled into this plugin by default.
 */
class provider implements \core_privacy\local\metadata\null_provider {
    public static function get_reason(): string {
        return 'privacy:metadata';
    }
}
