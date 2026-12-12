<?php
// 2.3.2: the plugin follows the MetisBot platform's WooCommerce rule (#1112 phase 2): variations and attributes
// are WooCommerce Basic; only related / up-sell / cross-sell events need Pro. Up to 2.3.1 the Synchronization tab
// locked "Variation changes" behind Pro (saving the tab on Basic stored it as off) and global attribute (pa_*)
// term changes were dropped without Pro. The queue also showed woocommerce.taxonomy.* as a raw event name.
require_once __DIR__.'/../harness/load-plugin.php';
require_once __DIR__.'/../harness/framework.php';

function wbv_basic($over=array()){
    metisbot_test_reset_all();
    return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0',
        'capabilities'=>array('woocommerce_basic'=>true,'woocommerce_pro'=>false)),$over));
}
function wbv_c(){return metisbot_test_connector();}
function wbv_webhooks_html($options){ob_start();invoke_private(wbv_c(),'render_webhooks_tab',array($options));return ob_get_clean();}
// The <input> tag of one Synchronization-tab event checkbox.
function wbv_input($html,$key){
    assert_true((bool)preg_match('/<input type="checkbox" name="metisbot_ai\['.preg_quote($key,'/').'\]"[^>]*>/',$html,$m),$key.' checkbox missing');
    return $m[0];
}
function wbv_stored(){$o=MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array());return is_array($o)?$o:array();}

// ---- Synchronization tab and feature gate ----

test_case('2.3.2 Synchronization tab: Variation changes is enabled on WooCommerce Basic, related products stay Pro',function(){
    $o=wbv_basic();$GLOBALS['wp_admin_language']='en_US';
    $html=wbv_webhooks_html(invoke_private(wbv_c(),'get_options'));
    assert_not_contains('disabled',wbv_input($html,'webhook_event_variation_changed'));
    assert_contains('checked',wbv_input($html,'webhook_event_variation_changed'));
    assert_not_contains('disabled',wbv_input($html,'webhook_event_taxonomy_changed'));
    assert_contains('disabled',wbv_input($html,'webhook_event_related_changed'));
});

test_case('2.3.2 Synchronization tab: the MetisBot panel and a missing Basic plan still lock Variation changes',function(){
    wbv_basic(array('remote_policy'=>array('variation_changed_enabled'=>false)));
    assert_contains('disabled',wbv_input(wbv_webhooks_html(invoke_private(wbv_c(),'get_options')),'webhook_event_variation_changed'));
    wbv_basic(array('capabilities'=>array('woocommerce_basic'=>false)));
    assert_contains('disabled',wbv_input(wbv_webhooks_html(invoke_private(wbv_c(),'get_options')),'webhook_event_variation_changed'));
});

test_case('2.3.2 saving the Synchronization tab on Basic keeps Variation changes on and the gate Active',function(){
    $o=wbv_basic();$c=wbv_c();
    $input=array('webhook_enabled'=>'1','webhook_event_product_created'=>'1','webhook_event_product_updated'=>'1','webhook_event_product_deleted'=>'1','webhook_event_price_changed'=>'1','webhook_event_stock_changed'=>'1','webhook_event_product_url_changed'=>'1','webhook_event_variation_changed'=>'1','webhook_event_taxonomy_changed'=>'1','webhook_event_related_changed'=>'1');
    $saved=invoke_private($c,'sanitize_options_for_tab',array($input,invoke_private($c,'get_options'),'webhooks'));
    assert_same('1',$saved['webhook_event_variation_changed']);
    assert_same('0',$saved['webhook_event_related_changed']);
    $gate=invoke_private($c,'get_feature_gate_state',array('variation_changed',$saved));
    assert_true($gate['active']);
    assert_false(invoke_private($c,'get_feature_gate_state',array('related_changed',$saved))['active']);
});

// ---- Attribute (pa_*) taxonomies are WooCommerce Basic ----

test_case('2.3.2 global attribute terms are queued and initially synchronized on Basic, not without WooCommerce',function(){
    $o=wbv_basic();$GLOBALS['wp_taxonomies']['pa_color']=true;$GLOBALS['wp_extra_product_taxonomies']=array('pa_color');
    try{
        $tax=invoke_private(wbv_c(),'get_initial_sync_taxonomies',array(invoke_private(wbv_c(),'get_options')));
        assert_true(in_array('pa_color',$tax,true),'pa_color missing from the initial sync on Basic');
        metisbot_test_wp_term(4101,'pa_color','Red','red');
        wbv_c()->handle_taxonomy_updated(4101,4101,'pa_color');
        $q=array_values($GLOBALS['wpdb']->queue);
        assert_count(1,$q);assert_same('woocommerce.taxonomy.updated',$q[0]['event_name']);
        wbv_basic(array('capabilities'=>array('woocommerce_basic'=>false)));$GLOBALS['wp_taxonomies']['pa_color']=true;
        assert_false(in_array('pa_color',invoke_private(wbv_c(),'get_initial_sync_taxonomies',array(invoke_private(wbv_c(),'get_options'))),true));
        metisbot_test_wp_term(4102,'pa_color','Blue','blue');
        wbv_c()->handle_taxonomy_updated(4102,4102,'pa_color');
        assert_count(0,$GLOBALS['wpdb']->queue);
    } finally {
        unset($GLOBALS['wp_extra_product_taxonomies']);
    }
});

