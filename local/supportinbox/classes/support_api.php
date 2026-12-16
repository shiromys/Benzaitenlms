<?php
namespace local_supportinbox;

defined('MOODLE_INTERNAL') || die();

/**
 * Router + handlers for the /support/v1 Support API.
 *
 * Status mapping note: the ticket table's internal `status` column keeps
 * its original values (new, replied, resolved, closed) for backwards
 * compatibility with index.php/reply.php/resolve.php. This class is the
 * single place that translates those to/from the Nexus spec's enum
 * (open, pending, resolved, closed) - see map_status_out()/map_status_in().
 *
 * Scope note (Nexus spec v3, section 2): a key can hold any combination of
 * support, billing:read, activity:read. require_scope() is called at the
 * top of each route group in dispatch() and returns a 403 before the
 * handler runs if the authenticated key isn't scoped for it.
 *
 * Ticket.user_id note: local_supportinbox_messages (the ticket table) has
 * no Moodle userid column - tickets come from an open contact form and are
 * keyed by email, not by account. ticket_to_nexus() resolves that email to
 * the matching {user}.id (via resolve_user_id()) so Ticket.user_id lines up
 * with the same id space GET /users/{id} expects - that's the id the Nexus
 * carries over when it follows a ticket to the raiser's profile. When the
 * email doesn't match any Moodle account (a raiser with no account), there
 * is no such id, so the email is kept as a fallback identifier and
 * GET /users/{id} correctly 404s for it.
 */
class support_api {

    /** @var \stdClass the authenticated api key record for this request */
    protected static $apikey;

    /** @var string X-Nexus-Agent header value, for logging/attribution */
    protected static $agent;

    /** @var array<string,string> email => resolved user_id, cached per request */
    protected static $emailidcache = [];

    const RATE_LIMIT_PER_MINUTE = 60;
    const MAX_PAGE_SIZE = 100;
    const DEFAULT_PAGE_SIZE = 50;
    const ATTACHMENT_LINK_TTL = 900; // 15 minutes, per spec section 7.

    public static function handle_request(): void {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = trim((string)($_SERVER['PATH_INFO'] ?? ''), '/');
        $segments = $path === '' ? [] : explode('/', $path);

        // /health is the one route that doesn't require a key, so monitoring
        // can hit it without provisioning a credential.
        if ($method === 'GET' && ($segments === [] || $segments === ['health'])) {
            self::respond(200, [
                'status' => 'ok',
                'time' => self::iso8601(time()),
                'capabilities' => self::capabilities(),
            ]);
            return;
        }

        self::authenticate();
        self::enforce_rate_limit();

        $idempotencykey = self::header('Idempotency-Key');
        $cached = null;
        if (in_array($method, ['POST', 'PATCH'], true) && $idempotencykey) {
            $cached = self::check_idempotency($idempotencykey, $method, $path);
            if ($cached !== null) {
                self::log_call($method, $path, (int)$cached->statuscode);
                self::respond((int)$cached->statuscode, json_decode($cached->responsebody, true), false);
                return;
            }
        }

        [$status, $body] = self::dispatch($method, $segments);

        if (in_array($method, ['POST', 'PATCH'], true) && $idempotencykey) {
            self::store_idempotency($idempotencykey, $method, $path, $status, $body);
        }

        self::log_call($method, $path, $status);
        self::respond($status, $body);
    }

    /**
     * Nexus spec section 7: "each app logs every call made with the Nexus
     * key, including the X-Nexus-Agent value, so actions can be traced to
     * a person." Only reached once authenticate() has succeeded, so
     * self::$apikey/self::$agent are always set here - an invalid key never
     * gets this far (authenticate() responds and exits first), so a bad
     * key attempt isn't logged here; the only place that's currently
     * visible at all is PHP's own error/access logs.
     */
    protected static function log_call(string $method, string $path, int $statuscode): void {
        global $DB;
        $DB->insert_record('local_supportinbox_auditlog', (object)[
            'apikeyid' => self::$apikey->id,
            'agent' => self::$agent,
            'method' => $method,
            'path' => '/' . $path,
            'statuscode' => $statuscode,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            'timecreated' => time(),
        ]);
    }

    // ------------------------------------------------------------------
    // Routing
    // ------------------------------------------------------------------

    protected static function dispatch(string $method, array $segments): array {
        $root = $segments[0] ?? '';

        // Unscoped (any valid key may call these): the app describing
        // itself, and a simple operational-state check.
        if ($root === 'manifest' && count($segments) === 1 && $method === 'GET') {
            return self::manifest();
        }
        if ($root === 'status' && count($segments) === 1 && $method === 'GET') {
            return self::status();
        }

        if ($root === 'tickets') {
            if (($err = self::require_scope('support')) !== null) {
                return $err;
            }
            if (count($segments) === 1 && $method === 'GET') {
                return self::list_tickets();
            }
            if (count($segments) === 2 && $method === 'GET') {
                return self::get_ticket((int)$segments[1]);
            }
            if (count($segments) === 2 && $method === 'PATCH') {
                return self::patch_ticket((int)$segments[1]);
            }
            if (count($segments) === 3 && $segments[2] === 'messages' && $method === 'POST') {
                return self::post_message((int)$segments[1]);
            }
        }

        if ($root === 'users') {
            // billing:read and activity:read are their own scopes, checked
            // before the shared 'support' check below.
            if (count($segments) === 3 && $segments[2] === 'activity' && $method === 'GET') {
                if (($err = self::require_scope('activity:read')) !== null) {
                    return $err;
                }
                return self::get_user_activity((int)$segments[1]);
            }
            if (count($segments) === 3 && $segments[2] === 'billing' && $method === 'GET') {
                if (($err = self::require_scope('billing:read')) !== null) {
                    return $err;
                }
                return self::get_user_billing((int)$segments[1]);
            }
            if (count($segments) === 4 && $segments[2] === 'billing' && $segments[3] === 'events' && $method === 'GET') {
                if (($err = self::require_scope('billing:read')) !== null) {
                    return $err;
                }
                return self::get_user_billing_events((int)$segments[1]);
            }

            if (($err = self::require_scope('support')) !== null) {
                return $err;
            }
            if (count($segments) === 1 && $method === 'GET') {
                return self::list_users();
            }
            if (count($segments) === 2 && $method === 'GET') {
                return self::get_user((int)$segments[1]);
            }
            if (count($segments) === 3 && $segments[2] === 'tickets' && $method === 'GET') {
                return self::get_user_tickets((int)$segments[1]);
            }
            if (count($segments) === 3 && $segments[2] === 'sections' && $method === 'GET') {
                return self::get_user_sections((int)$segments[1]);
            }
            if (count($segments) === 3 && $segments[2] === 'actions' && $method === 'POST') {
                return self::post_user_action((int)$segments[1]);
            }
        }

        return [404, ['error' => ['code' => 'not_found', 'message' => 'No such endpoint.']]];
    }

