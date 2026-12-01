<?php
require_once __DIR__.'/../harness/load-plugin.php';

function lid_reset(){metisbot_test_reset_all();return metisbot_test_connector();}
function lid_hook_count($hook){return count(array_filter($GLOBALS['wp_schedules'],fn($e)=>isset($e['hook'])&&$e['hook']===$hook));}
function lid_capture(callable $fn){$noise=[];set_error_handler(function($s,$m,$f,$l)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return [$r,$noise];}

test_case('repeated activation preserves valid integration token and does not duplicate schedules',function(){
    lid_reset();
    $o=metisbot_test_options(array('integration_token'=>'stable-token-1234567890'));
    MetisBot_AI_Connector::activate();
    $first=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    MetisBot_AI_Connector::activate();
    $second=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    assert_same('stable-token-1234567890',$first['integration_token']);
    assert_same($first['integration_token'],$second['integration_token']);
    assert_same(1,lid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,''));
});

test_case('activation repairs corrupt non-scalar integration token instead of preserving unusable state',function(){
    lid_reset();
    metisbot_test_options(array('integration_token'=>array('bad-token')));
    [$r,$noise]=lid_capture(fn()=>MetisBot_AI_Connector::activate());
    $o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    assert_count(0,$noise);
    assert_true(is_string($o['integration_token']));
    assert_true(strlen($o['integration_token'])>=40);
    assert_not_contains('bad-token',$o['integration_token']);
});

test_case('activation canonicalizes or clears every legacy endpoint on every cycle',function(){
    lid_reset();
    metisbot_test_options(array(
        'webhook_url'=>'https://evil.example/hook',
        'remote_log_url'=>'https://metisbot.ir/api/logs',
        'remote_health_url'=>array('https://metisbot.ir/health'),
        'server_url'=>'https://old.example',
    ));
    MetisBot_AI_Connector::activate();
    $o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    assert_false(array_key_exists('server_url',$o));
    assert_same('',$o['webhook_url']);
    assert_same('https://metisbot.ir/api/logs',$o['remote_log_url']);
    assert_same('',$o['remote_health_url']);
});

test_case('deactivate is idempotent and reactivate reconstructs exactly one schedule per owned hook',function(){
    lid_reset();
    MetisBot_AI_Connector::activate();
    MetisBot_AI_Connector::deactivate();
    MetisBot_AI_Connector::deactivate();
    foreach(array(MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Webhook_Store::WORKER_HOOK,MetisBot_AI_Webhook_Store::CLEANUP_HOOK) as $hook)assert_same(0,lid_hook_count($hook),$hook);
    MetisBot_AI_Connector::activate();
    assert_same(1,lid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

test_case('repeated store scheduling remains exactly-one for worker and cleanup',function(){
    lid_reset();
    for($i=0;$i<12;$i++)MetisBot_AI_Webhook_Store::schedule_events();
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1,lid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    $worker=wp_get_scheduled_event(MetisBot_AI_Webhook_Store::WORKER_HOOK);
    $cleanup=wp_get_scheduled_event(MetisBot_AI_Webhook_Store::CLEANUP_HOOK);
    assert_false((bool)$worker->schedule);
    assert_same('daily',$cleanup->schedule);
});

test_case('database version finalizer fails closed and warning-free on corrupt schema checkpoint',function(){
    $c=lid_reset();
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,array('bad'),false);
    metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);
    [$r,$noise]=lid_capture(fn()=>$c->maybe_finalize_database_version());
    assert_count(0,$noise);
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'__missing__'));
});

test_case('database finalizer repeatedly converges to current version only after schema checkpoint is valid',function(){
    $c=lid_reset();
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'old',false);
    metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'1.8.0',false);
    for($i=0;$i<3;$i++)$c->maybe_finalize_database_version();
    assert_same('1.8.0',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);
    for($i=0;$i<3;$i++)$c->maybe_finalize_database_version();
    assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
});

test_case('uninstall can be repeated without recreating state or emitting warnings',function(){
    lid_reset();
    MetisBot_AI_Connector::activate();
    [$r1,$n1]=lid_capture(fn()=>MetisBot_AI_Connector::uninstall());
    [$r2,$n2]=lid_capture(fn()=>MetisBot_AI_Connector::uninstall());
    assert_count(0,$n1);assert_count(0,$n2);
    foreach(array(MetisBot_AI_Connector::OPTION_NAME,MetisBot_AI_Connector::LOG_OPTION,MetisBot_AI_Connector::DB_VERSION_OPTION,'metisbot_ai_initial_sync_state',MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,MetisBot_AI_Circuit_Breaker::OPTION_NAME) as $key)assert_same('__missing__',get_option($key,'__missing__'),$key);
});

exit(run_registered_tests());
