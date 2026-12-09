<?php
// Launch E2E fixes (9 Dec 2026): metisbot-ai#16 (the automatic health report could not be scheduled on stores with
// Action Scheduler, the plan leases ran out about 30 minutes after setup and all sync stopped silently) and #17
// (product text kept the inner text of <script>/<style>).
require_once __DIR__.'/../harness/load-plugin.php';
require_once __DIR__.'/../harness/framework.php';

const HLP_HEALTH_URL='https://metisbot.ir/api/integrations/wordpress/health';
function hlp_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0','remote_health_url'=>HLP_HEALTH_URL),$over));}
function hlp_c(){return metisbot_test_connector();}
function hlp_opts(){return invoke_private(hlp_c(),'get_options');}
function hlp_ago($seconds){return gmdate('c',time()-$seconds);}
function hlp_leases($expires){return array('capabilities'=>array('expires_at_gmt'=>$expires),'remote_policy'=>array('expires_at_gmt'=>$expires));}
function hlp_health_calls(){return array_values(array_filter($GLOBALS['wp_remote_calls'],fn($r)=>strpos((string)$r['url'],'/api/integrations/wordpress/health')!==false));}
function hlp_queue_events(){return array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']===MetisBot_AI_Connector::QUEUE_HOOK));}
function hlp_product($id,$data=array()){metisbot_test_wp_post($id,'product','publish',$data['name']??('Product '.$id));$p=new WC_Product($id,$data);$GLOBALS['wc_products'][$id]=$p;return $p;}
function hlp_without_slugs($v){if(!is_array($v))return $v;$out=array();foreach($v as $k=>$x){if(in_array($k,array('slug','option_slug','option_slugs'),true))continue;$out[$k]=hlp_without_slugs($x);}return $out;}
function hlp_seed_job($id){
    $payload=json_encode(array('event'=>'wordpress.content.updated','cursor'=>$id,'content'=>array('id'=>$id,'title'=>'T'.$id)));
    $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>'wordpress_content:'.$id,'event_name'=>'wordpress.content.updated','object_type'=>'wordpress_content','object_id'=>$id,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-5),'payload'=>$payload));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'wordpress_content:'.$id,'last_cursor'=>$id,'status'=>'queued'));
}
function hlp_backend_health_body(){return wp_json_encode(array(
    'capabilities'=>array('wordPressContentEnabled'=>true,'wooCommerceBasicEnabled'=>true,'wooCommerceProEnabled'=>true,'wooCommerceOrderTrackingEnabled'=>true,'refreshAfterSeconds'=>300),
    'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'wordPressTaxonomiesEnabled'=>true,'wooCommerceProductsEnabled'=>true,'productCreatedEnabled'=>true,'productUpdatedEnabled'=>true,'productDeletedEnabled'=>true,'priceChangedEnabled'=>true,'stockChangedEnabled'=>true,'productUrlChangedEnabled'=>true,'variationChangedEnabled'=>true,'wooCommerceTaxonomyChangedEnabled'=>true,'relatedChangedEnabled'=>true,'refreshAfterSeconds'=>300,'version'=>1),
));}

// ---- #16 (a): the report is built when it is sent, never carried in job arguments ----

test_case('#16 the automatic health report is built and sent from the cron event even when its logs are far over the Action Scheduler argument limit',function(){
    hlp_reset(array('queue_enabled'=>'1'));
    $logs=array();for($i=0;$i<40;$i++)$logs[]=array('time_gmt'=>gmdate('c'),'level'=>'error','message'=>'Outbound HTTP job scheduling failed.','context'=>array('target'=>'health','pad'=>str_repeat('x',400)));
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY,$logs);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    hlp_c()->send_periodic_health_report();
    assert_count(0,hlp_queue_events(),'no queued job carries the report');
    $calls=hlp_health_calls();assert_count(1,$calls);
    $body=(string)$calls[0]['args']['body'];assert_true(strlen($body)>8000,'the report itself is large: '.strlen($body));
    $payload=json_decode($body,true);assert_same('wordpress.connector.health',$payload['event']);assert_true(is_array($payload['health']['checks']));assert_count(20,$payload['recent_logs']);
    $o=hlp_opts();assert_true($o['last_automatic_health_report_gmt']!=='');assert_same($o['last_health_report_gmt'],$o['last_automatic_health_report_gmt']);
    assert_not_null(wp_get_scheduled_event(MetisBot_AI_Connector::HEALTH_REPORT_HOOK),'the next report stays scheduled');
});

