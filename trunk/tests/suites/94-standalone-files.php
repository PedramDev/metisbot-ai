<?php
require_once __DIR__.'/../harness/load-plugin.php';
function sf_rm($dir){ if(!is_dir($dir))return; $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f){$f->isDir()?@rmdir($f->getPathname()):@unlink($f->getPathname());}@rmdir($dir); }

test_case('no file loads wp-load.php directly; PHP-only hosts are pointed at core wp-cron.php',function(){$root=dirname(__DIR__,2);assert_false(file_exists($root.'/cron-runner.php'),'the standalone runner must not ship');foreach(array_merge(array($root.'/metisbot-ai.php',$root.'/uninstall.php'),glob($root.'/includes/*.php')?:array()) as $file){assert_false(strpos(file_get_contents($file),'wp-load.php')!==false && strpos(basename($file),'localization')===false,basename($file).' must not load wp-load.php');}$src=file_get_contents($root.'/metisbot-ai.php');assert_contains("<?php echo esc_html(\$wp_path); ?>/wp-cron.php</pre>",$src);});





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

test_case('PHP compatibility metadata remains aligned between header and readme',function(){ $root=dirname(__DIR__,2);$main=file_get_contents($root.'/metisbot-ai.php');$readme=file_get_contents($root.'/readme.txt');foreach(array('Requires at least: 6.2','Requires PHP: 7.4','WC requires at least: 7.4','WC tested up to: 10.9.3') as $line){assert_contains($line,$main);assert_contains($line,$readme);}assert_contains('Tested up to: 7.1',$readme);assert_false(strpos($main,'Tested up to:')!==false,'Tested up to belongs only in readme.txt');});

exit(run_registered_tests());
