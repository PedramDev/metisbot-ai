<?php
require_once __DIR__.'/../harness/load-plugin.php';

function rrd_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}

test_case('REST route methods are exact and mutation endpoint is POST-only',function(){
    $c=rrd_reset();$c->register_rest_routes();
    $expected=array(
        '/status'=>'GET','/health'=>'GET','/diagnostic'=>'GET','/products'=>'GET',
        '/products/(?P<id>\\d+)'=>'GET','/orders/(?P<id>\\d+)'=>'GET','/customer-orders'=>'GET',
        '/worker/run'=>'POST','/webhooks/status'=>'GET',
    );
    assert_count(count($expected),$GLOBALS['wp_rest_routes']);
    foreach($expected as $route=>$method){$def=$GLOBALS['wp_rest_routes']['metisbot/v1'.$route];assert_same($method,$def['methods'],$route);}
});

test_case('REST route callback and permission callback ownership is exact',function(){
    $c=rrd_reset();$c->register_rest_routes();
    $expected=array(
        '/status'=>array('rest_status','rest_token_permission_check'),
        '/health'=>array('rest_health','rest_token_permission_check'),
        '/diagnostic'=>array('rest_diagnostic','rest_token_permission_check'),
        '/products'=>array('rest_products','rest_product_permission_check'),
        '/products/(?P<id>\\d+)'=>array('rest_product','rest_product_permission_check'),
        '/orders/(?P<id>\\d+)'=>array('rest_order','rest_order_permission_check'),
        '/customer-orders'=>array('rest_customer_orders','rest_customer_orders_permission_check'),
        '/worker/run'=>array('rest_webhook_worker','rest_token_permission_check'),
        '/webhooks/status'=>array('rest_webhook_queue_status','rest_token_permission_check'),
    );
    foreach($expected as $route=>$pair){$def=$GLOBALS['wp_rest_routes']['metisbot/v1'.$route];assert_same($pair[0],$def['callback'][1],$route.' callback');assert_same($pair[1],$def['permission_callback'][1],$route.' permission');assert_true($def['permission_callback'][0] === $c);}
});

test_case('product collection REST argument schema keeps safe defaults and sanitizers',function(){
    $c=rrd_reset();$c->register_rest_routes();$args=$GLOBALS['wp_rest_routes']['metisbot/v1/products']['args'];
    $expected=array(
        'page'=>array(1,'absint'),'per_page'=>array(50,'absint'),
        'modified_after'=>array(null,'sanitize_text_field'),'modified_before'=>array(null,'sanitize_text_field'),
        'status'=>array(null,'sanitize_text_field'),'include_variations'=>array('0','sanitize_text_field'),
        'orderby'=>array('ID','sanitize_key'),'order'=>array('ASC','sanitize_key'),
    );
    assert_count(count($expected),$args);
    foreach($expected as $key=>$contract){assert_array_has_key($key,$args);if($contract[0]===null){assert_false(array_key_exists('default',$args[$key]));}else{assert_same($contract[0],$args[$key]['default'],$key.' default');}assert_same($contract[1],$args[$key]['sanitize_callback'],$key.' sanitizer');}
});

test_case('order REST requires customer proof and sanitizes it before callback',function(){
    $c=rrd_reset();$c->register_rest_routes();$args=$GLOBALS['wp_rest_routes']['metisbot/v1/orders/(?P<id>\\d+)']['args'];
    assert_count(1,$args);assert_true($args['customer']['required']);assert_same('sanitize_text_field',$args['customer']['sanitize_callback']);
});

test_case('no registered connector REST route is anonymously permitted',function(){
    $c=rrd_reset();$c->register_rest_routes();
    foreach($GLOBALS['wp_rest_routes'] as $route=>$def){assert_true(isset($def['permission_callback'])&&is_callable($def['permission_callback']),$route);assert_false($def['permission_callback']==='__return_true',$route);}
});

exit(run_registered_tests());
