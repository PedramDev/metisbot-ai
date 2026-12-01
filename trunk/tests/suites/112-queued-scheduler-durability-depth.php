<?php
require_once __DIR__.'/../harness/load-plugin.php';

function qsd_reset($overrides=array()) {
    metisbot_test_reset_all();
    $o=metisbot_test_options(array_merge(array(
        'queue_enabled'=>'1',
        'local_logging_enabled'=>'1',
        'log_level'=>'debug',
        'integration_token'=>'TOKEN',
        'remote_health_url'=>'https://metisbot.ir/api/integrations/wordpress/health',
        'webhook_max_attempts'=>'3',
    ),$overrides));
    return array(metisbot_test_connector(),$o);
}

test_case('queued signed payload fails closed when scheduler cannot persist the action',function(){
    [$c,$o]=qsd_reset();
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;
    $ok=invoke_private($c,'enqueue_signed_payload',array('health',array('event'=>'x'),0,1));
    assert_false($ok);
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::QUEUE_HOOK));
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());
    $messages=array_column($logs,'message');
    assert_false(in_array('Outbound HTTP job queued.',$messages,true));
});

test_case('existing identical queued action is treated as durable idempotent success',function(){
    [$c,$o]=qsd_reset();
    $job=array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>1,'created_at_gmt'=>'fixed');
    wp_schedule_single_event(time()+20,MetisBot_AI_Connector::QUEUE_HOOK,array($job));
    assert_true(invoke_private($c,'schedule_single_action',array(MetisBot_AI_Connector::QUEUE_HOOK,array($job),0)));
    $events=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::QUEUE_HOOK));
    assert_count(1,$events);
});

test_case('retry scheduler failure is terminally observable and never logs phantom reschedule',function(){
    [$c,$o]=qsd_reset(array('queue_enabled'=>'1'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'{}');
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;
    $job=array('target'=>'health','payload'=>array('event'=>'retry-me'),'attempt'=>1,'created_at_gmt'=>gmdate('c'));
    $c->process_queued_http_job($job);
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::QUEUE_HOOK));
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());
    $messages=array_column($logs,'message');
    assert_false(in_array('Queued HTTP job failed and was rescheduled.',$messages,true));
    assert_true(in_array('Queued HTTP job retry scheduling failed.',$messages,true));
});

exit(run_registered_tests());
