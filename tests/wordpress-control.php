<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('CCF_GADS_SITE_TOKEN', 'test-control-token-test-control-token-1234567890');
define('CCF_GADS_CLIENT_ID', 'example-customer');
define('CCF_GADS_SITE_ID', 'example-site');
define('CCF_GADS_CONTROL_ENDPOINT', 'https://events.example');

$GLOBALS['ccf_transients'] = [];
$GLOBALS['ccf_meta'] = [
    'rank_math_title' => 'Old SEO title',
    '_yootheme_builder' => '{"type":"layout","children":[]}',
];
$GLOBALS['ccf_post'] = [
    'ID' => 42,
    'post_type' => 'post',
    'post_name' => 'services',
    'post_status' => 'draft',
    'post_title' => 'Old title',
    'post_content' => '<div uk-grid>Old & content \\ path</div>',
    'post_excerpt' => '',
    'post_date' => '2026-09-17 10:00:00',
    'post_date_gmt' => '2026-09-17 08:00:00',
    'post_author' => 7,
    'post_modified_gmt' => '2026-09-17 08:00:00',
];

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code, $message, $data = []) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}

class WP_REST_Response {
    public $data;
    public $status;
    public $headers = [];
    public function header($name, $value) { $this->headers[$name] = $value; }
    public function __construct($data, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
}

class Test_Request implements ArrayAccess {
    private $method;
    private $route;
    private $body;
    private $headers;
    private $query;
    private $params;

