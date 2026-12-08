<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_supportinbox', get_string('pluginname', 'local_supportinbox'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_configtext(
        'local_supportinbox/resend_api_key', 'Resend API key',
        'Same key used by contact-relay.php.', '', PARAM_RAW_TRIMMED
    ));

    $settings->add(new admin_setting_configtext(
        'local_supportinbox/from_email', 'From email',
        'Must be Resend-verified, e.g. info@benzaitenlms.com', '', PARAM_EMAIL
    ));

    // Nexus v3 section 7: "Build the since and until filters so the period
    // can be set without a code change, and return at most the last 12
    // months." get_user_activity() reads this and clamps it to 12 anyway,
    // so a bad value here can't accidentally over-share.
    $settings->add(new admin_setting_configtext(
        'local_supportinbox/activity_retention_months', 'Activity history retention (months)',
        'How far back GET /users/{id}/activity will look. Clamped to a maximum of 12 regardless of this value.',
        '12', PARAM_INT
    ));

        // Top-level "Support" tab in Site administration, placed right after Users
    // (so it sits next to Users/Courses/Grades/... instead of being buried
    // under Local plugins).
    $ADMIN->add('root', new admin_category(
        'local_supportinbox_category',
        get_string('pluginname', 'local_supportinbox')
    ), 'courses');

    $ADMIN->add('local_supportinbox_category', new admin_externalpage(
        'local_supportinbox_view',
        get_string('pluginname', 'local_supportinbox'),
        new moodle_url('/local/supportinbox/index.php'),
        'local/supportinbox:manage'
    ));

    // "Support API keys" page: where an admin generates/revokes the scoped
    // bearer key an external caller such as the Application Nexus uses
    // against /support/v1. Gated on its own capability (local/supportinbox:
    // managekeys), not :manage, since minting a key is a higher-trust action
    // than reading and replying to tickets.
    $ADMIN->add('local_supportinbox_category', new admin_externalpage(
        'local_supportinbox_keys',
        get_string('apikeys', 'local_supportinbox'),
        new moodle_url('/local/supportinbox/keys.php'),
        'local/supportinbox:managekeys'
    ));
}