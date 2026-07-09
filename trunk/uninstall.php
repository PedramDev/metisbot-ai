<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('metisbot_ai_connector_options');
delete_option('metisbot_ai_connector_logs');

$store = __DIR__ . '/includes/class-metisbot-ai-webhook-store.php';
if (file_exists($store)) {
    require_once $store;
    if (class_exists('MetisBot_AI_Webhook_Store')) {
        MetisBot_AI_Webhook_Store::uninstall();
    }
}