    /**
     * @return array|null a 403 response if the current key lacks $scope, else null
     */
    protected static function require_scope(string $scope): ?array {
        if (!api_key_manager::has_scope(self::$apikey, $scope)) {
            return [403, ['error' => [
                'code' => 'forbidden_scope',
                'message' => "This key is not scoped for '{$scope}'.",
            ]]];
        }
        return null;
    }
        // ------------------------------------------------------------------
    // Auth, rate limiting, idempotency
    // ------------------------------------------------------------------

    protected static function authenticate(): void {
        $auth = self::header('Authorization');
        if (!$auth || stripos($auth, 'Bearer ') !== 0) {
            self::respond(401, ['error' => ['code' => 'unauthorized', 'message' => 'Missing or malformed Authorization header. Expected: Bearer <key>.']]);
        }
        $rawkey = trim(substr($auth, 7));
        $callerip = $_SERVER['REMOTE_ADDR'] ?? null;

        $record = api_key_manager::verify($rawkey, $callerip);
        if (!$record) {
            self::respond(401, ['error' => ['code' => 'unauthorized', 'message' => 'Invalid, revoked, or IP-blocked API key.']]);
        }

        self::$apikey = $record;
        self::$agent = self::header('X-Nexus-Agent') ?: 'unknown';
    }

