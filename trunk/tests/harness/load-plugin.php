<?php
require_once __DIR__.'/framework.php';
require_once __DIR__.'/wp-harness.php';
require_once __DIR__.'/wc-harness.php';
require_once __DIR__.'/db-harness.php';
if (!class_exists('WooCommerce')) { class WooCommerce {} }
if (!class_exists('WP_Post')) { class WP_Post { public $ID=0,$post_type='',$post_status='',$post_title='',$post_content='',$post_excerpt='',$post_name='',$post_parent=0,$menu_order=0,$post_modified_gmt='',$post_password=''; public function __construct($a=array()){foreach($a as $k=>$v)$this->$k=$v;} } }
if (!class_exists('WP_Term')) { class WP_Term { public $term_id=0,$term_taxonomy_id=0,$taxonomy='',$name='',$slug='',$description='',$parent=0,$count=0; public function __construct($a=array()){foreach($a as $k=>$v)$this->$k=$v;} } }
if (!defined('WC_VERSION')) define('WC_VERSION','10.9.3');
function sanitize_title($v){return sanitize_key(str_replace(' ','-',(string)$v));}
function mysql2date($format,$date,$translate=true){$ts=strtotime($date.' UTC');return $ts?gmdate($format,$ts):'';}
function wp_is_post_revision($id){return in_array((int)$id,(array)($GLOBALS['wp_revision_ids']??array()),true);} function wp_is_post_autosave($id){return in_array((int)$id,(array)($GLOBALS['wp_autosave_ids']??array()),true);}
function get_object_taxonomies($type,$output='names'){ $names=array('category','post_tag'); if($type==='product'||$type==='product_variation')$names=array_merge(array('product_cat','product_tag'),isset($GLOBALS['wp_extra_product_taxonomies'])?(array)$GLOBALS['wp_extra_product_taxonomies']:array()); if($output==='objects'){ $o=array();foreach($names as $n)$o[$n]=(object)array('name'=>$n,'public'=>true);return $o;} return $names; }
$root=dirname(__DIR__,2);
require_once $root.'/metisbot-ai.php';
function metisbot_test_connector(){return MetisBot_AI_Connector::instance();}
function metisbot_test_reset_all(){metisbot_test_reset_wp();metisbot_test_reset_db(); MetisBot_AI_Storage::install(); MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY,MetisBot_AI_Webhook_Store::DB_VERSION); MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,MetisBot_AI_Connector::VERSION); if(class_exists('MetisBot_AI_Runtime_Diagnostics'))MetisBot_AI_Runtime_Diagnostics::reset(); if(class_exists('MetisBot_AI_Circuit_Breaker'))MetisBot_AI_Circuit_Breaker::reset(); $c=metisbot_test_connector(); set_private($c,'remote_log_guard',false); set_private($c,'woocommerce_hooks_registered',false); set_private($c,'widget_cache_purged',null); set_private($c,'widget_cache_purge_running',false); set_private($c,'products_being_deleted',array()); set_private($c,'variations_being_deleted',array()); set_private($c,'language_changes',array());}
function metisbot_test_options($overrides=array()){
 $o=MetisBot_AI_Connector::default_options();
 $o=array_replace_recursive($o,array('integration_token'=>'test-token','integration_account_id'=>'3f2504e0-4f89-41d3-9a0c-0305e82c3301','webhook_enabled'=>'1','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','woo_endpoint_enabled'=>'1','wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1','capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>true,'auto_learning'=>true,'issued_at_gmt'=>gmdate('c'),'expires_at_gmt'=>gmdate('c',time()+3600),'refresh_after_seconds'=>300),'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_created_enabled'=>true,'product_updated_enabled'=>true,'product_deleted_enabled'=>true,'price_changed_enabled'=>true,'stock_changed_enabled'=>true,'product_url_changed_enabled'=>true,'variation_changed_enabled'=>true,'taxonomy_changed_enabled'=>true,'related_changed_enabled'=>true,'issued_at_gmt'=>gmdate('c'),'expires_at_gmt'=>gmdate('c',time()+3600),'refresh_after_seconds'=>300,'version'=>1)),$overrides);
 MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$o); return $o;
}

function metisbot_test_get_owned($legacy_name,$default=false){
 if($legacy_name===MetisBot_AI_Connector::OPTION_NAME)return MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$default);
 if($legacy_name===MetisBot_AI_Connector::DB_VERSION_OPTION)return MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,$default);
 if($legacy_name===MetisBot_AI_Webhook_Store::DB_VERSION_OPTION)return MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY,$default);
 if($legacy_name===MetisBot_AI_Connector::LOG_OPTION)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY,$default);
 if($legacy_name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,$default);
 if($legacy_name===MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY,$default);
 if($legacy_name===MetisBot_AI_Runtime_Diagnostics::OPTION_NAME)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY,$default);
 if($legacy_name===MetisBot_AI_Circuit_Breaker::OPTION_NAME)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY,$default);
 if($legacy_name===MetisBot_AI_Webhook_Store::CURSOR_OPTION)return MetisBot_AI_Storage::counter_get(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY,$default);
 if($legacy_name==='metisbot_ai_self_runner_last_kick_at')return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY,$default);
 if($legacy_name==='metisbot_ai_self_runner_last_result')return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY,$default);
 return $default;
}
function metisbot_test_set_owned($legacy_name,$value,$unused=null){
 if($legacy_name===MetisBot_AI_Connector::OPTION_NAME)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$value);
 if($legacy_name===MetisBot_AI_Connector::DB_VERSION_OPTION)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,$value);
 if($legacy_name===MetisBot_AI_Webhook_Store::DB_VERSION_OPTION)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY,$value);
 if($legacy_name===MetisBot_AI_Connector::LOG_OPTION)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY,$value);
 if($legacy_name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY,$value);
 if($legacy_name===MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY,$value);
 if($legacy_name===MetisBot_AI_Runtime_Diagnostics::OPTION_NAME)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY,$value);
 if($legacy_name===MetisBot_AI_Circuit_Breaker::OPTION_NAME)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY,$value);
 if($legacy_name===MetisBot_AI_Webhook_Store::CURSOR_OPTION)return MetisBot_AI_Storage::counter_seed(MetisBot_AI_Storage::WEBHOOK_CURSOR_KEY,$value);
 if($legacy_name==='metisbot_ai_self_runner_last_kick_at')return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY,$value);
 if($legacy_name==='metisbot_ai_self_runner_last_result')return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY,$value);
 return false;
}
function metisbot_test_delete_owned($legacy_name){
 if($legacy_name===MetisBot_AI_Connector::OPTION_NAME)return MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY);
 if($legacy_name===MetisBot_AI_Connector::DB_VERSION_OPTION)return MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY);
 if($legacy_name===MetisBot_AI_Webhook_Store::DB_VERSION_OPTION)return MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY);
 if($legacy_name===MetisBot_AI_Connector::LOG_OPTION)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY);
 if($legacy_name===MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY);
 if($legacy_name===MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY);
 if($legacy_name===MetisBot_AI_Runtime_Diagnostics::OPTION_NAME)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::RUNTIME_DIAGNOSTICS_KEY);
 if($legacy_name===MetisBot_AI_Circuit_Breaker::OPTION_NAME)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::PLATFORM_CIRCUIT_KEY);
 if($legacy_name==='metisbot_ai_self_runner_last_kick_at')return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_KICK_KEY);
 if($legacy_name==='metisbot_ai_self_runner_last_result')return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SELF_RUNNER_LAST_RESULT_KEY);
 return false;
}
function metisbot_test_set_transient_owned($legacy_name,$value,$ttl){
 if($legacy_name===MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,$value,$ttl);
 if(strpos($legacy_name,MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)===0)return MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::HEALTH_RESULT_PREFIX.substr($legacy_name,strlen(MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)),$value,$ttl);
 return false;
}
function metisbot_test_get_transient_owned($legacy_name){
 if($legacy_name===MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY,false);
 if(strpos($legacy_name,MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)===0)return MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::HEALTH_RESULT_PREFIX.substr($legacy_name,strlen(MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)),false);
 return false;
}
function metisbot_test_delete_transient_owned($legacy_name){
 if($legacy_name===MetisBot_AI_Connector::SETUP_REDIRECT_TRANSIENT)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY);
 if(strpos($legacy_name,MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)===0)return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::HEALTH_RESULT_PREFIX.substr($legacy_name,strlen(MetisBot_AI_Connector::HEALTH_TRANSIENT_PREFIX)));
 return false;
}

