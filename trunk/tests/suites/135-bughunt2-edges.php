<?php
/**
 * Bug hunt round 2 (16 Dec 2026, BUGHUNT2_EDGES_2026-12-16.md): edge cases found by reading the code end to end.
 * Each test was red on main d64ac51 before its fix.
 */
require_once __DIR__.'/../harness/load-plugin.php';

function bh2_reset($over=array()){metisbot_test_reset_all();return metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0'),$over));}
function bh2_c(){return metisbot_test_connector();}
function bh2_req($route,$params=array()){$r=new WP_REST_Request('GET',$route);$r->set_header('x-metisbot-key',metisbot_test_key());foreach($params as $k=>$v)$r->set_param($k,$v);return $r;}
function bh2_product($id,$data=array(),$password=''){$post=metisbot_test_wp_post($id,'product','publish','Product '.$id);$post->post_password=$password;$p=new WC_Product($id,$data);$GLOBALS['wc_products'][$id]=$p;return $p;}

// ---- BH2-P1: a password-protected product keeps its texts private (as password-protected posts already do) ----

test_case('BH2-P1 single product route: a password-protected product sends no description or short description',function(){
    bh2_reset();bh2_product(501,array('description'=>'Secret member price list','short_description'=>'Members only'),'pass123');
    $out=bh2_c()->rest_product(bh2_req('/metisbot/v1/products/501',array('id'=>501)));
    assert_instance_of('WP_REST_Response',$out);$d=$out->get_data();
    assert_same(501,$d['id']);assert_same('',$d['description']);assert_same('',$d['short_description']);
    assert_not_contains('Secret',json_encode($d));
});

test_case('BH2-P1 products list route: the protected product is listed without its texts, an open one keeps them',function(){
    bh2_reset();bh2_product(502,array('description'=>'Hidden text 502'),'pw');bh2_product(503,array('description'=>'Open text 503'));$GLOBALS["wp_query_ids"]=array(502,503);
    $out=bh2_c()->rest_products(bh2_req('/metisbot/v1/products'));
    $by=array();foreach($out->get_data() as $item)$by[$item['id']]=$item;
    assert_same('',$by[502]['description']??'missing');assert_same('Open text 503',$by[503]['description']??'missing');
});

test_case('BH2-P1 product webhook: the queued payload of a protected product has no texts',function(){
    bh2_reset();bh2_c()->register_woocommerce_hooks();bh2_product(504,array('description'=>'Paid course outline','short_description'=>'Paid'),'x');
    bh2_c()->schedule_product_updated_webhook(504);
    $q=$GLOBALS['wpdb']->queue;assert_count(1,$q);$payload=json_decode($q[0]['payload'],true);
    assert_same('',$payload['product']['description']);assert_same('',$payload['product']['short_description']);
    assert_not_contains('Paid course',$q[0]['payload']);
});

test_case('BH2-P1 a variation inherits the password of its parent product',function(){
    bh2_reset(array('capabilities'=>array('woocommerce_pro'=>true)));
    bh2_product(505,array('type'=>'variable','description'=>'Parent secret'),'pw');
    metisbot_test_wp_post(506,'product_variation','publish','Variation 506');
    $GLOBALS['wc_products'][506]=new WC_Product_Variation(506,array('parent_id'=>505,'description'=>'Variation secret'));
    $m=new ReflectionMethod('MetisBot_AI_Connector','map_product_for_ai');$m->setAccessible(true);
    $d=$m->invoke(bh2_c(),$GLOBALS['wc_products'][506]);
    assert_same('',$d['description']);assert_not_contains('secret',json_encode($d));
});
// ---- BH2-P2: the self-runner kick never carries the paired token itself ----

test_case('BH2-P2 the self-runner kick sends the outbound key, and the worker route accepts it',function(){
    bh2_reset(array('self_runner_enabled'=>'1','integration_token'=>'ROOT-TOKEN-BH2','self_runner_min_interval_seconds'=>'0'));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(202,'');
    $r=MetisBot_AI_Webhook_Store::kick_self_runner('event',true);assert_same('dispatched',$r['status']);
    $headers=$GLOBALS['wp_remote_calls'][0]['args']['headers'];
    assert_not_contains('ROOT-TOKEN-BH2',json_encode($headers),'the paired token travels over the public URL');
    $key=$headers['X-MetisBot-Key'];assert_same(64,strlen($key));
    $req=new WP_REST_Request('POST','/metisbot/v1/worker/run');$req->set_header('x-metisbot-key',$key);
    assert_true(bh2_c()->rest_token_permission_check($req)===true,'the worker route refuses the key the kick sends');
});

// ---- BH2-P4/P5/P6: a delete is not replaced by the snapshots WordPress triggers while deleting ----

function bh2_queue_for($id){foreach($GLOBALS['wpdb']->queue as $r)if((int)$r['object_id']===(int)$id)return $r;return null;}
function bh2_variable($parent,$children){bh2_product($parent,array('type'=>'variable','children'=>$children));foreach($children as $cid){metisbot_test_wp_post($cid,'product_variation','publish','Variation '.$cid);$GLOBALS['wp_posts'][$cid]->post_parent=$parent;$GLOBALS['wc_products'][$cid]=new WC_Product_Variation($cid,array('parent_id'=>$parent));}}

test_case('BH2-P4 a permanent product delete stays product.deleted while wp_delete_post deletes its meta rows',function(){
    bh2_reset();bh2_c()->register_woocommerce_hooks();bh2_product(601);
    do_action('before_delete_post',601);
    // wp_delete_post(): delete_metadata_by_mid() for every meta row, the post row still exists.
    foreach(array('_price','_regular_price','_stock','_stock_status','_thumbnail_id','_crosssell_ids') as $k)do_action('deleted_post_meta',array(1),601,$k,'');
    $row=bh2_queue_for(601);assert_true(is_array($row),'no queue row');assert_same('product.deleted',$row['event_name']);
});

test_case('BH2-P4 deleting a variable product: its variations deleted by WooCommerce do not resend the parent',function(){
    bh2_reset();bh2_c()->register_woocommerce_hooks();bh2_variable(610,array(611,612));
    do_action('before_delete_post',610);
    foreach(array(611,612) as $cid){do_action('before_delete_post',$cid);do_action('deleted_post_meta',array(1),$cid,'_price','');}
    $row=bh2_queue_for(610);assert_same('product.deleted',$row['event_name']);
});

test_case('BH2-P5 trashing a product stays product.deleted when WordPress then saves it with status trash and a __trashed slug',function(){
    bh2_reset();bh2_c()->register_woocommerce_hooks();bh2_product(620);
    do_action('wp_trash_post',620);
    $before=clone $GLOBALS['wp_posts'][620];$GLOBALS['wp_posts'][620]->post_status='trash';$GLOBALS['wp_posts'][620]->post_name=$before->post_name.'__trashed';
    do_action('post_updated',620,$GLOBALS['wp_posts'][620],$before);
    do_action('updated_post_meta',array(1),620,'_wp_trash_meta_status','publish');do_action('updated_post_meta',array(1),620,'_price','10');
    assert_same('product.deleted',bh2_queue_for(620)['event_name']);
});

test_case('BH2-P5 a product restored from the trash is sent again',function(){
    bh2_reset();bh2_c()->register_woocommerce_hooks();bh2_product(621);
    do_action('wp_trash_post',621);$GLOBALS['wp_posts'][621]->post_status='trash';
    $GLOBALS['wp_posts'][621]->post_status='draft';do_action('untrashed_post',621);
    assert_same('product.updated',bh2_queue_for(621)['event_name']);
});

test_case('BH2-P6 a deleted variation does not come back into its parent when its meta rows are deleted afterwards',function(){
    bh2_reset(array('capabilities'=>array('woocommerce_pro'=>true)));bh2_c()->register_woocommerce_hooks();bh2_variable(630,array(631,632));
    do_action('before_delete_post',631);
    do_action('deleted_post_meta',array(1),631,'_price','');do_action('deleted_post_meta',array(1),631,'_stock','');
    $row=bh2_queue_for(630);assert_true(is_array($row),'no parent row');$payload=json_decode($row['payload'],true);
    $ids=array_map(fn($v)=>(int)$v['id'],$payload['product']['variations']??array());
    assert_false(in_array(631,$ids,true),'the deleted variation 631 is back in the parent payload');assert_true(in_array(632,$ids,true),'632 missing');
});

// ---- BH2-P7: a switch turned off during the first sync does not make it replay one page every 30 seconds for ever ----

function bh2_sync_reset($over=array()){
    $future=gmdate('c',time()+3600);
    metisbot_test_reset_all();
    metisbot_test_options(array_replace_recursive(array('self_runner_enabled'=>'0','webhook_debounce_seconds'=>'0','wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'1',
        'webhook_event_taxonomy_changed'=>'0','webhook_event_product_updated'=>'1','webhook_event_price_changed'=>'1',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>$future),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_updated_enabled'=>true,'price_changed_enabled'=>true,'taxonomy_changed_enabled'=>true,'expires_at_gmt'=>$future)),$over));
    return bh2_c();
}
function bh2_sync_state($patch=null){$s=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());if($patch!==null){$s=array_replace($s,$patch);metisbot_test_set_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,$s,false);}return $s;}
function bh2_set_option($k,$v){$o=metisbot_test_get_owned(MetisBot_AI_Connector::OPTION_NAME,array());$o[$k]=$v;metisbot_test_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o,false);}

