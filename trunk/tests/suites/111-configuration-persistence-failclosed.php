<?php
require_once __DIR__.'/../harness/load-plugin.php';

function cpf_reset($overrides=array()) {
    metisbot_test_reset_all();
    $_POST=array(); $_GET=array(); $_SERVER['REQUEST_METHOD']='GET';
    $options=metisbot_test_options($overrides);
    return array(metisbot_test_connector(),$options);
}

function cpf_fail_connector_option_writes() {
    $GLOBALS['wp_update_option_handler']=function($name,$value,$autoload){
        if ($name===MetisBot_AI_Connector::OPTION_NAME) return false;
        return true;
    };
}

function cpf_admin_post($connector,$action,$tab,$settings=array()) {
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array(
        'metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),
        'metisbot_ai_action'=>$action,
        'metisbot_ai_tab'=>$tab,
        'metisbot_ai'=>$settings,
    );
    $GLOBALS['wp_throw_on_redirect']=true;
    try {
        $connector->handle_admin_actions();
        fail_test('Expected redirect');
    } catch (RuntimeException $e) {
        assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage());
        return $e->getMessage();
    } finally {
        $GLOBALS['wp_throw_on_redirect']=false;
        $_POST=array();
        $_SERVER['REQUEST_METHOD']='GET';
    }
}

test_case('settings save persistence failure never reports updated or starts initial sync',function(){
    [$c,$before]=cpf_reset(array(
        'widget_enabled'=>'0',
        'api_key'=>'OLD',
        'wordpress_sync_enabled'=>'0',
    ));
    cpf_fail_connector_option_writes();
    $msg=cpf_admin_post($c,'save_settings','widget',array('widget_enabled'=>'1','api_key'=>'NEW'));
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());
    assert_same('0',$after['widget_enabled']);
    assert_same('OLD',$after['api_key']);
    assert_contains('update_failed=1',$msg);
    assert_not_contains('updated=1',$msg);
    assert_false(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

test_case('pairing code persistence failure prevents remote pairing request',function(){
    [$c,$before]=cpf_reset(array('pairing_code'=>''));
    cpf_fail_connector_option_writes();
    $GLOBALS['wp_remote_calls']=array();
    $msg=cpf_admin_post($c,'connect_pairing_code','setup',array('pairing_code'=>'PAIR-FAIL'));
    assert_count(0,$GLOBALS['wp_remote_calls']);
    assert_same('',metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array())['pairing_code']);
    assert_contains('pairing_failed=1',$msg);
    assert_contains('persistence_failed=1',$msg);
    assert_not_contains('pairing_success=1',$msg);
});

test_case('pairing final credential persistence failure cannot report success or trigger sync',function(){
    [$c,$before]=cpf_reset(array('pairing_code'=>'PAIR-OK','setup_completed'=>'0','api_key'=>'OLD','integration_token'=>'OLD-TOKEN'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,wp_json_encode(array(
        'ok'=>true,
        'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook',
        'healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health',
        'apiKey'=>'NEW-KEY',
        'integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'NEW-TOKEN',
        'capabilities'=>array('WordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),
        'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),
    )));
    cpf_fail_connector_option_writes();
    $r=invoke_private($c,'resolve_pairing_code',array($before));
    assert_false($r['ok']);
    assert_same('config_persistence_failed',$r['error']);
    $stored=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());
    assert_same('0',$stored['setup_completed']);
    assert_same('OLD',$stored['api_key']);
    assert_same('OLD-TOKEN',$stored['integration_token']);
    assert_false(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

test_case('remote capability persistence failure cannot launch sync from uncommitted policy',function(){
    [$c,$before]=cpf_reset(array(
        'wordpress_sync_enabled'=>'1',
        'webhook_enabled'=>'1',
        'webhook_url'=>'https://metisbot.ir/api/wordpress/webhook',
        'integration_token'=>'TOKEN',
        'capabilities'=>array('wordpress_content'=>false,'woocommerce_basic'=>false,'woocommerce_pro'=>false,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>false,'wordpress_content_enabled'=>false,'wordpress_taxonomies_enabled'=>false,'woocommerce_products_enabled'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
    ));
    cpf_fail_connector_option_writes();
    $body=array(
        'subscriptionStatus'=>array('hasActiveSubscription'=>true),
        'capabilities'=>array('WordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),
        'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300,'version'=>9),
    );
    $r=invoke_private($c,'store_platform_status_from_response',array(metisbot_test_http_response(200,wp_json_encode($body))));
    assert_false($r);
    $stored=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());
    assert_false($stored['capabilities']['wordpress_content']);
    assert_false($stored['remote_policy']['master_enabled']);
    assert_false(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

test_case('verified option write accepts unchanged values but rejects a lost mutation',function(){
    [$c,$before]=cpf_reset(array('api_key'=>'SAME'));
    assert_true(invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,$before,false)));
    cpf_fail_connector_option_writes();
    assert_true(invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,$before,false)),'unchanged durable value is already satisfied');
    $changed=$before; $changed['api_key']='DIFFERENT';
    assert_false(invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,$changed,false)));
});


test_case('pairing cannot commit credentials when circuit reset persistence fails',function(){
    [$c,$before]=cpf_reset(array('pairing_code'=>'PAIR-CIRCUIT','setup_completed'=>'0','api_key'=>'OLD','integration_token'=>'OLD-TOKEN'));
    metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array('state'=>'closed','failureStreak'=>0,'openCount'=>1,'openUntil'=>0),false);
    $GLOBALS['wp_delete_option_handler']=fn($name)=>$name===MetisBot_AI_Circuit_Breaker::OPTION_NAME?false:true;
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,wp_json_encode(array(
        'ok'=>true,'apiKey'=>'NEW-KEY','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'NEW-TOKEN',
        'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook',
        'healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health',
        'capabilities'=>array('WordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),
        'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),
    )));
    $r=invoke_private($c,'resolve_pairing_code',array($before));
    assert_false($r['ok']); assert_same('circuit_reset_failed',$r['error']);
    $stored=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());
    assert_same('0',$stored['setup_completed']); assert_same('OLD',$stored['api_key']); assert_same('OLD-TOKEN',$stored['integration_token']);
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
    assert_false(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

exit(run_registered_tests());
