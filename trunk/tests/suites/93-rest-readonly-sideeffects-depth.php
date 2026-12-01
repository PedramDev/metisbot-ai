<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rrs_reset(){metisbot_test_reset_all();metisbot_test_options(array('local_logging_enabled'=>'0','remote_logging_enabled'=>'0'));return metisbot_test_connector();}
function rrs_snapshot(){return array('options'=>$GLOBALS['wp_options'],'queue'=>$GLOBALS['wpdb']->queue,'sync'=>$GLOBALS['wpdb']->sync,'schedules'=>$GLOBALS['wp_schedules'],'remote'=>$GLOBALS['wp_remote_calls'],'transients'=>$GLOBALS['wp_transients']);}
function rrs_req($route,$params=array()){$r=new WP_REST_Request('GET',$route);foreach($params as $k=>$v)$r->set_param($k,$v);return $r;}

test_case('status health and diagnostic GET endpoints do not enqueue work schedule cron or issue network requests',function(){
    $c=rrs_reset();$before=rrs_snapshot();
    foreach(array(array('rest_status','/metisbot/v1/status'),array('rest_health','/metisbot/v1/health'),array('rest_diagnostic','/metisbot/v1/diagnostic')) as $x){$r=$c->{$x[0]}(rrs_req($x[1]));assert_instance_of('WP_REST_Response',$r);}
    $after=rrs_snapshot();assert_same($before['queue'],$after['queue']);assert_same($before['sync'],$after['sync']);assert_same($before['schedules'],$after['schedules']);assert_same($before['remote'],$after['remote']);assert_same($before['transients'],$after['transients']);
});

test_case('product collection and single-product GET endpoints remain read-only against queue cron and external transport',function(){
    $c=rrs_reset();metisbot_test_wp_post(11,'product');$GLOBALS['wc_products'][11]=new WC_Product(11);$GLOBALS['wp_query_ids']=array(11);$GLOBALS['wp_query_found_posts']=1;$GLOBALS['wp_query_max_pages']=1;$before=rrs_snapshot();
    $a=$c->rest_products(rrs_req('/metisbot/v1/products'));$b=$c->rest_product(rrs_req('/metisbot/v1/products/11',array('id'=>11)));assert_instance_of('WP_REST_Response',$a);assert_instance_of('WP_REST_Response',$b);
    $after=rrs_snapshot();assert_same($before['queue'],$after['queue']);assert_same($before['sync'],$after['sync']);assert_same($before['schedules'],$after['schedules']);assert_same($before['remote'],$after['remote']);
});

test_case('order tracking GET remains read-only after successful customer verification',function(){
    $c=rrs_reset();$GLOBALS['wc_orders'][71]=new WC_Order(71,array('email'=>'buyer@example.test'));$before=rrs_snapshot();$r=$c->rest_order(rrs_req('/metisbot/v1/orders/71',array('id'=>71,'customer'=>'buyer@example.test')));assert_instance_of('WP_REST_Response',$r);$after=rrs_snapshot();assert_same($before['queue'],$after['queue']);assert_same($before['sync'],$after['sync']);assert_same($before['schedules'],$after['schedules']);assert_same($before['remote'],$after['remote']);
});

test_case('invalid product and order GETs do not create retry or diagnostic side effects',function(){
    $c=rrs_reset();$before=rrs_snapshot();$p=$c->rest_product(rrs_req('/metisbot/v1/products/999',array('id'=>999)));$o=$c->rest_order(rrs_req('/metisbot/v1/orders/999',array('id'=>999,'customer'=>'nobody@example.test')));assert_instance_of('WP_Error',$p);assert_instance_of('WP_Error',$o);$after=rrs_snapshot();assert_same($before['queue'],$after['queue']);assert_same($before['sync'],$after['sync']);assert_same($before['schedules'],$after['schedules']);assert_same($before['remote'],$after['remote']);
});

exit(run_registered_tests());
