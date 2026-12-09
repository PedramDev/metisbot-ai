<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sep_base(){metisbot_test_reset_all();return metisbot_test_options();}
function sep_cap($options,$key){return invoke_private_static('MetisBot_AI_Webhook_Store','capability_enabled',array($options,$key));}
function sep_pol($options,$key){return invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($options,$key));}

test_case('store capabilities accept only exact boolean true and known capability keys',function(){
    $base=sep_base();
    foreach(array(false,0,1,'1','true','false','yes',array(true),(object)array('x'=>1),null) as $v){$o=$base;$o['capabilities']['wordpress_content']=$v;assert_false(sep_cap($o,'wordpress_content'),'accepted '.var_export($v,true));}
    $o=$base;$o['capabilities']['wordpress_content']=true;assert_true(sep_cap($o,'wordpress_content'));
    $o['capabilities']['invented_capability']=true;assert_false(sep_cap($o,'invented_capability'));
});

test_case('store capability lease rejects missing invalid impossible and expired expiry when a capability is enabled',function(){
    $base=sep_base();$base['capabilities']['wordpress_content']=true;
    foreach(array('',null,array('bad'),'not-a-date','2026-02-31','2026-13-01T00:00:00Z',gmdate('c',time()-691200)) as $expiry){$o=$base;$o['capabilities']['expires_at_gmt']=$expiry;assert_false(sep_cap($o,'wordpress_content'),'accepted expiry '.var_export($expiry,true));}
    $base['capabilities']['expires_at_gmt']=gmdate('c',time()+3600);assert_true(sep_cap($base,'wordpress_content'));
});

test_case('store remote policy accepts only exact boolean master and feature flags from known policy keys',function(){
    $base=sep_base();
    foreach(array('false','1',1,array(true),null) as $v){$o=$base;$o['remote_policy']['master_enabled']=$v;$o['remote_policy']['wordpress_content_enabled']=true;assert_false(sep_pol($o,'wordpress_content_enabled'));}
    foreach(array('false','1',1,array(true),null) as $v){$o=$base;$o['remote_policy']['master_enabled']=true;$o['remote_policy']['wordpress_content_enabled']=$v;assert_false(sep_pol($o,'wordpress_content_enabled'));}
    $o=$base;$o['remote_policy']['master_enabled']=true;$o['remote_policy']['wordpress_content_enabled']=true;assert_true(sep_pol($o,'wordpress_content_enabled'));
    $o['remote_policy']['invented_policy']=true;assert_false(sep_pol($o,'invented_policy'));
});

test_case('store policy lease rejects missing malformed impossible and expired timestamps',function(){
    $base=sep_base();$base['remote_policy']['master_enabled']=true;$base['remote_policy']['wordpress_content_enabled']=true;
    foreach(array('',null,array('bad'),'not-a-date','2026-02-31','2026-13-01T00:00:00Z',gmdate('c',time()-691200)) as $expiry){$o=$base;$o['remote_policy']['expires_at_gmt']=$expiry;assert_false(sep_pol($o,'wordpress_content_enabled'),'accepted expiry '.var_export($expiry,true));}
    $base['remote_policy']['expires_at_gmt']=gmdate('c',time()+3600);assert_true(sep_pol($base,'wordpress_content_enabled'));
});

test_case('queue behavior uses strict store entitlement semantics and cannot enqueue on string truthy legacy state',function(){
    $o=sep_base();metisbot_test_wp_post(801,'post');$payload=invoke_private(metisbot_test_connector(),'map_wordpress_content_for_ai',array($GLOBALS['wp_posts'][801]));
    $o['capabilities']['wordpress_content']='false';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',801,'strict-test',$payload));assert_count(0,$GLOBALS['wpdb']->queue);
    $o['capabilities']['wordpress_content']=true;$o['remote_policy']['wordpress_content_enabled']='false';metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);assert_false(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',801,'strict-test',$payload));assert_count(0,$GLOBALS['wpdb']->queue);
});

test_case('store remote_lease_expiry_timestamp parser is strict and UTC-stable',function(){
    $valid=invoke_private_static('MetisBot_AI_Webhook_Store','remote_lease_expiry_timestamp',array('2026-08-26T12:34:56Z'));assert_same(strtotime('2026-08-26 12:34:56 UTC'),$valid);
    foreach(array('',array('x'),'2026-02-31','2026-08-26T25:00:00Z',"2026-08-26T12:00:00Z\0evil") as $v)assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','remote_lease_expiry_timestamp',array($v)));
});

exit(run_registered_tests());
