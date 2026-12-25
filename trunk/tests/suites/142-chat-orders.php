<?php
/**
 * Orders after a conversation (owner approval 25 Dec 2026): the conversation reference goes from the visitor's cookie to
 * the order at checkout, and a paid, refunded, cancelled or deleted order is reported over the signed connection. Off
 * until the panel's chat_orders_enabled; only orders with a reference; never personal data, products or pages.
 */
require_once __DIR__.'/../harness/load-plugin.php';

if (!function_exists('get_post_type')) { function get_post_type($id){ $p=$GLOBALS['wp_posts'][(int)$id]??null; return $p?$p->post_type:false; } }
if (!function_exists('as_unschedule_all_actions')) { function as_unschedule_all_actions($hook,$args=array(),$group=''){ $GLOBALS['cho_as_unscheduled'][]=$hook; } }

/** The parts of WC_Order this feature uses that the shared harness does not have. */
class CHO_Order extends WC_Order {
    public $cho; public $meta_saves = 0;
    public function __construct($id, $d=array()) {
        $this->cho = array_merge(array('number'=>'A-'.$id,'status'=>'processing','created'=>time(),'total'=>'2500000','currency'=>'IRT','paid'=>true,'method'=>'zarinpal','refunded'=>'0','meta'=>array()),$d);
        parent::__construct($id, array('status'=>$this->cho['status']));
        $GLOBALS['wc_orders'][$id] = $this;
    }
    public function get_order_number(){ return $this->cho['number']; }
    public function get_status(){ return $this->cho['status']; }
    public function get_total(){ return $this->cho['total']; }
    public function get_total_refunded(){ return $this->cho['refunded']; }
    public function get_currency(){ return $this->cho['currency']; }
    public function get_date_created(){ return $this->cho['created'] ? new WC_DateTime('@'.$this->cho['created']) : null; }
    public function get_date_paid(){ return $this->cho['paid'] ? new WC_DateTime('@'.$this->cho['created']) : null; }
    public function is_paid(){ return in_array($this->cho['status'], array('processing','completed'), true); }
    public function get_payment_method(){ return $this->cho['method']; }
    public function get_meta($k,$single=true){ return $this->cho['meta'][$k] ?? ''; }
    public function update_meta_data($k,$v){ $this->cho['meta'][$k] = $v; }
    public function delete_meta_data($k){ unset($this->cho['meta'][$k]); }
    public function save_meta_data(){ $this->meta_saves++; }
}

const CHO_REF = 'CfDJ8abcdefghijklmnopqrstuvwxyz0123456789_-ABCDEFGHIJKLMNOPQRSTUVWXYZ';

function cho_reset($on=true, $over=array()) {
    metisbot_test_reset_all();
    $GLOBALS['wp_current_user_can'] = false;
    $_COOKIE = array(MetisBot_AI_Chat_Orders::COOKIE => CHO_REF);
    $GLOBALS['wp_remote_handler'] = function(){ return metisbot_test_http_response(200, '{"ok":true,"counted":true,"result":"recorded"}'); };
    metisbot_test_options(array_replace_recursive(array('remote_policy'=>array('chat_orders_enabled'=>$on)), $over));
    MetisBot_AI_Chat_Orders::register(array(metisbot_test_connector(), 'chat_orders_context'));
}
function cho_order($id, $d=array(), $ref=CHO_REF) {
    $o = new CHO_Order($id, $d);
    if ($ref !== null) { $o->update_meta_data(MetisBot_AI_Chat_Orders::REFERENCE_META, time().'|'.$ref); }
    return $o;
}
function cho_jobs() { return array_values(array_filter($GLOBALS['wp_schedules'], function($e){ return $e['hook'] === MetisBot_AI_Chat_Orders::JOB_HOOK; })); }
function cho_run($job) { $GLOBALS['wp_schedules'] = array_values(array_filter($GLOBALS['wp_schedules'], function($e) use ($job){ return $e !== $job; })); do_action(MetisBot_AI_Chat_Orders::JOB_HOOK, ...$job['args']); }
function cho_sent() { return array_map(function($c){ $b=json_decode($c['args']['body'],true); return $b['order']; }, $GLOBALS['wp_remote_calls']); }

