<?php
/**
 * 2.3.4 (gap 9 of TEST_GAPS_2026-12-15): stock written by WooCommerce itself, and MetisBot's rate limit.
 *
 * Lab proof (WooCommerce 11.3.1, real Store API checkouts): an order, a cancellation, a refund with restock and an
 * order edit write _stock with a direct SQL UPDATE (wc_update_product_stock -> data store update_product_stock), so no
 * *_post_meta hook fires. Only woocommerce_product_set_stock / woocommerce_variation_set_stock do. With "product
 * updated" (or "variation changed") switched off, 2.3.3 sent nothing for a sale.
 *
 * During the first sync of a large store MetisBot answers HTTP 429 above the plan's webhooks per minute. 2.3.3
 * counted 429 as a transport failure: three in a row opened the circuit (health reports paused too) and every
 * throttled delivery used an attempt, so products ended in the failed list.
 */
require_once __DIR__.'/../harness/load-plugin.php';

function ors_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'),$over));}
function ors_c(){return metisbot_test_connector();}
function ors_q(){return $GLOBALS['wpdb']->queue;}
function ors_product($id,$data=array()){metisbot_test_wp_post($id,'product','publish','Product '.$id);$p=new WC_Product($id,$data);$GLOBALS['wc_products'][$id]=$p;return $p;}
function ors_variation($id,$parent,$data=array()){metisbot_test_wp_post($id,'product_variation','publish','Variation '.$id);$p=new WC_Product_Variation($id,array_merge($data,array('parent_id'=>$parent)));$GLOBALS['wc_products'][$id]=$p;return $p;}
function ors_payload($row){return json_decode($row['payload'],true);}
function ors_seed_job($id){
    $payload=json_encode(array('event'=>'product.updated','cursor'=>$id,'product'=>array('id'=>$id,'name'=>'P'.$id)));
    $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>'product:'.$id,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$id,'status'=>'pending','attempts'=>0,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:'.$id,'last_cursor'=>$id,'status'=>'queued'));
}
function ors_row($id){foreach($GLOBALS['wpdb']->queue as $r)if((int)$r['id']===$id)return $r;return null;}
function ors_http_429($retry_after=null){$h=$retry_after===null?array():array('Retry-After'=>(string)$retry_after);return metisbot_test_http_response(429,'{"ok":false,"error":"webhook_rate_limited","retryAfterSeconds":'.(int)($retry_after??0).'}',$h);}

// ---- order stock (woocommerce_product_set_stock / woocommerce_variation_set_stock) ----

test_case('stock actions register once with priority 20 and one argument',function(){
    ors_reset();ors_c()->register_woocommerce_hooks();ors_c()->register_woocommerce_hooks();
    foreach(array('woocommerce_product_set_stock','woocommerce_variation_set_stock') as $hook){
        $found=array_values(array_filter($GLOBALS['wp_actions'][$hook]??array(),fn($a)=>is_array($a[1])&&$a[1][1]==='schedule_product_stock_webhook'));
        assert_count(1,$found,$hook);assert_same(20,$found[0][0],$hook);assert_same(1,$found[0][2],$hook);
    }
});

test_case('an order stock write without any meta hook queues product.stock_changed with the new quantity',function(){
    ors_reset();ors_c()->register_woocommerce_hooks();$p=ors_product(301,array('stock_quantity'=>3));
    do_action('woocommerce_product_set_stock',$p);
    $q=ors_q();assert_count(1,$q);
    assert_same('product.stock_changed',$q[0]['event_name']);assert_same('product:301',$q[0]['dedupe_key']);
    $payload=ors_payload($q[0]);assert_same(3,$payload['product']['stock_quantity']);
    assert_same('woo-set-stock-hook',json_decode(end($GLOBALS['wpdb']->logs)['context'],true)['source']);
});

test_case('a sale still reaches MetisBot when product updates are switched off (2.3.3 sent nothing)',function(){
    ors_reset(array('webhook_event_product_updated'=>'0'));$p=ors_product(302,array('stock_quantity'=>0,'stock_status'=>'outofstock'));
    ors_c()->schedule_product_updated_webhook(302); // woocommerce_update_product from $product->save(): off here
    assert_count(0,ors_q());
    ors_c()->schedule_product_stock_webhook($p);
    assert_count(1,ors_q());assert_same('outofstock',ors_payload(ors_q()[0])['product']['stock_status']);
});

