<?php
require_once __DIR__.'/../harness/load-plugin.php';

function cpp_reset($overrides=array()) {
    metisbot_test_reset_all();
    $o=metisbot_test_options($overrides);
    return array(metisbot_test_connector(),$o);
}

test_case('activation fails closed before schedules when connector configuration cannot persist',function(){
    metisbot_test_reset_all();
    metisbot_test_delete_owned(MetisBot_AI_Connector::OPTION_NAME);
    metisbot_test_delete_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT);
    $GLOBALS['wp_schedules']=array();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::OPTION_NAME?false:true;
    assert_false(MetisBot_AI_Connector::activate());
    assert_false(metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,false));
    assert_false(metisbot_test_get_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT));
    assert_count(0,$GLOBALS['wp_schedules']);
});

test_case('activation does not schedule runtime workers when connector build checkpoint cannot persist',function(){
    metisbot_test_reset_all();
    metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);
    $GLOBALS['wp_schedules']=array();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::DB_VERSION_OPTION?false:true;
    assert_false(MetisBot_AI_Connector::activate());
    assert_false(metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,false));
    assert_count(0,$GLOBALS['wp_schedules']);
});

test_case('store install never reports success when schema version stamp is not durable',function(){
    metisbot_test_reset_all();
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Webhook_Store::DB_VERSION_OPTION?false:true;
    assert_false(MetisBot_AI_Webhook_Store::install());
    assert_false(metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,false));
    assert_false(MetisBot_AI_Webhook_Store::maybe_install());
});

test_case('self runner throttle checkpoint failure blocks outbound dispatch',function(){
    [$c,$o]=cpp_reset(array('self_runner_enabled'=>'1','self_runner_min_interval_seconds'=>'3','integration_token'=>'TOKEN'));
    $GLOBALS['wp_remote_calls']=array();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name==='metisbot_ai_self_runner_last_kick_at'?false:true;
    $r=MetisBot_AI_Webhook_Store::kick_self_runner('test',false);
    assert_false($r['success']);
    assert_same('db-error',$r['status']);
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('runtime diagnostics retains buffered evidence across transient option write failure',function(){
    cpp_reset();
    MetisBot_AI_Runtime_Diagnostics::reset();
    MetisBot_AI_Runtime_Diagnostics::increment('db_failures',2);
    MetisBot_AI_Runtime_Diagnostics::record_connection('unreachable',503,'test_failure');
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Runtime_Diagnostics::OPTION_NAME?false:true;
    assert_false(MetisBot_AI_Runtime_Diagnostics::flush());
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,'__missing__'));
    $GLOBALS['wp_update_option_handler']=null;
    assert_true(MetisBot_AI_Runtime_Diagnostics::flush());
    $s=MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_same(2,$s['counters']['db_failures']);
    assert_same('unreachable',$s['connection']['status']);
});

test_case('circuit breaker surfaces state persistence failure instead of claiming durable open state',function(){
    cpp_reset();
    MetisBot_AI_Circuit_Breaker::reset();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Circuit_Breaker::OPTION_NAME?false:true;
    $r=MetisBot_AI_Circuit_Breaker::record_failure(503,false,'down');
    assert_array_has_key('persistenceOk',$r);
    assert_false($r['persistenceOk']);
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
});

test_case('circuit recovery write failure returns false and leaves prior durable open state intact',function(){
    cpp_reset();
    metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array('state'=>'open','failureStreak'=>3,'openCount'=>1,'openUntil'=>time()+60),false);
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Circuit_Breaker::OPTION_NAME?false:true;
    assert_false(MetisBot_AI_Circuit_Breaker::record_success(array()));
    assert_same('open',MetisBot_AI_Circuit_Breaker::get_state()['state']);
});


test_case('circuit private persistence helper verifies the durable option value directly',function(){
    cpp_reset();
    $state=array('state'=>'open','failureStreak'=>4,'openCount'=>1,'openUntil'=>time()+30);
    assert_true(invoke_private_static('MetisBot_AI_Circuit_Breaker','persist_state',array($state)));
    assert_same($state,metisbot_test_get_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array()));
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Circuit_Breaker::OPTION_NAME?false:true;
    $next=$state;$next['failureStreak']=5;
    assert_false(invoke_private_static('MetisBot_AI_Circuit_Breaker','persist_state',array($next)));
    assert_same($state,metisbot_test_get_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array()));
});

exit(run_registered_tests());
