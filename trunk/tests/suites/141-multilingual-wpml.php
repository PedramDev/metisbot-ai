<?php
/**
 * 2.6.0: WPML sites. WPML is a paid plugin and is not here: the hooks below are written from its public documentation
 * (wpml.org/documentation/support/wpml-coding-api/wpml-hooks-reference). This suite does not prove the real plugin.
 */
require_once __DIR__.'/../harness/load-plugin.php';
require_once __DIR__.'/../harness/multilingual.php';

define('ICL_SITEPRESS_VERSION','4.6.0');

function wm_reset($over=array()){
    $c=ml_reset($over);
    $GLOBALS['wm']=array('elements'=>array(),'active'=>array('en','fa','pt-br'),'default'=>'en','current'=>'en','switched'=>array(),'labels'=>array());
    add_filter('wpml_element_language_details',function($v,$a){$e=$GLOBALS['wm']['elements'][$a['element_type'].':'.$a['element_id']]??null;return $e===null?null:(object)array('element_id'=>$a['element_id'],'trid'=>$e[1],'language_code'=>$e[0],'source_language_code'=>null);},10,2);
    add_filter('wpml_get_element_translations',function($v,$trid,$type){$o=array();foreach($GLOBALS['wm']['elements'] as $k=>$e){list($t,$id)=explode(':',$k);if($e[1]===$trid&&$type==='post_'.$t)$o[$e[0]]=(object)array('element_id'=>$id);}return $o;},10,3);
    add_filter('wpml_active_languages',function($v){$o=array();foreach($GLOBALS['wm']['active'] as $l)$o[$l]=array('language_code'=>$l,'default_locale'=>$l);return $o;},10,1);
    add_filter('wpml_default_language',function($v){return $GLOBALS['wm']['default'];},10,1);
    add_filter('wpml_current_language',function($v){return $GLOBALS['wm']['current'];},10,1);
    add_action('wpml_switch_language',function($code=null){$GLOBALS['wm']['current']=$code===null?'en':$code;$GLOBALS['wm']['switched'][]=$code;},10,1);
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY,MetisBot_AI_Languages::signature());
    return $c;
}

test_case('without its hooks (WPML being set up or half removed) nothing about languages is sent',function(){
    $c=ml_reset();unset($GLOBALS['wp_filters']['wpml_element_language_details']);
    assert_same('',MetisBot_AI_Languages::provider());
    assert_false(isset(invoke_private($c,'map_wordpress_content_for_ai',array(metisbot_test_wp_post(10,'page')))['translation']));
});

test_case('pages, products and terms carry WPML language and trid',function(){
    $c=wm_reset();$GLOBALS['wm']['elements']=array('page:10'=>array('fa',77),'product:20'=>array('pt-br',78),'category:905'=>array('en',79));
    assert_same(array('language'=>'fa','group'=>'wpml-77','is_default'=>false),invoke_private($c,'map_wordpress_content_for_ai',array(metisbot_test_wp_post(10,'page')))['translation']);
    assert_same(array('language'=>'pt-br','group'=>'wpml-78','is_default'=>false),invoke_private($c,'map_product_for_ai',array(ml_product(20,'Copo')))['translation']);
    $term=metisbot_test_wp_term(5,'category');$term->term_taxonomy_id=905;
    assert_same(array('language'=>'en','group'=>'wpml-79','is_default'=>true),invoke_private($c,'map_taxonomy_term_for_ai',array($term,'category'))['translation']);
    assert_false(isset(invoke_private($c,'map_wordpress_content_for_ai',array(metisbot_test_wp_post(11,'page')))['translation']),'a page WPML does not know');
});

test_case('a product is read in its own language and the request language comes back, also after a failure',function(){
    $c=wm_reset();$GLOBALS['wm']['elements']=array('product:20'=>array('fa',78));$GLOBALS['wm']['current']='pt-br';
    invoke_private($c,'map_product_for_ai',array(ml_product(20,'لیوان')));
    assert_same(array('fa','pt-br'),$GLOBALS['wm']['switched']);
    try{MetisBot_AI_Languages::across_languages(function(){assert_same('all',$GLOBALS['wm']['current']);throw new RuntimeException('query failure');});fail_test('must throw');}catch(RuntimeException $e){}
    assert_same('pt-br',$GLOBALS['wm']['current']);
});

