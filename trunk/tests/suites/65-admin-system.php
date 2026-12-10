<?php
require_once __DIR__.'/../harness/load-plugin.php';
function as_reset($overrides=array()){metisbot_test_reset_all();metisbot_test_options($overrides);return metisbot_test_connector();}

test_case('current build integrity reports runtime file db and manifest versions',function(){as_reset();$s=MetisBot_AI_Build_Integrity::current(MetisBot_AI_Connector::VERSION);assert_same('2.3.0',$s['runtimeVersion']);assert_same('2.3.0',$s['fileVersion']);assert_same('2.3.0',$s['databaseVersion']);assert_same('2.3.0',$s['manifestVersion']);assert_true($s['allMatch']);});

test_case('Persian integrity card is compact and shows all three versions',function(){$c=as_reset();$GLOBALS['wp_admin_language']='fa_IR';$status=array('runtimeVersion'=>'2.3.0','fileVersion'=>'2.3.0','databaseVersion'=>'2.3.0','allMatch'=>true);ob_start();invoke_private($c,'render_build_integrity_card',array($status));$html=ob_get_clean();assert_contains('نسخه افزونه',$html);assert_contains('نسخه در حال اجرا',$html);assert_contains('نسخه فایل',$html);assert_contains('نسخه دیتابیس',$html);assert_contains('فایل‌های افزونه صحیح هستند',$html);assert_same(3,substr_count($html,'2.3.0'));assert_not_contains('دوباره بارگذاری',$html);});

test_case('Persian integrity card gives one clear reload instruction on mismatch',function(){$c=as_reset();$GLOBALS['wp_admin_language']='fa_IR';$status=array('runtimeVersion'=>'2.3.0','fileVersion'=>'1.9.2','databaseVersion'=>'2.3.0','allMatch'=>false);ob_start();invoke_private($c,'render_build_integrity_card',array($status));$html=ob_get_clean();assert_contains('فایل‌های افزونه صحیح نیستند',$html);assert_contains('دوباره بارگذاری یا نصب کنید',$html);assert_contains('1.9.2',$html);});

test_case('dashboard renders build integrity before operational cards',function(){$c=as_reset(array('setup_completed'=>'1'));$GLOBALS['wp_admin_language']='fa_IR';$_GET['tab']='dashboard';ob_start();$c->render_settings_page();$html=ob_get_clean();assert_contains('mb-build-integrity',$html);assert_contains('فایل‌های افزونه صحیح هستند',$html);assert_contains('نمای کلی اتصال فروشگاه',$html);});

test_case('health fails closed when plugin db version is stale',function(){$c=as_reset();metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'1.9.2',false);$r=invoke_private($c,'run_health_check',array(false));assert_false($r['ok']);assert_false($r['build_integrity']['allMatch']);$found=false;foreach($r['checks'] as $check){if($check['label']==='یکپارچگی فایل‌های افزونه'){$found=true;assert_same('fail',$check['status']);assert_contains('دوباره',$check['message']);}}assert_true($found);});

test_case('database finalizer restores version readiness after schema is current',function(){$c=as_reset();metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'1.9.2',false);metisbot_test_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION,false);$c->maybe_finalize_database_version();$s=MetisBot_AI_Build_Integrity::current(MetisBot_AI_Connector::VERSION);assert_same('2.3.0',$s['databaseVersion']);assert_true($s['allMatch']);});

test_case('health exposes passing build integrity when package is exact',function(){$c=as_reset();$r=invoke_private($c,'run_health_check',array(false));assert_true($r['build_integrity']['allMatch']);$found=false;foreach($r['checks'] as $check){if($check['label']==='یکپارچگی فایل‌های افزونه'){$found=true;assert_same('pass',$check['status']);}}assert_true($found);});

test_case('diagnostic report contains version integrity without exposing manifest file list',function(){$c=as_reset();$r=invoke_private($c,'build_diagnostic_report',array(false));assert_array_has_key('build_integrity',$r);assert_true($r['build_integrity']['allMatch']);assert_same('2.3.0',$r['build_integrity']['runtimeVersion']);assert_same('2.3.0',$r['build_integrity']['databaseVersion']);assert_count(0,$r['build_integrity']['changedFiles']);assert_false(isset($r['build_integrity']['files']));});

test_case('activation stamps plugin db version after webhook schema install',function(){metisbot_test_reset_all();metisbot_test_delete_owned(MetisBot_AI_Connector::DB_VERSION_OPTION);metisbot_test_delete_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION);MetisBot_AI_Connector::activate();assert_same(MetisBot_AI_Webhook_Store::DB_VERSION,metisbot_test_get_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,''));assert_same(MetisBot_AI_Connector::VERSION,metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,''));});

test_case('uninstall removes plugin db version checkpoint',function(){metisbot_test_reset_all();metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'2.3.0',false);MetisBot_AI_Connector::uninstall();assert_same('__missing__',metisbot_test_get_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'__missing__'));});

exit(run_registered_tests());
