<?php
require_once __DIR__.'/../harness/load-plugin.php';

final class MetisBot_Progress_Fault_Wpdb
{
    public $prefix;
    public $options;
    public $posts;
    public $terms;
    public $term_taxonomy;
    public $insert_id = 0;
    public $last_error = '';
    private $base;

    public function __construct($base)
    {
        $this->base = $base;
        foreach (array('prefix','options','posts','terms','term_taxonomy','insert_id') as $property) {
            $this->{$property} = $base->{$property};
        }
    }
    public function __call($name, $arguments) { return call_user_func_array(array($this->base, $name), $arguments); }
    public function query($prepared)
    {
        $query = is_array($prepared) && isset($prepared['query']) ? (string) $prepared['query'] : (string) $prepared;
        if (strpos($query, 'LAST_INSERT_ID(1)') !== false) {
            $this->last_error = 'injected progress cursor failure';
            return false;
        }
        $result = $this->base->query($prepared);
        $this->insert_id = $this->base->insert_id;
        $this->last_error = $this->base->last_error;
        return $result;
    }
}

function sepd_reset($overrides = array())
{
    metisbot_test_reset_all();
    $base = array(
        'self_runner_enabled'=>'0',
        'webhook_debounce_seconds'=>'0',
        'wordpress_sync_enabled'=>'1',
        'wordpress_taxonomy_sync_enabled'=>'1',
        'woo_endpoint_enabled'=>'0',
        'local_logging_enabled'=>'1',
        'remote_logging_enabled'=>'0',
        'log_level'=>'debug',
        'capabilities'=>array(
            'wordpress_content'=>true,'woocommerce_basic'=>false,'woocommerce_pro'=>false,
            'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600),
        ),
        'remote_policy'=>array(
            'master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,
            'woocommerce_products_enabled'=>false,'taxonomy_changed_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600),
        ),
    );
    metisbot_test_options(array_replace_recursive($base, $overrides));
    return metisbot_test_connector();
}

function sepd_fault_on()
{
    $base = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new MetisBot_Progress_Fault_Wpdb($base);
    return $base;
}
function sepd_fault_off($base) { $GLOBALS['wpdb'] = $base; }

function sepd_set_state($patch)
{
    $state = metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION, array());
    $state = array_replace($state, $patch);
    metisbot_test_set_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION, $state, false);
    return $state;
}

function sepd_log_messages()
{
    return array_map(fn($x)=>(string)($x['message']??''), (array)metisbot_test_get_owned(MetisBot_AI_Connector::LOG_OPTION,array()));
}

test_case('initial content slice never advances durable page when queue persistence fails', function () {
    $c = sepd_reset(array('wordpress_taxonomy_sync_enabled'=>'0'));
    assert_true(invoke_private($c,'start_initial_sync',array('')));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    metisbot_test_wp_post(201,'post');
    $GLOBALS['wp_query_ids']=array(201); $GLOBALS['wp_query_max_pages']=2;
    $before=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    $base=sepd_fault_on(); $c->run_initial_sync_slice(); sepd_fault_off($base);
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_same($before['content_page'],$after['content_page']);
    assert_false(!empty($after['content_done']));
    assert_count(0,$base->queue);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    $c->run_initial_sync_slice();
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_true($after['content_page'] > $before['content_page']);
    assert_count(1,$base->queue);
});

