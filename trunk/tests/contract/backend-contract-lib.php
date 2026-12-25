<?php
/**
 * Plugin <-> MetisBot backend contract fixtures (no network, no live backend).
 *
 * Builds every request the plugin sends to the MetisBot platform by running the real plugin
 * code paths (pairing, queued webhooks, health report, remote log) inside the existing
 * WordPress/WooCommerce harness, and captures them at wp_remote_post(). The captured method,
 * URL, headers and exact body are the golden fixture the backend test replays against its real
 * controllers. The pairing answer the plugin receives is the backend-produced fixture
 * (fixtures/backend-responses.json), so the webhook/log/health URLs in the requests come from
 * the backend's own pairing response.
 *
 * Only fake values are used: shared secret "test-shared-secret", example.test hosts.
 * PHP 7.4 compatible.
 */

require_once __DIR__ . '/../harness/load-plugin.php';

const MBC_SCHEMA = 'metisbot-wordpress-plugin-backend-contract/v1';
const MBC_FIXED_GMT = '2026-12-01 10:00:00';

function mbc_fixture_dir()
{
    return __DIR__ . '/fixtures';
}

function mbc_requests_fixture_path()
{
    return mbc_fixture_dir() . '/plugin-requests.json';
}

function mbc_backend_responses_path()
{
    return mbc_fixture_dir() . '/backend-responses.json';
}

/** The backend-produced answers (pairing, health, drop codes). */
function mbc_backend_responses()
{
    $path = mbc_backend_responses_path();
    $raw = is_file($path) ? file_get_contents($path) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || empty($data['responses']) || !is_array($data['responses'])) {
        throw new RuntimeException('Backend response fixture is missing or unreadable: ' . $path);
    }
    return $data;
}

function mbc_backend_response($name)
{
    $data = mbc_backend_responses();
    foreach ($data['responses'] as $response) {
        if (is_array($response) && isset($response['name']) && $response['name'] === $name) {
            return $response;
        }
    }
    throw new RuntimeException('Backend response fixture has no entry named ' . $name);
}

/** Fixed fake inputs shared by both repos. */
function mbc_inputs()
{
    $backend = mbc_backend_responses();
    return array(
        'sharedSecret' => (string) $backend['sharedSecret'],
        'integrationAccountId' => (string) $backend['integrationAccountId'],
        'pairingCode' => (string) $backend['pairingCode'],
    );
}

// ---------------------------------------------------------------------------------------------
// Fake site content
// ---------------------------------------------------------------------------------------------

function mbc_post($id, $type, $title, $content, $excerpt)
{
    $post = new WP_Post(array(
        'ID' => (int) $id,
        'post_type' => $type,
        'post_status' => 'publish',
        'post_title' => $title,
        'post_content' => $content,
        'post_excerpt' => $excerpt,
        'post_name' => 'post-' . (int) $id,
        'post_parent' => 0,
        'menu_order' => 0,
        'post_modified_gmt' => MBC_FIXED_GMT,
        'post_password' => '',
    ));
    $GLOBALS['wp_posts'][(int) $id] = $post;
    return $post;
}

function mbc_term($id, $taxonomy, $name, $slug, $parent = 0)
{
    $term = new WP_Term(array('term_id' => (int) $id, 'taxonomy' => $taxonomy, 'name' => $name, 'slug' => $slug, 'description' => 'Contract term ' . $name, 'parent' => (int) $parent, 'count' => 3));
    $GLOBALS['wp_terms'][$taxonomy][(int) $id] = $term;
    $GLOBALS['wp_taxonomies'][$taxonomy] = true;
    return $term;
}

