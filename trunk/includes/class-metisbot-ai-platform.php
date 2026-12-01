<?php
/**
 * Canonical MetisBot platform transport boundary.
 *
 * All remote connector endpoints must stay on https://metisbot.ir. This class
 * centralizes endpoint validation, transient failure isolation and compact
 * connection diagnostics without exposing a configurable server origin.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Platform
{
    const ORIGIN = 'https://metisbot.ir';
    const HOST = 'metisbot.ir';

    /**
     * The platform origin this site talks to. Always https://metisbot.ir, except on a
     * local development site (WP_ENVIRONMENT_TYPE "local") that defines
     * METISBOT_AI_DEV_ORIGIN as a loopback address, e.g. http://127.0.0.1:5091.
     */
    public static function origin()
    {
        $dev = self::dev_origin();
        return $dev !== '' ? $dev : self::ORIGIN;
    }

    /**
     * Local development origin, or an empty string. Accepted only on a local
     * environment and only for loopback hosts, so a production site can never be
     * pointed at another server by configuration.
     */
    public static function dev_origin()
    {
        if (!defined('METISBOT_AI_DEV_ORIGIN') || !function_exists('wp_get_environment_type')) {
            return '';
        }
        return self::normalize_dev_origin(constant('METISBOT_AI_DEV_ORIGIN'), wp_get_environment_type());
    }

    /**
     * Pure check behind dev_origin(): returns "scheme://host[:port]" for a loopback
     * http(s) origin on a "local" environment, otherwise an empty string.
     */
    public static function normalize_dev_origin($raw, $environment_type)
    {
        if ($environment_type !== 'local' || !is_string($raw) || $raw === '' || strlen($raw) > 100) {
            return '';
        }
        $parts = wp_parse_url(trim($raw));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass']) || !empty($parts['query']) || !empty($parts['fragment'])) {
            return '';
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if (!in_array($scheme, array('http', 'https'), true) || !in_array($host, array('127.0.0.1', 'localhost', '::1'), true)) {
            return '';
        }
        $port = isset($parts['port']) ? absint($parts['port']) : 0;
        $authority = $host === '::1' ? '[::1]' : $host;
        return $scheme . '://' . $authority . ($port > 0 ? ':' . $port : '');
    }
    public static function endpoint($url = '', $fallback_path = '')
    {
        if (!is_scalar($url) || !is_scalar($fallback_path)) {
            return '';
        }
        $url = trim((string) $url);
        if ($url === '' && $fallback_path !== '') {
            $url = trailingslashit(self::origin()) . ltrim((string) $fallback_path, '/');
        }
        if ($url === '') {
            return '';
        }

        $url = esc_url_raw($url);
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $port = isset($parts['port']) ? absint($parts['port']) : 0;
        $dev = self::dev_origin();
        if ($dev !== '') {
            $dev_parts = wp_parse_url($dev);
            $dev_port = isset($dev_parts['port']) ? absint($dev_parts['port']) : 0;
            if ($scheme !== strtolower((string) $dev_parts['scheme']) || $host !== strtolower(trim((string) $dev_parts['host'], '[]')) || $port !== $dev_port) {
                return '';
            }
        } elseif ($scheme !== 'https' || $host !== self::HOST || ($port !== 0 && $port !== 443)) {
            return '';
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return '';
        }

        return $url;
    }

    public static function post($url, $args = array(), $observe_connection = true, $use_circuit = true)
    {
        $endpoint = self::endpoint($url);
        if ($endpoint === '') {
            if ($observe_connection && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'invalid_endpoint');
            }
            return new WP_Error('metisbot_invalid_endpoint', 'MetisBot endpoint is invalid or outside the canonical platform origin.');
        }

        $use_circuit = $use_circuit && class_exists('MetisBot_AI_Circuit_Breaker');
        $gate = $use_circuit
            ? MetisBot_AI_Circuit_Breaker::before_request()
            : array('allowed' => true, 'state' => 'closed', 'retryAfter' => 0, 'probeToken' => '');

        if (empty($gate['allowed'])) {
            $retry_after = absint(isset($gate['retryAfter']) ? $gate['retryAfter'] : 60);
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::increment('circuit_blocked');
            }
            return new WP_Error('metisbot_circuit_open', 'MetisBot platform requests are temporarily paused after repeated transient failures.', array('retry_after' => $retry_after));
        }

        $request_args = is_array($args) ? $args : array();
        // Never forward signed connector requests through redirects. The only
        // allowed network authority for this transport is metisbot.ir itself.
        $request_args['redirection'] = 0;

        $started = microtime(true);
        $response = wp_remote_post($endpoint, $request_args);
        $elapsed_ms = (int) round((microtime(true) - $started) * 1000);

        if (is_wp_error($response)) {
            if ($use_circuit) {
                MetisBot_AI_Circuit_Breaker::record_failure(0, true, $response->get_error_message(), $gate);
            }
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_transport($elapsed_ms, false, 0, true, $response->get_error_message());
                if ($observe_connection) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('unreachable', 0, 'transport_error');
                }
            }
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $success = $code >= 200 && $code < 300;
        $intentional_drop = false;
        if (!$success) {
            $intentional_drop = self::drop_reason($response) !== '';
        }
        $transient = !$intentional_drop && (class_exists('MetisBot_AI_Circuit_Breaker')
            ? MetisBot_AI_Circuit_Breaker::is_transient($code, false)
            : ($code === 408 || $code === 429 || $code >= 500));

        if ($success || $intentional_drop) {
            if ($use_circuit) {
                MetisBot_AI_Circuit_Breaker::record_success($gate);
            }
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_transport($elapsed_ms, true, $code, false, $intentional_drop ? 'platform_drop' : '');
                if ($observe_connection) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('verified', $code, 'request_succeeded');
                }
            }
            return $response;
        }

        if ($use_circuit) {
            MetisBot_AI_Circuit_Breaker::record_failure($code, false, 'HTTP ' . $code, $gate);
        }
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::record_transport($elapsed_ms, false, $code, $transient, 'HTTP ' . $code);
            if ($observe_connection) {
                if ($code === 401 || $code === 403) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('auth_failed', $code, 'authentication_rejected');
                } elseif ($transient) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('unreachable', $code, 'transient_http_failure');
                }
            }
        }

        return $response;
    }

    /**
     * The reason the platform deliberately refused an event for good (plan, quota,
     * policy, sync closed or an unusable payload), or an empty string. Such answers are
     * final: the event is marked dropped, never retried, and never counted as an
     * authentication failure.
     */
    public static function drop_reason($response)
    {
        if (is_wp_error($response) || !is_array($response)) {
            return '';
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return '';
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded) || !isset($decoded['error']) || !is_scalar($decoded['error'])) {
            return '';
        }
        $error = sanitize_key((string) $decoded['error']);
        $action = isset($decoded['action']) && is_scalar($decoded['action']) ? (string) $decoded['action'] : '';
        $drop_codes = array('webhook_quota_exceeded', 'feature_not_in_plan', 'connector_policy_disabled', 'integration_disabled', 'invalid_connector_payload');
        if ($action === 'drop' && in_array($error, $drop_codes, true)) {
            return $error;
        }
        // Plan or subscription answers (HTTP 403 with an upgrade action) are not
        // credential failures; they end the event the same way as a plan drop.
        if ($code === 403 && in_array($error, array('webhook_feature_not_in_plan', 'webhook_subscription_required'), true)) {
            return $error;
        }
        return '';
    }

    public static function failure_meta($response)
    {
        if (is_wp_error($response)) {
            $code = $response->get_error_code();
            $data = $response->get_error_data();
            return array(
                'status' => 0,
                'retryable' => $code !== 'metisbot_invalid_endpoint',
                'authFailure' => false,
                'retryAfter' => is_array($data) && isset($data['retry_after']) && is_scalar($data['retry_after']) ? min(3600, absint($data['retry_after'])) : 0,
                'message' => $response->get_error_message(),
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $retry_after = 0;
        if ($status === 429 || $status === 503) {
            $raw_header = wp_remote_retrieve_header($response, 'retry-after');
            $header = is_scalar($raw_header) ? trim((string) $raw_header) : '';
            if ($header !== '') {
                if (ctype_digit($header)) {
                    $retry_after = min(3600, absint($header));
                } else {
                    $retry_at = strtotime($header);
                    if ($retry_at) {
                        $retry_after = min(3600, max(0, $retry_at - time()));
                    }
                }
            }
        }
        return array(
            'status' => $status,
            'retryable' => $status === 408 || $status === 429 || $status >= 500 || $status === 0,
            'authFailure' => $status === 401 || $status === 403,
            'retryAfter' => $retry_after,
            'message' => 'HTTP ' . $status,
        );
    }
}
