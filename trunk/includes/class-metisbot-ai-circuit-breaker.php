<?php
/**
 * Small cross-request circuit breaker for the fixed MetisBot platform origin.
 *
 * It trips only on transient transport/server failures. Authentication failures
 * are surfaced separately and do not poison the transient-failure circuit, and a
 * rate-limit answer (HTTP 429) closes it like any other concrete response (2.3.4).
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Circuit_Breaker
{
    const OPTION_NAME = 'metisbot_ai_platform_circuit';
    const BASE_COOLDOWN_SECONDS = 60;
    const MAX_COOLDOWN_SECONDS = 900;
    const FAILURE_THRESHOLD = 3;

    public static function before_request()
    {
        $state = self::get_state();
        $now = time();

        if ($state['state'] === 'open' && $state['openUntil'] > $now) {
            return array(
                'allowed' => false,
                'state' => 'open',
                'retryAfter' => max(1, $state['openUntil'] - $now),
                'probeToken' => '',
            );
        }

        if ($state['state'] === 'open' && $state['openUntil'] > 0 && $state['openUntil'] <= $now) {
            $token = class_exists('MetisBot_AI_Lock') ? MetisBot_AI_Lock::acquire('platform_circuit_probe', 30) : uniqid('probe-', true);
            if (!$token) {
                return array('allowed' => false, 'state' => 'half-open', 'retryAfter' => 15, 'probeToken' => '');
            }
            return array('allowed' => true, 'state' => 'half-open', 'retryAfter' => 0, 'probeToken' => $token);
        }

        return array('allowed' => true, 'state' => 'closed', 'retryAfter' => 0, 'probeToken' => '');
    }

    public static function record_success($gate = array())
    {
        $state = self::get_state();
        $needs_write = $state['state'] !== 'closed' || $state['failureStreak'] !== 0 || $state['openUntil'] !== 0;
        if ($needs_write) {
            $state['state'] = 'closed';
            $state['reason'] = 'healthy';
            $state['failureStreak'] = 0;
            $state['openCount'] = 0;
            $state['openUntil'] = 0;
            $state['lastSuccessAt'] = time();
            $persisted = self::persist_state($state);
        } else {
            $persisted = true;
        }
        self::release_probe($gate);
        return $persisted;
    }

    public static function record_failure($http_status = 0, $is_transport_error = false, $message = '', $gate = array())
    {
        $http_status = self::safe_int($http_status);
        $is_transport_error = is_scalar($is_transport_error) ? (bool) $is_transport_error : false;
        // 2.3.4 (gap 9): HTTP 429 is MetisBot's rate limit answering (for example 30 webhooks a minute during the first
        // sync of a large store). It proves the platform is reachable, so it closes the circuit like any concrete answer
        // instead of opening it after three throttled deliveries; the webhook queue waits for Retry-After on its own.
        $rate_limited = self::is_rate_limited($http_status, $is_transport_error);
        $transient = !$rate_limited && self::is_transient($http_status, $is_transport_error);
        if (!$transient) {
            // Any concrete non-transient HTTP response proves the transport path
            // recovered. Authentication/configuration failures are surfaced by
            // diagnostics and must not leave a stale transient-failure streak.
            $state = self::get_state();
            if ($state['state'] !== 'closed' || absint($state['failureStreak']) > 0 || absint($state['openUntil']) > 0) {
                $state['state'] = 'closed';
                $state['reason'] = $rate_limited ? 'rate_limited' : 'non_transient_response';
                $state['failureStreak'] = 0;
                $state['openCount'] = 0;
                $state['openUntil'] = 0;
                $persisted = self::persist_state($state);
            } else {
                $persisted = true;
            }
            self::release_probe($gate);
            return array('transient' => false, 'state' => $state, 'persistenceOk' => $persisted);
        }

        $state = self::get_state();
        $state['failureStreak'] = absint($state['failureStreak']) + 1;
        $state['lastFailureAt'] = time();
        $state['lastHttpStatus'] = $http_status;
        $state['lastError'] = self::safe_text($message, 240);

        $probe_failed = isset($gate['state']) && $gate['state'] === 'half-open';
        if ($probe_failed || $state['failureStreak'] >= self::FAILURE_THRESHOLD) {
            $state['openCount'] = absint($state['openCount']) + 1;
            $factor = (int) pow(2, min(4, max(0, $state['openCount'] - 1)));
            $cooldown = min(self::MAX_COOLDOWN_SECONDS, self::BASE_COOLDOWN_SECONDS * $factor);
            $state['state'] = 'open';
            $state['reason'] = $probe_failed ? 'probe_failed' : 'transient_failure_streak';
            $state['openUntil'] = time() + $cooldown;
        }

        $persisted = self::persist_state($state);
        self::release_probe($gate);
        return array('transient' => true, 'state' => $state, 'persistenceOk' => $persisted);
    }

    private static function persist_state($state)
    {
        $ok = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY, $state);
        if (!$ok && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
        }
        return $ok;
    }

    public static function get_state()
    {
        $state = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY, array()) : array();
        $state = is_array($state) ? $state : array();
        $state = array_merge(array(
            'state' => 'closed',
            'reason' => 'healthy',
            'failureStreak' => 0,
            'openCount' => 0,
            'openUntil' => 0,
            'lastFailureAt' => 0,
            'lastSuccessAt' => 0,
            'lastHttpStatus' => 0,
            'lastError' => '',
        ), $state);

        $normalized_state = isset($state['state']) && is_scalar($state['state'])
            ? sanitize_key((string) $state['state'])
            : 'closed';
        if (!in_array($normalized_state, array('closed', 'open'), true)) {
            $normalized_state = 'closed';
        }

        return array(
            'state' => $normalized_state,
            'reason' => isset($state['reason']) && is_scalar($state['reason']) ? sanitize_key((string) $state['reason']) : 'healthy',
            'failureStreak' => self::safe_int(isset($state['failureStreak']) ? $state['failureStreak'] : 0),
            'openCount' => self::safe_int(isset($state['openCount']) ? $state['openCount'] : 0),
            'openUntil' => self::safe_int(isset($state['openUntil']) ? $state['openUntil'] : 0),
            'lastFailureAt' => self::safe_int(isset($state['lastFailureAt']) ? $state['lastFailureAt'] : 0),
            'lastSuccessAt' => self::safe_int(isset($state['lastSuccessAt']) ? $state['lastSuccessAt'] : 0),
            'lastHttpStatus' => self::safe_int(isset($state['lastHttpStatus']) ? $state['lastHttpStatus'] : 0),
            'lastError' => self::safe_text(isset($state['lastError']) ? $state['lastError'] : '', 240),
        );
    }

    public static function reset()
    {
        $ok = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY);
        if (!$ok && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
        }
        return $ok;
    }

    public static function is_transient($http_status = 0, $is_transport_error = false)
    {
        $http_status = self::safe_int($http_status);
        if (is_scalar($is_transport_error) && (bool) $is_transport_error) {
            return true;
        }
        return $http_status === 408 || $http_status === 429 || $http_status >= 500;
    }

    /**
     * A platform rate-limit answer (HTTP 429), as opposed to a transport or server failure.
     */
    public static function is_rate_limited($http_status = 0, $is_transport_error = false)
    {
        if (is_scalar($is_transport_error) && (bool) $is_transport_error) {
            return false;
        }
        return self::safe_int($http_status) === 429;
    }

    private static function release_probe($gate)
    {
        if (!is_array($gate) || !isset($gate['probeToken']) || !is_scalar($gate['probeToken']) || trim((string) $gate['probeToken']) === '' || !class_exists('MetisBot_AI_Lock')) {
            return;
        }
        MetisBot_AI_Lock::release('platform_circuit_probe', trim((string) $gate['probeToken']));
    }

    private static function safe_text($value, $length)
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = wp_strip_all_tags((string) $value);
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, max(1, absint($length)), 'UTF-8');
        }
        return substr($value, 0, max(1, absint($length)));
    }

    private static function safe_int($value)
    {
        return is_scalar($value) && is_numeric($value) ? absint($value) : 0;
    }
}
