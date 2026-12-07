<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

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
    public function __construct($data, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
}
class Test_Request implements ArrayAccess {
    private $params;
    private $query;
    public function __construct($params = [], $query = []) {
        $this->params = $params;
        $this->query = $query;
    }
    public function get_param($name) { return $this->query[$name] ?? null; }
    public function get_query_params() { return $this->query; }
    public function get_json_params() { return []; }
    public function offsetExists($offset): bool { return array_key_exists($offset, $this->params); }
    public function offsetGet($offset) { return $this->params[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->params[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->params[$offset]); }
}

class Harika_Control {
    public static function authorize($request) { return true; }
}

function add_action(...$args): void {}
function register_rest_route(...$args): void {}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); }
function sanitize_textarea_field($value): string { return trim((string) $value); }
function sanitize_key($value): string { return strtolower((string) preg_replace('/[^a-z0-9._-]/i', '', (string) $value)); }
function sanitize_title($value): string { return strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) $value), '-')); }
function wp_kses_post($value): string { return (string) $value; }
function get_transient($key) { return false; }
function set_transient($key, $value, $ttl): bool { return true; }
function get_post_type_object($type) { return null; }
function wp_insert_post($data, $wp_error = false) { return 0; }
function get_post($id) { return null; }
function get_permalink($id): string { return ''; }
function get_post_mime_type($id): string { return ''; }
function wp_get_attachment_url($id): string { return ''; }
function get_post_meta($id, $key, $single = false) { return ''; }
function wp_get_attachment_metadata($id): array { return []; }

$GLOBALS['ccf_terms'] = [
    7 => (object) [
        'term_id' => 7,
        'taxonomy' => 'product_cat',
        'name' => 'Schuhe',
        'slug' => 'schuhe',
        'parent' => 0,
        'count' => 3,
    ],
];

function get_taxonomy($name) {
    if ($name !== 'product_cat') {
        return false;
    }
    return (object) [
        'name' => 'product_cat',
        'label' => 'Product categories',
        'public' => true,
        'hierarchical' => true,
        'object_type' => ['product'],
    ];
}
function get_term($term_id, $taxonomy = '') {
    $term = $GLOBALS['ccf_terms'][(int) $term_id] ?? null;
    if (!$term || ($taxonomy !== '' && $term->taxonomy !== $taxonomy)) {
        return new WP_Error('invalid_term', 'Missing term');
    }
    return $term;
}
function get_terms($args) {
    $taxonomy = $args['taxonomy'] ?? '';
    $items = [];
    foreach ($GLOBALS['ccf_terms'] as $term) {
        if ($term->taxonomy === $taxonomy) {
            $items[] = $term;
        }
    }
    return $items;
}
function wp_count_terms($args) {
    return count(get_terms($args));
}
function get_term_link($term) {
    if (is_wp_error($term) || !is_object($term)) {
        return new WP_Error('invalid_term', 'Missing term');
    }
    if (($term->slug ?? '') === 'broken') {
        return new WP_Error('no_link', 'Cannot resolve');
    }
    return 'https://shop.example/product-category/' . (string) $term->slug . '/';
}
function term_exists($term, $taxonomy = '') { return 0; }
function wp_insert_term($name, $taxonomy, $args = []) {
    return new WP_Error('disabled', 'Write path unused in this test');
}

require __DIR__ . '/../wordpress/includes/class-harika-content-admin.php';

$listed = Harika_Content_Admin::terms(new Test_Request(['taxonomy' => 'product_cat'], ['page' => 1, 'per_page' => 20]));
if (!$listed instanceof WP_REST_Response || $listed->status !== 200) {
    throw new RuntimeException('Term list failed.');
}
$items = $listed->data['data']['items'] ?? null;
if (!is_array($items) || count($items) !== 1) {
    throw new RuntimeException('Expected one product_cat term.');
}
$item = $items[0];
if (($item['id'] ?? null) !== 7 || ($item['taxonomy'] ?? null) !== 'product_cat') {
    throw new RuntimeException('Listed term identity mismatch.');
}
if (($item['permalink'] ?? null) !== 'https://shop.example/product-category/schuhe/') {
    throw new RuntimeException('Listed term permalink missing or incorrect.');
}

$single = Harika_Content_Admin::term(new Test_Request(['taxonomy' => 'product_cat', 'term_id' => 7]));
if (!$single instanceof WP_REST_Response || $single->status !== 200) {
    throw new RuntimeException('Single term read failed.');
}
$term = $single->data['data']['term'] ?? null;
if (!is_array($term) || ($term['permalink'] ?? null) !== 'https://shop.example/product-category/schuhe/') {
    throw new RuntimeException('Single term permalink missing or incorrect.');
}

$missing = Harika_Content_Admin::term(new Test_Request(['taxonomy' => 'product_cat', 'term_id' => 99]));
if (!$missing instanceof WP_Error || $missing->code !== 'ccf_term_not_found') {
    throw new RuntimeException('Missing term was not rejected.');
}

$GLOBALS['ccf_terms'][8] = (object) [
    'term_id' => 8,
    'taxonomy' => 'product_cat',
    'name' => 'Broken',
    'slug' => 'broken',
    'parent' => 0,
    'count' => 0,
];
$broken = Harika_Content_Admin::term(new Test_Request(['taxonomy' => 'product_cat', 'term_id' => 8]));
$brokenTerm = $broken instanceof WP_REST_Response ? ($broken->data['data']['term'] ?? null) : null;
if (!is_array($brokenTerm) || ($brokenTerm['permalink'] ?? null) !== '') {
    throw new RuntimeException('Unresolved term link must be an empty permalink, never invented.');
}

echo "WordPress taxonomy term permalink snapshot passed.\n";
