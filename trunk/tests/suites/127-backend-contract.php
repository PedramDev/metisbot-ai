<?php
/**
 * Plugin <-> MetisBot backend contract.
 *
 * Direction plugin -> backend: tests/contract/fixtures/plugin-requests.json is produced by the
 * plugin's real code (tests/contract/generate-backend-contract.php) and replayed by the backend's
 * WooCommerce regression program against its real controllers. This suite fails when the plugin
 * would now send something else than the committed fixture.
 *
 * Direction backend -> plugin: tests/contract/fixtures/backend-responses.json is produced by the
 * backend's real controllers (METISBOT_CONTRACT_WRITE=1) and replayed here through the plugin's
 * real pairing, health and webhook-delivery code.
 */
require_once __DIR__ . '/../contract/backend-contract-lib.php';

const MBC_CAPABILITY_MAP = array(
    'wordPressContentEnabled' => 'wordpress_content',
    'wooCommerceBasicEnabled' => 'woocommerce_basic',
    'wooCommerceProEnabled' => 'woocommerce_pro',
    'wooCommerceOrderTrackingEnabled' => 'woocommerce_order_tracking',
    'autoLearningEnabled' => 'auto_learning',
);
const MBC_POLICY_MAP = array(
    'masterEnabled' => 'master_enabled',
    'wordPressContentEnabled' => 'wordpress_content_enabled',
    'wordPressTaxonomiesEnabled' => 'wordpress_taxonomies_enabled',
    'wooCommerceProductsEnabled' => 'woocommerce_products_enabled',
    'productCreatedEnabled' => 'product_created_enabled',
    'productUpdatedEnabled' => 'product_updated_enabled',
    'productDeletedEnabled' => 'product_deleted_enabled',
    'priceChangedEnabled' => 'price_changed_enabled',
    'stockChangedEnabled' => 'stock_changed_enabled',
    'productUrlChangedEnabled' => 'product_url_changed_enabled',
    'variationChangedEnabled' => 'variation_changed_enabled',
    'wooCommerceTaxonomyChangedEnabled' => 'taxonomy_changed_enabled',
    'relatedChangedEnabled' => 'related_changed_enabled',
);
const MBC_LEASE_FIELDS = array('issuedAtUtc', 'refreshAfterSeconds', 'version');
/**
 * Contacts (22 Dec 2026): flags the plugin already reads before the committed backend fixture carries them. When a
 * regenerated fixture has them they are checked like every other flag; move them into MBC_POLICY_MAP then.
 */
const MBC_POLICY_MAP_CONTACTS = array(
    'contactOrdersEnabled' => 'contact_orders_enabled',
    'recognizeLoggedInUsersEnabled' => 'recognize_logged_in_users_enabled',
);

/** MBC_POLICY_MAP plus the contacts flags this backend answer carries. */
function mbc_policy_map($connector_policy)
{
    $map = MBC_POLICY_MAP;
    foreach (MBC_POLICY_MAP_CONTACTS as $remote => $local) {
        if (is_array($connector_policy) && array_key_exists($remote, $connector_policy)) {
            $map[$remote] = $local;
        }
    }
    return $map;
}

function mbc_body($name)
{
    $response = mbc_backend_response($name);
    $data = json_decode((string) $response['body'], true);
    if (!is_array($data)) {
        fail_test("backend response '$name' has no JSON body");
    }
    return $data;
}

function mbc_answer_with($status, $body)
{
    $GLOBALS['wp_remote_handler'] = function ($url, $args) use ($status, $body) {
        return metisbot_test_http_response((int) $status, (string) $body, array('content-type' => 'application/json; charset=utf-8'));
    };
}

/** Top-level answer keys whose quoted name never appears in the shipped plugin code. */
function mbc_unread_keys($data)
{
    $root = dirname(__DIR__, 2);
    $source = file_get_contents($root . '/metisbot-ai.php');
    foreach (glob($root . '/includes/*.php') ?: array() as $file) {
        $source .= file_get_contents($file);
    }
    $unread = array();
    foreach (array_keys($data) as $key) {
        if (strpos($source, "'" . $key . "'") === false) {
            $unread[] = $key;
        }
    }
    sort($unread);
    return $unread;
}

