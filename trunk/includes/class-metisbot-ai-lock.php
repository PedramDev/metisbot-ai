<?php
/**
 * Small token-based atomic lease used by connector workers.
 *
 * Lock state is stored only in the Metis-owned metis_locks table.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Lock
{
    private static $last_failure_was_db_error = false;

    public static function acquire($name, $ttl = 60)
    {
        global $wpdb;
        self::begin_db_operation();
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            self::$last_failure_was_db_error = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::last_failure_was_db_error();
            return false;
        }

        $key = self::option_key($name);
        if ($key === '') {
            return false;
        }
        $token = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('metisbot-', true);
        $now = time();
        $expires = $now + self::safe_ttl($ttl);
        $now_gmt = gmdate('Y-m-d H:i:s', $now);
        $table = MetisBot_AI_Storage::locks_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lease acquisition on a Metis-owned table.
        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (lock_key, token, expires_at, heartbeat_at, updated_at_gmt) VALUES (%s, %s, %d, %d, %s)',
            $table,
            $key,
            $token,
            $expires,
            $now,
            $now_gmt
        ));
        if ($inserted === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        if ((int) $inserted === 1) {
            return $token;
        }

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease takeover requires current DB truth.
        $current = $wpdb->get_row($wpdb->prepare('SELECT token, expires_at FROM %i WHERE lock_key = %s LIMIT 1', $table, $key), ARRAY_A);
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        if (!is_array($current)) {
            return false;
        }
        $current_token = isset($current['token']) && is_scalar($current['token']) ? (string) $current['token'] : '';
        $current_expires = isset($current['expires_at']) && is_scalar($current['expires_at']) && is_numeric($current['expires_at']) ? (int) $current['expires_at'] : 0;
        if ($current_token === '' || $current_expires >= $now) {
            return false;
        }

        self::clear_db_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- CAS takeover of an expired Metis-owned lease.
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET token = %s, expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s AND expires_at = %d',
            $table,
            $token,
            $expires,
            $now,
            $now_gmt,
            $key,
            $current_token,
            $current_expires
        ));
        if ($updated === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return (int) $updated === 1 ? $token : false;
    }

    public static function renew($name, $token, $ttl = 60)
    {
        global $wpdb;
        self::begin_db_operation();
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            self::$last_failure_was_db_error = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::last_failure_was_db_error();
            return false;
        }
        $key = self::option_key($name);
        if ($key === '' || !is_scalar($token) || trim((string) $token) === '') {
            return false;
        }
        $token = (string) $token;
        $now = time();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-scoped renewal on a Metis-owned lease.
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s',
            MetisBot_AI_Storage::locks_table(),
            $now + self::safe_ttl($ttl),
            $now,
            gmdate('Y-m-d H:i:s', $now),
            $key,
            $token
        ));
        if ($updated === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        if ((int) $updated === 1) {
            return true;
        }
        // MySQL/MariaDB report 0 affected rows when the new values equal the stored ones, which is
        // what a renewal in the same second as the acquire writes. The lease is still ours when the
        // row with our token exists and has not expired.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Ownership check on a Metis-owned lease.
        $owned = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE lock_key = %s AND token = %s AND expires_at >= %d',
            MetisBot_AI_Storage::locks_table(),
            $key,
            $token,
            $now
        ));
        if (self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return is_scalar($owned) && (int) $owned === 1;
    }

    public static function release($name, $token)
    {
        global $wpdb;
        self::begin_db_operation();
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            self::$last_failure_was_db_error = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::last_failure_was_db_error();
            return false;
        }
        $key = self::option_key($name);
        if ($key === '' || !is_scalar($token) || trim((string) $token) === '') {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only the caller-owned Metis lease.
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE lock_key = %s AND token = %s',
            MetisBot_AI_Storage::locks_table(),
            $key,
            (string) $token
        ));
        if ($deleted === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return (int) $deleted === 1;
    }

    public static function delete_all()
    {
        global $wpdb;
        self::begin_db_operation();
        if (!class_exists('MetisBot_AI_Storage')) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Entire table is plugin-owned lease state.
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i', MetisBot_AI_Storage::locks_table()));
        if ($deleted === false || self::db_error_present()) {
            self::$last_failure_was_db_error = true;
            return false;
        }
        return true;
    }

    public static function last_failure_was_db_error()
    {
        return self::$last_failure_was_db_error;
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

    private static function option_key($name)
    {
        if (!is_scalar($name)) {
            return '';
        }
        $name = sanitize_key((string) $name);
        return $name !== '' ? substr($name, 0, 191) : '';
    }

    private static function safe_ttl($ttl)
    {
        $ttl = is_scalar($ttl) && is_numeric($ttl) ? absint($ttl) : 60;
        return max(10, $ttl);
    }
}
