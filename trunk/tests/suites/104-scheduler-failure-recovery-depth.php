<?php
require_once __DIR__.'/../harness/load-plugin.php';

test_case('health scheduler failure creates no phantom event and next re-entry recovers',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;
    $c->ensure_health_report_schedule();assert_false(wp_next_scheduled(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    $GLOBALS['wp_schedule_single_handler']=null;$c->ensure_health_report_schedule();assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
});

test_case('store worker and cleanup scheduling failures remain retryable without phantom schedules',function(){
    metisbot_test_reset_all();$GLOBALS['wp_schedules']=array();
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;$GLOBALS['wp_schedule_event_handler']=fn($ts,$rec,$hook,$args)=>false;
    MetisBot_AI_Webhook_Store::schedule_events();assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    $GLOBALS['wp_schedule_single_handler']=null;$GLOBALS['wp_schedule_event_handler']=null;MetisBot_AI_Webhook_Store::schedule_events();
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

test_case('activation with cron scheduling failure still keeps schema/version state coherent and can recover schedules later',function(){
    metisbot_test_reset_all();$GLOBALS['wp_schedules']=array();$GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;$GLOBALS['wp_schedule_event_handler']=fn($ts,$rec,$hook,$args)=>false;
    MetisBot_AI_Connector::activate();assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));assert_count(0,$GLOBALS['wp_schedules']);
    $GLOBALS['wp_schedule_single_handler']=null;$GLOBALS['wp_schedule_event_handler']=null;MetisBot_AI_Connector::activate();
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

exit(run_registered_tests());
