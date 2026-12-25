<?php
/**
 * Orders after a conversation («سفارش‌های بعد از گفتگو», owner approval 25 Dec 2026).
 *
 * MetisBot shows the shop owner how many paid orders, and what amount, came within three days after a chat. It never
 * says that the chat caused the sale. Off until the shop owner switches it on in the MetisBot panel (the policy
 * chat_orders_enabled of the signed connection), and then:
 *
 * 1. The widget's loader keeps an encrypted conversation reference in this site's own cookie after the visitor wrote
 *    (only when this file's attribute is on the widget's script tag). Only the MetisBot server can read it.
 * 2. At checkout that reference is copied onto the order as hidden order meta. Orders without one are never reported.
 * 3. When such an order is paid, refunded, cancelled or deleted, a background job reads the order again and reports it
 *    over the signed connection: order id and number, currency, total, refunded amount, time, state and the reference.
 *    Never a product, name, address, email, phone, IP address or visited page. Orders placed by shop staff are skipped.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Chat_Orders
{
    const JOB_HOOK = 'metisbot_ai_send_chat_order';
    const JOB_GROUP = 'metisbot-ai';
    const COOKIE = 'metisbot_chat_ref';
    const REFERENCE_PATTERN = '/^[A-Za-z0-9_-]{40,400}$/D';
    const REFERENCE_META = '_metisbot_chat_order';
    const REPORTED_META = '_metisbot_chat_order_sent';
    const NOT_COUNTED = 'not_counted';
    const SCRIPT_HANDLE = 'metisbot-ai-widget-loader';
    const ENDPOINT_PATH = '/api/integrations/wordpress/chat-orders';
    const TIMEOUT_SECONDS = 8;
    /** Waits a little, so the events of one checkout or refund end in one report. */
    const FIRST_DELAY_SECONDS = 15;
    /** An order created this long after its reference was stored is a copy (a subscription renewal, a duplicate). */
    const COPY_TOLERANCE_SECONDS = 600;

    /** @var callable|null returns array(enabled, token, integration_id, version) */
    private static $context_provider = null;

    /** @var array<int,int> order id => when a job was last scheduled in this request */
    private static $scheduled = array();

    public static function register($context_provider)
    {
        self::$context_provider = is_callable($context_provider) ? $context_provider : null;
        self::$scheduled = array();
        add_filter('script_loader_tag', array(__CLASS__, 'filter_script_tag'), 20, 2);
        add_action('woocommerce_checkout_create_order', array(__CLASS__, 'attach_reference'), 20, 1);
        add_action('woocommerce_store_api_checkout_update_order_meta', array(__CLASS__, 'attach_reference_and_save'), 20, 1);
        add_action('woocommerce_payment_complete', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('woocommerce_order_refunded', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('woocommerce_refund_deleted', array(__CLASS__, 'refund_deleted'), 20, 2);
        add_action('woocommerce_trash_order', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('woocommerce_untrash_order', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('trashed_post', array(__CLASS__, 'post_changed'), 20, 1);
        add_action('untrashed_post', array(__CLASS__, 'post_changed'), 20, 1);
        add_action('woocommerce_before_delete_order', array(__CLASS__, 'order_deleted'), 20, 1);
        add_action('before_delete_post', array(__CLASS__, 'post_deleted'), 20, 1);
        add_action('woocommerce_privacy_remove_order_personal_data', array(__CLASS__, 'forget_reference'), 20, 1);
        add_action(self::JOB_HOOK, array(__CLASS__, 'run_job'), 10, 3);
    }

    /** The connection when the shop owner's switch is on, otherwise null. A 32-bit PHP cannot hold the report's time. */
    private static function context()
    {
        if (self::$context_provider === null || PHP_INT_SIZE < 8) {
            return null;
        }
        $context = call_user_func(self::$context_provider);
        return is_array($context) && !empty($context['enabled']) && !empty($context['token']) && !empty($context['integration_id'])
            ? $context
            : null;
    }

    // ------------------------------------------------------------------ the page and the checkout

    /** Asks the widget's loader for the conversation reference. Per site, not per visitor, so page caches keep it right. */
    public static function filter_script_tag($tag, $handle)
    {
        if ($handle !== self::SCRIPT_HANDLE || !is_string($tag) || self::context() === null) {
            return $tag;
        }
        return str_replace(' src=', ' data-metisbot-chat-orders="1" src=', $tag);
    }

    /** Classic checkout: WooCommerce saves the order right after this hook. */
    public static function attach_reference($order)
    {
        if (!is_object($order) || !method_exists($order, 'update_meta_data')) {
            return false;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Matched against a strict pattern below; an opaque value.
        $reference = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? $_COOKIE[self::COOKIE] : '';
        if ($reference === '' || !preg_match(self::REFERENCE_PATTERN, $reference) || self::context() === null || self::is_shop_staff()) {
            return false;
        }
        $order->update_meta_data(self::REFERENCE_META, time() . '|' . $reference);
        return true;
    }

    /** Checkout block (Store API): the order already exists, so the meta is saved here. */
    public static function attach_reference_and_save($order)
    {
        if (self::attach_reference($order) && method_exists($order, 'save_meta_data') && (int) $order->get_id() > 0) {
            $order->save_meta_data();
        }
    }

    private static function is_shop_staff()
    {
        return current_user_can('manage_woocommerce') || current_user_can('edit_shop_orders');
    }

    /** array(placed_at, reference), or null for an order that did not come after a chat (or is a copy of one). */
    private static function stored_reference($order)
    {
        $value = $order->get_meta(self::REFERENCE_META, true);
        if (!is_string($value) || !preg_match('/^([0-9]{10})\|(.*)$/D', $value, $match) || !preg_match(self::REFERENCE_PATTERN, $match[2])) {
            return null;
        }
        $created = $order->get_date_created();
        if (is_object($created) && method_exists($created, 'getTimestamp') && $created->getTimestamp() > (int) $match[1] + self::COPY_TOLERANCE_SECONDS) {
            return null;
        }
        return array((int) $match[1], $match[2]);
    }

    /** WooCommerce's personal data eraser anonymises the order: the conversation reference goes too. */
    public static function forget_reference($order)
    {
        if (is_object($order) && method_exists($order, 'delete_meta_data')) {
            $order->delete_meta_data(self::REFERENCE_META);
            $order->save_meta_data();
        }
    }

    // ------------------------------------------------------------------ order events

    public static function order_changed($order_id)
    {
        $order = self::tracked_order($order_id);
        if ($order === null || self::context() === null) {
            return;
        }
        $id = (int) $order->get_id();
        $now = time();
        if (isset(self::$scheduled[$id]) && $now - self::$scheduled[$id] < (int) (self::FIRST_DELAY_SECONDS / 3)) {
            return;
        }
        if (self::schedule(array($id, 1, ''), self::FIRST_DELAY_SECONDS)) {
            self::$scheduled[$id] = $now;
        }
    }

    public static function refund_deleted($refund_id, $order_id)
    {
        self::order_changed($order_id);
    }

    /** The orders list of a store without high-performance order storage trashes the order's post. */
    public static function post_changed($post_id)
    {
        if (function_exists('get_post_type') && get_post_type($post_id) === 'shop_order') {
            self::order_changed($post_id);
        }
    }

    public static function post_deleted($post_id)
    {
        if (function_exists('get_post_type') && get_post_type($post_id) === 'shop_order') {
            self::order_deleted($post_id);
        }
    }

    /** The order is about to disappear, so its last report travels with the job. */
    public static function order_deleted($order_id)
    {
        $order = self::tracked_order($order_id);
        if ($order === null || self::context() === null || !self::is_counted_by_platform($order)) {
            return;
        }
        $report = self::report($order);
        if ($report === null) {
            return;
        }
        $report['state'] = 'cancelled';
        $json = wp_json_encode($report);
        if (is_string($json)) {
            self::schedule(array((int) $order->get_id(), 1, $json), 0);
        }
    }

    /** The order when it carries a reference or was reported before; null for every other order and for refunds. */
    private static function tracked_order($order_id)
    {
        if (!is_scalar($order_id) || (int) $order_id <= 0 || !function_exists('wc_get_order')) {
            return null;
        }
        try {
            $order = wc_get_order((int) $order_id);
            if (!is_object($order) || !method_exists($order, 'get_order_number') || !method_exists($order, 'get_total_refunded')) {
                return null;
            }
            return self::stored_reference($order) !== null || self::is_counted_by_platform($order) ? $order : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function reported($order)
    {
        $value = $order->get_meta(self::REPORTED_META, true);
        return is_string($value) ? $value : '';
    }

    /** True when MetisBot counted this order at some point, so a later refund or cancellation matters. */
    private static function is_counted_by_platform($order)
    {
        $reported = self::reported($order);
        return $reported !== '' && $reported !== self::NOT_COUNTED;
    }

    // ------------------------------------------------------------------ the report

    /**
     * paid, refunded or cancelled. Paid needs WooCommerce's own payment date: cash on delivery gets it when the order is
     * completed. A gateway that never sets the date counts once the order has a paid status (cash on delivery does not).
     */
    public static function order_state($order)
    {
        $status = (string) $order->get_status();
        if ($status === 'refunded') {
            return 'refunded';
        }
        if (in_array($status, array('cancelled', 'failed', 'pending', 'checkout-draft', 'auto-draft', 'draft', 'trash'), true)) {
            return 'cancelled';
        }
        if ($order->get_date_paid()) {
            return 'paid';
        }
        return $order->is_paid() && $order->get_payment_method() !== 'cod' ? 'paid' : 'cancelled';
    }

    /** What is sent about an order; null when it cannot be described. The time is read first, so it is never too new. */
    public static function report($order)
    {
        $snapshot_ms = (int) floor(microtime(true) * 1000);
        $stored = self::stored_reference($order);
        $created = $order->get_date_created();
        $ordered_at = $stored !== null ? $stored[0] : (is_object($created) ? (int) $created->getTimestamp() : 0);
        $number = trim(wp_strip_all_tags((string) $order->get_order_number()));
        $currency = strtoupper(trim((string) $order->get_currency()));
        if ($ordered_at <= 0 || $number === '' || $currency === '') {
            return null;
        }
        return array(
            'id'          => (int) $order->get_id(),
            'number'      => function_exists('mb_substr') ? mb_substr($number, 0, 40) : substr($number, 0, 40),
            'currency'    => $currency,
            'total'       => self::amount($order->get_total()),
            'refunded'    => self::amount($order->get_total_refunded()),
            'ordered_at'  => $ordered_at,
            'state'       => self::order_state($order),
            'snapshot_ms' => $snapshot_ms,
            'reference'   => $stored !== null ? $stored[1] : '',
        );
    }

    private static function amount($value)
    {
        return number_format(is_numeric($value) ? max(0, (float) $value) : 0, 4, '.', '');
    }

    /** The part of a report that matters for the count; the same one is not sent twice. */
    private static function signature($report)
    {
        return $report['state'] === 'paid' ? 'paid|' . $report['total'] . '|' . $report['refunded'] : $report['state'];
    }

    // ------------------------------------------------------------------ the job

    /** Seconds until the next try, by the number of the try that failed; then it is given up. */
    private static function retry_delays()
    {
        return array(60, 300, 900, 3600, 7200, 21600, 43200);
    }

    public static function run_job($order_id, $attempt = 1, $final_report = '')
    {
        $context = self::context();
        if ($context === null) {
            return;
        }
        $attempt = max(1, absint($attempt));
        $order = null;
        if (is_string($final_report) && $final_report !== '') {
            $report = json_decode($final_report, true);
        } else {
            $order = self::tracked_order($order_id);
            $report = $order !== null ? self::report($order) : null;
            if ($report === null || self::reported($order) === self::NOT_COUNTED) {
                return;
            }
            // An order that was never counted is worth a report only once it is paid.
            if (self::signature($report) === self::reported($order) || ($report['state'] !== 'paid' && !self::is_counted_by_platform($order))) {
                return;
            }
        }
        if (!is_array($report)) {
            return;
        }

        $response = self::send($report, $context);
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            if ($order !== null) {
                $answer = json_decode((string) wp_remote_retrieve_body($response), true);
                $counted = is_array($answer) && !empty($answer['counted']);
                self::remember($order, $counted || self::is_counted_by_platform($order) ? self::signature($report) : self::NOT_COUNTED);
            }
            return;
        }
        // A policy, plan or content refusal is final; a failed connection, a full queue or a server error is not.
        $retryable = $code === 0 || $code === 401 || $code === 408 || $code === 429 || $code >= 500;
        $delays = self::retry_delays();
        if (!$retryable || MetisBot_AI_Platform::drop_reason($response) !== '' || !isset($delays[$attempt - 1])) {
            return;
        }
        $meta = MetisBot_AI_Platform::failure_meta($response);
        $wait = isset($meta['retryAfter']) ? absint($meta['retryAfter']) : 0;
        self::schedule(array((int) $order_id, $attempt + 1, is_string($final_report) ? $final_report : ''), max($delays[$attempt - 1], $wait));
    }

    /** save_meta_data() alone: no order-updated hooks run, so nothing else reacts to this note. */
    private static function remember($order, $value)
    {
        $order->update_meta_data(self::REPORTED_META, $value);
        $order->save_meta_data();
    }

    private static function send($report, $context)
    {
        $url = MetisBot_AI_Platform::endpoint('', self::ENDPOINT_PATH);
        $body = wp_json_encode(array('order' => $report));
        if ($url === '' || !is_string($body)) {
            return new WP_Error('metisbot_invalid_endpoint', 'The order report could not be prepared.');
        }
        $response = MetisBot_AI_Platform::post($url, array(
            'timeout'  => self::TIMEOUT_SECONDS,
            'blocking' => true,
            'headers'  => array_merge(array(
                'Content-Type'              => 'application/json; charset=utf-8',
                'X-MetisBot-Site'           => home_url('/'),
                'X-MetisBot-Plugin'         => $context['version'],
                'X-MetisBot-Integration-Id' => $context['integration_id'],
            ), MetisBot_AI_Platform::signed_headers($url, $body, $context['token'], $context['integration_id'])),
            'body'     => $body,
        ), true);
        MetisBot_AI_Platform::note_protocol($response);
        return $response;
    }

    /**
     * One background job, in WooCommerce's Action Scheduler or WP-Cron. Not skipped when another job of the order is
     * waiting or running: a running one may have read the order before this change. A second report changes nothing.
     */
    private static function schedule($args, $delay)
    {
        $when = time() + max(0, (int) $delay);
        if (function_exists('as_schedule_single_action') && as_schedule_single_action($when, self::JOB_HOOK, $args, self::JOB_GROUP)) {
            return true;
        }
        return wp_schedule_single_event($when, self::JOB_HOOK, $args) !== false;
    }

    /** Plugin switched off or removed: waiting reports go. */
    public static function unschedule()
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::JOB_HOOK, array(), self::JOB_GROUP);
        }
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(self::JOB_HOOK);
        }
    }
}
