<?php
require_once __DIR__.'/../harness/load-plugin.php';

function aa_reset($overrides=array()){
    metisbot_test_reset_all();
    $_POST=array();$_GET=array();$_SERVER['REQUEST_METHOD']='GET';
    $o=metisbot_test_options($overrides);
    return array(metisbot_test_connector(),$o);
}
function aa_post($connector,$action,$tab='dashboard',$settings=array(),$extra=array()){
    $_SERVER['REQUEST_METHOD']='POST';
    $nonce=wp_create_nonce('metisbot_ai_admin_action');
    $_POST=array_merge(array(
        'metisbot_ai_nonce'=>$nonce,
        'metisbot_ai_action'=>$action,
        'metisbot_ai_tab'=>$tab,
        'metisbot_ai'=>$settings,
    ),$extra);
    $GLOBALS['wp_throw_on_redirect']=true;
    try{$connector->handle_admin_actions();fail_test('Expected redirect');}
    catch(RuntimeException $e){assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage());return $e->getMessage();}
    finally{$GLOBALS['wp_throw_on_redirect']=false;$_POST=array();$_SERVER['REQUEST_METHOD']='GET';}
}

test_case('setup redirect consumes transient once and redirects eligible GET admin',function(){[$c,$o]=aa_reset();metisbot_test_set_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT,'1',60);$GLOBALS['wp_throw_on_redirect']=true;try{$c->maybe_redirect_to_setup_wizard();fail_test('Expected redirect');}catch(RuntimeException $e){assert_contains('tab=setup',$e->getMessage());}finally{$GLOBALS['wp_throw_on_redirect']=false;}assert_false(metisbot_test_get_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT));});

test_case('setup redirect is suppressed for POST ajax and unauthorized admins',function(){[$c,$o]=aa_reset();foreach(array('post','ajax','cap') as $case){metisbot_test_set_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT,'1',60);$_SERVER['REQUEST_METHOD']=$case==='post'?'POST':'GET';$GLOBALS['wp_doing_ajax']=$case==='ajax';$GLOBALS['wp_current_user_can']=$case!=='cap';$c->maybe_redirect_to_setup_wizard();assert_same('1',metisbot_test_get_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT));metisbot_test_delete_transient_owned(MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT);$GLOBALS['wp_doing_ajax']=false;$GLOBALS['wp_current_user_can']=true;}$_SERVER['REQUEST_METHOD']='GET';});

test_case('admin save settings runs nonce capability sanitization persistence and redirect',function(){[$c,$o]=aa_reset();$msg=aa_post($c,'save_settings','widget',array('widget_enabled'=>'1','api_key'=>'  NEWKEY  ','load_mode'=>'global','exclude_checkout'=>'1'));$saved=invoke_private($c,'get_options');assert_same('1',$saved['widget_enabled']);assert_same('NEWKEY',$saved['api_key']);assert_same('global',$saved['load_mode']);assert_contains('updated=1',$msg);assert_contains('tab=widget',$msg);});

test_case('admin invalid nonce produces no mutation and no redirect',function(){[$c,$o]=aa_reset(array('api_key'=>'OLD'));$_SERVER['REQUEST_METHOD']='POST';$_POST=array('metisbot_ai_nonce'=>'wrong','metisbot_ai_action'=>'save_settings','metisbot_ai_tab'=>'widget','metisbot_ai'=>array('api_key'=>'NEW'));$c->handle_admin_actions();assert_same('OLD',invoke_private($c,'get_options')['api_key']);assert_count(0,$GLOBALS['wp_redirects']);$_POST=array();$_SERVER['REQUEST_METHOD']='GET';});

test_case('admin action requires manage_options after valid nonce',function(){[$c,$o]=aa_reset();$_SERVER['REQUEST_METHOD']='POST';$_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>'clear_logs','metisbot_ai_tab'=>'webhooks');$GLOBALS['wp_current_user_can']=false;try{$c->handle_admin_actions();fail_test('Expected permission wp_die');}catch(RuntimeException $e){assert_contains('wp_die:',$e->getMessage());}finally{$GLOBALS['wp_current_user_can']=true;$_POST=array();$_SERVER['REQUEST_METHOD']='GET';}});

test_case('admin start initial sync creates resumable state and health redirect',function(){[$c,$o]=aa_reset();$msg=aa_post($c,'start_initial_sync','dashboard');$state=metisbot_test_get_owned('metisbot_ai_initial_sync_state',array());assert_true(is_array($state)&&!empty($state));assert_not_null(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));assert_contains('sync_started=1',$msg);assert_contains('tab=health',$msg);});

test_case('admin health action stores per-user transient and redirects to health',function(){[$c,$o]=aa_reset();$msg=aa_post($c,'run_health_check','health');$r=metisbot_test_get_transient_owned(MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX.get_current_user_id());assert_true(is_array($r));assert_array_has_key('checks',$r);assert_contains('health=1',$msg);});

