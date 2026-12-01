<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sf_temp_tree(){ $base=sys_get_temp_dir().'/metisbot-standalone-'.bin2hex(random_bytes(5)); $plugin=$base.'/wp-content/plugins/metisbot-ai'; mkdir($plugin,0777,true); copy(dirname(__DIR__,2).'/cron-runner.php',$plugin.'/cron-runner.php'); return array($base,$plugin); }
function sf_rm($dir){ if(!is_dir($dir))return; $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f){$f->isDir()?@rmdir($f->getPathname()):@unlink($f->getPathname());}@rmdir($dir); }
function sf_run_cron($wpLoadSource=null){ [$base,$plugin]=sf_temp_tree(); $marker=$base.'/marker.txt'; if($wpLoadSource!==null) file_put_contents($base.'/wp-load.php',str_replace('__MARKER__',var_export($marker,true),$wpLoadSource)); $boot=$base.'/boot.php'; file_put_contents($boot,"<?php require ".var_export($plugin.'/cron-runner.php',true).";\n"); $out=array();$rc=0;exec(escapeshellarg(PHP_BINARY).' -d error_log= -d log_errors=1 '.escapeshellarg($boot).' 2>&1',$out,$rc);$mark=is_file($marker)?file_get_contents($marker):'';sf_rm($base);return array($rc,implode("\n",$out),$mark); }

test_case('cron runner fails closed when wp-load is not found',function(){[$rc,$out,$m]=sf_run_cron(null);assert_same(1,$rc);assert_contains('wp-load.php was not found',$out);assert_same('',$m);});

test_case('cron runner succeeds with wp_cron only',function(){[$rc,$out,$m]=sf_run_cron("<?php function wp_cron(){file_put_contents(__MARKER__,'cron\\n',FILE_APPEND);}\n");assert_same(0,$rc);assert_contains('cron',$m);});

test_case('cron runner succeeds with Metis worker only and passes source identity',function(){[$rc,$out,$m]=sf_run_cron("<?php final class MetisBot_AI_Webhook_Store{public static function run_worker(\$source){file_put_contents(__MARKER__,'worker:'.\$source.'\\n',FILE_APPEND);}}\n");assert_same(0,$rc);assert_contains('worker:php-file-runner',$m);});

test_case('cron runner executes both worker and WordPress cron when both exist',function(){[$rc,$out,$m]=sf_run_cron("<?php final class MetisBot_AI_Webhook_Store{public static function run_worker(\$source){file_put_contents(__MARKER__,'worker\\n',FILE_APPEND);}} function wp_cron(){file_put_contents(__MARKER__,'cron\\n',FILE_APPEND);}\n");assert_same(0,$rc);assert_contains('worker',$m);assert_contains('cron',$m);});

test_case('cron runner fails if WordPress loads but neither worker nor wp_cron exists',function(){[$rc,$out,$m]=sf_run_cron("<?php // intentionally empty runtime\n");assert_same(1,$rc);assert_contains('Neither wp_cron() nor the MetisBot webhook worker is available',$out);});

test_case('standalone uninstall drops plugin-owned canonical and legacy tables without deleting legacy wp_options',function(){
    metisbot_test_reset_all();
    $legacy=array(MetisBot_AI_Connector::OPTION_NAME,MetisBot_AI_Connector::LOG_OPTION,MetisBot_AI_Connector::DB_VERSION_OPTION,MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION,MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,MetisBot_AI_Circuit_Breaker::OPTION_NAME,MetisBot_AI_Webhook_Store::CURSOR_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);
    foreach($legacy as $k){metisbot_test_set_owned($k,'owned',false);update_option($k,'legacy-'.$k,false);}
    if(!defined('WP_UNINSTALL_PLUGIN'))define('WP_UNINSTALL_PLUGIN',true);include dirname(__DIR__,2).'/uninstall.php';
    assert_count(10,$GLOBALS['wpdb']->tableDrops);
    assert_count(0,$GLOBALS['wpdb']->config);assert_count(0,$GLOBALS['wpdb']->runtime);assert_count(0,$GLOBALS['wpdb']->locks);assert_count(0,$GLOBALS['wpdb']->counters);assert_count(0,$GLOBALS['wpdb']->queue);assert_count(0,$GLOBALS['wpdb']->logs);assert_count(0,$GLOBALS['wpdb']->sync);
    foreach($legacy as $k)assert_same('legacy-'.$k,get_option($k,'__missing__'),$k);
});

test_case('version identity is consistent across header constant class readme and manifest',function(){ $root=dirname(__DIR__,2);$main=file_get_contents($root.'/metisbot-ai.php');$readme=file_get_contents($root.'/readme.txt');$manifest=json_decode(file_get_contents($root.'/metisbot-ai-manifest.json'),true);preg_match('/^ \* Version:\s*([^\r\n]+)/m',$main,$m);assert_same(MetisBot_AI_Connector::VERSION,trim($m[1]));assert_contains("define('METISBOT_AI_CONNECTOR_VERSION', '".MetisBot_AI_Connector::VERSION."')",$main);assert_contains('Stable tag: '.MetisBot_AI_Connector::VERSION,$readme);assert_same(MetisBot_AI_Connector::VERSION,$manifest['version']);});

test_case('PHP compatibility metadata remains aligned between header and readme',function(){ $root=dirname(__DIR__,2);$main=file_get_contents($root.'/metisbot-ai.php');$readme=file_get_contents($root.'/readme.txt');foreach(array('Requires at least: 6.2','Tested up to: 7.0','Requires PHP: 7.4','WC requires at least: 7.4','WC tested up to: 10.9.3') as $line){assert_contains($line,$main);assert_contains($line,$readme);}});

exit(run_registered_tests());
