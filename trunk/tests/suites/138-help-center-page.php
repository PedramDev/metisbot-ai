<?php
/**
 * 2.4.0: the help center page. [metisbot_help] renders the bot's public help center inside the theme from
 * MetisBot's public help API (keyed by the widget key), server-side, with sub-addresses, SEO tags, the
 * sitemap provider and a five-minute cache that falls back to the last good copy.
 */
require_once __DIR__.'/../harness/load-plugin.php';

// WordPress functions this feature uses that the shared harness does not define (each suite is its own process).
$GLOBALS['hcp_query_vars']=array(); $GLOBALS['hcp_is_page']=0; $GLOBALS['hcp_rewrites']=array(); $GLOBALS['hcp_flushes']=0; $GLOBALS['hcp_insert_result']=null; $GLOBALS['hcp_shortcodes_run']=array(); $GLOBALS['hcp_sitemaps']=array();
function get_query_var($k,$d=''){return $GLOBALS['hcp_query_vars'][$k]??$d;}
function is_page($id=null){return (int)$GLOBALS['hcp_is_page']>0 && ($id===null || (int)$id===(int)$GLOBALS['hcp_is_page']);}
function get_page_uri($id){$p=get_post($id);return $p?(string)$p->post_name:'';}
function add_rewrite_rule($regex,$query,$after='bottom'){$GLOBALS['hcp_rewrites'][]=compact('regex','query','after');}
function flush_rewrite_rules($hard=true){$GLOBALS['hcp_flushes']++;}
function untrailingslashit($v){return rtrim((string)$v,'/\\');}
function do_shortcode($c){$GLOBALS['hcp_shortcodes_run'][]=$c;return '';}
function wp_insert_post($args,$wp_error=false){ if($GLOBALS['hcp_insert_result']!==null)return $GLOBALS['hcp_insert_result']; $id=900+count($GLOBALS['wp_posts']); $p=metisbot_test_post($id,$args['post_type'],$args['post_status'],$args['post_title'],$args['post_content'],''); $p->post_name=$args['post_name']; return $id; }
function wp_register_sitemap_provider($name,$provider){$GLOBALS['hcp_sitemaps'][$name]=$provider;return true;}
abstract class WP_Sitemaps_Provider { protected $name=''; protected $object_type=''; abstract public function get_url_list($page_num,$object_subtype=''); abstract public function get_max_num_pages($object_subtype=''); }

const HCP_KEY='6f9619ff-8b86-4d11-b42d-00c04fc964ff';

function hcp_reset($pretty=true){
    metisbot_test_reset_all();
    $GLOBALS['hcp_query_vars']=array(); $GLOBALS['hcp_is_page']=0; $GLOBALS['hcp_rewrites']=array(); $GLOBALS['hcp_flushes']=0; $GLOBALS['hcp_insert_result']=null; $GLOBALS['hcp_shortcodes_run']=array(); $GLOBALS['hcp_sitemaps']=array();
    $_GET=array();
    $GLOBALS['wp_options']['permalink_structure']=$pretty?'/%postname%/':'';
    metisbot_test_options(array('api_key'=>strtoupper(HCP_KEY),'widget_enabled'=>'1'));
    MetisBot_AI_Help_Center::register(array(metisbot_test_connector(),'help_center_options'));
    MetisBot_AI_Help_Center::reset_request_cache();
    return metisbot_test_connector();
}
function hcp_page($id=42){ $p=metisbot_test_post($id,'page','publish','Help','[metisbot_help]',''); $p->post_name='help'; MetisBot_AI_Storage::set_config(MetisBot_AI_Help_Center::PAGE_CONFIG_KEY,$id); return $id; }
function hcp_site($over=array()){ return array_replace(array('handle'=>'shop','title'=>'Shop help','intro'=>'Answers about orders.','languageCode'=>'fa','isRtl'=>true,'themeColor'=>'#0E7C66','showBranding'=>true,'showAskBot'=>true,'revision'=>3,'updatedAtUtc'=>'2026-12-21T08:00:00Z'),$over); }
/** Answers platform requests by path (after /api/help/v1/<key>/); records every URL. */
function hcp_platform($routes){ $GLOBALS['wp_remote_handler']=function($url,$args) use ($routes){ $base='https://metisbot.ir/api/help/v1/'.HCP_KEY; $path=ltrim(substr($url,strlen($base)),'/'); if(strpos($url,$base)!==0)return metisbot_test_http_response(500,'{}'); if(!array_key_exists($path,$routes))return metisbot_test_http_response(404,'{}'); $r=$routes[$path]; if(is_int($r))return metisbot_test_http_response($r,'{}'); if($r instanceof WP_Error)return $r; return metisbot_test_http_response(200,json_encode($r)); }; }
function hcp_home_data(){ return array('site'=>hcp_site(),'categories'=>array(array('slug'=>'orders','name'=>'سفارش‌ها','description'=>'پیگیری سفارش','articleCount'=>4)),'popular'=>array(array('slug'=>'track','title'=>'پیگیری مرسوله','summary'=>'کد رهگیری'))); }