    public function __construct($method, $route, $body = '', $headers = [], $query = [], $params = []) {
        $this->method = $method;
        $this->route = $route;
        $this->body = $body;
        $this->headers = $headers;
        $this->query = $query;
        $this->params = $params;
    }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function get_body() { return $this->body; }
    public function get_header($name) { return $this->headers[strtolower($name)] ?? ''; }
    public function get_query_params() { return $this->query; }
    public function get_json_params() { return json_decode($this->body, true); }
    public function get_param($name) { return $this->params[$name] ?? null; }
    public function offsetExists($offset): bool { return array_key_exists($offset, $this->params); }
    public function offsetGet($offset): mixed { return $this->params[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->params[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->params[$offset]); }
}

class Test_WPDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $dbname = 'wordpress_test';
    private $rows = [];
    public $last_error = "";
    public $writes = 0;
    public $receiptReads = 0;
    public function get_charset_collate(): string { return ''; }
    public function insert($table, $data, $formats = []) {
        $this->writes++;
        $this->rows[$data['id']] = $data;
        return 1;
    }
    public function update($table, $data, $where, $data_formats = [], $where_formats = []) {
        $this->writes++;
        $id = (string) ($where['id'] ?? '');
        if (!isset($this->rows[$id])) return false;
        $this->rows[$id] = array_merge($this->rows[$id], $data);
        return 1;
    }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function prepare($query, ...$values) { return array_merge([$query], $values); }
    public function get_var($prepared) {
        $query = is_array($prepared) ? (string) ($prepared[0] ?? '') : (string) $prepared;
        if (strpos($query, 'information_schema.TABLES') !== false) return 125000000;
        if (strpos($query, 'SHOW TABLES LIKE') !== false) return 'wp_actionscheduler_actions';
        if (strpos($query, 'option_name LIKE') !== false) return 18;
        if (strpos($query, 'actionscheduler_actions') !== false && strpos($query, 'COUNT(*)') !== false) return 3;
        return null;
    }
    public function get_row($prepared, $format = null) {
        $query = (string) ($prepared[0] ?? '');
        $value = $prepared[1] ?? null;
        if (strpos($query, 'SHA2(idempotency_key, 256)') !== false) {
            $this->receiptReads++;
            if ($this->last_error !== '') return null;
            if (strpos($query, 'before_json') !== false || strpos($query, 'after_json') !== false || strpos($query, 'SELECT *') !== false) throw new RuntimeException('Receipt SQL must not read snapshots.');
            foreach ($this->rows as $row) {
                // Deliberately model a case-insensitive database collation.
                if (strcasecmp($row['approval_id'], (string) $value) === 0 && hash('sha256', $row['idempotency_key']) === ($prepared[2] ?? null)) return $row;
            }
            return null;
        }
        if (strpos($query, 'idempotency_key') !== false) {
            foreach ($this->rows as $row) {
                if (($row['idempotency_key'] ?? '') === $value) return $row;
            }
            return null;
        }
        return $this->rows[(string) $value] ?? null;
    }
}
$GLOBALS['wpdb'] = new Test_WPDB();

function add_action(...$args): void {}
function add_filter($tag, $callback, $priority = 10, $args = 1): void { $GLOBALS['ccf_filters'][$tag][$priority][] = $callback; }
function remove_filter($tag, $callback, $priority = 10): void { $GLOBALS['ccf_filters'][$tag][$priority] = array_filter($GLOBALS['ccf_filters'][$tag][$priority] ?? [], fn($item) => $item !== $callback); }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function register_rest_route(...$args): void { $GLOBALS['ccf_rest_routes'][$args[0] . $args[1]] = $args[2]; }
function dbDelta($sql): void { $GLOBALS['ccf_schema_writes'] = ($GLOBALS['ccf_schema_writes'] ?? 0) + 1; }
function register_activation_hook(...$args): void {}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); }
function sanitize_key($value): string { return strtolower((string) preg_replace('/[^a-z0-9._-]/i', '', (string) $value)); }
function wp_kses_post($value): string { return (string) $value; }
function wp_json_encode($value): string { return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
function get_transient($key) { return $GLOBALS['ccf_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl): bool { $GLOBALS['ccf_transients'][$key] = $value; return true; }
function get_option($name, $default = false) { return $default; }
function get_plugins(): array {
    return ['example/example.php' => ['Name' => 'Example Plugin', 'Version' => '1.0.0']];
}
function wp_get_theme() {
    return new class {
        public function get($key) { return $key === 'Name' ? 'Example Theme' : ($key === 'Version' ? '2.0.0' : ''); }
        public function get_stylesheet(): string { return 'example'; }
        public function get_template(): string { return 'example'; }
    };
}
function get_post_types($args = [], $output = 'names') {
    return $output === 'objects' ? ['post' => (object) ['name' => 'post', 'label' => 'Posts']] : ['post'];
}
function get_bloginfo($key): string {
    $values = ['version' => '6.9.1', 'name' => 'Example Site', 'language' => 'de-DE'];
    return $values[$key] ?? '';
}
function wp_load_alloptions(): array { return ['small' => 'abc', 'nested' => ['one' => 'two']]; }
function maybe_serialize($value): string { return serialize($value); }
function wp_count_posts($type) { return (object) ['inherit' => $type === 'revision' ? 7 : 0]; }
function _get_cron_array(): array {
    return [1700000000 => ['hook_a' => ['a' => [], 'b' => []]], 1700000100 => ['hook_b' => ['c' => []]]];
}
function wp_using_ext_object_cache(): bool { return true; }
function wp_salt($scheme): string { return 'test-salt-' . $scheme; }
function esc_url_raw($value): string { return (string) $value; }
function wp_parse_url($value, $component = -1) { return parse_url((string) $value, $component); }
function home_url($path = '/'): string { return 'https://customer.example' . $path; }
function wp_timezone(): DateTimeZone { return new DateTimeZone('Europe/Vienna'); }
function wp_timezone_string(): string { return 'Europe/Vienna'; }
function current_datetime(): DateTimeImmutable { return new DateTimeImmutable('2026-09-17 12:00:00', wp_timezone()); }
function get_gmt_from_date($date, $format = 'Y-m-d H:i:s'): string {
    $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $date, wp_timezone());
    return $local->setTimezone(new DateTimeZone('UTC'))->format($format);
}
function get_date_from_gmt($date, $format = 'Y-m-d H:i:s'): string {
    $gmt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $date, new DateTimeZone('UTC'));
    return $gmt->setTimezone(wp_timezone())->format($format);
}
function get_user_by($field, $id) {
    $id = (int) $id;
    if (!in_array($id, [7, 8], true)) return false;
    return (object) ['ID' => $id, 'display_name' => $id === 7 ? 'Old Author' : 'AMBRA Redaktion'];
}
function user_can($user, $capability): bool { return in_array((int) ($user->ID ?? 0), [7, 8], true) && $capability === 'edit_posts'; }
function get_author_posts_url($id): string { return 'https://customer.example/author/' . (int) $id . '/'; }
function get_post($id) {
    if ((int) $id !== 42) return null;
    return (object) $GLOBALS['ccf_post'];
}
function wp_update_post($data, $wp_error = false) {
    if ((int) ($data['ID'] ?? 0) !== 42) return $wp_error ? new WP_Error('missing', 'missing') : 0;
    $postarr = $data;
    // Simulate core unslashing and KSES filtering before wp_insert_post_data.
    $data['post_content'] = str_replace(' uk-grid', '', $data['post_content'] ?? '');
    foreach ($GLOBALS['ccf_filters']['wp_insert_post_data'] ?? [] as $callbacks) foreach ($callbacks as $callback) $data = $callback($data, $postarr);
    $data = wp_unslash($data);
    unset($data['ID']);
    $GLOBALS['ccf_post'] = array_merge($GLOBALS['ccf_post'], $data);
    $GLOBALS['ccf_post']['post_modified_gmt'] = '2026-09-17 10:30:00';
    return 42;
}
function get_post_meta($post_id, $key, $single = false) { return $GLOBALS['ccf_meta'][$key] ?? ''; }
function update_post_meta($post_id, $key, $value) { $GLOBALS['ccf_meta'][$key] = $value; return true; }
function delete_post_meta($post_id, $key) { unset($GLOBALS['ccf_meta'][$key]); return true; }
function get_permalink($post_id): string { return 'https://customer.example/services/'; }
function update_option($name, $value, $autoload = null): bool { return true; }
function wp_generate_uuid4(): string { return '12345678-1234-1234-1234-123456789abc'; }

$GLOBALS['connection_probe_mode'] = 'ok';
$GLOBALS['connection_probe_requests'] = [];
function wp_safe_remote_post($url, $args) {
    $GLOBALS['connection_probe_requests'][] = ['url' => $url, 'args' => $args];
    // Cross-repository integration fixture: connect the REAL plugin status
    // handler to the REAL local Harika events server. No network target except
    // an explicitly supplied loopback port; never use in deployed WordPress.
    $crossrepo_target = $GLOBALS['harika_crossrepo_target'] ?? '';
    if (is_string($crossrepo_target) && $crossrepo_target !== '') {
        if (!preg_match('#^http://127\\.0\\.0\\.1:[0-9]{2,5}$#', $crossrepo_target) ||
            $url !== 'https://events.example/v1/connection-check') {
            throw new RuntimeException('Cross-repo fixture must stay on localhost and the expected route.');
        }
        $mode = (string) ($GLOBALS['connection_probe_mode'] ?? 'ok');
        if ($mode === 'unreachable') return new WP_Error('unreachable', 'Test-only local outage.');
        $headers = $args['headers'];
        $body = json_decode((string) $args['body'], true);
        if (!is_array($body)) throw new RuntimeException('Invalid cross-repo probe body.');
        if ($mode === 'wrong_token') $headers['Authorization'] = 'Bearer wrong-token';
        if ($mode === 'wrong_client') $headers['X-CCF-Client-ID'] = 'wrong-client';
        if ($mode === 'wrong_site') $headers['X-CCF-Site-ID'] = 'wrong-site';
        if ($mode === 'wrong_environment') $body['environment'] = 'staging';
        if ($mode === 'wrong_host') $body['website_host'] = 'wrong.example';
        if ($mode === 'stale') $headers['X-CCF-Timestamp'] = '1';
        $header_lines = [];
        foreach ($headers as $name => $value) $header_lines[] = $name . ': ' . $value;
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $header_lines),
            'content' => json_encode($body, JSON_THROW_ON_ERROR),
            'timeout' => 4,
            'ignore_errors' => true,
        ]]);
        $reply = @file_get_contents($crossrepo_target . '/v1/connection-check', false, $context);
        if ($reply === false) return new WP_Error('unreachable', 'Test-only local outage.');
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/[0-9.]+ ([0-9]{3})#', $line, $match)) $status = (int) $match[1];
        }
        return ['response' => ['code' => $status], 'body' => $reply];
    }
    if ($GLOBALS['connection_probe_mode'] === 'unreachable') return new WP_Error('unreachable', 'Test-only outage.');
    $identity = json_decode($args['body'], true);
    $answer = [
        'status' => 'verified',
        'token_accepted' => true,
        'client_id' => $identity['client_id'],
        'site_id' => $identity['site_id'],
        'environment' => $identity['environment'],
        'website_host' => $identity['website_host'],
        'challenge' => $identity['challenge'],
    ];
    if ($GLOBALS['connection_probe_mode'] === 'wrong_host') $answer['website_host'] = 'wrong.example';
    if ($GLOBALS['connection_probe_mode'] === 'wrong_token') $answer['token_accepted'] = false;
    if ($GLOBALS['connection_probe_mode'] === 'wrong_challenge') $answer['challenge'] = str_repeat('b', 32);
    return ['response' => ['code' => $GLOBALS['connection_probe_mode'] === 'rejected' ? 403 : 200],
        'body' => json_encode($answer, JSON_THROW_ON_ERROR)];
}
function wp_remote_retrieve_response_code($response): int { return (int) ($response['response']['code'] ?? 0); }
function wp_remote_retrieve_body($response): string { return (string) ($response['body'] ?? ''); }

