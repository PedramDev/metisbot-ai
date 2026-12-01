<?php
require_once __DIR__.'/../harness/load-plugin.php';

function drc_reset($overrides=array()) {
    metisbot_test_reset_all();
    return metisbot_test_options(array_replace(array(
        'webhook_enabled'=>'1',
        'webhook_url'=>'https://metisbot.ir/api/wordpress/webhook',
        'integration_token'=>'db-row-token',
        'webhook_max_attempts'=>'3',
    ), $overrides));
}

function drc_capture_runtime_noise(callable $fn) {
    $noise=array();
    set_error_handler(function($severity,$message,$file,$line) use (&$noise){
        $noise[]=$message.' @ '.basename($file).':'.$line;
        return true;
    });
    try { $result=$fn(); } finally { restore_error_handler(); }
    return array($result,$noise);
}

test_case('send_job rejects non-array persisted job without warning or network',function(){
    drc_reset();
    [$r,$noise]=drc_capture_runtime_noise(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array('corrupt-row')));
    assert_false($r);
    assert_count(0,$noise);
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('send_job normalizes non-scalar persisted columns without PHP warnings',function(){
    drc_reset();
    $id=$GLOBALS['wpdb']->seedQueue(array('id'=>7,'event_cursor'=>9,'dedupe_key'=>'product:7','status'=>'processing','attempts'=>1));
    $job=array(
        'id'=>array(7),
        'event_cursor'=>array(9),
        'payload'=>'not-json',
        'event_name'=>array('product.updated'),
        'object_id'=>array(7),
        'attempts'=>array(1),
        'dedupe_key'=>array('product:7'),
    );
    [$r,$noise]=drc_capture_runtime_noise(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($job)));
    assert_false($r);
    assert_count(0,$noise);
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('claim_due_jobs tolerates corrupt optional row fields and still claims by stable id cursor',function(){
    drc_reset();
    $GLOBALS['wpdb']->seedQueue(array(
        'id'=>11,'event_cursor'=>12,'dedupe_key'=>'product:4','event_name'=>array('bad'),
        'object_id'=>array(4),'attempts'=>array(2),'status'=>'pending','payload'=>'{}',
        'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-5),
    ));
    // dedupe_key is authoritative ownership metadata, not an optional display
    // field. Keep it valid while corrupting the descriptive columns under test.
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:4','object_type'=>'product','object_id'=>4,'last_cursor'=>12,'status'=>'queued'));
    [$jobs,$noise]=drc_capture_runtime_noise(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','claim_due_jobs',array(5)));
    assert_count(0,$noise);
    assert_count(1,$jobs);
    assert_same(11,(int)$jobs[0]['id']);
    assert_same(12,(int)$jobs[0]['event_cursor']);
});

test_case('manual retry tolerates corrupt descriptive columns without warning and preserves queue identity',function(){
    drc_reset();
    $GLOBALS['wpdb']->seedQueue(array(
        'id'=>15,'event_cursor'=>22,'dedupe_key'=>array('bad-key'),'event_name'=>array('bad-event'),
        'object_id'=>array(8),'attempts'=>array(9),'status'=>'failed','last_error'=>'old',
    ));
    [$ok,$noise]=drc_capture_runtime_noise(fn()=>MetisBot_AI_Webhook_Store::retry_failed_item(15));
    assert_true($ok);
    assert_count(0,$noise);
    assert_same(15,$GLOBALS['wpdb']->queue[0]['id']);
    assert_same(22,$GLOBALS['wpdb']->queue[0]['event_cursor']);
    assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']);
    assert_same(0,$GLOBALS['wpdb']->queue[0]['attempts']);
});

test_case('retry all tolerates corrupt failed-row descriptive columns without warning',function(){
    drc_reset();
    foreach(array(1,2,3) as $i){
        $GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>array('k'.$i),'event_name'=>array('e'),'object_id'=>array($i),'attempts'=>array($i),'status'=>'failed'));
    }
    [$count,$noise]=drc_capture_runtime_noise(fn()=>MetisBot_AI_Webhook_Store::retry_all_failed());
    assert_same(3,$count);
    assert_count(0,$noise);
    foreach($GLOBALS['wpdb']->queue as $row){assert_same('pending',$row['status']);assert_same(0,$row['attempts']);}
});

test_case('malformed platform drop body cannot trigger array-to-string warning',function(){
    drc_reset();
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(403,wp_json_encode(array('action'=>'drop','error'=>array('feature_not_in_plan'))));
    [$r,$noise]=drc_capture_runtime_noise(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'x','cursor'=>1))));
    assert_count(0,$noise);
    assert_false($r['success']);
    assert_same(403,$r['status']);
});

test_case('malformed platform drop action remains terminal/auth-classified without runtime noise',function(){
    drc_reset();
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(403,wp_json_encode(array('action'=>array('drop'),'error'=>'feature_not_in_plan')));
    [$r,$noise]=drc_capture_runtime_noise(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'x','cursor'=>1))));
    assert_count(0,$noise);
    assert_false($r['success']);
    assert_same(403,$r['status']);
});

exit(run_registered_tests());
