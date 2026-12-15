<?php
require_once __DIR__.'/../harness/load-plugin.php';
function hpc_find($registry,$hook,$method){$out=array();foreach((array)($registry[$hook]??array()) as $e){$cb=$e[1];if(is_array($cb)&&isset($cb[1])&&$cb[1]===$method)$out[]=array('priority'=>$e[0],'args'=>$e[2]);}return $out;}
function hpc_action($hook,$method,$priority,$args){$x=hpc_find($GLOBALS['wp_actions'],$hook,$method);assert_count(1,$x,$hook.'::'.$method);assert_same($priority,$x[0]['priority'],$hook.' priority');assert_same($args,$x[0]['args'],$hook.' accepted args');}
function hpc_filter($hook,$method,$priority,$args){$x=hpc_find($GLOBALS['wp_filters'],$hook,$method);assert_count(1,$x,$hook.'::'.$method);assert_same($priority,$x[0]['priority'],$hook.' priority');assert_same($args,$x[0]['args'],$hook.' accepted args');}

test_case('bootstrap hook priorities and accepted argument counts are exact',function(){
    hpc_action('plugins_loaded','load_textdomain',10,1);hpc_action('plugins_loaded','register_woocommerce_hooks',20,1);
    hpc_action('admin_init','maybe_redirect_to_setup_wizard',1,1);hpc_action('admin_init','handle_admin_actions',10,1);
    hpc_action('init','ensure_health_report_schedule',10,1);hpc_action('init','maybe_install_webhook_tables',20,1);hpc_action('init','ensure_webhook_worker_schedule',21,1);hpc_action('init','maybe_finalize_database_version',22,1);
    hpc_filter('script_loader_tag','filter_widget_script_tag',10,3);hpc_filter('cron_schedules','register_cron_schedules',10,1);
});

test_case('WordPress content taxonomy and URL hook ordering contracts are exact',function(){
    hpc_action('transition_post_status','handle_wordpress_content_transition',20,3);hpc_action('before_delete_post','send_wordpress_content_deleted',15,1);
    hpc_action('created_term','handle_taxonomy_created',20,3);hpc_action('edited_term','handle_taxonomy_updated',20,3);hpc_action('delete_term','handle_taxonomy_deleted',20,5);
    hpc_action('added_term_meta','handle_taxonomy_meta_changed',20,4);hpc_action('updated_term_meta','handle_taxonomy_meta_changed',20,4);hpc_action('deleted_term_meta','handle_taxonomy_meta_changed',20,4);
    hpc_action('set_object_terms','schedule_product_terms_webhook',20,6);
    hpc_action('update_option_permalink_structure','handle_url_configuration_changed',20,3);hpc_action('update_option_home','handle_url_configuration_changed',20,3);hpc_action('update_option_siteurl','handle_url_configuration_changed',20,3);
});

test_case('internal queue health sync and fanout hooks keep exact dispatch signatures',function(){
    hpc_action(MetisBot_AI_Connector::INITIAL_SYNC_HOOK,'run_initial_sync_slice',10,1);hpc_action(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,'run_taxonomy_fanout_slice',10,3);
    hpc_action(MetisBot_AI_Connector::QUEUE_HOOK,'process_queued_http_job',10,1);hpc_action(MetisBot_AI_Connector::HEALTH_REPORT_HOOK,'send_periodic_health_report',10,1);
    hpc_action(MetisBot_AI_Connector::WEBHOOK_WORKER_HOOK,'run_webhook_worker',10,1);hpc_action(MetisBot_AI_Connector::WEBHOOK_CLEANUP_HOOK,'cleanup_webhook_logs',10,1);
});

test_case('WooCommerce listeners register once with exact ordering after plugins_loaded',function(){
    do_action('plugins_loaded');do_action('plugins_loaded');
    hpc_action('woocommerce_new_product','schedule_product_created_webhook',20,1);hpc_action('woocommerce_update_product','schedule_product_updated_webhook',30,1);hpc_action('post_updated','schedule_product_content_webhook',20,3);
    hpc_action('woocommerce_new_product_variation','schedule_product_created_webhook',20,1);hpc_action('woocommerce_update_product_variation','schedule_variation_updated_webhook',20,1);
    hpc_action('before_delete_post','send_product_deleted_webhook',20,1);hpc_action('wp_trash_post','send_product_trashed_webhook',20,1);hpc_action('untrashed_post','schedule_product_updated_webhook',20,1);
    hpc_action('added_post_meta','schedule_product_meta_webhook',20,4);hpc_action('updated_post_meta','schedule_product_meta_webhook',20,4);hpc_action('deleted_post_meta','schedule_product_meta_webhook',20,4);
    hpc_action('woocommerce_product_set_stock','schedule_product_stock_webhook',20,1);hpc_action('woocommerce_variation_set_stock','schedule_product_stock_webhook',20,1);
    hpc_action('update_option_woocommerce_permalinks','handle_url_configuration_changed',20,3);hpc_action(MetisBot_AI_Connector::CRON_HOOK,'send_scheduled_product_webhook',10,2);
});

test_case('product delete listener remains after WordPress content delete listener by priority',function(){
    do_action('plugins_loaded');$wp=hpc_find($GLOBALS['wp_actions'],'before_delete_post','send_wordpress_content_deleted');$woo=hpc_find($GLOBALS['wp_actions'],'before_delete_post','send_product_deleted_webhook');assert_same(15,$wp[0]['priority']);assert_same(20,$woo[0]['priority']);assert_true($wp[0]['priority']<$woo[0]['priority']);
});

exit(run_registered_tests());
