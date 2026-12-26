<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/wordpress-pairing-runtime.php';

$assertions = 0;
function expect($condition, string $message): void {
    global $assertions;
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
}
expect(in_array([Harika_Admin_Assistant::class, 'render'], $GLOBALS['pairing_hooks']['all_admin_notices'] ?? [], true), 'Render within the admin content before footer scripts');
expect(!in_array([Harika_Admin_Assistant::class, 'render'], $GLOBALS['pairing_hooks']['admin_footer-edit.php'] ?? [], true), 'Do not render after the assistant script has already executed');

function code($result): string { return is_wp_error($result) ? $result->get_error_code() : ''; }
class Assistant_Request extends Pairing_Request {
    private $body;
    public function __construct(array $body = [], array $headers = ['X-WP-Nonce' => 'nonce-ok']) {
        parent::__construct($headers);
        $this->body = json_encode((object) $body);
    }
    public function get_body() { return $this->body; }
    public function get_json_params() { return json_decode($this->body, true); }
}
function wp_get_session_token(): string { return $GLOBALS['assistant_cookie_token']; }
function wp_validate_auth_cookie($cookie = '', $scheme = '') {
    if ($scheme !== 'logged_in') throw new RuntimeException('Wrong cookie scheme');
    return $GLOBALS['assistant_valid_cookie'] ? $GLOBALS['pairing_user'] : false;
}
function wp_verify_nonce($nonce, $action) { return $action === 'wp_rest' && $nonce === 'nonce-ok' ? 1 : false; }
function wp_create_nonce($action): string { return $action === 'wp_rest' ? 'nonce-ok' : 'different-nonce'; }
function get_current_blog_id(): int { return $GLOBALS['assistant_blog']; }
function get_post_type_object($type) { return $type === 'post' ? (object) ['cap' => (object) ['create_posts' => $GLOBALS['assistant_create_cap']]] : null; }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function assistant_unslash($value) { return is_array($value) ? array_map('assistant_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function wp_insert_post($postarr, $error = false) {
    $GLOBALS['assistant_insert_calls']++;
    $data = assistant_unslash($postarr);
    $id = 100 + $GLOBALS['assistant_insert_calls'];
    $data['ID'] = $id;
    if ($GLOBALS['assistant_insert_mode'] === 'change-author') $data['post_author'] = 8;
    if ($GLOBALS['assistant_insert_mode'] === 'change-status') $data['post_status'] = 'publish';
    $GLOBALS['assistant_posts'][$id] = (object) $data;
    if ($GLOBALS['assistant_insert_mode'] !== 'crash-before-meta') {
        $GLOBALS['assistant_post_meta'][$id] = $data['meta_input'];
    }
    if (in_array($GLOBALS['assistant_insert_mode'], ['crash-before-meta', 'crash-after-meta'], true)) {
        throw new RuntimeException('Worker interrupted after database write');
    }
    return $id;
}
function get_post($id) { return $GLOBALS['assistant_posts'][(int) $id] ?? null; }
function get_posts($args): array {
    $result = [];
    foreach ($GLOBALS['assistant_posts'] as $id => $post) {
        if ((int) $post->post_author === (int) $args['author'] &&
            ($GLOBALS['assistant_post_meta'][$id][$args['meta_key']] ?? null) === $args['meta_value']) $result[] = $post;
    }
    return array_slice($result, 0, $args['numberposts']);
}
function get_edit_post_link($id, $context = ''): string { return admin_url('post.php?post=' . (int) $id . '&action=edit'); }
function get_current_screen() { return $GLOBALS['assistant_screen']; }
function is_network_admin(): bool { return $GLOBALS['assistant_network']; }
function wp_enqueue_style(...$args): void { $GLOBALS['assistant_styles'][] = $args; }
function wp_enqueue_script(...$args): void { $GLOBALS['assistant_scripts'][] = $args; }
function plugins_url($path, $file): string { return 'https://customer.example/wp-content/plugins/connector/' . $path; }
function rest_url($path): string { return 'https://customer.example/wp-json/' . $path; }
function esc_url($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }

function fresh_assistant(): void {
    $GLOBALS['pairing_options'] = [];
    $GLOBALS['pairing_transients'] = [];
    $GLOBALS['pairing_user'] = 7;
    $GLOBALS['pairing_origin'] = 'https://customer.example';
    $GLOBALS['assistant_cookie_token'] = 'valid-wordpress-login-session-a';
    $GLOBALS['assistant_valid_cookie'] = true;
    $GLOBALS['assistant_blog'] = 1;
    $GLOBALS['assistant_capabilities'] = [
        7 => ['edit_posts' => true, 'manage_options' => true],
        8 => ['edit_posts' => true],
    ];
    $GLOBALS['assistant_create_cap'] = 'edit_posts';
    $GLOBALS['assistant_screen'] = (object) ['id' => 'edit-post', 'post_type' => 'post'];
    $GLOBALS['assistant_network'] = false;
    $GLOBALS['assistant_scripts'] = [];
    $GLOBALS['assistant_styles'] = [];
    $GLOBALS['assistant_posts'] = [];
    $GLOBALS['assistant_post_meta'] = [];
    $GLOBALS['assistant_insert_calls'] = 0;
    $GLOBALS['assistant_insert_mode'] = '';
    $GLOBALS['assistant_remote_mode'] = '';
    $GLOBALS['assistant_remote_calls'] = [];
    $GLOBALS['assistant_prepared_request'] = null;
    $GLOBALS['assistant_request'] = null;
    $GLOBALS['assistant_history_has_earlier'] = false;
    $GLOBALS['assistant_proposal'] = [
        'proposal_id' => 'proposal-12345678', 'revision' => 1,
        'title' => 'Sonne & [Ruhe] 50% \\ Zuhause',
        'content' => "Erste Zeile <script>alert('x')</script>\nNächste Zeile\n\n[gallery] 50% \\ Natur",
        'excerpt' => '<b>Einfach & klar</b>',
        'state' => 'proposed', 'operation_id' => null, 'post_id' => null,
    ];
    $binding = [
        'id' => str_repeat('a', 32), 'token' => 'hwp_' . str_repeat('a', 32) . '.' . str_repeat('b', 43),
        'client_id' => 'Client-A', 'site_id' => 'Site-A', 'origin' => 'https://customer.example',
        'environment' => 'production', 'control_endpoint' => 'https://control.example',
        'organization' => 'Example', 'website' => 'Customer',
    ];
    update_option('ccf_gads_settings', ['environment' => 'production']);
    update_option('harika_pairing_managed_v1', true);
    update_option('harika_pairing_private_v1', Harika_Connector::protect_pairing(json_encode(['active' => $binding])));
    $GLOBALS['pairing_transport'] = static function ($url, $args) {
        expect(strpos($url, 'https://app.getharika.com/api/wordpress-assistant/') === 0, 'Only fixed assistant origin/path');
        expect($args['redirection'] === 0 && $args['limit_response_size'] === 524288, 'Bounded transport without redirects');
        $action = basename($url);
        $input = json_decode($args['body'], true);
        $GLOBALS['assistant_remote_calls'][] = ['action' => $action, 'input' => $input, 'authorization' => $args['headers']['Authorization']];
        if ($GLOBALS['assistant_remote_mode'] === 'offline') return new WP_Error('offline', 'Simulated transport failure');
        if ($GLOBALS['assistant_remote_mode'] === 'forbidden') return ['status' => 403, 'body' => json_encode(['error' => ['code' => 'assistant_forbidden']])];
        if ($GLOBALS['assistant_remote_mode'] === 'revoked') return ['status' => 401, 'body' => json_encode(['error' => ['code' => 'assistant_session_invalid']])];
        if ($action === 'start') {
            expect($input['wordpress_user_id'] === $GLOBALS['pairing_user'], 'Start actor is server-selected');
            expect($input['wordpress_session_hash'] === hash('sha256', $GLOBALS['assistant_cookie_token']), 'Start binds current login session');
            expect($input['callback_url'] === 'https://customer.example/wp-admin/admin-post.php?action=harika_assistant_callback', 'Callback pinned to local admin');
            $data = ['authorization_url' => 'https://app.getharika.com/wordpress-assistant?intent=fixture-12345678', 'expires_at' => gmdate('c', time() + 300)];
        } elseif ($action === 'exchange') {
            expect(strlen($input['code_verifier']) === 43 && strlen($input['code']) === 43, 'Code exchanged with server-held PKCE verifier');
            $data = ['token' => 'hwa_' . str_repeat('g', 43), 'expires_at' => gmdate('c', time() + 1800)];
        } elseif ($action === 'state') {
            $data = [
                'thread_id' => 'thread-12345678',
                'website' => ['id' => 'website-12345678', 'name' => 'Customer', 'origin' => 'https://customer.example'],
                'ai' => ['choices' => [
                    ['access_scope' => 'personal', 'ready' => true, 'model_id' => 'personal-model', 'model_name' => 'Personal model', 'message' => null],
                    ['access_scope' => 'organisation', 'ready' => false, 'model_id' => null, 'model_name' => null, 'message' => 'Kein Zugang'],
                ], 'organisation_id' => 'org-12345678', 'organisation_name' => 'Agency'],
                'messages' => [], 'history_has_earlier' => $GLOBALS['assistant_history_has_earlier'],
                'proposal' => $GLOBALS['assistant_proposal'], 'request' => $GLOBALS['assistant_request'],
            ];
        } elseif ($action === 'proposal' || $action === 'cancel') {
            expect(!array_key_exists('revision', $input), 'Proposal adapter uses central expected_revision field');
            if ($action === 'proposal') expect(($input['expected_model_id'] ?? '') === 'personal-model', 'Displayed model is forwarded without substitution');
            $GLOBALS['assistant_request'] = ['request_id' => $input['request_id'], 'state' => $action === 'proposal' ? 'running' : 'cancelled', 'error' => null];
            $data = ['thread_id' => 'thread-12345678', 'request' => $GLOBALS['assistant_request']];
        } elseif ($action === 'prepare-draft') {
            if ($GLOBALS['assistant_remote_mode'] === 'stale') return ['status' => 409, 'body' => json_encode(['error' => ['code' => 'assistant_proposal_changed']])];
            if ($input['revision'] !== $GLOBALS['assistant_proposal']['revision']) return ['status' => 409, 'body' => json_encode(['error' => ['code' => 'assistant_proposal_changed']])];
            if ($GLOBALS['assistant_remote_mode'] === 'parallel') {
                $GLOBALS['assistant_remote_mode'] = '';
                $parallel = Harika_Admin_Assistant::draft(new Assistant_Request($input));
                expect(code($parallel) === 'assistant_save_in_progress', 'Concurrent PHP worker cannot insert');
            }
            if ($GLOBALS['assistant_prepared_request'] !== null && $GLOBALS['assistant_prepared_request'] !== $input['request_id']) {
                return ['status' => 409, 'body' => json_encode(['error' => ['code' => 'assistant_request_conflict']])];
            }
            $GLOBALS['assistant_prepared_request'] = $input['request_id'];
            $GLOBALS['assistant_proposal']['state'] = 'saving';
            $GLOBALS['assistant_proposal']['operation_id'] = 'operation-12345678';
            $data = ['operation_id' => 'operation-12345678', 'thread_id' => 'thread-12345678', 'proposal' => $GLOBALS['assistant_proposal']];
        } elseif ($action === 'receipt') {
            expect($input['operation_id'] === 'operation-12345678', 'Receipt bound to frozen operation');
            if ($GLOBALS['assistant_remote_mode'] === 'receipt-offline') return new WP_Error('offline', 'Lost receipt response');
            $GLOBALS['assistant_proposal']['post_id'] = $input['post_id'];
            $GLOBALS['assistant_proposal']['state'] = 'verified';
            $data = [
                'thread_id' => 'thread-12345678', 'proposal_id' => $input['proposal_id'], 'revision' => $input['revision'],
                'post_id' => $input['post_id'], 'status' => 'draft',
                'verification' => $GLOBALS['assistant_remote_mode'] === 'readback-pending' ? 'readback-pending' : 'verified',
            ];
        } elseif ($action === 'disconnect') {
            $data = ['disconnected' => true];
        } else {
            throw new RuntimeException('Unexpected transport action');
        }
        return ['status' => $action === 'proposal' ? 202 : 200, 'body' => json_encode(['data' => $data, 'error' => null])];
    };
}
function private_value(string $prefix): array {
    foreach ($GLOBALS['pairing_transients'] as $key => $raw) {
        if (strpos($key, $prefix) === 0) return json_decode(Harika_Connector::open_pairing($raw), true);
    }
    return [];
}
function connected_assistant(): void {
    $result = Harika_Admin_Assistant::start(new Assistant_Request());
    expect($result instanceof WP_REST_Response, 'Personal connect starts');
    $intent = private_value('harika_as_intent_');
    expect(!empty($intent['state']) && !empty($intent['verifier']), 'Pending intent persisted');
    expect(!str_contains(json_encode($GLOBALS['pairing_transients']), $intent['verifier']), 'PKCE verifier encrypted');
    $finished = Harika_Admin_Assistant::finish(str_repeat('c', 43), $intent['state']);
    expect($finished === ['connected' => true], 'PKCE callback establishes personal session');
    expect(!str_contains(json_encode($GLOBALS['pairing_transients']), 'hwa_' . str_repeat('g', 43)), 'Grant encrypted at rest');
}
function draft_request(string $id = 'create-12345678'): Assistant_Request {
    return new Assistant_Request(['proposal_id' => 'proposal-12345678', 'revision' => 1, 'request_id' => $id]);
}

fresh_assistant();
expect(Harika_Admin_Assistant::authorize(new Assistant_Request()) === true, 'Real WP cookie + nonce + capability accepted');
$GLOBALS['assistant_valid_cookie'] = false;
expect(code(Harika_Admin_Assistant::state(new Assistant_Request())) === 'harika_assistant_forbidden', 'Parsed cookie alone is not trusted');
expect(!$GLOBALS['assistant_remote_calls'], 'Invalid cookie triggers no central calls');
$GLOBALS['assistant_valid_cookie'] = true;
$GLOBALS['assistant_cookie_token'] = '';
expect(code(Harika_Admin_Assistant::authorize(new Assistant_Request())) === 'harika_assistant_forbidden', 'Empty login session is rejected');
$GLOBALS['assistant_cookie_token'] = 'valid-wordpress-login-session-a';
expect(code(Harika_Admin_Assistant::authorize(new Assistant_Request([], []))) === 'harika_assistant_nonce', 'Missing nonce rejected');
expect(code(Harika_Admin_Assistant::authorize(new Assistant_Request([], ['X-WP-Nonce' => 'wrong']))) === 'harika_assistant_nonce', 'Wrong nonce rejected');
$GLOBALS['assistant_capabilities'][7]['edit_posts'] = false;
expect(code(Harika_Admin_Assistant::authorize(new Assistant_Request())) === 'harika_assistant_forbidden', 'Non-editor rejected');
fresh_assistant();
expect(code(Harika_Admin_Assistant::start(new Assistant_Request(['wordpress_user_id' => 8]))) === 'assistant_input_invalid', 'Browser cannot choose its WordPress actor');
delete_option('harika_pairing_private_v1');
$missing = Harika_Admin_Assistant::state(new Assistant_Request());
expect($missing->data['data']['connection'] === 'required', 'Missing website pairing is a clear state');
fresh_assistant();
update_option('harika_pairing_private_v1', 'corrupt');
expect(code(Harika_Admin_Assistant::start(new Assistant_Request())) === 'harika_assistant_connection_required', 'Corrupt pairing never restores legacy credentials');

fresh_assistant();
$started = Harika_Admin_Assistant::start(new Assistant_Request());
$intent = private_value('harika_as_intent_');
expect(!str_contains(json_encode($started->data), 'verifier') && !str_contains(json_encode($started->data), 'hwp_'), 'Start response contains no credentials');
$GLOBALS['pairing_user'] = 8;
expect(code(Harika_Admin_Assistant::finish(str_repeat('c', 43), $intent['state'])) === 'harika_assistant_sign_in_required', 'Other WordPress user cannot finish');
$GLOBALS['pairing_user'] = 7;
$GLOBALS['assistant_cookie_token'] = 'different-login';
expect(code(Harika_Admin_Assistant::finish(str_repeat('c', 43), $intent['state'])) === 'harika_assistant_sign_in_required', 'Other login of same WP user cannot finish');
$GLOBALS['assistant_cookie_token'] = 'valid-wordpress-login-session-a';
expect(code(Harika_Admin_Assistant::finish(str_repeat('c', 43), str_repeat('x', 43))) === 'harika_assistant_sign_in_required', 'Wrong callback state rejected');
expect(Harika_Admin_Assistant::finish(str_repeat('c', 43), $intent['state']) === ['connected' => true], 'Original browser session completes');
expect(code(Harika_Admin_Assistant::finish(str_repeat('c', 43), $intent['state'])) === 'harika_assistant_sign_in_required', 'Callback is one-time');
$state = Harika_Admin_Assistant::state(new Assistant_Request());
expect($state->data['data']['connection'] === 'connected', 'Central state available through personal grant');
expect(!str_contains(json_encode($state->data), 'hwa_') && !str_contains(json_encode($state->data), 'hwp_'), 'State has no server credentials');
expect($state->headers['Cache-Control'] === 'no-store', 'Personal responses are not cacheable');
expect($state->data['data']['history_has_earlier'] === false, 'Complete recent history does not claim older messages');
$GLOBALS['assistant_history_has_earlier'] = true;
expect(Harika_Admin_Assistant::state(new Assistant_Request())->data['data']['history_has_earlier'] === true, 'Bounded central history flag reaches the panel');
$GLOBALS['assistant_cookie_token'] = 'new-login';
expect(Harika_Admin_Assistant::state(new Assistant_Request())->data['data']['connection'] === 'personal-required', 'Grant not reused in another WP login');

fresh_assistant();
connected_assistant();
$GLOBALS['pairing_origin'] = 'https://cloned.example';
expect(code(Harika_Admin_Assistant::proposal(new Assistant_Request(['request_id' => 'generate-12345678', 'instruction' => 'Text', 'access_scope' => 'personal', 'expected_model_id' => 'personal-model']))) === 'harika_assistant_connection_required', 'Cloned origin cannot reuse grant');
$GLOBALS['pairing_origin'] = 'https://customer.example';
$GLOBALS['assistant_remote_mode'] = 'revoked';
expect(code(Harika_Admin_Assistant::state(new Assistant_Request())) === 'harika_assistant_sign_in_required', 'Central revocation requires new personal authorization');
expect(private_value('harika_as_session_') === [], 'Rejected grant removed locally');

fresh_assistant();
connected_assistant();
expect(code(Harika_Admin_Assistant::proposal(new Assistant_Request(['request_id' => 'generate-12345678', 'instruction' => 'Text']))) === 'assistant_input_invalid', 'AI scope must be explicit');
expect(code(Harika_Admin_Assistant::proposal(new Assistant_Request(['request_id' => 'generate-12345678', 'instruction' => 'Text', 'access_scope' => 'personal']))) === 'assistant_input_invalid', 'Displayed model must be explicit');
expect(code(Harika_Admin_Assistant::proposal(new Assistant_Request(['request_id' => 'generate-12345678', 'instruction' => str_repeat('a', 4001), 'access_scope' => 'personal', 'expected_model_id' => 'personal-model']))) === 'assistant_input_invalid', 'Oversized instruction rejected');
$proposed = Harika_Admin_Assistant::proposal(new Assistant_Request(['request_id' => 'generate-12345678', 'instruction' => 'Text', 'access_scope' => 'personal', 'expected_model_id' => 'personal-model']));
expect($proposed->status === 202 && $proposed->data['data']['request']['state'] === 'running', 'Generation asynchronous, accepted as running');
$cancelled = Harika_Admin_Assistant::cancel(new Assistant_Request(['request_id' => 'generate-12345678']));
expect($cancelled->data['data']['request']['state'] === 'cancelled', 'Running generation can be cancelled');
expect($GLOBALS['assistant_insert_calls'] === 0, 'Generating and cancelling never create a WP post');
expect(code(Harika_Admin_Assistant::draft(new Assistant_Request(['proposal_id' => 'proposal-12345678', 'revision' => 1, 'request_id' => 'create-12345678', 'content' => 'Unapproved content']))) === 'assistant_input_invalid', 'Browser cannot inject draft content');
$GLOBALS['assistant_create_cap'] = 'create_restricted_posts';
expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'assistant_forbidden', 'Post type create capability is enforced');
$GLOBALS['assistant_create_cap'] = 'edit_posts';
$GLOBALS['assistant_remote_mode'] = 'stale';
expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'assistant_proposal_changed' && $GLOBALS['assistant_insert_calls'] === 0, 'Stale central revision rejected before write');
$GLOBALS['assistant_remote_mode'] = 'forbidden';
expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'assistant_forbidden' && $GLOBALS['assistant_insert_calls'] === 0, 'Central rights rechecked before write');
$GLOBALS['assistant_remote_mode'] = 'parallel';
$saved = Harika_Admin_Assistant::draft(draft_request());
$draft = $saved->data['data']['draft'];
expect($draft['state'] === 'verified' && $draft['history'] === 'confirmed', 'Draft saved and central receipt confirmed');
expect($GLOBALS['assistant_insert_calls'] === 1, 'Exactly one insertion');
$post = get_post($draft['post_id']);
expect($post->post_type === 'post' && $post->post_status === 'draft' && $post->post_author === 7, 'Type, status and actual WP author fixed');
expect($post->post_title === 'Sonne &amp; &#91;Ruhe&#93; 50&#37; &#92; Zuhause', 'Plain title escaped identically to central contract');
expect($post->post_content === "<p>Erste Zeile &lt;script&gt;alert('x')&lt;/script&gt;<br>\nNächste Zeile</p>\n<p>&#91;gallery&#93; 50&#37; &#92; Natur</p>", 'HTML, shortcodes, percent and backslash remain inert text');
expect($post->post_excerpt === '&lt;b&gt;Einfach &amp; klar&lt;/b&gt;', 'Excerpt serialized exactly');
expect($draft['editor_url'] === 'https://customer.example/wp-admin/post.php?post=101&action=edit', 'Editor URL generated locally');
$again = Harika_Admin_Assistant::draft(draft_request());
expect($again->data['data']['draft']['post_id'] === $draft['post_id'] && $GLOBALS['assistant_insert_calls'] === 1, 'Duplicate save returns same existing post');
expect(code(Harika_Admin_Assistant::draft(draft_request('other-request-12345678'))) === 'assistant_request_conflict', 'Changed idempotency key cannot create second post');
$state = Harika_Admin_Assistant::state(new Assistant_Request());
expect($state->data['data']['draft']['request_id'] === 'create-12345678', 'Reload can resume exact saved operation');

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_proposal']['title'] = "\u{0085}Titel\u{0085}";
$GLOBALS['assistant_proposal']['content'] = "\u{FEFF} \tZeile\r\nNächste\r\rAbsatz \u{3000}";
$normalized = Harika_Admin_Assistant::draft(draft_request());
$normalized_post = get_post($normalized->data['data']['draft']['post_id']);
expect($normalized_post->post_title === "\u{0085}Titel\u{0085}", 'JavaScript-preserved Unicode whitespace survives the PHP serializer');
expect($normalized_post->post_content === "<p>Zeile<br>\nNächste</p>\n<p>Absatz</p>", 'ECMAScript edge whitespace and line endings serialize exactly');

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_remote_mode'] = 'receipt-offline';
$saved = Harika_Admin_Assistant::draft(draft_request());
expect($saved->data['data']['draft']['state'] === 'saved' && $saved->data['data']['draft']['history'] === 'pending', 'Lost receipt cannot disguise local success');
$GLOBALS['assistant_remote_mode'] = '';
$retried = Harika_Admin_Assistant::draft(draft_request());
expect($retried->data['data']['draft']['state'] === 'verified' && $GLOBALS['assistant_insert_calls'] === 1, 'Receipt retry never inserts again');

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_insert_mode'] = 'crash-after-meta';
expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'harika_assistant_storage', 'Unknown worker outcome reported');
$GLOBALS['assistant_insert_mode'] = '';
$recovered = Harika_Admin_Assistant::draft(draft_request());
expect($recovered->data['data']['draft']['state'] === 'verified' && $GLOBALS['assistant_insert_calls'] === 1, 'Interrupted save recovered by operation metadata');

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_insert_mode'] = 'crash-before-meta';
Harika_Admin_Assistant::draft(draft_request());
$GLOBALS['assistant_insert_mode'] = '';
$unknown = Harika_Admin_Assistant::draft(draft_request());
expect($unknown->data['data']['draft']['state'] === 'uncertain' && $GLOBALS['assistant_insert_calls'] === 1, 'Unresolvable write remains uncertain without duplicate');
Harika_Admin_Assistant::draft(draft_request());
expect($GLOBALS['assistant_insert_calls'] === 1, 'Repeated reconciliation never repeats an uncertain insert');

