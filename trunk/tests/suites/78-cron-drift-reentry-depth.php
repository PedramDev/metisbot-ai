<?php
require_once __DIR__.'/../harness/load-plugin.php';
function cdr_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function cdr_events($hook){return array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===$hook));}

test_case('legacy recurring health schedule is converted to exactly one one-shot event',function(){
    $c=cdr_reset();$hook=MetisBot_AI_Connector::HEALTH_REPORT_HOOK;
    wp_schedule_event(time()+300,'metisbot_ai_300_seconds',$hook);
    assert_same('metisbot_ai_300_seconds',wp_get_scheduled_event($hook)->schedule);
    $before=time();$c->ensure_health_report_schedule();$events=cdr_events($hook);
    assert_count(1,$events);assert_false((bool)$events[0]['schedule']);assert_true($events[0]['timestamp']>=$before+59);assert_true($events[0]['timestamp']<=$before+61);
});

test_case('existing one-shot health schedule is preserved without timestamp drift across repeated init',function(){
    $c=cdr_reset();$hook=MetisBot_AI_Connector::HEALTH_REPORT_HOOK;$ts=time()+777;wp_schedule_single_event($ts,$hook);
    for($i=0;$i<20;$i++)$c->ensure_health_report_schedule();
    $events=cdr_events($hook);assert_count(1,$events);assert_same($ts,$events[0]['timestamp']);assert_false((bool)$events[0]['schedule']);
});

test_case('single-event scheduler enforces thirty-second floor while preserving larger absolute delays',function(){
    $c=cdr_reset();
    foreach(array(array(0,30),array(-10,30),array('0',30),array('-900',900),array(120,120)) as $i=>$case){$hook='metisbot-test-delay-'.$i;$before=time();invoke_private($c,'ensure_single_cron_event',array($hook,$case[0]));$e=wp_get_scheduled_event($hook);assert_not_null($e);assert_true($e->timestamp>=$before+$case[1]-1);assert_true($e->timestamp<=$before+$case[1]+1);}
});

test_case('cron schedule registration is idempotent and never overwrites an existing site definition',function(){
    $c=cdr_reset();$first=$c->register_cron_schedules(array());assert_array_has_key('metisbot_ai_300_seconds',$first);assert_same(300,$first['metisbot_ai_300_seconds']['interval']);
    $custom=array('metisbot_ai_300_seconds'=>array('interval'=>999,'display'=>'site-owned'));
    $second=$c->register_cron_schedules($custom);assert_same(999,$second['metisbot_ai_300_seconds']['interval']);assert_same('site-owned',$second['metisbot_ai_300_seconds']['display']);
});

test_case('Action Scheduler dedupe is exact by hook and argument identity while independent jobs remain schedulable',function(){
    $c=cdr_reset();$hook='metisbot-test-action';$a=array('event'=>'one','id'=>1);$b=array('event'=>'one','id'=>2);
    for($i=0;$i<10;$i++)invoke_private($c,'schedule_single_action',array($hook,$a,15));
    assert_count(1,array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===$hook && $e['args']===$a)));
    invoke_private($c,'schedule_single_action',array($hook,$b,15));
    assert_count(2,cdr_events($hook));
});

test_case('periodic health re-entry remains exactly one one-shot event after repeated delivery failures',function(){
    $c=cdr_reset();$o=invoke_private($c,'get_options');$o['queue_enabled']='0';$o['integration_token']='tok';$o['remote_health_url']='https://metisbot.ir/api/integrations/wordpress/health';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'{}');
    for($i=0;$i<8;$i++)$c->send_periodic_health_report();
    $events=cdr_events(MetisBot_AI_Connector::HEALTH_REPORT_HOOK);assert_count(1,$events);assert_false((bool)$events[0]['schedule']);assert_same('',invoke_private($c,'get_options')['last_health_report_gmt']);
});

exit(run_registered_tests());
