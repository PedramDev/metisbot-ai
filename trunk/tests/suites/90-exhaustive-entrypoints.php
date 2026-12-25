<?php
require_once __DIR__.'/../harness/load-plugin.php';

function ex_reset($overrides=array()) {
    metisbot_test_reset_all();
    $_GET=array(); $_POST=array(); $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/';
    $GLOBALS['wp_admin_language']='fa_IR'; $GLOBALS['wp_is_admin']=true; $GLOBALS['wp_current_user_can']=true;
    return array(metisbot_test_connector(), metisbot_test_options($overrides));
}
function ex_new_connector_with_hooks() {
    metisbot_test_reset_all();
    $r=new ReflectionClass('MetisBot_AI_Connector');
    $c=$r->newInstanceWithoutConstructor();
    invoke_private($c,'__construct');
    return $c;
}

/* Omission gates: a new public entry point or source hook must force this suite to be updated. */
test_case('public connector entry point inventory is exact and review-gated', function(){
    $expected=array(
        'instance','load_textdomain','register_woocommerce_hooks','enqueue_admin_assets','register_cron_schedules',
        'ensure_health_report_schedule','ensure_webhook_worker_schedule','maybe_install_webhook_tables','maybe_finalize_database_version','ensure_initial_sync_schedule','ensure_taxonomy_fanout_schedule',
        'activate','deactivate','uninstall','default_options','generate_token','register_admin_menu','maybe_redirect_to_setup_wizard',
        'handle_admin_actions','admin_notices','render_settings_page','enqueue_widget','filter_widget_script_tag','shortcode_widget',
        'register_rest_routes','rest_token_permission_check','rest_product_permission_check','rest_order_permission_check','rest_customer_orders_permission_check',
        'rest_webhook_queue_status','rest_webhook_worker','rest_status','rest_health','rest_diagnostic','rest_products','rest_product','rest_order','rest_customer_orders',
        'handle_wordpress_content_transition','send_wordpress_content_deleted','handle_taxonomy_created','handle_taxonomy_updated',
        'handle_taxonomy_deleted','handle_taxonomy_meta_changed','run_taxonomy_fanout_slice','handle_url_configuration_changed','run_initial_sync_slice',
        'schedule_product_created_webhook','schedule_product_updated_webhook','schedule_variation_updated_webhook','schedule_product_content_webhook',
        'schedule_product_meta_webhook','schedule_product_stock_webhook','schedule_product_terms_webhook','send_product_trashed_webhook','send_scheduled_product_webhook',
        'send_product_deleted_webhook','process_queued_http_job','run_webhook_worker','cleanup_webhook_logs','send_periodic_health_report',
        'normalize_integration_id','pairing_error_kind','clean_content_for_ai','elementor_text_from_data','non_content_post_types','strip_non_text_markup',
        // metisbot-ai#16 (lease rule shared with the webhook store) and #17 (product text cleaning).
        'lease_state','lease_usable','lease_seconds_for_refresh','record_platform_accepted','platform_accepted_at','plain_text_for_ai','flush_deferred_wordpress_content',
        // 2.4.0: the help center page reads the connector options (widget key) through this callback.
        'help_center_options',
        // Orders after a conversation: the connection and the panel switch for MetisBot_AI_Chat_Orders.
        'chat_orders_context'
    );
    $actual=array();
    $rc=new ReflectionClass('MetisBot_AI_Connector');
    foreach($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m){ if($m->getDeclaringClass()->getName()==='MetisBot_AI_Connector' && $m->getName()!=='__construct') $actual[]=$m->getName(); }
    sort($expected); sort($actual); assert_same($expected,$actual,'A public entry point was added/removed without updating the exhaustive test inventory');
});

