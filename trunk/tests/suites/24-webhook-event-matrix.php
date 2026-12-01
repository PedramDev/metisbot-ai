<?php
require_once __DIR__.'/../harness/load-plugin.php';
function wh_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options($over);} function whc(){return metisbot_test_connector();}
$events=array(
 'product_created'=>array('opt'=>'webhook_event_product_created','policy'=>'product_created_enabled','pro'=>false),
 'product_updated'=>array('opt'=>'webhook_event_product_updated','policy'=>'product_updated_enabled','pro'=>false),
 'product_deleted'=>array('opt'=>'webhook_event_product_deleted','policy'=>'product_deleted_enabled','pro'=>false),
 'price_changed'=>array('opt'=>'webhook_event_price_changed','policy'=>'price_changed_enabled','pro'=>false),
 'stock_changed'=>array('opt'=>'webhook_event_stock_changed','policy'=>'stock_changed_enabled','pro'=>false),
 'product_url_changed'=>array('opt'=>'webhook_event_product_url_changed','policy'=>'product_url_changed_enabled','pro'=>false),
 'variation_changed'=>array('opt'=>'webhook_event_variation_changed','policy'=>'variation_changed_enabled','pro'=>true),
 'taxonomy_changed'=>array('opt'=>'webhook_event_taxonomy_changed','policy'=>'taxonomy_changed_enabled','pro'=>false),
 'related_changed'=>array('opt'=>'webhook_event_related_changed','policy'=>'related_changed_enabled','pro'=>true),
);
foreach($events as $event=>$def){
 test_case("webhook event {$event} is enabled only when local and remote gates are true",function()use($event,$def){wh_reset();assert_true(invoke_private(whc(),'is_webhook_subscription_enabled',array($event)));$subs=invoke_private(whc(),'get_webhook_event_subscriptions');assert_true($subs[$event]);});
 test_case("webhook event {$event} local subscription off blocks delivery",function()use($event,$def){wh_reset(array($def['opt']=>'0'));assert_false(invoke_private(whc(),'is_webhook_subscription_enabled',array($event)));});
 test_case("webhook event {$event} remote policy off blocks delivery",function()use($event,$def){$o=wh_reset();$o['remote_policy'][$def['policy']]=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(invoke_private(whc(),'is_webhook_subscription_enabled',array($event)));});
 test_case("webhook event {$event} master connector off blocks delivery",function()use($event){wh_reset(array('webhook_enabled'=>'0'));assert_false(invoke_private(whc(),'is_webhook_subscription_enabled',array($event)));});
}
foreach(array('related_changed') as $event){test_case("Pro-only webhook {$event} is disabled after Pro capability downgrade",function()use($event,$events){$o=wh_reset();$o['capabilities']['woocommerce_pro']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(invoke_private(whc(),'is_webhook_subscription_enabled',array($event)));$out=invoke_private(whc(),'sanitize_options_for_tab',array(array('webhook_enabled'=>'1',$events[$event]['opt']=>'1'),$o,'webhooks'));assert_same('0',$out[$events[$event]['opt']]);});}

test_case('unknown webhook event key is denied by default',function(){wh_reset();assert_false(invoke_private(whc(),'is_webhook_subscription_enabled',array('unknown_event')));});

test_case('subscription inventory is exact complete and has no hidden event',function(){wh_reset();$s=invoke_private(whc(),'get_webhook_event_subscriptions');$expected=array('product_created','product_updated','product_deleted','price_changed','stock_changed','product_url_changed','variation_changed','taxonomy_changed','related_changed');sort($expected);$keys=array_keys($s);sort($keys);assert_same($expected,$keys);foreach($s as $v)assert_true(is_bool($v));});

exit(run_registered_tests());

// 2.1: variation changes travel inside their parent product and need WooCommerce Basic only.
test_case('variation_changed webhook stays enabled after a Pro downgrade (Basic feature since 2.1)',function()use($events){$o=wh_reset();$o['capabilities']['woocommerce_pro']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_true(invoke_private(whc(),'is_webhook_subscription_enabled',array('variation_changed')));$out=invoke_private(whc(),'sanitize_options_for_tab',array(array('webhook_enabled'=>'1',$events['variation_changed']['opt']=>'1'),$o,'webhooks'));assert_same('1',$out[$events['variation_changed']['opt']]);});
