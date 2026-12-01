<?php
require_once __DIR__.'/../harness/load-plugin.php';

function isd_reset($overrides=array()) {
    metisbot_test_reset_all();
    $defaults=array(
        'wordpress_sync_enabled'=>'1',
        'wordpress_taxonomy_sync_enabled'=>'0',
        'woo_endpoint_enabled'=>'0',
        'webhook_enabled'=>'1',
        'webhook_url'=>'https://metisbot.ir/api/wordpress/webhook',
        'integration_token'=>'TOKEN',
        'capabilities'=>array(
            'wordpress_content'=>true,'woocommerce_basic'=>false,'woocommerce_pro'=>false,
            'woocommerce_order_tracking'=>false,'auto_learning'=>false,
            'expires_at_gmt'=>gmdate('c',time()+3600),
        ),
        'remote_policy'=>array(
            'master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>false,
            'woocommerce_products_enabled'=>false,'expires_at_gmt'=>gmdate('c',time()+3600),
        ),
    );
    $o=metisbot_test_options(array_merge($defaults,$overrides));
    return array(metisbot_test_connector(),$o);
}

test_case('initial sync scheduler loss leaves durable state and init re-entry recovers exactly one continuation',function(){
    [$c,$o]=isd_reset();
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>$hook===MetisBot_AI_Connector::INITIAL_SYNC_HOOK?false:true;
    assert_false(invoke_private($c,'start_initial_sync',array('')));
    $state=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_true(is_array($state)&&!empty($state));
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $GLOBALS['wp_schedule_single_handler']=null;
    assert_true($c->ensure_initial_sync_schedule());
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    assert_true($c->ensure_initial_sync_schedule());
    $events=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    assert_count(1,$events);
});

test_case('initial sync state write failure prevents scheduling any non-durable work',function(){
    [$c,$o]=isd_reset();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION?false:true;
    assert_false(invoke_private($c,'start_initial_sync',array('')));
    assert_false(metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,false));
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

test_case('slice checkpoint write failure never schedules from non-durable advanced cursor and re-entry retries durable cursor',function(){
    [$c,$o]=isd_reset();
    assert_true(invoke_private($c,'start_initial_sync',array('')));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    metisbot_test_wp_post(10,'post');
    $GLOBALS['wp_query_ids']=array(10);
    $GLOBALS['wp_query_max_pages']=2;
    $before=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    $GLOBALS['wp_update_option_handler']=function($name,$value,$autoload) use ($before){
        if ($name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION && is_array($value) && isset($value['content_page']) && $value['content_page']!==$before['content_page']) return false;
        return true;
    };
    $c->run_initial_sync_slice();
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_same($before['content_page'],$after['content_page']);
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $GLOBALS['wp_update_option_handler']=null;
    assert_true($c->ensure_initial_sync_schedule());
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});

test_case('completion metadata write failure stays recoverable through completion_pending checkpoint',function(){
    [$c,$o]=isd_reset();
    assert_true(invoke_private($c,'start_initial_sync',array('')));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    $GLOBALS['wp_query_ids']=array();
    $GLOBALS['wp_query_max_pages']=1;
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::OPTION_NAME?false:true;
    $c->run_initial_sync_slice();
    $state=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_true(!empty($state['content_done'])&&!empty($state['product_done'])&&!empty($state['taxonomy_done']));
    assert_true(!empty($state['completion_pending']));
    assert_same('',metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array())['last_initial_sync_gmt']);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $GLOBALS['wp_update_option_handler']=null;
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    $c->run_initial_sync_slice();
    $state=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_false(!empty($state['completion_pending']));
    assert_true(metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array())['last_initial_sync_gmt']!=='');
});

test_case('ensure initial sync ignores completed state with no pending completion',function(){
    [$c,$o]=isd_reset();
    metisbot_test_set_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array('content_done'=>true,'product_done'=>true,'taxonomy_done'=>true,'completion_pending'=>false),false);
    assert_true($c->ensure_initial_sync_schedule());
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
});


test_case('admin initial sync persistence failure is never reported as started',function(){
    [$c,$o]=isd_reset();
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION?false:true;
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array(
        'metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),
        'metisbot_ai_action'=>'start_initial_sync',
        'metisbot_ai_tab'=>'dashboard',
        'metisbot_ai'=>array(),
    );
    $GLOBALS['wp_throw_on_redirect']=true;
    try {$c->handle_admin_actions(); fail_test('Expected redirect');}
    catch(RuntimeException $e){
        assert_contains('sync_failed=1',$e->getMessage());
        assert_not_contains('sync_started=1',$e->getMessage());
    } finally {
        $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET';
    }
});


test_case('initial sync private scheduler and state predicate enforce durable continuation semantics',function(){
    [$c,$o]=isd_reset();
    assert_false(invoke_private($c,'initial_sync_state_needs_run',array(array())));
    assert_true(invoke_private($c,'initial_sync_state_needs_run',array(array('content_done'=>false,'product_done'=>true,'taxonomy_done'=>true,'completion_pending'=>false))));
    assert_false(invoke_private($c,'schedule_wp_single_event_verified',array(MetisBot_AI_Connector::INITIAL_SYNC_HOOK,array(),0))===false);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>false;
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    assert_false(invoke_private($c,'schedule_wp_single_event_verified',array(MetisBot_AI_Connector::INITIAL_SYNC_HOOK,array(),0)));
});

exit(run_registered_tests());
