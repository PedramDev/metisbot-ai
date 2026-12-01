<?php
/**
 * MySQL/MariaDB behaviours found on a real WordPress (lab, 2026-12-01) that the fake wpdb hid:
 * - wpdb::prepare() turns NULL into '' and WordPress (no NO_ZERO_DATE) stores 0000-00-00 00:00:00,
 *   which 1.9.8 then read as "already expired": logs, initial sync and diagnostics never persisted;
 * - an UPDATE with identical values reports 0 affected rows, so a lock renewed in the same second
 *   as its acquire looked lost and the webhook worker abandoned every job it had just claimed.
 * The harness now follows both semantics. PHP 7.4 compatible.
 */
require_once __DIR__.'/../harness/load-plugin.php';

test_case('runtime state without TTL persists as a real NULL expiry and reads back',function(){
    metisbot_test_reset_all();
    assert_true(MetisBot_AI_Storage::set_state('rdb_probe',array('a'=>1)));
    assert_same(array('a'=>1),MetisBot_AI_Storage::get_state('rdb_probe',null));
    assert_same(null,$GLOBALS['wpdb']->runtime['rdb_probe']['expires_at_gmt']);
    $found=false; foreach($GLOBALS['wpdb']->sql as $entry){ if(strpos($entry[0],'INSERT INTO %i (state_key')!==false){ $found=true; assert_contains("NULLIF(%s, '')",$entry[0]); } }
    assert_true($found,'state upsert must be issued');
});
test_case('a zero-date expiry written by 1.9.8 means no expiry, not expired',function(){
    metisbot_test_reset_all();
    $GLOBALS['wpdb']->runtime['legacy_state']=array('state_value'=>wp_json_encode(array('value'=>array('x'=>2))),'expires_at_gmt'=>'0000-00-00 00:00:00','updated_at_gmt'=>gmdate('Y-m-d H:i:s'));
    assert_same(array('x'=>2),MetisBot_AI_Storage::get_state('legacy_state',null));
});
test_case('a real past expiry still expires and a future one does not',function(){
    metisbot_test_reset_all();
    assert_true(MetisBot_AI_Storage::set_state('ttl_future',array('f'=>1),600));
    assert_same(array('f'=>1),MetisBot_AI_Storage::get_state('ttl_future',null));
    $GLOBALS['wpdb']->runtime['ttl_past']=array('state_value'=>wp_json_encode(array('value'=>array('p'=>1))),'expires_at_gmt'=>gmdate('Y-m-d H:i:s',time()-60),'updated_at_gmt'=>gmdate('Y-m-d H:i:s'));
    assert_same('missing',MetisBot_AI_Storage::get_state('ttl_past','missing'));
});
test_case('initial sync state and connector logs persist on a real database',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('wordpress_sync_enabled'=>'1','capabilities'=>array('wordpress_content'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))));
    $c=metisbot_test_connector();
    assert_true(invoke_private($c,'start_initial_sync',array()));
    $state=MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array());
    assert_true(is_array($state)&&isset($state['content_page']),'initial sync state must read back');
    invoke_private($c,'log',array('error','rdb log probe',array(),false));
    $logs=MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY,array());
    $messages=array(); foreach((array)$logs as $l){ if(is_array($l)&&isset($l['message'])) $messages[]=$l['message']; }
    assert_true(in_array('rdb log probe',$messages,true),'connector log must persist');
});
test_case('lock renewal in the same second as acquire keeps the lease',function(){
    metisbot_test_reset_all();
    $token=MetisBot_AI_Lock::acquire('rdb_lock',75);
    assert_true(is_string($token)&&$token!=='');
    assert_true(MetisBot_AI_Lock::renew('rdb_lock',$token,75),'same-second renew must succeed');
    assert_true(MetisBot_AI_Lock::renew('rdb_lock',$token,75),'repeated renew must succeed');
    assert_false(MetisBot_AI_Lock::renew('rdb_lock','someone-else',75),'a foreign token never renews');
});
test_case('an expired lease is not renewed when nothing changes',function(){
    metisbot_test_reset_all();
    $token=MetisBot_AI_Lock::acquire('rdb_lock2',75);
    $key=invoke_private_static('MetisBot_AI_Lock','option_key',array('rdb_lock2'));
    $GLOBALS['wpdb']->locks[$key]['token']='taken-over';
    assert_false(MetisBot_AI_Lock::renew('rdb_lock2',$token,75));
});
test_case('webhook worker sends the jobs it claims in the same second it took the lock',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $payload=array('event'=>'wordpress.content.updated','cursor'=>1,'content'=>array('id'=>1,'url'=>'https://blog.example.test/a'));
    $GLOBALS['wpdb']->seedQueue(array('id'=>1,'event_cursor'=>1,'dedupe_key'=>'wordpress_content:1','event_name'=>'wordpress.content.updated','object_type'=>'wordpress_content','object_id'=>1,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-5),'payload'=>json_encode($payload)));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'wordpress_content:1','last_cursor'=>1,'status'=>'queued'));
    $r=MetisBot_AI_Webhook_Store::run_worker('rdb-test');
    assert_same(1,$r['processed']); assert_same(1,$r['sent']);
    assert_same('sent',$GLOBALS['wpdb']->queue[0]['status']);
});
exit(run_registered_tests());