function mbc_seed_catalog()
{
    $cat = mbc_term(31, 'product_cat', 'Kitchen', 'kitchen');
    $tag = mbc_term(32, 'product_tag', 'Steel', 'steel');
    mbc_term(33, 'pa_color', 'Red', 'red');

    // Simple product 501 with a category, a tag, images and related/up-sell/cross-sell ids.
    mbc_post(501, 'product', 'Contract Kettle', '<p>A steel kettle.</p>', 'Steel kettle');
    $GLOBALS['wp_object_terms'][501] = array('product_cat' => array($cat), 'product_tag' => array($tag));
    $GLOBALS['wc_products'][501] = new WC_Product(501, array(
        'name' => 'Contract Kettle',
        'slug' => 'contract-kettle',
        'short_description' => 'Steel kettle',
        'description' => '<p>A steel kettle.</p>',
        'sku' => 'KETTLE-501',
        'price' => '450000',
        'regular_price' => '500000',
        'sale_price' => '450000',
        'on_sale' => true,
        'stock_status' => 'instock',
        'manage_stock' => true,
        'stock_quantity' => 7,
        'image_id' => 9001,
        'gallery' => array(9002),
        'upsells' => array(503),
        'cross_sells' => array(504),
    ));
    $GLOBALS['wc_related'][501] = array(503, 504);
    mbc_post(9001, 'attachment', 'Kettle front', '', '');
    mbc_post(9002, 'attachment', 'Kettle side', '', '');

    // Variable product 502 with two variations (2.1 sends variations inside the parent).
    mbc_post(502, 'product', 'Contract Mug', '<p>A mug.</p>', 'Mug');
    $GLOBALS['wp_object_terms'][502] = array('product_cat' => array($cat));
    $GLOBALS['wc_products'][502] = new WC_Product(502, array(
        'name' => 'Contract Mug',
        'slug' => 'contract-mug',
        'type' => 'variable',
        'sku' => 'MUG-502',
        'price' => '90000',
        'regular_price' => '90000',
        'sale_price' => '',
        'on_sale' => false,
        'stock_quantity' => null,
        'manage_stock' => false,
        'attributes' => array(new WC_Product_Attribute(4, 'pa_color', array(33), true, true)),
        'children' => array(5021, 5022),
    ));
    foreach (array(5021 => 'red', 5022 => '') as $vid => $color) {
        $post = mbc_post($vid, 'product_variation', 'Contract Mug variation', '', '');
        $post->post_parent = 502;
        $GLOBALS['wc_products'][$vid] = new WC_Product_Variation($vid, array(
            'parent_id' => 502,
            'name' => 'Contract Mug variation',
            'sku' => 'MUG-502-' . $vid,
            'price' => '90000',
            'regular_price' => '90000',
            'sale_price' => '',
            'on_sale' => false,
            'stock_status' => 'instock',
            'manage_stock' => true,
            'stock_quantity' => 3,
            'variation_attributes' => array('attribute_pa_color' => $color),
        ));
    }
}

function mbc_seed_blog()
{
    $category = mbc_term(41, 'category', 'Guides', 'guides');
    $tag = mbc_term(42, 'post_tag', 'Tea', 'tea');
    mbc_post(701, 'post', 'How to brew tea', '<!-- wp:paragraph --><p>Boil water, then wait two minutes.</p><!-- /wp:paragraph -->', 'Brewing basics');
    $GLOBALS['wp_object_terms'][701] = array('category' => array($category), 'post_tag' => array($tag));
}

// ---------------------------------------------------------------------------------------------
// Scenario driver
// ---------------------------------------------------------------------------------------------

/**
 * Resets the harness, pairs the site with the backend-produced pairing answer and returns the
 * options the plugin persisted (token, integration id and endpoint URLs from the backend).
 */
