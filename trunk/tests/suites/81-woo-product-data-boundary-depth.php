<?php
require_once __DIR__.'/../harness/load-plugin.php';
function wpdbd_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function wpdbd_capture(callable $fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('product AI mapping keeps scalar schema when Woo getters return corrupt containers',function(){
    $c=wpdbd_reset();metisbot_test_wp_post(901,'product','publish');
    $p=new WC_Product(901,array(
        'name'=>array('Bad Name'),'slug'=>array('bad-slug'),'short_description'=>array('<b>bad</b>'),'description'=>(object)array('x'=>1),
        'sku'=>array('SKU'),'price'=>array('10'),'regular_price'=>(object)array('x'=>20),'sale_price'=>array('9'),
        'stock_status'=>array('instock'),'stock_quantity'=>array(5),'gallery'=>array(),'attributes'=>array(),'upsells'=>array(),'cross_sells'=>array()
    ));$GLOBALS['wc_products'][901]=$p;
    [$mapped,$noise]=wpdbd_capture(fn()=>invoke_private($c,'map_product_for_ai',array($p)));
    assert_count(0,$noise);assert_true(is_array($mapped));
    foreach(array('name','slug','short_description','description','sku','price','regular_price','sale_price','stock_status') as $key){assert_true(is_string($mapped[$key]),$key);assert_not_contains('Array',$mapped[$key],$key);}
    assert_true($mapped['stock_quantity']===null || is_int($mapped['stock_quantity']) || is_float($mapped['stock_quantity']));
    assert_not_contains('Array',wp_json_encode($mapped,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
});

test_case('variation AI mapping rejects corrupt variation attribute values without warnings or Array text',function(){
    $c=wpdbd_reset();metisbot_test_wp_post(902,'product','publish');metisbot_test_wp_post(903,'product_variation','publish');
    $parent=new WC_Product(902);$variation=new WC_Product_Variation(903,array('parent_id'=>902,'variation_attributes'=>array('attribute_pa_color'=>array('red'))));$GLOBALS['wc_products'][902]=$parent;$GLOBALS['wc_products'][903]=$variation;
    [$mapped,$noise]=wpdbd_capture(fn()=>invoke_private($c,'map_product_for_ai',array($variation)));
    assert_count(0,$noise);assert_true(is_array($mapped));assert_not_contains('Array',wp_json_encode($mapped,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    assert_count(1,$mapped['attributes']);assert_same(array(),$mapped['attributes'][0]['options']);
});

test_case('taxonomy AI mapping remains scalar and warning-free for corrupt legacy term fields',function(){
    $c=wpdbd_reset();$term=metisbot_test_wp_term(904,'category','Safe');$term->name=array('Bad');$term->slug=array('bad');$term->description=array('desc');$term->parent=array(1);$term->count=array(2);
    [$mapped,$noise]=wpdbd_capture(fn()=>invoke_private($c,'map_taxonomy_term_for_ai',array($term,'category')));
    assert_count(0,$noise);assert_true(is_array($mapped));foreach(array('name','slug','description') as $key){assert_true(is_string($mapped[$key]));assert_not_contains('Array',$mapped[$key]);}assert_true(is_int($mapped['parent_id']));assert_true(is_int($mapped['count']));
});

test_case('post taxonomy payload skips corrupt term objects rather than widening output schema',function(){
    $c=wpdbd_reset();metisbot_test_wp_post(905,'post','publish');$good=metisbot_test_wp_term(906,'category','Good');$bad=metisbot_test_wp_term(907,'category','Bad');$bad->name=array('bad');$bad->slug=array('bad');$bad->parent=array(1);$GLOBALS['wp_object_terms'][905]['category']=array($good,$bad);
    [$mapped,$noise]=wpdbd_capture(fn()=>invoke_private($c,'get_post_taxonomy_payload',array(905)));
    assert_count(0,$noise);assert_true(isset($mapped['category']));assert_not_contains('Array',wp_json_encode($mapped));
});

exit(run_registered_tests());