test_case('register adds the shortcode, rewrite, query var, title, head, canonical and sitemap hooks',function(){
    hcp_reset();
    assert_true(isset($GLOBALS['wp_shortcodes']['metisbot_help']),'[metisbot_help] shortcode');
    $hooks=array_keys($GLOBALS['wp_actions']+$GLOBALS['wp_filters']);
    foreach(array('init','query_vars','document_title_parts','wp_head','get_canonical_url','wp_sitemaps_init') as $hook)assert_true(in_array($hook,$hooks,true),$hook.' hook');
    $vars=MetisBot_AI_Help_Center::query_vars(array('p'));
    assert_same(array('p',MetisBot_AI_Help_Center::QUERY_VIEW,MetisBot_AI_Help_Center::QUERY_SLUG),$vars);
    assert_same(array(MetisBot_AI_Help_Center::QUERY_VIEW,MetisBot_AI_Help_Center::QUERY_SLUG),MetisBot_AI_Help_Center::query_vars('broken'));
});

test_case('api_key accepts only the widget GUID and api_url points at the public help API on the platform origin',function(){
    hcp_reset();
    assert_same(HCP_KEY,MetisBot_AI_Help_Center::api_key());
    assert_same('https://metisbot.ir/api/help/v1/'.HCP_KEY.'/articles/a',MetisBot_AI_Help_Center::api_url('/articles/a'));
    assert_same('https://metisbot.ir/api/help/v1/'.HCP_KEY,MetisBot_AI_Help_Center::api_url(''));
    metisbot_test_options(array('api_key'=>'../../evil'));
    assert_same('',MetisBot_AI_Help_Center::api_key());
    assert_same('',MetisBot_AI_Help_Center::api_url('sitemap'));
    assert_same(array('data'=>null,'status'=>'unavailable'),MetisBot_AI_Help_Center::fetch(''));
    assert_same(array(),$GLOBALS['wp_remote_calls'],'no request without a valid key');
    assert_same(metisbot_test_get_options_api_key(),'../../evil');
});
function metisbot_test_get_options_api_key(){ $o=invoke_private(metisbot_test_connector(),'get_options'); return $o['api_key']; }

test_case('fetch caches five minutes in the runtime table, serves the stale copy when the platform fails, and a 404 clears it',function(){
    hcp_reset();
    hcp_platform(array(''=>hcp_home_data()));
    $first=MetisBot_AI_Help_Center::fetch('');
    assert_same('ok',$first['status']); assert_same('Shop help',$first['data']['site']['title']);
    $call=$GLOBALS['wp_remote_calls'][0];
    assert_same(0,$call['args']['redirection'],'never follows redirects'); assert_same(MetisBot_AI_Help_Center::TIMEOUT_SECONDS,$call['args']['timeout']); assert_same(MetisBot_AI_Help_Center::MAX_BODY_BYTES,$call['args']['limit_response_size']);
    MetisBot_AI_Help_Center::fetch('');
    assert_same(1,count($GLOBALS['wp_remote_calls']),'second read comes from the cache');
    $key=MetisBot_AI_Help_Center::CACHE_PREFIX.md5(MetisBot_AI_Help_Center::api_url(''));
    assert_true(is_array(MetisBot_AI_Storage::get_state($key,null)),'fresh copy in the runtime table');
    assert_false(array_key_exists('metisbot_ai_help_'.md5('x'),$GLOBALS['wp_options']),'nothing in wp_options');
    MetisBot_AI_Storage::delete_state($key);
    hcp_platform(array(''=>503));
    $stale=MetisBot_AI_Help_Center::fetch('');
    assert_same('stale',$stale['status']); assert_same('Shop help',$stale['data']['site']['title']);
    hcp_platform(array(''=>new WP_Error('http_request_failed','timeout')));
    assert_same('stale',MetisBot_AI_Help_Center::fetch('')['status']);
    hcp_platform(array());
    assert_same(array('data'=>null,'status'=>'missing'),MetisBot_AI_Help_Center::fetch(''));
    hcp_platform(array(''=>503));
    assert_same(array('data'=>null,'status'=>'unavailable'),MetisBot_AI_Help_Center::fetch(''),'the 404 removed the old copy');
});