test_case('chat orders: the policy is off by default, in every spelling only explicit truth turns it on, and an expired lease turns it off', function () {
    cho_reset(false); $c = metisbot_test_connector();
    assert_same(false, MetisBot_AI_Connector::default_options()['remote_policy']['chat_orders_enabled']);
    assert_same(false, invoke_private($c, 'sanitize_remote_policy', array(array('masterEnabled'=>true)))['chat_orders_enabled'], 'a platform without the feature sends nothing');
    assert_same(true, invoke_private($c, 'sanitize_remote_policy', array(array('chatOrdersEnabled'=>true)))['chat_orders_enabled']);
    assert_same(false, $c->chat_orders_context()['enabled']);
    assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'context'));
    cho_reset(true); $context = $c->chat_orders_context();
    assert_same(true, $context['enabled']); assert_same('test-token', $context['token']);
    assert_same(MetisBot_AI_Connector::VERSION, $context['version']);
    cho_reset(true, array('remote_policy'=>array('expires_at_gmt'=>gmdate('c', time()-30*86400))));
    assert_same(false, $c->chat_orders_context()['enabled'], 'expired lease');
    cho_reset(true, array('integration_token'=>'')); assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'context'), 'not paired');

});

test_case('chat orders: the widget tag asks for the reference only while it is on, and only that tag', function () {
    cho_reset(true); $tag = '<script src="https://x/boot.js"></script>';
    assert_same('<script data-metisbot-chat-orders="1" src="https://x/boot.js"></script>', MetisBot_AI_Chat_Orders::filter_script_tag($tag, MetisBot_AI_Connector::HANDLE));
    assert_same($tag, MetisBot_AI_Chat_Orders::filter_script_tag($tag, 'other'));
    assert_contains('data-metisbot-chat-orders="1"', apply_filters('script_loader_tag', $tag, MetisBot_AI_Connector::HANDLE, 'https://x/boot.js'));
    cho_reset(false);
    assert_same($tag, MetisBot_AI_Chat_Orders::filter_script_tag($tag, MetisBot_AI_Connector::HANDLE));
});

test_case('chat orders: switching it changes the cached-page fingerprint; off keeps the fingerprint every site already has', function () {
    cho_reset(false); $c = metisbot_test_connector(); $off = invoke_private($c, 'get_options'); $on = $off; $on['remote_policy']['chat_orders_enabled'] = true;
    $legacy = $off; unset($legacy['remote_policy']);
    assert_same(invoke_private($c, 'widget_cache_fingerprint', array($legacy)), invoke_private($c, 'widget_cache_fingerprint', array($off)));
    assert_true(invoke_private($c, 'widget_cache_fingerprint', array($on)) !== invoke_private($c, 'widget_cache_fingerprint', array($off)));
});

test_case('chat orders: classic checkout copies a well-formed cookie to the order; a malformed one, staff or an off switch copies nothing', function () {
    cho_reset(); $o = new CHO_Order(10);
    do_action('woocommerce_checkout_create_order', $o, array());
    assert_matches('/^[0-9]{10}\|'.CHO_REF.'$/', $o->get_meta(MetisBot_AI_Chat_Orders::REFERENCE_META)); assert_same(0, $o->meta_saves, 'WooCommerce saves the order itself');
    foreach (array('', 'short', str_repeat('a', 401), CHO_REF.'<script>', CHO_REF."\n", CHO_REF.' ; x', array(CHO_REF)) as $bad) {
        $_COOKIE[MetisBot_AI_Chat_Orders::COOKIE] = $bad; $o = new CHO_Order(11);
        assert_false(MetisBot_AI_Chat_Orders::attach_reference($o)); assert_same(array(), $o->cho['meta'], var_export($bad, true));
    }
    unset($_COOKIE[MetisBot_AI_Chat_Orders::COOKIE]); assert_false(MetisBot_AI_Chat_Orders::attach_reference(new CHO_Order(12)));
    cho_reset(); $GLOBALS['wp_current_user_can'] = true; assert_true(invoke_private_static('MetisBot_AI_Chat_Orders', 'is_shop_staff'));
    assert_false(MetisBot_AI_Chat_Orders::attach_reference(new CHO_Order(13)), 'an order by shop staff');
    cho_reset(false); assert_false(MetisBot_AI_Chat_Orders::attach_reference(new CHO_Order(14)), 'switched off');
    assert_false(MetisBot_AI_Chat_Orders::attach_reference(null));
});

test_case('chat orders: the checkout block saves the reference on its existing order', function () {
    cho_reset(); $o = new CHO_Order(20);
    do_action('woocommerce_store_api_checkout_update_order_meta', $o);
    assert_same(1, $o->meta_saves); assert_contains(CHO_REF, $o->get_meta(MetisBot_AI_Chat_Orders::REFERENCE_META));
    $_COOKIE = array(); $o = new CHO_Order(21); MetisBot_AI_Chat_Orders::attach_reference_and_save($o); assert_same(0, $o->meta_saves);
});

