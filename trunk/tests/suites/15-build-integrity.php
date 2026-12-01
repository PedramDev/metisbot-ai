<?php
require_once __DIR__.'/../harness/load-plugin.php';

function bi_make_tree($version='1.9.5',$db='1.9.5') {
    $dir=sys_get_temp_dir().'/metisbot-bi-'.bin2hex(random_bytes(6));
    mkdir($dir,0777,true);mkdir($dir.'/includes',0777,true);mkdir($dir.'/assets',0777,true);
    file_put_contents($dir.'/metisbot-ai.php',"<?php\n/**\n * Plugin Name: Test MetisBot\n * Version: {$version}\n */\n");
    file_put_contents($dir.'/includes/a.php',"<?php\nreturn 'a';\n");
    file_put_contents($dir.'/assets/a.js',"console.log('a');\n");
    bi_write_manifest($dir,$version);
    return array($dir,$dir.'/metisbot-ai.php',$db);
}
function bi_files($dir){
    $root=rtrim(str_replace('\\','/',$dir),'/').'/';$out=array();
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
    foreach($it as $f){if(!$f->isFile()||$f->isLink())continue;$real=str_replace('\\','/',$f->getRealPath());$rel=substr($real,strlen($root));if($rel==='metisbot-ai-manifest.json')continue;$out[$rel]=hash_file('sha256',$real);}
    ksort($out,SORT_STRING);return $out;
}
function bi_write_manifest($dir,$version,$override=array()){
    $m=array('version'=>$version,'algorithm'=>'sha256','generatedAt'=>'2026-08-25T00:00:00Z','files'=>bi_files($dir));
    foreach($override as $k=>$v)$m[$k]=$v;
    file_put_contents($dir.'/metisbot-ai-manifest.json',json_encode($m,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
}
function bi_rm($dir){if(!is_dir($dir))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($dir);}
function bi_eval($dir,$file,$runtime='1.9.5',$db='1.9.5'){return MetisBot_AI_Build_Integrity::evaluate($file,$dir,$runtime,$db);}

test_case('build integrity passes exact runtime file db manifest and hashes',function(){[$d,$f,$db]=bi_make_tree();try{$s=bi_eval($d,$f,'1.9.5',$db);assert_true($s['allMatch']);assert_true($s['versionsMatch']);assert_true($s['filesMatch']);assert_same('1.9.5',$s['runtimeVersion']);assert_same('1.9.5',$s['fileVersion']);assert_same('1.9.5',$s['databaseVersion']);assert_same('1.9.5',$s['manifestVersion']);assert_count(0,$s['changedFiles']);}finally{bi_rm($d);}});

test_case('runtime and file version mismatch fails version contract',function(){[$d,$f]=bi_make_tree('1.9.2');try{$s=bi_eval($d,$f,'1.9.5','1.9.5');assert_false($s['versionsMatch']);assert_false($s['allMatch']);assert_same('1.9.2',$s['fileVersion']);}finally{bi_rm($d);}});

test_case('database checkpoint mismatch fails version contract',function(){[$d,$f]=bi_make_tree();try{$s=bi_eval($d,$f,'1.9.5','1.9.2');assert_false($s['versionsMatch']);assert_false($s['allMatch']);assert_same('1.9.2',$s['databaseVersion']);}finally{bi_rm($d);}});

test_case('manifest version mismatch is treated as incorrect files',function(){[$d,$f]=bi_make_tree();try{bi_write_manifest($d,'1.9.2');$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_false($s['allMatch']);assert_true(in_array('manifest-version',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('changed packaged file is detected by sha256',function(){[$d,$f]=bi_make_tree();try{file_put_contents($d.'/includes/a.php',"<?php return 'tampered';\n");$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('includes/a.php',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('missing packaged file is detected',function(){[$d,$f]=bi_make_tree();try{unlink($d.'/assets/a.js');$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('assets/a.js',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('unexpected leftover file is detected',function(){[$d,$f]=bi_make_tree();try{file_put_contents($d.'/includes/old-version.php','<?php // old');$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('includes/old-version.php',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('missing manifest fails closed',function(){[$d,$f]=bi_make_tree();try{unlink($d.'/metisbot-ai-manifest.json');$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('metisbot-ai-manifest.json',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('malformed manifest fails closed',function(){[$d,$f]=bi_make_tree();try{file_put_contents($d.'/metisbot-ai-manifest.json','{broken');$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_false($s['allMatch']);}finally{bi_rm($d);}});

test_case('unsupported manifest hash algorithm fails closed',function(){[$d,$f]=bi_make_tree();try{bi_write_manifest($d,'1.9.5',array('algorithm'=>'md5'));$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('metisbot-ai-manifest.json',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('unsafe traversal manifest entry is rejected',function(){[$d,$f]=bi_make_tree();try{$m=json_decode(file_get_contents($d.'/metisbot-ai-manifest.json'),true);$m['files']['../outside.php']=str_repeat('a',64);file_put_contents($d.'/metisbot-ai-manifest.json',json_encode($m));$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('manifest-entry',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('invalid manifest hash is rejected',function(){[$d,$f]=bi_make_tree();try{$m=json_decode(file_get_contents($d.'/metisbot-ai-manifest.json'),true);$m['files']['includes/a.php']='not-a-sha';file_put_contents($d.'/metisbot-ai-manifest.json',json_encode($m));$s=bi_eval($d,$f);assert_false($s['filesMatch']);assert_true(in_array('includes/a.php',$s['changedFiles'],true));}finally{bi_rm($d);}});

test_case('plugin version reader returns blank for missing file and parses header fallback',function(){[$d,$f]=bi_make_tree('9.8.7');try{assert_same('9.8.7',MetisBot_AI_Build_Integrity::read_plugin_version($f));assert_same('',MetisBot_AI_Build_Integrity::read_plugin_version($d.'/missing.php'));}finally{bi_rm($d);}});

test_case('changed file list is bounded under large corruption',function(){[$d,$f]=bi_make_tree();try{for($i=0;$i<40;$i++)file_put_contents($d.'/unexpected-'.$i.'.php','x');$s=bi_eval($d,$f);assert_false($s['allMatch']);assert_true(count($s['changedFiles'])<=MetisBot_AI_Build_Integrity::MAX_CHANGED_FILES);}finally{bi_rm($d);}});

test_case('database version finalizer stamps only after webhook schema checkpoint is current',function(){metisbot_test_reset_all();$c=metisbot_test_connector();metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,'old',false);$c->maybe_finalize_database_version();assert_same('',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,''));metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);$c->maybe_finalize_database_version();assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,''));});

test_case('database version finalizer is idempotent when already current',function(){metisbot_test_reset_all();$c=metisbot_test_connector();metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,MetisBot_AI_Connector::VERSION,false);$before=$GLOBALS['wp_options'];$c->maybe_finalize_database_version();assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,''));});

test_case('Persian build integrity copy is complete and actionable',function(){$cat=MetisBot_AI_Admin_Localization::catalog();foreach(array('build_version_heading','runtime_version','file_version','database_version','build_integrity_good','build_integrity_bad','build_integrity_reload','health_build_integrity') as $k)assert_true(isset($cat['fa'][$k])&&trim($cat['fa'][$k])!=='','missing '.$k);assert_contains('دوباره',$cat['fa']['build_integrity_reload']);});

exit(run_registered_tests());
