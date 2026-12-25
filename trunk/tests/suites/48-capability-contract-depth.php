<?php
require_once __DIR__.'/../harness/load-plugin.php';

function ccd_reset($overrides = array())
{
    metisbot_test_reset_all();
    $options = metisbot_test_options($overrides);
    $options['integration_token'] = 'test-token';
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME, $options, false);
    return array(metisbot_test_connector(), $options);
}

function ccd_request($method, $route)
{
    $request = new WP_REST_Request($method, $route);
    $request->set_header('x-metisbot-key', metisbot_test_key());
    return $request;
}

test_case('capability contract inventory is exact and every capability has an explicit semantic class', function () {
    [$c, $options] = ccd_reset();
    $expected = array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking', 'auto_learning');
    $actual = array_keys($options['capabilities']);
    $actual = array_values(array_intersect($actual, $expected));
    sort($actual); sort($expected);
    assert_equals($expected, $actual);

    $features = invoke_private($c, 'feature_definitions');
    assert_array_has_key('wordpress_content', $features);
    assert_array_has_key('woocommerce_products', $features);
    assert_array_has_key('variation_changed', $features);
    assert_array_has_key('related_changed', $features);
    // auto_learning is a remote entitlement metadata capability in this connector;
    // it is intentionally not a WordPress/Woo synchronization feature gate.
    assert_false(array_key_exists('auto_learning', $features));
});

test_case('wordpress content capability governs both WordPress content and taxonomy plan gates', function () {
    [$c, $options] = ccd_reset();
    foreach (array('wordpress_content', 'wordpress_taxonomies') as $feature) {
        $state = invoke_private($c, 'get_feature_gate_state', array($feature, $options));
        assert_true($state['plan'], $feature);
        $denied = $options;
        $denied['capabilities']['wordpress_content'] = false;
        $state = invoke_private($c, 'get_feature_gate_state', array($feature, $denied));
        assert_false($state['plan'], $feature);
        assert_false($state['active'], $feature);
    }
});

test_case('woocommerce basic capability governs product REST and every basic Woo feature gate', function () {
    [$c, $options] = ccd_reset();
    foreach (array('woocommerce_products', 'price_changed', 'stock_changed', 'product_url_changed') as $feature) {
        assert_true(invoke_private($c, 'get_feature_gate_state', array($feature, $options))['plan'], $feature);
        $denied = $options; $denied['capabilities']['woocommerce_basic'] = false;
        assert_false(invoke_private($c, 'get_feature_gate_state', array($feature, $denied))['plan'], $feature);
    }
    assert_true($c->rest_product_permission_check(ccd_request('GET', '/metisbot/v1/products')) === true);
    $options['capabilities']['woocommerce_basic'] = false;
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME, $options, false);
    $error = $c->rest_product_permission_check(ccd_request('GET', '/metisbot/v1/products'));
    assert_same('metisbot_ai_plan_locked', $error->get_error_code());
});

test_case('woocommerce pro capability governs every Pro-only event gate without widening basic access', function () {
    [$c, $options] = ccd_reset();
    foreach (array('variation_changed', 'related_changed') as $feature) {
        assert_true(invoke_private($c, 'get_feature_gate_state', array($feature, $options))['plan'], $feature);
    }
    $options['capabilities']['woocommerce_pro'] = false;
    foreach (array('related_changed') as $feature) {
        $state = invoke_private($c, 'get_feature_gate_state', array($feature, $options));
        assert_false($state['plan'], $feature);
        assert_false($state['active'], $feature);
    }
    // 2.1: variation changes are a WooCommerce Basic feature (variations travel inside their parent product).
    assert_true(invoke_private($c, 'get_feature_gate_state', array('variation_changed', $options))['plan'], 'variation_changed');
    // Basic product access remains independently governed by Woo Basic.
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME, $options, false);
    assert_true($c->rest_product_permission_check(ccd_request('GET', '/metisbot/v1/products')) === true);
});

