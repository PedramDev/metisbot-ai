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

    private static $database_operation_failed = false;
    /** Bug hunt 2 (BH2-P7): database failures recorded in this request, so a caller can tell a failed write from a refusal. */
    private static $database_failure_count = 0;

    public static function queue_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_webhook_queue';
    }

    public static function log_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_webhook_logs';
    }

    public static function sync_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_sync_state';
    }

    public static function install()
    {
        global $wpdb;

        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            return false;
        }
        $stored_version_raw = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY, '');
        $stored_version = is_scalar($stored_version_raw) ? trim((string) $stored_version_raw) : '';
        if ($stored_version !== '' && preg_match('/^\d+(?:\.\d+){1,3}$/', $stored_version) && version_compare($stored_version, self::DB_VERSION, '>')) {
            return false;
        }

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

        foreach (array($queue_sql, $logs_sql, $sync_sql) as $schema_sql) {
            if (property_exists($wpdb, 'last_error')) {
                $wpdb->last_error = '';
            }
            dbDelta($schema_sql);
            if (property_exists($wpdb, 'last_error') && is_string($wpdb->last_error) && trim($wpdb->last_error) !== '') {
                return false;
            }
        }

        if (MetisBot_AI_Storage::legacy_upgrade_detected()) {
            foreach (array(
                array(MetisBot_AI_Storage::legacy_queue_table(), $queue),
                array(MetisBot_AI_Storage::legacy_log_table(), $logs),
                array(MetisBot_AI_Storage::legacy_sync_table(), $sync),
            ) as $migration) {
                self::clear_db_error();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Idempotent one-time copy from legacy plugin-owned tables.
                $copied = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i SELECT * FROM %i', $migration[1], $migration[0]));
                if ($copied === false || self::db_error_present()) {
                    self::record_db_failure('legacy-table-migration');
                    return false;
                }
            }
        }

        if (!MetisBot_AI_Storage::counter_seed(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY, MetisBot_AI_Storage::counter_get(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY, 0))) {
            self::record_db_failure('cursor-counter-persist');
            return false;
        }
        if (!MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY, self::DB_VERSION)) {
            self::record_db_failure('schema-version-persist');
            return false;
        }
        return true;
    }

    public static function maybe_install()
    {
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            return false;
        }
        if (MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY, '') !== self::DB_VERSION) {
            return self::install();
        }
        return true;
    }

    public static function uninstall()
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table removal is an uninstall-only schema operation and must not be cached.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::queue_table()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table removal is an uninstall-only schema operation and must not be cached.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::log_table()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned table removal is an uninstall-only schema operation and must not be cached.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::sync_table()));
        if (class_exists('MetisBot_AI_Storage')) {
            MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY);
            MetisBot_AI_Storage::counter_delete(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY);
            MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY);
            MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY);
        }
    }

    public static function schedule_events()
    {
        if (self::maybe_install() === false) {
            return false;
        }
        $worker_scheduled = self::ensure_single_event(self::WORKER_HOOK, 60);

        $cleanup_scheduled = true;
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            $scheduled = wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
            $cleanup_scheduled = $scheduled !== false && !is_wp_error($scheduled);
            if (!$cleanup_scheduled && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('scheduler_failures');
            }
        }
        return $worker_scheduled && $cleanup_scheduled;
    }

    private static function ensure_single_event($hook, $delay_seconds)
    {
        if (!function_exists('wp_get_scheduled_event')) {
            return false;
        }

        $event = wp_get_scheduled_event($hook);
        if ($event && !empty($event->schedule)) {
            $cleared = wp_clear_scheduled_hook($hook);
            if ($cleared === false || is_wp_error($cleared)) {
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::increment('scheduler_failures');
                }
                return false;
            }
            $event = false;
        }

        if (!$event) {
            $scheduled = wp_schedule_single_event(time() + max(30, absint($delay_seconds)), $hook);
            if ($scheduled === false || is_wp_error($scheduled)) {
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::increment('scheduler_failures');
                }
                return false;
            }
        }
        return true;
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
        if (!is_scalar($event_name) || !is_scalar($product_id)) {
            return false;
        }
        $event_name = self::sanitize_event_name($event_name);
        if ($event_name === '') {
            return false;
        }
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
        if ($post_type === 'product_variation') {
            // 2.1: variations are queued inside their parent product (product.variation_changed), never on their own.
            return false;
        }
        if (strpos((string) $event_name, 'related') !== false && !self::capability_enabled($options, 'woocommerce_pro')) {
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

        if (self::maybe_install() === false) {
            return false;
        }

        $cursor = self::next_cursor();
        if (!$cursor) {
            self::record_db_failure('cursor-allocation');
            return false;
        }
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
            'site_url'    => MetisBot_AI_Languages::site_home_url(),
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

        if (!self::upsert_sync_state($dedupe_key, $object_type, $product_id, $parent_id ? (string) $parent_id : '', $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now)) {
            self::quarantine_queue_cursor($queue_id, $cursor, 'Sync-state persistence failed after queue commit; delivery quarantined.', 0, 'pending');
            self::write_log($queue_id, $cursor, $event_name, $product_id, 'error', 'Webhook queue row was quarantined because sync-state persistence failed.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
            return false;
        }
        self::write_log($queue_id, $cursor, $event_name, $product_id, 'info', 'Webhook queue item stored or replaced by the latest product state.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        self::kick_self_runner('product-event');
        return true;
    }

    public static function enqueue_content_event($event_name, $post_id, $source = 'wordpress-hook', $content_payload = null)
    {
        if (!is_scalar($event_name) || !is_scalar($post_id)) {
            return false;
        }
        $event_name = self::sanitize_event_name($event_name);
        if ($event_name === '') {
            return false;
        }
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

        if (self::maybe_install() === false) {
            return false;
        }

        $cursor = self::next_cursor();
        if (!$cursor) {
            self::record_db_failure('cursor-allocation');
            return false;
        }
        $dedupe_key = self::build_dedupe_key($event_name, 'wordpress_content', $post_id);
        $now = gmdate('Y-m-d H:i:s');
        $delay_seconds = self::get_int_option('webhook_debounce_seconds', 15, 0, 300);
        $available_at = gmdate('Y-m-d H:i:s', time() + $delay_seconds);
        $is_delete_event = strpos(self::sanitize_event_name($event_name), 'deleted') !== false || strpos(self::sanitize_event_name($event_name), 'trashed') !== false;

        if (!$is_delete_event && (!is_array($content_payload) || empty($content_payload['id']) || empty($content_payload['url']))) {
            self::write_log(null, $cursor, $event_name, $post_id, 'error', 'WordPress content queue item was not created because the pushed content payload is incomplete.', null, null, array('source' => $source));
            return false;
        }

        $content_url = is_array($content_payload) && isset($content_payload['url']) && is_scalar($content_payload['url'])
            ? esc_url_raw((string) $content_payload['url'])
            : '';
        if ($content_url === '') {
            $fallback_url = get_permalink($post_id);
            $content_url = is_scalar($fallback_url) ? esc_url_raw((string) $fallback_url) : '';
        }
        $status_raw = get_post_status($post_id);
        $modified_gmt = is_array($content_payload) && isset($content_payload['modified_gmt']) && is_scalar($content_payload['modified_gmt'])
            ? (string) $content_payload['modified_gmt']
            : gmdate('c');

        $payload = array(
            'event'       => self::sanitize_event_name($event_name),
            'provider'    => 'wordpress',
            'site_url'    => MetisBot_AI_Languages::site_home_url(),
            'sent_at_gmt' => gmdate('c'),
            'cursor'      => $cursor,
            'dedupe_key'  => $dedupe_key,
            'object'      => array(
                'type' => 'wordpress_content',
                'id' => $post_id,
                'url' => $content_url,
                'status' => is_scalar($status_raw) ? (string) $status_raw : '',
                'modified_gmt' => $modified_gmt,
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

        $content_subtype = is_array($content_payload) && isset($content_payload['post_type']) && is_scalar($content_payload['post_type'])
            ? (string) $content_payload['post_type']
            : '';
        if (!self::upsert_sync_state($dedupe_key, 'wordpress_content', $post_id, $content_subtype, $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now)) {
            self::quarantine_queue_cursor($queue_id, $cursor, 'Sync-state persistence failed after queue commit; delivery quarantined.', 0, 'pending');
            return false;
        }
        self::write_log($queue_id, $cursor, $event_name, $post_id, 'info', 'WordPress content queue item stored.', null, null, array('source' => $source, 'dedupe_key' => $dedupe_key));
        self::kick_self_runner('wordpress-content-event');
        return true;
    }


    public static function enqueue_taxonomy_event($event_name, $taxonomy, $term_id, $source = 'taxonomy-hook', $term_payload = null)
    {
        if (!is_scalar($event_name) || !is_scalar($taxonomy) || !is_scalar($term_id)) {
            return false;
        }
        $event_name = self::sanitize_event_name($event_name);
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        if ($event_name === '') {
            return false;
        }
        if ($taxonomy === '' || !$term_id) {
            return false;
        }
        $options = self::get_options();
        $is_woo = strpos($taxonomy, 'product_') === 0 || strpos($taxonomy, 'pa_') === 0;
        if ($is_woo) {
            if (!self::effective_woocommerce_enabled($options) || !self::policy_enabled($options, 'taxonomy_changed_enabled') || empty($options['webhook_event_taxonomy_changed']) || $options['webhook_event_taxonomy_changed'] !== '1') {
                return false;
            }
        } elseif (!self::effective_wordpress_taxonomy_enabled($options)) {
            return false;
        }
        if (empty($options['webhook_enabled']) || $options['webhook_enabled'] !== '1' || empty($options['webhook_url']) || empty($options['integration_token'])) {
            return false;
        }
        if (self::maybe_install() === false) { return false; }
        $cursor = self::next_cursor();
        if (!$cursor) {
            self::record_db_failure('cursor-allocation');
            return false;
        }
        $object_type = $is_woo ? 'woocommerce_taxonomy' : 'wordpress_taxonomy';
        $dedupe_key = 'taxonomy:' . $taxonomy . ':' . $term_id;
        $now = gmdate('Y-m-d H:i:s');
        $available_at = gmdate('Y-m-d H:i:s', time() + self::get_int_option('webhook_debounce_seconds', 15, 0, 300));
        $payload = array(
            'event' => self::sanitize_event_name($event_name),
            'provider' => $is_woo ? 'woocommerce' : 'wordpress',
            'site_url' => MetisBot_AI_Languages::site_home_url(),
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
        if (!self::upsert_sync_state($dedupe_key, $object_type, $term_id, $taxonomy, $cursor, $event_name, 'queued', self::payload_checksum($payload), '', $now)) {
            self::quarantine_queue_cursor($queue_id, $cursor, 'Sync-state persistence failed after queue commit; delivery quarantined.', 0, 'pending');
            return false;
        }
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

        self::clear_db_error();
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL template uses plugin/core table names from $wpdb and only %s/%d placeholders; every value is bound by $wpdb->prepare().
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
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ($result === false || self::db_error_present()) {
            self::record_db_failure('queue-upsert');
            return 0;
        }
        return absint($wpdb->insert_id);
    }

    /**
     * Fail closed when a queue row cannot be paired with its durable sync-state row.
     * This helper intentionally does not touch sync_state; it only prevents HTTP egress
     * until an operator or a newer latest-wins event repairs the object state.
     */
    private static function quarantine_queue_cursor($queue_id, $cursor, $message, $attempts = null, $expected_status = '')
    {
        global $wpdb;
        $queue_id = absint($queue_id);
        $cursor = absint($cursor);
        if (!$queue_id || !$cursor) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $data = array(
            'status' => 'failed',
            'available_at_gmt' => $now,
            'locked_until_gmt' => null,
            'last_error' => self::safe_substr(is_scalar($message) ? (string) $message : 'Queue state quarantined.', 0, 2000),
            'updated_at_gmt' => $now,
        );
        $formats = array('%s','%s','%s','%s','%s');
        if ($attempts !== null && is_scalar($attempts)) {
            $data['attempts'] = absint($attempts);
            $formats[] = '%d';
        }
        $where = array('id' => $queue_id, 'event_cursor' => $cursor);
        $where_formats = array('%d','%d');
        if (is_scalar($expected_status) && trim((string) $expected_status) !== '') {
            $where['status'] = sanitize_key((string) $expected_status);
            $where_formats[] = '%s';
        }

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $updated = $wpdb->update(self::queue_table(), $data, $where, $formats, $where_formats);
        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('queue-quarantine');
            return false;
        }
        if ((int) $updated < 1) {
            self::record_state_failure('queue-quarantine-cas');
            return false;
        }
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('quarantined_queue_rows');
        }
        return true;
    }

    public static function enqueue_deleted_product($post_id, $source = 'delete-hook')
    {
        if (!is_scalar($post_id)) {
            return false;
        }
        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('product', 'product_variation'), true)) {
            return false;
        }

        return self::enqueue_product_event('product.deleted', $post_id, $source);
    }

    private static function persist_last_worker_result($result)
    {
        $result = is_array($result) ? $result : array();
        $ok = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY, $result);
        if (!$ok && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
        }
        return $ok;
    }

    public static function run_worker($source = 'manual')
    {
        $source = is_scalar($source) ? self::safe_substr(sanitize_key((string) $source), 0, 64) : 'manual';
        if ($source === '') {
            $source = 'manual';
        }
        $worker_started = microtime(true);
        if (self::maybe_install() === false) {
            $result = array('success' => false, 'status' => 'schema-unavailable', 'source' => $source, 'processed' => 0, 'sent' => 0, 'failed' => 0, 'replacedDuringSend' => 0, 'remainingDue' => 0, 'queue' => array());
            self::persist_last_worker_result($result);
            return $result;
        }
        $lock_name = 'webhook_worker';
        $lock_token = class_exists('MetisBot_AI_Lock') ? MetisBot_AI_Lock::acquire($lock_name, 75) : false;
        if (!$lock_token) {
            if (class_exists('MetisBot_AI_Lock') && MetisBot_AI_Lock::last_failure_was_db_error()) {
                self::record_db_failure('worker-lock-acquire');
                $result = array(
                    'success' => false,
                    'status' => 'db-error',
                    'source' => $source,
                    'processed' => 0,
                    'sent' => 0,
                    'failed' => 0,
                    'replacedDuringSend' => 0,
                    'remainingDue' => 0,
                    'queue' => array(),
                    'timeGmt' => gmdate('c'),
                );
                self::persist_last_worker_result($result);
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::record_worker((int) round((microtime(true) - $worker_started) * 1000), $result);
                }
                return $result;
            }
            $status = self::get_status(10, true);
            if (isset($status['databaseHealthy']) && !$status['databaseHealthy']) {
                $result = array(
                    'success' => false,
                    'status' => 'db-error',
                    'source' => $source,
                    'processed' => 0,
                    'sent' => 0,
                    'failed' => 0,
                    'replacedDuringSend' => 0,
                    'remainingDue' => 0,
                    'queue' => $status,
                    'timeGmt' => gmdate('c'),
                );
            } else {
                $result = array('success' => true, 'status' => 'locked', 'source' => $source, 'queue' => $status);
            }
            self::persist_last_worker_result($result);
            return $result;
        }

        $processed = 0;
        $failed = 0;
        $sent = 0;
        $replaced_during_send = 0;
        $db_failed = false;

        $circuit_retry_after = 0;
        $throttle_retry_after = 0;
        try {
            $limit = self::get_int_option('webhook_worker_batch_size', 10, 1, 50);
            // metisbot-ai#12: while the platform circuit is open nothing is claimed, so a
            // paused period never uses up delivery attempts; once the cooldown is over a
            // single job is the half-open probe.
            $circuit = self::circuit_gate();
            $throttle_wait = self::throttle_wait_seconds();
            if ($circuit['open']) {
                $circuit_retry_after = $circuit['retryAfter'];
                $jobs = array();
            } elseif ($throttle_wait > 0) {
                // 2.3.4: MetisBot's rate-limit window is closed; claim nothing until it opens.
                $throttle_retry_after = $throttle_wait;
                $jobs = array();
            } else {
                $jobs = self::claim_due_jobs($circuit['probe'] ? 1 : $limit);
            }
            if ($jobs === false) {
                $db_failed = true;
            } else {
                foreach ($jobs as $job) {
                    if (class_exists('MetisBot_AI_Lock') && !MetisBot_AI_Lock::renew($lock_name, $lock_token, 75)) {
                        if (MetisBot_AI_Lock::last_failure_was_db_error()) {
                            self::record_db_failure('worker-lock-renew');
                            $db_failed = true;
                        }
                        break;
                    }
                    // Bug hunt 3 (16 Dec 2026): the attempt is counted here, just before this row is sent, not when the
                    // batch was claimed. A row that stops the worker (PHP fatal error, time limit) therefore uses up
                    // only its own attempts; the rows claimed behind it come back through the lease recovery untouched.
                    $counted = self::count_send_attempt($job);
                    if ($counted === false) {
                        $db_failed = true;
                        break;
                    }
                    $processed++;
                    $ok = self::send_job($job);
                    if ($ok === 'sent') {
                        $sent++;
                    } elseif ($ok === 'replaced') {
                        $replaced_during_send++;
                    } elseif ($ok === 'throttled') {
                        // MetisBot answered 429 during this batch: the remaining claimed jobs are offered too, and
                        // each waits for the window without a request and keeps its attempt.
                        $throttle_retry_after = max($throttle_retry_after, self::throttle_wait_seconds());
                        continue;
                    } elseif ($ok === 'deferred') {
                        // The circuit opened during this batch. The remaining claimed jobs are
                        // still offered: each is held by the circuit without a request and gets
                        // its attempt back, instead of staying claimed until the lease expires.
                        continue;
                    } elseif ($ok === 'db-error') {
                        $db_failed = true;
                        $failed++;
                        break;
                    } else {
                        $failed++;
                    }
                }
            }
        } finally {
            if (class_exists('MetisBot_AI_Lock')) {
                $released = MetisBot_AI_Lock::release($lock_name, $lock_token);
                if (!$released && MetisBot_AI_Lock::last_failure_was_db_error()) {
                    self::record_db_failure('worker-lock-release');
                    $db_failed = true;
                }
            }
        }

        if ($db_failed) {
            $result = array(
                'success' => false,
                'status' => 'db-error',
                'source' => $source,
                'processed' => $processed,
                'sent' => $sent,
                'failed' => $failed,
                'replacedDuringSend' => $replaced_during_send,
                'remainingDue' => 0,
                'queue' => array(),
                'timeGmt' => gmdate('c'),
            );
            self::persist_last_worker_result($result);
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_worker((int) round((microtime(true) - $worker_started) * 1000), $result);
            }
            return $result;
        }

        // metisbot-ai#12: a delivery went through, so the endpoint has recovered; jobs
        // that ran out of attempts on transient failures go back to the queue.
        $recovered_failed = $sent > 0 ? self::requeue_parked_transient_failures() : 0;
        if ($recovered_failed === false) {
            $recovered_failed = 0;
        }

        $status = self::get_status(10, true);
        if (isset($status['databaseHealthy']) && !$status['databaseHealthy']) {
            $result = array(
                'success' => false,
                'status' => 'db-error',
                'source' => $source,
                'processed' => $processed,
                'sent' => $sent,
                'failed' => $failed,
                'replacedDuringSend' => $replaced_during_send,
                'remainingDue' => 0,
                'queue' => $status,
                'timeGmt' => gmdate('c'),
            );
            self::persist_last_worker_result($result);
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_worker((int) round((microtime(true) - $worker_started) * 1000), $result);
            }
            return $result;
        }

        $result = array(
            'success' => true,
            'status' => $circuit_retry_after > 0 ? 'circuit-open' : ($throttle_retry_after > 0 ? 'rate-limited' : 'completed'),
            'source' => $source,
            'processed' => $processed,
            'sent' => $sent,
            'failed' => $failed,
            'replacedDuringSend' => $replaced_during_send,
            'remainingDue' => isset($status['due']) ? $status['due'] : 0,
            'queue' => $status,
            'timeGmt' => gmdate('c'),
        );
        if ($circuit_retry_after > 0) {
            $result['retryAfter'] = $circuit_retry_after;
        } elseif ($throttle_retry_after > 0) {
            $result['retryAfter'] = $throttle_retry_after;
        }
        if ($recovered_failed > 0) {
            $result['recoveredFailed'] = (int) $recovered_failed;
        }

        self::persist_last_worker_result($result);
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::record_worker((int) round((microtime(true) - $worker_started) * 1000), $result);
        }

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
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue recovery must inspect live locks.
        $recovered = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='pending', locked_until_gmt=NULL, updated_at_gmt=%s WHERE status='processing' AND locked_until_gmt IS NOT NULL AND locked_until_gmt < %s",
            $table,
            $now,
            $now
        ));
        if ($recovered === false || self::db_error_present()) {
            self::record_db_failure('claim-recovery');
            return false;
        }
        if ($recovered && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('recovered_processing', (int) $recovered);
        }

        self::clear_db_error();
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

        if ($rows === false || self::db_error_present() || !is_array($rows)) {
            self::record_db_failure('claim-read');
            return false;
        }
        if (empty($rows)) {
            return array();
        }

        $claimed = array();
        $max_attempts = self::get_int_option('webhook_max_attempts', 5, 1, 20);
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
            $row_id = isset($row['id']) && is_scalar($row['id']) ? absint($row['id']) : 0;
            $row_cursor = isset($row['event_cursor']) && is_scalar($row['event_cursor']) ? absint($row['event_cursor']) : 0;
            $row_attempts = isset($row['attempts']) && is_scalar($row['attempts']) ? absint($row['attempts']) : 0;
            $row_dedupe_key = isset($row['dedupe_key']) && is_scalar($row['dedupe_key']) ? trim((string) $row['dedupe_key']) : '';
            if (!$row_id || !$row_cursor) {
                continue;
            }
            // Bug hunt 2 (BH2-P10): every claim counts an attempt and every answer goes through mark_failed, which ends
            // the row at the last attempt. A pending row already at the limit therefore stopped the worker itself on each
            // try (PHP fatal error, time limit) and came back through the recovery above. It has the lowest cursor, so it
            // was claimed first on every run and the queue behind it never moved. It fails for good instead.
            if ($row_attempts >= $max_attempts) {
                $event = isset($row['event_name']) && is_scalar($row['event_name']) ? (string) $row['event_name'] : '';
                $object = isset($row['object_id']) && is_scalar($row['object_id']) ? absint($row['object_id']) : 0;
                if (!self::mark_failed($row_id, $row_cursor, $event, $object, $row_attempts, 'Sending this event stopped the worker on every attempt (PHP fatal error or time limit); it is not retried again.', null, false)) {
                    return false;
                }
                continue;
            }
            self::clear_db_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $updated = $wpdb->update(
                $table,
                array(
                    // Bug hunt 3: the claim only locks the row; run_worker counts the attempt right before sending it.
                    'status' => 'processing',
                    'locked_until_gmt' => $lock_until,
                    'updated_at_gmt' => $now,
                ),
                array(
                    'id' => $row_id,
                    'event_cursor' => $row_cursor,
                ),
                array('%s','%s','%s'),
                array('%d','%d')
            );

            if ($updated === false || self::db_error_present()) {
                self::record_db_failure('claim-write');
                return false;
            }
            if ($updated) {
                if ($row_dedupe_key === '') {
                    self::record_state_failure('claim-missing-dedupe-key');
                    self::quarantine_queue_cursor($row_id, $row_cursor, 'Webhook claim quarantined because durable sync-state ownership could not be identified.', $row_attempts, 'processing');
                    return false;
                }
                if (!self::update_sync_state_for_cursor($row_dedupe_key, $row_cursor, 'sending', '', $now)) {
                    self::quarantine_queue_cursor($row_id, $row_cursor, 'Webhook claim quarantined because sync-state ownership transition failed.', $row_attempts, 'processing');
                    return false;
                }
                $row['attempts'] = $row_attempts + 1;
                $claimed[] = $row;
            }
        }

        return $claimed;
    }

    /**
     * Bug hunt 3 (16 Dec 2026): records the attempt of a claimed row just before it is sent ($job['attempts'] is the
     * number of this attempt). Before, the claim counted an attempt for the whole batch, so the rows claimed with a row
     * that stopped the worker reached the attempt limit without ever being sent and BH2-P10 failed them for good.
     * Returns true when written (or the row is no longer this claim's, which send_job then reports), false on a
     * database error.
     */
    private static function count_send_attempt($job)
    {
        global $wpdb;
        $row_id = isset($job['id']) && is_scalar($job['id']) ? absint($job['id']) : 0;
        $row_cursor = isset($job['event_cursor']) && is_scalar($job['event_cursor']) ? absint($job['event_cursor']) : 0;
        $attempt = isset($job['attempts']) && is_scalar($job['attempts']) ? max(1, absint($job['attempts'])) : 1;
        if (!$row_id || !$row_cursor) {
            return true;
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue table; the attempt must be committed before the request.
        $updated = $wpdb->update(
            self::queue_table(),
            array('attempts' => $attempt),
            array('id' => $row_id, 'event_cursor' => $row_cursor, 'status' => 'processing'),
            array('%d'),
            array('%d', '%d', '%s')
        );
        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('attempt-write');
            return false;
        }
        return true;
    }

    private static function send_job($job)
    {
        if (!is_array($job)) {
            return false;
        }
        $queue_id = isset($job['id']) && is_scalar($job['id']) ? absint($job['id']) : 0;
        $cursor = isset($job['event_cursor']) && is_scalar($job['event_cursor']) ? absint($job['event_cursor']) : 0;
        $payload_json = isset($job['payload']) && is_scalar($job['payload']) ? (string) $job['payload'] : '';
        $event_name = isset($job['event_name']) && is_scalar($job['event_name']) ? self::sanitize_event_name($job['event_name']) : '';
        $object_id = isset($job['object_id']) && is_scalar($job['object_id']) ? absint($job['object_id']) : 0;
        $attempt = isset($job['attempts']) && is_scalar($job['attempts']) ? max(1, absint($job['attempts'])) : 1;
        $dedupe_key = isset($job['dedupe_key']) && is_scalar($job['dedupe_key']) ? trim((string) $job['dedupe_key']) : '';

        if (!$queue_id || !$cursor || $event_name === '' || $dedupe_key === '') {
            // A claimed job must retain authoritative queue identity and durable
            // sync-state ownership before any HTTP egress. If the row identity is
            // still addressable, quarantine it; malformed detached input is simply
            // rejected without misclassifying corruption as a database outage.
            if ($queue_id && $cursor) {
                $now = gmdate('Y-m-d H:i:s');
                $quarantined = self::quarantine_queue_cursor(
                    $queue_id,
                    $cursor,
                    'Webhook delivery was quarantined because authoritative queue metadata is invalid.',
                    $attempt,
                    'processing'
                );
                if (!$quarantined && self::db_error_present()) {
                    return 'db-error';
                }
                // When durable ownership is still identifiable, do not leave its
                // sync-state stranded in "sending" after quarantining the queue row.
                if ($quarantined && $dedupe_key !== '' && !self::update_sync_state_for_cursor($dedupe_key, $cursor, 'failed', 'Invalid queue metadata.', $now)) {
                    if (self::db_error_present()) {
                        return 'db-error';
                    }
                }
            }
            return false;
        }

        $payload = json_decode($payload_json, true);
        if (!is_array($payload)) {
            $marked = self::mark_failed($queue_id, $cursor, $event_name, $object_id, $attempt, 'Invalid JSON payload.', null, false);
            return $marked ? false : 'db-error';
        }
        // Bug hunt 2 (BH2-P13): decoding to arrays turns the stored "taxonomies":{} of a post without terms (every page)
        // into array(), which went out as "taxonomies":[]; MetisBot reads a map there. Send the object the mapper built.
        if (isset($payload['content']) && is_array($payload['content']) && array_key_exists('taxonomies', $payload['content']) && $payload['content']['taxonomies'] === array()) {
            $payload['content']['taxonomies'] = new stdClass();
        }

        // Queue row identity is authoritative. Persisted payloads can be stale or
        // corrupted after interrupted upgrades; never let them override the event
        // identity/cursor used for CAS and delivery evidence.
        $payload['event'] = $event_name;
        $payload['cursor'] = $cursor;
        // The signed body stays byte-identical across retries of the same cursor, so the
        // platform recognizes a retry after a lost answer as a duplicate. The attempt
        // number travels in a header instead.
        if (!isset($payload['sent_at_gmt']) || !is_scalar($payload['sent_at_gmt']) || (string) $payload['sent_at_gmt'] === '') {
            $payload['sent_at_gmt'] = gmdate('c');
        }
        $payload['queue'] = array(
            'id' => $queue_id,
            'cursor' => $cursor,
        );

        // 2.3.4 (gap 9): while MetisBot's rate limit window is closed, a claimed job waits without a request.
        $throttle_wait = self::throttle_wait_seconds();
        if ($throttle_wait > 0) {
            $deferred = self::defer_unsent_job($queue_id, $cursor, $event_name, $object_id, $attempt, 'MetisBot asked this site to slow down.', $throttle_wait, 'throttle');
            return $deferred ? 'throttled' : 'db-error';
        }

        $result = self::post_signed_webhook($payload, $attempt);
        if (empty($result['success']) && isset($result['status']) && (int) $result['status'] === 429) {
            // 2.3.4 (gap 9): HTTP 429 is backpressure, not a failed delivery. The job keeps its attempt and the whole
            // queue waits for Retry-After (60 s without one), so a large first sync drains at the plan's per-minute
            // rate instead of burning attempts and parking products as failed.
            $wait = isset($result['retryAfter']) && absint($result['retryAfter']) > 0 ? absint($result['retryAfter']) : 60;
            $wait = self::remember_throttle($wait);
            $deferred = self::defer_unsent_job($queue_id, $cursor, $event_name, $object_id, $attempt, 'MetisBot asked this site to slow down (HTTP 429).', $wait, 'throttle');
            return $deferred ? 'throttled' : 'db-error';
        }
        if (empty($result['success']) && !empty($result['circuitOpen'])) {
            // metisbot-ai#12: nothing was sent; the job waits for the circuit without using an attempt.
            $deferred = self::defer_unsent_job(
                $queue_id,
                $cursor,
                $event_name,
                $object_id,
                $attempt,
                isset($result['message']) ? $result['message'] : 'MetisBot platform requests are temporarily paused.',
                isset($result['retryAfter']) ? absint($result['retryAfter']) : 0
            );
            return $deferred ? 'deferred' : 'db-error';
        }
        if (empty($result['success'])) {
            $marked = self::mark_failed(
                $queue_id,
                $cursor,
                $event_name,
                $object_id,
                $attempt,
                isset($result['message']) ? $result['message'] : 'Webhook delivery failed.',
                isset($result['status']) ? $result['status'] : null,
                !isset($result['retryable']) || $result['retryable'],
                isset($result['retryAfter']) ? absint($result['retryAfter']) : 0
            );
            return $marked ? false : 'db-error';
        }

        $platform_drop_reason = isset($result['platformDropReason']) && is_scalar($result['platformDropReason']) ? sanitize_key((string) $result['platformDropReason']) : '';

        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');
        self::clear_db_error();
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

        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('send-commit');
            return 'db-error';
        }
        if (!$updated) {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivery succeeded but queue row was replaced by a newer cursor.', isset($result['status']) ? $result['status'] : null, $attempt, array());
            return 'replaced';
        }

        $state_status = $platform_drop_reason !== '' ? 'dropped' : 'synced';
        if ($dedupe_key !== '' && !self::update_sync_state_for_cursor($dedupe_key, $cursor, $state_status, $platform_drop_reason, $now)) {
            return 'db-error';
        }

        if ($platform_drop_reason === 'webhook_quota_exceeded') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the platform monthly webhook quota is exhausted.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'feature_not_in_plan') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the active platform plan does not allow this event.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'connector_policy_disabled') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because this event is disabled in the MetisBot connector panel.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } elseif ($platform_drop_reason === 'integration_disabled') {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'warning', 'Webhook was dropped because the integration is disabled on the platform.', isset($result['status']) ? $result['status'] : null, $attempt, array('platform_drop_reason' => $platform_drop_reason));
        } else {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivered successfully.', isset($result['status']) ? $result['status'] : null, $attempt, array());
        }
        if ($platform_drop_reason === '' && class_exists('MetisBot_AI_Connector')) {
            // metisbot-ai#16: an accepted delivery renews the plan leases, so sync does not hang on the health report.
            MetisBot_AI_Connector::record_platform_accepted();
        }
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('sent');
        }
        return 'sent';
    }

    private static function mark_failed($queue_id, $cursor, $event_name, $object_id, $attempt, $message, $http_status = null, $retryable = true, $retry_after = 0)
    {
        global $wpdb;
        $table = self::queue_table();
        $max_attempts = self::get_int_option('webhook_max_attempts', 5, 1, 20);
        $status = (!$retryable || $attempt >= $max_attempts) ? 'failed' : 'pending';
        $delay = $retry_after > 0 ? min(3600, max(15, absint($retry_after))) : min(3600, 60 * (int) pow(2, max(0, $attempt - 1)));
        $available = gmdate('Y-m-d H:i:s', time() + $delay);
        $now = gmdate('Y-m-d H:i:s');

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
        $updated = $wpdb->update(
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

        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('failure-commit');
            return false;
        }

        $failure_dedupe_key = self::find_dedupe_key($queue_id, $cursor);
        if ($failure_dedupe_key === false) {
            // A failed dedupe read is a genuine DB failure. Best-effort quarantine
            // prevents a retry from escaping if the write path itself is still live,
            // but the caller must still surface db-error.
            self::quarantine_queue_cursor($queue_id, $cursor, 'Webhook retry was quarantined because its durable dedupe key could not be read.', $attempt, $status);
            return false;
        }
        if ($failure_dedupe_key === '') {
            self::record_state_failure('failure-missing-dedupe-key');
            // Missing ownership is state corruption, not a database outage. A
            // retryable row must be terminally quarantined; a terminal row is
            // already fail-closed and only needs observable evidence.
            if ($status !== 'failed') {
                $quarantined = self::quarantine_queue_cursor($queue_id, $cursor, 'Webhook retry was quarantined because its durable sync-state owner is missing.', $attempt, $status);
                if (!$quarantined && self::db_error_present()) {
                    return false;
                }
                $status = 'failed';
            }
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'error', $message, $http_status, $attempt, array('next_delay_seconds' => null, 'status' => $status, 'retryable' => false, 'state_incoherent' => true));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('terminal_failed');
            }
            return true;
        }
        if (!self::update_sync_state_for_cursor($failure_dedupe_key, $cursor, $status === 'failed' ? 'failed' : 'queued', $message, $now)) {
            $sync_db_failed = self::db_error_present();
            // If the owner row is missing/stale, quarantine retryable work and
            // classify it as state incoherence. If the sync write itself failed,
            // preserve the DB-error signal even when quarantine succeeds.
            if ($status !== 'failed') {
                $quarantined = self::quarantine_queue_cursor($queue_id, $cursor, 'Webhook retry was quarantined because sync-state transition failed.', $attempt, $status);
                if (!$quarantined && self::db_error_present()) {
                    return false;
                }
                $status = 'failed';
            }
            if ($sync_db_failed) {
                return false;
            }
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'error', $message, $http_status, $attempt, array('next_delay_seconds' => null, 'status' => $status, 'retryable' => false, 'state_incoherent' => true));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('terminal_failed');
            }
            return true;
        }
        self::write_log($queue_id, $cursor, $event_name, $object_id, 'error', $message, $http_status, $attempt, array('next_delay_seconds' => $status === 'pending' ? $delay : null, 'status' => $status, 'retryable' => (bool) $retryable));
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment($status === 'failed' ? 'terminal_failed' : 'retry_scheduled');
        }
        if ($status === 'failed' && $retryable) {
            // Out of attempts on a transient failure (timeout, 5xx, 429): returned to the
            // queue by the worker once a delivery succeeds again (metisbot-ai#12).
            self::park_transient_failure($queue_id, $cursor);
        }
        return true;
    }

    /**
     * The platform circuit as the worker sees it: open (cooldown running: claim
     * nothing), probe (cooldown over: claim one job, the half-open probe) or closed.
     */
    private static function circuit_gate()
    {
        $gate = array('open' => false, 'probe' => false, 'retryAfter' => 0);
        if (!class_exists('MetisBot_AI_Circuit_Breaker')) {
            return $gate;
        }
        $state = MetisBot_AI_Circuit_Breaker::get_state();
        if (!is_array($state) || !isset($state['state']) || $state['state'] !== 'open') {
            return $gate;
        }
        $open_until = isset($state['openUntil']) && is_scalar($state['openUntil']) ? absint($state['openUntil']) : 0;
        if ($open_until > time()) {
            $gate['open'] = true;
            $gate['retryAfter'] = max(1, $open_until - time());
        } else {
            $gate['probe'] = true;
        }
        return $gate;
    }

    /**
     * A claimed job that the platform circuit held back (no request was sent) returns
     * to pending without using its attempt, due again when the circuit allows a probe
     * (metisbot-ai#12).
     */
    private static function defer_unsent_job($queue_id, $cursor, $event_name, $object_id, $attempt, $message, $retry_after = 0, $reason = 'circuit')
    {
        global $wpdb;
        $table = self::queue_table();
        $throttled = $reason === 'throttle';
        // A rate-limit window is at most a minute or so: wait exactly that long (at least 1 s), never the circuit's 15 s floor.
        $delay = $throttled ? min(900, max(1, absint($retry_after))) : min(900, max(15, absint($retry_after)));
        $now = gmdate('Y-m-d H:i:s');
        $attempts_before = max(0, absint($attempt) - 1);

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated queue writes must be committed immediately and cannot use stale cached state.
        $updated = $wpdb->update(
            $table,
            array(
                'status' => 'pending',
                'attempts' => $attempts_before,
                'available_at_gmt' => gmdate('Y-m-d H:i:s', time() + $delay),
                'locked_until_gmt' => null,
                'last_error' => self::safe_substr($message, 0, 2000),
                'updated_at_gmt' => $now,
            ),
            array('id' => absint($queue_id), 'event_cursor' => absint($cursor)),
            array('%s','%d','%s','%s','%s','%s'),
            array('%d','%d')
        );
        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('circuit-defer-commit');
            return false;
        }
        if (!$updated) {
            // A newer event replaced the row while it was claimed; that cursor owns the state now.
            return true;
        }
        $dedupe_key = self::find_dedupe_key($queue_id, $cursor);
        if ($dedupe_key === false) {
            return false;
        }
        if ($dedupe_key !== '' && !self::update_sync_state_for_cursor($dedupe_key, $cursor, 'queued', $message, $now)) {
            if (self::db_error_present()) {
                return false;
            }
        }
        if ($throttled) {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivery waits for the MetisBot rate limit; no attempt was used.', null, $attempts_before, array('next_delay_seconds' => $delay, 'status' => 'pending', 'rate_limited' => true));
        } else {
            self::write_log($queue_id, $cursor, $event_name, $object_id, 'info', 'Webhook delivery waits for the MetisBot platform circuit; no attempt was used.', null, $attempts_before, array('next_delay_seconds' => $delay, 'status' => 'pending', 'circuit_open' => true));
        }
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment($throttled ? 'throttle_deferred' : 'circuit_deferred');
        }
        return true;
    }

    /**
     * 2.3.4 (gap 9): seconds left in the rate-limit window MetisBot announced with its last HTTP 429 (0 = open).
     */
    private static function throttle_wait_seconds()
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return 0;
        }
        $until = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY, 0);
        $until = is_scalar($until) && is_numeric($until) ? absint($until) : 0;
        $now = time();
        // A corrupt or far-future value never blocks the queue for more than 15 minutes.
        return $until > $now ? min(900, $until - $now) : 0;
    }

    /**
     * Remembers the rate-limit window from an HTTP 429 (clamped to 1..900 s) and returns the wait in seconds.
     */
    private static function remember_throttle($seconds)
    {
        $seconds = min(900, max(1, absint($seconds)));
        if (class_exists('MetisBot_AI_Storage') && !MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY, time() + $seconds)) {
            // Without the shared window each claimed job still waits on its own row, so nothing is sent early twice.
            self::record_state_failure('throttle-persist');
        }
        return $seconds;
    }

    /**
     * Bug hunt 3 (16 Dec 2026): a new pairing opens the rate-limit window, as it resets the circuit. The window came from
     * the previous connection's answers; without this the first rows of the new pairing waited up to 900 s.
     * Returns false only when the state could not be written.
     */
    public static function clear_platform_throttle()
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return true;
        }
        if (self::throttle_wait_seconds() === 0) {
            return true;
        }
        return (bool) MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY, 0);
    }

    const PARKED_TRANSIENT_LIMIT = 500;
    const PARKED_TRANSIENT_MAX_RECOVERIES = 3;

    /** Remembers a job that failed for good on transient failures (bounded list). */
    private static function park_transient_failure($queue_id, $cursor)
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return false;
        }
        $parked = self::parked_transient_failures();
        $recoveries = 0;
        foreach ($parked as $index => $entry) {
            if ($entry['id'] === absint($queue_id)) {
                $recoveries = $entry['recoveries'];
                unset($parked[$index]);
            }
        }
        if ($recoveries >= self::PARKED_TRANSIENT_MAX_RECOVERIES) {
            // Recovered three times and failed again: it stays in the failed list for a manual retry.
            return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_TRANSIENT_PARKED_KEY, array_values($parked));
        }
        $parked[] = array('id' => absint($queue_id), 'cursor' => absint($cursor), 'recoveries' => $recoveries, 'pendingRecovery' => false);
        $parked = array_slice(array_values($parked), -self::PARKED_TRANSIENT_LIMIT);
        return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_TRANSIENT_PARKED_KEY, $parked);
    }

    private static function parked_transient_failures()
    {
        $raw = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::WEBHOOK_TRANSIENT_PARKED_KEY, array()) : array();
        $result = array();
        foreach (is_array($raw) ? $raw : array() as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = isset($entry['id']) && is_scalar($entry['id']) ? absint($entry['id']) : 0;
            $cursor = isset($entry['cursor']) && is_scalar($entry['cursor']) ? absint($entry['cursor']) : 0;
            if (!$id || !$cursor) {
                continue;
            }
            $recoveries = isset($entry['recoveries']) && is_scalar($entry['recoveries']) ? min(self::PARKED_TRANSIENT_MAX_RECOVERIES, absint($entry['recoveries'])) : 0;
            $result[] = array('id' => $id, 'cursor' => $cursor, 'recoveries' => $recoveries, 'pendingRecovery' => !empty($entry['pendingRecovery']));
        }
        return array_slice($result, -self::PARKED_TRANSIENT_LIMIT);
    }

    /**
     * Returns the parked jobs (failed for good on transient failures) to the queue with
     * a fresh attempt budget. Only rows still failed with the same cursor are touched:
     * a newer event or a manual retry already owns any other row. Returns the number
     * requeued, or false on a database failure.
     */
    private static function requeue_parked_transient_failures()
    {
        $parked = self::parked_transient_failures();
        if (empty($parked)) {
            return 0;
        }
        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');
        $requeued = 0;
        $kept = array();
        foreach ($parked as $entry) {
            self::clear_db_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $updated = $wpdb->update(
                $table,
                array('status' => 'pending', 'attempts' => 0, 'available_at_gmt' => $now, 'locked_until_gmt' => null, 'updated_at_gmt' => $now),
                array('id' => $entry['id'], 'event_cursor' => $entry['cursor'], 'status' => 'failed'),
                array('%s','%d','%s','%s','%s'),
                array('%d','%d','%s')
            );
            if ($updated === false || self::db_error_present()) {
                self::record_db_failure('transient-recovery-queue-update');
                return false;
            }
            if ((int) $updated < 1) {
                // Already returned to the queue earlier and not settled yet: keep its
                // recovery count so a job that keeps failing ends in the failed list.
                if ($entry['pendingRecovery']) {
                    self::clear_db_error();
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live queue state decides whether the recovery is still running.
                    $row_status = $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id=%d AND event_cursor=%d LIMIT 1', $table, $entry['id'], $entry['cursor']));
                    if (self::db_error_present()) {
                        self::record_db_failure('transient-recovery-read');
                        return false;
                    }
                    if (in_array($row_status, array('pending', 'processing'), true)) {
                        $kept[] = $entry;
                    }
                }
                continue;
            }
            $dedupe_key = self::find_dedupe_key($entry['id'], $entry['cursor']);
            if ($dedupe_key === false) {
                return false;
            }
            if ($dedupe_key !== '' && !self::update_sync_state_for_cursor($dedupe_key, $entry['cursor'], 'queued', '', $now)) {
                self::quarantine_queue_cursor($entry['id'], $entry['cursor'], 'Automatic retry aborted because sync-state transition failed.', 0, 'pending');
                return false;
            }
            // Remembered with one more recovery, in case it fails for good again.
            $kept[] = array('id' => $entry['id'], 'cursor' => $entry['cursor'], 'recoveries' => $entry['recoveries'] + 1, 'pendingRecovery' => true);
            $requeued++;
        }
        // Only jobs still being recovered stay remembered (their recovery count); everything else is settled.
        if (!MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_TRANSIENT_PARKED_KEY, $kept)) {
            return false;
        }
        if ($requeued > 0) {
            self::write_log(null, null, 'auto-retry-transient', null, 'info', 'Webhooks that failed while MetisBot was unreachable were returned to the delivery queue.', null, 0, array('count' => $requeued));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('auto_retries', $requeued);
            }
        }
        return $requeued;
    }

    private static function post_signed_webhook($payload, $attempt = 0)
    {
        $options = self::get_options();
        $url = isset($options['webhook_url']) && is_scalar($options['webhook_url']) ? trim((string) $options['webhook_url']) : '';
        $token = isset($options['integration_token']) && is_scalar($options['integration_token']) ? trim((string) $options['integration_token']) : '';
        $integration_id = isset($options['integration_account_id']) && class_exists('MetisBot_AI_Connector') ? MetisBot_AI_Connector::normalize_integration_id($options['integration_account_id']) : '';

        if ($url === '' || $token === '' || $integration_id === '') {
            return array('success' => false, 'message' => 'Webhook URL, token or integration id is missing. Pair the site again.', 'retryable' => false);
        }

        $body = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$body) {
            return array('success' => false, 'message' => 'JSON encoding failed.', 'retryable' => false);
        }

        $response = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::post($url, array(
            'timeout'     => self::get_int_option('webhook_http_timeout_seconds', 8, 1, 30),
            'redirection' => 2,
            'blocking'    => true,
            'headers'     => array_merge(array(
                'Content-Type'               => 'application/json; charset=utf-8',
                'X-MetisBot-Site'            => MetisBot_AI_Languages::site_home_url(),
                'X-MetisBot-Plugin'          => defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : 'unknown',
                'X-MetisBot-Webhook-Cursor'  => isset($payload['cursor']) ? (string) $payload['cursor'] : '',
                'X-MetisBot-Integration-Id'  => $integration_id,
                'X-MetisBot-Attempt'         => (string) max(1, absint($attempt)),
            ), MetisBot_AI_Platform::signed_headers($url, $body, $token, $integration_id)),
            'body'        => $body,
        ), true) : new WP_Error('metisbot_platform_unavailable', 'MetisBot platform transport is unavailable.');
        if (class_exists('MetisBot_AI_Platform')) {
            MetisBot_AI_Platform::note_protocol($response);
        }

        if (is_wp_error($response)) {
            $meta = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::failure_meta($response) : array('retryable' => true, 'retryAfter' => 0);
            return array(
                'success' => false,
                'message' => $response->get_error_message(),
                'retryable' => !empty($meta['retryable']),
                'retryAfter' => isset($meta['retryAfter']) ? absint($meta['retryAfter']) : 0,
                // No request left this site: the platform circuit held it.
                'circuitOpen' => $response->get_error_code() === 'metisbot_circuit_open',
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $drop_reason = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::drop_reason($response) : '';
            if ($drop_reason !== '') {
                return array(
                    'success' => true,
                    'status' => $code,
                    'platformDropReason' => $drop_reason,
                    'message' => 'Webhook was intentionally dropped by the platform.',
                );
            }
            $meta = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::failure_meta($response) : array('retryable' => true, 'authFailure' => false);
            return array(
                'success' => false,
                'status' => $code,
                'message' => !empty($meta['authFailure']) ? 'MetisBot authentication was rejected (HTTP ' . $code . ').' : 'Webhook endpoint returned HTTP ' . $code . '.',
                'retryable' => !empty($meta['retryable']),
                'authFailure' => !empty($meta['authFailure']),
                'retryAfter' => isset($meta['retryAfter']) ? absint($meta['retryAfter']) : 0,
            );
        }

        return array('success' => true, 'status' => $code);
    }

    private static function persist_runtime_state_verified($name, $value)
    {
        return class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::set_state($name, $value);
    }

    public static function kick_self_runner($reason = 'event', $force = false)
    {
        if (self::maybe_install() === false) {
            return array('success' => false, 'status' => 'schema-unavailable');
        }
        $options = self::get_options();
        if (isset($options['self_runner_enabled']) && $options['self_runner_enabled'] !== '1') {
            return array('success' => true, 'status' => 'disabled');
        }

        $token = isset($options['integration_token']) && is_scalar($options['integration_token']) ? trim((string) $options['integration_token']) : '';
        if ($token === '') {
            return array('success' => false, 'status' => 'missing-token');
        }

        $min_interval = self::get_int_option('self_runner_min_interval_seconds', 3, 0, 60);
        $last = class_exists('MetisBot_AI_Storage') ? absint(MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY, 0)) : 0;
        if (!$force && $min_interval > 0 && $last > 0 && (time() - $last) < $min_interval) {
            return array('success' => true, 'status' => 'throttled');
        }

        $kick_at = time();
        if (!self::persist_runtime_state_verified(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY, $kick_at)) {
            self::record_db_failure('self-runner-throttle-persist');
            return array('success' => false, 'status' => 'db-error');
        }

        $safe_reason = is_scalar($reason) ? self::safe_substr(sanitize_key((string) $reason), 0, 64) : '';
        if ($safe_reason === '') {
            $safe_reason = 'event';
        }
        $url = add_query_arg(
            array(
                'source' => $safe_reason,
            ),
            rest_url(self::WORKER_REST_ROUTE)
        );

        // Bug hunt 2 (BH2-P2): the kick goes to the site's public URL (through a CDN or proxy, on an http:// site in
        // clear text), so it carries the derived outbound key, which rest_token_permission_check accepts, never the
        // paired token itself (whoever holds that can sign requests to MetisBot as this site). Security Q6 (16 Dec
        // 2026): there is no fallback to the token; without an outbound key the kick is not sent (the cron runner
        // still drains the queue).
        $runner_key = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::outbound_key($token) : '';
        if ($runner_key === '') {
            return array('success' => false, 'status' => 'missing-runner-key');
        }

        $response = wp_remote_post($url, array(
            'timeout'     => 1,
            'redirection' => 0,
            'blocking'    => false,
            'sslverify'   => (bool) apply_filters('metisbot_ai_self_runner_sslverify', true),
            'headers'     => array(
                'Accept' => 'application/json',
                'X-MetisBot-Key' => $runner_key,
                'X-MetisBot-Self-Runner' => '1',
            ),
        ));

        if (is_wp_error($response)) {
            self::write_log(null, null, 'self-runner', null, 'error', 'Self-runner kick failed.', null, null, array('error' => $response->get_error_message()));
            return array('success' => false, 'status' => 'failed', 'message' => $response->get_error_message());
        }

        self::write_log(null, null, 'self-runner', null, 'debug', 'Self-runner kick dispatched.', null, null, array('reason' => $safe_reason));
        return array('success' => true, 'status' => 'dispatched');
    }

    public static function cleanup_old_logs()
    {
        if (self::maybe_install() === false) {
            return array('success' => false, 'status' => 'schema-unavailable', 'deletedLogs' => 0, 'deletedQueue' => 0, 'retentionDays' => self::get_int_option('webhook_log_retention_days', 30, 1, 365));
        }
        global $wpdb;
        $logs = self::log_table();
        $queue = self::queue_table();
        $days = self::get_int_option('webhook_log_retention_days', 30, 1, 365);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
        $limit = self::get_int_option('webhook_cleanup_batch_size', 1000, 100, 5000);

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched deletion from the plugin-owned log table must affect current rows immediately.
        $deleted_logs = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at_gmt < %s LIMIT %d', $logs, $cutoff, $limit));
        if ($deleted_logs === false || self::db_error_present()) {
            self::record_db_failure('cleanup-logs');
            return array('success' => false, 'status' => 'db-error', 'deletedLogs' => 0, 'deletedQueue' => 0, 'retentionDays' => $days);
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched deletion from the plugin-owned queue table must affect current rows immediately.
        $deleted_queue = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE status = 'sent' AND updated_at_gmt < %s LIMIT %d", $queue, $cutoff, $limit));
        if ($deleted_queue === false || self::db_error_present()) {
            self::record_db_failure('cleanup-queue');
            return array('success' => false, 'status' => 'db-error', 'deletedLogs' => absint($deleted_logs), 'deletedQueue' => 0, 'retentionDays' => $days);
        }

        self::write_log(null, null, 'maintenance.cleanup', null, 'info', 'Webhook log cleanup completed.', null, null, array('retention_days' => $days, 'deleted_logs' => absint($deleted_logs), 'deleted_queue' => absint($deleted_queue)));

        return array('success' => true, 'status' => 'completed', 'deletedLogs' => absint($deleted_logs), 'deletedQueue' => absint($deleted_queue), 'retentionDays' => $days);
    }

    public static function get_status($item_limit = 50, $compact = false)
    {
        self::$database_operation_failed = false;
        $item_limit = is_scalar($item_limit) ? max(1, min(50, absint($item_limit))) : 50;
        $compact = is_scalar($compact) ? (bool) $compact : false;
        if (self::maybe_install() === false) {
            return array(
                'enabled' => isset(self::get_options()['webhook_enabled']) && self::get_options()['webhook_enabled'] === '1',
                'latestCursor' => 0,
                'due' => 0,
                'byStatus' => array(),
                'oldestPendingGmt' => '',
                'lastSentGmt' => '',
                'lastFailedGmt' => '',
                'syncByStatus' => array(),
                'queuedItems' => array(),
                'unsyncedItems' => array(),
                'databaseHealthy' => false,
                'databaseStatus' => 'schema-unavailable',
                'workerHookNextGmt' => self::next_scheduled_gmt(self::WORKER_HOOK),
                'cleanupHookNextGmt' => self::next_scheduled_gmt(self::CLEANUP_HOOK),
                'lastSelfRunnerKickGmt' => self::state_time_gmt(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY),
                'lastWorkerResult' => self::compact_worker_result(MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY, array())),
            );
        }
        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Status must reflect the current queue.
        $counts = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table), ARRAY_A);
        if ($counts === false || self::db_error_present() || !is_array($counts)) {
            self::record_db_failure('status-queue-counts');
            $counts = array();
        }
        $by_status = array();
        foreach ($counts as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = isset($row['status']) && is_scalar($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count = isset($row['c']) && is_scalar($row['c']) ? absint($row['c']) : 0;
            if ($status !== '') {
                $by_status[$status] = $count;
            }
        }

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Status must reflect the current queue.
        $due_raw = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'pending' AND available_at_gmt <= %s", $table, $now));
        if (self::db_error_present() || !is_scalar($due_raw)) {
            self::record_db_failure('status-due-count');
            $due_raw = 0;
        }
        $due = absint($due_raw);

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $oldest_pending_raw = $wpdb->get_var($wpdb->prepare("SELECT MIN(created_at_gmt) FROM %i WHERE status='pending'", $table));
        if (self::db_error_present()) {
            self::record_db_failure('status-oldest-pending');
            $oldest_pending_raw = null;
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $last_sent_raw = $wpdb->get_var($wpdb->prepare("SELECT MAX(sent_at_gmt) FROM %i WHERE status='sent'", $table));
        if (self::db_error_present()) {
            self::record_db_failure('status-last-sent');
            $last_sent_raw = null;
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $last_failed_raw = $wpdb->get_var($wpdb->prepare("SELECT MAX(updated_at_gmt) FROM %i WHERE status='failed'", $table));
        if (self::db_error_present()) {
            self::record_db_failure('status-last-failed');
            $last_failed_raw = null;
        }
        $oldest_pending = is_scalar($oldest_pending_raw) ? (string) $oldest_pending_raw : '';
        $last_sent = is_scalar($last_sent_raw) ? (string) $last_sent_raw : '';
        $last_failed = is_scalar($last_failed_raw) ? (string) $last_failed_raw : '';
        $latest_cursor_raw = MetisBot_AI_Storage::counter_get(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY, 0);
        $latest_cursor = is_scalar($latest_cursor_raw) ? absint($latest_cursor_raw) : 0;
        $last_result = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY, array());

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $state_counts_raw = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS c FROM %i GROUP BY status', self::sync_table()), ARRAY_A);
        if ($state_counts_raw === false || self::db_error_present() || !is_array($state_counts_raw)) {
            self::record_db_failure('status-sync-counts');
            $state_counts_raw = array();
        }
        $state_counts = array();
        foreach ($state_counts_raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = isset($row['status']) && is_scalar($row['status']) ? sanitize_key((string) $row['status']) : '';
            $count = isset($row['c']) && is_scalar($row['c']) ? absint($row['c']) : 0;
            if ($status !== '') {
                $state_counts[$status] = $count;
            }
        }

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
            'oldestPendingGmt' => $oldest_pending,
            'lastSentGmt' => $last_sent,
            'lastFailedGmt' => $last_failed,
            'syncByStatus' => $state_counts,
            'queuedItems' => $queued_items,
            'unsyncedItems' => $unsynced_items,
            'databaseHealthy' => !self::$database_operation_failed,
            'databaseStatus' => self::$database_operation_failed ? 'db-error' : 'ok',
            'workerHookNextGmt' => self::next_scheduled_gmt(self::WORKER_HOOK),
            'cleanupHookNextGmt' => self::next_scheduled_gmt(self::CLEANUP_HOOK),
            'lastSelfRunnerKickGmt' => self::state_time_gmt(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY),
            'lastWorkerResult' => self::compact_worker_result($last_result),
        );
    }

    public static function retry_failed_item($queue_id)
    {
        if (self::maybe_install() === false) { return false; }
        global $wpdb;
        if (!is_scalar($queue_id)) {
            return false;
        }
        $queue_id = absint($queue_id);
        if (!$queue_id) {
            return false;
        }

        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,event_cursor,dedupe_key,event_name,object_id,attempts,last_error FROM %i WHERE id=%d AND status='failed' LIMIT 1", $table, $queue_id), ARRAY_A);
        if (self::db_error_present()) {
            self::record_db_failure('manual-retry-read');
            return false;
        }
        if (!is_array($row)) {
            return false;
        }

        $row_cursor = isset($row['event_cursor']) && is_scalar($row['event_cursor']) ? absint($row['event_cursor']) : 0;
        $row_dedupe_key = isset($row['dedupe_key']) && is_scalar($row['dedupe_key']) ? trim((string) $row['dedupe_key']) : '';
        $row_event_name = isset($row['event_name']) && is_scalar($row['event_name']) ? self::sanitize_event_name($row['event_name']) : '';
        $row_object_id = isset($row['object_id']) && is_scalar($row['object_id']) ? absint($row['object_id']) : 0;
        $row_attempts = isset($row['attempts']) && is_scalar($row['attempts']) ? absint($row['attempts']) : 0;
        if (!$row_cursor) {
            return false;
        }

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $updated = $wpdb->update(
            $table,
            array('status' => 'pending', 'attempts' => 0, 'available_at_gmt' => $now, 'locked_until_gmt' => null, 'last_error' => null, 'updated_at_gmt' => $now),
            array('id' => $queue_id, 'event_cursor' => $row_cursor, 'status' => 'failed'),
            array('%s','%d','%s','%s','%s','%s'),
            array('%d','%d','%s')
        );
        if ($updated === false || self::db_error_present()) {
            self::record_db_failure('manual-retry-queue-update');
            return false;
        }
        if ((int) $updated < 1) {
            return false;
        }

        if ($row_dedupe_key !== '' && !self::update_sync_state_for_cursor($row_dedupe_key, $row_cursor, 'queued', '', $now)) {
            self::quarantine_queue_cursor($queue_id, $row_cursor, 'Manual retry aborted because sync-state transition failed.', $row_attempts, 'pending');
            return false;
        }
        self::write_log($queue_id, $row_cursor, $row_event_name, $row_object_id, 'info', 'Failed webhook was manually returned to the delivery queue.', null, 0, array('previous_attempts' => $row_attempts, 'manual_retry' => true));
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('manual_retries');
        }
        self::kick_self_runner('manual-retry', true);
        return true;
    }

    public static function retry_all_failed()
    {
        if (self::maybe_install() === false) { return 0; }
        global $wpdb;
        $table = self::queue_table();
        $now = gmdate('Y-m-d H:i:s');

        $limit = self::get_int_option('webhook_cleanup_batch_size', 1000, 100, 5000);
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $failed_rows = $wpdb->get_results($wpdb->prepare("SELECT id,event_cursor,dedupe_key,event_name,object_id,attempts FROM %i WHERE status='failed' ORDER BY event_cursor ASC LIMIT %d", $table, $limit), ARRAY_A);
        if ($failed_rows === false || self::db_error_present() || !is_array($failed_rows)) {
            self::record_db_failure('manual-retry-all-read');
            return false;
        }
        if (empty($failed_rows)) {
            return 0;
        }

        $retried = 0;
        foreach ($failed_rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row_id = isset($row['id']) && is_scalar($row['id']) ? absint($row['id']) : 0;
            $row_cursor = isset($row['event_cursor']) && is_scalar($row['event_cursor']) ? absint($row['event_cursor']) : 0;
            $row_attempts = isset($row['attempts']) && is_scalar($row['attempts']) ? absint($row['attempts']) : 0;
            if (!$row_id || !$row_cursor) {
                continue;
            }
            self::clear_db_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $updated = $wpdb->update(
                $table,
                array('status' => 'pending', 'attempts' => 0, 'available_at_gmt' => $now, 'locked_until_gmt' => null, 'last_error' => null, 'updated_at_gmt' => $now),
                array('id' => $row_id, 'event_cursor' => $row_cursor, 'status' => 'failed'),
                array('%s','%d','%s','%s','%s','%s'),
                array('%d','%d','%s')
            );
            if ($updated === false || self::db_error_present()) {
                self::record_db_failure('manual-retry-all-queue-update');
                return false;
            }
            if ((int) $updated < 1) {
                continue;
            }
            $row_dedupe_key = isset($row['dedupe_key']) && is_scalar($row['dedupe_key']) ? trim((string) $row['dedupe_key']) : '';
            if ($row_dedupe_key !== '' && !self::update_sync_state_for_cursor($row_dedupe_key, $row_cursor, 'queued', '', $now)) {
                self::quarantine_queue_cursor($row_id, $row_cursor, 'Bulk retry aborted because sync-state transition failed.', $row_attempts, 'pending');
                return false;
            }
            $retried++;
        }

        if ($retried > 0) {
            self::write_log(null, null, 'manual-retry-all', null, 'info', 'Failed webhooks were manually returned to the delivery queue.', null, 0, array('count' => $retried, 'manual_retry' => true));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('manual_retries', $retried);
            }
            self::kick_self_runner('manual-retry-all', true);
        }
        return $retried;
    }


    public static function get_queue_items($limit = 50, $status = '')
    {
        if (self::maybe_install() === false) { return array(); }
        global $wpdb;
        $limit = is_scalar($limit) ? max(1, min(200, absint($limit))) : 50;
        $status = is_scalar($status) ? (string) $status : '';
        self::clear_db_error();
        if ($status === 'active') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i WHERE status IN ('pending','processing','failed') ORDER BY updated_at_gmt DESC LIMIT %d", self::queue_table(), $limit), ARRAY_A);
        } elseif ($status !== '') {
            $status = sanitize_key($status);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i WHERE status = %s ORDER BY updated_at_gmt DESC LIMIT %d', self::queue_table(), $status, $limit), ARRAY_A);
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,event_cursor,dedupe_key,event_name,object_type,object_id,status,attempts,available_at_gmt,last_error,created_at_gmt,updated_at_gmt,sent_at_gmt FROM %i ORDER BY updated_at_gmt DESC LIMIT %d', self::queue_table(), $limit), ARRAY_A);
        }
        if ($rows === false || self::db_error_present() || !is_array($rows)) {
            self::record_db_failure('queue-list-read');
            $rows = array();
        }
        $safe_rows = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $safe_rows[] = array(
                'id' => isset($row['id']) && is_scalar($row['id']) ? absint($row['id']) : 0,
                'event_cursor' => isset($row['event_cursor']) && is_scalar($row['event_cursor']) ? absint($row['event_cursor']) : 0,
                'dedupe_key' => isset($row['dedupe_key']) && is_scalar($row['dedupe_key']) ? trim((string) $row['dedupe_key']) : '',
                'event_name' => isset($row['event_name']) && is_scalar($row['event_name']) ? self::sanitize_event_name($row['event_name']) : '',
                'object_type' => isset($row['object_type']) && is_scalar($row['object_type']) ? sanitize_key((string) $row['object_type']) : '',
                'object_id' => isset($row['object_id']) && is_scalar($row['object_id']) ? absint($row['object_id']) : 0,
                'status' => isset($row['status']) && is_scalar($row['status']) ? sanitize_key((string) $row['status']) : '',
                'attempts' => isset($row['attempts']) && is_scalar($row['attempts']) ? absint($row['attempts']) : 0,
                'available_at_gmt' => isset($row['available_at_gmt']) && is_scalar($row['available_at_gmt']) ? (string) $row['available_at_gmt'] : '',
                'last_error' => isset($row['last_error']) && is_scalar($row['last_error']) ? self::safe_substr((string) $row['last_error'], 0, 2000) : '',
                'created_at_gmt' => isset($row['created_at_gmt']) && is_scalar($row['created_at_gmt']) ? (string) $row['created_at_gmt'] : '',
                'updated_at_gmt' => isset($row['updated_at_gmt']) && is_scalar($row['updated_at_gmt']) ? (string) $row['updated_at_gmt'] : '',
                'sent_at_gmt' => isset($row['sent_at_gmt']) && is_scalar($row['sent_at_gmt']) ? (string) $row['sent_at_gmt'] : '',
            );
        }
        return $safe_rows;
    }

    private static function compact_status_items($items)
    {
        $result = array();
        foreach ((array) $items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $result[] = array(
                'object_key' => isset($item['object_key']) && is_scalar($item['object_key']) ? (string) $item['object_key'] : '',
                'dedupe_key' => isset($item['dedupe_key']) && is_scalar($item['dedupe_key']) ? (string) $item['dedupe_key'] : '',
                'object_type' => isset($item['object_type']) && is_scalar($item['object_type']) ? (string) $item['object_type'] : '',
                'object_id' => isset($item['object_id']) && is_scalar($item['object_id']) ? absint($item['object_id']) : 0,
                'event_name' => isset($item['event_name']) && is_scalar($item['event_name']) ? (string) $item['event_name'] : '',
                'last_event_name' => isset($item['last_event_name']) && is_scalar($item['last_event_name']) ? (string) $item['last_event_name'] : '',
                'status' => isset($item['status']) && is_scalar($item['status']) ? (string) $item['status'] : '',
                'event_cursor' => isset($item['event_cursor']) && is_scalar($item['event_cursor']) ? absint($item['event_cursor']) : 0,
                'last_cursor' => isset($item['last_cursor']) && is_scalar($item['last_cursor']) ? absint($item['last_cursor']) : 0,
                'updated_at_gmt' => isset($item['updated_at_gmt']) && is_scalar($item['updated_at_gmt']) ? (string) $item['updated_at_gmt'] : '',
                'last_error' => isset($item['last_error']) && is_scalar($item['last_error']) ? self::safe_substr((string) $item['last_error'], 0, 300) : '',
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
        if (self::maybe_install() === false) { return array(); }
        global $wpdb;
        $limit = is_scalar($limit) ? max(1, min(200, absint($limit))) : 50;
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT object_key,object_type,object_id,subtype,last_cursor,last_event_name,status,last_checksum,queued_at_gmt,sent_at_gmt,failed_at_gmt,updated_at_gmt,last_error FROM %i WHERE status <> 'synced' ORDER BY updated_at_gmt DESC LIMIT %d", self::sync_table(), $limit), ARRAY_A);
        if ($rows === false || self::db_error_present() || !is_array($rows)) {
            self::record_db_failure('unsynced-list-read');
            $rows = array();
        }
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
                    self::clear_db_error();
                    // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL template uses plugin/core table names from $wpdb and only %s/%d placeholders; every value is bound by $wpdb->prepare().
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
                    $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                    // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                    if ($never === false || self::db_error_present() || !is_array($never)) {
                        self::record_db_failure('unsynced-content-never-read');
                        $never = array();
                    }
                    $rows = array_merge($rows, $never);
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
                        if ($taxonomy === 'product_cat' || $taxonomy === 'product_tag' || $taxonomy === 'product_brand' || strpos($taxonomy, 'pa_') === 0) {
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
                    self::clear_db_error();
                    // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL template uses plugin/core table names from $wpdb and only %s/%d placeholders; every value is bound by $wpdb->prepare().
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
                    $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                    // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                    if ($never === false || self::db_error_present() || !is_array($never)) {
                        self::record_db_failure('unsynced-taxonomy-never-read');
                        $never = array();
                    }
                    $rows = array_merge($rows, $never);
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
                self::clear_db_error();
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL template uses plugin/core table names from $wpdb and only %s/%d placeholders; every value is bound by $wpdb->prepare().
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
                $never = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                if ($never === false || self::db_error_present() || !is_array($never)) {
                    self::record_db_failure('unsynced-product-never-read');
                    $never = array();
                }
                $rows = array_merge($rows, $never);
            }
        }
        $safe_rows = array();
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $safe_rows[] = array(
                'object_key' => isset($row['object_key']) && is_scalar($row['object_key']) ? (string) $row['object_key'] : '',
                'object_type' => isset($row['object_type']) && is_scalar($row['object_type']) ? sanitize_key((string) $row['object_type']) : '',
                'object_id' => isset($row['object_id']) && is_scalar($row['object_id']) ? absint($row['object_id']) : 0,
                'subtype' => isset($row['subtype']) && is_scalar($row['subtype']) ? sanitize_key((string) $row['subtype']) : '',
                'last_cursor' => isset($row['last_cursor']) && is_scalar($row['last_cursor']) ? absint($row['last_cursor']) : 0,
                'last_event_name' => isset($row['last_event_name']) && is_scalar($row['last_event_name']) ? self::sanitize_event_name($row['last_event_name']) : '',
                'status' => isset($row['status']) && is_scalar($row['status']) ? sanitize_key((string) $row['status']) : '',
                'last_checksum' => isset($row['last_checksum']) && is_scalar($row['last_checksum']) ? self::safe_substr((string) $row['last_checksum'], 0, 128) : '',
                'queued_at_gmt' => isset($row['queued_at_gmt']) && is_scalar($row['queued_at_gmt']) ? (string) $row['queued_at_gmt'] : '',
                'sent_at_gmt' => isset($row['sent_at_gmt']) && is_scalar($row['sent_at_gmt']) ? (string) $row['sent_at_gmt'] : '',
                'failed_at_gmt' => isset($row['failed_at_gmt']) && is_scalar($row['failed_at_gmt']) ? (string) $row['failed_at_gmt'] : '',
                'updated_at_gmt' => isset($row['updated_at_gmt']) && is_scalar($row['updated_at_gmt']) ? (string) $row['updated_at_gmt'] : '',
                'last_error' => isset($row['last_error']) && is_scalar($row['last_error']) ? self::safe_substr((string) $row['last_error'], 0, 2000) : '',
            );
        }
        return $safe_rows;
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
        $sql = "INSERT INTO {$table} (object_key,object_type,object_id,subtype,last_cursor,last_event_name,status,last_checksum,queued_at_gmt,sent_at_gmt,failed_at_gmt,updated_at_gmt,last_error) VALUES (%s,%s,%d,%s,%d,%s,%s,%s,NULLIF(%s,''),NULLIF(%s,''),NULLIF(%s,''),%s,%s) ON DUPLICATE KEY UPDATE object_type=VALUES(object_type),object_id=VALUES(object_id),subtype=VALUES(subtype),last_cursor=VALUES(last_cursor),last_event_name=VALUES(last_event_name),status=VALUES(status),last_checksum=VALUES(last_checksum),queued_at_gmt=VALUES(queued_at_gmt),sent_at_gmt=VALUES(sent_at_gmt),failed_at_gmt=VALUES(failed_at_gmt),updated_at_gmt=VALUES(updated_at_gmt),last_error=VALUES(last_error)";
        self::clear_db_error();
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL template uses plugin/core table names from $wpdb and only %s/%d placeholders; every value is bound by $wpdb->prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $result = $wpdb->query($wpdb->prepare($sql, $object_key, $object_type, absint($object_id), $subtype, absint($cursor), self::sanitize_event_name($event_name), $status, $checksum, $queued, $sent, $failed, $now, $error));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ($result === false || self::db_error_present()) {
            self::record_db_failure('sync-upsert');
            return false;
        }
        return true;
    }

    private static function update_sync_state_for_cursor($object_key, $cursor, $status, $error = '', $now = '')
    {
        if (!$object_key) { return true; }
        global $wpdb;
        $now = $now ?: gmdate('Y-m-d H:i:s');
        $data = array('status' => $status, 'updated_at_gmt' => $now, 'last_error' => $error !== '' ? self::safe_substr($error,0,2000) : null);
        if ($status === 'synced') { $data['sent_at_gmt'] = $now; $data['failed_at_gmt'] = null; }
        if (in_array($status, array('failed','dropped'), true)) { $data['failed_at_gmt'] = $now; }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $result = $wpdb->update(self::sync_table(), $data, array('object_key' => $object_key, 'last_cursor' => absint($cursor)));
        if ($result === false || self::db_error_present()) {
            self::record_db_failure('sync-update');
            return false;
        }
        if ((int) $result < 1) {
            // A zero-row transition means the durable owner row is missing or its
            // cursor no longer matches. Treat that as state incoherence, never as
            // a successful transition that may proceed to network egress.
            self::record_state_failure('sync-update-missing-or-stale');
            return false;
        }
        return true;
    }

    private static function find_dedupe_key($queue_id, $cursor)
    {
        global $wpdb;
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue/sync table; queue state must be read and written live, never from the object cache.
        $value = $wpdb->get_var($wpdb->prepare('SELECT dedupe_key FROM %i WHERE id=%d AND event_cursor=%d LIMIT 1', self::queue_table(), absint($queue_id), absint($cursor)));
        if (self::db_error_present()) {
            self::record_db_failure('dedupe-read');
            return false;
        }
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function policy_enabled($options, $key)
    {
        $allowed = array(
            'master_enabled', 'wordpress_content_enabled', 'wordpress_taxonomies_enabled', 'woocommerce_products_enabled',
            'product_created_enabled', 'product_updated_enabled', 'product_deleted_enabled', 'price_changed_enabled',
            'stock_changed_enabled', 'product_url_changed_enabled', 'variation_changed_enabled', 'taxonomy_changed_enabled',
            'related_changed_enabled', 'contact_orders_enabled', 'recognize_logged_in_users_enabled'
        );
        if (!is_string($key) || !in_array($key, $allowed, true)) {
            return false;
        }
        if (empty($options['remote_policy']) || !is_array($options['remote_policy'])) {
            return false;
        }
        if (!isset($options['remote_policy']['master_enabled']) || $options['remote_policy']['master_enabled'] !== true || !isset($options['remote_policy'][$key]) || $options['remote_policy'][$key] !== true) {
            return false;
        }
        // metisbot-ai#16: the same lease rule as the connector (a stale lease keeps the last grants for a while).
        return self::lease_usable($options['remote_policy']);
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
        return isset($options['webhook_url'], $options['integration_token']) && is_scalar($options['webhook_url']) && is_scalar($options['integration_token']) && trim((string) $options['webhook_url']) !== '' && trim((string) $options['integration_token']) !== '';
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

    private static function state_time_gmt($key)
    {
        $raw = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state($key, 0) : 0;
        $ts = is_scalar($raw) ? absint($raw) : 0;
        return $ts > 0 ? gmdate('c', $ts) : '';
    }

    private static function write_log($queue_id, $cursor, $event_name, $object_id, $level, $message, $http_status = null, $attempt = null, $context = array())
    {
        if (self::maybe_install() === false) { return false; }
        global $wpdb;
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dedicated log writes are append-only operational records and must be persisted immediately.
        $inserted = $wpdb->insert(
            self::log_table(),
            array(
                'queue_id' => is_scalar($queue_id) && absint($queue_id) ? absint($queue_id) : null,
                'event_cursor' => is_scalar($cursor) && absint($cursor) ? absint($cursor) : null,
                'event_name' => ($safe_event = self::sanitize_event_name($event_name)) !== '' ? $safe_event : null,
                'object_id' => is_scalar($object_id) && absint($object_id) ? absint($object_id) : null,
                'level' => is_scalar($level) ? sanitize_key((string) $level) : 'error',
                'message' => (function ($safe) { return isset($safe['message']) ? self::safe_substr((string) $safe['message'], 0, 255) : ''; })(self::sanitize_context(array('message' => is_scalar($message) ? (string) $message : ''))),
                'http_status' => is_scalar($http_status) && absint($http_status) ? absint($http_status) : null,
                'attempt' => is_scalar($attempt) && absint($attempt) ? absint($attempt) : null,
                'context' => !empty($context) ? wp_json_encode(self::sanitize_context($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'created_at_gmt' => gmdate('Y-m-d H:i:s'),
            ),
            array('%d','%d','%s','%d','%s','%s','%d','%d','%s','%s')
        );
        if ($inserted === false || self::db_error_present()) {
            self::record_db_failure('log-insert');
            return false;
        }
        return true;
    }

    private static function clear_db_error()
    {
        global $wpdb;
        if (is_object($wpdb) && property_exists($wpdb, 'last_error')) {
            $wpdb->last_error = '';
        }
    }

    private static function db_error_present()
    {
        global $wpdb;
        return is_object($wpdb)
            && property_exists($wpdb, 'last_error')
            && is_scalar($wpdb->last_error)
            && trim((string) $wpdb->last_error) !== '';
    }

    /**
     * Bug hunt 2 (BH2-P7): how many database failures this request recorded. An enqueue that returned false while this
     * number stayed the same was refused by configuration or data (a switch turned off, a payload that cannot be built),
     * which a retry in 30 seconds cannot change.
     */
    public static function database_failure_count()
    {
        return self::$database_failure_count;
    }

    private static function record_db_failure($operation)
    {
        self::$database_operation_failed = true;
        self::$database_failure_count++;
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
        }
    }

    private static function record_state_failure($operation)
    {
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('state_transition_failures');
        }
    }

    private static function next_cursor()
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return 0;
        }
        // Bug hunt 5 C1: never below the current time in milliseconds, so a site restore cannot rewind it (64-bit PHP).
        $floor = self::cursor_floor();
        if ($floor <= 1) {
            return MetisBot_AI_Storage::counter_next(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY);
        }
        return MetisBot_AI_Storage::counter_next_at_least(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY, $floor);
    }

    /**
     * The lowest next webhook cursor: the current time in milliseconds. 1 (a plain counter) on 32-bit PHP, where it
     * would overflow, or when the metisbot_ai_webhook_cursor_floor filter returns 1 or less.
     */
    public static function cursor_floor()
    {
        $floor = PHP_INT_SIZE >= 8 ? (int) floor(microtime(true) * 1000) : 1;
        $filtered = apply_filters('metisbot_ai_webhook_cursor_floor', $floor);
        return is_int($filtered) ? $filtered : $floor;
    }

    private static function sanitize_event_name($event_name)
    {
        if (!is_scalar($event_name)) {
            return '';
        }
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
        $allowed = array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking', 'auto_learning');
        if (!is_string($key) || !in_array($key, $allowed, true)) {
            return false;
        }
        if (empty($options['capabilities']) || !is_array($options['capabilities']) || !isset($options['capabilities'][$key]) || $options['capabilities'][$key] !== true) {
            return false;
        }
        return self::lease_usable($options['capabilities']);
    }

    private static function lease_usable($lease)
    {
        if (class_exists('MetisBot_AI_Connector') && method_exists('MetisBot_AI_Connector', 'lease_state')) {
            return MetisBot_AI_Connector::lease_usable(MetisBot_AI_Connector::lease_state($lease));
        }
        $expires = self::remote_lease_expiry_timestamp(is_array($lease) && isset($lease['expires_at_gmt']) ? $lease['expires_at_gmt'] : '');
        return $expires !== false && $expires >= time();
    }

    private static function remote_lease_expiry_timestamp($value)
    {
        if (!is_scalar($value)) {
            return false;
        }
        $value = trim((string) $value);
        if ($value === '' || strpos($value, "\0") !== false) {
            return false;
        }
        $formats = array('Y-m-d H:i:s', DateTime::ATOM, 'Y-m-d\TH:i:s\Z');
        foreach ($formats as $format) {
            $timezone = $format === 'Y-m-d H:i:s' || $format === 'Y-m-d\TH:i:s\Z' ? new DateTimeZone('UTC') : null;
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone ?: null);
            $errors = DateTimeImmutable::getLastErrors();
            $valid = $dt instanceof DateTimeImmutable && (!is_array($errors) || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0));
            if ($valid) {
                return $dt->getTimestamp();
            }
        }
        return false;
    }

    private static function get_options()
    {
        $options = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array()) : array();
        if (!is_array($options)) {
            $options = array();
        }
        return array_merge(MetisBot_AI_Connector::default_options(), $options);
    }

    private static function get_int_option($key, $default, $min, $max)
    {
        $options = self::get_options();
        $value = isset($options[$key]) && is_scalar($options[$key]) ? absint($options[$key]) : absint($default);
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

        $redact_text = static function ($value) {
            $value = (string) $value;
            $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=:-]+/i', 'Bearer [redacted]', $value);
            $value = preg_replace('/([?&](?:api[_-]?key|access[_-]?token|token|secret|password|authorization)=)[^&#\s]*/i', '$1[redacted]', $value);
            $value = preg_replace_callback('/\b(api[_-]?key|access[_-]?token|token|secret|password|authorization)\s*[:=]\s*([^\s,;]+)/i', static function ($m) {
                return $m[1] . '=[redacted]';
            }, $value);
            return $value;
        };
        $sanitize_value = null;
        $sanitize_value = static function ($value, $depth = 0) use (&$sanitize_value, $redact_text) {
            if ($depth >= 4) {
                return '[bounded]';
            }
            if (is_array($value)) {
                $safe = array();
                $count = 0;
                foreach ($value as $key => $nested) {
                    if ($count >= 25) {
                        $safe['__truncated'] = true;
                        break;
                    }
                    $safe_key = sanitize_key((string) $key);
                    if ($safe_key === '') {
                        $safe_key = (string) $count;
                    }
                    if (preg_match('/token|secret|password|api.?key|authorization/i', $safe_key)) {
                        $safe[$safe_key] = '[redacted]';
                    } else {
                        $safe[$safe_key] = $sanitize_value($nested, $depth + 1);
                    }
                    $count++;
                }
                return $safe;
            }
            if (is_scalar($value) || $value === null) {
                if (is_string($value)) {
                    return self::safe_substr(sanitize_text_field($redact_text($value)), 0, 500);
                }
                return $value;
            }
            return '[unserializable]';
        };

        $safe = array();
        $count = 0;
        foreach ($context as $key => $value) {
            if ($count >= 25) {
                $safe['__truncated'] = true;
                break;
            }
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }
            if (preg_match('/token|secret|password|api.?key|authorization/i', $key)) {
                $safe[$key] = '[redacted]';
            } else {
                $safe[$key] = $sanitize_value($value, 0);
            }
            $count++;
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