test_case('fetch ignores a 200 answer that is not a help center document',function(){
    hcp_reset();
    $GLOBALS['wp_remote_handler']=fn($url,$args)=>metisbot_test_http_response(200,'<html>captive portal</html>');
    assert_same('unavailable',MetisBot_AI_Help_Center::fetch('')['status']);
    $GLOBALS['wp_remote_handler']=fn($url,$args)=>metisbot_test_http_response(200,'{"other":true}');
    assert_same('unavailable',MetisBot_AI_Help_Center::fetch('articles/x')['status']);
    $GLOBALS['wp_remote_handler']=fn($url,$args)=>metisbot_test_http_response(200,'{"entries":[]}');
    assert_same('ok',MetisBot_AI_Help_Center::fetch('sitemap')['status']);
});

test_case('current_route and route_path map query vars and the hcq search to platform paths',function(){
    hcp_reset();
    assert_same(array('view'=>'home','slug'=>'','query'=>''),MetisBot_AI_Help_Center::current_route());
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'c',MetisBot_AI_Help_Center::QUERY_SLUG=>'orders');
    $r=MetisBot_AI_Help_Center::current_route(); assert_same('category',$r['view']); assert_same('categories/orders',MetisBot_AI_Help_Center::route_path($r));
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'a',MetisBot_AI_Help_Center::QUERY_SLUG=>'پیگیری-سفارش"><script>');
    $r=MetisBot_AI_Help_Center::current_route(); assert_same('article',$r['view']); assert_same('پیگیری-سفارشscript',$r['slug'],'clean_slug keeps letters, digits and dashes');
    assert_same('articles/'.rawurlencode('پیگیری-سفارشscript'),MetisBot_AI_Help_Center::route_path($r));
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'x',MetisBot_AI_Help_Center::QUERY_SLUG=>'y');
    assert_same('home',MetisBot_AI_Help_Center::current_route()['view'],'unknown view is home');
    $_GET=array(MetisBot_AI_Help_Center::SEARCH_PARAM=>'  ارسال <b>رایگان</b> ');
    $r=MetisBot_AI_Help_Center::current_route(); assert_same('search',$r['view']); assert_same('ارسال رایگان',$r['query']);
    assert_same('search?q='.rawurlencode('ارسال رایگان'),MetisBot_AI_Help_Center::route_path($r));
    $_GET=array(MetisBot_AI_Help_Center::SEARCH_PARAM=>array('x'));
    assert_same('home',MetisBot_AI_Help_Center::current_route()['view']);
    $_GET=array(MetisBot_AI_Help_Center::SEARCH_PARAM=>str_repeat('a',300));
    assert_same(100,strlen(MetisBot_AI_Help_Center::current_route()['query']));
    $_GET=array();
    assert_same('',MetisBot_AI_Help_Center::route_path('broken'));
});

test_case('create_page inserts one published page with the shortcode, stores its id in the config table and adds the rewrite rule',function(){
    hcp_reset();
    assert_same(0,MetisBot_AI_Help_Center::page_id());
    assert_same('',MetisBot_AI_Help_Center::page_url());
    $id=MetisBot_AI_Help_Center::create_page('مرکز راهنما');
    assert_true($id>0);
    $p=get_post($id);
    assert_same('page',$p->post_type); assert_same('publish',$p->post_status); assert_same('[metisbot_help]',$p->post_content); assert_same('help',$p->post_name); assert_same('مرکز راهنما',$p->post_title);
    assert_same($id,MetisBot_AI_Help_Center::page_id());
    assert_same($id,(int)MetisBot_AI_Storage::get_config(MetisBot_AI_Help_Center::PAGE_CONFIG_KEY,0));
    assert_false(isset($GLOBALS['wp_options']['metisbot_ai_help_page_id']),'not a wp_options row');
    assert_same(1,$GLOBALS['hcp_flushes']);
    assert_same('^help/(c|a)/([^/]+)/?$',$GLOBALS['hcp_rewrites'][0]['regex']);
    assert_contains('page_id='.$id.'&'.MetisBot_AI_Help_Center::QUERY_VIEW.'=$matches[1]',$GLOBALS['hcp_rewrites'][0]['query']);
    assert_same('top',$GLOBALS['hcp_rewrites'][0]['after']);
    assert_same($id,MetisBot_AI_Help_Center::create_page('again'),'an existing page is kept');
    assert_same(1,$GLOBALS['hcp_flushes']);
    hcp_reset(); $GLOBALS['hcp_insert_result']=new WP_Error('db','refused');
    assert_same(0,MetisBot_AI_Help_Center::create_page('x'));
    assert_same(0,MetisBot_AI_Help_Center::page_id());
    hcp_reset(); MetisBot_AI_Help_Center::add_rewrite_rules();
    assert_same(array(),$GLOBALS['hcp_rewrites'],'no rule without a help page');
});

