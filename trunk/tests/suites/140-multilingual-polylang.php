<?php
/**
 * 2.6.0: Polylang sites. The Polylang functions below are written from its public documentation
 * (polylang.pro/documentation/support/developers/function-reference); the first tests run before they exist,
 * as on a site without a multilingual plugin.
 */
require_once __DIR__.'/../harness/load-plugin.php';
require_once __DIR__.'/../harness/multilingual.php';

function pl_install(){
    if(function_exists('pll_get_post_language'))return;
    eval('
    function pll_field($slug,$field){$l=$GLOBALS["pl_langs"][$slug]??null;return $l===null?false:($field==="locale"?$l["locale"]:$slug);}
    function pll_get_post_language($id,$field="slug"){pl_check();return pll_field($GLOBALS["pl_posts"][$id][0]??"",$field);}
    function pll_get_post_translations($id){pl_check();$g=$GLOBALS["pl_posts"][$id][1]??null;$o=array();foreach($GLOBALS["pl_posts"] as $p=>$v)if($g!==null&&$v[1]===$g)$o[$v[0]]=$p;return $o;}
    function pll_get_term_language($id,$field="slug"){return pll_field($GLOBALS["pl_terms"][$id][0]??"",$field);}
    function pll_get_term_translations($id){$g=$GLOBALS["pl_terms"][$id][1]??null;$o=array();foreach($GLOBALS["pl_terms"] as $p=>$v)if($g!==null&&$v[1]===$g)$o[$v[0]]=$p;return $o;}
    function pll_default_language($field="slug"){return pll_field($GLOBALS["pl_default"],$field);}
    function pll_current_language($field="slug"){return pll_field($GLOBALS["pl_current"],$field);}
    function pll_translate_string($s,$lang){return $GLOBALS["pl_strings"][$lang][$s]??$s;}
    function pll_languages_list($args=array()){$o=array();foreach($GLOBALS["pl_langs"] as $slug=>$l)$o[]=(($args["fields"]??"slug")==="")?(object)array("slug"=>$slug,"locale"=>$l["locale"],"active"=>$l["active"],"name"=>$l["name"]??""):$slug;return $o;}
    ');
}
function pl_check(){$on_read=$GLOBALS['pl_on_read']??null;$GLOBALS['pl_on_read']=null;if($on_read)$on_read();if(!empty($GLOBALS['pl_throw']))throw new RuntimeException('Polylang failure');}
function pl_reset($over=array()){
    pl_install();$c=ml_reset($over);
    $GLOBALS['pl_langs']=array('fa'=>array('locale'=>'fa_IR','active'=>true),'en'=>array('locale'=>'en_US','active'=>true),'pt-br'=>array('locale'=>'pt_BR','active'=>true));
    $GLOBALS['pl_default']='fa';$GLOBALS['pl_current']='fa';$GLOBALS['pl_posts']=array();$GLOBALS['pl_terms']=array();$GLOBALS['pl_strings']=array();$GLOBALS['pl_throw']=false;$GLOBALS['pl_on_read']=null;
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY,MetisBot_AI_Languages::signature());
    return $c;
}

test_case('without a multilingual plugin nothing about languages is sent, queried or stored',function(){
    $c=ml_reset();
    assert_same('',MetisBot_AI_Languages::provider());assert_same('',MetisBot_AI_Languages::signature());assert_same('',MetisBot_AI_Languages::page_language());
    $p=metisbot_test_wp_post(10,'page');$content=invoke_private($c,'map_wordpress_content_for_ai',array($p));
    assert_false(isset($content['translation']));
    $without=$content;unset($without['checksum']);
    assert_same(hash('sha256',wp_json_encode($without,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),$content['checksum']);
    assert_false(array_key_exists('translation',invoke_private($c,'map_product_for_ai',array(ml_product(20,'Cup')))));
    assert_false(array_key_exists('translation',invoke_private($c,'map_taxonomy_term_for_ai',array(metisbot_test_wp_term(5,'category'),'category'))));
    ml_sync($c,array(10));
    assert_false(array_key_exists('lang',$GLOBALS['wp_last_query_args']));
    assert_false($c->sync_when_languages_changed());
    assert_same('none',MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY,'none'));
    $c->remember_post_translation(10);$c->remember_polylang_relation(10,1,'language');$c->remember_polylang_group(1,'post_translations');$c->handle_wpml_translation_update('x');$c->flush_language_rebuilds();
    assert_same(home_url('/'),MetisBot_AI_Languages::site_home_url());
});

