<?php
require_once __DIR__.'/../harness/load-plugin.php';
function psm_reset(){metisbot_test_reset_all();metisbot_test_options();MetisBot_AI_Circuit_Breaker::reset();MetisBot_AI_Runtime_Diagnostics::reset();}

test_case('circuit opens only on the third consecutive transient failure',function(){psm_reset();$a=MetisBot_AI_Circuit_Breaker::record_failure(503,false,'one');assert_same('closed',$a['state']['state']);assert_same(1,$a['state']['failureStreak']);$b=MetisBot_AI_Circuit_Breaker::record_failure(503,false,'two');assert_same('closed',$b['state']['state']);assert_same(2,$b['state']['failureStreak']);$before=time();$c=MetisBot_AI_Circuit_Breaker::record_failure(503,false,'three');assert_same('open',$c['state']['state']);assert_same(3,$c['state']['failureStreak']);assert_same(1,$c['state']['openCount']);assert_true($c['state']['openUntil']>=$before+59);assert_true($c['state']['openUntil']<=$before+61);});

test_case('open circuit blocks requests until cooldown expires',function(){psm_reset();for($i=0;$i<3;$i++)MetisBot_AI_Circuit_Breaker::record_failure(503,false,'x');$g=MetisBot_AI_Circuit_Breaker::before_request();assert_false($g['allowed']);assert_same('open',$g['state']);assert_true($g['retryAfter']>=1);assert_same('',$g['probeToken']);});

test_case('expired open circuit grants a single half-open probe and success fully closes it',function(){psm_reset();metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array('state'=>'open','failureStreak'=>3,'openCount'=>2,'openUntil'=>time()-1),false);$g=MetisBot_AI_Circuit_Breaker::before_request();assert_true($g['allowed']);assert_same('half-open',$g['state']);assert_true(is_string($g['probeToken'])&&$g['probeToken']!=='');MetisBot_AI_Circuit_Breaker::record_success($g);$s=MetisBot_AI_Circuit_Breaker::get_state();assert_same('closed',$s['state']);assert_same(0,$s['failureStreak']);assert_same(0,$s['openCount']);assert_same(0,$s['openUntil']);assert_true($s['lastSuccessAt']>0);});

test_case('failed half-open probe reopens circuit with exponential cooldown',function(){psm_reset();metisbot_test_set_owned(MetisBot_AI_Circuit_Breaker::OPTION_NAME,array('state'=>'open','failureStreak'=>3,'openCount'=>1,'openUntil'=>time()-1),false);$g=MetisBot_AI_Circuit_Breaker::before_request();$before=time();$r=MetisBot_AI_Circuit_Breaker::record_failure(503,false,'probe failed',$g);$s=$r['state'];assert_same('open',$s['state']);assert_same('probe_failed',$s['reason']);assert_same(2,$s['openCount']);assert_true($s['openUntil']>=$before+119);assert_true($s['openUntil']<=$before+121);});

test_case('terminal HTTP response clears a stale transient streak instead of poisoning the circuit',function(){psm_reset();MetisBot_AI_Circuit_Breaker::record_failure(503,false,'one');MetisBot_AI_Circuit_Breaker::record_failure(503,false,'two');$r=MetisBot_AI_Circuit_Breaker::record_failure(401,false,'auth');assert_false($r['transient']);$s=MetisBot_AI_Circuit_Breaker::get_state();assert_same('closed',$s['state']);assert_same(0,$s['failureStreak']);assert_same(0,$s['openCount']);assert_same('non_transient_response',$s['reason']);});

test_case('connection diagnostics map success auth transient transport invalid endpoint and platform drop states',function(){
    $cases=array(
        array('success',fn()=>metisbot_test_http_response(204,''),'verified',204),
        array('auth',fn()=>metisbot_test_http_response(401,'{}'),'auth_failed',401),
        array('transient',fn()=>metisbot_test_http_response(503,'{}'),'unreachable',503),
        array('transport',fn()=>new WP_Error('network','down'),'unreachable',0),
        array('drop',fn()=>metisbot_test_http_response(403,wp_json_encode(array('error'=>'feature_not_in_plan','action'=>'drop'))),'verified',403),
    );
    foreach($cases as $case){psm_reset();$GLOBALS['wp_remote_handler']=fn($u,$a)=>$case[1]();MetisBot_AI_Platform::post('https://metisbot.ir/api/test');$c=MetisBot_AI_Runtime_Diagnostics::snapshot()['connection'];assert_same($case[2],$c['status'],$case[0]);assert_same($case[3],$c['httpStatus'],$case[0]);}
    psm_reset();MetisBot_AI_Platform::post('https://evil.test/api');$c=MetisBot_AI_Runtime_Diagnostics::snapshot()['connection'];assert_same('config_incomplete',$c['status']);assert_same(0,$c['httpStatus']);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('successful request after transient failures resets the circuit and connection status',function(){psm_reset();$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'');MetisBot_AI_Platform::post('https://metisbot.ir/a');MetisBot_AI_Platform::post('https://metisbot.ir/a');assert_same(2,MetisBot_AI_Circuit_Breaker::get_state()['failureStreak']);$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');MetisBot_AI_Platform::post('https://metisbot.ir/a');assert_same(0,MetisBot_AI_Circuit_Breaker::get_state()['failureStreak']);assert_same('verified',MetisBot_AI_Runtime_Diagnostics::snapshot()['connection']['status']);});

exit(run_registered_tests());
