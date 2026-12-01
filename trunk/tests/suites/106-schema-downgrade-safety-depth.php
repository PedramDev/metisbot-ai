<?php
require_once __DIR__.'/../harness/load-plugin.php';

test_case('future Store schema checkpoint is never downgraded or touched by dbDelta',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'9.9.9',false);$GLOBALS['wp_dbdelta']=array();
    assert_false(MetisBot_AI_Webhook_Store::install());
    assert_same('9.9.9',metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));assert_count(0,$GLOBALS['wp_dbdelta']);
});

test_case('activation fails closed against future Store schema and does not stamp connector DbVersion or worker schedules',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'9.9.9',false);metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);$GLOBALS['wp_schedules']=array();
    MetisBot_AI_Connector::activate();
    assert_same('9.9.9',metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'__missing__'));
    assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

test_case('older Store schema checkpoint still upgrades forward and stamps exact current version',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'1.6.0',false);$GLOBALS['wp_dbdelta']=array();
    assert_true(MetisBot_AI_Webhook_Store::install());assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));assert_count(3,$GLOBALS['wp_dbdelta']);
});

test_case('corrupt non-version checkpoint remains repairable instead of being mistaken for a future schema',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'corrupt-value',false);assert_true(MetisBot_AI_Webhook_Store::maybe_install());assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
});

exit(run_registered_tests());
