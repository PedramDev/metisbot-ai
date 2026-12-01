<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sur_reset(){
    metisbot_test_reset_all();$future=gmdate('Y-m-d H:i:s',time()+3600);
    metisbot_test_options(array('integration_token'=>'tok','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','webhook_enabled'=>'1','wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','self_runner_enabled'=>'1','capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'expires_at_gmt'=>$future),'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_updated_enabled'=>true,'taxonomy_changed_enabled'=>true,'expires_at_gmt'=>$future)));
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'9.9.9',false);$GLOBALS['wp_schedules']=array();$GLOBALS['wp_remote_calls']=array();
}

test_case('schema unavailable prevents Store schedules and self-runner egress',function(){sur_reset();assert_false(MetisBot_AI_Webhook_Store::schedule_events());assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_false(wp_next_scheduled(MetisBot_AI_Webhook_Store::CLEANUP_HOOK));$r=MetisBot_AI_Webhook_Store::kick_self_runner('schema-test',true);assert_same('schema-unavailable',$r['status']);assert_count(0,$GLOBALS['wp_remote_calls']);});

test_case('schema unavailable worker fails closed before lock query queue or HTTP',function(){sur_reset();$r=MetisBot_AI_Webhook_Store::run_worker('schema-test');assert_false($r['success']);assert_same('schema-unavailable',$r['status']);assert_same(0,$r['processed']);assert_same(0,$r['sent']);assert_same(0,$r['failed']);assert_count(0,$GLOBALS['wp_remote_calls']);});

test_case('schema unavailable status preserves response schema without touching plugin queue rows',function(){sur_reset();$s=MetisBot_AI_Webhook_Store::get_status(10,true);foreach(array('enabled','latestCursor','due','byStatus','oldestPendingGmt','lastSentGmt','lastFailedGmt','syncByStatus','queuedItems','unsyncedItems','databaseHealthy','databaseStatus','workerHookNextGmt','cleanupHookNextGmt','lastSelfRunnerKickGmt','lastWorkerResult') as $k)assert_array_has_key($k,$s,$k);assert_same(0,$s['due']);assert_same(array(),$s['byStatus']);assert_same(array(),$s['queuedItems']);assert_same(array(),$s['unsyncedItems']);assert_false($s['databaseHealthy']);assert_same('schema-unavailable',$s['databaseStatus']);});

test_case('schema unavailable retry cleanup and list operations are safe no-ops',function(){sur_reset();assert_false(MetisBot_AI_Webhook_Store::retry_failed_item(1));assert_same(0,MetisBot_AI_Webhook_Store::retry_all_failed());assert_same(array(),MetisBot_AI_Webhook_Store::get_queue_items());assert_same(array(),MetisBot_AI_Webhook_Store::get_unsynced_items());$c=MetisBot_AI_Webhook_Store::cleanup_old_logs();assert_same(0,$c['deletedLogs']);assert_same(0,$c['deletedQueue']);});

test_case('schema unavailable blocks product content and taxonomy enqueue before cursor allocation',function(){
    sur_reset();metisbot_test_post(10,'product','publish');$GLOBALS['wc_products'][10]=new WC_Product(10);metisbot_test_post(11,'post','publish');metisbot_test_term(12,'category','Cat');
    assert_false(MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated',10,'test',array('id'=>10)));
    assert_false(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',11,'test',array('id'=>11,'url'=>'https://shop.example.test/?p=11')));
    assert_false(MetisBot_AI_Webhook_Store::enqueue_taxonomy_event('wordpress.taxonomy.updated','category',12,'test',array('id'=>12,'taxonomy'=>'category')));
    assert_same(0,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::CURSOR_OPTION,0));assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('normal current schema keeps every guarded Store operation available',function(){sur_reset();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);assert_true(MetisBot_AI_Webhook_Store::schedule_events());assert_true((bool)wp_next_scheduled(MetisBot_AI_Webhook_Store::WORKER_HOOK));assert_true(is_array(MetisBot_AI_Webhook_Store::get_status()));});

exit(run_registered_tests());
