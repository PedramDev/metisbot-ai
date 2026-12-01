<?php
require_once __DIR__.'/../harness/load-plugin.php';

function tfd_reset($overrides=array()) {
    metisbot_test_reset_all();
    $o=metisbot_test_options(array_merge(array(
        'wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','webhook_enabled'=>'1',
        'webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','integration_token'=>'TOKEN',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>false,'woocommerce_pro'=>false,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>false,'taxonomy_changed_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),
    ),$overrides));
    return array(metisbot_test_connector(),$o);
}

function tfd_state($c){ return invoke_private($c,'get_taxonomy_fanout_state'); }

test_case('taxonomy hook persists fanout before scheduling and init recovers scheduler loss',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(20,'category','C');
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>$hook===MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK?false:true;
    $c->handle_taxonomy_created(20,1,'category');
    $state=tfd_state($c); assert_count(1,$state); assert_same(1,array_values($state)[0]['page']);
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',20,1)));
    $GLOBALS['wp_schedule_single_handler']=null;
    assert_true($c->ensure_taxonomy_fanout_schedule());
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',20,1)));
    $c->ensure_taxonomy_fanout_schedule();
    $events=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK));assert_count(1,$events);
});

test_case('fanout checkpoint write failure prevents best-effort scheduling that could be lost',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(21,'category','C');
    $GLOBALS['wp_update_option_handler']=fn($name,$value,$autoload)=>$name===MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION?false:true;
    $c->handle_taxonomy_created(21,1,'category');
    assert_count(0,tfd_state($c));
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',21,1)));
});

test_case('fanout pagination durably advances before scheduling next page and recovers lost continuation',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(22,'category','C'); metisbot_test_wp_post(100); $GLOBALS['wp_query_ids']=array(100); $GLOBALS['wp_query_max_pages']=2;
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',22,1)));
    $GLOBALS['wp_schedule_single_handler']=fn($ts,$hook,$args)=>$hook===MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK?false:true;
    $c->run_taxonomy_fanout_slice('category',22,1);
    $state=tfd_state($c); assert_same(2,array_values($state)[0]['page']);
    assert_false(wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',22,2)));
    $GLOBALS['wp_schedule_single_handler']=null; assert_true($c->ensure_taxonomy_fanout_schedule());
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',22,2)));
});

test_case('fanout query exception preserves page checkpoint and schedules retry without advancing',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(23,'category','C'); assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',23,3)));
    $GLOBALS['wp_query_throw']=true; $c->run_taxonomy_fanout_slice('category',23,3); $GLOBALS['wp_query_throw']=false;
    $state=tfd_state($c); assert_same(3,array_values($state)[0]['page']);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',23,3)));
});

test_case('fanout final page removes durable checkpoint after enqueue',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(24,'category','C'); metisbot_test_wp_post(101); $GLOBALS['wp_query_ids']=array(101); $GLOBALS['wp_query_max_pages']=1;
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',24,1)));
    $c->run_taxonomy_fanout_slice('category',24,1);
    assert_count(0,tfd_state($c));
});

test_case('taxonomy delete cancels any pending fanout checkpoint for that term',function(){
    [$c,$o]=tfd_reset(); $term=metisbot_test_wp_term(25,'category','C'); assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',25,4)));
    $c->handle_taxonomy_deleted(25,1,'category',$term,array());
    assert_count(0,tfd_state($c));
});

test_case('corrupt fanout state is filtered and cannot schedule attacker controlled hooks',function(){
    [$c,$o]=tfd_reset(); metisbot_test_set_owned(MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION,array(
        'bad'=>array('taxonomy'=>array('x'),'term_id'=>'1','page'=>'1'),
        'zero'=>array('taxonomy'=>'category','term_id'=>0,'page'=>1),
        'ok'=>array('taxonomy'=>'category','term_id'=>26,'page'=>'2'),
    ),false); metisbot_test_wp_term(26,'category','C');
    $state=tfd_state($c); assert_count(1,$state); assert_same(26,array_values($state)[0]['term_id']); assert_same(2,array_values($state)[0]['page']);
    assert_true($c->ensure_taxonomy_fanout_schedule());
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',26,2)));
});


test_case('fanout key and removal helpers are deterministic idempotent and persistence-aware',function(){
    [$c,$o]=tfd_reset();
    assert_same('category:27',invoke_private($c,'taxonomy_fanout_key',array('Category',27)));
    assert_true(invoke_private($c,'remove_taxonomy_fanout_item',array('category',27)));
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',27,1)));
    assert_count(1,tfd_state($c));
    assert_true(invoke_private($c,'remove_taxonomy_fanout_item',array('category',27)));
    assert_count(0,tfd_state($c));
});


test_case('fanout final checkpoint deletion failure is detected and remains recoverable',function(){
    [$c,$o]=tfd_reset(); metisbot_test_wp_term(28,'category','C');
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',28,1)));
    $GLOBALS['wp_delete_option_handler']=fn($name)=>$name===MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION?false:true;
    assert_false(invoke_private($c,'remove_taxonomy_fanout_item',array('category',28)));
    assert_count(1,tfd_state($c));
    $GLOBALS['wp_delete_option_handler']=null;
    assert_true(invoke_private($c,'remove_taxonomy_fanout_item',array('category',28)));
    assert_count(0,tfd_state($c));
});

exit(run_registered_tests());
