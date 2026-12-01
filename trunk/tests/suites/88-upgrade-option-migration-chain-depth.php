<?php
require_once __DIR__.'/../harness/load-plugin.php';
function uom_reset($raw){metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$raw,false);return metisbot_test_connector();}

test_case('legacy option reconciliation removes retired keys while preserving unrelated user choices',function(){
    $c=uom_reset(array('server_url'=>'https://legacy.invalid','delta_sync_window_minutes'=>'99','widget_enabled'=>'1','excluded_paths'=>"/a\n/b",'ui_language'=>'fa','integration_token'=>'keep-me'));
    $o=invoke_private($c,'get_options');
    assert_false(array_key_exists('server_url',$o));assert_false(array_key_exists('delta_sync_window_minutes',$o));
    assert_same('1',$o['widget_enabled']);assert_same("/a\n/b",$o['excluded_paths']);assert_same('fa',$o['ui_language']);assert_same('keep-me',$o['integration_token']);
    $stored=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);assert_false(array_key_exists('server_url',$stored));assert_false(array_key_exists('delta_sync_window_minutes',$stored));
});

test_case('legacy endpoint migration accepts only canonical https metisbot origin and clears foreign hosts',function(){
    $c=uom_reset(array('webhook_url'=>' https://metisbot.ir/api/x ','remote_log_url'=>'https://evil.example/api/log','remote_health_url'=>'http://metisbot.ir/api/health'));
    $o=invoke_private($c,'get_options');
    assert_same('https://metisbot.ir/api/x',$o['webhook_url']);assert_same('',$o['remote_log_url']);assert_same('',$o['remote_health_url']);
});

test_case('activation upgrades corrupt top-level options to defaults and creates one valid token',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,'corrupt',false);MetisBot_AI_Connector::activate();$o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);
    assert_true(is_array($o));assert_same('0',$o['widget_enabled']);assert_true(is_string($o['integration_token'])&&strlen($o['integration_token'])>=32);
    $t=$o['integration_token'];MetisBot_AI_Connector::activate();assert_same($t,metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME)['integration_token']);
});

test_case('activation strips legacy server_url and canonicalizes historical endpoint state on every re-entry',function(){
    metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,array('server_url'=>'https://other.example','webhook_url'=>'https://evil.example/h','remote_log_url'=>'https://metisbot.ir/api/log','remote_health_url'=>'https://metisbot.ir/api/health','integration_token'=>'token-x'),false);
    MetisBot_AI_Connector::activate();$o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);assert_false(array_key_exists('server_url',$o));assert_same('',$o['webhook_url']);assert_same('https://metisbot.ir/api/log',$o['remote_log_url']);assert_same('https://metisbot.ir/api/health',$o['remote_health_url']);
    MetisBot_AI_Connector::activate();assert_same($o,metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME));
});

test_case('database version finalizer refuses to stamp connector version until store schema checkpoint is exact',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'old',false);$c->maybe_finalize_database_version();assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'__missing__'));
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);$c->maybe_finalize_database_version();assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
});

exit(run_registered_tests());