test_case('language codes are normalised; a free-text code falls back to the locale',function(){
    foreach(array(array('fa_IR','','fa-ir'),array(' FA ','','fa'),array('pt-br','','pt-br'),array('zh-Hans','','zh-hans'),array('farsi','fa_IR','fa-ir'),array('all','','') ,array('','',''),array(false,null,''),array('<b>','x','')) as $t)
        assert_same($t[2],MetisBot_AI_Languages::code($t[0],$t[1]),var_export($t[0],true));
});

test_case('a page carries its language, its group and whether it is the main language, outside the checksum',function(){
    $c=pl_reset();$p=metisbot_test_wp_post(12,'page');metisbot_test_wp_post(10,'page');
    $before=invoke_private($c,'map_wordpress_content_for_ai',array($p));assert_false(isset($before['translation']));
    $GLOBALS['pl_posts']=array(10=>array('fa','g'),12=>array('pt-br','g'));
    $after=invoke_private($c,'map_wordpress_content_for_ai',array($p));
    assert_same(array('language'=>'pt-br','group'=>'pll-10','is_default'=>false),$after['translation']);
    assert_same($before['checksum'],$after['checksum'],'the text did not change');
    assert_false(invoke_private($c,'content_payload_fingerprint',array($before))===invoke_private($c,'content_payload_fingerprint',array($after)));
    assert_same(array('language'=>'fa','group'=>'pll-10','is_default'=>true),invoke_private($c,'map_wordpress_content_for_ai',array(get_post(10)))['translation']);
});

test_case('a product and a term carry the same; attribute names come in the product language',function(){
    $c=pl_reset();$GLOBALS['pl_posts']=array(20=>array('fa','p'),21=>array('en','p'));$GLOBALS['pl_strings']=array('fa'=>array('Color'=>'رنگ'));
    $attribute=array(new WC_Product_Attribute(0,'pa_color',array('Red')));
    $fa=invoke_private($c,'map_product_for_ai',array(ml_product(20,'لیوان',array('attributes'=>$attribute))));
    $en=invoke_private($c,'map_product_for_ai',array(ml_product(21,'Cup',array('attributes'=>$attribute))));
    assert_same(array('language'=>'fa','group'=>'pll-20','is_default'=>true),$fa['translation']);
    assert_same(array('language'=>'en','group'=>'pll-20','is_default'=>false),$en['translation']);
    assert_same('رنگ',$fa['attributes'][0]['name']);assert_same('Color',$en['attributes'][0]['name']);
    $GLOBALS['pl_terms']=array(5=>array('en','t'),6=>array('fa','t'));
    assert_same(array('language'=>'fa','group'=>'pll-5','is_default'=>true),invoke_private($c,'map_taxonomy_term_for_ai',array(metisbot_test_wp_term(6,'category'),'category'))['translation']);
});

test_case('the full synchronization reads every language and removes a language that was switched off',function(){
    $c=pl_reset();foreach(array(10,11,12) as $id)metisbot_test_wp_post($id,'page');
    $GLOBALS['pl_posts']=array(10=>array('fa','g'),11=>array('en','g'),12=>array('pt-br','g'));
    $GLOBALS['pl_langs']['en']['active']=false;
    ml_sync($c,array(10,11,12));
    assert_same('',$GLOBALS['wp_last_query_args']['lang']);
    $q=ml_queue();
    assert_true(isset($q['wordpress.content.updated 10'],$q['wordpress.content.deleted 11'],$q['wordpress.content.updated 12']),implode(', ',array_keys($q)));
    assert_false(isset($q['wordpress.content.updated 11']));
});

