<?php
/**
 * Bug hunt 5 C1 (17 Dec 2026, BUGHUNT5_C1.md): connector edges found by reading the plugin and MetisBot side by side.
 * Each test was red on main b59fa21 before its fix.
 */
require_once __DIR__.'/../harness/load-plugin.php';

const BH5_INTEGRATION = '3f2504e0-4f89-41d3-9a0c-0305e82c3302';

if(!function_exists('as_unschedule_all_actions')){function as_unschedule_all_actions($hook,$args=array(),$group=''){$GLOBALS['bh5_as_unscheduled'][]=array($hook,$args,$group);return null;}}
if(!function_exists('is_network_admin')){function is_network_admin(){return !empty($GLOBALS['bh5_network_admin']);}}
/** WooCommerce returns this class (not a WC_Order) for the id of a refund; it has no billing data. */
if(!class_exists('WC_Order_Refund')){class WC_Order_Refund { private $id; public function __construct($id){$this->id=$id;} public function get_id(){return $this->id;} public function get_parent_id(){return 1;} }}

function bh5_reset($over=array()){metisbot_test_reset_all();$_GET=array();$_POST=array();$_SERVER['REQUEST_METHOD']='GET';$GLOBALS['bh5_as_unscheduled']=array();$GLOBALS['bh5_network_admin']=false;return metisbot_test_options($over);}
function bh5_c(){return metisbot_test_connector();}
function bh5_drop_floor_filter(){unset($GLOBALS['wp_filters']['metisbot_ai_webhook_cursor_floor']);}
function bh5_now_ms(){return (int) floor(microtime(true)*1000);}

// ---- BH5-C1-F5: the webhook cursor survives a site restore ----

test_case('BH5-F5 a restored counter never hands out a cursor MetisBot already saw',function(){
    bh5_reset();bh5_drop_floor_filter();
    // The counter as a backup restored it: far below the cursors already sent before the restore.
    $GLOBALS['wpdb']->counters[MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY]=5;
    $before=bh5_now_ms();
    $first=invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array());
    assert_true($first>=$before,'the cursor starts at the current time in milliseconds, got '.$first);
    $second=invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array());
    assert_true($second>$first,'every cursor is larger than the one before it');
    // A second restore rewinds the table again: the next cursor is still larger than everything sent so far. A restore
    // takes far longer than the lead a burst of events gives the counter over the clock (1 ms per event); 20 ms stand in here.
    usleep(20000);
    $GLOBALS['wpdb']->counters[MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY]=5;
    $third=invoke_private_static('MetisBot_AI_Webhook_Store','next_cursor',array());
    assert_true($third>$second,'after a restore the cursor keeps growing ('.$third.' > '.$second.')');
});

test_case('BH5-F5 counter_next_at_least never goes below its floor and never repeats a value',function(){
    bh5_reset();
    $GLOBALS['wpdb']->counters['seq']=5;
    assert_same(100,MetisBot_AI_Storage::counter_next_at_least('seq',100));
    assert_same(101,MetisBot_AI_Storage::counter_next_at_least('seq',100));
    assert_same(102,MetisBot_AI_Storage::counter_next_at_least('seq',50));
    assert_same(102,$GLOBALS['wpdb']->counterValue('seq'));
    assert_same(7,MetisBot_AI_Storage::counter_next_at_least('fresh',7),'a new key starts at the floor');
});

test_case('BH5-F5 cursor_floor is the current time in milliseconds and can be filtered down to a plain counter',function(){
    bh5_reset();
    assert_same(1,MetisBot_AI_Webhook_Store::cursor_floor(),'the test harness keeps the plain counter');
    bh5_drop_floor_filter();
    $before=bh5_now_ms();$floor=MetisBot_AI_Webhook_Store::cursor_floor();$after=bh5_now_ms();
    if(PHP_INT_SIZE>=8){assert_true($floor>=$before&&$floor<=$after,'floor '.$floor.' is not the current time');}else{assert_same(1,$floor);}
});

// ---- BH5-C1 re-pair keeps the widget and remote logging switches ----

function bh5_pairing_answer(){
    $body=array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','remoteLogUrl'=>'https://metisbot.ir/api/integrations/wordpress/logs','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>'BOT-KEY','integrationAccountId'=>BH5_INTEGRATION,'connectorToken'=>'NEW-TOKEN',
        'capabilities'=>array('wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300));
    $GLOBALS['wp_remote_handler']=function($u,$a) use ($body){ return strpos($u,'pairing/exchange')!==false ? metisbot_test_http_response(200,wp_json_encode($body)) : metisbot_test_http_response(200,'{"ok":true}'); };
}
function bh5_pair($c,$code){
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>'connect_pairing_code','metisbot_ai_tab'=>'setup','metisbot_ai'=>array('pairing_code'=>$code));
    $GLOBALS['wp_throw_on_redirect']=true;
    try { $c->handle_admin_actions(); fail_test('Expected redirect'); }
    catch (RuntimeException $e) { assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage()); return $e->getMessage(); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
}
function bh5_option($c,$key){return invoke_private($c,'get_options')[$key];}

