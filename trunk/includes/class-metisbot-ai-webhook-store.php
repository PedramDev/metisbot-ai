<?php
/**
 * Dedicated webhook queue, cursor, self-runner, and logs for MetisBot.
 *
 * This intentionally avoids depending only on WP-Cron. Product hooks enqueue a
 * normalized event in a local table, repeated updates replace the pending row by
 * dedupe key, and a self-runner kicks a local REST worker through a non-blocking
 * loopback request. WP-Cron remains as a secondary runner.
 *
 * PHP 7.4 compatible.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Webhook_Store
{
    const DB_VERSION = '1.5.1';
    const CURSOR_OPTION = 'metisbot_ai_webhook_cursor';
    const DB_VERSION_OPTION = 'metisbot_ai_webhook_db_version';
    const WORKER_HOOK = 'metisbot_ai_webhook_worker_run';
    const CLEANUP_HOOK = 'metisbot_ai_webhook_log_cleanup';
    const WORKER_REST_ROUTE = 'metisbot/v1/worker/run';
    const STATUS_REST_ROUTE = 'metisbot/v1/webhooks/status';

    public static function queue_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_webhook_queue';
    }

    public static function log_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_webhook_logs';
    }

    public static function install()
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $queue = self::queue_table();
        $logs = self::log_table();

        $queue_sql = "CREATE TABLE {$queue} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            dedupe_key VARCHAR(191) NOT NULL,
            event_name VARCHAR(80) NOT NULL,
            object_type VARCHAR(40) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            parent_id BIGINT UNSIGNED NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            available_at_gmt DATETIME NOT NULL,
            locked_until_gmt DATETIME NULL,
            last_error TEXT NULL,
            payload LONGTEXT NOT NULL,
            created_at_gmt DATETIME NOT NULL,
            updated_at_gmt DATETIME NOT NULL,
            sent_at_gmt DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY status_available (status, available_at_gmt),
            KEY event_cursor_idx (event_cursor),
            KEY object_idx (object_type, object_id),
            KEY updated_idx (updated_at_gmt)
        ) {$charset_collate};";

        $logs_sql = "CREATE TABLE {$logs} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            queue_id BIGINT UNSIGNED NULL,
            event_cursor BIGINT UNSIGNED NULL,
            event_name VARCHAR(80) NULL,
            object_id BIGINT UNSIGNED NULL,
            level VARCHAR(20) NOT NULL DEFAULT 'info',
            message VARCHAR(255) NOT NULL,
            http_status INT NULL,
            attempt INT UNSIGNED NULL,
            context LONGTEXT NULL,
            created_at_gmt DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY created_idx (created_at_gmt),
            KEY event_idx (event_name, created_at_gmt),
            KEY queue_idx (queue_id),
            KEY level_idx (level, created_at_gmt)
        ) {$charset_collate};";

        dbDelta($queue_sql);
        dbDelta($logs_sql);

        if (!get_option(self::CURSOR_OPTION, null)) {
            add_option(self::CURSOR_OPTION, 0, '', false);
        }

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }

    public static function maybe_install()
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::install();
        }
    }

    public static function uninstall()
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table removal is an uninstall-only schema operation and must not be cached.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::queue_table()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table removal is an uninstall-only schema operation and must not be cached.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::log_table()));
        delete_option(self::CURSOR_OPTION);
        delete_option(self::DB_VERSION_OPTION);
        delete_option('metisbot_ai_self_runner_last_kick_at');
        delete_option('metisbot_ai_self_runner_last_result');
    }

    public static function schedule_events()
    {
        self::ensure_single_event(self::WORKER_HOOK, 60);

        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }

    private static function ensure_single_event($hook, $delay_seconds)
    {
        if (!function_exists('wp_get_scheduled_event')) {
            return;
        }

        $event = wp_get_scheduled_event($hook);
        if ($event && !empty($event->schedule)) {
            wp_clear_scheduled_hook($hook);
            $event = false;
        }

        if (!$event) {
            wp_schedule_single_event(time() + max(30, absint($delay_seconds)), $hook);
        }
    }

    public static function unschedule_events()
    {
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(self::WORKER_HOOK);
            wp_unschedule_hook(self::CLEANUP_HOOK);
        }
    }

    public static function enqueue_product_event($event_name, $product_id, $source = 'woo-hook', $product_payload = null)
    {
        $product_id = absint($product_id);
        if (!$product_id) {
            return false;
        }

        $post_type = get_post_type($product_id);
        if (!in_array($post_type, array('product', 'product_variation'), true)) {
            return false;
        }

        $options = self::get_options();
        if (isset($options['webhook_enabled']) && $options['webhook_enabled'] !== '1') {
            return false;
        }

        if (empty($options['webhook_url']) || empty($options['integration_token'])) {
            self::write_log(null, null, $event_name, $product_id, 'error', 'Webhook event skipped because URL or token is missing.', null, null, array('source' => $source));
            return false;
        }

        self::maybe_install();

        $cursor = self::next_cursor();
        $object_type = $post_type === 'product_variation' ? 'variation' : 'product';
        $parent_id = $object_type === 'variation' ? absint(wp_get_post_parent_id($product_id)) : null;
        $dedupe_key = self::build_dedupe_key($event_name, $object_type, $product_id);
        $now = gmdate('Y-m-d H:i:s');
        $delay_seconds = self::get_int_option('webhook_debounce_seconds', 15, 0, 300);
        $available_at = gmdate('Y-m-d H:i:s', time() + $delay_seconds);

        $is_delete_event = sanitize_key($event_name) === 'product.deleted';
        if (!$is_delete_event && (!is_array($product_payload) || empty($product_payload['id']))) {
            self::write_log(null, $cursor, $event_name, $product_id, 'error', 'Webhook queue item was not created because the pushed product payload is missing.', null, null, array('source' => $source));
            return false;
        }

        $payload = array(
            'event'       => sanitize_key($event_name),
            'provider'    => 'woocommerce',
            'site_url'    => home_url('/'),
            'sent_at_gmt' => gmdate('c'),
            'cursor'      => $cursor,
            'dedupe_key'  => $dedupe_key,
            'object'      => array(
                'type'      => $object_type,
                'id'        => (int) $product_id,
                'parent_id' => $parent_id ? (int) $parent_id : null,
                'status'    => get_post_status($product_id),
                'modified_gmt' => get_post_modified_time('c', true, $product_id),
            ),
            'plugin'      => array(
                'name'    => 'metisbot-ai-connector',
                'version' => defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : 'unknown',
            ),
            'webhook_event_subscriptions' => class_exists('MetisBot_AI_Connector') && method_exists('MetisBot_AI_Connector', 'webhook_event_option_keys')
                ? self::get_webhook_event_subscriptions_for_payload($options)
                : array(),
        );

        if (is_array($product_payload) && !empty($product_payload['id'])) {
            $payload['product'] = $product_payload;
        }

        global $wpdb;
        $table = self::queue_table();
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$json) {
            self::write_log(null, $cursor, $event_name, $product_id, 'error', 'Webhook payload JSON encoding failed.', null, null, array('source' => $source));
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue state must be read in real time.
        $existing_id = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key = %s LIMIT 1', $table, $dedupe_key));

        if ($existing_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
            $wpdb->update(
                $table,
                array(
                    'event_cursor'     => $cursor,
                    'event_name'       => sanitize_key($event_name),
                    'object_type'      => $object_type,
                    'object_id'        => $product_id,
                    'parent_id'        => $parent_id,
                    'status'           => 'pending',
                    'available_at_gmt' => $available_at,
                    'locked_until_gmt' => null,
                    'last_error'       => null,
                    'payload'          => $json,
                    'updated_at_gmt'   => $now,
                    'sent_at_gmt'      => null,
                ),
                array('id' => absint($existing_id)),
                array('%d','%s','%s','%d','%d','%s','%s','%s','%s','%s','%s'),
                array('%d')
            );

            self::write_log(absint($existing_id), $cursor, $event_name, $product_id, 'info', 'Webhook queue item replaced by newer product event.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
            $wpdb->insert(
                $table,
                array(
                    'event_cursor'     => $cursor,
                    'dedupe_key'       => $dedupe_key,
                    'event_name'       => sanitize_key($event_name),
                    'object_type'      => $object_type,
                    'object_id'        => $product_id,
                    'parent_id'        => $parent_id,
                    'status'           => 'pending',
                    'attempts'         => 0,
                    'available_at_gmt' => $available_at,
                    'locked_until_gmt' => null,
                    'last_error'       => null,
                    'payload'          => $json,
                    'created_at_gmt'   => $now,
                    'updated_at_gmt'   => $now,
                    'sent_at_gmt'      => null,
                ),
                array('%d','%s','%s','%s','%d','%d','%s','%d','%s','%s','%s','%s','%s','%s','%s')
            );

            self::write_log(absint($wpdb->insert_id), $cursor, $event_name, $product_id, 'info', 'Webhook queue item created.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        }

        self::kick_self_runner('product-event');
        return true;
    }

    public static function enqueue_deleted_product($post_id, $source = 'delete-hook')
    {
        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('product', 'product_variation'), true)) {
            return false;
        }

        return self::enqueue_product_event('product.deleted', $post_id, $source);
    }

    public static function run_worker($source = 'manual')
    {
        self::maybe_install();

        $source = sanitize_key((string) $source);
        $lock_key = 'metisbot_ai_webhook_worker_lock';
        if (get_transient($lock_key)) {
            $status = self::get_status();
            $result = array('success' => true, 'status' => 'locked', 'source' => $source, 'queue' => $status);
            update_option('metisbot_ai_self_runner_last_result', $result, false);
            return $result;
        }

        set_transient($lock_key, '1', 55);

        $processed = 0;
        $failed = 0;
        $sent = 0;
        $replaced_during_send = 0;

        try {
            $limit = self::get_int_option('webhook_worker_batch_size', 10, 1, 50);
            $jobs = self::claim_due_jobs($limit);

            foreach ($jobs as $job) {
                $processed++;
                $ok = self::send_job($job);
                if ($ok === 'sent') {
                    $sent++;
                } elseif ($ok === 'replaced') {
                    $replaced_during_send++;
                } else {
                    $failed++;
                }
            }
        } finally {
            delete_transient($lock_key);
        }

        $status = self::get_status();
        $result = array(
            'success' => true,
            'status' => 'completed',
            'source' => $source,
            'processed' => $processed,
            'sent' => $sent,
            'failed' => $failed,
            'replacedDuringSend' => $replaced_during_send,
            'remainingDue' => isset($status['due']) ? $status['due'] : 0,
            'queue' => $status,
            'timeGmt' => gmdate('c'),
        );

        update_option('metisbot_ai_self_runner_last_result', $result, false);

        if (($processed > 0 || $failed > 0) && !empty($status['due'])) {
            self::kick_self_runner('worker-continue');
        }

        return $result;
    }

    private static function claim_due_jobs($limit)
    {
        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');
        $lock_until = gmdate('Y-m-d H:i:s', time() + 60);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Worker must claim current queue rows.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                WHERE status IN ('pending', 'failed')
                AND available_at_gmt <= %s
                AND (locked_until_gmt IS NULL OR locked_until_gmt < %s)
                ORDER BY event_cursor ASC
                LIMIT %d",
                $table,
                $now,
                $now,
                $limit
            ),
            ARRAY_A
        );

        if (empty($rows)) {
            return array();
        }

        $claimed = array();
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
            $updated = $wpdb->update(
                $table,
                array(
                    'status' => 'processing',
                    'attempts' => absint($row['attempts']) + 1,
                    'locked_until_gmt' => $lock_until,
                    'updated_at_gmt' => $now,
                ),
                array(
                    'id' => absint($row['id']),
                    'event_cursor' => absint($row['event_cursor']),
                ),
                array('%s','%d','%s','%s'),
                array('%d','%d')
            );

            if ($updated) {
                $row['attempts'] = absint($row['attempts']) + 1;
                $claimed[] = $row;
            }
        }

        return $claimed;
    }

    private static function send_job($job)
    {
        $queue_id = absint($job['id']);
        $cursor = absint($job['event_cursor']);
        $payload_json = isset($job['payload']) ? (string) $job['payload'] : '';
        $event_name = isset($job['event_name']) ? (string) $job['event_name'] : '';
        $object_id = isset($job['object_id']) ? absint($job['object_id']) : 0;
        $attempt = isset($job['attempts']) ? absint($job['attempts']) : 1;

        $payload = json_decode($payload_json, true);
        if (!is_array($payload)) {
            self::mark_failed($queue_id, $cursor, $event_name, $object_id, $attempt, 'Invalid JSON payload.', null);
            return false;
        }

        $payload['sent_at_gmt'] = gmdate('c');
        $payload['queue'] = array(
            'id' => $queue_id,
            'cursor' => $cursor,
            'attempt' => $attempt,
        );

        $result = self::post_signed_webhook($payload);
        if (empty($result['success'])) {
            self::mark_failed($queue_id, $cursor, $event_name, $object_id, $attempt, isset($result['message']) ? $result['message'] : 'Webhook delivery failed.', isset($result['status']) ? $result['status'] : null);
            return false;
        }

        $quota_dropped = !empty($result['quotaDropped']);

        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
        $updated = $wpdb->update(
            $table,
            array(
                'status' => 'sent',
                'locked_until_gmt' => null,
                'last_error' => null,
                'updated_at_gmt' => $now,
                'sent_at_gmt' => $now,
            ),
            array('id' => $queue_id, 'event_cursor' => $cursor),
            array('%s','%s','%s','%s','%s'),
            array('%d','%d')
        );

        if (!$updated) {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivery succeeded but queue row was replaced by a newer cursor.', isset($result['status']) ? $result['status'] : null, $attempt, array());
            return 'replaced';
        }

        if ($quota_dropped) {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was accepted as dropped because the platform monthly webhook quota is exhausted.', isset($result['status']) ? $result['status'] : null, $attempt, array('quota_dropped' => true));
        } else {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivered successfully.', isset($result['status']) ? $result['status'] : null, $attempt, array());
        }
        return 'sent';
    }

    private static function mark_failed($queue_id, $cursor, $event_name, $object_id, $attempt, $message, $http_status = null)
    {
        global $wpdb;
        $table = self::queue_table();
        $max_attempts = self::get_int_option('webhook_max_attempts', 5, 1, 20);
        $status = $attempt >= $max_attempts ? 'failed' : 'pending';
        $delay = min(3600, 60 * (int) pow(2, max(0, $attempt - 1)));
        $available = gmdate('Y-m-d H:i:s', time() + $delay);
        $now = gmdate('Y-m-d H:i:s');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
        $wpdb->update(
            $table,
            array(
                'status' => $status,
                'available_at_gmt' => $available,
                'locked_until_gmt' => null,
                'last_error' => self::safe_substr($message, 0, 2000),
                'updated_at_gmt' => $now,
            ),
            array('id' => absint($queue_id), 'event_cursor' => absint($cursor)),
            array('%s','%s','%s','%s','%s'),
            array('%d','%d')
        );

        self::write_log($queue_id, $cursor, $event_name, $object_id, 'error', $message, $http_status, $attempt, array('next_delay_seconds' => $status === 'pending' ? $delay : null, 'status' => $status));
    }

    private static function post_signed_webhook($payload)
    {
        $options = self::get_options();
        $url = isset($options['webhook_url']) ? trim((string) $options['webhook_url']) : '';
        $token = isset($options['integration_token']) ? trim((string) $options['integration_token']) : '';

        if ($url === '' || $token === '') {
            return array('success' => false, 'message' => 'Webhook URL or token is missing.');
        }

        $body = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$body) {
            return array('success' => false, 'message' => 'JSON encoding failed.');
        }

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $token);

        $response = wp_remote_post($url, array(
            'timeout'     => self::get_int_option('webhook_http_timeout_seconds', 8, 1, 30),
            'redirection' => 2,
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'               => 'application/json; charset=utf-8',
                'X-MetisBot-Timestamp'       => $timestamp,
                'X-MetisBot-Signature'       => 'sha256=' . $signature,
                'X-MetisBot-Site'            => home_url('/'),
                'X-MetisBot-Plugin'          => defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : 'unknown',
                'X-MetisBot-Webhook-Cursor'  => isset($payload['cursor']) ? (string) $payload['cursor'] : '',
            ),
            'body'        => $body,
        ));

        if (is_wp_error($response)) {
            return array('success' => false, 'message' => $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $response_body = (string) wp_remote_retrieve_body($response);
            $decoded = json_decode($response_body, true);
            if (is_array($decoded) && isset($decoded['error']) && $decoded['error'] === 'webhook_quota_exceeded' && !empty($decoded['action']) && $decoded['action'] === 'drop') {
                return array('success' => true, 'status' => $code, 'quotaDropped' => true, 'message' => 'Webhook dropped by platform quota.');
            }
            return array('success' => false, 'status' => $code, 'message' => 'Webhook endpoint returned HTTP ' . $code . '.');
        }

        return array('success' => true, 'status' => $code);
    }

    public static function kick_self_runner($reason = 'event', $force = false)
    {
        $options = self::get_options();
        if (isset($options['self_runner_enabled']) && $options['self_runner_enabled'] !== '1') {
            return array('success' => true, 'status' => 'disabled');
        }

        $token = isset($options['integration_token']) ? trim((string) $options['integration_token']) : '';
        if ($token === '') {
            return array('success' => false, 'status' => 'missing-token');
        }

        $min_interval = self::get_int_option('self_runner_min_interval_seconds', 3, 0, 60);
        $last = absint(get_option('metisbot_ai_self_runner_last_kick_at', 0));
        if (!$force && $min_interval > 0 && $last > 0 && (time() - $last) < $min_interval) {
            return array('success' => true, 'status' => 'throttled');
        }

        update_option('metisbot_ai_self_runner_last_kick_at', time(), false);

        $url = add_query_arg(
            array(
                'source' => sanitize_key((string) $reason),
            ),
            rest_url(self::WORKER_REST_ROUTE)
        );

        $response = wp_remote_post($url, array(
            'timeout'     => 1,
            'redirection' => 0,
            'blocking'    => false,
            'sslverify'   => (bool) apply_filters('metisbot_ai_self_runner_sslverify', true),
            'headers'     => array(
                'Accept' => 'application/json',
                'X-MetisBot-Key' => $token,
                'X-MetisBot-Self-Runner' => '1',
            ),
        ));

        if (is_wp_error($response)) {
            self::write_log(null, null, 'self-runner', null, 'error', 'Self-runner kick failed.', null, null, array('error' => $response->get_error_message()));
            return array('success' => false, 'status' => 'failed', 'message' => $response->get_error_message());
        }

        self::write_log(null, null, 'self-runner', null, 'debug', 'Self-runner kick dispatched.', null, null, array('reason' => $reason));
        return array('success' => true, 'status' => 'dispatched');
    }

    public static function cleanup_old_logs()
    {
        self::maybe_install();
        global $wpdb;
        $logs = self::log_table();
        $queue = self::queue_table();
        $days = self::get_int_option('webhook_log_retention_days', 30, 1, 365);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
        $limit = self::get_int_option('webhook_cleanup_batch_size', 1000, 100, 5000);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched deletion from the plugin-owned log table must affect current rows immediately.
        $deleted_logs = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at_gmt < %s LIMIT %d', $logs, $cutoff, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched deletion from the plugin-owned queue table must affect current rows immediately.
        $deleted_queue = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE status = 'sent' AND updated_at_gmt < %s LIMIT %d", $queue, $cutoff, $limit));

        self::write_log(null, null, 'maintenance.cleanup', null, 'info', 'Webhook log cleanup completed.', null, null, array('retention_days' => $days, 'deleted_logs' => absint($deleted_logs), 'deleted_queue' => absint($deleted_queue)));

        return array('deletedLogs' => absint($deleted_logs), 'deletedQueue' => absint($deleted_queue), 'retentionDays' => $days);
    }

    public static function get_status()
    {
        self::maybe_install();
        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Status must reflect the current queue.
        $counts = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table), ARRAY_A);
        $by_status = array();
        if (is_array($counts)) {
            foreach ($counts as $row) {
                $by_status[(string) $row['status']] = absint($row['c']);
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Status must reflect the current queue.
        $due = absint($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status IN ('pending','failed') AND available_at_gmt <= %s", $table, $now)));
        $latest_cursor = absint(get_option(self::CURSOR_OPTION, 0));
        $last_result = get_option('metisbot_ai_self_runner_last_result', array());

        return array(
            'enabled' => isset(self::get_options()['webhook_enabled']) && self::get_options()['webhook_enabled'] === '1',
            'latestCursor' => $latest_cursor,
            'due' => $due,
            'byStatus' => $by_status,
            'workerHookNextGmt' => self::next_scheduled_gmt(self::WORKER_HOOK),
            'cleanupHookNextGmt' => self::next_scheduled_gmt(self::CLEANUP_HOOK),
            'lastSelfRunnerKickGmt' => self::option_time_gmt('metisbot_ai_self_runner_last_kick_at'),
            'lastWorkerResult' => is_array($last_result) ? $last_result : array(),
        );
    }

    private static function next_scheduled_gmt($hook)
    {
        $ts = wp_next_scheduled($hook);
        return $ts ? gmdate('c', $ts) : '';
    }

    private static function option_time_gmt($option)
    {
        $ts = absint(get_option($option, 0));
        return $ts > 0 ? gmdate('c', $ts) : '';
    }

    private static function write_log($queue_id, $cursor, $event_name, $object_id, $level, $message, $http_status = null, $attempt = null, $context = array())
    {
        self::maybe_install();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated log writes are append-only operational records and must be persisted immediately.
        $wpdb->insert(
            self::log_table(),
            array(
                'queue_id' => $queue_id ? absint($queue_id) : null,
                'event_cursor' => $cursor ? absint($cursor) : null,
                'event_name' => $event_name ? sanitize_key((string) $event_name) : null,
                'object_id' => $object_id ? absint($object_id) : null,
                'level' => sanitize_key((string) $level),
                'message' => self::safe_substr(sanitize_text_field((string) $message), 0, 255),
                'http_status' => $http_status ? absint($http_status) : null,
                'attempt' => $attempt ? absint($attempt) : null,
                'context' => !empty($context) ? wp_json_encode(self::sanitize_context($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'created_at_gmt' => gmdate('Y-m-d H:i:s'),
            ),
            array('%d','%d','%s','%d','%s','%s','%d','%d','%s','%s')
        );
    }

    private static function next_cursor()
    {
        global $wpdb;
        $option = self::CURSOR_OPTION;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic cursor increment cannot be implemented with update_option(); the option cache is invalidated immediately below.
        $wpdb->query($wpdb->prepare("INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", $wpdb->options, $option));
        wp_cache_delete($option, 'options');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read immediately follows the atomic increment.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option));
        return absint($value);
    }

    private static function build_dedupe_key($event_name, $object_type, $object_id)
    {
        // Dedupe is intentionally object-based, not event-name based. If price,
        // stock and content change before delivery, only the final product state
        // is sent once to the platform.
        return sanitize_key($object_type) . ':' . absint($object_id);
    }

    private static function get_webhook_event_subscriptions_for_payload($options)
    {
        return array(
            'product_created' => isset($options['webhook_event_product_created']) && $options['webhook_event_product_created'] === '1',
            'product_updated' => isset($options['webhook_event_product_updated']) && $options['webhook_event_product_updated'] === '1',
            'product_deleted' => isset($options['webhook_event_product_deleted']) && $options['webhook_event_product_deleted'] === '1',
            'price_changed' => isset($options['webhook_event_price_changed']) && $options['webhook_event_price_changed'] === '1',
            'stock_changed' => isset($options['webhook_event_stock_changed']) && $options['webhook_event_stock_changed'] === '1',
            'variation_changed' => isset($options['webhook_event_variation_changed']) && $options['webhook_event_variation_changed'] === '1',
            'taxonomy_changed' => isset($options['webhook_event_taxonomy_changed']) && $options['webhook_event_taxonomy_changed'] === '1',
            'related_changed' => isset($options['webhook_event_related_changed']) && $options['webhook_event_related_changed'] === '1',
        );
    }

    private static function get_options()
    {
        $options = get_option(MetisBot_AI_Connector::OPTION_NAME, array());
        if (!is_array($options)) {
            $options = array();
        }
        return array_merge(MetisBot_AI_Connector::default_options(), $options);
    }

    private static function get_int_option($key, $default, $min, $max)
    {
        $options = self::get_options();
        $value = isset($options[$key]) ? absint($options[$key]) : absint($default);
        if ($value < $min) {
            $value = $min;
        }
        if ($value > $max) {
            $value = $max;
        }
        return $value;
    }

    private static function sanitize_context($context)
    {
        if (!is_array($context)) {
            return array();
        }

        $safe = array();
        foreach ($context as $key => $value) {
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }
            if (preg_match('/token|secret|password|api.?key|authorization/i', $key)) {
                $safe[$key] = '[redacted]';
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = is_string($value) ? self::safe_substr(sanitize_text_field($value), 0, 500) : $value;
            } else {
                $encoded = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $safe[$key] = $encoded ? self::safe_substr($encoded, 0, 500) : '[unserializable]';
            }
        }
        return $safe;
    }

    private static function safe_substr($value, $start, $length)
    {
        $value = (string) $value;
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length);
        }
        return substr($value, $start, $length);
    }
}
