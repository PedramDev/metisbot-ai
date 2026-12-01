<?php
/**
 * Admin languages follow the MetisBot platform set (fa, en, ar, de, fr, es, nl, tr):
 * complete packs with the same placeholders as English, locale mapping, RTL, selector,
 * and the pairing messages added in 2.0.0. PHP 7.4 compatible.
 */
require_once __DIR__.'/../harness/load-plugin.php';
function al_reset($over=array()){metisbot_test_reset_all();return array(metisbot_test_connector(),metisbot_test_options($over));}
function al_placeholders($text){preg_match_all('/%(\d+\$)?[sd]/',(string)$text,$m);$p=$m[0];sort($p);return $p;}

test_case('the admin languages are exactly the platform languages',function(){
    assert_same(array('en','fa','ar','de','fr','es','nl','tr'),MetisBot_AI_Admin_Localization::LANGUAGES);
    assert_same(array('fa','ar'),MetisBot_AI_Admin_Localization::RTL_LANGUAGES);
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $code){assert_true(isset(MetisBot_AI_Admin_Localization::NATIVE_NAMES[$code]),$code);}
    assert_same('فارسی',MetisBot_AI_Admin_Localization::NATIVE_NAMES['fa']); assert_same('العربية',MetisBot_AI_Admin_Localization::NATIVE_NAMES['ar']);
});
test_case('every language pack covers every English key with the same placeholders and no HTML of its own',function(){
    $c=MetisBot_AI_Admin_Localization::catalog(); $en=$c['en'];
    assert_true(count($en)>=370,'English catalog size');
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $code){
        if($code==='en')continue;
        assert_true(isset($c[$code])&&is_array($c[$code]),"$code catalog");
        $missing=array_keys(array_diff_key($en,$c[$code])); assert_same(array(),$missing,"$code missing keys");
        foreach($en as $key=>$text){
            assert_same(al_placeholders($text),al_placeholders($c[$code][$key]),"$code placeholders for $key");
            if(strip_tags($text)===$text){assert_same($c[$code][$key],strip_tags($c[$code][$key]),"$code adds HTML in $key");}
        }
        if($code!=='fr'){ $same=0; foreach($en as $key=>$text){ if($c[$code][$key]===$text && strlen($text)>24) $same++; } assert_true($same<15,"$code looks untranslated ($same long strings identical to English)"); }
    }
});
test_case('pack files are guarded, return arrays and never add unknown keys',function(){
    $root=dirname(__DIR__,2).'/includes/languages';
    foreach(array('ar','de','es','fr','nl','tr') as $code){
        $file=$root.'/strings-'.$code.'.php'; assert_true(is_file($file),$code);
        $src=file_get_contents($file); assert_contains("if (!defined('ABSPATH'))",$src);
        $pack=include $file; assert_true(is_array($pack),$code);
        $c=MetisBot_AI_Admin_Localization::catalog(); assert_same(array(),array_keys(array_diff_key($pack,$c['en'])),"$code unknown keys");
    }
    assert_same(array(),invoke_private_static('MetisBot_AI_Admin_Localization','load_pack',array('en')));
    assert_same(array(),invoke_private_static('MetisBot_AI_Admin_Localization','load_pack',array('../../etc')));
    assert_same(array(),invoke_private_static('MetisBot_AI_Admin_Localization','load_pack',array('it')));
});
test_case('WordPress locales map to admin languages; Persian WordPress always gets Persian',function(){
    foreach(array('de_DE'=>'de','de_DE_formal'=>'de','ar'=>'ar','es_MX'=>'es','nl_NL'=>'nl','tr_TR'=>'tr','fr_FR'=>'fr','en_US'=>'en','fa_IR'=>'fa','it_IT'=>'','ru_RU'=>'','' =>'') as $locale=>$want){assert_same($want,MetisBot_AI_Admin_Localization::language_for_locale($locale),(string)$locale);}
    assert_same('',MetisBot_AI_Admin_Localization::language_for_locale(array('de')));
    foreach(array('de_DE'=>'de','ar'=>'ar','tr_TR'=>'tr','it_IT'=>'en') as $locale=>$want){[$c,$o]=al_reset(array('ui_language'=>'auto'));$GLOBALS['wp_admin_language']=$locale;assert_same($want,invoke_private($c,'current_language',array()),$locale);}
    [$c,$o]=al_reset(array('ui_language'=>'de'));$GLOBALS['wp_admin_language']='fa_IR';assert_same('fa',invoke_private($c,'current_language',array()));
    [$c,$o]=al_reset(array('ui_language'=>'nl'));$GLOBALS['wp_admin_language']='en_US';assert_same('nl',invoke_private($c,'current_language',array()));
    assert_same(MetisBot_AI_Admin_Localization::LANGUAGES,invoke_private_static('MetisBot_AI_Connector','admin_languages',array()));
});
test_case('Arabic and Persian render right-to-left; others left-to-right',function(){
    [$c,$o]=al_reset();
    foreach(array('fa'=>true,'ar'=>true,'en'=>false,'de'=>false,'tr'=>false) as $code=>$rtl){assert_same($rtl,invoke_private($c,'is_rtl_language',array($code)),$code);}
});
test_case('translated text is served from the pack, with English fallback and filter',function(){
    [$c,$o]=al_reset(array('ui_language'=>'de'));$GLOBALS['wp_admin_language']='en_US';
    $cat=MetisBot_AI_Admin_Localization::catalog();
    assert_same($cat['de']['saved'],invoke_private($c,'t',array('saved')));
    assert_same('no_such_key_x',invoke_private($c,'t',array('no_such_key_x')));
    assert_contains('7',invoke_private($c,'t',array('pairing_retry_after_minutes',array(7))));
});
test_case('language selector lists every language in its own script',function(){
    [$c,$o]=al_reset(array('ui_language'=>'auto'));$GLOBALS['wp_admin_language']='en_US';
    ob_start();invoke_private($c,'render_language_tab',array(invoke_private($c,'get_options')));$html=ob_get_clean();
    foreach(MetisBot_AI_Admin_Localization::NATIVE_NAMES as $code=>$name){assert_contains('value="'.$code.'"',$html);assert_contains($name,$html);}
});
test_case('pairing failures show one explicit message per platform error kind',function(){
    [$c,$o]=al_reset(array('ui_language'=>'en'));$GLOBALS['wp_admin_language']='en_US';
    $cat=MetisBot_AI_Admin_Localization::catalog();
    foreach(array('pairing_closed','code_invalid','code_used','bot_not_ready','payload') as $kind){assert_same($cat['en']['pairing_error_'.$kind],invoke_private($c,'pairing_failure_message',array($kind,'')),$kind);}
    assert_contains('Try again in 3 minute',invoke_private($c,'pairing_failure_message',array('rate_limited','3')));
    assert_false(strpos(invoke_private($c,'pairing_failure_message',array('code_used','3')),'minute')!==false,'wait time only for rate limits and busy');
    assert_same($cat['en']['pairing_failed'],invoke_private($c,'pairing_failure_message',array('unknown','')));
    assert_same($cat['en']['pairing_failed'],invoke_private($c,'pairing_failure_message',array(array('x'),'')));
    $v199=invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v199',array());
    foreach(array('en','fa','fr') as $code){assert_true(isset($v199[$code]['dev_origin_active']),$code);}
});
exit(run_registered_tests());
