<?php
require_once __DIR__.'/../harness/load-plugin.php';

function phreset($overrides=array()) { metisbot_test_reset_all(); return metisbot_test_options($overrides); }
function invoke_private_static_ref($class,$method,&$args) { $r=new ReflectionMethod($class,$method); $r->setAccessible(true); return $r->invokeArgs(null,$args); }

// Connector presentation helper.
test_case('private Persian admin time formats Tehran Jalali timestamp with Persian digits', function () {
    phreset(array('ui_language'=>'fa'));
    $c=metisbot_test_connector();
    $value=invoke_private($c,'format_persian_admin_time',array(strtotime('2026-08-25 12:00:00 UTC')));
    assert_matches('/^[۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2} [۰-۹]{2}:[۰-۹]{2}$/u',$value);
    assert_contains('۱۴۰۵/۰۶/۰۳',$value);
});

// Localization internal catalogs.
test_case('private localization catalogs are non-empty and layered for all supported languages', function () {
    $base=invoke_private_static('MetisBot_AI_Admin_Localization','base_strings');
    $v180=invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v180');
    $v190=invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v190');
    $v193=invoke_private_static('MetisBot_AI_Admin_Localization','ui_strings_v193');
    foreach (array($base,$v180,$v193) as $catalog) {
        foreach (array('en','fa','fr') as $lang) { assert_true(isset($catalog[$lang]) && is_array($catalog[$lang])); }
    }
    foreach (array('en','fa') as $lang) { assert_true(isset($v190[$lang]) && is_array($v190[$lang])); }
    assert_false(isset($v190['fr']), 'v1.9.0 override intentionally has no French delta');
    assert_true(count($base['fa']) > 50);
    assert_true(count($v193['fa']) > 0);
    $merged=MetisBot_AI_Admin_Localization::catalog();
    foreach ($v193['fa'] as $k=>$v) { assert_same($v,$merged['fa'][$k],'latest localization override must win for '.$k); }
});

// Lock naming.
test_case('private lock option key is namespaced and sanitized', function () {
    phreset();
    assert_same('workername',invoke_private_static('MetisBot_AI_Lock','option_key',array('Worker Name!!')));
    assert_same('',invoke_private_static('MetisBot_AI_Lock','option_key',array('***')));
    assert_same('',invoke_private_static('MetisBot_AI_Lock','option_key',array(array('worker'))));
});

// Webhook Store scheduling internals.
test_case('private store ensure single event converts recurring event and clamps minimum delay', function () {
    phreset();
    $now=time();
    wp_schedule_event($now+10,'hourly','store_private_hook');
    invoke_private_static('MetisBot_AI_Webhook_Store','ensure_single_event',array('store_private_hook',1));
    $event=wp_get_scheduled_event('store_private_hook');
    assert_not_null($event);
    assert_true(empty($event->schedule));
    assert_true($event->timestamp >= $now+29);
    $before=count($GLOBALS['wp_schedules']);
    invoke_private_static('MetisBot_AI_Webhook_Store','ensure_single_event',array('store_private_hook',300));
    assert_same($before,count($GLOBALS['wp_schedules']),'existing one-shot event must be deduped');
});

test_case('private signed webhook creates HMAC headers and succeeds only through canonical platform transport', function () {
    phreset(array('webhook_http_timeout_seconds'=>9));
    $GLOBALS['wp_remote_handler']=function($url,$args){ return metisbot_test_http_response(204); };
    $payload=array('cursor'=>77,'event'=>'product.updated','objectId'=>5);
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array($payload));
    assert_true($r['success']); assert_same(204,$r['status']); assert_count(1,$GLOBALS['wp_remote_calls']);
    $call=$GLOBALS['wp_remote_calls'][0];
    assert_same('https://metisbot.ir/api/wordpress/webhook',$call['url']);
    assert_same(0,$call['args']['redirection']);
    assert_same(9,$call['args']['timeout']);
    assert_same('77',$call['args']['headers']['X-MetisBot-Webhook-Cursor']);
    assert_matches('/^v2=[a-f0-9]{64}$/',$call['args']['headers']['X-MetisBot-Signature-V2']);
    assert_false(array_key_exists('X-MetisBot-Signature',$call['args']['headers']),'protocol 1 is retired: no v1 signature');
    $expected=metisbot_test_v2_signature($call['url'],$call['args']['headers'],$call['args']['body']);
    assert_same($expected,$call['args']['headers']['X-MetisBot-Signature-V2']);
});

