<?php
require_once __DIR__.'/../harness/load-plugin.php';
function hab_reset(){
    metisbot_test_reset_all();
    metisbot_test_options(array(
        'wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','webhook_enabled'=>'1',
        'webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','integration_token'=>'hook-token',
    ));
    return metisbot_test_connector();
}
function hab_capture(callable $fn){$noise=[];set_error_handler(function($s,$m,$f,$l)use(&$noise){$noise[]=$m;return true;});try{$r=$fn();}finally{restore_error_handler();}return [$r,$noise];}
function hab_assert_quiet(callable $fn,$label){$before=count($GLOBALS['wpdb']->queue);[$r,$noise]=hab_capture($fn);assert_count(0,$noise,$label);assert_same($before,count($GLOBALS['wpdb']->queue),$label.' queue');assert_count(0,$GLOBALS['wp_remote_calls'],$label.' http');}

test_case('WordPress content deletion hook rejects malformed post id quietly',function(){
    $c=hab_reset();foreach(array(array(1),(object)array('x'=>1),null) as $bad)hab_assert_quiet(fn()=>$c->send_wordpress_content_deleted($bad),'wp delete');
});

test_case('taxonomy lifecycle hooks reject malformed identifiers and taxonomy values quietly',function(){
    $c=hab_reset();
    hab_assert_quiet(fn()=>$c->handle_taxonomy_created(array(1),0,array('category')),'taxonomy created');
    hab_assert_quiet(fn()=>$c->handle_taxonomy_updated((object)array('x'=>1),0,(object)array('x'=>1)),'taxonomy updated');
    hab_assert_quiet(fn()=>$c->handle_taxonomy_deleted(array(1),0,array('category'),null,array()),'taxonomy deleted');
    hab_assert_quiet(fn()=>$c->handle_taxonomy_meta_changed(1,array(2),'x','y'),'taxonomy meta');
});

test_case('Woo product create update variation hooks reject malformed ids quietly',function(){
    $c=hab_reset();
    foreach(array(array(1),(object)array('x'=>1),null) as $bad){
        hab_assert_quiet(fn()=>$c->schedule_product_created_webhook($bad),'create');
        hab_assert_quiet(fn()=>$c->schedule_product_updated_webhook($bad),'update');
        hab_assert_quiet(fn()=>$c->schedule_variation_updated_webhook($bad),'variation');
        hab_assert_quiet(fn()=>$c->schedule_product_stock_webhook($bad),'stock');
    }
});

test_case('Woo post content hook rejects malformed id and malformed post objects quietly',function(){
    $c=hab_reset();
    hab_assert_quiet(fn()=>$c->schedule_product_content_webhook(array(1),(object)array(),(object)array()),'content id');
    hab_assert_quiet(fn()=>$c->schedule_product_content_webhook(999,array('post_name'=>'x'),array('post_name'=>'y')),'content objects');
});

test_case('Woo meta hook rejects malformed object id and meta key quietly',function(){
    $c=hab_reset();
    hab_assert_quiet(fn()=>$c->schedule_product_meta_webhook(1,array(2),array('_price'),'x'),'meta id');
    $GLOBALS['wp_posts'][5]=new WP_Post(array('ID'=>5,'post_type'=>'product','post_status'=>'publish'));
    hab_assert_quiet(fn()=>$c->schedule_product_meta_webhook(1,5,array('_price'),'x'),'meta key');
});

test_case('Woo terms hook rejects malformed object id and taxonomy quietly',function(){
    $c=hab_reset();
    hab_assert_quiet(fn()=>$c->schedule_product_terms_webhook(array(1),array(),array(),array('product_cat'),false,array()),'terms id');
    $GLOBALS['wp_posts'][6]=new WP_Post(array('ID'=>6,'post_type'=>'product','post_status'=>'publish'));
    hab_assert_quiet(fn()=>$c->schedule_product_terms_webhook(6,array(),array(),array('product_cat'),false,array()),'terms taxonomy');
});

test_case('Woo delete and scheduled send hooks reject malformed arguments quietly',function(){
    $c=hab_reset();
    foreach(array(array(1),(object)array('x'=>1)) as $bad){
        hab_assert_quiet(fn()=>$c->send_product_trashed_webhook($bad),'trash');
        hab_assert_quiet(fn()=>$c->send_product_deleted_webhook($bad),'delete');
    }
    hab_assert_quiet(fn()=>$c->send_scheduled_product_webhook(array('product.updated'),array(7)),'scheduled');
});

test_case('content transition ignores non-post input and non-scalar statuses without warning',function(){
    $c=hab_reset();
    hab_assert_quiet(fn()=>$c->handle_wordpress_content_transition(array('publish'),array('draft'),'not-post'),'content transition');
});

exit(run_registered_tests());
