<?php
require_once __DIR__.'/../harness/framework.php';
require_once __DIR__.'/../harness/wp-harness.php';
require_once __DIR__.'/../harness/db-harness.php';

if (!class_exists('WP_Post')) { class WP_Post { public $ID=0,$post_type='',$post_status='',$post_title='',$post_content='',$post_excerpt='',$post_name='',$post_parent=0,$menu_order=0,$post_modified_gmt=''; public function __construct($a=array()){foreach($a as $k=>$v)$this->$k=$v;} } }
if (!class_exists('WP_Term')) { class WP_Term { public $term_id=0,$taxonomy='',$name='',$slug='',$description='',$parent=0,$count=0; public function __construct($a=array()){foreach($a as $k=>$v)$this->$k=$v;} } }
if (!function_exists('sanitize_title')) { function sanitize_title($v){return sanitize_key(str_replace(' ','-',(string)$v));} }
if (!function_exists('mysql2date')) { function mysql2date($format,$date,$translate=true){$ts=strtotime($date.' UTC');return $ts?gmdate($format,$ts):'';} }
if (!function_exists('wp_is_post_revision')) { function wp_is_post_revision($id){return false;} }
if (!function_exists('wp_is_post_autosave')) { function wp_is_post_autosave($id){return false;} }
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($type,$output='names'){
        $names=array('category','post_tag');
        if($output==='objects'){ $o=array();foreach($names as $n)$o[$n]=(object)array('name'=>$n,'public'=>true);return $o; }
        return $names;
    }
}

$root=dirname(__DIR__,2);
require_once $root.'/metisbot-ai.php';

function nw_set_owned($legacy_name,$value){
    if($legacy_name===MetisBot_AI_Webhook_Store::DB_VERSION_OPTION)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY,$value);
    if($legacy_name===MetisBot_AI_Connector::DB_VERSION_OPTION)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY,$value);
    if($legacy_name===MetisBot_AI_Connector::OPTION_NAME)return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY,$value);
    return false;
}

function nw_connector(){return MetisBot_AI_Connector::instance();}
function nw_reset($overrides=array()){
    metisbot_test_reset_wp(); metisbot_test_reset_db();
    MetisBot_AI_Storage::install();
    nw_set_owned(MetisBot_AI_Webhook_Store::DB_VERSION_OPTION,MetisBot_AI_Webhook_Store::DB_VERSION);
    nw_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,MetisBot_AI_Connector::VERSION);
    MetisBot_AI_Runtime_Diagnostics::reset(); MetisBot_AI_Circuit_Breaker::reset();
    $c=nw_connector();set_private($c,'remote_log_guard',false);set_private($c,'woocommerce_hooks_registered',false);
    $o=array_replace_recursive(MetisBot_AI_Connector::default_options(),array(
        'integration_token'=>'test-token','api_key'=>'BOT','setup_completed'=>'1','widget_enabled'=>'1','load_mode'=>'global',
        'webhook_enabled'=>'1','webhook_url'=>'https://metisbot.ir/api/wordpress/webhook','woo_endpoint_enabled'=>'1','wordpress_sync_enabled'=>'1','wordpress_taxonomy_sync_enabled'=>'1',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>true,'auto_learning'=>true,'issued_at_gmt'=>gmdate('c'),'expires_at_gmt'=>gmdate('c',time()+3600),'refresh_after_seconds'=>300),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_created_enabled'=>true,'product_updated_enabled'=>true,'product_deleted_enabled'=>true,'price_changed_enabled'=>true,'stock_changed_enabled'=>true,'product_url_changed_enabled'=>true,'variation_changed_enabled'=>true,'taxonomy_changed_enabled'=>true,'related_changed_enabled'=>true,'issued_at_gmt'=>gmdate('c'),'expires_at_gmt'=>gmdate('c',time()+3600),'refresh_after_seconds'=>300,'version'=>1),
    ),$overrides);
    nw_set_owned(MetisBot_AI_Connector::OPTION_NAME,$o);return array($c,$o);
}
function nw_post($id){$p=new WP_Post(array('ID'=>$id,'post_type'=>'post','post_status'=>'publish','post_title'=>'Post '.$id,'post_content'=>'Content','post_excerpt'=>'Excerpt','post_name'=>'post-'.$id,'post_parent'=>0,'menu_order'=>0,'post_modified_gmt'=>gmdate('Y-m-d H:i:s')));$GLOBALS['wp_posts'][$id]=$p;return $p;}

