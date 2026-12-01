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

    public static function endpoint($url = '', $fallback_path = '')
    {
        if (!is_scalar($url) || !is_scalar($fallback_path)) {
            return '';
        }
        $url = trim((string) $url);
        if ($url === '' && $fallback_path !== '') {
            $url = trailingslashit(self::ORIGIN) . ltrim((string) $fallback_path, '/');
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
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? absint($parts['port']) : 0;
        if ($scheme !== 'https' || $host !== self::HOST || ($port !== 0 && $port !== 443)) {
            return '';
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return '';
        }

        return $url;
    }

    public static function post($url, $args = array(), $observe_connection = true)
    {
        $endpoint = self::endpoint($url);
        if ($endpoint === '') {
            if ($observe_connection && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'invalid_endpoint');
            }
            return new WP_Error('metisbot_invalid_endpoint', 'MetisBot endpoint is invalid or outside the canonical platform origin.');
        }

        $gate = class_exists('MetisBot_AI_Circuit_Breaker')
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
            if (class_exists('MetisBot_AI_Circuit_Breaker')) {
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
            $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
            $drop_reason = is_array($decoded) && isset($decoded['error'], $decoded['action']) && is_scalar($decoded['error']) && is_scalar($decoded['action']) && (string) $decoded['action'] === 'drop'
                ? sanitize_key((string) $decoded['error'])
                : '';
            $intentional_drop = in_array($drop_reason, array('webhook_quota_exceeded', 'feature_not_in_plan', 'connector_policy_disabled', 'integration_disabled'), true);
        }
        $transient = !$intentional_drop && (class_exists('MetisBot_AI_Circuit_Breaker')
            ? MetisBot_AI_Circuit_Breaker::is_transient($code, false)
            : ($code === 408 || $code === 429 || $code >= 500));

        if ($success || $intentional_drop) {
            if (class_exists('MetisBot_AI_Circuit_Breaker')) {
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

        if (class_exists('MetisBot_AI_Circuit_Breaker')) {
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
