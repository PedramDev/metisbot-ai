<?php
require_once __DIR__.'/../harness/load-plugin.php';

test_case('standalone uninstall drops all Metis-owned canonical and legacy tables while leaving legacy wp_options untouched',function(){
    metisbot_test_reset_all();
    foreach(array(MetisBot_AI_Connector::CRON_HOOK,MetisBot_AI_Connector::QUEUE_HOOK,MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Connector::INITIAL_SYNC_HOOK,MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,MetisBot_AI_Webhook_Store::WORKER_HOOK,MetisBot_AI_Webhook_Store::CLEANUP_HOOK) as $hook)wp_schedule_single_event(time()+60,$hook);
    metisbot_test_set_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT,'1',600);
    $legacy=array(MetisBot_AI_Connector::OPTION_NAME,MetisBot_AI_Connector::LOG_OPTION,MetisBot_AI_Connector::DB_VERSION_OPTION,MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION,MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,MetisBot_AI_Circuit_Breaker::OPTION_NAME,MetisBot_AI_Webhook_Store::CURSOR_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'metisbot_ai_self_runner_last_kick_at','metisbot_ai_self_runner_last_result');
    foreach($legacy as $k){metisbot_test_set_owned($k,'owned',false);update_option($k,'legacy-'.$k,false);}
    assert_true(is_string(MetisBot_AI_Lock::acquire('standalone-uninstall',300)));
    if(!defined('WP_UNINSTALL_PLUGIN'))define('WP_UNINSTALL_PLUGIN',true);include dirname(__DIR__,2).'/uninstall.php';
    foreach(array(MetisBot_AI_Connector::CRON_HOOK,MetisBot_AI_Connector::QUEUE_HOOK,MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Connector::INITIAL_SYNC_HOOK,MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,MetisBot_AI_Webhook_Store::WORKER_HOOK,MetisBot_AI_Webhook_Store::CLEANUP_HOOK) as $hook)assert_false(wp_next_scheduled($hook),$hook);
    assert_count(0,$GLOBALS['wpdb']->config);assert_count(0,$GLOBALS['wpdb']->runtime);assert_count(0,$GLOBALS['wpdb']->locks);assert_count(0,$GLOBALS['wpdb']->counters);assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wpdb']->logs);assert_count(0,$GLOBALS['wpdb']->sync);
    foreach($legacy as $k)assert_same('legacy-'.$k,get_option($k,'__missing__'),$k);
    assert_count(10,$GLOBALS['wpdb']->tableDrops);
});

exit(run_registered_tests());