test_case('private signed webhook fails closed on missing credentials and accepts explicit platform drop contract', function () {
    phreset(array('integration_token'=>''));
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('cursor'=>1)));
    assert_false($r['success']); assert_false($r['retryable']); assert_count(0,$GLOBALS['wp_remote_calls']);

    phreset();
    $GLOBALS['wp_remote_handler']=function($url,$args){return metisbot_test_http_response(403,json_encode(array('error'=>'feature_not_in_plan','action'=>'drop')));};
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('cursor'=>2)));
    assert_true($r['success']); assert_same('feature_not_in_plan',$r['platformDropReason']);
});

test_case('private sync state upsert maps queued synced and failed timestamps correctly', function () {
    phreset();
    $now='2026-08-25 12:34:56';
    invoke_private_static('MetisBot_AI_Webhook_Store','upsert_sync_state',array('product:10','product',10,'product',4,'product.updated','queued','abc','',$now));
    $row=$GLOBALS['wpdb']->sync['product:10']; assert_same($now,$row['queued_at_gmt']); assert_null($row['sent_at_gmt']); assert_null($row['failed_at_gmt']);
    invoke_private_static('MetisBot_AI_Webhook_Store','upsert_sync_state',array('product:10','product',10,'product',5,'product.updated','synced','def','',$now));
    $row=$GLOBALS['wpdb']->sync['product:10']; assert_null($row['queued_at_gmt']); assert_same($now,$row['sent_at_gmt']); assert_null($row['failed_at_gmt']);
    invoke_private_static('MetisBot_AI_Webhook_Store','upsert_sync_state',array('product:10','product',10,'product',6,'product.updated','failed','ghi','boom',$now));
    $row=$GLOBALS['wpdb']->sync['product:10']; assert_same($now,$row['failed_at_gmt']); assert_same('boom',$row['last_error']);
});

test_case('private cursor-scoped sync update never mutates a newer cursor', function () {
    phreset();
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:22','last_cursor'=>12,'status'=>'queued','sent_at_gmt'=>null,'failed_at_gmt'=>null));
    invoke_private_static('MetisBot_AI_Webhook_Store','update_sync_state_for_cursor',array('product:22',11,'synced','', '2026-08-25 12:00:00'));
    assert_same('queued',$GLOBALS['wpdb']->sync['product:22']['status']);
    invoke_private_static('MetisBot_AI_Webhook_Store','update_sync_state_for_cursor',array('product:22',12,'failed',str_repeat('E',2500),'2026-08-25 12:01:00'));
    assert_same('failed',$GLOBALS['wpdb']->sync['product:22']['status']);
    assert_same('2026-08-25 12:01:00',$GLOBALS['wpdb']->sync['product:22']['failed_at_gmt']);
    assert_true(strlen($GLOBALS['wpdb']->sync['product:22']['last_error'])<=2000);
});

test_case('private policy enabled rejects missing disabled and expired policy', function () {
    $o=phreset();
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($o,'woocommerce_products_enabled')));
    $x=$o; unset($x['remote_policy']); assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($x,'woocommerce_products_enabled')));
    $x=$o; $x['remote_policy']['master_enabled']=false; assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($x,'woocommerce_products_enabled')));
    $x=$o; $x['remote_policy']['expires_at_gmt']=gmdate('Y-m-d H:i:s',time()-691200); assert_false(invoke_private_static('MetisBot_AI_Webhook_Store','policy_enabled',array($x,'woocommerce_products_enabled')));
});

// Build integrity private helpers.
test_case('private manifest reader accepts valid JSON and rejects missing empty and malformed files', function () {
    $dir=sys_get_temp_dir().'/metisbot-manifest-'.uniqid('',true); mkdir($dir,0700,true);
    $valid=$dir.'/valid.json'; file_put_contents($valid,'{"version":"1.9.5"}');
    $bad=$dir.'/bad.json'; file_put_contents($bad,'{bad');
    $empty=$dir.'/empty.json'; file_put_contents($empty,'');
    assert_same('1.9.5',invoke_private_static('MetisBot_AI_Build_Integrity','read_manifest',array($valid))['version']);
    assert_null(invoke_private_static('MetisBot_AI_Build_Integrity','read_manifest',array($bad)));
    assert_null(invoke_private_static('MetisBot_AI_Build_Integrity','read_manifest',array($empty)));
    assert_null(invoke_private_static('MetisBot_AI_Build_Integrity','read_manifest',array($dir.'/missing.json')));
    @unlink($valid);@unlink($bad);@unlink($empty);@rmdir($dir);
});