function mbc_paired_site(&$pairing_call = null)
{
    $inputs = mbc_inputs();
    metisbot_test_reset_all();
    metisbot_test_options(array(
        'pairing_code' => $inputs['pairingCode'],
        'integration_token' => '',
        'integration_account_id' => '',
        'webhook_url' => '',
        'remote_log_url' => '',
        'remote_health_url' => '',
        'setup_completed' => '0',
        'self_runner_enabled' => '0',
        'webhook_debounce_seconds' => '0',
        'remote_logging_enabled' => '0',
        'local_logging_enabled' => '0',
    ));
    $pairing = mbc_backend_response('pairingExchange.ok');
    $GLOBALS['wp_remote_handler'] = function ($url, $args) use ($pairing) {
        return metisbot_test_http_response((int) $pairing['status'], (string) $pairing['body'], array('content-type' => 'application/json; charset=utf-8'));
    };
    $c = metisbot_test_connector();
    $result = invoke_private($c, 'resolve_pairing_code', array(invoke_private($c, 'get_options')));
    if (!is_array($result) || empty($result['ok'])) {
        throw new RuntimeException('The plugin refused the backend pairing answer: ' . json_encode($result));
    }
    $pairing_call = null;
    foreach ($GLOBALS['wp_remote_calls'] as $call) {
        if (strpos((string) $call['url'], '/pairing/exchange') !== false) {
            $pairing_call = $call;
            break;
        }
    }
    // Pairing also starts the initial sync and a health report; only the scenario's own
    // requests are captured from here on.
    $options = invoke_private($c, 'get_options');
    $options['self_runner_enabled'] = '0';
    $options['webhook_debounce_seconds'] = '0';
    $options['local_logging_enabled'] = '0';
    $options['remote_logging_enabled'] = '0';
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, $options);
    mbc_clear_queue();
    $GLOBALS['wp_remote_calls'] = array();
    $GLOBALS['wp_remote_handler'] = function ($url, $args) {
        return metisbot_test_http_response(200, '{"ok":true}');
    };
    return $c;
}

function mbc_clear_queue()
{
    $db = $GLOBALS['wpdb'];
    foreach (array('queue', 'sync') as $property) {
        if (property_exists($db, $property)) {
            $db->$property = array();
        }
    }
}

function mbc_set_options($overrides)
{
    $c = metisbot_test_connector();
    $options = array_replace(invoke_private($c, 'get_options'), $overrides);
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, $options);
}

/** Runs the real queue worker and returns the platform calls it made. */
function mbc_run_worker()
{
    $before = count($GLOBALS['wp_remote_calls']);
    $result = MetisBot_AI_Webhook_Store::run_worker('contract');
    if (!is_array($result) || empty($result['sent'])) {
        throw new RuntimeException('The webhook worker sent nothing: ' . json_encode($result));
    }
    return array_slice($GLOBALS['wp_remote_calls'], $before);
}

function mbc_platform_calls($calls)
{
    $out = array();
    foreach ($calls as $call) {
        $host = parse_url((string) $call['url'], PHP_URL_HOST);
        if ($host === MetisBot_AI_Platform::HOST) {
            $out[] = $call;
        }
    }
    return $out;
}

function mbc_single_call($calls, $scenario)
{
    $calls = mbc_platform_calls($calls);
    if (count($calls) !== 1) {
        throw new RuntimeException($scenario . ': expected exactly one platform request, got ' . count($calls));
    }
    return $calls[0];
}

function mbc_record($name, $kind, $call)
{
    $args = isset($call['args']) && is_array($call['args']) ? $call['args'] : array();
    $headers = isset($args['headers']) && is_array($args['headers']) ? $args['headers'] : array();
    ksort($headers, SORT_STRING);
    $url = (string) $call['url'];
    $parts = parse_url($url);
    return array(
        'name' => $name,
        'kind' => $kind,
        'method' => isset($call['method']) ? (string) $call['method'] : 'POST',
        'url' => $url,
        'path' => isset($parts['path']) ? $parts['path'] : '/',
        'signed' => isset($headers['X-MetisBot-Signature']) || isset($headers['X-MetisBot-Signature-V2']),
        'headers' => array_map('strval', $headers),
        'body' => isset($args['body']) ? (string) $args['body'] : '',
    );
}

