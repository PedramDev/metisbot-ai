<?php
require_once __DIR__.'/../harness/load-plugin.php';

function dod_reset($overrides=array()) { metisbot_test_reset_all(); return array(metisbot_test_connector(), metisbot_test_options($overrides)); }

// Explicit checkpoint names are intentional: this suite is also accounting evidence for default_options().
test_case('remote capability refresh stamps capability_checked_at_gmt even for denied payload', function(){
    [$c,$o]=dod_reset();
    $before=time();
    invoke_private($c,'apply_remote_capabilities',array(array('WordPressContentEnabled'=>false),&$o,array()));
    assert_true(isset($o['capability_checked_at_gmt']) && is_string($o['capability_checked_at_gmt']) && $o['capability_checked_at_gmt']!=='');
    $ts=strtotime($o['capability_checked_at_gmt']); assert_true($ts!==false && $ts >= $before-1 && $ts <= time()+1);
});

test_case('remote policy refresh stamps policy_checked_at_gmt for both valid and empty payload', function(){
    [$c,$o]=dod_reset();
    invoke_private($c,'apply_remote_policy',array(array('masterEnabled'=>true,'refreshAfterSeconds'=>300),&$o));
    $first=$o['policy_checked_at_gmt']; assert_true(is_string($first)&&strtotime($first)!==false);
    invoke_private($c,'apply_remote_policy',array(array(),&$o));
    assert_true(is_string($o['policy_checked_at_gmt'])&&strtotime($o['policy_checked_at_gmt'])!==false);
});

test_case('completed initial sync persists last_initial_sync_gmt only after all three domains are done', function(){
    [$c,$o]=dod_reset(array(
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>false,'woocommerce_pro'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>false,'woocommerce_products_enabled'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
    ));
    invoke_private($c,'start_initial_sync',array(''));
    assert_same('',invoke_private($c,'get_options')['last_initial_sync_gmt']);
    $GLOBALS['wp_query_ids']=array(); $GLOBALS['wp_query_max_pages']=1;
    $c->run_initial_sync_slice();
    $done=invoke_private($c,'get_options')['last_initial_sync_gmt'];
    assert_true(is_string($done)&&$done!==''&&strtotime($done)!==false);
});

test_case('self_runner_min_interval_seconds throttles repeat kicks but force bypasses throttle', function(){
    dod_reset(array('integration_token'=>'tok','self_runner_enabled'=>'1','self_runner_min_interval_seconds'=>'60'));
    $a=MetisBot_AI_Webhook_Store::kick_self_runner('first',false); assert_same('dispatched',$a['status']);
    $calls=count($GLOBALS['wp_remote_calls']);
    $b=MetisBot_AI_Webhook_Store::kick_self_runner('second',false); assert_same('throttled',$b['status']); assert_same($calls,count($GLOBALS['wp_remote_calls']));
    $c=MetisBot_AI_Webhook_Store::kick_self_runner('forced',true); assert_same('dispatched',$c['status']); assert_same($calls+1,count($GLOBALS['wp_remote_calls']));
});

test_case('webhook_cleanup_batch_size clamps to documented lower and upper bounds in cleanup SQL', function(){
    dod_reset(array('webhook_cleanup_batch_size'=>'1','webhook_log_retention_days'=>'30'));
    $GLOBALS['wpdb']->sql=array(); MetisBot_AI_Webhook_Store::cleanup_old_logs();
    $dump=var_export($GLOBALS['wpdb']->sql,true); assert_contains('100',$dump);
    $o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array()); $o['webhook_cleanup_batch_size']='999999'; metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    $GLOBALS['wpdb']->sql=array(); MetisBot_AI_Webhook_Store::cleanup_old_logs();
    $dump=var_export($GLOBALS['wpdb']->sql,true); assert_contains('5000',$dump);
});

test_case('every top level default option has explicit test accounting', function(){
    $keys=array_keys(MetisBot_AI_Connector::default_options());
    $root=dirname(__DIR__); $corpus='';
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){
        if($f->isFile() && strtolower($f->getExtension())==='php') $corpus.=file_get_contents($f->getPathname())."\n";
    }
    $missing=array(); foreach($keys as $key){ if(substr_count($corpus,"'".$key."'") < 2 && substr_count($corpus,'"'.$key.'"') < 2) $missing[]=$key; }
    assert_equals(array(),$missing,'unaccounted defaults: '.implode(',',$missing));
});

exit(run_registered_tests());
