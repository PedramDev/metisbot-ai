<?php
require_once __DIR__.'/../harness/load-plugin.php';
function crb_reset(){metisbot_test_reset_all();return metisbot_test_connector();}
function crb_capture(callable $fn){$noise=[];set_error_handler(function($s,$m,$f,$l)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return [$r,$noise];}

test_case('compatibility detector survives corrupt plugin metadata without fatal or warning',function(){
    $c=crb_reset();
    update_option('active_plugins',array('wp-rocket/wp-rocket.php','weird-cache/cache.php'),false);
    $GLOBALS['wp_plugins']=array(
        'wp-rocket/wp-rocket.php'=>array('Name'=>array('WP Rocket')),
        'weird-cache/cache.php'=>array('Name'=>(object)array('x'=>1)),
    );
    [$r,$noise]=crb_capture(fn()=>invoke_private($c,'detect_compatibility_risks'));
    assert_count(0,$noise);
    assert_true(is_array($r));
    assert_true(count($r)>=1);
    foreach($r as $risk){assert_true(is_string($risk['plugin']));assert_true(is_string($risk['basename']));assert_true(is_string($risk['risk']));}
});

test_case('compatibility detector ignores malformed active plugin containers and remains array-shaped',function(){
    $c=crb_reset();
    foreach(array('not-an-array',(object)array('x'=>1),null) as $bad){
        update_option('active_plugins',$bad,false);
        [$r,$noise]=crb_capture(fn()=>invoke_private($c,'detect_compatibility_risks'));
        assert_count(0,$noise);assert_true(is_array($r));
    }
});

test_case('multisite compatibility detector merges sitewide and local plugin inventories once',function(){
    $c=crb_reset();
    $GLOBALS['wp_multisite']=true;
    update_option('active_plugins',array('wp-rocket/wp-rocket.php'),false);
    $GLOBALS['wp_site_options']['active_sitewide_plugins']=array('wordfence/wordfence.php'=>time(),'wp-rocket/wp-rocket.php'=>time());
    $GLOBALS['wp_plugins']=array(
        'wp-rocket/wp-rocket.php'=>array('Name'=>'WP Rocket'),
        'wordfence/wordfence.php'=>array('Name'=>'Wordfence Security'),
    );
    $r=invoke_private($c,'detect_compatibility_risks');
    $base=array_column($r,'basename');sort($base);
    assert_same(array('wordfence/wordfence.php','wp-rocket/wp-rocket.php'),$base);
});

test_case('unknown cache security and firewall-like plugin names are conservatively classified',function(){
    $c=crb_reset();
    update_option('active_plugins',array('custom/plugin.php'),false);
    foreach(array('Fast Cache Engine','Security Guard','Asset Optimizer','Corporate Firewall') as $name){
        $GLOBALS['wp_plugins']=array('custom/plugin.php'=>array('Name'=>$name));
        $r=invoke_private($c,'detect_compatibility_risks');
        assert_count(1,$r,$name);assert_same($name,$r[0]['plugin']);
    }
});

exit(run_registered_tests());