/** @return array list of captured requests, in a stable order */
function mbc_build_requests()
{
    $requests = array();

    // 1. Pairing exchange (unsigned; the pairing code is the credential).
    $pairing_call = null;
    mbc_paired_site($pairing_call);
    if ($pairing_call === null) {
        throw new RuntimeException('pairing: the plugin made no pairing/exchange request');
    }
    $requests[] = mbc_record('pairing.exchange', 'pairing', $pairing_call);

    // 2. WooCommerce product events, through the same entry point the Woo hooks use, then the real worker.
    $product_events = array(
        array('product.created', 501),
        array('product.updated', 501),
        array('product.price_changed', 501),
        array('product.stock_changed', 501),
        array('product.url_changed', 501),
        array('product.taxonomy_changed', 501),
        array('product.related_changed', 501),
        array('product.variation_changed', 5021),
    );
    foreach ($product_events as $event) {
        $c = mbc_paired_site();
        mbc_seed_catalog();
        if (!invoke_private($c, 'enqueue_dedicated_product_event', array($event[0], $event[1], 'contract'))) {
            throw new RuntimeException($event[0] . ': the plugin did not queue the product event');
        }
        $requests[] = mbc_record('webhook.' . $event[0], 'webhook', mbc_single_call(mbc_run_worker(), $event[0]));
    }

    // 3. Product deletion (Woo delete hook).
    $c = mbc_paired_site();
    mbc_seed_catalog();
    $c->send_product_deleted_webhook(501);
    $requests[] = mbc_record('webhook.product.deleted', 'webhook', mbc_single_call(mbc_run_worker(), 'product.deleted'));

    // 4. WordPress content: created (first publish), updated, deleted (unpublished).
    foreach (array(array('wordpress.content.created', 'draft', 'publish'), array('wordpress.content.updated', 'publish', 'publish'), array('wordpress.content.deleted', 'publish', 'draft')) as $transition) {
        $c = mbc_paired_site();
        mbc_seed_blog();
        $post = $GLOBALS['wp_posts'][701];
        $post->post_status = $transition[2];
        $c->handle_wordpress_content_transition($transition[2], $transition[1], $post);
        $requests[] = mbc_record('webhook.' . $transition[0], 'webhook', mbc_single_call(mbc_run_worker(), $transition[0]));
    }

    // 5. Taxonomy changes: a blog category and a WooCommerce product category.
    $c = mbc_paired_site();
    mbc_seed_blog();
    $c->handle_taxonomy_updated(41, 41, 'category');
    $requests[] = mbc_record('webhook.wordpress.taxonomy.updated', 'webhook', mbc_single_call(mbc_run_worker(), 'wordpress.taxonomy.updated'));

    $c = mbc_paired_site();
    mbc_seed_catalog();
    $c->handle_taxonomy_updated(31, 31, 'product_cat');
    $requests[] = mbc_record('webhook.woocommerce.taxonomy.updated', 'webhook', mbc_single_call(mbc_run_worker(), 'woocommerce.taxonomy.updated'));

    // 6. Periodic health report (sent directly when the outbound queue is off).
    $c = mbc_paired_site();
    mbc_set_options(array('queue_enabled' => '0'));
    $before = count($GLOBALS['wp_remote_calls']);
    $c->send_periodic_health_report();
    $requests[] = mbc_record('health.report', 'health', mbc_single_call(array_slice($GLOBALS['wp_remote_calls'], $before), 'health.report'));

    // 7. Remote log line.
    $c = mbc_paired_site();
    mbc_set_options(array('queue_enabled' => '0', 'remote_logging_enabled' => '1', 'log_level' => 'debug'));
    $before = count($GLOBALS['wp_remote_calls']);
    invoke_private($c, 'log', array('error', 'Contract log line', array('product_id' => 501), true));
    $requests[] = mbc_record('log.remote', 'log', mbc_single_call(array_slice($GLOBALS['wp_remote_calls'], $before), 'log.remote'));

    // 8. A paid order whose checkout carried a conversation reference (orders after a conversation).
    $c = mbc_paired_site();
    $policy = invoke_private($c, 'get_options')['remote_policy'];
    $policy['chat_orders_enabled'] = true;
    mbc_set_options(array('queue_enabled' => '0', 'remote_policy' => $policy));
    MetisBot_AI_Chat_Orders::register(array($c, 'chat_orders_context'));
    $order = new MBC_Chat_Order(1042, array('status' => 'processing'));
    $order->update_meta_data(MetisBot_AI_Chat_Orders::REFERENCE_META, time() . '|' . str_repeat('ContractRef-_0', 8));
    $GLOBALS['wc_orders'][1042] = $order;
    $before = count($GLOBALS['wp_remote_calls']);
    MetisBot_AI_Chat_Orders::run_job(1042);
    $requests[] = mbc_record('chat-order.paid', 'chat-order', mbc_single_call(array_slice($GLOBALS['wp_remote_calls'], $before), 'chat-order.paid'));

    return $requests;
}

