<?php
// This file is part of Moodle - http://moodle.org/
//
// Benzaiten LMS — local_userarchive
// Archives the full original record of any user deleted via Moodle's own
// delete_user() (single delete, Bulk User Actions, CLI, or API) into
// mdl_deleted_users, before the username/email get scrambled by core.

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_userarchive';
$plugin->version   = 2026120100;
$plugin->requires  = 2024100700; // Moodle 4.5 line.
$plugin->maturity  = MATURITY_STABLE;
$plugin->release   = '1.0';