test_case('only well-formed answers of the WPML hooks are used',function(){
    wm_reset();$details=array('MetisBot_AI_Languages','wpml_details');
    $read=function($id,$type) use ($details){$m=new ReflectionMethod($details[0],$details[1]);$m->setAccessible(true);return $m->invoke(null,$id,$type);};
    $GLOBALS['wm']['elements']=array('page:10'=>array('pt_BR',77),'page:11'=>array('all',77),'page:12'=>array(null,77),'page:13'=>array('fa','x'));
    assert_same(array('language'=>'pt-br','code'=>'pt_BR','trid'=>77),$read(10,'page'));
    foreach(array(array(11,'page'),array(12,'page'),array(99,'page'),array(0,'page'),array(10,'')) as $t)assert_null($read($t[0],$t[1]));
    assert_same(0,$read(13,'page')['trid']);
    $m=new ReflectionMethod('MetisBot_AI_Languages','with_wpml_language');$m->setAccessible(true);
    assert_same('en',$m->invoke(null,'',function(){return $GLOBALS['wm']['current'];}));assert_same('fa',$m->invoke(null,'fa',function(){return $GLOBALS['wm']['current'];}));
    $c=metisbot_test_connector();invoke_private($c,'queue_term_with_language',array(null));$c->flush_language_rebuilds();assert_same(array(),ml_queue());
});

test_case('the full synchronization runs over all languages and drops a switched-off one',function(){
    $c=wm_reset();metisbot_test_wp_post(10,'page');metisbot_test_wp_post(11,'page');
    $GLOBALS['wm']['elements']=array('page:10'=>array('en',77),'page:11'=>array('fa',77));$GLOBALS['wm']['active']=array('en','pt-br');
    ml_sync($c,array(10,11));
    assert_true(in_array('all',$GLOBALS['wm']['switched'],true));assert_same('en',$GLOBALS['wm']['current']);
    assert_false(array_key_exists('lang',$GLOBALS['wp_last_query_args']),'only Polylang reads this argument');
    $q=ml_queue();assert_true(isset($q['wordpress.content.updated 10'],$q['wordpress.content.deleted 11']),implode(', ',array_keys($q)));
});

test_case('wpml_translation_update sends the changed post or term again and ignores anything else',function(){
    $c=wm_reset();metisbot_test_wp_post(10,'page');ml_product(20,'Cup');$term=metisbot_test_wp_term(5,'category');$term->term_taxonomy_id=905;
    $GLOBALS['wm']['elements']=array('page:10'=>array('fa',77),'product:20'=>array('fa',78),'category:905'=>array('fa',79));
    foreach(array(null,array(),array('context'=>'post'),array('context'=>'post','element_id'=>array(1)),array('context'=>'post','element_id'=>0),array('context'=>'package','element_id'=>10),array('context'=>'post','element_id'=>999)) as $bad)$c->handle_wpml_translation_update($bad);
    $c->flush_language_rebuilds();assert_same(array(),ml_queue());
    $c->handle_wpml_translation_update(array('type'=>'update','trid'=>77,'element_id'=>10,'element_type'=>'post_page','context'=>'post'));
    $c->handle_wpml_translation_update(array('type'=>'update','trid'=>78,'element_id'=>20,'element_type'=>'post_product','context'=>'post'));
    $c->handle_wpml_translation_update(array('type'=>'update','trid'=>79,'element_id'=>905,'element_type'=>'tax_category','context'=>'tax'));
    $c->flush_language_rebuilds();$q=ml_queue();
    assert_same(array('product.updated 20','wordpress.content.updated 10','wordpress.taxonomy.updated 5'),array_keys($q));
    assert_same('wpml-77',$q['wordpress.content.updated 10']['content']['translation']['group']);
});

test_case('translated system pages, the page language and a changed language list',function(){
    $c=wm_reset(array('widget_enabled'=>'1','api_key'=>'BOTKEY','load_mode'=>'global'));metisbot_test_wp_post(101,'page');metisbot_test_wp_post(150,'page');
    $GLOBALS['wm']['elements']=array('page:101'=>array('en',90),'page:150'=>array('fa',90));
    assert_true(invoke_private($c,'is_woocommerce_system_page',array(150)));
    $GLOBALS['wm']['current']='fa';assert_same('fa',MetisBot_AI_Languages::page_language());
    $GLOBALS['wm']['current']='all';assert_same('',MetisBot_AI_Languages::page_language());
    assert_false($c->sync_when_languages_changed());$GLOBALS['wm']['active']=array('en','fa');assert_true($c->sync_when_languages_changed());
});

test_case('chosen languages: WPML names them, the others are removed, a page without a language stays',function(){
    $c=wm_reset(array('content_languages'=>'en,fa'));foreach(array(10,11,12,13) as $id)metisbot_test_wp_post($id,'page');
    $GLOBALS['wm']['elements']=array('page:10'=>array('en',77),'page:11'=>array('fa',77),'page:12'=>array('pt-br',77));
    add_filter('wpml_active_languages',function($v){$v['fa']['native_name']='فارسی';return $v;},11,1);
    assert_same(array('en'=>'en','fa'=>'فارسی','pt-br'=>'pt-br'),MetisBot_AI_Languages::active_language_names());
    ml_sync($c,array(10,11,12,13));
    assert_same(array('wordpress.content.deleted 12','wordpress.content.updated 10','wordpress.content.updated 11','wordpress.content.updated 13'),array_keys(ml_queue()));
    assert_same('wpml|en|en,fa,pt-br|en,fa',MetisBot_AI_Languages::signature());
});

exit(run_registered_tests());