// ---- One-time repair on update ----

function wbv_upgrade_from($version,$over){
    wbv_basic($over);
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,$version);
    return wbv_c()->maybe_finalize_database_version();
}

test_case('2.3.2 update from 2.3.1 turns Variation changes back on for a Basic site the old lock had turned off',function(){
    assert_true(wbv_upgrade_from('2.3.1',array('webhook_event_variation_changed'=>'0')));
    assert_same('1',wbv_stored()['webhook_event_variation_changed']);
    assert_same(MetisBot_AI_Connector::VERSION,MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,''));
    // restore_basic_variation_event_option runs once: after the version is stored a later "off" stays off.
    $o=wbv_stored();$o['webhook_event_variation_changed']='0';MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    assert_true(wbv_c()->maybe_finalize_database_version());
    assert_same('0',wbv_stored()['webhook_event_variation_changed']);
});

test_case('2.3.2 update keeps the owner choice on Pro, the panel decision, and fresh installs untouched',function(){
    assert_true(wbv_upgrade_from('2.3.1',array('webhook_event_variation_changed'=>'0','capabilities'=>array('woocommerce_pro'=>true))));
    assert_same('0',wbv_stored()['webhook_event_variation_changed']);
    assert_true(wbv_upgrade_from('2.2.0',array('webhook_event_variation_changed'=>'0','remote_policy'=>array('variation_changed_enabled'=>false))));
    assert_same('0',wbv_stored()['webhook_event_variation_changed']);
    assert_true(wbv_upgrade_from('',array('webhook_event_variation_changed'=>'0')));
    assert_same('0',wbv_stored()['webhook_event_variation_changed']);
    assert_true(wbv_upgrade_from('2.3.2',array('webhook_event_variation_changed'=>'0')));
    assert_same('0',wbv_stored()['webhook_event_variation_changed']);
});

// ---- Readable taxonomy event names ----

test_case('2.3.2 woocommerce.taxonomy.* events have a readable label in all eight admin languages',function(){
    $c=wbv_c();$catalog=MetisBot_AI_Admin_Localization::catalog();
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $lang){
        foreach(array('created','updated','deleted') as $op){
            $key='human_event_woocommerce_taxonomy_'.$op;
            assert_array_has_key($key,$catalog[$lang],$lang.' '.$key);
            assert_true(trim($catalog[$lang][$key])!=='',$lang.' '.$key.' empty');
            if($lang!=='en'){assert_true($catalog[$lang][$key]!==$catalog['en'][$key],$lang.' '.$key.' is untranslated');}
        }
    }
    wbv_basic(array('ui_language'=>'de'));$GLOBALS['wp_admin_language']='de_DE';
    assert_same('Produktkategorie, Schlagwort oder Eigenschaftswert geändert',invoke_private($c,'friendly_event',array('woocommerce.taxonomy.updated')));
    wbv_basic();$GLOBALS['wp_admin_language']='fa_IR';
    foreach(array('created','updated','deleted') as $op){
        $label=invoke_private($c,'friendly_event',array('woocommerce.taxonomy.'.$op));
        assert_same($catalog['fa']['human_event_woocommerce_taxonomy_'.$op],$label);
        assert_not_contains('woocommerce',$label);
    }
    $GLOBALS['wp_admin_language']='en_US';
    assert_same('Product category, tag or attribute value changed',invoke_private($c,'friendly_event',array('woocommerce.taxonomy.updated')));
    assert_same('Category or taxonomy changed',invoke_private($c,'friendly_event',array('wordpress.taxonomy.updated')));
});

test_case('2.3.2 every event the plugin queues has a readable label',function(){
    $c=wbv_c();$GLOBALS['wp_admin_language']='en_US';
    $source=file_get_contents(dirname(__DIR__,2).'/metisbot-ai.php').file_get_contents(dirname(__DIR__,2).'/includes/class-metisbot-ai-webhook-store.php');
    preg_match_all("/'((?:product|wordpress\\.content)\\.[a-z_]+)'/",$source,$m);
    $events=array_unique(array_merge($m[1],array('woocommerce.taxonomy.created','woocommerce.taxonomy.updated','woocommerce.taxonomy.deleted','wordpress.taxonomy.created','wordpress.taxonomy.updated','wordpress.taxonomy.deleted')));
    assert_true(count($events)>=15);
    foreach($events as $event){assert_true(invoke_private($c,'friendly_event',array($event))!==$event,$event.' shows the raw event name');}
});

test_case('2.3.2 gettext files match the admin string tables',function(){
    $out=array();$code=0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/tools/generate-gettext.php').' --check',$out,$code);
    assert_same(0,$code,implode("\n",$out));
    assert_contains('RESULT=PASS',implode("\n",$out));
    $po=file_get_contents(dirname(__DIR__,2).'/languages/metisbot-ai-fa_IR.po');
    assert_contains('msgid "Product category, tag or attribute value changed"',$po);
});

exit(run_registered_tests());
