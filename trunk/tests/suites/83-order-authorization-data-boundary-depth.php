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

test_case('order customer proof matches one mobile number in national and international forms (2.1.1)',function(){
    $c=oadb_reset();$o=new WC_Order(2004,array('phone'=>'+98 (912) 123-4567'));
    foreach(array('09121234567','00989121234567','9121234567','۰۹۱۲۱۲۳۴۵۶۷','٠٩١٢١٢٣٤٥٦٧','0912 123 4567') as $proof){assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($o,$proof)),$proof);}
    foreach(array('09121234568','08121234567','1234567','123') as $proof){assert_false(invoke_private($c,'is_order_tracking_customer_authorized',array($o,$proof)),$proof);}
    $local=new WC_Order(2005,array('phone'=>'۰۹۱۲۱۲۳۴۵۶۷'));
    assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($local,'+989121234567')),'Persian digits in the billing phone');
    $short=new WC_Order(2006,array('phone'=>'1234567'));
    assert_true(invoke_private($c,'is_order_tracking_customer_authorized',array($short,'123-4567')),'short numbers match exactly');
    assert_false(invoke_private($c,'is_order_tracking_customer_authorized',array($short,'01234567')),'short numbers never match by suffix');
    $m=new ReflectionMethod('MetisBot_AI_Connector','order_phone_digits');$m->setAccessible(true);
    assert_same('09121234567',$m->invoke(null,'۰۹۱۲ ۱۲۳-۴۵۶۷'),'order_phone_digits folds Persian digits and drops separators');
});

exit(run_registered_tests());
