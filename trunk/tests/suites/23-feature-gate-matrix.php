<?php
require_once __DIR__.'/../harness/load-plugin.php';
function fg_base(){metisbot_test_reset_all();$o=metisbot_test_options();$o['webhook_enabled']='1';$o['integration_token']='test-token';$o['webhook_url']='https://metisbot.ir/api/wordpress/webhook';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);return $o;} function fgc(){return metisbot_test_connector();}
$features=array(
 'wordpress_content'=>array('cap'=>'wordpress_content','policy'=>'wordpress_content_enabled','local'=>array('wordpress_sync_enabled')),
 'wordpress_taxonomies'=>array('cap'=>'wordpress_content','policy'=>'wordpress_taxonomies_enabled','local'=>array('wordpress_taxonomy_sync_enabled')),
 'woocommerce_products'=>array('cap'=>'woocommerce_basic','policy'=>'woocommerce_products_enabled','local'=>array('woo_endpoint_enabled')),
 'price_changed'=>array('cap'=>'woocommerce_basic','policy'=>'price_changed_enabled','local'=>array('woo_endpoint_enabled','webhook_event_price_changed')),
 'stock_changed'=>array('cap'=>'woocommerce_basic','policy'=>'stock_changed_enabled','local'=>array('woo_endpoint_enabled','webhook_event_stock_changed')),
 'product_url_changed'=>array('cap'=>'woocommerce_basic','policy'=>'product_url_changed_enabled','local'=>array('woo_endpoint_enabled','webhook_event_product_url_changed')),
 'variation_changed'=>array('cap'=>'woocommerce_basic','policy'=>'variation_changed_enabled','local'=>array('woo_endpoint_enabled','webhook_event_variation_changed')),
 'related_changed'=>array('cap'=>'woocommerce_pro','policy'=>'related_changed_enabled','local'=>array('woo_endpoint_enabled','webhook_event_related_changed')),
);
foreach($features as $feature=>$def){
 test_case("feature gate {$feature} is active only when every layer is ready",function()use($feature){$o=fg_base();$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_true($s['active']);assert_true($s['plan']);assert_true($s['panel']);assert_true($s['local']);assert_true($s['delivery']);});
 test_case("feature gate {$feature} fails when plan capability is off",function()use($feature,$def){$o=fg_base();$o['capabilities'][$def['cap']]=false;$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['plan']);});
 test_case("feature gate {$feature} fails when panel master is off",function()use($feature){$o=fg_base();$o['remote_policy']['master_enabled']=false;$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['panel']);});
 test_case("feature gate {$feature} fails when its panel policy is off",function()use($feature,$def){$o=fg_base();$o['remote_policy'][$def['policy']]=false;$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['panel']);});
 test_case("feature gate {$feature} fails when master delivery switch is off",function()use($feature){$o=fg_base();$o['webhook_enabled']='0';$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['local']);});
 test_case("feature gate {$feature} fails for each required local switch",function()use($feature,$def){foreach($def['local'] as $key){$o=fg_base();$o[$key]='0';$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active'],$key);assert_false($s['local'],$key);}});
 test_case("feature gate {$feature} fails without signed delivery credentials",function()use($feature){foreach(array('integration_token','webhook_url') as $key){$o=fg_base();$o[$key]='';$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active'],$key);assert_false($s['delivery'],$key);}});
 test_case("feature gate {$feature} fails closed on expired capability lease",function()use($feature){$o=fg_base();$o['capabilities']['expires_at_gmt']=gmdate('c',time()-691200);$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['plan']);});
 test_case("feature gate {$feature} fails closed on expired policy lease",function()use($feature){$o=fg_base();$o['remote_policy']['expires_at_gmt']=gmdate('c',time()-691200);$s=invoke_private(fgc(),'get_feature_gate_state',array($feature,$o));assert_false($s['active']);assert_false($s['panel']);});
}

test_case('unknown feature fails safely through WordPress content definition rather than widening access',function(){$o=fg_base();$o['capabilities']['wordpress_content']=false;$s=invoke_private(fgc(),'get_feature_gate_state',array('not_real',$o));assert_false($s['active']);assert_false($s['plan']);});

test_case('effective sync functions match their full gate contracts',function(){$o=fg_base();assert_true(invoke_private(fgc(),'effective_wordpress_content_enabled',array($o)));assert_true(invoke_private(fgc(),'effective_wordpress_taxonomy_enabled',array($o)));assert_true(invoke_private(fgc(),'effective_woocommerce_enabled',array($o)));$o['webhook_enabled']='0';assert_false(invoke_private(fgc(),'effective_wordpress_content_enabled',array($o)));assert_false(invoke_private(fgc(),'effective_wordpress_taxonomy_enabled',array($o)));assert_false(invoke_private(fgc(),'effective_woocommerce_enabled',array($o)));});

test_case('initial sync transition starts only for newly effective relevant feature state',function(){$before=fg_base();$after=$before;$before['wordpress_sync_enabled']='0';assert_true(invoke_private(fgc(),'should_start_initial_sync_after_settings_save',array($before,$after,'wordpress')));assert_false(invoke_private(fgc(),'should_start_initial_sync_after_settings_save',array($after,$after,'wordpress')));assert_false(invoke_private(fgc(),'should_start_initial_sync_after_settings_save',array($before,$after,'widget')));});

exit(run_registered_tests());
