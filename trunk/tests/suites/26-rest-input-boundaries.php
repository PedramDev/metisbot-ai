<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rib_reset($overrides=array()){ metisbot_test_reset_all(); return array(metisbot_test_connector(), metisbot_test_options($overrides)); }
function rib_req($method='GET',$route='/metisbot/v1/products',$params=array()){ $r=new WP_REST_Request($method,$route); foreach($params as $k=>$v){ $r->set_param($k,$v); } $r->set_header('x-metisbot-key',metisbot_test_key()); return $r; }
function rib_err_code($v){ return $v instanceof WP_Error ? $v->get_error_code() : ''; }

$bad=array(array('x'),array(array('nested')),(object)array('x'=>1));
foreach($bad as $idx=>$value){
    test_case("REST worker source malformed type {$idx} is warning-free and defaults safely",function()use($value){
        [$c,$o]=rib_reset();
        $r=rib_req('POST','/metisbot/v1/worker/run',array('source'=>$value));
        $out=$c->rest_webhook_worker($r);
        assert_true($out instanceof WP_REST_Response);
    });
    test_case("REST products scalar filters malformed type {$idx} fail safely",function()use($value){
        [$c,$o]=rib_reset();
        $GLOBALS['wp_query_ids']=array();
        $r=rib_req('GET','/metisbot/v1/products',array(
            'page'=>$value,'per_page'=>$value,'status'=>$value,'include_variations'=>$value,
            'modified_after'=>$value,'modified_before'=>$value,'orderby'=>$value,'order'=>$value,
        ));
        $out=$c->rest_products($r);
        assert_true($out instanceof WP_REST_Response || $out instanceof WP_Error);
        if($out instanceof WP_REST_Response){
            assert_same(1,$GLOBALS['wp_last_query_args']['paged']);
            assert_same(50,$GLOBALS['wp_last_query_args']['posts_per_page']);
            assert_same('ID',$GLOBALS['wp_last_query_args']['orderby']);
            assert_same('ASC',$GLOBALS['wp_last_query_args']['order']);
        }
    });
    test_case("REST product id malformed type {$idx} does not widen to arbitrary product",function()use($value){
        [$c,$o]=rib_reset();
        $r=rib_req('GET','/metisbot/v1/products/x',array('id'=>$value));
        $out=$c->rest_product($r);
        assert_same('metisbot_ai_product_not_found',rib_err_code($out));
    });
    test_case("REST order id/customer malformed type {$idx} is bad request without warning",function()use($value){
        [$c,$o]=rib_reset();
        $r=rib_req('GET','/metisbot/v1/orders/x',array('id'=>$value,'customer'=>$value));
        $out=$c->rest_order($r);
        assert_same('metisbot_ai_order_bad_request',rib_err_code($out));
    });
}

test_case('REST scalar parameter helper rejects non scalar values and preserves scalar values',function(){
    [$c,$o]=rib_reset();
    $r=rib_req('GET','/metisbot/v1/health',array('probe'=>'value'));
    assert_same('value',invoke_private($c,'rest_scalar_param',array($r,'probe','fallback')));
    $r->set_param('probe',array('bad'));
    assert_same('fallback',invoke_private($c,'rest_scalar_param',array($r,'probe','fallback')));
    assert_same('fallback',invoke_private($c,'rest_scalar_param',array(null,'probe','fallback')));
});

test_case('REST health deep accepts only explicit scalar true markers',function(){
    [$c,$o]=rib_reset();
    foreach(array(array('1'),(object)array('x'=>1),1,true,'yes','0',null) as $v){
        $r=rib_req('GET','/metisbot/v1/health',array('deep'=>$v));
        $d=$c->rest_health($r)->get_data();
        assert_false($d['deep'],var_export($v,true));
    }
    foreach(array('1','true') as $v){ $r=rib_req('GET','/metisbot/v1/health',array('deep'=>$v)); $d=$c->rest_health($r)->get_data(); assert_true($d['deep']); }
});

test_case('REST product pagination and ordering boundaries remain clamped and allowlisted',function(){
    [$c,$o]=rib_reset(); $GLOBALS['wp_query_ids']=array();
    $r=rib_req('GET','/metisbot/v1/products',array('page'=>'0','per_page'=>'999999','orderby'=>'DROP TABLE','order'=>'sideways'));
    $out=$c->rest_products($r); assert_true($out instanceof WP_REST_Response);
    assert_same(1,$GLOBALS['wp_last_query_args']['paged']); assert_same(100,$GLOBALS['wp_last_query_args']['posts_per_page']);
    assert_same('ID',$GLOBALS['wp_last_query_args']['orderby']); assert_same('ASC',$GLOBALS['wp_last_query_args']['order']);
});

test_case('REST token authentication ignores malformed non-string headers',function(){
    [$c,$o]=rib_reset(); $r=rib_req(); $r->set_header('x-metisbot-key',array('test-token'));
    $e=$c->rest_token_permission_check($r); assert_same('metisbot_ai_forbidden',rib_err_code($e));
    $r=rib_req(); $r->set_header('x-metisbot-key',''); $r->set_header('authorization',array('Bearer test-token'));
    $e=$c->rest_token_permission_check($r); assert_same('metisbot_ai_forbidden',rib_err_code($e));
});

exit(run_registered_tests());