test_case('private relative path normalizer canonicalizes safe paths and rejects traversal drives and null bytes', function () {
    assert_same('includes/file.php',invoke_private_static('MetisBot_AI_Build_Integrity','normalize_relative_path',array('\\includes\\file.php')));
    assert_same('includes/file.php',invoke_private_static('MetisBot_AI_Build_Integrity','normalize_relative_path',array('/includes/file.php')));
    foreach(array('../secret','a/../secret','C:/secret',"bad\0name",'') as $v){assert_same('',invoke_private_static('MetisBot_AI_Build_Integrity','normalize_relative_path',array($v)));}
});

test_case('private safe-file check allows only readable regular files inside plugin root', function () {
    $dir=sys_get_temp_dir().'/metisbot-safe-'.uniqid('',true); mkdir($dir,0700,true); file_put_contents($dir.'/inside.txt','x');
    $outside=tempnam(sys_get_temp_dir(),'metisbot-outside-'); file_put_contents($outside,'y');
    assert_true(invoke_private_static('MetisBot_AI_Build_Integrity','is_safe_file_inside',array($dir.'/inside.txt',$dir)));
    assert_false(invoke_private_static('MetisBot_AI_Build_Integrity','is_safe_file_inside',array($outside,$dir)));
    assert_false(invoke_private_static('MetisBot_AI_Build_Integrity','is_safe_file_inside',array($dir.'/missing',$dir)));
    @unlink($dir.'/inside.txt');@rmdir($dir);@unlink($outside);
});

test_case('private changed-file accumulator is bounded and normalizes empty label', function () {
    $changed=array();
    $rm=new ReflectionMethod('MetisBot_AI_Build_Integrity','append_changed'); $rm->setAccessible(true);
    $args=array(&$changed,''); $rm->invokeArgs(null,$args); assert_same('unknown',$changed[0]);
    for($i=0;$i<100;$i++){ $label='f'.$i; $args=array(&$changed,$label); $rm->invokeArgs(null,$args); }
    assert_true(count($changed)<=20,'changed-file diagnostics must stay bounded');
});

// Circuit breaker internals.
test_case('private circuit probe release requires a probe token and releases exact ownership token', function () {
    phreset();
    $token=MetisBot_AI_Lock::acquire('platform_circuit_probe',60); assert_true(is_string($token));
    invoke_private_static('MetisBot_AI_Circuit_Breaker','release_probe',array(array('probeToken'=>$token)));
    assert_true(is_string(MetisBot_AI_Lock::acquire('platform_circuit_probe',60)),'probe lock must be released');
    invoke_private_static('MetisBot_AI_Circuit_Breaker','release_probe',array(array()));
});

test_case('private circuit safe text strips markup and bounds output', function () {
    $r=invoke_private_static('MetisBot_AI_Circuit_Breaker','safe_text',array('<b>'.str_repeat('X',100).'</b>',7));
    assert_same('XXXXXXX',$r);
});

// Runtime diagnostics internals.
test_case('private diagnostics ensure shutdown is idempotent', function () {
    phreset();
    $rp=new ReflectionProperty('MetisBot_AI_Runtime_Diagnostics','shutdown_registered');$rp->setAccessible(true);$rp->setValue(null,false);
    invoke_private_static('MetisBot_AI_Runtime_Diagnostics','ensure_shutdown'); assert_true($rp->getValue());
    invoke_private_static('MetisBot_AI_Runtime_Diagnostics','ensure_shutdown'); assert_true($rp->getValue());
});

test_case('private diagnostics safe text strips markup and bounds output', function () {
    $r=invoke_private_static('MetisBot_AI_Runtime_Diagnostics','safe_text',array('<i>'.str_repeat('Y',100).'</i>',9));
    assert_same('YYYYYYYYY',$r);
});


test_case('private atomic queue upsert is latest-wins and preserves one dedupe row', function () {
    phreset();
    $now='2026-08-25 13:00:00';
    $row=array('event_cursor'=>1,'dedupe_key'=>'product:99','event_name'=>'product.updated','object_type'=>'product','object_id'=>99,'parent_id'=>0,'available_at_gmt'=>$now,'payload'=>'{"v":1}','created_at_gmt'=>$now,'updated_at_gmt'=>$now);
    $id1=invoke_private_static('MetisBot_AI_Webhook_Store','atomic_upsert_queue_item',array($row));
    assert_true($id1>0); assert_count(1,$GLOBALS['wpdb']->queue);
    $row['event_cursor']=2; $row['payload']='{"v":2}'; $row['updated_at_gmt']='2026-08-25 13:01:00';
    $id2=invoke_private_static('MetisBot_AI_Webhook_Store','atomic_upsert_queue_item',array($row));
    assert_same($id1,$id2); assert_count(1,$GLOBALS['wpdb']->queue); assert_same(2,$GLOBALS['wpdb']->queue[0]['event_cursor']); assert_same('{"v":2}',$GLOBALS['wpdb']->queue[0]['payload']); assert_same(0,$GLOBALS['wpdb']->queue[0]['attempts']); assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']);
});

