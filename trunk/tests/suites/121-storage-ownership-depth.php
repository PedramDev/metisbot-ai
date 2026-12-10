<?php
require_once __DIR__.'/../harness/load-plugin.php';

function sod_reset(){metisbot_test_reset_all();}
function sod_set_static($class,$name,$value){$p=new ReflectionProperty($class,$name);$p->setAccessible(true);$p->setValue(null,$value);}

test_case('storage table helpers stay inside the site prefix metis namespace and legacy helpers are read-only migration names',function(){
    sod_reset();
    assert_same('wp_metis_config',MetisBot_AI_Storage::config_table());
    assert_same('wp_metis_runtime_state',MetisBot_AI_Storage::runtime_table());
    assert_same('wp_metis_locks',MetisBot_AI_Storage::locks_table());
    assert_same('wp_metis_counters',MetisBot_AI_Storage::counters_table());
    assert_same('wp_metisbot_ai_webhook_queue',MetisBot_AI_Storage::legacy_queue_table());
    assert_same('wp_metisbot_ai_webhook_logs',MetisBot_AI_Storage::legacy_log_table());
    assert_same('wp_metisbot_ai_sync_state',MetisBot_AI_Storage::legacy_sync_table());
    assert_same('abc_def',invoke_private_static('MetisBot_AI_Storage','safe_key',array(' ABC DEF ')));
    assert_same('',invoke_private_static('MetisBot_AI_Storage','safe_key',array(array('bad'))));
    $encoded=invoke_private_static('MetisBot_AI_Storage','encode_value',array(array('fa'=>'سلام','n'=>3)));
    assert_true(is_string($encoded));
    assert_same(array('fa'=>'سلام','n'=>3),invoke_private_static('MetisBot_AI_Storage','decode_value',array($encoded,array())));
    assert_same('fallback',invoke_private_static('MetisBot_AI_Storage','decode_value',array('{bad','fallback')));
});

test_case('config runtime and counter CRUD is durable and isolated from wp_options',function(){
    sod_reset();
    assert_true(MetisBot_AI_Storage::set_config('alpha',array('x'=>1)));
    assert_same(array('x'=>1),MetisBot_AI_Storage::get_config('alpha'));
    assert_true(MetisBot_AI_Storage::set_state('state.one',array('ok'=>true),60));
    assert_same(array('ok'=>true),MetisBot_AI_Storage::get_state('state.one'));
    assert_true(MetisBot_AI_Storage::counter_seed('seq',7));
    assert_same(7,MetisBot_AI_Storage::counter_get('seq'));
    assert_same(8,MetisBot_AI_Storage::counter_next('seq'));
    assert_same(8,MetisBot_AI_Storage::counter_get('seq'));
    assert_true(MetisBot_AI_Storage::delete_config('alpha'));
    assert_same('__missing__',MetisBot_AI_Storage::get_config('alpha','__missing__'));
    assert_true(MetisBot_AI_Storage::delete_state('state.one'));
    assert_same('__missing__',MetisBot_AI_Storage::get_state('state.one','__missing__'));
    assert_true(MetisBot_AI_Storage::counter_delete('seq'));
    assert_same(0,MetisBot_AI_Storage::counter_get('seq',0));
    assert_same('__missing__',get_option('alpha','__missing__'));
});

test_case('private key value helpers verify round trips and database error state is explicit',function(){
    sod_reset();
    $config=MetisBot_AI_Storage::config_table();
    assert_true(invoke_private_static('MetisBot_AI_Storage','set_key_value',array($config,'config_key','config_value','private.key','value',null)));
    assert_same('value',invoke_private_static('MetisBot_AI_Storage','get_key_value',array($config,'config_key','config_value','private.key','missing',false)));
    assert_true(invoke_private_static('MetisBot_AI_Storage','delete_key',array($config,'config_key','private.key')));
    assert_same('missing',invoke_private_static('MetisBot_AI_Storage','get_key_value',array($config,'config_key','config_value','private.key','missing',false)));
    $GLOBALS['wpdb']->last_error='boom';
    assert_true(invoke_private_static('MetisBot_AI_Storage','db_error_present'));
    invoke_private_static('MetisBot_AI_Storage','clear_db_error');
    assert_false(invoke_private_static('MetisBot_AI_Storage','db_error_present'));
    $GLOBALS['wpdb']->last_error='again';
    invoke_private_static('MetisBot_AI_Storage','begin_db_operation');
    assert_false(invoke_private_static('MetisBot_AI_Storage','db_error_present'));
    assert_false(MetisBot_AI_Storage::last_failure_was_db_error());
});

test_case('legacy migration is eligible only when a legacy plugin table exists and copies options without deleting them',function(){
    sod_reset();
    assert_false(MetisBot_AI_Storage::legacy_upgrade_detected());
    $GLOBALS['wpdb']->markTableExists(MetisBot_AI_Storage::legacy_queue_table());
    assert_true(invoke_private_static('MetisBot_AI_Storage','table_exists',array(MetisBot_AI_Storage::legacy_queue_table())));
    assert_true(MetisBot_AI_Storage::legacy_upgrade_detected());
    MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY);
    MetisBot_AI_Storage::counter_delete(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY);
    update_option('metisbot_ai_connector_options',array('widget_enabled'=>'1','api_key'=>'public-widget-id'),false);
    update_option('metisbot_ai_webhook_cursor','41',false);
    assert_true(invoke_private_static('MetisBot_AI_Storage','migrate_legacy_options'));
    $migrated=MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array());
    assert_same('1',$migrated['widget_enabled']);
    assert_same('public-widget-id',$migrated['api_key']);
    assert_same(41,MetisBot_AI_Storage::counter_get(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY));
    assert_same('41',get_option('metisbot_ai_webhook_cursor'));
});

test_case('maybe install is idempotent at current schema and self runner state uses canonical runtime storage',function(){
    sod_reset();
    $before=count($GLOBALS['wp_dbdelta']);
    assert_true(MetisBot_AI_Storage::maybe_install());
    assert_same($before,count($GLOBALS['wp_dbdelta']));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','persist_runtime_state_verified',array(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY,123)));
    assert_same(123,MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY));
});

test_case('fresh-site schema probe suppresses the missing-table wpdb error, restores the previous mode and installs (#23)',function(){
    sod_reset();
    global $wpdb;
    sod_set_static('MetisBot_AI_Storage','installed_in_request',false);
    $wpdb->config=array();
    unset($wpdb->existingTables[MetisBot_AI_Storage::config_table()]);
    $wpdb->failMissingConfigTable=true;
    $wpdb->suppressCalls=array();
    assert_true(MetisBot_AI_Storage::maybe_install());
    assert_same(array(),$wpdb->unsuppressedErrors);
    assert_same(true,$wpdb->suppressCalls[0]);
    assert_same(false,$wpdb->suppressCalls[count($wpdb->suppressCalls)-1]);
    assert_false($wpdb->suppressErrors);
    assert_same(MetisBot_AI_Storage::SCHEMA_VERSION,MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONFIG_SCHEMA_KEY,''));
    // A caller that had already suppressed errors keeps its mode.
    sod_set_static('MetisBot_AI_Storage','installed_in_request',false);
    $wpdb->suppress_errors(true);
    assert_true(MetisBot_AI_Storage::maybe_install());
    assert_true($wpdb->suppressErrors);
});

exit(run_registered_tests());
