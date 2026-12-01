<?php
require_once __DIR__.'/../harness/load-plugin.php';
function spb_reset($overrides=array()){metisbot_test_reset_all();return metisbot_test_options(array_merge(array('webhook_enabled'=>'1','wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','integration_token'=>'tok','capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_created_enabled'=>true,'product_updated_enabled'=>true,'product_deleted_enabled'=>true,'price_changed_enabled'=>true,'stock_changed_enabled'=>true,'product_url_changed_enabled'=>true,'variation_changed_enabled'=>true,'taxonomy_changed_enabled'=>true,'related_changed_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))),$overrides));}

$bad=array(array('x'),array(array('x')),(object)array('x'=>1));
foreach($bad as $i=>$v){
 test_case("store public enqueue methods reject malformed scalar inputs {$i} without mutation",function()use($v){
  spb_reset(); metisbot_test_post(701,'product'); metisbot_test_post(702,'post'); metisbot_test_term(703,'category');
  $before=count($GLOBALS['wpdb']->queue);
  assert_false(MetisBot_AI_Webhook_Store::enqueue_product_event($v,701));
  assert_false(MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated',$v));
  assert_false(MetisBot_AI_Webhook_Store::enqueue_content_event($v,702));
  assert_false(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',$v));
  assert_false(MetisBot_AI_Webhook_Store::enqueue_taxonomy_event('wordpress.taxonomy.updated',$v,703));
  assert_false(MetisBot_AI_Webhook_Store::enqueue_taxonomy_event('wordpress.taxonomy.updated','category',$v));
  assert_same($before,count($GLOBALS['wpdb']->queue));
 });
}

test_case('store listing and retry APIs clamp or reject malformed public arguments without warnings',function(){
 spb_reset();
 foreach(array(array('x'),(object)array('x'=>1)) as $v){
  assert_false(MetisBot_AI_Webhook_Store::retry_failed_item($v));
  $status=MetisBot_AI_Webhook_Store::get_status($v,true); assert_true(is_array($status));
  $items=MetisBot_AI_Webhook_Store::get_queue_items($v,$v); assert_true(is_array($items));
  $unsynced=MetisBot_AI_Webhook_Store::get_unsynced_items($v); assert_true(is_array($unsynced));
 }
});

test_case('delivery_is_configured fails closed for corrupt endpoint and token containers',function(){
 spb_reset();
 assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','delivery_is_configured',array(array('webhook_url'=>array('x'),'integration_token'=>'tok'))));
 assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','delivery_is_configured',array(array('webhook_url'=>'https://metisbot.ir/x','integration_token'=>array('tok')))));
 assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','delivery_is_configured',array(array('webhook_url'=>'https://metisbot.ir/x','integration_token'=>'tok'))));
});

exit(run_registered_tests());
