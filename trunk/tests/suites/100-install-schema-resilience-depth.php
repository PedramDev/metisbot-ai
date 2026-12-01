<?php
require_once __DIR__.'/../harness/load-plugin.php';

function isr_reset(){
    metisbot_test_reset_all();
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION);
    metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);
    $GLOBALS['wp_dbdelta']=array();
    $GLOBALS['wpdb']->last_error='';
}

test_case('store install never stamps schema checkpoint when dbDelta reports a database error',function(){
    isr_reset();$calls=0;
    $GLOBALS['wp_dbdelta_handler']=function($sql)use(&$calls){$calls++;if($calls===2)$GLOBALS['wpdb']->last_error='injected schema failure';return array();};
    assert_false(MetisBot_AI_Webhook_Store::install());
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'__missing__'));
    assert_same(0,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION,0));
    assert_same(2,$calls);
});

test_case('maybe_install propagates schema failure and remains retryable',function(){
    isr_reset();
    $GLOBALS['wp_dbdelta_handler']=function($sql){$GLOBALS['wpdb']->last_error='temporary failure';return array();};
    assert_false(MetisBot_AI_Webhook_Store::maybe_install());
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'__missing__'));
    $GLOBALS['wp_dbdelta_handler']=null;$GLOBALS['wpdb']->last_error='';
    assert_true(MetisBot_AI_Webhook_Store::maybe_install());
    assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
    assert_same(0,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION));
});

test_case('activation refuses connector DbVersion and Store worker schedules when schema install fails',function(){
    isr_reset();
    $GLOBALS['wp_dbdelta_handler']=function($sql){$GLOBALS['wpdb']->last_error='schema unavailable';return array();};
    assert_false(MetisBot_AI_Connector::activate());
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'__missing__'));
    assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'__missing__'));
    assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
});

test_case('activation self-heals after transient schema failure without duplicate schedules or token rotation',function(){
    isr_reset();$GLOBALS['wp_dbdelta_handler']=function($sql){$GLOBALS['wpdb']->last_error='first activation failed';return array();};
    MetisBot_AI_Connector::activate();$token=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME)['integration_token'];
    $GLOBALS['wp_dbdelta_handler']=null;$GLOBALS['wpdb']->last_error='';
    MetisBot_AI_Connector::activate();MetisBot_AI_Connector::activate();
    assert_same($token,metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME)['integration_token']);
    assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
    assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
    $worker=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Webhook_Store::WORKER_HOOK));
    $cleanup=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    $health=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    assert_count(1,$worker);assert_count(1,$cleanup);assert_count(1,$health);
});

exit(run_registered_tests());