test_case('initial taxonomy slice never advances offset when taxonomy enqueue fails', function () {
    $c=sepd_reset(array('wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'1'));
    assert_true(invoke_private($c,'start_initial_sync',array('')));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    metisbot_test_wp_term(301,'category','T301');
    $before=sepd_set_state(array('content_done'=>true,'product_done'=>true,'taxonomy_done'=>false,'taxonomy_names'=>array('category'),'taxonomy_index'=>0,'taxonomy_offset'=>0));
    $base=sepd_fault_on(); $c->run_initial_sync_slice(); sepd_fault_off($base);
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_same(0,(int)$after['taxonomy_offset']); assert_same(0,(int)$after['taxonomy_index']); assert_false(!empty($after['taxonomy_done']));
    assert_count(0,$base->queue); assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK); $c->run_initial_sync_slice();
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_true(!empty($after['taxonomy_done'])); assert_count(1,$base->queue);
});

test_case('initial Woo product slice never advances page when dedicated enqueue fails', function () {
    $c=sepd_reset(array(
        'wordpress_sync_enabled'=>'0','wordpress_taxonomy_sync_enabled'=>'0','woo_endpoint_enabled'=>'1',
        'capabilities'=>array('wordpress_content'=>false,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>false,'wordpress_taxonomies_enabled'=>false,'woocommerce_products_enabled'=>true,'product_updated_enabled'=>true,'taxonomy_changed_enabled'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'webhook_event_taxonomy_changed'=>'0',
    ));
    assert_true(invoke_private($c,'start_initial_sync',array('product.updated')));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK);
    metisbot_test_wp_post(401,'product'); $GLOBALS['wc_products'][401]=new WC_Product(401);
    $GLOBALS['wp_query_ids']=array(401); $GLOBALS['wp_query_max_pages']=2;
    $before=sepd_set_state(array('content_done'=>true,'product_done'=>false,'taxonomy_done'=>true,'product_page'=>1,'product_event'=>'product.updated'));
    $base=sepd_fault_on(); $c->run_initial_sync_slice(); sepd_fault_off($base);
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_same(1,(int)$after['product_page']); assert_false(!empty($after['product_done'])); assert_count(0,$base->queue);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::INITIAL_SYNC_HOOK));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::INITIAL_SYNC_HOOK); $c->run_initial_sync_slice();
    $after=metisbot_test_get_owned(MetisBot_AI_Connector::INITIAL_SYNC_STATE_OPTION,array());
    assert_true($after['product_page']>1); assert_count(1,$base->queue);
});

