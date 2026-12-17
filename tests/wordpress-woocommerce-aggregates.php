<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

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
class Test_Request {
    private $query;
    public function __construct(array $query = []) { $this->query = $query; }
    public function get_param($name) { return $this->query[$name] ?? null; }
}
class Harika_Control {
    public static function authorize($request) { return true; }
}

$GLOBALS['ccf_routes'] = [];
function add_action(...$args): void {}
function register_rest_route($namespace, $route, $args): void { $GLOBALS['ccf_routes'][$namespace . $route] = $args; }
function is_wp_error($value): bool { return $value instanceof WP_Error; }

$GLOBALS['ccf_post_types'] = [];
function post_type_exists($type): bool { return in_array($type, $GLOBALS['ccf_post_types'], true); }

$GLOBALS['ccf_coupons'] = [
    ['status' => 'publish', 'code' => 'SECRETCODE10', 'expires' => 0],
    ['status' => 'publish', 'code' => 'SECRETCODE20', 'expires' => 1000],
    ['status' => 'publish', 'code' => 'SECRETCODE30', 'expires' => 4102444800],
    ['status' => 'publish', 'code' => 'SECRETCODE40', 'expires' => 4102444800],
    ['status' => 'draft', 'code' => 'SECRETCODE50', 'expires' => 1000],
    ['status' => 'trash', 'code' => 'SECRETCODE60', 'expires' => 0],
    ['status' => 'pending', 'code' => 'SECRETCODE70', 'expires' => 0],
];

function wp_count_posts($type) {
    if ($type !== 'shop_coupon') {
        throw new RuntimeException('Unexpected post type counted: ' . $type);
    }
    $counts = new stdClass();
    foreach ($GLOBALS['ccf_coupons'] as $coupon) {
        $status = $coupon['status'];
        $counts->$status = ($counts->$status ?? 0) + 1;
    }
    return $counts;
}

class WP_Query {
    public $found_posts = 0;
    public function __construct(array $args) {
        if (($args['post_type'] ?? '') !== 'shop_coupon' || ($args['fields'] ?? '') !== 'ids' || ($args['posts_per_page'] ?? 0) !== 1) {
            throw new RuntimeException('Coupon query must be an ids-only count of shop_coupon.');
        }
        $clauses = array_values(array_filter($args['meta_query'] ?? [], 'is_array'));
        foreach ($GLOBALS['ccf_coupons'] as $coupon) {
            if ($coupon['status'] !== ($args['post_status'] ?? '')) {
                continue;
            }
            $match = true;
            foreach ($clauses as $clause) {
                if (($clause['key'] ?? '') !== 'date_expires' || ($clause['type'] ?? '') !== 'NUMERIC') {
                    throw new RuntimeException('Unexpected meta clause.');
                }
                $value = $coupon['expires'];
                $threshold = $clause['value'];
                $match = $match && match ($clause['compare']) {
                    '>' => $value > $threshold,
                    '<' => $value < $threshold,
                    '>=' => $value >= $threshold,
                    default => throw new RuntimeException('Unexpected compare.'),
                };
            }
            if ($match) {
                $this->found_posts++;
            }
        }
    }
}

class Test_Wpdb {
    public $comments = 'wp_comments';
    public $commentmeta = 'wp_commentmeta';
    public $posts = 'wp_posts';
    public $queries = [];
    public $fail = false;
    public function prepare($sql, ...$args) {
        foreach ($args as $arg) {
            $sql = preg_replace('/%d/', (string) (int) $arg, $sql, 1);
        }
        return $sql;
    }
    public function get_row($sql, $output) {
        $this->queries[] = $sql;
        if ($this->fail) {
            return null;
        }
        $rows = self::aggregate();
        $totals = ['products' => count($rows), 'approved' => 0, 'pending' => 0, 'rated_count' => 0, 'rating_sum' => 0];
        foreach ($rows as $row) {
            foreach (['approved', 'pending', 'rated_count', 'rating_sum'] as $key) {
                $totals[$key] += $row[$key];
            }
        }
        return $totals;
    }
    public function get_results($sql, $output) {
        $this->queries[] = $sql;
        if ($this->fail) {
            return null;
        }
        preg_match('/LIMIT (\d+) OFFSET (\d+)/', $sql, $m);
        return array_slice(array_values(self::aggregate()), (int) $m[2], (int) $m[1]);
    }
    private static function aggregate(): array {
        $reviews = [
            [11, '1', 5], [11, '1', 4], [11, '0', 1], [11, '1', null],
            [12, '0', 3],
            [13, '1', 3], [13, '1', 4],
        ];
        $rows = [];
        foreach ($reviews as [$product, $approved, $rating]) {
            $rows[$product] ??= ['product_id' => $product, 'approved' => 0, 'pending' => 0, 'rated_count' => 0, 'rating_sum' => 0];
            if ($approved === '1') {
                $rows[$product]['approved']++;
                if ($rating !== null) {
                    $rows[$product]['rated_count']++;
                    $rows[$product]['rating_sum'] += $rating;
                }
            } else {
                $rows[$product]['pending']++;
            }
        }
        ksort($rows);
        return $rows;
    }
}
$wpdb = new Test_Wpdb();

