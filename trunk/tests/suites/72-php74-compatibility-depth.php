<?php
require_once __DIR__.'/../harness/load-plugin.php';
function p74_root(){return dirname(__DIR__,2);} function p74_files(){$f=array(p74_root().'/metisbot-ai.php',p74_root().'/cron-runner.php',p74_root().'/uninstall.php');foreach(glob(p74_root().'/includes/*.php')?:array() as $p)$f[]=$p;sort($f);return $f;}
function p74_token_name_safe($id){return is_int($id)?token_name($id):(string)$id;}

test_case('declared PHP floor remains exactly 7.4 in plugin header and readme',function(){
    $main=file_get_contents(p74_root().'/metisbot-ai.php');$readme=file_get_contents(p74_root().'/readme.txt');assert_matches('/^ \* Requires PHP:\s*7\.4\s*$/m',$main);assert_matches('/^Requires PHP:\s*7\.4\s*$/m',$readme);
});

test_case('production PHP contains no language tokens introduced after PHP 7.4',function(){
    $forbidden=array();foreach(array('T_MATCH','T_ATTRIBUTE','T_NULLSAFE_OBJECT_OPERATOR','T_ENUM','T_READONLY') as $name){if(defined($name))$forbidden[constant($name)]=$name;}
    foreach(p74_files() as $file){$tokens=token_get_all(file_get_contents($file));foreach($tokens as $token){if(is_array($token)&&isset($forbidden[$token[0]]))fail_test(basename($file).' contains PHP>7.4 token '.$forbidden[$token[0]].' at line '.$token[2]);}}
    assert_true(true);
});

test_case('production PHP avoids common PHP 8 plus runtime-only functions without compatibility guards',function(){
    $src='';foreach(p74_files() as $f)$src.="\n".file_get_contents($f);
    foreach(array('str_contains','str_starts_with','str_ends_with','array_is_list','get_debug_type','fdiv') as $fn){assert_false((bool)preg_match('/\\b'.preg_quote($fn,'/').'\\s*\\(/',$src),$fn.' requires PHP 8+');}
});

test_case('production method signatures contain no union intersection or mixed types',function(){
    foreach(p74_files() as $file){$src=file_get_contents($file);assert_false((bool)preg_match('/function\\s+[A-Za-z_][A-Za-z0-9_]*\\s*\\([^)]*\\|[^)]*\\)/s',$src),basename($file).' union parameter');assert_false((bool)preg_match('/function\\s+[A-Za-z_][A-Za-z0-9_]*\\s*\\([^)]*\\)\\s*:\\s*[^\\s{;]+[|&][^\\s{;]+/s',$src),basename($file).' union/intersection return');assert_false((bool)preg_match('/function\\s+[A-Za-z_][A-Za-z0-9_]*\\s*\\([^)]*\\bmixed\\s+\\$/s',$src),basename($file).' mixed parameter');assert_false((bool)preg_match('/function\\s+[A-Za-z_][A-Za-z0-9_]*\\s*\\([^)]*\\)\\s*:\\s*mixed\\b/s',$src),basename($file).' mixed return');}
    assert_true(true);
});

test_case('production classes do not use constructor property promotion syntax',function(){
    foreach(p74_files() as $file){$src=file_get_contents($file);assert_false((bool)preg_match('/function\\s+__construct\\s*\\([^)]*\\b(?:public|protected|private)\\s+(?:[?A-Za-z_\\\\][A-Za-z0-9_?\\\\]*\\s+)?\\$/s',$src),basename($file).' constructor property promotion');}
    assert_true(true);
});

exit(run_registered_tests());