test_case('order tracking is independently denied after product access passes', function () {
    [$c, $options] = ccd_reset();
    assert_true($c->rest_order_permission_check(ccd_request('GET', '/metisbot/v1/orders/1')) === true);
    $options['capabilities']['woocommerce_order_tracking'] = false;
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME, $options, false);
    $error = $c->rest_order_permission_check(ccd_request('GET', '/metisbot/v1/orders/1'));
    assert_same('metisbot_ai_order_plan_locked', $error->get_error_code());
    assert_same(403, $error->get_error_data()['status']);
});

test_case('auto learning entitlement is preserved and lease-bound but cannot activate connector sync by itself', function () {
    [$c, $options] = ccd_reset();
    $options['capabilities']['wordpress_content'] = false;
    $options['capabilities']['woocommerce_basic'] = false;
    $options['capabilities']['woocommerce_pro'] = false;
    $options['capabilities']['woocommerce_order_tracking'] = false;
    $options['capabilities']['auto_learning'] = true;
    $options['capabilities']['expires_at_gmt'] = gmdate('c', time() + 3600);

    assert_true(invoke_private($c, 'capability_enabled', array('auto_learning', $options)));
    assert_false(invoke_private($c, 'effective_wordpress_content_enabled', array($options)));
    assert_false(invoke_private($c, 'effective_wordpress_taxonomy_enabled', array($options)));
    assert_false(invoke_private($c, 'effective_woocommerce_enabled', array($options)));
    foreach (array_keys(invoke_private($c, 'feature_definitions')) as $feature) {
        assert_false(invoke_private($c, 'get_feature_gate_state', array($feature, $options))['active'], $feature);
    }

    $options['capabilities']['expires_at_gmt'] = gmdate('c', time() - 691200);
    assert_false(invoke_private($c, 'capability_enabled', array('auto_learning', $options)));
});

test_case('unknown capability names fail closed and do not borrow another entitlement', function () {
    [$c, $options] = ccd_reset();
    assert_false(invoke_private($c, 'capability_enabled', array('not_a_real_capability', $options)));
    $options['capabilities']['not_a_real_capability'] = array('truthy-container');
    assert_false(invoke_private($c, 'capability_enabled', array('not_a_real_capability', $options)));
});

test_case('remote policy key inventory is exact and unknown policy names fail closed', function () {
    [$c, $options] = ccd_reset();
    $expected = array(
        'master_enabled','wordpress_content_enabled','wordpress_taxonomies_enabled','woocommerce_products_enabled',
        'product_created_enabled','product_updated_enabled','product_deleted_enabled','price_changed_enabled',
        'stock_changed_enabled','product_url_changed_enabled','variation_changed_enabled','taxonomy_changed_enabled','related_changed_enabled',
        'contact_orders_enabled','chat_orders_enabled','recognize_logged_in_users_enabled'
    );
    $keys = array_values(array_intersect(array_keys($options['remote_policy']), $expected));
    sort($keys); sort($expected); assert_same($expected, $keys);
    $options['remote_policy']['not_a_real_policy'] = true;
    assert_false(invoke_private($c, 'remote_policy_enabled', array('not_a_real_policy', $options)));
    assert_false(invoke_private($c, 'remote_policy_enabled', array(array('bad'), $options)));
});

test_case('capability and policy leases treat malformed expiry as expired and never widen access', function () {
    [$c, $options] = ccd_reset();
    $options['capabilities']['expires_at_gmt'] = array('bad');
    assert_true(invoke_private($c, 'capability_lease_expired', array($options)));
    assert_false(invoke_private($c, 'capability_enabled', array('wordpress_content', $options)));

    $options = metisbot_test_options();
    $options['remote_policy']['expires_at_gmt'] = array('bad');
    assert_true(invoke_private($c, 'remote_policy_lease_expired', array($options)));
    assert_false(invoke_private($c, 'remote_policy_enabled', array('master_enabled', $options)));
    assert_false(invoke_private($c, 'remote_policy_enabled', array('wordpress_content_enabled', $options)));
});

exit(run_registered_tests());
