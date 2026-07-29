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
    const DB_VERSION = '1.7.0';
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

    public static function sync_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_sync_state';
    }

    public static function install()
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $queue = self::queue_table();
        $logs = self::log_table();
        $sync = self::sync_table();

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

        $sync_sql = "CREATE TABLE {$sync} (
            object_key VARCHAR(191) NOT NULL,
            object_type VARCHAR(40) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            subtype VARCHAR(191) NULL,
            last_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_event_name VARCHAR(80) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            last_checksum VARCHAR(128) NULL,
            queued_at_gmt DATETIME NULL,
            sent_at_gmt DATETIME NULL,
            failed_at_gmt DATETIME NULL,
            updated_at_gmt DATETIME NOT NULL,
            last_error TEXT NULL,
            PRIMARY KEY (object_key),
            KEY status_updated (status, updated_at_gmt),
            KEY object_idx (object_type, object_id),
            KEY cursor_idx (last_cursor)
        ) {$charset_collate};";

        dbDelta($queue_sql);
        dbDelta($logs_sql);
        dbDelta($sync_sql);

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
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::sync_table()));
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
        if (!self::effective_woocommerce_enabled($options) || !self::product_event_enabled($options, $event_name)) {
            return false;
        }
        if (($post_type === 'product_variation' || strpos((string) $event_name, 'variation') !== false || strpos((string) $event_name, 'related') !== false) && !self::capability_enabled($options, 'woocommerce_pro')) {
            return false;
        }
        if ($post_type === 'product_variation' && !self::product_event_enabled($options, 'product.variation_changed')) {
            return false;
        }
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

        $is_delete_event = self::sanitize_event_name($event_name) === 'product.deleted';
        if (!$is_delete_event && (!is_array($product_payload) || empty($product_payload['id']))) {
            self::write_log(null, $cursor, $event_name, $product_id, 'error', 'Webhook queue item was not created because the pushed product payload is missing.', null, null, array('source' => $source));
            return false;
        }

        $payload = array(
            'event'       => self::sanitize_event_name($event_name),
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

        $queue_id = self::atomic_upsert_queue_item(array(
            'event_cursor' => $cursor,
            'dedupe_key' => $dedupe_key,
            'event_name' => self::sanitize_event_name($event_name),
            'object_type' => $object_type,
            'object_id' => $product_id,
            'parent_id' => $parent_id,
            'available_at_gmt' => $available_at,
            'payload' => $json,
            'created_at_gmt' => $now,
            'updated_at_gmt' => $now,
        ));
        if (!$queue_id) {
            self::write_log(null, $cursor, $event_name, $product_id, 'error', 'Webhook queue item could not be stored.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
            return false;
        }

        self::write_log($queue_id, $cursor, $event_name, $product_id, 'info', 'Webhook queue item stored or replaced by the latest product state.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        self::upsert_sync_state($dedupe_key, $object_type, $product_id, $parent_id ? (string) $parent_id : '', $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now);
        self::kick_self_runner('product-event');
        return true;
    }

    public static function enqueue_content_event($event_name, $post_id, $source = 'wordpress-hook', $content_payload = null)
    {
        $post_id = absint($post_id);
        if (!$post_id) {
            return false;
        }

        $options = self::get_options();
        if (empty($options['webhook_enabled']) || $options['webhook_enabled'] !== '1' ||
            empty($options['wordpress_sync_enabled']) || $options['wordpress_sync_enabled'] !== '1' ||
            !self::effective_wordpress_content_enabled($options)) {
            return false;
        }

        if (empty($options['webhook_url']) || empty($options['integration_token'])) {
            self::write_log(null, null, $event_name, $post_id, 'error', 'WordPress content event skipped because URL or token is missing.', null, null, array('source' => $source));
            return false;
        }

        self::maybe_install();

        $cursor = self::next_cursor();
        $dedupe_key = self::build_dedupe_key($event_name, 'wordpress_content', $post_id);
        $now = gmdate('Y-m-d H:i:s');
        $delay_seconds = self::get_int_option('webhook_debounce_seconds', 15, 0, 300);
        $available_at = gmdate('Y-m-d H:i:s', time() + $delay_seconds);
        $is_delete_event = strpos(self::sanitize_event_name($event_name), 'deleted') !== false || strpos(self::sanitize_event_name($event_name), 'trashed') !== false;

        if (!$is_delete_event && (!is_array($content_payload) || empty($content_payload['id']) || empty($content_payload['url']))) {
            self::write_log(null, $cursor, $event_name, $post_id, 'error', 'WordPress content queue item was not created because the pushed content payload is incomplete.', null, null, array('source' => $source));
            return false;
        }

        $payload = array(
            'event'       => self::sanitize_event_name($event_name),
            'provider'    => 'wordpress',
            'site_url'    => home_url('/'),
            'sent_at_gmt' => gmdate('c'),
            'cursor'      => $cursor,
            'dedupe_key'  => $dedupe_key,
            'object'      => array(
                'type' => 'wordpress_content',
                'id' => $post_id,
                'url' => is_array($content_payload) && !empty($content_payload['url']) ? esc_url_raw($content_payload['url']) : get_permalink($post_id),
                'status' => get_post_status($post_id),
                'modified_gmt' => get_post_modified_time('c', true, $post_id),
            ),
            'plugin'      => array(
                'name' => 'metisbot-ai-connector',
                'version' => defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : 'unknown',
            ),
        );

        if (is_array($content_payload) && !empty($content_payload['id'])) {
            $payload['content'] = $content_payload;
        }

        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$json) {
            return false;
        }

        $queue_id = self::atomic_upsert_queue_item(array(
            'event_cursor' => $cursor,
            'dedupe_key' => $dedupe_key,
            'event_name' => self::sanitize_event_name($event_name),
            'object_type' => 'wordpress_content',
            'object_id' => $post_id,
            'parent_id' => 0,
            'available_at_gmt' => $available_at,
            'payload' => $json,
            'created_at_gmt' => $now,
            'updated_at_gmt' => $now,
        ));
        if (!$queue_id) {
            self::write_log(null, $cursor, $event_name, $post_id, 'error', 'WordPress content queue item could not be stored.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
            return false;
        }

        self::upsert_sync_state($dedupe_key, 'wordpress_content', $post_id, isset($content_payload['post_type']) ? (string) $content_payload['post_type'] : '', $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now);
        self::write_log($queue_id, $cursor, $event_name, $post_id, 'info', 'WordPress content queue item stored.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        self::kick_self_runner('wordpress-content-event');
        return true;
    }


    public static function enqueue_taxonomy_event($event_name, $taxonomy, $term_id, $source = 'taxonomy-hook', $term_payload = null)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        if ($taxonomy === '' || !$term_id) {
            return false;
        }
        $options = self::get_options();
        $is_woo = strpos($taxonomy, 'product_') === 0 || strpos($taxonomy, 'pa_') === 0;
        if ($is_woo) {
            if (!self::effective_woocommerce_enabled($options) || !self::policy_enabled($options, 'taxonomy_changed_enabled') || empty($options['webhook_event_taxonomy_changed']) || $options['webhook_event_taxonomy_changed'] !== '1') {
                return false;
            }
            if (strpos($taxonomy, 'pa_') === 0 && !self::capability_enabled($options, 'woocommerce_pro')) {
                return false;
            }
        } elseif (!self::effective_wordpress_taxonomy_enabled($options)) {
            return false;
        }
        if (empty($options['webhook_enabled']) || $options['webhook_enabled'] !== '1' || empty($options['webhook_url']) || empty($options['integration_token'])) {
            return false;
        }
        self::maybe_install();
        $cursor = self::next_cursor();
        $object_type = $is_woo ? 'woocommerce_taxonomy' : 'wordpress_taxonomy';
        $dedupe_key = 'taxonomy:' . $taxonomy . ':' . $term_id;
        $now = gmdate('Y-m-d H:i:s');
        $available_at = gmdate('Y-m-d H:i:s', time() + self::get_int_option('webhook_debounce_seconds', 15, 0, 300));
        $payload = array(
            'event' => self::sanitize_event_name($event_name),
            'provider' => $is_woo ? 'woocommerce' : 'wordpress',
            'site_url' => home_url('/'),
            'sent_at_gmt' => gmdate('c'),
            'cursor' => $cursor,
            'dedupe_key' => $dedupe_key,
            'object' => array('type' => $object_type, 'id' => $term_id, 'taxonomy' => $taxonomy),
            'taxonomy' => is_array($term_payload) ? $term_payload : array('id' => $term_id, 'taxonomy' => $taxonomy),
            'plugin' => array('name' => 'metisbot-ai-connector', 'version' => defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : 'unknown'),
        );
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$json) { return false; }
        $queue_id = self::atomic_upsert_queue_item(array(
            'event_cursor' => $cursor,
            'dedupe_key' => $dedupe_key,
            'event_name' => self::sanitize_event_name($event_name),
            'object_type' => $object_type,
            'object_id' => $term_id,
            'parent_id' => 0,
            'available_at_gmt' => $available_at,
            'payload' => $json,
            'created_at_gmt' => $now,
            'updated_at_gmt' => $now,
        ));
        if (!$queue_id) {
            return false;
        }
        self::upsert_sync_state($dedupe_key, $object_type, $term_id, $taxonomy, $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now);
        self::write_log($queue_id, $cursor, $event_name, $term_id, 'info', 'Taxonomy queue item stored.', null, null, array('source' => $source, 'taxonomy' => $taxonomy));
        self::kick_self_runner('taxonomy-event');
        return true;
    }

    private static function atomic_upsert_queue_item($row)
    {
        global $wpdb;
        $table = self::queue_table();
        $sql = "INSERT INTO {$table}
            (event_cursor,dedupe_key,event_name,object_type,object_id,parent_id,status,attempts,available_at_gmt,locked_until_gmt,last_error,payload,created_at_gmt,updated_at_gmt,sent_at_gmt)
            VALUES (%d,%s,%s,%s,%d,%d,'pending',0,%s,NULL,NULL,%s,%s,%s,NULL)
            ON DUPLICATE KEY UPDATE
                id=LAST_INSERT_ID(id),
                event_cursor=VALUES(event_cursor),
                event_name=VALUES(event_name),
                object_type=VALUES(object_type),
                object_id=VALUES(object_id),
                parent_id=VALUES(parent_id),
                status='pending',
                attempts=0,
                available_at_gmt=VALUES(available_at_gmt),
                locked_until_gmt=NULL,
                last_error=NULL,
                payload=VALUES(payload),
                updated_at_gmt=VALUES(updated_at_gmt),
                sent_at_gmt=NULL";

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic latest-wins upsert prevents concurrent requests from losing the newest object state.
        $result = $wpdb->query($wpdb->prepare(
            $sql,
            absint($row['event_cursor']),
            (string) $row['dedupe_key'],
            (string) $row['event_name'],
            (string) $row['object_type'],
            absint($row['object_id']),
            absint(isset($row['parent_id']) ? $row['parent_id'] : 0),
            (string) $row['available_at_gmt'],
            (string) $row['payload'],
            (string) $row['created_at_gmt'],
            (string) $row['updated_at_gmt']
        ));

        return $result === false ? 0 : absint($wpdb->insert_id);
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
        $lock_name = 'webhook_worker';
        $lock_token = class_exists('MetisBot_AI_Lock') ? MetisBot_AI_Lock::acquire($lock_name, 75) : false;
        if (!$lock_token) {
            $status = self::get_status(10, true);
            $result = array('success' => true, 'status' => 'locked', 'source' => $source, 'queue' => $status);
            update_option('metisbot_ai_self_runner_last_result', $result, false);
            return $result;
        }

        $processed = 0;
        $failed = 0;
        $sent = 0;
        $replaced_during_send = 0;

        try {
            $limit = self::get_int_option('webhook_worker_batch_size', 10, 1, 50);
            $jobs = self::claim_due_jobs($limit);

            foreach ($jobs as $job) {
                if (class_exists('MetisBot_AI_Lock') && !MetisBot_AI_Lock::renew($lock_name, $lock_token, 75)) {
                    break;
                }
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
            if (class_exists('MetisBot_AI_Lock')) {
                MetisBot_AI_Lock::release($lock_name, $lock_token);
            }
        }

        $status = self::get_status(10, true);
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

        // Recover rows left in processing after a crashed worker. Terminal failed rows remain visible until a newer object event replaces them.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue recovery must inspect live locks.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='pending', locked_until_gmt=NULL, updated_at_gmt=%s WHERE status='processing' AND locked_until_gmt IS NOT NULL AND locked_until_gmt < %s",
            $table,
            $now,
            $now
        ));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Worker must claim current pending queue rows.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                WHERE status = 'pending'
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
                self::update_sync_state_for_cursor((string) $row['dedupe_key'], absint($row['event_cursor']), 'sending', '', $now);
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

        $platform_drop_reason = isset($result['platformDropReason']) ? sanitize_key((string) $result['platformDropReason']) : '';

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

        $state_status = $platform_drop_reason !== '' ? 'dropped' : 'synced';
        self::update_sync_state_for_cursor((string) $job['dedupe_key'], $cursor, $state_status, $platform_drop_reason, $now);

        if ($platform_drop_reason === 'webhook_quota_exceeded') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the platform monthly webhook quota is exhausted.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'feature_not_in_plan') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the active platform plan does not allow this event.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'connector_policy_disabled') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because this event is disabled in the TopShippingAI connector panel.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'integration_disabled') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the integration is disabled on the platform.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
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

        self::update_sync_state_for_cursor(self::find_dedupe_key($queue_id, $cursor), $cursor, $status === 'failed' ? 'failed' : 'queued', $message, $now);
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
            if (is_array($decoded) && !empty($decoded['error']) && !empty($decoded['action']) && $decoded['action'] === 'drop') {
                $drop_reason = sanitize_key((string) $decoded['error']);
                if (in_array($drop_reason, array('webhook_quota_exceeded', 'feature_not_in_plan', 'connector_policy_disabled', 'integration_disabled'), true)) {
                    return array(
                        'success' => true,
                        'status' => $code,
                        'platformDropReason' => $drop_reason,
                        'message' => 'Webhook was intentionally dropped by the platform.',
                    );
                }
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

    public static function get_status($item_limit = 50, $compact = false)
    {
        $item_limit = max(1, min(50, absint($item_limit)));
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
        $due = absint($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'pending' AND available_at_gmt <= %s", $table, $now)));
        $latest_cursor = absint(get_option(self::CURSOR_OPTION, 0));
        $last_result = get_option('metisbot_ai_self_runner_last_result', array());
        $state_counts_raw = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS c FROM %i GROUP BY status', self::sync_table()), ARRAY_A);
        $state_counts = array();
        foreach ((array) $state_counts_raw as $row) { $state_counts[(string) $row['status']] = absint($row['c']); }

        $queued_items = self::get_queue_items($item_limit, 'active');
        $unsynced_items = self::get_unsynced_items($item_limit);
        if ($compact) {
            $queued_items = self::compact_status_items($queued_items);
            $unsynced_items = self::compact_status_items($unsynced_items);
        }

        return array(
            'enabled' => isset(self::get_options()['webhook_enabled']) && self::get_options()['webhook_enabled'] === '1',
            'latestCursor' => $latest_cursor,
            'due' => $due,
            'byStatus' => $by_status,
            'syncByStatus' => $state_counts,
            'queuedItems' => $queued_items,
            'unsyncedItems' => $unsynced_items,
            'workerHookNextGmt' => self::next_scheduled_gmt(self::WORKER_HOOK),
            'cleanupHookNextGmt' => self::next_scheduled_gmt(self::CLEANUP_HOOK),
            'lastSelfRunnerKickGmt' => self::option_time_gmt('metisbot_ai_self_runner_last_kick_at'),
            'lastWorkerResult' => self::compact_worker_result($last_result),
        );
    }


    public static function get_queue_items($limit = 50, $status = '')
    {
        self::maybe_install();
        global $wpdb;
        $limit = max(1, min(200, absint($limit)));
        if ($status === 'active') {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i WHERE status IN ('pending','processing','failed') ORDER BY updated_at_gmt DESC LIMIT %d", self::queue_table(), $limit), ARRAY_A);
        } elseif ($status !== '') {
            $status = sanitize_key($status);
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i WHERE status = %s ORDER BY updated_at_gmt DESC LIMIT %d', self::queue_table(), $status, $limit), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i ORDER BY updated_at_gmt DESC LIMIT %d', self::queue_table(), $limit), ARRAY_A);
        }
        return is_array($rows) ? $rows : array();
    }

    private static function compact_status_items($items)
    {
        $result = array();
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $result[] = array(
                'object_key' => isset($item['object_key']) ? (string) $item['object_key'] : '',
                'dedupe_key' => isset($item['dedupe_key']) ? (string) $item['dedupe_key'] : '',
                'object_type' => isset($item['object_type']) ? (string) $item['object_type'] : '',
                'object_id' => isset($item['object_id']) ? absint($item['object_id']) : 0,
                'event_name' => isset($item['event_name']) ? (string) $item['event_name'] : '',
                'last_event_name' => isset($item['last_event_name']) ? (string) $item['last_event_name'] : '',
                'status' => isset($item['status']) ? (string) $item['status'] : '',
                'event_cursor' => isset($item['event_cursor']) ? absint($item['event_cursor']) : 0,
                'last_cursor' => isset($item['last_cursor']) ? absint($item['last_cursor']) : 0,
                'updated_at_gmt' => isset($item['updated_at_gmt']) ? (string) $item['updated_at_gmt'] : '',
                'last_error' => isset($item['last_error']) ? self::safe_substr((string) $item['last_error'], 0, 300) : '',
            );
        }
        return $result;
    }

    private static function compact_worker_result($result)
    {
        if (!is_array($result)) {
            return array();
        }

        $compact = array();
        foreach (array('success','status','source','processed','sent','failed','replacedDuringSend','remainingDue','timeGmt') as $key) {
            if (array_key_exists($key, $result) && (is_scalar($result[$key]) || $result[$key] === null)) {
                $compact[$key] = $result[$key];
            }
        }
        return $compact;
    }

    public static function get_unsynced_items($limit = 50)
    {
        self::maybe_install();
        global $wpdb;
        $limit = max(1, min(200, absint($limit)));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT object_key,object_type,object_id,subtype,last_cursor,last_event_name,status,last_checksum,queued_at_gmt,sent_at_gmt,failed_at_gmt,updated_at_gmt,last_error FROM %i WHERE status <> 'synced' ORDER BY updated_at_gmt DESC LIMIT %d", self::sync_table(), $limit), ARRAY_A);
        $rows = is_array($rows) ? $rows : array();
        $remaining = max(0, $limit - count($rows));
        if ($remaining > 0) {
            $options = self::get_options();
            if (self::effective_wordpress_content_enabled($options)) {
                $post_types = get_post_types(array('public' => true), 'names');
                unset($post_types['attachment'], $post_types['product'], $post_types['product_variation']);
                if (!empty($post_types)) {
                    $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
                    $sql = "SELECT CONCAT('wordpress_content:',p.ID) object_key,'wordpress_content' object_type,p.ID object_id,p.post_type subtype,0 last_cursor,'' last_event_name,'not_queued' status,'' last_checksum,NULL queued_at_gmt,NULL sent_at_gmt,NULL failed_at_gmt,p.post_modified_gmt updated_at_gmt,'Never queued for synchronization.' last_error FROM {$wpdb->posts} p LEFT JOIN " . self::sync_table() . " s ON s.object_key=CONCAT('wordpress_content:',p.ID) WHERE p.post_type IN ($placeholders) AND p.post_status='publish' AND s.object_key IS NULL ORDER BY p.ID DESC LIMIT %d";
                    $args = array_values($post_types); $args[] = $remaining;
                    $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                    $rows = array_merge($rows, is_array($never) ? $never : array());
                }
            }
            $remaining = max(0, $limit - count($rows));
            if ($remaining > 0) {
                $taxonomies = array();
                if (self::effective_wordpress_taxonomy_enabled($options)) {
                    foreach (get_taxonomies(array('public' => true), 'names') as $taxonomy) {
                        $taxonomy = sanitize_key((string) $taxonomy);
                        if ($taxonomy !== '' && $taxonomy !== 'nav_menu' && $taxonomy !== 'link_category' && $taxonomy !== 'post_format' && strpos($taxonomy, 'product_') !== 0 && strpos($taxonomy, 'pa_') !== 0) {
                            $taxonomies[] = $taxonomy;
                        }
                    }
                }
                if (self::effective_woocommerce_enabled($options) && self::policy_enabled($options, 'taxonomy_changed_enabled') && !empty($options['webhook_event_taxonomy_changed']) && $options['webhook_event_taxonomy_changed'] === '1') {
                    foreach ((array) get_object_taxonomies('product', 'names') as $taxonomy) {
                        $taxonomy = sanitize_key((string) $taxonomy);
                        if ($taxonomy === 'product_cat' || $taxonomy === 'product_tag' || $taxonomy === 'product_brand' || (strpos($taxonomy, 'pa_') === 0 && self::capability_enabled($options, 'woocommerce_pro'))) {
                            $taxonomies[] = $taxonomy;
                        }
                    }
                }
                $taxonomies = array_values(array_unique(array_filter($taxonomies)));
                if (!empty($taxonomies)) {
                    $placeholders = implode(',', array_fill(0, count($taxonomies), '%s'));
                    $sql = "SELECT CONCAT('taxonomy:',tt.taxonomy,':',t.term_id) object_key,IF(tt.taxonomy IN ('product_cat','product_tag','product_brand') OR tt.taxonomy LIKE 'pa\_%','woocommerce_taxonomy','wordpress_taxonomy') object_type,t.term_id object_id,tt.taxonomy subtype,0 last_cursor,'' last_event_name,'not_queued' status,'' last_checksum,NULL queued_at_gmt,NULL sent_at_gmt,NULL failed_at_gmt,'' updated_at_gmt,'Never queued for synchronization.' last_error FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id LEFT JOIN " . self::sync_table() . " s ON s.object_key=CONCAT('taxonomy:',tt.taxonomy,':',t.term_id) WHERE tt.taxonomy IN ($placeholders) AND s.object_key IS NULL ORDER BY t.term_id DESC LIMIT %d";
                    $args = $taxonomies;
                    $args[] = $remaining;
                    $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                    $rows = array_merge($rows, is_array($never) ? $never : array());
                }
            }
            $remaining = max(0, $limit - count($rows));
            if ($remaining > 0 && self::effective_woocommerce_enabled($options) && self::has_product_snapshot_event($options)) {
                $post_types = array('product');
                if (self::capability_enabled($options, 'woocommerce_pro') && self::product_event_enabled($options, 'product.variation_changed')) {
                    $post_types[] = 'product_variation';
                }
                $post_statuses = !empty($options['woo_include_unpublished']) && $options['woo_include_unpublished'] === '1'
                    ? array('publish', 'private', 'draft', 'pending')
                    : array('publish');
                $type_placeholders = implode(',', array_fill(0, count($post_types), '%s'));
                $status_placeholders = implode(',', array_fill(0, count($post_statuses), '%s'));
                $sql = "SELECT CONCAT(IF(p.post_type='product_variation','variation:','product:'),p.ID) object_key,IF(p.post_type='product_variation','variation','product') object_type,p.ID object_id,p.post_type subtype,0 last_cursor,'' last_event_name,'not_queued' status,'' last_checksum,NULL queued_at_gmt,NULL sent_at_gmt,NULL failed_at_gmt,p.post_modified_gmt updated_at_gmt,'Never queued for synchronization.' last_error FROM {$wpdb->posts} p LEFT JOIN " . self::sync_table() . " s ON s.object_key=CONCAT(IF(p.post_type='product_variation','variation:','product:'),p.ID) WHERE p.post_type IN ($type_placeholders) AND p.post_status IN ($status_placeholders) AND s.object_key IS NULL ORDER BY p.ID DESC LIMIT %d";
                $args = array_merge($post_types, $post_statuses, array($remaining));
                $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                $rows = array_merge($rows, is_array($never) ? $never : array());
            }
        }
        return array_slice($rows, 0, $limit);
    }

    private static function payload_checksum($payload)
    {
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json ? hash('sha256', $json) : '';
    }

    private static function upsert_sync_state($object_key, $object_type, $object_id, $subtype, $cursor, $event_name, $status, $checksum, $error, $now)
    {
        global $wpdb;
        $table = self::sync_table();
        $queued = in_array($status, array('queued','sending'), true) ? $now : null;
        $sent = $status === 'synced' ? $now : null;
        $failed = in_array($status, array('failed','dropped'), true) ? $now : null;
        $sql = "INSERT INTO {$table} (object_key,object_type,object_id,subtype,last_cursor,last_event_name,status,last_checksum,queued_at_gmt,sent_at_gmt,failed_at_gmt,updated_at_gmt,last_error) VALUES (%s,%s,%d,%s,%d,%s,%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE object_type=VALUES(object_type),object_id=VALUES(object_id),subtype=VALUES(subtype),last_cursor=VALUES(last_cursor),last_event_name=VALUES(last_event_name),status=VALUES(status),last_checksum=VALUES(last_checksum),queued_at_gmt=VALUES(queued_at_gmt),sent_at_gmt=VALUES(sent_at_gmt),failed_at_gmt=VALUES(failed_at_gmt),updated_at_gmt=VALUES(updated_at_gmt),last_error=VALUES(last_error)";
        $wpdb->query($wpdb->prepare($sql, $object_key, $object_type, absint($object_id), $subtype, absint($cursor), self::sanitize_event_name($event_name), $status, $checksum, $queued, $sent, $failed, $now, $error));
    }

    private static function update_sync_state_for_cursor($object_key, $cursor, $status, $error = '', $now = '')
    {
        if (!$object_key) { return; }
        global $wpdb;
        $now = $now ?: gmdate('Y-m-d H:i:s');
        $data = array('status' => $status, 'updated_at_gmt' => $now, 'last_error' => $error !== '' ? self::safe_substr($error,0,2000) : null);
        if ($status === 'synced') { $data['sent_at_gmt'] = $now; $data['failed_at_gmt'] = null; }
        if (in_array($status, array('failed','dropped'), true)) { $data['failed_at_gmt'] = $now; }
        $wpdb->update(self::sync_table(), $data, array('object_key' => $object_key, 'last_cursor' => absint($cursor)));
    }

    private static function find_dedupe_key($queue_id, $cursor)
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SELECT dedupe_key FROM %i WHERE id=%d AND event_cursor=%d LIMIT 1', self::queue_table(), absint($queue_id), absint($cursor)));
    }

    private static function policy_enabled($options, $key)
    {
        if (empty($options['remote_policy']) || !is_array($options['remote_policy']) || empty($options['remote_policy']['master_enabled']) || empty($options['remote_policy'][$key])) { return false; }
        if (!empty($options['remote_policy']['expires_at_gmt'])) {
            $expires = strtotime((string) $options['remote_policy']['expires_at_gmt'] . ' UTC');
            if ($expires && $expires < time()) { return false; }
        }
        return true;
    }


    private static function product_event_enabled($options, $event_name)
    {
        $event = self::sanitize_event_name($event_name);
        $map = array(
            'product.created' => array('webhook_event_product_created','product_created_enabled'),
            'product.updated' => array('webhook_event_product_updated','product_updated_enabled'),
            'product.deleted' => array('webhook_event_product_deleted','product_deleted_enabled'),
            'product.price_changed' => array('webhook_event_price_changed','price_changed_enabled'),
            'product.stock_changed' => array('webhook_event_stock_changed','stock_changed_enabled'),
            'product.url_changed' => array('webhook_event_product_url_changed','product_url_changed_enabled'),
            'product.variation_changed' => array('webhook_event_variation_changed','variation_changed_enabled'),
            'product.taxonomy_changed' => array('webhook_event_taxonomy_changed','taxonomy_changed_enabled'),
            'product.related_changed' => array('webhook_event_related_changed','related_changed_enabled'),
        );
        if (!isset($map[$event])) { return false; }
        return !empty($options[$map[$event][0]]) && $options[$map[$event][0]] === '1' && self::policy_enabled($options, $map[$event][1]);
    }

    private static function delivery_is_configured($options)
    {
        return !empty($options['webhook_url']) && !empty($options['integration_token']);
    }

    private static function has_product_snapshot_event($options)
    {
        foreach (array(
            'product.updated',
            'product.price_changed',
            'product.stock_changed',
            'product.url_changed',
            'product.taxonomy_changed',
            'product.related_changed',
        ) as $event_name) {
            if (self::product_event_enabled($options, $event_name)) {
                return true;
            }
        }
        return false;
    }

    private static function effective_woocommerce_enabled($options)
    {
        return self::is_woocommerce_active() && self::capability_enabled($options, 'woocommerce_basic') && self::policy_enabled($options, 'woocommerce_products_enabled') && !empty($options['woo_endpoint_enabled']) && $options['woo_endpoint_enabled'] === '1' && !empty($options['webhook_enabled']) && $options['webhook_enabled'] === '1' && self::delivery_is_configured($options);
    }

    private static function is_woocommerce_active()
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    private static function effective_wordpress_content_enabled($options)
    {
        return self::capability_enabled($options, 'wordpress_content') && self::policy_enabled($options, 'wordpress_content_enabled') && !empty($options['wordpress_sync_enabled']) && $options['wordpress_sync_enabled'] === '1' && !empty($options['webhook_enabled']) && $options['webhook_enabled'] === '1' && self::delivery_is_configured($options);
    }

    private static function effective_wordpress_taxonomy_enabled($options)
    {
        return self::capability_enabled($options, 'wordpress_content') && self::policy_enabled($options, 'wordpress_taxonomies_enabled') && !empty($options['wordpress_taxonomy_sync_enabled']) && $options['wordpress_taxonomy_sync_enabled'] === '1' && !empty($options['webhook_enabled']) && $options['webhook_enabled'] === '1' && self::delivery_is_configured($options);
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
                'event_name' => $event_name ? self::sanitize_event_name((string) $event_name) : null,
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

    private static function sanitize_event_name($event_name)
    {
        $event_name = strtolower((string) $event_name);
        return preg_replace('/[^a-z0-9._-]/', '', $event_name);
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
            'product_url_changed' => isset($options['webhook_event_product_url_changed']) && $options['webhook_event_product_url_changed'] === '1',
            'variation_changed' => isset($options['webhook_event_variation_changed']) && $options['webhook_event_variation_changed'] === '1',
            'taxonomy_changed' => isset($options['webhook_event_taxonomy_changed']) && $options['webhook_event_taxonomy_changed'] === '1',
            'related_changed' => isset($options['webhook_event_related_changed']) && $options['webhook_event_related_changed'] === '1',
        );
    }

    private static function capability_enabled($options, $key)
    {
        if (empty($options['capabilities']) || !is_array($options['capabilities']) || empty($options['capabilities'][$key])) {
            return false;
        }
        $expires = !empty($options['capabilities']['expires_at_gmt']) ? strtotime((string) $options['capabilities']['expires_at_gmt'] . ' UTC') : false;
        return !$expires || $expires >= time();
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
