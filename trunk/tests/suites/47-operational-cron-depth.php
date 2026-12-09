<?php
require_once __DIR__.'/../harness/load-plugin.php';
function oc_reset($overrides=array()){metisbot_test_reset_all();return array(metisbot_test_connector(),metisbot_test_options($overrides));}

test_case('periodic health report always re-establishes one-shot schedule before deciding delivery',function(){
    [$c,$o]=oc_reset(array('remote_health_url'=>'','integration_token'=>''));wp_clear_scheduled_hook(MetisBot_AI_Connector::HEALTH_REPORT_HOOK);$c->send_periodic_health_report();$e=wp_get_scheduled_event(MetisBot_AI_Connector::HEALTH_REPORT_HOOK);assert_not_null($e);assert_false((bool)$e->schedule);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('periodic health report uses canonical fallback endpoint but missing token never advances timestamp',function(){
    [$c,$o]=oc_reset(array('remote_health_url'=>'','integration_token'=>'tok','last_health_report_gmt'=>'','queue_enabled'=>'1'));$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');$c->send_periodic_health_report();$events=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::QUEUE_HOOK));assert_count(0,$events);$calls=array_values(array_filter($GLOBALS['wp_remote_calls'],fn($r)=>strpos((string)$r['url'],'/api/integrations/wordpress/health')!==false));assert_count(1,$calls);assert_true(invoke_private($c,'get_options')['last_health_report_gmt']!=='');
    [$c,$o]=oc_reset(array('remote_health_url'=>'https://metisbot.ir/api/integrations/wordpress/health','integration_token'=>'','last_health_report_gmt'=>''));$c->send_periodic_health_report();assert_same('',invoke_private($c,'get_options')['last_health_report_gmt']);
});

test_case('periodic health report in queue mode sends the complete report built at run time and advances the delivered timestamp',function(){
    [$c,$o]=oc_reset(array('queue_enabled'=>'1','remote_health_url'=>'https://metisbot.ir/api/integrations/wordpress/health','integration_token'=>'tok','last_health_report_gmt'=>''));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $c->send_periodic_health_report();$events=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::QUEUE_HOOK));assert_count(0,$events);$calls=array_values(array_filter($GLOBALS['wp_remote_calls'],fn($r)=>strpos((string)$r['url'],'/api/integrations/wordpress/health')!==false));assert_count(1,$calls);$payload=json_decode($calls[0]['args']['body'],true);foreach(array('event','sent_at_gmt','site_url','health','environment','recent_logs') as $k)assert_array_has_key($k,$payload,$k);assert_same('wordpress.connector.health',$payload['event']);assert_true(is_array($payload['health']));assert_true(is_array($payload['environment']));assert_true(is_array($payload['recent_logs']));$saved=invoke_private($c,'get_options');assert_true(is_string($saved['last_health_report_gmt'])&&$saved['last_health_report_gmt']!=='');assert_same($saved['last_health_report_gmt'],$saved['last_automatic_health_report_gmt']);
});

test_case('periodic health report direct mode advances timestamp only after successful HTTP',function(){
    [$c,$o]=oc_reset(array('queue_enabled'=>'0','remote_health_url'=>'https://metisbot.ir/api/integrations/wordpress/health','integration_token'=>'tok','last_health_report_gmt'=>''));$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(500,'{}');$c->send_periodic_health_report();assert_same('',invoke_private($c,'get_options')['last_health_report_gmt']);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');$c->send_periodic_health_report();assert_true(invoke_private($c,'get_options')['last_health_report_gmt']!=='');
});

test_case('connector webhook cron entry runs worker and restores worker schedules idempotently',function(){
    [$c,$o]=oc_reset(array('self_runner_enabled'=>'0'));wp_clear_scheduled_hook(MetisBot_AI_Webhook_Store::WORKER_HOOK);wp_clear_scheduled_hook(MetisBot_AI_Webhook_Store::CLEANUP_HOOK);$c->run_webhook_worker();assert_not_null(wp_get_scheduled_event(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_not_null(wp_get_scheduled_event(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));$before=count($GLOBALS['wp_schedules']);$c->run_webhook_worker();assert_same($before,count($GLOBALS['wp_schedules']));
});

test_case('connector cleanup cron delegates and preserves failed DLQ rows',function(){
    [$c,$o]=oc_reset();$old='2020-01-01 00:00:00';$GLOBALS['wpdb']->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'sent','status'=>'sent','updated_at_gmt'=>$old));$GLOBALS['wpdb']->seedQueue(array('id'=>2,'event_cursor'=>2,'dedupe_key'=>'failed','status'=>'failed','updated_at_gmt'=>$old));$c->cleanup_webhook_logs();assert_count(1,$GLOBALS['wpdb']->queue);assert_same('failed',$GLOBALS['wpdb']->queue[0]['status']);
});

test_case('health cron message reflects scheduled time and queue mode without leaking credentials',function(){
    [$c,$o]=oc_reset(array('api_key'=>'SECRETAPI','integration_token'=>'SECRETTOKEN'));wp_schedule_single_event(time()+120,MetisBot_AI_Connector::CRON_HOOK);$d=invoke_private($c,'run_health_check',array(false));$json=wp_json_encode($d);assert_not_contains('SECRETAPI',$json);assert_not_contains('SECRETTOKEN',$json);$cron=array_values(array_filter($d['checks'],fn($x)=>strpos($x['message'],'WP-Cron')!==false));assert_true(count($cron)>=1);
});

exit(run_registered_tests());
