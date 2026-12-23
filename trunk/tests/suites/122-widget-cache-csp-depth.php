<?php
require_once __DIR__.'/../harness/load-plugin.php';

$GLOBALS['metis_cache_calls'] = array('rocket'=>0,'litespeed'=>0,'w3tc'=>0,'supercache'=>0);
$GLOBALS['metis_cache_throw'] = array('rocket'=>false,'litespeed'=>false,'w3tc'=>false,'supercache'=>false);

if (!function_exists('rocket_clean_domain')) {
    function rocket_clean_domain() {
        $GLOBALS['metis_cache_calls']['rocket']++;
        if (!empty($GLOBALS['metis_cache_throw']['rocket'])) throw new RuntimeException('rocket injected failure');
        return true;
    }
}
if (!function_exists('w3tc_flush_all')) {
    function w3tc_flush_all() {
        $GLOBALS['metis_cache_calls']['w3tc']++;
        if (!empty($GLOBALS['metis_cache_throw']['w3tc'])) throw new RuntimeException('w3tc injected failure');
        return true;
    }
}
if (!function_exists('wp_cache_clear_cache')) {
    function wp_cache_clear_cache() {
        $GLOBALS['metis_cache_calls']['supercache']++;
        if (!empty($GLOBALS['metis_cache_throw']['supercache'])) throw new RuntimeException('supercache injected failure');
        return true;
    }
}

function wccd_reset($overrides=array()) {
    metisbot_test_reset_all();
    $_POST=array(); $_GET=array(); $_SERVER['REQUEST_METHOD']='GET';
    $GLOBALS['metis_cache_calls']=array('rocket'=>0,'litespeed'=>0,'w3tc'=>0,'supercache'=>0);
    $GLOBALS['metis_cache_throw']=array('rocket'=>false,'litespeed'=>false,'w3tc'=>false,'supercache'=>false);
    add_action('litespeed_purge_all', function($reason){
        $GLOBALS['metis_cache_calls']['litespeed']++;
        assert_contains('MetisBot widget configuration changed',(string)$reason);
        if (!empty($GLOBALS['metis_cache_throw']['litespeed'])) throw new RuntimeException('litespeed injected failure');
    }, 10, 1);
    metisbot_test_options($overrides);
    return metisbot_test_connector();
}
function wccd_post_save($connector,$tab,$settings) {
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array(
        'metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),
        'metisbot_ai_action'=>'save_settings',
        'metisbot_ai_tab'=>$tab,
        'metisbot_ai'=>$settings,
    );
    $GLOBALS['wp_throw_on_redirect']=true;
    try { $connector->handle_admin_actions(); fail_test('Expected redirect'); }
    catch (RuntimeException $e) { assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage()); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
}

test_case('2.3.6 the page never waits for MetisBot: the widget handle is this site\'s own boot file, the loader URL (with the connection ?ver=) travels in data-metisbot-loader',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'1','widget_enabled'=>'1','api_key'=>'PUBLIC','load_mode'=>'global'));
    $GLOBALS['wp_is_admin']=false;
    $c->enqueue_widget();
    $reg=$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE];
    assert_same('https://shop.example.test/wp-content/plugins/metisbot-ai/assets/widget-boot.js',$reg['src']);
    assert_same($reg['src'],invoke_private($c,'get_widget_boot_src'));
    $ver=invoke_private($c,'get_widget_script_version');
    assert_same($ver,$reg['ver'],'the boot file carries the connection revision, so cached pages change after a new pairing');
    $out=$c->filter_widget_script_tag('<script id="metisbot-ai-widget-loader-js" src="'.$reg['src'].'?ver='.$ver.'"></script>',MetisBot_AI_Connector::HANDLE,$reg['src'].'?ver='.$ver);
    assert_contains('data-metisbot-loader="https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC&amp;ver='.$ver.'"',$out);
    assert_contains(' src="https://shop.example.test/wp-content/plugins/metisbot-ai/assets/widget-boot.js?ver=',$out);
    assert_true(strpos($out,'src="https://metisbot.ir')===false,'no script tag of the page points at MetisBot');
    assert_contains('data-metisbot-store-api="https://shop.example.test/wp-json/wc/store/v1"',$out);
    assert_contains('data-nowprocket="1"',$out);
    assert_same(1,substr_count($out,'<script'));
});