test_case('sub-page addresses use the help page path, or query arguments on plain permalinks',function(){
    hcp_reset(true); hcp_page(42);
    assert_true(MetisBot_AI_Help_Center::pretty_permalinks());
    assert_same('https://shop.example.test/?p=42/',MetisBot_AI_Help_Center::page_url());
    assert_same('https://shop.example.test/?p=42/c/orders/',MetisBot_AI_Help_Center::category_url('orders'));
    assert_same('https://shop.example.test/?p=42/a/'.rawurlencode('ارسال').'/',MetisBot_AI_Help_Center::article_url('ارسال'));
    assert_same(MetisBot_AI_Help_Center::article_url('x'),MetisBot_AI_Help_Center::sub_url('a','x'));
    hcp_reset(false); hcp_page(42);
    assert_false(MetisBot_AI_Help_Center::pretty_permalinks());
    assert_same('https://shop.example.test/?p=42',MetisBot_AI_Help_Center::page_url());
    assert_same('https://shop.example.test/?p=42&metisbot_help_view=c&metisbot_help_slug=orders',MetisBot_AI_Help_Center::category_url('orders'));
    $form=MetisBot_AI_Help_Center::render_search_form('q',  'fa');
    assert_contains('<input type="hidden" name="p" value="42" />',$form,'GET search keeps the page id');
    hcp_reset(); assert_same('',MetisBot_AI_Help_Center::sub_url('c','orders'),'no page, no address');
});

test_case('the shortcode renders the home page in the help center language with the brand colour, escaping and the widget',function(){
    hcp_reset(); hcp_page(42);
    $data=hcp_home_data(); $data['site']['intro']='<img src=x onerror=alert(1)>'; $data['categories'][0]['name']='<b>سفارش</b>';
    hcp_platform(array(''=>$data));
    $html=MetisBot_AI_Help_Center::shortcode();
    assert_contains('<div class="mbhc" dir="rtl" lang="fa" style="--mbhc-brand:#0e7c66" data-metisbot-help>',$html);
    assert_contains('چطور می‌توانیم کمکتان کنیم؟',$html,'Persian visitor text (hc_hero)');
    assert_contains('&lt;img src=x onerror=alert(1)&gt;',$html); assert_not_contains('<img',$html);
    assert_contains('&lt;b&gt;سفارش&lt;/b&gt;',$html);
    assert_contains('href="https://shop.example.test/?p=42/c/orders/"',$html);
    assert_contains('href="https://shop.example.test/?p=42/a/track/"',$html);
    assert_contains('4 مقاله',$html,'hc_articles_count');
    assert_contains('پرخواننده‌ترین‌ها',$html,'hc_popular');
    assert_contains('<button type="button" class="mbhc-btn" data-metisbot-open>از ربات بپرسید</button>',$html,'Ask the bot opens the widget');
    assert_contains('ساخته‌شده با <a href="https://metisbot.ir/"',$html,'branding shown when the plan keeps it');
    assert_same(array('[metisbot_widget]'),$GLOBALS['hcp_shortcodes_run'],'the widget loads for the Ask button');
    assert_true(isset($GLOBALS['wp_enqueued_styles'][MetisBot_AI_Help_Center::STYLE_HANDLE]),'help-center.css');
    assert_contains('assets/help-center.css',$GLOBALS['wp_enqueued_styles'][MetisBot_AI_Help_Center::STYLE_HANDLE]['src']);
});

