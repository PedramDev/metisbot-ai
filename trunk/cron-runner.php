<?php
/**
 * MetisBot Connector PHP-only cron runner.
 *
 * Some hosting panels accept only a PHP file path. Execute this file through
 * the PHP CLI. Browser requests are always rejected.
 *
 * @package MetisBotAI
 */

if ('cli' !== PHP_SAPI) {
    if (!defined('ABSPATH')) {
        exit;
    }
    exit;
}

/**
 * Writes a cron runner error to the PHP error stream.
 *
 * @param string $message Error message.
 * @return void
 */
function metisbot_ai_cron_runner_error($message)
{
    error_log((string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- CLI runner may fail before WordPress functions are loaded.
}

// DOING_CRON is a WordPress core runtime constant.
if (!defined('DOING_CRON')) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
    define('DOING_CRON', true);
}

$metisbot_ai_wp_load = dirname(__DIR__, 3) . '/wp-load.php';

if (!is_readable($metisbot_ai_wp_load)) {
    metisbot_ai_cron_runner_error('wp-load.php was not found. Check the WordPress installation path.');
    exit(1);
}

require_once $metisbot_ai_wp_load;

$metisbot_ai_runner_ok = false;

if (class_exists('MetisBot_AI_Webhook_Store')) {
    MetisBot_AI_Webhook_Store::run_worker('php-file-runner');
    $metisbot_ai_runner_ok = true;
}

if (function_exists('wp_cron')) {
    wp_cron();
    $metisbot_ai_runner_ok = true;
}

if ($metisbot_ai_runner_ok) {
    exit(0);
}

metisbot_ai_cron_runner_error('Neither wp_cron() nor the MetisBot webhook worker is available.');
exit(1);
