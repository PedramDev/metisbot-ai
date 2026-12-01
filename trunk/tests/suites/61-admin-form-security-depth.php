<?php
require_once __DIR__.'/../harness/load-plugin.php';

function afs_reset($over=array()){metisbot_test_reset_all();metisbot_test_options($over);$GLOBALS['wp_admin_language']='fa_IR';return metisbot_test_connector();}
function afs_forms($html){preg_match_all('/<form\b[^>]*method=["\']post["\'][^>]*>(.*?)<\/form>/is',$html,$m);return $m[1];}

test_case('every rendered POST admin form carries connector nonce and explicit action',function(){
    $c=afs_reset(array('setup_completed'=>'1'));
    $o=invoke_private($c,'get_options');
    $methods=array('render_setup_tab','render_widget_tab','render_wordpress_tab','render_woocommerce_tab','render_webhooks_tab','render_health_tab','render_cron_tab','render_language_tab');
    $seen=0;
    foreach($methods as $method){ob_start();invoke_private($c,$method,array($o));$html=ob_get_clean();foreach(afs_forms($html) as $form){$seen++;assert_contains('name="metisbot_ai_nonce"',$form,$method);assert_contains('name="metisbot_ai_action"',$form,$method);}}
    assert_true($seen>=8,'expected multiple protected POST forms');
});

test_case('setup pairing form contains only pairing input and no integration token or editable platform URL',function(){
    $c=afs_reset(array('setup_completed'=>'0','integration_token'=>'SECRET-INTERNAL-TOKEN'));
    $o=invoke_private($c,'get_options');ob_start();invoke_private($c,'render_setup_tab',array($o));$html=ob_get_clean();
    $forms=afs_forms($html);assert_true(count($forms)>=1);$pairing=$forms[0];
    assert_not_contains('SECRET-INTERNAL-TOKEN',$pairing);
    foreach(array('server_url','webhook_url','remote_log_url','remote_health_url','integration_token') as $field)assert_not_contains('name="metisbot_ai['.$field.']"',$pairing,$field);
    assert_contains('name="metisbot_ai[pairing_code]"',$pairing);
});

test_case('connector credentials are readonly platform state: admin screens never show the token or a regenerate switch',function(){
    $c=afs_reset(array('setup_completed'=>'1','integration_token'=>'TOKEN-NEVER-SHOWN-123'));
    $o=invoke_private($c,'get_options');
    foreach(array('render_woocommerce_tab','render_setup_tab') as $tab){ob_start();invoke_private($c,$tab,array($o));$html=ob_get_clean();
        assert_not_contains('TOKEN-NEVER-SHOWN-123',$html);assert_not_contains('metisbot-token',$html);assert_not_contains('metisbot-manual-key',$html);assert_not_contains('regenerate_token',$html);assert_not_contains('metisbot:',$html);}
});

test_case('failed queue retry forms carry immutable row id plus nonce and webhooks return tab',function(){
    $c=afs_reset(array('setup_completed'=>'1'));
    $GLOBALS['wpdb']->seedQueue(array('id'=>91,'event_cursor'=>10,'dedupe_key'=>'product:91','event_name'=>'product.updated','object_type'=>'product','object_id'=>91,'status'=>'failed','attempts'=>5,'last_error'=>'boom'));
    $o=invoke_private($c,'get_options');ob_start();invoke_private($c,'render_webhooks_tab',array($o));$html=ob_get_clean();
    assert_contains('name="queue_id" value="91"',$html);assert_contains('value="retry_failed_item"',$html);assert_contains('name="metisbot_ai_tab" value="webhooks"',$html);assert_contains('name="metisbot_ai_nonce"',$html);
});

exit(run_registered_tests());