test_case('branding, Ask the bot and a bad colour follow the platform flags; English and unknown languages fall back to English',function(){
    hcp_reset(); hcp_page(42);
    hcp_platform(array(''=>array('site'=>hcp_site(array('languageCode'=>'en-US','isRtl'=>false,'themeColor'=>'red;background:url(x)','showBranding'=>false,'showAskBot'=>false)),'categories'=>array(),'popular'=>array())));
    $html=MetisBot_AI_Help_Center::shortcode();
    assert_contains('dir="ltr" lang="en" data-metisbot-help',$html); assert_not_contains('--mbhc-brand',$html);
    assert_not_contains('mbhc-by',$html); assert_not_contains('data-metisbot-open',$html); assert_same(array(),$GLOBALS['hcp_shortcodes_run']);
    assert_contains('How can we help?',$html); assert_contains('No articles yet.',$html);
    assert_same('en',MetisBot_AI_Help_Center::site_language(array('languageCode'=>'1x')));
    assert_same('de',MetisBot_AI_Help_Center::site_language(array('languageCode'=>'de-DE')));
    assert_same('Wie können wir helfen?',MetisBot_AI_Help_Center::text('hc_hero','de'));
    assert_same('How can we help?',MetisBot_AI_Help_Center::text('hc_hero','xx'));
    assert_same('hc_missing_key',MetisBot_AI_Help_Center::text('hc_missing_key','en'));
});

test_case('when the help center is unavailable visitors see nothing and admins see how to turn it on',function(){
    hcp_reset(); hcp_page(42); hcp_platform(array());
    $GLOBALS['wp_current_user_can']=false;
    assert_same('',MetisBot_AI_Help_Center::shortcode());
    $GLOBALS['wp_current_user_can']=true;
    assert_contains('The help center is not available yet.',MetisBot_AI_Help_Center::shortcode());
});

test_case('category, article and search sub-pages render crumbs, the kses body, related articles and the result count',function(){
    hcp_reset(); hcp_page(42);
    $site=hcp_site();
    hcp_platform(array(
        'categories/orders'=>array('site'=>$site,'category'=>array('slug'=>'orders','name'=>'سفارش‌ها','description'=>'همه چیز دربارهٔ سفارش'),'articles'=>array(array('slug'=>'track','title'=>'پیگیری','summary'=>'کد'))),
        'articles/track'=>array('site'=>$site,'article'=>array('slug'=>'track','title'=>'پیگیری مرسوله','summary'=>'کد رهگیری','categorySlug'=>'orders','categoryName'=>'سفارش‌ها','bodyHtml'=>'<h2>مرحله</h2><div class="hc-note">نکته</div>','updatedAtUtc'=>'2026-12-20T10:00:00Z','related'=>array(array('slug'=>'return','title'=>'مرجوعی')))),
        'search?q='.rawurlencode('ارسال')=>array('site'=>$site,'articles'=>array(),'popular'=>array(array('slug'=>'track','title'=>'پیگیری'))),
    ));
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'c',MetisBot_AI_Help_Center::QUERY_SLUG=>'orders');
    $html=MetisBot_AI_Help_Center::shortcode();
    assert_contains('<nav class="mbhc-crumbs"><a href="https://shop.example.test/?p=42/">مرکز راهنما</a>',$html);
    assert_contains('<h2 class="mbhc-title">سفارش‌ها</h2>',$html); assert_contains('mbhc-lede',$html); assert_contains('a/track/',$html);
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'a',MetisBot_AI_Help_Center::QUERY_SLUG=>'track');
    $html=MetisBot_AI_Help_Center::shortcode();
    assert_contains('<a href="https://shop.example.test/?p=42/c/orders/">سفارش‌ها</a>',$html);
    assert_contains('<div class="mbhc-prose"><h2>مرحله</h2><div class="hc-note">نکته</div></div>',$html);
    assert_contains('مقاله‌های مرتبط',$html); assert_contains('a/return/',$html);
    $GLOBALS['hcp_query_vars']=array(); $_GET=array(MetisBot_AI_Help_Center::SEARCH_PARAM=>'ارسال');
    $html=MetisBot_AI_Help_Center::shortcode();
    assert_contains('0 نتیجه برای «ارسال»',$html,'hc_results');
    assert_contains('مقاله‌ای پیدا نکردیم',$html); assert_contains('value="ارسال"',$html); assert_contains('پرخواننده‌ترین‌ها',$html);
    $_GET=array();
    assert_same('',MetisBot_AI_Help_Center::render_list(array()));
    assert_same('',MetisBot_AI_Help_Center::render_ask('fa',false));
    assert_contains('<span>آخر</span>',MetisBot_AI_Help_Center::render_crumbs(array(array('آخر',''))));
    assert_contains('mbhc-search',MetisBot_AI_Help_Center::render_search(array('articles'=>array(array('slug'=>'a','title'=>'A'))),'q','en',false));
    assert_contains('mbhc-cats',MetisBot_AI_Help_Center::render_home(hcp_home_data(),'fa',false));
    assert_contains('mbhc-title',MetisBot_AI_Help_Center::render_category(array('category'=>array('name'=>'X')),'en',false));
    assert_contains('mbhc-article',MetisBot_AI_Help_Center::render_article(array('article'=>array('title'=>'X')),'en',true));
});

