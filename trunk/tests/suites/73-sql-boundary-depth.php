<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sbd_reset(){metisbot_test_reset_all();metisbot_test_options(array('self_runner_enabled'=>'0'));}
function sbd_prod($rel){return file_get_contents(dirname(__DIR__,2).'/'.$rel);}

test_case('queue status filter is bound as data and injection-shaped value cannot widen result set',function(){
    sbd_reset();foreach(array('failed','sent','pending') as $i=>$status)$GLOBALS['wpdb']->seedQueue(array('id'=>$i+1,'event_cursor'=>$i+1,'dedupe_key'=>'k'.$i,'status'=>$status,'updated_at_gmt'=>gmdate('Y-m-d H:i:s')));
    assert_count(1,MetisBot_AI_Webhook_Store::get_queue_items(50,'failed'));
    assert_count(0,MetisBot_AI_Webhook_Store::get_queue_items(50,"failed' OR 1=1 --"));
    assert_count(3,MetisBot_AI_Webhook_Store::get_queue_items(50,''));
});

test_case('queue list limit is clamped before reaching SQL contract',function(){sbd_reset();for($i=1;$i<=220;$i++)$GLOBALS['wpdb']->seedQueue(array('id'=>$i,'event_cursor'=>$i,'dedupe_key'=>'k'.$i,'status'=>'sent','updated_at_gmt'=>sprintf('2026-08-26 01:%02d:%02d',intdiv($i%3600,60),$i%60)));assert_count(1,MetisBot_AI_Webhook_Store::get_queue_items(0));assert_count(200,MetisBot_AI_Webhook_Store::get_queue_items(999999));assert_count(50,MetisBot_AI_Webhook_Store::get_queue_items(array(999)));});

test_case('plugin-owned raw query APIs use wpdb prepare except fixed LAST_INSERT_ID read',function(){
    foreach(array('includes/class-metisbot-ai-lock.php','includes/class-metisbot-ai-webhook-store.php') as $rel){$src=sbd_prod($rel);preg_match_all('/\\$wpdb->(?:query|get_results|get_row|get_var)\\s*\\((.*?)\\);/s',$src,$m);assert_true(count($m[1])>0,$rel);foreach($m[1] as $call){$trim=ltrim($call);if(strpos($trim,"'SELECT LAST_INSERT_ID()'")===0)continue;assert_contains('$wpdb->prepare',$call,$rel.' unprepared DB read/write');}}
});

test_case('store and lock SQL never interpolate request globals into query text',function(){
    $src=sbd_prod('includes/class-metisbot-ai-lock.php')."\n".sbd_prod('includes/class-metisbot-ai-webhook-store.php');foreach(array('$_GET','$_POST','$_REQUEST','$_COOKIE','$_SERVER') as $g)assert_not_contains($g,$src,$g);
});

test_case('dynamic unsynced discovery values are passed through prepare argument arrays',function(){
    $src=sbd_prod('includes/class-metisbot-ai-webhook-store.php');assert_contains('$wpdb->prepare($sql, $args)',$src);assert_true(substr_count($src,'$wpdb->prepare($sql, $args)')>=3);assert_contains('array_fill(0, count($post_types), \'%s\')',$src);assert_contains('array_fill(0, count($taxonomies), \'%s\')',$src);assert_contains('array_fill(0, count($post_statuses), \'%s\')',$src);
});

exit(run_registered_tests());