test_case('chat orders: a paid order is reported once, signed, with order facts only', function () {
    cho_reset(); $o = cho_order(30, array('number'=>'#1030'));
    do_action('woocommerce_order_status_changed', 30, 'pending', 'processing', $o); do_action('woocommerce_payment_complete', 30);
    assert_count(1, cho_jobs(), 'the events of one checkout end in one job'); assert_same(array(30, 1, ''), cho_jobs()[0]['args']);
    cho_run(cho_jobs()[0]);
    assert_count(1, $GLOBALS['wp_remote_calls']); $call = $GLOBALS['wp_remote_calls'][0];
    assert_same('https://metisbot.ir/api/integrations/wordpress/chat-orders', $call['url']);
    assert_same(metisbot_test_v2_signature($call['url'], $call['args']['headers'], $call['args']['body']), $call['args']['headers']['X-MetisBot-Signature-V2']);
    $sent = cho_sent()[0];
    assert_same(array('id','number','currency','total','refunded','ordered_at','state','snapshot_ms','reference'), array_keys($sent), 'nothing else leaves the shop');
    assert_same(30, $sent['id']); assert_same('#1030', $sent['number']); assert_same('IRT', $sent['currency']); assert_same('2500000.0000', $sent['total']); assert_same('0.0000', $sent['refunded']); assert_same('paid', $sent['state']); assert_same(CHO_REF, $sent['reference']);
    foreach (array('ali@example.test','912','Ali','items','address') as $personal) assert_not_contains($personal, $call['args']['body']);
    assert_same('paid|2500000.0000|0.0000', $o->get_meta(MetisBot_AI_Chat_Orders::REPORTED_META));
    MetisBot_AI_Chat_Orders::run_job(30); assert_count(1, $GLOBALS['wp_remote_calls'], 'the same state is not sent again');
});

test_case('chat orders: an order without a reference, a renewal copy and an unpaid order are never sent', function () {
    cho_reset(); cho_order(40, array(), null); do_action('woocommerce_order_status_changed', 40); assert_count(0, cho_jobs());
    $copy = cho_order(41); $copy->cho['meta'][MetisBot_AI_Chat_Orders::REFERENCE_META] = (time()-86400).'|'.CHO_REF;
    assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'stored_reference', array($copy)), 'a renewal copies the meta of the first order');
    do_action('woocommerce_order_status_changed', 41); assert_count(0, cho_jobs());
    $unpaid = cho_order(42, array('status'=>'pending','paid'=>false)); do_action('woocommerce_order_status_changed', 42); cho_run(cho_jobs()[0]); assert_count(0, $GLOBALS['wp_remote_calls']);
    $GLOBALS['wc_order_throw_ids'] = array(43); assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'tracked_order', array(43)));
    assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'tracked_order', array('x'))); assert_null(invoke_private_static('MetisBot_AI_Chat_Orders', 'tracked_order', array(999)));
});

test_case('chat orders: what counts as paid (order_state)', function () {
    cho_reset();
    foreach (array(
        array('processing', true, 'zarinpal', 'paid'), array('completed', true, 'cod', 'paid'), array('processing', false, 'cod', 'cancelled'), array('processing', false, 'zarinpal', 'paid'),
        array('shipped', true, 'zarinpal', 'paid'), array('on-hold', false, 'bacs', 'cancelled'), array('pending', true, 'x', 'cancelled'), array('cancelled', true, 'x', 'cancelled'),
        array('failed', true, 'x', 'cancelled'), array('trash', true, 'x', 'cancelled'), array('checkout-draft', false, 'x', 'cancelled'), array('refunded', true, 'x', 'refunded')
    ) as $case) assert_same($case[3], MetisBot_AI_Chat_Orders::order_state(new CHO_Order(50, array('status'=>$case[0],'paid'=>$case[1],'method'=>$case[2]))), implode(' ', array_map('strval', $case)));
});

