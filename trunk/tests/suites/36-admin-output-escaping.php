<?php
require_once __DIR__.'/../harness/load-plugin.php';
function aox_reset($overrides=array()){metisbot_test_reset_all();$GLOBALS['wp_admin_language']='fa_IR';return array(metisbot_test_connector(),metisbot_test_options($overrides));}
function aox_capture($c,$method,$args=array()){ob_start();invoke_private($c,$method,$args);return ob_get_clean();}

$evil='<img src=x onerror=alert(1)><script>alert(2)</script>"\'><svg/onload=alert(3)>';

test_case('sync table HTML escapes malicious titles technical keys event status error and links',function()use($evil){
    [$c,$o]=aox_reset();
    metisbot_test_post(901,'post','publish',$evil);
    $item=array('object_type'=>'wordpress_content','object_id'=>901,'object_key'=>$evil,'last_event_name'=>$evil,'status'=>$evil,'updated_at_gmt'=>'2026-08-26 00:00:00','last_error'=>$evil);
    $html=aox_capture($c,'render_sync_items_table',array(array($item),true));
    assert_not_contains('<script>',$html); assert_not_contains('<img src=x',$html); assert_not_contains('<svg/onload',$html);
    assert_contains('&lt;img',$html); assert_contains('&lt;script&gt;',$html);
});

test_case('failed item table HTML escapes persisted malicious queue error and event data',function()use($evil){
    [$c,$o]=aox_reset();
    $item=array('id'=>9,'object_type'=>'product','object_id'=>0,'dedupe_key'=>$evil,'event_name'=>$evil,'attempts'=>2,'updated_at_gmt'=>'2026-08-26 00:00:00','last_error'=>$evil);
    $html=aox_capture($c,'render_failed_items_table',array(array($item)));
    assert_not_contains('<script>',$html); assert_not_contains('<img src=x',$html); assert_not_contains('<svg/onload',$html); assert_contains('&lt;',$html);
});

test_case('build integrity version fields are escaped before admin output',function()use($evil){
    [$c,$o]=aox_reset();
    $html=aox_capture($c,'render_build_integrity_card',array(array('runtimeVersion'=>$evil,'fileVersion'=>$evil,'databaseVersion'=>$evil,'allMatch'=>false)));
    assert_not_contains('<script>',$html); assert_not_contains('<img src=x',$html); assert_contains('&lt;script&gt;',$html);
});

test_case('health diagnostic check labels and messages are escaped even when transient is corrupt',function()use($evil){
    [$c,$o]=aox_reset();
    metisbot_test_set_transient_owned(MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX.get_current_user_id(),array('checks'=>array(array('label'=>$evil,'status'=>'fail','message'=>$evil))),300);
    $html=aox_capture($c,'render_health_tab',array(invoke_private($c,'get_options')));
    assert_not_contains('<script>',$html); assert_not_contains('<img src=x',$html); assert_contains('&lt;script&gt;',$html);
});

test_case('admin queue tables tolerate corrupt non scalar persisted row fields without warnings',function(){
    [$c,$o]=aox_reset();
    $bad=array('object_type'=>array('bad'),'object_id'=>array(1),'object_key'=>array('bad'),'dedupe_key'=>array('bad'),'last_event_name'=>array('bad'),'event_name'=>array('bad'),'status'=>array('bad'),'updated_at_gmt'=>array('bad'),'last_error'=>array('bad'),'attempts'=>array(2),'id'=>array(9));
    $html=aox_capture($c,'render_sync_items_table',array(array($bad),true)); assert_true(is_string($html));
    $html=aox_capture($c,'render_failed_items_table',array(array($bad))); assert_true(is_string($html));
});

test_case('admin notices ignore non scalar query values and never reflect attacker HTML',function()use($evil){
    [$c,$o]=aox_reset(); $_GET=array('page'=>'metisbot-ai','updated'=>array($evil),'pairing_failed'=>$evil);
    ob_start();$c->admin_notices();$html=ob_get_clean();
    assert_not_contains('<script>',$html); assert_not_contains('<img src=x',$html); assert_not_contains($evil,$html);
});

exit(run_registered_tests());