test_case('widget loader tag has no store cart attributes without WooCommerce',function(){[$c,$o]=nw_reset();assert_same(array(),invoke_private($c,'get_store_cart_attributes'));$out=$c->filter_widget_script_tag('<script id="metisbot-ai-loader-js" src="https://metisbot.ir/x.js"></script>',MetisBot_AI_Connector::HANDLE,'https://metisbot.ir/x.js');foreach(array('data-metisbot-store-api','data-metisbot-cart-url','data-metisbot-checkout-url') as $a)assert_true(strpos($out,$a)===false,$a);});
test_case('plugin loads normally when WooCommerce class is absent',function(){[$c,$o]=nw_reset();assert_false(class_exists('WooCommerce'));assert_false(invoke_private($c,'is_woocommerce_active'));assert_instance_of('MetisBot_AI_Connector',$c);});

test_case('WooCommerce listeners are not registered when WooCommerce is absent',function(){[$c,$o]=nw_reset();$c->register_woocommerce_hooks();assert_false(isset($GLOBALS['wp_actions']['woocommerce_new_product']));assert_false(isset($GLOBALS['wp_actions']['woocommerce_update_product']));assert_false(get_private($c,'woocommerce_hooks_registered'));});

test_case('WooCommerce admin tab degrades to one clear Persian availability notice',function(){[$c,$o]=nw_reset();$GLOBALS['wp_admin_language']='fa_IR';ob_start();invoke_private($c,'render_woocommerce_tab',array($o));$html=ob_get_clean();assert_contains('ووکامرس',$html);assert_contains('فعال نیست',$html);assert_not_contains('woo_endpoint_enabled',$html);});

test_case('product REST permission fails closed with service unavailable when WooCommerce is absent',function(){[$c,$o]=nw_reset();$r=new WP_REST_Request('GET','/metisbot/v1/products');$r->set_header('x-metisbot-key',MetisBot_AI_Platform::outbound_key('test-token'));$result=$c->rest_product_permission_check($r);assert_instance_of('WP_Error',$result);assert_same('metisbot_ai_no_woocommerce',$result->get_error_code());assert_same(503,$result->get_error_data()['status']);});

test_case('Woo feature gate reports runtime dependency missing even when plan and policy allow it',function(){[$c,$o]=nw_reset();$state=invoke_private($c,'get_feature_gate_state',array('woocommerce_products',$o));assert_false($state['active']);assert_true($state['plan']);assert_true($state['panel']);assert_contains('ووکامرس',$state['reason']);});

test_case('WordPress content synchronization remains operational without WooCommerce',function(){[$c,$o]=nw_reset();$p=nw_post(71);$old=clone $p;$old->post_status='draft';$c->handle_wordpress_content_transition('publish','draft',$p);assert_count(1,$GLOBALS['wpdb']->queue);$row=$GLOBALS['wpdb']->queue[0];assert_same('wordpress_content:71',$row['dedupe_key']);assert_same('wordpress.content.created',$row['event_name']);});

test_case('chat widget still enqueues normally without WooCommerce',function(){[$c,$o]=nw_reset();$GLOBALS['wp_is_admin']=false;$c->enqueue_widget();assert_true(!empty($GLOBALS['wp_enqueued_scripts'][MetisBot_AI_Connector::HANDLE]));$script=$GLOBALS['wp_registered_scripts'][MetisBot_AI_Connector::HANDLE]['src'];assert_contains('assets/widget-boot.js',$script);assert_contains('https://metisbot.ir/Widget/download/LoaderV3.js',invoke_private($c,'get_widget_loader_url'));});

test_case('health reports WooCommerce warning but keeps core plugin health evaluable',function(){[$c,$o]=nw_reset();$health=invoke_private($c,'run_health_check',array(false));$json=wp_json_encode($health);assert_contains('WooCommerce is not active.',$json);assert_contains('build_integrity',$json);assert_not_contains('Fatal error',$json);});

exit(run_registered_tests());