test_case('chat orders: refund, refund deleted, cancel, trash, untrash and delete of a counted order are each reported', function () {
    cho_reset(); $o = cho_order(60); MetisBot_AI_Chat_Orders::run_job(60);
    $step = function($hook, $args, $change) use ($o) {
        foreach ($change as $k=>$v) $o->cho[$k] = $v; set_private_static_scheduled(); do_action($hook, ...$args);
        $jobs = cho_jobs(); assert_count(1, $jobs, $hook); cho_run($jobs[0]); $sent = cho_sent(); return end($sent);
    };
    $r = $step('woocommerce_order_refunded', array(60, 61), array('refunded'=>'500000')); assert_same('paid', $r['state']); assert_same('500000.0000', $r['refunded']);
    $r = $step('woocommerce_refund_deleted', array(61, 60), array('refunded'=>'0')); assert_same('0.0000', $r['refunded']);
    $r = $step('woocommerce_order_status_changed', array(60, 'processing', 'cancelled', $o), array('status'=>'cancelled')); assert_same('cancelled', $r['state']);
    $r = $step('woocommerce_order_status_changed', array(60, 'cancelled', 'processing', $o), array('status'=>'processing')); assert_same('paid', $r['state']);
    $r = $step('woocommerce_trash_order', array(60), array('status'=>'trash')); assert_same('cancelled', $r['state']);
    $r = $step('woocommerce_untrash_order', array(60), array('status'=>'processing')); assert_same('paid', $r['state']);
    $GLOBALS['wp_posts'][60] = (object)array('ID'=>60,'post_type'=>'shop_order');
    $r = $step('trashed_post', array(60), array('status'=>'trash')); assert_same('cancelled', $r['state']);
    $r = $step('untrashed_post', array(60), array('status'=>'completed')); assert_same('paid', $r['state']);
    set_private_static_scheduled(); do_action('woocommerce_before_delete_order', 60, $o); unset($GLOBALS['wc_orders'][60]);
    $jobs = cho_jobs(); assert_count(1, $jobs); cho_run($jobs[0]); $sent = cho_sent(); $r = end($sent);
    assert_same('cancelled', $r['state'], 'a deleted order is reported from the job itself'); assert_same(60, $r['id']);
});
function set_private_static_scheduled() { $p = new ReflectionProperty('MetisBot_AI_Chat_Orders', 'scheduled'); $p->setAccessible(true); $p->setValue(null, array()); }

test_case('chat orders: other posts, and deleting an order MetisBot never counted, report nothing', function () {
    cho_reset(); cho_order(70);
    $GLOBALS['wp_posts'][70] = (object)array('ID'=>70,'post_type'=>'post');
    do_action('trashed_post', 70); do_action('before_delete_post', 70); assert_count(0, cho_jobs());
    $GLOBALS['wp_posts'][70]->post_type = 'shop_order';
    MetisBot_AI_Chat_Orders::post_deleted(70); MetisBot_AI_Chat_Orders::order_deleted(70); assert_count(0, cho_jobs(), 'never reported');
    MetisBot_AI_Chat_Orders::post_changed(70); assert_count(1, cho_jobs());
});

test_case('chat orders: an order the platform does not count is not reported again, even after a refund', function () {
    cho_reset(); $o = cho_order(80);
    $GLOBALS['wp_remote_handler'] = function(){ return metisbot_test_http_response(200, '{"ok":true,"counted":false,"result":"outside_window"}'); };
    MetisBot_AI_Chat_Orders::run_job(80); assert_same(MetisBot_AI_Chat_Orders::NOT_COUNTED, $o->get_meta(MetisBot_AI_Chat_Orders::REPORTED_META));
    $o->cho['refunded'] = '100'; MetisBot_AI_Chat_Orders::run_job(80); assert_count(1, $GLOBALS['wp_remote_calls']);
});

test_case('chat orders: a server error or no answer is tried again later with a fresh report; a refusal is final; retries end (retry_delays)', function () {
    cho_reset(); $o = cho_order(90); $answer = metisbot_test_http_response(503, '{}', array('retry-after'=>'900'));
    $GLOBALS['wp_remote_handler'] = function() use (&$answer){ return $answer; };
    MetisBot_AI_Chat_Orders::run_job(90); $jobs = cho_jobs(); assert_count(1, $jobs); assert_same(array(90, 2, ''), $jobs[0]['args']); assert_true($jobs[0]['timestamp'] >= time() + 895, 'waits as long as asked');
    assert_same('', invoke_private_static('MetisBot_AI_Chat_Orders', 'reported', array($o)), 'not marked as sent');
    foreach (array(metisbot_test_http_response(409, '{"error":"connector_policy_disabled","action":"drop"}'), metisbot_test_http_response(400, '{"error":"invalid_connector_payload","action":"drop"}'), metisbot_test_http_response(404, '{}')) as $final) {
        cho_reset(); cho_order(91); $answer = $final; $GLOBALS['wp_remote_handler'] = function() use (&$answer){ return $answer; };
        MetisBot_AI_Chat_Orders::run_job(91); assert_count(1, $GLOBALS['wp_remote_calls']); assert_count(0, cho_jobs());
    }
    cho_reset(); cho_order(92); $GLOBALS['wp_remote_handler'] = function(){ return new WP_Error('http_request_failed', 'timeout'); };
    $delays = invoke_private_static('MetisBot_AI_Chat_Orders', 'retry_delays'); assert_count(7, $delays);
    MetisBot_AI_Chat_Orders::run_job(92, 7); assert_same(8, cho_jobs()[0]['args'][1]);
    $GLOBALS['wp_schedules'] = array(); MetisBot_AI_Chat_Orders::run_job(92, 8); assert_count(0, cho_jobs(), 'given up after the last delay');
    cho_reset(false); cho_order(93); MetisBot_AI_Chat_Orders::run_job(93); assert_count(0, $GLOBALS['wp_remote_calls'], 'switched off meanwhile');
    cho_reset(); MetisBot_AI_Chat_Orders::run_job(94, 1, 'not json'); assert_count(0, $GLOBALS['wp_remote_calls']);
});

