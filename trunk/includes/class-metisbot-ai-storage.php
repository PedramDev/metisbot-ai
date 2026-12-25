<?php
/**
 * Canonical MetisBot-owned persistence.
 *
 * All durable writes owned by the plugin live in $wpdb->prefix . 'metis_*'
 * tables. WordPress/WooCommerce tables remain read-only integration sources.
 * Legacy wp_options values are read only during a proven legacy-table upgrade.
 *
 * PHP 7.4 compatible.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Storage
{
    const SCHEMA_VERSION = '1.9.7';
    const CONFIG_SCHEMA_KEY = 'storage_schema_version';
    const PLUGIN_DB_VERSION_KEY = 'plugin_db_version';
    const WEBHOOK_DB_VERSION_KEY = 'webhook_db_version';
    const CONNECTOR_OPTIONS_KEY = 'connector_options';
    const CONNECTOR_LOGS_KEY = 'connector_logs';
    const INITIAL_SYNC_STATE_KEY = 'initial_sync_state';
    const TAXONOMY_FANOUT_STATE_KEY = 'taxonomy_fanout_state';
    const RUNTIME_DIAGNOSTICS_KEY = 'runtime_diagnostics';
    const PLATFORM_CIRCUIT_KEY = 'platform_circuit';
    const SELF_RUNNER_LAST_KICK_KEY = 'self_runner_last_kick_at';
    const SELF_RUNNER_LAST_RESULT_KEY = 'self_runner_last_result';
    const SETUP_REDIRECT_KEY = 'setup_redirect';
    const HEALTH_RESULT_PREFIX = 'health_result_';
    const WEBHOOK_CURSOR_KEY = 'webhook_cursor';
    const WEBHOOK_TRANSIENT_PARKED_KEY = 'webhook_transient_parked';
    const PLATFORM_PROTOCOL_KEY = 'platform_protocol';
    /** Unix time the platform last accepted a signed request (metisbot-ai#16: renews the plan leases). */
    const PLATFORM_ACCEPTED_KEY = 'platform_last_accepted_at';
    /** WPML or Polylang and the site's languages at the last full synchronization (2.6.0); no row on other sites. */
    const LANGUAGE_SIGNATURE_KEY = 'language_signature';
    const WEBHOOK_THROTTLE_KEY = 'webhook_platform_throttle_until';

    private static $installed_in_request = false;
    private static $last_failure_was_db_error = false;

    public static function config_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_config';
    }

    public static function runtime_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_runtime_state';
    }

    public static function locks_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_locks';
    }

    public static function counters_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metis_counters';
    }

    public static function legacy_queue_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_webhook_queue';
    }

    public static function legacy_log_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_webhook_logs';
    }

    public static function legacy_sync_table()
    {
        global $wpdb;
        return $wpdb->prefix . 'metisbot_ai_sync_state';
    }

    public static function install()
    {
        global $wpdb;
        self::begin_db_operation();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        $config = self::config_table();
        $runtime = self::runtime_table();
        $locks = self::locks_table();
        $counters = self::counters_table();

        $schemas = array(
            "CREATE TABLE {$config} (
                config_key VARCHAR(191) NOT NULL,
                config_value LONGTEXT NOT NULL,
                updated_at_gmt DATETIME NOT NULL,
                PRIMARY KEY (config_key)
            ) {$charset_collate};",
            "CREATE TABLE {$runtime} (
                state_key VARCHAR(191) NOT NULL,
                state_value LONGTEXT NOT NULL,
                expires_at_gmt DATETIME NULL,
                updated_at_gmt DATETIME NOT NULL,
                PRIMARY KEY (state_key),
                KEY expires_idx (expires_at_gmt),
                KEY updated_idx (updated_at_gmt)
            ) {$charset_collate};",
            "CREATE TABLE {$locks} (
                lock_key VARCHAR(191) NOT NULL,
                token VARCHAR(191) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                heartbeat_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at_gmt DATETIME NOT NULL,
                PRIMARY KEY (lock_key),
                KEY expires_idx (expires_at)
            ) {$charset_collate};",
            "CREATE TABLE {$counters} (
                counter_key VARCHAR(191) NOT NULL,
                counter_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at_gmt DATETIME NOT NULL,
                PRIMARY KEY (counter_key)
            ) {$charset_collate};",
        );

        foreach ($schemas as $schema_sql) {
            self::clear_db_error();
            dbDelta($schema_sql);
            if (self::db_error_present()) {
                self::$last_failure_was_db_error = true;
                return false;
            }
        }

        if (self::legacy_upgrade_detected()) {
            if (!self::migrate_legacy_options()) {
                return false;
            }
        }

        if (!self::set_config(self::CONFIG_SCHEMA_KEY, self::SCHEMA_VERSION)) {
            return false;
        }
        self::$installed_in_request = true;
        return true;
    }

    public static function maybe_install()
    {
        if (self::$installed_in_request) {
            return true;
        }
        // On a fresh site the config table does not exist yet. Read the schema version with wpdb error output
        // suppressed, so activation neither prints nor logs "Table ... doesn't exist" (WP_DEBUG). wpdb still sets
        // last_error, so a failed read falls through to install(), whose own errors are reported as usual.
        global $wpdb;
        $can_suppress = is_object($wpdb) && method_exists($wpdb, 'suppress_errors');
        $previous_suppress = $can_suppress ? $wpdb->suppress_errors(true) : false;
        try {
            $version = self::get_config(self::CONFIG_SCHEMA_KEY, '');
        } finally {
            if ($can_suppress) {
                $wpdb->suppress_errors($previous_suppress);
            }
        }
        if (is_scalar($version) && trim((string) $version) === self::SCHEMA_VERSION) {
            self::$installed_in_request = true;
            return true;
        }
        return self::install();
    }

    public static function uninstall()
    {
        global $wpdb;
        $tables = array(
            self::config_table(),
            self::runtime_table(),
            self::locks_table(),
            self::counters_table(),
            $wpdb->prefix . 'metis_webhook_queue',
            $wpdb->prefix . 'metis_webhook_logs',
            $wpdb->prefix . 'metis_sync_state',
            self::legacy_queue_table(),
            self::legacy_log_table(),
            self::legacy_sync_table(),
        );
        foreach ($tables as $table) {
            self::clear_db_error();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned uninstall cleanup.
            $result = $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
            if ($result === false || self::db_error_present()) {
                self::$last_failure_was_db_error = true;
                return false;
            }
        }
        self::$installed_in_request = false;
        return true;
    }

    public static function get_config($key, $default = false)
    {
        return self::get_key_value(self::config_table(), 'config_key', 'config_value', $key, $default, false);
    }

    public static function set_config($key, $value)
    {
        return self::set_key_value(self::config_table(), 'config_key', 'config_value', $key, $value, null);
    }

    public static function delete_config($key)
    {
        return self::delete_key(self::config_table(), 'config_key', $key);
    }

    public static function get_state($key, $default = false)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return $default;
        }
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Metis-owned runtime state must reflect DB truth.
        $row = $wpdb->get_row($wpdb->prepare('SELECT state_value, expires_at_gmt FROM %i WHERE state_key = %s LIMIT 1', self::runtime_table(), $key), ARRAY_A);
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return $default;
        }
        if (!is_array($row) || !isset($row['state_value'])) {
            return $default;
        }
        $expires = isset($row['expires_at_gmt']) && is_scalar($row['expires_at_gmt']) ? trim((string) $row['expires_at_gmt']) : '';
        // A zero date (written by 1.9.8 for "no expiry") means no expiry, never "already expired".
        if ($expires !== '' && strpos($expires, '0000-00-00') !== 0 && $expires <= gmdate('Y-m-d H:i:s')) {
            return $default;
        }
        return self::decode_value($row['state_value'], $default);
    }

    public static function set_state($key, $value, $ttl_seconds = 0)
    {
        $ttl = is_scalar($ttl_seconds) && is_numeric($ttl_seconds) ? max(0, (int) $ttl_seconds) : 0;
        $expires = $ttl > 0 ? gmdate('Y-m-d H:i:s', time() + $ttl) : null;
        return self::set_key_value(self::runtime_table(), 'state_key', 'state_value', $key, $value, $expires);
    }

    public static function delete_state($key)
    {
        return self::delete_key(self::runtime_table(), 'state_key', $key);
    }

    public static function counter_get($key, $default = 0)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return absint($default);
        }
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Counter must reflect current DB value.
        $value = $wpdb->get_var($wpdb->prepare('SELECT counter_value FROM %i WHERE counter_key = %s LIMIT 1', self::counters_table(), $key));
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return absint($default);
        }
        return is_scalar($value) && is_numeric($value) ? absint($value) : absint($default);
    }

    public static function counter_seed($key, $value)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return false;
        }
        $value = is_scalar($value) && is_numeric($value) ? max(0, (int) $value) : 0;
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic Metis-owned counter seed.
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (counter_key, counter_value, updated_at_gmt) VALUES (%s, %d, %s) ON DUPLICATE KEY UPDATE counter_value = GREATEST(counter_value, VALUES(counter_value)), updated_at_gmt = VALUES(updated_at_gmt)',
            self::counters_table(),
            $key,
            $value,
            gmdate('Y-m-d H:i:s')
        ));
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return true;
    }

    public static function counter_delete($key)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return false;
        }
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned counter cleanup.
        $result = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE counter_key = %s', self::counters_table(), $key));
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return true;
    }

    public static function counter_next($key)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return 0;
        }
        self::begin_db_operation();
        $now = gmdate('Y-m-d H:i:s');
        // LAST_INSERT_ID(expr) is connection-local; this makes allocation atomic.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic Metis-owned counter increment.
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (counter_key, counter_value, updated_at_gmt) VALUES (%s, LAST_INSERT_ID(1), %s) ON DUPLICATE KEY UPDATE counter_value = LAST_INSERT_ID(counter_value + 1), updated_at_gmt = VALUES(updated_at_gmt)',
            self::counters_table(),
            $key,
            $now
        ));
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return 0;
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local value read immediately after increment.
        $value = $wpdb->get_var('SELECT LAST_INSERT_ID()');
        if (self::db_error_present() || !is_scalar($value) || !is_numeric($value) || absint($value) < 1) {
            self::$last_failure_was_db_error = true;
            return 0;
        }
        return absint($value);
    }

    /**
     * Bug hunt 5 C1 (17 Dec 2026): like counter_next(), but the new value is never below $floor. The webhook cursor uses
     * the current time in milliseconds as the floor, so it keeps growing after a site restore rewinds this table: MetisBot
     * treats a lower cursor for the same product or post as an older event and skips it, so every change made after a
     * restore was dropped until the restored counter caught up again.
     */
    public static function counter_next_at_least($key, $floor)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return 0;
        }
        $floor = is_int($floor) && $floor > 0 ? $floor : 1;
        self::begin_db_operation();
        $now = gmdate('Y-m-d H:i:s');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic Metis-owned counter increment.
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (counter_key, counter_value, updated_at_gmt) VALUES (%s, LAST_INSERT_ID(%d), %s) ON DUPLICATE KEY UPDATE counter_value = LAST_INSERT_ID(GREATEST(counter_value + 1, %d)), updated_at_gmt = VALUES(updated_at_gmt)',
            self::counters_table(),
            $key,
            $floor,
            $now,
            $floor
        ));
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return 0;
        }
        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local value read immediately after increment.
        $value = $wpdb->get_var('SELECT LAST_INSERT_ID()');
        if (self::db_error_present() || !is_scalar($value) || !is_numeric($value) || absint($value) < 1) {
            self::$last_failure_was_db_error = true;
            return 0;
        }
        return absint($value);
    }

    public static function last_failure_was_db_error()
    {
        return self::$last_failure_was_db_error;
    }

    public static function legacy_upgrade_detected()
    {
        return self::table_exists(self::legacy_queue_table())
            || self::table_exists(self::legacy_log_table())
            || self::table_exists(self::legacy_sync_table());
    }

    private static function migrate_legacy_options()
    {
        $legacy = array(
            'metisbot_ai_connector_options' => array('config', self::CONNECTOR_OPTIONS_KEY),
            'metisbot_ai_connector_logs' => array('state', self::CONNECTOR_LOGS_KEY),
            'metisbot_ai_db_version' => array('config', self::PLUGIN_DB_VERSION_KEY),
            'metisbot_ai_initial_sync_state' => array('state', self::INITIAL_SYNC_STATE_KEY),
            'metisbot_ai_taxonomy_fanout_state' => array('state', self::TAXONOMY_FANOUT_STATE_KEY),
            'metisbot_ai_runtime_diagnostics' => array('state', self::RUNTIME_DIAGNOSTICS_KEY),
            'metisbot_ai_platform_circuit' => array('state', self::PLATFORM_CIRCUIT_KEY),
            'metisbot_ai_webhook_db_version' => array('config', self::WEBHOOK_DB_VERSION_KEY),
            'metisbot_ai_self_runner_last_kick_at' => array('state', self::SELF_RUNNER_LAST_KICK_KEY),
            'metisbot_ai_self_runner_last_result' => array('state', self::SELF_RUNNER_LAST_RESULT_KEY),
        );
        $missing = new stdClass();
        foreach ($legacy as $legacy_name => $target) {
            $value = get_option($legacy_name, $missing);
            if ($value === $missing) {
                continue;
            }
            $current = $target[0] === 'config' ? self::get_config($target[1], $missing) : self::get_state($target[1], $missing);
            if ($current !== $missing) {
                continue;
            }
            $ok = $target[0] === 'config' ? self::set_config($target[1], $value) : self::set_state($target[1], $value);
            if (!$ok) {
                return false;
            }
        }
        $cursor = get_option('metisbot_ai_webhook_cursor', $missing);
        if ($cursor !== $missing && is_scalar($cursor) && is_numeric($cursor) && (int) $cursor >= 0) {
            if (!self::counter_seed(self::WEBHOOK_CURSOR_KEY, (int) $cursor)) {
                return false;
            }
        }
        return true;
    }

    private static function get_key_value($table, $key_column, $value_column, $key, $default, $is_state)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return $default;
        }
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Metis-owned state/config read.
        $raw = $wpdb->get_var($wpdb->prepare('SELECT %i FROM %i WHERE %i = %s LIMIT 1', $value_column, $table, $key_column, $key));
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return $default;
        }
        if (!is_scalar($raw)) {
            return $default;
        }
        return self::decode_value($raw, $default);
    }

    private static function set_key_value($table, $key_column, $value_column, $key, $value, $expires_at_gmt)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return false;
        }
        $encoded = self::encode_value($value);
        if ($encoded === false) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        self::begin_db_operation();
        if ($table === self::runtime_table()) {
            // wpdb::prepare() turns a NULL argument into '', which MySQL/MariaDB (WordPress runs without
            // NO_ZERO_DATE) stores as 0000-00-00 00:00:00. NULLIF keeps "no expiry" as a real NULL.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Metis-owned runtime-state upsert.
            $result = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (state_key, state_value, expires_at_gmt, updated_at_gmt) VALUES (%s, %s, NULLIF(%s, ''), %s) ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), expires_at_gmt = VALUES(expires_at_gmt), updated_at_gmt = VALUES(updated_at_gmt)",
                $table,
                $key,
                $encoded,
                $expires_at_gmt,
                $now
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Metis-owned config upsert.
            $result = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (config_key, config_value, updated_at_gmt) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_at_gmt = VALUES(updated_at_gmt)',
                $table,
                $key,
                $encoded,
                $now
            ));
        }
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        $missing = new stdClass();
        $stored = $table === self::runtime_table() ? self::get_state($key, $missing) : self::get_config($key, $missing);
        return $stored !== $missing && $stored === $value;
    }

    private static function delete_key($table, $key_column, $key)
    {
        global $wpdb;
        $key = self::safe_key($key);
        if ($key === '') {
            return false;
        }
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Metis-owned row deletion.
        $result = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE %i = %s', $table, $key_column, $key));
        if ($result === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return true;
    }

    private static function table_exists($table)
    {
        global $wpdb;
        self::begin_db_operation();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only schema discovery for migration eligibility.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return is_scalar($found) && (string) $found === (string) $table;
    }

    private static function safe_key($key)
    {
        if (!is_scalar($key)) {
            return '';
        }
        $key = strtolower(trim((string) $key));
        $key = preg_replace('/[^a-z0-9_.:-]/', '_', $key);
        return substr($key, 0, 191);
    }

    private static function encode_value($value)
    {
        $encoded = wp_json_encode(array('value' => $value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : false;
    }

    private static function decode_value($raw, $default)
    {
        if (!is_scalar($raw)) {
            return $default;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) && array_key_exists('value', $decoded) ? $decoded['value'] : $default;
    }

    private static function begin_db_operation()
    {
        self::$last_failure_was_db_error = false;
        self::clear_db_error();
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
}
