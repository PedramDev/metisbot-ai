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
                } elseif ($code === 429) {
                    // 2.3.4: the platform answered and asked this site to slow down; it is reachable.
                    MetisBot_AI_Runtime_Diagnostics::record_connection('verified', $code, 'platform_rate_limited');
                } elseif ($transient) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('unreachable', $code, 'transient_http_failure');
                }
            }
        }

        return $response;
    }

    /**
     * Connector protocol 2 (#449). The paired token is never used directly: HKDF-SHA256
     * derives an inbound key (signs requests to MetisBot) and an outbound key (what
     * MetisBot sends as X-MetisBot-Key). The v2 signature covers method, path,
     * integration id, timestamp, a single-use nonce and the body hash. Protocol 1
     * (an HMAC over "timestamp.body" with the token itself, and the token itself as
     * X-MetisBot-Key) is retired on both sides (security Q6, 16 Dec 2026): this plugin
     * never sends a v1 signature and never accepts the token itself on its REST
     * routes. MetisBot implements the same rules in ConnectorProtocol.cs; both test
     * suites pin the same vectors.
     */
    const PROTOCOL_V2 = 2;
    const PROTOCOL_INBOUND_INFO = 'metisbot-connector-v2 inbound';
    const PROTOCOL_OUTBOUND_INFO = 'metisbot-connector-v2 outbound';

    /**
     * 32 raw bytes derived from the connector token for one direction.
     */
    public static function protocol_key($token, $info)
    {
        $token = is_scalar($token) ? trim((string) $token) : '';
        if ($token === '' || !is_string($info) || $info === '') {
            return '';
        }
        return hash_hkdf('sha256', $token, 32, $info, '');
    }

    /**
     * The outbound key as 64 lowercase hex characters (what MetisBot sends on protocol 2).
     */
    public static function outbound_key($token)
    {
        $key = self::protocol_key($token, self::PROTOCOL_OUTBOUND_INFO);
        return $key === '' ? '' : bin2hex($key);
    }

    /**
     * True when $provided is the connector token's outbound key (protocol 2), which is
     * what MetisBot and the site's own self-runner send. The token itself is refused:
     * protocol 1 is retired (security Q6, 16 Dec 2026), so the master secret, which can
     * sign requests to MetisBot as this site, never has to travel. Constant time.
     */
    public static function connector_key_matches($token, $provided)
    {
        $token = is_scalar($token) ? trim((string) $token) : '';
        $provided = is_scalar($provided) ? trim((string) $provided) : '';
        if ($token === '' || $provided === '') {
            return false;
        }
        $expected = self::outbound_key($token);
        return $expected !== '' && hash_equals($expected, $provided);
    }

    const WIDGET_IDENTITY_INFO = 'metisbot.widget-identity.v1';

    /**
     * Contacts (22 Dec 2026): the signature of window.metisBotIdentity, the logged-in WordPress user the plugin
     * hands to the chat widget. Key: HMAC-SHA256('metisbot.widget-identity.v1') keyed with the connector token
     * (raw 32 bytes). Signed text: "v1\n{uid}\n{login}\n{email}\n{name}\n{registered}\n{ts}" with the values exactly
     * as in the JSON (integers in decimal). Result: base64url without padding. MetisBot verifies the same vector
     * (suite 139). Returns '' without a token.
     */
    public static function widget_identity_signature($token, $uid, $login, $email, $name, $registered, $ts)
    {
        $token = is_scalar($token) ? trim((string) $token) : '';
        if ($token === '') {
            return '';
        }
        $key = hash_hmac('sha256', self::WIDGET_IDENTITY_INFO, $token, true);
        $canonical = 'v1'
            . "\n" . (int) $uid
            . "\n" . (string) $login
            . "\n" . (string) $email
            . "\n" . (string) $name
            . "\n" . (int) $registered
            . "\n" . (int) $ts;
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $canonical, $key, true)), '+/', '-_'), '=');
    }

    /**
     * "v2\nMETHOD\npath\nintegration-id\ntimestamp\nnonce\nsha256(body)".
     */
    public static function protocol_canonical_string($method, $url, $integration_id, $timestamp, $nonce, $body)
    {
        $path = is_scalar($url) ? wp_parse_url((string) $url, PHP_URL_PATH) : '';
        return implode("\n", array(
            'v2',
            strtoupper(is_scalar($method) ? (string) $method : ''),
            strtolower(is_string($path) ? $path : ''),
            strtolower(is_scalar($integration_id) ? (string) $integration_id : ''),
            is_scalar($timestamp) ? (string) $timestamp : '',
            is_scalar($nonce) ? (string) $nonce : '',
            hash('sha256', is_scalar($body) ? (string) $body : ''),
        ));
    }

    /**
     * Signature headers for a POST to MetisBot: v2 only (timestamp, protocol, nonce,
     * v2 signature). The v1 signature is never sent: protocol 1 is retired.
     * $timestamp and $nonce are for tests; production passes null.
     */
    public static function signed_headers($url, $body, $token, $integration_id, $timestamp = null, $nonce = null)
    {
        $token = is_scalar($token) ? trim((string) $token) : '';
        $body = is_scalar($body) ? (string) $body : '';
        $timestamp = $timestamp !== null && is_scalar($timestamp) ? (string) $timestamp : (string) time();
        $nonce = $nonce !== null && is_scalar($nonce) && preg_match('/^[0-9a-f]{32}$/', (string) $nonce) ? (string) $nonce : bin2hex(random_bytes(16));
        $canonical = self::protocol_canonical_string('POST', $url, $integration_id, $timestamp, $nonce, $body);
        $headers = array(
            'X-MetisBot-Timestamp'    => $timestamp,
            'X-MetisBot-Protocol'     => (string) self::PROTOCOL_V2,
            'X-MetisBot-Nonce'        => $nonce,
            'X-MetisBot-Signature-V2' => 'v2=' . hash_hmac('sha256', $canonical, self::protocol_key($token, self::PROTOCOL_INBOUND_INFO)),
        );
        return $headers;
    }

    /**
     * 2 once MetisBot answered a v2 request with X-MetisBot-Protocol: 2, otherwise 1.
     */
    public static function confirmed_protocol()
    {
        $stored = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::PLATFORM_PROTOCOL_KEY, 1) : 1;
        return is_scalar($stored) && (int) $stored === self::PROTOCOL_V2 ? self::PROTOCOL_V2 : 1;
    }

    /**
     * Records the protocol from a signed request's answer: X-MetisBot-Protocol: 2
     * confirms protocol 2; a 401 forgets it (a server without v2 gets v1 again).
     */
    public static function note_protocol($response)
    {
        if (is_wp_error($response) || !is_array($response) || !class_exists('MetisBot_AI_Storage')) {
            return;
        }
        $header = wp_remote_retrieve_header($response, 'x-metisbot-protocol');
        if (is_scalar($header) && trim((string) $header) === (string) self::PROTOCOL_V2) {
            if (self::confirmed_protocol() !== self::PROTOCOL_V2) {
                MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_PROTOCOL_KEY, self::PROTOCOL_V2);
            }
            return;
        }
        if ((int) wp_remote_retrieve_response_code($response) === 401) {
            MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::PLATFORM_PROTOCOL_KEY);
        }
    }

    /**
     * After a pairing: the protocol the platform answered (2) is confirmed, anything
     * else starts again at "not confirmed".
     */
    public static function remember_pairing_protocol($protocol)
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return;
        }
        if (is_scalar($protocol) && (int) $protocol === self::PROTOCOL_V2) {
            MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_PROTOCOL_KEY, self::PROTOCOL_V2);
            return;
        }
        MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::PLATFORM_PROTOCOL_KEY);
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
