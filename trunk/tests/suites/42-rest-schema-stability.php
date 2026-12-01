<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rss_reset($overrides=array()){metisbot_test_reset_all();return array(metisbot_test_connector(),metisbot_test_options($overrides));}
function rss_req(){ $r=new WP_REST_Request('GET','/metisbot/v1/status');$r->set_header('x-metisbot-key','test-token');return $r; }

test_case('status endpoint exposes stable documented top-level contract with scalar flags and arrays',function(){
 [$c,$o]=rss_reset();$d=$c->rest_status(rss_req())->get_data();
 $keys=array('ok','plugin','version','site_url','woocommerce_active','widget_enabled','wordpress_sync_enabled','wordpress_taxonomy_sync_enabled','product_endpoint_enabled','webhook_enabled','remote_logging_enabled','platform_url','currency','health_report_enabled','last_health_report_gmt','next_health_report_gmt','platform_subscription_status','capabilities','connector_policy','effective_sync','initial_sync','webhook_queue','webhook_event_subscriptions','compatibility_risks','time_gmt');
 foreach($keys as $k)assert_array_has_key($k,$d,$k);
 foreach(array('ok','woocommerce_active','widget_enabled','wordpress_sync_enabled','wordpress_taxonomy_sync_enabled','product_endpoint_enabled','webhook_enabled','remote_logging_enabled','health_report_enabled') as $k)assert_true(is_bool($d[$k]),$k);
 foreach(array('plugin','version','site_url','platform_url','last_health_report_gmt','next_health_report_gmt','time_gmt') as $k)assert_true(is_string($d[$k]),$k);
 foreach(array('platform_subscription_status','capabilities','connector_policy','effective_sync','initial_sync','webhook_queue','webhook_event_subscriptions','compatibility_risks') as $k)assert_true(is_array($d[$k]),$k);
});

test_case('status endpoint normalizes corrupt persisted container types instead of exporting them',function(){
 [$c,$o]=rss_reset();
 $o['last_health_report_gmt']=array('bad');$o['last_platform_status']=(object)array('bad'=>1);$o['capabilities']='bad';$o['remote_policy']=(object)array('bad'=>1);
 metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);metisbot_test_set_owned('metisbot_ai_initial_sync_state',(object)array('bad'=>1),false);
 $d=$c->rest_status(rss_req())->get_data();
 assert_same('',$d['last_health_report_gmt']);assert_true(is_array($d['platform_subscription_status']));assert_true(is_array($d['capabilities']));assert_true(is_array($d['connector_policy']));assert_true(is_array($d['initial_sync']));
 assert_not_contains('bad',wp_json_encode($d['platform_subscription_status']));
});

test_case('status endpoint never exposes integration pairing or API credentials',function(){
 [$c,$o]=rss_reset(array('integration_token'=>'TOKEN-DO-NOT-LEAK','pairing_code'=>'PAIR-DO-NOT-LEAK','api_key'=>'API-DO-NOT-LEAK'));
 $json=wp_json_encode($c->rest_status(rss_req())->get_data());
 foreach(array('TOKEN-DO-NOT-LEAK','PAIR-DO-NOT-LEAK','API-DO-NOT-LEAK','integration_token','pairing_code','api_key') as $x)assert_not_contains($x,$json,$x);
});

test_case('diagnostic endpoint keeps response JSON serializable under corrupt settings state',function(){
 [$c,$o]=rss_reset();$o['last_platform_status']=(object)array('x'=>1);$o['capabilities']='broken';$o['remote_policy']='broken';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
 $d=$c->rest_diagnostic(rss_req())->get_data();$json=wp_json_encode($d);assert_true(is_string($json)&&$json!=='');assert_not_contains('TOKEN-DO-NOT-LEAK',$json);
});

exit(run_registered_tests());