test_case('#16 a failed automatic report records nothing and the next cron event sends a fresh one',function(){
    hlp_reset();
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'{}');
    hlp_c()->send_periodic_health_report();
    $o=hlp_opts();assert_same('',$o['last_automatic_health_report_gmt']);assert_same('',$o['last_health_report_gmt']);assert_same(0,MetisBot_AI_Connector::platform_accepted_at());
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    hlp_c()->send_periodic_health_report();
    assert_count(2,hlp_health_calls());assert_true(hlp_opts()['last_automatic_health_report_gmt']!=='');
});

test_case('#16 the manual health probe updates the last report time but not the automatic one',function(){
    hlp_reset();$GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    invoke_private(hlp_c(),'run_health_check',array(true));
    $o=hlp_opts();assert_true($o['last_health_report_gmt']!=='');assert_same('',$o['last_automatic_health_report_gmt']);
    assert_true(MetisBot_AI_Connector::platform_accepted_at()>0);
    assert_true(invoke_private(hlp_c(),'record_health_report_delivered',array(true)));assert_true(hlp_opts()['last_automatic_health_report_gmt']!=='');
});

test_case('#16 build_health_report_payload has the canonical report shape',function(){
    hlp_reset();$p=invoke_private(hlp_c(),'build_health_report_payload',array());
    foreach(array('event','sent_at_gmt','site_url','health','environment','recent_logs') as $k)assert_array_has_key($k,$p,$k);
    assert_array_has_key('last_automatic_health_report_gmt',$p['health']);
});

function hlp_as_zero_child(){
    $root=dirname(__DIR__,2);$tmp=tempnam(sys_get_temp_dir(),'metisbot-as-zero-').'.php';
    $wp=file_get_contents($root.'/tests/harness/wp-harness.php');
    $wp=preg_replace('/function as_next_scheduled_action\([^\n]+\n?/','',$wp);
    $wp=preg_replace('/^<\?php\s*/','',$wp);
    $code="<?php\n".$wp."\n";
    // Action Scheduler as on the live store: it refuses the job (args over its limit) and returns 0.
    $code.="\$GLOBALS['as_attempts']=0; function as_next_scheduled_action(\$h,\$a=array(),\$g=''){return false;} function as_schedule_single_action(\$t,\$h,\$a=array(),\$g=''){\$GLOBALS['as_attempts']++;return 0;}\n";
    $code.="require_once ".var_export($root.'/tests/harness/wc-harness.php',true).";\n";
    $code.="require_once ".var_export($root.'/tests/harness/db-harness.php',true).";\n";
    $code.="if(!class_exists('WooCommerce')){class WooCommerce{}}\n";
    $code.="if(!class_exists('WP_Post')){class WP_Post{public \$ID=0,\$post_type='',\$post_status='',\$post_title='',\$post_content='',\$post_excerpt='',\$post_name='',\$post_parent=0,\$menu_order=0,\$post_modified_gmt='';public function __construct(\$a=array()){foreach(\$a as \$k=>\$v)\$this->\$k=\$v;}}}\n";
    $code.="if(!class_exists('WP_Term')){class WP_Term{public \$term_id=0,\$taxonomy='',\$name='',\$slug='',\$description='',\$parent=0,\$count=0;public function __construct(\$a=array()){foreach(\$a as \$k=>\$v)\$this->\$k=\$v;}}}\n";
    $code.="if(!defined('WC_VERSION'))define('WC_VERSION','10.9.3'); function sanitize_title(\$v){return sanitize_key(str_replace(' ','-',(string)\$v));} function mysql2date(\$f,\$d,\$t=true){\$ts=strtotime(\$d.' UTC');return \$ts?gmdate(\$f,\$ts):'';} function wp_is_post_revision(\$id){return false;} function wp_is_post_autosave(\$id){return false;} function get_object_taxonomies(\$type,\$output='names'){return array();}\n";
    $code.="require_once ".var_export($root.'/metisbot-ai.php',true)."; \$c=MetisBot_AI_Connector::instance(); \$m=new ReflectionMethod(\$c,'schedule_single_action');\$m->setAccessible(true); \$ok=\$m->invoke(\$c,'metisbot_as_zero',array(array('target'=>'remote_log','big'=>str_repeat('y',9000))),0); echo json_encode(array('ok'=>\$ok,'as_attempts'=>\$GLOBALS['as_attempts'],'events'=>array_values(array_filter(\$GLOBALS['wp_schedules'],function(\$e){return \$e['hook']==='metisbot_as_zero';}))));\n";
    file_put_contents($tmp,$code);return $tmp;
}

