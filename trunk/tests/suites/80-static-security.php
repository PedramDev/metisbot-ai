<?php
require_once __DIR__.'/../harness/load-plugin.php';

function sroot(){return dirname(__DIR__,2);}
function sread($rel){$p=sroot().'/'.$rel;$v=file_get_contents($p);if($v===false)fail_test('Cannot read '.$rel);return $v;}
function sprod_files(){
    $files=array(sroot().'/metisbot-ai.php',sroot().'/cron-runner.php',sroot().'/uninstall.php');
    foreach(glob(sroot().'/includes/*.php')?:array() as $p)$files[]=$p;
    sort($files,SORT_STRING);return $files;
}
function sprod_source(){ $out=''; foreach(sprod_files() as $p)$out.="\n/* ".basename($p)." */\n".file_get_contents($p); return $out; }

test_case('production source avoids dynamic code and shell execution primitives',function(){
    $src=sprod_source();
    foreach(array('/\beval\s*\(/i','/\bassert\s*\(\s*[\'\"]/', '/\bunserialize\s*\(/i','/\bshell_exec\s*\(/i','/\bexec\s*\(/i','/\bsystem\s*\(/i','/\bpassthru\s*\(/i','/\bproc_open\s*\(/i','/\bpopen\s*\(/i') as $p) assert_false((bool)preg_match($p,$src),'Forbidden primitive '.$p);
});

test_case('platform origin and host are compile-time canonical constants',function(){
    $r=new ReflectionClass('MetisBot_AI_Platform');
    assert_same('https://metisbot.ir',$r->getConstant('ORIGIN'));
    assert_same('metisbot.ir',$r->getConstant('HOST'));
    $src=sread('includes/class-metisbot-ai-platform.php');
    assert_contains("const ORIGIN = 'https://metisbot.ir'",$src);
    assert_contains("const HOST = 'metisbot.ir'",$src);
});

test_case('legacy server_url exists only as migration cleanup and never as editable field',function(){
    $main=sread('metisbot-ai.php');preg_match_all('/server_url/',$main,$m);assert_same(3,count($m[0]));
    assert_false((bool)preg_match('/<input[^>]+(?:name|id)=[\"\'][^\"\']*server_url/i',$main));
    assert_false((bool)preg_match('/<textarea[^>]+(?:name|id)=[\"\'][^\"\']*server_url/i',$main));
    foreach(array('webhook_url','remote_log_url','remote_health_url') as $key)assert_false((bool)preg_match('/<(?:input|textarea|select)[^>]+(?:name|id)=[\"\'][^\"\']*'.preg_quote($key,'/').'/i',$main),'Editable endpoint '.$key);
});

test_case('all external posts cross platform boundary and store direct post is loopback only',function(){
    $main=sread('metisbot-ai.php');$platform=sread('includes/class-metisbot-ai-platform.php');$store=sread('includes/class-metisbot-ai-webhook-store.php');
    assert_not_contains('wp_remote_post(',$main);assert_same(1,substr_count($platform,'wp_remote_post('));assert_same(1,substr_count($store,'wp_remote_post('));
    assert_contains('rest_url(self::WORKER_REST_ROUTE)',$store);assert_contains("'redirection' => 0",$store);assert_contains("\$request_args['redirection'] = 0",$platform);
});

test_case('signed webhook and pairing requests use platform transport',function(){
    $main=sread('metisbot-ai.php');$store=sread('includes/class-metisbot-ai-webhook-store.php');assert_contains('MetisBot_AI_Platform::post($url',$store);assert_contains('MetisBot_AI_Platform::post($endpoint',$main);
});

test_case('cursor allocator uses connection-local LAST_INSERT_ID semantics',function(){
    $src=sread('includes/class-metisbot-ai-storage.php');assert_contains('LAST_INSERT_ID(1)',$src);assert_contains('LAST_INSERT_ID(counter_value + 1)',$src);assert_contains('SELECT LAST_INSERT_ID()',$src);assert_contains('metis_counters',$src);
    $r=new ReflectionMethod('MetisBot_AI_Webhook_Store','next_cursor');$r->setAccessible(true);$slice=implode("\n",array_slice(file($r->getFileName()),$r->getStartLine()-1,$r->getEndLine()-$r->getStartLine()+1));assert_not_contains('SELECT option_value',$slice);
});

test_case('queue schema and writes preserve latest-wins cursor and CAS contracts',function(){
    $src=sread('includes/class-metisbot-ai-webhook-store.php');assert_matches('/UNIQUE\s+KEY[^\n]*dedupe_key/is',$src);assert_contains('ON DUPLICATE KEY UPDATE',$src);assert_contains('id=LAST_INSERT_ID(id)',$src);assert_matches('/array\(\s*[\'\"]id[\'\"]\s*=>\s*\$queue_id\s*,\s*[\'\"]event_cursor[\'\"]\s*=>\s*\$cursor\s*\)/s',$src);
});

test_case('literal WordPress hook filter and shortcode callbacks exist',function(){
    $src=sread('metisbot-ai.php');preg_match_all('/(?:add_action|add_filter|add_shortcode)\s*\([^;]*?array\(\s*\$this\s*,\s*[\'\"]([^\'\"]+)[\'\"]\s*\)/s',$src,$m);$methods=array_values(array_unique($m[1]));sort($methods);assert_true(count($methods)>=35,'Unexpected callback inventory '.count($methods));foreach($methods as $method)assert_true(method_exists('MetisBot_AI_Connector',$method),'Missing callback '.$method);
});

