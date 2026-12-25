<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$metisbot_ai_storage_file = __DIR__ . '/includes/class-metisbot-ai-storage.php';
if (file_exists($metisbot_ai_storage_file)) {
    require_once $metisbot_ai_storage_file;
}

/**
 * Removes this plugin's schedules and tables from the current site.
 */
$metisbot_ai_uninstall_site = static function () {
    if (function_exists('wp_unschedule_hook')) {
        foreach (array('metisbot_ai_send_product_webhook', 'metisbot_ai_process_http_queue', 'metisbot_ai_send_health_report', 'metisbot_ai_initial_sync_slice', 'metisbot_ai_taxonomy_fanout_slice', 'metisbot_ai_webhook_worker_run', 'metisbot_ai_webhook_log_cleanup', 'metisbot_ai_send_chat_order') as $metisbot_ai_hook) {
            wp_unschedule_hook($metisbot_ai_hook);
        }
    }
    // Bug hunt 5 C1: jobs queued in WooCommerce's Action Scheduler (with their payloads) go too.
    if (function_exists('as_unschedule_all_actions')) {
        foreach (array('metisbot_ai_send_product_webhook', 'metisbot_ai_process_http_queue', 'metisbot_ai_send_chat_order') as $metisbot_ai_as_hook) {
            as_unschedule_all_actions($metisbot_ai_as_hook, array(), 'metisbot-ai');
        }
    }
    if (class_exists('MetisBot_AI_Storage')) {
        MetisBot_AI_Storage::uninstall();
    }
};

// Bug hunt 2 (BH2-P3): a network-activated plugin keeps tables and schedules on every site
// ($wpdb->prefix per site), so a network delete cleans each site, then returns to the current one.
if (function_exists('is_multisite') && is_multisite() && function_exists('get_sites') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
    foreach ((array) get_sites(array('fields' => 'ids', 'number' => 0)) as $metisbot_ai_site_id) {
        switch_to_blog((int) $metisbot_ai_site_id);
        $metisbot_ai_uninstall_site();
        restore_current_blog();
    }
} else {
    $metisbot_ai_uninstall_site();
}