test_case('taxonomy fanout keeps current durable page and retries same page when affected-object enqueue fails', function () {
    $c=sepd_reset(); metisbot_test_wp_term(501,'category','T501'); metisbot_test_wp_post(502,'post');
    $GLOBALS['wp_query_ids']=array(502); $GLOBALS['wp_query_max_pages']=2;
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',501,1)));
    $base=sepd_fault_on(); $c->run_taxonomy_fanout_slice('category',501,1); sepd_fault_off($base);
    $state=invoke_private($c,'get_taxonomy_fanout_state'); $entry=array_values($state)[0];
    assert_same(1,(int)$entry['page']); assert_count(0,$base->queue);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',501,1)));
    assert_false((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',501,2)));
    wp_clear_scheduled_hook(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK);
    $c->run_taxonomy_fanout_slice('category',501,1);
    $state=invoke_private($c,'get_taxonomy_fanout_state'); $entry=array_values($state)[0];
    assert_same(2,(int)$entry['page']); assert_count(1,$base->queue);
});

test_case('realtime WordPress content queue failure is observable instead of silently dropped', function () {
    $c=sepd_reset(array('wordpress_taxonomy_sync_enabled'=>'0'));
    $post=metisbot_test_wp_post(551,'post','publish');
    $base=sepd_fault_on(); $c->handle_wordpress_content_transition('publish','draft',$post); sepd_fault_off($base);
    assert_count(0,$base->queue);
    assert_true(in_array('WordPress content transition could not be durably queued.',sepd_log_messages(),true));
});

test_case('realtime taxonomy queue failure is observable while durable fanout recovery remains scheduled', function () {
    $c=sepd_reset(); metisbot_test_wp_term(552,'category','T552');
    $base=sepd_fault_on(); $c->handle_taxonomy_created(552,1,'category'); sepd_fault_off($base);
    assert_count(0,$base->queue);
    assert_true(in_array('Taxonomy event could not be durably queued.',sepd_log_messages(),true));
    $state=invoke_private($c,'get_taxonomy_fanout_state'); assert_count(1,$state); assert_same(1,(int)array_values($state)[0]['page']);
    assert_true((bool)wp_next_scheduled(MetisBot_AI_Connector::TAXONOMY_FANOUT_HOOK,array('category',552,1)));
});

test_case('taxonomy delete affected-object queue failure is observable and cleanup failure is not reported as success', function () {
    $c=sepd_reset();
    $term=metisbot_test_wp_term(555,'category','T555');
    metisbot_test_wp_post(556,'post');
    assert_true(invoke_private($c,'persist_taxonomy_fanout_item',array('category',555,1)));
    $GLOBALS['wp_delete_option_handler']=function($key){
        if ($key === MetisBot_AI_Connector::TAXONOMY_FANOUT_STATE_OPTION) { return false; }
        return true;
    };
    $base=sepd_fault_on();
    $c->handle_taxonomy_deleted(555,1,'category',$term,array(556));
    sepd_fault_off($base);
    $GLOBALS['wp_delete_option_handler']=null;
    assert_count(0,$base->queue);
    $messages=sepd_log_messages();
    assert_true(in_array('Taxonomy delete affected-object fanout could not be fully queued.',$messages,true));
    assert_true(in_array('Deleted taxonomy fanout checkpoint could not be removed; recovery cleanup remains pending.',$messages,true));
    $state=invoke_private($c,'get_taxonomy_fanout_state');
    assert_count(1,$state);
});

test_case('set_object_terms queue failure is observable and never fabricates a queued row', function () {
    $c=sepd_reset(); metisbot_test_wp_post(553,'post'); metisbot_test_wp_term(554,'category','T554');
    $base=sepd_fault_on(); $c->schedule_product_terms_webhook(553,array(554),array(554),'category',false,array()); sepd_fault_off($base);
    assert_count(0,$base->queue);
    assert_true(in_array('WordPress content taxonomy assignment could not be durably queued.',sepd_log_messages(),true));
});

test_case('dedicated product enqueue reports false and never emits queued-success log on DB failure', function () {
    $c=sepd_reset(array(
        'woo_endpoint_enabled'=>'1',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_updated_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),
    ));
    metisbot_test_wp_post(601,'product'); $GLOBALS['wc_products'][601]=new WC_Product(601);
    $base=sepd_fault_on(); $ok=invoke_private($c,'enqueue_dedicated_product_event',array('product.updated',601,'test')); sepd_fault_off($base);
    assert_false($ok); assert_count(0,$base->queue);
    $messages=sepd_log_messages();
    assert_true(in_array('Dedicated product webhook queue persistence failed.',$messages,true));
    assert_false(in_array('Dedicated product webhook queued with pushed product payload.',$messages,true));
});

test_case('product delete enqueue reports failure without queued-success log when Store write fails', function () {
    $c=sepd_reset(array(
        'woo_endpoint_enabled'=>'1',
        'capabilities'=>array('wordpress_content'=>true,'woocommerce_basic'=>true,'woocommerce_pro'=>true,'woocommerce_order_tracking'=>false,'auto_learning'=>false,'expires_at_gmt'=>gmdate('c',time()+3600)),
        'remote_policy'=>array('master_enabled'=>true,'wordpress_content_enabled'=>true,'wordpress_taxonomies_enabled'=>true,'woocommerce_products_enabled'=>true,'product_deleted_enabled'=>true,'expires_at_gmt'=>gmdate('c',time()+3600)),
    ));
    metisbot_test_wp_post(701,'product'); $GLOBALS['wc_products'][701]=new WC_Product(701);
    $base=sepd_fault_on(); $ok=$c->send_product_deleted_webhook(701); sepd_fault_off($base);
    assert_false($ok); assert_count(0,$base->queue);
    $messages=sepd_log_messages();
    assert_true(in_array('Dedicated product delete webhook queue persistence failed.',$messages,true));
    assert_false(in_array('Dedicated product delete webhook queued.',$messages,true));
});

exit(run_registered_tests());