test_case('private mark failed differentiates retry schedule from terminal DLQ and updates sync state', function () {
    phreset(array('webhook_max_attempts'=>3));
    $GLOBALS['wpdb']->seedQueue(array('id'=>31,'event_cursor'=>9,'dedupe_key'=>'product:31','event_name'=>'product.updated','object_id'=>31,'status'=>'processing','attempts'=>1));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:31','last_cursor'=>9,'status'=>'sending'));
    invoke_private_static('MetisBot_AI_Webhook_Store','mark_failed',array(31,9,'product.updated',31,1,'temporary',503,true,120));
    assert_same('pending',$GLOBALS['wpdb']->queue[0]['status']); assert_same('queued',$GLOBALS['wpdb']->sync['product:31']['status']); assert_same('temporary',$GLOBALS['wpdb']->queue[0]['last_error']);
    invoke_private_static('MetisBot_AI_Webhook_Store','mark_failed',array(31,9,'product.updated',31,3,'terminal',500,true,0));
    assert_same('failed',$GLOBALS['wpdb']->queue[0]['status']); assert_same('failed',$GLOBALS['wpdb']->sync['product:31']['status']); assert_same('terminal',$GLOBALS['wpdb']->queue[0]['last_error']);
});

test_case('WooCommerce compatibility bootstrap hook and Metis widget shortcode are registered', function () {
    metisbot_test_reset_wp();
    // Top-level WooCommerce compatibility callback is registered during file bootstrap in real WordPress;
    // re-register its exact source callback contract here after harness reset, then rebuild connector hooks.
    $source=file_get_contents(dirname(__DIR__,2).'/metisbot-ai.php');
    assert_contains("add_action('before_woocommerce_init'",$source);
    $rc=new ReflectionClass('MetisBot_AI_Connector'); $obj=$rc->newInstanceWithoutConstructor();
    $ctor=$rc->getConstructor(); $ctor->setAccessible(true); $ctor->invoke($obj);
    assert_true(isset($GLOBALS['wp_shortcodes']['metisbot_widget']));
    assert_true(isset($GLOBALS['wp_actions']['plugins_loaded']));
});


test_case('private log value sanitizer recursively redacts secrets and bounds depth',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();
    $v=invoke_private($c,'sanitize_log_value',array(array('Authorization'=>'Bearer secret','nested'=>array('apiKey'=>'abc','text'=>'https://x.test/?token=topsecret'),'list'=>range(1,40)),0));
    assert_same('[redacted]',$v['authorization']);
    assert_same('[redacted]',$v['nested']['apikey']);
    assert_not_contains('topsecret',$v['nested']['text']);
    assert_true(isset($v['list']['__truncated']));
    $deep=array('a'=>array('b'=>array('c'=>array('d'=>array('e'=>'x')))));
    $bounded=invoke_private($c,'sanitize_log_value',array($deep,0));
    assert_same('[bounded]',$bounded['a']['b']['c']['d']);
});

test_case('private sensitive text redactor removes bearer and query credentials',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();
    $in='Authorization: Bearer abc.def https://metisbot.ir/x?apiKey=SECRET&token=T2 password=p';
    $out=invoke_private($c,'redact_sensitive_text',array($in));
    assert_not_contains('abc.def',$out);assert_not_contains('SECRET',$out);assert_not_contains('T2',$out);assert_not_contains('password=p',$out);
    assert_contains('[redacted]',$out);
});

test_case('private historical log sanitizer re-redacts old persisted unsafe entries',function(){
    metisbot_test_reset_all();$c=metisbot_test_connector();
    $old=array('time_gmt'=>'2026-08-26T01:00:00Z','level'=>'debug','message'=>'Bearer OLDSECRET https://x/?token=OLDTOKEN','context'=>array('authorization'=>'Bearer RAW','nested'=>array('password'=>'pw')),'site_url'=>'https://site.test/?apiKey=SITESECRET','plugin_version'=>'1.8.0');
    $safe=invoke_private($c,'sanitize_existing_log_entry',array($old));$json=wp_json_encode($safe);
    foreach(array('OLDSECRET','OLDTOKEN','RAW','pw','SITESECRET') as $secret)assert_not_contains($secret,$json);
    assert_same('[redacted]',$safe['context']['authorization']);assert_same('[redacted]',$safe['context']['nested']['password']);
});

exit(run_registered_tests());