test_case('BH2-P7 the product event switched off after the sync started: products go out with an event that is on, the page advances',function(){
    $c=bh2_sync_reset();assert_true(invoke_private($c,'start_initial_sync',array('product.updated')));wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    bh2_product(701);$GLOBALS['wp_query_ids']=array(701);$GLOBALS['wp_query_max_pages']=2;
    bh2_sync_state(array('content_done'=>true,'product_done'=>false,'taxonomy_done'=>true,'product_page'=>1,'product_event'=>'product.updated'));
    bh2_set_option('webhook_event_product_updated','0'); // the admin saves the webhooks tab during the sync
    $failures=MetisBot_AI_Webhook_Store::database_failure_count();
    $c->run_initial_sync_slice();
    $after=bh2_sync_state();
    assert_true((int)$after['product_page']>1,'the slice replays the same page');assert_same('product.price_changed',$after['product_event']);
    assert_same('product.price_changed',bh2_queue_for(701)['event_name']??'none');assert_same($failures,MetisBot_AI_Webhook_Store::database_failure_count());
});

test_case('BH2-P7 taxonomy sync switched off during the sync: the taxonomy part finishes instead of replaying',function(){
    $c=bh2_sync_reset(array('woo_endpoint_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'1'));assert_true(invoke_private($c,'start_initial_sync',array('')));wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    metisbot_test_wp_term(711,'category','T711');
    bh2_sync_state(array('content_done'=>true,'product_done'=>true,'taxonomy_done'=>false,'taxonomy_names'=>array('category'),'taxonomy_index'=>0,'taxonomy_offset'=>0));
    bh2_set_option('wordpress_taxonomy_sync_enabled','0');
    $c->run_initial_sync_slice();
    $after=bh2_sync_state();
    assert_true(!empty($after['taxonomy_done']),'taxonomy part never finishes');assert_count(0,$GLOBALS['wpdb']->queue);
});

test_case('BH2-P7 a database failure is still replayed (only a refusal is skipped)',function(){
    $c=bh2_sync_reset();
    assert_false(invoke_private($c,'initial_sync_refusal_is_final',array(MetisBot_AI_Webhook_Store::database_failure_count()-1)));
    assert_true(invoke_private($c,'initial_sync_refusal_is_final',array(MetisBot_AI_Webhook_Store::database_failure_count())));
});

// ---- BH2-P8: WooCommerce's count and sort bookkeeping on terms does not fan out to every product ----

test_case('BH2-P8 product_count_* and order term meta queue nothing and schedule no fan-out; other term meta still does',function(){
    bh2_reset(array('webhook_event_taxonomy_changed'=>'1','capabilities'=>array('woocommerce_basic'=>true),'remote_policy'=>array('taxonomy_changed_enabled'=>true)));
    metisbot_test_wp_term(801,'product_cat','Shoes');
    foreach(array('product_count_product_cat','product_count_product_tag','order','order_pa_color') as $k){bh2_c()->handle_taxonomy_meta_changed(1,801,$k,'5');}
    assert_count(0,$GLOBALS['wpdb']->queue);assert_false(wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('product_cat',801,1)));
    bh2_c()->handle_taxonomy_meta_changed(1,801,'thumbnail_id','9');
    assert_count(1,$GLOBALS['wpdb']->queue);
});

// ---- BH2-P9: deletes that failed with 401/403 while the site was disconnected are sent after pairing again ----

test_case('BH2-P9 re-pairing queues the failed delete again (the initial sync cannot re-send a deleted object)',function(){
    bh2_reset();
    $GLOBALS['wpdb']->seedQueue(array('id'=>91,'event_cursor'=>91,'dedupe_key'=>'product:901','event_name'=>'product.deleted','object_type'=>'product','object_id'=>901,'status'=>'failed','attempts'=>1,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-60),'last_error'=>'MetisBot authentication was rejected (HTTP 401).','payload'=>json_encode(array('event'=>'product.deleted','cursor'=>91,'object'=>array('type'=>'product','id'=>901)))));
    $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:901','last_cursor'=>91,'status'=>'failed'));
    $body=array('ok'=>true,'webhookUrl'=>'https://metisbot.ir/api/wordpress/webhook','healthReportUrl'=>'https://metisbot.ir/api/integrations/wordpress/health','apiKey'=>'BOT-KEY','integrationAccountId'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','connectorToken'=>'NEW-TOKEN',
        'capabilities'=>array('wordPressContentEnabled'=>true,'wooCommerceBasicEnabled'=>true,'refreshAfterSeconds'=>300),
        'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'wordPressTaxonomiesEnabled'=>true,'wooCommerceProductsEnabled'=>true,'productDeletedEnabled'=>true,'productUpdatedEnabled'=>true,'refreshAfterSeconds'=>300));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>strpos($u,'pairing/exchange')!==false?metisbot_test_http_response(200,wp_json_encode($body)):metisbot_test_http_response(200,'{"ok":true}');
    $o=invoke_private(bh2_c(),'get_options');$o['pairing_code']='TS-PAIR-0009';
    $r=invoke_private(bh2_c(),'resolve_pairing_code',array($o));assert_true(!empty($r['ok']),'pairing failed: '.json_encode($r));
    $row=null;foreach($GLOBALS['wpdb']->queue as $q)if((int)$q['id']===91)$row=$q;
    assert_same('pending',$row['status']??'missing');assert_same(0,(int)($row['attempts']??-1));
});

// ---- BH2-P10: a row that kills the worker on every attempt does not block the queue for ever ----

test_case('BH2-P10 a pending row already at the attempt limit (crashed every time) fails, and the next row is sent',function(){
    bh2_reset(array('webhook_max_attempts'=>'5'));
    foreach(array(array(101,5),array(102,0)) as $x){[$id,$attempts]=$x;
        $GLOBALS['wpdb']->seedQueue(array('id'=>$id,'event_cursor'=>$id,'dedupe_key'=>'product:'.$id,'event_name'=>'product.updated','object_type'=>'product','object_id'=>$id,'status'=>'pending','attempts'=>$attempts,'available_at_gmt'=>gmdate('Y-m-d H:i:s',time()-1),'payload'=>json_encode(array('event'=>'product.updated','cursor'=>$id,'product'=>array('id'=>$id,'name'=>'P'.$id)))));
        $GLOBALS['wpdb']->seedSync(array('object_key'=>'product:'.$id,'last_cursor'=>$id,'status'=>'queued'));}
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{"ok":true}');
    MetisBot_AI_Webhook_Store::run_worker('test');
    $by=array();foreach($GLOBALS['wpdb']->queue as $r)$by[(int)$r['id']]=$r;
    assert_same('failed',$by[101]['status']);assert_same('sent',$by[102]['status']);
    foreach($GLOBALS['wp_remote_calls'] as $call)assert_not_contains('"cursor":101',(string)($call['args']['body']??''),'the poison row was sent again');
});

// ---- BH2-P11: the last slice of the first sync does not write back options read before a pairing saved new ones ----

test_case('BH2-P11 a token saved while the last slice runs survives the slice completion',function(){
    $c=bh2_sync_reset(array('woo_endpoint_enabled'=>'0'));assert_true(invoke_private($c,'start_initial_sync',array('')));wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    bh2_product(1101);$GLOBALS['wp_query_ids']=array(1101);$GLOBALS['wp_query_max_pages']=1;
    bh2_sync_state(array('content_done'=>true,'product_done'=>false,'taxonomy_done'=>true,'product_page'=>1,'product_event'=>'product.updated'));
    bh2_set_option('woo_endpoint_enabled','1');
    // The re-pair lands while the slice is running: simulated by saving a new token as the first product is mapped.
    $GLOBALS['wc_products'][1101]=new class(1101) extends WC_Product { public function get_name(){ static $done=false; if(!$done){$done=true;bh2_set_option('integration_token','TOKEN-FROM-REPAIR');} return parent::get_name(); } };
    $c->run_initial_sync_slice();
    $o=invoke_private($c,'get_options');
    assert_same('TOKEN-FROM-REPAIR',$o['integration_token']);assert_true(!empty($o['last_initial_sync_gmt']),'sync did not complete');
});

// ---- BH2-P12: the single product route allows the same statuses as the list route ----

test_case('BH2-P12 with "include unpublished" the single product route still hides trash, auto-draft and future products',function(){
    bh2_reset(array('woo_include_unpublished'=>'1'));
    foreach(array(1201=>'trash',1202=>'auto-draft',1203=>'future',1204=>'draft',1205=>'private') as $id=>$st){bh2_product($id);$GLOBALS['wp_posts'][$id]->post_status=$st;}
    foreach(array(1201,1202,1203) as $id){$out=bh2_c()->rest_product(bh2_req('/metisbot/v1/products/'.$id,array('id'=>$id)));assert_instance_of('WP_Error',$out,(string)$id);assert_same(404,$out->get_error_data()['status']);}
    foreach(array(1204,1205) as $id){$out=bh2_c()->rest_product(bh2_req('/metisbot/v1/products/'.$id,array('id'=>$id)));assert_instance_of('WP_REST_Response',$out,(string)$id);}
});

// ---- BH2-P13: a page without terms goes out with "taxonomies":{} (a map), not [] ----

test_case('BH2-P13 the sent body of a page without terms carries an empty taxonomies object',function(){
    bh2_reset();metisbot_test_wp_post(1301,'page','publish','About us','We ship worldwide.','About');
    $payload=invoke_private(bh2_c(),'map_wordpress_content_for_ai',array(1301));assert_true(is_array($payload),'page not mapped');
    assert_true(MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated',1301,'test',$payload));
    $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{"ok":true}');
    MetisBot_AI_Webhook_Store::run_worker('test');
    $bodies=array_map(fn($c)=>(string)($c['args']['body']??''),array_filter($GLOBALS['wp_remote_calls'],fn($c)=>strpos((string)($c['args']['body']??''),'"wordpress_content"')!==false));
    assert_count(1,$bodies);$body=array_values($bodies)[0];
    assert_contains('"taxonomies":{}',$body);assert_not_contains('"taxonomies":[]',$body);
});

// ---- BH2-P3: deleting a network-activated plugin cleans every site, not only the main one ----

if(!function_exists('get_sites')){function get_sites($args=array()){return $GLOBALS['bh2_sites'];}}
if(!function_exists('switch_to_blog')){function switch_to_blog($id){$GLOBALS['bh2_blog_stack'][]=get_current_blog_id();$GLOBALS['wp_blog_id']=(int)$id;$GLOBALS['wpdb']->prefix=(int)$id===1?'wp_':'wp_'.(int)$id.'_';$GLOBALS['bh2_switched'][]=(int)$id;return true;}}
if(!function_exists('restore_current_blog')){function restore_current_blog(){$id=array_pop($GLOBALS['bh2_blog_stack']);$GLOBALS['wp_blog_id']=(int)$id;$GLOBALS['wpdb']->prefix=(int)$id===1?'wp_':'wp_'.(int)$id.'_';return true;}}

test_case('BH2-P3 uninstall on a multisite network drops the plugin tables of every site and restores the main site',function(){
    bh2_reset();$GLOBALS['wp_multisite']=true;$GLOBALS['bh2_sites']=array(1,2,5);$GLOBALS['bh2_blog_stack']=array();$GLOBALS['bh2_switched']=array();$GLOBALS['wp_blog_id']=1;
    $GLOBALS['wpdb']->tableDrops=array();
    if(!defined('WP_UNINSTALL_PLUGIN'))define('WP_UNINSTALL_PLUGIN',true);include dirname(__DIR__,2).'/uninstall.php';
    $drops=$GLOBALS['wpdb']->tableDrops;
    foreach(array('wp_metis_config','wp_2_metis_config','wp_5_metis_config','wp_2_metis_webhook_queue','wp_5_metisbot_ai_webhook_queue') as $t)assert_true(in_array($t,$drops,true),$t.' was not dropped');
    assert_same(array(1,2,5),$GLOBALS['bh2_switched']);assert_same(1,get_current_blog_id());assert_same('wp_',$GLOBALS['wpdb']->prefix);
    $GLOBALS['wp_multisite']=false;
});

exit(run_registered_tests());
