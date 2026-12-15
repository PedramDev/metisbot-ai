<?php
/**
 * 2.3.4 (owner decision, 15 Dec): the first pairing turns on the synchronization switches the plan grants and the
 * initial sync starts without clicks. Only a site that was never paired and whose admin never saved a
 * synchronization tab gets this; a re-pair keeps the admin's choices and the switches stay editable.
 */
require_once __DIR__.'/../harness/load-plugin.php';

const FPA_INTEGRATION = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
const FPA_SWITCHES = array('wordpress_sync_enabled','wordpress_taxonomy_sync_enabled','woo_endpoint_enabled','webhook_enabled');
const FPA_KEYS = array('pairing_auto_enabled','auto_enabled_wordpress_content','auto_enabled_wordpress_taxonomies','auto_enabled_woocommerce_products','auto_enabled_webhooks','auto_enabled_separator');

/** A site as it is right after install: nothing paired, every switch off, the plan unknown. */
function fpa_fresh($overrides=array()){
    metisbot_test_reset_all();
    $_POST=array(); $_GET=array(); $_SERVER['REQUEST_METHOD']='GET';
    $defaults=MetisBot_AI_Connector::default_options();
    metisbot_test_options(array_replace(array(
        'setup_completed'=>'0','api_key'=>'','integration_token'=>'','integration_account_id'=>'','webhook_url'=>'',
        'wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'0',
        'capabilities'=>$defaults['capabilities'],'remote_policy'=>$defaults['remote_policy'],
    ),$overrides));
    // metisbot_test_options() merges recursively; the empty plan must replace the harness plan entirely.
    $o=MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array());
    foreach(array('capabilities','remote_policy') as $k) if(!isset($overrides[$k])) $o[$k]=$defaults[$k];
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    return metisbot_test_connector();
}
/** The pairing answer of MetisBot; $grant lists what the plan and the connector policy allow. */
function fpa_answer($grant=array('wp'=>true,'tax'=>true,'woo'=>true,'master'=>true)){
    $g=array_merge(array('wp'=>false,'tax'=>false,'woo'=>false,'master'=>false),$grant);
    $body=array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>'BOT-KEY','integrationAccountId'=>FPA_INTEGRATION,'connectorToken'=>'NEW-TOKEN',
        'capabilities'=>array('wordPressContentEnabled'=>$g['wp']||$g['tax'],'wooCommerceBasicEnabled'=>$g['woo'],'refreshAfterSeconds'=>300),
        'connectorPolicy'=>array('masterEnabled'=>$g['master'],'wordPressContentEnabled'=>$g['wp'],'wordPressTaxonomiesEnabled'=>$g['tax'],'wooCommerceProductsEnabled'=>$g['woo'],
            'productCreatedEnabled'=>true,'productUpdatedEnabled'=>true,'productDeletedEnabled'=>true,'priceChangedEnabled'=>true,'stockChangedEnabled'=>true,'productUrlChangedEnabled'=>true,'variationChangedEnabled'=>true,'refreshAfterSeconds'=>300));
    $GLOBALS['fpa_remote_calls']=0;
    $GLOBALS['wp_remote_handler']=function($u,$a) use ($body){ $GLOBALS['fpa_remote_calls']++; return strpos($u,'pairing/exchange')!==false ? metisbot_test_http_response(200,wp_json_encode($body)) : metisbot_test_http_response(200,'{"ok":true}'); };
}
function fpa_post($c,$action,$tab,$settings){
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>$action,'metisbot_ai_tab'=>$tab,'metisbot_ai'=>$settings);
    $GLOBALS['wp_throw_on_redirect']=true;
    try { $c->handle_admin_actions(); fail_test('Expected redirect'); }
    catch (RuntimeException $e) { assert_contains('METISBOT_TEST_REDIRECT:',$e->getMessage()); return $e->getMessage(); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
}
function fpa_pair($c,$code='TS-PAIR-0001'){ return fpa_post($c,'connect_pairing_code','setup',array('pairing_code'=>$code)); }
function fpa_switches($c){ $o=invoke_private($c,'get_options'); $r=array(); foreach(FPA_SWITCHES as $k) $r[$k]=$o[$k]; return $r; }
function fpa_sync_state(){ return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array()); }
function fpa_notice($c,$get,$lang){
    $o=invoke_private($c,'get_options'); $o['ui_language']=$lang; MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    $GLOBALS['wp_admin_language']=$lang==='fa'?'fa_IR':'en_US';
    $_GET=array_merge(array('page'=>'metisbot-ai'),$get);
    ob_start(); $c->admin_notices(); $html=ob_get_clean(); $_GET=array();
    return $html;
}
function fpa_catalog($lang){ $all=MetisBot_AI_Admin_Localization::catalog(); return $all[$lang]; }