function metisbot_test_wp_post($id,$type='post',$status='publish',$title='Title',$content='Content',$excerpt='Excerpt'){ $p=new WP_Post(array('ID'=>(int)$id,'post_type'=>$type,'post_status'=>$status,'post_title'=>$title,'post_content'=>$content,'post_excerpt'=>$excerpt,'post_name'=>'slug-'.$id,'post_parent'=>0,'menu_order'=>0,'post_modified_gmt'=>gmdate('Y-m-d H:i:s')));$GLOBALS['wp_posts'][(int)$id]=$p;return $p; }
function metisbot_test_wp_term($id,$tax,$name='Term',$slug=null,$parent=0){$t=new WP_Term(array('term_id'=>(int)$id,'taxonomy'=>$tax,'name'=>$name,'slug'=>$slug?:'term-'.$id,'description'=>'Desc','parent'=>(int)$parent,'count'=>1));$GLOBALS['wp_terms'][$tax][(int)$id]=$t;$GLOBALS['wp_taxonomies'][$tax]=true;return $t;}

/**
 * What MetisBot (and the site's own self-runner) sends as X-MetisBot-Key: the token's outbound key. The token itself is
 * refused since protocol 1 was retired (security Q6, 16 Dec 2026).
 */
function metisbot_test_key($token='test-token'){ return MetisBot_AI_Platform::outbound_key($token); }

/**
 * The protocol 2 signature a signed POST must carry, recomputed from the call's own URL, headers and body (the plugin
 * sends v2 only since protocol 1 was retired; suite 128 pins the canonical string against the backend vectors).
 */
function metisbot_test_v2_signature($url,$headers,$body,$token='test-token'){
    $canonical=MetisBot_AI_Platform::protocol_canonical_string('POST',$url,
        isset($headers['X-MetisBot-Integration-Id'])?$headers['X-MetisBot-Integration-Id']:'',
        isset($headers['X-MetisBot-Timestamp'])?$headers['X-MetisBot-Timestamp']:'',
        isset($headers['X-MetisBot-Nonce'])?$headers['X-MetisBot-Nonce']:'',
        $body);
    return 'v2='.hash_hmac('sha256',$canonical,MetisBot_AI_Platform::protocol_key($token,MetisBot_AI_Platform::PROTOCOL_INBOUND_INFO));
}
