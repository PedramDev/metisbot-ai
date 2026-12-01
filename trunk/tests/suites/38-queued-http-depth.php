<?php
require_once __DIR__.'/../harness/load-plugin.php';

function qh_reset($overrides=array()) {
    metisbot_test_reset_all();
    $base = array(
        'queue_enabled' => '1',
        'webhook_enabled' => '1',
        'webhook_url' => 'https://metisbot.ir/api/wordpress/webhook',
        'remote_logging_enabled' => '1',
        'remote_log_url' => 'https://metisbot.ir/api/logs',
        'remote_health_url' => 'https://metisbot.ir/api/integrations/wordpress/health',
        'integration_token' => 'queue-token',
        'webhook_max_attempts' => '5',
    );
    metisbot_test_options(array_replace($base, $overrides));
    return metisbot_test_connector();
}
function qh_events() {
    return array_values(array_filter($GLOBALS['wp_schedules'], function($e){
        return isset($e['hook']) && $e['hook'] === MetisBot_AI_Connector::QUEUE_HOOK;
    }));
}

test_case('queued HTTP enqueue creates one canonical single action with immutable payload metadata', function(){
    $c = qh_reset();
    $payload = array('event'=>'x','nested'=>array('a'=>1));
    assert_true(invoke_private($c,'enqueue_signed_payload',array('health',$payload,17,2)));
    $events = qh_events();
    assert_count(1,$events);
    $job = $events[0]['args'][0];
    assert_same('health',$job['target']);
    assert_same($payload,$job['payload']);
    assert_same(2,$job['attempt']);
    assert_matches('/^\d{4}-\d{2}-\d{2}T/',$job['created_at_gmt']);
    assert_true($events[0]['timestamp'] >= time()+16);
    assert_true($events[0]['timestamp'] <= time()+18);
});

test_case('queued HTTP scheduler deduplicates identical pending action', function(){
    $c = qh_reset();
    $payload = array('event'=>'same');
    assert_true(invoke_private($c,'enqueue_signed_payload',array('health',$payload,0,1)));
    assert_true(invoke_private($c,'enqueue_signed_payload',array('health',$payload,0,1)));
    assert_count(1,qh_events());
});

test_case('queue disabled performs direct signed request and schedules nothing', function(){
    $c = qh_reset(array('queue_enabled'=>'0'));
    $GLOBALS['wp_remote_handler'] = fn($u,$a)=>metisbot_test_http_response(204,'');
    assert_true(invoke_private($c,'enqueue_signed_payload',array('remote_log',array('event'=>'wordpress.connector.log'))));
    assert_count(0,qh_events());
    assert_count(1,$GLOBALS['wp_remote_calls']);
    assert_same('https://metisbot.ir/api/logs',$GLOBALS['wp_remote_calls'][0]['url']);
    assert_same(0,$GLOBALS['wp_remote_calls'][0]['args']['redirection']);
});

test_case('queued HTTP accepts webhook remote_log and health targets only', function(){
    foreach (array('webhook','remote_log','health') as $target) {
        $c = qh_reset();
        $GLOBALS['wp_remote_handler'] = fn($u,$a)=>metisbot_test_http_response(204,'');
        $c->process_queued_http_job(array('target'=>$target,'payload'=>array('event'=>'x'),'attempt'=>1));
        assert_count(1,$GLOBALS['wp_remote_calls'],$target);
        assert_contains('metisbot.ir',$GLOBALS['wp_remote_calls'][0]['url'],$target);
    }
});

test_case('queued HTTP unknown target is terminal and never schedules or calls network', function(){
    $c = qh_reset();
    $c->process_queued_http_job(array('target'=>'evil','payload'=>array('event'=>'x'),'attempt'=>1));
    assert_count(0,$GLOBALS['wp_remote_calls']);
    assert_count(0,qh_events());
});

test_case('queued HTTP malformed job fields are fail closed and warning free', function(){
    $cases = array(
        array('target'=>array('health'),'payload'=>array('event'=>'x'),'attempt'=>1),
        array('target'=>'health','payload'=>'not-array','attempt'=>1),
        array('target'=>'health','payload'=>array(),'attempt'=>1),
        array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>array(2)),
        array('target'=>(object)array('x'=>1),'payload'=>array('event'=>'x'),'attempt'=>1),
    );
    foreach ($cases as $job) {
        $c = qh_reset();
        $c->process_queued_http_job($job);
        assert_count(0,$GLOBALS['wp_remote_calls']);
        assert_count(0,qh_events());
    }
});

