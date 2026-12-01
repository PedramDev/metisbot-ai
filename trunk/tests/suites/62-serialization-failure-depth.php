<?php
require_once __DIR__.'/../harness/load-plugin.php';

function sfd_reset($overrides=array()) {
    metisbot_test_reset_all();
    return array(metisbot_test_connector(), metisbot_test_options(array_replace(array(
        'self_runner_enabled'=>'0',
        'webhook_debounce_seconds'=>'0',
        'local_logging_enabled'=>'1',
        'log_level'=>'debug',
    ), $overrides)));
}
function sfd_force_encode_failure(){
    $GLOBALS['wp_json_encode_handler']=function($value,$flags=0,$depth=512){
        if(is_array($value) && !empty($value['__force_json_failure'])) return false;
        return json_encode($value,$flags,$depth);
    };
}
function sfd_capture(callable $fn){
    $noise=array();
    set_error_handler(function($severity,$message,$file,$line) use (&$noise){$noise[]=$message.' @ '.basename($file).':'.$line;return true;});
    try{$result=$fn();}finally{restore_error_handler();}
    return array($result,$noise);
}

test_case('WordPress-like JSON harness repairs invalid UTF-8 instead of assuming raw json_encode semantics',function(){
    sfd_reset();
    $json=wp_json_encode(array('bad'=>"\xB1\x31"));
    assert_true(is_string($json));assert_true(json_decode($json,true)!==null);assert_same(JSON_ERROR_NONE,json_last_error());
});

test_case('connector signed transport fails closed when wp_json_encode itself returns false',function(){
    [$c,$o]=sfd_reset();sfd_force_encode_failure();
    $bad=array('event'=>'health','__force_json_failure'=>true);
    [$r,$noise]=sfd_capture(fn()=>invoke_private($c,'post_signed_payload_result',array('health',$bad)));
    assert_count(0,$noise);
    assert_false($r['success']);assert_false($r['retryable']);assert_same(0,$r['status']);assert_same(0,$r['retryAfter']);
    assert_count(0,$GLOBALS['wp_remote_calls']);
    $logs=metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array());assert_true(count($logs)>=1);
});

test_case('store signed transport fails closed when wp_json_encode itself returns false',function(){
    sfd_reset();sfd_force_encode_failure();
    $bad=array('event'=>'product.updated','cursor'=>1,'__force_json_failure'=>true);
    [$r,$noise]=sfd_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array($bad)));
    assert_count(0,$noise);assert_false($r['success']);assert_false($r['retryable']);assert_same('JSON encoding failed.',$r['message']);
    assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('product enqueue never persists a payload after encoder failure',function(){
    sfd_reset();metisbot_test_wp_post(101,'product');sfd_force_encode_failure();
    $payload=array('id'=>101,'name'=>'P','permalink'=>'https://shop.example.test/p/101','__force_json_failure'=>true);
    // Force the assembled envelope to fail, not just the nested snapshot marker.
    $GLOBALS['wp_json_encode_handler']=function($value,$flags=0,$depth=512){if(is_array($value)&&isset($value['product']['__force_json_failure']))return false;return json_encode($value,$flags,$depth);};
    [$ok,$noise]=sfd_capture(fn()=>MetisBot_AI_Webhook_Store::enqueue_product_event('product.updated',101,'serialization-test',$payload));
    assert_count(0,$noise);assert_false($ok);assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wpdb']->sync);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('WordPress content enqueue never persists a payload after encoder failure',function(){
    sfd_reset();metisbot_test_wp_post(102,'post');
    $payload=array('id'=>102,'url'=>'https://shop.example.test/?p=102','title'=>'T','__force_json_failure'=>true);
    $GLOBALS['wp_json_encode_handler']=function($value,$flags=0,$depth=512){if(is_array($value)&&isset($value['content']['__force_json_failure']))return false;return json_encode($value,$flags,$depth);};
    [$ok,$noise]=sfd_capture(fn()=>MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',102,'serialization-test',$payload));
    assert_count(0,$noise);assert_false($ok);assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wpdb']->sync);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('taxonomy enqueue never persists a payload after encoder failure',function(){
    sfd_reset();metisbot_test_wp_term(103,'category','Cat');
    $payload=array('id'=>103,'taxonomy'=>'category','name'=>'Cat','__force_json_failure'=>true);
    $GLOBALS['wp_json_encode_handler']=function($value,$flags=0,$depth=512){if(is_array($value)&&isset($value['taxonomy']['__force_json_failure']))return false;return json_encode($value,$flags,$depth);};
    [$ok,$noise]=sfd_capture(fn()=>MetisBot_AI_Webhook_Store::enqueue_taxonomy_event('wordpress.taxonomy.updated','category',103,'serialization-test',$payload));
    assert_count(0,$noise);assert_false($ok);assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wpdb']->sync);assert_count(0,$GLOBALS['wp_remote_calls']);
});

test_case('payload checksum returns empty string if encoder reports failure',function(){
    sfd_reset();sfd_force_encode_failure();
    [$sum,$noise]=sfd_capture(fn()=>invoke_private_static('MetisBot_AI_Webhook_Store','payload_checksum',array(array('__force_json_failure'=>true))));
    assert_count(0,$noise);assert_same('',$sum);
});

exit(run_registered_tests());
