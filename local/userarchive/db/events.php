<?php
// Registers the observer that archives a user's data the moment Moodle
// deletes them, regardless of which admin screen / API / CLI call did it.

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\user_deleted',
        'callback'  => '\local_userarchive\observer::user_deleted',
    ],
];