test_case('the stock subscription switched off queues nothing',function(){
    ors_reset(array('webhook_event_stock_changed'=>'0'));
    assert_false(ors_c()->schedule_product_stock_webhook(ors_product(303)));assert_count(0,ors_q());
});

test_case('a variation stock write sends the parent as product.stock_changed even with variation updates off',function(){
    ors_reset(array('webhook_event_variation_changed'=>'0'));ors_c()->register_woocommerce_hooks();ors_product(310,array('type'=>'variable','children'=>array(311)));$v=ors_variation(311,310,array('stock_quantity'=>2));
    ors_c()->schedule_variation_updated_webhook(311); // woocommerce_update_product_variation: off here
    assert_count(0,ors_q());
    do_action('woocommerce_variation_set_stock',$v);
    $q=ors_q();assert_count(1,$q);assert_same('product.stock_changed',$q[0]['event_name']);assert_same(310,(int)$q[0]['object_id']);assert_same('product:310',$q[0]['dedupe_key']);
});

test_case('other variation events still travel as product.variation_changed',function(){
    ors_reset();ors_product(320);ors_variation(321,320);
    ors_c()->schedule_product_meta_webhook(1,321,'_custom','x');
    assert_same('product.variation_changed',ors_q()[0]['event_name']);
});

test_case('an admin stock edit firing the meta hook, the stock action and the update hook queues and sends exactly once',function(){
    ors_reset();$p=ors_product(330,array('stock_quantity'=>4));
    ors_c()->schedule_product_meta_webhook(1,330,'_stock','4');
    do_action('woocommerce_product_set_stock',$p);
    ors_c()->schedule_product_updated_webhook(330);
    assert_count(1,ors_q());assert_same('product.updated',ors_q()[0]['event_name']);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same(1,$r['sent']);assert_count(1,$GLOBALS['wp_remote_calls']);
    $body=json_decode($GLOBALS['wp_remote_calls'][0]['args']['body'],true);assert_same(4,$body['product']['stock_quantity']);
});

test_case('the stock handler accepts an id and rejects unknown, non-product and broken input',function(){
    ors_reset();ors_product(340);
    assert_true(ors_c()->schedule_product_stock_webhook(340));
    assert_false(ors_c()->schedule_product_stock_webhook(0));assert_false(ors_c()->schedule_product_stock_webhook(array(1)));
    metisbot_test_wp_post(341,'post','publish','Post');assert_false(ors_c()->schedule_product_stock_webhook(341));
    $broken=new class { public function get_id(){ throw new RuntimeException('corrupt'); } };
    assert_false(ors_c()->schedule_product_stock_webhook($broken));
    assert_count(1,ors_q());
});

// ---- MetisBot rate limit (HTTP 429) ----

test_case('the circuit treats 429 as a rate limit, never as a transport failure',function(){
    ors_reset();
    assert_true(MetisBot_AI_Circuit_Breaker::is_rate_limited(429,false));assert_false(MetisBot_AI_Circuit_Breaker::is_rate_limited(429,true));
    assert_false(MetisBot_AI_Circuit_Breaker::is_rate_limited(503,false));assert_false(MetisBot_AI_Circuit_Breaker::is_rate_limited('x',false));
    for($i=0;$i<10;$i++){$r=MetisBot_AI_Circuit_Breaker::record_failure(429,false,'HTTP 429');assert_false($r['transient']);}
    $s=MetisBot_AI_Circuit_Breaker::get_state();assert_same('closed',$s['state']);assert_same(0,$s['failureStreak']);
    MetisBot_AI_Circuit_Breaker::record_failure(503);MetisBot_AI_Circuit_Breaker::record_failure(503);
    assert_same(2,MetisBot_AI_Circuit_Breaker::get_state()['failureStreak']);
    MetisBot_AI_Circuit_Breaker::record_failure(429);
    $s=MetisBot_AI_Circuit_Breaker::get_state();assert_same(0,$s['failureStreak']);assert_same('rate_limited',$s['reason']);
    // A transport error is still a failure, and three still open the circuit.
    foreach(array(1,2,3) as $_)MetisBot_AI_Circuit_Breaker::record_failure(0,true,'timeout');
    assert_same('open',MetisBot_AI_Circuit_Breaker::get_state()['state']);
});

