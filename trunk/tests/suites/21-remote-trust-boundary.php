<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rt_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options($over);} function rtc(){return metisbot_test_connector();}

$capMap=array(
 'wordpress_content'=>array('wordPressContentEnabled','WordPressContentEnabled'),
 'woocommerce_basic'=>array('wooCommerceBasicEnabled','WooCommerceBasicEnabled'),
 'woocommerce_pro'=>array('wooCommerceProEnabled','WooCommerceProEnabled'),
 'woocommerce_order_tracking'=>array('wooCommerceOrderTrackingEnabled','WooCommerceOrderTrackingEnabled'),
 'auto_learning'=>array('autoLearningEnabled','AutoLearningEnabled'),
);
foreach($capMap as $out=>$keys){
 foreach($keys as $which=>$inputKey){
  test_case("remote capability {$out} accepts scalar truthy {$inputKey}",function()use($out,$inputKey){rt_reset();foreach(array(true,1,1.0,'1','true','TRUE','yes','on') as $v){$r=invoke_private(rtc(),'sanitize_remote_capabilities',array(array($inputKey=>$v)));assert_true($r[$out],$inputKey.' '.var_export($v,true));}});
 }
 test_case("remote capability {$out} rejects false and malformed types",function()use($out,$keys){rt_reset();foreach(array(false,0,0.0,'0','false','FALSE','no','off','',array('x'),array(),(object)array('x'=>1),null) as $v){$r=invoke_private(rtc(),'sanitize_remote_capabilities',array(array($keys[0]=>$v)));assert_false($r[$out],var_export($v,true));}});
 test_case("remote capability {$out} camel scalar has deterministic precedence",function()use($out,$keys){rt_reset();$r=invoke_private(rtc(),'sanitize_remote_capabilities',array(array($keys[0]=>false,$keys[1]=>true)));assert_false($r[$out]);});
}

$policyMap=array(
 'master_enabled'=>array('masterEnabled','MasterEnabled'),
 'wordpress_content_enabled'=>array('wordPressContentEnabled','WordPressContentEnabled'),
 'wordpress_taxonomies_enabled'=>array('wordPressTaxonomiesEnabled','WordPressTaxonomiesEnabled'),
 'woocommerce_products_enabled'=>array('wooCommerceProductsEnabled','WooCommerceProductsEnabled'),
 'product_created_enabled'=>array('productCreatedEnabled','ProductCreatedEnabled'),
 'product_updated_enabled'=>array('productUpdatedEnabled','ProductUpdatedEnabled'),
 'product_deleted_enabled'=>array('productDeletedEnabled','ProductDeletedEnabled'),
 'price_changed_enabled'=>array('priceChangedEnabled','PriceChangedEnabled'),
 'stock_changed_enabled'=>array('stockChangedEnabled','StockChangedEnabled'),
 'product_url_changed_enabled'=>array('productUrlChangedEnabled','ProductUrlChangedEnabled'),
 'variation_changed_enabled'=>array('variationChangedEnabled','VariationChangedEnabled'),
 'taxonomy_changed_enabled'=>array('wooCommerceTaxonomyChangedEnabled','WooCommerceTaxonomyChangedEnabled'),
 'related_changed_enabled'=>array('relatedChangedEnabled','RelatedChangedEnabled'),
 'contact_orders_enabled'=>array('contactOrdersEnabled','ContactOrdersEnabled'),
 'chat_orders_enabled'=>array('chatOrdersEnabled','ChatOrdersEnabled'),
 'recognize_logged_in_users_enabled'=>array('recognizeLoggedInUsersEnabled','RecognizeLoggedInUsersEnabled'),
);
foreach($policyMap as $out=>$keys){
 test_case("remote policy {$out} accepts only explicit scalar truth",function()use($out,$keys){rt_reset();foreach(array(true,1,'1','true','yes','on') as $v){$r=invoke_private(rtc(),'sanitize_remote_policy',array(array($keys[0]=>$v)));assert_true($r[$out],var_export($v,true));}foreach(array(false,0,'0','false','no','off','',array('x'),(object)array('x'=>1),null) as $v){$r=invoke_private(rtc(),'sanitize_remote_policy',array(array($keys[0]=>$v)));assert_false($r[$out],var_export($v,true));}});
 test_case("remote policy {$out} supports Pascal contract",function()use($out,$keys){rt_reset();$r=invoke_private(rtc(),'sanitize_remote_policy',array(array($keys[1]=>true)));assert_true($r[$out]);});
}

test_case('remote capability metadata is scalar-only bounded and warning-free',function(){rt_reset();$c=rtc();$r=invoke_private($c,'sanitize_remote_capabilities',array(array('refreshAfterSeconds'=>array(999),'issuedAtUtc'=>array('bad'))));assert_same(300,$r['refresh_after_seconds']);assert_true(is_string($r['issued_at_gmt']));assert_not_contains('Array',$r['issued_at_gmt']);$r=invoke_private($c,'sanitize_remote_capabilities',array(array('RefreshAfterSeconds'=>'999999','IssuedAtUtc'=>'2026-08-26T01:02:03Z')));assert_same(3600,$r['refresh_after_seconds']);assert_same('2026-08-26T01:02:03Z',$r['issued_at_gmt']);});

