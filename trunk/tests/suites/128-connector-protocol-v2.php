<?php
/**
 * Connector protocol 2 (#449): HKDF inbound/outbound keys, the scoped v2 signature
 * (method, path, integration id, timestamp, nonce, body hash), and only the outbound key
 * accepted on the plugin's REST routes. Protocol 1 is retired (security Q6, 16 Dec 2026):
 * no v1 signature is ever sent and the token itself is refused.
 * The vectors are the ones the MetisBot backend pins in its WordPress regression suite
 * (WordPressConnectorBehaviour.ProtocolV2KeysAndSignatureMatchThePluginVectors).
 * PHP 7.4 compatible.
 */
require_once __DIR__.'/../harness/load-plugin.php';

const PV2_TOKEN = 'fake-token-vector';
const PV2_INBOUND = 'd766c43e9dede8e72290c3f3915a4a5dfc944d8da6eb4ce2868d5e1552b63c6b';
const PV2_OUTBOUND = '76c2eab06a1616d5ba1c17a09d9cb9e7173004622c3c367eb784c128ff7d2e57';
const PV2_SIGNATURE = 'v2=2542dee12d72e971c3c3d348b85b88aae54620674dc6d4a703c20e31032f430f';
const PV2_ID = '0b5e8f2a-9c1d-4e7f-8a6b-3c2d1e0f9a8b';
const PV2_URL = 'https://metisbot.ir/api/integrations/wordpress/webhooks';
const PV2_BODY = '{"event":"wordpress.content.updated","id":42}';
const PV2_NONCE = '00112233445566778899aabbccddeeff';

function pv2_reset(){ metisbot_test_reset_all(); }

test_case('protocol v2 keys and signature match the backend vectors',function(){pv2_reset();
    assert_same(PV2_INBOUND,bin2hex(MetisBot_AI_Platform::protocol_key(PV2_TOKEN,MetisBot_AI_Platform::PROTOCOL_INBOUND_INFO)));
    assert_same(PV2_OUTBOUND,MetisBot_AI_Platform::outbound_key(PV2_TOKEN));
    assert_same(PV2_OUTBOUND,MetisBot_AI_Platform::outbound_key(' '.PV2_TOKEN.' '),'the token is trimmed like the backend trims it');
    $headers=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID,'1765200000',PV2_NONCE);
    assert_same(PV2_SIGNATURE,$headers['X-MetisBot-Signature-V2']);
    assert_same(PV2_NONCE,$headers['X-MetisBot-Nonce']);
    assert_same('2',$headers['X-MetisBot-Protocol']);
    assert_same('1765200000',$headers['X-MetisBot-Timestamp']);
    assert_false(array_key_exists('X-MetisBot-Signature',$headers),'protocol 1 is retired: no v1 signature, even before MetisBot confirmed protocol 2');
    assert_true(PV2_INBOUND!==PV2_OUTBOUND,'the two directions use different keys');
    assert_same('',MetisBot_AI_Platform::protocol_key('',MetisBot_AI_Platform::PROTOCOL_INBOUND_INFO));
    assert_same('',MetisBot_AI_Platform::protocol_key(array('x'),MetisBot_AI_Platform::PROTOCOL_INBOUND_INFO));
    assert_same('',MetisBot_AI_Platform::protocol_key(PV2_TOKEN,''));
    assert_same('',MetisBot_AI_Platform::outbound_key(''));
});

test_case('protocol v2 canonical string binds method, path, id, timestamp, nonce and body hash',function(){pv2_reset();
    $c=MetisBot_AI_Platform::protocol_canonical_string('post','https://metisbot.ir/API/Integrations/WordPress/Webhooks?x=1',strtoupper(PV2_ID),'1765200000',PV2_NONCE,PV2_BODY);
    assert_same("v2\nPOST\n/api/integrations/wordpress/webhooks\n".PV2_ID."\n1765200000\n".PV2_NONCE."\n".hash('sha256',PV2_BODY),$c);
    $base=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID,'1765200000',PV2_NONCE)['X-MetisBot-Signature-V2'];
    foreach(array(
        array('https://metisbot.ir/api/integrations/wordpress/logs',PV2_BODY,PV2_ID,'1765200000',PV2_NONCE),
        array(PV2_URL,PV2_BODY.' ',PV2_ID,'1765200000',PV2_NONCE),
        array(PV2_URL,PV2_BODY,'3f2504e0-4f89-41d3-9a0c-0305e82c3301','1765200000',PV2_NONCE),
        array(PV2_URL,PV2_BODY,PV2_ID,'1765200001',PV2_NONCE),
        array(PV2_URL,PV2_BODY,PV2_ID,'1765200000','00112233445566778899aabbccddeef0'),
    ) as $i=>$case){
        $other=MetisBot_AI_Platform::signed_headers($case[0],$case[1],PV2_TOKEN,$case[2],$case[3],$case[4])['X-MetisBot-Signature-V2'];
        assert_true($other!==$base,"case $i changes the signature");
    }
    assert_same("v2\n\n\n\n\n\n".hash('sha256',''),MetisBot_AI_Platform::protocol_canonical_string(array(),array(),array(),array(),array(),array()),'non-scalars become empty parts without warnings');
});

