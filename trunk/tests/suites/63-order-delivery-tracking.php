<?php
require_once __DIR__.'/../harness/load-plugin.php';
// 2.2.0: the order card's Iran Post tracking code (post_barcode first) and expected delivery day.
function odt_reset(){metisbot_test_reset_all();metisbot_test_options(array());unset($GLOBALS['wp_filters']['metisbot_ai_order_estimated_delivery']);return metisbot_test_connector();}
function odt_track($meta){$c=odt_reset();return invoke_private($c,'order_tracking_from_meta',array(new WC_Order(90,array('meta'=>$meta))));}
function odt_eta($meta){$c=odt_reset();return invoke_private($c,'order_estimated_delivery',array(new WC_Order(91,array('meta'=>$meta))));}

test_case('order_tracking_from_meta reads post_barcode first as an Iran Post code',function(){
    $t=odt_track(array('post_barcode'=>' 123456789012345678901234 ','_wc_shipment_tracking_items'=>array(array('tracking_number'=>'AST1','tracking_provider'=>'dhl')),'_tracking_number'=>'OLD'));
    assert_same(array('number'=>'123456789012345678901234','url'=>'','carrier'=>'iran_post'),$t);
});

test_case('order_tracking_from_meta falls back to the newest shipment tracking item with a number',function(){
    $t=odt_track(array('_wc_shipment_tracking_items'=>array(
        array('tracking_number'=>'FIRST','tracking_provider'=>'dhl','custom_tracking_link'=>'https://dhl.test/1'),
        array('tracking_number'=>'SECOND','tracking_provider'=>'Iran Post','custom_tracking_link'=>''),
        array('tracking_number'=>'','tracking_provider'=>'ups'),
    )));
    assert_same('SECOND',$t['number']);assert_same('iran_post',$t['carrier']);assert_same('',$t['url']);
    $t=odt_track(array('_wc_shipment_tracking_items'=>array(array('tracking_number'=>'X9','custom_tracking_provider'=>'My Courier!','tracking_url'=>'https://c.test/x9'))));
    assert_same(array('number'=>'X9','url'=>'https://c.test/x9','carrier'=>'my-courier'),$t);
});

test_case('order_tracking_from_meta keeps the plain tracking meta as the last source and ignores non-scalars',function(){
    assert_same(array('number'=>'TRK','url'=>'https://t.test/TRK','carrier'=>''),odt_track(array('_tracking_number'=>'TRK','_tracking_url'=>'https://t.test/TRK')));
    assert_same(array('number'=>'','url'=>'','carrier'=>''),odt_track(array('post_barcode'=>array('1'),'_wc_shipment_tracking_items'=>array('bad',array('tracking_number'=>array('N'))),'_tracking_number'=>(object)array())));
});

test_case('tracking_carrier_slug recognises Iran Post names and slugs',function(){
    $c=odt_reset();
    foreach(array('iran-post','Iran Post','post-ir','post_of_iran','پست جمهوری اسلامی','https://tracking.post.ir/') as $name)assert_same('iran_post',invoke_private($c,'tracking_carrier_slug',array($name)),$name);
    assert_same('dhl-express',invoke_private($c,'tracking_carrier_slug',array('DHL Express')));
    assert_same('',invoke_private($c,'tracking_carrier_slug',array('  ')));
    assert_same(40,strlen(invoke_private($c,'tracking_carrier_slug',array(str_repeat('a',90)))));
});

test_case('order_estimated_delivery reads the delivery-date plugins in order',function(){
    $day=gmmktime(0,0,0,12,16,2026);
    assert_same('2026-12-16',odt_eta(array('_orddd_timestamp'=>(string)$day,'delivery_date'=>'2026-12-20')));
    assert_same('2026-12-16',odt_eta(array('_orddd_lite_timestamp'=>$day)));
    assert_same('2026-12-16',odt_eta(array('_orderable_order_timestamp'=>$day)));
    assert_same('2026-12-16',odt_eta(array('jckwds_timestamp'=>$day+3600)));
    assert_same('2026-12-16',odt_eta(array('_jckwds_timestamp'=>$day+3600)));
    assert_same('2026-12-20',odt_eta(array('delivery_date'=>'2026-12-20')));
    assert_same('',odt_eta(array()));
});

test_case('order_estimated_delivery takes the site filter and still validates it',function(){
    $c=odt_reset();
    add_filter('metisbot_ai_order_estimated_delivery',function($date,$order){return $order->get_id()===92?'2027-01-05':$date;},10,2);
    assert_same('2027-01-05',invoke_private($c,'order_estimated_delivery',array(new WC_Order(92))));
    unset($GLOBALS['wp_filters']['metisbot_ai_order_estimated_delivery']);
    add_filter('metisbot_ai_order_estimated_delivery',function(){return '2026-02-30';});
    assert_same('',invoke_private($c,'order_estimated_delivery',array(new WC_Order(93))));
    unset($GLOBALS['wp_filters']['metisbot_ai_order_estimated_delivery']);
});

test_case('delivery_day_from_value accepts only real days in range',function(){
    $c=odt_reset();
    $cases=array(array('2026-12-16','2026-12-16'),array('2026-13-01',''),array('2026-02-29',''),array('1999-12-31',''),array('16/12/2026',''),array(true,''),array(array('2026-12-16'),''),array(null,''),array('',''));
    foreach($cases as $case)assert_same($case[1],invoke_private($c,'delivery_day_from_value',array($case[0],false)),var_export($case[0],true));
    assert_same('2026-12-16',invoke_private($c,'delivery_day_from_value',array((string)gmmktime(0,0,0,12,16,2026),false)));
});

test_case('order AI payload carries tracking_carrier and estimated_delivery (2.2.0)',function(){
    $c=odt_reset();
    $o=new WC_Order(94,array('meta'=>array('post_barcode'=>'123456789012345678901234','delivery_date'=>'2026-12-16')));
    $m=invoke_private($c,'map_order_for_ai',array($o));
    assert_same('123456789012345678901234',$m['tracking_number']);assert_same('iran_post',$m['tracking_carrier']);assert_same('2026-12-16',$m['estimated_delivery']);
});

exit(run_registered_tests());
