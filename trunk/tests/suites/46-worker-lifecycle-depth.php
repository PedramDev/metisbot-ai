<?php
require_once __DIR__.'/../harness/load-plugin.php';
function wl_reset($overrides=array()){
    metisbot_test_reset_all();
    metisbot_test_options(array_replace(array('self_runner_enabled'=>'0','webhook_worker_batch_size'=>'10','webhook_cleanup_batch_size'=>'100','webhook_log_retention_days'=>'30'),$overrides));
}
function wl_seed($id,$cursor){
    $payload=json_encode(array('event'=>'product.updated','cursor'=>$cursor,'product'=>array('id'=>$id,'name'=>'P'.$id,'permalink'=>'https://shop.example.test/p/'.$id)));
    $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$cursor,'dedupe_key'=>'product:'.$id,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$id,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:'.$id,'object_type'=>'product','object_id'=>$id,'last_cursor'=>$cursor,'status'=>'queued'));
}

test_case('worker batch limit processes only configured number and leaves remainder due',function(){
    wl_reset(array('webhook_worker_batch_size'=>'2'));
    wl_seed(1,1);wl_seed(2,2);wl_seed(3,3);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $r=MetisBot_AI_Webhook_Store::run_worker('batch-test');
    assert_same('completed',$r['status']);assert_same(2,$r['processed']);assert_same(2,$r['sent']);assert_same(1,$r['remainingDue']);
    assert_same('sent',$GLOBALS['wpdb']->queue[0]['status']);assert_same('sent',$GLOBALS['wpdb']->queue[1]['status']);assert_same('pending',$GLOBALS['wpdb']->queue[2]['status']);
});

test_case('worker normalizes malformed source identity to manual',function(){
    wl_reset();$r=MetisBot_AI_Webhook_Store::run_worker(array('bad'));assert_same('manual',$r['source']);assert_same('completed',$r['status']);
});

test_case('worker stops after lock renewal loss and leaves preclaimed remainder recoverable',function(){
    wl_reset(array('webhook_worker_batch_size'=>'2'));wl_seed(11,11);wl_seed(12,12);
    $calls=0;$GLOBALS['wp_remote_handler']=function($u,$a)use(&$calls){$calls++;if($calls===1&&isset($GLOBALS['wpdb']->locks['webhook_worker']))$GLOBALS['wpdb']->locks['webhook_worker']['token']='stolen-token';return metisbot_test_http_response(200,'{}');};
    $r=MetisBot_AI_Webhook_Store::run_worker('renew-loss');
    assert_same(1,$r['processed']);assert_same(1,$r['sent']);assert_same('sent',$GLOBALS['wpdb']->queue[0]['status']);assert_same('processing',$GLOBALS['wpdb']->queue[1]['status']);
    $GLOBALS['wpdb']->queue[1]['locked_until_gmt']=gmdate('Y-m-d H:i:s',time()-1);
    $jobs=invoke_private_static('MetisBot_AI_Webhook_Store','claim_due_jobs',array(10));assert_count(1,$jobs);assert_same(12,$jobs[0]['event_cursor']);
    assert_same(1,MetisBot_AI_Runtime_Diagnostics::snapshot()['counters']['recovered_processing']);
});

test_case('worker releases owned lock after normal completion',function(){
    wl_reset();wl_seed(21,21);$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');MetisBot_AI_Webhook_Store::run_worker('release-test');
    $token=MetisBot_AI_Lock::acquire('webhook_worker',30);assert_true(is_string($token)&&$token!=='');assert_true(MetisBot_AI_Lock::release('webhook_worker',$token));
});

test_case('cleanup obeys one bounded batch and never deletes failed queue rows',function(){
    wl_reset(array('webhook_cleanup_batch_size'=>'100','webhook_log_retention_days'=>'30'));$old='2020-01-01 00:00:00';
    for($i=0;$i<105;$i++)$GLOBALS['wpdb']->logs[]=array('created_at_gmt'=>$old,'message'=>'old');
    for($i=1;$i<=105;$i++)$GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>'sent:'.$i,'status'=>'sent','updated_at_gmt'=>$old));
    $GLOBALS['wpdb']->seedQueue(array('id'=>500,'event_cursor'=>500,'dedupe_key'=>'failed:500','status'=>'failed','updated_at_gmt'=>$old));
    $r=MetisBot_AI_Webhook_Store::cleanup_old_logs();assert_same(100,$r['deletedLogs']);assert_same(100,$r['deletedQueue']);
    assert_same(6,count($GLOBALS['wpdb']->logs));assert_same(6,count($GLOBALS['wpdb']->queue));
    assert_true(count(array_filter($GLOBALS['wpdb']->queue,fn($x)=>$x['status']==='failed'))===1);
});

test_case('self runner posts only to local REST route with secret in header not URL',function(){
    wl_reset(array('self_runner_enabled'=>'1','integration_token'=>'SELFSECRET','self_runner_min_interval_seconds'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(202,'');
    $r=MetisBot_AI_Webhook_Store::kick_self_runner('worker-continue',true);assert_same('dispatched',$r['status']);assert_count(1,$GLOBALS['wp_remote_calls']);
    $call=$GLOBALS['wp_remote_calls'][0];assert_contains('shop.example.test/wp-json/metisbot/v1/worker/run',$call['url']);assert_contains('source=worker-continue',$call['url']);assert_not_contains('SELFSECRET',$call['url']);assert_same(MetisBot_AI_Platform::outbound_key('SELFSECRET'),$call['args']['headers']['X-MetisBot-Key']);assert_not_contains('SELFSECRET',json_encode($call['args']['headers']));assert_false($call['args']['blocking']);assert_same(0,$call['args']['redirection']);
});

test_case('self runner sslverify filter is honored without changing target authority',function(){
    wl_reset(array('self_runner_enabled'=>'1','integration_token'=>'tok','self_runner_min_interval_seconds'=>'0'));add_filter('metisbot_ai_self_runner_sslverify',fn($v)=>false,10,1);$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(202,'');
    MetisBot_AI_Webhook_Store::kick_self_runner('filter',true);$call=$GLOBALS['wp_remote_calls'][0];assert_false($call['args']['sslverify']);assert_contains('shop.example.test',$call['url']);
});

exit(run_registered_tests());