test_case('all literal REST callbacks and permission callbacks exist and none are public bypasses',function(){
    $src=sread('metisbot-ai.php');preg_match_all('/[\'\"](?:callback|permission_callback)[\'\"]\s*=>\s*array\(\s*\$this\s*,\s*[\'\"]([^\'\"]+)[\'\"]\s*\)/s',$src,$m);$methods=array_values(array_unique($m[1]));sort($methods);assert_true(count($methods)>=8);foreach($methods as $method)assert_true(method_exists('MetisBot_AI_Connector',$method),'Missing REST method '.$method);assert_not_contains("'permission_callback' => '__return_true'",$src);assert_not_contains('"permission_callback" => "__return_true"',$src);
});

test_case('every literal admin translation key has nonempty Persian copy',function(){
    $main=sread('metisbot-ai.php');preg_match_all('/\$this->t\(\s*[\'\"]([^\'\"]+)[\'\"]\s*\)/',$main,$m);$keys=array_values(array_unique($m[1]));sort($keys);$cat=MetisBot_AI_Admin_Localization::catalog();assert_true(count($keys)>=205,'Unexpected translation inventory '.count($keys));foreach($keys as $key)assert_true(isset($cat['fa'][$key])&&trim((string)$cat['fa'][$key])!=='','Missing Persian key '.$key);
});

test_case('plugin version is consistent across header constants readme and manifest',function(){
    $main=sread('metisbot-ai.php');$readme=sread('readme.txt');$manifest=json_decode(sread('metisbot-ai-manifest.json'),true);
    assert_matches('/\*\s*Version:\s*1\.9\.8\s*$/m',$main);assert_contains("define('METISBOT_AI_CONNECTOR_VERSION', '1.9.8')",$main);assert_contains("const VERSION = '1.9.8'",$main);assert_matches('/^Stable tag:\s*1\.9\.8\s*$/m',$readme);assert_same('1.9.8',METISBOT_AI_CONNECTOR_VERSION);assert_same('1.9.8',$manifest['version']);assert_same('sha256',$manifest['algorithm']);
});

test_case('packaged manifest matches every distributed file exactly',function(){
    $s=MetisBot_AI_Build_Integrity::evaluate(sroot().'/metisbot-ai.php',sroot(),MetisBot_AI_Connector::VERSION,MetisBot_AI_Connector::VERSION);assert_true($s['filesMatch'],'Manifest/file mismatch: '.implode(',',$s['changedFiles']));assert_true($s['allMatch']);assert_count(0,$s['changedFiles']);
});

test_case('build integrity is wired into admin health diagnostic and database checkpoint',function(){
    $main=sread('metisbot-ai.php');assert_contains("class-metisbot-ai-build-integrity.php",$main);assert_contains('MetisBot_AI_Build_Integrity::current(self::VERSION)',$main);assert_contains("const DB_VERSION_OPTION = MetisBot_AI_Build_Integrity::DB_VERSION_OPTION",$main);assert_contains("'build_integrity' =>",$main);assert_contains("'health_build_integrity'",$main);assert_contains('render_build_integrity_card',$main);assert_contains('maybe_finalize_database_version',$main);
});

test_case('platform source never allows redirects after caller args merge',function(){
    $src=sread('includes/class-metisbot-ai-platform.php');$posPost=strpos($src,'wp_remote_post(');$posForce=strpos($src,"\$request_args['redirection'] = 0");assert_true($posForce!==false&&$posPost!==false&&$posForce<$posPost);
});

test_case('production runtime has no alternate configurable MetisBot origin',function(){
    $src=sprod_source();preg_match_all('~https?://[A-Za-z0-9._:-]+~',$src,$m);foreach(array_unique($m[0]) as $url){$url=rtrim($url,'.');$host=parse_url($url,PHP_URL_HOST);if(!$host)continue;if(in_array($host,array('metisbot.ir','metisbot.ai','www.gnu.org'),true))continue;assert_false(stripos($url,'metisbot')!==false,'Alternate MetisBot origin '.$url);}assert_contains('https://metisbot.ir',$src);
});

test_case('private credentials are not accepted from query parameters or emitted in runtime URLs',function(){
    $src=sprod_source();assert_not_contains('?token=',$src);assert_not_contains('&token=',$src);assert_not_contains('?api_key=',$src);assert_not_contains('&api_key=',$src);assert_contains('hash_equals',$src);assert_contains('hash_hmac',$src);
});

test_case('production source contains no PHP 8-only match expression attributes or union types',function(){
    $src=sprod_source();
    assert_false((bool)preg_match('/\bmatch\s*\(/',$src));
    assert_not_contains('#[',$src);
    assert_false((bool)preg_match('~function\s+[A-Za-z0-9_]+\s*\([^)]*\)\s*:\s*[^ {;\n]*\|[^ {;\n]*~',$src));
});

test_case('uninstall removes connector db checkpoint and operational state',function(){
    $src=sread('metisbot-ai.php');$storage=sread('includes/class-metisbot-ai-storage.php');assert_contains('MetisBot_AI_Storage::uninstall()',$src);assert_contains("'metis_config'",$storage);assert_contains("'metis_runtime_state'",$storage);assert_contains("'metis_locks'",$storage);assert_contains("'metis_counters'",$storage);assert_not_contains('delete_option(',$storage);
});

test_case('manifest verifier rejects traversal and scans unexpected leftovers',function(){
    $src=sread('includes/class-metisbot-ai-build-integrity.php');assert_contains("preg_match('~(^|/)\\.\\.(/|$)~'",$src);assert_contains('list_distribution_files',$src);assert_contains("hash_file('sha256'",$src);assert_contains('hash_equals',$src);assert_contains('MAX_CHANGED_FILES',$src);
});

exit(run_registered_tests());
