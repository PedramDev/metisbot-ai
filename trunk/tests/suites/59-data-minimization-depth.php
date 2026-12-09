<?php
require_once __DIR__.'/../harness/load-plugin.php';

function dmd_reset($over=array()){metisbot_test_reset_all();metisbot_test_options($over);return metisbot_test_connector();}
function dmd_capture(callable $fn){$noise=array();set_error_handler(function($s,$m,$f,$l)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('order AI payload is an explicit allowlist and excludes direct customer credentials',function(){
    $c=dmd_reset();
    $p=new WC_Product(10,array('sku'=>'SKU-SECRET-FREE'));
    $o=new WC_Order(77,array(
        'email'=>'private@example.test','phone'=>'+989121234567','key'=>'wc_private_key',
        'first'=>'Ali','last'=>'Customer','payment'=>'Gateway Label',
        'items'=>array(new WC_Order_Item_Product('Item',2,123.4,$p)),
        'meta'=>array('_tracking_number'=>'TRACK-77','_tracking_url'=>'https://carrier.example/77'),
    ));
    $payload=invoke_private($c,'map_order_for_ai',array($o));
    $expected=array('found','authorized','order_id','order_number','status','created_at_utc','total','currency','payment_method','customer_name','tracking_number','tracking_url','items','tracking_carrier','estimated_delivery');
    assert_same($expected,array_keys($payload));
    $json=wp_json_encode($payload);
    foreach(array('private@example.test','+989121234567','wc_private_key','billing_address','shipping_address') as $secret)assert_not_contains($secret,$json,$secret);
    assert_same('Ali Customer',$payload['customer_name']);assert_same('TRACK-77',$payload['tracking_number']);assert_same('SKU-SECRET-FREE',$payload['items'][0]['sku']);
});

test_case('corrupt Woo order scalar fields fail safe without Array serialization or warnings',function(){
    $c=dmd_reset();
    $p=new WC_Product(10,array('sku'=>array('BAD-SKU')));
    $o=new WC_Order(78,array(
        'number'=>array('78'),'status'=>array('processing'),'total'=>array(99),'currency'=>array('IRR'),'payment'=>array('Card'),
        'first'=>array('Ali'),'last'=>(object)array('x'=>'Customer'),
        'items'=>array(new WC_Order_Item_Product(array('Bad Item'),array(2),array(12.3),$p)),
        'meta'=>array('_tracking_number'=>array('TRACK'),'_tracking_url'=>(object)array('url'=>'x'),'_wc_shipment_tracking_items'=>array(array('tracking_number'=>array('N'),'tracking_url'=>array('U')))),
    ));
    list($payload,$noise)=dmd_capture(function()use($c,$o){return invoke_private($c,'map_order_for_ai',array($o));});
    assert_count(0,$noise);assert_not_contains('Array',wp_json_encode($payload));
    assert_same('',$payload['order_number']);assert_same('',$payload['status']);assert_same(0.0,$payload['total']);assert_same('',$payload['currency']);assert_same('',$payload['payment_method']);assert_same('',$payload['customer_name']);assert_same('',$payload['tracking_number']);assert_same('',$payload['tracking_url']);
    assert_same('',$payload['items'][0]['name']);assert_same('',$payload['items'][0]['sku']);assert_same(0,$payload['items'][0]['quantity']);assert_same(0.0,$payload['items'][0]['total']);
});

test_case('product AI payload exposes only the documented product synchronization fields',function(){
    $c=dmd_reset();$GLOBALS['wc_products'][21]=new WC_Product(21,array('sku'=>'SKU-21','price'=>'100','regular_price'=>'120','sale_price'=>'90'));
    metisbot_test_wp_post(21,'product');
    $payload=invoke_private($c,'map_product_for_ai',array($GLOBALS['wc_products'][21]));
    $expected=array('id','parent_id','parent_name','name','slug','permalink','type','status','modified_gmt','short_description','description','sku','price','regular_price','sale_price','currency','on_sale','stock_status','stock_quantity','manage_stock','catalog_visibility','backorders','related_ids','upsell_ids','cross_sell_ids','images','attributes','categories','tags');
    assert_same($expected,array_keys($payload));
    foreach(array('api_key','integration_token','order_key','billing_email','password','meta_data') as $forbidden)assert_false(array_key_exists($forbidden,$payload));
});

test_case('WordPress AI content payload is an explicit allowlist and never includes author credentials or raw post meta',function(){
    $c=dmd_reset();metisbot_test_wp_post(31,'post','publish','Public','Body','Excerpt');update_post_meta(31,'private_token','SECRET-META');
    $post=get_post(31);$payload=invoke_private($c,'map_wordpress_content_for_ai',array($post));
    $expected=array('id','post_type','status','title','excerpt','content','taxonomies','url','modified_gmt','checksum');
    assert_same($expected,array_keys($payload));
    $json=wp_json_encode($payload);assert_not_contains('SECRET-META',$json);assert_not_contains('private_token',$json);assert_false(array_key_exists('author_email',$payload));
});

exit(run_registered_tests());