test_case('a product in a switched-off language leaves the catalog, also without the delete event',function(){
    $c=pl_reset();ml_product(20,'لیوان');ml_product(21,'Cup');$GLOBALS['pl_posts']=array(20=>array('fa','p'),21=>array('en','p'));
    $GLOBALS['pl_langs']['en']['active']=false;
    foreach(array(20,21) as $id)assert_true(invoke_private($c,'enqueue_dedicated_product_event',array('product.updated',$id,'test')));
    assert_same(array('product.deleted 21','product.updated 20'),array_keys(ml_queue()));
    $GLOBALS['wp_query_ids']=array(20,21);
    assert_same(array(20),array_column($c->rest_products(new WP_REST_Request('GET','/x'))->get_data(),'id'));
    assert_same('',$GLOBALS['wp_last_query_args']['lang']);
    $r=new WP_REST_Request('GET','/x');$r->set_param('id',21);assert_instance_of('WP_Error',$c->rest_product($r));
    $c=pl_reset(array('webhook_event_product_deleted'=>'0'));ml_product(21,'Cup');$GLOBALS['pl_posts']=array(21=>array('en','p'));$GLOBALS['pl_langs']['en']['active']=false;
    assert_true(invoke_private($c,'enqueue_dedicated_product_event',array('product.updated',21,'test')));
    assert_same('trash',ml_queue()['product.updated 21']['product']['status']);
});

test_case('an unknown language list or a post without a language is never treated as switched off',function(){
    pl_reset();metisbot_test_wp_post(10,'page');metisbot_test_wp_post(11,'page');$GLOBALS['pl_posts']=array(10=>array('fa','g'));
    assert_false(MetisBot_AI_Languages::is_in_inactive_language(11));
    $GLOBALS['pl_langs']['fa']['active']=false;assert_false(MetisBot_AI_Languages::is_in_inactive_language(10),'the default language is missing from the list');
    $GLOBALS['pl_langs']=array();assert_false(MetisBot_AI_Languages::is_in_inactive_language(10));
});

/** Saves the WordPress tab the way the settings page does, then finishes a started synchronization over $ids. */
function pl_save_tab($c,$input,$ids=array()){
    $before=invoke_private($c,'get_options');
    $after=invoke_private($c,'sanitize_options_for_tab',array($input+array('wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1'),$before,'wordpress'));
    $starts=invoke_private($c,'should_start_initial_sync_after_settings_save',array($before,$after,'wordpress'));
    assert_true(invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,$after,false)));
    ml_clear_queue();if($starts)ml_sync($c,$ids);
    return $starts;
}
function pl_choice($c){return invoke_private($c,'get_options')['content_languages'];}
/** Five pages: a full group 10 fa, 11 en, 12 pt-br; 13 only in en; 14 without a language. */
function pl_pages(){foreach(range(10,14) as $id)metisbot_test_wp_post($id,'page');$GLOBALS['pl_posts']=array(10=>array('fa','g'),11=>array('en','g'),12=>array('pt-br','g'),13=>array('en','h'));}

test_case('choosing languages removes the others from the knowledge, keeps the main one and products, and can be taken back',function(){
    $c=pl_reset();pl_pages();$ids=range(10,14);
    assert_false(pl_save_tab($c,array('content_languages_mode'=>'all'),$ids),'the default is all languages');
    assert_true(pl_save_tab($c,array('content_languages_mode'=>'chosen','content_languages'=>array('pt-br')),$ids));
    assert_same('fa,pt-br',pl_choice($c));
    assert_same(array('wordpress.content.deleted 11','wordpress.content.deleted 13','wordpress.content.updated 10','wordpress.content.updated 12','wordpress.content.updated 14'),array_keys(ml_queue()));
    assert_false($c->sync_when_languages_changed(),'the save has covered it');
    assert_false(pl_save_tab($c,array('content_languages_mode'=>'chosen','content_languages'=>array('pt-br')),$ids),'saved again unchanged');
    ml_product(21,'Cup');$GLOBALS['pl_posts'][21]=array('en','p');ml_clear_queue();
    assert_true(invoke_private($c,'enqueue_dedicated_product_event',array('product.updated',21,'test')));
    assert_same(array('product.updated 21'),array_keys(ml_queue()),'a product is sent in every language');
    assert_true(pl_save_tab($c,array('content_languages_mode'=>'all'),$ids));assert_same('',pl_choice($c));
    foreach($ids as $id)assert_true(isset(ml_queue()['wordpress.content.updated '.$id]),(string)$id);
});