test_case('SEO: the help page reads the platform once per request for the title, description, JSON-LD, canonical and noindex search',function(){
    hcp_reset(); hcp_page(42); $GLOBALS['hcp_is_page']=42;
    $site=hcp_site();
    hcp_platform(array(
        ''=>hcp_home_data(),
        'articles/track'=>array('site'=>$site,'article'=>array('slug'=>'track','title'=>'پیگیری </script><script>alert(1)</script>','summary'=>str_repeat('خ',200),'updatedAtUtc'=>'2026-12-20T10:00:00Z')),
        'categories/orders'=>array('site'=>$site,'category'=>array('slug'=>'orders','name'=>'سفارش‌ها','description'=>'توضیح')),
        'search?q=x'=>array('site'=>$site,'articles'=>array()),
    ));
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'a',MetisBot_AI_Help_Center::QUERY_SLUG=>'track');
    $parts=MetisBot_AI_Help_Center::document_title_parts(array('title'=>'Help','site'=>'Shop'));
    assert_same('پیگیری </script><script>alert(1)</script>',$parts['title'],'WordPress escapes the title parts itself');
    ob_start(); MetisBot_AI_Help_Center::print_head_tags(); $head=ob_get_clean();
    assert_contains('<meta name="description" content="'.str_repeat('خ',160).'" />',$head);
    assert_contains('<script type="application/ld+json">',$head); assert_contains('"@type":"Article"',$head); assert_contains('"dateModified":"2026-12-20T10:00:00Z"',$head);
    assert_not_contains('</script><script>',$head,'JSON_HEX_TAG keeps the title inside the JSON-LD');
    assert_same('https://shop.example.test/?p=42/a/track/',MetisBot_AI_Help_Center::canonical_url('https://shop.example.test/help/',get_post(42)));
    assert_same(1,count($GLOBALS['wp_remote_calls']),'one platform read for the whole page');
    assert_same('پیگیری </script><script>alert(1)</script>',MetisBot_AI_Help_Center::page_title(MetisBot_AI_Help_Center::current()));
    MetisBot_AI_Help_Center::reset_request_cache();
    $GLOBALS['hcp_query_vars']=array(MetisBot_AI_Help_Center::QUERY_VIEW=>'c',MetisBot_AI_Help_Center::QUERY_SLUG=>'orders');
    assert_same('https://shop.example.test/?p=42/c/orders/',MetisBot_AI_Help_Center::canonical_url('x'));
    assert_same('سفارش‌ها',MetisBot_AI_Help_Center::document_title_parts(array())['title']);
    MetisBot_AI_Help_Center::reset_request_cache(); $GLOBALS['hcp_query_vars']=array();
    assert_same('Shop help',MetisBot_AI_Help_Center::document_title_parts(array())['title']);
    assert_same('x',MetisBot_AI_Help_Center::canonical_url('x'),'home keeps the page canonical');
    ob_start(); MetisBot_AI_Help_Center::print_head_tags(); $head=ob_get_clean();
    assert_contains('content="Answers about orders."',$head); assert_not_contains('ld+json',$head);
    MetisBot_AI_Help_Center::reset_request_cache(); $_GET=array(MetisBot_AI_Help_Center::SEARCH_PARAM=>'x');
    ob_start(); MetisBot_AI_Help_Center::print_head_tags(); $head=ob_get_clean();
    assert_same('<meta name="robots" content="noindex, follow" />'."\n",$head);
    assert_same('',MetisBot_AI_Help_Center::page_title(MetisBot_AI_Help_Center::current()));
    $_GET=array();
});

