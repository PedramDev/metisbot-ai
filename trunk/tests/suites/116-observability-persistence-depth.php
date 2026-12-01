<?php
require_once __DIR__.'/../harness/load-plugin.php';

function opd_reset($overrides=array()) {
    metisbot_test_reset_all();
    $_POST=array(); $_GET=array(); $_SERVER['REQUEST_METHOD']='GET';
    $o=metisbot_test_options($overrides);
    return array(metisbot_test_connector(),$o);
}
function opd_post($c,$action,$tab='webhooks') {
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>$action,'metisbot_ai_tab'=>$tab,'metisbot_ai'=>array());
    $GLOBALS['wp_throw_on_redirect']=true;
    try {$c->handle_admin_actions(); fail_test('Expected redirect');}
    catch(RuntimeException $e){ assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage()); return $e->getMessage(); }
    finally {$GLOBALS['wp_throw_on_redirect']=false;$_POST=array();$_SERVER['REQUEST_METHOD']='GET';}
}

test_case('verified option deletion detects database refusal and succeeds on recovery',function(){
    [$c,$o]=opd_reset(); metisbot_test_set_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array('marker'=>'value'),false);
    $GLOBALS['wp_delete_option_handler']=fn($name)=>$name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION?false:true;
    assert_false(invoke_private($c,'delete_option_verified',array(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION)));
    assert_same(array('marker'=>'value'),metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION));
    $GLOBALS['wp_delete_option_handler']=null;
    assert_true(invoke_private($c,'delete_option_verified',array(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION)));
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,'__missing__'));
});

test_case('admin clear logs never reports success when deletion is not durable',function(){
    [$c,$o]=opd_reset(); metisbot_test_set_owned(MetisBot_AI_Connector::LOG_OPTION,array(array('message'=>'keep')),false);
    $GLOBALS['wp_delete_option_handler']=fn($name)=>$name===MetisBot_AI_Connector::LOG_OPTION?false:true;
    $msg=opd_post($c,'clear_logs');
    assert_contains('logs_clear_failed=1',$msg); assert_not_contains('logs_cleared=1',$msg);
    assert_count(1,metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array()));
});

test_case('admin notices surface persistence and scheduling failures instead of silent redirects',function(){
    [$c,$o]=opd_reset(); $GLOBALS['wp_admin_language']='en_US';
    $_GET=array('page'=>'metisbot-ai','update_failed'=>'1','sync_failed'=>'1','persistence_failed'=>'1','logs_clear_failed'=>'1');
    ob_start(); $c->admin_notices(); $html=ob_get_clean();
    assert_contains('Settings could not be saved',$html);
    assert_contains('Initial synchronization could not be scheduled',$html);
    assert_contains('required configuration change could not be persisted',$html);
    assert_contains('Diagnostic logs could not be cleared',$html);
    assert_true(substr_count($html,'notice-error')>=4);
});

test_case('legacy option reconciliation stays fail-safe when cleanup cannot persist and records DB degradation',function(){
    [$c,$o]=opd_reset();
    $bad=$o; $bad['server_url']='https://evil.example'; $bad['webhook_url']='https://evil.example/hook'; metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$bad,false);
    MetisBot_AI_Runtime_Diagnostics::reset();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::OPTION_NAME?false:true;
    $safe=invoke_private($c,'get_options');
    assert_false(array_key_exists('server_url',$safe)); assert_same('',$safe['webhook_url']);
    $stored=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array()); assert_same('https://evil.example/hook',$stored['webhook_url']);
    $diag=MetisBot_AI_Runtime_Diagnostics::snapshot(); assert_true($diag['counters']['db_failures']>=1);
});

test_case('local log persistence loss is observable and never overwrites prior durable evidence',function(){
    [$c,$o]=opd_reset(array('local_logging_enabled'=>'1','remote_logging_enabled'=>'0','log_level'=>'debug'));
    $prior=array(array('message'=>'prior')); metisbot_test_set_owned(MetisBot_AI_Connector::LOG_OPTION,$prior,false); MetisBot_AI_Runtime_Diagnostics::reset();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::LOG_OPTION?false:true;
    invoke_private($c,'log',array('error','new evidence',array(),false));
    assert_same($prior,metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array()));
    $diag=MetisBot_AI_Runtime_Diagnostics::snapshot(); assert_true($diag['counters']['db_failures']>=1);
});

test_case('last worker result persistence loss is observable through runtime diagnostics',function(){
    opd_reset(); MetisBot_AI_Runtime_Diagnostics::reset(); metisbot_test_delete_owned('metisbot_ai_self_runner_last_result');
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name==='metisbot_ai_self_runner_last_result'?false:true;
    $result=array('success'=>true,'status'=>'completed','processed'=>0,'sent'=>0,'failed'=>0);
    assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','persist_last_worker_result',array($result)));
    assert_same('__missing__',metisbot_test_get_owned('metisbot_ai_self_runner_last_result','__missing__'));
    $diag=MetisBot_AI_Runtime_Diagnostics::snapshot(); assert_true($diag['counters']['db_failures']>=1);
});

exit(run_registered_tests());
