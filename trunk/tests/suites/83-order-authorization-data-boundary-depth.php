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

test_case('order customer proof matches national numbers with or without a country code (2.1.3)',function(){
    $c=oadb_reset();
    $auth=fn($o,$proof)=>invoke_private($c,'is_order_tracking_customer_authorized',array($o,$proof));
    // A billing phone stored in the national form, asked for in every common fa/en form.
    $ir=new WC_Order(2101,array('email'=>'buyer@example.test','phone'=>'09123456789','key'=>'wc_order_2101'));
    foreach(array('09123456789','+989123456789','00989123456789','989123456789','9123456789','۰۹۱۲۳۴۵۶۷۸۹','+۹۸۹۱۲۳۴۵۶۷۸۹','٠٩١٢٣٤٥٦٧٨٩','0912 345 6789','0912-345-6789','+98 912 345 6789','(0098) 912-345-6789') as $proof){assert_true($auth($ir,$proof),$proof);}
    // The same number stored in Persian digits or with the country code.
    foreach(array('۰۹۱۲۳۴۵۶۷۸۹','+98 912 345 6789','989123456789','00989123456789') as $stored){
        $o=new WC_Order(2102,array('phone'=>$stored));
        foreach(array('09123456789','+989123456789','۰۹۱۲۳۴۵۶۷۸۹') as $proof){assert_true($auth($o,$proof),$stored.' / '.$proof);}
    }
    // A non-Iranian number with a 9-digit national part: Berlin +49 30 1234567.
    $de=new WC_Order(2103,array('phone'=>'+49 30 1234567'));
    foreach(array('+49 30 1234567','0049301234567','49301234567','030 1234567','301234567') as $proof){assert_true($auth($de,$proof),$proof);}
    $de_local=new WC_Order(2104,array('phone'=>'030 1234567'));
    foreach(array('+49 30 1234567','0049 30 1234567') as $proof){assert_true($auth($de_local,$proof),'national store number / '.$proof);}
    // A different number, a short suffix, a prefix longer than a country code.
    foreach(array('09123456788','+989123456788','08123456789','4567','6789','3456789','23456789','123456789','+12349123456789') as $proof){assert_false($auth($ir,$proof),$proof);}
    foreach(array('+49 30 1234568','+33 30 1234567','1234567','01234567') as $proof){assert_false($auth($de,$proof),$proof);}
    // A wrong country code sharing a suffix shorter than 8 digits.
    $uk=new WC_Order(2105,array('phone'=>'+44 7123456'));
    foreach(array('+33 7123456','0033 7123456','7123456','07123456','+1 7123456') as $proof){assert_false($auth($uk,$proof),$proof);}
    assert_true($auth($uk,'+44 712 3456'),'short numbers still match exactly');
    // Email and order key paths are unchanged.
    assert_true($auth($ir,'Buyer@Example.Test'));
    assert_true($auth($ir,'wc_order_2101'));
    assert_false($auth($ir,'WC_ORDER_2101'));
    $m=new ReflectionMethod('MetisBot_AI_Connector','order_phones_match');$m->setAccessible(true);
    assert_true($m->invoke(null,'09123456789','+989123456789'),'order_phones_match: country code added');
    assert_true($m->invoke(null,'+49 30 1234567','030 1234567'),'order_phones_match: country code left out');
    assert_false($m->invoke(null,'09121234567','21234567'),'order_phones_match: a bare 8-digit suffix of a national store number');
    assert_false($m->invoke(null,'','09123456789'),'order_phones_match: empty store number');
});

exit(run_registered_tests());
