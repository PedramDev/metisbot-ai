<?php
/**
 * Bug hunt round 3 (16 Dec 2026, BUGHUNT3_NEWCODE_2026-12-16.md rows 4-8): edges in the 2.3.4 code of #27, #28 and #29.
 * Each test was red on the code before its fix.
 */
require_once __DIR__.'/../harness/load-plugin.php';

function bh3_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'),$over));}
function bh3_c(){return metisbot_test_connector();}
function bh3_seed($id,$attempts=0){
    $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>'product:'.$id,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$id,'status'=>'pending','attempts'=>$attempts,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>json_encode(array('event'=>'product.updated','cursor'=>$id,'product'=>array('id'=>$id,'name'=>'P'.$id)))));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:'.$id,'last_cursor'=>$id,'status'=>'queued'));
}
function bh3_rows(){$by=array();foreach($GLOBALS['wpdb']->queue as $r)$by[(int)$r['id']]=$r;return $by;}

// ---- row 4: a row that stops the worker uses up only its own attempts, not those of the rows claimed with it ----

test_case('BH3 a row that stops the worker on every run fails alone; the rows claimed in the same batch are sent afterwards',function(){
    bh3_reset(array('webhook_max_attempts'=>'5'));
    foreach(array(201,202,203,204) as $id)bh3_seed($id);
    // Row 201 kills the worker (a PHP fatal error or the time limit) whenever it is sent.
    $GLOBALS['wp_remote_handler']=function($u,$a){ if(strpos((string)($a['body']??''),'"cursor":201')!==false) throw new RuntimeException('worker stopped'); return metisbot_test_http_response(200,'{"ok":true}'); };
    for($run=0;$run<8;$run++){
        try{MetisBot_AI_Webhook_Store::run_worker('test');}catch(RuntimeException $e){assert_same('worker stopped',$e->getMessage());}
        // The worker died: its leases run out and the next run recovers the rows.
        foreach($GLOBALS['wpdb']->queue as &$r)if($r['status']==='processing')$r['locked_until_gmt']=gmdate('Y-m-d H:i:s',time()-5);unset($r);
        $by=bh3_rows();if($by[201]['status']==='failed')break;
    }
    $by=bh3_rows();
    assert_same('failed',$by[201]['status'],'the poison row');
    MetisBot_AI_Webhook_Store::run_worker('test');
    $by=bh3_rows();
    foreach(array(202,203,204) as $id){
        assert_same('sent',$by[$id]['status'],'row '.$id.' was failed without ever being sent');
        assert_same(1,(int)$by[$id]['attempts'],'row '.$id.' counts only its own send');
    }
});

test_case('BH3 the claim itself counts no attempt: a claimed row that was never sent keeps its attempts',function(){
    bh3_reset(array('webhook_max_attempts'=>'5'));bh3_seed(211,2);bh3_seed(212,0);
    $jobs=invoke_private_static('MetisBot_AI_Webhook_Store','claim_due_jobs',array(10));
    assert_count(2,$jobs);
    $by=bh3_rows();
    assert_same(2,(int)$by[211]['attempts']);assert_same(0,(int)$by[212]['attempts']);
    assert_same(3,(int)$jobs[0]['attempts'],'the job still carries the number of its coming attempt');
    assert_same('processing',$by[211]['status']);
});

// ---- row 5: a Persian URL copied from the address bar is saved as Persian, not as /product ----

function bh3_widget_save($paths){
    $c=bh3_c();$cur=invoke_private($c,'get_options');
    $o=invoke_private($c,'sanitize_options_for_tab',array(array('widget_enabled'=>'1','api_key'=>'BOTKEY','excluded_paths'=>$paths),$cur,'widget'));
    return $o['excluded_paths'];
}