test_case('#16 a job Action Scheduler refuses (returns 0) is handed to WP-Cron instead of being lost',function(){
    $tmp=hlp_as_zero_child();$out=array();$rc=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp).' 2>&1',$out,$rc);@unlink($tmp);
    assert_same(0,$rc,implode("\n",$out));$d=json_decode(implode("\n",$out),true);assert_true(is_array($d),implode("\n",$out));
    assert_true($d['ok']);assert_same(1,$d['as_attempts']);assert_count(1,$d['events']);assert_false($d['events'][0]['schedule']);
});

// ---- #16 (b): leases are renewed by accepted deliveries and a stale lease does not fail closed ----

test_case('#16 lease_state: fresh, stale within the grace period, expired past it, invalid when never issued',function(){
    hlp_reset();
    assert_same('fresh',MetisBot_AI_Connector::lease_state(array('expires_at_gmt'=>gmdate('c',time()+60))));
    assert_same('stale',MetisBot_AI_Connector::lease_state(array('expires_at_gmt'=>hlp_ago(1800))));
    assert_same('stale',MetisBot_AI_Connector::lease_state(array('expires_at_gmt'=>hlp_ago(MetisBot_AI_Connector::LEASE_STALE_GRACE_SECONDS-60))));
    assert_same('expired',MetisBot_AI_Connector::lease_state(array('expires_at_gmt'=>hlp_ago(MetisBot_AI_Connector::LEASE_STALE_GRACE_SECONDS+60))));
    foreach(array('',null,array('x'),'not-a-date') as $bad)assert_same('invalid',MetisBot_AI_Connector::lease_state(array('expires_at_gmt'=>$bad)),var_export($bad,true));
    assert_same('invalid',MetisBot_AI_Connector::lease_state('x'));
    assert_same(strtotime('2026-12-09 12:00:00 UTC'),invoke_private_static('MetisBot_AI_Connector','parse_lease_expiry',array('2026-12-09T12:00:00Z')));assert_false(invoke_private_static('MetisBot_AI_Connector','parse_lease_expiry',array("2026-12-09T12:00:00Z x")));
    assert_true(MetisBot_AI_Connector::lease_usable('fresh'));assert_true(MetisBot_AI_Connector::lease_usable('stale'));
    assert_false(MetisBot_AI_Connector::lease_usable('expired'));assert_false(MetisBot_AI_Connector::lease_usable('invalid'));
    assert_same(1800,MetisBot_AI_Connector::lease_seconds_for_refresh(300));assert_same(900,MetisBot_AI_Connector::lease_seconds_for_refresh(1));assert_same(21600,MetisBot_AI_Connector::lease_seconds_for_refresh(99999));
});

