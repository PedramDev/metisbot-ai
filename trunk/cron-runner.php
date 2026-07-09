<?php
/**
 * MetisBot Connector PHP-only cron runner.
 *
 * Some shared hosting panels only accept a PHP file path and reject wget/curl
 * or shell command operators. Point that cron UI to this file when needed.
 */


if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'MetisBot cron-runner.php is CLI-only. Use wp-cron.php for URL-based cron jobs.';
    exit(1);
}

function metisbot_ai_cron_runner_error($message)
{
    if (defined('STDERR')) {
        fwrite(STDERR, $message . "\n");
    } else {
        echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    }
}

if (!defined('DOING_CRON')) {
    define('DOING_CRON', true);
}

$wp_load = dirname(__DIR__, 3) . '/wp-load.php';

if (!file_exists($wp_load)) {
    metisbot_ai_cron_runner_error('wp-load.php was not found. Check the WordPress installation path.');
    exit(1);
}

require_once $wp_load;

$ok = false;

if (class_exists('MetisBot_AI_Webhook_Store')) {
    MetisBot_AI_Webhook_Store::run_worker('php-file-runner');
    $ok = true;
}

if (function_exists('wp_cron')) {
    wp_cron();
    $ok = true;
}

if ($ok) {
    exit(0);
}

metisbot_ai_cron_runner_error('Neither wp_cron() nor MetisBot webhook worker is available.');
exit(1);