test_case('BH3 a percent-encoded Persian product URL keeps its path through the WordPress sanitizer and hides only that product',function(){
    bh3_reset(array('widget_enabled'=>'1','api_key'=>'BOTKEY'));
    $saved=bh3_widget_save("https://shop.example/product/%D9%85%D8%AD%D8%B5%D9%88%D9%84-%D9%88%DB%8C%DA%98%D9%87/\n/private");
    assert_same("https://shop.example/product/محصول-ویژه/\n/private",$saved);
    metisbot_test_options(array('widget_enabled'=>'1','api_key'=>'BOTKEY','excluded_paths'=>$saved));
    $GLOBALS['wp_is_admin']=false;
    $_SERVER['REQUEST_URI']='/product/%D9%85%D8%AD%D8%B5%D9%88%D9%84-%D9%88%DB%8C%DA%98%D9%87/';
    assert_false(invoke_private(bh3_c(),'should_load_widget_on_current_request',array(invoke_private(bh3_c(),'get_options'))),'the excluded product');
    $_SERVER['REQUEST_URI']='/product/other-item/';
    assert_true(invoke_private(bh3_c(),'should_load_widget_on_current_request',array(invoke_private(bh3_c(),'get_options'))),'every other product page keeps the widget');
});

test_case('BH3 an encoded path alone is kept; bytes that are not UTF-8 or decode to control characters are left to the sanitizer',function(){
    bh3_reset();
    assert_same('/محصول',bh3_widget_save('/%D9%85%D8%AD%D8%B5%D9%88%D9%84'));
    assert_same("/a\r\n/b c",bh3_widget_save("/a\r\n/b%20c"));
    assert_same('/bad',bh3_widget_save('/bad%FF'));
    assert_same('/x',bh3_widget_save('/x%0A'));
});

// ---- row 6: with "delete product" off, trashing a product still tells MetisBot (status trash) ----

test_case('BH3 trashing a product with "delete product" off sends its snapshot with status trash',function(){
    bh3_reset(array('webhook_event_product_deleted'=>'0','webhook_event_product_updated'=>'1'));bh3_c()->register_woocommerce_hooks();
    $post=metisbot_test_wp_post(640,'product','publish','Product 640');$GLOBALS['wc_products'][640]=new WC_Product(640,array());
    do_action('wp_trash_post',640);
    $before=clone $GLOBALS['wp_posts'][640];$GLOBALS['wp_posts'][640]->post_status='trash';$GLOBALS['wp_posts'][640]->post_name=$before->post_name.'__trashed';
    do_action('post_updated',640,$GLOBALS['wp_posts'][640],$before);
    $row=null;foreach($GLOBALS['wpdb']->queue as $r)if((int)$r['object_id']===640)$row=$r;
    assert_true(is_array($row),'nothing was queued: the product stays published in MetisBot');
    // The __trashed slug makes it product.url_changed; any snapshot event carries the status, never product.deleted here.
    assert_true(in_array($row['event_name'],array('product.updated','product.url_changed'),true),'event '.$row['event_name']);
    assert_same('trash',json_decode($row['payload'],true)['product']['status']);
});

test_case('BH3 with "delete product" on, the trash still goes out as product.deleted (BH2-P5 unchanged)',function(){
    bh3_reset(array('webhook_event_product_deleted'=>'1','webhook_event_product_updated'=>'1'));bh3_c()->register_woocommerce_hooks();
    metisbot_test_wp_post(641,'product','publish','Product 641');$GLOBALS['wc_products'][641]=new WC_Product(641,array());
    do_action('wp_trash_post',641);
    $before=clone $GLOBALS['wp_posts'][641];$GLOBALS['wp_posts'][641]->post_status='trash';
    do_action('post_updated',641,$GLOBALS['wp_posts'][641],$before);
    $row=null;foreach($GLOBALS['wpdb']->queue as $r)if((int)$r['object_id']===641)$row=$r;
    assert_same('product.deleted',$row['event_name']);
});

// Pairing helpers, as in suite 134 (each suite runs in its own process).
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
// ---- row 7: a new pairing opens the rate-limit window of the previous connection ----