    protected static function enforce_rate_limit(): void {
        global $DB;
        $windowstart = intdiv(time(), 60) * 60;

        // MySQL-specific upsert: this site's db driver is mysqli (see
        // config.php), and the unique index on (apikeyid, windowstart) makes
        // this atomic across concurrent requests.
        $DB->execute(
            "INSERT INTO {local_supportinbox_ratelimit} (apikeyid, windowstart, requestcount)
             VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE requestcount = requestcount + 1",
            [self::$apikey->id, $windowstart]
        );

        $count = $DB->get_field('local_supportinbox_ratelimit', 'requestcount',
            ['apikeyid' => self::$apikey->id, 'windowstart' => $windowstart]);

        if ($count > self::RATE_LIMIT_PER_MINUTE) {
            header('Retry-After: ' . (60 - (time() - $windowstart)));
            self::respond(429, ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests. Retry after the window resets.']]);
        }
    }

    protected static function check_idempotency(string $key, string $method, string $path): ?\stdClass {
        global $DB;
        $requesthash = self::request_hash($method, $path);
        $record = $DB->get_record('local_supportinbox_idempotency', [
            'apikeyid' => self::$apikey->id,
            'idempotencykey' => $key,
        ]);
        if (!$record) {
            return null;
        }
        // Same idempotency key reused for a materially different request:
        // don't silently replay the wrong cached response.
        if ($record->requesthash !== $requesthash) {
            self::respond(409, ['error' => ['code' => 'idempotency_conflict', 'message' => 'Idempotency-Key was already used for a different request.']]);
        }
        return $record;
    }

    protected static function store_idempotency(string $key, string $method, string $path, int $status, array $body): void {
        global $DB;
        $DB->insert_record('local_supportinbox_idempotency', (object)[
            'apikeyid' => self::$apikey->id,
            'idempotencykey' => $key,
            'requesthash' => self::request_hash($method, $path),
            'statuscode' => $status,
            'responsebody' => json_encode($body),
            'timecreated' => time(),
        ]);
    }

    protected static function request_hash(string $method, string $path): string {
        return hash('sha256', $method . ' ' . $path . ' ' . self::raw_body());
    }

    // ------------------------------------------------------------------
    // Tickets
    // ------------------------------------------------------------------

    protected static function list_tickets(): array {
        global $DB;

        $limit = min(self::MAX_PAGE_SIZE, max(1, (int)(self::query('limit') ?: self::DEFAULT_PAGE_SIZE)));
        $cursor = self::query('cursor');
        $status = self::query('status');
        $assignee = self::query('assignee');
        $updatedsince = self::query('updated_since');
        $q = self::query('q');

        $where = [];
        $params = [];

        if ($cursor !== null && $cursor !== '') {
            $where[] = 'id < ?';
            $params[] = (int)$cursor;
        }
        if ($status) {
            $internal = self::map_status_in($status);
            $where[] = 'status = ?';
            $params[] = $internal;
        }
        if ($assignee) {
            $where[] = 'assignee = ?';
            $params[] = $assignee;
        }
        if ($updatedsince) {
            $ts = strtotime($updatedsince);
            if ($ts !== false) {
                $where[] = 'timemodified >= ?';
                $params[] = $ts;
            }
        }
        if ($q) {
            $where[] = '(' . $DB->sql_like('subject', '?', false) . ' OR ' . $DB->sql_like('message', '?', false) . ' OR ' . $DB->sql_like('email', '?', false) . ')';
            $like = '%' . $DB->sql_like_escape($q) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = "SELECT * FROM {local_supportinbox_messages}";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC';

        $rows = $DB->get_records_sql($sql, $params, 0, $limit + 1);
        $rows = array_values($rows);

        $hasmore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $items = array_map([self::class, 'ticket_to_nexus'], $rows);
        $result = ['items' => $items];
        if ($hasmore) {
            $result['next_cursor'] = (string)end($rows)->id;
        }
        return [200, $result];
    }
        protected static function get_ticket(int $id): array {
        global $DB;
        $ticket = $DB->get_record('local_supportinbox_messages', ['id' => $id]);
        if (!$ticket) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'Ticket not found.']]];
        }
        $out = self::ticket_to_nexus($ticket);
        $out['messages'] = self::thread_to_nexus($id);
        return [200, $out];
    }

    protected static function patch_ticket(int $id): array {
        global $DB;
        $ticket = $DB->get_record('local_supportinbox_messages', ['id' => $id]);
        if (!$ticket) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'Ticket not found.']]];
        }

        $input = self::json_body();
        if ($input === null) {
            return [400, ['error' => ['code' => 'bad_request', 'message' => 'Body must be valid JSON.']]];
        }

        $changed = false;

        if (array_key_exists('status', $input)) {
            $internal = self::map_status_in((string)$input['status']);
            if ($internal === null) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'status must be one of open, pending, resolved, closed.']]];
            }
            $ticket->status = $internal;
            if ($internal === 'resolved') {
                $ticket->timeresolved = time();
            }
            $changed = true;
        }

        if (array_key_exists('priority', $input)) {
            if (!in_array($input['priority'], ['low', 'normal', 'high', 'urgent'], true)) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'priority must be one of low, normal, high, urgent.']]];
            }
            $ticket->priority = $input['priority'];
            $changed = true;
        }

        if (array_key_exists('assignee', $input)) {
            $ticket->assignee = $input['assignee'] === null ? null : (string)$input['assignee'];
            $changed = true;
        }

        if (!$changed) {
            return [400, ['error' => ['code' => 'bad_request', 'message' => 'Provide at least one of status, priority, assignee.']]];
        }

        $ticket->timemodified = time();
        $DB->update_record('local_supportinbox_messages', $ticket);

        webhook_sender::enqueue('ticket.updated', (string)$ticket->id, self::ticket_to_nexus($ticket));

        return [200, self::ticket_to_nexus($ticket)];
    }

    protected static function post_message(int $ticketid): array {
        global $DB;
        $ticket = $DB->get_record('local_supportinbox_messages', ['id' => $ticketid]);
        if (!$ticket) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'Ticket not found.']]];
        }

        $input = self::json_body();
        if ($input === null || empty($input['body_text'])) {
            return [400, ['error' => ['code' => 'bad_request', 'message' => 'body_text is required.']]];
        }
        $type = $input['type'] ?? 'reply';
        if (!in_array($type, ['reply', 'note'], true)) {
            return [400, ['error' => ['code' => 'bad_request', 'message' => 'type must be reply or note.']]];
        }

        $message = (object)[
            'ticketid' => $ticketid,
            'type' => $type,
            'author' => self::$agent,
            'body_text' => $input['body_text'],
            'body_html' => $input['body_html'] ?? null,
            'timecreated' => time(),
        ];
        $message->id = $DB->insert_record('local_supportinbox_thread', $message);

        $ticket->timemodified = time();

        if ($type === 'reply') {
            $sent = self::send_reply_email($ticket, $input['body_text'], $input['body_html'] ?? null);
            if (!$sent) {
                return [502, ['error' => ['code' => 'upstream_email_failed', 'message' => 'Message was recorded but the email to the user could not be sent. Check the server log.']]];
            }
            if ($ticket->status === 'new') {
                $ticket->status = 'replied';
            }
            $ticket->timereplied = time();
            $ticket->reply_body = $input['body_text']; // backwards compatibility with index.php's old column.
        }

        $DB->update_record('local_supportinbox_messages', $ticket);

        webhook_sender::enqueue('message.created', (string)$message->id, self::message_to_nexus($message));
        webhook_sender::enqueue('ticket.updated', (string)$ticket->id, self::ticket_to_nexus($ticket));

        return [201, self::message_to_nexus($message)];
    }

    protected static function send_reply_email(\stdClass $ticket, string $text, ?string $html): bool {
        $apikey = get_config('local_supportinbox', 'resend_api_key');
        $from = get_config('local_supportinbox', 'from_email') ?: 'info@benzaitenlms.com';
        if (empty($apikey)) {
            error_log('local_supportinbox support_api: resend_api_key is not configured; cannot send reply.');
            return false;
        }

        $payload = [
            'from' => "Support <{$from}>",
            'to' => [$ticket->email],
            'subject' => 'Re: ' . ($ticket->subject ?: 'your support request'),
            'text' => $text,
        ];
        if ($html) {
            $payload['html'] = $html;
        }

        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apikey,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 10,
        ]);
        $response = curl_exec($ch);
        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlerror = curl_error($ch);
        curl_close($ch);

        if ($curlerror || $httpcode < 200 || $httpcode >= 300) {
            error_log('local_supportinbox support_api: Resend send failed - ' . ($curlerror ?: "HTTP {$httpcode}: {$response}"));
            return false;
        }
        return true;
    }
        // ------------------------------------------------------------------
    // Users
    // ------------------------------------------------------------------

    protected static function list_users(): array {
        global $DB;

        $limit = min(self::MAX_PAGE_SIZE, max(1, (int)(self::query('limit') ?: self::DEFAULT_PAGE_SIZE)));
        $cursor = self::query('cursor');
        $email = self::query('email');
        $q = self::query('q');

        $where = ['deleted = 0'];
        $params = [];

        if ($cursor !== null && $cursor !== '') {
            $where[] = 'id < ?';
            $params[] = (int)$cursor;
        }
        if ($email) {
            $where[] = 'email = ?';
            $params[] = $email;
        } else if ($q) {
            $where[] = '(' . $DB->sql_like('email', '?', false) . ' OR ' . $DB->sql_like('firstname', '?', false) . ' OR ' . $DB->sql_like('lastname', '?', false) . ')';
            $like = '%' . $DB->sql_like_escape($q) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = "SELECT * FROM {user} WHERE " . implode(' AND ', $where) . " ORDER BY id DESC";
        $rows = $DB->get_records_sql($sql, $params, 0, $limit + 1);
        $rows = array_values($rows);

        $hasmore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $result = ['items' => array_map([self::class, 'user_to_nexus'], $rows)];
        if ($hasmore) {
            $result['next_cursor'] = (string)end($rows)->id;
        }
        return [200, $result];
    }

    protected static function get_user(int $id): array {
        global $DB;
        $user = $DB->get_record('user', ['id' => $id, 'deleted' => 0]);
        if (!$user) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }
        return [200, self::user_to_nexus($user)];
    }

    protected static function get_user_tickets(int $id): array {
        global $DB;
        $user = $DB->get_record('user', ['id' => $id, 'deleted' => 0]);
        if (!$user) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $limit = min(self::MAX_PAGE_SIZE, max(1, (int)(self::query('limit') ?: self::DEFAULT_PAGE_SIZE)));
        $cursor = self::query('cursor');

        // Tickets have no userid column (see class docblock) - matched by
        // email, which is the best available link between the two tables.
        $where = ['email = ?'];
        $params = [$user->email];
        if ($cursor !== null && $cursor !== '') {
            $where[] = 'id < ?';
            $params[] = (int)$cursor;
        }
        $sql = "SELECT * FROM {local_supportinbox_messages} WHERE " . implode(' AND ', $where) . " ORDER BY id DESC";
        $rows = $DB->get_records_sql($sql, $params, 0, $limit + 1);
        $rows = array_values($rows);

        $hasmore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $result = ['items' => array_map([self::class, 'ticket_to_nexus'], $rows)];
        if ($hasmore) {
            $result['next_cursor'] = (string)end($rows)->id;
        }
        return [200, $result];
    }

    protected static function post_user_action(int $id): array {
        global $DB, $CFG;
        $user = $DB->get_record('user', ['id' => $id, 'deleted' => 0]);
        if (!$user) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $input = self::json_body();
        $action = $input['action'] ?? null;

        if ($action === 'resend_verification') {
            if (!empty($user->confirmed)) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'User is already confirmed.']]];
            }
            require_once($CFG->dirroot . '/login/lib.php');
            send_confirmation_email($user);
            return [200, ['status' => 'sent']];
        }

        if ($action === 'send_password_reset') {
            if (!empty($user->suspended)) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'User account is suspended.']]];
            }
            if (!is_enabled_auth($user->auth)) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'This user\'s authentication method is disabled.']]];
            }
            $authplugin = get_auth_plugin($user->auth);
            if (!$authplugin->can_reset_password()) {
                return [400, ['error' => ['code' => 'bad_request', 'message' => 'This user\'s authentication method does not support password resets (e.g. an external/SSO login).']]];
            }

            // Moodle's own core reset flow - the same function
            // login/forgot_password.php itself calls - not a guessed
            // function name. It creates the secret-token reset record and
            // sends the email using the site's standard reset template.
            require_once($CFG->dirroot . '/login/lib.php');
            $sendmsg = reset_password_and_mail($user);
            if ($sendmsg !== true) {
                return [502, ['error' => ['code' => 'upstream_email_failed', 'message' => 'Could not send the password reset email. Check the server log.']]];
            }

            return [200, ['status' => 'sent']];
        }

        return [400, ['error' => ['code' => 'bad_request', 'message' => 'action must be one of: resend_verification, send_password_reset.']]];
    }
        // ------------------------------------------------------------------
    // Activity (Nexus v3 section 3/4/7) - sourced from Moodle's own
    // standard log store, mapped to a small, curated, safe event list.
    // ------------------------------------------------------------------

    protected static function get_user_activity(int $userid): array {
        global $DB;

        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $limit = min(self::MAX_PAGE_SIZE, max(1, (int)(self::query('limit') ?: self::DEFAULT_PAGE_SIZE)));
        $cursor = self::query('cursor');
        $type = self::query('type');
        $since = self::query('since');
        $until = self::query('until');

        // Section 7: "return at most the last 12 months" - and make the
        // window itself configurable without a code change.
        $retentionmonths = min(12, max(1, (int)(get_config('local_supportinbox', 'activity_retention_months') ?: 12)));
        $floor = time() - ($retentionmonths * 30 * 86400);

        $fromts = $floor;
        if ($since) {
            $ts = strtotime($since);
            if ($ts !== false && $ts > $fromts) {
                $fromts = $ts;
            }
        }
        $untilts = $until ? strtotime($until) : null;

        // Curated event -> (spec type, safe plain-English summary). Only
        // these event types are ever surfaced; everything else Moodle logs
        // is left out rather than dumped raw, per section 7's "no private
        // content" rule and section 4's "agree the list of event types" /
        // "so every click is not recorded as an event". Page-by-page quiz
        // navigation, dashboard views and category views are deliberately
        // excluded as noise; quiz submission, certificate issuance and
        // course completion are included as genuine "key actions" (section
        // 4's own phrase) support staff actually ask about. Approved with
        // the Nexus team.
        $safe = [
            '\core\event\user_loggedin'          => ['type' => 'sign_in',        'summary' => 'Signed in', 'outcome' => 'success'],
            '\core\event\user_login_failed'      => ['type' => 'sign_in_failed', 'summary' => 'Failed sign-in attempt', 'outcome' => 'failed'],
            '\core\event\user_created'           => ['type' => 'signup',         'summary' => 'Account created', 'outcome' => 'success'],
            '\core\event\course_viewed'          => ['type' => 'action',         'summary' => 'Viewed a course', 'outcome' => 'success'],
            '\core\event\course_completed'       => ['type' => 'action',         'summary' => 'Completed a course', 'outcome' => 'success'],
            '\mod_quiz\event\attempt_submitted'  => ['type' => 'action',         'summary' => 'Submitted a quiz attempt', 'outcome' => 'success'],
            '\mod_customcert\event\issue_created' => ['type' => 'action',        'summary' => 'Issued a certificate', 'outcome' => 'success'],
            '\core\event\user_enrolment_created' => ['type' => 'action',         'summary' => 'Enrolled in a course', 'outcome' => 'success'],
        ];

        $eventnames = array_keys($safe);
        if ($type) {
            $eventnames = array_keys(array_filter($safe, function ($meta) use ($type) {
                return $meta['type'] === $type;
            }));
            if (empty($eventnames)) {
                return [200, ['items' => []]];
            }
        }

        list($insql, $inparams) = $DB->get_in_or_equal($eventnames, SQL_PARAMS_NAMED, 'ev');

        $sql = "SELECT id, eventname, timecreated, objectid, courseid
                  FROM {logstore_standard_log}
                 WHERE userid = :userid AND timecreated >= :floor AND eventname {$insql}";
        $params = array_merge(['userid' => $userid, 'floor' => $fromts], $inparams);

        if ($untilts) {
            $sql .= " AND timecreated <= :until";
            $params['until'] = $untilts;
        }
        if ($cursor !== null && $cursor !== '') {
            $sql .= " AND id < :cursor";
            $params['cursor'] = (int)$cursor;
        }
        $sql .= " ORDER BY id DESC";

        $rows = $DB->get_records_sql($sql, $params, 0, $limit + 1);
        $rows = array_values($rows);
        $hasmore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $items = [];
        foreach ($rows as $row) {
            $meta = $safe[$row->eventname];
            $summary = $meta['summary'];
            $area = null;

            // Certificate issuance: name the course and include the actual
            // certificate number (customcert_issues.code - the same
            // verification code printed on the certificate itself, so this
            // isn't exposing anything the student can't already see), so
            // support doesn't have to open the app just to read this back.
            if ($row->eventname === '\mod_customcert\event\issue_created'
                    && $DB->get_manager()->table_exists('customcert_issues')) {
                $issue = $DB->get_record_sql(
                    "SELECT ci.code, c.fullname AS coursename
                       FROM {customcert_issues} ci
                       JOIN {customcert} cc ON cc.id = ci.customcertid
                       JOIN {course} c ON c.id = cc.course
                      WHERE ci.id = ?",
                    [$row->objectid]
                );
                if ($issue) {
                    $summary = 'Issued a certificate (certificate #' . $issue->code . ')';
                    $area = $issue->coursename;
                }
            }

            $items[] = [
                'id' => 'log_' . $row->id,
                'type' => $meta['type'],
                'occurred_at' => self::iso8601($row->timecreated),
                'summary' => $summary,
                'area' => $area,
                'outcome' => $meta['outcome'],
                'device' => null,
                'country' => null,
            ];
        }

        $result = ['items' => $items];
        if ($hasmore) {
            $result['next_cursor'] = (string)end($rows)->id;
        }
        return [200, $result];
    }

    // ------------------------------------------------------------------
    // Billing (Nexus v4 sections 3/4/7).
    //
    // This site has no subscription plans - every payment is a one-off
    // course purchase. Both local_quickbuy (the "buy now" email checkout)
    // and the ordinary course enrol page ultimately go through the same
    // place: Moodle's own core {payments} table, with itemid pointing at
    // the course's Fee enrolment instance ({enrol}), which points at
    // {course}. This is the exact join local_paymentlog's admin report
    // already uses in production, just filtered down to one user instead
    // of listing every payment on the site. Deliberately NOT filtered by
    // p.component, so a purchase is counted here regardless of which flow
    // took it (quickbuy's own service_provider or enrol_fee's native one).
    //
    // v4's billing shapes are built around subscription apps (plan,
    // renewal date, amount due...). Rather than inventing fake
    // subscription data, every required field below is mapped onto its
    // own "doesn't apply" value where the spec offers one (plan_status:
    // none, billing_period: one_time/none, amount_due: always 0.00 since
    // nothing is ever owed after a one-off purchase). Nothing here is a
    // guess dressed up as real billing data - see README for the full
    // explanation. The original per-course breakdown (totals,
    // courses_purchased, purchase_count, last_payment_at) is kept as
    // additional fields alongside the required ones; the spec allows
    // extra fields, just not renaming or dropping the required ones.
    //
    // Moodle's core {payments} table only ever gets a row once a payment
    // has actually succeeded - there is no failed-attempt or refund
    // tracking anywhere in this stack today. So every billing event here
    // is honestly reported as payment_succeeded/paid; the other v4 event
    // types (payment_failed, refunded, plan_changed,
    // subscription_cancelled) simply never occur yet. Worth telling the
    // Nexus team this directly rather than fabricating failure data.
    // ------------------------------------------------------------------

    protected static function get_user_billing(int $userid): array {
        global $DB, $CFG;

        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $sql = "SELECT p.id, p.amount, p.currency, p.gateway, p.timecreated, c.fullname AS coursename,
                       ue.status AS enrolstatus, ue.timeend AS enroltimeend
                  FROM {payments} p
             LEFT JOIN {enrol} e ON e.id = p.itemid
             LEFT JOIN {course} c ON c.id = e.courseid
             LEFT JOIN {user_enrolments} ue ON ue.enrolid = e.id AND ue.userid = p.userid
                 WHERE p.userid = :userid
              ORDER BY p.timecreated DESC";
        $rows = $DB->get_records_sql($sql, ['userid' => $userid]);

        // Group totals by currency rather than summing across currencies,
        // in case this user has ever paid in more than one (site default
        // plus a one-off change, a refund reissued differently, etc.).
        $totals = [];
        $purchases = [];
        $items = [];
        $lastpaymentat = null;
        foreach ($rows as $row) {
            $cur = $row->currency ?: 'USD';
            if (!isset($totals[$cur])) {
                $totals[$cur] = ['currency' => $cur, 'total_spent' => 0.0, 'purchase_count' => 0];
            }
            $totals[$cur]['total_spent'] += (float)$row->amount;
            $totals[$cur]['purchase_count']++;

            $purchases[] = [
                'course' => $row->coursename !== null ? $row->coursename : null,
                'amount' => (float)$row->amount,
                'currency' => $cur,
                'purchased_at' => self::iso8601($row->timecreated),
            ];

            // ue.status: 0 = ENROL_USER_ACTIVE, 1 = ENROL_USER_SUSPENDED. No
            // enrolment row at all (null) means the enrolment itself is gone
            // (e.g. the enrol method was deleted) - treat that the same as
            // expired, since access can no longer be confirmed. There's no
            // "refunded"/"pending"/"past_due" signal anywhere in core
            // {payments}, so those statuses are never produced here.
            if ($row->enrolstatus === null || (int)$row->enrolstatus === 1) {
                $itemstatus = 'expired';
            } elseif ($row->enroltimeend && (int)$row->enroltimeend < time()) {
                $itemstatus = 'expired';
            } else {
                $itemstatus = 'active';
            }
            $items[] = [
                'name' => $row->coursename !== null ? $row->coursename : '(deleted course)',
                'type' => 'course',
                'status' => $itemstatus,
                'price' => (string)number_format((float)$row->amount, 2, '.', ''),
                'currency' => $cur,
                'period' => 'one_time',
                'purchased_at' => self::iso8601($row->timecreated),
                'expires_at' => $row->enroltimeend ? self::iso8601($row->enroltimeend) : null,
            ];

            if ($lastpaymentat === null || $row->timecreated > $lastpaymentat) {
                $lastpaymentat = $row->timecreated;
            }
        }

        $haspurchases = count($rows) > 0;
        $mostrecent = $haspurchases ? reset($rows) : null;
        $billingcurrency = $mostrecent ? ($mostrecent->currency ?: 'USD') : 'USD';

        // Only gateway ever seen on this site is Stripe, which is always
        // a card payment; mapped generically in case another gateway is
        // ever added.
        $methodtype = 'none';
        if ($mostrecent) {
            $methodtype = ($mostrecent->gateway === 'stripe') ? 'card' : 'other';
        }

        return [200, [
            // --- Required by Nexus v4 section 4 ---
            'user_id' => (string)$userid,
            'plan' => 'n/a',
            'plan_status' => 'none',
            'billing_period' => $haspurchases ? 'one_time' : 'none',
            'next_renewal_at' => null,
            'current_period_end' => null,
            'amount_due' => '0.00',
            'currency' => $billingcurrency,
            'payment_method_type' => $methodtype,
            'billing_admin_url' => $CFG->wwwroot . '/local/paymentlog/index.php',
            // --- New in Nexus v4.1 addendum section 3 (required for us,
            // since every purchase here is per-course, not a plan) ---
            'items' => $items,
            'last_payment_at' => $lastpaymentat !== null ? self::iso8601($lastpaymentat) : null,
            'total_paid' => (string)number_format($totals[$billingcurrency]['total_spent'] ?? 0.0, 2, '.', ''),
            // --- Extra fields (not part of the standard shape) ---
            'totals' => array_values($totals),
            'purchase_count' => count($rows),
            'courses_purchased' => $purchases,
        ]];
    }

    protected static function get_user_billing_events(int $userid): array {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $limit = min(self::MAX_PAGE_SIZE, max(1, (int)(self::query('limit') ?: self::DEFAULT_PAGE_SIZE)));
        $cursor = self::query('cursor');

        // Completed payments: core {payments}, same as before. Ids are left
        // exactly as they were (plain numeric strings) so existing cursors
        // from before the merge below still work.
        $paysql = "SELECT p.id, p.amount, p.currency, p.gateway, p.component, p.timecreated,
                          c.fullname AS coursename
                     FROM {payments} p
                LEFT JOIN {enrol} e ON e.id = p.itemid
                LEFT JOIN {course} c ON c.id = e.courseid
                    WHERE p.userid = :userid
                 ORDER BY p.timecreated DESC";
        $payrows = $DB->get_records_sql($paysql, ['userid' => $userid]);

        $items = [];
        foreach ($payrows as $row) {
            $coursename = $row->coursename !== null ? $row->coursename : null;
            $items[] = [
                'sortkey' => (int)$row->timecreated,
                'row' => [
                    'id' => (string)$row->id,
                    // --- Required by Nexus v4 section 4 ---
                    'type' => 'payment_succeeded',
                    'occurred_at' => self::iso8601($row->timecreated),
                    'amount' => (string)number_format((float)$row->amount, 2, '.', ''),
                    'currency' => $row->currency,
                    'status' => 'paid',
                    'invoice_number' => null,
                    'description' => $coursename !== null ? ($coursename . ' course purchase') : 'Course purchase',
                    'failure_reason' => null,
                    // --- New in Nexus v4.1 addendum section 4 ---
                    'item_name' => $coursename,
                    'item_type' => 'course',
                    'payment_method_type' => ($row->gateway === 'stripe') ? 'card' : 'other',
                    'document_number' => null,
                    // Honest 'not_applicable': nothing in this stack (Moodle
                    // core payments, local_quickbuy) sends a receipt or invoice
                    // email, so there's no real send status to report.
                    'receipt_status' => 'not_applicable',
                    'receipt_sent_at' => null,
                    'invoice_sent_at' => null,
                    'sent_to' => null,
                    // --- Extra fields (not part of the standard shape) ---
                    'course' => $coursename,
                    'gateway' => $row->gateway,
                    'source' => $row->component,
                ],
            ];
        }

        // Failed payment attempts: local_paymentlog_events (a separate
        // plugin's own table, fed directly by a Stripe webhook - core
        // {payments} never gets a row for a failed attempt at all). That
        // table has no userid column, only email, so it's matched the same
        // way guest billing already is. Required by Nexus spec v4 section 4
        // ("payment_succeeded, payment_failed, refunded") and v4.1 addendum
        // ("Use payment_succeeded, payment_failed and refunded for
        // payments"), not a new/custom event type needing Nexus pre-approval.
        // Guarded with table_exists() since local_paymentlog_events ships
        // from a different plugin and may not be upgraded everywhere yet.
        if ($user->email && $DB->get_manager()->table_exists('local_paymentlog_events')) {
            $failedrows = $DB->get_records_sql(
                "SELECT id, amount, currency, failurereason, timecreated
                   FROM {local_paymentlog_events}
                  WHERE status = 'failed' AND email = :email
               ORDER BY timecreated DESC",
                ['email' => $user->email]
            );
            foreach ($failedrows as $row) {
                $items[] = [
                    'sortkey' => (int)$row->timecreated,
                    'row' => [
                        // 'fail_' prefix: local_paymentlog_events has its own
                        // id space, distinct from {payments}.id - this keeps
                        // the two from ever colliding once merged.
                        'id' => 'fail_' . $row->id,
                        'type' => 'payment_failed',
                        'occurred_at' => self::iso8601($row->timecreated),
                        'amount' => $row->amount !== null
                            ? (string)number_format((float)$row->amount, 2, '.', '')
                            : null,
                        'currency' => $row->currency,
                        'status' => 'failed',
                        'invoice_number' => null,
                        'description' => 'Payment attempt failed',
                        'failure_reason' => $row->failurereason,
                        'item_name' => null,
                        'item_type' => 'course',
                        'payment_method_type' => 'card',
                        'document_number' => null,
                        'receipt_status' => 'not_applicable',
                        'receipt_sent_at' => null,
                        'invoice_sent_at' => null,
                        'sent_to' => null,
                        'course' => null,
                        'gateway' => 'stripe',
                        'source' => 'local_paymentlog',
                    ],
                ];
            }
        }

        // Merge both sources, newest first.
        usort($items, function ($a, $b) {
            return $b['sortkey'] <=> $a['sortkey'];
        });

        // Cursor is an opaque id from a previous page's last item - skip
        // everything up to and including it in the merged, sorted list. If
        // it's not found (stale/unknown), fall back to the first page
        // rather than silently returning nothing.
        if ($cursor !== null && $cursor !== '') {
            $skipping = true;
            $filtered = [];
            foreach ($items as $entry) {
                if ($skipping) {
                    if ($entry['row']['id'] === $cursor) {
                        $skipping = false;
                    }
                    continue;
                }
                $filtered[] = $entry;
            }
            if (!$skipping) {
                $items = $filtered;
            }
        }

        $hasmore = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $rows = array_map(function ($entry) {
            return $entry['row'];
        }, $items);

        $result = ['items' => $rows];
        if ($hasmore && !empty($rows)) {
            $result['next_cursor'] = end($rows)['id'];
        }
        return [200, $result];
    }

    // ------------------------------------------------------------------
    // Sections (Nexus v3 section 9) - Benzaiten's own per-user data,
    // described in the standard table/summary/timeline/metrics layout.
    // ------------------------------------------------------------------

    protected static function get_user_sections(int $userid): array {
        global $DB;

        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            return [404, ['error' => ['code' => 'not_found', 'message' => 'User not found.']]];
        }

        $courses = enrol_get_users_courses($userid, true, ['id', 'fullname']);

        $enrolmentrows = [];
        $progressrows = [];
        foreach ($courses as $course) {
            $enroldate = $DB->get_field_sql(
                "SELECT MIN(ue.timestart)
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE ue.userid = ? AND e.courseid = ? AND ue.timestart > 0",
                [$userid, $course->id]
            );

            $enrolmentrows[] = [
                'course' => $course->fullname,
                'access' => 'enrolled',
                'started' => $enroldate ? self::iso8601($enroldate) : null,
            ];

            $percent = null;
            if (class_exists('\core_completion\progress')) {
                $percent = \core_completion\progress::get_course_progress_percentage($course, $userid);
            }

            // Nexus v4-spec example: Progress table needs last_activity too,
            // not just percent_complete - see {user_lastaccess}.
            $lastaccess = $DB->get_field('user_lastaccess', 'timeaccess', [
                'userid' => $userid,
                'courseid' => $course->id,
            ]);

            $progressrows[] = [
                'course' => $course->fullname,
                'percent_complete' => $percent !== null ? round($percent) . '%' : 'n/a',
                'last_activity' => $lastaccess ? self::iso8601($lastaccess) : null,
            ];
        }

        // New: Quiz results section, per the spec's own worked example
        // (quiz / score / date / result).
        $quizrows = [];
        $quizattempts = $DB->get_records_sql(
            "SELECT qg.id, qg.quiz, qg.grade, qg.timemodified,
                    q.name AS quizname, q.grade AS maxgrade, q.course AS courseid,
                    c.fullname AS coursename,
                    gi.id AS gradeitemid, gi.gradepass,
                    gg.finalgrade
               FROM {quiz_grades} qg
               JOIN {quiz} q ON q.id = qg.quiz
               JOIN {course} c ON c.id = q.course
          LEFT JOIN {grade_items} gi ON gi.itemmodule = 'quiz'
                                     AND gi.iteminstance = q.id
                                     AND gi.courseid = q.course
          LEFT JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.userid = qg.userid
              WHERE qg.userid = ?
           ORDER BY qg.timemodified DESC",
            [$userid]
        );
        foreach ($quizattempts as $qa) {
            $result = 'n/a';
            $status = 'info';
            if ($qa->gradeitemid !== null && $qa->gradepass > 0 && $qa->finalgrade !== null) {
                if ((float)$qa->finalgrade >= (float)$qa->gradepass) {
                    $result = 'pass';
                    $status = 'ok';
                } else {
                    $result = 'fail';
                    $status = 'error';
                }
            }
            $quizrows[] = [
                'quiz' => $qa->quizname . ' (' . $qa->coursename . ')',
                'score' => round($qa->grade) . '/' . round($qa->maxgrade),
                'date' => self::iso8601($qa->timemodified),
                'result' => $result,
                'status' => $status,
            ];
        }

        return [200, ['sections' => [
            [
                'id' => 'enrollments',
                'title' => 'Course access and enrollments',
                'layout' => 'table',
                'admin_url' => null,
                'data' => [
                    'columns' => [
                        ['key' => 'course', 'label' => 'Course'],
                        ['key' => 'access', 'label' => 'Access'],
                        ['key' => 'started', 'label' => 'Started'],
                    ],
                    'rows' => $enrolmentrows,
                ],
            ],
            [
                'id' => 'progress',
                'title' => 'Progress',
                'layout' => 'table',
                'admin_url' => null,
                'data' => [
                    'columns' => [
                        ['key' => 'course', 'label' => 'Course'],
                        ['key' => 'percent_complete', 'label' => 'Percent complete'],
                        ['key' => 'last_activity', 'label' => 'Last activity'],
                    ],
                    'rows' => $progressrows,
                ],
            ],
            [
                'id' => 'quizresults',
                'title' => 'Quiz results',
                'layout' => 'table',
                'admin_url' => null,
                'data' => [
                    'columns' => [
                        ['key' => 'quiz', 'label' => 'Quiz'],
                        ['key' => 'score', 'label' => 'Score'],
                        ['key' => 'date', 'label' => 'Date'],
                        ['key' => 'result', 'label' => 'Result'],
                    ],
                    'rows' => $quizrows,
                ],
            ],
        ]]];
    }
        // ------------------------------------------------------------------
    // Manifest, status, capabilities (Nexus v3 sections 3 and 9)
    // ------------------------------------------------------------------

    protected static function capabilities(): array {
        return [
            'billing' => true,  // per-course payments via core {payments} - see get_user_billing()
            'activity' => true,
            'sections' => true,
            'actions' => true,   // resend_verification and send_password_reset, see post_user_action()
        ];
    }

    protected static function manifest(): array {
        global $CFG;
        return [200, [
            'app_name' => 'Benzaiten LMS',
            'user_label' => 'student',
            'spec_version' => '4',
            'capabilities' => self::capabilities(),
            'sections' => [
                ['id' => 'enrollments', 'title' => 'Course access and enrollments', 'layout' => 'table'],
                ['id' => 'progress', 'title' => 'Progress', 'layout' => 'table'],
                ['id' => 'quizresults', 'title' => 'Quiz results', 'layout' => 'table'],
            ],
            'ticket_categories' => [],
            'admin_url' => $CFG->wwwroot . '/admin/',
            'status_page_url' => null,
        ]];
    }

    protected static function status(): array {
        // No outage-detection system exists yet; always reporting
        // operational is honest only as far as "nothing is currently
        // monitoring for degraded/outage states". Worth revisiting once
        // there's a real signal (uptime check, error-rate alert, etc).
        return [200, [
            'state' => 'operational',
            'message' => '',
            'updated_at' => self::iso8601(time()),
        ]];
    }

    // ------------------------------------------------------------------
    // Shape mappers
    // ------------------------------------------------------------------

    /**
     * Resolve a ticket's raiser email to the matching Moodle {user}.id, so
     * Ticket.user_id is in the same id space as GET /users/{id} - without
     * this, the Nexus's "follow a ticket to its user" step always 404s,
     * because (int)"jane@example.com" casts to 0 in dispatch()'s route
     * handling. Falls back to the email itself when no account matches
     * (e.g. a ticket raised by someone with no account); GET /users/{id}
     * then correctly 404s for that case, since there's no real user record.
     * Cached per request since one page of tickets often repeats emails.
     */
    protected static function resolve_user_id(string $email): string {
        if (array_key_exists($email, self::$emailidcache)) {
            return self::$emailidcache[$email];
        }
        global $DB;
        $userid = $DB->get_field('user', 'id', ['email' => $email, 'deleted' => 0]);
        return self::$emailidcache[$email] = $userid ? (string)$userid : $email;
    }

    protected static function ticket_to_nexus(\stdClass $ticket): array {
        return [
            'id' => (string)$ticket->id,
            'subject' => $ticket->subject ?: '(no subject)',
            'status' => self::map_status_out($ticket->status),
            'priority' => $ticket->priority ?: 'normal',
            'channel' => self::map_channel_out($ticket->source),
            'user_id' => self::resolve_user_id($ticket->email),
            'user_email' => $ticket->email,
            'assignee' => $ticket->assignee ?: null,
            'created_at' => self::iso8601($ticket->timecreated),
            'updated_at' => self::iso8601($ticket->timemodified),
            'last_message_preview' => mb_substr(strip_tags((string)$ticket->message), 0, 200),
        ];
    }

    protected static function thread_to_nexus(int $ticketid): array {
        global $DB;
        $rows = $DB->get_records('local_supportinbox_thread', ['ticketid' => $ticketid], 'timecreated ASC');
        return array_values(array_map(function ($row) {
            return self::message_to_nexus($row);
        }, $rows));
    }

    protected static function message_to_nexus(\stdClass $message): array {
        return [
            'id' => (string)$message->id,
            'ticket_id' => (string)$message->ticketid,
            'type' => $message->type,
            'author' => $message->author,
            'body_text' => $message->body_text,
            'body_html' => $message->body_html,
            'attachments' => [],
            'created_at' => self::iso8601($message->timecreated),
        ];
    }

    protected static function user_to_nexus(\stdClass $user): array {
        global $CFG;

        // Nexus v4.2 addendum: local_quickbuy auto-creates a real {user} row
        // at the moment someone buys without an account, with the literal
        // placeholder firstname/lastname 'New'/'Learner' - the exact same
        // check local_quickbuy itself uses internally to know an account is
        // still pending setup. Once they finish setup, those fields get
        // overwritten with their real name on this same user id, so there's
        // no id change to track - previous_ids is never needed here.
        $isguest = strtolower(trim($user->firstname)) === 'new'
                && strtolower(trim($user->lastname)) === 'learner';

        return [
            'id' => (string)$user->id,
            'name' => fullname($user),
            'email' => $user->email,
            // This site has no subscription tiers - every purchase is a
            // one-off course payment, not a "plan". Left as 'n/a' per an
            // explicit decision (see GET /users/{id}/billing for the real
            // per-course payment data instead).
            'plan' => 'n/a',
            'account_status' => !empty($user->suspended) ? 'suspended' : 'active',
            'created_at' => self::iso8601($user->timecreated),
            'last_active_at' => $user->lastaccess ? self::iso8601($user->lastaccess) : null,
            'admin_url' => $CFG->wwwroot . '/user/editadvanced.php?id=' . $user->id . '&course=1',
            'email_verified' => (bool)$user->confirmed,
            // --- New in Nexus v4.2 addendum ---
            'account_type' => $isguest ? 'guest' : 'registered',
            'is_guest' => $isguest,
        ];
    }

    protected static function map_status_out(string $internal): string {
        static $map = ['new' => 'open', 'replied' => 'pending', 'resolved' => 'resolved', 'closed' => 'closed'];
        return $map[$internal] ?? 'open';
    }

    protected static function map_status_in(string $external): ?string {
        static $map = ['open' => 'new', 'pending' => 'replied', 'resolved' => 'resolved', 'closed' => 'closed'];
        return $map[$external] ?? null;
    }

    protected static function map_channel_out(string $internal): string {
        static $map = ['contact_form' => 'form', 'direct_mail' => 'email', 'api' => 'in_app'];
        return $map[$internal] ?? 'form';
    }

    // ------------------------------------------------------------------
    // Request/response helpers
    // ------------------------------------------------------------------

    protected static function header(string $name): ?string {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $_SERVER[$key] ?? null;
    }

    protected static function query(string $name): ?string {
        return isset($_GET[$name]) ? (string)$_GET[$name] : null;
    }

    protected static function raw_body(): string {
        static $body = null;
        if ($body === null) {
            $body = file_get_contents('php://input') ?: '';
        }
        return $body;
    }

    protected static function json_body(): ?array {
        $raw = self::raw_body();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    protected static function respond(int $status, array $body, bool $exit = true): void {
        http_response_code($status);
        echo json_encode($body);
        if ($exit) {
            exit;
        }
    }

    protected static function iso8601(int $timestamp): string {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}