test_case('first pairing turns on every switch the plan grants and the initial sync starts with products and content',function(){
    $c=fpa_fresh(); fpa_answer();
    $msg=fpa_pair($c);
    assert_contains('pairing_success=1',$msg);
    assert_contains('auto_enabled=wordpress_content%2Cwordpress_taxonomies%2Cwoocommerce_products%2Cwebhooks',$msg);
    assert_same(array('wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','webhook_enabled'=>'1'),fpa_switches($c));
    assert_true(invoke_private($c,'effective_woocommerce_enabled',array(invoke_private($c,'get_options'))),'Woo sync is effective right after pairing');
    $state=fpa_sync_state();
    assert_false($state['product_done'],'products are part of the first sync');
    assert_false($state['content_done'],'WordPress content is part of the first sync');
    assert_true((bool) wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK),'the first sync slice is scheduled');
    assert_same('0',invoke_private($c,'get_options')['sync_settings_saved'],'pairing is not an admin choice');
});

test_case('the auto-enabled switches stay editable and a later plan refresh does not turn them back on',function(){
    $c=fpa_fresh(); fpa_answer();
    fpa_pair($c);
    fpa_post($c,'save_settings','woocommerce',array());
    $o=invoke_private($c,'get_options');
    assert_same('0',$o['woo_endpoint_enabled'],'the admin can turn product sync off');
    assert_same('1',$o['sync_settings_saved']);
    $refresh=metisbot_test_http_response(200,wp_json_encode(array('capabilities'=>array('wordPressContentEnabled'=>true,'wooCommerceBasicEnabled'=>true,'wooCommerceProEnabled'=>true,'refreshAfterSeconds'=>300))));
    assert_true(invoke_private($c,'store_platform_status_from_response',array($refresh)));
    assert_same('0',invoke_private($c,'get_options')['woo_endpoint_enabled'],'a newly granted Pro add-on never re-enables what the admin turned off');
});

test_case('re-pairing after the admin turned a switch off keeps it off and shows the manual next steps',function(){
    $c=fpa_fresh(); fpa_answer();
    fpa_pair($c);
    fpa_post($c,'save_settings','webhooks',array('webhook_enabled'=>'0','queue_enabled'=>'1','self_runner_enabled'=>'1'));
    assert_same('0',invoke_private($c,'get_options')['webhook_enabled']);
    fpa_answer();
    $msg=fpa_pair($c,'TS-PAIR-0002');
    assert_contains('pairing_success=1',$msg);
    assert_false(strpos($msg,'auto_enabled=')!==false,'a re-pair turns nothing on');
    assert_same('0',invoke_private($c,'get_options')['webhook_enabled'],'the admin choice survives the re-pair');
    assert_contains('Next, turn on',fpa_notice($c,array('pairing_success'=>'1'),'en'));
});

test_case('a site that was paired before 2.3.4 keeps its switches on re-pair, even if it never saved a tab',function(){
    $c=fpa_fresh(array('setup_completed'=>'1')); fpa_answer();
    $msg=fpa_pair($c);
    assert_false(strpos($msg,'auto_enabled=')!==false);
    assert_same(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'0'),fpa_switches($c));
});

test_case('an admin who saved a synchronization tab before the first pairing keeps that choice',function(){
    foreach(array('dashboard','wordpress','woocommerce','webhooks') as $tab){
        $c=fpa_fresh(); fpa_answer();
        fpa_post($c,'save_settings',$tab,array());
        assert_same('1',invoke_private($c,'get_options')['sync_settings_saved'],$tab);
        $msg=fpa_pair($c);
        assert_false(strpos($msg,'auto_enabled=')!==false,$tab);
        assert_same('0',invoke_private($c,'get_options')['webhook_enabled'],$tab);
    }
    $c=fpa_fresh();
    fpa_post($c,'save_settings','widget',array('widget_enabled'=>'1'));
    assert_same('0',invoke_private($c,'get_options')['sync_settings_saved'],'the widget tab holds no synchronization switch');
});

test_case('a plan without the grant turns nothing on and the sync sends nothing',function(){
    $c=fpa_fresh(); fpa_answer(array());
    $msg=fpa_pair($c);
    assert_contains('pairing_success=1',$msg);
    assert_false(strpos($msg,'auto_enabled=')!==false);
    assert_same(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'0'),fpa_switches($c));
    $state=fpa_sync_state();
    assert_true($state['product_done'] && $state['content_done']);

    $c=fpa_fresh(); fpa_answer(array('wp'=>true,'tax'=>true,'woo'=>true,'master'=>false));
    assert_false(strpos(fpa_pair($c),'auto_enabled=')!==false,'the connector policy master switch is off');
    assert_same('0',invoke_private($c,'get_options')['webhook_enabled']);
});