require __DIR__ . '/../wordpress/harika-wordpress-connector.php';

$timestamp = time();
$nonce = 'nonce-control-test-12345';
$body = '';
$unsigned = new Test_Request('GET', '/ccf-sites/v1/status', $body);
$payload = Harika_Control::signature_payload($unsigned, $timestamp, $nonce, $body);
$signature = hash_hmac('sha256', $payload, CCF_GADS_SITE_TOKEN);
$signed = new Test_Request('GET', '/ccf-sites/v1/status', $body, [
    'x-ccf-timestamp' => (string) $timestamp,
    'x-ccf-nonce' => $nonce,
    'x-ccf-signature' => $signature,
]);

if (Harika_Control::authorize($signed) !== true) {
    throw new RuntimeException('Valid signed control request was rejected.');
}
$replay = Harika_Control::authorize($signed);
if (!$replay instanceof WP_Error || $replay->code !== 'ccf_control_replay') {
    throw new RuntimeException('Control nonce replay was not blocked.');
}

$inventory = Harika_Control::inventory();
if (!$inventory instanceof WP_REST_Response || $inventory->status !== 200) {
    throw new RuntimeException('Inventory request failed.');
}
$database = $inventory->data['data']['database'] ?? null;
if (!is_array($database)) throw new RuntimeException('Performance inventory is missing.');
if (($database['size_bytes'] ?? null) !== 125000000) throw new RuntimeException('Database size was not measured.');
if (($database['revisions'] ?? null) !== 7) throw new RuntimeException('Revision count was not measured.');
if (($database['transients'] ?? null) !== 18) throw new RuntimeException('Transient count was not measured.');
if (($database['cron_events'] ?? null) !== 3) throw new RuntimeException('Cron event count was not measured.');
if (($database['action_scheduler_pending'] ?? null) !== 3) throw new RuntimeException('Action Scheduler pending count was not measured.');
if (($database['persistent_object_cache'] ?? null) !== true) throw new RuntimeException('Persistent object cache state was not measured.');
if (!is_int($database['autoloaded_options_size'] ?? null) || $database['autoloaded_options_size'] <= 0) {
    throw new RuntimeException('Autoloaded options size was not measured.');
}