test_case('2.3.6 the shortcode mode enqueues the same boot file; no API key enqueues nothing',function(){
    $c=wccd_reset(array('widget_enabled'=>'1','api_key'=>'PUBLIC','load_mode'=>'shortcode'));
    $GLOBALS['wp_is_admin']=false;
    assert_same('',$c->shortcode_widget());
    assert_contains('assets/widget-boot.js',$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE]['src']);
    $c=wccd_reset(array('widget_enabled'=>'1','api_key'=>'','load_mode'=>'global'));
    $GLOBALS['wp_is_admin']=false;
    $c->enqueue_widget();
    assert_true(empty($GLOBALS['wp_enqueued_scripts'][MetisBot_AI_Connector::HANDLE]),'no key, no boot file');
    assert_same('',invoke_private($c,'get_widget_loader_url',array(invoke_private($c,'get_options'))));
});

test_case('2.3.6 the boot file is shipped, adds the loader only after the load event and copies the cart hints',function(){
    $js=(string)file_get_contents(dirname(__DIR__,2).'/assets/widget-boot.js');
    assert_contains("w.addEventListener('load', addLoader)",$js);
    assert_contains("if (d.readyState === 'complete')",$js);
    assert_contains("getAttribute('data-metisbot-loader')",$js);
    foreach(array('data-metisbot-store-api','data-metisbot-cart-url','data-metisbot-checkout-url','data-nowprocket') as $a) assert_contains("'".$a."'",$js);
    $manifest=json_decode((string)file_get_contents(dirname(__DIR__,2).'/metisbot-ai-manifest.json'),true);
    assert_true(isset($manifest['files']['assets/widget-boot.js']),'the boot file is in the distribution manifest');
});

test_case('widget loader declares optimizer exclusions including WP Rocket',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'1'));
    $tag='<script id="metisbot-ai-loader-js" src="https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC"></script>';
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC');
    foreach(array('data-cfasync="false"','data-no-optimize="1"','data-no-defer="1"','data-no-minify="1"','data-litespeed-no-optimize="1"','data-nowprocket="1"') as $needle) assert_contains($needle,$out);
});

test_case('widget loader tag tells the loader where the WooCommerce Store API cart and checkout are',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'0'));
    $tag='<script id="metisbot-ai-loader-js" src="https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC"></script>';
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC');
    assert_contains('data-metisbot-store-api="https://shop.example.test/wp-json/wc/store/v1"',$out);
    assert_contains('data-metisbot-cart-url="https://shop.example.test/cart/"',$out);
    assert_contains('data-metisbot-checkout-url="https://shop.example.test/checkout/"',$out);
    assert_contains(' src="https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC"',$out);
    assert_same(1,substr_count($out,'<script'));
    assert_true(strpos($out,'data-cfasync')===false,'store cart attributes do not turn on optimizer exclusions');
});