test_case('a half-open probe answered with 429 closes the circuit',function(){
    ors_reset();MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY,array('state'=>'open','reason'=>'transient_failure_streak','failureStreak'=>3,'openCount'=>1,'openUntil'=>time()-1));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>ors_http_429(20);
    MetisBot_AI_Platform::post(MetisBot_AI_Platform::origin().'/api/integrations/wordpress/webhooks',array('body'=>'{}'));
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
    $snap=MetisBot_AI_Runtime_Diagnostics::snapshot();assert_same('verified',$snap['connection']['status']);assert_same('platform_rate_limited',$snap['connection']['reason']);
});

test_case('a 429 holds the whole queue for Retry-After without using attempts or opening the circuit',function(){
    ors_reset();for($i=1;$i<=6;$i++)ors_seed_job($i);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>ors_http_429(20);
    $before=time();$r=MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same('rate-limited',$r['status']);assert_true($r['retryAfter']>=19&&$r['retryAfter']<=20);
    assert_count(1,$GLOBALS['wp_remote_calls'],'only the first job is sent; the rest of the batch waits');
    for($i=1;$i<=6;$i++){$row=ors_row($i);assert_same('pending',$row['status']);assert_same(0,(int)$row['attempts'],'job '.$i);}
    foreach(array(1,2) as $i){$at=strtotime(ors_row($i)['available_at_gmt'].' UTC');assert_true($at>=$before+20&&$at<=$before+21,'job '.$i);}
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
    assert_true(in_array('Webhook delivery waits for the MetisBot rate limit; no attempt was used.',array_column($GLOBALS['wpdb']->logs,'message'),true));
    assert_same('queued',$GLOBALS['wpdb']->sync['product:1']['status']);
    // While the window is closed, later runs claim nothing and send nothing.
    for($i=0;$i<5;$i++){$r=MetisBot_AI_Webhook_Store::run_worker('test');assert_same('rate-limited',$r['status']);assert_same(0,$r['processed']);}
    assert_count(1,$GLOBALS['wp_remote_calls']);
});

test_case('after the window the queue drains and a throttled first sync ends with nothing failed',function(){
    ors_reset(array('webhook_max_attempts'=>'2'));for($i=1;$i<=12;$i++)ors_seed_job($i);
    // MetisBot admits 4 per window. Each new window is simulated by clearing the stored throttle and making the rows due.
    $GLOBALS['ors_window']=0;
    $GLOBALS['wp_remote_handler']=function($u,$a){return ++$GLOBALS['ors_window']<=4?metisbot_test_http_response(200):ors_http_429(30);};
    for($round=0;$round<6;$round++){
        MetisBot_AI_Webhook_Store::run_worker('test');MetisBot_AI_Webhook_Store::run_worker('test');
        MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY);$GLOBALS['ors_window']=0;
        foreach($GLOBALS['wpdb']->queue as &$row){if($row['status']==='pending')$row['available_at_gmt']=gmdate('Y-m-d H:i:s',time()-1);}unset($row);
    }
    $by=array_count_values(array_column(ors_q(),'status'));
    assert_same(12,$by['sent']??0);assert_same(0,$by['failed']??0);
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
});

test_case('a 429 without Retry-After waits 60 seconds and a stored window is clamped to 15 minutes',function(){
    ors_reset();ors_seed_job(1);ors_seed_job(2);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>ors_http_429(null);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');assert_true($r['retryAfter']>=59&&$r['retryAfter']<=60);
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY,time()+999999);
    assert_same(900,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds'));
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY,'garbage');
    assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds'));
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_THROTTLE_KEY,time()-5);
    assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds'));
    assert_same(900,invoke_private_static('MetisBot_AI_Webhook_Store','remember_throttle',array(5000)));
    assert_same(1,invoke_private_static('MetisBot_AI_Webhook_Store','remember_throttle',array(0)));
});

test_case('other failures keep their attempt accounting (503 still uses an attempt)',function(){
    ors_reset();ors_seed_job(1);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503,'{}',array('Retry-After'=>'30'));
    MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same(1,(int)ors_row(1)['attempts']);assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','throttle_wait_seconds'));
});
exit(run_registered_tests());