test_case('#16 the live failure: 30 minutes after setup the stale lease keeps every grant in the connector and the store',function(){
    $o=hlp_reset(hlp_leases(hlp_ago(1800)));$c=hlp_c();
    assert_true(invoke_private($c,'capability_lease_expired',array($o)));assert_true(invoke_private($c,'remote_policy_lease_expired',array($o)));
    foreach(array('wordpress_content','woocommerce_basic','woocommerce_pro','woocommerce_order_tracking') as $k){assert_true(invoke_private($c,'capability_enabled',array($k,$o)),$k);assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','capability_enabled',array($o,$k)),'store '.$k);}
    assert_true(invoke_private($c,'remote_policy_enabled',array('price_changed_enabled',$o)));assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($o,'price_changed_enabled')));
    assert_true(invoke_private($c,'effective_woocommerce_enabled',array($o)));assert_true(invoke_private($c,'effective_wordpress_content_enabled',array($o)));
    $gate=invoke_private($c,'get_feature_gate_state',array('price_changed',$o));assert_true($gate['active']);assert_true($gate['plan']);assert_true($gate['panel']);
    $o=hlp_reset(hlp_leases(hlp_ago(MetisBot_AI_Connector::LEASE_STALE_GRACE_SECONDS+60)));
    $gate=invoke_private($c,'get_feature_gate_state',array('price_changed',$o));assert_false($gate['active']);
    $cat=MetisBot_AI_Admin_Localization::catalog();assert_same(invoke_private($c,'t',array('reason_lease_expired')),$gate['reason']);assert_true(isset($cat['en']['reason_lease_expired']));
    assert_true(invoke_private($c,'plan_lease_unusable',array($o)));assert_false(invoke_private($c,'plan_lease_unusable',array(hlp_reset())));
});

test_case('#16 an accepted webhook delivery renews the leases; a platform drop does not',function(){
    hlp_reset(hlp_leases(hlp_ago(1800)));hlp_seed_job(1);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $r=MetisBot_AI_Webhook_Store::run_worker('test');assert_same(1,$r['sent']);
    assert_true(MetisBot_AI_Connector::platform_accepted_at()>=time()-5);
    $o=hlp_opts();assert_same('fresh',MetisBot_AI_Connector::lease_state($o['capabilities']));assert_false(invoke_private(hlp_c(),'capability_lease_expired',array($o)));assert_false(invoke_private(hlp_c(),'remote_policy_lease_expired',array($o)));
    hlp_reset(hlp_leases(hlp_ago(1800)));hlp_seed_job(2);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(403,'{"error":"feature_not_in_plan","action":"drop"}');
    MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same(0,MetisBot_AI_Connector::platform_accepted_at());assert_same('stale',MetisBot_AI_Connector::lease_state(hlp_opts()['capabilities']));
});

test_case('#16 record_platform_accepted writes at most once a minute',function(){
    hlp_reset();
    assert_true(MetisBot_AI_Connector::record_platform_accepted());$first=MetisBot_AI_Connector::platform_accepted_at();assert_true($first>0);
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_ACCEPTED_KEY,time()-30);
    assert_true(MetisBot_AI_Connector::record_platform_accepted());assert_same(time()-30,MetisBot_AI_Connector::platform_accepted_at());
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_ACCEPTED_KEY,time()-120);
    assert_true(MetisBot_AI_Connector::record_platform_accepted());assert_true(MetisBot_AI_Connector::platform_accepted_at()>=time()-2);
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_ACCEPTED_KEY,'junk');assert_same(0,MetisBot_AI_Connector::platform_accepted_at());
});

test_case('#16 acceptance never revives a lease that was never issued or a grant the platform withdrew',function(){
    $o=hlp_reset(array('capabilities'=>array('woocommerce_basic'=>false,'expires_at_gmt'=>''),'remote_policy'=>array('expires_at_gmt'=>'')));
    MetisBot_AI_Connector::record_platform_accepted();
    assert_false(invoke_private(hlp_c(),'capability_enabled',array('woocommerce_basic',$o)));assert_false(invoke_private(hlp_c(),'capability_enabled',array('wordpress_content',$o)));
    assert_same('invalid',MetisBot_AI_Connector::lease_state($o['capabilities']));
});

