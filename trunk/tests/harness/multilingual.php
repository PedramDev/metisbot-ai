<?php
/** Shared by the Polylang (140) and WPML (141) suites: a paired store with everything synchronized, and queue reads. */
if (!function_exists('has_filter')) { function has_filter($hook){return !empty($GLOBALS['wp_filters'][$hook]);} }
if (!function_exists('is_ssl')) { function is_ssl(){return !empty($GLOBALS['ml_ssl']);} }
if (!function_exists('wc_get_page_id')) { function wc_get_page_id($page){return $page==='cart'?101:($page==='checkout'?102:0);} }

function ml_reset($over=array()){
    metisbot_test_reset_all();
    $GLOBALS['wp_options']['home']='https://shop.example.test';
    $on=array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'auto_learning'=>true,'expires_at_gmt'=>gmdate('c',time()+3600));
    $policy=array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600));
    metisbot_test_options(array_replace_recursive(array('wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','woo_endpoint_enabled'=>'1','webhook_enabled'=>'1','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','integration_token'=>'TOKEN','capabilities'=>$on,'remote_policy'=>$policy),$over));
    return metisbot_test_connector();
}
/** Queued items as "event object id" => decoded payload. */
function ml_queue(){
    global $wpdb;$out=array();
    foreach($wpdb->queue as $row){$row=(array)$row;$out[$row['event_name'].' '.$row['object_id']]=json_decode($row['payload'],true);}
    ksort($out);return $out;
}
function ml_clear_queue(){global $wpdb;$wpdb->queue=array();}
function ml_product($id,$name,$d=array()){metisbot_test_wp_post($id,'product','publish',$name);return $GLOBALS['wc_products'][$id]=new WC_Product($id,array_merge(array('name'=>$name),$d));}
/** Runs the whole first synchronization over these post ids (the harness query returns them for every query). */
function ml_sync($c,$ids){
    invoke_private($c,'start_initial_sync',array('product.updated'));
    $GLOBALS['wp_query_ids']=$ids;$GLOBALS['wp_last_query_args']=null;
    for($i=0;$i<12;$i++)$c->run_initial_sync_slice();
}
