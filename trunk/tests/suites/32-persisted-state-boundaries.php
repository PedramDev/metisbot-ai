<?php
require_once __DIR__.'/../harness/load-plugin.php';
function psb_reset($over=array()){metisbot_test_reset_all();return array(metisbot_test_connector(),metisbot_test_options($over));}

test_case('corrupt capability lease timestamp fails closed without warning',function(){[$c,$o]=psb_reset();$o['capabilities']['wordpress_content']=true;$o['capabilities']['expires_at_gmt']=array('bad');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(invoke_private($c,'capability_enabled',array('wordpress_content')));assert_true(invoke_private($c,'capability_lease_expired'));});

test_case('corrupt policy lease timestamp fails closed without warning',function(){[$c,$o]=psb_reset();$o['remote_policy']['master_enabled']=true;$o['remote_policy']['wordpress_content_enabled']=true;$o['remote_policy']['expires_at_gmt']=array('bad');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled')));assert_true(invoke_private($c,'remote_policy_lease_expired'));});

test_case('corrupt admin language state safely falls back to locale selection',function(){[$c,$o]=psb_reset();$o['ui_language']=array('fa');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$GLOBALS['wp_admin_language']='en_US';assert_same('en',invoke_private($c,'current_language'));assert_true(is_string(invoke_private($c,'t',array('saved'))));});

test_case('corrupt integration token is treated as missing by REST authentication',function(){[$c,$o]=psb_reset();$o['integration_token']=array('test-token');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$r=new WP_REST_Request('GET','/metisbot/v1/status');$r->set_header('x-metisbot-key','test-token');$e=$c->rest_token_permission_check($r);assert_instance_of('WP_Error',$e);assert_same('metisbot_ai_no_token',$e->get_error_code());});

test_case('corrupt integration token cannot be used as an HMAC signing key',function(){[$c,$o]=psb_reset(array('queue_enabled'=>'0'));$o['integration_token']=array('secret');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$GLOBALS['wp_remote_calls']=array();assert_false(invoke_private($c,'post_signed_payload',array('webhook',array('event'=>'x'))));assert_count(0,$GLOBALS['wp_remote_calls']);});

test_case('corrupt endpoint option containers are removed during option reconciliation',function(){[$c,$o]=psb_reset();$o['webhook_url']=array('https://metisbot.ir/api/x');$o['remote_log_url']=(object)array('x'=>1);$o['remote_health_url']=array('x');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$clean=invoke_private($c,'get_options');assert_same('',$clean['webhook_url']);assert_same('',$clean['remote_log_url']);assert_same('',$clean['remote_health_url']);});

test_case('corrupt local feature toggles never widen strict enabled checks',function(){[$c,$o]=psb_reset();foreach(array('wordpress_sync_enabled','wordpress_taxonomy_sync_enabled','woo_endpoint_enabled','webhook_enabled','queue_enabled') as $k)$o[$k]=array('1');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(invoke_private($c,'effective_wordpress_content_enabled',array($o)));assert_false(invoke_private($c,'effective_wordpress_taxonomy_enabled',array($o)));assert_false(invoke_private($c,'effective_woocommerce_enabled',array($o)));});

test_case('corrupt platform status and last health values do not break status endpoint serialization',function(){[$c,$o]=psb_reset();$o['last_platform_status']=(object)array('x'=>1);$o['last_health_report_gmt']=array('bad');metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$r=new WP_REST_Request('GET','/metisbot/v1/status');$d=$c->rest_status($r)->get_data();assert_true(is_array($d));assert_same('https://metisbot.ir',$d['platform_url']);});

exit(run_registered_tests());