/** The parts of WC_Order the chat orders report reads and the shared harness does not have. */
class MBC_Chat_Order extends WC_Order
{
    private $contract_meta = array();
    public function get_order_number() { return '1042'; }
    public function get_total() { return '2500000'; }
    public function get_total_refunded() { return '500000'; }
    public function get_currency() { return 'IRT'; }
    public function get_date_created() { return new WC_DateTime('@' . time()); }
    public function get_date_paid() { return new WC_DateTime('@' . time()); }
    public function is_paid() { return true; }
    public function get_payment_method() { return 'zarinpal'; }
    public function get_meta($key, $single = true) { return isset($this->contract_meta[$key]) ? $this->contract_meta[$key] : ''; }
    public function update_meta_data($key, $value) { $this->contract_meta[$key] = $value; }
    public function save_meta_data() {}
}

function mbc_build_fixture()
{
    $inputs = mbc_inputs();
    return array(
        'schema' => MBC_SCHEMA,
        'generator' => 'trunk/tests/contract/generate-backend-contract.php',
        'note' => 'Generated from the plugin\'s own request code. Fake values only. Regenerate with: php trunk/tests/contract/generate-backend-contract.php',
        'pluginVersion' => MetisBot_AI_Connector::VERSION,
        'sharedSecret' => $inputs['sharedSecret'],
        'integrationAccountId' => $inputs['integrationAccountId'],
        'pairingCode' => $inputs['pairingCode'],
        'requests' => mbc_build_requests(),
    );
}

