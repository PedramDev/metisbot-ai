<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (function_exists('wp_unschedule_hook')) {
    foreach (array('metisbot_ai_send_product_webhook', 'metisbot_ai_process_http_queue', 'metisbot_ai_send_health_report', 'metisbot_ai_initial_sync_slice', 'metisbot_ai_taxonomy_fanout_slice', 'metisbot_ai_webhook_worker_run', 'metisbot_ai_webhook_log_cleanup') as $metisbot_ai_hook) {
        wp_unschedule_hook($metisbot_ai_hook);
    }
}

$metisbot_ai_storage_file = __DIR__ . '/includes/class-metisbot-ai-storage.php';
if (file_exists($metisbot_ai_storage_file)) {
    require_once $metisbot_ai_storage_file;
    if (class_exists('MetisBot_AI_Storage')) {
        MetisBot_AI_Storage::uninstall();
    }
}
