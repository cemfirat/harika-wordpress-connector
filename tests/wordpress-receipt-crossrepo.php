<?php
/** Offline signed GET bridge; synthetic ordinary change setup uses the real
 * connector against WordPress stubs. No actual installation or network. */
declare(strict_types=1);
require __DIR__ . '/wordpress-control.php';

$input = json_decode((string) stream_get_contents(STDIN), true);
$url = parse_url((string) ($input['url'] ?? ''));
if (($input['method'] ?? '') !== 'GET' || !is_array($url) ||
    ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== 'customer.example' ||
    ($url['path'] ?? '') !== '/wp-json/ccf-sites/v1/changes/receipt') {
    throw new RuntimeException('Unexpected receipt fixture method/route/host.');
}
parse_str((string) ($url['query'] ?? ''), $query);
$headers = [];
foreach (($input['headers'] ?? []) as $key => $value) $headers[strtolower((string) $key)] = (string) $value;

// Seed one ordinary applied change, independent of the incoming GET.
$command = ['operation' => 'seo.update', 'target' => ['post_id' => 42], 'changes' => ['rank_math_title' => 'Synthetic receipt title']];
$plan_response = Harika_Control::preview(new Test_Request('POST', '/ccf-sites/v1/changes/preview', json_encode($command, JSON_THROW_ON_ERROR)));
$plan = $plan_response->data['data']['preview'] ?? null;
if (!is_array($plan)) throw new RuntimeException('Synthetic receipt fixture preview failed.');
$applied = Harika_Control::apply(new Test_Request('POST', '/ccf-sites/v1/changes/apply', json_encode($command + [
    'approval_id' => 'receipt-crossrepo-approval', 'idempotency_key' => 'receipt-crossrepo-key',
    'expected_before_checksum' => $plan['before_checksum'],
], JSON_THROW_ON_ERROR)));
if (!$applied instanceof WP_REST_Response || $applied->status !== 201) throw new RuntimeException('Synthetic receipt fixture apply failed.');
$writes = $GLOBALS['wpdb']->writes;
$schema = $GLOBALS['ccf_schema_writes'] ?? 0;
$post = $GLOBALS['ccf_post']; $meta = $GLOBALS['ccf_meta'];
$request = new Test_Request('GET', '/ccf-sites/v1/changes/receipt', '', $headers, $query);
$authorized = Harika_Control::authorize($request);
$response = $authorized === true ? Harika_Control::receipt($request) : $authorized;
if ($GLOBALS['wpdb']->writes !== $writes || ($GLOBALS['ccf_schema_writes'] ?? 0) !== $schema ||
    $GLOBALS['ccf_post'] !== $post || $GLOBALS['ccf_meta'] !== $meta) throw new RuntimeException('Receipt request changed the synthetic site.');
$result = [
    'status' => $response instanceof WP_REST_Response ? $response->status : (int) ($response->data['status'] ?? 503),
    'body' => $response instanceof WP_REST_Response ? $response->data : ['code' => $response->code ?? 'fixture_error'],
    'applyBody' => $applied->data,
    'checksums' => ['beforeChecksum' => $plan['before_checksum'], 'afterChecksum' => $plan['after_checksum']],
];
echo 'HARIKA_RECEIPT_CROSS_REPO_JSON:' . json_encode($result, JSON_THROW_ON_ERROR) . "\n";
