<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rdd_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function rdd_req($params=array()){$r=new WP_REST_Request('GET','/metisbot/v1/products');foreach($params as $k=>$v)$r->set_param($k,$v);return $r;}

test_case('GMT normalization rejects impossible calendar dates instead of silently rolling them forward',function(){
    $c=rdd_reset();
    foreach(array('2026-02-31','2025-02-29','2026-04-31','2026-00-10','2026-13-01','2026-01-01T25:00:00Z') as $bad){assert_same('',invoke_private($c,'normalize_gmt_datetime',array($bad)),$bad);}
    assert_same('2024-02-29 00:00:00',invoke_private($c,'normalize_gmt_datetime',array('2024-02-29')));
});

test_case('GMT normalization preserves exact instant across supported timezone offsets',function(){
    $c=rdd_reset();
    $cases=array(
        '2026-08-26T10:00:00+02:00'=>'2026-08-26 08:00:00',
        '2026-08-26T03:30:00-04:30'=>'2026-08-26 08:00:00',
        '2026-08-26T08:00:00Z'=>'2026-08-26 08:00:00',
        '2026-08-26 08:00:00 UTC'=>'2026-08-26 08:00:00',
    );
    foreach($cases as $input=>$expected)assert_same($expected,invoke_private($c,'normalize_gmt_datetime',array($input)),$input);
});

test_case('products REST passes normalized delta boundaries to WP Query with documented inclusivity',function(){
    $c=rdd_reset();$GLOBALS['wp_query_ids']=array();
    $out=$c->rest_products(rdd_req(array('modified_after'=>'2026-08-26T10:00:00+02:00','modified_before'=>'2026-08-27T08:00:00Z')));
    assert_instance_of('WP_REST_Response',$out);$dq=$GLOBALS['wp_last_query_args']['date_query'];assert_count(2,$dq);
    assert_same(array('column'=>'post_modified_gmt','after'=>'2026-08-26 08:00:00','inclusive'=>false),$dq[0]);
    assert_same(array('column'=>'post_modified_gmt','before'=>'2026-08-27 08:00:00','inclusive'=>true),$dq[1]);
    assert_same('2026-08-26 08:00:00',$out->get_headers()['X-MetisBot-Delta-After']);
});

test_case('products REST ignores malformed delta dates instead of querying a normalized unintended day',function(){
    $c=rdd_reset();$GLOBALS['wp_query_ids']=array();
    $out=$c->rest_products(rdd_req(array('modified_after'=>'2026-02-31','modified_before'=>'not-a-date')));
    assert_instance_of('WP_REST_Response',$out);assert_same(array(),$GLOBALS['wp_last_query_args']['date_query']);assert_false(array_key_exists('X-MetisBot-Delta-After',$out->get_headers()));
});

test_case('products REST status allowlist cannot be widened by duplicate whitespace or unknown statuses',function(){
    $c=rdd_reset();$GLOBALS['wp_query_ids']=array();
    $c->rest_products(rdd_req(array('status'=>' publish, publish , private,trash,inherit,evil ')));
    assert_same(array('publish'),$GLOBALS['wp_last_query_args']['post_status']);
    $o=invoke_private($c,'get_options');$o['woo_include_unpublished']='1';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    $c->rest_products(rdd_req(array('status'=>' draft, private,trash,pending,draft ')));
    assert_same(array('draft','private','pending'),$GLOBALS['wp_last_query_args']['post_status']);
});

test_case('products REST extreme pagination remains positive and per-page bounded without arithmetic warnings',function(){
    $c=rdd_reset();$GLOBALS['wp_query_ids']=array();
    foreach(array(array('0','0',1,50),array('-9','-4',9,4),array('999999999','999999999',999999999,100)) as $case){
        $c->rest_products(rdd_req(array('page'=>$case[0],'per_page'=>$case[1])));assert_same($case[2],$GLOBALS['wp_last_query_args']['paged']);assert_same($case[3],$GLOBALS['wp_last_query_args']['posts_per_page']);
    }
});

exit(run_registered_tests());
