<?php
require_once __DIR__.'/../harness/load-plugin.php';
function dvs_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function dvs_capture(callable $fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('database version finalizer repairs corrupt connector checkpoint without warning when schema is current',function(){
    $c=dvs_reset();
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);
    metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,array('1.8.0'),false);
    [$r,$noise]=dvs_capture(fn()=>$c->maybe_finalize_database_version());
    assert_count(0,$noise);assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
});

test_case('database version finalizer leaves connector checkpoint untouched when schema checkpoint is corrupt',function(){
    $c=dvs_reset();
    metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,array(MetisBot_AI_Webhook_Store::DB_VERSION),false);
    metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'1.8.0',false);
    [$r,$noise]=dvs_capture(fn()=>$c->maybe_finalize_database_version());
    assert_count(0,$noise);assert_same('1.8.0',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION));
});

test_case('client IP helper accepts scalar server value and rejects containers warning-free',function(){
    $c=dvs_reset();
    $_SERVER['REMOTE_ADDR']='203.0.113.9';assert_same('203.0.113.9',invoke_private($c,'get_client_ip'));
    foreach(array(array('127.0.0.1'),(object)array('x'=>1)) as $bad){$_SERVER['REMOTE_ADDR']=$bad;[$ip,$noise]=dvs_capture(fn()=>invoke_private($c,'get_client_ip'));assert_same('',$ip);assert_count(0,$noise);}
    unset($_SERVER['REMOTE_ADDR']);assert_same('',invoke_private($c,'get_client_ip'));
});

test_case('failed REST authentication audit never serializes malformed REMOTE_ADDR containers',function(){
    $c=dvs_reset();
    $_SERVER['REMOTE_ADDR']=array('127.0.0.1');
    $r=new WP_REST_Request('GET','/metisbot/v1/status');$r->set_header('x-metisbot-key','wrong');
    [$out,$noise]=dvs_capture(fn()=>$c->rest_token_permission_check($r));
    assert_instance_of('WP_Error',$out);assert_count(0,$noise);
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());
    $json=wp_json_encode($logs,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    assert_not_contains('Array',$json);assert_not_contains('127.0.0.1',$json);
});

exit(run_registered_tests());