test_case('store cart attributes keep only http URLs and fail closed when WooCommerce throws',function(){
    $c=wccd_reset();
    try {
        $GLOBALS['wc_cart_url']='javascript:alert(1)'; $GLOBALS['wc_checkout_url']='https://shop.example.test/'.str_repeat('a',2100);
        $attrs=invoke_private($c,'get_store_cart_attributes');
        assert_same(array('data-metisbot-store-api'=>'https://shop.example.test/wp-json/wc/store/v1'),$attrs);
        $GLOBALS['wc_cart_url']=null; $GLOBALS['wc_checkout_url']=' https://shop.example.test/checkout/?a="b" ';
        $attrs=invoke_private($c,'get_store_cart_attributes');
        assert_false(array_key_exists('data-metisbot-cart-url',$attrs));
        assert_same('https://shop.example.test/checkout/?a="b"',$attrs['data-metisbot-checkout-url']);
        $out=$c->filter_widget_script_tag('<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>',MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
        assert_contains('data-metisbot-checkout-url="https://shop.example.test/checkout/?a=&quot;b&quot;"',$out);
        $GLOBALS['wc_cart_url_throw']=true;
        assert_same(array(),invoke_private($c,'get_store_cart_attributes'));
        $out=$c->filter_widget_script_tag('<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>',MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
        assert_true(strpos($out,'data-metisbot-')===false,'no store cart attributes after a WooCommerce failure');
        assert_contains(' async',$out);
    } finally {
        unset($GLOBALS['wc_cart_url'],$GLOBALS['wc_checkout_url'],$GLOBALS['wc_cart_url_throw']);
    }
});

test_case('widget cache fingerprint changes only for render-affecting settings',function(){
    $c=wccd_reset();
    $base=invoke_private($c,'get_options');
    $same=$base; $same['log_level']='debug'; $same['local_logging_enabled']='0';
    assert_same(invoke_private($c,'widget_cache_fingerprint',array($base)),invoke_private($c,'widget_cache_fingerprint',array($same)));
    $alternates=array(
        'widget_enabled'=>($base['widget_enabled']==='1'?'0':'1'),
        'api_key'=>($base['api_key']==='PUBLIC-CHANGED'?'PUBLIC-ALT':'PUBLIC-CHANGED'),
        'load_mode'=>($base['load_mode']==='shortcode'?'global':'shortcode'),
        'anti_optimization_attrs'=>($base['anti_optimization_attrs']==='1'?'0':'1'),
        'exclude_cart'=>($base['exclude_cart']==='1'?'0':'1'),
        'exclude_checkout'=>($base['exclude_checkout']==='1'?'0':'1'),
        'exclude_my_account'=>($base['exclude_my_account']==='1'?'0':'1'),
        'excluded_paths'=>($base['excluded_paths']==='/private'?'/other':'/private'),
    );
    foreach($alternates as $key=>$value){
        $changed=$base; $changed[$key]=$value;
        assert_true(invoke_private($c,'widget_cache_fingerprint',array($base)) !== invoke_private($c,'widget_cache_fingerprint',array($changed)),$key.' must affect widget cache fingerprint');
    }
});

test_case('page cache purge integrates with WP Rocket LiteSpeed W3TC and WP Super Cache',function(){
    $c=wccd_reset();
    invoke_private($c,'purge_widget_page_cache');
    assert_same(1,$GLOBALS['metis_cache_calls']['rocket']);
    assert_same(1,$GLOBALS['metis_cache_calls']['litespeed']);
    assert_same(1,$GLOBALS['metis_cache_calls']['w3tc']);
    assert_same(1,$GLOBALS['metis_cache_calls']['supercache']);
});

test_case('third-party cache purge failures never roll back MetisBot operation',function(){
    $c=wccd_reset();
    $GLOBALS['metis_cache_throw']=array('rocket'=>true,'litespeed'=>true,'w3tc'=>true,'supercache'=>true);
    invoke_private($c,'purge_widget_page_cache');
    foreach(array('rocket','litespeed','w3tc','supercache') as $key) assert_same(1,$GLOBALS['metis_cache_calls'][$key],$key.' purge should be attempted exactly once');
});

test_case('actual widget configuration change purges page caches after durable save',function(){
    $c=wccd_reset(array('api_key'=>'PUBLIC-OLD','widget_enabled'=>'1','load_mode'=>'global'));
    wccd_post_save($c,'widget',array('api_key'=>'PUBLIC-NEW','widget_enabled'=>'1','load_mode'=>'global'));
    $saved=invoke_private($c,'get_options');
    assert_same('PUBLIC-NEW',$saved['api_key']);
    foreach(array('rocket','litespeed','w3tc','supercache') as $key) assert_same(1,$GLOBALS['metis_cache_calls'][$key],$key.' should purge after render config change');
});

test_case('unchanged widget render configuration and non-widget save do not purge page cache',function(){
    $c=wccd_reset(array('api_key'=>'PUBLIC-SAME','widget_enabled'=>'1','load_mode'=>'global','log_level'=>'warning'));
    wccd_post_save($c,'widget',array('api_key'=>'PUBLIC-SAME','widget_enabled'=>'1','load_mode'=>'global','anti_optimization_attrs'=>'1','exclude_checkout'=>'1'));
    foreach($GLOBALS['metis_cache_calls'] as $count) assert_same(0,$count);

    $c=wccd_reset(array('api_key'=>'PUBLIC-SAME','log_level'=>'warning'));
    wccd_post_save($c,'webhooks',array('log_level'=>'debug'));
    foreach($GLOBALS['metis_cache_calls'] as $count) assert_same(0,$count);
});

test_case('documentation defines public widget identifier and CSP frame contract',function(){
    $readme=file_get_contents(dirname(__DIR__,2).'/readme.txt');
    assert_contains('public, non-privileged bot identifier',$readme);
    assert_contains('Content-Security-Policy',$readme);
    assert_contains('script-src',$readme);
    assert_contains('frame-src',$readme);
    assert_contains('frame-ancestors',$readme);
});

exit(run_registered_tests());

// 2.4.1 smart messages: the page type (cart / checkout / order-received) and the product id on the widget tag.
test_case('widget tag says cart, checkout or order-received from WooCommerce conditionals',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'0'));
    $tag='<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>';
    foreach(array('/cart'=>'cart','/checkout'=>'checkout','/checkout/order-received'=>'order-received') as $path=>$type){
        $GLOBALS['wp_current_path']=$path;
        assert_same(array('data-metisbot-page-type'=>$type),invoke_private($c,'get_page_context_attributes'),$path);
        $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
        assert_contains('data-metisbot-page-type="'.$type.'"',$out);
        assert_same(1,substr_count($out,'data-metisbot-page-type'));
    }
    $GLOBALS['wp_current_path']='/';
    assert_same(array(),invoke_private($c,'get_page_context_attributes'),'an ordinary page has no page type');
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
    assert_true(strpos($out,'data-metisbot-page-type')===false&&strpos($out,'data-metisbot-product-id')===false);
});

