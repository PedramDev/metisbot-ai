<?php
require_once __DIR__.'/../harness/load-plugin.php';

function pbd_reset($over=array()){metisbot_test_reset_all();metisbot_test_options($over);return metisbot_test_connector();}
function pbd_capture(callable $fn){$noise=[];set_error_handler(function($s,$m,$f,$l)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return [$r,$noise];}

test_case('platform endpoint attack corpus is rejected while canonical HTTPS paths are stable',function(){
    pbd_reset();
    $bad=array(
        'http://metisbot.ir/x','https://evil.test/x','https://sub.metisbot.ir/x','//metisbot.ir/x','metisbot.ir/x',
        'https://metisbot.ir.evil.test/x','https://evil.test@metisbot.ir/x','https://metisbot.ir@evil.test/x',
        'https://user:pass@metisbot.ir/x','https://metisbot.ir:444/x','https://metisbot.ir./x','https:///x','javascript:alert(1)',
        array('https://metisbot.ir/x'),(object)array('x'=>1),null,
    );
    foreach($bad as $i=>$u){[$r,$noise]=pbd_capture(fn()=>MetisBot_AI_Platform::endpoint($u));assert_same('', $r, 'bad endpoint '.$i);assert_count(0,$noise,'bad endpoint '.$i);}
    $good=array('https://metisbot.ir','https://metisbot.ir/','https://metisbot.ir/a','https://metisbot.ir:443/a?x=1#f');
    foreach($good as $u)assert_same($u,MetisBot_AI_Platform::endpoint($u),$u);
});

test_case('widget script source rejects corrupted API key types and never serializes containers into query string',function(){
    $c=pbd_reset();
    foreach(array(array('KEY'),(object)array('x'=>1),null) as $bad){
        [$src,$noise]=pbd_capture(fn()=>invoke_private($c,'get_widget_script_src',array(array('api_key'=>$bad))));
        assert_same('',$src);
        assert_count(0,$noise);
    }
    $src=invoke_private($c,'get_widget_script_src',array(array('api_key'=>'ABC-123')));
    assert_contains('https://metisbot.ir/Widget/download/LoaderV3.js',$src);
    assert_contains('apiKey=ABC-123',$src);
});

test_case('excluded path parser rejects non-scalar stored values without runtime noise',function(){
    $c=pbd_reset();
    foreach(array(array('/private'),(object)array('x'=>1),null) as $bad){[$r,$noise]=pbd_capture(fn()=>invoke_private($c,'parse_excluded_paths',array($bad)));assert_same(array(),$r);assert_count(0,$noise);}
});

test_case('widget request-path evaluation fails safely on corrupt REQUEST_URI and options',function(){
    $c=pbd_reset(array('widget_enabled'=>'1','api_key'=>'GOOD','excluded_paths'=>'/private'));
    $o=invoke_private($c,'get_options');
    $_SERVER['REQUEST_URI']=array('/private/x');
    [$r,$noise]=pbd_capture(fn()=>invoke_private($c,'should_load_widget_on_current_request',array($o)));
    assert_false($r);
    assert_count(0,$noise);
    unset($_SERVER['REQUEST_URI']);
    $o['api_key']=array('BAD');
    [$r,$noise]=pbd_capture(fn()=>invoke_private($c,'should_load_widget_on_current_request',array($o)));
    assert_false($r);
    assert_count(0,$noise);
});

test_case('GMT datetime normalization preserves instants across timezone offsets and rejects containers',function(){
    $c=pbd_reset();
    $cases=array(
        '2026-08-26T10:00:00+02:00'=>'2026-08-26 08:00:00',
        '2026-08-26T08:00:00Z'=>'2026-08-26 08:00:00',
        '2026-08-26 08:00:00 UTC'=>'2026-08-26 08:00:00',
        'not-a-date'=>'',
        ''=>'',
    );
    foreach($cases as $input=>$expected)assert_same($expected,invoke_private($c,'normalize_gmt_datetime',array($input)),$input);
    foreach(array(array('2026'),(object)array('x'=>1)) as $bad)assert_same('',invoke_private($c,'normalize_gmt_datetime',array($bad)));
});

test_case('Jalali conversion covers leap-year and Nowruz boundaries',function(){
    $c=pbd_reset();
    $cases=array(
        array(2024,3,20,array(1403,1,1)),
        array(2025,3,20,array(1403,12,30)),
        array(2025,3,21,array(1404,1,1)),
        array(2026,3,21,array(1405,1,1)),
    );
    foreach($cases as $x)assert_same($x[3],invoke_private($c,'gregorian_to_jalali',array($x[0],$x[1],$x[2])));
});

test_case('Persian digit formatter is stable for mixed scalar inputs and rejects containers without warnings',function(){
    $c=pbd_reset();
    assert_same('نسخه ۱.۹.۵',invoke_private($c,'persian_digits',array('نسخه 1.9.5')));
    assert_same('۱۲۳',invoke_private($c,'persian_digits',array(123)));
    foreach(array(array(123),(object)array('x'=>1)) as $bad){[$r,$noise]=pbd_capture(fn()=>invoke_private($c,'persian_digits',array($bad)));assert_same('',$r);assert_count(0,$noise);}
});

test_case('platform failure metadata rejects malformed retry hints without warnings',function(){
    pbd_reset();
    $e=new WP_Error('metisbot_circuit_open','paused',array('retry_after'=>array(99)));
    [$m,$noise]=pbd_capture(fn()=>MetisBot_AI_Platform::failure_meta($e));
    assert_count(0,$noise);assert_same(0,$m['retryAfter']);assert_true($m['retryable']);
    $r=metisbot_test_http_response(503,'',array('Retry-After'=>array('99')));
    [$m,$noise]=pbd_capture(fn()=>MetisBot_AI_Platform::failure_meta($r));
    assert_count(0,$noise);assert_same(0,$m['retryAfter']);assert_true($m['retryable']);
});

test_case('store option timestamp helper fails closed on corrupt persisted timestamp',function(){
    pbd_reset();
    update_option('stamp',array(time()),false);
    [$v,$noise]=pbd_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','state_time_gmt',array('stamp')));
    assert_same('',$v);assert_count(0,$noise);
});

exit(run_registered_tests());