test_case('constructor hook inventory is exact before WooCommerce dynamic hooks', function(){
    $c=ex_new_connector_with_hooks();
    $expected=array(
        'plugins_loaded','admin_enqueue_scripts','admin_menu','admin_init','admin_notices','wp_enqueue_scripts','script_loader_tag',
        'rest_api_init','cron_schedules','set_object_terms','transition_post_status','before_delete_post','created_term','edited_term','delete_term',
        'added_term_meta','updated_term_meta','deleted_term_meta','update_option_permalink_structure','update_option_home','update_option_siteurl',
        MetisBot_AI_Connector::INITIAL_SYNC_HOOK,MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,MetisBot_AI_Connector::QUEUE_HOOK,
        MetisBot_AI_Connector::HEALTH_REPORT_HOOK,MetisBot_AI_Connector::WEBHOOK_WORKER_HOOK,MetisBot_AI_Connector::WEBHOOK_CLEANUP_HOOK,
        'init',
        // 2.4.0: MetisBot_AI_Help_Center::register() (shortcode page title, head tags, canonical, sitemap, query vars).
        'document_title_parts','wp_head','get_canonical_url','wp_sitemaps_init','query_vars',
        // MetisBot_AI_Chat_Orders::register() (checkout, order state changes, eraser, its job).
        'woocommerce_checkout_create_order','woocommerce_store_api_checkout_update_order_meta','woocommerce_payment_complete','woocommerce_order_status_changed','woocommerce_order_refunded','woocommerce_refund_deleted','woocommerce_trash_order','woocommerce_untrash_order','trashed_post','untrashed_post','woocommerce_before_delete_order','woocommerce_privacy_remove_order_personal_data',MetisBot_AI_Chat_Orders::JOB_HOOK
    );
    // The harness itself registers metisbot_ai_webhook_cursor_floor (plain counter in tests); the plugin registers no such filter.
    $actual=array_values(array_diff(array_unique(array_merge(array_keys($GLOBALS['wp_actions']),array_keys($GLOBALS['wp_filters']))),array('metisbot_ai_webhook_cursor_floor')));
    sort($expected); sort($actual); assert_same($expected,$actual,'Hook surface drifted without test review');
});

test_case('WooCommerce hook inventory is exact after registration', function(){
    $c=ex_new_connector_with_hooks();
    $c->register_woocommerce_hooks();
    $expected=array('woocommerce_new_product','woocommerce_update_product','woocommerce_new_product_variation','woocommerce_update_product_variation','wp_trash_post','untrashed_post','post_updated','added_post_meta','updated_post_meta','deleted_post_meta','set_object_terms','before_delete_post','update_option_woocommerce_permalinks',MetisBot_AI_Connector::CRON_HOOK);
    foreach($expected as $hook) assert_true(isset($GLOBALS['wp_actions'][$hook]) && count($GLOBALS['wp_actions'][$hook])>=1,'Missing Woo hook '.$hook);
});

test_case('webhook event option key inventory is exact', function(){
    [$c,$o]=ex_reset();
    $keys=invoke_private_static('MetisBot_AI_Connector','webhook_event_option_keys');
    assert_same(array('webhook_event_product_created','webhook_event_product_updated','webhook_event_product_deleted','webhook_event_price_changed','webhook_event_stock_changed','webhook_event_product_url_changed','webhook_event_variation_changed','webhook_event_taxonomy_changed','webhook_event_related_changed'),$keys);
});

/* Admin query/notices/navigation. */
test_case('admin query arg falls back to WordPress GET array and sanitizes scalar input', function(){
    [$c,$o]=ex_reset(); $_GET['page']='<b>metisbot-ai</b>'; assert_same('metisbot-ai',invoke_private($c,'get_admin_query_arg',array('page'))); $_GET['page']=array('x'); assert_same('',invoke_private($c,'get_admin_query_arg',array('page')));
});

test_case('admin URL sanitizer never emits unknown tab', function(){
    [$c,$o]=ex_reset(); $url=invoke_private($c,'admin_url_for_tab',array('../evil')); assert_contains('page=metisbot-ai',$url); assert_contains('tab=dashboard',$url); assert_not_contains('evil',$url);
});