test_case('#16 a health answer persists the new leases and renews through the acceptance evidence too',function(){
    hlp_reset(hlp_leases(hlp_ago(1800)));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,hlp_backend_health_body());
    hlp_c()->send_periodic_health_report();
    $o=hlp_opts();assert_true(strtotime($o['capabilities']['expires_at_gmt'])>time());assert_true(strtotime($o['remote_policy']['expires_at_gmt'])>time());
    assert_true(MetisBot_AI_Connector::platform_accepted_at()>0);
});

// ---- #16 (c): changes made while the lease is out of date are queued, not dropped ----

test_case('#16 a product price change made while the lease is stale is queued (the live product 518 case)',function(){
    hlp_reset(hlp_leases(hlp_ago(1800)));hlp_product(518,array('price'=>'990'));
    hlp_c()->schedule_product_updated_webhook(518);
    $q=$GLOBALS['wpdb']->queue;assert_count(1,$q);assert_same(518,(int)$q[0]['object_id']);
});

test_case('#16 a post change made while the lease is stale is queued',function(){
    hlp_reset(hlp_leases(hlp_ago(1800)));$post=metisbot_test_wp_post(77,'post','publish','Stale lease post','<p>Body</p>');
    $payload=invoke_private(hlp_c(),'map_wordpress_content_for_ai',array($post));
    assert_true(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',77,'test',$payload));
});

test_case('#16 coming back from an expired lease starts a full synchronization, from an accepted delivery or a health answer',function(){
    hlp_reset(hlp_leases(hlp_ago(MetisBot_AI_Connector::LEASE_STALE_GRACE_SECONDS+3600)));
    assert_false((bool)MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,false));
    MetisBot_AI_Connector::record_platform_accepted();
    $state=MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array());assert_true(is_array($state)&&!empty($state['started_at_gmt']),'initial sync started');
    hlp_reset(hlp_leases(hlp_ago(MetisBot_AI_Connector::LEASE_STALE_GRACE_SECONDS+3600)));
    assert_true(invoke_private(hlp_c(),'store_platform_status_from_response',array(metisbot_test_http_response(200,hlp_backend_health_body()))));
    $state=MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,array());assert_true(is_array($state)&&!empty($state['started_at_gmt']),'initial sync started after health');
    hlp_reset();
    assert_true(invoke_private(hlp_c(),'store_platform_status_from_response',array(metisbot_test_http_response(200,hlp_backend_health_body()))));
    assert_false((bool)MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,false),'a routine lease refresh starts nothing');
    assert_false(invoke_private(hlp_c(),'start_initial_sync_if_sync_enabled',array(hlp_reset(array('webhook_enabled'=>'0')))));
});

// ---- #16 (d): Diagnostics reports automatic health reports from evidence ----

function hlp_check($o){$label=invoke_private(hlp_c(),'t',array('health_report_status'));foreach(invoke_private(hlp_c(),'run_health_check',array(false))['checks'] as $check){if($check['label']===$label)return $check;}return null;}

