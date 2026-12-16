<?php  // Moodle configuration file
unset($CFG);
global $CFG;
$CFG = new stdClass();

// Database configuration
$CFG->dbtype    = 'mysqli';
$CFG->dblibrary = 'native';
$CFG->dbhost    = '${MYSQLHOST}';
$CFG->dbname    = '${MYSQLDATABASE}';
$CFG->dbuser    = '${MYSQLUSER}';
$CFG->dbpass    = '${MYSQLPASSWORD}';
$CFG->prefix    = 'mdl_';
$CFG->dboptions = array(
    // Found 2026-12-16: persistent connections (dbpersist=1) get silently
    // dropped by Railway's managed MySQL after a period of idle time. A
    // PHP-FPM worker that picks up a request after a gap (any infrequent
    // request — a webhook, a cron job hitting a worker that's been idle)
    // reuses the dead connection and the first query on it fails with a
    // generic "Error reading from database" (dml_read_exception). Frequent
    // interactive page loads rarely hit this because the connection never
    // sits idle long enough to be dropped — that's why only the sporadic
    // Stripe webhook calls were failing while every other page worked.
    // Disabling persistence makes PHP-FPM open a fresh connection per
    // request instead of risking a stale one. Slightly more connection
    // overhead per request, but reliable regardless of traffic gaps.
    'dbpersist'   => 0,
    'dbport'      => '${MYSQLPORT}',
    'dbsocket'    => '',
    'dbcollation' => 'utf8mb4_unicode_ci',
);

// Site URL — MOODLE_WWWROOT_HOST is set explicitly per Railway service
// (see Dockerfile init.sh); it falls back to Railway's own per-service
// RAILWAY_PUBLIC_DOMAIN, and then to the production domain, so staging
// and production never again resolve to the same wwwroot.
$CFG->wwwroot      = 'https://${MOODLE_WWWROOT_HOST}';

// SSL & proxy settings
$CFG->sslproxy     = true;

// Cookie settings
$CFG->cookiesecure = true;
$CFG->cookiehttponly = true;

// Use ?file= query string instead of /file/path URLs
$CFG->slasharguments = false;

// File storage
$CFG->dataroot     = '/moodledata';
$CFG->directorypermissions = 02777;
$CFG->admin        = 'admin';

require_once(__DIR__ . '/lib/setup.php');