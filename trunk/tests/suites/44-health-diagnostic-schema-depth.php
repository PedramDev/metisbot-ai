<?php
require_once __DIR__.'/../harness/load-plugin.php';
function hd_reset($overrides=array()){metisbot_test_reset_all();return array(metisbot_test_connector(),metisbot_test_options($overrides));}
function hd_req($route){$r=new WP_REST_Request('GET',$route);$r->set_header('x-metisbot-key','test-token');return $r;}

test_case('health response has stable top-level schema and every check has scalar fields',function(){
    [$c,$o]=hd_reset(array('api_key'=>'BOT'));
    $d=$c->rest_health(hd_req('/metisbot/v1/health'))->get_data();
    foreach(array('ok','plugin','version','site_url','time_gmt','deep','environment','compatibility_risks','platform_subscription_status','capabilities','connector_policy','effective_sync','initial_sync','webhook_event_subscriptions','queue_status','runtime_diagnostics','circuit_breaker','build_integrity','last_health_report_gmt','next_health_report_gmt','checks') as $k)assert_array_has_key($k,$d,$k);
    assert_true(is_bool($d['ok'])); assert_true(is_bool($d['deep']));
    foreach(array('environment','compatibility_risks','platform_subscription_status','capabilities','connector_policy','effective_sync','initial_sync','webhook_event_subscriptions','queue_status','runtime_diagnostics','circuit_breaker','build_integrity','checks') as $k)assert_true(is_array($d[$k]),$k);
    assert_true(count($d['checks'])>=10);
    foreach($d['checks'] as $check){assert_true(is_array($check));foreach(array('label','status','message') as $k){assert_array_has_key($k,$check);assert_true(is_string($check[$k]),$k);}assert_true(in_array($check['status'],array('pass','warn','fail'),true));}
});

test_case('health normalizes corrupt persisted containers instead of exporting object or scalar garbage',function(){
    [$c,$o]=hd_reset();
    $o['last_platform_status']=(object)array('bad'=>1);$o['capabilities']='broken';$o['remote_policy']=(object)array('bad'=>1);$o['last_health_report_gmt']=array('bad');
    metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);metisbot_test_set_owned('metisbot_ai_initial_sync_state',(object)array('bad'=>1),false);
    $d=$c->rest_health(hd_req('/metisbot/v1/health'))->get_data();
    foreach(array('platform_subscription_status','capabilities','connector_policy','initial_sync') as $k)assert_true(is_array($d[$k]),$k);
    assert_true(is_string($d['last_health_report_gmt']));
    assert_not_contains('bad',wp_json_encode(array($d['platform_subscription_status'],$d['capabilities'],$d['connector_policy'],$d['initial_sync'])));
});

test_case('diagnostic response has stable schema redacted credentials and bounded recent logs',function(){
    [$c,$o]=hd_reset(array('api_key'=>'APISECRET','integration_token'=>'TOKSECRET','pairing_code'=>'PAIRSECRET'));
    $logs=array();for($i=0;$i<35;$i++)$logs[]=array('time_gmt'=>gmdate('c'),'level'=>'info','message'=>'Bearer HISTSECRET','context'=>array('authorization'=>'Bearer HISTSECRET','n'=>$i),'site_url'=>home_url('/'),'plugin_version'=>MetisBot_AI_Connector::VERSION);
    metisbot_test_set_owned(MetisBot_AI_Connector::LOG_OPTION,$logs,false);
    $d=$c->rest_diagnostic(hd_req('/metisbot/v1/diagnostic'))->get_data();
    foreach(array('plugin','site','environment','runtime_diagnostics','circuit_breaker','build_integrity','settings','endpoints','health','recent_logs','generated_at_gmt') as $k)assert_array_has_key($k,$d,$k);
    foreach(array('plugin','site','environment','runtime_diagnostics','circuit_breaker','build_integrity','settings','endpoints','health','recent_logs') as $k)assert_true(is_array($d[$k]),$k);
    assert_count(20,$d['recent_logs']);
    $json=wp_json_encode($d);foreach(array('APISECRET','TOKSECRET','PAIRSECRET','HISTSECRET') as $s)assert_not_contains($s,$json,$s);
    assert_same('[redacted]',$d['settings']['api_key']);assert_same('[redacted]',$d['settings']['integration_token']);assert_same('[redacted]',$d['settings']['pairing_code']);
});

