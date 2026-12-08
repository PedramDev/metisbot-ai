<?php
require_once __DIR__.'/../harness/load-plugin.php';
function wpst_reset(){metisbot_test_reset_all();metisbot_test_options();return metisbot_test_connector();}
function wpst_capture(callable $fn){$noise=array();set_error_handler(function($s,$m)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return array($r,$noise);}

test_case('WordPress content mapper is warning-free and scalar-safe for corrupt content fields',function(){
    $c=wpst_reset();$p=metisbot_test_wp_post(1001,'post','publish','Safe','Safe','Safe');
    $p->post_title=array('bad');$p->post_content=array('bad');$p->post_excerpt=(object)array('x'=>1);$p->post_modified_gmt=array('bad');
    // metisbot-ai#11: with no readable content or excerpt there is nothing to learn.
    [$mapped,$noise]=wpst_capture(fn()=>invoke_private($c,'map_wordpress_content_for_ai',array($p)));
    assert_count(0,$noise);assert_null($mapped);
    $p=metisbot_test_wp_post(1011,'post','publish','Safe','Body text','Safe');
    $p->post_title=array('bad');$p->post_excerpt=(object)array('x'=>1);$p->post_modified_gmt=array('bad');
    [$mapped,$noise]=wpst_capture(fn()=>invoke_private($c,'map_wordpress_content_for_ai',array($p)));
    assert_count(0,$noise);assert_true(is_array($mapped));
    foreach(array('title','content','excerpt','modified_gmt','post_type','status','url','checksum') as $key){assert_true(is_string($mapped[$key]),$key);assert_not_contains('Array',$mapped[$key],$key);}
    assert_same('Body text',$mapped['content']);assert_same('',$mapped['excerpt']);
});

test_case('syncable WordPress post validator rejects corrupt identity/type fields without warnings',function(){
    $c=wpst_reset();$p=metisbot_test_wp_post(1002,'post','publish');
    foreach(array(array('bad'),(object)array('x'=>1)) as $bad){$p->ID=$bad;[$ok,$noise]=wpst_capture(fn()=>invoke_private($c,'is_syncable_wordpress_post',array($p)));assert_false($ok);assert_count(0,$noise);}
    $p=metisbot_test_wp_post(1003,'post','publish');$p->post_type=array('post');[$ok,$noise]=wpst_capture(fn()=>invoke_private($c,'is_syncable_wordpress_post',array($p)));assert_false($ok);assert_count(0,$noise);
});

test_case('WordPress transition with corrupt post fields cannot enqueue malformed payload',function(){
    $c=wpst_reset();$p=metisbot_test_wp_post(1004,'post','publish');$p->post_content=array('bad');$p->post_excerpt=array('bad');$p->post_modified_gmt=array('bad');
    [$r,$noise]=wpst_capture(fn()=>$c->handle_wordpress_content_transition('publish','draft',$p));
    assert_count(0,$noise);assert_count(0,$GLOBALS['wpdb']->queue);
    // An already published post whose content became unreadable is removed with a well-formed snapshot.
    [$r,$noise]=wpst_capture(fn()=>$c->handle_wordpress_content_transition('publish','publish',$p));
    assert_count(0,$noise);assert_count(1,$GLOBALS['wpdb']->queue);assert_same('wordpress.content.deleted',$GLOBALS['wpdb']->queue[0]['event_name']);$payload=json_decode($GLOBALS['wpdb']->queue[0]['payload'],true);assert_true(is_array($payload));assert_not_contains('Array',$GLOBALS['wpdb']->queue[0]['payload']);
});

exit(run_registered_tests());