function mbc_assert_flag_maps_are_complete($section, $values, $map)
{
    foreach ($values as $key => $value) {
        if (in_array($key, MBC_LEASE_FIELDS, true)) {
            continue;
        }
        assert_true(is_bool($value), "$section.$key is not a boolean in the backend answer");
        assert_array_has_key($key, $map, "the backend sends $section.$key but the plugin contract has no mapping for it (new flag? map it in the plugin and here)");
    }
    foreach (array_keys($map) as $key) {
        assert_array_has_key($key, $values, "the backend no longer sends $section.$key");
    }
}

function mbc_health_payload()
{
    return array('event' => 'health.report', 'site_url' => home_url('/'));
}

test_case('backend contract: the committed plugin-requests fixture is what the plugin sends now', function () {
    $problems = mbc_check(mbc_load_committed(), mbc_build_fixture());
    assert_same(array(), $problems, "plugin -> backend contract drift; if intended run 'php tests/contract/generate-backend-contract.php' and copy the fixture to the backend (see tests/README.md)");
});

test_case('backend contract: the drift check notices a renamed field, a missing request and a broken signature', function () {
    $fresh = mbc_build_fixture();
    $committed = $fresh;
    foreach ($committed['requests'] as $i => $request) {
        if ($request['name'] === 'webhook.product.created') {
            $committed['requests'][$i]['body'] = str_replace('"stock_status"', '"stock_state"', $request['body']);
        }
    }
    $problems = implode("\n", mbc_check($committed, $fresh));
    assert_contains("webhook.product.created: 'body' differs", $problems);
    assert_contains('committed webhook.product.created: signature does not verify', $problems, 'a changed body must also invalidate the committed signature');

    $committed = $fresh;
    array_pop($committed['requests']);
    assert_contains('is not in the committed fixture', implode("\n", mbc_check($committed, $fresh)));

    $committed = $fresh;
    $committed['requests'][1]['headers']['X-MetisBot-Signature'] = 'sha256=' . str_repeat('0', 64);
    assert_contains(': signature does not verify', implode("\n", mbc_check($committed, $fresh)));
});

test_case('backend contract: the backend responses fixture is the backend-generated one', function () {
    $fixture = mbc_backend_responses();
    assert_same('metisbot-backend-to-wordpress-plugin-contract/v1', $fixture['schema'], 'copy Fixtures/wordpress-backend-responses.json from the backend');
    $names = array_map(function ($r) { return $r['name']; }, $fixture['responses']);
    foreach (array('pairingExchange.ok', 'pairingExchange.closed', 'pairingExchange.codeNotFound', 'pairingExchange.invalidCode', 'pairingExchange.botNotAttached',
        'health.ok', 'webhook.accepted.product', 'webhook.drop.connector_policy_disabled', 'webhook.drop.integration_disabled',
        'webhook.drop.feature_not_in_plan', 'webhook.drop.webhook_quota_exceeded', 'webhook.drop.invalid_connector_payload',
        'webhook.plan.webhook_subscription_required', 'webhook.plan.webhook_feature_not_in_plan', 'webhook.auth.invalid_signature') as $name) {
        assert_true(in_array($name, $names, true), "backend response '$name' is missing");
    }
});

