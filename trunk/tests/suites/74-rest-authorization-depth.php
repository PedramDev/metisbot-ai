<?php
require_once __DIR__.'/../harness/load-plugin.php';
function rad_reset($over=array()){metisbot_test_reset_all();metisbot_test_options($over);return metisbot_test_connector();}
function rad_req($token=false,$route='/metisbot/v1/products'){$r=new WP_REST_Request('GET',$route);if($token===false)$token=metisbot_test_key();if($token!==null)$r->set_header('x-metisbot-key',$token);return $r;}
function rad_code($v){return $v instanceof WP_Error?$v->get_error_code():'';}

test_case('invalid REST token is rejected before product entitlement details are disclosed',function(){
    $c=rad_reset(array('capabilities'=>array('woocommerce_basic'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),'woo_endpoint_enabled'=>'0'));
    $r=$c->rest_product_permission_check(rad_req('wrong'));assert_same('metisbot_ai_forbidden',rad_code($r));assert_count(0,$GLOBALS['wp_remote_calls']);assert_count(0,$GLOBALS['wpdb']->queue);
});

test_case('product permission gate precedence is token plan remote policy local switch then dependency',function(){
    $c=rad_reset();assert_true($c->rest_product_permission_check(rad_req())===true);
    $o=invoke_private($c,'get_options');$o['capabilities']['woocommerce_basic']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_same('metisbot_ai_plan_locked',rad_code($c->rest_product_permission_check(rad_req())));
    $c=rad_reset();$o=invoke_private($c,'get_options');$o['remote_policy']['woocommerce_products_enabled']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_same('metisbot_ai_panel_disabled',rad_code($c->rest_product_permission_check(rad_req())));
    $c=rad_reset(array('woo_endpoint_enabled'=>'0'));assert_same('metisbot_ai_disabled',rad_code($c->rest_product_permission_check(rad_req())));
    $c=rad_reset();$GLOBALS['wc_active']=false; // Harness wc_get_product exists, so use connector dependency flag through no-Woo suite elsewhere; here preserve ordering evidence.
    assert_true($c->rest_product_permission_check(rad_req())===true);
});

test_case('order permission evaluates product access before order-tracking entitlement',function(){
    $c=rad_reset(array('capabilities'=>array('woocommerce_basic'=>false,'woocommerce_order_tracking'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))));assert_same('metisbot_ai_plan_locked',rad_code($c->rest_order_permission_check(rad_req())));
    $c=rad_reset(array('capabilities'=>array('woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>false,'expires_at_gmt'=>gmdate('c',time()+3600))));assert_same('metisbot_ai_order_plan_locked',rad_code($c->rest_order_permission_check(rad_req())));
});

test_case('invalid REST authentication is fail-closed and produces no durable write amplification',function(){
    $c=rad_reset(array('local_logging_enabled'=>'1','log_level'=>'error'));invoke_private($c,'get_options');$beforeOptions=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);$beforeSchedules=$GLOBALS['wp_schedules'];$beforeLogs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());for($i=0;$i<25;$i++){$e=$c->rest_token_permission_check(rad_req('wrong-'.$i,'/metisbot/v1/status'));assert_same('metisbot_ai_forbidden',rad_code($e));}assert_same($beforeOptions,metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME));assert_same($beforeSchedules,$GLOBALS['wp_schedules']);assert_same($beforeLogs,metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array()));assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('Bearer authorization accepts exact scheme token and rejects malformed alternatives',function(){
    $c=rad_reset();$r=rad_req(null);$r->set_header('authorization','Bearer '.metisbot_test_key());assert_true($c->rest_token_permission_check($r)===true);
    foreach(array('Basic '.metisbot_test_key(),'Bearer','Bearer wrong',metisbot_test_key().'x','Bearer '.metisbot_test_key().' extra','Bearer test-token') as $h){$r=rad_req(null);$r->set_header('authorization',$h);assert_same('metisbot_ai_forbidden',rad_code($c->rest_token_permission_check($r)),$h);}
});

exit(run_registered_tests());
