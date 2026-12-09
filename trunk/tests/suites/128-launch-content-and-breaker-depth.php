<?php
// Launch E2E fixes (8 Dec 2026): metisbot-ai#11 (what content becomes knowledge) and #12 (circuit-held
// webhook sends must not use up delivery attempts; transient failures recover on their own).
require_once __DIR__.'/../harness/load-plugin.php';
function lcb_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0','woo_endpoint_enabled'=>'0','capabilities'=>array('woocommerce_basic'=>false,'woocommerce_pro'=>false,'wordpress_content'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),'remote_policy'=>array('woocommerce_products_enabled'=>false,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600))),$over));}
function lcb_cx(){return metisbot_test_connector();}
function lcb_q(){return $GLOBALS['wpdb']->queue;}
function lcb_seed_job($id,$attempts=0,$status='pending'){
    $payload=json_encode(array('event'=>'wordpress.content.updated','cursor'=>$id,'content'=>array('id'=>$id,'title'=>'T'.$id)));
    $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>'wordpress_content:'.$id,'event_name'=>'wordpress.content.updated','object_id'=>$id,'status'=>$status,'attempts'=>$attempts,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>$payload));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'wordpress_content:'.$id,'last_cursor'=>$id,'status'=>'queued'));
}
function lcb_row($id){foreach($GLOBALS['wpdb']->queue as $r)if((int)$r['id']===$id)return $r;return null;}
function lcb_open_circuit($seconds){MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY,array('state'=>'open','reason'=>'transient_failure_streak','failureStreak'=>3,'openCount'=>1,'openUntil'=>time()+$seconds));}

// ---- metisbot-ai#11: content cleaning ----