test_case('backend contract: the backend pairing answer pairs the site and stores its token, id and endpoints', function () {
    $answer = mbc_body('pairingExchange.ok');
    $call = null;
    $c = mbc_paired_site($call);
    assert_not_null($call, 'the plugin did not call the pairing exchange');
    assert_same('POST', $call['method']);
    $sent = json_decode((string) $call['args']['body'], true);
    assert_same(mbc_inputs()['pairingCode'], $sent['pairingCode'], 'pairing body field the backend binds (camelCase, case-sensitive)');

    $options = invoke_private($c, 'get_options');
    assert_same($answer['connectorToken'], $options['integration_token']);
    assert_same($answer['integrationAccountId'], $options['integration_account_id']);
    assert_same($answer['apiKey'], $options['api_key']);
    assert_same($answer['webhookUrl'], $options['webhook_url']);
    assert_same($answer['remoteLogUrl'], $options['remote_log_url']);
    assert_same($answer['healthReportUrl'], $options['remote_health_url']);
    assert_same('1', $options['setup_completed']);
    foreach (MBC_CAPABILITY_MAP as $remote => $local) {
        assert_same($answer['capabilities'][$remote], invoke_private($c, 'capability_enabled', array($local, $options)), "capability $remote");
    }
    foreach (mbc_policy_map($answer['connectorPolicy']) as $remote => $local) {
        assert_same($answer['connectorPolicy'][$remote], invoke_private($c, 'remote_policy_enabled', array($local, $options)), "policy $remote");
    }
    mbc_assert_flag_maps_are_complete('capabilities', $answer['capabilities'], MBC_CAPABILITY_MAP);
    mbc_assert_flag_maps_are_complete('connectorPolicy', $answer['connectorPolicy'], mbc_policy_map($answer['connectorPolicy']));
    // Reviewed: the plugin keeps its own fixed platform origin and builds its REST URLs itself.
    assert_same(array('connectorHealthEndpoint', 'connectorProductsEndpoint', 'serverUrl', 'widgetSiteAllowed'), mbc_unread_keys($answer),
        'pairing answer fields the plugin never reads changed; review the new field');
});

test_case('backend contract: every backend pairing refusal maps to the right plugin message kind', function () {
    $expected = array(
        'pairingExchange.closed' => 'pairing_closed',
        'pairingExchange.codeNotFound' => 'code_invalid',
        'pairingExchange.invalidCode' => 'code_invalid',
        'pairingExchange.botNotAttached' => 'bot_not_ready',
    );
    foreach ($expected as $name => $kind) {
        $response = mbc_backend_response($name);
        metisbot_test_reset_all();
        metisbot_test_options(array('pairing_code' => mbc_inputs()['pairingCode'], 'integration_token' => '', 'integration_account_id' => '', 'setup_completed' => '0'));
        mbc_answer_with($response['status'], $response['body']);
        $c = metisbot_test_connector();
        $result = invoke_private($c, 'resolve_pairing_code', array(invoke_private($c, 'get_options')));
        assert_same(false, $result['ok'], $name);
        assert_same('remote_failure', $result['error'], $name);
        assert_same($kind, $result['remote_error'], $name);
        assert_same('', invoke_private($c, 'get_options')['integration_token'], "$name must not store a token");
    }
});

test_case('backend contract: the backend health answer refreshes every capability and policy flag the plugin uses', function () {
    $response = mbc_backend_response('health.ok');
    $answer = mbc_body('health.ok');
    mbc_assert_flag_maps_are_complete('capabilities', $answer['capabilities'], MBC_CAPABILITY_MAP);
    mbc_assert_flag_maps_are_complete('connectorPolicy', $answer['connectorPolicy'], mbc_policy_map($answer['connectorPolicy']));
    assert_same(array('botId', 'planLimits'), mbc_unread_keys($answer),
        'health answer fields the plugin never reads changed; review the new field');

    $c = mbc_paired_site();
    // Start from a site that has lost its lease, so every true flag below comes from this answer.
    mbc_set_options(array('capabilities' => array(), 'remote_policy' => array(), 'last_platform_status' => array()));
    mbc_answer_with($response['status'], $response['body']);
    $result = invoke_private($c, 'post_signed_payload_result', array('health', mbc_health_payload()));
    assert_same(true, $result['success']);
    $options = invoke_private($c, 'get_options');
    foreach (MBC_CAPABILITY_MAP as $remote => $local) {
        assert_same($answer['capabilities'][$remote], invoke_private($c, 'capability_enabled', array($local, $options)), "capability $remote");
    }
    foreach (mbc_policy_map($answer['connectorPolicy']) as $remote => $local) {
        assert_same($answer['connectorPolicy'][$remote], invoke_private($c, 'remote_policy_enabled', array($local, $options)), "policy $remote");
    }
    assert_same($answer['connectorPolicy']['version'], $options['remote_policy']['version']);
    assert_same($answer['subscriptionStatus']['hasActiveSubscription'], $options['last_platform_status']['hasActiveSubscription'] ?? null, 'subscription status');

    // Each backend flag lands on its own plugin flag (no swapped or dead mapping).
    foreach (array('capabilities' => array(MBC_CAPABILITY_MAP, 'capabilities'), 'connectorPolicy' => array(mbc_policy_map($answer['connectorPolicy']), 'remote_policy')) as $section => $spec) {
        list($map, $store) = $spec;
        foreach ($map as $flip => $flip_local) {
            $changed = $answer;
            $changed[$section][$flip] = false;
            mbc_answer_with(200, json_encode($changed));
            $result = invoke_private($c, 'post_signed_payload_result', array('health', mbc_health_payload()));
            assert_same(true, $result['success'], "$section.$flip");
            $stored = invoke_private($c, 'get_options')[$store];
            foreach ($map as $remote => $local) {
                assert_same($remote !== $flip, $stored[$local] ?? null, "$section.$flip=false must turn off only $flip_local (checked $local)");
            }
        }
    }
});

