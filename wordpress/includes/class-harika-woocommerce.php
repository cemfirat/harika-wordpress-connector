<?php

defined('ABSPATH') || exit;

/**
 * Read-only WooCommerce aggregates for Harika (#124 W5-b).
 *
 * Both routes sit behind the signed control boundary. They only report counts
 * and averages taken from real WooCommerce data. They never return coupon
 * codes, review bodies, reviewer identity, revenue or any effect claim, and
 * they fail closed when WooCommerce or the underlying source is missing.
 */
final class Harika_WooCommerce {
    private const REST_NAMESPACE = 'ccf-sites/v1';
    private const COUPON_POST_TYPE = 'shop_coupon';
    private const PRODUCT_POST_TYPE = 'product';
    private const COUPON_STATUSES = ['publish', 'draft', 'pending', 'private', 'future', 'trash'];
    private const MAX_PER_PAGE = 100;
    private const DEFAULT_PER_PAGE = 50;

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void {
        $read = [
            'methods' => 'GET',
            'permission_callback' => [Harika_Control::class, 'authorize'],
        ];
        register_rest_route(self::REST_NAMESPACE, '/woocommerce/coupons/summary', $read + [
            'callback' => [self::class, 'coupon_summary'],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/woocommerce/reviews/summary', $read + [
            'callback' => [self::class, 'review_summary'],
        ]);
    }

    public static function coupon_summary($request = null) {
        $gate = self::require_source(self::COUPON_POST_TYPE);
        if (is_wp_error($gate)) {
            return $gate;
        }
        if (!function_exists('wp_count_posts') || !class_exists('WP_Query')) {
            return self::error('ccf_woocommerce_source_missing', 'The coupon source is unavailable.', 409);
        }

        $counts = wp_count_posts(self::COUPON_POST_TYPE);
        if (!is_object($counts)) {
            return self::error('ccf_woocommerce_source_missing', 'The coupon source is unavailable.', 409);
        }
        $statuses = [];
        foreach (self::COUPON_STATUSES as $status) {
            $statuses[$status] = isset($counts->$status) ? max(0, (int) $counts->$status) : 0;
        }

        $now = time();
        $with_expiry = self::count_published_coupons([
            ['key' => 'date_expires', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'],
        ]);
        $expired = self::count_published_coupons([
            'relation' => 'AND',
            ['key' => 'date_expires', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'],
            ['key' => 'date_expires', 'value' => $now, 'compare' => '<', 'type' => 'NUMERIC'],
        ]);
        $expiring = self::count_published_coupons([
            ['key' => 'date_expires', 'value' => $now, 'compare' => '>=', 'type' => 'NUMERIC'],
        ]);
        $published = $statuses['publish'];

        return self::response([
            'source' => 'woocommerce',
            'generated_at' => gmdate('c', $now),
            'statuses' => $statuses,
            'published' => [
                'total' => $published,
                'with_expiry' => $with_expiry,
                'without_expiry' => max(0, $published - $with_expiry),
                'expired' => $expired,
                'expiring_later' => $expiring,
            ],
        ]);
    }

    public static function review_summary($request = null) {
        $gate = self::require_source(self::PRODUCT_POST_TYPE);
        if (is_wp_error($gate)) {
            return $gate;
        }
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->comments, $wpdb->commentmeta, $wpdb->posts)) {
            return self::error('ccf_woocommerce_source_missing', 'The review source is unavailable.', 409);
        }

        $page = 1;
        $per_page = self::DEFAULT_PER_PAGE;
        if (is_object($request) && method_exists($request, 'get_param')) {
            $page = max(1, (int) $request->get_param('page'));
            $per_page = (int) $request->get_param('per_page');
            $per_page = $per_page < 1 ? self::DEFAULT_PER_PAGE : min(self::MAX_PER_PAGE, $per_page);
        }
        $offset = ($page - 1) * $per_page;

        $from = "FROM {$wpdb->comments} c
            INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID AND p.post_type = 'product'
            LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = 'rating'
            WHERE c.comment_type = 'review' AND c.comment_approved IN ('1', '0')";
        $metrics = "SUM(CASE WHEN c.comment_approved = '1' THEN 1 ELSE 0 END) AS approved,
            SUM(CASE WHEN c.comment_approved = '0' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN c.comment_approved = '1' AND m.meta_value + 0 BETWEEN 1 AND 5 THEN 1 ELSE 0 END) AS rated_count,
            SUM(CASE WHEN c.comment_approved = '1' AND m.meta_value + 0 BETWEEN 1 AND 5 THEN m.meta_value + 0 ELSE 0 END) AS rating_sum";

        $totals_row = $wpdb->get_row("SELECT COUNT(DISTINCT c.comment_post_ID) AS products, {$metrics} {$from}", ARRAY_A);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.comment_post_ID AS product_id, {$metrics} {$from} GROUP BY c.comment_post_ID ORDER BY c.comment_post_ID ASC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ), ARRAY_A);
        if (!is_array($totals_row) || !is_array($rows)) {
            return self::error('ccf_woocommerce_source_missing', 'The review source is unavailable.', 409);
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = ['product_id' => (int) $row['product_id']] + self::review_metrics($row);
        }

        return self::response([
            'source' => 'woocommerce',
            'generated_at' => gmdate('c'),
            'totals' => ['products_with_reviews' => (int) ($totals_row['products'] ?? 0)] + self::review_metrics($totals_row),
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $per_page,
                'total' => (int) ($totals_row['products'] ?? 0),
            ],
        ]);
    }

    private static function review_metrics(array $row): array {
        $rated = max(0, (int) ($row['rated_count'] ?? 0));
        return [
            'approved' => max(0, (int) ($row['approved'] ?? 0)),
            'pending' => max(0, (int) ($row['pending'] ?? 0)),
            'rated_count' => $rated,
            'average_rating' => $rated > 0 ? round(((float) ($row['rating_sum'] ?? 0)) / $rated, 2) : null,
        ];
    }

    private static function count_published_coupons(array $meta_query): int {
        $query = new WP_Query([
            'post_type' => self::COUPON_POST_TYPE,
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => 1,
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
            'meta_query' => $meta_query,
        ]);
        return max(0, (int) $query->found_posts);
    }

    private static function require_source(string $post_type) {
        if (!class_exists('WooCommerce') || !function_exists('post_type_exists') || !post_type_exists($post_type)) {
            return self::error('ccf_woocommerce_inactive', 'WooCommerce is not active on this website.', 409);
        }
        return true;
    }

    private static function response(array $data, int $status = 200) {
        return new WP_REST_Response(['data' => $data, 'error' => null], $status);
    }

    private static function error(string $code, string $message, int $status) {
        return new WP_Error($code, $message, ['status' => $status]);
    }
}