test_case('BH3 a new pairing clears the 429 window, so the new connection sends at once',function(){
    $c=fpa_fresh(array('setup_completed'=>'1','integration_token'=>'OLD','sync_settings_saved'=>'1'));fpa_answer();
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY,time()+900);
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds',array())>0);
    assert_contains('pairing_success=1',fpa_pair($c));
    assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds',array()),'the previous window still holds the queue');
});

// ---- row 8: a site updated from before 2.3.4 keeps its switches at its first pairing ----

test_case('BH3 a never-paired site updated from 2.3.3 keeps its switches at the first pairing; a new install still gets them',function(){
    $c=fpa_fresh();
    MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,'2.3.3');
    $o=MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array());unset($o['sync_settings_saved']);MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o);
    $c->maybe_finalize_database_version();
    assert_same(MetisBot_AI_Connector::VERSION,MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,''));
    fpa_answer();fpa_pair($c);
    assert_same(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0','webhook_enabled'=>'0'),fpa_switches($c),'switches saved off before 2.3.4 were turned on');
    // A new install (no stored version) is unchanged: the first pairing turns the granted switches on.
    $c=fpa_fresh();MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,'');
    $c->maybe_finalize_database_version();
    fpa_answer();fpa_pair($c);
    assert_same('1',fpa_switches($c)['woo_endpoint_enabled']);
});

test_case('BH3 reactivating a site updated from 2.3.3 applies the same guard; a paired site is left alone',function(){
    fpa_fresh();MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,'2.3.3');
    MetisBot_AI_Connector::activate();
    assert_same('1',MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,array())['sync_settings_saved']);
    $kept=invoke_private_static('MetisBot_AI_Connector','sync_choices_kept_from_before_2_3_4',array(array('setup_completed'=>'1','sync_settings_saved'=>'0'),'2.3.3'));
    assert_same('0',$kept['sync_settings_saved'],'a paired site keeps re-pair semantics');
    $kept=invoke_private_static('MetisBot_AI_Connector','sync_choices_kept_from_before_2_3_4',array(array('setup_completed'=>'0','sync_settings_saved'=>'0'),'2.3.4'));
    assert_same('0',$kept['sync_settings_saved'],'2.3.4 installs are not touched');
});

// ---- direct checks of the new helpers ----

test_case('BH3 count_send_attempt writes only a row this claim still holds; clear_platform_throttle is a no-op without a window',function(){
    bh3_reset();bh3_seed(221,1);
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','count_send_attempt',array(array('id'=>221,'event_cursor'=>221,'attempts'=>2))));
    assert_same(1,(int)bh3_rows()[221]['attempts'],'a pending row (not claimed) is not changed');
    MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY);
    assert_true(MetisBot_AI_Webhook_Store::clear_platform_throttle());
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY,time()+60);
    assert_true(MetisBot_AI_Webhook_Store::clear_platform_throttle());
    assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds',array()));
});

test_case('BH3 decode_excluded_paths_input decodes each valid line and keeps the line breaks; keep_sync_choices_on_upgrade only touches pre-2.3.4 never-paired sites',function(){
    bh3_reset();$c=bh3_c();
    assert_same("/a\n/ب",invoke_private($c,'decode_excluded_paths_input',array("/a\n/%D8%A8")));
    assert_same('/plain',invoke_private($c,'decode_excluded_paths_input',array('/plain')));
    metisbot_test_options(array('setup_completed'=>'0','sync_settings_saved'=>'0'));
    assert_true(invoke_private($c,'keep_sync_choices_on_upgrade',array('2.3.4')));
    assert_same('0',invoke_private($c,'get_options')['sync_settings_saved']);
    assert_true(invoke_private($c,'keep_sync_choices_on_upgrade',array('2.2.0')));
    assert_same('1',invoke_private($c,'get_options')['sync_settings_saved']);
});

exit(run_registered_tests());