fresh_assistant();
connected_assistant();
$original_transport = $GLOBALS['pairing_transport'];
$takeover_started = false;
$GLOBALS['pairing_transport'] = static function ($url, $args) use ($original_transport, &$takeover_started) {
    $result = $original_transport($url, $args);
    if (basename($url) === 'prepare-draft' && !$takeover_started) {
        $takeover_started = true;
        foreach (array_keys($GLOBALS['pairing_options']) as $key) {
            if (strpos($key, 'harika_as_lock_') === 0) update_option($key, (time() - 121) . ':expired-lease');
        }
        $GLOBALS['assistant_insert_mode'] = 'crash-after-meta';
        expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'harika_assistant_storage', 'Replacement worker can interrupt after its only insert');
        $GLOBALS['assistant_insert_mode'] = '';
    }
    return $result;
};
expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'assistant_save_in_progress', 'Suspended worker cannot mutate a journal after losing its lease');
$takeover_journal = [];
foreach ($GLOBALS['pairing_options'] as $key => $raw) {
    if (strpos($key, 'harika_as_draft_') === 0) $takeover_journal = json_decode(Harika_Connector::open_pairing($raw), true);
}
expect(($takeover_journal['state'] ?? '') === 'creating', 'A stale prepared response never downgrades the newer creating journal');
$recovered = Harika_Admin_Assistant::draft(draft_request());
expect($recovered->data['data']['draft']['state'] === 'verified' && $GLOBALS['assistant_insert_calls'] === 1, 'Lease takeover plus lost write response still reconciles exactly one post');