test_case('#16 Diagnostics: a scheduler alone is not a pass; only a recent automatic report is',function(){
    $c=hlp_c();
    $o=hlp_reset();$chk=hlp_check($o);assert_not_null($chk);assert_same('warn',$chk['status']);assert_same(invoke_private($c,'t',array('health_auto_report_never')),$chk['message']);
    $o=hlp_reset(array('last_automatic_health_report_gmt'=>hlp_ago(300)));$chk=hlp_check($o);assert_same('pass',$chk['status']);assert_same(invoke_private($c,'t',array('health_auto_report_recent',array(5))),$chk['message']);
    $o=hlp_reset(array('last_automatic_health_report_gmt'=>hlp_ago(1800)));$chk=hlp_check($o);assert_same('warn',$chk['status'],'late but the leases are fresh');assert_same(invoke_private($c,'t',array('health_auto_report_late',array(30))),$chk['message']);
    $o=hlp_reset(array_replace_recursive(hlp_leases(hlp_ago(1800)),array('last_automatic_health_report_gmt'=>hlp_ago(7200),'last_health_report_gmt'=>hlp_ago(60))));$chk=hlp_check($o);assert_same('fail',$chk['status'],'late and nothing keeps the leases fresh, whatever the manual report did');
    $o=hlp_reset(array('remote_health_url'=>'','integration_token'=>''));$chk=invoke_private($c,'automatic_health_report_check',array($o,''));assert_same('warn',$chk['status']);assert_same('Health report endpoint is not available until site pairing is completed.',$chk['message']);
    $o=hlp_reset(array('last_automatic_health_report_gmt'=>array('bad')));$chk=invoke_private($c,'automatic_health_report_check',array($o,HLP_HEALTH_URL));assert_same('warn',$chk['status']);
});

test_case('#16 the diagnostics strings exist in all eight admin languages with the same placeholder',function(){
    $cat=MetisBot_AI_Admin_Localization::catalog();
    foreach(MetisBot_AI_Admin_Localization::LANGUAGES as $lang){
        foreach(array('health_auto_report_recent'=>1,'health_auto_report_late'=>1,'health_auto_report_never'=>0) as $key=>$placeholders){
            assert_true(isset($cat[$lang][$key])&&$cat[$lang][$key]!=='',"$lang $key");assert_same($placeholders,substr_count($cat[$lang][$key],'%d'),"$lang $key placeholder");
            if($lang!=='en'){assert_true($cat[$lang][$key]!==$cat['en'][$key],"$lang $key translated");}
        }
        if($lang==='fa'){foreach(array('health_auto_report_recent','health_auto_report_late','health_auto_report_never') as $key)assert_same(0,preg_match('/[A-Za-z]{3,}/',$cat['fa'][$key]),"fa $key has no Latin words (humanize_health_message would replace it)");}
    }
});

// ---- #17: product text never carries script/style code ----

test_case('#17 the live product 516: short description and description lose script/style/noscript code and keep their text',function(){
    hlp_reset();
    $p=hlp_product(516,array(
        'name'=>'[E2E] <b>تگ</b> در نام & "نقل‌قول" \'تک\'',
        'short_description'=>'<script>alert(3)</script> خلاصه با اسکریپت<style>.x{color:red}</style>',
        'description'=>'<p>متن کامل</p><noscript>Enable JS</noscript><script type="text/javascript">var leak=1;</script><!-- note -->[embed]https://www.youtube.com/watch?v=q[/embed]<template>tpl</template>',
    ));
    $m=invoke_private(hlp_c(),'map_product_for_ai',array($p));
    foreach(array('alert(3)','<script','color:red') as $gone)assert_not_contains($gone,$m['short_description'],$gone);
    assert_contains('خلاصه با اسکریپت',$m['short_description']);
    foreach(array('Enable JS','leak','note','youtube','tpl') as $gone)assert_not_contains($gone,$m['description'],$gone);
    assert_contains('متن کامل',$m['description']);
    assert_same('[E2E] تگ در نام & "نقل‌قول" \'تک\'',$m['name'],'#19: names are plain text; quotes, ampersand and the Persian zero-width non-joiner stay');
});