test_case('diagnostic endpoint list is fixed to local WordPress REST URLs and never emits platform credentials',function(){
    [$c,$o]=hd_reset(array('api_key'=>'BOTKEY'));
    $d=$c->rest_diagnostic(hd_req('/metisbot/v1/diagnostic'))->get_data();
    assert_same(array('status','health','products','diagnostic'),array_keys($d['endpoints']));
    foreach($d['endpoints'] as $url){assert_contains('shop.example.test',$url);assert_not_contains('apiKey=',$url);assert_not_contains('BOTKEY',$url);}
});

test_case('products collection response always uses array body and no-cache pagination headers',function(){
    [$c,$o]=hd_reset(); metisbot_test_wp_post(101,'product');$GLOBALS['wc_products'][101]=new WC_Product(101);$GLOBALS['wp_query_ids']=array(101);$GLOBALS['wp_query_found_posts']=1;$GLOBALS['wp_query_max_pages']=1;
    $r=hd_req('/metisbot/v1/products');$out=$c->rest_products($r);assert_instance_of('WP_REST_Response',$out);assert_true(is_array($out->get_data()));assert_count(1,$out->get_data());
    foreach(array('X-WP-Total','X-WP-TotalPages','X-MetisBot-Skipped','Cache-Control') as $h)assert_array_has_key($h,$out->headers,$h);
    assert_same('no-store, no-cache, must-revalidate, max-age=0',$out->headers['Cache-Control']);
});

test_case('single product response is object-like array and no-cache while missing product remains typed error',function(){
    [$c,$o]=hd_reset();metisbot_test_wp_post(111,'product');$GLOBALS['wc_products'][111]=new WC_Product(111);$r=hd_req('/metisbot/v1/products/111');$r->set_param('id',111);$out=$c->rest_product($r);assert_instance_of('WP_REST_Response',$out);assert_true(is_array($out->get_data()));assert_same(111,$out->get_data()['id']);assert_same('no-store, no-cache, must-revalidate, max-age=0',$out->headers['Cache-Control']);
    $r->set_param('id',999);$e=$c->rest_product($r);assert_instance_of('WP_Error',$e);assert_same('metisbot_ai_product_not_found',$e->get_error_code());assert_same(404,$e->get_error_data()['status']);
});

test_case('order response is stable mapped array and all request failures remain typed WP errors',function(){
    [$c,$o]=hd_reset();$GLOBALS['wc_orders'][201]=new WC_Order(201,array('email'=>'a@example.test','phone'=>'123','key'=>'wc_key_201'));
    $r=hd_req('/metisbot/v1/orders/201');$r->set_param('id',201);$r->set_param('customer','a@example.test');$out=$c->rest_order($r);assert_instance_of('WP_REST_Response',$out);assert_true(is_array($out->get_data()));assert_same(201,$out->get_data()['order_id']);assert_same('no-store, no-cache, must-revalidate, max-age=0',$out->headers['Cache-Control']);
    foreach(array(array(0,'x','metisbot_ai_order_bad_request',400),array(999,'x','metisbot_ai_order_not_found',404),array(201,'wrong','metisbot_ai_order_forbidden',403)) as $case){$q=hd_req('/x');$q->set_param('id',$case[0]);$q->set_param('customer',$case[1]);$e=$c->rest_order($q);assert_same($case[2],$e->get_error_code());assert_same($case[3],$e->get_error_data()['status']);}
});

test_case('webhook queue status and worker responses are arrays with no-cache contract',function(){
    [$c,$o]=hd_reset();$s=$c->rest_webhook_queue_status(hd_req('/metisbot/v1/webhooks/status'));assert_instance_of('WP_REST_Response',$s);assert_true(is_array($s->get_data()));assert_true($s->get_data()['ok']);assert_true(is_array($s->get_data()['webhooks']));assert_same('no-store, no-cache, must-revalidate, max-age=0',$s->headers['Cache-Control']);
    $r=hd_req('/metisbot/v1/worker/run');$r->set_param('source','schema-test');$w=$c->rest_webhook_worker($r);assert_instance_of('WP_REST_Response',$w);assert_true(is_array($w->get_data()));assert_same('no-store, no-cache, must-revalidate, max-age=0',$w->headers['Cache-Control']);
});

exit(run_registered_tests());