test_case('widget tag carries the product id only on a single product page with a positive integer id',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'0'));
    $tag='<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>';
    $GLOBALS['wp_product_page_id']=4321;
    assert_same(array('data-metisbot-product-id'=>'4321'),invoke_private($c,'get_page_context_attributes'));
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
    assert_contains('data-metisbot-product-id="4321"',$out);
    assert_contains('data-metisbot-cart-url="https://shop.example.test/cart/"',$out);
    foreach(array(0,-5,'12','<b>',null,1.5) as $bad){
        $GLOBALS['wp_queried_object_id']=$bad;
        assert_same(array(),invoke_private($c,'get_page_context_attributes'),var_export($bad,true));
    }
    unset($GLOBALS['wp_queried_object_id']);
    $GLOBALS['wp_product_page_id']=0; $GLOBALS['wp_queried_object_id']=99;
    assert_same(array(),invoke_private($c,'get_page_context_attributes'),'no product id outside a product page');
});

test_case('page context fails closed without WooCommerce or when WooCommerce throws',function(){
    $c=wccd_reset(array('anti_optimization_attrs'=>'0'));
    $tag='<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>';
    $GLOBALS['wp_current_path']='/cart'; $GLOBALS['wp_product_page_id']=7;
    $GLOBALS['wc_endpoint_throw']=true;
    assert_same(array(),invoke_private($c,'get_page_context_attributes'));
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
    assert_true(strpos($out,'data-metisbot-page-type')===false&&strpos($out,'data-metisbot-product-id')===false);
    assert_contains(' async',$out);
    unset($GLOBALS['wc_endpoint_throw']);
    $GLOBALS['wc_active']=false;
    assert_same(array(),invoke_private($c,'get_page_context_attributes'));
    $out=$c->filter_widget_script_tag($tag,MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');
    assert_true(strpos($out,'data-metisbot-page-type')===false&&strpos($out,'data-metisbot-product-id')===false);
});

test_case('widget boot file copies the page type and product id to the loader tag',function(){
    $js=file_get_contents(dirname(__DIR__,2).'/assets/widget-boot.js');
    foreach(array('data-metisbot-page-type','data-metisbot-product-id') as $a) assert_contains("'".$a."'",$js);
});