test_case('protocol v2 nonce is fresh random hex for every request unless a valid test nonce is given',function(){pv2_reset();
    $a=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID);
    $b=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID);
    assert_matches('/^[0-9a-f]{32}$/',$a['X-MetisBot-Nonce']);
    assert_true($a['X-MetisBot-Nonce']!==$b['X-MetisBot-Nonce'],'two requests never share a nonce');
    assert_matches('/^\d+$/',$a['X-MetisBot-Timestamp']);
    $bad=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID,'1765200000','NOT-HEX');
    assert_matches('/^[0-9a-f]{32}$/',$bad['X-MetisBot-Nonce'],'a malformed nonce is replaced by a random one');
});

test_case('protocol v2 confirmation is recorded, a 401 forgets it, and no state ever brings v1 back',function(){pv2_reset();
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol());
    assert_false(array_key_exists('X-MetisBot-Signature',MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID)),'unconfirmed: still v2 only');
    MetisBot_AI_Platform::note_protocol(metisbot_test_http_response(200,'{}'));
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol(),'an answer without the header confirms nothing');
    MetisBot_AI_Platform::note_protocol(metisbot_test_http_response(200,'{}',array('X-MetisBot-Protocol'=>'2')));
    assert_same(2,MetisBot_AI_Platform::confirmed_protocol());
    $h=MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID,'1765200000',PV2_NONCE);
    assert_false(array_key_exists('X-MetisBot-Signature',$h),'after confirmation only v2 is sent');
    assert_same(PV2_SIGNATURE,$h['X-MetisBot-Signature-V2']);
    MetisBot_AI_Platform::note_protocol(metisbot_test_http_response(429,'{}'));
    assert_same(2,MetisBot_AI_Platform::confirmed_protocol(),'a rate limit keeps the confirmation');
    MetisBot_AI_Platform::note_protocol(new WP_Error('x','down'));
    MetisBot_AI_Platform::note_protocol('not-a-response');
    assert_same(2,MetisBot_AI_Platform::confirmed_protocol(),'transport errors keep the confirmation');
    MetisBot_AI_Platform::note_protocol(metisbot_test_http_response(401,'{"ok":false,"error":"invalid_signature"}'));
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol(),'a 401 forgets the confirmation');
    assert_false(array_key_exists('X-MetisBot-Signature',MetisBot_AI_Platform::signed_headers(PV2_URL,PV2_BODY,PV2_TOKEN,PV2_ID)),'after a 401 the plugin still never falls back to v1');
});

test_case('protocol v2 pairing sends connectorProtocol 2 and remembers the answered protocol',function(){pv2_reset();
    metisbot_test_options(array('pairing_code'=>'TS-ABCD-EFGH','integration_token'=>'LOCAL-ONLY','integration_account_id'=>'','setup_completed'=>'0'));
    $c=metisbot_test_connector();
    $ok=array('ok'=>true,'apiKey'=>'BOT-KEY','integrationAccountId'=>PV2_ID,'connectorToken'=>str_repeat('ab',32),'connectorProtocol'=>2,'webhookUrl'=>PV2_URL,'remoteLogUrl'=>'https://metisbot.ir/api/integrations/wordpress/logs','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health');
    $GLOBALS['wp_remote_handler']=function($u,$a)use($ok){return metisbot_test_http_response(200,wp_json_encode($ok));};
    $r=invoke_private($c,'resolve_pairing_code',array(invoke_private($c,'get_options')));
    assert_true($r['ok']);
    // Pairing also sends its first health report right away (metisbot-ai#16), so pick the pairing exchange itself.
    $pairing=array_values(array_filter($GLOBALS['wp_remote_calls'],fn($call)=>strpos((string)$call['url'],'/pairing/exchange')!==false));
    assert_count(1,$pairing);
    $sent=json_decode($pairing[0]['args']['body'],true);
    assert_same(2,$sent['connectorProtocol']);
    assert_same(2,MetisBot_AI_Platform::confirmed_protocol(),'a pairing answered with protocol 2 is confirmed at once');
    MetisBot_AI_Platform::remember_pairing_protocol(1);
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol(),'an older server (no or another protocol) starts again unconfirmed');
    MetisBot_AI_Platform::remember_pairing_protocol(array(2));
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol());
});

