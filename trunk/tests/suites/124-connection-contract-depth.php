<?php
/**
 * Connector <-> MetisBot platform contract (backend origin/development, Dec 2026):
 * pairing/exchange, connectorToken + integrationAccountId, X-MetisBot-Integration-Id,
 * stable signed retry bodies, drop classification and blog content quality.
 * PHP 7.4 compatible.
 */
require_once __DIR__.'/../harness/load-plugin.php';

const CC_GUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

function cc_pair_reset($over=array()){ metisbot_test_reset_all(); $o=metisbot_test_options(array_merge(array('pairing_code'=>'TS-ABCD-EFGH','integration_token'=>'LOCAL-ONLY','integration_account_id'=>'','setup_completed'=>'0'),$over)); return array(metisbot_test_connector(),$o); }
function cc_pair_ok_body($over=array()){ return array_merge(array('ok'=>true,'apiKey'=>'BOT-KEY','integrationAccountId'=>CC_GUID,'connectorToken'=>str_repeat('ab',32),'webhookUrl'=>'https://metisbot.ir/api/integrations/wordpress/webhooks','remoteLogUrl'=>'https://metisbot.ir/api/integrations/wordpress/logs','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','capabilities'=>array('wordPressContentEnabled'=>true,'refreshAfterSeconds'=>300),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true)),$over); }
function cc_pair($body,$status=200,$headers=array()){ [$c,$o]=cc_pair_reset(); $GLOBALS['wp_remote_handler']=function($u,$a)use($body,$status,$headers){ return metisbot_test_http_response($status,is_string($body)?$body:wp_json_encode($body),$headers); }; $r=invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options'))); return array($c,$r,invoke_private($c,'get_options')); }
function cc_first_call($needle){ foreach($GLOBALS['wp_remote_calls'] as $call){ if(strpos($call['url'],$needle)!==false) return $call; } return null; }

test_case('pairing posts to pairing/exchange with the platform camelCase field names',function(){
    [$c,$r]=cc_pair(cc_pair_ok_body());
    $call=cc_first_call('/pairing/');
    assert_true($call!==null);
    assert_same('https://metisbot.ir/api/integrations/wordpress/pairing/exchange',$call['url']);
    $sent=json_decode($call['args']['body'],true);
    foreach(array('pairingCode','siteUrl','restUrl','pluginVersion','wordPressVersion','phpVersion','wooCommerceVersion','productsEndpoint','healthEndpoint') as $k){ assert_array_has_key($k,$sent,$k); }
    assert_false(array_key_exists('wordpressVersion',$sent)); assert_false(array_key_exists('woocommerceVersion',$sent));
    assert_same('TS-ABCD-EFGH',$sent['pairingCode']);
});
test_case('valid pairing stores the platform connector token and integration id',function(){
    [$c,$r,$o]=cc_pair(cc_pair_ok_body(array('integrationAccountId'=>'{3F2504E0-4F89-41D3-9A0C-0305E82C3301}')));
    assert_true($r['ok']);
    assert_same(str_repeat('ab',32),$o['integration_token']);
    assert_same(CC_GUID,$o['integration_account_id']);
    assert_same('BOT-KEY',$o['api_key']);
    assert_same('1',$o['setup_completed']);
});
test_case('pairing without connectorToken fails and never keeps the local token as if paired',function(){
    foreach(array(array(),array('connectorToken'=>''),array('connectorToken'=>null),array('connectorToken'=>"bad token with spaces"),array('connectorToken'=>str_repeat('a',300))) as $i=>$over){
        $body=cc_pair_ok_body($over); if(array_key_exists('connectorToken',$over)&&$over['connectorToken']===null) unset($body['connectorToken']); if($i===0) unset($body['connectorToken']);
        [$c,$r,$o]=cc_pair($body);
        assert_false($r['ok'],"case $i"); assert_same('invalid_pairing_payload',$r['error'],"case $i");
        assert_same('LOCAL-ONLY',$o['integration_token'],"case $i"); assert_same('0',$o['setup_completed'],"case $i"); assert_same('',$o['integration_account_id'],"case $i");
    }
});
test_case('pairing without a valid integration GUID fails closed',function(){
    foreach(array('', 'not-a-guid', '00000000-0000-0000-0000-000000000000', '3f2504e0-4f89-41d3-9a0c-0305e82c33', 42) as $bad){
        [$c,$r,$o]=cc_pair(cc_pair_ok_body(array('integrationAccountId'=>$bad)));
        assert_false($r['ok'],var_export($bad,true)); assert_same('invalid_pairing_payload',$r['error']); assert_same('0',$o['setup_completed']);
    }
    [$c,$r,$o]=cc_pair(cc_pair_ok_body(array('integrationAccountId'=>array('x'))));
    assert_false($r['ok']); assert_same('invalid_pairing_payload',$r['error']);
});
test_case('integration id normalization accepts only real GUIDs',function(){
    assert_same(CC_GUID,MetisBot_AI_Connector::normalize_integration_id(' '.strtoupper(CC_GUID).' '));
    assert_same(CC_GUID,MetisBot_AI_Connector::normalize_integration_id('{'.CC_GUID.'}'));
    foreach(array(null,array(),'','x','00000000-0000-0000-0000-000000000000',CC_GUID.'0','g'.substr(CC_GUID,1)) as $bad){ assert_same('',MetisBot_AI_Connector::normalize_integration_id($bad)); }
});
test_case('pairing errors are mapped to explicit kinds with Retry-After',function(){
    $cases=array(
        array(404,array('ok'=>false,'error'=>'pairing_not_available'),'pairing_closed'),
        array(400,array('ok'=>false,'error'=>'invalid_pairing_code'),'code_invalid'),
        array(404,array('ok'=>false,'error'=>'pairing_code_not_found'),'code_invalid'),
        array(409,array('ok'=>false,'error'=>'pairing_code_already_used'),'code_used'),
        array(400,array('ok'=>false,'error'=>'integration_bot_not_ready'),'bot_not_ready'),
        array(503,array('ok'=>false,'error'=>'pairing_capabilities_unavailable'),'platform_busy'),
        array(500,'<html>oops</html>','platform_busy'),
        array(404,'','pairing_closed'),
        array(418,array('ok'=>false,'error'=>'something_new'),'unknown'),
    );
    foreach($cases as $case){ [$c,$r]=cc_pair($case[1],$case[0]); assert_false($r['ok']); assert_same('remote_failure',$r['error']); assert_same($case[2],$r['remote_error'],(string)$case[0]); }
    [$c,$r]=cc_pair(array('ok'=>false,'error'=>'pairing_code_rate_limited','retryAfterSeconds'=>42),429);
    assert_same('rate_limited',$r['remote_error']); assert_same(42,$r['retry_after']);
    [$c,$r]=cc_pair(array('ok'=>false,'error'=>'pairing_ip_rate_limited'),429,array('Retry-After'=>'17'));
    assert_same(17,$r['retry_after']);
    [$c,$r]=cc_pair(array('ok'=>false,'retryAfterSeconds'=>999999),429);
    assert_same(3600,$r['retry_after']);
});
test_case('pairing failures never touch the transport circuit breaker',function(){
    for($i=0;$i<6;$i++){ cc_pair(array('ok'=>false,'error'=>'pairing_rate_limit_unavailable'),503); }
    $state=MetisBot_AI_Circuit_Breaker::get_state();
    assert_same('closed',$state['state']); assert_same(0,(int)$state['failureStreak']);
    $gate=MetisBot_AI_Circuit_Breaker::before_request(); assert_true($gate['allowed']);
});
test_case('signed webhook carries the integration id and attempt headers',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $payload=array('event'=>'wordpress.content.updated','cursor'=>5,'sent_at_gmt'=>'2026-12-01T00:00:00+00:00','content'=>array('id'=>9));
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array($payload,3));
    assert_true($r['success']);
    $call=end($GLOBALS['wp_remote_calls']); $h=$call['args']['headers'];
    assert_same(CC_GUID,$h['X-MetisBot-Integration-Id']); assert_same('3',$h['X-MetisBot-Attempt']);
    assert_same(metisbot_test_v2_signature($call['url'],$h,$call['args']['body']),$h['X-MetisBot-Signature-V2']);
    assert_false(array_key_exists('X-MetisBot-Signature',$h),'protocol 1 is retired: no v1 signature');
});
test_case('signed calls refuse to send without an integration id',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('integration_account_id'=>'','self_runner_enabled'=>'0','remote_health_url'=>'https://metisbot.ir/api/integrations/wordpress/health'));
    $before=count($GLOBALS['wp_remote_calls']);
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'wordpress.content.updated','cursor'=>1),1));
    assert_false($r['success']); assert_false($r['retryable']); assert_same($before,count($GLOBALS['wp_remote_calls']));
    $c=metisbot_test_connector();
    $res=invoke_private($c,'post_signed_payload_result',array('health',array('event'=>'wordpress.connector.health')));
    assert_false($res['success']); assert_same($before,count($GLOBALS['wp_remote_calls']));
});
test_case('health and log signed calls carry the integration id header',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('remote_logging_enabled'=>'1','remote_log_url'=>'https://metisbot.ir/api/integrations/wordpress/logs'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $c=metisbot_test_connector();
    $res=invoke_private($c,'post_signed_payload_result',array('remote_log',array('event'=>'wordpress.connector.log')));
    assert_true($res['success']);
    $call=end($GLOBALS['wp_remote_calls']); assert_same(CC_GUID,$call['args']['headers']['X-MetisBot-Integration-Id']);
});
test_case('retried webhook bodies are byte-identical for the same cursor',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'));
    $bodies=array(); $n=0;
    $GLOBALS['wp_remote_handler']=function($u,$a)use(&$bodies,&$n){ $bodies[]=$a['body']; $n++; return metisbot_test_http_response($n===1?503:200,'{}'); };
    $payload=array('event'=>'wordpress.content.updated','cursor'=>7,'sent_at_gmt'=>'2026-12-01T10:00:00+00:00','content'=>array('id'=>7));
    $GLOBALS['wpdb']->seedQueue(array('id'=>1,'event_cursor'=>7,'dedupe_key'=>'wordpress_content:7','event_name'=>'wordpress.content.updated','object_type'=>'wordpress_content','object_id'=>7,'status'=>'processing','attempts'=>1,'payload'=>json_encode($payload)));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'wordpress_content:7','last_cursor'=>7,'status'=>'sending'));
    invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($GLOBALS['wpdb']->queue[0]));
    $row=$GLOBALS['wpdb']->queue[0]; $row['status']='processing'; $row['attempts']=2;
    invoke_private_static('MetisBot_AI_Webhook_Store','send_job',array($row));
    assert_count(2,$bodies); assert_same($bodies[0],$bodies[1]);
    $decoded=json_decode($bodies[0],true); assert_false(isset($decoded['queue']['attempt'])); assert_same('2026-12-01T10:00:00+00:00',$decoded['sent_at_gmt']);
});
test_case('platform drop reasons cover plan 403s and unusable payloads but not credential 403s',function(){
    $r=fn($code,$body)=>MetisBot_AI_Platform::drop_reason(metisbot_test_http_response($code,wp_json_encode($body)));
    assert_same('invalid_connector_payload',$r(422,array('ok'=>false,'error'=>'invalid_connector_payload','action'=>'drop')));
    assert_same('integration_disabled',$r(409,array('ok'=>false,'error'=>'integration_disabled','action'=>'drop')));
    assert_same('webhook_feature_not_in_plan',$r(403,array('ok'=>false,'error'=>'webhook_feature_not_in_plan','action'=>'upgrade_or_enable_addon')));
    assert_same('webhook_subscription_required',$r(403,array('ok'=>false,'error'=>'webhook_subscription_required','action'=>'activate_subscription')));
    assert_same('',$r(403,array('ok'=>false,'error'=>'invalid_signature')));
    assert_same('',$r(401,array('ok'=>false,'error'=>'webhook_feature_not_in_plan')));
    assert_same('',$r(422,array('ok'=>false,'error'=>'invalid_connector_payload')));
    assert_same('',$r(200,array('ok'=>true,'error'=>'integration_disabled','action'=>'drop')));
    assert_same('',MetisBot_AI_Platform::drop_reason(new WP_Error('x','y')));
    assert_same('',MetisBot_AI_Platform::drop_reason(metisbot_test_http_response(403,'not json')));
});
test_case('plan 403 webhook answers are dropped, not recorded as authentication failures',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('self_runner_enabled'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(403,wp_json_encode(array('ok'=>false,'error'=>'webhook_feature_not_in_plan','action'=>'upgrade_or_enable_addon')));
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'product.updated','cursor'=>1),1));
    assert_true($r['success']); assert_same('webhook_feature_not_in_plan',$r['platformDropReason']);
    $snap=MetisBot_AI_Runtime_Diagnostics::snapshot(); assert_true(!isset($snap['connection']['state']) || $snap['connection']['state']!=='auth_failed');
});
test_case('pages without terms send taxonomies as a JSON object',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('capabilities'=>array('wordpress_content'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))));
    $p=metisbot_test_wp_post(31,'page','publish','About','<p>Hi</p>');
    $r=invoke_private(metisbot_test_connector(),'map_wordpress_content_for_ai',array($p));
    assert_true(is_array($r)); assert_true(is_object($r['taxonomies']));
    $json=wp_json_encode($r); assert_contains('"taxonomies":{}',$json);
});
test_case('password-protected posts are never learned and are removed when protected',function(){
    metisbot_test_reset_all(); metisbot_test_options(array('wordpress_sync_enabled'=>'1','capabilities'=>array('wordpress_content'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))));
    $c=metisbot_test_connector();
    $p=metisbot_test_wp_post(32,'post','publish','Secret','<p>members only</p>'); $p->post_password='pw';
    assert_same(null,invoke_private($c,'map_wordpress_content_for_ai',array($p)));
    $del=invoke_private($c,'map_wordpress_content_for_ai',array($p,true));
    assert_true(is_array($del)); assert_same('',$del['content']); assert_same('',$del['excerpt']);
    assert_true(invoke_private($c,'effective_wordpress_content_enabled',array()),'fixture must enable WordPress content sync');
    {
        $c->handle_wordpress_content_transition('publish','publish',$p);
        $q=$GLOBALS['wpdb']->queue; assert_count(1,$q); assert_same('wordpress.content.deleted',$q[0]['event_name']);
        assert_false(strpos($q[0]['payload'],'members only'));
    }
});
test_case('modified_gmt is real UTC time',function(){
    metisbot_test_reset_all(); metisbot_test_options();
    $p=metisbot_test_wp_post(33,'post','publish'); $p->post_modified_gmt='2026-11-30 20:30:00';
    $r=invoke_private(metisbot_test_connector(),'map_wordpress_content_for_ai',array($p));
    assert_same(strtotime('2026-11-30 20:30:00 UTC'),strtotime($r['modified_gmt']));
});
test_case('content cleanup removes block comments and shortcode tags but keeps their text',function(){
    $in="<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->[et_pb_section][et_pb_text admin_label=\"T\"]<p>Divi text</p>[/et_pb_text][/et_pb_section][vc_row][vc_column_text]قیمت ۴۲[/vc_column_text][/vc_row] [gallery ids=\"1,2\"] [1] footnote";
    $out=MetisBot_AI_Connector::clean_content_for_ai($in);
    assert_false(strpos($out,'wp:paragraph')); assert_false(strpos($out,'[et_pb')); assert_false(strpos($out,'[vc_')); assert_false(strpos($out,'[gallery'));
    assert_contains('<p>Hello</p>',$out); assert_contains('Divi text',$out); assert_contains('قیمت ۴۲',$out); assert_contains('[1] footnote',$out);
    assert_same('',MetisBot_AI_Connector::clean_content_for_ai(array('x')));
});
test_case('Elementor text is extracted from widget settings and preferred when richer',function(){
    $data=array(array('elType'=>'section','elements'=>array(array('elType'=>'widget','widgetType'=>'heading','settings'=>array('title'=>'خدمات ما','link'=>array('url'=>'https://x.test'))),array('elType'=>'widget','widgetType'=>'text-editor','settings'=>array('editor'=>'<p>ارسال رایگان برای سفارش بالای یک میلیون</p>','_css_classes'=>'x','typography_font_size'=>'16px')),array('elType'=>'widget','widgetType'=>'accordion','settings'=>array('tabs'=>array(array('tab_title'=>'زمان ارسال؟','tab_content'=>'دو روز کاری')))))));
    $text=MetisBot_AI_Connector::elementor_text_from_data(wp_json_encode($data));
    foreach(array('خدمات ما','ارسال رایگان برای سفارش بالای یک میلیون','زمان ارسال؟','دو روز کاری') as $needle){ assert_contains($needle,$text); }
    assert_false(strpos($text,'https://x.test')); assert_false(strpos($text,'16px'));
    assert_same('',MetisBot_AI_Connector::elementor_text_from_data('not json'));
    assert_same('',MetisBot_AI_Connector::elementor_text_from_data(null));
    $chosen=MetisBot_AI_Connector::clean_content_for_ai('<p>short</p>',$text); assert_contains('دو روز کاری',$chosen);
    $kept=MetisBot_AI_Connector::clean_content_for_ai('<p>'.str_repeat('long body ',200).'</p>','<p>tiny</p>'); assert_contains('long body',$kept);
    metisbot_test_reset_all(); metisbot_test_options();
    $p=metisbot_test_wp_post(34,'page','publish','Home','<p>x</p>');
    $GLOBALS['wp_post_meta'][34]['_elementor_edit_mode']='builder'; $GLOBALS['wp_post_meta'][34]['_elementor_data']=wp_json_encode($data);
    $r=invoke_private(metisbot_test_connector(),'map_wordpress_content_for_ai',array($p));
    assert_contains('دو روز کاری',$r['content']);
});
test_case('private helpers behind password, length and Elementor checks behave',function(){
    metisbot_test_reset_all(); metisbot_test_options(); $c=metisbot_test_connector();
    $p=metisbot_test_wp_post(40,'post','publish');
    assert_false(invoke_private($c,'is_password_protected_post',array($p))); $p->post_password='x'; assert_true(invoke_private($c,'is_password_protected_post',array($p)));
    assert_false(invoke_private($c,'is_password_protected_post',array(null)));
    assert_same(3,invoke_private_static('MetisBot_AI_Connector','text_length',array('سلام'))-1);
    assert_same('',invoke_private($c,'elementor_text_for_post',array($p)));
    $GLOBALS['wp_post_meta'][40]['_elementor_edit_mode']='builder'; $GLOBALS['wp_post_meta'][40]['_elementor_data']=wp_json_encode(array(array('settings'=>array('title'=>'Hi'))));
    assert_same('<p>Hi</p>',invoke_private($c,'elementor_text_for_post',array($p)));
});
exit(run_registered_tests());