test_case('admin notices are scoped to plugin page and render every result class', function(){
    [$c,$o]=ex_reset();
    $_GET=array('page'=>'other','updated'=>'1'); ob_start(); $c->admin_notices(); $none=ob_get_clean(); assert_same('',$none);
    $_GET=array('page'=>'metisbot-ai','updated'=>'1','health'=>'1','logs_cleared'=>'1','sync_started'=>'1','test_log'=>'1','pairing_success'=>'1','pairing_failed'=>'1','retry_success'=>'1','retry_failed'=>'1','retry_all_count'=>'3');
    ob_start(); $c->admin_notices(); $html=ob_get_clean();
    foreach(array('notice-success','notice-error','3') as $needle) assert_contains($needle,$html);
    assert_true(substr_count($html,'notice ')>=10,'Expected all admin result notices');
});

test_case('admin notice adds file-integrity error when database version mismatches', function(){
    [$c,$o]=ex_reset(); metisbot_test_set_owned(MetisBot_AI_Connector::DB_VERSION_OPTION,'0.0.0',false); $_GET=array('page'=>'metisbot-ai'); ob_start(); $c->admin_notices(); $html=ob_get_clean(); assert_contains('فایل‌های افزونه صحیح نیستند',$html); assert_contains('دوباره',$html);
});

/* Rendering helpers that previously had only indirect coverage. */
test_case('feature gate renderer covers active and blocked-step presentations', function(){
    [$c,$o]=ex_reset(); ob_start(); invoke_private($c,'render_feature_gate',array('wordpress_content',$o,true)); $active=ob_get_clean(); assert_contains('mb-feature',$active); assert_contains('mb-success',$active); assert_contains('mb-gate',$active);
    $o['capabilities']['wordpress_content']=false; ob_start(); invoke_private($c,'render_feature_gate',array('wordpress_content',$o,true)); $blocked=ob_get_clean(); assert_contains('mb-warning',$blocked); assert_contains('mb-gate-step',$blocked); assert_contains('mb-lock-reason',$blocked);
});

test_case('help renderer is empty for no items and ordered for provided items', function(){
    [$c,$o]=ex_reset(); ob_start(); invoke_private($c,'render_help_box',array(array())); assert_same('',ob_get_clean()); ob_start(); invoke_private($c,'render_help_box',array(array('help_sync_1','help_sync_2'))); $html=ob_get_clean(); assert_contains('<ol>',$html); assert_same(2,substr_count($html,'<li>'));
});

test_case('sync object display resolves posts terms and technical fallback', function(){
    [$c,$o]=ex_reset(); metisbot_test_wp_post(11,'page','publish','Page Eleven'); $d=invoke_private($c,'get_sync_object_display',array(array('object_type'=>'wordpress_content','object_id'=>11,'object_key'=>'wordpress_content:11'))); assert_same('Page Eleven',$d['title']); assert_contains('post.php',$d['url']);
    metisbot_test_wp_term(7,'category','News'); $d=invoke_private($c,'get_sync_object_display',array(array('object_type'=>'taxonomy','object_id'=>7,'object_key'=>'wordpress_taxonomy:category:7','subtype'=>'category'))); assert_same('News',$d['title']); assert_contains('edit-tags.php',$d['url']);
    $d=invoke_private($c,'get_sync_object_display',array(array('object_type'=>'other','object_id'=>9,'object_key'=>'other:9'))); assert_same('other:9',$d['title']); assert_same('other:9',$d['technical']);
});

test_case('health log level and raw message humanizers cover known unknown and Persian redaction', function(){
    [$c,$o]=ex_reset(); $GLOBALS['wp_admin_language']='fa_IR';
    assert_contains('ووکامرس',invoke_private($c,'humanize_health_message',array('WooCommerce is active.')));
    assert_contains('بررسی',invoke_private($c,'humanize_health_message',array('Deep check not requested.')));
    assert_same('هشدار',invoke_private($c,'friendly_log_level',array('warning')));
    assert_same('اطلاعات',invoke_private($c,'friendly_log_level',array('info')));
    assert_contains('جزئیات فنی',invoke_private($c,'humanize_log_message',array('HTTP 500 at secret endpoint')));
    assert_same('',invoke_private($c,'humanize_log_message',array('')));
});