$preview_request = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/preview',
    json_encode([
        'operation' => 'post.update',
        'target' => ['post_id' => 42],
        'changes' => ['post_title' => 'New title'],
    ], JSON_THROW_ON_ERROR)
);
$preview = Harika_Control::preview($preview_request);
if (!$preview instanceof WP_REST_Response || $preview->status !== 200) {
    throw new RuntimeException('Post change preview failed.');
}
$plan = $preview->data['data']['preview'] ?? null;
if (!is_array($plan) || ($plan['diff']['post_title']['before'] ?? '') !== 'Old title' || ($plan['diff']['post_title']['after'] ?? '') !== 'New title') {
    throw new RuntimeException('Post change preview produced an invalid diff.');
}

$schedule_request = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/preview',
    json_encode([
        'operation' => 'post.update',
        'target' => ['post_id' => 42],
        'changes' => [
            'post_status' => 'future',
            'post_date' => '2026-09-21 08:00:00',
            'post_author' => 8,
        ],
    ], JSON_THROW_ON_ERROR)
);
$schedule_preview = Harika_Control::preview($schedule_request);
if (!$schedule_preview instanceof WP_REST_Response || $schedule_preview->status !== 200) {
    throw new RuntimeException('Scheduled publishing preview failed.');
}
$schedule_plan = $schedule_preview->data['data']['preview'] ?? null;
if (($schedule_plan['diff']['post_status']['after'] ?? '') !== 'future') {
    throw new RuntimeException('Scheduled status was not accepted.');
}
if (($schedule_plan['diff']['post_date']['after'] ?? '') !== '2026-09-21 08:00:00' || ($schedule_plan['diff']['post_date_gmt']['after'] ?? '') !== '2026-09-21 06:00:00') {
    throw new RuntimeException('Scheduled date timezone conversion failed.');
}
if (($schedule_plan['diff']['post_author']['after'] ?? 0) !== 8) {
    throw new RuntimeException('Author change preview failed.');
}