function mbc_encode($fixture)
{
    return json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

// ---------------------------------------------------------------------------------------------
// Drift check
// ---------------------------------------------------------------------------------------------

/**
 * Values that legitimately change on every run (wall clock, the running PHP build, health
 * probe results) are masked before comparing; everything else (method, URL, header set and
 * values, body field names and values) must match the committed fixture exactly.
 */
function mbc_mask_body($body)
{
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        return (string) $body;
    }
    // Wall-clock values (…_gmt, …Gmt, …At, …Utc, durations in ms), the PHP build, and checksums
    // computed over a wall-clock field.
    $volatile_key = '/(?:_gmt|Gmt|At|_at|Utc|_utc|Ms|_ms)$|^(?:time|timestamp|phpVersion|php_version|php|checksum)$/';
    // Health probe details and recent local logs depend on the machine running the generator.
    $shape_only = array('checks', 'recent_logs', 'compatibility_risks', 'build_integrity', 'recentDurationsMs');
    $walk = function ($value) use (&$walk, $volatile_key, $shape_only) {
        if (!is_array($value)) {
            return $value;
        }
        $out = array();
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, $shape_only, true) && is_array($item)) {
                $out[$key] = '<shape:' . count($item) . '>';
                continue;
            }
            if (is_string($key) && !is_array($item) && preg_match($volatile_key, $key)) {
                $out[$key] = '<volatile>';
                continue;
            }
            $out[$key] = $walk($item);
        }
        return $out;
    };
    return json_encode($walk($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function mbc_normalize_request($request)
{
    $headers = $request['headers'];
    foreach (array('X-MetisBot-Timestamp', 'X-MetisBot-Signature', 'X-MetisBot-Nonce', 'X-MetisBot-Signature-V2') as $volatile) {
        if (isset($headers[$volatile])) {
            $headers[$volatile] = '<volatile>';
        }
    }
    $request['headers'] = $headers;
    $request['body'] = mbc_mask_body($request['body']);
    return $request;
}

/** The signature over the exact body must verify with the shared secret. */
function mbc_signature_problem($request, $secret)
{
    if (empty($request['signed'])) {
        return '';
    }
    $timestamp = isset($request['headers']['X-MetisBot-Timestamp']) ? $request['headers']['X-MetisBot-Timestamp'] : '';
    // The v1 signature is sent only until MetisBot confirms protocol 2 (a plugin paired with protocol 2 never sends it);
    // when it is there it must verify.
    if (isset($request['headers']['X-MetisBot-Signature'])) {
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $request['body'], $secret);
        if (!hash_equals($expected, $request['headers']['X-MetisBot-Signature'])) {
            return $request['name'] . ': signature does not verify with the shared secret';
        }
    }
    // #449 protocol v2: the v2 signature over method, path, id, timestamp, nonce and body hash, with the inbound key.
    $v2 = isset($request['headers']['X-MetisBot-Signature-V2']) ? $request['headers']['X-MetisBot-Signature-V2'] : '';
    $nonce = isset($request['headers']['X-MetisBot-Nonce']) ? $request['headers']['X-MetisBot-Nonce'] : '';
    $id = isset($request['headers']['X-MetisBot-Integration-Id']) ? $request['headers']['X-MetisBot-Integration-Id'] : '';
    $canonical = implode("\n", array('v2', strtoupper($request['method']), strtolower($request['path']), strtolower($id), $timestamp, $nonce, hash('sha256', $request['body'])));
    $expected_v2 = 'v2=' . hash_hmac('sha256', $canonical, hash_hkdf('sha256', $secret, 32, 'metisbot-connector-v2 inbound', ''));
    return hash_equals($expected_v2, $v2) ? '' : $request['name'] . ': signature does not verify with the shared secret (v2)';
}

/** @return string[] human-readable differences; empty when the committed fixture is current */
function mbc_check($committed, $fresh)
{
    $problems = array();
    if (!is_array($committed) || !isset($committed['requests']) || !is_array($committed['requests'])) {
        return array('Committed fixture is missing or unreadable: ' . mbc_requests_fixture_path());
    }
    foreach (array('schema', 'pluginVersion', 'sharedSecret', 'integrationAccountId', 'pairingCode') as $key) {
        if (!isset($committed[$key]) || $committed[$key] !== $fresh[$key]) {
            $problems[] = "fixture field '$key' differs: committed=" . json_encode(isset($committed[$key]) ? $committed[$key] : null) . ' fresh=' . json_encode($fresh[$key]);
        }
    }
    $index = function ($requests) {
        $out = array();
        foreach ($requests as $request) {
            $out[$request['name']] = $request;
        }
        return $out;
    };
    $old = $index($committed['requests']);
    $new = $index($fresh['requests']);
    foreach (array_diff(array_keys($new), array_keys($old)) as $name) {
        $problems[] = "new request '$name' is not in the committed fixture";
    }
    foreach (array_diff(array_keys($old), array_keys($new)) as $name) {
        $problems[] = "committed request '$name' is no longer produced by the plugin";
    }
    foreach ($new as $name => $request) {
        if (!isset($old[$name])) {
            continue;
        }
        $problem = mbc_signature_problem($old[$name], $committed['sharedSecret']);
        if ($problem !== '') {
            $problems[] = 'committed ' . $problem;
        }
        $a = mbc_normalize_request($old[$name]);
        $b = mbc_normalize_request($request);
        foreach (array('kind', 'method', 'url', 'path', 'signed', 'headers', 'body') as $field) {
            if ($a[$field] !== $b[$field]) {
                $problems[] = "$name: '$field' differs\n  committed: " . json_encode($a[$field], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n  plugin now: " . json_encode($b[$field], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
    }
    foreach ($fresh['requests'] as $request) {
        $problem = mbc_signature_problem($request, $fresh['sharedSecret']);
        if ($problem !== '') {
            $problems[] = 'fresh ' . $problem;
        }
    }
    return $problems;
}

function mbc_load_committed()
{
    $raw = is_file(mbc_requests_fixture_path()) ? file_get_contents(mbc_requests_fixture_path()) : false;
    return is_string($raw) ? json_decode($raw, true) : null;
}