test_case('with a choice, a save, a new language or a term change never sends a post of another language',function(){
    $c=pl_reset(array('content_languages'=>'fa'));pl_pages();
    $c->handle_wordpress_content_transition('publish','publish',get_post(11));assert_same(array('wordpress.content.deleted 11'),array_keys(ml_queue()));
    ml_clear_queue();$c->handle_wordpress_content_transition('publish','draft',get_post(13));assert_same(array(),ml_queue());
    $c->handle_wordpress_content_transition('publish','draft',get_post(10));assert_same(array('wordpress.content.created 10'),array_keys(ml_queue()));
    ml_clear_queue();metisbot_test_wp_post(15,'page');$c->remember_post_translation(15);$c->handle_wordpress_content_transition('publish','draft',get_post(15));
    $GLOBALS['pl_posts'][15]=array('en','k');$c->handle_polylang_post_saved(15);$c->flush_deferred_wordpress_content();$c->flush_language_rebuilds();
    assert_same(array('wordpress.content.deleted 15'),array_keys(ml_queue()),'sent without a language first, then removed: the last state wins');
    ml_clear_queue();$c->schedule_product_terms_webhook(11,array(),array(),'category',false,array());assert_same(array(),ml_queue());
});

test_case('the main language is always learned, whichever it is, and an unknown set-up leaves nothing out',function(){
    $c=pl_reset(array('content_languages'=>'pt-br'));pl_pages();
    assert_false(MetisBot_AI_Languages::is_in_unlearned_language(10));assert_true(MetisBot_AI_Languages::is_in_unlearned_language(11));
    $GLOBALS['pl_default']='en';assert_true($c->sync_when_languages_changed());
    assert_false(MetisBot_AI_Languages::is_in_unlearned_language(11));assert_true(MetisBot_AI_Languages::is_in_unlearned_language(10));
    $GLOBALS['pl_langs']['de']=array('locale'=>'de_DE','active'=>true);assert_same(array('en','pt-br'),MetisBot_AI_Languages::learned_languages('pt-br'),'a language added later is not learned by itself');
    unset($GLOBALS['pl_langs']['en']);assert_null(MetisBot_AI_Languages::learned_languages('pt-br'));assert_false(MetisBot_AI_Languages::is_in_unlearned_language(10));
    $GLOBALS['pl_langs']=array();assert_null(MetisBot_AI_Languages::learned_languages('pt-br'));
    foreach(array('',null,array('fa'),7) as $bad)assert_null(MetisBot_AI_Languages::learned_languages($bad));
    pl_reset();assert_same('fa',MetisBot_AI_Languages::choice_from_input('en'));assert_same('fa,en',MetisBot_AI_Languages::choice_from_input(array('en','xx',array('pt-br'),'<b>')));
});

test_case('a choice whose synchronization was not started (a crash after the save) is caught up by the cron',function(){
    $c=pl_reset();pl_pages();$o=invoke_private($c,'get_options');$o['content_languages']='fa';
    assert_true(invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,$o,false)));
    assert_true($c->sync_when_languages_changed());assert_false($c->sync_when_languages_changed(),'only once');
    $c=pl_reset(array('wordpress_sync_enabled'=>'0'));
    assert_false(invoke_private($c,'should_start_initial_sync_after_settings_save',array(invoke_private($c,'get_options'),array_merge(invoke_private($c,'get_options'),array('content_languages'=>'fa')),'wordpress')),'posts are not synchronized');
});