$apply_request = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/apply',
    json_encode([
        'approval_id' => 'approval-schedule-1',
        'idempotency_key' => 'schedule-apply-1',
        'expected_before_checksum' => $schedule_plan['before_checksum'],
        'operation' => 'post.update',
        'target' => ['post_id' => 42],
        'changes' => [
            'post_status' => 'future',
            'post_date' => '2026-09-21 08:00:00',
            'post_author' => 8,
        ],
    ], JSON_THROW_ON_ERROR)
);
$applied = Harika_Control::apply($apply_request);
if (!$applied instanceof WP_REST_Response || $applied->status !== 201) {
    throw new RuntimeException('Scheduled publishing apply failed.');
}
if (($GLOBALS['ccf_post']['post_status'] ?? '') !== 'future' || ($GLOBALS['ccf_post']['post_author'] ?? 0) !== 8 || ($GLOBALS['ccf_post']['post_date_gmt'] ?? '') !== '2026-09-21 06:00:00') {
    throw new RuntimeException('Scheduled publishing was not applied and verified.');
}
$change_id = $applied->data['data']['change']['id'] ?? '';
if (!is_string($change_id) || strpos($change_id, 'change_') !== 0) {
    throw new RuntimeException('Apply did not return a change ID.');
}

Harika_Control::register_routes();
$receipt_route = $GLOBALS['ccf_rest_routes']['ccf-sites/v1/changes/receipt'] ?? null;
if (($receipt_route['methods'] ?? '') !== 'GET' || ($receipt_route['permission_callback'] ?? null) !== [Harika_Control::class, 'authorize']) throw new RuntimeException('Receipt must use signed GET.');
$receipt_read = static function (string $approval, string $keyHash, bool $sign = true) {
    $query = ['approval_id' => $approval, 'operation_key_hash' => $keyHash];
    $request = new Test_Request('GET', '/ccf-sites/v1/changes/receipt', '', [], $query);
    $timestamp = time(); $nonce = bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', Harika_Control::signature_payload($request, $timestamp, $nonce, ''), CCF_GADS_SITE_TOKEN);
    $signed = new Test_Request('GET', '/ccf-sites/v1/changes/receipt', '', [
        'x-ccf-timestamp' => (string) $timestamp, 'x-ccf-nonce' => $nonce, 'x-ccf-signature' => $sign ? $sig : str_repeat('0',64),
    ], $query);
    $auth = Harika_Control::authorize($signed);
    return $auth === true ? Harika_Control::receipt($signed) : $auth;
};
$key_hash = hash('sha256', 'schedule-apply-1');
$direct_change = $applied->data['data']['change'];
if (($direct_change['operation_key_hash'] ?? '') !== $key_hash ||
    array_key_exists('idempotency_key', $direct_change) ||
    ($applied->data['data']['replayed'] ?? null) !== false) {
    throw new RuntimeException('Direct apply did not return exact minimal key provenance.');
}
$replay = Harika_Control::apply($apply_request);
if (!$replay instanceof WP_REST_Response || ($replay->data['data']['replayed'] ?? null) !== true ||
    ($replay->data['data']['change'] ?? null) !== $direct_change) {
    throw new RuntimeException('Repeated apply did not return the original direct receipt.');
}