test_case('tabs forms capability card and table renderers are directly executable', function(){
    [$c,$o]=ex_reset();
    ob_start(); invoke_private($c,'render_tabs',array('webhooks')); $tabs=ob_get_clean(); assert_contains('nav-tab-active',$tabs); assert_true(substr_count($tabs,'nav-tab')>=9);
    ob_start(); invoke_private($c,'open_form',array('widget')); invoke_private($c,'close_form'); $form=ob_get_clean(); assert_contains('metisbot_ai_action',$form); assert_contains('save_settings',$form); assert_contains('</form>',$form);
    ob_start(); invoke_private($c,'render_capability_card',array($o)); $cap=ob_get_clean(); assert_contains('tsai-step',$cap);
    $item=array('id'=>1,'object_type'=>'wordpress_content','object_id'=>3,'object_key'=>'wordpress_content:3','dedupe_key'=>'wordpress_content:3','event_name'=>'wordpress.content.updated','status'=>'failed','attempts'=>2,'updated_at_gmt'=>gmdate('Y-m-d H:i:s'),'last_error'=>'HTTP 500'); metisbot_test_wp_post(3,'page','publish','P3');
    ob_start(); invoke_private($c,'render_sync_items_table',array(array($item),false)); $sync=ob_get_clean(); assert_contains('P3',$sync); assert_contains('mb-danger',$sync);
    ob_start(); invoke_private($c,'render_failed_items_table',array(array($item))); $failed=ob_get_clean(); assert_contains('retry_failed_item',$failed); assert_contains('queue_id',$failed);
    ob_start(); invoke_private($c,'render_sync_items_table',array(array(),false)); $empty=ob_get_clean(); assert_contains('mb-empty',$empty);
});

test_case('operational status renders connection queue worker circuit and action hints', function(){
    [$c,$o]=ex_reset(); MetisBot_AI_Runtime_Diagnostics::record_connection('auth_failed',401,'bad'); MetisBot_AI_Runtime_Diagnostics::record_worker(15,array('processed'=>1,'sent'=>1,'failed'=>0,'status'=>'done'));
    MetisBot_AI_Circuit_Breaker::record_failure(503,false,'x'); MetisBot_AI_Circuit_Breaker::record_failure(503,false,'x'); MetisBot_AI_Circuit_Breaker::record_failure(503,false,'x');
    $queue=array('byStatus'=>array('pending'=>2,'processing'=>1,'failed'=>4),'lastSentGmt'=>gmdate('Y-m-d H:i:s',time()-100),'oldestPendingGmt'=>gmdate('Y-m-d H:i:s',time()-500));
    ob_start(); invoke_private($c,'render_operational_status',array($o,$queue)); $html=ob_get_clean(); assert_contains('mb-card',$html); assert_contains('mb-inline-notice warning',$html); assert_contains('mb-danger',$html); assert_contains('4',$html); assert_contains('mb-warning',$html);
});

/* Scheduling / taxonomy / platform ingestion internals. */
test_case('single cron helper deduplicates exact hook and arguments', function(){
    [$c,$o]=ex_reset(); invoke_private($c,'ensure_single_cron_event',array('custom_hook',10)); invoke_private($c,'ensure_single_cron_event',array('custom_hook',20)); $x=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']==='custom_hook')); assert_count(1,$x); assert_same(array(),$x[0]['args']);
});

test_case('single action helper deduplicates and clamps negative delay', function(){
    [$c,$o]=ex_reset(); invoke_private($c,'schedule_single_action',array('metisbot_custom',array(1),-5)); invoke_private($c,'schedule_single_action',array('metisbot_custom',array(1),0)); $x=array_values(array_filter($GLOBALS['wp_schedules'],fn($e)=>$e['hook']==='metisbot_custom')); assert_count(1,$x); assert_true($x[0]['timestamp']>=time()-1);
});

