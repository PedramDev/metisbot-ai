<?php
/**
 * 2.3.3: cached pages must not keep the previous bot's widget after the site is paired to another bot.
 * Every durable change of what the widget embeds (pairing, key change, widget on/off, load rules, plugin on/off)
 * asks every page cache present to clear, the loader URL carries a connection revision, and the owner is told
 * how to flush a host CDN (Hostinger hCDN) that PHP cannot reach.
 */
require_once __DIR__.'/../harness/load-plugin.php';

const WCP_ALL = array('litespeed','rocket','w3tc','supercache','fastest','cache_enabler','siteground','breeze','nginx_helper','kinsta','wpengine','cloudflare','hummingbird','wp_optimize','comet','swift','pantheon','varnish','autoptimize');
const WCP_INTEGRATION = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

$GLOBALS['wcp_calls']=array(); $GLOBALS['wcp_throw']=array(); $GLOBALS['wcp_args']=array(); $GLOBALS['wcp_stubs']=false;

function wcp_hit($id,$arg=null){ $GLOBALS['wcp_calls'][$id]=($GLOBALS['wcp_calls'][$id]??0)+1; if($arg!==null)$GLOBALS['wcp_args'][$id]=$arg; if(!empty($GLOBALS['wcp_throw'][$id]))throw new RuntimeException($id.' injected failure'); return true; }

/** Declares the public APIs of the cache plugins and hosts the connector knows (once, after the "nothing installed" test). */
function wcp_install_stubs(){
    if($GLOBALS['wcp_stubs'])return; $GLOBALS['wcp_stubs']=true;
    function rocket_clean_domain(){ return wcp_hit('rocket'); }
    function w3tc_flush_all(){ return wcp_hit('w3tc'); }
    function wp_cache_clear_cache($blog_id=0){ return wcp_hit('supercache',$blog_id); }
    function sg_cachepress_purge_everything(){ return wcp_hit('siteground'); }
    function pantheon_wp_clear_edge_all(){ return wcp_hit('pantheon'); }
    function WP_Optimize(){ return new WCP_WPO(); }
    class WCP_WPO { public function get_page_cache(){ return new WCP_WPO_Cache(); } }
    class WCP_WPO_Cache { public function purge(){ return wcp_hit('wp_optimize'); } }
    class WCP_Kinsta_Purge { public function purge_complete_caches(){ return wcp_hit('kinsta'); } }
    class WCP_Cloudflare_Hooks { public function purgeCacheEverything(){ return wcp_hit('cloudflare'); } }
    class WpeCommon { public static function purge_varnish_cache(){ return wcp_hit('wpengine'); } public static function purge_memcached(){ return wcp_hit('wpengine_memcached'); } }
    class comet_cache { public static function clear(){ return wcp_hit('comet'); } }
    class Swift_Performance_Cache { public static function clear_all_cache(){ return wcp_hit('swift'); } }
    class VarnishPurger { public static function the_home_url(){ return 'https://shop.example.test'; } public static function purge_url($url){ return wcp_hit('varnish',$url); } }
    class autoptimizeCache { public static function clearall($propagate=true){ return wcp_hit('autoptimize'); } }
    class WCP_Hostinger_LiteSpeedHooks {}
    class_alias('WCP_Hostinger_LiteSpeedHooks','Hostinger\\Cdn\\LiteSpeedHooks');
}

