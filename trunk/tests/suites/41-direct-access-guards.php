<?php
require_once __DIR__.'/../harness/framework.php';
function dag_root(){return dirname(__DIR__,2);} function dag_exec($code){$f=tempnam(sys_get_temp_dir(),'mb-dag-').'.php';file_put_contents($f,"<?php\n".$code);$out=array();$rc=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($f).' 2>&1',$out,$rc);@unlink($f);return array($rc,implode("\n",$out));}

test_case('main plugin direct execution without WordPress ABSPATH exits silently',function(){[$rc,$out]=dag_exec('require '.var_export(dag_root().'/metisbot-ai.php',true).'; echo "AFTER";');assert_same(0,$rc);assert_same('',$out);});

test_case('uninstall direct execution without WordPress uninstall authorization exits before mutation code',function(){[$rc,$out]=dag_exec('require '.var_export(dag_root().'/uninstall.php',true).'; echo "AFTER";');assert_same(0,$rc);assert_same('',$out);});

test_case('assets direct index execution without WordPress ABSPATH exits silently',function(){[$rc,$out]=dag_exec('require '.var_export(dag_root().'/assets/index.php',true).'; echo "AFTER";');assert_same(0,$rc);assert_same('',$out);});

test_case('silence index files contain no executable output statements',function(){foreach(array('index.php','includes/index.php','languages/index.php') as $r){$s=file_get_contents(dag_root().'/'.$r);assert_false((bool)preg_match('/\b(?:echo|print|var_dump|printf)\b/',$s),$r);}});

exit(run_registered_tests());