test_case('initial sync taxonomy inventory excludes Woo taxonomies and remains unique', function(){
    [$c,$o]=ex_reset(); $GLOBALS['wp_taxonomies']['custom_tax']=true; $tax=invoke_private($c,'get_initial_sync_taxonomies',array($o)); assert_true(in_array('category',$tax,true)); assert_true(in_array('post_tag',$tax,true)); assert_true(in_array('custom_tax',$tax,true)); assert_true(in_array('product_cat',$tax,true)); assert_true(in_array('product_tag',$tax,true)); assert_same(count($tax),count(array_unique($tax)));
});

test_case('taxonomy change helper rejects invalid taxonomy and enqueues valid operation', function(){
    [$c,$o]=ex_reset(); metisbot_test_wp_term(6,'category','Cat6'); invoke_private($c,'handle_taxonomy_change',array('updated',6,'does_not_exist',null)); assert_count(0,$GLOBALS['wpdb']->queue); invoke_private($c,'handle_taxonomy_change',array('updated',6,'category',null)); assert_count(1,$GLOBALS['wpdb']->queue); assert_same('wordpress.taxonomy.updated',$GLOBALS['wpdb']->queue[0]['event_name']);
});

test_case('taxonomy affected-object fanout enqueues syncable posts and ignores Woo products', function(){
    [$c,$o]=ex_reset(); metisbot_test_wp_post(1,'page'); metisbot_test_wp_post(2,'product'); invoke_private($c,'enqueue_taxonomy_affected_objects',array('category',array(1,2,1),'test')); assert_count(1,$GLOBALS['wpdb']->queue); assert_same(1,$GLOBALS['wpdb']->queue[0]['object_id']);
});

test_case('dedicated product event helper rejects unsupported event and queues supported event once', function(){
    [$c,$o]=ex_reset(); metisbot_test_wp_post(22,'product'); $GLOBALS['wc_products'][22]=new WC_Product(22); invoke_private($c,'enqueue_dedicated_product_event',array('unsupported.event',22,'x')); assert_count(0,$GLOBALS['wpdb']->queue); invoke_private($c,'enqueue_dedicated_product_event',array('product.updated',22,'x')); assert_count(1,$GLOBALS['wpdb']->queue);
});

test_case('signed payload post uses canonical target mapping and rejects unknown target', function(){
    [$c,$o]=ex_reset(); $GLOBALS['wp_remote_handler']=fn($u,$a)=>metisbot_test_http_response(200,'{}'); $ok=invoke_private($c,'post_signed_payload',array('webhook',array('event'=>'x'))); assert_true($ok); assert_same('https://metisbot.ir/api/wordpress/webhook',$GLOBALS['wp_remote_calls'][0]['url']); $before=count($GLOBALS['wp_remote_calls']); assert_false(invoke_private($c,'post_signed_payload',array('unknown',array('event'=>'x')))); assert_same($before,count($GLOBALS['wp_remote_calls']));
});