$post_before_receipt = $GLOBALS['ccf_post'];
$meta_before_receipt = $GLOBALS['ccf_meta'];
$writes_before_receipt = $GLOBALS['wpdb']->writes;
$schema_before_receipt = $GLOBALS['ccf_schema_writes'] ?? 0;
$reads_before_receipt = $GLOBALS['wpdb']->receiptReads;
$unsigned_receipt = $receipt_read('approval-schedule-1', $key_hash, false);
if (!$unsigned_receipt instanceof WP_Error || $unsigned_receipt->code !== 'ccf_control_unauthorized' || $GLOBALS['wpdb']->receiptReads !== $reads_before_receipt) throw new RuntimeException('Unsigned receipt accessed the ledger.');
$receipt = $receipt_read('approval-schedule-1', $key_hash);
$exact_receipt = [
    'id' => $change_id, 'approval_id' => 'approval-schedule-1', 'operation_key_hash' => $key_hash,
    'operation' => 'post.update', 'target' => ['post_id' => 42],
    'before_checksum' => $schedule_plan['before_checksum'], 'after_checksum' => $schedule_plan['after_checksum'], 'status' => 'applied',
];
if (!$receipt instanceof WP_REST_Response || $receipt->status !== 200 || $receipt->data['data'] !== ['receipt' => $exact_receipt] ||
    ($receipt->headers['Cache-Control'] ?? '') !== 'private, no-store') throw new RuntimeException('Minimal verified receipt did not match the recorded change.');
foreach ([
    ['approval-schedule-2', $key_hash, 404], ['Approval-schedule-1', $key_hash, 404],
    ['approval-schedule-1', str_repeat('f',64), 404], ['approval-schedule-1', 'invalid', 400],
] as [$approval, $hash, $status]) {
    $unavailable = $receipt_read($approval, $hash);
    if (!$unavailable instanceof WP_Error || ($unavailable->data['status'] ?? 0) !== $status) throw new RuntimeException('Mismatched receipt was not refused.');
}
$GLOBALS['wpdb']->last_error = 'synthetic read unavailable';
$unavailable = $receipt_read('approval-schedule-1', $key_hash);
$GLOBALS['wpdb']->last_error = '';
if (!$unavailable instanceof WP_Error || ($unavailable->data['status'] ?? 0) !== 503) throw new RuntimeException('Receipt storage error was not inconclusive.');
if ($GLOBALS['ccf_post'] !== $post_before_receipt || $GLOBALS['ccf_meta'] !== $meta_before_receipt ||
    $GLOBALS['wpdb']->writes !== $writes_before_receipt || ($GLOBALS['ccf_schema_writes'] ?? 0) !== $schema_before_receipt) throw new RuntimeException('Receipt lookup mutated WordPress content, ledger or schema.');

$rollback_request = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/rollback',
    json_encode(['change_id' => $change_id], JSON_THROW_ON_ERROR)
);
$rolled_back = Harika_Control::rollback($rollback_request);
if (!$rolled_back instanceof WP_REST_Response || ($GLOBALS['ccf_post']['post_status'] ?? '') !== 'draft' || ($GLOBALS['ccf_post']['post_author'] ?? 0) !== 7) {
    throw new RuntimeException('Scheduled publishing rollback failed.');
}

$after_rollback = $receipt_read('approval-schedule-1', $key_hash);
if (!$after_rollback instanceof WP_REST_Response || ($after_rollback->data['data']['receipt']['status'] ?? '') !== 'rolled-back') throw new RuntimeException('Receipt incorrectly reported the rolled back change as applied.');

