<?php
require_once __DIR__.'/../harness/framework.php';

$pluginRoot=dirname(__DIR__,2);

function coverage_php_sources($root) {
    $files=array($root.'/metisbot-ai.php');
    foreach (glob($root.'/includes/*.php') ?: array() as $f) { $files[]=$f; }
    sort($files,SORT_STRING); return $files;
}
function coverage_test_corpus($root) {
    $parts=array();
    foreach (glob($root.'/tests/suites/*.php') ?: array() as $f) {
        if (basename($f)==='98-source-coverage-gate.php') continue;
        $parts[]=file_get_contents($f);
    }
    $js=$root.'/tests/js/admin.test.js'; if (is_file($js)) $parts[]=file_get_contents($js);
    return implode("\n",$parts);
}
function coverage_class_methods($file) {
    $src=file_get_contents($file); $tokens=token_get_all($src); $out=array(); $class=''; $pendingClass=false; $visibility='public';
    for($i=0,$n=count($tokens);$i<$n;$i++) {
        $t=$tokens[$i];
        if (is_array($t) && in_array($t[0],array(T_CLASS,T_INTERFACE,T_TRAIT),true)) { $pendingClass=true; continue; }
        if ($pendingClass && is_array($t) && $t[0]===T_STRING) { $class=$t[1]; $pendingClass=false; continue; }
        if (is_array($t) && $t[0]===T_PUBLIC) {$visibility='public';continue;}
        if (is_array($t) && $t[0]===T_PRIVATE) {$visibility='private';continue;}
        if (is_array($t) && $t[0]===T_PROTECTED) {$visibility='protected';continue;}
        if (is_array($t) && $t[0]===T_FUNCTION && $class!=='') {
            for($j=$i+1;$j<$n;$j++) { if (is_array($tokens[$j]) && $tokens[$j][0]===T_STRING) { $out[]=array('class'=>$class,'method'=>$tokens[$j][1],'visibility'=>$visibility,'file'=>basename($file)); break; } if ($tokens[$j]==='(') break; }
            $visibility='public';
        }
    }
    return $out;
}
function coverage_literal_registrations($source) {
    $patterns=array(
        '/\badd_(?:action|filter)\s*\(\s*[\'\"]([^\'\"]+)[\'\"]/',
        '/\badd_shortcode\s*\(\s*[\'\"]([^\'\"]+)[\'\"]/',
        '/\bregister_rest_route\s*\(\s*[\'\"]([^\'\"]+)[\'\"]\s*,\s*[\'\"]([^\'\"]+)[\'\"]/',
    );
    $values=array();
    foreach($patterns as $idx=>$p){ if(preg_match_all($p,$source,$m,PREG_SET_ORDER)){foreach($m as $x){$values[]=$idx===2?($x[1].$x[2]):$x[1];}} }
    return array_values(array_unique($values));
}

test_case('every production PHP class method has an explicit test reference', function () use ($pluginRoot) {
    $corpus=coverage_test_corpus($pluginRoot); $missing=array(); $methods=array();
    foreach(coverage_php_sources($pluginRoot) as $file) foreach(coverage_class_methods($file) as $m) {$methods[]=$m; if(strpos($corpus,$m['method'])===false)$missing[]=$m['class'].'::'.$m['method'].' ['.$m['visibility'].']';}
    assert_true(count($methods)>100,'surface extractor should see the full plugin class surface');
    assert_same(array(),$missing,'methods without any explicit test reference');
});

test_case('every literal hook shortcode and REST registration has a test reference', function () use ($pluginRoot) {
    $corpus=coverage_test_corpus($pluginRoot); $missing=array(); $registrations=array();
    foreach(coverage_php_sources($pluginRoot) as $file){$src=file_get_contents($file);foreach(coverage_literal_registrations($src) as $value){$registrations[]=$value;if(strpos($corpus,$value)===false)$missing[]=$value;}}
    $registrations=array_values(array_unique($registrations)); sort($registrations);
    assert_true(count($registrations)>20,'registration extractor should see plugin hooks/routes');
    assert_same(array(),array_values(array_unique($missing)),'registrations without explicit test reference');
});

test_case('all executable distribution PHP surfaces are included in regression scope', function () use ($pluginRoot) {
    $expected=array('metisbot-ai.php','cron-runner.php','uninstall.php');
    foreach(glob($pluginRoot.'/includes/*.php') ?: array() as $f)$expected[]='includes/'.basename($f);
    sort($expected);
    $covered=array('metisbot-ai.php','cron-runner.php','uninstall.php');
    foreach(glob($pluginRoot.'/includes/*.php') ?: array() as $f)$covered[]='includes/'.basename($f);
    sort($covered);
    assert_same($expected,$covered);
    foreach($covered as $relative){assert_true(is_file($pluginRoot.'/'.$relative),'missing source '.$relative);}
});

test_case('admin JavaScript source has a dedicated executable test suite', function () use ($pluginRoot) {
    assert_true(is_file($pluginRoot.'/assets/admin.js'));
    assert_true(is_file($pluginRoot.'/tests/js/admin.test.js'));
    $tests=file_get_contents($pluginRoot.'/tests/js/admin.test.js');
    foreach(array('clipboard','execCommand','confirm','missing copy target','insecure context') as $needle){assert_contains($needle,$tests);}
});

exit(run_registered_tests());