function wcp_reset($overrides=array(),$stubs=true){
    metisbot_test_reset_all();
    $_POST=array(); $_GET=array(); $_SERVER['REQUEST_METHOD']='GET'; unset($_SERVER['H_PLATFORM']);
    $GLOBALS['wcp_calls']=array(); $GLOBALS['wcp_throw']=array(); $GLOBALS['wcp_args']=array();
    unset($GLOBALS['kinsta_cache'],$GLOBALS['cloudflareHooks'],$GLOBALS['wp_blog_id']);
    if($stubs){
        wcp_install_stubs();
        add_action('litespeed_purge_all',function($reason){ assert_contains('MetisBot widget configuration changed',(string)$reason); wcp_hit('litespeed'); },10,1);
        foreach(array('wpfc_clear_all_cache'=>'fastest','cache_enabler_clear_site_cache'=>'cache_enabler','breeze_clear_all_cache'=>'breeze','rt_nginx_helper_purge_all'=>'nginx_helper','wphb_clear_page_cache'=>'hummingbird') as $hook=>$id){
            add_action($hook,function() use ($id){ wcp_hit($id); },10,0);
        }
        $GLOBALS['kinsta_cache']=(object)array('kinsta_cache_purge'=>new WCP_Kinsta_Purge());
        $GLOBALS['cloudflareHooks']=new WCP_Cloudflare_Hooks();
    }
    metisbot_test_options($overrides);
    return metisbot_test_connector();
}
function wcp_total(){ return array_sum($GLOBALS['wcp_calls']); }
function wcp_post($c,$action,$tab,$settings){
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>$action,'metisbot_ai_tab'=>$tab,'metisbot_ai'=>$settings);
    $GLOBALS['wp_throw_on_redirect']=true;
    try { $c->handle_admin_actions(); fail_test('Expected redirect'); }
    catch (RuntimeException $e) { assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage()); return $e->getMessage(); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
}
function wcp_pairing_answer($api_key,$integration=WCP_INTEGRATION){
    $body=array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>$api_key,'integrationAccountId'=>$integration,'connectorToken'=>'NEW-TOKEN','capabilities'=>array('WordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,wp_json_encode($body));
}
function wcp_notice_html($c,$get,$lang='en'){
    $o=invoke_private($c,'get_options'); $o['ui_language']=$lang; MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    $GLOBALS['wp_admin_language']=$lang==='fa'?'fa_IR':'en_US';
    $_GET=array_merge(array('page'=>'metisbot-ai'),$get);
    ob_start(); $c->admin_notices(); $html=ob_get_clean(); $_GET=array();
    return $html;
}

test_case('no cache plugin installed: the purge asks nothing, returns an empty list and never fails',function(){
    $c=wcp_reset(array(),false);
    assert_same(array(),invoke_private($c,'purge_widget_page_cache'));
    assert_same(0,wcp_total());
});

test_case('every known page cache and host cache is asked to clear when its API is present',function(){
    $c=wcp_reset();
    $purged=invoke_private($c,'purge_widget_page_cache');
    assert_same(WCP_ALL,$purged);
    foreach(WCP_ALL as $id) assert_same(1,$GLOBALS['wcp_calls'][$id]??0,$id.' must be called exactly once');
    assert_same(1,$GLOBALS['wcp_calls']['wpengine_memcached']);
    assert_same(0,$GLOBALS['wcp_args']['supercache'],'single site clears the whole WP Super Cache');
    assert_same('https://shop.example.test/?vhp-regex',$GLOBALS['wcp_args']['varnish']);
    $labels=invoke_private_static('MetisBot_AI_Connector','widget_cache_labels');
    foreach(array_merge(WCP_ALL,array('hostinger_cdn')) as $id) assert_true(isset($labels[$id]) && $labels[$id]!=='',$id.' has a label');
});

test_case('a failing cache never stops the others and never throws',function(){
    $c=wcp_reset();
    foreach(WCP_ALL as $id) $GLOBALS['wcp_throw'][$id]=true;
    $purged=invoke_private($c,'purge_widget_page_cache');
    assert_same(array(),$purged,'nothing is reported as cleared when every call failed');
    foreach(WCP_ALL as $id) assert_same(1,$GLOBALS['wcp_calls'][$id]??0,$id.' must still be attempted');
});

test_case('Hostinger: LiteSpeed purge with Hostinger Tools on the Hostinger platform also reports the Hostinger CDN',function(){
    $c=wcp_reset();
    assert_false(in_array('hostinger_cdn',invoke_private($c,'purge_widget_page_cache'),true),'not on the Hostinger platform');
    $_SERVER['H_PLATFORM']='Hostinger';
    try {
        assert_true(in_array('hostinger_cdn',invoke_private($c,'purge_widget_page_cache'),true));
        $GLOBALS['wp_actions']['litespeed_purge_all']=array();
        assert_false(in_array('hostinger_cdn',invoke_private($c,'purge_widget_page_cache'),true),'without LiteSpeed Cache nothing clears hCDN');
    } finally { unset($_SERVER['H_PLATFORM']); }
});

test_case('multisite clears only the current site in WP Super Cache',function(){
    $c=wcp_reset();
    $GLOBALS['wp_multisite']=true; $GLOBALS['wp_blog_id']=3;
    invoke_private($c,'purge_widget_page_cache');
    assert_same(3,$GLOBALS['wcp_args']['supercache']);
});

test_case('site code can add its own purge through metisbot_ai_purge_page_cache',function(){
    $c=wcp_reset(); $seen=null;
    add_action('metisbot_ai_purge_page_cache',function($purged) use (&$seen){ $seen=$purged; throw new RuntimeException('site purge failure is isolated'); },10,1);
    $purged=invoke_private($c,'purge_widget_page_cache');
    assert_same($purged,$seen);
});

test_case('pairing a fresh site purges the page caches once and the redirect carries the CDN notice',function(){
    $c=wcp_reset(array('pairing_code'=>'','api_key'=>'','widget_enabled'=>'0','setup_completed'=>'0'));
    wcp_pairing_answer('NEW-BOT');
    $msg=wcp_post($c,'connect_pairing_code','setup',array('pairing_code'=>'TS-PAIR-0001'));
    assert_contains('pairing_success=1',$msg);
    assert_contains('cache_notice=1',$msg);
    assert_contains('cache_cleared=litespeed%2Crocket',$msg);
    foreach(WCP_ALL as $id) assert_same(1,$GLOBALS['wcp_calls'][$id]??0,$id.' once per pairing');
    assert_same('NEW-BOT',invoke_private($c,'get_options')['api_key']);
});

test_case('re-pairing to another bot (the wp.topshipping.co case) purges; re-pairing to the same bot only shows the notice',function(){
    $c=wcp_reset(array('api_key'=>'OLD-BOT','widget_enabled'=>'1','setup_completed'=>'1','pairing_code'=>'TS-PAIR-0003'));
    wcp_pairing_answer('NEW-BOT');
    $r=invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options')));
    assert_true($r['ok']);
    assert_same(1,$GLOBALS['wcp_calls']['litespeed']??0);
    assert_same(WCP_ALL,get_private($c,'widget_cache_purged'));

    $c=wcp_reset(array('api_key'=>'SAME-BOT','widget_enabled'=>'1','setup_completed'=>'1','pairing_code'=>'TS-PAIR-0002'));
    wcp_pairing_answer('SAME-BOT');
    $msg=wcp_post($c,'connect_pairing_code','setup',array('pairing_code'=>'TS-PAIR-0002'));
    assert_contains('pairing_success=1',$msg);
    assert_same(0,wcp_total(),'same bot and connection: cached pages are still right');
    assert_contains('cache_notice=1',$msg,'the owner is still reminded about a host CDN');
    assert_not_contains('cache_cleared=',$msg);
});

test_case('a new connection to the same bot key changes the loader URL and so purges',function(){
    $c=wcp_reset(array('api_key'=>'SAME-BOT','widget_enabled'=>'1','pairing_code'=>'TS-PAIR-0004'));
    wcp_pairing_answer('SAME-BOT','7a1f2c3d-1111-4222-8333-944455556666');
    assert_true(invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options')))['ok']);
    assert_same(1,$GLOBALS['wcp_calls']['rocket']??0);
});

test_case('widget tab: key change, widget off and widget on purge and show the notice',function(){
    foreach(array(
        array(array('api_key'=>'K1','widget_enabled'=>'1','load_mode'=>'global'),array('api_key'=>'K2','widget_enabled'=>'1','load_mode'=>'global')),
        array(array('api_key'=>'K1','widget_enabled'=>'1','load_mode'=>'global'),array('api_key'=>'K1','load_mode'=>'global')),
        array(array('api_key'=>'K1','widget_enabled'=>'0','load_mode'=>'global'),array('api_key'=>'K1','widget_enabled'=>'1','load_mode'=>'global')),
    ) as $i=>$case){
        $c=wcp_reset($case[0]);
        $msg=wcp_post($c,'save_settings','widget',$case[1]);
        assert_contains('updated=1',$msg);
        assert_contains('cache_notice=1',$msg,"case $i");
        assert_same(1,$GLOBALS['wcp_calls']['litespeed']??0,"case $i purges once");
    }
});

test_case('changes no cached page shows do not purge',function(){
    $c=wcp_reset(array('api_key'=>'K1','widget_enabled'=>'0','excluded_paths'=>''));
    $msg=wcp_post($c,'save_settings','widget',array('api_key'=>'K1','excluded_paths'=>'/private'));
    assert_not_contains('cache_notice=1',$msg,'widget off: no page embeds it');
    $c=wcp_reset(array('api_key'=>'K1','widget_enabled'=>'1','log_level'=>'error'));
    wcp_post($c,'save_settings','webhooks',array('log_level'=>'debug'));
    assert_true(invoke_private($c,'record_health_report_delivered',array(true)));
    assert_same(0,wcp_total());
    assert_same(array(),invoke_private($c,'widget_cache_notice_args'));
});

test_case('embed signature is empty unless a page embeds the widget',function(){
    $c=wcp_reset();
    assert_same('',invoke_private($c,'widget_embed_signature',array(array('widget_enabled'=>'0','api_key'=>'K'))));
    assert_same('',invoke_private($c,'widget_embed_signature',array(array('widget_enabled'=>'1','api_key'=>'  '))));
    assert_same('',invoke_private($c,'widget_embed_signature',array('not-an-array')));
    $on=array('widget_enabled'=>'1','api_key'=>'K','integration_account_id'=>WCP_INTEGRATION);
    $sig=invoke_private($c,'widget_embed_signature',array($on));
    assert_matches('/^[0-9a-f]{64}$/',$sig);
    $other=$on; $other['integration_account_id']='7a1f2c3d-1111-4222-8333-944455556666';
    assert_true($sig!==invoke_private($c,'widget_embed_signature',array($other)),'the connection is part of the embed');
});

test_case('purge runs once per change and not again from inside itself',function(){
    $c=wcp_reset();
    $off=array('widget_enabled'=>'0','api_key'=>'K'); $on=array('widget_enabled'=>'1','api_key'=>'K');
    assert_false(invoke_private($c,'purge_page_cache_if_widget_changed',array($on,$on)));
    set_private($c,'widget_cache_purge_running',true);
    assert_false(invoke_private($c,'purge_page_cache_if_widget_changed',array($off,$on)));
    assert_same(0,wcp_total());
    set_private($c,'widget_cache_purge_running',false);
    assert_true(invoke_private($c,'purge_page_cache_if_widget_changed',array($off,$on)));
    assert_false(get_private($c,'widget_cache_purge_running'));
    assert_same(1,$GLOBALS['wcp_calls']['litespeed']);
    $args=invoke_private($c,'widget_cache_notice_args');
    assert_same('1',$args['cache_notice']); assert_same(implode(',',WCP_ALL),$args['cache_cleared']);
});

test_case('plugin deactivation and reactivation purge only when the stored widget is on',function(){
    wcp_reset(array('api_key'=>'K1','widget_enabled'=>'1'));
    MetisBot_AI_Connector::deactivate();
    assert_same(1,$GLOBALS['wcp_calls']['litespeed']??0);
    wcp_reset(array('api_key'=>'K1','widget_enabled'=>'0'));
    MetisBot_AI_Connector::deactivate();
    assert_same(0,wcp_total());
    assert_false(invoke_private_static('MetisBot_AI_Connector','purge_page_cache_for_stored_widget',array('broken')));
    wcp_reset(array('api_key'=>'K1','widget_enabled'=>'1'));
    assert_true(invoke_private_static('MetisBot_AI_Connector','purge_page_cache_for_stored_widget',array(invoke_private(metisbot_test_connector(),'get_options'))));
    MetisBot_AI_Connector::activate();
    assert_same(2,$GLOBALS['wcp_calls']['litespeed']??0,'activation with a configured widget purges too');
});

test_case('loader URL version carries the connection revision',function(){
    $c=wcp_reset(array('api_key'=>'BOT-A','widget_enabled'=>'1','load_mode'=>'global'));
    assert_same(MetisBot_AI_Connector::VERSION,invoke_private($c,'get_widget_script_version',array(array('api_key'=>''))));
    $a=invoke_private($c,'get_widget_script_version',array(array('api_key'=>'BOT-A','integration_account_id'=>WCP_INTEGRATION)));
    assert_matches('/^'.preg_quote(MetisBot_AI_Connector::VERSION,'/').'-[0-9a-f]{10}$/',$a);
    assert_same($a,invoke_private($c,'get_widget_script_version',array(array('api_key'=>' BOT-A ','integration_account_id'=>WCP_INTEGRATION))));
    assert_true($a!==invoke_private($c,'get_widget_script_version',array(array('api_key'=>'BOT-B','integration_account_id'=>WCP_INTEGRATION))));
    assert_true($a!==invoke_private($c,'get_widget_script_version',array(array('api_key'=>'BOT-A','integration_account_id'=>'7a1f2c3d-1111-4222-8333-944455556666'))));
    assert_same($a,invoke_private($c,'get_widget_script_version'));
    $GLOBALS['wp_is_admin']=false;
    $c->enqueue_widget();
    assert_same($a,$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE]['ver']);
    // 2.3.6: the registered src is the site's own boot file; the loader URL (apiKey and the same ?ver=) is in data-metisbot-loader.
    assert_contains('assets/widget-boot.js',$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE]['src']);
    $loader=invoke_private($c,'get_widget_loader_url');
    assert_contains('apiKey=BOT-A',$loader);
    assert_contains('ver='.rawurlencode($a),$loader);
    $c=wcp_reset(array('api_key'=>'BOT-A','widget_enabled'=>'1','load_mode'=>'shortcode'));
    $GLOBALS['wp_is_admin']=false;
    $c->shortcode_widget();
    assert_same($a,$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE]['ver']);
});

