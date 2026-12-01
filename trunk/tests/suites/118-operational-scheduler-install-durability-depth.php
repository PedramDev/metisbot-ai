<?php
require_once __DIR__.'/../harness/load-plugin.php';

function osid_reset()
{
    metisbot_test_reset_all();
    $GLOBALS['wp_schedules'] = array();
    MetisBot_AI_Runtime_Diagnostics::reset();
}

function osid_hook_count($hook)
{
    return count(array_filter((array) $GLOBALS['wp_schedules'], function ($event) use ($hook) {
        return is_array($event) && isset($event['hook']) && $event['hook'] === $hook;
    }));
}

test_case('store install fails closed when the required initial cursor option cannot be created', function () {
    osid_reset();
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION);
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);
    $GLOBALS['wp_add_option_handler'] = function ($name) {
        return $name === MetisBot_AI_Webhook_Store::CURSOR_OPTION ? false : true;
    };
    assert_false(MetisBot_AI_Webhook_Store::install());
    assert_same(0, metisbot_test_get_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION, 0));
    assert_same('__missing__', metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION, '__missing__'));
    $diag = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_true($diag['counters']['db_failures'] >= 1);
});

test_case('store install accepts a concurrently-created numeric cursor instead of treating add_option false as failure', function () {
    osid_reset();
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION);
    metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);
    $GLOBALS['wpdb']->counters[MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY] = 7;
    assert_true(MetisBot_AI_Webhook_Store::install());
    assert_same(7, metisbot_test_get_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION));
    assert_same(MetisBot_AI_Webhook_Store::DB_VERSION, metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
});

test_case('store schedule_events returns false when worker schedule persistence fails and later re-entry recovers', function () {
    osid_reset();
    $GLOBALS['wp_schedule_single_handler'] = function ($ts, $hook) {
        return $hook === MetisBot_AI_Webhook_Store::WORKER_HOOK ? false : true;
    };
    assert_false(MetisBot_AI_Webhook_Store::schedule_events());
    assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_true((bool) wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    $diag = MetisBot_AI_Runtime_Diagnostics::snapshot();
    assert_true($diag['counters']['scheduler_failures'] >= 1);
    $GLOBALS['wp_schedule_single_handler'] = null;
    assert_true(MetisBot_AI_Webhook_Store::schedule_events());
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

test_case('store schedule_events returns false when cleanup recurrence cannot be persisted', function () {
    osid_reset();
    $GLOBALS['wp_schedule_event_handler'] = function ($ts, $recurrence, $hook) {
        return $hook === MetisBot_AI_Webhook_Store::CLEANUP_HOOK ? false : true;
    };
    assert_false(MetisBot_AI_Webhook_Store::schedule_events());
    assert_true((bool) wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
    $GLOBALS['wp_schedule_event_handler'] = null;
    assert_true(MetisBot_AI_Webhook_Store::schedule_events());
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

test_case('health scheduler API returns false on false or WP_Error schedule results and recovers without duplicates', function () {
    osid_reset();
    $c = metisbot_test_connector();
    $GLOBALS['wp_schedule_single_handler'] = function () { return new WP_Error('cron_write_failed', 'injected'); };
    assert_false($c->ensure_health_report_schedule());
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    $GLOBALS['wp_schedule_single_handler'] = null;
    assert_true($c->ensure_health_report_schedule());
    assert_true($c->ensure_health_report_schedule());
    assert_same(1, osid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
});

test_case('legacy recurring health conversion fails closed if clearing the old cron cannot persist', function () {
    osid_reset();
    $c = metisbot_test_connector();
    wp_schedule_event(time() + 60, 'metisbot_ai_300_seconds', MetisBot_AI_Connector::HEALTH_REPORT_HOOK);
    $GLOBALS['wp_clear_scheduled_hook_handler'] = function ($hook) {
        return $hook === MetisBot_AI_Connector::HEALTH_REPORT_HOOK ? false : true;
    };
    assert_false($c->ensure_health_report_schedule());
    assert_same(1, osid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    $event = wp_get_scheduled_event(MetisBot_AI_Connector::HEALTH_REPORT_HOOK);
    assert_same('metisbot_ai_300_seconds', $event->schedule);
    $GLOBALS['wp_clear_scheduled_hook_handler'] = null;
    assert_true($c->ensure_health_report_schedule());
    assert_same(1, osid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    assert_false((bool) wp_get_scheduled_event(MetisBot_AI_Connector::HEALTH_REPORT_HOOK)->schedule);
});

test_case('legacy recurring worker conversion fails closed if clearing the old cron cannot persist', function () {
    osid_reset();
    wp_schedule_event(time() + 60, 'five_minutes', MetisBot_AI_Webhook_Store::WORKER_HOOK);
    $GLOBALS['wp_clear_scheduled_hook_handler'] = function ($hook) {
        return $hook === MetisBot_AI_Webhook_Store::WORKER_HOOK ? false : true;
    };
    assert_false(MetisBot_AI_Webhook_Store::schedule_events());
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same('five_minutes', wp_get_scheduled_event(MetisBot_AI_Webhook_Store::WORKER_HOOK)->schedule);
    $GLOBALS['wp_clear_scheduled_hook_handler'] = null;
    assert_true(MetisBot_AI_Webhook_Store::schedule_events());
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_false((bool) wp_get_scheduled_event(MetisBot_AI_Webhook_Store::WORKER_HOOK)->schedule);
});

test_case('activation reports scheduler persistence failure while leaving durable schema state retryable', function () {
    osid_reset();
    $GLOBALS['wp_schedule_single_handler'] = function () { return false; };
    $GLOBALS['wp_schedule_event_handler'] = function () { return false; };
    assert_false(MetisBot_AI_Connector::activate());
    assert_same(MetisBot_AI_Connector::VERSION, metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
    assert_same(MetisBot_AI_Webhook_Store::DB_VERSION, metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION));
    assert_count(0, $GLOBALS['wp_schedules']);
    $GLOBALS['wp_schedule_single_handler'] = null;
    $GLOBALS['wp_schedule_event_handler'] = null;
    assert_true(MetisBot_AI_Connector::activate());
    assert_same(1, osid_hook_count(MetisBot_AI_Connector::HEALTH_REPORT_HOOK));
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::WORKER_HOOK));
    assert_same(1, osid_hook_count(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));
});

exit(run_registered_tests());
