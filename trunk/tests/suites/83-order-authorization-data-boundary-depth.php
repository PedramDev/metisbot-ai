<?php
require_once __DIR__.'/../harness/load-plugin.php';
function oadb_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function oadb_capture(callable $fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('order customer proof rejects non-scalar caller input warning-free',function(){
    $c=oadb_reset();$o=new WC_Order(2001);
    foreach(array(array('ali@example.test'),(object)array('x'=>1)) as $bad){[$ok,$noise]=oadb_capture(fn()=>invoke_private($c,'is_order_tracking_customer_authorized',array($o,$bad)));assert_false($ok);assert_count(0,$noise);}
});

test_case('order customer proof rejects corrupt billing email phone and order key containers warning-free',function(){
    $c=oadb_reset();$o=new WC_Order(2002,array('email'=>array('ali@example.test'),'phone'=>(object)array('x'=>1),'key'=>array('wc_order_abc')));
    foreach(array('ali@example.test','989121234567','wc_order_abc') as $proof){[$ok,$noise]=oadb_capture(fn()=>invoke_private($c,'is_order_tracking_customer_authorized',array($o,$proof)));assert_false($ok);assert_count(0,$noise);}
});

test_case('order customer proof preserves exact email phone and key matching semantics',function(){
    $c=oadb_reset();$o=new WC_Order(2003,array('email'=>'Ali@Example.Test','phone'=>'+98 (912) 123-4567','key'=>'wc_order_secret'));
    assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($o,'ali@example.test')));
    assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($o,'+98-912-123-4567')));
    assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($o,'wc_order_secret')));
    assert_false(invoke_private($c,'is_order_tracking_customer_authorized',array($o,'WC_ORDER_SECRET')));
});

exit(run_registered_tests());