test_case('only the granted parts are turned on',function(){
    $c=fpa_fresh(); fpa_answer(array('woo'=>true,'master'=>true));
    assert_contains('auto_enabled=woocommerce_products%2Cwebhooks',fpa_pair($c));
    assert_same(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'1','webhook_enabled'=>'1'),fpa_switches($c));

    $c=fpa_fresh(); fpa_answer(array('wp'=>true,'master'=>true));
    assert_contains('auto_enabled=wordpress_content%2Cwebhooks',fpa_pair($c));
    assert_same(array('wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'1'),fpa_switches($c));

});

test_case('a failed pairing turns nothing on and leaves the site unpaired for the next try',function(){
    $c=fpa_fresh();
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(400,'{"ok":false,"error":"pairing_code_invalid"}');
    assert_contains('pairing_failed=1',fpa_pair($c));
    assert_same('0',invoke_private($c,'get_options')['webhook_enabled']);
    fpa_answer();
    assert_contains('auto_enabled=',fpa_pair($c),'the next successful pairing is still the first one');
});

test_case('the post-pairing notice names what was turned on, in all 8 admin languages',function(){
    $c=fpa_fresh();
    $get=array('pairing_success'=>'1','auto_enabled'=>'wordpress_content,woocommerce_products,webhooks');
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $lang){
        $cat=fpa_catalog($lang); $en=fpa_catalog('en');
        foreach(FPA_KEYS as $k){
            assert_true(isset($cat[$k]) && $cat[$k]!=='',$lang.' '.$k);
            if($lang!=='en' && $k!=='auto_enabled_separator') assert_true($cat[$k]!==$en[$k],$lang.' '.$k.' is translated');
        }
        assert_same(1,substr_count($cat['pairing_auto_enabled'],'%s'),$lang);
        $html=fpa_notice($c,$get,$lang);
        $expected=sprintf($cat['pairing_auto_enabled'],implode($cat['auto_enabled_separator'],array($cat['auto_enabled_wordpress_content'],$cat['auto_enabled_woocommerce_products'],$cat['auto_enabled_webhooks'])));
        assert_contains(esc_html($expected),$html,$lang);
        assert_false(strpos($html,esc_html($cat['pairing_next_steps']))!==false,$lang.': the manual steps are not shown when the switches were turned on');
    }
    assert_contains('، ',fpa_catalog('fa')['auto_enabled_separator']);
});

test_case('the notice ignores unknown or hostile parts in the URL',function(){
    $c=fpa_fresh();
    $html=fpa_notice($c,array('pairing_success'=>'1','auto_enabled'=>'<script>x</script>,api_key,../etc'),'en');
    assert_contains('Next, turn on',$html);
    assert_false(strpos($html,'<script>')!==false);
    $html=fpa_notice($c,array('pairing_success'=>'1','auto_enabled'=>'webhooks,bogus'),'en');
    assert_contains('these were turned on: automatic synchronization.',$html);
});

test_case('auto_enable_granted_sync_switches and pairing_follow_up_text directly: never turn off, never invent parts',function(){
    $c=fpa_fresh();
    $o=invoke_private($c,'get_options');
    $o['remote_policy']['master_enabled']=false; $o['wordpress_sync_enabled']='1';
    $args=array(&$o);
    $m=new ReflectionMethod($c,'auto_enable_granted_sync_switches'); $m->setAccessible(true);
    assert_same(array(),$m->invokeArgs($c,$args),'no master policy, nothing turned on');
    assert_same('1',$o['wordpress_sync_enabled'],'an existing switch is never turned off');
    $full=metisbot_test_options(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'0'));
    $args=array(&$full);
    assert_same(MetisBot_AI_Connector::AUTO_ENABLE_PARTS,$m->invokeArgs($c,$args));
    assert_same('1',$full['webhook_enabled']);
    $o=invoke_private($c,'get_options'); $o['ui_language']='en'; MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    $GLOBALS['wp_admin_language']='en_US';
    assert_same(fpa_catalog('en')['pairing_next_steps'],invoke_private($c,'pairing_follow_up_text',array('')));
    assert_same(fpa_catalog('en')['pairing_next_steps'],invoke_private($c,'pairing_follow_up_text',array(array('webhooks'))));
    assert_contains('WooCommerce products, automatic synchronization.',invoke_private($c,'pairing_follow_up_text',array('woocommerce_products,webhooks,woocommerce_products')));
    // A re-pair with both switches of the manual sentence already on: no instruction to turn them on.
    $o=invoke_private($c,'get_options'); $o['wordpress_sync_enabled']='1'; $o['webhook_enabled']='1'; MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    assert_same('',invoke_private($c,'pairing_follow_up_text',array('')),'both switches already on: no manual steps');
    $o['webhook_enabled']='0'; MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    assert_same(fpa_catalog('en')['pairing_next_steps'],invoke_private($c,'pairing_follow_up_text',array('')),'one switch still off: the manual steps stay');
});

exit(run_registered_tests());
