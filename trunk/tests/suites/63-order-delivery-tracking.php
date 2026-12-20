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

test_case('2.3.5 order_tracking_from_meta reads Postex parcels: the newest with a tracking_code, carrier from courier_name',function(){
    $t=odt_track(array('postex_shipping_data'=>array(
        array('parcel_no'=>1,'courier_name'=>'Tipax','tracking_code'=>'TPX-1'),
        array('parcel_no'=>2,'courier_name'=>'پست پیشتاز','tracking_code'=>' 987654321098765432109876 '),
        array('parcel_no'=>3,'courier_name'=>'Chapar','tracking_code'=>''),
        'bad',
    )));
    assert_same(array('number'=>'987654321098765432109876','url'=>'','carrier'=>'iran_post'),$t);
    assert_same(array('number'=>'TPX-1','url'=>'','carrier'=>'tipax'),odt_track(array('postex_shipping_data'=>array(array('courier_name'=>'Tipax','tracking_code'=>'TPX-1')))));
    assert_same(array('number'=>'P9','url'=>'','carrier'=>''),odt_track(array('postex_shipping_data'=>array(array('tracking_code'=>'P9')))));
});

test_case('2.3.5 order_tracking_from_meta reads COD24 _cod24_info barcode: post is Iran Post, tipax is Tipax',function(){
    assert_same(array('number'=>'123456789012345678901234','url'=>'','carrier'=>'iran_post'),odt_track(array('_cod24_info'=>array('barcode'=>'123456789012345678901234','serial'=>'S1','shipping_type'=>'post'))));
    assert_same(array('number'=>'TX77','url'=>'','carrier'=>'tipax'),odt_track(array('_cod24_info'=>array('barcode'=>'TX77','shipping_type'=>'Tipax'))));
    assert_same(array('number'=>'C1','url'=>'','carrier'=>''),odt_track(array('_cod24_info'=>array('barcode'=>'C1'))));
    assert_same(array('number'=>'','url'=>'','carrier'=>''),odt_track(array('_cod24_info'=>array('barcode'=>'','serial'=>'S2'))));
});

test_case('2.3.5 order_tracking_from_meta reads Woosalam / Basalam codes as Iran Post (gate code first)',function(){
    assert_same(array('number'=>'GATE1','url'=>'','carrier'=>'iran_post'),odt_track(array('_salam_gate_tracking_code'=>'GATE1','_basalam_order_tracking_code'=>'MARKET1')));
    assert_same(array('number'=>'MARKET1','url'=>'','carrier'=>'iran_post'),odt_track(array('_salam_gate_tracking_code'=>' ','_basalam_order_tracking_code'=>'MARKET1')));
});

test_case('2.3.5 order_tracking_from_meta reads the small Iran Post plugins (iranot with its carrier, Jetexir, todpir)',function(){
    assert_same(array('number'=>'IR1','url'=>'','carrier'=>'iran_post'),odt_track(array('_iranot_tracking_code'=>'IR1','_iranot_carrier'=>'post-pishtaz')));
    assert_same(array('number'=>'IR2','url'=>'','carrier'=>'iran_post'),odt_track(array('_iranot_tracking_code'=>'IR2')));
    assert_same(array('number'=>'IR3','url'=>'','carrier'=>'chapar'),odt_track(array('_iranot_tracking_code'=>'IR3','_iranot_carrier'=>'Chapar')));
    assert_same(array('number'=>'J1','url'=>'','carrier'=>'iran_post'),odt_track(array('_jetexir_ir_post_tracking_code'=>'J1','_todpir_tracking_code'=>'T1')));
    assert_same(array('number'=>'T1','url'=>'','carrier'=>'iran_post'),odt_track(array('_todpir_tracking_code'=>'T1')));
});

test_case('2.3.5 order_tracking_from_meta keeps its source order: post_barcode, shipment items, then the Iranian plugins, then the plain meta',function(){
    $all=array('post_barcode'=>'PB','_wc_shipment_tracking_items'=>array(array('tracking_number'=>'AST1','tracking_provider'=>'dhl')),
        'postex_shipping_data'=>array(array('courier_name'=>'Tipax','tracking_code'=>'PX')),'_cod24_info'=>array('barcode'=>'CD','shipping_type'=>'post'),
        '_salam_gate_tracking_code'=>'SG','_iranot_tracking_code'=>'IO','_jetexir_ir_post_tracking_code'=>'JX','_todpir_tracking_code'=>'TD',
        '_tracking_number'=>'OLD','_tracking_url'=>'https://t.test/OLD');
    $expected=array('PB','AST1','PX','CD','SG','IO','JX','TD','OLD');
    $keys=array('post_barcode','_wc_shipment_tracking_items','postex_shipping_data','_cod24_info','_salam_gate_tracking_code','_iranot_tracking_code','_jetexir_ir_post_tracking_code','_todpir_tracking_code');
    foreach($expected as $i=>$number){
        assert_same($number,odt_track($all)['number'],'step '.$i);
        if(isset($keys[$i]))unset($all[$keys[$i]]);
    }
    assert_same(array('number'=>'OLD','url'=>'https://t.test/OLD','carrier'=>''),odt_track($all));
});

test_case('2.3.5 the Iranian keys ignore non-scalar values and return null when none has a code',function(){
    $bad=array('postex_shipping_data'=>array(array('tracking_code'=>array('X')),array('tracking_code'=>(object)array())),'_cod24_info'=>array('barcode'=>array('1')),
        '_salam_gate_tracking_code'=>array('2'),'_basalam_order_tracking_code'=>array(),'_iranot_tracking_code'=>(object)array(),'_jetexir_ir_post_tracking_code'=>array(),'_todpir_tracking_code'=>null);
    assert_same(array('number'=>'','url'=>'','carrier'=>''),odt_track($bad));
    $c=odt_reset();
    $scalar=function($value){return is_scalar($value)?trim((string)$value):'';};
    assert_same(null,invoke_private($c,'order_tracking_from_iranian_meta',array(new WC_Order(95,array('meta'=>$bad)),$scalar)));
    assert_same(array('number'=>'Z1','url'=>'','carrier'=>'iran_post'),invoke_private($c,'order_tracking_from_iranian_meta',array(new WC_Order(96,array('meta'=>array('_todpir_tracking_code'=>'Z1'))),$scalar)));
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