test_case('remote policy metadata is scalar-only bounded and version-safe',function(){rt_reset();$c=rtc();$r=invoke_private($c,'sanitize_remote_policy',array(array('refreshAfterSeconds'=>array(1),'issuedAtUtc'=>array('bad'),'version'=>array(9))));assert_same(300,$r['refresh_after_seconds']);assert_same(0,$r['version']);assert_true(is_string($r['issued_at_gmt']));$r=invoke_private($c,'sanitize_remote_policy',array(array('RefreshAfterSeconds'=>'59','IssuedAtUtc'=>'x','Version'=>'42')));assert_same(60,$r['refresh_after_seconds']);assert_same(42,$r['version']);assert_same('x',$r['issued_at_gmt']);});

test_case('auto learning capability obeys lease semantics like every other capability',function(){rt_reset();$o=invoke_private(rtc(),'get_options');$o['capabilities']['auto_learning']=true;$o['capabilities']['expires_at_gmt']=gmdate('c',time()+3600);assert_true(invoke_private(rtc(),'capability_enabled',array('auto_learning',$o)));$o['capabilities']['expires_at_gmt']=gmdate('c',time()-691200);assert_false(invoke_private(rtc(),'capability_enabled',array('auto_learning',$o)));});

test_case('order tracking capability downgrade blocks REST order permission immediately',function(){rt_reset();$r=new WP_REST_Request('GET','/metisbot/v1/orders/1');$r->set_header('x-metisbot-key',metisbot_test_key());assert_true(rtc()->rest_order_permission_check($r)===true);$o=invoke_private(rtc(),'get_options');$o['capabilities']['woocommerce_order_tracking']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$e=rtc()->rest_order_permission_check($r);assert_same('metisbot_ai_order_plan_locked',$e->get_error_code());});

test_case('capability downgrade side effects disable every dependent local switch',function(){rt_reset();$o=invoke_private(rtc(),'get_options');$o['webhook_event_variation_changed']='1';$o['webhook_event_related_changed']='1';$changed=invoke_private(rtc(),'apply_remote_capabilities',array(array('WordPressContentEnabled'=>false,'WooCommerceBasicEnabled'=>false,'WooCommerceProEnabled'=>false),&$o,array()));assert_false($changed);assert_same('0',$o['wordpress_sync_enabled']);assert_same('0',$o['wordpress_taxonomy_sync_enabled']);assert_same('0',$o['woo_endpoint_enabled']);assert_same('0',$o['webhook_enabled']);assert_same('0',$o['webhook_event_related_changed']);/* 2.1: variation changes depend on WooCommerce Basic (woo_endpoint_enabled above), not Pro */});

test_case('policy downgrade disables master local endpoint and every mapped event option',function(){rt_reset();$o=invoke_private(rtc(),'get_options');foreach(MetisBot_AI_Connector::default_options() as $k=>$v){if(strpos($k,'webhook_event_')===0)$o[$k]='1';}$data=array('masterEnabled'=>false,'wordPressContentEnabled'=>false,'wordPressTaxonomiesEnabled'=>false,'wooCommerceProductsEnabled'=>false);foreach(array('productCreated','productUpdated','productDeleted','priceChanged','stockChanged','productUrlChanged','variationChanged','taxonomyChanged','relatedChanged') as $x)$data[lcfirst($x).'Enabled']=false;invoke_private(rtc(),'apply_remote_policy',array($data,&$o));assert_same('0',$o['wordpress_sync_enabled']);assert_same('0',$o['wordpress_taxonomy_sync_enabled']);assert_same('0',$o['woo_endpoint_enabled']);assert_same('0',$o['webhook_enabled']);foreach($o as $k=>$v)if(strpos($k,'webhook_event_')===0)assert_same('0',$v,$k);});

test_case('platform status sanitizer rejects malformed scalar fields without widening truth',function(){rt_reset();$s=invoke_private(rtc(),'sanitize_platform_status',array(array('checkedAtUtc'=>array('bad'),'hasActiveSubscription'=>array('yes'),'activePlanNames'=>array(array('bad'),'Good'),'activePlans'=>array(array('subscriptionId'=>array('x'),'pricePlanId'=>array('y'),'pricePlanName'=>array('z'),'isActive'=>array(1))))));assert_same('', $s['checkedAtUtc']);assert_false($s['hasActiveSubscription']);assert_same(array('Good'),$s['activePlanNames']);assert_count(1,$s['activePlans']);assert_same('',$s['activePlans'][0]['subscriptionId']);assert_same(null,$s['activePlans'][0]['isActive']);});

test_case('platform status sanitizer keeps legitimate compact subscription data',function(){rt_reset();$s=invoke_private(rtc(),'sanitize_platform_status',array(array('checkedAtUtc'=>'2026-08-26T02:00:00Z','hasActiveSubscription'=>true,'activePlanNames'=>array('Pro'),'activePlans'=>array(array('subscriptionId'=>'S1','pricePlanId'=>'P1','pricePlanName'=>'Pro','startUtc'=>'a','endUtc'=>'b','isActive'=>true,'planIsActive'=>true,'isCurrentlyValid'=>true)))));assert_same('2026-08-26T02:00:00Z',$s['checkedAtUtc']);assert_true($s['hasActiveSubscription']);assert_same('Pro',$s['activePlanNames'][0]);assert_true($s['activePlans'][0]['isActive']);});

exit(run_registered_tests());