$drift_preview = Harika_Control::preview($schedule_request);
$drift_plan = $drift_preview->data['data']['preview'] ?? null;
$GLOBALS['ccf_post']['post_title'] = 'Drifted title';
$drift_apply = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/apply',
    json_encode([
        'approval_id' => 'approval-drift-01',
        'idempotency_key' => 'schedule-drift-01',
        'expected_before_checksum' => $drift_plan['before_checksum'],
        'operation' => 'post.update',
        'target' => ['post_id' => 42],
        'changes' => ['post_status' => 'future', 'post_date' => '2026-09-21 08:00:00'],
    ], JSON_THROW_ON_ERROR)
);
$drift_result = Harika_Control::apply($drift_apply);
if (!$drift_result instanceof WP_Error || $drift_result->code !== 'ccf_change_drift') {
    throw new RuntimeException('Drift protection did not block stale scheduled publishing.');
}

$invalid_author = Harika_Control::preview(new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/preview',
    json_encode(['operation' => 'post.update', 'target' => ['post_id' => 42], 'changes' => ['post_author' => 999]], JSON_THROW_ON_ERROR)
));
if (!$invalid_author instanceof WP_Error || $invalid_author->code !== 'ccf_change_invalid') {
    throw new RuntimeException('Invalid author was not rejected.');
}

$seo_request = new Test_Request(
    'POST',
    '/ccf-sites/v1/changes/preview',
    json_encode([
        'operation' => 'seo.update',
        'target' => ['post_id' => 42],
        'changes' => ['rank_math_title' => 'New SEO title'],
    ], JSON_THROW_ON_ERROR)
);
$seo = Harika_Control::preview($seo_request);
if (($seo->data['data']['preview']['diff']['rank_math_title']['after'] ?? '') !== 'New SEO title') {
    throw new RuntimeException('Rank Math preview failed.');
}

if ($GLOBALS['ccf_post']['post_content'] !== '<div uk-grid>Old & content \\ path</div>') throw new RuntimeException('Existing HTML or backslashes were altered.');
if (!empty($GLOBALS['ccf_filters']['wp_insert_post_data'][PHP_INT_MAX])) throw new RuntimeException('Snapshot filter leaked beyond the write.');


$connection = Harika_Status_Overlay::connection();
if (!$connection instanceof WP_REST_Response || $connection->status !== 200) {
    throw new RuntimeException('Signed reverse connection check did not return an envelope.');
}
$connection_data = $connection->data;
if (($connection_data['data']['status'] ?? '') !== 'verified' ||
    ($connection_data['data']['token_accepted'] ?? false) !== true ||
    ($connection_data['site']['website_host'] ?? '') !== 'customer.example') {
    throw new RuntimeException('Valid reverse connection was not verified.');
}
$probe = $GLOBALS['connection_probe_requests'][0] ?? null;
if (($probe['url'] ?? '') !== 'https://events.example/v1/connection-check' ||
    ($probe['args']['redirection'] ?? -1) !== 0 ||
    ($probe['args']['headers']['Authorization'] ?? '') !== 'Bearer ' . CCF_GADS_SITE_TOKEN ||
    strpos(json_encode($connection_data), CCF_GADS_SITE_TOKEN) !== false) {
    throw new RuntimeException('Reverse connection probe leaked the token or used unexpected transport.');
}
foreach (['wrong_host', 'wrong_token', 'wrong_challenge', 'rejected', 'unreachable'] as $probe_mode) {
    $GLOBALS['connection_probe_mode'] = $probe_mode;
    $negative = Harika_Status_Overlay::connection();
    if (($negative->data['data']['status'] ?? '') !== 'not_verified' ||
        ($negative->data['data']['token_accepted'] ?? true) !== false ||
        strpos(json_encode($negative->data), CCF_GADS_SITE_TOKEN) !== false) {
        throw new RuntimeException('Reverse probe must fail closed and redact the token: ' . $probe_mode);
    }
}

echo "WordPress control signature, scheduling, author, apply/verify, rollback, drift and SEO previews passed.\n";
