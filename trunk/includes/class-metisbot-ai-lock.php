<?php
/**
 * Small token-based atomic lease used by connector workers.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Lock
{
    public static function acquire($name, $ttl = 60)
    {
        global $wpdb;

        $key = self::option_key($name);
        $token = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('metisbot-', true);
        $payload = wp_json_encode(array(
            'token' => $token,
            'expires_at' => time() + max(10, absint($ttl)),
            'heartbeat_at' => time(),
        ));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic lease requires INSERT IGNORE/CAS semantics.
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $wpdb->options,
            $key,
            $payload
        ));

        if ($inserted === 1) {
            wp_cache_delete($key, 'options');
            return $token;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock state must be current.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $wpdb->options, $key));
        $current = json_decode((string) $raw, true);
        if (is_array($current) && !empty($current['expires_at']) && (int) $current['expires_at'] >= time()) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-swap takeover of an expired lease.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $wpdb->options,
            $payload,
            $key,
            $raw
        ));

        if ($updated === 1) {
            wp_cache_delete($key, 'options');
            return $token;
        }

        return false;
    }

    public static function renew($name, $token, $ttl = 60)
    {
        global $wpdb;
        $key = self::option_key($name);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock state must be current.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $wpdb->options, $key));
        $current = json_decode((string) $raw, true);
        if (!is_array($current) || empty($current['token']) || !hash_equals((string) $current['token'], (string) $token)) {
            return false;
        }

        $current['expires_at'] = time() + max(10, absint($ttl));
        $current['heartbeat_at'] = time();
        $new_raw = wp_json_encode($current);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-swap renewal.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $wpdb->options,
            $new_raw,
            $key,
            $raw
        ));
        if ($updated === 1) {
            wp_cache_delete($key, 'options');
            return true;
        }

        return false;
    }

    public static function release($name, $token)
    {
        global $wpdb;
        $key = self::option_key($name);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock state must be current.
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s LIMIT 1", $wpdb->options, $key));
        $current = json_decode((string) $raw, true);
        if (!is_array($current) || empty($current['token']) || !hash_equals((string) $current['token'], (string) $token)) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Release only the caller-owned lease.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name = %s AND option_value = %s",
            $wpdb->options,
            $key,
            $raw
        ));
        wp_cache_delete($key, 'options');
        return $deleted === 1;
    }

    public static function delete_all()
    {
        global $wpdb;
        $like = $wpdb->esc_like('_metisbot_ai_lock_') . '%';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup for connector lease options.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name LIKE %s",
            $wpdb->options,
            $like
        ));

        return $deleted !== false;
    }

    private static function option_key($name)
    {
        return '_metisbot_ai_lock_' . sanitize_key((string) $name);
    }
}