function assert_error($result, string $code, int $status, string $label): void {
    if (!$result instanceof WP_Error || $result->code !== $code || ($result->data['status'] ?? null) !== $status) {
        throw new RuntimeException($label . ' must fail closed with ' . $code . '.');
    }
}

require __DIR__ . '/../wordpress/includes/class-harika-woocommerce.php';

Harika_WooCommerce::register_routes();
foreach (['ccf-sites/v1/woocommerce/coupons/summary', 'ccf-sites/v1/woocommerce/reviews/summary'] as $route) {
    $args = $GLOBALS['ccf_routes'][$route] ?? null;
    if (!is_array($args) || $args['methods'] !== 'GET' || $args['permission_callback'] !== [Harika_Control::class, 'authorize']) {
        throw new RuntimeException($route . ' must be a GET route behind the signed control boundary.');
    }
}
if (count($GLOBALS['ccf_routes']) !== 2) {
    throw new RuntimeException('Only the two read-only aggregate routes may be registered.');
}

// WooCommerce inactive: fail closed, even when the post types happen to exist.
assert_error(Harika_WooCommerce::coupon_summary(new Test_Request()), 'ccf_woocommerce_inactive', 409, 'Coupon summary without WooCommerce');
assert_error(Harika_WooCommerce::review_summary(new Test_Request()), 'ccf_woocommerce_inactive', 409, 'Review summary without WooCommerce');
$GLOBALS['ccf_post_types'] = ['shop_coupon', 'product'];
assert_error(Harika_WooCommerce::coupon_summary(new Test_Request()), 'ccf_woocommerce_inactive', 409, 'Coupon summary without WooCommerce class');

eval('class WooCommerce {}');

// WooCommerce active but the source post type is missing.
$GLOBALS['ccf_post_types'] = ['product'];
assert_error(Harika_WooCommerce::coupon_summary(new Test_Request()), 'ccf_woocommerce_inactive', 409, 'Coupon summary without shop_coupon');
$GLOBALS['ccf_post_types'] = ['shop_coupon'];
assert_error(Harika_WooCommerce::review_summary(new Test_Request()), 'ccf_woocommerce_inactive', 409, 'Review summary without product');
$GLOBALS['ccf_post_types'] = ['shop_coupon', 'product'];

$coupons = Harika_WooCommerce::coupon_summary(new Test_Request());
if (!$coupons instanceof WP_REST_Response || $coupons->status !== 200 || $coupons->data['error'] !== null) {
    throw new RuntimeException('Coupon summary failed.');
}
$data = $coupons->data['data'];
$expectedStatuses = ['publish' => 4, 'draft' => 1, 'pending' => 1, 'private' => 0, 'future' => 0, 'trash' => 1];
if ($data['statuses'] !== $expectedStatuses) {
    throw new RuntimeException('Coupon status counts are wrong: ' . json_encode($data['statuses']));
}
$expectedPublished = ['total' => 4, 'with_expiry' => 3, 'without_expiry' => 1, 'expired' => 1, 'expiring_later' => 2];
if ($data['published'] !== $expectedPublished) {
    throw new RuntimeException('Published coupon expiry counts are wrong: ' . json_encode($data['published']));
}
if (($data['source'] ?? '') !== 'woocommerce' || !preg_match('/^\d{4}-\d{2}-\d{2}T/', (string) ($data['generated_at'] ?? ''))) {
    throw new RuntimeException('Coupon summary must name its source and generation time.');
}
$encoded = json_encode($coupons->data);
if (strpos($encoded, 'SECRETCODE') !== false) {
    throw new RuntimeException('Coupon summary must never contain coupon codes.');
}
$allowedKeys = ['source', 'generated_at', 'statuses', 'published'];
if (array_keys($data) !== $allowedKeys) {
    throw new RuntimeException('Coupon summary exposes unexpected fields: ' . implode(',', array_keys($data)));
}