test_case('SEO hooks do nothing outside the help page or when the platform has no data',function(){
    hcp_reset(); hcp_page(42); $GLOBALS['hcp_is_page']=7;
    assert_same(null,MetisBot_AI_Help_Center::current());
    assert_same(array('title'=>'Blog'),MetisBot_AI_Help_Center::document_title_parts(array('title'=>'Blog')));
    assert_same('u',MetisBot_AI_Help_Center::canonical_url('u'));
    ob_start(); MetisBot_AI_Help_Center::print_head_tags(); assert_same('',ob_get_clean());
    assert_same(array(),$GLOBALS['wp_remote_calls'],'other pages never call the platform');
    MetisBot_AI_Help_Center::reset_request_cache(); $GLOBALS['hcp_is_page']=42; hcp_platform(array());
    assert_same('missing',MetisBot_AI_Help_Center::current()['status']);
    assert_same(array('title'=>'Help'),MetisBot_AI_Help_Center::document_title_parts(array('title'=>'Help')));
});

test_case('the sitemap provider lists the help home, categories and articles on the store domain',function(){
    hcp_reset();
    assert_false(MetisBot_AI_Help_Center::register_sitemap_provider(),'no page, no provider');
    assert_same(array(),MetisBot_AI_Help_Center::sitemap_entries());
    hcp_page(42);
    hcp_platform(array('sitemap'=>array('entries'=>array(array('path'=>'','updatedAtUtc'=>'2026-12-21T08:00:00Z'),array('path'=>'c/orders'),array('path'=>'a/track','updatedAtUtc'=>'2026-12-20T10:00:00Z'),array('path'=>'x/evil'),'junk'))));
    assert_true(MetisBot_AI_Help_Center::register_sitemap_provider());
    $provider=$GLOBALS['hcp_sitemaps']['metisbothelp'];
    assert_true($provider instanceof MetisBot_AI_Help_Sitemap_Provider);
    assert_same(1,$provider->get_max_num_pages());
    $list=$provider->get_url_list(1);
    assert_same(array(
        array('loc'=>'https://shop.example.test/?p=42/','lastmod'=>'2026-12-21T08:00:00Z'),
        array('loc'=>'https://shop.example.test/?p=42/c/orders/'),
        array('loc'=>'https://shop.example.test/?p=42/a/track/','lastmod'=>'2026-12-20T10:00:00Z'),
    ),$list);
    assert_same(array(),$provider->get_url_list(2));
    assert_same($list,MetisBot_AI_Help_Center::sitemap_entries());
});

test_case('helpers: rows, field, limit and clean_slug never trust platform types',function(){
    assert_same(array(array('a'=>1)),MetisBot_AI_Help_Center::rows(array('x'=>array(array('a'=>1),'s',3)),'x'));
    assert_same(array(),MetisBot_AI_Help_Center::rows(array('x'=>'s'),'x'));
    assert_same(array(),MetisBot_AI_Help_Center::rows(null,'x'));
    assert_same('v',MetisBot_AI_Help_Center::field(array('k'=>' v '),'k'));
    assert_same('',MetisBot_AI_Help_Center::field(array('k'=>array('v')),'k'));
    assert_same('خخ',MetisBot_AI_Help_Center::limit('خخخ',2));
    assert_same('',MetisBot_AI_Help_Center::limit(array(),2));
    assert_same('abc-1x',MetisBot_AI_Help_Center::clean_slug('abc-1/../?x'),'only letters, digits and dashes survive');
    assert_same(120,mb_strlen(MetisBot_AI_Help_Center::clean_slug(str_repeat('ب',200)),'UTF-8'));
});

test_case('admin: the widget tab shows the Help center card and create_help_page makes the page once',function(){
    $c=hcp_reset(); $GLOBALS['wp_admin_language']='en_US';
    $o=invoke_private($c,'get_options');
    ob_start(); invoke_private($c,'render_help_center_card',array($o)); $card=ob_get_clean();
    assert_contains('data-metisbot-help-card',$card); assert_contains('value="create_help_page"',$card); assert_contains('Create help page',$card); assert_contains('[metisbot_help]',$card);
    ob_start(); invoke_private($c,'render_widget_tab',array($o)); $tab=ob_get_clean();
    assert_contains('data-metisbot-help-card',$tab,'card on the widget tab');
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>'create_help_page','metisbot_ai_tab'=>'widget','metisbot_ai'=>array());
    $GLOBALS['wp_throw_on_redirect']=true;
    try {$c->handle_admin_actions(); fail_test('Expected redirect');}
    catch(RuntimeException $e){ assert_contains('help_page_created=1',$e->getMessage()); assert_contains('tab=widget',$e->getMessage()); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
    $id=MetisBot_AI_Help_Center::page_id(); assert_true($id>0);
    assert_same('Help center',get_post($id)->post_title);
    ob_start(); invoke_private($c,'render_help_center_card',array($o)); $card=ob_get_clean();
    assert_contains('Page ready',$card); assert_contains(MetisBot_AI_Help_Center::page_url(),$card); assert_not_contains('value="create_help_page"',$card);
    assert_same(invoke_private($c,'get_options'),$c->help_center_options());
});

