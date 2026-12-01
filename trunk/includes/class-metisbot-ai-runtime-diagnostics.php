<?php
/**
 * Compact bounded operational diagnostics for MetisBot AI Connector.
 *
 * Metrics are buffered in memory and persisted at most once per PHP request.
 * No unbounded history is kept in wp_options.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Runtime_Diagnostics
{
    const OPTION_NAME = 'metisbot_ai_runtime_diagnostics';
    const WINDOW_SECONDS = DAY_IN_SECONDS;
    const MAX_TRANSPORT_SAMPLES = 20;

    private static $buffer = array();
    private static $shutdown_registered = false;
    private static $flushed = false;

    private static function ensure_shutdown()
    {
        if (self::$shutdown_registered) {
            return;
        }
        self::$shutdown_registered = true;
        register_shutdown_function(array(__CLASS__, 'flush'));
    }

    public static function increment($key, $amount = 1)
    {
        self::$flushed = false;
        if (!is_scalar($key) || !is_scalar($amount) || !is_numeric($amount)) {
            return;
        }
        $key = sanitize_key((string) $key);
        $amount = (int) $amount;
        if ($key === '' || $amount === 0) {
            return;
        }

        self::ensure_shutdown();
        if (!isset(self::$buffer['counters']) || !is_array(self::$buffer['counters'])) {
            self::$buffer['counters'] = array();
        }
        self::$buffer['counters'][$key] = (int) (isset(self::$buffer['counters'][$key]) ? self::$buffer['counters'][$key] : 0) + $amount;
    }

    public static function record_worker($elapsed_ms, $result)
    {
        self::$flushed = false;
        self::ensure_shutdown();
        $result = is_array($result) ? $result : array();
        self::$buffer['worker'] = array(
            'elapsedMs' => self::safe_int($elapsed_ms),
            'processed' => self::safe_int(isset($result['processed']) ? $result['processed'] : 0),
            'sent' => self::safe_int(isset($result['sent']) ? $result['sent'] : 0),
            'failed' => self::safe_int(isset($result['failed']) ? $result['failed'] : 0),
            'status' => isset($result['status']) && is_scalar($result['status']) ? sanitize_key((string) $result['status']) : '',
        );
    }

    public static function record_transport($elapsed_ms, $success, $status = null, $transient = false, $message = '')
    {
        self::$flushed = false;
        self::ensure_shutdown();

        $elapsed_ms = self::safe_int($elapsed_ms);
        $success = is_scalar($success) ? (bool) $success : false;
        $transient = is_scalar($transient) ? (bool) $transient : false;
        $status = is_numeric($status) ? (int) $status : 0;
        $now = time();

        if (!isset(self::$buffer['transportAggregate']) || !is_array(self::$buffer['transportAggregate'])) {
            self::$buffer['transportAggregate'] = array(
                'count' => 0,
                'success' => 0,
                'failed' => 0,
                'transientFailed' => 0,
                'totalMs' => 0,
                'maxMs' => 0,
                'lastSuccessAt' => 0,
                'lastFailureAt' => 0,
                'lastTransientError' => '',
                'lastHttpStatus' => 0,
            );
        }

        $aggregate = &self::$buffer['transportAggregate'];
        $aggregate['count'] = absint($aggregate['count']) + 1;
        $aggregate['totalMs'] = absint($aggregate['totalMs']) + $elapsed_ms;
        $aggregate['maxMs'] = max(absint($aggregate['maxMs']), $elapsed_ms);
        $aggregate['lastHttpStatus'] = absint($status);
        if ($success) {
            $aggregate['success'] = absint($aggregate['success']) + 1;
            $aggregate['lastSuccessAt'] = $now;
        } else {
            $aggregate['failed'] = absint($aggregate['failed']) + 1;
            $aggregate['lastFailureAt'] = $now;
            if ($transient) {
                $aggregate['transientFailed'] = absint($aggregate['transientFailed']) + 1;
                $aggregate['lastTransientError'] = self::safe_text($message, 240);
            }
        }
        unset($aggregate);

        if (!isset(self::$buffer['transportRecentDurations']) || !is_array(self::$buffer['transportRecentDurations'])) {
            self::$buffer['transportRecentDurations'] = array();
        }
        self::$buffer['transportRecentDurations'][] = $elapsed_ms;
        self::$buffer['transportRecentDurations'] = array_slice(
            array_map('absint', self::$buffer['transportRecentDurations']),
            -self::MAX_TRANSPORT_SAMPLES
        );
    }

    public static function record_connection($status, $http_status = null, $reason = '')
    {
        self::$flushed = false;
        $status = is_scalar($status) ? sanitize_key((string) $status) : 'not_checked';
        if (!in_array($status, array('verified', 'auth_failed', 'config_incomplete', 'not_checked', 'unreachable'), true)) {
            $status = 'not_checked';
        }

        self::ensure_shutdown();
        self::$buffer['connection'] = array(
            'status' => $status,
            'checkedAtGmt' => gmdate('c'),
            'httpStatus' => is_numeric($http_status) ? (int) $http_status : 0,
            'reason' => is_scalar($reason) ? sanitize_key((string) $reason) : '',
        );
    }

    public static function snapshot()
    {
        self::flush();
        $data = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY, array()) : array();
        return self::normalize_snapshot($data);
    }

    public static function reset()
    {
        if (class_exists('MetisBot_AI_Storage')) { MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY); }
        self::$buffer = array();
        self::$flushed = false;
    }

    public static function flush()
    {
        if (self::$flushed || empty(self::$buffer)) {
            return true;
        }

        $now = time();
        $current = self::normalize_snapshot(class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY, array()) : array());
        $window_started = self::safe_int(isset($current['windowStartedAt']) ? $current['windowStartedAt'] : 0);

        if ($window_started === 0 || ($now - $window_started) >= self::WINDOW_SECONDS) {
            $current = array(
                'windowStartedAt' => $now,
                'updatedAt' => $now,
                'counters' => array(),
                'transport' => array(
                    'count' => 0,
                    'success' => 0,
                    'failed' => 0,
                    'transientFailed' => 0,
                    'totalMs' => 0,
                    'maxMs' => 0,
                    'recentDurationsMs' => array(),
                    'lastSuccessAt' => 0,
                    'lastFailureAt' => 0,
                    'lastTransientError' => '',
                    'lastHttpStatus' => 0,
                ),
                'worker' => array(
                    'runs' => 0,
                    'totalMs' => 0,
                    'maxMs' => 0,
                    'lastRunAt' => 0,
                    'lastSuccessAt' => 0,
                    'lastProcessed' => 0,
                    'lastSent' => 0,
                    'lastFailed' => 0,
                ),
                'connection' => isset($current['connection']) && is_array($current['connection']) ? $current['connection'] : array(
                    'status' => 'not_checked',
                    'checkedAtGmt' => '',
                    'httpStatus' => 0,
                    'reason' => '',
                ),
            );
        }

        if (!isset($current['counters']) || !is_array($current['counters'])) {
            $current['counters'] = array();
        }
        foreach ((array) (isset(self::$buffer['counters']) ? self::$buffer['counters'] : array()) as $key => $amount) {
            $key = is_scalar($key) ? sanitize_key((string) $key) : '';
            if ($key !== '' && is_scalar($amount) && is_numeric($amount)) {
                $current['counters'][$key] = self::safe_int(isset($current['counters'][$key]) ? $current['counters'][$key] : 0) + (int) $amount;
            }
        }

        if (isset(self::$buffer['worker']) && is_array(self::$buffer['worker'])) {
            $incoming = self::$buffer['worker'];
            $old = isset($current['worker']) && is_array($current['worker']) ? $current['worker'] : array();
            $elapsed = self::safe_int(isset($incoming['elapsedMs']) ? $incoming['elapsedMs'] : 0);
            $failed = self::safe_int(isset($incoming['failed']) ? $incoming['failed'] : 0);
            $status = isset($incoming['status']) && is_scalar($incoming['status']) ? sanitize_key((string) $incoming['status']) : '';
            $worker_success = in_array($status, array('completed', 'locked'), true);
            $current['worker'] = array(
                'runs' => self::safe_int(isset($old['runs']) ? $old['runs'] : 0) + 1,
                'totalMs' => self::safe_int(isset($old['totalMs']) ? $old['totalMs'] : 0) + $elapsed,
                'maxMs' => max(self::safe_int(isset($old['maxMs']) ? $old['maxMs'] : 0), $elapsed),
                'lastRunAt' => $now,
                'lastSuccessAt' => $worker_success ? $now : self::safe_int(isset($old['lastSuccessAt']) ? $old['lastSuccessAt'] : 0),
                'lastProcessed' => self::safe_int(isset($incoming['processed']) ? $incoming['processed'] : 0),
                'lastSent' => self::safe_int(isset($incoming['sent']) ? $incoming['sent'] : 0),
                'lastFailed' => $failed,
            );
        }

        if (!isset($current['transport']) || !is_array($current['transport'])) {
            $current['transport'] = array();
        }
        $transport = array_merge(array(
            'count' => 0,
            'success' => 0,
            'failed' => 0,
            'transientFailed' => 0,
            'totalMs' => 0,
            'maxMs' => 0,
            'recentDurationsMs' => array(),
            'lastSuccessAt' => 0,
            'lastFailureAt' => 0,
            'lastTransientError' => '',
            'lastHttpStatus' => 0,
        ), $current['transport']);

        $incoming_transport = isset(self::$buffer['transportAggregate']) && is_array(self::$buffer['transportAggregate'])
            ? self::$buffer['transportAggregate']
            : array();
        foreach (array('count', 'success', 'failed', 'transientFailed', 'totalMs') as $counter_key) {
            $transport[$counter_key] = self::safe_int($transport[$counter_key]) + self::safe_int(isset($incoming_transport[$counter_key]) ? $incoming_transport[$counter_key] : 0);
        }
        $transport['maxMs'] = max(self::safe_int($transport['maxMs']), self::safe_int(isset($incoming_transport['maxMs']) ? $incoming_transport['maxMs'] : 0));
        foreach (array('lastSuccessAt', 'lastFailureAt') as $time_key) {
            if (!empty($incoming_transport[$time_key])) {
                $transport[$time_key] = self::safe_int($incoming_transport[$time_key]);
            }
        }
        if (array_key_exists('lastHttpStatus', $incoming_transport) && self::safe_int(isset($incoming_transport['count']) ? $incoming_transport['count'] : 0) > 0) {
            $transport['lastHttpStatus'] = self::safe_int($incoming_transport['lastHttpStatus']);
        }
        if (!empty($incoming_transport['lastTransientError'])) {
            $transport['lastTransientError'] = self::safe_text($incoming_transport['lastTransientError'], 240);
        }
        $transport['recentDurationsMs'] = array_slice(
            array_map('absint', array_merge(
                (array) $transport['recentDurationsMs'],
                (array) (isset(self::$buffer['transportRecentDurations']) ? self::$buffer['transportRecentDurations'] : array())
            )),
            -self::MAX_TRANSPORT_SAMPLES
        );
        $current['transport'] = $transport;

        if (isset(self::$buffer['connection']) && is_array(self::$buffer['connection'])) {
            $current['connection'] = self::$buffer['connection'];
        } elseif (!isset($current['connection']) || !is_array($current['connection'])) {
            $current['connection'] = array('status' => 'not_checked', 'checkedAtGmt' => '', 'httpStatus' => 0, 'reason' => '');
        }

        $current['updatedAt'] = $now;
        $stored_ok = class_exists('MetisBot_AI_Storage') && MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY, $current);
        if (!$stored_ok) {
            self::$flushed = false;
            return false;
        }
        self::$buffer = array();
        self::$flushed = true;
        return true;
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
        return is_scalar($value) && is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private static function normalize_snapshot($data)
    {
        $data = is_array($data) ? $data : array();
        $counters = array();
        if (isset($data['counters']) && is_array($data['counters'])) {
            foreach ($data['counters'] as $key => $value) {
                $safe_key = is_scalar($key) ? sanitize_key((string) $key) : '';
                if ($safe_key !== '') {
                    $counters[$safe_key] = self::safe_int($value);
                }
            }
        }

        $transport_in = isset($data['transport']) && is_array($data['transport']) ? $data['transport'] : array();
        $durations = isset($transport_in['recentDurationsMs']) && is_array($transport_in['recentDurationsMs'])
            ? $transport_in['recentDurationsMs']
            : array();
        $safe_durations = array();
        foreach ($durations as $duration) {
            if (is_scalar($duration) && is_numeric($duration)) {
                $safe_durations[] = self::safe_int($duration);
            }
        }
        $safe_durations = array_slice($safe_durations, -self::MAX_TRANSPORT_SAMPLES);

        $worker_in = isset($data['worker']) && is_array($data['worker']) ? $data['worker'] : array();
        $connection_in = isset($data['connection']) && is_array($data['connection']) ? $data['connection'] : array();
        $connection_status = isset($connection_in['status']) && is_scalar($connection_in['status'])
            ? sanitize_key((string) $connection_in['status'])
            : 'not_checked';
        if (!in_array($connection_status, array('verified', 'auth_failed', 'config_incomplete', 'not_checked', 'unreachable'), true)) {
            $connection_status = 'not_checked';
        }

        return array(
            'windowStartedAt' => self::safe_int(isset($data['windowStartedAt']) ? $data['windowStartedAt'] : 0),
            'updatedAt' => self::safe_int(isset($data['updatedAt']) ? $data['updatedAt'] : 0),
            'counters' => $counters,
            'transport' => array(
                'count' => self::safe_int(isset($transport_in['count']) ? $transport_in['count'] : 0),
                'success' => self::safe_int(isset($transport_in['success']) ? $transport_in['success'] : 0),
                'failed' => self::safe_int(isset($transport_in['failed']) ? $transport_in['failed'] : 0),
                'transientFailed' => self::safe_int(isset($transport_in['transientFailed']) ? $transport_in['transientFailed'] : 0),
                'totalMs' => self::safe_int(isset($transport_in['totalMs']) ? $transport_in['totalMs'] : 0),
                'maxMs' => self::safe_int(isset($transport_in['maxMs']) ? $transport_in['maxMs'] : 0),
                'recentDurationsMs' => $safe_durations,
                'lastSuccessAt' => self::safe_int(isset($transport_in['lastSuccessAt']) ? $transport_in['lastSuccessAt'] : 0),
                'lastFailureAt' => self::safe_int(isset($transport_in['lastFailureAt']) ? $transport_in['lastFailureAt'] : 0),
                'lastTransientError' => self::safe_text(isset($transport_in['lastTransientError']) ? $transport_in['lastTransientError'] : '', 240),
                'lastHttpStatus' => self::safe_int(isset($transport_in['lastHttpStatus']) ? $transport_in['lastHttpStatus'] : 0),
            ),
            'worker' => array(
                'runs' => self::safe_int(isset($worker_in['runs']) ? $worker_in['runs'] : 0),
                'totalMs' => self::safe_int(isset($worker_in['totalMs']) ? $worker_in['totalMs'] : 0),
                'maxMs' => self::safe_int(isset($worker_in['maxMs']) ? $worker_in['maxMs'] : 0),
                'lastRunAt' => self::safe_int(isset($worker_in['lastRunAt']) ? $worker_in['lastRunAt'] : 0),
                'lastSuccessAt' => self::safe_int(isset($worker_in['lastSuccessAt']) ? $worker_in['lastSuccessAt'] : 0),
                'lastProcessed' => self::safe_int(isset($worker_in['lastProcessed']) ? $worker_in['lastProcessed'] : 0),
                'lastSent' => self::safe_int(isset($worker_in['lastSent']) ? $worker_in['lastSent'] : 0),
                'lastFailed' => self::safe_int(isset($worker_in['lastFailed']) ? $worker_in['lastFailed'] : 0),
            ),
            'connection' => array(
                'status' => $connection_status,
                'checkedAtGmt' => isset($connection_in['checkedAtGmt']) && is_scalar($connection_in['checkedAtGmt']) ? trim((string) $connection_in['checkedAtGmt']) : '',
                'httpStatus' => self::safe_int(isset($connection_in['httpStatus']) ? $connection_in['httpStatus'] : 0),
                'reason' => isset($connection_in['reason']) && is_scalar($connection_in['reason']) ? sanitize_key((string) $connection_in['reason']) : '',
            ),
        );
    }
}
