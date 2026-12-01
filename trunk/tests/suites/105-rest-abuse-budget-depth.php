<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rab_ready(){metisbot_test_reset_all();$future=gmdate('Y-m-d H:i:s',time()+3600);metisbot_test_options(array('integration_token'=>'secret-token','woo_endpoint_enabled'=>'1','capabilities'=>array('woocommerce_basic'=>true,'woocommerce_order_tracking'=>true,'expires_at_gmt'=>$future),'remote_policy'=>array('master_enabled'=>true,'woocommerce_products_enabled'=>true,'expires_at_gmt'=>$future)));return metisbot_test_connector();}

test_case('oversized authentication header fails without reflecting or persisting credential material',function(){
    $c=rab_ready();$marker='TOPSECRET-'.str_repeat('Z',20000);$r=new WP_REST_Request('GET','/metisbot/v1/status');$r->set_header('x-metisbot-key',$marker);$x=$c->rest_token_permission_check($r);assert_instance_of('WP_Error',$x);assert_same(401,$x->get_error_data()['status']);
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());$serialized=wp_json_encode($logs);assert_not_contains('TOPSECRET',$serialized);assert_true(strlen($serialized)<10000,'auth failure log must stay bounded');
});

test_case('extreme product pagination is clamped and invalid status explosion cannot widen allowed status set',function(){
    $c=rab_ready();$GLOBALS['wp_query_ids']=array();$GLOBALS['wp_query_found_posts']=0;$GLOBALS['wp_query_max_pages']=0;
    $r=new WP_REST_Request('GET','/metisbot/v1/products');$r->set_param('page','999999999999999999999999');$r->set_param('per_page','999999999999999999999999');$r->set_param('status',str_repeat('evil,',2000));
    $resp=$c->rest_products($r);assert_instance_of('WP_REST_Response',$resp);$query=$GLOBALS['wp_last_query_args'];assert_same(100,$query['posts_per_page']);assert_same(array('publish'),$query['post_status']);assert_true($query['paged']>=1);
});

test_case('malformed worker source containers and huge strings cannot escape bounded source contract',function(){
    $c=rab_ready();
    foreach(array(array('bad'),(object)array('x'=>1)) as $bad){$r=new WP_REST_Request('POST','/metisbot/v1/worker/run');$r->set_param('source',$bad);$resp=$c->rest_webhook_worker($r);assert_instance_of('WP_REST_Response',$resp);assert_same('rest-worker',$resp->get_data()['source']);}
    $r=new WP_REST_Request('POST','/metisbot/v1/worker/run');$r->set_param('source',str_repeat('source-',1000));$resp=$c->rest_webhook_worker($r);assert_true(strlen($resp->get_data()['source'])<=64);
});

test_case('order verifier container and oversized invalid verifier fail without Woo mutation or network calls',function(){
    $c=rab_ready();$order=new WC_Order(44,array('email'=>'a@example.test'));$GLOBALS['wc_orders'][44]=$order;
    foreach(array(array('a@example.test'),str_repeat('x',50000)) as $customer){$r=new WP_REST_Request('GET','/metisbot/v1/orders/44');$r->set_param('id',44);$r->set_param('customer',$customer);$resp=$c->rest_order($r);assert_instance_of('WP_Error',$resp);assert_true(in_array($resp->get_error_data()['status'],array(400,403),true));}
    assert_count(0,$GLOBALS['wp_remote_calls']);assert_count(0,$GLOBALS['wpdb']->queue);
});

exit(run_registered_tests());