test_case('admin: the card asks for a connection first and reports a failed page creation',function(){
    $c=hcp_reset(); $GLOBALS['wp_admin_language']='en_US';
    metisbot_test_options(array('api_key'=>''));
    $o=invoke_private($c,'get_options');
    ob_start(); invoke_private($c,'render_help_center_card',array($o)); $card=ob_get_clean();
    assert_contains('Connect this site to MetisBot first.',$card); assert_not_contains('value="create_help_page"',$card);
    $GLOBALS['hcp_insert_result']=0;
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=array('metisbot_ai_nonce'=>wp_create_nonce('metisbot_ai_admin_action'),'metisbot_ai_action'=>'create_help_page','metisbot_ai_tab'=>'widget','metisbot_ai'=>array());
    $GLOBALS['wp_throw_on_redirect']=true;
    try {$c->handle_admin_actions(); fail_test('Expected redirect');}
    catch(RuntimeException $e){ assert_contains('help_page_failed=1',$e->getMessage()); }
    finally { $GLOBALS['wp_throw_on_redirect']=false; $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; }
    $_GET=array('help_page_failed'=>'1');
    ob_start(); invoke_private($c,'render_help_center_card',array($o)); $card=ob_get_clean(); $_GET=array();
    assert_contains('mb-inline-notice danger',$card);
});

test_case('every visitor and admin help center text (ui_strings_v240 plus the six packs) exists in all eight languages with the same placeholders',function(){
    assert_same(array('en','fa'),array_keys(invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v240')));
    $catalog=MetisBot_AI_Admin_Localization::catalog();
    $keys=array('help_center_page_title','help_center_heading','help_center_desc','help_center_page_ready','help_center_page_missing','help_center_created','help_center_create_failed','help_center_create','help_center_needs_connection','help_center_shortcode','hc_unavailable_admin','hc_made_with','hc_hero','hc_topics','hc_articles_count','hc_popular','hc_no_articles','hc_title','hc_related','hc_search','hc_results','hc_none','hc_none_detail','hc_search_placeholder','hc_ask_title','hc_ask_detail','hc_ask_bot');
    foreach(array('en','fa','ar','de','fr','es','nl','tr') as $lang){
        foreach($keys as $k){
            assert_true(isset($catalog[$lang][$k]) && trim($catalog[$lang][$k])!=='',$lang.' '.$k);
            preg_match_all('/%(?:\d\$)?s/',$catalog['en'][$k],$a); preg_match_all('/%(?:\d\$)?s/',$catalog[$lang][$k],$b);
            $x=$a[0]; $y=$b[0]; sort($x); sort($y); assert_same($x,$y,$lang.' '.$k.' placeholders');
        }
    }
});

test_case('help-center.css is scoped under .mbhc and the sitemap provider file loads only through register_sitemap_provider',function(){
    $root=dirname(__DIR__,2);
    $css=file_get_contents($root.'/assets/help-center.css');
    foreach(preg_split('/\}/',$css) as $rule){ $sel=trim(preg_replace('#/\*.*?\*/#s','',explode('{',$rule)[0])); if($sel===''||strpos($sel,'@media')===0)continue; foreach(explode(',',$sel) as $s){ $s=trim($s); if($s==='')continue; assert_true(strpos($s,'.mbhc')===0,'unscoped selector '.$s); } }
    $src=file_get_contents($root.'/includes/class-metisbot-ai-help-sitemap.php');
    assert_contains("if (!defined('ABSPATH'))",$src);
    assert_contains("require_once __DIR__ . '/class-metisbot-ai-help-sitemap.php'",file_get_contents($root.'/includes/class-metisbot-ai-help-center.php'));
    assert_contains("require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-help-center.php'",file_get_contents($root.'/metisbot-ai.php'));
});

exit(run_registered_tests());
