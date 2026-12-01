<?php
require_once __DIR__.'/../harness/load-plugin.php';
function pcd_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function pcd_checksum($payload){$copy=$payload;unset($copy['checksum']);$json=wp_json_encode($copy,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);return hash('sha256',$json);}

test_case('WordPress AI content enforces documented content and excerpt bounds',function(){
    $c=pcd_reset();$p=metisbot_test_wp_post(201,'post','publish','T',str_repeat('C',260000),'<b>'.str_repeat('E',21000).'</b>');
    $r=invoke_private($c,'map_wordpress_content_for_ai',array($p));
    assert_true(is_array($r));assert_same(250000,strlen($r['content']));assert_same(20000,strlen($r['excerpt']));assert_not_contains('<b>',$r['excerpt']);
});

test_case('WordPress content checksum exactly binds the exported payload and is deterministic',function(){
    $c=pcd_reset();$p=metisbot_test_wp_post(202,'post','publish','Title','Body','Excerpt');
    $a=invoke_private($c,'map_wordpress_content_for_ai',array($p));$b=invoke_private($c,'map_wordpress_content_for_ai',array($p));
    assert_same(pcd_checksum($a),$a['checksum']);assert_same($a['checksum'],$b['checksum']);assert_matches('/^[a-f0-9]{64}$/',$a['checksum']);
});

test_case('WordPress content checksum changes when synchronized material changes',function(){
    $c=pcd_reset();$p=metisbot_test_wp_post(203,'post','publish','Title','Body A','Excerpt');$a=invoke_private($c,'map_wordpress_content_for_ai',array($p));$p->post_content='Body B';$b=invoke_private($c,'map_wordpress_content_for_ai',array($p));assert_true($a['checksum']!==$b['checksum']);
});

test_case('taxonomy checksum exactly binds exported taxonomy payload',function(){
    $c=pcd_reset();$t=metisbot_test_wp_term(204,'category','Category');$a=invoke_private($c,'map_taxonomy_term_for_ai',array($t,'category'));assert_true(is_array($a));assert_same(pcd_checksum($a),$a['checksum']);assert_matches('/^[a-f0-9]{64}$/',$a['checksum']);
});

test_case('taxonomy checksum changes when material term data changes',function(){
    $c=pcd_reset();$t=metisbot_test_wp_term(205,'category','Before');$a=invoke_private($c,'map_taxonomy_term_for_ai',array($t,'category'));$t->name='After';$b=invoke_private($c,'map_taxonomy_term_for_ai',array($t,'category'));assert_true($a['checksum']!==$b['checksum']);
});

test_case('payload checksum helper uses the same exact JSON representation on repeat calls',function(){
    pcd_reset();$p=array('z'=>1,'nested'=>array('fa'=>'سلام','n'=>2),'url'=>'https://shop.example.test/a/b');$a=invoke_private_static('MetisBot_AI_Webhook_Store','payload_checksum',array($p));$b=invoke_private_static('MetisBot_AI_Webhook_Store','payload_checksum',array($p));assert_same($a,$b);assert_same(hash('sha256',wp_json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),$a);
});

exit(run_registered_tests());