test_case('a slice that was still sending the previous choice does not take the progress of the new run',function(){
    $c=pl_reset();pl_pages();invoke_private($c,'start_initial_sync',array('product.updated'));
    $old=MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array());
    assert_false(invoke_private($c,'initial_sync_was_restarted',array($old)));
    invoke_private($c,'start_initial_sync',array('product.updated'));wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    assert_true(invoke_private($c,'initial_sync_was_restarted',array($old)));assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    // The settings are saved while a slice is reading its page of posts.
    $GLOBALS['wp_query_ids']=range(10,14);$page=function(){return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array())['content_page'];};
    $GLOBALS['pl_on_read']=function() use ($c){invoke_private($c,'start_initial_sync',array('product.updated'));};
    $c->run_initial_sync_slice();assert_null($GLOBALS['pl_on_read']);assert_same(1,$page(),'the new run still begins at its first page');
    $c->run_initial_sync_slice();assert_same(2,$page());
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array('content_page'=>3));
    assert_false(invoke_private($c,'initial_sync_was_restarted',array(array('content_page'=>2))),'a run started by an older version');
});

test_case('the setting is shown only with more than one language, names them, and a hidden or locked row keeps the choice',function(){
    $c=pl_reset(array('content_languages'=>'fa,en'));$GLOBALS['pl_langs']['en']['name']='English <b>';
    assert_same('fa,en',invoke_private_static('MetisBot_AI_Languages','saved_choice'));
    $new=array_keys(invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v260')['en']);$texts=MetisBot_AI_Admin_Localization::catalog();
    foreach(array('fa','ar','de','es','fr','nl','tr') as $l)foreach($new as $key)assert_true(isset($texts[$l][$key])&&$texts[$l][$key]!==$texts['en'][$key],$l.' '.$key);
    ob_start();invoke_private($c,'render_content_languages_row',array(invoke_private($c,'get_options'),false));assert_contains('disabled',ob_get_clean(),'locked by the plan or the panel');
    $html=function() use ($c){ob_start();invoke_private($c,'render_wordpress_tab',array(invoke_private($c,'get_options')));return ob_get_clean();};
    $h=$html();assert_contains('content_languages_mode',$h);assert_contains('English &lt;b&gt;',$h);assert_not_contains('English <b>',$h);
    assert_same(1,preg_match('/value="en"\s+checked/',$h));assert_not_contains('value="fa"',$h);
    invoke_private($c,'persist_option_verified',array(MetisBot_AI_Connector::OPTION_NAME,array_merge(invoke_private($c,'get_options'),array('content_languages'=>'')),false));
    assert_contains('value="all"',$html());
    foreach(array(function(){$GLOBALS['pl_langs']=array('fa'=>$GLOBALS['pl_langs']['fa']);},function(){$GLOBALS['pl_langs']=array();}) as $change){$change();assert_not_contains('content_languages',$html());}
    $c=pl_reset(array('content_languages'=>'fa,en'));pl_save_tab($c,array());assert_same('fa,en',pl_choice($c));
    pl_save_tab($c,array('content_languages_mode'=>array('all')));assert_same('fa,en',pl_choice($c));
    pl_save_tab($c,array('content_languages_mode'=>'chosen'));assert_same('fa',pl_choice($c),'nothing ticked: the main language only');
});

test_case('a new price, stock or variation of one translation sends the other translations as they are at the end',function(){
    $c=pl_reset(array('webhook_event_price_changed'=>'1','webhook_event_stock_changed'=>'1'));
    foreach(array('publish'=>true,'draft'=>false,'trash'=>false) as $status=>$sent)assert_same($sent,invoke_private($c,'is_synced_product_status',array($status)));
    invoke_private($c,'remember_product_translations',array(20,'product.stock_changed'));$c->flush_product_translations();assert_same(array(),ml_queue(),'no translations');
    foreach(array(20=>'fa',21=>'en',22=>'pt-br') as $id=>$l){ml_product($id,'Cup '.$l,array('price'=>'100'));$GLOBALS['pl_posts'][$id]=array($l,'p');}
    metisbot_test_wp_post(22,'product','draft');
    assert_true(invoke_private($c,'enqueue_dedicated_product_event',array('product.stock_changed',20,'woo-set-stock-hook')));
    ml_product(21,'Cup en',array('price'=>'90'));$c->flush_product_translations();
    $q=ml_queue();assert_same(array('product.stock_changed 20','product.stock_changed 21'),array_keys($q),'the draft is not published');
    assert_same('90',(string)$q['product.stock_changed 21']['product']['price']);
    ml_clear_queue();$c->flush_product_translations();assert_same(array(),ml_queue(),'once');
    foreach(array(array('product.updated','woo'),array('product.stock_changed','initial-sync')) as $t){invoke_private($c,'enqueue_dedicated_product_event',array($t[0],20,$t[1]));}
    ml_clear_queue();$c->flush_product_translations();assert_same(array(),ml_queue());
});

test_case('a failure inside Polylang never stops the save or the sync',function(){
    $c=pl_reset();metisbot_test_wp_post(10,'page');$GLOBALS['pl_posts']=array(10=>array('en','g'));$GLOBALS['pl_throw']=true;
    assert_false(isset(invoke_private($c,'map_wordpress_content_for_ai',array(get_post(10)))['translation']));
    $c->remember_post_translation(10);$c->handle_polylang_post_saved(10);$c->flush_language_rebuilds();
    assert_same(array(),ml_queue());
});

test_case('the translated cart page is a WooCommerce system page too',function(){
    $c=pl_reset();metisbot_test_wp_post(101,'page');metisbot_test_wp_post(150,'page');metisbot_test_wp_post(151,'page');
    $GLOBALS['pl_posts']=array(101=>array('fa','cart'),150=>array('en','cart'),151=>array('en','other'));
    foreach(array(101=>true,150=>true,151=>false) as $id=>$is)assert_same($is,invoke_private($c,'is_woocommerce_system_page',array($id)),(string)$id);
});

test_case('a language set after the save is sent at the end of the request; an unchanged one is not sent again',function(){
    $c=pl_reset();metisbot_test_wp_post(10,'page');metisbot_test_wp_post(12,'page');$GLOBALS['pl_posts']=array(10=>array('fa','g'));
    $c->remember_post_translation(12);$GLOBALS['pl_posts'][12]=array('en','g');$c->handle_polylang_post_saved(12);$c->flush_language_rebuilds();
    $q=ml_queue();assert_same(array('wordpress.content.updated 12'),array_keys($q),'the older page keeps its group');
    assert_same('pll-10',$q['wordpress.content.updated 12']['content']['translation']['group']);
    ml_clear_queue();$c->remember_post_translation(12);$c->handle_polylang_post_saved(12);$c->flush_language_rebuilds();assert_same(array(),ml_queue());
});

test_case('when the lowest id joins, leaves or is deleted, its translations are sent with their new group',function(){
    $c=pl_reset();foreach(array(9,10,12) as $id)metisbot_test_wp_post($id,'page');
    $GLOBALS['pl_posts']=array(9=>array('pt-br','z'),10=>array('fa','g'),12=>array('en','g'));
    foreach(array(10,12) as $id)$GLOBALS['wp_object_terms'][$id]['post_translations']=array((object)array('term_id'=>70));
    $c->remember_post_translation(9);$c->remember_polylang_group(70,'post_translations');$GLOBALS['pl_posts'][9][1]='g';$c->handle_polylang_post_saved(9);$c->flush_language_rebuilds();
    $q=ml_queue();assert_same(2,count($q),'the joining post itself keeps its group name');
    foreach(array(10,12) as $id)assert_same('pll-9',$q['wordpress.content.updated '.$id]['content']['translation']['group']);
    ml_clear_queue();$c->remember_post_translation(9);unset($GLOBALS['pl_posts'][9],$GLOBALS['wp_posts'][9]);$c->flush_language_rebuilds();
    $q=ml_queue();assert_same(array('wordpress.content.updated 10','wordpress.content.updated 12'),array_keys($q));
    assert_same('pll-10',$q['wordpress.content.updated 12']['content']['translation']['group']);
    ml_clear_queue();$c->remember_post_translation(12);$c->flush_language_rebuilds();assert_same(array(),ml_queue());
});

test_case('translations linked or unlinked by code, without saving the posts, are sent when their group changed',function(){
    $c=pl_reset();foreach(array(9,10,12) as $id)metisbot_test_wp_post($id,'page');
    $GLOBALS['pl_posts']=array(9=>array('pt-br','g'),10=>array('fa','g'),12=>array('en','g'));
    foreach(array(9,10,12) as $id)$GLOBALS['wp_object_terms'][$id]['post_translations']=$GLOBALS['wp_object_terms'][$id]['category']=array((object)array('term_id'=>70));
    $c->remember_polylang_group(70,'category');$GLOBALS['pl_posts'][9][1]='z';$c->flush_language_rebuilds();
    assert_same(array(),ml_queue(),'another taxonomy is not a group');
    $GLOBALS['pl_posts'][9][1]='g';$c->remember_polylang_group(70,'post_translations');$GLOBALS['pl_posts'][9][1]='z';$c->flush_language_rebuilds();
    assert_same(array('wordpress.content.updated 10','wordpress.content.updated 12'),array_keys(ml_queue()),'9 is still called pll-9');
    ml_clear_queue();$c->remember_polylang_relation(12,array(70),'post_tag');$GLOBALS['pl_posts'][12][1]='y';$c->flush_language_rebuilds();assert_same(array(),ml_queue());
    $GLOBALS['pl_posts'][12][1]='g';$c->remember_polylang_relation(12,array(70),'post_translations');$GLOBALS['pl_posts'][12][1]='y';$c->flush_language_rebuilds();
    $q=ml_queue();assert_same(array('wordpress.content.updated 12'),array_keys($q));assert_same('pll-12',$q['wordpress.content.updated 12']['content']['translation']['group']);
    ml_clear_queue();$c->remember_polylang_relation(10,1,'language');$GLOBALS['pl_posts'][10][0]='en';$c->flush_language_rebuilds();
    assert_same('en',ml_queue()['wordpress.content.updated 10']['content']['translation']['language']);
});

test_case('a change that is tracked without a state before it is always sent, and only once',function(){
    $c=pl_reset();metisbot_test_wp_post(10,'page');$GLOBALS['pl_posts']=array(10=>array('fa','g'));
    invoke_private($c,'track_language_change',array(10,false));$c->flush_language_rebuilds();assert_same(1,count(ml_queue()));
    ml_clear_queue();$c->flush_language_rebuilds();assert_same(array(),ml_queue());
});

test_case('a full synchronization that starts for another reason already covers the languages of now',function(){
    $c=pl_reset();$GLOBALS['pl_langs']['de']=array('locale'=>'de_DE','active'=>true);
    invoke_private($c,'start_initial_sync',array('product.updated'));assert_false($c->sync_when_languages_changed());
});

test_case('Polylang: ids, query arguments, attribute names; no language switching',function(){
    $c=pl_reset();$GLOBALS['pl_posts']=array(12=>array('en','g'),10=>array('fa','g'));$GLOBALS['pl_strings']=array('en'=>array('رنگ'=>'Color'));
    assert_same(array(10,12),MetisBot_AI_Languages::post_translation_ids(12));assert_same(array(77),MetisBot_AI_Languages::post_translation_ids(77));assert_same(array(),MetisBot_AI_Languages::post_translation_ids(array()));
    assert_same(array('a'=>1,'lang'=>''),MetisBot_AI_Languages::all_languages_args(array('a'=>1)));
    assert_same('Color',MetisBot_AI_Languages::attribute_label('رنگ',12));assert_same('رنگ',MetisBot_AI_Languages::attribute_label('رنگ',77),'a product without a language');
    assert_same('ran',MetisBot_AI_Languages::in_language_of(12,function(){return 'ran';}));
    $q=invoke_private($c,'query_in_all_languages',array(array('post_type'=>'page')));assert_same(array('post_type'=>'page','lang'=>''),$q->query_vars);
    assert_same('Product 5',invoke_private($c,'map_product_fields_for_ai',array(new WC_Product(5)))['name']);
});

test_case('a product and a term whose language Polylang saves late are queued again; a draft is not',function(){
    $c=pl_reset();ml_product(20,'Cup');metisbot_test_wp_post(30,'page','draft');$GLOBALS['pl_posts']=array(20=>array('en','p'),30=>array('en','d'));
    $c->handle_polylang_post_saved(20);$c->handle_polylang_post_saved(30);$c->flush_language_rebuilds();
    $q=ml_queue();assert_same(array('product.updated 20'),array_keys($q));assert_same('en',$q['product.updated 20']['product']['translation']['language']);
    ml_clear_queue();metisbot_test_wp_term(5,'category');metisbot_test_wp_term(6,'product_cat');$GLOBALS['pl_terms']=array(5=>array('en','t'),6=>array('en','u'));
    $c->handle_polylang_term_saved(5,'category');$c->handle_polylang_term_saved(6,'product_cat');$c->handle_polylang_term_saved(99,'category');
    $q=ml_queue();assert_same(array('woocommerce.taxonomy.updated 6','wordpress.taxonomy.updated 5'),array_keys($q));
    assert_same('en',$q['wordpress.taxonomy.updated 5']['taxonomy']['translation']['language']);
});

test_case('a change of the site languages starts one full synchronization',function(){
    $c=pl_reset();
    assert_false($c->sync_when_languages_changed());
    $GLOBALS['pl_langs']['de']=array('locale'=>'de_DE','active'=>true);
    assert_true($c->sync_when_languages_changed());assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    assert_false($c->sync_when_languages_changed(),'only once');
    foreach(array(function(){unset($GLOBALS['pl_langs']['en']);},function(){$GLOBALS['pl_langs']['de']['active']=false;},function(){$GLOBALS['pl_default']='pt-br';}) as $change){$change();assert_true($c->sync_when_languages_changed());}
    $GLOBALS['pl_langs']=array();assert_true($c->sync_when_languages_changed(),'the multilingual set-up is gone');
    assert_same('',MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY,'none'));
    $c=pl_reset(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'0'));$GLOBALS['pl_langs']['de']=array('locale'=>'de_DE','active'=>true);
    assert_false($c->sync_when_languages_changed(),'nothing is synchronized here');
});

test_case('the site address stays the main one, and the widget tag names the page language',function(){
    $c=pl_reset(array('widget_enabled'=>'1','api_key'=>'BOTKEY','load_mode'=>'global'));
    $GLOBALS['wp_options']['home']='http://shop.example.test';$GLOBALS['ml_ssl']=true;
    if(MetisBot_AI_Languages::site_home_url()!=='https://shop.example.test/')fail_test(MetisBot_AI_Languages::site_home_url());
    $GLOBALS['ml_ssl']=false;$GLOBALS['wp_options']['home']='';assert_same(home_url('/'),MetisBot_AI_Languages::site_home_url());
    $GLOBALS['pl_current']='pt-br';
    assert_contains(' data-metisbot-page-language="pt-br"',$c->filter_widget_script_tag('<script src="x"></script>',MetisBot_AI_Connector::HANDLE,'x'));
    $GLOBALS['pl_current']='';assert_not_contains('data-metisbot-page-language',$c->filter_widget_script_tag('<script src="x"></script>',MetisBot_AI_Connector::HANDLE,'x'));
});

exit(run_registered_tests());