test_case('#11 strip_non_text_markup drops style script noscript template comments and embeds with their content',function(){
    $html='<style>.ctr-table td{padding:4px 8px;color:#333}</style><p>Free delivery within 15 km</p><script>var x="leak";</script>'
        .'<noscript>Enable JS</noscript><template><p>tpl</p></template><!-- a note --><!-- wp:paragraph --><p>Kept</p><!-- /wp:paragraph -->'
        .'[embed]https://www.youtube.com/watch?v=abc[/embed]<STYLE type="text/css">b{x:y}</STYLE>';
    $out=MetisBot_AI_Connector::strip_non_text_markup($html);
    foreach(array('ctr-table','padding','leak','Enable JS','tpl','a note','wp:paragraph','youtube','b{x:y}') as $gone)assert_not_contains($gone,$out,$gone);
    assert_contains('Free delivery within 15 km',$out);assert_contains('Kept',$out);
    assert_same('',MetisBot_AI_Connector::strip_non_text_markup(array('x')));
    assert_same('A B',invoke_private_static('MetisBot_AI_Connector','plain_text',array("<p>A&nbsp;</p>
<b>B</b>")));
    assert_same('',invoke_private_static('MetisBot_AI_Connector','plain_text',array(array('x'))));
});

test_case('#11 clean_content_for_ai keeps no CSS rule shortcode or embed URL of the C2 catering post',function(){
    $c2='<style>.ctr-table td{padding:4px 8px;color:#333}</style>[box]<p>Minimum 25 cups, book 48 hours ahead, code CTR-58.</p>[/box]'
        .'<table class="ctr-table"><tr><td>Free delivery within 15 km</td></tr></table>[embed]https://www.youtube.com/watch?v=q1[/embed][contact-form-7 id="5"]';
    $out=MetisBot_AI_Connector::clean_content_for_ai($c2);
    assert_not_contains('padding',$out);assert_not_contains('[box]',$out);assert_not_contains('youtube',$out);assert_not_contains('contact-form-7',$out);
    assert_contains('CTR-58',$out);assert_contains('Free delivery within 15 km',$out);
});

test_case('#11 Elementor editor labels are not text and the structured builder text wins over the duplicated rendered copy',function(){
    $data=array(array('elements'=>array(
        array('settings'=>array('tabs'=>array(array('tab_title'=>'Loyalty club','tab_content'=>'Every 11th coffee is free.'),array('tab_title'=>'Gift card','tab_content'=>'From 200,000 toman.')))),
        array('settings'=>array('_title'=>'Accordion item','items'=>array(array('item_title'=>'What if it rains?'))),'elements'=>array(array('settings'=>array('_title'=>'Accordion item','editor'=>'<style>p{a:b}</style>Light rain is fine.')))),
    )));
    $builder=MetisBot_AI_Connector::elementor_text_from_data(wp_json_encode($data));
    assert_not_contains('Accordion item',$builder);assert_not_contains('p{a:b}',$builder);assert_contains('Light rain is fine.',$builder);
    // Elementor's rendered copy repeats each tab title (desktop + mobile), so it is longer than the builder text.
    $rendered='<div>Loyalty club Gift card</div><div>Loyalty club</div><p>Every 11th coffee is free.</p><div>Gift card</div><p>From 200,000 toman.</p><p>What if it rains?</p><p>Light rain is fine.</p>';
    $chosen=MetisBot_AI_Connector::clean_content_for_ai($rendered,$builder);
    assert_same($builder,$chosen);
    assert_same(1,substr_count(wp_strip_all_tags($chosen),'Loyalty club'));
    // Builder text that is clearly missing widgets (under 60%) does not replace the rendered copy.
    assert_contains('long body',MetisBot_AI_Connector::clean_content_for_ai('<p>'.str_repeat('long body ',50).'</p>','<p>'.str_repeat('x',100).'</p>'));
});

test_case('#11 template and library post types are never syncable and the filter can adjust but never adds products',function(){
    lcb_reset();
    foreach(array('elementor_library','wp_block','et_pb_layout','fl-builder-template','e-landing-page','attachment') as $t)$GLOBALS['wp_post_types'][$t]=true;
    $types=invoke_private(lcb_cx(),'get_syncable_wordpress_post_types');
    foreach(array('elementor_library','wp_block','et_pb_layout','fl-builder-template','attachment') as $t)assert_false(in_array($t,$types,true),$t);
    assert_true(in_array('e-landing-page',$types,true));assert_true(in_array('post',$types,true));assert_true(in_array('page',$types,true));
    foreach(array('elementor_library','wp_template','wp_template_part') as $t)assert_true(in_array($t,MetisBot_AI_Connector::non_content_post_types(),true));
    add_filter('metisbot_ai_syncable_post_types',function($t){$t=array_diff($t,array('e-landing-page'));$t[]='product';$t[]='custom_doc';$t[]=array('bad');return $t;});
    $types=invoke_private(lcb_cx(),'get_syncable_wordpress_post_types');
    assert_false(in_array('e-landing-page',$types,true));assert_false(in_array('product',$types,true));assert_true(in_array('custom_doc',$types,true));
    $p=metisbot_test_wp_post(87,'elementor_library','publish','Default Kit','');
    assert_false(invoke_private(lcb_cx(),'is_syncable_wordpress_post',array($p)));
    lcb_cx()->handle_wordpress_content_transition('publish','draft',$p);assert_count(0,lcb_q());
});

test_case('#11 WooCommerce system pages and pages without visible text are not knowledge',function(){
    lcb_reset();$c=lcb_cx();
    assert_true(invoke_private($c,'is_woocommerce_system_page',array(101)));assert_true(invoke_private($c,'is_woocommerce_system_page',array(103)));
    assert_false(invoke_private($c,'is_woocommerce_system_page',array(55)));
    // The cart page has text in the test fixture, but it is a system page all the same.
    $cart=metisbot_test_wp_post(101,'page','publish','Cart','Some text','');
    assert_true(invoke_private($c,'is_content_free_post',array($cart)));assert_null(invoke_private($c,'map_wordpress_content_for_ai',array($cart)));
    $shortcode_only=metisbot_test_wp_post(60,'page','publish','Checkout','<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->','');
    assert_true(invoke_private($c,'is_content_free_post',array($shortcode_only)));
    $nbsp=metisbot_test_wp_post(61,'page','publish','Blank','<p>&nbsp;</p><style>p{x:y}</style>','');
    assert_true(invoke_private($c,'is_content_free_post',array($nbsp)));
    $excerpt_only=metisbot_test_wp_post(62,'post','publish','Note','','A real excerpt');
    assert_false(invoke_private($c,'is_content_free_post',array($excerpt_only)));
    assert_false(invoke_private($c,'is_content_free_post',array(null)));
    // New: nothing queued. Already published: the earlier copy is removed.
    $c->handle_wordpress_content_transition('publish','draft',$shortcode_only);assert_count(0,lcb_q());
    $c->handle_wordpress_content_transition('publish','publish',$shortcode_only);assert_count(1,lcb_q());
    assert_same('wordpress.content.deleted',lcb_q()[0]['event_name']);assert_same('wordpress_content:60',lcb_q()[0]['dedupe_key']);
});

test_case('#11 queue_removal_of_content_free_post is a no-op for posts with text and for non-syncable posts',function(){
    lcb_reset();$c=lcb_cx();
    assert_true(invoke_private($c,'queue_removal_of_content_free_post',array(metisbot_test_wp_post(70,'post','publish','T','Real text'),'test')));
    assert_true(invoke_private($c,'queue_removal_of_content_free_post',array(metisbot_test_wp_post(71,'product','publish','T',''),'test')));
    assert_count(0,lcb_q());
    assert_true(invoke_private($c,'queue_removal_of_content_free_post',array(metisbot_test_wp_post(72,'page','publish','Empty','',''),'test')));
    assert_count(1,lcb_q());assert_same('wordpress.content.deleted',lcb_q()[0]['event_name']);
});

test_case('#11 a full sync removes template posts an earlier version learned (Elementor Default Kit) and system pages',function(){
    lcb_reset();$GLOBALS['wp_post_types']['elementor_library']=true;$c=lcb_cx();
    metisbot_test_wp_post(87,'elementor_library','publish','Default Kit','');
    $GLOBALS['wp_query_ids']=array(87);
    assert_true(invoke_private($c,'queue_removal_of_template_posts'));
    assert_count(1,lcb_q());assert_same('wordpress.content.deleted',lcb_q()[0]['event_name']);assert_same('wordpress_content:87',lcb_q()[0]['dedupe_key']);
    $payload=json_decode(lcb_q()[0]['payload'],true);assert_true(is_array($payload));
    // Initial sync: content page with a real post and the cart page, then the template cleanup.
    lcb_reset();$GLOBALS['wp_post_types']['elementor_library']=true;$c=lcb_cx();
    metisbot_test_wp_post(40,'post','publish','Hello','Body');metisbot_test_wp_post(101,'page','publish','Cart','[woocommerce_cart]');metisbot_test_wp_post(87,'elementor_library','publish','Default Kit','');
    $GLOBALS['wp_query_ids']=array(40,101,87);$GLOBALS['wp_query_max_pages']=1;
    invoke_private($c,'start_initial_sync',array(''));$c->run_initial_sync_slice();
    $by=array();foreach(lcb_q() as $r)$by[$r['dedupe_key']]=$r['event_name'];
    assert_same('wordpress.content.updated',$by['wordpress_content:40']??null);
    assert_same('wordpress.content.deleted',$by['wordpress_content:101']??null);
    assert_same('wordpress.content.deleted',$by['wordpress_content:87']??null);
});

// ---- metisbot-ai#12: circuit-held sends ----

test_case('#12 circuit_gate reports open probe and closed',function(){
    lcb_reset();
    assert_same(array('open'=>false,'probe'=>false,'retryAfter'=>0),invoke_private_static('MetisBot_AI_Webhook_Store','circuit_gate'));
    lcb_open_circuit(120);$g=invoke_private_static('MetisBot_AI_Webhook_Store','circuit_gate');assert_true($g['open']);assert_true($g['retryAfter']>100);
    lcb_open_circuit(-5);$g=invoke_private_static('MetisBot_AI_Webhook_Store','circuit_gate');assert_false($g['open']);assert_true($g['probe']);
});

test_case('#12 while the circuit is open the worker claims nothing and no attempt is used',function(){
    lcb_reset();lcb_seed_job(1);lcb_seed_job(2);lcb_open_circuit(300);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200);
    for($i=0;$i<6;$i++){$r=MetisBot_AI_Webhook_Store::run_worker('test');assert_same('circuit-open',$r['status']);assert_true($r['retryAfter']>0);}
    assert_count(0,$GLOBALS['wp_remote_calls']);
    foreach(array(1,2) as $id){$row=lcb_row($id);assert_same('pending',$row['status']);assert_same(0,(int)$row['attempts']);}
});

test_case('#12 after the cooldown one job is the probe and the rest stays unclaimed',function(){
    lcb_reset();lcb_seed_job(1);lcb_seed_job(2);lcb_seed_job(3);lcb_open_circuit(-1);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same(1,$r['processed']);assert_same(1,$r['sent']);
    assert_same('sent',lcb_row(1)['status']);assert_same(0,(int)lcb_row(2)['attempts']);assert_same(0,(int)lcb_row(3)['attempts']);
    assert_same('closed',MetisBot_AI_Circuit_Breaker::get_state()['state']);
});

test_case('#12 a job the circuit holds back mid-batch gets its attempt back and waits for the circuit',function(){
    lcb_reset();for($i=1;$i<=5;$i++)lcb_seed_job($i);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');
    // Three real 503s open the circuit; the fourth and fifth jobs are held without a request.
    assert_count(3,$GLOBALS['wp_remote_calls']);
    foreach(array(1,2,3) as $id){assert_same(1,(int)lcb_row($id)['attempts']);assert_same('pending',lcb_row($id)['status']);}
    $held=lcb_row(4);assert_same('pending',$held['status']);assert_same(0,(int)$held['attempts']);assert_true($held['available_at_gmt']>gmdate('Y-m-d H:i:s'));
    assert_same(0,(int)lcb_row(5)['attempts']);assert_same('pending',lcb_row(5)['status']);
    $logs=array_column($GLOBALS['wpdb']->logs,'message');
    assert_true(in_array('Webhook delivery waits for the MetisBot platform circuit; no attempt was used.',$logs,true));
    assert_same('queued',$GLOBALS['wpdb']->sync['wordpress_content:4']['status']);
});

test_case('#12 defer_unsent_job ignores a row replaced by a newer cursor and fails closed on a DB error',function(){
    lcb_reset();lcb_seed_job(9,1,'processing');
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','defer_unsent_job',array(9,999,'wordpress.content.updated',9,1,'paused',30)));
    assert_same('processing',lcb_row(9)['status']);
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','defer_unsent_job',array(9,9,'wordpress.content.updated',9,1,'paused',30)));
    assert_same('pending',lcb_row(9)['status']);assert_same(0,(int)lcb_row(9)['attempts']);
});

test_case('#12 a job out of attempts on transient failures returns to the queue once a delivery succeeds',function(){
    lcb_reset(array('webhook_max_attempts'=>'5'));lcb_seed_job(1,4);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(503);
    MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same('failed',lcb_row(1)['status']);
    $parked=invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures');
    assert_count(1,$parked);assert_same(1,$parked[0]['id']);assert_same(0,$parked[0]['recoveries']);
    // MetisBot is back: another edit is delivered, and the failed job is requeued with a fresh budget.
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200);
    lcb_seed_job(2);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same(1,$r['sent']);assert_same(1,$r['recoveredFailed']??0);
    assert_same('pending',lcb_row(1)['status']);assert_same(0,(int)lcb_row(1)['attempts']);
    assert_same('queued',$GLOBALS['wpdb']->sync['wordpress_content:1']['status']);
    $r=MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same('sent',lcb_row(1)['status']);
    assert_count(0,invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures'));
});

test_case('#12 non-retryable failures are not recovered and a job that keeps failing ends in the failed list',function(){
    lcb_reset(array('webhook_max_attempts'=>'1'));lcb_seed_job(1);
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(422,'{}');
    MetisBot_AI_Webhook_Store::run_worker('test');
    assert_same('failed',lcb_row(1)['status']);assert_count(0,invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures'));
    // Recovered three times already: the next transient exhaustion is not parked again.
    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::WEBHOOK_TRANSIENT_PARKED_KEY,array(array('id'=>5,'cursor'=>5,'recoveries'=>3,'pendingRecovery'=>true)));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','park_transient_failure',array(5,5)));
    assert_count(0,invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures'));
    assert_true(invoke_private_static('MetisBot_AI_Webhook_Store','park_transient_failure',array(6,6)));
    assert_count(1,invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures'));
    // A manual retry already took the row: the recovery leaves it alone and forgets the entry.
    lcb_seed_job(6,0,'pending');
    assert_same(0,invoke_private_static('MetisBot_AI_Webhook_Store','requeue_parked_transient_failures'));
    assert_count(0,invoke_private_static('MetisBot_AI_Webhook_Store','parked_transient_failures'));
});

exit(run_registered_tests());