test_case('the CDN notice names only known caches, explains Hostinger hPanel, escaped, in English and Persian',function(){
    $c=wcp_reset();
    $html=wcp_notice_html($c,array('cache_notice'=>'1','cache_cleared'=>'litespeed,<script>x,rocket,litespeed,hostinger_cdn'));
    assert_contains('metisbot-ai-cache-notice',$html);
    assert_contains('If your site uses a CDN or a host cache',$html);
    assert_contains('Cleared automatically: LiteSpeed Cache, WP Rocket, Hostinger CDN (Hostinger Tools).',$html);
    assert_contains('Websites → Manage site → Performance → CDN',$html);
    assert_contains('Flush cache',$html);
    assert_contains('Cache Manager',$html);
    assert_not_contains('<script',$html);
    assert_same(1,substr_count($html,'LiteSpeed Cache'));
    $html=wcp_notice_html($c,array('cache_notice'=>'1'));
    assert_not_contains('Cleared automatically',$html,'nothing cleared: no list');
    $html=wcp_notice_html($c,array('cache_notice'=>'1','cache_cleared'=>'rocket'),'fa');
    assert_contains('اگر سایت شما CDN یا کش میزبان دارد، کش را پاک کنید تا ویجت ربات جدید نمایش داده شود.',$html);
    assert_contains('WP Rocket',$html);
    assert_not_contains('metisbot-ai-cache-notice',wcp_notice_html($c,array('cache_notice'=>'0','cache_cleared'=>'rocket')));
    ob_start(); invoke_private($c,'render_widget_cache_notice',array(array('x'))); $html=ob_get_clean();
    assert_not_contains('Cleared automatically',$html,'non-scalar input is ignored');
});

test_case('the CDN notice strings exist in all eight admin languages',function(){
    $cat=MetisBot_AI_Admin_Localization::catalog();
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $lang){
        foreach(array('widget_cache_notice','widget_cache_cleared','widget_cache_hostinger_howto','widget_cache_other_hosts') as $key){
            assert_true(isset($cat[$lang][$key]) && $cat[$lang][$key]!=='',"$lang $key");
            if($lang!=='en' && $key!=='widget_cache_cleared') assert_true($cat[$lang][$key]!==$cat['en'][$key],"$lang $key is translated");
        }
        assert_contains('Flush cache',$cat[$lang]['widget_cache_hostinger_howto'],"$lang keeps the hPanel button name");
    }
});

exit(run_registered_tests());