test_case('chat orders: odd order values make no report or a clean one (report, amount, signature)', function () {
    cho_reset();
    assert_null(MetisBot_AI_Chat_Orders::report(cho_order(100, array('currency'=>'')))); assert_null(MetisBot_AI_Chat_Orders::report(cho_order(101, array('number'=>''))));
    $r = MetisBot_AI_Chat_Orders::report(cho_order(102, array('number'=>'<b>'.str_repeat('۱', 60).'</b>', 'total'=>'12.5', 'currency'=>'usd')));
    assert_same(str_repeat('۱', 40), $r['number']); assert_same('12.5000', $r['total']); assert_same('USD', $r['currency']); assert_true($r['snapshot_ms'] > 1700000000000);
    assert_same('0.0000', invoke_private_static('MetisBot_AI_Chat_Orders', 'amount', array('-5'))); assert_same('0.0000', invoke_private_static('MetisBot_AI_Chat_Orders', 'amount', array('x')));
    assert_same('refunded', invoke_private_static('MetisBot_AI_Chat_Orders', 'signature', array(array('state'=>'refunded','total'=>'1','refunded'=>'1'))));
});

test_case('chat orders: the personal data eraser forgets the reference, a counted order still reports a refund by its id', function () {
    cho_reset(); $o = cho_order(110); MetisBot_AI_Chat_Orders::run_job(110);
    do_action('woocommerce_privacy_remove_order_personal_data', $o); assert_same('', $o->get_meta(MetisBot_AI_Chat_Orders::REFERENCE_META));
    assert_true(invoke_private_static('MetisBot_AI_Chat_Orders', 'is_counted_by_platform', array($o)));
    $o->cho['status'] = 'refunded'; MetisBot_AI_Chat_Orders::run_job(110); $r = cho_sent()[1]; assert_same('refunded', $r['state']); assert_same('', $r['reference']);
    MetisBot_AI_Chat_Orders::forget_reference(null);
});

test_case('chat orders: jobs use Action Scheduler or WP-Cron and go away on deactivation and uninstall; send needs an encodable body; remember keeps order hooks quiet', function () {
    cho_reset(); cho_order(120); MetisBot_AI_Chat_Orders::order_changed(120); MetisBot_AI_Chat_Orders::refund_deleted(1, 120); assert_count(1, cho_jobs());
    $GLOBALS['wp_schedule_single_handler'] = function(){ return false; };
    assert_false(invoke_private_static('MetisBot_AI_Chat_Orders', 'schedule', array(array(1, 1, ''), 0))); $GLOBALS['wp_schedule_single_handler'] = null;
    MetisBot_AI_Chat_Orders::unschedule(); assert_count(0, cho_jobs());
    MetisBot_AI_Chat_Orders::order_changed(120); set_private_static_scheduled(); MetisBot_AI_Chat_Orders::order_changed(120); assert_true(count(cho_jobs()) >= 1);
    MetisBot_AI_Connector::deactivate(); assert_count(0, cho_jobs());
    assert_contains(MetisBot_AI_Chat_Orders::JOB_HOOK, file_get_contents(__DIR__.'/../../uninstall.php'));
    $GLOBALS['wp_json_encode_handler'] = function(){ return false; };
    assert_true(is_wp_error(invoke_private_static('MetisBot_AI_Chat_Orders', 'send', array(array(), metisbot_test_connector()->chat_orders_context())))); $GLOBALS['wp_json_encode_handler'] = null;
    $o = cho_order(121); invoke_private_static('MetisBot_AI_Chat_Orders', 'remember', array($o, 'x')); assert_same(1, $o->meta_saves);
});

exit(run_registered_tests());