test_case('#17 every other product text field drops script/style code: name, parent, attributes, terms, images, variations, grouped children, button, order items, term descriptions',function(){
    hlp_reset();$s='<script>alert(9)</script>';
    $parent=hlp_product(600,array('name'=>'Parent'.$s,'type'=>'variable','children'=>array(601),'image_id'=>70,'attributes'=>array(new WC_Product_Attribute(0,'Size'.$s,array('L'.$s,'XL'),false,true))));
    $v=new WC_Product_Variation(601,array('parent_id'=>600,'name'=>'Variation'.$s,'variation_attributes'=>array('attribute_size'=>'L'.$s),'image_id'=>71));$GLOBALS['wc_products'][601]=$v;metisbot_test_wp_post(601,'product_variation');
    $GLOBALS['wp_post_meta'][70]['_wp_attachment_image_alt']='Hero'.$s;$GLOBALS['wp_post_meta'][71]['_wp_attachment_image_alt']='Var'.$s;
    $cat=metisbot_test_wp_term(130,'product_cat','Cat'.$s);$tag=metisbot_test_wp_term(131,'product_tag','Tag<style>b{}</style>');$GLOBALS['wp_object_terms'][600]['product_cat']=array($cat);$GLOBALS['wp_object_terms'][600]['product_tag']=array($tag);
    $m=invoke_private(hlp_c(),'map_product_for_ai',array($parent));
    $vm=invoke_private(hlp_c(),'map_product_for_ai',array($v));
    $grouped=hlp_product(602,array('type'=>'grouped','children'=>array(603)));hlp_product(603,array('name'=>'Child'.$s));
    $gm=invoke_private(hlp_c(),'map_product_for_ai',array($grouped));
    $external=hlp_product(604,array('type'=>'external','product_url'=>'https://partner.example/p','button_text'=>'Buy'.$s));
    $em=invoke_private(hlp_c(),'map_product_for_ai',array($external));
    $order=new WC_Order(5,array('items'=>array(new WC_Order_Item_Product('Item'.$s,1,100))));
    $om=invoke_private(hlp_c(),'map_order_for_ai',array($order));
    $term=metisbot_test_wp_term(140,'product_cat','Shoes');$term->description='Nice'.$s.'<style>.c{}</style>';
    $tm=invoke_private(hlp_c(),'map_taxonomy_term_for_ai',array($term,'product_cat'));
    // Slugs are WooCommerce's own stored values (add-to-cart needs them byte for byte), not text: only they may keep it.
    $all=wp_json_encode(hlp_without_slugs(array($m,$vm,$gm,$em,$om,$tm)),JSON_UNESCAPED_UNICODE);
    assert_not_contains('alert(9)',$all);assert_not_contains('b{}',$all);assert_not_contains('.c{}',$all);
    assert_same('Parent',$m['name']);assert_same('Size',$m['attributes'][0]['name']);assert_same(array('L','XL'),$m['attributes'][0]['options']);
    assert_same(array('L'.$s,'XL'),$m['attributes'][0]['option_slugs'],'store values stay exactly what WooCommerce accepts');
    assert_same('Cat',$m['categories'][0]['name']);assert_same('Tag',$m['tags'][0]['name']);
    assert_same('Parent',$vm['parent_name']);assert_same('L',$vm['attributes'][0]['options'][0]);assert_same('L',$m['variations'][0]['attributes'][0]['option']);
    assert_same('Child',$gm['grouped_children'][0]['name']);assert_same('Buy',$em['button_text']);assert_same('Item',$om['items'][0]['name']);assert_same('Nice',trim(wp_strip_all_tags($tm['description'])));
});

test_case('#17 #19 plain_text_for_ai leaves plain text alone, strips other tags and rejects non-scalars',function(){
    foreach(array('Plain name','a < b and c > d','۱۲۳ تومان','') as $v)assert_same($v,MetisBot_AI_Connector::plain_text_for_ai($v));
    assert_same('Bold name',MetisBot_AI_Connector::plain_text_for_ai('<b>Bold</b> name'));
    assert_same('Shoe',MetisBot_AI_Connector::plain_text_for_ai('Shoe <script>x()</script>'));
    assert_same('A B',MetisBot_AI_Connector::plain_text_for_ai('A <style>p{}</style> B'));
    assert_same('12',MetisBot_AI_Connector::plain_text_for_ai(12));
    assert_same('',MetisBot_AI_Connector::plain_text_for_ai(array('x')));assert_same('',MetisBot_AI_Connector::plain_text_for_ai(null));
});

exit(run_registered_tests());
