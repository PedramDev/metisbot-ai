<?php
require_once __DIR__.'/../harness/load-plugin.php';
function ptb_reset($over=array()){ metisbot_test_reset_all(); return array(metisbot_test_connector(),metisbot_test_options(array_merge(array('pairing_code'=>'PAIR-1'),$over))); }
function ptb_pair($body,$status=200){ [$c,$o]=ptb_reset(); $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response($status,wp_json_encode($body)); return array($c,invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options')))); }

$bad=array(array('x'),array(array('nested')),(object)array('x'=>1));
foreach($bad as $idx=>$v){
 test_case("pairing ok malformed type {$idx} never widens to success",function()use($v){[$c,$r]=ptb_pair(array('ok'=>$v));assert_false($r['ok']);assert_same('remote_failure',$r['error']);});
 foreach(array('webhookUrl','remoteLogUrl','healthReportUrl') as $field){
  test_case("pairing {$field} malformed type {$idx} fails closed",function()use($v,$field){[$c,$r]=ptb_pair(array('ok'=>true,$field=>$v,'apiKey'=>'A','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'B'));assert_false($r['ok']);assert_true(in_array($r['error'],array('invalid_platform_endpoint','invalid_pairing_payload'),true));});
 }
 foreach(array('apiKey','connectorToken','integrationAccountId') as $field){
  test_case("pairing {$field} malformed type {$idx} fails closed",function()use($v,$field){[$c,$r]=ptb_pair(array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook',$field=>$v));assert_false($r['ok']);assert_same('invalid_pairing_payload',$r['error']);});
 }
}

test_case('pairing rejects corrupt stored pairing code without warning or transport',function(){
 [$c,$o]=ptb_reset(); $o['pairing_code']=array('bad'); metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false); $GLOBALS['wp_remote_calls']=array();
 $r=invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options'))); assert_false($r['ok']); assert_same('missing_config',$r['error']); assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('pairing malformed capability and policy containers cannot widen access',function(){
 [$c,$r]=ptb_pair(array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','apiKey'=>'A','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'B','capabilities'=>'true','connectorPolicy'=>'true'));
 assert_true($r['ok']); $o=invoke_private($c,'get_options');
 assert_false(!empty($o['capabilities']['wordpress_content'])); assert_false(!empty($o['capabilities']['woocommerce_basic']));
 assert_false(!empty($o['remote_policy']['master_enabled']));
});

test_case('legacy capability fallback rejects malformed arrays instead of enabling access',function(){
 [$c,$o]=ptb_reset(); $legacy=array('wordPressAddonEnabled'=>array(1),'wooCommerceAddonEnabled'=>array(1),'wooCommerceProAddonEnabled'=>array(1),'wooCommerceOrderTrackingEnabled'=>array(1));
 invoke_private($c,'apply_remote_capabilities',array(array(),&$o,$legacy));
 foreach(array('wordpress_content','woocommerce_basic','woocommerce_pro','woocommerce_order_tracking') as $k){assert_false($o['capabilities'][$k],$k);}
});

test_case('valid pairing still persists canonical credentials and verified state',function(){
 [$c,$r]=ptb_pair(array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','remoteLogUrl'=>'https://metisbot.ir/api/logs','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>'BOT','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'TOK','capabilities'=>array('WordPressContentEnabled'=>true),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true)));
 assert_true($r['ok']); $o=invoke_private($c,'get_options'); assert_same('BOT',$o['api_key']); assert_same('TOK',$o['integration_token']); assert_same('verified',MetisBot_AI_Runtime_Diagnostics::snapshot()['connection']['status']);
});

exit(run_registered_tests());
