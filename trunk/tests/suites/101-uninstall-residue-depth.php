<?php
require_once __DIR__.'/../harness/load-plugin.php';

function urd_owned_keys(){
    return array(
        MetisBot_AI_Connector::OPTION_NAME,
        MetisBot_AI_Connector::LOG_OPTION,
        MetisBot_AI_Connector::DB_VERSION_OPTION,
        MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,
        MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION,
        MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,
        MetisBot_AI_Circuit_Breaker::OPTION_NAME,
        MetisBot_AI_Webhook_Store::CURSOR_OPTION,
        MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,
        'metisbot_ai_self_runner_last_kick_at',
        'metisbot_ai_self_runner_last_result',
    );
}
function urd_seed(){
    metisbot_test_reset_all();
    foreach(array(MetisBot_AI_Connector::CRON_HOOK,MetisBot_AI_Connector::QUEUE_HOOK,MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Connector::INITIAL_SYNC_HOOK,MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,MetisBot_AI_Webhook_Store::WORKER_HOOK,MetisBot_AI_Webhook_Store::CLEANUP_HOOK) as $hook)wp_schedule_single_event(time()+60,$hook);
    metisbot_test_set_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT,'1',3600);
    foreach(urd_owned_keys() as $k)metisbot_test_set_owned($k,'x',false);
    // Legacy wp_options residue is deliberately outside the new write-ownership boundary.
    // It must remain untouched; fresh reinstall must ignore it because legacy plugin tables are gone.
    foreach(urd_owned_keys() as $k)update_option($k,'legacy-'.$k,false);
}

function urd_assert_storage_empty(){
    assert_count(0,$GLOBALS['wpdb']->config);
    assert_count(0,$GLOBALS['wpdb']->runtime);
    assert_count(0,$GLOBALS['wpdb']->locks);
    assert_count(0,$GLOBALS['wpdb']->counters);
    assert_count(0,$GLOBALS['wpdb']->queue);
    assert_count(0,$GLOBALS['wpdb']->logs);
    assert_count(0,$GLOBALS['wpdb']->sync);
}

test_case('connector uninstall removes all Metis-owned schedules state locks counters and canonical plus legacy tables without mutating wp_options',function(){
    urd_seed();$lock=MetisBot_AI_Lock::acquire('uninstall-residue',300);assert_true(is_string($lock));
    MetisBot_AI_Connector::uninstall();
    foreach(array(MetisBot_AI_Connector::CRON_HOOK,MetisBot_AI_Connector::QUEUE_HOOK,MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Connector::INITIAL_SYNC_HOOK,MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,MetisBot_AI_Webhook_Store::WORKER_HOOK,MetisBot_AI_Webhook_Store::CLEANUP_HOOK) as $hook)assert_false(wp_next_scheduled($hook),$hook);
    assert_false(metisbot_test_get_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT));
    urd_assert_storage_empty();
    foreach(urd_owned_keys() as $k)assert_same('legacy-'.$k,get_option($k,'__missing__'),$k.' legacy wp_options residue must remain read-only');
    assert_count(10,$GLOBALS['wpdb']->tableDrops);
});

test_case('connector uninstall is idempotent and fresh activation ignores stale wp_options after legacy tables are removed',function(){
    urd_seed();MetisBot_AI_Connector::uninstall();MetisBot_AI_Connector::uninstall();
    assert_count(20,$GLOBALS['wpdb']->tableDrops);
    MetisBot_AI_Connector::activate();
    $options=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());
    assert_true(is_array($options));
    assert_same('',isset($options['api_key'])?$options['api_key']:'__missing__','fresh activation must not resurrect stale legacy config');
    assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
    assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));
});

exit(run_registered_tests());