test_case('admin clear logs removes local logs',function(){[$c,$o]=aa_reset();metisbot_test_set_owned(MetisBot_AI_Connector::LOG_OPTION,array(array('x'=>1)),false);$msg=aa_post($c,'clear_logs','webhooks');assert_false(metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,false));assert_contains('logs_cleared=1',$msg);});

test_case('admin send test log honors local log pipeline',function(){[$c,$o]=aa_reset(array('log_level'=>'info','local_logging_enabled'=>'1'));$msg=aa_post($c,'send_test_log','webhooks');$logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());assert_true(count($logs)>=1);assert_same('MetisBot test diagnostic log.',$logs[count($logs)-1]['message']);assert_contains('test_log=1',$msg);});

test_case('admin retry one failed queue row reuses same id and redirects success',function(){[$c,$o]=aa_reset();$GLOBALS['wpdb']->seedQueue(array('id'=>9,'event_cursor'=>5,'dedupe_key'=>'product:9','event_name'=>'product.updated','object_id'=>9,'status'=>'failed','attempts'=>5));$GLOBALS['wpdb']->seedSync(array('object_key'=>'product:9','last_cursor'=>5,'status'=>'failed'));$msg=aa_post($c,'retry_failed_item','webhooks',array(),array('queue_id'=>9));assert_count(1,$GLOBALS['wpdb']->queue);assert_same(9,$GLOBALS['wpdb']->queue[0]['id']);assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']);assert_contains('retry_success=1',$msg);});

test_case('admin retry all changes only failed rows and returns count',function(){[$c,$o]=aa_reset();$GLOBALS['wpdb']->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'a','event_name'=>'x','status'=>'failed'));$GLOBALS['wpdb']->seedQueue(array('id'=>2,'event_cursor'=>2,'dedupe_key'=>'b','event_name'=>'x','status'=>'sent'));$GLOBALS['wpdb']->seedSync(array('object_key'=>'a','last_cursor'=>1,'status'=>'failed'));$msg=aa_post($c,'retry_all_failed','webhooks');assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']);assert_same('sent',$GLOBALS['wpdb']->queue[1]['status']);assert_contains('retry_all_count=1',$msg);});


test_case('admin bulk retry surfaces database read failure as error instead of zero success',function(){
    [$c,$o]=aa_reset();
    $base=$GLOBALS['wpdb'];
    $GLOBALS['wpdb']=new class($base) {
        public $prefix; public $options; public $posts; public $terms; public $term_taxonomy; public $last_error=''; private $base;
        public function __construct($base){$this->base=$base;foreach(array('prefix','options','posts','terms','term_taxonomy') as $k)$this->{$k}=$base->{$k};}
        public function prepare(){return call_user_func_array(array($this->base,'prepare'),func_get_args());}
        public function get_var($prepared){return $this->base->get_var($prepared);}
        public function get_row($prepared,$output=null){return $this->base->get_row($prepared,$output);}
        public function get_results($prepared,$output=null){$this->last_error='injected bulk retry read failure';return false;}
    };
    $msg=aa_post($c,'retry_all_failed','webhooks');
    assert_contains('retry_failed=1',$msg);
    assert_not_contains('retry_all_count=0',$msg);
});

test_case('admin pairing success persists verified connection and redirects to health',function(){[$c,$o]=aa_reset(array('pairing_code'=>''));$body=array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>'BOT','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'NEW-TOKEN','capabilities'=>array('WordPressContentEnabled'=>true,'WooCommerceBasicEnabled'=>true,'refreshAfterSeconds'=>300),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'wooCommerceProductsEnabled'=>true,'productUpdatedEnabled'=>true,'refreshAfterSeconds'=>300,'version'=>2));$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,wp_json_encode($body));$msg=aa_post($c,'connect_pairing_code','setup',array('pairing_code'=>'PAIR-123'));$saved=invoke_private($c,'get_options');assert_same('1',$saved['setup_completed']);assert_same('BOT',$saved['api_key']);assert_same('verified',MetisBot_AI_Runtime_Diagnostics::snapshot()['connection']['status']);assert_contains('pairing_success=1',$msg);assert_contains('tab=health',$msg);});

test_case('admin pairing remote failure leaves setup incomplete and redirects back',function(){[$c,$o]=aa_reset();$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(403,'{}');$msg=aa_post($c,'connect_pairing_code','setup',array('pairing_code'=>'BAD'));$saved=invoke_private($c,'get_options');assert_same('0',$saved['setup_completed']);assert_contains('pairing_failed=1',$msg);assert_contains('tab=setup',$msg);});

exit(run_registered_tests());