foreach (['pairing', 'create_capability', 'personal_grant'] as $race) {
    fresh_assistant();
    connected_assistant();
    $GLOBALS['assistant_create_cap'] = 'create_posts';
    $GLOBALS['assistant_capabilities'][7]['create_posts'] = true;
    $original_transport = $GLOBALS['pairing_transport'];
    $GLOBALS['pairing_transport'] = static function ($url, $args) use ($original_transport, $race) {
        $result = $original_transport($url, $args);
        if (basename($url) === 'prepare-draft') {
            if ($race === 'pairing') delete_option('harika_pairing_private_v1');
            elseif ($race === 'create_capability') $GLOBALS['assistant_capabilities'][7]['create_posts'] = false;
            else foreach (array_keys($GLOBALS['pairing_transients']) as $key) {
                if (strpos($key, 'harika_as_session_') === 0) delete_transient($key);
            }
        }
        return $result;
    };
    expect(code(Harika_Admin_Assistant::draft(draft_request())) === 'assistant_context_changed', 'Authority race during prepare is rejected: ' . $race);
    expect($GLOBALS['assistant_insert_calls'] === 0, 'Authority race produces no local write: ' . $race);
}

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_insert_mode'] = 'change-author';
$mismatch = Harika_Admin_Assistant::draft(draft_request());
expect($mismatch->data['data']['draft']['state'] === 'mismatch', 'Post-author drift detected in actual readback');
expect(count(array_filter($GLOBALS['assistant_remote_calls'], static function ($call) { return $call['action'] === 'receipt'; })) === 0, 'Drift is never reported as a successful central receipt');

