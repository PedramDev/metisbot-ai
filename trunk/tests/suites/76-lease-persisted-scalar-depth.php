<?php
require_once __DIR__.'/../harness/load-plugin.php';
function lps_reset(){metisbot_test_reset_all();$o=metisbot_test_options();return array(metisbot_test_connector(),$o);}
function lps_capture(callable $fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('persisted capability booleans accept only actual boolean true',function(){
    [$c,$o]=lps_reset();
    foreach(array(false,0,0.0,'','0','false','no','off','yes','on','1',1,array(1),(object)array('x'=>1)) as $value){
        $x=$o;$x['capabilities']['wordpress_content']=$value;
        [$enabled,$noise]=lps_capture(fn()=>invoke_private($c,'capability_enabled',array('wordpress_content',$x)));
        assert_false($enabled,'persisted capability widened for '.var_export($value,true));assert_count(0,$noise);
    }
    $o['capabilities']['wordpress_content']=true;
    assert_true(invoke_private($c,'capability_enabled',array('wordpress_content',$o)));
});

test_case('persisted remote policy booleans accept only actual boolean true',function(){
    [$c,$o]=lps_reset();
    foreach(array(false,0,0.0,'','0','false','no','off','yes','on','1',1,array(1),(object)array('x'=>1)) as $value){
        $x=$o;$x['remote_policy']['master_enabled']=true;$x['remote_policy']['wordpress_content_enabled']=$value;
        [$enabled,$noise]=lps_capture(fn()=>invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$x)));
        assert_false($enabled,'persisted policy widened for '.var_export($value,true));assert_count(0,$noise);
    }
    $o['remote_policy']['wordpress_content_enabled']=true;
    assert_true(invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$o)));
});

test_case('malformed or missing capability lease expiry fails closed',function(){
    [$c,$o]=lps_reset();
    foreach(array('', 'not-a-date', '2026-02-31', '2025-02-29', "2026-08-26\0evil", array('bad'), (object)array('x'=>1)) as $expiry){
        $x=$o;$x['capabilities']['wordpress_content']=true;$x['capabilities']['expires_at_gmt']=$expiry;
        [$enabled,$noise]=lps_capture(fn()=>invoke_private($c,'capability_enabled',array('wordpress_content',$x)));
        [$expired,$noise2]=lps_capture(fn()=>invoke_private($c,'capability_lease_expired',array($x)));
        assert_false($enabled,'capability invalid expiry widened access: '.var_export($expiry,true));assert_true($expired);assert_count(0,$noise);assert_count(0,$noise2);
    }
});

test_case('malformed or missing policy lease expiry fails closed',function(){
    [$c,$o]=lps_reset();
    foreach(array('', 'not-a-date', '2026-02-31', '2025-02-29', "2026-08-26\0evil", array('bad'), (object)array('x'=>1)) as $expiry){
        $x=$o;$x['remote_policy']['master_enabled']=true;$x['remote_policy']['wordpress_content_enabled']=true;$x['remote_policy']['expires_at_gmt']=$expiry;
        [$enabled,$noise]=lps_capture(fn()=>invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$x)));
        [$expired,$noise2]=lps_capture(fn()=>invoke_private($c,'remote_policy_lease_expired',array($x)));
        assert_false($enabled,'policy invalid expiry widened access: '.var_export($expiry,true));assert_true($expired);assert_count(0,$noise);assert_count(0,$noise2);
    }
});

test_case('valid capability and policy lease timestamps preserve exact future and expired semantics',function(){
    [$c,$o]=lps_reset();
    foreach(array(gmdate('Y-m-d H:i:s',time()+3600),gmdate('c',time()+3600)) as $future){
        $x=$o;$x['capabilities']['expires_at_gmt']=$future;$x['remote_policy']['expires_at_gmt']=$future;
        assert_true(invoke_private($c,'capability_enabled',array('wordpress_content',$x)));assert_false(invoke_private($c,'capability_lease_expired',array($x)));
        assert_true(invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$x)));assert_false(invoke_private($c,'remote_policy_lease_expired',array($x)));
    }
    $stale=gmdate('Y-m-d H:i:s',time()-2);$x=$o;$x['capabilities']['expires_at_gmt']=$stale;$x['remote_policy']['expires_at_gmt']=$stale;
    assert_true(invoke_private($c,'capability_enabled',array('wordpress_content',$x)));assert_true(invoke_private($c,'capability_lease_expired',array($x)));
    assert_true(invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$x)));assert_true(invoke_private($c,'remote_policy_lease_expired',array($x)));
    $past=gmdate('Y-m-d H:i:s',time()-691200);$o['capabilities']['expires_at_gmt']=$past;$o['remote_policy']['expires_at_gmt']=$past;
    assert_false(invoke_private($c,'capability_enabled',array('wordpress_content',$o)));assert_true(invoke_private($c,'capability_lease_expired',array($o)));
    assert_false(invoke_private($c,'remote_policy_enabled',array('wordpress_content_enabled',$o)));assert_true(invoke_private($c,'remote_policy_lease_expired',array($o)));
});


test_case('remote lease expiry parser accepts only strict supported timestamp formats',function(){
    [$c,$o]=lps_reset();
    $future=time()+3600;
    foreach(array(gmdate('Y-m-d H:i:s',$future),gmdate('c',$future),gmdate('Y-m-d\TH:i:s\Z',$future)) as $value){$ts=invoke_private($c,'remote_lease_expiry_timestamp',array($value));assert_true(is_int($ts));assert_true(abs($ts-$future)<=1);}
    foreach(array('', 'tomorrow', '2026-02-31', array('bad')) as $bad)assert_false(invoke_private($c,'remote_lease_expiry_timestamp',array($bad)));
});

exit(run_registered_tests());