test_case('backend contract: backend drop and plan answers end the event, an accepted answer succeeds, a bad signature is an auth failure', function () {
    mbc_paired_site();
    $payload = array('event' => 'product.updated', 'cursor' => 1, 'dedupe_key' => 'product:501', 'object' => array('type' => 'product', 'id' => 501));
    $cases = array(
        'webhook.accepted.product' => array(true, ''),
        'webhook.drop.connector_policy_disabled' => array(true, 'connector_policy_disabled'),
        'webhook.drop.integration_disabled' => array(true, 'integration_disabled'),
        'webhook.drop.feature_not_in_plan' => array(true, 'feature_not_in_plan'),
        'webhook.drop.webhook_quota_exceeded' => array(true, 'webhook_quota_exceeded'),
        'webhook.drop.invalid_connector_payload' => array(true, 'invalid_connector_payload'),
        'webhook.plan.webhook_subscription_required' => array(true, 'webhook_subscription_required'),
        'webhook.plan.webhook_feature_not_in_plan' => array(true, 'webhook_feature_not_in_plan'),
    );
    foreach ($cases as $name => $expected) {
        list($success, $drop) = $expected;
        $response = mbc_backend_response($name);
        mbc_answer_with($response['status'], $response['body']);
        $result = invoke_private_static('MetisBot_AI_Webhook_Store', 'post_signed_webhook', array($payload, 1));
        assert_same($success, $result['success'], $name);
        assert_same($drop, $result['platformDropReason'] ?? '', $name);
        assert_same((int) $response['status'], $result['status'], $name);
    }

    $response = mbc_backend_response('webhook.auth.invalid_signature');
    mbc_answer_with($response['status'], $response['body']);
    $result = invoke_private_static('MetisBot_AI_Webhook_Store', 'post_signed_webhook', array($payload, 1));
    assert_same(false, $result['success']);
    assert_same(true, $result['authFailure']);
    assert_same(false, $result['retryable']);
    assert_false(isset($result['platformDropReason']), 'an auth failure is not a drop');
});

test_case('backend contract: a backend drop answer marks the queued event dropped through the real worker', function () {
    $c = mbc_paired_site();
    mbc_seed_catalog();
    $response = mbc_backend_response('webhook.drop.feature_not_in_plan');
    mbc_answer_with($response['status'], $response['body']);
    assert_true((bool) invoke_private($c, 'enqueue_dedicated_product_event', array('product.updated', 501, 'contract')), 'enqueue');
    $result = MetisBot_AI_Webhook_Store::run_worker('contract');
    assert_same(1, (int) ($result['sent'] ?? 0), 'a drop ends the delivery (counted as handled, not retried): ' . json_encode($result));
    $state = $GLOBALS['wpdb']->sync['product:501'] ?? null;
    assert_not_null($state, 'sync state for product:501');
    assert_same('dropped', $state['status']);
    assert_same('feature_not_in_plan', $state['last_error']);
    $statuses = array_map(function ($row) { return $row['status']; }, $GLOBALS['wpdb']->queue);
    assert_same(array('sent'), array_values(array_unique($statuses)), 'the dropped job is closed, not left pending for a retry');
});

exit(run_registered_tests());