test_case('protocol v2 signed webhook, health and log carry only the v2 signature and record the confirmation',function(){pv2_reset();
    metisbot_test_options(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0','remote_logging_enabled'=>'1','remote_log_url'=>'https://metisbot.ir/api/integrations/wordpress/logs'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $r=invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'wordpress.content.updated','cursor'=>5),1));
    assert_true($r['success']);
    $call=end($GLOBALS['wp_remote_calls']); $h=$call['args']['headers'];
    $canonical=MetisBot_AI_Platform::protocol_canonical_string('POST',$call['url'],$h['X-MetisBot-Integration-Id'],$h['X-MetisBot-Timestamp'],$h['X-MetisBot-Nonce'],$call['args']['body']);
    assert_same('v2='.hash_hmac('sha256',$canonical,MetisBot_AI_Platform::protocol_key('test-token',MetisBot_AI_Platform::PROTOCOL_INBOUND_INFO)),$h['X-MetisBot-Signature-V2']);
    assert_false(array_key_exists('X-MetisBot-Signature',$h),'protocol 1 is retired: no v1 signature before confirmation either');
    assert_same(1,MetisBot_AI_Platform::confirmed_protocol());

    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}',array('X-MetisBot-Protocol'=>'2'));
    $c=metisbot_test_connector();
    $res=invoke_private($c,'post_signed_payload_result',array('remote_log',array('event'=>'wordpress.connector.log')));
    assert_true($res['success']);
    assert_same(2,MetisBot_AI_Platform::confirmed_protocol(),'the log answer confirmed protocol 2');
    invoke_private_static('MetisBot_AI_Webhook_Store','post_signed_webhook',array(array('event'=>'wordpress.content.updated','cursor'=>6),1));
    $h=end($GLOBALS['wp_remote_calls'])['args']['headers'];
    assert_false(array_key_exists('X-MetisBot-Signature',$h),'confirmed: the next webhook is v2 only');
    assert_true(isset($h['X-MetisBot-Signature-V2'],$h['X-MetisBot-Nonce']));
});

test_case('protocol v2 REST routes accept only the outbound key, never the token itself',function(){pv2_reset();
    metisbot_test_options(array('integration_token'=>PV2_TOKEN));
    $c=metisbot_test_connector();
    $check=function($key,$bearer=false) use ($c){ $r=new WP_REST_Request('GET','/metisbot/v1/status'); if($bearer){$r->set_header('authorization','Bearer '.$key);}else{$r->set_header('x-metisbot-key',$key);} return $c->rest_token_permission_check($r); };
    assert_true($check(PV2_OUTBOUND)===true,'the outbound key (protocol 2)');
    assert_true($check(PV2_OUTBOUND,true)===true,'the outbound key as a bearer token');
    $raw=$check(PV2_TOKEN);
    assert_instance_of('WP_Error',$raw,'security Q6: the token itself (protocol 1) is refused');
    assert_same(401,$raw->get_error_data()['status']);
    assert_instance_of('WP_Error',$check(PV2_TOKEN,true),'security Q6: the token itself is refused as a bearer token too');
    assert_false(MetisBot_AI_Platform::connector_key_matches(PV2_TOKEN,PV2_TOKEN),'the token never matches itself');
    foreach(array(PV2_INBOUND,strtoupper(PV2_OUTBOUND),substr(PV2_OUTBOUND,0,63),PV2_OUTBOUND.'0','x') as $bad){ assert_instance_of('WP_Error',$check($bad),$bad); }
    assert_true(MetisBot_AI_Platform::connector_key_matches(PV2_TOKEN,' '.PV2_OUTBOUND.' '));
    assert_false(MetisBot_AI_Platform::connector_key_matches('',PV2_OUTBOUND));
    assert_false(MetisBot_AI_Platform::connector_key_matches(PV2_TOKEN,''));
    assert_false(MetisBot_AI_Platform::connector_key_matches(array(PV2_TOKEN),PV2_TOKEN));
});

test_case('security Q6: the self-runner kick carries the outbound key, never the token, and the route accepts it',function(){pv2_reset();
    metisbot_test_options(array('integration_token'=>PV2_TOKEN,'self_runner_enabled'=>'1','self_runner_min_interval_seconds'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}');
    $r=MetisBot_AI_Webhook_Store::kick_self_runner('event',true);
    assert_same('dispatched',$r['status']);
    $kick=end($GLOBALS['wp_remote_calls']);
    assert_same(PV2_OUTBOUND,$kick['args']['headers']['X-MetisBot-Key']);
    assert_not_contains(PV2_TOKEN,wp_json_encode($kick),'the token never leaves the site on the self-runner kick');
    $c=metisbot_test_connector();
    $req=new WP_REST_Request('POST','/metisbot/v1/worker/run'); $req->set_header('x-metisbot-key',$kick['args']['headers']['X-MetisBot-Key']);
    assert_true($c->rest_token_permission_check($req)===true,'the worker route accepts the kick');
});

exit(run_registered_tests());
