<?php
require_once __DIR__.'/../harness/load-plugin.php';
function cfi_options($over=array()){
    $future=gmdate('Y-m-d H:i:s',time()+3600);
    return array_replace(array(
        'integration_token'=>'tok','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','webhook_enabled'=>'1',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>true,'auto_learning'=>true,'expires_at_gmt'=>$future),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'expires_at_gmt'=>$future),
    ),$over);
}

test_case('disabling WordPress content does not disable independent taxonomy or WooCommerce feature gates',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$o=cfi_options(array('wordpress_sync_enabled'=>'0'));
    assert_false(invoke_private($c,'effective_wordpress_content_enabled',array($o)));
    assert_true(invoke_private($c,'effective_wordpress_taxonomy_enabled',array($o)));
    assert_true(invoke_private($c,'effective_woocommerce_enabled',array($o)));
});

test_case('disabling WordPress taxonomy does not widen or disable WordPress content gate',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$o=cfi_options(array('wordpress_taxonomy_sync_enabled'=>'0'));
    assert_true(invoke_private($c,'effective_wordpress_content_enabled',array($o)));
    assert_false(invoke_private($c,'effective_wordpress_taxonomy_enabled',array($o)));
});

test_case('auto learning entitlement remains metadata-only and cannot activate delivery paths',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$future=gmdate('Y-m-d H:i:s',time()+3600);$o=MetisBot_AI_Connector::default_options();$o['capabilities']=array('auto_learning'=>true,'expires_at_gmt'=>$future);$o['remote_policy']=array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'expires_at_gmt'=>$future);$o['wordpress_sync_enabled']='1';$o['wordpress_taxonomy_sync_enabled']='1';$o['woo_endpoint_enabled']='1';
    assert_true(invoke_private($c,'capability_enabled',array('auto_learning',$o)));
    assert_false(invoke_private($c,'effective_wordpress_content_enabled',array($o)));
    assert_false(invoke_private($c,'effective_wordpress_taxonomy_enabled',array($o)));
    assert_false(invoke_private($c,'effective_woocommerce_enabled',array($o)));
});

test_case('WooCommerce Pro downgrade blocks variation-only paths but keeps Basic products available',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();$o=cfi_options();$o['capabilities']['woocommerce_pro']=false;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,array_merge(MetisBot_AI_Connector::default_options(),$o),false);
    assert_true(invoke_private($c,'capability_enabled',array('woocommerce_basic',$o)));assert_false(invoke_private($c,'capability_enabled',array('woocommerce_pro',$o)));
    $req=new WP_REST_Request('GET','/metisbot/v1/products');$req->set_header('x-metisbot-key',metisbot_test_key('tok'));assert_true($c->rest_product_permission_check($req));
});

exit(run_registered_tests());
