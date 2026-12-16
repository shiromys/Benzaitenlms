<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    // Top-level "Payment Log" tab in Site administration, placed right after
    // Users (same spot local_supportinbox uses for "Support" — both pass
    // 'courses' as the beforesibling, so they land side by side ahead of
    // Courses rather than buried under Local plugins).
    $ADMIN->add('root', new admin_category(
        'local_paymentlog_category',
        get_string('pluginname', 'local_paymentlog')
    ), 'courses');

    $ADMIN->add('local_paymentlog_category', new admin_externalpage(
        'local_paymentlog_view',
        get_string('pluginname', 'local_paymentlog'),
        new moodle_url('/local/paymentlog/index.php'),
        'local/paymentlog:view'
    ));
}