test_case('BH5 re-pairing keeps the widget and remote logging off when the administrator turned them off',function(){
    $c=bh5_reset(array('setup_completed'=>'0','integration_token'=>'','integration_account_id'=>'','webhook_url'=>'','remote_log_url'=>'','widget_enabled'=>'0','remote_logging_enabled'=>'0'));
    $c=bh5_c();bh5_pairing_answer();
    assert_contains('pairing_success=1',bh5_pair($c,'TS-PAIR-0501'));
    assert_same('1',bh5_option($c,'widget_enabled'),'the first pairing turns the widget on');
    assert_same('1',bh5_option($c,'remote_logging_enabled'),'the first pairing turns remote logging on');
    $o=MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array());$o['widget_enabled']='0';$o['remote_logging_enabled']='0';
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    bh5_pairing_answer();
    assert_contains('pairing_success=1',bh5_pair($c,'TS-PAIR-0502'));
    assert_same('0',bh5_option($c,'widget_enabled'),'a re-pair keeps the widget off');
    assert_same('0',bh5_option($c,'remote_logging_enabled'),'a re-pair keeps remote logging off');
});

// ---- BH5 order route: a refund id is not an order ----

test_case('BH5 order route answers 404 for the id of a refund instead of a server error',function(){
    bh5_reset();$GLOBALS['wc_orders'][77]=new WC_Order_Refund(77);
    $r=new WP_REST_Request('GET','/metisbot/v1/orders/77');$r->set_header('x-metisbot-key',metisbot_test_key());$r->set_param('id',77);$r->set_param('customer','buyer@example.test');
    $out=bh5_c()->rest_order($r);
    assert_instance_of('WP_Error',$out);
    assert_same('metisbot_ai_order_not_found',$out->get_error_code());
    assert_same(404,$out->get_error_data()['status']);
});

// ---- BH5 activation redirect (WordPress.org guideline) ----

test_case('BH5 a bulk activation sets no setup redirect',function(){
    bh5_reset();MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY);
    $_GET=array('activate-multi'=>'true');
    MetisBot_AI_Connector::activate();
    assert_false((bool) MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,false),'bulk activation must not redirect');
    $_GET=array();
    MetisBot_AI_Connector::activate();
    assert_same('1',MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,false),'a single activation still redirects');
});

test_case('BH5 the network admin is never taken over by the setup redirect',function(){
    bh5_reset();MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,'1',60);
    $GLOBALS['bh5_network_admin']=true;$GLOBALS['wp_throw_on_redirect']=true;
    try { bh5_c()->maybe_redirect_to_setup_wizard(); } finally { $GLOBALS['wp_throw_on_redirect']=false;$GLOBALS['bh5_network_admin']=false; }
    assert_false((bool) MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,false),'the pending redirect is dropped');
});

// ---- BH5 Action Scheduler jobs go with the plugin ----

test_case('BH5 deactivation removes the queued Action Scheduler jobs of the plugin group',function(){
    bh5_reset();
    MetisBot_AI_Connector::deactivate();
    $calls=$GLOBALS['bh5_as_unscheduled'];
    assert_true(in_array(array(MetisBot_AI_Connector::CRON_HOOK,array(),'metisbot-ai'),$calls,true),'CRON_HOOK jobs were not removed');
    assert_true(in_array(array(MetisBot_AI_Connector::QUEUE_HOOK,array(),'metisbot-ai'),$calls,true),'QUEUE_HOOK jobs were not removed');
});

test_case('BH5 uninstall removes the queued Action Scheduler jobs of the plugin group',function(){
    bh5_reset();
    if(!defined('WP_UNINSTALL_PLUGIN'))define('WP_UNINSTALL_PLUGIN',true);include dirname(__DIR__,2).'/uninstall.php';
    $calls=$GLOBALS['bh5_as_unscheduled'];
    assert_true(in_array(array('metisbot_ai_send_product_webhook',array(),'metisbot-ai'),$calls,true));
    assert_true(in_array(array('metisbot_ai_process_http_queue',array(),'metisbot-ai'),$calls,true));
    assert_same(MetisBot_AI_Connector::CRON_HOOK,'metisbot_ai_send_product_webhook');assert_same(MetisBot_AI_Connector::QUEUE_HOOK,'metisbot_ai_process_http_queue');
});

exit(run_registered_tests());
