<?php
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/wp-stub/'); }
if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
if (!defined('METISBOT_AI_CONNECTOR_VERSION')) { define('METISBOT_AI_CONNECTOR_VERSION', '2.2.0'); }

$GLOBALS['metisbot_test_options'] = array();
$GLOBALS['metisbot_test_remote_post'] = null;
$GLOBALS['metisbot_test_remote_calls'] = array();

class WP_Error
{
    private $code;
    private $message;
    private $data;

    public function __construct($code = '', $message = '', $data = null)
    {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function absint($value) { return abs((int) $value); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function trailingslashit($value) { return rtrim((string) $value, "/\\") . '/'; }
function esc_url_raw($value) { return trim((string) $value); }
function wp_parse_url($value) { return parse_url((string) $value); }
function home_url($path = '') { return 'https://shop.example.test' . ($path ? '/' . ltrim((string) $path, '/') : ''); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['metisbot_test_options']) ? $GLOBALS['metisbot_test_options'][$name] : $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['metisbot_test_options'][$name] = $value; return true; }
function add_option($name, $value, $deprecated = '', $autoload = null) { if (array_key_exists($name, $GLOBALS['metisbot_test_options'])) { return false; } $GLOBALS['metisbot_test_options'][$name] = $value; return true; }
function delete_option($name) { unset($GLOBALS['metisbot_test_options'][$name]); return true; }
function wp_cache_delete($key, $group = '') { return true; }
function wp_next_scheduled($hook) { return false; }
function wp_schedule_single_event($timestamp, $hook, $args = array()) { return true; }
function wp_schedule_event($timestamp, $recurrence, $hook, $args = array()) { return true; }
function wp_clear_scheduled_hook($hook) { return true; }
function wp_unschedule_hook($hook) { return true; }
function wp_get_scheduled_event($hook) { return false; }
function rest_url($path = '') { return 'https://shop.example.test/wp-json/' . ltrim((string) $path, '/'); }
function wp_remote_post($url, $args = array()) {
    $GLOBALS['metisbot_test_remote_calls'][] = array('url' => $url, 'args' => $args);
    if (is_callable($GLOBALS['metisbot_test_remote_post'])) {
        return call_user_func($GLOBALS['metisbot_test_remote_post'], $url, $args);
    }
    return array('response' => array('code' => 200), 'body' => '{}', 'headers' => array());
}
function wp_remote_retrieve_response_code($response) {
    return is_array($response) && isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
}
function wp_remote_retrieve_body($response) {
    return is_array($response) && isset($response['body']) ? (string) $response['body'] : '';
}
function wp_remote_retrieve_header($response, $header) {
    if (!is_array($response) || empty($response['headers']) || !is_array($response['headers'])) { return ''; }
    $needle = strtolower((string) $header);
    foreach ($response['headers'] as $key => $value) {
        if (strtolower((string) $key) === $needle) { return $value; }
    }
    return '';
}
function wp_remote_request($url, $args = array()) { return wp_remote_post($url, $args); }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-' . str_pad((string) count($GLOBALS['metisbot_test_remote_calls']), 12, '0', STR_PAD_LEFT); }
function number_format_i18n($number) { return number_format((float) $number); }
function wp_hash($value) { return hash('sha256', (string) $value); }
function __($text, $domain = null) { return $text; }

final class MetisBot_AI_Lock
{
    public static $nextToken = 'probe-token';
    public static $acquireCalls = 0;
    public static $releaseCalls = array();

    public static function acquire($name, $ttl = 60)
    {
        self::$acquireCalls++;
        return self::$nextToken;
    }

    public static function release($name, $token)
    {
        self::$releaseCalls[] = array($name, $token);
        return true;
    }

    public static function resetTestState()
    {
        self::$nextToken = 'probe-token';
        self::$acquireCalls = 0;
        self::$releaseCalls = array();
    }
}

final class MetisBot_AI_Connector
{
    const OPTION_NAME = 'metisbot_ai_connector_options';

    public static function default_options()
    {
        return array(
            'self_runner_enabled' => '0',
            'webhook_max_attempts' => '3',
            'webhook_http_timeout_seconds' => '8',
            'webhook_enabled' => '1',
            'webhook_url' => 'https://metisbot.ir/api/wordpress/webhook',
            'integration_token' => 'test-token',
            'remote_policy' => array('master_enabled' => true),
            'capabilities' => array(),
        );
    }
}

final class MetisBot_Test_Wpdb
{
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $rows = array();
    public $syncRows = array();
    public $logs = array();
    public $updateCalls = array();
    public $insertCalls = array();
    public $queryCalls = array();

    public function __construct()
    {
        $this->rows = array();
        $this->syncRows = array();
    }

    public function get_charset_collate() { return ''; }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function prepare($query) {
        $args = func_get_args();
        array_shift($args);
        return array('query' => $query, 'args' => $args);
    }

    private function unpack($prepared)
    {
        if (is_array($prepared) && isset($prepared['query'])) { return array($prepared['query'], $prepared['args']); }
        return array((string) $prepared, array());
    }

    public function get_row($prepared, $output = null)
    {
        list($query, $args) = $this->unpack($prepared);
        if (strpos($query, "WHERE id=%d AND status='failed'") !== false) {
            $id = isset($args[1]) ? absint($args[1]) : absint(isset($args[0]) ? $args[0] : 0);
            foreach ($this->rows as $row) {
                if (absint($row['id']) === $id && $row['status'] === 'failed') { return $row; }
            }
        }
        return null;
    }

    public function get_results($prepared, $output = null)
    {
        list($query, $args) = $this->unpack($prepared);
        if (strpos($query, "WHERE status='failed'") !== false) {
            $rows = array_values(array_filter($this->rows, function ($row) { return $row['status'] === 'failed'; }));
            usort($rows, function ($a, $b) { return absint($a['event_cursor']) <=> absint($b['event_cursor']); });
            return $rows;
        }
        return array();
    }

    public function get_var($prepared)
    {
        list($query, $args) = $this->unpack($prepared);
        if (strpos($query, 'SELECT dedupe_key') !== false) {
            $id = isset($args[1]) ? absint($args[1]) : 0;
            $cursor = isset($args[2]) ? absint($args[2]) : 0;
            foreach ($this->rows as $row) {
                if (absint($row['id']) === $id && absint($row['event_cursor']) === $cursor) { return $row['dedupe_key']; }
            }
        }
        return null;
    }

    public function update($table, $data, $where, $format = null, $whereFormat = null)
    {
        $this->updateCalls[] = array('table' => $table, 'data' => $data, 'where' => $where);
        if ($table === $this->prefix . 'metisbot_ai_webhook_queue') {
            foreach ($this->rows as $index => $row) {
                $matches = true;
                foreach ($where as $key => $value) {
                    if (!array_key_exists($key, $row) || (string) $row[$key] !== (string) $value) { $matches = false; break; }
                }
                if ($matches) {
                    $this->rows[$index] = array_merge($row, $data);
                    return 1;
                }
            }
            return 0;
        }
        if ($table === $this->prefix . 'metisbot_ai_sync_state') {
            foreach ($this->syncRows as $index => $row) {
                $matches = true;
                foreach ($where as $key => $value) {
                    if (!array_key_exists($key, $row) || (string) $row[$key] !== (string) $value) { $matches = false; break; }
                }
                if ($matches) {
                    $this->syncRows[$index] = array_merge($row, $data);
                    return 1;
                }
            }
            return 0;
        }
        return 0;
    }

    public function insert($table, $data, $format = null)
    {
        $this->insertCalls[] = array('table' => $table, 'data' => $data);
        if ($table === $this->prefix . 'metisbot_ai_webhook_logs') { $this->logs[] = $data; }
        return 1;
    }

    public function query($prepared)
    {
        $this->queryCalls[] = $prepared;
        return 1;
    }
}

$GLOBALS['wpdb'] = new MetisBot_Test_Wpdb();

function metisbot_test_http_response($code, $body = '{}', $headers = array())
{
    return array('response' => array('code' => (int) $code), 'body' => (string) $body, 'headers' => $headers);
}

function metisbot_test_reset_environment()
{
    $GLOBALS['metisbot_test_options'] = array();
    $GLOBALS['metisbot_test_remote_post'] = null;
    $GLOBALS['metisbot_test_remote_calls'] = array();
    $GLOBALS['wpdb'] = new MetisBot_Test_Wpdb();
    MetisBot_AI_Lock::resetTestState();
}
