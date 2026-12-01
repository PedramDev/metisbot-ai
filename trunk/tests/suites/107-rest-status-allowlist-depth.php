<?php
require_once __DIR__.'/../harness/load-plugin.php';

test_case('status endpoint allowlists persisted capability policy subscription and initial-sync fields',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$o=MetisBot_AI_Connector::default_options();$o['integration_token']='tok';
    $o['capabilities']=array('wordpress_content'=>true,'woocommerce_basic'=>true,'integration_token'=>'LEAK-CAP','nested'=>array('password'=>'LEAK'),'expires_at_gmt'=>'2030-01-01 00:00:00','refresh_after_seconds'=>99999);
    $o['remote_policy']=array('master_enabled'=>true,'wordpress_content_enabled'=>true,'authorization'=>'LEAK-POL','unknown'=>array('secret'=>'LEAK'),'expires_at_gmt'=>'2030-01-01 00:00:00','refresh_after_seconds'=>99999,'version'=>'7');
    $o['last_platform_status']=array('checkedAtUtc'=>'2030-01-01T00:00:00Z','hasActiveSubscription'=>true,'apiKey'=>'LEAK-STATUS','activePlanNames'=>array('A'));
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);
    metisbot_test_set_owned('metisbot_ai_initial_sync_state',array('content_page'=>2,'content_done'=>true,'taxonomy_names'=>array('category',array('bad'),'post_tag'),'integration_token'=>'LEAK-INITIAL','unknown'=>array('secret'=>'LEAK'),'started_at_gmt'=>'2030-01-01T00:00:00Z'),false);
    $r=new WP_REST_Request('GET','/metisbot/v1/status');$d=$c->rest_status($r)->get_data();$json=wp_json_encode($d);
    foreach(array('LEAK-CAP','LEAK-POL','LEAK-STATUS','LEAK-INITIAL','integration_token','authorization','apiKey','unknown') as $needle)assert_not_contains($needle,$json,$needle);
    assert_same(true,$d['capabilities']['wordpress_content']);assert_same(true,$d['connector_policy']['master_enabled']);assert_same(3600,$d['capabilities']['refresh_after_seconds']);assert_same(3600,$d['connector_policy']['refresh_after_seconds']);
    assert_same(array('category','post_tag'),$d['initial_sync']['taxonomy_names']);assert_same(2,$d['initial_sync']['content_page']);assert_same(true,$d['initial_sync']['content_done']);
});

test_case('status endpoint converts corrupt internal booleans to strict false rather than truthy strings',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$o=MetisBot_AI_Connector::default_options();$o['capabilities']=array('wordpress_content'=>'true','woocommerce_basic'=>1);$o['remote_policy']=array('master_enabled'=>'1','wordpress_content_enabled'=>array(true));metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);metisbot_test_set_owned('metisbot_ai_initial_sync_state',array('content_done'=>'1','product_done'=>1,'taxonomy_done'=>true),false);
    $d=$c->rest_status(new WP_REST_Request('GET','/metisbot/v1/status'))->get_data();
    assert_false($d['capabilities']['wordpress_content']);assert_false($d['capabilities']['woocommerce_basic']);assert_false($d['connector_policy']['master_enabled']);assert_false($d['connector_policy']['wordpress_content_enabled']);assert_false($d['initial_sync']['content_done']);assert_false($d['initial_sync']['product_done']);assert_true($d['initial_sync']['taxonomy_done']);
});

exit(run_registered_tests());