test_case('queued HTTP transient retries use exact exponential backoff', function(){
    $expected = array(1=>60,2=>120,3=>240,4=>480);
    foreach ($expected as $attempt=>$delay) {
        $c = qh_reset();
        $GLOBALS['wp_remote_handler'] = fn($u,$a)=>new WP_Error('timeout','timeout');
        $before = time();
        $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>$attempt));
        $events = qh_events();
        assert_count(1,$events,'attempt '.$attempt);
        assert_same($attempt+1,$events[0]['args'][0]['attempt']);
        assert_true($events[0]['timestamp'] >= $before+$delay,'attempt '.$attempt);
        assert_true($events[0]['timestamp'] <= $before+$delay+1,'attempt '.$attempt);
    }
});

test_case('queued HTTP respects Retry-After for throttle and service unavailable', function(){
    foreach (array(429,503) as $status) {
        $c = qh_reset();
        $GLOBALS['wp_remote_handler'] = fn($u,$a)=>metisbot_test_http_response($status,'',array('Retry-After'=>'37'));
        $before=time();
        $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>1));
        $events=qh_events();
        assert_count(1,$events,'status '.$status);
        assert_true($events[0]['timestamp'] >= $before+37,'status '.$status);
        assert_true($events[0]['timestamp'] <= $before+38,'status '.$status);
    }
});

test_case('queued HTTP authentication and terminal 4xx failures do not retry', function(){
    foreach (array(400,401,403,404,409,422) as $status) {
        $c = qh_reset();
        $GLOBALS['wp_remote_handler'] = fn($u,$a)=>metisbot_test_http_response($status,'{}');
        $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>1));
        assert_count(1,$GLOBALS['wp_remote_calls'],'status '.$status);
        assert_count(0,qh_events(),'status '.$status);
    }
});

test_case('queued HTTP max attempts follows configured webhook retry limit', function(){
    $c = qh_reset(array('webhook_max_attempts'=>'2'));
    $GLOBALS['wp_remote_handler'] = fn($u,$a)=>new WP_Error('timeout','timeout');
    $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>2));
    assert_count(0,qh_events());
});

test_case('queued HTTP circuit-open retry uses breaker retry_after', function(){
    $c = qh_reset();
    metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array('state'=>'open','openUntil'=>time()+44,'failureStreak'=>3,'openCount'=>1),false);
    $before=time();
    $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'x'),'attempt'=>1));
    assert_count(0,$GLOBALS['wp_remote_calls']);
    $events=qh_events();
    assert_count(1,$events);
    assert_true($events[0]['timestamp'] >= $before+43);
    assert_true($events[0]['timestamp'] <= $before+45);
});

test_case('queued HTTP success does not reschedule and health response updates platform status', function(){
    $c = qh_reset();
    $body=wp_json_encode(array('subscriptionStatus'=>array('hasActiveSubscription'=>true,'plan'=>'pro')));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,$body);
    $c->process_queued_http_job(array('target'=>'health','payload'=>array('event'=>'wordpress.connector.health'),'attempt'=>1));
    assert_count(1,$GLOBALS['wp_remote_calls']);
    assert_count(0,qh_events());
    $o=invoke_private($c,'get_options');
    assert_true(is_array($o['last_platform_status']));
    assert_true(!empty($o['last_platform_status']['hasActiveSubscription']));
});

test_case('queued HTTP detailed sender exposes retry classification without changing boolean wrapper contract', function(){
    $c=qh_reset();
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(401,'{}');
    $r=invoke_private($c,'post_signed_payload_result',array('health',array('event'=>'x')));
    assert_false($r['success']);assert_false($r['retryable']);assert_same(401,$r['status']);assert_same(0,$r['retryAfter']);
    $GLOBALS['wp_remote_calls']=array();$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'',array('Retry-After'=>'19'));
    $r=invoke_private($c,'post_signed_payload_result',array('health',array('event'=>'x')));
    assert_false($r['success']);assert_true($r['retryable']);assert_same(503,$r['status']);assert_same(19,$r['retryAfter']);
});

exit(run_registered_tests());