fresh_assistant();
connected_assistant();
$GLOBALS['assistant_remote_mode'] = 'offline';
Harika_Admin_Assistant::logout(7);
expect(private_value('harika_as_session_') === [] && private_value('harika_as_intent_') === [], 'Logout always removes local personal authority');
$GLOBALS['assistant_valid_cookie'] = false;
expect(code(Harika_Admin_Assistant::state(new Assistant_Request())) === 'harika_assistant_forbidden', 'Destroyed WP login cannot use residual grant');

fresh_assistant();
Harika_Admin_Assistant::enqueue();
expect(count($GLOBALS['assistant_scripts']) === 1 && count($GLOBALS['assistant_styles']) === 1, 'Only scoped assets loaded on post list');
$GLOBALS['assistant_screen'] = (object) ['id' => 'edit-product', 'post_type' => 'product'];
Harika_Admin_Assistant::enqueue();
expect(count($GLOBALS['assistant_scripts']) === 1, 'No assistant assets on WooCommerce products');
$GLOBALS['assistant_screen'] = (object) ['id' => 'edit-post', 'post_type' => 'post'];
$GLOBALS['assistant_network'] = true;
Harika_Admin_Assistant::enqueue();
expect(count($GLOBALS['assistant_scripts']) === 1, 'No network admin assistant');
$GLOBALS['assistant_network'] = false;
ob_start();
Harika_Admin_Assistant::render();
$html = ob_get_clean();
expect(str_contains($html, 'Mit Harika arbeiten') && str_contains($html, 'data-nonce="nonce-ok"'), 'Native post-list panel has user-facing action and REST nonce');
expect(str_contains($html, 'class="harika-assistant-brand"') && str_contains($html, 'assets/harika-icon.svg" alt="" width="32" height="32"'), 'Assistant header uses the packaged Harika mark with adjacent accessible title');
expect(!str_contains($html, 'hwp_') && !str_contains($html, 'hwa_') && !str_contains($html, 'verifier'), 'Rendered panel contains no credentials');

echo 'WordPress admin assistant: ' . $assertions . " assertions passed (cookie, personal grant, proposal, draft journal, readback and UI scope).\n";
