<?php
require_once __DIR__.'/../harness/load-plugin.php';
function qpm_reset(){metisbot_test_reset_all();metisbot_test_options(array('webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','self_runner_enabled'=>'0'));}

test_case('persisted queue payload cannot override authoritative event name or cursor',function(){
    qpm_reset();$job=array('id'=>10,'event_cursor'=>77,'dedupe_key'=>'product:5','event_name'=>'product.updated','object_id'=>5,'attempts'=>1,'payload'=>wp_json_encode(array('event'=>'product.deleted','cursor'=>1,'product'=>array('id'=>5))));
    $seen=null;$GLOBALS['wp_remote_handler']=function($u,$a)use(&$seen){$seen=json_decode($a['body'],true);return metisbot_test_http_response(200,'{}');};
    $GLOBALS['wpdb']->seedQueue(array('id'=>10,'event_cursor'=>77,'dedupe_key'=>'product:5','event_name'=>'product.updated','object_id'=>5,'status'=>'processing','attempts'=>1,'payload'=>$job['payload']));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:5','last_cursor'=>77,'status'=>'sending'));
    assert_same('sent',invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($job)));
    assert_same('product.updated',$seen['event']);assert_same(77,$seen['cursor']);assert_same(77,$seen['queue']['cursor']);assert_same(10,$seen['queue']['id']);
});

test_case('missing authoritative queue metadata fails terminally without network egress',function(){
    qpm_reset();
    foreach(array(
        array('id'=>0,'event_cursor'=>5,'event_name'=>'product.updated'),
        array('id'=>5,'event_cursor'=>0,'event_name'=>'product.updated'),
        array('id'=>5,'event_cursor'=>5,'event_name'=>array('bad')),
    ) as $bad){$job=array_merge(array('dedupe_key'=>'product:5','object_id'=>5,'attempts'=>1,'payload'=>'{}'),$bad);assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($job)));}
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('corrupt event metadata quarantines queue and closes durable sync ownership',function(){
    qpm_reset();
    $GLOBALS['wpdb']->seedQueue(array('id'=>9,'event_cursor'=>9,'dedupe_key'=>'product:9','event_name'=>'','object_id'=>9,'status'=>'processing','attempts'=>1,'payload'=>'{}'));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:9','object_type'=>'product','object_id'=>9,'last_cursor'=>9,'status'=>'sending'));
    $job=array('id'=>9,'event_cursor'=>9,'dedupe_key'=>'product:9','event_name'=>array('bad'),'object_id'=>9,'attempts'=>1,'payload'=>'{}');
    assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($job)));
    assert_same('failed',$GLOBALS['wpdb']->queue[0]['status']);
    assert_same('failed',$GLOBALS['wpdb']->sync['product:9']['status']);
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('non-object JSON roots are terminal queue poison and never leave the site',function(){
    qpm_reset();
    foreach(array('null','"text"','123','true') as $json){$job=array('id'=>4,'event_cursor'=>4,'dedupe_key'=>'product:4','event_name'=>'product.updated','object_id'=>4,'attempts'=>1,'payload'=>$json);assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($job)));}
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('worker source and self-runner reason are bounded before persistence and URL construction',function(){
    qpm_reset();$long=str_repeat('Ab_C-',500);
    $r=MetisBot_AI_Webhook_Store::run_worker($long);assert_true(strlen($r['source'])<=64);assert_not_contains('Array',$r['source']);
    $o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME);$o['self_runner_enabled']='1';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);$GLOBALS['wp_remote_calls']=array();$r=MetisBot_AI_Webhook_Store::kick_self_runner($long,true);assert_same('dispatched',$r['status']);
    assert_count(1,$GLOBALS['wp_remote_calls']);$url=$GLOBALS['wp_remote_calls'][0]['url'];parse_str((string)parse_url($url,PHP_URL_QUERY),$q);assert_true(isset($q['source'])&&strlen($q['source'])<=64);
});

exit(run_registered_tests());
