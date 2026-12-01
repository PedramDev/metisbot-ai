<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rcp_reset($overrides=array()){
    metisbot_test_reset_all();
    metisbot_test_options($overrides);
    $GLOBALS['wp_query_ids']=array();$GLOBALS['wp_query_found_posts']=0;$GLOBALS['wp_query_max_pages']=1;$GLOBALS['wp_remote_calls']=array();
    return metisbot_test_connector();
}
function rcp_req($route,$params=array()){$r=new WP_REST_Request('GET',$route);foreach($params as $k=>$v)$r->set_param($k,$v);return $r;}
function rcp_assert_no_store($response){assert_instance_of('WP_REST_Response',$response);assert_same('no-store, no-cache, must-revalidate, max-age=0',$response->get_headers()['Cache-Control']??'');}

test_case('all authenticated operational REST responses are explicitly non-cacheable',function(){
    $c=rcp_reset();
    metisbot_test_wp_post(1,'product');$GLOBALS['wc_products'][1]=new WC_Product(1);$GLOBALS['wc_orders'][7]=new WC_Order(7);
    $GLOBALS['wp_query_ids']=array(1);$GLOBALS['wp_query_found_posts']=1;$GLOBALS['wp_query_max_pages']=1;
    $cases=array(
        array('rest_status',rcp_req('/metisbot/v1/status')),
        array('rest_health',rcp_req('/metisbot/v1/health')),
        array('rest_diagnostic',rcp_req('/metisbot/v1/diagnostic')),
        array('rest_webhook_queue_status',rcp_req('/metisbot/v1/webhooks/status')),
        array('rest_webhook_worker',rcp_req('/metisbot/v1/worker/run')),
        array('rest_products',rcp_req('/metisbot/v1/products')),
        array('rest_product',rcp_req('/metisbot/v1/products/1',array('id'=>1))),
        array('rest_order',rcp_req('/metisbot/v1/orders/7',array('id'=>7,'customer'=>'ali@example.test'))),
    );
    foreach($cases as $case){$resp=$c->{$case[0]}($case[1]);rcp_assert_no_store($resp);}
});

test_case('products pagination clamps per_page and normalizes zero page without changing total headers',function(){
    $c=rcp_reset();
    $GLOBALS['wp_query_ids']=array();$GLOBALS['wp_query_found_posts']=1234;$GLOBALS['wp_query_max_pages']=13;
    $r=$c->rest_products(rcp_req('/metisbot/v1/products',array('page'=>0,'per_page'=>99999)));
    assert_instance_of('WP_REST_Response',$r);
    assert_same(1,$GLOBALS['wp_last_query_args']['paged']);
    assert_same(100,$GLOBALS['wp_last_query_args']['posts_per_page']);
    assert_same('1234',$r->get_headers()['X-WP-Total']);
    assert_same('13',$r->get_headers()['X-WP-TotalPages']);
    assert_same('0',$r->get_headers()['X-MetisBot-Skipped']);
});

test_case('products pagination defaults zero per_page to 50 and accepts very large positive page as an opaque page number',function(){
    $c=rcp_reset();
    $r=$c->rest_products(rcp_req('/metisbot/v1/products',array('page'=>'2147483647','per_page'=>0)));
    assert_instance_of('WP_REST_Response',$r);
    assert_same(2147483647,$GLOBALS['wp_last_query_args']['paged']);
    assert_same(50,$GLOBALS['wp_last_query_args']['posts_per_page']);
});

test_case('products status filter is deduplicated and restricted to allowed publication states',function(){
    $c=rcp_reset(array('woo_include_unpublished'=>'1'));
    $c->rest_products(rcp_req('/metisbot/v1/products',array('status'=>'publish,publish,private,trash,INVALID,draft')));
    assert_same(array('publish','private','draft'),$GLOBALS['wp_last_query_args']['post_status']);
});

test_case('products ordering contract normalizes id case and rejects unsupported order values',function(){
    $c=rcp_reset();
    $c->rest_products(rcp_req('/metisbot/v1/products',array('orderby'=>'id','order'=>'sideways')));
    assert_same('ID',$GLOBALS['wp_last_query_args']['orderby']);
    assert_same('ASC',$GLOBALS['wp_last_query_args']['order']);
});

test_case('variation inclusion remains capability-gated even when query explicitly requests it',function(){
    $c=rcp_reset(array('capabilities'=>array('woocommerce_pro'=>false)));
    $c->rest_products(rcp_req('/metisbot/v1/products',array('include_variations'=>'yes')));
    assert_same(array('product'),$GLOBALS['wp_last_query_args']['post_type']);
    $o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);$o['capabilities']['woocommerce_pro']=true;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    $c->rest_products(rcp_req('/metisbot/v1/products',array('include_variations'=>'yes')));
    assert_same(array('product','product_variation'),$GLOBALS['wp_last_query_args']['post_type']);
});

exit(run_registered_tests());