$reviews = Harika_WooCommerce::review_summary(new Test_Request());
if (!$reviews instanceof WP_REST_Response || $reviews->status !== 200) {
    throw new RuntimeException('Review summary failed.');
}
$data = $reviews->data['data'];
$items = $data['items'];
if (count($items) !== 3 || array_column($items, 'product_id') !== [11, 12, 13]) {
    throw new RuntimeException('Review summary must list products with reviews by ID.');
}
if ($items[0] !== ['product_id' => 11, 'approved' => 3, 'pending' => 1, 'rated_count' => 2, 'average_rating' => 4.5]) {
    throw new RuntimeException('Product 11 aggregate is wrong: ' . json_encode($items[0]));
}
if ($items[1] !== ['product_id' => 12, 'approved' => 0, 'pending' => 1, 'rated_count' => 0, 'average_rating' => null]) {
    throw new RuntimeException('Pending-only product must have no average rating: ' . json_encode($items[1]));
}
if ($items[2]['average_rating'] !== 3.5) {
    throw new RuntimeException('Product 13 average is wrong.');
}
$expectedTotals = ['products_with_reviews' => 3, 'approved' => 5, 'pending' => 2, 'rated_count' => 4, 'average_rating' => 4.0];
if ($data['totals'] !== $expectedTotals) {
    throw new RuntimeException('Review totals are wrong: ' . json_encode($data['totals']));
}
if ($data['pagination'] !== ['page' => 1, 'per_page' => 50, 'total' => 3]) {
    throw new RuntimeException('Review pagination is wrong: ' . json_encode($data['pagination']));
}

$paged = Harika_WooCommerce::review_summary(new Test_Request(['page' => 2, 'per_page' => 2]));
if (array_column($paged->data['data']['items'], 'product_id') !== [13] || $paged->data['data']['pagination'] !== ['page' => 2, 'per_page' => 2, 'total' => 3]) {
    throw new RuntimeException('Review pagination offset is wrong.');
}
$capped = Harika_WooCommerce::review_summary(new Test_Request(['per_page' => 5000]));
if ($capped->data['data']['pagination']['per_page'] !== 100) {
    throw new RuntimeException('per_page must be capped at 100.');
}

$sql = implode("\n", $wpdb->queries);
if (strpos($sql, "comment_type = 'review'") === false || strpos($sql, "meta_key = 'rating'") === false || strpos($sql, "post_type = 'product'") === false) {
    throw new RuntimeException('Review query must read real review comments and rating metadata for products only.');
}
if (strpos($sql, 'LIMIT 2 OFFSET 2') === false) {
    throw new RuntimeException('Review query must be paginated in SQL.');
}
foreach (['comment_content', 'comment_author', 'comment_author_email', 'comment_author_IP', 'user_id'] as $forbidden) {
    if (stripos($sql, $forbidden) !== false) {
        throw new RuntimeException('Review query must not touch ' . $forbidden . '.');
    }
}
$encoded = json_encode($reviews->data);
foreach (['comment_content', 'author', 'email', 'ip'] as $forbidden) {
    if (stripos($encoded, '"' . $forbidden) !== false) {
        throw new RuntimeException('Review summary must not expose ' . $forbidden . '.');
    }
}

$wpdb->fail = true;
assert_error(Harika_WooCommerce::review_summary(new Test_Request()), 'ccf_woocommerce_source_missing', 409, 'Review summary with a failing source');

echo "WordPress WooCommerce aggregates passed.\n";