test_case('platform status ingestion persists allowlisted status applies gates and schedules sync only on material change', function(){
    [$c,$o]=ex_reset();
    $body=array('subscriptionStatus'=>array('hasActiveSubscription'=>true,'activePlanNames'=>array('Pro'),'evil'=>'x'),'capabilities'=>array('WordPressContentEnabled'=>true,'WooCommerceBasicEnabled'=>true,'refreshAfterSeconds'=>300),'connectorPolicy'=>array('masterEnabled'=>true,'wordPressContentEnabled'=>true,'wordPressTaxonomiesEnabled'=>true,'wooCommerceProductsEnabled'=>true,'refreshAfterSeconds'=>300,'version'=>8));
    invoke_private($c,'store_platform_status_from_response',array(metisbot_test_http_response(200,wp_json_encode($body)))); $saved=invoke_private($c,'get_options'); assert_true($saved['last_platform_status']['hasActiveSubscription']); assert_false(isset($saved['last_platform_status']['evil'])); assert_same(8,$saved['remote_policy']['version']); assert_not_null(wp_get_scheduled_event(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    $before=count($GLOBALS['wp_schedules']); invoke_private($c,'store_platform_status_from_response',array(metisbot_test_http_response(200,'not-json'))); assert_same($before,count($GLOBALS['wp_schedules']));
});

test_case('compatibility risk detector covers multisite known and heuristic plugins', function(){
    [$c,$o]=ex_reset(); $GLOBALS['wp_multisite']=true; update_option('active_plugins',array('ordinary/plugin.php'),false); $GLOBALS['wp_site_options']['active_sitewide_plugins']=array('wordfence/wordfence.php'=>time(),'my-cache/my-cache.php'=>time()); $GLOBALS['wp_plugins']=array('ordinary/plugin.php'=>array('Name'=>'Ordinary'),'wordfence/wordfence.php'=>array('Name'=>'Wordfence Security'),'my-cache/my-cache.php'=>array('Name'=>'My Cache Optimizer'));
    $risks=invoke_private($c,'detect_compatibility_risks'); $names=array_column($risks,'plugin'); assert_true(in_array('Wordfence Security',$names,true)); assert_true(in_array('My Cache Optimizer',$names,true)); assert_false(in_array('Ordinary',$names,true));
});

/* Store/include class entrypoint omission gates. */
test_case('public store entry point inventory is exact and review-gated', function(){
    $expected=array('queue_table','log_table','sync_table','install','maybe_install','uninstall','schedule_events','unschedule_events','enqueue_product_event','enqueue_content_event','enqueue_taxonomy_event','enqueue_deleted_product','run_worker','kick_self_runner','cleanup_old_logs','get_status','retry_failed_item','retry_all_failed','get_queue_items','get_unsynced_items','database_failure_count','clear_platform_throttle','cursor_floor');
    $actual=array();$rc=new ReflectionClass('MetisBot_AI_Webhook_Store');foreach($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m)if($m->getDeclaringClass()->getName()==='MetisBot_AI_Webhook_Store')$actual[]=$m->getName();sort($expected);sort($actual);assert_same($expected,$actual);
});

test_case('public platform circuit diagnostics lock integrity inventories are exact', function(){
    $expected=array(
      'MetisBot_AI_Platform'=>array('origin','dev_origin','normalize_dev_origin','endpoint','post','protocol_key','outbound_key','connector_key_matches','widget_identity_signature','protocol_canonical_string','signed_headers','confirmed_protocol','note_protocol','remember_pairing_protocol','drop_reason','failure_meta'),
      'MetisBot_AI_Circuit_Breaker'=>array('before_request','record_success','record_failure','get_state','reset','is_transient','is_rate_limited'),
      'MetisBot_AI_Runtime_Diagnostics'=>array('increment','record_worker','record_transport','record_connection','snapshot','reset','flush'),
      'MetisBot_AI_Lock'=>array('acquire','renew','release','delete_all','last_failure_was_db_error'),
      'MetisBot_AI_Build_Integrity'=>array('current','evaluate','read_plugin_version'),
      'MetisBot_AI_Admin_Localization'=>array('language_for_locale','catalog'),
    );
    foreach($expected as $class=>$want){$got=array();$rc=new ReflectionClass($class);foreach($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m)if($m->getDeclaringClass()->getName()===$class)$got[]=$m->getName();sort($want);sort($got);assert_same($want,$got,$class);}
});

test_case('runtime diagnostics explicit flush persists buffered transport and connection state', function(){
    [$c,$o]=ex_reset(); MetisBot_AI_Runtime_Diagnostics::record_transport(12,true,200,false,''); MetisBot_AI_Runtime_Diagnostics::record_connection('verified',200,'ok'); MetisBot_AI_Runtime_Diagnostics::flush(); $raw=metisbot_test_get_owned(MetisBot_AI_Runtime_Diagnostics::OPTION_NAME,array()); assert_same(1,$raw['transport']['count']); assert_same('verified',$raw['connection']['status']);
});

test_case('index guard files are inert and package entry files remain syntax-safe', function(){
    $root=dirname(__DIR__,2); foreach(array('index.php','includes/index.php','languages/index.php','assets/index.php') as $f){$s=file_get_contents($root.'/'.$f); assert_not_contains('eval(',$s); assert_not_contains('base64_decode',$s);} assert_contains('Silence is golden',file_get_contents($root.'/index.php'));
});

exit(run_registered_tests());
