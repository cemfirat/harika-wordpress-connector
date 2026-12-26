<?php
/**
 * Personal Harika collaboration on the WordPress post list.
 *
 * Website credentials identify this installation. A separate, short-lived
 * personal grant authorizes the human. Neither credential enters the browser.
 */
defined('ABSPATH') || exit;

final class Harika_Admin_Assistant {
    private const APP = 'https://app.getharika.com';
    private const NAMESPACE = 'ccf-sites/v1';
    private const PURPOSE = 'harika-admin-assistant-v1';
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{8,128}$/';
    private const SESSION_PREFIX = 'harika_as_session_';
    private const INTENT_PREFIX = 'harika_as_intent_';
    private const JOURNAL_PREFIX = 'harika_as_draft_';
    private const LOCK_PREFIX = 'harika_as_lock_';
    private const INTENT_TTL = 300;
    private const MAX_BODY = 24576;
    private const MAX_RESPONSE = 524288;
    private const OPERATION_META = '_harika_assistant_operation';

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        // Render inside wpbody-content before WordPress prints footer scripts.
        // The screen guard keeps this hook exclusive to the normal posts list.
        add_action('all_admin_notices', [self::class, 'render']);
        add_action('admin_post_harika_assistant_callback', [self::class, 'callback_action']);
        add_action('wp_logout', [self::class, 'logout'], 10, 1);
    }

    public static function routes(): void {
        foreach ([
            'state' => 'state',
            'start' => 'start',
            'proposal' => 'proposal',
            'cancel' => 'cancel',
            'draft' => 'draft',
            'disconnect' => 'disconnect',
        ] as $route => $callback) {
            register_rest_route(self::NAMESPACE, '/assistant/' . $route, [
                'methods' => 'POST',
                'permission_callback' => [self::class, 'authorize'],
                'callback' => [self::class, $callback],
            ]);
        }
    }

    /** A parsed session token is not proof of a valid WordPress login. */
    private static function actor() {
        $id = (int) get_current_user_id();
        $token = (string) wp_get_session_token();
        if ($id <= 0 || $token === '' || wp_validate_auth_cookie('', 'logged_in') !== $id ||
            !current_user_can('edit_posts')) {
            return self::error('harika_assistant_forbidden', 'Bitte mit einem WordPress-Konto mit Beitragsrechten anmelden.', 403);
        }
        return [
            'user_id' => $id,
            'session_hash' => hash('sha256', $token),
            'blog_id' => (int) get_current_blog_id(),
        ];
    }

    public static function authorize($request) {
        $actor = self::actor();
        if (is_wp_error($actor)) return $actor;
        $nonce = (string) $request->get_header('x-wp-nonce');
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return self::error('harika_assistant_nonce', 'Die WordPress-Sitzung bitte durch Neuladen dieser Seite bestätigen.', 403);
        }
        if (strlen((string) $request->get_body()) > self::MAX_BODY) {
            return self::error('assistant_input_invalid', 'Der Auftrag ist zu lang.', 413);
        }
        return true;
    }

    private static function binding() {
        $value = Harika_Pairing::configuration();
        if (!is_array($value) ||
            !preg_match('/^[a-f0-9]{32}$/', (string) ($value['id'] ?? '')) ||
            !preg_match('/^hwp_[a-f0-9]{32}\.[A-Za-z0-9_-]{43}$/', (string) ($value['token'] ?? '')) ||
            strpos($value['token'], 'hwp_' . $value['id'] . '.') !== 0 ||
            empty($value['origin']) || empty($value['client_id']) || empty($value['site_id'])) {
            return self::error('harika_assistant_connection_required', 'Diese Website muss zuerst mit Harika verbunden werden.', 409);
        }
        // The central start/state/prepare calls additionally require an ACTIVE
        // website credential. A locally stored pairing candidate is insufficient.
        $value['fingerprint'] = hash('sha256', (string) wp_json_encode([
            'id' => $value['id'],
            'client_id' => $value['client_id'],
            'site_id' => $value['site_id'],
            'origin' => $value['origin'],
            'environment' => $value['environment'] ?? '',
            'token_hash' => hash('sha256', $value['token']),
        ]));
        return $value;
    }

    private static function actor_key(array $actor): string {
        return hash('sha256', self::PURPOSE . '|' . $actor['blog_id'] . '|' . $actor['user_id'] . '|' . $actor['session_hash']);
    }

    private static function seal(array $value): string {
        $sealed = Harika_Connector::protect_pairing((string) wp_json_encode($value));
        if ($sealed === '') throw new RuntimeException('assistant_storage_unavailable');
        return $sealed;
    }

    private static function unseal($raw): array {
        if (!is_string($raw) || $raw === '') return [];
        $value = json_decode(Harika_Connector::open_pairing($raw), true);
        if (!is_array($value) || ($value['purpose'] ?? '') !== self::PURPOSE) {
            throw new RuntimeException('assistant_storage_unavailable');
        }
        return $value;
    }

    private static function store_transient(string $key, array $value, int $ttl): void {
        if ($ttl <= 0 || !set_transient($key, self::seal($value), $ttl)) {
            throw new RuntimeException('assistant_storage_unavailable');
        }
    }

    private static function session(array $actor, array $binding) {
        $key = self::SESSION_PREFIX . self::actor_key($actor);
        try { $value = self::unseal(get_transient($key)); }
        catch (Throwable $error) {
            delete_transient($key);
            return self::error('harika_assistant_sign_in_required', 'Bitte erneut persönlich mit Harika verbinden.', 401);
        }
        if (!$value || ($value['kind'] ?? '') !== 'session' || ($value['expires'] ?? 0) <= time() ||
            ($value['user_id'] ?? 0) !== $actor['user_id'] ||
            ($value['session_hash'] ?? '') !== $actor['session_hash'] ||
            ($value['binding'] ?? '') !== $binding['fingerprint'] ||
            !is_string($value['grant'] ?? null) || $value['grant'] === '') {
            delete_transient($key);
            return self::error('harika_assistant_sign_in_required', 'Bitte persönlich mit Harika verbinden.', 401);
        }
        return $value;
    }

    private static function context() {
        $actor = self::actor();
        if (is_wp_error($actor)) return $actor;
        $binding = self::binding();
        if (is_wp_error($binding)) return $binding;
        $session = self::session($actor, $binding);
        if (is_wp_error($session)) return $session;
        return ['actor' => $actor, 'binding' => $binding, 'session' => $session];
    }

    private static function remote(string $action, array $body, string $token, int $timeout = 15) {
        if (!in_array($action, ['start', 'exchange', 'state', 'proposal', 'cancel', 'prepare-draft', 'receipt', 'disconnect'], true)) {
            return self::error('assistant_input_invalid', 'Diese Aktion ist nicht verfügbar.', 400);
        }
        $response = wp_safe_remote_post(self::APP . '/api/wordpress-assistant/' . $action, [
            'timeout' => $timeout,
            'redirection' => 0,
            'limit_response_size' => self::MAX_RESPONSE,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            'body' => wp_json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        if (is_wp_error($response)) {
            return self::error('assistant_unavailable', 'Harika ist gerade nicht erreichbar. Dein Auftrag bleibt erhalten.', 503);
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $packet = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($packet) || !is_array($packet['data'] ?? null)) {
            $code = $packet['error']['code'] ?? 'assistant_unavailable';
            $messages = [
                'assistant_input_invalid' => 'Bitte den Auftrag prüfen.',
                'assistant_forbidden' => 'Dein Harika-Konto hat keine Berechtigung für diese Website.',
                'assistant_context_changed' => 'Die Website-Zuordnung hat sich geändert. Bitte erneut mit Harika verbinden.',
                'assistant_proposal_changed' => 'Der Vorschlag wurde überarbeitet. Bitte die aktuelle Fassung prüfen.',
                'assistant_save_in_progress' => 'Dieser Vorschlag wird bereits gespeichert. Bitte den Status prüfen.',
                'assistant_request_conflict' => 'Dieser Auftrag gehört zu einem anderen Vorgang. Bitte den Status neu laden.',
                'assistant_model_changed' => 'Das gewählte Modell wurde in Harika geändert. Bitte den aktuellen KI-Zugang erneut auswählen.',
                'assistant_busy' => 'Harika bearbeitet bereits einen Auftrag. Bitte kurz warten.',
                'assistant_unavailable' => 'Harika ist gerade nicht verfügbar. Bitte erneut versuchen.',
            ];
            if ($status === 401) {
                return self::error('harika_assistant_sign_in_required', 'Deine Harika-Sitzung ist abgelaufen. Bitte erneut verbinden.', 401);
            }
            if (!is_string($code) || !preg_match('/^(?:assistant_|ai_)[a-z0-9_]{1,80}$/', $code)) {
                $code = 'assistant_unavailable';
            }
            $message = $messages[$code] ?? 'Der gewählte KI-Zugang ist derzeit nicht verfügbar. Bitte die Einstellung in Harika prüfen.';
            return self::error($code, $message, in_array($status, [400, 403, 409, 429, 503], true) ? $status : 503);
        }
        return $packet['data'];
    }

    private static function grant_remote(array $context, string $action, array $body) {
        $result = self::remote($action, $body, $context['session']['grant']);
        if (is_wp_error($result) && $result->get_error_code() === 'harika_assistant_sign_in_required') {
            delete_transient(self::SESSION_PREFIX . self::actor_key($context['actor']));
        }
        return $result;
    }

    private static function body($request) {
        $body = $request->get_json_params();
        return is_array($body) ? $body : [];
    }

    private static function exact_fields(array $body, array $allowed): bool {
        return array_diff(array_keys($body), $allowed) === [];
    }

    private static function valid_id($value): bool {
        return is_string($value) && (bool) preg_match(self::ID_PATTERN, $value);
    }

    private static function valid_revision($value): bool {
        return is_int($value) && $value > 0 && $value <= 2147483647;
    }

    /** JavaScript's length counts UTF-16 code units; keep the API limit exact. */
    private static function text_length(string $value): int {
        $points = preg_match_all('/./us', $value, $unused);
        $pairs = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value, $unused);
        return $points === false || $pairs === false ? PHP_INT_MAX : $points + $pairs;
    }

    private static function normalize_text(string $value): string {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        // Match ECMAScript trim exactly. PCRE's Unicode \s also includes
        // U+0085, which JavaScript preserves and the signed receipt compares.
        $space = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
        $normalized = preg_replace('/^[' . $space . ']+|[' . $space . ']+$/u', '', $value);
        return is_string($normalized) ? $normalized : '';
    }

    private static function valid_proposal($value): bool {
        if (!is_array($value) || !self::valid_id($value['proposal_id'] ?? null) ||
            !self::valid_revision($value['revision'] ?? null)) return false;
        foreach (['title' => 300, 'content' => 12000, 'excerpt' => 600] as $field => $limit) {
            if (!is_string($value[$field] ?? null) || self::text_length($value[$field]) > $limit ||
                strpos($value[$field], "\0") !== false) return false;
        }
        return self::normalize_text($value['title']) !== '' && self::normalize_text($value['content']) !== '' &&
            in_array($value['state'] ?? '', ['proposed', 'saving', 'verified', 'mismatch'], true);
    }

    public static function start($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        if (self::body($request) !== []) return self::error('assistant_input_invalid', 'Ungültiger Verbindungsauftrag.', 400);
        $actor = self::actor();
        $binding = self::binding();
        if (is_wp_error($binding)) return $binding;
        $callback = admin_url('admin-post.php?action=harika_assistant_callback');
        if (!self::callback_matches($callback, $binding['origin'])) {
            return self::error('assistant_context_changed', 'Die WordPress-Admin-Adresse passt nicht zur verbundenen Website.', 409);
        }
        $state = self::random();
        $verifier = self::random();
        $intent = [
            'purpose' => self::PURPOSE, 'kind' => 'intent',
            'user_id' => $actor['user_id'], 'session_hash' => $actor['session_hash'],
            'binding' => $binding['fingerprint'], 'state' => $state, 'verifier' => $verifier,
            'expires' => time() + self::INTENT_TTL,
        ];
        try { self::store_transient(self::INTENT_PREFIX . self::actor_key($actor), $intent, self::INTENT_TTL); }
        catch (Throwable $error) { return self::storage_error(); }
        $result = self::remote('start', [
            'state' => $state,
            'code_challenge' => self::challenge($verifier),
            'wordpress_user_id' => $actor['user_id'],
            'wordpress_session_hash' => $actor['session_hash'],
            'callback_url' => $callback,
        ], $binding['token']);
        if (is_wp_error($result)) return $result;
        $url = $result['authorization_url'] ?? '';
        $parts = is_string($url) ? wp_parse_url($url) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'app.getharika.com' ||
            isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            ($parts['path'] ?? '') !== '/wordpress-assistant') {
            return self::error('assistant_unavailable', 'Die persönliche Verbindung konnte nicht gestartet werden.', 503);
        }
        return self::response(['authorization_url' => $url, 'expires_at' => $result['expires_at'] ?? null]);
    }

    private static function callback_matches(string $url, string $origin): bool {
        $parts = wp_parse_url($url);
        $base = wp_parse_url($origin);
        if (!is_array($parts) || !is_array($base) || ($parts['scheme'] ?? '') !== 'https' ||
            ($parts['scheme'] ?? '') !== ($base['scheme'] ?? '') ||
            strtolower($parts['host'] ?? '') !== strtolower($base['host'] ?? '') ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            ($parts['port'] ?? null) !== ($base['port'] ?? null) ||
            substr($parts['path'] ?? '', -24) !== '/wp-admin/admin-post.php') return false;
        return ($parts['query'] ?? '') === 'action=harika_assistant_callback';
    }

    public static function finish(string $code, string $state) {
        $actor = self::actor();
        if (is_wp_error($actor)) return $actor;
        $binding = self::binding();
        if (is_wp_error($binding)) return $binding;
        $key = self::INTENT_PREFIX . self::actor_key($actor);
        try { $intent = self::unseal(get_transient($key)); }
        catch (Throwable $error) { return self::storage_error(); }
        if (($intent['kind'] ?? '') !== 'intent' || ($intent['expires'] ?? 0) <= time() ||
            ($intent['user_id'] ?? 0) !== $actor['user_id'] || ($intent['session_hash'] ?? '') !== $actor['session_hash'] ||
            ($intent['binding'] ?? '') !== $binding['fingerprint'] ||
            !preg_match('/^[A-Za-z0-9_-]{43}$/', $code) ||
            !preg_match('/^[A-Za-z0-9_-]{43}$/', $state) ||
            !hash_equals((string) ($intent['state'] ?? ''), $state)) {
            return self::error('harika_assistant_sign_in_required', 'Dieser Verbindungsversuch ist abgelaufen. Bitte in WordPress erneut starten.', 401);
        }
        delete_transient($key);
        $result = self::remote('exchange', ['code' => $code, 'code_verifier' => $intent['verifier']], $binding['token']);
        if (is_wp_error($result)) return $result;
        $grant = $result['token'] ?? null;
        $expires = is_string($result['expires_at'] ?? null) ? strtotime($result['expires_at']) : false;
        if (!is_string($grant) || !preg_match('/^hwa_[A-Za-z0-9_-]{43}$/', $grant) || $expires === false ||
            $expires <= time() || $expires > time() + 86400) {
            return self::error('assistant_unavailable', 'Harika hat keine gültige persönliche Sitzung bestätigt.', 503);
        }
        try {
            self::store_transient(self::SESSION_PREFIX . self::actor_key($actor), [
                'purpose' => self::PURPOSE, 'kind' => 'session',
                'user_id' => $actor['user_id'], 'session_hash' => $actor['session_hash'],
                'binding' => $binding['fingerprint'], 'grant' => $grant, 'expires' => $expires,
            ], $expires - time());
        } catch (Throwable $error) { return self::storage_error(); }
        return ['connected' => true];
    }

    public static function callback_action(): void {
        $code = $_GET['code'] ?? '';
        $state = $_GET['state'] ?? '';
        $result = is_string($code) && is_string($state)
            ? self::finish($code, $state)
            : self::error('assistant_input_invalid', 'Ungültiger Verbindungsversuch.', 400);
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        $target = add_query_arg('harika-assistant', is_wp_error($result) ? 'connect-error' : 'connected', admin_url('edit.php'));
        wp_safe_redirect($target);
        exit;
    }

    public static function state($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        if (self::body($request) !== []) return self::error('assistant_input_invalid', 'Ungültige Statusabfrage.', 400);
        $context = self::context();
        if (is_wp_error($context)) {
            $code = $context->get_error_code();
            if (in_array($code, ['harika_assistant_connection_required', 'harika_assistant_sign_in_required'], true)) {
                return self::response([
                    'connection' => $code === 'harika_assistant_connection_required' ? 'required' : 'personal-required',
                    'message' => $context->get_error_message(),
                    'settings_url' => current_user_can('manage_options') ? admin_url('options-general.php?page=harika-connector') : null,
                ]);
            }
            return $context;
        }
        $result = self::grant_remote($context, 'state', []);
        if (is_wp_error($result)) return $result;
        if (!self::valid_id($result['thread_id'] ?? null) || !is_array($result['website'] ?? null) ||
            !is_array($result['ai']['choices'] ?? null) || !is_array($result['messages'] ?? null) ||
            (isset($result['proposal']) && !self::valid_proposal($result['proposal']))) {
            return self::error('assistant_unavailable', 'Harika hat keinen gültigen Arbeitsstand geliefert.', 503);
        }
        $data = array_intersect_key($result, array_flip(['thread_id', 'website', 'ai', 'messages', 'proposal', 'request']));
        $data['history_has_earlier'] = ($result['history_has_earlier'] ?? false) === true;
        $data['connection'] = 'connected';
        $data['draft'] = null;
        if (is_array($result['proposal'] ?? null)) {
            try {
                $journal = self::read_journal($context, $result['proposal']['proposal_id'], $result['proposal']['revision']);
                if ($journal) $data['draft'] = self::public_journal($journal);
            } catch (Throwable $error) { return self::storage_error(); }
        }
        return self::response($data);
    }

    public static function proposal($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        $context = self::context();
        if (is_wp_error($context)) return $context;
        $body = self::body($request);
        if (!self::exact_fields($body, ['request_id', 'instruction', 'access_scope', 'expected_model_id', 'proposal_id', 'revision']) ||
            !self::valid_id($body['request_id'] ?? null) || !is_string($body['instruction'] ?? null) ||
            !is_string($body['expected_model_id'] ?? null) ||
            !preg_match('/^[^\s\x00-\x1F\x7F]{1,200}$/u', $body['expected_model_id']) ||
            self::text_length($body['expected_model_id']) > 200 ||
            !in_array($body['access_scope'] ?? '', ['personal', 'organisation'], true)) {
            return self::error('assistant_input_invalid', 'Auftrag und KI-Zugang bitte prüfen.', 400);
        }
        $instruction = self::normalize_text($body['instruction']);
        if ($instruction === '' || self::text_length($instruction) > 4000 || strpos($instruction, "\0") !== false ||
            (isset($body['proposal_id']) !== isset($body['revision'])) ||
            (isset($body['proposal_id']) && (!self::valid_id($body['proposal_id']) || !self::valid_revision($body['revision'])))) {
            return self::error('assistant_input_invalid', 'Bitte einen Auftrag mit höchstens 4.000 Zeichen eingeben.', 400);
        }
        $body['instruction'] = $instruction;
        if (isset($body['revision'])) {
            $body['expected_revision'] = $body['revision'];
            unset($body['revision']);
        }
        $result = self::grant_remote($context, 'proposal', $body);
        if (is_wp_error($result)) return $result;
        if (!self::valid_id($result['thread_id'] ?? null) || !is_array($result['request'] ?? null) ||
            ($result['request']['request_id'] ?? '') !== $body['request_id']) {
            return self::error('assistant_unavailable', 'Der Auftrag konnte noch nicht bestätigt werden. Bitte den Status prüfen.', 503);
        }
        return self::response(array_intersect_key($result, array_flip(['thread_id', 'request'])), 202);
    }

    public static function cancel($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        $context = self::context();
        if (is_wp_error($context)) return $context;
        $body = self::body($request);
        if (!self::exact_fields($body, ['request_id']) || !self::valid_id($body['request_id'] ?? null)) {
            return self::error('assistant_input_invalid', 'Ungültiger Auftrag.', 400);
        }
        $result = self::grant_remote($context, 'cancel', $body);
        return is_wp_error($result) ? $result : self::response(array_intersect_key($result, array_flip(['thread_id', 'request'])));
    }

    private static function journal_key(array $context, string $proposal_id, int $revision): string {
        return self::JOURNAL_PREFIX . hash('sha256', $context['binding']['fingerprint'] . '|' .
            $context['actor']['blog_id'] . '|' . $context['actor']['user_id'] . '|' . $proposal_id . '|' . $revision);
    }

    private static function read_journal(array $context, string $proposal_id, int $revision): array {
        $value = self::unseal(get_option(self::journal_key($context, $proposal_id, $revision), ''));
        if ($value && (($value['kind'] ?? '') !== 'draft' ||
            ($value['binding'] ?? '') !== $context['binding']['fingerprint'] ||
            ($value['user_id'] ?? 0) !== $context['actor']['user_id'] ||
            ($value['proposal_id'] ?? '') !== $proposal_id || ($value['revision'] ?? 0) !== $revision)) {
            throw new RuntimeException('assistant_storage_unavailable');
        }
        return $value;
    }

    private static function save_journal(array $context, array $journal): void {
        $key = self::journal_key($context, $journal['proposal_id'], $journal['revision']);
        if (empty($context['journal_lock']) || empty($context['journal_lease']) ||
            get_option($context['journal_lock'], '') !== $context['journal_lease']) {
            throw new RuntimeException('assistant_lease_lost');
        }
        $previous = (string) get_option($key, '');
        $old = self::unseal($previous);
        $rank = ['preparing' => 1, 'prepared' => 2, 'creating' => 3, 'uncertain' => 3, 'saved' => 4, 'verified' => 5, 'mismatch' => 5];
        if ($old && (($old['request_id'] ?? '') !== $journal['request_id'] ||
            ($rank[$old['state'] ?? ''] ?? PHP_INT_MAX) > ($rank[$journal['state'] ?? ''] ?? 0) ||
            (!empty($old['post_id']) && ($old['post_id'] !== ($journal['post_id'] ?? null))) ||
            (!empty($old['operation_id']) && ($old['operation_id'] !== ($journal['operation_id'] ?? null))))) {
            throw new RuntimeException('assistant_journal_conflict');
        }
        $sealed = self::seal($journal);
        if ($previous === '') {
            if (!add_option($key, $sealed, '', false)) throw new RuntimeException('assistant_journal_conflict');
        } else {
            // Compare-and-swap prevents a suspended worker from overwriting a
            // newer creating/saved record, even if its option cache is stale.
            global $wpdb;
            $written = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
                $sealed, $key, $previous
            ));
            wp_cache_delete($key, 'options');
            if ((int) $written !== 1) throw new RuntimeException('assistant_journal_conflict');
        }
        if (get_option($key, '') !== $sealed) throw new RuntimeException('assistant_storage_unavailable');
    }

    private static function acquire(string $key) {
        $lease = time() . ':' . bin2hex(random_bytes(16));
        if (add_option($key, $lease, '', false)) return $lease;
        $old = (string) get_option($key, '');
        if ((int) $old + 120 >= time()) return false;
        self::release($key, $old);
        return add_option($key, $lease, '', false) ? $lease : false;
    }

    private static function release(string $key, string $lease): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $lease));
        wp_cache_delete($key, 'options');
    }

    private static function escape_text(string $text): string {
        return str_replace(['&', '<', '>', '[', ']', '%', '\\'], ['&amp;', '&lt;', '&gt;', '&#91;', '&#93;', '&#37;', '&#92;'], $text);
    }

    private static function post_fields(array $proposal, int $actor): array {
        $text = self::escape_text(self::normalize_text($proposal['content']));
        $paragraphs = $text === '' ? [] : preg_split('/\n{2,}/', $text);
        $html = [];
        foreach ($paragraphs as $paragraph) $html[] = '<p>' . str_replace("\n", "<br>\n", $paragraph) . '</p>';
        return [
            'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $actor,
            'post_title' => self::escape_text(self::normalize_text($proposal['title'])),
            'post_content' => implode("\n", $html),
            'post_excerpt' => self::escape_text(self::normalize_text($proposal['excerpt'])),
        ];
    }

    private static function readback(array $journal): bool {
        $post = get_post((int) ($journal['post_id'] ?? 0));
        if (!$post || !is_array($journal['fields'] ?? null)) return false;
        foreach ($journal['fields'] as $name => $expected) {
            if (!isset($post->$name) || (string) $post->$name !== (string) $expected) return false;
        }
        return true;
    }

    private static function recover(array $journal): array {
        $posts = get_posts([
            'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 2,
            'author' => (int) $journal['user_id'],
            'meta_key' => self::OPERATION_META, 'meta_value' => $journal['operation_id'],
            'suppress_filters' => true,
        ]);
        if (count($posts) === 1 && (int) $posts[0]->ID > 0) {
            $journal['post_id'] = (int) $posts[0]->ID;
            $journal['state'] = self::readback($journal) ? 'saved' : 'mismatch';
        } else {
            $journal['state'] = 'uncertain';
        }
        return $journal;
    }

    private static function public_journal(array $journal): array {
        $post_id = (int) ($journal['post_id'] ?? 0);
        $url = null;
        if ($post_id > 0 && current_user_can('edit_post', $post_id)) {
            $candidate = get_edit_post_link($post_id, 'raw');
            $url = is_string($candidate) && $candidate !== '' ? $candidate : null;
        }
        return [
            'state' => $journal['state'], 'proposal_id' => $journal['proposal_id'],
            'revision' => $journal['revision'], 'request_id' => $journal['request_id'],
            'operation_id' => $journal['operation_id'] ?? null,
            'post_id' => $post_id > 0 ? $post_id : null, 'editor_url' => $url,
            'history' => $journal['history'] ?? 'pending',
        ];
    }

    private static function can_create_post(): bool {
        $type = get_post_type_object('post');
        return is_object($type) && isset($type->cap->create_posts) &&
            is_string($type->cap->create_posts) && $type->cap->create_posts !== '' &&
            current_user_can($type->cap->create_posts);
    }

    public static function draft($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        $context = self::context();
        if (is_wp_error($context)) return $context;
        if (!self::can_create_post()) return self::error('assistant_forbidden', 'Du darfst keine neuen Beiträge erstellen.', 403);
        $body = self::body($request);
        if (!self::exact_fields($body, ['proposal_id', 'revision', 'request_id']) ||
            !self::valid_id($body['proposal_id'] ?? null) || !self::valid_id($body['request_id'] ?? null) ||
            !self::valid_revision($body['revision'] ?? null)) {
            return self::error('assistant_input_invalid', 'Ungültige Vorschlagsfassung.', 400);
        }
        $lock = self::LOCK_PREFIX . hash('sha256', self::journal_key($context, $body['proposal_id'], $body['revision']));
        $lease = self::acquire($lock);
        if ($lease === false) return self::error('assistant_save_in_progress', 'Der Entwurf wird bereits gespeichert. Bitte kurz warten.', 409);
        $context['journal_lock'] = $lock;
        $context['journal_lease'] = $lease;
        try {
            $journal = self::read_journal($context, $body['proposal_id'], $body['revision']);
            if ($journal && $journal['request_id'] !== $body['request_id']) {
                return self::error('assistant_request_conflict', 'Bitte den bestehenden Speichervorgang fortsetzen.', 409);
            }
            if (!$journal) {
                $journal = [
                    'purpose' => self::PURPOSE, 'kind' => 'draft',
                    'binding' => $context['binding']['fingerprint'], 'user_id' => $context['actor']['user_id'],
                    'proposal_id' => $body['proposal_id'], 'revision' => $body['revision'],
                    'request_id' => $body['request_id'], 'state' => 'preparing',
                    'history' => 'pending', 'created_at' => time(),
                ];
                self::save_journal($context, $journal);
            }
            if (in_array($journal['state'], ['creating', 'uncertain'], true)) {
                $journal = self::recover($journal);
                self::save_journal($context, $journal);
                if ($journal['state'] === 'uncertain') {
                    return self::response(['draft' => self::public_journal($journal),
                        'message' => 'Der Ausgang des Speichervorgangs ist noch unklar. Es wird kein zweiter Beitrag angelegt. Bitte die Beitragsliste prüfen.']);
                }
            }
            if (!empty($journal['post_id'])) return self::receipt($context, $journal);
            if (!in_array($journal['state'], ['preparing', 'prepared'], true)) {
                return self::error('assistant_save_in_progress', 'Dieser Vorgang muss zuerst geprüft werden.', 409);
            }
            // Revalidate the personal central authority and freeze the exact
            // revision immediately before every attempted local insertion.
            $prepared = self::grant_remote($context, 'prepare-draft', $body);
            if (is_wp_error($prepared)) return $prepared;
            if (get_option($lock, '') !== $lease) {
                return self::error('assistant_save_in_progress', 'Der Speichervorgang wird bereits von einem anderen Aufruf geprüft.', 409);
            }
            $proposal = $prepared['proposal'] ?? null;
            if (!self::valid_id($prepared['operation_id'] ?? null) || !self::valid_id($prepared['thread_id'] ?? null) ||
                !self::valid_proposal($proposal) || $proposal['proposal_id'] !== $body['proposal_id'] ||
                $proposal['revision'] !== $body['revision'] || ($proposal['state'] ?? '') !== 'saving' ||
                (isset($journal['operation_id']) && $journal['operation_id'] !== $prepared['operation_id']) ||
                !empty($proposal['post_id'])) {
                return self::error('assistant_proposal_changed', 'Der aktuelle Speichervorgang passt nicht zu diesem Vorschlag.', 409);
            }
            $fields = self::post_fields($proposal, $context['actor']['user_id']);
            if (isset($journal['fields']) && $journal['fields'] !== $fields) {
                return self::error('assistant_proposal_changed', 'Der Vorschlag hat sich geändert. Bitte die neue Fassung prüfen.', 409);
            }
            $journal['operation_id'] = $prepared['operation_id'];
            $journal['thread_id'] = $prepared['thread_id'];
            $journal['fields'] = $fields;
            $journal['state'] = 'prepared';
            self::save_journal($context, $journal);
            // A lease can expire while a remote authority check is running.
            if (get_option($lock, '') !== $lease) return self::error('assistant_save_in_progress', 'Der Speichervorgang wird bereits geprüft.', 409);
            $current = self::context();
            if (is_wp_error($current) || $current['actor'] !== $context['actor'] ||
                $current['binding']['fingerprint'] !== $context['binding']['fingerprint'] ||
                !hash_equals($current['session']['grant'], $context['session']['grant']) ||
                self::authorize($request) !== true || !self::can_create_post()) {
                return self::error('assistant_context_changed', 'Verbindung oder Berechtigung haben sich geändert. Es wurde kein Beitrag angelegt.', 409);
            }
            $journal['state'] = 'creating';
            self::save_journal($context, $journal);
            $postarr = $fields + ['meta_input' => [self::OPERATION_META => $journal['operation_id']]];
            $post_id = wp_insert_post(wp_slash($postarr), true);
            if (is_wp_error($post_id) || (int) $post_id <= 0) {
                // A failed/unknown write is reconciled, never blindly retried.
                $journal = self::recover($journal);
                self::save_journal($context, $journal);
                return self::response(['draft' => self::public_journal($journal),
                    'message' => 'Der Speichervorgang konnte nicht sicher bestätigt werden. Bitte den Status erneut prüfen.']);
            }
            $journal['post_id'] = (int) $post_id;
            $journal['state'] = self::readback($journal) ? 'saved' : 'mismatch';
            self::save_journal($context, $journal);
            return self::receipt($context, $journal);
        } catch (Throwable $error) {
            return self::storage_error();
        } finally {
            self::release($lock, $lease);
        }
    }

    private static function receipt(array $context, array $journal) {
        if (!self::readback($journal)) {
            $journal['state'] = 'mismatch';
            $journal['history'] = 'mismatch';
            self::save_journal($context, $journal);
            return self::response(['draft' => self::public_journal($journal),
                'message' => 'Der gespeicherte Beitrag weicht vom bestätigten Entwurf ab. Bitte im Editor prüfen.']);
        }
        if ($journal['state'] === 'verified') return self::response(['draft' => self::public_journal($journal)]);
        $result = self::grant_remote($context, 'receipt', [
            'operation_id' => $journal['operation_id'], 'proposal_id' => $journal['proposal_id'],
            'revision' => $journal['revision'], 'request_id' => $journal['request_id'],
            'post_id' => $journal['post_id'],
        ]);
        if (is_wp_error($result)) {
            $journal['state'] = 'saved';
            $journal['history'] = 'pending';
            self::save_journal($context, $journal);
            return self::response(['draft' => self::public_journal($journal),
                'message' => 'Der Entwurf ist in WordPress gespeichert. Die Bestätigung im Harika-Verlauf steht noch aus.']);
        }
        $verification = $result['verification'] ?? '';
        if (($result['proposal_id'] ?? '') !== $journal['proposal_id'] ||
            ($result['revision'] ?? 0) !== $journal['revision'] ||
            ($result['post_id'] ?? 0) !== $journal['post_id'] ||
            !in_array($verification, ['verified', 'readback-pending', 'mismatch'], true) ||
            ($verification === 'verified' && ($result['status'] ?? '') !== 'draft')) {
            $verification = 'readback-pending';
        }
        $journal['state'] = $verification === 'verified' ? 'verified' : ($verification === 'mismatch' ? 'mismatch' : 'saved');
        $journal['history'] = $verification === 'verified' ? 'confirmed' : ($verification === 'mismatch' ? 'mismatch' : 'pending');
        self::save_journal($context, $journal);
        return self::response(['draft' => self::public_journal($journal)]);
    }

    public static function disconnect($request) {
        $allowed = self::authorize($request);
        if ($allowed !== true) return $allowed;
        if (self::body($request) !== []) return self::error('assistant_input_invalid', 'Ungültiger Auftrag.', 400);
        $actor = self::actor();
        self::clear_personal_session($actor);
        return self::response(['disconnected' => true]);
    }

    private static function clear_personal_session(array $actor): void {
        $key = self::SESSION_PREFIX . self::actor_key($actor);
        try { $session = self::unseal(get_transient($key)); }
        catch (Throwable $error) { $session = []; }
        delete_transient($key);
        delete_transient(self::INTENT_PREFIX . self::actor_key($actor));
        if (is_string($session['grant'] ?? null) && $session['grant'] !== '') {
            self::remote('disconnect', [], $session['grant'], 2);
        }
    }

    public static function logout($user_id): void {
        $token = (string) wp_get_session_token();
        if ((int) $user_id <= 0 || $token === '') return;
        self::clear_personal_session([
            'user_id' => (int) $user_id, 'session_hash' => hash('sha256', $token),
            'blog_id' => (int) get_current_blog_id(),
        ]);
    }

    private static function screen_allowed(): bool {
        $screen = get_current_screen();
        return is_object($screen) && ($screen->id ?? '') === 'edit-post' &&
            ($screen->post_type ?? '') === 'post' && current_user_can('edit_posts') && !is_network_admin();
    }

    public static function enqueue(): void {
        if (!self::screen_allowed()) return;
        wp_enqueue_style('harika-admin-assistant', plugins_url('assets/harika-admin-assistant.css', HARIKA_CONNECTOR_FILE), [], HARIKA_CONNECTOR_VERSION);
        wp_enqueue_script('harika-admin-assistant', plugins_url('assets/harika-admin-assistant.js', HARIKA_CONNECTOR_FILE), [], HARIKA_CONNECTOR_VERSION, true);
    }

    public static function render(): void {
        if (!self::screen_allowed()) return;
        ?>
        <div id="harika-admin-assistant" data-rest-url="<?php echo esc_url(rest_url(self::NAMESPACE . '/assistant/')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>">
            <button type="button" class="button harika-assistant-launch" data-harika-open aria-expanded="false" aria-controls="harika-assistant-panel">Mit Harika arbeiten</button>
            <section id="harika-assistant-panel" class="harika-assistant-panel" aria-labelledby="harika-assistant-title" hidden>
                <header class="harika-assistant-header">
                    <div class="harika-assistant-brand"><img src="<?php echo esc_url(plugins_url('assets/harika-icon.svg', HARIKA_CONNECTOR_FILE)); ?>" alt="" width="32" height="32"><div><p class="harika-assistant-eyebrow">Beiträge</p><h2 id="harika-assistant-title">Mit Harika arbeiten</h2></div></div>
                    <button type="button" class="button-link" data-harika-close aria-label="Harika schließen">Schließen</button>
                </header>
                <div class="harika-assistant-body">
                    <p class="harika-assistant-website" data-harika-website></p>
                    <p role="status" aria-live="polite" data-harika-status>Harika wird geladen.</p>
                    <div data-harika-connection hidden>
                        <p data-harika-connection-message></p>
                        <button type="button" class="button button-primary" data-harika-connect>Persönlich mit Harika verbinden</button>
                        <a class="button" data-harika-settings hidden>Website verbinden</a>
                    </div>
                    <div data-harika-workspace hidden>
                        <div class="harika-assistant-history" data-harika-history aria-label="Arbeitsverlauf"></div>
                        <article class="harika-assistant-proposal" data-harika-proposal hidden>
                            <p class="harika-assistant-eyebrow" data-harika-revision>Vorschlag</p>
                            <h3 data-harika-proposal-title></h3>
                            <p class="harika-assistant-excerpt" data-harika-proposal-excerpt></p>
                            <div class="harika-assistant-content" data-harika-proposal-content></div>
                            <p class="harika-assistant-draft-status" data-harika-draft-status></p>
                            <div class="harika-assistant-actions">
                                <button type="button" class="button button-primary" data-harika-save>Als Entwurf anlegen</button>
                                <a class="button button-primary" data-harika-editor hidden>Entwurf bearbeiten</a>
                                <button type="button" class="button" data-harika-receipt hidden>Bestätigung erneut prüfen</button>
                            </div>
                        </article>
                        <form data-harika-form>
                            <label for="harika-assistant-scope">KI-Zugang</label>
                            <select id="harika-assistant-scope" data-harika-scope required><option value="">Bitte auswählen</option></select>
                            <p class="description" data-harika-model></p>
                            <label for="harika-assistant-instruction">Dein Auftrag</label>
                            <textarea id="harika-assistant-instruction" data-harika-instruction rows="5" maxlength="4000" placeholder="Erstelle einen Beitrag über … oder überarbeite den Vorschlag." required></textarea>
                            <p class="description">Harika erstellt zuerst einen Vorschlag. Du entscheidest, wann daraus ein WordPress-Entwurf wird.</p>
                            <div class="harika-assistant-actions">
                                <button type="submit" class="button button-primary" data-harika-send>Vorschlag erstellen</button>
                                <button type="button" class="button" data-harika-cancel hidden>Auftrag abbrechen</button>
                            </div>
                        </form>
                    </div>
                    <div class="harika-assistant-actions harika-assistant-secondary">
                        <button type="button" class="button" data-harika-retry hidden>Status erneut prüfen</button>
                        <button type="button" class="button-link" data-harika-disconnect hidden>Persönliche Verbindung trennen</button>
                    </div>
                </div>
            </section>
        </div>
        <?php
    }

    private static function response(array $data, int $status = 200) {
        $response = new WP_REST_Response(['data' => $data, 'error' => null], $status);
        $response->header('Cache-Control', 'no-store');
        $response->header('Vary', 'Cookie');
        return $response;
    }

    private static function error(string $code, string $message, int $status) {
        return new WP_Error($code, $message, ['status' => $status]);
    }

    private static function storage_error() {
        return self::error('harika_assistant_storage', 'Der Arbeitsstand konnte nicht sicher gespeichert werden. Bitte den Status prüfen.', 503);
    }

    private static function random(): string {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function challenge(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
