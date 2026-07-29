<?php
/**
 * Plugin Name: MetisBot AI Connector
 * Plugin URI: https://metisbot.ai/
 * Description: Connects WordPress content and WooCommerce catalog data to MetisBot according to capabilities issued by the active TopShippingAI price plan.
 * Version: 1.8.2
 * Author: MetisBot
 * Requires at least: 6.2
 * Tested up to: 7.0
 * Requires PHP: 7.4
 * WC requires at least: 7.4
 * WC tested up to: 10.9.3
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: metisbot-ai
 * Domain Path: /languages
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('METISBOT_AI_CONNECTOR_VERSION')) {
    define('METISBOT_AI_CONNECTOR_VERSION', '1.8.2');
}
if (!defined('METISBOT_AI_CONNECTOR_DIR')) {
    define('METISBOT_AI_CONNECTOR_DIR', plugin_dir_path(__FILE__));
}

require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-lock.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-webhook-store.php';

add_action('before_woocommerce_init', function () {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

final class MetisBot_AI_Connector
{
    const VERSION = '1.8.2';
    const OPTION_NAME = 'metisbot_ai_connector_options';
    const LOG_OPTION = 'metisbot_ai_connector_logs';
    const HANDLE = 'metisbot-ai-widget-loader';
    const CRON_HOOK = 'metisbot_ai_send_product_webhook';
    const QUEUE_HOOK = 'metisbot_ai_process_http_queue';
    const HEALTH_REPORT_HOOK = 'metisbot_ai_send_health_report';
    const INITIAL_SYNC_HOOK = 'metisbot_ai_initial_sync_slice';
    const TAXONOMY_FANOUT_HOOK = 'metisbot_ai_taxonomy_fanout_slice';
    const HEALTH_INTERVAL_SECONDS = 300;
    const WEBHOOK_WORKER_HOOK = MetisBot_AI_Webhook_Store::WORKER_HOOK;
    const WEBHOOK_CLEANUP_HOOK = MetisBot_AI_Webhook_Store::CLEANUP_HOOK;
    const SETUP_REDIRECT_TRANSIENT = 'metisbot_ai_connector_setup_redirect';
    const HEALTH_TRANSIENT_PREFIX = 'metisbot_ai_health_';

    private static $instance = null;
    private $remote_log_guard = false;
    private $woocommerce_hooks_registered = false;

    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        add_action('plugins_loaded', array($this, 'load_textdomain'));
        add_action('plugins_loaded', array($this, 'register_woocommerce_hooks'), 20);
        add_action('admin_menu', array($this, 'register_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('admin_init', array($this, 'maybe_redirect_to_setup_wizard'), 1);
        add_action('admin_init', array($this, 'handle_admin_actions'));
        add_action('admin_notices', array($this, 'admin_notices'));
        add_filter('cron_schedules', array($this, 'register_cron_schedules'));
        add_action('init', array($this, 'ensure_health_report_schedule'));
        add_action('init', array($this, 'maybe_install_webhook_tables'), 20);
        add_action('init', array($this, 'ensure_webhook_worker_schedule'), 21);

        add_action('wp_enqueue_scripts', array($this, 'enqueue_widget'));
        add_filter('script_loader_tag', array($this, 'filter_widget_script_tag'), 10, 3);
        add_shortcode('metisbot_widget', array($this, 'shortcode_widget'));

        add_action('rest_api_init', array($this, 'register_rest_routes'));

        add_action('transition_post_status', array($this, 'handle_wordpress_content_transition'), 20, 3);
        add_action('before_delete_post', array($this, 'send_wordpress_content_deleted'), 15, 1);
        add_action('created_term', array($this, 'handle_taxonomy_created'), 20, 3);
        add_action('edited_term', array($this, 'handle_taxonomy_updated'), 20, 3);
        add_action('delete_term', array($this, 'handle_taxonomy_deleted'), 20, 5);
        add_action('added_term_meta', array($this, 'handle_taxonomy_meta_changed'), 20, 4);
        add_action('updated_term_meta', array($this, 'handle_taxonomy_meta_changed'), 20, 4);
        add_action('deleted_term_meta', array($this, 'handle_taxonomy_meta_changed'), 20, 4);
        add_action(self::INITIAL_SYNC_HOOK, array($this, 'run_initial_sync_slice'));
        add_action(self::TAXONOMY_FANOUT_HOOK, array($this, 'run_taxonomy_fanout_slice'), 10, 3);

        // This hook handles both normal WordPress taxonomies and WooCommerce taxonomies.
        // The WooCommerce branch is hard-gated by the runtime availability check.
        add_action('set_object_terms', array($this, 'schedule_product_terms_webhook'), 20, 6);
        add_action('update_option_permalink_structure', array($this, 'handle_url_configuration_changed'), 20, 3);
        add_action('update_option_home', array($this, 'handle_url_configuration_changed'), 20, 3);
        add_action('update_option_siteurl', array($this, 'handle_url_configuration_changed'), 20, 3);
        add_action(self::QUEUE_HOOK, array($this, 'process_queued_http_job'), 10, 1);
        add_action(self::HEALTH_REPORT_HOOK, array($this, 'send_periodic_health_report'));
        add_action(self::WEBHOOK_WORKER_HOOK, array($this, 'run_webhook_worker'));
        add_action(self::WEBHOOK_CLEANUP_HOOK, array($this, 'cleanup_webhook_logs'));
    }

    public function load_textdomain()
    {
        load_plugin_textdomain('metisbot-ai', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    /**
     * Register product listeners only when WooCommerce is actually available.
     *
     * The chatbot loader, shortcode, WordPress content synchronization, REST
     * status routes, and administration screens are intentionally registered
     * independently in the constructor so a normal WordPress site can use the
     * chatbot without loading any WooCommerce product listeners.
     */
    public function register_woocommerce_hooks()
    {
        if ($this->woocommerce_hooks_registered || !$this->is_woocommerce_active()) {
            return;
        }

        add_action('woocommerce_new_product', array($this, 'schedule_product_created_webhook'), 20, 1);
        add_action('woocommerce_update_product', array($this, 'schedule_product_updated_webhook'), 30, 1);
        add_action('post_updated', array($this, 'schedule_product_content_webhook'), 20, 3);
        add_action('woocommerce_new_product_variation', array($this, 'schedule_product_created_webhook'), 20, 1);
        add_action('woocommerce_update_product_variation', array($this, 'schedule_variation_updated_webhook'), 20, 1);
        add_action('before_delete_post', array($this, 'send_product_deleted_webhook'), 20, 1);
        add_action('wp_trash_post', array($this, 'send_product_trashed_webhook'), 20, 1);
        add_action('untrashed_post', array($this, 'schedule_product_updated_webhook'), 20, 1);
        add_action('added_post_meta', array($this, 'schedule_product_meta_webhook'), 20, 4);
        add_action('updated_post_meta', array($this, 'schedule_product_meta_webhook'), 20, 4);
        add_action('deleted_post_meta', array($this, 'schedule_product_meta_webhook'), 20, 4);
        add_action('update_option_woocommerce_permalinks', array($this, 'handle_url_configuration_changed'), 20, 3);
        add_action(self::CRON_HOOK, array($this, 'send_scheduled_product_webhook'), 10, 2);

        $this->woocommerce_hooks_registered = true;
    }

    public function enqueue_admin_assets($hook_suffix)
    {
        if ('settings_page_metisbot-ai' !== $hook_suffix) {
            return;
        }

        wp_enqueue_style(
            'metisbot-ai-admin',
            plugins_url('assets/admin.css', __FILE__),
            array(),
            self::VERSION
        );
        wp_enqueue_script(
            'metisbot-ai-admin',
            plugins_url('assets/admin.js', __FILE__),
            array(),
            self::VERSION,
            true
        );
    }

    public function register_cron_schedules($schedules)
    {
        if (!isset($schedules['metisbot_ai_300_seconds'])) {
            $schedules['metisbot_ai_300_seconds'] = array(
                'interval' => self::HEALTH_INTERVAL_SECONDS,
                'display'  => 'Every 300 seconds - MetisBot health report',
            );
        }

        return $schedules;
    }

    public function ensure_health_report_schedule()
    {
        $this->ensure_single_cron_event(self::HEALTH_REPORT_HOOK, 60);
    }

    public function ensure_webhook_worker_schedule()
    {
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::schedule_events();
        }
    }

    private function ensure_single_cron_event($hook, $delay_seconds)
    {
        if (!function_exists('wp_get_scheduled_event')) {
            return;
        }

        $event = wp_get_scheduled_event($hook);

        // Previous 1.4.x builds used a recurring custom 300-second schedule.
        // Some hardened sites can lose the custom interval during WP-Cron reschedule,
        // which produces invalid_schedule errors. Convert those old events to
        // one-shot self-rescheduling events.
        if ($event && !empty($event->schedule)) {
            wp_clear_scheduled_hook($hook);
            $event = false;
        }

        if (!$event) {
            wp_schedule_single_event(time() + max(30, absint($delay_seconds)), $hook);
        }
    }

    public function maybe_install_webhook_tables()
    {
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::maybe_install();
        }
    }

    public static function activate()
    {
        $options = get_option(self::OPTION_NAME);
        if (!is_array($options)) {
            $options = array();
        }

        $options = array_merge(self::default_options(), $options);

        if (empty($options['integration_token'])) {
            $options['integration_token'] = self::generate_token();
        }

        update_option(self::OPTION_NAME, $options, false);
        set_transient(self::SETUP_REDIRECT_TRANSIENT, '1', 60);

        wp_clear_scheduled_hook(self::HEALTH_REPORT_HOOK);
        wp_schedule_single_event(time() + 60, self::HEALTH_REPORT_HOOK);

        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::install();
            MetisBot_AI_Webhook_Store::schedule_events();
        }
    }

    public static function deactivate()
    {
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(self::CRON_HOOK);
            wp_unschedule_hook(self::QUEUE_HOOK);
            wp_unschedule_hook(self::HEALTH_REPORT_HOOK);
            wp_unschedule_hook(self::INITIAL_SYNC_HOOK);
            wp_unschedule_hook(self::TAXONOMY_FANOUT_HOOK);
            wp_unschedule_hook(self::WEBHOOK_WORKER_HOOK);
            wp_unschedule_hook(self::WEBHOOK_CLEANUP_HOOK);
        }
    }

    public static function uninstall()
    {
        delete_option(self::OPTION_NAME);
        delete_option(self::LOG_OPTION);
        delete_option('metisbot_ai_initial_sync_state');
    }

    public static function default_options()
    {
        return array(
            'ui_language'              => 'auto',
            'widget_enabled'           => '0',
            'server_url'               => '',
            'pairing_code'            => '',
            'setup_completed'         => '0',
            'api_key'                  => '',
            'load_mode'                => 'global',
            'anti_optimization_attrs'  => '1',
            'exclude_cart'             => '0',
            'exclude_checkout'         => '1',
            'exclude_my_account'       => '0',
            'excluded_paths'           => '',
            'wordpress_sync_enabled'   => '0',
            'wordpress_taxonomy_sync_enabled' => '0',
            'woo_endpoint_enabled'     => '0',
            'integration_token'        => '',
            'woo_include_unpublished'  => '0',
            'webhook_enabled'          => '0',
            'webhook_url'              => '',
            'local_logging_enabled'    => '1',
            'remote_logging_enabled'   => '0',
            'remote_log_url'           => '',
            'remote_health_url'        => '',
            'last_health_report_gmt'   => '',
            'last_platform_status'     => array(),
            'capabilities'             => array(
                'wordpress_content' => false,
                'woocommerce_basic' => false,
                'woocommerce_pro' => false,
                'woocommerce_order_tracking' => false,
                'auto_learning' => false,
                'issued_at_gmt' => '',
                'expires_at_gmt' => '',
                'refresh_after_seconds' => 300,
            ),
            'remote_policy'            => array(
                'master_enabled' => false,
                'wordpress_content_enabled' => false,
                'wordpress_taxonomies_enabled' => false,
                'woocommerce_products_enabled' => false,
                'product_created_enabled' => false,
                'product_updated_enabled' => false,
                'product_deleted_enabled' => false,
                'price_changed_enabled' => false,
                'stock_changed_enabled' => false,
                'product_url_changed_enabled' => false,
                'variation_changed_enabled' => false,
                'taxonomy_changed_enabled' => false,
                'related_changed_enabled' => false,
                'issued_at_gmt' => '',
                'expires_at_gmt' => '',
                'refresh_after_seconds' => 300,
                'version' => 0,
            ),
            'capability_checked_at_gmt' => '',
            'policy_checked_at_gmt'     => '',
            'last_initial_sync_gmt'     => '',
            'queue_enabled'           => '1',
            'self_runner_enabled'      => '1',
            'self_runner_min_interval_seconds' => '3',
            'webhook_debounce_seconds' => '15',
            'webhook_worker_batch_size' => '10',
            'webhook_max_attempts'     => '5',
            'webhook_http_timeout_seconds' => '8',
            'webhook_log_retention_days' => '30',
            'webhook_cleanup_batch_size' => '1000',
            'webhook_event_product_created' => '1',
            'webhook_event_product_updated' => '1',
            'webhook_event_product_deleted' => '1',
            'webhook_event_price_changed' => '1',
            'webhook_event_stock_changed' => '1',
            'webhook_event_product_url_changed' => '1',
            'webhook_event_variation_changed' => '1',
            'webhook_event_taxonomy_changed' => '1',
            'webhook_event_related_changed' => '1',
            'delta_sync_window_minutes' => '5',
            'log_level'                => 'error',
        );
    }

    public static function generate_token()
    {
        if (function_exists('wp_generate_password')) {
            return wp_generate_password(48, false, false);
        }

        if (function_exists('random_bytes')) {
            return bin2hex(random_bytes(24));
        }

        return wp_hash(uniqid('metisbot-ai-', true));
    }

    private function get_options()
    {
        $options = get_option(self::OPTION_NAME, array());
        if (!is_array($options)) {
            $options = array();
        }

        return array_merge(self::default_options(), $options);
    }

    private function capability_enabled($key, $options = null)
    {
        $options = $options ? $options : $this->get_options();
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        if (empty($capabilities[$key])) {
            return false;
        }

        $expires = isset($capabilities['expires_at_gmt']) ? strtotime((string) $capabilities['expires_at_gmt'] . ' UTC') : false;
        return !$expires || $expires >= time();
    }

    private function capability_lease_expired($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $expires = isset($capabilities['expires_at_gmt']) ? strtotime((string) $capabilities['expires_at_gmt'] . ' UTC') : false;
        return $expires && $expires < time();
    }

    private function remote_policy_enabled($key, $options = null)
    {
        $options = $options ? $options : $this->get_options();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        if (empty($policy['master_enabled']) || empty($policy[$key])) {
            return false;
        }

        $expires = isset($policy['expires_at_gmt']) ? strtotime((string) $policy['expires_at_gmt'] . ' UTC') : false;
        return !$expires || $expires >= time();
    }

    private function remote_policy_lease_expired($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $expires = isset($policy['expires_at_gmt']) ? strtotime((string) $policy['expires_at_gmt'] . ' UTC') : false;
        return $expires && $expires < time();
    }

    private function sanitize_remote_policy($data)
    {
        $data = is_array($data) ? $data : array();
        $refresh = isset($data['refreshAfterSeconds']) ? absint($data['refreshAfterSeconds']) : (isset($data['RefreshAfterSeconds']) ? absint($data['RefreshAfterSeconds']) : 300);
        $refresh = min(3600, max(60, $refresh));
        $issued_value = !empty($data['issuedAtUtc']) ? $data['issuedAtUtc'] : (!empty($data['IssuedAtUtc']) ? $data['IssuedAtUtc'] : gmdate('c'));
        $lease_seconds = min(DAY_IN_SECONDS, max(15 * MINUTE_IN_SECONDS, $refresh * 6));

        $read_bool = static function ($camel, $pascal) use ($data) {
            return !empty($data[$camel]) || !empty($data[$pascal]);
        };

        return array(
            'master_enabled' => $read_bool('masterEnabled', 'MasterEnabled'),
            'wordpress_content_enabled' => $read_bool('wordPressContentEnabled', 'WordPressContentEnabled'),
            'wordpress_taxonomies_enabled' => $read_bool('wordPressTaxonomiesEnabled', 'WordPressTaxonomiesEnabled'),
            'woocommerce_products_enabled' => $read_bool('wooCommerceProductsEnabled', 'WooCommerceProductsEnabled'),
            'product_created_enabled' => $read_bool('productCreatedEnabled', 'ProductCreatedEnabled'),
            'product_updated_enabled' => $read_bool('productUpdatedEnabled', 'ProductUpdatedEnabled'),
            'product_deleted_enabled' => $read_bool('productDeletedEnabled', 'ProductDeletedEnabled'),
            'price_changed_enabled' => $read_bool('priceChangedEnabled', 'PriceChangedEnabled'),
            'stock_changed_enabled' => $read_bool('stockChangedEnabled', 'StockChangedEnabled'),
            'product_url_changed_enabled' => $read_bool('productUrlChangedEnabled', 'ProductUrlChangedEnabled'),
            'variation_changed_enabled' => $read_bool('variationChangedEnabled', 'VariationChangedEnabled'),
            'taxonomy_changed_enabled' => $read_bool('taxonomyChangedEnabled', 'TaxonomyChangedEnabled'),
            'related_changed_enabled' => $read_bool('relatedChangedEnabled', 'RelatedChangedEnabled'),
            'issued_at_gmt' => sanitize_text_field((string) $issued_value),
            'expires_at_gmt' => gmdate('Y-m-d H:i:s', time() + $lease_seconds),
            'refresh_after_seconds' => $refresh,
            'version' => isset($data['version']) ? absint($data['version']) : (isset($data['Version']) ? absint($data['Version']) : 0),
        );
    }

    private function apply_remote_policy($data, &$options)
    {
        if (!is_array($data) || empty($data)) {
            $options['remote_policy'] = self::default_options()['remote_policy'];
            $options['policy_checked_at_gmt'] = gmdate('c');
            return false;
        }

        $previous = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $policy = $this->sanitize_remote_policy($data);
        $options['remote_policy'] = $policy;
        $options['policy_checked_at_gmt'] = gmdate('c');

        if (empty($policy['master_enabled']) || empty($policy['wordpress_content_enabled'])) {
            $options['wordpress_sync_enabled'] = '0';
        }
        if (empty($policy['master_enabled']) || empty($policy['wordpress_taxonomies_enabled'])) {
            $options['wordpress_taxonomy_sync_enabled'] = '0';
        }
        if (empty($policy['master_enabled']) || empty($policy['woocommerce_products_enabled'])) {
            $options['woo_endpoint_enabled'] = '0';
        }
        if (empty($policy['master_enabled'])) {
            $options['webhook_enabled'] = '0';
        }

        $event_map = array(
            'webhook_event_product_created' => 'product_created_enabled',
            'webhook_event_product_updated' => 'product_updated_enabled',
            'webhook_event_product_deleted' => 'product_deleted_enabled',
            'webhook_event_price_changed' => 'price_changed_enabled',
            'webhook_event_stock_changed' => 'stock_changed_enabled',
            'webhook_event_product_url_changed' => 'product_url_changed_enabled',
            'webhook_event_variation_changed' => 'variation_changed_enabled',
            'webhook_event_taxonomy_changed' => 'taxonomy_changed_enabled',
            'webhook_event_related_changed' => 'related_changed_enabled',
        );
        foreach ($event_map as $option_key => $policy_key) {
            if (empty($policy[$policy_key])) {
                $options[$option_key] = '0';
            }
        }

        $material_policy = static function ($value) {
            $value = is_array($value) ? $value : array();
            unset($value['issued_at_gmt'], $value['expires_at_gmt'], $value['refresh_after_seconds']);
            ksort($value);
            return $value;
        };

        // Lease timestamps change on every health refresh. Only an actual policy
        // switch/version change may trigger a new initial synchronization.
        return wp_json_encode($material_policy($previous)) !== wp_json_encode($material_policy($policy));
    }

    private function connector_delivery_is_configured($options)
    {
        return !empty($options['webhook_url']) && !empty($options['integration_token']);
    }

    private function effective_wordpress_content_enabled($options = null)
    {
        $options = $options ? $options : $this->get_options();
        return $this->capability_enabled('wordpress_content', $options)
            && $this->remote_policy_enabled('wordpress_content_enabled', $options)
            && isset($options['wordpress_sync_enabled']) && $options['wordpress_sync_enabled'] === '1'
            && isset($options['webhook_enabled']) && $options['webhook_enabled'] === '1'
            && $this->connector_delivery_is_configured($options);
    }

    private function effective_wordpress_taxonomy_enabled($options = null)
    {
        $options = $options ? $options : $this->get_options();
        return $this->capability_enabled('wordpress_content', $options)
            && $this->remote_policy_enabled('wordpress_taxonomies_enabled', $options)
            && isset($options['wordpress_taxonomy_sync_enabled']) && $options['wordpress_taxonomy_sync_enabled'] === '1'
            && isset($options['webhook_enabled']) && $options['webhook_enabled'] === '1'
            && $this->connector_delivery_is_configured($options);
    }

    private function effective_woocommerce_enabled($options = null)
    {
        $options = $options ? $options : $this->get_options();
        return $this->is_woocommerce_active()
            && $this->capability_enabled('woocommerce_basic', $options)
            && $this->remote_policy_enabled('woocommerce_products_enabled', $options)
            && isset($options['woo_endpoint_enabled']) && $options['woo_endpoint_enabled'] === '1'
            && isset($options['webhook_enabled']) && $options['webhook_enabled'] === '1'
            && $this->connector_delivery_is_configured($options);
    }

    private function should_start_initial_sync_after_settings_save($before, $after, $tab)
    {
        if (!in_array($tab, array('dashboard', 'wordpress', 'woocommerce', 'webhooks'), true)) {
            return false;
        }

        $before_effective = array(
            'wordpress_content' => $this->effective_wordpress_content_enabled($before),
            'wordpress_taxonomy' => $this->effective_wordpress_taxonomy_enabled($before),
            'woocommerce' => $this->effective_woocommerce_enabled($before),
        );
        $after_effective = array(
            'wordpress_content' => $this->effective_wordpress_content_enabled($after),
            'wordpress_taxonomy' => $this->effective_wordpress_taxonomy_enabled($after),
            'woocommerce' => $this->effective_woocommerce_enabled($after),
        );

        foreach ($after_effective as $key => $enabled) {
            if ($enabled && empty($before_effective[$key])) {
                return true;
            }
        }

        if ($after_effective['woocommerce']
            && isset($before['woo_include_unpublished'], $after['woo_include_unpublished'])
            && $before['woo_include_unpublished'] !== '1'
            && $after['woo_include_unpublished'] === '1') {
            return true;
        }

        if ($after_effective['woocommerce']) {
            foreach (array(
                'webhook_event_product_updated',
                'webhook_event_variation_changed',
                'webhook_event_taxonomy_changed',
            ) as $event_option) {
                $was_enabled = isset($before[$event_option]) && $before[$event_option] === '1';
                $is_enabled = isset($after[$event_option]) && $after[$event_option] === '1';
                if (!$was_enabled && $is_enabled) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sanitize_remote_capabilities($data)
    {
        $data = is_array($data) ? $data : array();
        $refresh = isset($data['refreshAfterSeconds']) ? absint($data['refreshAfterSeconds']) : (isset($data['RefreshAfterSeconds']) ? absint($data['RefreshAfterSeconds']) : 300);
        $refresh = min(3600, max(60, $refresh));
        $issued_value = !empty($data['issuedAtUtc']) ? $data['issuedAtUtc'] : (!empty($data['IssuedAtUtc']) ? $data['IssuedAtUtc'] : gmdate('c'));
        $issued = sanitize_text_field((string) $issued_value);
        $lease_seconds = min(DAY_IN_SECONDS, max(15 * MINUTE_IN_SECONDS, $refresh * 6));

        return array(
            'wordpress_content' => !empty($data['wordPressContentEnabled']) || !empty($data['WordPressContentEnabled']),
            'woocommerce_basic' => !empty($data['wooCommerceBasicEnabled']) || !empty($data['WooCommerceBasicEnabled']),
            'woocommerce_pro' => !empty($data['wooCommerceProEnabled']) || !empty($data['WooCommerceProEnabled']),
            'woocommerce_order_tracking' => !empty($data['wooCommerceOrderTrackingEnabled']) || !empty($data['WooCommerceOrderTrackingEnabled']),
            'auto_learning' => !empty($data['autoLearningEnabled']) || !empty($data['AutoLearningEnabled']),
            'issued_at_gmt' => $issued,
            'expires_at_gmt' => gmdate('Y-m-d H:i:s', time() + $lease_seconds),
            'refresh_after_seconds' => $refresh,
        );
    }

    private function apply_remote_capabilities($data, &$options, $legacy = array())
    {
        $previous = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        if (!is_array($data) || empty($data)) {
            $data = array(
                'wordPressContentEnabled' => !empty($legacy['wordPressAddonEnabled']),
                'wooCommerceBasicEnabled' => !empty($legacy['wooCommerceAddonEnabled']),
                'wooCommerceProEnabled' => !empty($legacy['wooCommerceProAddonEnabled']),
                'wooCommerceOrderTrackingEnabled' => !empty($legacy['wooCommerceOrderTrackingEnabled']),
                'autoLearningEnabled' => false,
                'issuedAtUtc' => gmdate('c'),
                'refreshAfterSeconds' => 300,
            );
        }

        $capabilities = $this->sanitize_remote_capabilities($data);
        $options['capabilities'] = $capabilities;
        $options['capability_checked_at_gmt'] = gmdate('c');

        $new_wordpress = !empty($capabilities['wordpress_content']) && empty($previous['wordpress_content']);
        $new_woo = !empty($capabilities['woocommerce_basic']) && empty($previous['woocommerce_basic']);
        $new_woo_pro = !empty($capabilities['woocommerce_pro']) && empty($previous['woocommerce_pro']);

        // The price plan grants permission but never turns local synchronization on.
        // Site administrators must explicitly enable the matching WordPress settings.
        if (empty($capabilities['wordpress_content'])) {
            $options['wordpress_sync_enabled'] = '0';
            $options['wordpress_taxonomy_sync_enabled'] = '0';
        }

        if (empty($capabilities['woocommerce_basic'])) {
            $options['woo_endpoint_enabled'] = '0';
        }

        if (empty($capabilities['woocommerce_pro'])) {
            $options['webhook_event_variation_changed'] = '0';
            $options['webhook_event_related_changed'] = '0';
        }

        if (empty($capabilities['wordpress_content']) && empty($capabilities['woocommerce_basic'])) {
            $options['webhook_enabled'] = '0';
        }

        return $new_wordpress || $new_woo || $new_woo_pro;
    }

    private function current_language($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $language = isset($options['ui_language']) ? (string) $options['ui_language'] : 'auto';

        if (in_array($language, array('fa', 'en', 'fr'), true)) {
            return $language;
        }

        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $locale = strtolower((string) $locale);
        if (strpos($locale, 'fa') === 0) {
            return 'fa';
        }
        if (strpos($locale, 'fr') === 0) {
            return 'fr';
        }

        return 'en';
    }

    private function t($key, $args = array())
    {
        $strings = self::strings();
        $overrides = self::ui_strings_v180();
        foreach (array('en', 'fa', 'fr') as $language) {
            if (!isset($strings[$language]) || !is_array($strings[$language])) {
                $strings[$language] = array();
            }
            if (isset($overrides[$language]) && is_array($overrides[$language])) {
                $strings[$language] = array_replace($strings[$language], $overrides[$language]);
            }
        }

        $lang = $this->current_language();
        $text = isset($strings[$lang][$key]) ? $strings[$lang][$key] : (isset($strings['en'][$key]) ? $strings['en'][$key] : $key);
        $options = $this->get_options();
        $requested_language = isset($options['ui_language']) ? (string) $options['ui_language'] : 'auto';
        if ($requested_language === 'auto' && isset($strings['en'][$key])) {
            $translated = translate($strings['en'][$key], 'metisbot-ai');
            // Keep the complete built-in language pack when a compiled catalog is
            // missing or older than this plugin version.
            if ($lang === 'en' || $translated !== $strings['en'][$key]) {
                $text = $translated;
            }
        }
        $text = apply_filters('metisbot_ai_translation', $text, $key, $lang);

        if (!empty($args)) {
            $text = vsprintf($text, $args);
        }

        return $text;
    }

    private static function strings()
    {
        return array(
            'en' => array(
                'menu_title' => 'MetisBot',
                'page_title' => 'MetisBot Connector',
                'intro' => 'Connect this store to MetisBot, show the chat widget, and send selected product updates securely.',
                'saved' => 'MetisBot settings saved.',
                'health_done' => 'Health check completed.',
                'logs_cleared' => 'Diagnostic logs cleared.',
                'test_log_sent' => 'Test diagnostic log was created.',
                'no_permission' => 'You do not have permission to change these settings.',
                'tab_setup' => 'Setup Wizard',
                'tab_widget' => 'Widget',
                'tab_wordpress' => 'WordPress Content',
                'tab_woocommerce' => 'WooCommerce',
                'tab_webhooks' => 'Webhooks & Logs',
                'tab_health' => 'Health Check',
                'tab_cron' => 'Cron Help',
                'tab_language' => 'Language',
                'save_settings' => 'Save settings',
                'widget_heading' => 'Chatbot Widget',
                'enable_widget' => 'Enable widget',
                'enable_widget_desc' => 'Load chatbot on the public website.',
                'server_url' => 'MetisBot server URL',
                'server_url_desc' => 'Enter the MetisBot platform address. Example: https://app.example.com',
                'api_key' => 'Bot key',
                'load_mode' => 'Load mode',
                'load_global' => 'All public pages',
                'load_shortcode' => 'Only where shortcode is used',
                'shortcode_desc' => 'Shortcode: [metisbot_widget]',
                'compat' => 'Cache/security plugin compatibility',
                'compat_desc' => 'Helps the chat widget load correctly when cache, speed, or security plugins are active.',
                'wc_exclusions' => 'WooCommerce page exclusions',
                'exclude_checkout' => 'Do not load on checkout',
                'exclude_cart' => 'Do not load on cart',
                'exclude_account' => 'Do not load on My Account',
                'excluded_paths' => 'Excluded paths',
                'excluded_paths_desc' => 'One path per line. The widget will not load when the current URL path starts with one of these values.',
                'generated_script' => 'Widget loader URL',
                'generated_script_desc' => 'WordPress loads this URL automatically through the script enqueue system.',
                'woo_warning' => 'WooCommerce is not active. The chatbot loader can still work, but product endpoints will return an error until WooCommerce is enabled.',
                'wordpress_heading' => 'WordPress content sync',
                'enable_wordpress_sync' => 'Enable WordPress content sync',
                'wordpress_sync_desc' => 'Push published posts, pages and public custom post types when the purchased plan includes WordPress Content Sync.',
                'enable_wordpress_taxonomy_sync' => 'Enable WordPress category and taxonomy sync',
                'wordpress_taxonomy_sync_desc' => 'Push categories, tags and public custom taxonomies, then refresh affected content.',
                'capability_locked' => 'Locked by the current MetisBot plan.',
                'capabilities_heading' => 'Plan capabilities',
                'capability_wordpress' => 'WordPress content',
                'capability_woo_basic' => 'WooCommerce Basic',
                'capability_woo_pro' => 'WooCommerce Pro',
                'capability_order_tracking' => 'Order tracking',
                'capability_active' => 'Active',
                'capability_inactive' => 'Not included',
                'capability_expired' => 'Capability lease expired; refresh health/pairing.',
                'sync_now' => 'Start full synchronization',
                'sync_started' => 'Initial synchronization was scheduled.',
                'woo_heading' => 'WooCommerce connection',
                'enable_product_endpoint' => 'Enable product endpoint',
                'endpoint_desc' => 'Only enable this when MetisBot needs to read products for setup or recovery.',
                'integration_token' => 'Integration token',
                'regenerate_token' => 'Regenerate token when saving settings',
                'token_desc' => 'Keep this token private. MetisBot uses it to identify this store securely.',
                'dotnet_key' => 'Connector key for MetisBot panel',
                'dotnet_key_desc' => 'Copy this value into the MetisBot panel when you create or edit the WordPress connection.',
                'product_visibility' => 'Product visibility',
                'include_unpublished' => 'Include draft/private/pending products in the API response.',
                'include_unpublished_desc' => 'Leave disabled unless the AI platform must index products that are not publicly published.',
                'products_endpoint' => 'Products endpoint',
                'products_endpoint_desc' => 'Used by MetisBot for setup, recovery, and product checks. It is protected by your connector token.',
                'single_product_endpoint' => 'Single product endpoint',
                'status_endpoint' => 'Status endpoint',
                'health_endpoint' => 'Health endpoint',
                'auth_examples' => 'Secure access examples',
                'webhooks_heading' => 'Product update webhooks',
                'enable_webhooks' => 'Enable webhooks',
                'enable_webhooks_desc' => 'Send selected product changes to MetisBot.',
                'webhook_url' => 'Webhook URL',
                'webhook_desc' => 'MetisBot verifies each request automatically. Do not share your connector token.',
                'event_subscriptions' => 'Webhook event subscriptions',
                'object_label' => 'Object',
                'event_label' => 'Event',
                'cursor_label' => 'Cursor',
                'updated_gmt_label' => 'Updated GMT',
                'error_label' => 'Error',
                'logs_heading' => 'Diagnostic logs',
                'local_logs' => 'Local logging',
                'local_logs_desc' => 'Keep recent connector messages in WordPress for troubleshooting.',
                'remote_logs' => 'Remote diagnostic logs',
                'remote_logs_desc' => 'Send important connector messages to MetisBot support when enabled.',
                'remote_log_url' => 'Remote log URL',
                'log_level' => 'Log level',
                'log_error' => 'Errors only',
                'log_info' => 'Info and errors',
                'log_debug' => 'Debug, info, and errors',
                'clear_logs' => 'Clear logs',
                'send_test_log' => 'Create test log',
                'recent_logs' => 'Recent logs',
                'no_logs' => 'No logs yet.',
                'health_heading' => 'Health Check',
                'run_health' => 'Run health check',
                'check' => 'Check',
                'status' => 'Status',
                'message' => 'Message',
                'pass' => 'Pass',
                'warn' => 'Warning',
                'fail' => 'Fail',
                'not_run' => 'No health check has been run in this session.',
                'cron_heading' => 'Cron Job Help',
                'cron_intro' => 'MetisBot uses scheduled tasks to send product updates and health reports. If your hosting disables WP-Cron, add one server cron job.',
                'cron_cpanel_php' => 'cPanel / DirectAdmin when only PHP scripts are allowed',
                'cron_cpanel_url' => 'cPanel / DirectAdmin with URL commands allowed',
                'cron_vps' => 'VPS / Linux server',
                'cron_note' => 'After adding a real cron job, you may set DISABLE_WP_CRON to true in wp-config.php. Do this only after the server cron works.',
                'cron_path_note' => 'Replace the path with the real public_html or WordPress installation path.',
                'cron_php_only_runner' => 'PHP-only hosting runner file',
                'cron_php_only_runner_desc' => 'If the hosting panel asks only for a PHP script path and rejects commands, use this file path. This runner is CLI-only and returns 403 when requested over HTTP.',
                'language_heading' => 'Language',
                'ui_language' => 'Plugin admin language',
                'lang_auto' => 'Auto based on WordPress locale',
                'lang_en' => 'English',
                'lang_fa' => 'Persian',
                'health_wordpress' => 'WordPress',
                'health_php' => 'PHP',
                'health_rest' => 'REST API',
                'health_widget_config' => 'Widget configuration',
                'health_widget_script' => 'Widget script reachability',
                'health_woocommerce' => 'WooCommerce',
                'health_product_endpoint' => 'Product endpoint',
                'health_token' => 'Integration token',
                'health_cron' => 'WP-Cron',
                'health_webhook' => 'Webhooks',
                'health_logging' => 'Logging',
                'health_compatibility' => 'Compatibility risks',
                'health_report_status' => 'Automatic health reports',
                'platform_status' => 'Platform plan status',
                'setup_heading' => 'Setup Wizard',
                'setup_intro' => 'Connect this WordPress site to MetisBot by pairing code or manual configuration.',
                'setup_step_connection' => 'Connection',
                'setup_step_widget' => 'Widget',
                'setup_step_woocommerce' => 'WooCommerce',
                'setup_step_health' => 'Health Check',
                'pairing_code' => 'Pairing code',
                'connect_pairing' => 'Connect with pairing code',
                'setup_step_health' => 'System check',
                'pairing_desc' => 'Create a WordPress connection in the MetisBot panel, copy the pairing code, and enter it here.',
                'pairing_success' => 'Pairing completed and settings were applied.',
                'pairing_failed' => 'Pairing failed. Check the server URL and pairing code.',
                'diagnostic_report' => 'Diagnostic Report',
                'download_diagnostic' => 'Download diagnostic report',
                'diagnostic_desc' => 'Downloads a support report. Private tokens and keys are removed.',
                'delta_sync' => 'Delta sync',
                'delta_sync_desc' => 'MetisBot can check only products changed after a specific time when recovery is needed.',
                'queue_status' => 'Queue / retry',
                'queue_desc' => 'HTTP webhooks and remote logs are queued through Action Scheduler when available, with WP-Cron fallback and retry backoff.',
                'queue_enabled' => 'Enable queue/retry for outbound HTTP jobs',

                'lang_fr' => 'French',
                'webhook_events_to_send' => 'Product changes to send',
                'event_product_created' => 'New products',
                'event_product_updated' => 'Product details',
                'event_product_deleted' => 'Deleted or restored products',
                'event_price_changed' => 'Price changes',
                'event_stock_changed' => 'Stock changes',
                'event_product_url_changed' => 'Product URL or slug changes',
                'sync_gate_heading' => 'Effective synchronization gate',
                'sync_gate_desc' => 'An event is sent only when the integration is active, the purchased plan includes it, the MetisBot panel policy allows it, and the corresponding WordPress switch is enabled.',
                'queued_items' => 'Items in the delivery queue',
                'unsynced_items' => 'Items not synchronized',
                'no_sync_items' => 'No matching items.',
                'event_variation_changed' => 'Variation changes',
                'event_taxonomy_changed' => 'Categories, tags, brands and attributes',
                'event_related_changed' => 'Related, upsell and cross-sell products',
                'dedicated_worker' => 'Webhook sender',
                'self_runner_enabled_label' => 'Send queued updates automatically',
                'self_runner_desc' => 'Keeps product updates moving even before the next WordPress cron run. WordPress cron is still used as a backup.',
                'debounce_seconds' => 'Delay before sending updates',
                'debounce_desc' => 'If the same product changes again during this delay, only the latest update is sent.',
                'log_retention_days' => 'Keep webhook logs for',
                'days' => 'days',
                'time_gmt' => 'Time (GMT)',
                'level' => 'Level',
                'context' => 'Details',
                'last_health_report' => 'Last health report',
                'next' => 'Next',
                'webhook_queue_title' => 'Webhook queue',
                'health_endpoint_short' => 'Health',
                'products_endpoint_short' => 'Products',
                'webhook_plan_note' => 'These choices are reported to MetisBot so your WordPress webhook plan can be applied correctly.',
                'copy' => 'Copy',
            ),
            'fa' => array(
                'menu_title' => 'MetisBot',
                'page_title' => 'اتصال MetisBot',
                'intro' => 'لود کردن ویجت چت بات از سمت .NET و ساخت یک پل امن برای سینک محصولات ووکامرس.',
                'saved' => 'تنظیمات MetisBot ذخیره شد.',
                'health_done' => 'بررسی سلامت انجام شد.',
                'logs_cleared' => 'لاگ های تشخیصی پاک شد.',
                'test_log_sent' => 'لاگ تست ساخته شد.',
                'no_permission' => 'شما دسترسی لازم برای تغییر این تنظیمات را ندارید.',
                'tab_setup' => 'راه اندازی',
                'tab_widget' => 'ویجت',
                'tab_wordpress' => 'محتوای وردپرس',
                'tab_woocommerce' => 'ووکامرس',
                'tab_webhooks' => 'وب هوک و لاگ',
                'tab_health' => 'Health Check',
                'tab_cron' => 'راهنمای Cron',
                'tab_language' => 'زبان',
                'save_settings' => 'ذخیره تنظیمات',
                'widget_heading' => 'ویجت چت بات',
                'enable_widget' => 'فعال سازی ویجت',
                'enable_widget_desc' => 'چت بات در سایت عمومی لود شود.',
                'server_url' => 'آدرس سرور .NET',
                'server_url_desc' => 'آدرس پایه نرم افزار .NET بدون اسلش انتهایی.',
                'api_key' => 'کلید API بات',
                'load_mode' => 'حالت لود',
                'load_global' => 'همه صفحات عمومی',
                'load_shortcode' => 'فقط جایی که شورت کد استفاده شده',
                'shortcode_desc' => 'شورت کد: [metisbot_widget]',
                'compat' => 'سازگاری با کش و افزونه های امنیتی',
                'compat_desc' => 'اضافه کردن async/defer و attribute های no-optimize برای کاهش تداخل با کش، minify، Cloudflare Rocket Loader، LiteSpeed و ابزارهای مشابه.',
                'wc_exclusions' => 'مستثنی کردن صفحات ووکامرس',
                'exclude_checkout' => 'در صفحه تسویه حساب لود نشود',
                'exclude_cart' => 'در صفحه سبد خرید لود نشود',
                'exclude_account' => 'در صفحه حساب کاربری لود نشود',
                'excluded_paths' => 'مسیرهای مستثنی',
                'excluded_paths_desc' => 'هر مسیر در یک خط. اگر مسیر URL فعلی با یکی از این مقدارها شروع شود، ویجت لود نمی شود.',
                'generated_script' => 'آدرس بارگذار ابزارک',
                'generated_script_desc' => 'وردپرس این آدرس را به صورت خودکار از طریق سیستم استاندارد enqueue بارگذاری می کند.',
                'woo_warning' => 'ووکامرس فعال نیست. لودر چت بات همچنان می تواند کار کند، اما endpoint محصولات تا زمان فعال شدن ووکامرس خطا می دهد.',
                'wordpress_heading' => 'همگام‌سازی محتوای وردپرس',
                'enable_wordpress_sync' => 'فعال‌سازی ارسال محتوای وردپرس',
                'wordpress_sync_desc' => 'نوشته‌ها، برگه‌ها و پست‌تایپ‌های عمومی منتشرشده فقط در صورت وجود قابلیت WordPress Content Sync در پلن ارسال می‌شوند.',
                'enable_wordpress_taxonomy_sync' => 'فعال‌سازی همگام‌سازی دسته‌بندی و taxonomy وردپرس',
                'wordpress_taxonomy_sync_desc' => 'دسته‌بندی‌ها، برچسب‌ها و taxonomyهای عمومی را ارسال و محتوای مرتبط را دوباره همگام می‌کند.',
                'capability_locked' => 'این قابلیت در پلن فعلی MetisBot فعال نیست.',
                'capabilities_heading' => 'قابلیت‌های پلن',
                'capability_wordpress' => 'محتوای وردپرس',
                'capability_woo_basic' => 'ووکامرس پایه',
                'capability_woo_pro' => 'ووکامرس حرفه‌ای',
                'capability_order_tracking' => 'رهگیری سفارش',
                'capability_active' => 'فعال',
                'capability_inactive' => 'خریداری نشده',
                'capability_expired' => 'اعتبار قابلیت‌ها منقضی شده است؛ Health یا Pairing را تازه‌سازی کنید.',
                'sync_now' => 'شروع همگام‌سازی کامل',
                'sync_started' => 'همگام‌سازی اولیه زمان‌بندی شد.',
                'woo_heading' => 'پل ووکامرس',
                'enable_product_endpoint' => 'فعال سازی endpoint محصولات',
                'endpoint_desc' => 'یک endpoint فقط خواندنی و محافظت شده با token برای MetisBot منتشر می کند.',
                'integration_token' => 'توکن اتصال',
                'regenerate_token' => 'هنگام ذخیره تنظیمات، توکن جدید ساخته شود',
                'token_desc' => 'این توکن را با X-MetisBot-Key یا Authorization: Bearer ارسال کنید. توکن را داخل URL قرار ندهید.',
                'dotnet_key' => 'مقدار ExternalStoreKey در .NET',
                'dotnet_key_desc' => 'این مقدار را در فیلد ExternalStoreKey اتصال .NET بگذارید تا سرویس سینک .NET به جای WooCommerce REST API اصلی، از endpoint همین پلاگین استفاده کند.',
                'product_visibility' => 'نمایش محصولات',
                'include_unpublished' => 'محصولات draft/private/pending هم در API برگردانده شوند.',
                'include_unpublished_desc' => 'فقط وقتی فعال کنید که پلتفرم AI باید محصولات منتشر نشده را هم index کند.',
                'products_endpoint' => 'Endpoint محصولات',
                'products_endpoint_desc' => 'صفحه بندی: ?page=1&per_page=50. حداکثر per_page برابر 100 است.',
                'single_product_endpoint' => 'Endpoint یک محصول',
                'status_endpoint' => 'Endpoint وضعیت',
                'health_endpoint' => 'Endpoint سلامت',
                'auth_examples' => 'نمونه احراز هویت',
                'webhooks_heading' => 'وب هوک خروجی محصولات',
                'enable_webhooks' => 'فعال سازی وب هوک',
                'enable_webhooks_desc' => 'رویدادهای ساخت، ویرایش و حذف محصول به پلتفرم .NET ارسال شود.',
                'webhook_url' => 'آدرس Webhook',
                'webhook_desc' => 'درخواست ها با X-MetisBot-Signature امضا می شوند: HMAC-SHA256(timestamp.body, integration token).',
                'event_subscriptions' => 'رویدادهای قابل ارسال',
                'object_label' => 'شیء',
                'event_label' => 'رویداد',
                'cursor_label' => 'Cursor',
                'updated_gmt_label' => 'آخرین تغییر GMT',
                'error_label' => 'خطا',
                'logs_heading' => 'لاگ های تشخیصی',
                'local_logs' => 'لاگ محلی',
                'local_logs_desc' => 'آخرین رویدادهای پلاگین داخل option های وردپرس نگهداری می شود. حداکثر 100 رکورد.',
                'remote_logs' => 'ارسال لاگ تشخیصی به سیستم ما',
                'remote_logs_desc' => 'در صورت فعال بودن، لاگ های تشخیصی به صورت امضا شده به پلتفرم MetisBot ارسال می شوند.',
                'remote_log_url' => 'آدرس دریافت لاگ',
                'log_level' => 'سطح لاگ',
                'log_error' => 'فقط خطاها',
                'log_info' => 'اطلاعات و خطاها',
                'log_debug' => 'دیباگ، اطلاعات و خطاها',
                'clear_logs' => 'پاک کردن لاگ ها',
                'send_test_log' => 'ساخت لاگ تست',
                'recent_logs' => 'لاگ های اخیر',
                'no_logs' => 'هنوز لاگی وجود ندارد.',
                'health_heading' => 'بررسی سلامت',
                'run_health' => 'اجرای بررسی سلامت',
                'check' => 'بررسی',
                'status' => 'وضعیت',
                'message' => 'پیام',
                'pass' => 'موفق',
                'warn' => 'هشدار',
                'fail' => 'خطا',
                'not_run' => 'در این نشست هنوز health check اجرا نشده است.',
                'cron_heading' => 'راهنمای Cron Job',
                'cron_intro' => 'این کانکتور برای وب هوک های تاخیری محصول از WP-Cron استفاده می کند. اگر WP-Cron غیرفعال یا نامطمئن است، یک cron واقعی روی سرور اضافه کنید.',
                'cron_cpanel_php' => 'cPanel / DirectAdmin وقتی فقط اسکریپت PHP مجاز است',
                'cron_cpanel_url' => 'cPanel / DirectAdmin وقتی دستور URL مجاز است',
                'cron_vps' => 'VPS / سرور لینوکسی',
                'cron_note' => 'بعد از اضافه کردن cron واقعی، می توانید DISABLE_WP_CRON را در wp-config.php روی true بگذارید. فقط بعد از اطمینان از اجرای cron این کار را انجام دهید.',
                'cron_path_note' => 'مسیر را با مسیر واقعی public_html یا مسیر نصب وردپرس جایگزین کنید.',
                'cron_php_only_runner' => 'فایل اجرا کننده برای هاست های فقط PHP',
                'cron_php_only_runner_desc' => 'اگر پنل هاست فقط مسیر فایل PHP قبول می کند و دستور cron را رد می کند، از این مسیر فایل استفاده کنید. این runner فقط در CLI اجرا می شود و در درخواست HTTP خطای 403 می دهد.',
                'language_heading' => 'زبان',
                'ui_language' => 'زبان ادمین پلاگین',
                'lang_auto' => 'خودکار بر اساس زبان وردپرس',
                'lang_en' => 'انگلیسی',
                'lang_fa' => 'فارسی',
                'health_wordpress' => 'وردپرس',
                'health_php' => 'PHP',
                'health_rest' => 'REST API',
                'health_widget_config' => 'تنظیمات ویجت',
                'health_widget_script' => 'دسترسی به اسکریپت ویجت',
                'health_woocommerce' => 'ووکامرس',
                'health_product_endpoint' => 'Endpoint محصولات',
                'health_token' => 'توکن اتصال',
                'health_cron' => 'WP-Cron',
                'health_webhook' => 'وب هوک',
                'health_logging' => 'لاگ',
                'health_compatibility' => 'ریسک های سازگاری',
                'health_report_status' => 'ارسال خودکار Health',
                'platform_status' => 'وضعیت پلن در پلتفرم',
                'setup_heading' => 'ویزارد راه اندازی',
                'setup_intro' => 'این سایت وردپرسی را با pairing code یا تنظیم دستی به MetisBot وصل کنید.',
                'setup_step_connection' => 'اتصال',
                'setup_step_widget' => 'ویجت',
                'setup_step_woocommerce' => 'ووکامرس',
                'setup_step_health' => 'بررسی سلامت',
                'pairing_code' => 'کد اتصال',
                'connect_pairing' => 'اتصال با pairing code',
                'pairing_desc' => 'در پنل .NET یک integration بسازید و ExternalStoreKey را روی pairing:CODE بگذارید، سپس همان کد را اینجا وارد کنید.',
                'pairing_success' => 'اتصال انجام شد و تنظیمات اعمال شد.',
                'pairing_failed' => 'اتصال ناموفق بود. آدرس سرور و pairing code را بررسی کنید.',
                'diagnostic_report' => 'گزارش تشخیصی',
                'download_diagnostic' => 'دانلود گزارش تشخیصی',
                'diagnostic_desc' => 'یک گزارش JSON بدون token، API key و secret برای پشتیبانی خروجی می دهد.',
                'delta_sync' => 'سینک افزایشی',
                'delta_sync_desc' => 'Endpoint محصولات از پارامترهای modified_after، modified_before، status، include_variations، order و orderby پشتیبانی می کند.',
                'queue_status' => 'صف و retry',
                'queue_desc' => 'وب هوک ها و لاگ های remote با Action Scheduler و در صورت نبود آن با WP-Cron صف می شوند و retry دارند.',
                'queue_enabled' => 'فعال سازی صف/retry برای درخواست های خروجی',

                'lang_fr' => 'فرانسوی',
                'webhook_events_to_send' => 'تغییرات محصول که ارسال می شود',
                'event_product_created' => 'محصولات جدید',
                'event_product_updated' => 'جزئیات محصول',
                'event_product_deleted' => 'محصولات حذف یا بازیابی شده',
                'event_price_changed' => 'تغییر قیمت',
                'event_stock_changed' => 'تغییر موجودی',
                'event_product_url_changed' => 'تغییر آدرس یا slug محصول',
                'sync_gate_heading' => 'قفل مؤثر همگام‌سازی',
                'sync_gate_desc' => 'رویداد فقط وقتی ارسال می‌شود که اتصال فعال باشد، پلن خریداری‌شده آن را داشته باشد، سیاست پنل MetisBot اجازه دهد و کلید متناظر در وردپرس نیز روشن باشد.',
                'queued_items' => 'آیتم‌های داخل صف ارسال',
                'unsynced_items' => 'آیتم‌های همگام‌نشده',
                'no_sync_items' => 'آیتمی در این وضعیت وجود ندارد.',
                'event_variation_changed' => 'تغییرات تنوع محصول',
                'event_taxonomy_changed' => 'دسته، برچسب، برند و ویژگی ها',
                'event_related_changed' => 'محصولات مرتبط، بیش فروشی و فروش مکمل',
                'dedicated_worker' => 'ارسال کننده وب هوک',
                'self_runner_enabled_label' => 'ارسال خودکار به روزرسانی های صف',
                'self_runner_desc' => 'کمک می کند تغییرات محصول بدون انتظار برای اجرای بعدی Cron وردپرس ارسال شوند. Cron وردپرس همچنان به عنوان پشتیبان استفاده می شود.',
                'debounce_seconds' => 'تاخیر قبل از ارسال تغییرات',
                'debounce_desc' => 'اگر همان محصول در این مدت دوباره تغییر کند، فقط آخرین تغییر ارسال می شود.',
                'log_retention_days' => 'نگهداری لاگ وب هوک به مدت',
                'days' => 'روز',
                'time_gmt' => 'زمان (GMT)',
                'level' => 'سطح',
                'context' => 'جزئیات',
                'last_health_report' => 'آخرین گزارش سلامت',
                'next' => 'بعدی',
                'webhook_queue_title' => 'صف وب هوک',
                'health_endpoint_short' => 'سلامت',
                'products_endpoint_short' => 'محصولات',
                'webhook_plan_note' => 'این انتخاب ها به MetisBot اعلام می شود تا پلن وب هوک وردپرس به درستی اعمال شود.',
                'copy' => 'کپی',
            ),

            'fr' => array(
                'menu_title' => 'MetisBot',
                'page_title' => 'Connecteur MetisBot',
                'intro' => 'Connectez cette boutique à MetisBot, affichez le widget de chat et envoyez les mises à jour produit sélectionnées en toute sécurité.',
                'saved' => 'Paramètres MetisBot enregistrés.',
                'health_done' => 'Vérification de santé terminée.',
                'logs_cleared' => 'Journaux de diagnostic supprimés.',
                'test_log_sent' => 'Journal de test créé.',
                'no_permission' => 'Vous n’avez pas l’autorisation de modifier ces paramètres.',
                'tab_setup' => 'Assistant de configuration',
                'tab_widget' => 'Widget',
                'tab_woocommerce' => 'WooCommerce',
                'tab_webhooks' => 'Webhooks et journaux',
                'tab_health' => 'Santé',
                'tab_cron' => 'Aide Cron',
                'tab_language' => 'Langue',
                'save_settings' => 'Enregistrer',
                'widget_heading' => 'Widget de chat',
                'enable_widget' => 'Activer le widget',
                'enable_widget_desc' => 'Afficher le chat sur le site public.',
                'server_url' => 'URL du serveur MetisBot',
                'server_url_desc' => 'Entrez l’adresse de la plateforme MetisBot. Exemple : https://app.example.com',
                'api_key' => 'Clé du bot',
                'load_mode' => 'Mode d’affichage',
                'load_global' => 'Toutes les pages publiques',
                'load_shortcode' => 'Uniquement avec le shortcode',
                'shortcode_desc' => 'Shortcode : [metisbot_widget]',
                'compat' => 'Compatibilité avec les extensions de cache et de sécurité',
                'compat_desc' => 'Aide le widget de chat à se charger correctement lorsque des extensions de cache, d’optimisation ou de sécurité sont actives.',
                'wc_exclusions' => 'Pages WooCommerce à exclure',
                'exclude_checkout' => 'Ne pas charger sur la page de paiement',
                'exclude_cart' => 'Ne pas charger sur le panier',
                'exclude_account' => 'Ne pas charger sur Mon compte',
                'excluded_paths' => 'Chemins exclus',
                'excluded_paths_desc' => 'Un chemin par ligne. Le widget ne se chargera pas si l’URL commence par l’un de ces chemins.',
                'generated_script' => 'URL du chargeur du widget',
                'generated_script_desc' => 'WordPress charge automatiquement cette URL via le système standard d’enqueue.',
                'woo_warning' => 'WooCommerce n’est pas actif. Le widget peut fonctionner, mais les fonctions produit seront indisponibles.',
                'wordpress_heading' => 'Synchronisation du contenu WordPress',
                'enable_wordpress_sync' => 'Activer la synchronisation WordPress',
                'wordpress_sync_desc' => 'Envoie les contenus publics publiés uniquement si le forfait inclut WordPress Content Sync.',
                'enable_wordpress_taxonomy_sync' => 'Activer la synchronisation des catégories et taxonomies WordPress',
                'wordpress_taxonomy_sync_desc' => 'Envoie les catégories, étiquettes et taxonomies publiques, puis actualise le contenu concerné.',
                'capability_locked' => 'Verrouillé par le forfait MetisBot actuel.',
                'capabilities_heading' => 'Fonctionnalités du forfait',
                'capability_wordpress' => 'Contenu WordPress',
                'capability_woo_basic' => 'WooCommerce Basic',
                'capability_woo_pro' => 'WooCommerce Pro',
                'capability_order_tracking' => 'Suivi des commandes',
                'capability_active' => 'Actif',
                'capability_inactive' => 'Non inclus',
                'capability_expired' => 'Le bail des fonctionnalités a expiré; actualisez la santé ou l’appairage.',
                'sync_now' => 'Démarrer la synchronisation complète',
                'sync_started' => 'La synchronisation initiale a été planifiée.',
                'woo_heading' => 'Connexion WooCommerce',
                'enable_product_endpoint' => 'Activer l’accès aux produits',
                'endpoint_desc' => 'À activer seulement si MetisBot doit lire les produits pour la configuration ou la récupération.',
                'integration_token' => 'Jeton de connexion',
                'regenerate_token' => 'Générer un nouveau jeton à l’enregistrement',
                'token_desc' => 'Gardez ce jeton privé. MetisBot l’utilise pour identifier cette boutique en toute sécurité.',
                'dotnet_key' => 'Clé de connexion pour le panneau MetisBot',
                'dotnet_key_desc' => 'Copiez cette valeur dans le panneau MetisBot lors de la création ou modification de la connexion WordPress.',
                'product_visibility' => 'Produits à inclure',
                'include_unpublished' => 'Inclure les produits brouillons, privés ou en attente.',
                'include_unpublished_desc' => 'Laissez désactivé sauf si MetisBot doit indexer des produits non publiés.',
                'products_endpoint' => 'Endpoint produits',
                'products_endpoint_desc' => 'Utilisé par MetisBot pour la configuration, la récupération et les vérifications produit. Protégé par le jeton.',
                'single_product_endpoint' => 'Endpoint d’un produit',
                'status_endpoint' => 'Endpoint d’état',
                'health_endpoint' => 'Endpoint de santé',
                'auth_examples' => 'Exemples d’accès sécurisé',
                'webhooks_heading' => 'Webhooks de mise à jour produit',
                'enable_webhooks' => 'Activer les webhooks',
                'enable_webhooks_desc' => 'Envoyer les changements produit sélectionnés à MetisBot.',
                'webhook_url' => 'URL du webhook',
                'webhook_desc' => 'MetisBot vérifie chaque requête automatiquement. Ne partagez pas le jeton de connexion.',
                'event_subscriptions' => 'Événements webhook autorisés',
                'object_label' => 'Objet',
                'event_label' => 'Événement',
                'cursor_label' => 'Curseur',
                'updated_gmt_label' => 'Mise à jour GMT',
                'error_label' => 'Erreur',
                'logs_heading' => 'Journaux de diagnostic',
                'local_logs' => 'Journaux locaux',
                'local_logs_desc' => 'Conserver les messages récents du connecteur dans WordPress pour le dépannage.',
                'remote_logs' => 'Journaux envoyés à MetisBot',
                'remote_logs_desc' => 'Envoyer les messages importants au support MetisBot lorsque cette option est activée.',
                'remote_log_url' => 'URL de réception des journaux',
                'log_level' => 'Niveau de journal',
                'log_error' => 'Erreurs uniquement',
                'log_info' => 'Informations et erreurs',
                'log_debug' => 'Debug, informations et erreurs',
                'clear_logs' => 'Effacer les journaux',
                'send_test_log' => 'Créer un journal de test',
                'recent_logs' => 'Journaux récents',
                'no_logs' => 'Aucun journal pour le moment.',
                'health_heading' => 'Vérification de santé',
                'run_health' => 'Lancer la vérification',
                'check' => 'Vérification',
                'status' => 'État',
                'message' => 'Message',
                'pass' => 'OK',
                'warn' => 'Avertissement',
                'fail' => 'Échec',
                'not_run' => 'Aucune vérification n’a encore été lancée dans cette session.',
                'cron_heading' => 'Aide Cron',
                'cron_intro' => 'MetisBot utilise des tâches planifiées pour envoyer les mises à jour produit et les rapports de santé. Si votre hébergeur désactive WP-Cron, ajoutez une tâche cron serveur.',
                'cron_cpanel_php' => 'cPanel / DirectAdmin lorsque seuls les scripts PHP sont autorisés',
                'cron_cpanel_url' => 'cPanel / DirectAdmin avec commandes URL autorisées',
                'cron_vps' => 'VPS / serveur Linux',
                'cron_note' => 'Après avoir ajouté une vraie tâche cron, vous pouvez définir DISABLE_WP_CRON sur true dans wp-config.php. Faites-le seulement après avoir vérifié que la tâche cron fonctionne.',
                'cron_path_note' => 'Remplacez le chemin par le chemin réel de public_html ou de votre installation WordPress.',
                'cron_php_only_runner' => 'Fichier runner pour hébergements PHP uniquement',
                'cron_php_only_runner_desc' => 'Si votre hébergement accepte seulement un chemin de fichier PHP, utilisez ce fichier. Il fonctionne uniquement en CLI et renvoie 403 via HTTP.',
                'language_heading' => 'Langue',
                'ui_language' => 'Langue de l’administration du plugin',
                'lang_auto' => 'Automatique selon la langue WordPress',
                'lang_en' => 'Anglais',
                'lang_fa' => 'Persan',
                'lang_fr' => 'Français',
                'health_wordpress' => 'WordPress',
                'health_php' => 'PHP',
                'health_rest' => 'API REST',
                'health_widget_config' => 'Configuration du widget',
                'health_widget_script' => 'Accès au script du widget',
                'health_woocommerce' => 'WooCommerce',
                'health_product_endpoint' => 'Accès aux produits',
                'health_token' => 'Jeton de connexion',
                'health_cron' => 'WP-Cron',
                'health_webhook' => 'Webhooks',
                'health_logging' => 'Journaux',
                'health_compatibility' => 'Risques de compatibilité',
                'health_report_status' => 'Rapports de santé automatiques',
                'platform_status' => 'État du plan sur la plateforme',
                'setup_heading' => 'Assistant de configuration',
                'setup_intro' => 'Connectez ce site WordPress à MetisBot avec un code de jumelage ou une configuration manuelle.',
                'setup_step_connection' => 'Connexion',
                'setup_step_widget' => 'Widget',
                'setup_step_woocommerce' => 'WooCommerce',
                'setup_step_health' => 'Santé',
                'pairing_code' => 'Code de jumelage',
                'connect_pairing' => 'Connecter avec un code',
                'setup_step_health' => 'Vérification système',
                'pairing_desc' => 'Créez une connexion WordPress dans le panneau MetisBot, copiez le code de jumelage et saisissez-le ici.',
                'pairing_success' => 'Connexion terminée et paramètres appliqués.',
                'pairing_failed' => 'La connexion a échoué. Vérifiez l’URL du serveur et le code de jumelage.',
                'diagnostic_report' => 'Rapport de diagnostic',
                'download_diagnostic' => 'Télécharger le rapport',
                'diagnostic_desc' => 'Télécharge un rapport pour le support. Les jetons et clés privées sont supprimés.',
                'delta_sync' => 'Synchronisation de récupération',
                'delta_sync_desc' => 'MetisBot peut vérifier seulement les produits modifiés après une date précise si une récupération est nécessaire.',
                'queue_status' => 'File d’attente et nouvelle tentative',
                'queue_desc' => 'Si un envoi échoue, MetisBot réessaie automatiquement.',
                'queue_enabled' => 'Activer la file d’attente et les nouvelles tentatives',
                'webhook_events_to_send' => 'Changements produit à envoyer',
                'event_product_created' => 'Nouveaux produits',
                'event_product_updated' => 'Détails du produit',
                'event_product_deleted' => 'Produits supprimés ou restaurés',
                'event_price_changed' => 'Changements de prix',
                'event_stock_changed' => 'Changements de stock',
                'event_product_url_changed' => 'Changements d’URL ou de slug produit',
                'sync_gate_heading' => 'Verrou effectif de synchronisation',
                'sync_gate_desc' => 'Un événement est envoyé uniquement si la connexion est active, le plan l’inclut, la politique du panneau MetisBot l’autorise et l’option WordPress correspondante est activée.',
                'queued_items' => 'Éléments dans la file d’envoi',
                'unsynced_items' => 'Éléments non synchronisés',
                'no_sync_items' => 'Aucun élément correspondant.',
                'event_variation_changed' => 'Changements de variations',
                'event_taxonomy_changed' => 'Catégories, étiquettes, marques et attributs',
                'event_related_changed' => 'Produits liés, upsell et cross-sell',
                'dedicated_worker' => 'Envoyeur de webhooks',
                'self_runner_enabled_label' => 'Envoyer automatiquement les mises à jour en attente',
                'self_runner_desc' => 'Garde les mises à jour produit en mouvement avant le prochain cron WordPress. WP-Cron reste utilisé en secours.',
                'debounce_seconds' => 'Délai avant l’envoi',
                'debounce_desc' => 'Si le même produit change encore pendant ce délai, seule la dernière mise à jour est envoyée.',
                'log_retention_days' => 'Conserver les journaux webhook pendant',
                'days' => 'jours',
                'time_gmt' => 'Heure (GMT)',
                'level' => 'Niveau',
                'context' => 'Détails',
                'last_health_report' => 'Dernier rapport de santé',
                'next' => 'Suivant',
                'webhook_queue_title' => 'File des webhooks',
                'health_endpoint_short' => 'Santé',
                'products_endpoint_short' => 'Produits',
                'webhook_plan_note' => 'Ces choix sont envoyés à MetisBot afin que votre plan de webhooks WordPress soit appliqué correctement.',
                'copy' => 'Copier',
            ),
        );
    }

    private static function ui_strings_v180()
    {
        return array(
            'en' => array(
                'page_title' => 'MetisBot for WordPress',
                'intro' => 'Connect your website, choose what may be synchronized, and monitor every queued or failed item from one place.',
                'tab_dashboard' => 'Dashboard',
                'tab_setup' => 'Connection',
                'tab_widget' => 'Chat Widget',
                'tab_wordpress' => 'WordPress Content',
                'tab_woocommerce' => 'Products',
                'tab_webhooks' => 'Synchronization',
                'tab_health' => 'Diagnostics',
                'tab_cron' => 'Advanced',
                'tab_language' => 'Language',
                'connection_connected' => 'Connected',
                'connection_attention' => 'Needs attention',
                'connection_not_connected' => 'Not connected',
                'dashboard_heading' => 'Store connection overview',
                'dashboard_intro' => 'This page shows what is active, what is waiting, and what requires action.',
                'dashboard_connection' => 'Connection status',
                'dashboard_plan' => 'Plan access',
                'dashboard_queue' => 'Waiting to send',
                'dashboard_unsynced' => 'Not synchronized',
                'dashboard_last_contact' => 'Last platform contact',
                'dashboard_never' => 'No successful contact yet',
                'dashboard_data_transfer' => 'Automatic data transfer',
                'dashboard_data_transfer_desc' => 'Master switch for sending permitted WordPress and WooCommerce changes to MetisBot.',
                'dashboard_quick_actions' => 'Quick actions',
                'open_connection' => 'Manage connection',
                'open_content' => 'Choose content',
                'open_sync' => 'View synchronization',
                'open_diagnostics' => 'Run diagnostics',
                'feature_status_heading' => 'What is currently synchronized',
                'feature_status_desc' => 'A feature works only when the plan, MetisBot panel, and this WordPress site all allow it.',
                'feature_wordpress_posts' => 'Posts, pages and public content',
                'feature_wordpress_taxonomies' => 'Categories, tags and taxonomies',
                'feature_woo_products' => 'WooCommerce products',
                'feature_woo_price' => 'Product price changes',
                'feature_woo_stock' => 'Product stock changes',
                'feature_woo_url' => 'Product URL changes',
                'feature_woo_variations' => 'Variations and advanced attributes',
                'feature_woo_related' => 'Related product links',
                'gate_plan' => 'Plan',
                'gate_panel' => 'MetisBot panel',
                'gate_site' => 'WordPress setting',
                'gate_delivery' => 'Secure delivery',
                'gate_allowed' => 'Allowed',
                'gate_blocked' => 'Blocked',
                'gate_enabled' => 'Enabled',
                'gate_disabled' => 'Disabled',
                'gate_ready' => 'Ready',
                'gate_missing' => 'Missing',
                'status_not_in_plan' => 'Not in plan',
                'status_panel_disabled' => 'Disabled in panel',
                'status_site_disabled' => 'Disabled on site',
                'status_connection_incomplete' => 'Connection incomplete',
                'reason_not_in_plan' => 'This feature is not included in the current plan.',
                'reason_panel_disabled' => 'This feature is disabled in the MetisBot panel.',
                'reason_master_disabled' => 'The WordPress connection is disabled in the MetisBot panel.',
                'reason_local_disabled' => 'Enable this feature in WordPress to start synchronization.',
                'reason_delivery_missing' => 'The connection is incomplete. Pair the site again or check the webhook address.',
                'reason_lease_expired' => 'Plan information is out of date. Run diagnostics or reconnect the site.',
                'reason_woocommerce_missing' => 'WooCommerce is not active on this website.',
                'reason_ready' => 'This feature is active and changes are sent automatically.',
                'sync_master_heading' => 'Send website changes to MetisBot',
                'sync_master_desc' => 'When enabled, only data permitted by your plan, MetisBot panel, and local selections will be sent.',
                'enable_webhooks' => 'Enable automatic synchronization',
                'enable_webhooks_desc' => 'Send eligible WordPress and WooCommerce changes securely to MetisBot.',
                'webhooks_heading' => 'Synchronization and delivery',
                'enable_product_endpoint' => 'Enable WooCommerce product synchronization',
                'endpoint_desc' => 'Sends product details and enables secure recovery checks. This is the main WooCommerce synchronization switch.',
                'woocommerce_intro' => 'Choose which product information is available to MetisBot. Plan and panel restrictions cannot be bypassed here.',
                'wordpress_intro' => 'Choose which WordPress content is sent to MetisBot. Only published public content is sent unless explicitly configured otherwise.',
                'advanced_settings' => 'Technical settings',
                'advanced_settings_desc' => 'These values are normally managed by pairing. Change them only for troubleshooting or a custom deployment.',
                'security_warning' => 'Do not share the integration token. Regenerating it immediately invalidates the old token.',
                'regenerate_confirm' => 'Regenerate the integration token? The MetisBot panel must be updated if pairing does not refresh it automatically.',
                'human_status_pending' => 'Waiting',
                'human_status_processing' => 'Sending',
                'human_status_failed' => 'Failed',
                'human_status_sent' => 'Accepted',
                'human_status_synced' => 'Synchronized',
                'human_status_not_queued' => 'Not queued',
                'human_status_dropped' => 'Rejected by policy',
                'human_event_product_created' => 'New product',
                'human_event_product_updated' => 'Product details changed',
                'human_event_product_deleted' => 'Product deleted or restored',
                'human_event_price_changed' => 'Price changed',
                'human_event_stock_changed' => 'Stock changed',
                'human_event_product_url_changed' => 'Product URL changed',
                'human_event_variation_changed' => 'Variation changed',
                'human_event_taxonomy_changed' => 'Category or attribute changed',
                'human_event_related_changed' => 'Related products changed',
                'human_event_wordpress_content_created' => 'New WordPress content',
                'human_event_wordpress_content_updated' => 'WordPress content changed',
                'human_event_wordpress_content_deleted' => 'WordPress content removed',
                'human_event_wordpress_taxonomy_created' => 'New category or taxonomy',
                'human_event_wordpress_taxonomy_updated' => 'Category or taxonomy changed',
                'human_event_wordpress_taxonomy_deleted' => 'Category or taxonomy removed',
                'item_title' => 'Item',
                'technical_id' => 'Technical ID',
                'attempts_label' => 'Attempts',
                'sync_explanation' => 'Accepted means TopShippingAI received the request. Final AI processing can be reviewed in the MetisBot panel.',
                'queue_summary' => 'Queue summary',
                'sync_filter_help' => 'A newer change replaces an older waiting event for the same product, post, or taxonomy.',
                'no_queue_items' => 'There are no items waiting or failed.',
                'no_unsynced_items' => 'All currently eligible items have been queued or synchronized.',
                'help_heading' => 'How this section works',
                'help_connection_1' => 'Create a WordPress connection in the MetisBot panel and copy its pairing code.',
                'help_connection_2' => 'Enter the platform address and pairing code here. Plan permissions and secure endpoints are filled automatically.',
                'help_content_1' => 'Plan access is controlled by MetisBot and cannot be enabled from WordPress when it is not purchased.',
                'help_content_2' => 'Local switches let the store manager disable a purchased feature for this site.',
                'help_sync_1' => 'Changes are placed in a persistent queue and retried automatically after temporary failures.',
                'help_sync_2' => 'When the same object changes again before delivery, the newest state replaces the older waiting event.',
                'help_widget_1' => 'Global mode loads the widget on public pages except the exclusions below.',
                'help_widget_2' => 'Shortcode mode loads it only where [metisbot_widget] is placed.',
                'help_diagnostics_1' => 'Run a health check after pairing, server changes, or when synchronization stops.',
                'help_diagnostics_2' => 'The downloadable diagnostic report removes tokens and private keys.',
                'plan_active_count' => '%d of %d plan capabilities are available',
                'last_health_unknown' => 'Not reported yet',
                'initial_sync_state' => 'Initial synchronization',
                'initial_sync_idle' => 'Not running',
                'initial_sync_running' => 'In progress',
                'diagnostics_summary' => 'System summary',
                'technical_details' => 'Show raw technical details',
                'copy_done' => 'Copied',
                'logs_context_hidden' => 'Technical details',
                'language_help' => 'The selected language affects every plugin administration page, status, event label and help text.',
                'pairing_desc' => 'Create a WordPress connection in the MetisBot panel, copy the pairing code, and enter it here.',
                'capability_locked' => 'This feature is unavailable. The exact reason is shown below.',
                'setup_step_wordpress_only' => 'WordPress-only site',
                'not_required' => 'Not required',
                'wordpress_only_widget_note' => 'WooCommerce is not installed. The chat widget still works normally; only store-specific exclusions and product synchronization are hidden.',
                'woocommerce_optional_note' => 'WooCommerce is not installed, so only the capabilities relevant to this WordPress site are shown.',
                'wordpress_sync_delivery' => 'WordPress synchronization',
                'wordpress_only_sync_note' => 'This site does not use WooCommerce. WordPress posts, pages, categories, and taxonomies are controlled from the WordPress Content tab.',
                'woocommerce_not_available' => 'WooCommerce is not active on this website. The chat widget and WordPress content synchronization remain available.',
                'save_settings' => 'Save changes',
            ),
            'fa' => array(
                'page_title' => 'MetisBot برای وردپرس',
                'intro' => 'اتصال سایت، انتخاب اطلاعات قابل همگام‌سازی و وضعیت صف و خطاها را از یک محیط مدیریت کنید.',
                'tab_dashboard' => 'داشبورد',
                'tab_setup' => 'اتصال',
                'tab_widget' => 'ویجت گفتگو',
                'tab_wordpress' => 'محتوای وردپرس',
                'tab_woocommerce' => 'محصولات',
                'tab_webhooks' => 'همگام‌سازی',
                'tab_health' => 'عیب‌یابی',
                'tab_cron' => 'پیشرفته',
                'tab_language' => 'زبان',
                'connection_connected' => 'متصل',
                'connection_attention' => 'نیازمند بررسی',
                'connection_not_connected' => 'متصل نیست',
                'dashboard_heading' => 'نمای کلی اتصال فروشگاه',
                'dashboard_intro' => 'در این صفحه مشخص است چه قابلیت‌هایی فعال‌اند، چه مواردی در صف هستند و کدام بخش نیاز به اقدام دارد.',
                'dashboard_connection' => 'وضعیت اتصال',
                'dashboard_plan' => 'دسترسی پلن',
                'dashboard_queue' => 'در انتظار ارسال',
                'dashboard_unsynced' => 'همگام‌نشده',
                'dashboard_last_contact' => 'آخرین ارتباط با پلتفرم',
                'dashboard_never' => 'هنوز ارتباط موفقی ثبت نشده است',
                'dashboard_data_transfer' => 'ارسال خودکار اطلاعات',
                'dashboard_data_transfer_desc' => 'کلید اصلی ارسال تغییرات مجاز وردپرس و ووکامرس به MetisBot.',
                'dashboard_quick_actions' => 'دسترسی سریع',
                'open_connection' => 'مدیریت اتصال',
                'open_content' => 'انتخاب محتوا',
                'open_sync' => 'مشاهده همگام‌سازی',
                'open_diagnostics' => 'اجرای عیب‌یابی',
                'feature_status_heading' => 'چه اطلاعاتی اکنون همگام می‌شود؟',
                'feature_status_desc' => 'هر قابلیت فقط وقتی کار می‌کند که پلن، تنظیم پنل MetisBot و تنظیم همین سایت هم‌زمان اجازه بدهند.',
                'feature_wordpress_posts' => 'نوشته‌ها، برگه‌ها و محتوای عمومی',
                'feature_wordpress_taxonomies' => 'دسته‌ها، برچسب‌ها و طبقه‌بندی‌ها',
                'feature_woo_products' => 'محصولات ووکامرس',
                'feature_woo_price' => 'تغییر قیمت محصول',
                'feature_woo_stock' => 'تغییر موجودی محصول',
                'feature_woo_url' => 'تغییر آدرس محصول',
                'feature_woo_variations' => 'تنوع‌ها و ویژگی‌های پیشرفته',
                'feature_woo_related' => 'ارتباط محصولات مرتبط، بیش‌فروش و فروش مکمل',
                'gate_plan' => 'پلن',
                'gate_panel' => 'پنل MetisBot',
                'gate_site' => 'تنظیم وردپرس',
                'gate_delivery' => 'ارسال امن',
                'gate_allowed' => 'مجاز',
                'gate_blocked' => 'مسدود',
                'gate_enabled' => 'فعال',
                'gate_disabled' => 'غیرفعال',
                'gate_ready' => 'آماده',
                'gate_missing' => 'ناقص',
                'status_not_in_plan' => 'در پلن نیست',
                'status_panel_disabled' => 'در پنل غیرفعال',
                'status_site_disabled' => 'در وردپرس غیرفعال',
                'status_connection_incomplete' => 'اتصال ناقص',
                'reason_not_in_plan' => 'این قابلیت در پلن فعلی شما وجود ندارد.',
                'reason_panel_disabled' => 'این قابلیت در پنل MetisBot غیرفعال شده است.',
                'reason_master_disabled' => 'اتصال وردپرس در پنل MetisBot غیرفعال است.',
                'reason_local_disabled' => 'برای شروع همگام‌سازی، این قابلیت را در وردپرس فعال کنید.',
                'reason_delivery_missing' => 'اطلاعات اتصال کامل نیست. سایت را دوباره Pair کنید یا آدرس دریافت اطلاعات را بررسی کنید.',
                'reason_lease_expired' => 'اطلاعات پلن به‌روز نیست. عیب‌یابی را اجرا کنید یا اتصال را دوباره انجام دهید.',
                'reason_woocommerce_missing' => 'ووکامرس روی این سایت فعال نیست.',
                'reason_ready' => 'این قابلیت فعال است و تغییرات به‌صورت خودکار ارسال می‌شوند.',
                'sync_master_heading' => 'ارسال تغییرات سایت به MetisBot',
                'sync_master_desc' => 'با فعال‌کردن این گزینه فقط اطلاعاتی ارسال می‌شود که پلن، پنل MetisBot و انتخاب‌های محلی اجازه داده‌اند.',
                'enable_webhooks' => 'فعال‌سازی همگام‌سازی خودکار',
                'enable_webhooks_desc' => 'تغییرات مجاز وردپرس و ووکامرس به‌صورت امن برای MetisBot ارسال شود.',
                'webhooks_heading' => 'وضعیت همگام‌سازی و ارسال',
                'enable_product_endpoint' => 'فعال‌سازی همگام‌سازی محصولات ووکامرس',
                'endpoint_desc' => 'جزئیات محصول را ارسال می‌کند و امکان بررسی بازیابی امن را فراهم می‌کند. این کلید اصلی همگام‌سازی ووکامرس است.',
                'woocommerce_intro' => 'مشخص کنید چه اطلاعاتی از محصولات برای MetisBot قابل استفاده باشد. محدودیت پلن و پنل از اینجا قابل دورزدن نیست.',
                'wordpress_intro' => 'مشخص کنید چه محتوایی از وردپرس برای MetisBot ارسال شود. به‌صورت پیش‌فرض فقط محتوای عمومی منتشرشده ارسال می‌شود.',
                'advanced_settings' => 'تنظیمات فنی',
                'advanced_settings_desc' => 'این مقادیر معمولاً هنگام Pairing به‌صورت خودکار تنظیم می‌شوند. فقط برای عیب‌یابی یا استقرار سفارشی تغییرشان دهید.',
                'security_warning' => 'توکن اتصال را در اختیار دیگران قرار ندهید. تولید مجدد توکن، توکن قبلی را فوراً نامعتبر می‌کند.',
                'regenerate_confirm' => 'توکن اتصال دوباره تولید شود؟ اگر Pairing آن را خودکار به‌روز نکند، باید پنل MetisBot نیز به‌روزرسانی شود.',
                'human_status_pending' => 'در انتظار',
                'human_status_processing' => 'در حال ارسال',
                'human_status_failed' => 'ناموفق',
                'human_status_sent' => 'پذیرفته‌شده',
                'human_status_synced' => 'همگام‌شده',
                'human_status_not_queued' => 'وارد صف نشده',
                'human_status_dropped' => 'ردشده توسط سیاست',
                'human_event_product_created' => 'محصول جدید',
                'human_event_product_updated' => 'تغییر مشخصات محصول',
                'human_event_product_deleted' => 'حذف یا بازیابی محصول',
                'human_event_price_changed' => 'تغییر قیمت',
                'human_event_stock_changed' => 'تغییر موجودی',
                'human_event_product_url_changed' => 'تغییر آدرس محصول',
                'human_event_variation_changed' => 'تغییر تنوع محصول',
                'human_event_taxonomy_changed' => 'تغییر دسته یا ویژگی',
                'human_event_related_changed' => 'تغییر محصولات مرتبط',
                'human_event_wordpress_content_created' => 'محتوای جدید وردپرس',
                'human_event_wordpress_content_updated' => 'تغییر محتوای وردپرس',
                'human_event_wordpress_content_deleted' => 'حذف محتوای وردپرس',
                'human_event_wordpress_taxonomy_created' => 'دسته یا طبقه‌بندی جدید',
                'human_event_wordpress_taxonomy_updated' => 'تغییر دسته یا طبقه‌بندی',
                'human_event_wordpress_taxonomy_deleted' => 'حذف دسته یا طبقه‌بندی',
                'item_title' => 'عنوان',
                'technical_id' => 'شناسه فنی',
                'attempts_label' => 'تعداد تلاش',
                'sync_explanation' => 'وضعیت «پذیرفته‌شده» یعنی TopShippingAI درخواست را دریافت کرده است. نتیجه پردازش نهایی AI در پنل MetisBot قابل مشاهده است.',
                'queue_summary' => 'خلاصه صف',
                'sync_filter_help' => 'اگر همان محصول، نوشته یا دسته پیش از ارسال دوباره تغییر کند، آخرین وضعیت جایگزین رویداد قدیمی داخل صف می‌شود.',
                'no_queue_items' => 'هیچ موردی در انتظار ارسال یا دارای خطا نیست.',
                'no_unsynced_items' => 'تمام موارد واجد شرایط وارد صف شده یا همگام شده‌اند.',
                'help_heading' => 'این بخش چگونه کار می‌کند؟',
                'help_connection_1' => 'در پنل MetisBot یک اتصال WordPress بسازید و کد Pairing آن را کپی کنید.',
                'help_connection_2' => 'آدرس پلتفرم و کد را اینجا وارد کنید. دسترسی‌های پلن و آدرس‌های امن به‌صورت خودکار تنظیم می‌شوند.',
                'help_content_1' => 'قابلیت خریداری‌نشده از داخل وردپرس قابل فعال‌سازی نیست و توسط MetisBot کنترل می‌شود.',
                'help_content_2' => 'کلیدهای محلی به مدیر فروشگاه اجازه می‌دهند یک قابلیت خریداری‌شده را برای همین سایت خاموش کند.',
                'help_sync_1' => 'تغییرات در صف پایدار قرار می‌گیرند و خطاهای موقت به‌صورت خودکار دوباره تلاش می‌شوند.',
                'help_sync_2' => 'اگر همان شیء قبل از ارسال تغییر کند، آخرین وضعیت جایگزین رویداد قدیمی داخل صف می‌شود.',
                'help_widget_1' => 'حالت سراسری ویجت را در صفحات عمومی، به‌جز موارد مستثناشده، بارگذاری می‌کند.',
                'help_widget_2' => 'حالت شورت‌کد فقط در محل قرارگیری [metisbot_widget] ویجت را نمایش می‌دهد.',
                'help_diagnostics_1' => 'پس از Pairing، تغییر سرور یا توقف همگام‌سازی، بررسی سلامت را اجرا کنید.',
                'help_diagnostics_2' => 'گزارش تشخیصی قابل دانلود، توکن‌ها و کلیدهای محرمانه را حذف می‌کند.',
                'plan_active_count' => '%d مورد از %d قابلیت پلن در دسترس است',
                'last_health_unknown' => 'هنوز گزارشی ارسال نشده است',
                'initial_sync_state' => 'همگام‌سازی اولیه',
                'initial_sync_idle' => 'در حال اجرا نیست',
                'initial_sync_running' => 'در حال اجرا',
                'diagnostics_summary' => 'خلاصه وضعیت سیستم',
                'technical_details' => 'نمایش جزئیات فنی خام',
                'copy_done' => 'کپی شد',
                'logs_context_hidden' => 'جزئیات فنی',
                'language_help' => 'زبان انتخاب‌شده روی تمام صفحه‌های مدیریت، وضعیت‌ها، نام رویدادها و راهنماهای افزونه اعمال می‌شود.',
                'wordpress_sync_desc' => 'نوشته‌ها، برگه‌ها و انواع محتوای عمومی منتشرشده برای MetisBot ارسال شوند.',
                'wordpress_taxonomy_sync_desc' => 'دسته‌ها، برچسب‌ها و طبقه‌بندی‌های عمومی ارسال شوند و محتوای مرتبط دوباره به‌روزرسانی شود.',
                'include_unpublished_desc' => 'فقط وقتی فعال کنید که محتوای منتشرنشده نیز باید در دسترس هوش مصنوعی قرار بگیرد.',
                'event_product_url_changed' => 'تغییر آدرس محصول',
                'setup_step_health' => 'بررسی سیستم',
                'pairing_desc' => 'در پنل MetisBot یک اتصال WordPress بسازید، کد Pairing را کپی کنید و در این بخش وارد کنید.',
                'capability_locked' => 'این قابلیت در دسترس نیست. دلیل دقیق در همین صفحه نمایش داده شده است.',
                'setup_step_wordpress_only' => 'سایت وردپرسی بدون ووکامرس',
                'not_required' => 'نیاز نیست',
                'wordpress_only_widget_note' => 'ووکامرس نصب نیست. چت‌بات به‌صورت عادی نمایش داده می‌شود و فقط تنظیمات مخصوص فروشگاه و همگام‌سازی محصول مخفی هستند.',
                'woocommerce_optional_note' => 'ووکامرس نصب نیست؛ بنابراین فقط قابلیت‌های مرتبط با همین سایت وردپرسی نمایش داده می‌شوند.',
                'wordpress_sync_delivery' => 'همگام‌سازی وردپرس',
                'wordpress_only_sync_note' => 'این سایت از ووکامرس استفاده نمی‌کند. ارسال نوشته‌ها، برگه‌ها، دسته‌ها و طبقه‌بندی‌ها از تب «محتوای وردپرس» مدیریت می‌شود.',
                'woocommerce_not_available' => 'ووکامرس روی این سایت فعال نیست. ویجت گفتگو و همگام‌سازی محتوای وردپرس همچنان قابل استفاده هستند.',
                'save_settings' => 'ذخیره تغییرات',
            ),
            'fr' => array(
                'page_title' => 'MetisBot pour WordPress',
                'intro' => 'Connectez le site, choisissez les données synchronisées et surveillez la file et les erreurs depuis un seul écran.',
                'tab_dashboard' => 'Tableau de bord',
                'tab_setup' => 'Connexion',
                'tab_widget' => 'Widget de chat',
                'tab_wordpress' => 'Contenu WordPress',
                'tab_woocommerce' => 'Produits',
                'tab_webhooks' => 'Synchronisation',
                'tab_health' => 'Diagnostic',
                'tab_cron' => 'Avancé',
                'tab_language' => 'Langue',
                'connection_connected' => 'Connecté',
                'connection_attention' => 'Action requise',
                'connection_not_connected' => 'Non connecté',
                'dashboard_heading' => 'Vue d’ensemble de la connexion',
                'dashboard_intro' => 'Cette page indique les fonctions actives, les éléments en attente et les actions requises.',
                'dashboard_connection' => 'État de la connexion',
                'dashboard_plan' => 'Accès du plan',
                'dashboard_queue' => 'En attente d’envoi',
                'dashboard_unsynced' => 'Non synchronisé',
                'dashboard_last_contact' => 'Dernier contact avec la plateforme',
                'dashboard_never' => 'Aucun contact réussi pour le moment',
                'dashboard_data_transfer' => 'Transfert automatique des données',
                'dashboard_data_transfer_desc' => 'Interrupteur principal pour envoyer les changements WordPress et WooCommerce autorisés à MetisBot.',
                'dashboard_quick_actions' => 'Actions rapides',
                'open_connection' => 'Gérer la connexion',
                'open_content' => 'Choisir le contenu',
                'open_sync' => 'Voir la synchronisation',
                'open_diagnostics' => 'Lancer le diagnostic',
                'feature_status_heading' => 'Données actuellement synchronisées',
                'feature_status_desc' => 'Une fonction marche seulement si le plan, le panneau MetisBot et ce site WordPress l’autorisent.',
                'feature_wordpress_posts' => 'Articles, pages et contenu public',
                'feature_wordpress_taxonomies' => 'Catégories, étiquettes et taxonomies',
                'feature_woo_products' => 'Produits WooCommerce',
                'feature_woo_price' => 'Changements de prix',
                'feature_woo_stock' => 'Changements de stock',
                'feature_woo_url' => 'Changements d’URL produit',
                'feature_woo_variations' => 'Variations et attributs avancés',
                'feature_woo_related' => 'Liens vers les produits associés',
                'gate_plan' => 'Plan',
                'gate_panel' => 'Panneau MetisBot',
                'gate_site' => 'Réglage WordPress',
                'gate_delivery' => 'Envoi sécurisé',
                'gate_allowed' => 'Autorisé',
                'gate_blocked' => 'Bloqué',
                'gate_enabled' => 'Activé',
                'gate_disabled' => 'Désactivé',
                'gate_ready' => 'Prêt',
                'gate_missing' => 'Incomplet',
                'status_not_in_plan' => 'Hors du plan',
                'status_panel_disabled' => 'Désactivé dans le panneau',
                'status_site_disabled' => 'Désactivé sur le site',
                'status_connection_incomplete' => 'Connexion incomplète',
                'reason_not_in_plan' => 'Cette fonction n’est pas incluse dans le plan actuel.',
                'reason_panel_disabled' => 'Cette fonction est désactivée dans le panneau MetisBot.',
                'reason_master_disabled' => 'La connexion WordPress est désactivée dans le panneau MetisBot.',
                'reason_local_disabled' => 'Activez cette fonction dans WordPress pour démarrer la synchronisation.',
                'reason_delivery_missing' => 'La connexion est incomplète. Reconnectez le site ou vérifiez l’adresse du webhook.',
                'reason_lease_expired' => 'Les informations du plan ne sont plus à jour. Lancez le diagnostic ou reconnectez le site.',
                'reason_woocommerce_missing' => 'WooCommerce n’est pas actif sur ce site.',
                'reason_ready' => 'Cette fonction est active et les changements sont envoyés automatiquement.',
                'sync_master_heading' => 'Envoyer les changements du site à MetisBot',
                'sync_master_desc' => 'Seules les données autorisées par le plan, le panneau MetisBot et les choix locaux seront envoyées.',
                'enable_webhooks' => 'Activer la synchronisation automatique',
                'enable_webhooks_desc' => 'Envoyer les changements WordPress et WooCommerce autorisés à MetisBot de façon sécurisée.',
                'webhooks_heading' => 'Synchronisation et envoi',
                'enable_product_endpoint' => 'Activer la synchronisation des produits WooCommerce',
                'endpoint_desc' => 'Envoie les détails produit et permet les contrôles sécurisés de récupération. C’est l’interrupteur principal de WooCommerce.',
                'woocommerce_intro' => 'Choisissez les informations produit disponibles pour MetisBot. Les limites du plan et du panneau restent obligatoires.',
                'wordpress_intro' => 'Choisissez le contenu WordPress envoyé à MetisBot. Par défaut, seul le contenu public publié est envoyé.',
                'advanced_settings' => 'Réglages techniques',
                'advanced_settings_desc' => 'Ces valeurs sont normalement configurées automatiquement par le jumelage. Modifiez-les seulement pour le dépannage.',
                'security_warning' => 'Ne partagez pas le jeton de connexion. Sa régénération invalide immédiatement l’ancien jeton.',
                'regenerate_confirm' => 'Régénérer le jeton de connexion ? Le panneau MetisBot devra être mis à jour si le jumelage ne le fait pas automatiquement.',
                'human_status_pending' => 'En attente',
                'human_status_processing' => 'Envoi',
                'human_status_failed' => 'Échec',
                'human_status_sent' => 'Accepté',
                'human_status_synced' => 'Synchronisé',
                'human_status_not_queued' => 'Non ajouté',
                'human_status_dropped' => 'Refusé par la politique',
                'human_event_product_created' => 'Nouveau produit',
                'human_event_product_updated' => 'Détails du produit modifiés',
                'human_event_product_deleted' => 'Produit supprimé ou restauré',
                'human_event_price_changed' => 'Prix modifié',
                'human_event_stock_changed' => 'Stock modifié',
                'human_event_product_url_changed' => 'URL du produit modifiée',
                'human_event_variation_changed' => 'Variation modifiée',
                'human_event_taxonomy_changed' => 'Catégorie ou attribut modifié',
                'human_event_related_changed' => 'Produits liés modifiés',
                'human_event_wordpress_content_created' => 'Nouveau contenu WordPress',
                'human_event_wordpress_content_updated' => 'Contenu WordPress modifié',
                'human_event_wordpress_content_deleted' => 'Contenu WordPress supprimé',
                'human_event_wordpress_taxonomy_created' => 'Nouvelle catégorie ou taxonomie',
                'human_event_wordpress_taxonomy_updated' => 'Catégorie ou taxonomie modifiée',
                'human_event_wordpress_taxonomy_deleted' => 'Catégorie ou taxonomie supprimée',
                'item_title' => 'Élément',
                'technical_id' => 'ID technique',
                'attempts_label' => 'Tentatives',
                'sync_explanation' => 'Accepté signifie que TopShippingAI a reçu la requête. Le traitement final de l’IA est visible dans le panneau MetisBot.',
                'queue_summary' => 'Résumé de la file',
                'sync_filter_help' => 'Un nouveau changement remplace l’ancien événement en attente du même produit, article ou taxonomie.',
                'no_queue_items' => 'Aucun élément n’est en attente ou en échec.',
                'no_unsynced_items' => 'Tous les éléments éligibles ont été ajoutés ou synchronisés.',
                'help_heading' => 'Fonctionnement de cette section',
                'help_connection_1' => 'Créez une connexion WordPress dans le panneau MetisBot et copiez son code de jumelage.',
                'help_connection_2' => 'Saisissez l’adresse de la plateforme et le code ici. Les permissions et endpoints sécurisés sont configurés automatiquement.',
                'help_content_1' => 'Une fonction non achetée ne peut pas être activée depuis WordPress.',
                'help_content_2' => 'Les interrupteurs locaux permettent au responsable de désactiver une fonction achetée pour ce site.',
                'help_sync_1' => 'Les changements sont placés dans une file persistante et les erreurs temporaires sont réessayées automatiquement.',
                'help_sync_2' => 'Si le même objet change avant l’envoi, son dernier état remplace l’ancien événement.',
                'help_widget_1' => 'Le mode global charge le widget sur les pages publiques sauf les exclusions.',
                'help_widget_2' => 'Le mode shortcode le charge uniquement là où [metisbot_widget] est placé.',
                'help_diagnostics_1' => 'Lancez le diagnostic après le jumelage, un changement de serveur ou un arrêt de synchronisation.',
                'help_diagnostics_2' => 'Le rapport téléchargeable supprime les jetons et clés privées.',
                'plan_active_count' => '%d fonctions du plan disponibles sur %d',
                'last_health_unknown' => 'Aucun rapport pour le moment',
                'initial_sync_state' => 'Synchronisation initiale',
                'initial_sync_idle' => 'Inactive',
                'initial_sync_running' => 'En cours',
                'diagnostics_summary' => 'Résumé du système',
                'technical_details' => 'Afficher les détails techniques bruts',
                'copy_done' => 'Copié',
                'logs_context_hidden' => 'Détails techniques',
                'language_help' => 'La langue choisie s’applique à toutes les pages d’administration, états, événements et aides du plugin.',
                'pairing_desc' => 'Créez une connexion WordPress dans le panneau MetisBot, copiez le code de jumelage et saisissez-le ici.',
                'capability_locked' => 'Cette fonction est indisponible. La raison exacte est affichée ci-dessous.',
                'setup_step_wordpress_only' => 'Site WordPress sans WooCommerce',
                'not_required' => 'Non requis',
                'wordpress_only_widget_note' => 'WooCommerce n’est pas installé. Le widget de chat fonctionne normalement ; seuls les réglages propres à la boutique et la synchronisation des produits sont masqués.',
                'woocommerce_optional_note' => 'WooCommerce n’est pas installé ; seules les fonctionnalités pertinentes pour ce site WordPress sont affichées.',
                'wordpress_sync_delivery' => 'Synchronisation WordPress',
                'wordpress_only_sync_note' => 'Ce site n’utilise pas WooCommerce. Les articles, pages, catégories et taxonomies sont gérés dans l’onglet Contenu WordPress.',
                'woocommerce_not_available' => 'WooCommerce n’est pas actif sur ce site. Le widget de chat et la synchronisation du contenu WordPress restent disponibles.',
                'save_settings' => 'Enregistrer les modifications',
            ),
        );
    }

    private function sanitize_server_url($url)
    {
        $url = trim((string) $url);
        $url = untrailingslashit($url);
        $url = esc_url_raw($url);

        if ($url === '') {
            return '';
        }

        $parts = wp_parse_url($url);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        if (!in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
            return '';
        }

        return $url;
    }

    private function sanitize_tab($tab)
    {
        $tab = sanitize_key((string) $tab);
        $tabs = array('dashboard', 'setup', 'widget', 'wordpress', 'woocommerce', 'webhooks', 'health', 'cron', 'language');
        return in_array($tab, $tabs, true) ? $tab : 'dashboard';
    }

    private function sanitize_options_for_tab($input, $current, $tab)
    {
        $current = is_array($current) ? $current : array();
        $output = array_merge(self::default_options(), $current);
        $input = is_array($input) ? $input : array();
        $tab = $this->sanitize_tab($tab);

        if ($tab === 'dashboard') {
            $has_push_capability = (
                $this->capability_enabled('wordpress_content', $output)
                || $this->capability_enabled('woocommerce_basic', $output)
            ) && $this->remote_policy_enabled('master_enabled', $output);
            $output['webhook_enabled'] = $has_push_capability && !empty($input['webhook_enabled']) ? '1' : '0';
        }

        if ($tab === 'setup') {
            $output['server_url'] = $this->sanitize_server_url(isset($input['server_url']) ? $input['server_url'] : $output['server_url']);
            $output['pairing_code'] = sanitize_text_field(isset($input['pairing_code']) ? $input['pairing_code'] : $output['pairing_code']);
        }

        if ($tab === 'widget') {
            $output['widget_enabled']          = !empty($input['widget_enabled']) ? '1' : '0';
            $output['server_url']              = $this->sanitize_server_url(isset($input['server_url']) ? $input['server_url'] : '');
            $output['api_key']                 = sanitize_text_field(isset($input['api_key']) ? $input['api_key'] : '');
            $output['load_mode']               = (isset($input['load_mode']) && $input['load_mode'] === 'shortcode') ? 'shortcode' : 'global';
            $output['anti_optimization_attrs'] = !empty($input['anti_optimization_attrs']) ? '1' : '0';
            if ($this->is_woocommerce_active()) {
                $output['exclude_cart']       = !empty($input['exclude_cart']) ? '1' : '0';
                $output['exclude_checkout']   = !empty($input['exclude_checkout']) ? '1' : '0';
                $output['exclude_my_account'] = !empty($input['exclude_my_account']) ? '1' : '0';
            }
            $output['excluded_paths']          = sanitize_textarea_field(isset($input['excluded_paths']) ? $input['excluded_paths'] : '');
        }

        if ($tab === 'wordpress') {
            $output['wordpress_sync_enabled'] = $this->capability_enabled('wordpress_content', $output)
                && $this->remote_policy_enabled('wordpress_content_enabled', $output)
                && !empty($input['wordpress_sync_enabled']) ? '1' : '0';
            $output['wordpress_taxonomy_sync_enabled'] = $this->capability_enabled('wordpress_content', $output)
                && $this->remote_policy_enabled('wordpress_taxonomies_enabled', $output)
                && !empty($input['wordpress_taxonomy_sync_enabled']) ? '1' : '0';
        }

        if ($tab === 'woocommerce') {
            $woo_allowed = $this->is_woocommerce_active()
                && $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output);
            $output['woo_endpoint_enabled']    = $woo_allowed && !empty($input['woo_endpoint_enabled']) ? '1' : '0';
            $output['woo_include_unpublished'] = $woo_allowed && !empty($input['woo_include_unpublished']) ? '1' : '0';

            if (empty($output['integration_token']) || !empty($input['regenerate_token'])) {
                $output['integration_token'] = self::generate_token();
            }
        }

        if ($tab === 'webhooks') {
            $has_push_capability = (
                $this->capability_enabled('wordpress_content', $output)
                && ($this->remote_policy_enabled('wordpress_content_enabled', $output) || $this->remote_policy_enabled('wordpress_taxonomies_enabled', $output))
            ) || (
                $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output)
            );
            $output['webhook_enabled']         = $has_push_capability && !empty($input['webhook_enabled']) ? '1' : '0';
            $output['webhook_url']             = $this->sanitize_server_url(isset($input['webhook_url']) ? $input['webhook_url'] : '');
            $output['local_logging_enabled']   = !empty($input['local_logging_enabled']) ? '1' : '0';
            $output['remote_logging_enabled']  = !empty($input['remote_logging_enabled']) ? '1' : '0';
            $output['remote_log_url']          = $this->sanitize_server_url(isset($input['remote_log_url']) ? $input['remote_log_url'] : '');
            $output['queue_enabled']           = !empty($input['queue_enabled']) ? '1' : '0';
            $output['self_runner_enabled']     = !empty($input['self_runner_enabled']) ? '1' : '0';
            $output['webhook_debounce_seconds'] = (string) min(300, max(0, absint(isset($input['webhook_debounce_seconds']) ? $input['webhook_debounce_seconds'] : 15)));
            $output['webhook_log_retention_days'] = (string) min(365, max(1, absint(isset($input['webhook_log_retention_days']) ? $input['webhook_log_retention_days'] : 30)));
            $output['webhook_worker_batch_size'] = isset($input['webhook_worker_batch_size']) ? (string) min(50, max(1, absint($input['webhook_worker_batch_size']))) : (string) $output['webhook_worker_batch_size'];
            $output['webhook_max_attempts'] = isset($input['webhook_max_attempts']) ? (string) min(20, max(1, absint($input['webhook_max_attempts']))) : (string) $output['webhook_max_attempts'];
            $output['webhook_http_timeout_seconds'] = isset($input['webhook_http_timeout_seconds']) ? (string) min(30, max(1, absint($input['webhook_http_timeout_seconds']))) : (string) $output['webhook_http_timeout_seconds'];
            $woo_allowed = $this->is_woocommerce_active()
                && $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output);
            foreach (self::webhook_event_option_keys() as $event_option) {
                $output[$event_option] = $woo_allowed && !empty($input[$event_option]) ? '1' : '0';
            }
            if (!$this->capability_enabled('woocommerce_pro', $output)) {
                $output['webhook_event_variation_changed'] = '0';
                $output['webhook_event_related_changed'] = '0';
            }

            $level = isset($input['log_level']) ? sanitize_key($input['log_level']) : 'error';
            $output['log_level'] = in_array($level, array('error', 'info', 'debug'), true) ? $level : 'error';
        }

        if ($tab === 'language') {
            $language = isset($input['ui_language']) ? sanitize_key($input['ui_language']) : 'auto';
            $output['ui_language'] = in_array($language, array('auto', 'en', 'fa', 'fr'), true) ? $language : 'auto';
        }

        if (empty($output['integration_token'])) {
            $output['integration_token'] = self::generate_token();
        }

        return $output;
    }

    public function register_admin_menu()
    {
        add_options_page(
            'MetisBot',
            'MetisBot',
            'manage_options',
            'metisbot-ai',
            array($this, 'render_settings_page')
        );
    }

    public function maybe_redirect_to_setup_wizard()
    {
        if (!is_admin() || wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }

        if (!get_transient(self::SETUP_REDIRECT_TRANSIENT)) {
            return;
        }

        $request_method = isset($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])))
            : '';
        if ('POST' === $request_method) {
            return;
        }

        delete_transient(self::SETUP_REDIRECT_TRANSIENT);
        wp_safe_redirect(add_query_arg(array('page' => 'metisbot-ai', 'tab' => 'setup'), admin_url('options-general.php')));
        exit;
    }

    public function handle_admin_actions()
    {
        if (!is_admin()) {
            return;
        }

        $request_method = isset($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])))
            : '';
        if ('POST' !== $request_method) {
            return;
        }

        $nonce = isset($_POST['metisbot_ai_nonce'])
            ? sanitize_text_field(wp_unslash($_POST['metisbot_ai_nonce']))
            : '';
        if ('' === $nonce || !wp_verify_nonce($nonce, 'metisbot_ai_admin_action')) {
            return;
        }

        $action = isset($_POST['metisbot_ai_action'])
            ? sanitize_key(wp_unslash($_POST['metisbot_ai_action']))
            : '';
        if ('' === $action) {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('no_permission')));
        }

        $posted_tab = isset($_POST['metisbot_ai_tab'])
            ? sanitize_text_field(wp_unslash($_POST['metisbot_ai_tab']))
            : 'widget';
        $tab = $this->sanitize_tab($posted_tab);
        $redirect_args = array('page' => 'metisbot-ai', 'tab' => $tab);

        $posted_settings = array();
        // The request nonce has already been verified above. Each setting is
        // sanitized according to its field type by sanitize_options_for_tab().
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if (isset($_POST['metisbot_ai']) && is_array($_POST['metisbot_ai'])) {
            $posted_settings = wp_unslash($_POST['metisbot_ai']);
        }
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        if ($action === 'save_settings') {
            $current = $this->get_options();
            $input = $posted_settings;
            $options = $this->sanitize_options_for_tab($input, $current, $tab);
            $start_initial_sync = $this->should_start_initial_sync_after_settings_save($current, $options, $tab);
            update_option(self::OPTION_NAME, $options, false);
            if ($start_initial_sync) {
                $this->start_initial_sync();
                $redirect_args['sync_started'] = '1';
            }
            $this->log('info', 'Settings saved.', array('tab' => $tab, 'initial_sync_started' => $start_initial_sync));
            $redirect_args['updated'] = '1';
        } elseif ($action === 'connect_pairing_code') {
            $current = $this->get_options();
            $input = $posted_settings;
            $options = $this->sanitize_options_for_tab($input, $current, 'setup');
            update_option(self::OPTION_NAME, $options, false);
            $result = $this->resolve_pairing_code($options);
            if ($result['ok']) {
                $redirect_args['pairing_success'] = '1';
                $redirect_args['tab'] = 'health';
            } else {
                $redirect_args['pairing_failed'] = '1';
                $redirect_args['tab'] = 'setup';
            }
        } elseif ($action === 'start_initial_sync') {
            $this->start_initial_sync();
            $redirect_args['sync_started'] = '1';
            $redirect_args['tab'] = 'health';
        } elseif ($action === 'download_diagnostic') {
            $report = $this->build_diagnostic_report(true);
            $filename = 'metisbot-ai-diagnostic-' . gmdate('Ymd-His') . '.json';
            if (function_exists('nocache_headers')) {
                nocache_headers();
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            echo wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($action === 'run_health_check') {
            $result = $this->run_health_check(true);
            set_transient(self::HEALTH_TRANSIENT_PREFIX . get_current_user_id(), $result, 10 * MINUTE_IN_SECONDS);
            $redirect_args['health'] = '1';
            $redirect_args['tab'] = 'health';
        } elseif ($action === 'clear_logs') {
            delete_option(self::LOG_OPTION);
            $redirect_args['logs_cleared'] = '1';
            $redirect_args['tab'] = 'webhooks';
        } elseif ($action === 'send_test_log') {
            $this->log('info', 'MetisBot test diagnostic log.', array('source' => 'admin-test'));
            $redirect_args['test_log'] = '1';
            $redirect_args['tab'] = 'webhooks';
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('options-general.php')));
        exit;
    }

    private function get_admin_query_arg($key)
    {
        $value = filter_input(INPUT_GET, (string) $key, FILTER_UNSAFE_RAW);
        if (!is_string($value)) {
            return '';
        }

        return sanitize_text_field(wp_unslash($value));
    }

    public function admin_notices()
    {
        if (!is_admin() || 'metisbot-ai' !== $this->get_admin_query_arg('page')) {
            return;
        }

        if ('1' === $this->get_admin_query_arg('updated')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('saved')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('health')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('health_done')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('logs_cleared')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('logs_cleared')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('sync_started')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('sync_started')) . '</p></div>';
        }

        if ('1' === $this->get_admin_query_arg('test_log')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('test_log_sent')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('pairing_success')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('pairing_success')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('pairing_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('pairing_failed')) . '</p></div>';
        }
    }

    private function admin_url_for_tab($tab)
    {
        return add_query_arg(array('page' => 'metisbot-ai', 'tab' => $this->sanitize_tab($tab)), admin_url('options-general.php'));
    }

    private function get_connection_ui_state($options)
    {
        $configured = !empty($options['server_url']) && !empty($options['integration_token']);
        $delivery_ready = $this->connector_delivery_is_configured($options);
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $platform_enabled = !empty($policy['master_enabled']) && !$this->remote_policy_lease_expired($options);

        if ($configured && $delivery_ready && $platform_enabled && !$this->capability_lease_expired($options)) {
            return array('key' => 'connected', 'label' => $this->t('connection_connected'), 'class' => 'mb-success');
        }
        if ($configured || !empty($options['pairing_code'])) {
            return array('key' => 'attention', 'label' => $this->t('connection_attention'), 'class' => 'mb-warning');
        }
        return array('key' => 'disconnected', 'label' => $this->t('connection_not_connected'), 'class' => 'mb-danger');
    }

    private function get_feature_gate_state($feature, $options)
    {
        $map = array(
            'wordpress_content' => array('capability' => 'wordpress_content', 'policy' => 'wordpress_content_enabled', 'local' => array('wordpress_sync_enabled'), 'woo' => false),
            'wordpress_taxonomies' => array('capability' => 'wordpress_content', 'policy' => 'wordpress_taxonomies_enabled', 'local' => array('wordpress_taxonomy_sync_enabled'), 'woo' => false),
            'woocommerce_products' => array('capability' => 'woocommerce_basic', 'policy' => 'woocommerce_products_enabled', 'local' => array('woo_endpoint_enabled'), 'woo' => true),
            'price_changed' => array('capability' => 'woocommerce_basic', 'policy' => 'price_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_price_changed'), 'woo' => true),
            'stock_changed' => array('capability' => 'woocommerce_basic', 'policy' => 'stock_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_stock_changed'), 'woo' => true),
            'product_url_changed' => array('capability' => 'woocommerce_basic', 'policy' => 'product_url_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_product_url_changed'), 'woo' => true),
            'variation_changed' => array('capability' => 'woocommerce_pro', 'policy' => 'variation_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_variation_changed'), 'woo' => true),
            'related_changed' => array('capability' => 'woocommerce_pro', 'policy' => 'related_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_related_changed'), 'woo' => true),
        );
        $definition = isset($map[$feature]) ? $map[$feature] : $map['wordpress_content'];
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $plan_allowed = $this->capability_enabled($definition['capability'], $options);
        $panel_master = !empty($policy['master_enabled']) && !$this->remote_policy_lease_expired($options);
        $panel_allowed = $panel_master && !empty($policy[$definition['policy']]);
        $local_allowed = isset($options['webhook_enabled']) && $options['webhook_enabled'] === '1';
        foreach ($definition['local'] as $option_key) {
            $local_allowed = $local_allowed && isset($options[$option_key]) && $options[$option_key] === '1';
        }
        $delivery_ready = $this->connector_delivery_is_configured($options);
        $woo_ready = !$definition['woo'] || $this->is_woocommerce_active();
        $active = $plan_allowed && $panel_allowed && $local_allowed && $delivery_ready && $woo_ready;

        if ($this->capability_lease_expired($options) || $this->remote_policy_lease_expired($options)) {
            $reason = 'reason_lease_expired';
        } elseif (!$woo_ready) {
            $reason = 'reason_woocommerce_missing';
        } elseif (!$plan_allowed) {
            $reason = 'reason_not_in_plan';
        } elseif (!$panel_master) {
            $reason = 'reason_master_disabled';
        } elseif (!$panel_allowed) {
            $reason = 'reason_panel_disabled';
        } elseif (!$local_allowed) {
            $reason = 'reason_local_disabled';
        } elseif (!$delivery_ready) {
            $reason = 'reason_delivery_missing';
        } else {
            $reason = 'reason_ready';
        }

        return array(
            'active' => $active,
            'plan' => $plan_allowed,
            'panel' => $panel_allowed,
            'local' => $local_allowed,
            'delivery' => $delivery_ready,
            'reason' => $this->t($reason),
        );
    }

    private function feature_definitions()
    {
        return array(
            'wordpress_content' => array('title' => 'feature_wordpress_posts', 'description' => 'wordpress_sync_desc'),
            'wordpress_taxonomies' => array('title' => 'feature_wordpress_taxonomies', 'description' => 'wordpress_taxonomy_sync_desc'),
            'woocommerce_products' => array('title' => 'feature_woo_products', 'description' => 'endpoint_desc'),
            'price_changed' => array('title' => 'feature_woo_price', 'description' => 'event_price_changed'),
            'stock_changed' => array('title' => 'feature_woo_stock', 'description' => 'event_stock_changed'),
            'product_url_changed' => array('title' => 'feature_woo_url', 'description' => 'event_product_url_changed'),
            'variation_changed' => array('title' => 'feature_woo_variations', 'description' => 'event_variation_changed'),
            'related_changed' => array('title' => 'feature_woo_related', 'description' => 'event_related_changed'),
        );
    }

    private function render_feature_gate($feature, $options, $show_steps = false)
    {
        $definitions = $this->feature_definitions();
        $definition = isset($definitions[$feature]) ? $definitions[$feature] : $definitions['wordpress_content'];
        $state = $this->get_feature_gate_state($feature, $options);
        if ($state['active']) {
            $badge_label = $this->t('capability_active');
        } elseif (!$state['plan']) {
            $badge_label = $this->t('status_not_in_plan');
        } elseif (!$state['panel']) {
            $badge_label = $this->t('status_panel_disabled');
        } elseif (!$state['local']) {
            $badge_label = $this->t('status_site_disabled');
        } else {
            $badge_label = $this->t('status_connection_incomplete');
        }
        ?>
        <div class="mb-feature">
            <div>
                <div class="mb-feature-title"><?php echo esc_html($this->t($definition['title'])); ?></div>
                <div class="mb-feature-desc"><?php echo esc_html($this->t($definition['description'])); ?></div>
                <?php if ($show_steps): ?>
                    <div class="mb-gate">
                        <?php
                        $steps = array(
                            array('gate_plan', $state['plan'], 'gate_allowed', 'gate_blocked'),
                            array('gate_panel', $state['panel'], 'gate_enabled', 'gate_disabled'),
                            array('gate_site', $state['local'], 'gate_enabled', 'gate_disabled'),
                            array('gate_delivery', $state['delivery'], 'gate_ready', 'gate_missing'),
                        );
                        foreach ($steps as $step): ?>
                            <div class="mb-gate-step">
                                <strong><?php echo esc_html($this->t($step[0])); ?></strong>
                                <span><?php echo esc_html($this->t($step[1] ? $step[2] : $step[3])); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="mb-lock-reason"><?php echo esc_html($state['reason']); ?></p>
                <?php endif; ?>
            </div>
            <span class="mb-badge <?php echo esc_attr($state['active'] ? 'mb-success' : 'mb-warning'); ?>"><?php echo esc_html($badge_label); ?></span>
        </div>
        <?php
    }

    private function render_help_box($items)
    {
        $items = array_values(array_filter((array) $items));
        if (empty($items)) {
            return;
        }
        ?>
        <details class="mb-help">
            <summary><?php echo esc_html($this->t('help_heading')); ?></summary>
            <div class="mb-help-content"><ol>
                <?php foreach ($items as $item): ?><li><?php echo esc_html($this->t($item)); ?></li><?php endforeach; ?>
            </ol></div>
        </details>
        <?php
    }

    private function friendly_status($status)
    {
        $status = sanitize_key((string) $status);
        $map = array(
            'pending' => 'human_status_pending',
            'queued' => 'human_status_pending',
            'processing' => 'human_status_processing',
            'sending' => 'human_status_processing',
            'failed' => 'human_status_failed',
            'sent' => 'human_status_sent',
            'synced' => 'human_status_synced',
            'not_queued' => 'human_status_not_queued',
            'dropped' => 'human_status_dropped',
        );
        return isset($map[$status]) ? $this->t($map[$status]) : ($status !== '' ? $status : '—');
    }

    private function status_badge_class($status)
    {
        $status = sanitize_key((string) $status);
        if (in_array($status, array('sent', 'synced'), true)) {
            return 'mb-success';
        }
        if (in_array($status, array('failed', 'dropped'), true)) {
            return 'mb-danger';
        }
        return 'mb-warning';
    }

    private function friendly_event($event)
    {
        $event = sanitize_text_field((string) $event);
        $normalized = str_replace('.', '_', $event);
        $map = array(
            'product_created' => 'human_event_product_created',
            'product_updated' => 'human_event_product_updated',
            'product_deleted' => 'human_event_product_deleted',
            'product_price_changed' => 'human_event_price_changed',
            'price_changed' => 'human_event_price_changed',
            'product_stock_changed' => 'human_event_stock_changed',
            'stock_changed' => 'human_event_stock_changed',
            'product_url_changed' => 'human_event_product_url_changed',
            'product_variation_changed' => 'human_event_variation_changed',
            'variation_changed' => 'human_event_variation_changed',
            'product_taxonomy_changed' => 'human_event_taxonomy_changed',
            'taxonomy_changed' => 'human_event_taxonomy_changed',
            'product_related_changed' => 'human_event_related_changed',
            'related_changed' => 'human_event_related_changed',
            'wordpress_content_created' => 'human_event_wordpress_content_created',
            'wordpress_content_updated' => 'human_event_wordpress_content_updated',
            'wordpress_content_deleted' => 'human_event_wordpress_content_deleted',
            'wordpress_taxonomy_created' => 'human_event_wordpress_taxonomy_created',
            'wordpress_taxonomy_updated' => 'human_event_wordpress_taxonomy_updated',
            'wordpress_taxonomy_deleted' => 'human_event_wordpress_taxonomy_deleted',
        );
        return isset($map[$normalized]) ? $this->t($map[$normalized]) : ($event !== '' ? $event : '—');
    }

    private function get_sync_object_display($item)
    {
        $object_type = isset($item['object_type']) ? sanitize_key((string) $item['object_type']) : '';
        $object_id = isset($item['object_id']) ? absint($item['object_id']) : 0;
        $object_key = isset($item['object_key']) ? (string) $item['object_key'] : (isset($item['dedupe_key']) ? (string) $item['dedupe_key'] : '');
        $title = '';
        $url = '';

        if (in_array($object_type, array('product', 'variation', 'wordpress_content'), true) && $object_id > 0) {
            $title = get_the_title($object_id);
            $url = get_edit_post_link($object_id, 'raw');
        } elseif (($object_type === 'taxonomy' || strpos($object_key, 'taxonomy:') === 0 || strpos($object_key, 'wordpress_taxonomy:') === 0) && $object_id > 0) {
            $taxonomy = isset($item['subtype']) ? sanitize_key((string) $item['subtype']) : '';
            if ($taxonomy === '' && preg_match('/(?:wordpress_)?taxonomy:([^:]+):(\d+)/', $object_key, $matches)) {
                $taxonomy = sanitize_key($matches[1]);
            }
            if ($taxonomy !== '') {
                $term = get_term($object_id, $taxonomy);
                if ($term && !is_wp_error($term)) {
                    $title = $term->name;
                    $url = get_edit_term_link($object_id, $taxonomy);
                }
            }
        }

        if ($title === '') {
            $title = $object_key !== '' ? $object_key : ($object_type . ':' . $object_id);
        }
        return array('title' => $title, 'url' => is_string($url) ? $url : '', 'technical' => $object_key !== '' ? $object_key : ($object_type . ':' . $object_id));
    }

    private function format_admin_time($gmt)
    {
        $gmt = trim((string) $gmt);
        if ($gmt === '') {
            return '—';
        }
        $timestamp = strtotime($gmt . (strpos($gmt, 'T') === false && strpos($gmt, 'Z') === false ? ' UTC' : ''));
        if (!$timestamp) {
            return $gmt;
        }
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }

    private function humanize_health_message($message)
    {
        $message = (string) $message;
        $map = array(
            'Server URL or API key is missing.' => array('en' => 'The platform address or bot key is missing.', 'fa' => 'آدرس پلتفرم یا کلید ربات وارد نشده است.', 'fr' => 'L’adresse de la plateforme ou la clé du bot est manquante.'),
            'Deep check not requested.' => array('en' => 'A deep network check was not requested.', 'fa' => 'بررسی عمیق شبکه اجرا نشده است.', 'fr' => 'Le contrôle réseau approfondi n’a pas été demandé.'),
            'Widget script URL is not available.' => array('en' => 'The widget address is not available.', 'fa' => 'آدرس اسکریپت ویجت در دسترس نیست.', 'fr' => 'L’adresse du script du widget n’est pas disponible.'),
            'WooCommerce is active.' => array('en' => 'WooCommerce is active.', 'fa' => 'ووکامرس فعال است.', 'fr' => 'WooCommerce est actif.'),
            'WooCommerce is not active.' => array('en' => 'WooCommerce is not active.', 'fa' => 'ووکامرس فعال نیست.', 'fr' => 'WooCommerce n’est pas actif.'),
            'Token exists.' => array('en' => 'The secure connection token exists.', 'fa' => 'توکن امن اتصال موجود است.', 'fr' => 'Le jeton de connexion sécurisé existe.'),
            'Token is missing.' => array('en' => 'The secure connection token is missing.', 'fa' => 'توکن امن اتصال وجود ندارد.', 'fr' => 'Le jeton de connexion sécurisé est manquant.'),
            'Webhooks are disabled.' => array('en' => 'Automatic synchronization is disabled.', 'fa' => 'همگام‌سازی خودکار غیرفعال است.', 'fr' => 'La synchronisation automatique est désactivée.'),
            'Queue/retry is disabled.' => array('en' => 'The delivery queue and automatic retry are disabled.', 'fa' => 'صف ارسال و تلاش مجدد خودکار غیرفعال است.', 'fr' => 'La file d’envoi et les nouvelles tentatives sont désactivées.'),
            'Action Scheduler available.' => array('en' => 'The reliable background scheduler is available.', 'fa' => 'زمان‌بند مطمئن پس‌زمینه در دسترس است.', 'fr' => 'Le planificateur fiable en arrière-plan est disponible.'),
            'Action Scheduler not available; WP-Cron fallback will be used.' => array('en' => 'The plugin will use WP-Cron as the fallback scheduler.', 'fa' => 'افزونه از WP-Cron به‌عنوان زمان‌بند جایگزین استفاده می‌کند.', 'fr' => 'Le plugin utilisera WP-Cron comme planificateur de secours.'),
            'No known plugin conflict risk detected.' => array('en' => 'No known plugin conflict was detected.', 'fa' => 'تداخل شناخته‌شده‌ای با افزونه‌های دیگر تشخیص داده نشد.', 'fr' => 'Aucun conflit connu avec un autre plugin n’a été détecté.'),
            'Health report URL is configured.' => array('en' => 'Automatic platform status reporting is configured.', 'fa' => 'ارسال خودکار وضعیت به پلتفرم تنظیم شده است.', 'fr' => 'L’envoi automatique de l’état à la plateforme est configuré.'),
            'Health report URL is not available until pairing/server URL is configured.' => array('en' => 'Complete pairing before automatic status reports can be sent.', 'fa' => 'برای ارسال خودکار وضعیت، ابتدا اتصال را کامل کنید.', 'fr' => 'Terminez le jumelage avant d’envoyer les rapports automatiques.'),
            'Logging is enabled.' => array('en' => 'Diagnostic logging is enabled.', 'fa' => 'ثبت لاگ تشخیصی فعال است.', 'fr' => 'La journalisation de diagnostic est activée.'),
            'All diagnostic logging is disabled.' => array('en' => 'All diagnostic logging is disabled.', 'fa' => 'تمام لاگ‌های تشخیصی غیرفعال هستند.', 'fr' => 'Toute la journalisation de diagnostic est désactivée.'),
        );
        if (isset($map[$message])) {
            $lang = $this->current_language();
            return isset($map[$message][$lang]) ? $map[$message][$lang] : $map[$message]['en'];
        }
        if (preg_match('/^(\d+) possible compatibility risk\(s\) detected\.$/', $message, $matches)) {
            $count = absint($matches[1]);
            if ($this->current_language() === 'fa') return $count . ' مورد احتمال تداخل با افزونه‌های دیگر شناسایی شد.';
            if ($this->current_language() === 'fr') return $count . ' risque(s) possible(s) de compatibilité détecté(s).';
        }
        return $message;
    }

    private function humanize_log_message($message)
    {
        $message = (string) $message;
        $map = array(
            'Settings saved.' => array('en' => 'Settings saved.', 'fa' => 'تنظیمات ذخیره شد.', 'fr' => 'Paramètres enregistrés.'),
            'MetisBot test diagnostic log.' => array('en' => 'Test diagnostic entry.', 'fa' => 'رکورد آزمایشی عیب‌یابی.', 'fr' => 'Entrée de diagnostic de test.'),
            'Webhook log cleanup completed.' => array('en' => 'Old synchronization logs were cleaned.', 'fa' => 'لاگ‌های قدیمی همگام‌سازی پاک‌سازی شدند.', 'fr' => 'Les anciens journaux de synchronisation ont été nettoyés.'),
            'Self-runner kick dispatched.' => array('en' => 'The background sender was started.', 'fa' => 'ارسال‌کننده پس‌زمینه اجرا شد.', 'fr' => 'L’envoyeur en arrière-plan a été lancé.'),
            'Self-runner kick failed.' => array('en' => 'The background sender could not start.', 'fa' => 'ارسال‌کننده پس‌زمینه اجرا نشد.', 'fr' => 'L’envoyeur en arrière-plan n’a pas pu démarrer.'),
        );
        if (isset($map[$message])) {
            $lang = $this->current_language();
            return isset($map[$message][$lang]) ? $map[$message][$lang] : $map[$message]['en'];
        }
        return $message;
    }

    public function render_settings_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $options = $this->get_options();
        $requested_tab = $this->get_admin_query_arg('tab');
        $tab = $this->sanitize_tab($requested_tab !== '' ? $requested_tab : ($options['setup_completed'] === '1' ? 'dashboard' : 'setup'));
        $is_rtl = $this->current_language($options) === 'fa';
        $woo_active = $this->is_woocommerce_active();
        $connection = $this->get_connection_ui_state($options);
        ?>
        <div class="wrap metisbot-ai-admin" dir="<?php echo esc_attr($is_rtl ? 'rtl' : 'ltr'); ?>">
            <div class="mb-shell">
                <header class="mb-header">
                    <div>
                        <h1><?php echo esc_html($this->t('page_title')); ?></h1>
                        <p><?php echo esc_html($this->t('intro')); ?></p>
                    </div>
                    <div class="mb-header-status">
                        <span class="mb-badge <?php echo esc_attr($connection['class']); ?>"><?php echo esc_html($connection['label']); ?></span>
                        <span class="mb-version">v<?php echo esc_html(self::VERSION); ?></span>
                    </div>
                </header>

                <?php if (!$woo_active && $tab === 'woocommerce'): ?>
                    <div class="mb-inline-notice warning"><?php echo esc_html($this->t('woo_warning')); ?></div>
                <?php endif; ?>

                <?php $this->render_tabs($tab); ?>

                <?php
                if ($tab === 'dashboard') {
                    $this->render_dashboard_tab($options);
                } elseif ($tab === 'setup') {
                    $this->render_setup_tab($options);
                } elseif ($tab === 'widget') {
                    $this->render_widget_tab($options);
                } elseif ($tab === 'wordpress') {
                    $this->render_wordpress_tab($options);
                } elseif ($tab === 'woocommerce') {
                    $this->render_woocommerce_tab($options);
                } elseif ($tab === 'webhooks') {
                    $this->render_webhooks_tab($options);
                } elseif ($tab === 'health') {
                    $this->render_health_tab($options);
                } elseif ($tab === 'cron') {
                    $this->render_cron_tab($options);
                } elseif ($tab === 'language') {
                    $this->render_language_tab($options);
                }
                ?>
            </div>
        </div>
        <?php
    }
    private function render_tabs($active_tab)
    {
        $tabs = array(
            'dashboard' => $this->t('tab_dashboard'),
            'setup' => $this->t('tab_setup'),
            'wordpress' => $this->t('tab_wordpress'),
            'widget' => $this->t('tab_widget'),
            'webhooks' => $this->t('tab_webhooks'),
            'health' => $this->t('tab_health'),
            'cron' => $this->t('tab_cron'),
            'language' => $this->t('tab_language'),
        );
        if ($this->is_woocommerce_active()) {
            $tabs = array_slice($tabs, 0, 3, true)
                + array('woocommerce' => $this->t('tab_woocommerce'))
                + array_slice($tabs, 3, null, true);
        }

        echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr($this->t('page_title')) . '">';
        foreach ($tabs as $tab => $label) {
            $class = 'nav-tab' . ($active_tab === $tab ? ' nav-tab-active' : '');
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($this->admin_url_for_tab($tab)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }
    private function open_form($tab)
    {
        echo '<form method="post" action="">';
        wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce');
        echo '<input type="hidden" name="metisbot_ai_action" value="save_settings" />';
        echo '<input type="hidden" name="metisbot_ai_tab" value="' . esc_attr($tab) . '" />';
    }

    private function close_form()
    {
        submit_button($this->t('save_settings'));
        echo '</form>';
    }

    private function render_dashboard_tab($options)
    {
        $connection = $this->get_connection_ui_state($options);
        $queue = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status(20, true) : array();
        $by_status = isset($queue['byStatus']) && is_array($queue['byStatus']) ? $queue['byStatus'] : array();
        $sync_status = isset($queue['syncByStatus']) && is_array($queue['syncByStatus']) ? $queue['syncByStatus'] : array();
        $queued_count = 0;
        foreach (array('pending', 'processing', 'failed') as $status) {
            $queued_count += isset($by_status[$status]) ? absint($by_status[$status]) : 0;
        }
        $unsynced_count = 0;
        foreach ($sync_status as $status => $count) {
            if ($status !== 'synced') {
                $unsynced_count += absint($count);
            }
        }
        $capability_keys = array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking');
        $active_capabilities = 0;
        foreach ($capability_keys as $key) {
            if ($this->capability_enabled($key, $options)) $active_capabilities++;
        }
        $last_contact = !empty($options['last_health_report_gmt']) ? $this->format_admin_time($options['last_health_report_gmt']) : $this->t('dashboard_never');
        ?>
        <div class="mb-card">
            <div class="mb-card-header">
                <div><h2><?php echo esc_html($this->t('dashboard_heading')); ?></h2><p><?php echo esc_html($this->t('dashboard_intro')); ?></p></div>
            </div>
        </div>
        <div class="mb-grid">
            <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('dashboard_connection')); ?></div><div><span class="mb-badge <?php echo esc_attr($connection['class']); ?>"><?php echo esc_html($connection['label']); ?></span></div><div class="mb-stat-meta"><?php echo esc_html($last_contact); ?></div></div>
            <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('dashboard_plan')); ?></div><div class="mb-stat-value"><?php echo esc_html($active_capabilities . '/' . count($capability_keys)); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('plan_active_count', array($active_capabilities, count($capability_keys)))); ?></div></div>
            <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('dashboard_queue')); ?></div><div class="mb-stat-value"><?php echo esc_html(number_format_i18n($queued_count)); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('sync_filter_help')); ?></div></div>
            <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('dashboard_unsynced')); ?></div><div class="mb-stat-value"><?php echo esc_html(number_format_i18n($unsynced_count)); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('dashboard_last_contact') . ': ' . $last_contact); ?></div></div>
            <div class="mb-card mb-col-8">
                <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('sync_master_heading')); ?></h3><p><?php echo esc_html($this->t('sync_master_desc')); ?></p></div></div>
                <form method="post" action="">
                    <?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?>
                    <input type="hidden" name="metisbot_ai_action" value="save_settings" />
                    <input type="hidden" name="metisbot_ai_tab" value="dashboard" />
                    <label><input type="checkbox" name="metisbot_ai[webhook_enabled]" value="1" <?php checked($options['webhook_enabled'], '1'); ?> <?php disabled(!$this->remote_policy_enabled('master_enabled', $options)); ?> /> <?php echo esc_html($this->t('enable_webhooks_desc')); ?></label>
                    <?php submit_button($this->t('save_settings'), 'primary', 'submit', false); ?>
                </form>
            </div>
        </div>

        <div class="mb-card">
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('feature_status_heading')); ?></h3><p><?php echo esc_html($this->t('feature_status_desc')); ?></p></div></div>
            <div class="mb-feature-list">
                <?php
                $dashboard_features = array_keys($this->feature_definitions());
                if (!$this->is_woocommerce_active()) {
                    $dashboard_features = array_values(array_diff($dashboard_features, array(
                        'woocommerce_products', 'price_changed', 'stock_changed',
                        'product_url_changed', 'variation_changed', 'related_changed',
                    )));
                }
                foreach ($dashboard_features as $feature) {
                    $this->render_feature_gate($feature, $options, false);
                }
                ?>
            </div>
        </div>
        <div class="mb-card">
            <h3><?php echo esc_html($this->t('dashboard_quick_actions')); ?></h3>
            <div class="mb-actions">
                <a class="button button-primary" href="<?php echo esc_url($this->admin_url_for_tab('setup')); ?>"><?php echo esc_html($this->t('open_connection')); ?></a>
                <a class="button" href="<?php echo esc_url($this->admin_url_for_tab('wordpress')); ?>"><?php echo esc_html($this->t('open_content')); ?></a>
                <a class="button" href="<?php echo esc_url($this->admin_url_for_tab('webhooks')); ?>"><?php echo esc_html($this->t('open_sync')); ?></a>
                <a class="button" href="<?php echo esc_url($this->admin_url_for_tab('health')); ?>"><?php echo esc_html($this->t('open_diagnostics')); ?></a>
            </div>
        </div>
        <?php
    }

    private function render_setup_tab($options)
    {
        $manual_key = 'metisbot:' . $options['integration_token'];
        $health_url = rest_url('metisbot/v1/health');
        $products_url = rest_url('metisbot/v1/products');
        $connection = $this->get_connection_ui_state($options);
        $widget_ok = $options['widget_enabled'] !== '1' || (!empty($options['server_url']) && !empty($options['api_key']));
        $wordpress_ok = $this->effective_wordpress_content_enabled($options) || $this->effective_wordpress_taxonomy_enabled($options);
        $woo_active = $this->is_woocommerce_active();
        $woo_ok = $woo_active && $this->effective_woocommerce_enabled($options);
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('setup_heading')); ?></h2><p><?php echo esc_html($this->t('setup_intro')); ?></p></div><span class="mb-badge <?php echo esc_attr($connection['class']); ?>"><?php echo esc_html($connection['label']); ?></span></div>
            <div class="tsai-steps">
                <div class="tsai-step"><strong><?php echo esc_html($this->t('setup_step_connection')); ?></strong><span class="mb-badge <?php echo esc_attr($connection['class']); ?>"><?php echo esc_html($connection['label']); ?></span></div>
                <div class="tsai-step"><strong><?php echo esc_html($this->t('setup_step_widget')); ?></strong><span class="mb-badge <?php echo $widget_ok ? 'mb-success' : 'mb-warning'; ?>"><?php echo esc_html($widget_ok ? $this->t('pass') : $this->t('warn')); ?></span></div>
                <div class="tsai-step"><strong><?php echo esc_html($this->t('capability_wordpress')); ?></strong><span class="mb-badge <?php echo $wordpress_ok ? 'mb-success' : 'mb-warning'; ?>"><?php echo esc_html($wordpress_ok ? $this->t('pass') : $this->t('warn')); ?></span></div>
                <?php if ($woo_active): ?>
                    <div class="tsai-step"><strong><?php echo esc_html($this->t('setup_step_woocommerce')); ?></strong><span class="mb-badge <?php echo $woo_ok ? 'mb-success' : 'mb-warning'; ?>"><?php echo esc_html($woo_ok ? $this->t('pass') : $this->t('warn')); ?></span></div>
                <?php else: ?>
                    <div class="tsai-step"><strong><?php echo esc_html($this->t('setup_step_wordpress_only')); ?></strong><span class="mb-badge mb-neutral"><?php echo esc_html($this->t('not_required')); ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <form method="post" action="" class="mb-card">
            <?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?>
            <input type="hidden" name="metisbot_ai_action" value="connect_pairing_code" />
            <input type="hidden" name="metisbot_ai_tab" value="setup" />
            <h3><?php echo esc_html($this->t('connect_pairing')); ?></h3>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><label for="metisbot-ai-setup-server-url"><?php echo esc_html($this->t('server_url')); ?></label></th><td><input type="url" class="regular-text code" id="metisbot-ai-setup-server-url" name="metisbot_ai[server_url]" value="<?php echo esc_attr($options['server_url']); ?>" placeholder="https://domain.com" /><p class="description"><?php echo esc_html($this->t('server_url_desc')); ?></p></td></tr>
                <tr><th scope="row"><label for="metisbot-ai-pairing-code"><?php echo esc_html($this->t('pairing_code')); ?></label></th><td><input type="text" class="regular-text code" id="metisbot-ai-pairing-code" name="metisbot_ai[pairing_code]" value="<?php echo esc_attr($options['pairing_code']); ?>" placeholder="TS-XXXX-XXXX" /><p class="description"><?php echo esc_html($this->t('pairing_desc')); ?></p></td></tr>
            </table>
            <?php submit_button($this->t('connect_pairing')); ?>
        </form>

        <?php $this->render_capability_card($options); ?>
        <details class="mb-card mb-advanced">
            <summary><?php echo esc_html($this->t('advanced_settings')); ?></summary>
            <p><?php echo esc_html($this->t('advanced_settings_desc')); ?></p>
            <p><strong><?php echo esc_html($this->t('dotnet_key')); ?></strong></p>
            <div class="mb-actions"><input id="metisbot-manual-key" type="text" class="large-text code" readonly value="<?php echo esc_attr($manual_key); ?>" /><button type="button" class="button" data-metisbot-copy="#metisbot-manual-key" data-copied-label="<?php echo esc_attr($this->t('copy_done')); ?>"><?php echo esc_html($this->t('copy')); ?></button></div>
            <p class="mb-small mb-muted"><?php echo esc_html($this->t('health_endpoint_short')); ?>: <code><?php echo esc_html($health_url); ?></code><br /><?php echo esc_html($this->t('products_endpoint_short')); ?>: <code><?php echo esc_html($products_url); ?></code></p>
        </details>
        <?php $this->render_help_box(array('help_connection_1', 'help_connection_2')); ?>
        <?php
    }
    private function render_widget_tab($options)
    {
        $script_src = $this->get_widget_script_src($options);
        $script_example = $script_src ? esc_url_raw($script_src) : '';
        $this->open_form('widget');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('widget_heading')); ?></h2><p><?php echo esc_html($this->t('enable_widget_desc')); ?></p></div><span class="mb-badge <?php echo $options['widget_enabled'] === '1' ? 'mb-success' : 'mb-neutral'; ?>"><?php echo esc_html($options['widget_enabled'] === '1' ? $this->t('gate_enabled') : $this->t('gate_disabled')); ?></span></div>
            <?php if (!$this->is_woocommerce_active()): ?>
                <p class="mb-inline-notice info"><?php echo esc_html($this->t('wordpress_only_widget_note')); ?></p>
            <?php endif; ?>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php echo esc_html($this->t('enable_widget')); ?></th><td><label><input type="checkbox" name="metisbot_ai[widget_enabled]" value="1" <?php checked($options['widget_enabled'], '1'); ?> /> <?php echo esc_html($this->t('enable_widget_desc')); ?></label></td></tr>
                <tr><th scope="row"><label for="metisbot-ai-server-url"><?php echo esc_html($this->t('server_url')); ?></label></th><td><input type="url" class="regular-text code" id="metisbot-ai-server-url" name="metisbot_ai[server_url]" value="<?php echo esc_attr($options['server_url']); ?>" placeholder="https://domain.com" /><p class="description"><?php echo esc_html($this->t('server_url_desc')); ?></p></td></tr>
                <tr><th scope="row"><label for="metisbot-ai-api-key"><?php echo esc_html($this->t('api_key')); ?></label></th><td><input type="text" class="regular-text code" id="metisbot-ai-api-key" name="metisbot_ai[api_key]" value="<?php echo esc_attr($options['api_key']); ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" /></td></tr>
                <tr><th scope="row"><?php echo esc_html($this->t('load_mode')); ?></th><td><select name="metisbot_ai[load_mode]"><option value="global" <?php selected($options['load_mode'], 'global'); ?>><?php echo esc_html($this->t('load_global')); ?></option><option value="shortcode" <?php selected($options['load_mode'], 'shortcode'); ?>><?php echo esc_html($this->t('load_shortcode')); ?></option></select><p class="description"><?php echo esc_html($this->t('shortcode_desc')); ?></p></td></tr>
                <tr><th scope="row"><?php echo esc_html($this->t('compat')); ?></th><td><label><input type="checkbox" name="metisbot_ai[anti_optimization_attrs]" value="1" <?php checked($options['anti_optimization_attrs'], '1'); ?> /> <?php echo esc_html($this->t('compat_desc')); ?></label></td></tr>
                <?php if ($this->is_woocommerce_active()): ?>
                    <tr><th scope="row"><?php echo esc_html($this->t('wc_exclusions')); ?></th><td><label><input type="checkbox" name="metisbot_ai[exclude_checkout]" value="1" <?php checked($options['exclude_checkout'], '1'); ?> /> <?php echo esc_html($this->t('exclude_checkout')); ?></label><br /><label><input type="checkbox" name="metisbot_ai[exclude_cart]" value="1" <?php checked($options['exclude_cart'], '1'); ?> /> <?php echo esc_html($this->t('exclude_cart')); ?></label><br /><label><input type="checkbox" name="metisbot_ai[exclude_my_account]" value="1" <?php checked($options['exclude_my_account'], '1'); ?> /> <?php echo esc_html($this->t('exclude_account')); ?></label></td></tr>
                <?php endif; ?>
                <tr><th scope="row"><label for="metisbot-ai-excluded-paths"><?php echo esc_html($this->t('excluded_paths')); ?></label></th><td><textarea id="metisbot-ai-excluded-paths" name="metisbot_ai[excluded_paths]" rows="5" class="large-text code" placeholder="/checkout/&#10;/private-page/"><?php echo esc_textarea($options['excluded_paths']); ?></textarea><p class="description"><?php echo esc_html($this->t('excluded_paths_desc')); ?></p></td></tr>
            </table>
            <details class="mb-advanced"><summary><?php echo esc_html($this->t('technical_details')); ?></summary><p><?php echo esc_html($this->t('generated_script')); ?></p><textarea class="large-text code" rows="2" readonly><?php echo esc_textarea($script_example); ?></textarea></details>
        </div>
        <?php $this->close_form(); $this->render_help_box(array('help_widget_1', 'help_widget_2')); ?>
        <?php
    }
    private function render_capability_card($options)
    {
        $items = array(
            'wordpress_content' => $this->t('capability_wordpress'),
        );
        if ($this->is_woocommerce_active()) {
            $items['woocommerce_basic'] = $this->t('capability_woo_basic');
            $items['woocommerce_pro'] = $this->t('capability_woo_pro');
            $items['woocommerce_order_tracking'] = $this->t('capability_order_tracking');
        }
        ?>
        <div class="tsai-card">
            <h3><?php echo esc_html($this->t('capabilities_heading')); ?></h3>
            <?php if (!$this->is_woocommerce_active()): ?>
                <p class="mb-inline-notice info"><?php echo esc_html($this->t('woocommerce_optional_note')); ?></p>
            <?php endif; ?>
            <?php if ($this->capability_lease_expired($options)): ?>
                <p><span class="tsai-badge tsai-fail"><?php echo esc_html($this->t('capability_expired')); ?></span></p>
            <?php endif; ?>
            <div class="tsai-steps">
                <?php foreach ($items as $key => $label): $active = $this->capability_enabled($key, $options); ?>
                    <div class="tsai-step"><strong><?php echo esc_html($label); ?></strong><span class="tsai-badge <?php echo $active ? 'tsai-pass' : 'tsai-warn'; ?>"><?php echo esc_html($active ? $this->t('capability_active') : $this->t('capability_inactive')); ?></span></div>
                <?php endforeach; ?>
            </div>
            <?php if ($this->capability_enabled('wordpress_content', $options) || $this->capability_enabled('woocommerce_basic', $options)): ?>
                <form method="post" action="">
                    <?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?>
                    <input type="hidden" name="metisbot_ai_action" value="start_initial_sync" />
                    <input type="hidden" name="metisbot_ai_tab" value="health" />
                    <?php submit_button($this->t('sync_now'), 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_wordpress_tab($options)
    {
        $content_state = $this->get_feature_gate_state('wordpress_content', $options);
        $taxonomy_state = $this->get_feature_gate_state('wordpress_taxonomies', $options);
        $allowed = $content_state['plan'] && $content_state['panel'];
        $taxonomy_allowed = $taxonomy_state['plan'] && $taxonomy_state['panel'];
        $this->open_form('wordpress');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('wordpress_heading')); ?></h2><p><?php echo esc_html($this->t('wordpress_intro')); ?></p></div></div>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php echo esc_html($this->t('enable_wordpress_sync')); ?></th><td><label><input type="checkbox" name="metisbot_ai[wordpress_sync_enabled]" value="1" <?php checked($options['wordpress_sync_enabled'], '1'); ?> <?php disabled(!$allowed); ?> /> <?php echo esc_html($this->t('wordpress_sync_desc')); ?></label><?php if (!$allowed): ?><p class="mb-lock-reason"><?php echo esc_html($content_state['reason']); ?></p><?php endif; ?></td></tr>
                <tr><th scope="row"><?php echo esc_html($this->t('enable_wordpress_taxonomy_sync')); ?></th><td><label><input type="checkbox" name="metisbot_ai[wordpress_taxonomy_sync_enabled]" value="1" <?php checked($options['wordpress_taxonomy_sync_enabled'], '1'); ?> <?php disabled(!$taxonomy_allowed); ?> /> <?php echo esc_html($this->t('wordpress_taxonomy_sync_desc')); ?></label><?php if (!$taxonomy_allowed): ?><p class="mb-lock-reason"><?php echo esc_html($taxonomy_state['reason']); ?></p><?php endif; ?></td></tr>
            </table>
        </div>
        <?php $this->close_form(); ?>
        <div class="mb-card"><div class="mb-feature-list"><?php $this->render_feature_gate('wordpress_content', $options, true); $this->render_feature_gate('wordpress_taxonomies', $options, true); ?></div></div>
        <?php $this->render_help_box(array('help_content_1', 'help_content_2')); ?>
        <?php
    }
    private function render_woocommerce_tab($options)
    {
        if (!$this->is_woocommerce_active()) {
            echo '<div class="mb-card"><p class="mb-inline-notice info">' . esc_html($this->t('woocommerce_not_available')) . '</p></div>';
            return;
        }

        $products_endpoint = rest_url('metisbot/v1/products');
        $single_endpoint = rest_url('metisbot/v1/products/{id}');
        $status_endpoint = rest_url('metisbot/v1/status');
        $health_endpoint = rest_url('metisbot/v1/health');
        $dotnet_key = 'metisbot:' . $options['integration_token'];
        $product_state = $this->get_feature_gate_state('woocommerce_products', $options);
        $woo_allowed = $product_state['plan'] && $product_state['panel'] && $this->is_woocommerce_active();
        $this->open_form('woocommerce');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('woo_heading')); ?></h2><p><?php echo esc_html($this->t('woocommerce_intro')); ?></p></div></div>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php echo esc_html($this->t('enable_product_endpoint')); ?></th><td><label><input type="checkbox" name="metisbot_ai[woo_endpoint_enabled]" value="1" <?php checked($options['woo_endpoint_enabled'], '1'); ?> <?php disabled(!$woo_allowed); ?> /> <?php echo esc_html($this->t('endpoint_desc')); ?></label><?php if (!$woo_allowed): ?><p class="mb-lock-reason"><?php echo esc_html($product_state['reason']); ?></p><?php endif; ?></td></tr>
                <tr><th scope="row"><?php echo esc_html($this->t('product_visibility')); ?></th><td><label><input type="checkbox" name="metisbot_ai[woo_include_unpublished]" value="1" <?php checked($options['woo_include_unpublished'], '1'); ?> <?php disabled(!$woo_allowed); ?> /> <?php echo esc_html($this->t('include_unpublished')); ?></label><p class="description"><?php echo esc_html($this->t('include_unpublished_desc')); ?></p></td></tr>
            </table>
            <details class="mb-advanced">
                <summary><?php echo esc_html($this->t('advanced_settings')); ?></summary>
                <p class="mb-inline-notice warning"><?php echo esc_html($this->t('security_warning')); ?></p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><?php echo esc_html($this->t('integration_token')); ?></th><td><input id="metisbot-token" type="text" class="large-text code" value="<?php echo esc_attr($options['integration_token']); ?>" readonly /><p><label><input data-metisbot-confirm="<?php echo esc_attr($this->t('regenerate_confirm')); ?>" type="checkbox" name="metisbot_ai[regenerate_token]" value="1" /> <?php echo esc_html($this->t('regenerate_token')); ?></label></p></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('dotnet_key')); ?></th><td><input type="text" class="large-text code" value="<?php echo esc_attr($dotnet_key); ?>" readonly /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('products_endpoint')); ?></th><td><input type="text" class="large-text code" value="<?php echo esc_url($products_endpoint); ?>" readonly /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('single_product_endpoint')); ?></th><td><input type="text" class="large-text code" value="<?php echo esc_url($single_endpoint); ?>" readonly /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('status_endpoint')); ?></th><td><input type="text" class="large-text code" value="<?php echo esc_url($status_endpoint); ?>" readonly /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('health_endpoint')); ?></th><td><input type="text" class="large-text code" value="<?php echo esc_url($health_endpoint); ?>" readonly /></td></tr>
                </table>
            </details>
        </div>
        <?php $this->close_form(); ?>
        <div class="mb-card"><div class="mb-feature-list"><?php foreach (array('woocommerce_products','price_changed','stock_changed','product_url_changed','variation_changed','related_changed') as $feature) $this->render_feature_gate($feature, $options, true); ?></div></div>
        <?php $this->render_help_box(array('help_content_1', 'help_content_2')); ?>
        <?php
    }
    private function get_webhook_event_subscriptions($options = null)
    {
        $options = $options ? $options : $this->get_options();
        return array(
            'product_created' => isset($options['webhook_event_product_created']) && $options['webhook_event_product_created'] === '1',
            'product_updated' => isset($options['webhook_event_product_updated']) && $options['webhook_event_product_updated'] === '1',
            'product_deleted' => isset($options['webhook_event_product_deleted']) && $options['webhook_event_product_deleted'] === '1',
            'price_changed' => isset($options['webhook_event_price_changed']) && $options['webhook_event_price_changed'] === '1',
            'stock_changed' => isset($options['webhook_event_stock_changed']) && $options['webhook_event_stock_changed'] === '1',
            'product_url_changed' => isset($options['webhook_event_product_url_changed']) && $options['webhook_event_product_url_changed'] === '1',
            'variation_changed' => isset($options['webhook_event_variation_changed']) && $options['webhook_event_variation_changed'] === '1',
            'taxonomy_changed' => isset($options['webhook_event_taxonomy_changed']) && $options['webhook_event_taxonomy_changed'] === '1',
            'related_changed' => isset($options['webhook_event_related_changed']) && $options['webhook_event_related_changed'] === '1',
        );
    }

    private function is_webhook_subscription_enabled($key)
    {
        $options = $this->get_options();
        if (!$this->effective_woocommerce_enabled($options)) {
            return false;
        }

        $subscriptions = $this->get_webhook_event_subscriptions($options);
        if (empty($subscriptions[$key])) {
            return false;
        }

        $policy_map = array(
            'product_created' => 'product_created_enabled',
            'product_updated' => 'product_updated_enabled',
            'product_deleted' => 'product_deleted_enabled',
            'price_changed' => 'price_changed_enabled',
            'stock_changed' => 'stock_changed_enabled',
            'product_url_changed' => 'product_url_changed_enabled',
            'variation_changed' => 'variation_changed_enabled',
            'taxonomy_changed' => 'taxonomy_changed_enabled',
            'related_changed' => 'related_changed_enabled',
        );

        return isset($policy_map[$key]) && $this->remote_policy_enabled($policy_map[$key], $options);
    }

    private function render_webhooks_tab($options)
    {
        $logs = get_option(self::LOG_OPTION, array());
        if (!is_array($logs)) $logs = array();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $has_push_capability = !empty($policy['master_enabled']) && ($this->capability_enabled('wordpress_content', $options) || $this->capability_enabled('woocommerce_basic', $options));
        $woo_active = $this->is_woocommerce_active();
        $woo_allowed = $woo_active && $this->capability_enabled('woocommerce_basic', $options) && $this->remote_policy_enabled('woocommerce_products_enabled', $options);
        $woo_pro_allowed = $this->capability_enabled('woocommerce_pro', $options) && $woo_allowed;
        $queue_status = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status() : array();
        $queued_items = isset($queue_status['queuedItems']) && is_array($queue_status['queuedItems']) ? $queue_status['queuedItems'] : array();
        $unsynced_items = isset($queue_status['unsyncedItems']) && is_array($queue_status['unsyncedItems']) ? $queue_status['unsyncedItems'] : array();
        $by_status = isset($queue_status['byStatus']) && is_array($queue_status['byStatus']) ? $queue_status['byStatus'] : array();
        $this->open_form('webhooks');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('webhooks_heading')); ?></h2><p><?php echo esc_html($this->t('sync_explanation')); ?></p></div></div>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php echo esc_html($this->t('enable_webhooks')); ?></th><td><label><input type="checkbox" name="metisbot_ai[webhook_enabled]" value="1" <?php checked($options['webhook_enabled'], '1'); ?> <?php disabled(!$has_push_capability); ?> /> <?php echo esc_html($this->t('enable_webhooks_desc')); ?></label></td></tr>
                <?php if ($woo_active): ?>
                <tr><th scope="row"><?php echo esc_html($this->t('webhook_events_to_send')); ?></th><td><div class="mb-feature-list">
                    <?php
                    $event_options = array(
                        array('webhook_event_product_created','event_product_created','product_created_enabled',false),
                        array('webhook_event_product_updated','event_product_updated','product_updated_enabled',false),
                        array('webhook_event_product_deleted','event_product_deleted','product_deleted_enabled',false),
                        array('webhook_event_price_changed','event_price_changed','price_changed_enabled',false),
                        array('webhook_event_stock_changed','event_stock_changed','stock_changed_enabled',false),
                        array('webhook_event_product_url_changed','event_product_url_changed','product_url_changed_enabled',false),
                        array('webhook_event_variation_changed','event_variation_changed','variation_changed_enabled',true),
                        array('webhook_event_taxonomy_changed','event_taxonomy_changed','taxonomy_changed_enabled',false),
                        array('webhook_event_related_changed','event_related_changed','related_changed_enabled',true),
                    );
                    foreach ($event_options as $event_option):
                        $allowed = ($event_option[3] ? $woo_pro_allowed : $woo_allowed) && $this->remote_policy_enabled($event_option[2], $options); ?>
                        <label class="mb-feature"><span class="mb-feature-title"><input type="checkbox" name="metisbot_ai[<?php echo esc_attr($event_option[0]); ?>]" value="1" <?php checked($options[$event_option[0]], '1'); ?> <?php disabled(!$allowed); ?> /> <?php echo esc_html($this->t($event_option[1])); ?></span><span class="mb-badge <?php echo $allowed ? 'mb-success' : 'mb-warning'; ?>"><?php echo esc_html($allowed ? $this->t('gate_allowed') : $this->t('gate_blocked')); ?></span></label>
                    <?php endforeach; ?>
                </div></td></tr>
                <?php else: ?>
                    <tr><th scope="row"><?php echo esc_html($this->t('wordpress_sync_delivery')); ?></th><td><p class="mb-inline-notice info"><?php echo esc_html($this->t('wordpress_only_sync_note')); ?></p></td></tr>
                <?php endif; ?>
            </table>
            <details class="mb-advanced">
                <summary><?php echo esc_html($this->t('advanced_settings')); ?></summary>
                <p><?php echo esc_html($this->t('advanced_settings_desc')); ?></p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="metisbot-ai-webhook-url"><?php echo esc_html($this->t('webhook_url')); ?></label></th><td><input type="url" class="large-text code" id="metisbot-ai-webhook-url" name="metisbot_ai[webhook_url]" value="<?php echo esc_attr($options['webhook_url']); ?>" /><p class="description"><?php echo esc_html($this->t('webhook_desc')); ?></p></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('local_logs')); ?></th><td><label><input type="checkbox" name="metisbot_ai[local_logging_enabled]" value="1" <?php checked($options['local_logging_enabled'], '1'); ?> /> <?php echo esc_html($this->t('local_logs_desc')); ?></label></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('remote_logs')); ?></th><td><label><input type="checkbox" name="metisbot_ai[remote_logging_enabled]" value="1" <?php checked($options['remote_logging_enabled'], '1'); ?> /> <?php echo esc_html($this->t('remote_logs_desc')); ?></label></td></tr>
                    <tr><th scope="row"><label for="metisbot-ai-remote-log-url"><?php echo esc_html($this->t('remote_log_url')); ?></label></th><td><input type="url" class="large-text code" id="metisbot-ai-remote-log-url" name="metisbot_ai[remote_log_url]" value="<?php echo esc_attr($options['remote_log_url']); ?>" /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('log_level')); ?></th><td><select name="metisbot_ai[log_level]"><option value="error" <?php selected($options['log_level'], 'error'); ?>><?php echo esc_html($this->t('log_error')); ?></option><option value="info" <?php selected($options['log_level'], 'info'); ?>><?php echo esc_html($this->t('log_info')); ?></option><option value="debug" <?php selected($options['log_level'], 'debug'); ?>><?php echo esc_html($this->t('log_debug')); ?></option></select></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('queue_status')); ?></th><td><label><input type="checkbox" name="metisbot_ai[queue_enabled]" value="1" <?php checked($options['queue_enabled'], '1'); ?> /> <?php echo esc_html($this->t('queue_enabled')); ?></label><p class="description"><?php echo esc_html($this->t('queue_desc')); ?></p></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('dedicated_worker')); ?></th><td><label><input type="checkbox" name="metisbot_ai[self_runner_enabled]" value="1" <?php checked($options['self_runner_enabled'], '1'); ?> /> <?php echo esc_html($this->t('self_runner_enabled_label')); ?></label><p class="description"><?php echo esc_html($this->t('self_runner_desc')); ?></p></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('debounce_seconds')); ?></th><td><input type="number" min="0" max="300" name="metisbot_ai[webhook_debounce_seconds]" value="<?php echo esc_attr($options['webhook_debounce_seconds']); ?>" /><p class="description"><?php echo esc_html($this->t('debounce_desc')); ?></p></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('log_retention_days')); ?></th><td><input type="number" min="1" max="365" name="metisbot_ai[webhook_log_retention_days]" value="<?php echo esc_attr($options['webhook_log_retention_days']); ?>" /> <?php echo esc_html($this->t('days')); ?></td></tr>
                </table>
            </details>
        </div>
        <?php $this->close_form(); ?>

        <div class="mb-card">
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('queue_summary')); ?></h3><p><?php echo esc_html($this->t('sync_filter_help')); ?></p></div></div>
            <div class="mb-status-summary">
                <?php foreach (array('pending','processing','failed','sent') as $status): ?><span class="mb-badge <?php echo esc_attr($this->status_badge_class($status)); ?>"><?php echo esc_html($this->friendly_status($status) . ': ' . number_format_i18n(isset($by_status[$status]) ? $by_status[$status] : 0)); ?></span><?php endforeach; ?>
            </div>
            <h3><?php echo esc_html($this->t('queued_items')); ?></h3>
            <?php $this->render_sync_items_table($queued_items, false); ?>
            <h3 style="margin-top:22px"><?php echo esc_html($this->t('unsynced_items')); ?></h3>
            <?php $this->render_sync_items_table($unsynced_items, true); ?>
        </div>

        <div class="mb-card">
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('recent_logs')); ?></h3><p><?php echo esc_html($this->t('local_logs_desc')); ?></p></div><div class="mb-actions">
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="send_test_log" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><?php submit_button($this->t('send_test_log'), 'secondary', 'submit', false); ?></form>
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="clear_logs" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><?php submit_button($this->t('clear_logs'), 'delete', 'submit', false); ?></form>
            </div></div>
            <?php if (empty($logs)): ?><div class="mb-empty"><?php echo esc_html($this->t('no_logs')); ?></div><?php else: ?>
                <div class="mb-table-wrap"><table class="widefat striped"><thead><tr><th><?php echo esc_html($this->t('time_gmt')); ?></th><th><?php echo esc_html($this->t('level')); ?></th><th><?php echo esc_html($this->t('message')); ?></th><th><?php echo esc_html($this->t('context')); ?></th></tr></thead><tbody>
                <?php foreach (array_slice(array_reverse($logs), 0, 30) as $entry): ?><tr><td><?php echo esc_html($this->format_admin_time(isset($entry['time_gmt']) ? $entry['time_gmt'] : '')); ?></td><td><?php echo esc_html(isset($entry['level']) ? strtoupper($entry['level']) : ''); ?></td><td><?php echo esc_html($this->humanize_log_message(isset($entry['message']) ? $entry['message'] : '')); ?></td><td><details><summary><?php echo esc_html($this->t('logs_context_hidden')); ?></summary><code><?php echo esc_html(wp_json_encode(isset($entry['context']) ? $entry['context'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></code></details></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div>
        <?php $this->render_help_box(array('help_sync_1', 'help_sync_2')); ?>
        <?php
    }
    private function render_sync_items_table($items, $sync_state = false)
    {
        if (empty($items)) {
            echo '<div class="mb-empty">' . esc_html($this->t($sync_state ? 'no_unsynced_items' : 'no_queue_items')) . '</div>';
            return;
        }
        ?>
        <div class="mb-table-wrap"><table class="widefat striped">
            <thead><tr><th><?php echo esc_html($this->t('item_title')); ?></th><th><?php echo esc_html($this->t('event_label')); ?></th><th><?php echo esc_html($this->t('status')); ?></th><th><?php echo esc_html($this->t('updated_gmt_label')); ?></th><th><?php echo esc_html($this->t('error_label')); ?></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($items, 0, 50) as $item):
                $display = $this->get_sync_object_display($item);
                $event = isset($item['last_event_name']) ? $item['last_event_name'] : (isset($item['event_name']) ? $item['event_name'] : '');
                $status = isset($item['status']) ? $item['status'] : '';
                $updated = isset($item['updated_at_gmt']) ? $item['updated_at_gmt'] : '';
                $error = isset($item['last_error']) ? (string) $item['last_error'] : '';
                if ($error === 'Never queued for synchronization.') $error = $this->t('human_status_not_queued');
                ?>
                <tr>
                    <td><div class="mb-object"><?php if ($display['url'] !== ''): ?><a href="<?php echo esc_url($display['url']); ?>"><strong><?php echo esc_html($display['title']); ?></strong></a><?php else: ?><strong><?php echo esc_html($display['title']); ?></strong><?php endif; ?><code><?php echo esc_html($display['technical']); ?></code></div></td>
                    <td><?php echo esc_html($this->friendly_event($event)); ?></td>
                    <td><span class="mb-badge <?php echo esc_attr($this->status_badge_class($status)); ?>"><?php echo esc_html($this->friendly_status($status)); ?></span></td>
                    <td><?php echo esc_html($this->format_admin_time($updated)); ?></td>
                    <td><?php echo esc_html($error !== '' ? $error : '—'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php
    }
    private function render_health_tab($options)
    {
        $result = get_transient(self::HEALTH_TRANSIENT_PREFIX . get_current_user_id());
        $queue = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status(10, true) : array();
        $initial_sync = get_option('metisbot_ai_initial_sync_state', array());
        $sync_running = is_array($initial_sync) && (!empty($initial_sync['content_done']) === false || !empty($initial_sync['product_done']) === false || !empty($initial_sync['taxonomy_done']) === false) && !empty($initial_sync);
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('health_heading')); ?></h2><p><?php echo esc_html($this->t('diagnostic_desc')); ?></p></div><div class="mb-actions">
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="run_health_check" /><input type="hidden" name="metisbot_ai_tab" value="health" /><?php submit_button($this->t('run_health'), 'primary', 'submit', false); ?></form>
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="download_diagnostic" /><input type="hidden" name="metisbot_ai_tab" value="health" /><?php submit_button($this->t('download_diagnostic'), 'secondary', 'submit', false); ?></form>
            </div></div>
            <div class="mb-grid">
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('last_health_report')); ?></div><div class="mb-stat-meta"><?php echo esc_html(!empty($options['last_health_report_gmt']) ? $this->format_admin_time($options['last_health_report_gmt']) : $this->t('last_health_unknown')); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('initial_sync_state')); ?></div><div><span class="mb-badge <?php echo $sync_running ? 'mb-warning' : 'mb-success'; ?>"><?php echo esc_html($sync_running ? $this->t('initial_sync_running') : $this->t('initial_sync_idle')); ?></span></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('webhook_queue_title')); ?></div><div class="mb-stat-value"><?php echo esc_html(number_format_i18n(isset($queue['due']) ? $queue['due'] : 0)); ?></div></div>
            </div>
        </div>
        <?php $this->render_capability_card($options); ?>
        <div class="mb-card">
            <h3><?php echo esc_html($this->t('diagnostics_summary')); ?></h3>
            <?php if (empty($result) || !is_array($result)): ?><div class="mb-empty"><?php echo esc_html($this->t('not_run')); ?></div><?php else: ?>
                <div class="mb-table-wrap"><table class="widefat striped"><thead><tr><th><?php echo esc_html($this->t('check')); ?></th><th><?php echo esc_html($this->t('status')); ?></th><th><?php echo esc_html($this->t('message')); ?></th></tr></thead><tbody>
                <?php foreach ($result['checks'] as $check): $status = isset($check['status']) ? $check['status'] : 'warn'; ?><tr><td><?php echo esc_html($check['label']); ?></td><td><span class="mb-badge <?php echo esc_attr($status === 'pass' ? 'mb-success' : ($status === 'fail' ? 'mb-danger' : 'mb-warning')); ?>"><?php echo esc_html($this->t($status)); ?></span></td><td><?php echo esc_html($this->humanize_health_message($check['message'])); ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
                <details class="mb-advanced"><summary><?php echo esc_html($this->t('technical_details')); ?></summary><pre class="code-block"><?php echo esc_html(wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre></details>
            <?php endif; ?>
        </div>
        <details class="mb-card mb-advanced"><summary><?php echo esc_html($this->t('technical_details')); ?></summary><pre class="code-block"><?php echo esc_html(wp_json_encode(array('subscription' => $options['last_platform_status'], 'capabilities' => $options['capabilities'], 'policy' => $options['remote_policy'], 'initialSync' => $initial_sync, 'queue' => $queue), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre></details>
        <?php $this->render_help_box(array('help_diagnostics_1', 'help_diagnostics_2')); ?>
        <?php
    }
    private function render_cron_tab($options)
    {
        $site_url = home_url('/');
        $wp_path = defined('ABSPATH') ? rtrim(ABSPATH, '/') : '/home/USER/public_html';
        ?>
        <h2><?php echo esc_html($this->t('cron_heading')); ?></h2>
        <p><?php echo esc_html($this->t('cron_intro')); ?></p>
        <div class="tsai-card">
            <h3><?php echo esc_html($this->t('cron_cpanel_php')); ?></h3>
            <p class="description"><?php echo esc_html($this->t('cron_path_note')); ?></p>
            <pre class="code-block">*/5 * * * * /usr/local/bin/php -q <?php echo esc_html($wp_path); ?>/wp-cron.php >/dev/null 2>&1</pre>
            <pre class="code-block">*/5 * * * * php -q <?php echo esc_html($wp_path); ?>/wp-cron.php >/dev/null 2>&1</pre>
        </div>
        <div class="tsai-card">
            <h3><?php echo esc_html($this->t('cron_php_only_runner')); ?></h3>
            <p class="description"><?php echo esc_html($this->t('cron_php_only_runner_desc')); ?></p>
            <pre class="code-block"><?php echo esc_html(plugin_dir_path(__FILE__) . 'cron-runner.php'); ?></pre>
        </div>
        <div class="tsai-card">
            <h3><?php echo esc_html($this->t('cron_cpanel_url')); ?></h3>
            <pre class="code-block">*/5 * * * * wget -q -O - "<?php echo esc_url($site_url); ?>wp-cron.php?doing_wp_cron" >/dev/null 2>&1</pre>
            <pre class="code-block">*/5 * * * * curl -fsS "<?php echo esc_url($site_url); ?>wp-cron.php?doing_wp_cron" >/dev/null 2>&1</pre>
        </div>
        <div class="tsai-card">
            <h3><?php echo esc_html($this->t('cron_vps')); ?></h3>
            <pre class="code-block">*/5 * * * * cd <?php echo esc_html($wp_path); ?> && /usr/bin/php wp-cron.php >/dev/null 2>&1</pre>
            <pre class="code-block">*/5 * * * * cd <?php echo esc_html($wp_path); ?> && wp cron event run --due-now >/dev/null 2>&1</pre>
        </div>
        <p><strong><?php echo esc_html($this->t('cron_note')); ?></strong></p>
        <?php
    }

    private function render_language_tab($options)
    {
        $this->open_form('language');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('language_heading')); ?></h2><p><?php echo esc_html($this->t('language_help')); ?></p></div></div>
            <table class="form-table" role="presentation"><tr><th scope="row"><?php echo esc_html($this->t('ui_language')); ?></th><td><select name="metisbot_ai[ui_language]"><option value="auto" <?php selected($options['ui_language'], 'auto'); ?>><?php echo esc_html($this->t('lang_auto')); ?></option><option value="en" <?php selected($options['ui_language'], 'en'); ?>><?php echo esc_html($this->t('lang_en')); ?></option><option value="fa" <?php selected($options['ui_language'], 'fa'); ?>><?php echo esc_html($this->t('lang_fa')); ?></option><option value="fr" <?php selected($options['ui_language'], 'fr'); ?>><?php echo esc_html($this->t('lang_fr')); ?></option></select></td></tr></table>
        </div>
        <?php $this->close_form(); ?>
        <?php
    }
    private function get_widget_script_src($options = null)
    {
        $options = $options ? $options : $this->get_options();

        if (empty($options['server_url']) || empty($options['api_key'])) {
            return '';
        }

        return add_query_arg(
            'apiKey',
            $options['api_key'],
            trailingslashit($options['server_url']) . 'Widget/download/LoaderV3.js'
        );
    }

    public function enqueue_widget()
    {
        if (!$this->should_load_widget_globally()) {
            return;
        }

        $options = $this->get_options();
        $src = $this->get_widget_script_src($options);
        if (!$src) {
            return;
        }

        wp_register_script(self::HANDLE, $src, array(), self::VERSION, true);
        wp_enqueue_script(self::HANDLE);
    }

    public function filter_widget_script_tag($tag, $handle, $src)
    {
        if ($handle !== self::HANDLE) {
            return $tag;
        }

        $options = $this->get_options();
        $attrs = array(
            'id'    => self::HANDLE . '-js',
            'src'   => $src,
            'async' => true,
            'defer' => true,
        );

        if ($options['anti_optimization_attrs'] === '1') {
            $attrs['data-cfasync'] = 'false';
            $attrs['data-no-optimize'] = '1';
            $attrs['data-no-defer'] = '1';
            $attrs['data-no-minify'] = '1';
            $attrs['data-litespeed-no-optimize'] = '1';
        }

        $attribute_string = '';
        foreach ($attrs as $name => $value) {
            if ('src' === $name || 'id' === $name) {
                continue;
            }
            if (true === $value) {
                $attribute_string .= ' ' . esc_attr($name);
                continue;
            }
            if (false === $value || null === $value || '' === $value) {
                continue;
            }
            $attribute_string .= ' ' . esc_attr($name) . '="' . esc_attr($value) . '"';
        }

        return str_replace(' src=', $attribute_string . ' src=', $tag);
    }

    private function should_load_widget_globally()
    {
        $options = $this->get_options();

        if ($options['widget_enabled'] !== '1') {
            return false;
        }

        if ($options['load_mode'] !== 'global') {
            return false;
        }

        return $this->should_load_widget_on_current_request($options);
    }

    private function should_load_widget_on_current_request($options)
    {
        if (is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed()) {
            return false;
        }

        if (empty($options['server_url']) || empty($options['api_key'])) {
            return false;
        }

        if ($options['exclude_checkout'] === '1' && function_exists('is_checkout') && is_checkout()) {
            return false;
        }

        if ($options['exclude_cart'] === '1' && function_exists('is_cart') && is_cart()) {
            return false;
        }

        if ($options['exclude_my_account'] === '1' && function_exists('is_account_page') && is_account_page()) {
            return false;
        }

        $excluded_paths = $this->parse_excluded_paths($options['excluded_paths']);
        if (!empty($excluded_paths)) {
            $current_path = isset($_SERVER['REQUEST_URI']) ? wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
            $current_path = '/' . ltrim((string) $current_path, '/');
            foreach ($excluded_paths as $path) {
                if ($path !== '/' && strpos($current_path, $path) === 0) {
                    return false;
                }
            }
        }

        return true;
    }

    private function parse_excluded_paths($raw)
    {
        $raw = (string) $raw;
        if ($raw === '') {
            return array();
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $paths = array();

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $line = '/' . trim($line, '/');
            $paths[] = $line . '/';
            $paths[] = rtrim($line, '/');
        }

        return array_unique(array_filter($paths));
    }

    public function shortcode_widget()
    {
        $options = $this->get_options();

        if ($options['widget_enabled'] !== '1') {
            return '';
        }

        if (!$this->should_load_widget_on_current_request($options)) {
            return '';
        }

        if (wp_script_is(self::HANDLE, 'enqueued') || wp_script_is(self::HANDLE, 'done')) {
            return '';
        }

        $src = $this->get_widget_script_src($options);
        if (!$src) {
            return '';
        }

        if (!wp_script_is(self::HANDLE, 'registered')) {
            wp_register_script(self::HANDLE, $src, array(), self::VERSION, true);
        }
        wp_enqueue_script(self::HANDLE);

        return '';
    }

    public function register_rest_routes()
    {
        foreach (array('metisbot/v1') as $namespace) {
            register_rest_route($namespace, '/status', array('methods' => 'GET', 'callback' => array($this, 'rest_status'), 'permission_callback' => array($this, 'rest_token_permission_check')));
            register_rest_route($namespace, '/health', array('methods' => 'GET', 'callback' => array($this, 'rest_health'), 'permission_callback' => array($this, 'rest_token_permission_check')));
            register_rest_route($namespace, '/diagnostic', array('methods' => 'GET', 'callback' => array($this, 'rest_diagnostic'), 'permission_callback' => array($this, 'rest_token_permission_check')));
            register_rest_route($namespace, '/products', array(
                'methods' => 'GET',
                'callback' => array($this, 'rest_products'),
                'permission_callback' => array($this, 'rest_product_permission_check'),
                'args' => array(
                    'page' => array('default' => 1, 'sanitize_callback' => 'absint'),
                    'per_page' => array('default' => 50, 'sanitize_callback' => 'absint'),
                    'modified_after' => array('sanitize_callback' => 'sanitize_text_field'),
                    'modified_before' => array('sanitize_callback' => 'sanitize_text_field'),
                    'status' => array('sanitize_callback' => 'sanitize_text_field'),
                    'include_variations' => array('default' => '0', 'sanitize_callback' => 'sanitize_text_field'),
                    'orderby' => array('default' => 'ID', 'sanitize_callback' => 'sanitize_key'),
                    'order' => array('default' => 'ASC', 'sanitize_callback' => 'sanitize_key'),
                ),
            ));
            register_rest_route($namespace, '/products/(?P<id>\d+)', array('methods' => 'GET', 'callback' => array($this, 'rest_product'), 'permission_callback' => array($this, 'rest_product_permission_check')));
            register_rest_route($namespace, '/orders/(?P<id>\d+)', array(
                'methods' => 'GET',
                'callback' => array($this, 'rest_order'),
                'permission_callback' => array($this, 'rest_order_permission_check'),
                'args' => array(
                    'customer' => array('required' => true, 'sanitize_callback' => 'sanitize_text_field'),
                ),
            ));
            register_rest_route($namespace, '/worker/run', array('methods' => 'POST', 'callback' => array($this, 'rest_webhook_worker'), 'permission_callback' => array($this, 'rest_token_permission_check')));
            register_rest_route($namespace, '/webhooks/status', array('methods' => 'GET', 'callback' => array($this, 'rest_webhook_queue_status'), 'permission_callback' => array($this, 'rest_token_permission_check')));
        }
    }

    public function rest_token_permission_check($request)
    {
        $options = $this->get_options();
        $expected = (string) $options['integration_token'];

        if ($expected === '') {
            return new WP_Error('metisbot_ai_no_token', 'Integration token is not configured.', array('status' => 403));
        }

        $provided = $request->get_header('x-metisbot-key');

        if (!$provided) {
            $authorization = $request->get_header('authorization');
            if ($authorization && stripos($authorization, 'bearer ') === 0) {
                $provided = trim(substr($authorization, 7));
            }
        }

        $provided = is_string($provided) ? trim($provided) : '';

        if ($provided === '' || !hash_equals($expected, $provided)) {
            $this->log('error', 'REST authentication failed.', array('route' => $request->get_route(), 'ip' => $this->get_client_ip()), false);
            return new WP_Error('metisbot_ai_forbidden', 'Invalid MetisBot integration token.', array('status' => 401));
        }

        return true;
    }

    public function rest_product_permission_check($request)
    {
        $token_check = $this->rest_token_permission_check($request);
        if ($token_check !== true) {
            return $token_check;
        }

        $options = $this->get_options();
        if (!$this->capability_enabled('woocommerce_basic', $options)) {
            return new WP_Error('metisbot_ai_plan_locked', 'WooCommerce synchronization is not included in the current MetisBot plan.', array('status' => 403));
        }

        if (!$this->remote_policy_enabled('woocommerce_products_enabled', $options)) {
            return new WP_Error('metisbot_ai_panel_disabled', 'WooCommerce synchronization is disabled in the MetisBot panel.', array('status' => 403));
        }

        if ($options['woo_endpoint_enabled'] !== '1') {
            return new WP_Error('metisbot_ai_disabled', 'MetisBot product endpoint is disabled in WordPress.', array('status' => 403));
        }

        if (!$this->is_woocommerce_active()) {
            return new WP_Error('metisbot_ai_no_woocommerce', 'WooCommerce is not active.', array('status' => 503));
        }

        return true;
    }

    public function rest_order_permission_check($request)
    {
        $product_check = $this->rest_product_permission_check($request);
        if ($product_check !== true) {
            return $product_check;
        }
        if (!$this->capability_enabled('woocommerce_order_tracking')) {
            return new WP_Error('metisbot_ai_order_plan_locked', 'WooCommerce order tracking is not included in the current MetisBot plan.', array('status' => 403));
        }
        return true;
    }

    public function rest_webhook_queue_status($request)
    {
        if (!class_exists('MetisBot_AI_Webhook_Store')) {
            return new WP_Error('metisbot_ai_worker_unavailable', 'MetisBot webhook worker store is not available.', array('status' => 503));
        }

        $response = rest_ensure_response(array(
            'ok' => true,
            'webhooks' => MetisBot_AI_Webhook_Store::get_status(),
        ));
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function rest_webhook_worker($request)
    {
        if (!class_exists('MetisBot_AI_Webhook_Store')) {
            return new WP_Error('metisbot_ai_worker_unavailable', 'MetisBot webhook worker store is not available.', array('status' => 503));
        }

        $source = sanitize_key((string) $request->get_param('source'));
        if ($source === '') {
            $source = 'rest-worker';
        }

        $result = MetisBot_AI_Webhook_Store::run_worker($source);
        $response = rest_ensure_response($result);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function rest_status($request)
    {
        $options = $this->get_options();
        return rest_ensure_response(array(
            'ok' => true,
            'plugin' => 'metisbot-ai-connector',
            'version' => self::VERSION,
            'site_url' => home_url('/'),
            'woocommerce_active' => $this->is_woocommerce_active(),
            'widget_enabled' => $options['widget_enabled'] === '1',
            'wordpress_sync_enabled' => $options['wordpress_sync_enabled'] === '1',
            'wordpress_taxonomy_sync_enabled' => $options['wordpress_taxonomy_sync_enabled'] === '1',
            'product_endpoint_enabled' => $options['woo_endpoint_enabled'] === '1',
            'webhook_enabled' => $options['webhook_enabled'] === '1',
            'remote_logging_enabled' => $options['remote_logging_enabled'] === '1',
            'server_url' => $options['server_url'],
            'currency' => $this->is_woocommerce_active() ? get_woocommerce_currency() : null,
            'health_report_enabled' => $this->get_remote_health_url($options) !== '',
            'last_health_report_gmt' => isset($options['last_health_report_gmt']) ? $options['last_health_report_gmt'] : '',
            'next_health_report_gmt' => $this->get_next_health_report_gmt(),
            'platform_subscription_status' => isset($options['last_platform_status']) ? $options['last_platform_status'] : array(),
            'capabilities' => isset($options['capabilities']) ? $options['capabilities'] : array(),
            'connector_policy' => isset($options['remote_policy']) ? $options['remote_policy'] : array(),
            'effective_sync' => array('wordpressContent' => $this->effective_wordpress_content_enabled($options), 'wordpressTaxonomies' => $this->effective_wordpress_taxonomy_enabled($options), 'woocommerce' => $this->effective_woocommerce_enabled($options)),
            'initial_sync' => get_option('metisbot_ai_initial_sync_state', array()),
            'webhook_queue' => class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status() : array(),
            'webhook_event_subscriptions' => $this->get_webhook_event_subscriptions($options),
            'compatibility_risks' => $this->detect_compatibility_risks(),
            'time_gmt' => gmdate('c'),
        ));
    }

    public function rest_health($request)
    {
        $deep = $request->get_param('deep') === '1' || $request->get_param('deep') === 'true';
        return rest_ensure_response($this->run_health_check($deep));
    }

    public function rest_diagnostic($request)
    {
        return rest_ensure_response($this->build_diagnostic_report(false));
    }

    public function rest_products($request)
    {
        $page = max(1, absint($request->get_param('page')));
        $per_page = absint($request->get_param('per_page'));
        if ($per_page < 1) {
            $per_page = 50;
        }
        if ($per_page > 100) {
            $per_page = 100;
        }

        $options = $this->get_options();
        $statuses = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
        $requested_status = sanitize_text_field((string) $request->get_param('status'));
        if ($requested_status !== '') {
            $requested = array_filter(array_map('sanitize_key', array_map('trim', explode(',', $requested_status))));
            $allowed = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
            $statuses = array_values(array_intersect($requested, $allowed));
            if (empty($statuses)) {
                $statuses = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
            }
        }

        $post_types = array('product');
        $include_variations = in_array(strtolower((string) $request->get_param('include_variations')), array('1', 'true', 'yes'), true);
        if ($include_variations && $this->capability_enabled('woocommerce_pro', $options)) {
            $post_types[] = 'product_variation';
        }

        $date_query = array();
        $modified_after = $this->normalize_gmt_datetime($request->get_param('modified_after'));
        $modified_before = $this->normalize_gmt_datetime($request->get_param('modified_before'));
        if ($modified_after) {
            $date_query[] = array('column' => 'post_modified_gmt', 'after' => $modified_after, 'inclusive' => false);
        }
        if ($modified_before) {
            $date_query[] = array('column' => 'post_modified_gmt', 'before' => $modified_before, 'inclusive' => true);
        }

        $orderby = sanitize_key((string) $request->get_param('orderby'));
        $orderby = in_array($orderby, array('ID', 'id', 'modified', 'date', 'title'), true) ? $orderby : 'ID';
        if ($orderby === 'id') {
            $orderby = 'ID';
        }
        $order = strtoupper(sanitize_key((string) $request->get_param('order')));
        $order = in_array($order, array('ASC', 'DESC'), true) ? $order : 'ASC';

        try {
            $query = new WP_Query(array(
                'post_type'              => $post_types,
                'post_status'            => $statuses,
                'posts_per_page'         => $per_page,
                'paged'                  => $page,
                'fields'                 => 'ids',
                'orderby'                => $orderby,
                'order'                  => $order,
                'date_query'             => $date_query,
                'no_found_rows'          => false,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ));

            $items = array();
            $skipped = 0;
            foreach ($query->posts as $product_id) {
                try {
                    $product = wc_get_product($product_id);
                    if ($product) {
                        $mapped = $this->map_product_for_ai($product);
                        if (is_array($mapped)) {
                            $items[] = $mapped;
                        }
                    }
                } catch (Throwable $e) {
                    $skipped++;
                    $this->log('error', 'Product mapping failed.', array('product_id' => $product_id, 'error' => $e->getMessage()));
                }
            }

            $response = rest_ensure_response($items);
            $response->header('X-WP-Total', (int) $query->found_posts);
            $response->header('X-WP-TotalPages', (int) $query->max_num_pages);
            $response->header('X-MetisBot-Skipped', (int) $skipped);
            if ($modified_after) {
                $response->header('X-MetisBot-Delta-After', $modified_after);
            }
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

            $this->log('debug', 'Products endpoint served.', array('page' => $page, 'per_page' => $per_page, 'count' => count($items), 'skipped' => $skipped));
            return $response;
        } catch (Throwable $e) {
            $this->log('error', 'Products endpoint failed.', array('error' => $e->getMessage()));
            return new WP_Error('metisbot_ai_products_failed', 'Products endpoint failed.', array('status' => 500));
        }
    }

    public function rest_product($request)
    {
        $product_id = absint($request['id']);

        try {
            $product = wc_get_product($product_id);
            if (!$product) {
                return new WP_Error('metisbot_ai_product_not_found', 'Product not found.', array('status' => 404));
            }

            $options = $this->get_options();
            if ($product instanceof WC_Product_Variation && !$this->capability_enabled('woocommerce_pro', $options)) {
                return new WP_Error('metisbot_ai_product_plan_locked', 'Product variations require WooCommerce Pro.', array('status' => 403));
            }
            if ($options['woo_include_unpublished'] !== '1' && get_post_status($product_id) !== 'publish') {
                return new WP_Error('metisbot_ai_product_not_found', 'Product not found.', array('status' => 404));
            }

            $response = rest_ensure_response($this->map_product_for_ai($product));
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            return $response;
        } catch (Throwable $e) {
            $this->log('error', 'Single product endpoint failed.', array('product_id' => $product_id, 'error' => $e->getMessage()));
            return new WP_Error('metisbot_ai_product_failed', 'Product endpoint failed.', array('status' => 500));
        }
    }


    public function rest_order($request)
    {
        if (!function_exists('wc_get_order')) {
            return new WP_Error('metisbot_ai_woocommerce_missing', 'WooCommerce is not active.', array('status' => 503));
        }

        $order_id = absint($request['id']);
        $customer = sanitize_text_field((string) $request->get_param('customer'));

        if (!$order_id || $customer === '') {
            return new WP_Error('metisbot_ai_order_bad_request', 'Order id and customer verifier are required.', array('status' => 400));
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('metisbot_ai_order_not_found', 'Order not found.', array('status' => 404));
        }

        if (!$this->is_order_tracking_customer_authorized($order, $customer)) {
            return new WP_Error('metisbot_ai_order_forbidden', 'Order verification failed.', array('status' => 403));
        }

        $response = rest_ensure_response($this->map_order_for_ai($order));
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    private function is_order_tracking_customer_authorized($order, $customer)
    {
        $customer = trim((string) $customer);
        if ($customer === '') {
            return false;
        }

        $normalized = strtolower($customer);
        $digits = preg_replace('/\D+/', '', $customer);
        $billing_email = strtolower((string) $order->get_billing_email());
        $billing_phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
        $order_key = (string) $order->get_order_key();

        if ($billing_email !== '' && hash_equals($billing_email, $normalized)) {
            return true;
        }

        if ($billing_phone !== '' && $digits !== '' && hash_equals($billing_phone, $digits)) {
            return true;
        }

        if ($order_key !== '' && hash_equals($order_key, $customer)) {
            return true;
        }

        return false;
    }

    private function map_order_for_ai($order)
    {
        $items = array();
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $items[] = array(
                'name'     => $item->get_name(),
                'sku'      => $product ? $product->get_sku() : '',
                'quantity' => (int) $item->get_quantity(),
                'total'    => (float) $item->get_total(),
            );
        }

        $tracking_number = (string) $order->get_meta('_tracking_number', true);
        $tracking_url = (string) $order->get_meta('_tracking_url', true);
        $shipment_items = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($shipment_items) && !empty($shipment_items)) {
            $first = reset($shipment_items);
            if (is_array($first)) {
                if ($tracking_number === '' && !empty($first['tracking_number'])) {
                    $tracking_number = (string) $first['tracking_number'];
                }
                if ($tracking_url === '' && !empty($first['tracking_url'])) {
                    $tracking_url = (string) $first['tracking_url'];
                }
            }
        }

        $created = $order->get_date_created();

        return array(
            'found'          => true,
            'authorized'     => true,
            'order_id'       => (int) $order->get_id(),
            'order_number'   => (string) $order->get_order_number(),
            'status'         => (string) $order->get_status(),
            'created_at_utc' => $created ? $created->date('c') : null,
            'total'          => (float) $order->get_total(),
            'currency'       => (string) $order->get_currency(),
            'payment_method' => (string) $order->get_payment_method_title(),
            'customer_name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'tracking_number'=> $tracking_number,
            'tracking_url'   => $tracking_url,
            'items'          => $items,
        );
    }

    private function map_product_for_ai($product)
    {
        $product_id = $product->get_id();
        $is_variation = $product instanceof WC_Product_Variation;
        $woo_pro = $this->capability_enabled('woocommerce_pro');
        if ($is_variation && !$woo_pro) {
            return null;
        }
        $parent_id = $is_variation ? (int) $product->get_parent_id() : 0;
        $parent_product = $parent_id ? wc_get_product($parent_id) : null;
        $taxonomy_source_id = $parent_id ?: $product_id;

        $image_ids = array();

        $featured_id = $product->get_image_id();
        if (!$featured_id && $parent_product) {
            $featured_id = $parent_product->get_image_id();
        }
        if ($featured_id) {
            $image_ids[] = $featured_id;
        }

        $gallery_ids = $product->get_gallery_image_ids();
        if (empty($gallery_ids) && $parent_product) {
            $gallery_ids = $parent_product->get_gallery_image_ids();
        }
        if (is_array($gallery_ids)) {
            $image_ids = array_merge($image_ids, $gallery_ids);
        }

        $images = array();
        $position = 0;
        foreach (array_unique(array_filter($image_ids)) as $image_id) {
            $src = wp_get_attachment_image_url($image_id, 'full');
            if (!$src) {
                continue;
            }

            $images[] = array(
                'id'       => (int) $image_id,
                'src'      => esc_url_raw($src),
                'name'     => get_the_title($image_id),
                'alt'      => get_post_meta($image_id, '_wp_attachment_image_alt', true),
                'position' => $position,
            );
            $position++;
        }

        $attributes = array();
        if ($is_variation) {
            foreach ($product->get_variation_attributes() as $raw_name => $raw_value) {
                $taxonomy = str_replace('attribute_', '', (string) $raw_name);
                $value = (string) $raw_value;
                $label = wc_attribute_label($taxonomy);

                if (taxonomy_exists($taxonomy)) {
                    $term = get_term_by('slug', $raw_value, $taxonomy);
                    if ($term && !is_wp_error($term)) {
                        $value = $term->name;
                    }
                }

                $attributes[] = array(
                    'id'      => 0,
                    'name'    => $label ?: $taxonomy,
                    'slug'    => $taxonomy,
                    'options' => array_values(array_filter(array($value), 'strlen')),
                );
            }
        } else {
            foreach ($product->get_attributes() as $attribute) {
                if (!is_object($attribute) || !method_exists($attribute, 'get_name')) {
                    continue;
                }

                $attribute_slug = $attribute->get_name();
                $name = wc_attribute_label($attribute_slug);
                $attr_options = array();

                if (method_exists($attribute, 'is_taxonomy') && $attribute->is_taxonomy()) {
                    $terms = wc_get_product_terms($product_id, $attribute_slug, array('fields' => 'names'));
                    if (is_array($terms)) {
                        $attr_options = array_values($terms);
                    }
                } elseif (method_exists($attribute, 'get_options')) {
                    $raw_options = $attribute->get_options();
                    if (is_array($raw_options)) {
                        $attr_options = array_map('strval', $raw_options);
                    }
                }

                $attributes[] = array(
                    'id'      => method_exists($attribute, 'get_id') ? (int) $attribute->get_id() : 0,
                    'name'    => $name,
                    'slug'    => $attribute_slug,
                    'options' => array_values(array_filter($attr_options, 'strlen')),
                );
            }
        }

        $categories = array();
        $terms = wp_get_post_terms($taxonomy_source_id, 'product_cat');
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $categories[] = array('id' => (int) $term->term_id, 'name' => $term->name, 'menu_order' => 0);
            }
        }

        $tags = array();
        $tag_terms = wp_get_post_terms($taxonomy_source_id, 'product_tag');
        if (!is_wp_error($tag_terms)) {
            foreach ($tag_terms as $term) {
                $tags[] = array('id' => (int) $term->term_id, 'name' => $term->name, 'menu_order' => 0);
            }
        }

        $related_source_id = $parent_id ?: $product_id;

        $payload = array(
            'id'                => (int) $product_id,
            'parent_id'         => $parent_id ?: null,
            'parent_name'       => $parent_product ? $parent_product->get_name() : '',
            'name'              => $product->get_name(),
            'slug'              => $product->get_slug(),
            'permalink'         => get_permalink($product_id),
            'type'              => $product->get_type(),
            'status'            => get_post_status($product_id),
            'modified_gmt'      => get_post_modified_time('c', true, $product_id),
            'short_description' => wp_kses_post($product->get_short_description()),
            'description'       => wp_kses_post($product->get_description()),
            'sku'               => $product->get_sku(),
            'price'             => (string) $product->get_price(),
            'regular_price'     => (string) $product->get_regular_price(),
            'sale_price'        => (string) $product->get_sale_price(),
            'currency'          => get_woocommerce_currency(),
            'on_sale'           => (bool) $product->is_on_sale(),
            'stock_status'      => $product->get_stock_status(),
            'stock_quantity'    => $product->managing_stock() ? $product->get_stock_quantity() : null,
            'related_ids'       => array_map('intval', wc_get_related_products($related_source_id, 10)),
            'upsell_ids'        => $parent_product ? array_map('intval', $parent_product->get_upsell_ids()) : array_map('intval', $product->get_upsell_ids()),
            'cross_sell_ids'    => $parent_product ? array_map('intval', $parent_product->get_cross_sell_ids()) : array_map('intval', $product->get_cross_sell_ids()),
            'images'            => $images,
            'attributes'        => $attributes,
            'categories'        => $categories,
            'tags'              => $tags,
        );

        if (!$woo_pro) {
            $payload['parent_id'] = null;
            $payload['parent_name'] = '';
            $payload['related_ids'] = array();
            $payload['upsell_ids'] = array();
            $payload['cross_sell_ids'] = array();
            $payload['attributes'] = array();
        }

        return $payload;
    }

    private function is_woocommerce_active()
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    private function get_syncable_wordpress_post_types()
    {
        $types = get_post_types(array('public' => true), 'names');
        $excluded = array('attachment', 'product', 'product_variation');
        return array_values(array_diff(array_keys(is_array($types) ? $types : array()), $excluded));
    }

    private function get_syncable_wordpress_taxonomies()
    {
        $objects = get_taxonomies(array('public' => true), 'objects');
        $result = array();
        foreach (is_array($objects) ? $objects : array() as $taxonomy => $object) {
            if (in_array($taxonomy, array('nav_menu', 'link_category', 'post_format'), true)) {
                continue;
            }
            if ($this->is_woocommerce_taxonomy($taxonomy)) {
                continue;
            }
            $result[] = sanitize_key($taxonomy);
        }
        return array_values(array_unique($result));
    }

    private function is_woocommerce_taxonomy($taxonomy)
    {
        $taxonomy = (string) $taxonomy;
        return in_array($taxonomy, array('product_cat', 'product_tag', 'product_brand'), true)
            || strpos($taxonomy, 'pa_') === 0;
    }

    private function map_taxonomy_term_for_ai($term, $taxonomy)
    {
        $term = $term instanceof WP_Term ? $term : get_term(absint($term), $taxonomy);
        if (!$term instanceof WP_Term || is_wp_error($term)) {
            return null;
        }

        $taxonomy = sanitize_key((string) $taxonomy);
        $url = get_term_link($term);
        if (is_wp_error($url)) {
            $url = '';
        }

        $payload = array(
            'id' => (int) $term->term_id,
            'taxonomy' => $taxonomy,
            'scope' => $this->is_woocommerce_taxonomy($taxonomy) ? 'woocommerce' : 'wordpress',
            'name' => sanitize_text_field($term->name),
            'slug' => sanitize_title($term->slug),
            'description' => wp_kses_post((string) $term->description),
            'parent_id' => (int) $term->parent,
            'count' => (int) $term->count,
            'url' => $url ? esc_url_raw($url) : '',
            'modified_gmt' => gmdate('c'),
        );
        $payload['checksum'] = hash('sha256', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $payload;
    }

    private function get_post_taxonomy_payload($post_id)
    {
        $result = array();
        $taxonomies = get_object_taxonomies(get_post_type($post_id), 'objects');
        foreach (is_array($taxonomies) ? $taxonomies : array() as $taxonomy => $object) {
            if (empty($object->public) || in_array($taxonomy, array('nav_menu', 'link_category', 'post_format'), true)) {
                continue;
            }
            $terms = wp_get_post_terms($post_id, $taxonomy);
            if (is_wp_error($terms) || empty($terms)) {
                continue;
            }
            $result[$taxonomy] = array();
            foreach ($terms as $term) {
                $result[$taxonomy][] = array(
                    'id' => (int) $term->term_id,
                    'name' => sanitize_text_field($term->name),
                    'slug' => sanitize_title($term->slug),
                    'parent_id' => (int) $term->parent,
                );
            }
        }
        return $result;
    }

    private function is_syncable_wordpress_post($post)
    {
        if (!$post instanceof WP_Post) {
            return false;
        }
        return in_array($post->post_type, $this->get_syncable_wordpress_post_types(), true) && !wp_is_post_revision($post->ID) && !wp_is_post_autosave($post->ID);
    }

    private function map_wordpress_content_for_ai($post)
    {
        $post = $post instanceof WP_Post ? $post : get_post(absint($post));
        if (!$this->is_syncable_wordpress_post($post)) {
            return null;
        }

        $url = get_permalink($post);
        if (!$url) {
            return null;
        }

        $content = wp_kses_post((string) $post->post_content);
        $excerpt = wp_strip_all_tags((string) $post->post_excerpt, true);
        $max_chars = 250000;
        if (function_exists('mb_substr')) {
            $content = mb_substr($content, 0, $max_chars);
            $excerpt = mb_substr($excerpt, 0, 20000);
        } else {
            $content = substr($content, 0, $max_chars);
            $excerpt = substr($excerpt, 0, 20000);
        }

        $modified_gmt = $post->post_modified_gmt && $post->post_modified_gmt !== '0000-00-00 00:00:00'
            ? mysql2date('c', $post->post_modified_gmt, false)
            : gmdate('c');
        $payload = array(
            'id' => (int) $post->ID,
            'post_type' => sanitize_key($post->post_type),
            'status' => sanitize_key($post->post_status),
            'title' => get_the_title($post),
            'excerpt' => $excerpt,
            'content' => $content,
            'taxonomies' => $this->get_post_taxonomy_payload($post->ID),
            'url' => esc_url_raw($url),
            'modified_gmt' => $modified_gmt,
        );
        $payload['checksum'] = hash('sha256', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $payload;
    }

    public function handle_wordpress_content_transition($new_status, $old_status, $post)
    {
        if (!$this->effective_wordpress_content_enabled() || !$this->is_syncable_wordpress_post($post)) {
            return;
        }

        if ($new_status === 'publish') {
            $event = $old_status === 'publish' ? 'wordpress.content.updated' : 'wordpress.content.created';
            $payload = $this->map_wordpress_content_for_ai($post);
            if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                MetisBot_AI_Webhook_Store::enqueue_content_event($event, $post->ID, 'wordpress-transition', $payload);
            }
        } elseif ($old_status === 'publish') {
            $payload = $this->map_wordpress_content_for_ai($post);
            if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'wordpress-transition-delete', $payload);
            }
        }
    }

    public function send_wordpress_content_deleted($post_id)
    {
        if (!$this->effective_wordpress_content_enabled()) {
            return;
        }
        $post = get_post(absint($post_id));
        if (!$this->is_syncable_wordpress_post($post) || $post->post_status !== 'publish') {
            return;
        }
        $payload = $this->map_wordpress_content_for_ai($post);
        if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'wordpress-delete', $payload);
        }
    }

    public function handle_taxonomy_created($term_id, $tt_id, $taxonomy)
    {
        $this->handle_taxonomy_change('created', $term_id, $taxonomy, null);
    }

    public function handle_taxonomy_updated($term_id, $tt_id, $taxonomy)
    {
        $this->handle_taxonomy_change('updated', $term_id, $taxonomy, null);
    }

    public function handle_taxonomy_deleted($term_id, $tt_id, $taxonomy, $deleted_term, $object_ids)
    {
        $this->handle_taxonomy_change('deleted', $term_id, $taxonomy, $deleted_term);
        if (is_array($object_ids) && !empty($object_ids)) {
            $this->enqueue_taxonomy_affected_objects($taxonomy, array_map('absint', array_slice($object_ids, 0, 500)), 'taxonomy-delete-fanout');
        }
    }

    public function handle_taxonomy_meta_changed($meta_id, $term_id, $meta_key, $meta_value)
    {
        $term_id = absint($term_id);
        if (!$term_id) {
            return;
        }
        $term = get_term($term_id);
        if (!$term instanceof WP_Term) {
            return;
        }
        $this->handle_taxonomy_change('updated', $term_id, $term->taxonomy, $term);
    }

    private function handle_taxonomy_change($operation, $term_id, $taxonomy, $deleted_term = null)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        if (!$term_id || $taxonomy === '') {
            return;
        }

        $is_woo = $this->is_woocommerce_taxonomy($taxonomy);
        if ($is_woo) {
            if (!$this->is_webhook_subscription_enabled('taxonomy_changed')) {
                return;
            }
            if (strpos($taxonomy, 'pa_') === 0 && !$this->capability_enabled('woocommerce_pro')) {
                return;
            }
        } elseif (!$this->effective_wordpress_taxonomy_enabled() || !in_array($taxonomy, $this->get_syncable_wordpress_taxonomies(), true)) {
            return;
        }

        $term = $deleted_term instanceof WP_Term ? $deleted_term : get_term($term_id, $taxonomy);
        $payload = $this->map_taxonomy_term_for_ai($term, $taxonomy);
        if (!$payload && $operation === 'deleted') {
            $payload = array(
                'id' => $term_id,
                'taxonomy' => $taxonomy,
                'scope' => $is_woo ? 'woocommerce' : 'wordpress',
                'name' => $deleted_term instanceof WP_Term ? sanitize_text_field($deleted_term->name) : '',
                'slug' => $deleted_term instanceof WP_Term ? sanitize_title($deleted_term->slug) : '',
                'description' => '',
                'parent_id' => $deleted_term instanceof WP_Term ? (int) $deleted_term->parent : 0,
                'count' => 0,
                'url' => '',
                'modified_gmt' => gmdate('c'),
            );
            $payload['checksum'] = hash('sha256', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        if (!$payload || !class_exists('MetisBot_AI_Webhook_Store')) {
            return;
        }

        $event = ($is_woo ? 'woocommerce.taxonomy.' : 'wordpress.taxonomy.') . sanitize_key($operation);
        MetisBot_AI_Webhook_Store::enqueue_taxonomy_event($event, $taxonomy, $term_id, 'taxonomy-hook', $payload);

        if ($operation !== 'deleted') {
            wp_schedule_single_event(time() + 5, self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, 1));
        }
    }

    public function run_taxonomy_fanout_slice($taxonomy, $term_id, $page = 1)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        $page = max(1, absint($page));
        if (!$term_id || !taxonomy_exists($taxonomy)) {
            return;
        }

        $post_types = $this->is_woocommerce_taxonomy($taxonomy)
            ? array('product', 'product_variation')
            : $this->get_syncable_wordpress_post_types();

        $query = new WP_Query(array(
            'post_type' => $post_types,
            'post_status' => array('publish'),
            'posts_per_page' => 50,
            'paged' => $page,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => false,
            'tax_query' => array(array(
                'taxonomy' => $taxonomy,
                'field' => 'term_id',
                'terms' => array($term_id),
                'include_children' => false,
            )),
        ));

        $this->enqueue_taxonomy_affected_objects($taxonomy, $query->posts, 'taxonomy-update-fanout');
        if ($page < (int) $query->max_num_pages) {
            wp_schedule_single_event(time() + 5, self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, $page + 1));
        }
    }

    private function enqueue_taxonomy_affected_objects($taxonomy, $object_ids, $source)
    {
        foreach (array_unique(array_map('absint', is_array($object_ids) ? $object_ids : array())) as $object_id) {
            if (!$object_id) {
                continue;
            }
            if ($this->is_woocommerce_taxonomy($taxonomy)) {
                if (get_post_type($object_id) === 'product_variation') {
                    $this->schedule_variation_updated_webhook($object_id);
                } elseif (get_post_type($object_id) === 'product') {
                    $this->enqueue_dedicated_product_event('product.taxonomy_changed', $object_id, $source);
                }
                continue;
            }

            $post = get_post($object_id);
            if ($this->effective_wordpress_content_enabled() && $this->is_syncable_wordpress_post($post) && $post->post_status === 'publish') {
                $payload = $this->map_wordpress_content_for_ai($post);
                if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                    MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $object_id, $source, $payload);
                }
            }
        }
    }


    public function handle_url_configuration_changed($old_value, $new_value, $option_name)
    {
        if (wp_json_encode($old_value) === wp_json_encode($new_value)) {
            return;
        }

        $options = $this->get_options();
        if (!$this->effective_wordpress_content_enabled($options)
            && !$this->effective_wordpress_taxonomy_enabled($options)
            && !$this->effective_woocommerce_enabled($options)) {
            return;
        }

        $this->log('info', 'URL/permalink configuration changed; a resumable synchronization was scheduled.', array(
            'option' => sanitize_key((string) $option_name),
        ));
        $this->start_initial_sync('product.url_changed');
    }

    private function get_initial_sync_taxonomies($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $taxonomies = array();
        if ($this->effective_wordpress_taxonomy_enabled($options)) {
            $taxonomies = array_merge($taxonomies, $this->get_syncable_wordpress_taxonomies());
        }
        if ($this->effective_woocommerce_enabled($options) && $this->is_webhook_subscription_enabled('taxonomy_changed')) {
            foreach (get_object_taxonomies('product', 'names') as $taxonomy) {
                if (!$this->is_woocommerce_taxonomy($taxonomy) || !taxonomy_exists($taxonomy)) {
                    continue;
                }
                if (strpos((string) $taxonomy, 'pa_') === 0 && !$this->capability_enabled('woocommerce_pro', $options)) {
                    continue;
                }
                $taxonomies[] = $taxonomy;
            }
        }
        return array_values(array_unique(array_map('sanitize_key', $taxonomies)));
    }

    private function get_initial_product_snapshot_event($preferred_event = '')
    {
        $candidates = array_filter(array_unique(array(
            self::sanitize_product_snapshot_event($preferred_event),
            'product.updated',
            'product.price_changed',
            'product.stock_changed',
            'product.url_changed',
            'product.taxonomy_changed',
            'product.related_changed',
        )));

        $subscription_keys = array(
            'product.updated' => 'product_updated',
            'product.price_changed' => 'price_changed',
            'product.stock_changed' => 'stock_changed',
            'product.url_changed' => 'product_url_changed',
            'product.taxonomy_changed' => 'taxonomy_changed',
            'product.related_changed' => 'related_changed',
        );

        foreach ($candidates as $event_name) {
            if (isset($subscription_keys[$event_name]) && $this->is_webhook_subscription_enabled($subscription_keys[$event_name])) {
                return $event_name;
            }
        }

        return '';
    }

    private static function sanitize_product_snapshot_event($event_name)
    {
        $event_name = strtolower(trim((string) $event_name));
        $allowed = array(
            'product.updated',
            'product.price_changed',
            'product.stock_changed',
            'product.url_changed',
            'product.taxonomy_changed',
            'product.related_changed',
        );
        return in_array($event_name, $allowed, true) ? $event_name : '';
    }

    private function start_initial_sync($preferred_product_event = '')
    {
        $options = $this->get_options();
        $product_snapshot_event = $this->get_initial_product_snapshot_event($preferred_product_event);
        $state = array(
            'content_page' => 1,
            'product_page' => 1,
            'product_event' => $product_snapshot_event,
            'taxonomy_index' => 0,
            'taxonomy_offset' => 0,
            'taxonomy_names' => $this->get_initial_sync_taxonomies($options),
            'content_done' => !$this->effective_wordpress_content_enabled($options),
            'product_done' => !$this->effective_woocommerce_enabled($options) || !$this->is_woocommerce_active() || $product_snapshot_event === '',
            'taxonomy_done' => empty($this->get_initial_sync_taxonomies($options)),
            'started_at_gmt' => gmdate('c'),
            'updated_at_gmt' => gmdate('c'),
        );
        update_option('metisbot_ai_initial_sync_state', $state, false);
        wp_clear_scheduled_hook(self::INITIAL_SYNC_HOOK);
        wp_schedule_single_event(time() + 5, self::INITIAL_SYNC_HOOK);
    }

    public function run_initial_sync_slice()
    {
        $token = class_exists('MetisBot_AI_Lock') ? MetisBot_AI_Lock::acquire('initial_sync', 90) : false;
        if (!$token) {
            return;
        }

        try {
            $state = get_option('metisbot_ai_initial_sync_state', array());
            if (!is_array($state) || empty($state)) {
                return;
            }
            $options = $this->get_options();
            $batch = 20;

            if (empty($state['content_done']) && $this->effective_wordpress_content_enabled($options)) {
                $query = new WP_Query(array(
                    'post_type' => $this->get_syncable_wordpress_post_types(),
                    'post_status' => array('publish'),
                    'posts_per_page' => $batch,
                    'paged' => max(1, absint($state['content_page'])),
                    'fields' => 'ids',
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'no_found_rows' => false,
                    'update_post_meta_cache' => false,
                    'update_post_term_cache' => false,
                ));
                foreach ($query->posts as $post_id) {
                    $payload = $this->map_wordpress_content_for_ai($post_id);
                    if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                        MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $post_id, 'initial-sync', $payload);
                    }
                }
                $state['content_done'] = count($query->posts) < $batch || absint($state['content_page']) >= (int) $query->max_num_pages;
                $state['content_page'] = absint($state['content_page']) + 1;
            } else {
                $state['content_done'] = true;
            }

            if (empty($state['product_done']) && $this->effective_woocommerce_enabled($options) && $this->is_woocommerce_active()) {
                $post_types = array('product');
                if ($this->capability_enabled('woocommerce_pro', $options) && $this->is_webhook_subscription_enabled('variation_changed')) {
                    $post_types[] = 'product_variation';
                }
                $query = new WP_Query(array(
                    'post_type' => $post_types,
                    'post_status' => $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish'),
                    'posts_per_page' => $batch,
                    'paged' => max(1, absint($state['product_page'])),
                    'fields' => 'ids',
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'no_found_rows' => false,
                    'update_post_meta_cache' => false,
                    'update_post_term_cache' => false,
                ));
                $product_snapshot_event = isset($state['product_event'])
                    ? self::sanitize_product_snapshot_event($state['product_event'])
                    : $this->get_initial_product_snapshot_event();
                foreach ($query->posts as $product_id) {
                    $event_name = get_post_type($product_id) === 'product_variation'
                        ? 'product.variation_changed'
                        : $product_snapshot_event;
                    if ($event_name !== '') {
                        $this->enqueue_dedicated_product_event($event_name, $product_id, 'initial-sync');
                    }
                }
                $state['product_done'] = count($query->posts) < $batch || absint($state['product_page']) >= (int) $query->max_num_pages;
                $state['product_page'] = absint($state['product_page']) + 1;
            } else {
                $state['product_done'] = true;
            }

            if (empty($state['taxonomy_done'])) {
                $taxonomy_names = isset($state['taxonomy_names']) && is_array($state['taxonomy_names']) ? array_values($state['taxonomy_names']) : array();
                $taxonomy_index = absint(isset($state['taxonomy_index']) ? $state['taxonomy_index'] : 0);
                if (!isset($taxonomy_names[$taxonomy_index])) {
                    $state['taxonomy_done'] = true;
                } else {
                    $taxonomy = sanitize_key($taxonomy_names[$taxonomy_index]);
                    $offset = absint(isset($state['taxonomy_offset']) ? $state['taxonomy_offset'] : 0);
                    $terms = get_terms(array('taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => $batch, 'offset' => $offset, 'orderby' => 'term_id', 'order' => 'ASC'));
                    if (is_wp_error($terms)) { $terms = array(); }
                    foreach ((array) $terms as $term) {
                        $payload = $this->map_taxonomy_term_for_ai($term, $taxonomy);
                        if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                            $prefix = $this->is_woocommerce_taxonomy($taxonomy) ? 'woocommerce' : 'wordpress';
                            MetisBot_AI_Webhook_Store::enqueue_taxonomy_event($prefix . '.taxonomy.updated', $taxonomy, $term->term_id, 'initial-sync', $payload);
                        }
                    }
                    if (count($terms) < $batch) {
                        $state['taxonomy_index'] = $taxonomy_index + 1;
                        $state['taxonomy_offset'] = 0;
                        $state['taxonomy_done'] = !isset($taxonomy_names[$taxonomy_index + 1]);
                    } else {
                        $state['taxonomy_offset'] = $offset + $batch;
                    }
                }
            }

            $state['updated_at_gmt'] = gmdate('c');
            update_option('metisbot_ai_initial_sync_state', $state, false);

            if (empty($state['content_done']) || empty($state['product_done']) || empty($state['taxonomy_done'])) {
                wp_schedule_single_event(time() + 5, self::INITIAL_SYNC_HOOK);
            } else {
                $options['last_initial_sync_gmt'] = gmdate('c');
                update_option(self::OPTION_NAME, $options, false);
            }
        } finally {
            if (class_exists('MetisBot_AI_Lock')) {
                MetisBot_AI_Lock::release('initial_sync', $token);
            }
        }
    }

    public function schedule_product_created_webhook($product_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $product_id = absint($product_id);
        if (!$product_id || !in_array(get_post_type($product_id), array('product', 'product_variation'), true)) {
            return;
        }

        if (get_post_type($product_id) === 'product_variation' && !$this->is_webhook_subscription_enabled('variation_changed')) {
            return;
        }

        if (!$this->is_webhook_subscription_enabled('product_created')) {
            return;
        }

        $this->enqueue_dedicated_product_event('product.created', $product_id, 'woo-product-create-hook');
    }

    public function schedule_product_updated_webhook($product_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $product_id = absint($product_id);
        if (!$product_id || !in_array(get_post_type($product_id), array('product', 'product_variation'), true)) {
            return;
        }

        if (get_post_type($product_id) === 'product_variation') {
            $this->schedule_variation_updated_webhook($product_id);
            return;
        }

        if (!$this->is_webhook_subscription_enabled('product_updated')) {
            return;
        }

        $this->enqueue_dedicated_product_event('product.updated', $product_id, 'woo-product-update-hook');
    }

    public function schedule_variation_updated_webhook($product_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $product_id = absint($product_id);
        if (!$product_id || get_post_type($product_id) !== 'product_variation') {
            return;
        }

        if (!$this->is_webhook_subscription_enabled('variation_changed')) {
            return;
        }

        $this->enqueue_dedicated_product_event('product.variation_changed', $product_id, 'woo-variation-hook');
    }

    public function schedule_product_content_webhook($post_id, $post_after, $post_before)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('product', 'product_variation'), true)) {
            return;
        }

        if (get_post_type($post_id) === 'product_variation') {
            return;
        }

        $url_changed = isset($post_after->post_name, $post_before->post_name) && $post_after->post_name !== $post_before->post_name;
        if ($url_changed && $this->is_webhook_subscription_enabled('product_url_changed')) {
            $this->enqueue_dedicated_product_event('product.url_changed', $post_id, 'wp-product-url-changed-hook');
            return;
        }

        if (!$this->is_webhook_subscription_enabled('product_updated')) {
            return;
        }

        foreach (array('post_title', 'post_content', 'post_excerpt', 'post_status', 'menu_order') as $field) {
            if (isset($post_after->$field, $post_before->$field) && $post_after->$field !== $post_before->$field) {
                $this->enqueue_dedicated_product_event('product.updated', $post_id, 'wp-post-updated-hook');
                return;
            }
        }
    }

    public function schedule_product_meta_webhook($meta_id, $object_id, $meta_key, $meta_value)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $object_id = absint($object_id);
        if (!$object_id || !in_array(get_post_type($object_id), array('product', 'product_variation'), true)) {
            return;
        }

        $meta_key = (string) $meta_key;
        $price_keys = array('_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to');
        $stock_keys = array('_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount', '_sold_individually');
        $related_keys = array('_upsell_ids', '_crosssell_ids', '_children', '_default_attributes');
        $content_keys = array('_thumbnail_id', '_product_image_gallery', '_product_attributes', '_virtual', '_downloadable', '_featured');

        if (in_array($meta_key, $price_keys, true)) {
            if ($this->is_webhook_subscription_enabled('price_changed')) {
                $this->enqueue_dedicated_product_event('product.price_changed', $object_id, 'wp-meta-price-hook');
            }
            return;
        }

        if (in_array($meta_key, $stock_keys, true)) {
            if ($this->is_webhook_subscription_enabled('stock_changed')) {
                $this->enqueue_dedicated_product_event('product.stock_changed', $object_id, 'wp-meta-stock-hook');
            }
            return;
        }

        if (in_array($meta_key, $related_keys, true)) {
            if ($this->is_webhook_subscription_enabled('related_changed')) {
                $this->enqueue_dedicated_product_event('product.related_changed', $object_id, 'wp-meta-related-hook');
            }
            return;
        }

        if (get_post_type($object_id) === 'product_variation') {
            if ($this->is_webhook_subscription_enabled('variation_changed')) {
                $this->enqueue_dedicated_product_event('product.variation_changed', $object_id, 'wp-meta-variation-hook');
            }
            return;
        }

        if (in_array($meta_key, $content_keys, true) && $this->is_webhook_subscription_enabled('product_updated')) {
            $this->enqueue_dedicated_product_event('product.updated', $object_id, 'wp-meta-content-hook');
        }
    }

    public function schedule_product_terms_webhook($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids)
    {
        $object_id = absint($object_id);
        if (!$object_id) {
            return;
        }

        $taxonomy = sanitize_key((string) $taxonomy);
        $post_type = get_post_type($object_id);
        if (in_array($post_type, array('product', 'product_variation'), true)) {
            if (!$this->is_woocommerce_active()) {
                return;
            }
            if (strpos($taxonomy, 'product_') !== 0 && strpos($taxonomy, 'pa_') !== 0) {
                return;
            }
            if (!$this->is_webhook_subscription_enabled('taxonomy_changed')) {
                return;
            }
            $this->enqueue_dedicated_product_event('product.taxonomy_changed', $object_id, 'wp-terms-hook');
            return;
        }

        if (!$this->effective_wordpress_content_enabled() || !$this->effective_wordpress_taxonomy_enabled()) {
            return;
        }
        if (!in_array($taxonomy, $this->get_syncable_wordpress_taxonomies(), true)) {
            return;
        }
        $post = get_post($object_id);
        if (!$this->is_syncable_wordpress_post($post) || $post->post_status !== 'publish') {
            return;
        }
        $payload = $this->map_wordpress_content_for_ai($post);
        if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $object_id, 'wp-terms-hook', $payload);
        }
    }

    public function send_product_trashed_webhook($post_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $this->send_product_deleted_webhook($post_id);
    }

    private function enqueue_dedicated_product_event($event_name, $product_id, $source)
    {
        if (!$this->effective_woocommerce_enabled()) {
            return;
        }
        if ((strpos($event_name, 'variation') !== false || strpos($event_name, 'related') !== false) && !$this->capability_enabled('woocommerce_pro')) {
            return;
        }
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            $product_payload = null;
            try {
                $product = $this->is_woocommerce_active() ? wc_get_product(absint($product_id)) : null;
                if ($product) {
                    $product_payload = $this->map_product_for_ai($product);
                }
            } catch (Throwable $e) {
                $this->log('error', 'Dedicated product webhook payload mapping failed.', array('event' => $event_name, 'product_id' => $product_id, 'error' => $e->getMessage()));
            }

            if (!$product_payload) {
                $this->log('error', 'Dedicated product webhook skipped because product payload could not be built.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
                return;
            }

            MetisBot_AI_Webhook_Store::enqueue_product_event($event_name, $product_id, $source, $product_payload);
            $this->log('debug', 'Dedicated product webhook queued with pushed product payload.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
            return;
        }

        $options = $this->get_options();
        if ($options['webhook_enabled'] !== '1' || empty($options['webhook_url'])) {
            return;
        }

        $this->schedule_single_action(self::CRON_HOOK, array($event_name, $product_id), 15);
        $this->log('debug', 'Product webhook scheduled.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
    }

    public function send_scheduled_product_webhook($event_name, $product_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        if (!$this->capability_enabled('woocommerce_basic')) {
            return;
        }
        $product_id = absint($product_id);
        $product = $this->is_woocommerce_active() ? wc_get_product($product_id) : null;
        if (!$product) {
            $this->log('error', 'Scheduled product webhook skipped because product was not found.', array('product_id' => $product_id));
            return;
        }

        $payload = array(
            'event'       => sanitize_text_field($event_name),
            'provider'    => 'woocommerce',
            'site_url'    => home_url('/'),
            'sent_at_gmt' => gmdate('c'),
            'product'     => $this->map_product_for_ai($product),
        );

        $this->enqueue_signed_payload('webhook', $payload);
    }

    public function send_product_deleted_webhook($post_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        if (!$this->capability_enabled('woocommerce_basic')) {
            return;
        }
        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('product', 'product_variation'), true)) {
            return;
        }

        if (!$this->is_webhook_subscription_enabled('product_deleted')) {
            return;
        }

        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::enqueue_deleted_product($post_id, 'woo-delete-hook');
            $this->log('debug', 'Dedicated product delete webhook queued.', array('event' => 'product.deleted', 'product_id' => $post_id));
            return;
        }

        $options = $this->get_options();
        if ($options['webhook_enabled'] !== '1' || empty($options['webhook_url'])) {
            return;
        }

        $payload = array(
            'event'       => 'product.deleted',
            'provider'    => 'woocommerce',
            'site_url'    => home_url('/'),
            'sent_at_gmt' => gmdate('c'),
            'product'     => array('id' => (int) $post_id, 'name' => get_the_title($post_id), 'permalink' => get_permalink($post_id), 'status' => get_post_status($post_id)),
        );

        $this->enqueue_signed_payload('webhook', $payload);
    }

    private function schedule_single_action($hook, $args = array(), $delay = 0)
    {
        $timestamp = time() + max(0, (int) $delay);
        $group = 'metisbot-ai';

        if (function_exists('as_next_scheduled_action') && function_exists('as_schedule_single_action')) {
            if (!as_next_scheduled_action($hook, $args, $group)) {
                as_schedule_single_action($timestamp, $hook, $args, $group);
            }
            return;
        }

        if (!wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event($timestamp, $hook, $args);
        }
    }

    private function enqueue_signed_payload($target, $payload, $delay = 0, $attempt = 1)
    {
        $options = $this->get_options();
        if ($options['queue_enabled'] !== '1') {
            return $this->post_signed_payload($target, $payload);
        }

        $job = array(
            'target' => sanitize_key($target),
            'payload' => $payload,
            'attempt' => max(1, absint($attempt)),
            'created_at_gmt' => gmdate('c'),
        );

        $this->schedule_single_action(self::QUEUE_HOOK, array($job), $delay);
        $this->log('debug', 'Outbound HTTP job queued.', array('target' => $target, 'attempt' => $attempt), false);
        return true;
    }

    public function process_queued_http_job($job)
    {
        if (!is_array($job)) {
            $this->log('error', 'Queued HTTP job skipped because payload is invalid.', array(), false);
            return;
        }

        $target = isset($job['target']) ? sanitize_key($job['target']) : '';
        $payload = isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : array();
        $attempt = isset($job['attempt']) ? max(1, absint($job['attempt'])) : 1;

        if ($target === '' || empty($payload)) {
            $this->log('error', 'Queued HTTP job skipped because target or payload is missing.', array('target' => $target), false);
            return;
        }

        $ok = $this->post_signed_payload($target, $payload);
        if ($ok) {
            return;
        }

        if ($attempt >= 5) {
            $this->log('error', 'Queued HTTP job permanently failed.', array('target' => $target, 'attempt' => $attempt), false);
            return;
        }

        $delay = min(3600, 60 * (int) pow(2, $attempt - 1));
        $job['attempt'] = $attempt + 1;
        $this->schedule_single_action(self::QUEUE_HOOK, array($job), $delay);
        $this->log('error', 'Queued HTTP job failed and was rescheduled.', array('target' => $target, 'attempt' => $attempt, 'next_delay_seconds' => $delay), false);
    }

    private function post_signed_payload($target, $payload)
    {
        $options = $this->get_options();
        $url = '';
        if ($target === 'webhook') {
            if ($options['webhook_enabled'] !== '1') {
                return false;
            }
            $url = $options['webhook_url'];
        } elseif ($target === 'remote_log') {
            if ($options['remote_logging_enabled'] !== '1') {
                return false;
            }
            $url = $options['remote_log_url'];
        } elseif ($target === 'health') {
            $url = $this->get_remote_health_url($options);
        }

        if (empty($url)) {
            return false;
        }

        $body = wp_json_encode($payload);
        if (!$body) {
            $this->log('error', 'Could not JSON encode payload.', array('target' => $target), false);
            return false;
        }

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, (string) $options['integration_token']);

        $response = wp_remote_post($url, array(
            'timeout'     => 8,
            'redirection' => 2,
            'blocking'    => true,
            'headers'     => array(
                'Content-Type'               => 'application/json; charset=utf-8',
                'X-MetisBot-Timestamp'       => $timestamp,
                'X-MetisBot-Signature'       => 'sha256=' . $signature,
                'X-MetisBot-Site'            => home_url('/'),
                'X-MetisBot-Plugin'          => self::VERSION,
            ),
            'body'        => $body,
        ));

        if (is_wp_error($response)) {
            $this->log('error', 'Signed HTTP request failed.', array('target' => $target, 'url' => $url, 'error' => $response->get_error_message()), false);
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $this->log('error', 'Signed HTTP request returned non-2xx status.', array('target' => $target, 'url' => $url, 'status' => $code), false);
            return false;
        }

        if ($target === 'health') {
            $this->store_platform_status_from_response($response);
        }

        $this->log('info', 'Signed HTTP request succeeded.', array('target' => $target, 'status' => $code), false);
        return true;
    }

    private function run_health_check($deep = false)
    {
        $options = $this->get_options();
        $checks = array();

        $checks[] = $this->health_item('health_wordpress', 'pass', 'WordPress ' . get_bloginfo('version') . ' / ' . home_url('/'));
        $checks[] = $this->health_item('health_php', version_compare(PHP_VERSION, '7.4', '>=') ? 'pass' : 'fail', 'PHP ' . PHP_VERSION);
        $checks[] = $this->health_item('health_rest', function_exists('rest_url') ? 'pass' : 'fail', rest_url('metisbot/v1/status'));

        if (!empty($options['server_url']) && !empty($options['api_key'])) {
            $checks[] = $this->health_item('health_widget_config', 'pass', $options['server_url']);
        } else {
            $checks[] = $this->health_item('health_widget_config', $options['widget_enabled'] === '1' ? 'fail' : 'warn', 'Server URL or API key is missing.');
        }

        $script_src = $this->get_widget_script_src($options);
        if ($deep && $script_src) {
            $response = wp_remote_get($script_src, array('timeout' => 8, 'redirection' => 3, 'limit_response_size' => 2048));
            if (is_wp_error($response)) {
                $checks[] = $this->health_item('health_widget_script', $options['widget_enabled'] === '1' ? 'fail' : 'warn', $response->get_error_message());
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                $checks[] = $this->health_item('health_widget_script', ($code >= 200 && $code < 400) ? 'pass' : 'fail', 'HTTP ' . $code . ' - ' . $script_src);
            }
        } else {
            $checks[] = $this->health_item('health_widget_script', $script_src ? 'warn' : 'fail', $script_src ? 'Deep check not requested.' : 'Widget script URL is not available.');
        }

        $checks[] = $this->health_item('health_woocommerce', $this->is_woocommerce_active() ? 'pass' : 'warn', $this->is_woocommerce_active() ? 'WooCommerce is active.' : 'WooCommerce is not active.');
        $checks[] = $this->health_item('health_product_endpoint', $options['woo_endpoint_enabled'] === '1' ? 'pass' : 'warn', rest_url('metisbot/v1/products'));
        $checks[] = $this->health_item('health_token', !empty($options['integration_token']) ? 'pass' : 'fail', !empty($options['integration_token']) ? 'Token exists.' : 'Token is missing.');

        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $next_hook = wp_next_scheduled(self::CRON_HOOK);
        if (!$next_hook && function_exists('as_next_scheduled_action')) {
            $next_hook = as_next_scheduled_action(self::CRON_HOOK, null, 'metisbot-ai');
        }
        $cron_message = $cron_disabled ? 'DISABLE_WP_CRON is true. Use real server cron.' : 'WP-Cron is enabled.';
        if ($next_hook) {
            $cron_message .= ' Next connector event: ' . gmdate('c', $next_hook);
        }
        $checks[] = $this->health_item('health_cron', $cron_disabled ? 'warn' : 'pass', $cron_message);

        if ($options['webhook_enabled'] === '1') {
            $checks[] = $this->health_item('health_webhook', !empty($options['webhook_url']) ? 'pass' : 'fail', !empty($options['webhook_url']) ? $options['webhook_url'] : 'Webhook URL is missing.');
        } else {
            $checks[] = $this->health_item('health_webhook', 'warn', 'Webhooks are disabled.');
        }

        $queue_message = function_exists('as_schedule_single_action') ? 'Action Scheduler available.' : 'Action Scheduler not available; WP-Cron fallback will be used.';
        $checks[] = $this->health_item('queue_status', $options['queue_enabled'] === '1' ? 'pass' : 'warn', $options['queue_enabled'] === '1' ? $queue_message : 'Queue/retry is disabled.');

        $compatibility_risks = $this->detect_compatibility_risks();
        $checks[] = $this->health_item('health_compatibility', empty($compatibility_risks) ? 'pass' : 'warn', empty($compatibility_risks) ? 'No known plugin conflict risk detected.' : count($compatibility_risks) . ' possible compatibility risk(s) detected.');

        $health_report_url = $this->get_remote_health_url($options);
        $checks[] = $this->health_item('health_report_status', $health_report_url !== '' ? 'pass' : 'warn', $health_report_url !== '' ? 'Health report URL is configured.' : 'Health report URL is not available until pairing/server URL is configured.');

        $logging_enabled = $options['local_logging_enabled'] === '1' || $options['remote_logging_enabled'] === '1';
        $checks[] = $this->health_item('health_logging', $logging_enabled ? 'pass' : 'warn', $logging_enabled ? 'Logging is enabled.' : 'All diagnostic logging is disabled.');

        $ok = true;
        foreach ($checks as $check) {
            if ($check['status'] === 'fail') {
                $ok = false;
                break;
            }
        }

        $result = array(
            'ok' => $ok,
            'plugin' => 'metisbot-ai-connector',
            'version' => self::VERSION,
            'site_url' => home_url('/'),
            'time_gmt' => gmdate('c'),
            'deep' => (bool) $deep,
            'environment' => $this->get_environment_summary(),
            'compatibility_risks' => $compatibility_risks,
            'platform_subscription_status' => isset($options['last_platform_status']) ? $options['last_platform_status'] : array(),
            'capabilities' => isset($options['capabilities']) ? $options['capabilities'] : array(),
            'connector_policy' => isset($options['remote_policy']) ? $options['remote_policy'] : array(),
            'effective_sync' => array('wordpressContent' => $this->effective_wordpress_content_enabled($options), 'wordpressTaxonomies' => $this->effective_wordpress_taxonomy_enabled($options), 'woocommerce' => $this->effective_woocommerce_enabled($options)),
            'initial_sync' => get_option('metisbot_ai_initial_sync_state', array()),
            'webhook_event_subscriptions' => $this->get_webhook_event_subscriptions($options),
            'queue_status' => class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status(10, true) : array(),
            'last_health_report_gmt' => isset($options['last_health_report_gmt']) ? $options['last_health_report_gmt'] : '',
            'next_health_report_gmt' => $this->get_next_health_report_gmt(),
            'checks' => $checks,
        );

        $this->log($ok ? 'info' : 'error', 'Health check completed.', array('ok' => $ok, 'deep' => (bool) $deep));
        return $result;
    }


    public function run_webhook_worker()
    {
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::run_worker('wp-cron-worker');
            MetisBot_AI_Webhook_Store::schedule_events();
        }
    }

    public function cleanup_webhook_logs()
    {
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::cleanup_old_logs();
        }
    }

    public function send_periodic_health_report()
    {
        $this->ensure_health_report_schedule();

        $options = $this->get_options();
        $health_url = $this->get_remote_health_url($options);

        if ($health_url === '' || empty($options['integration_token'])) {
            return;
        }

        $payload = array(
            'event'          => 'wordpress.connector.health',
            'sent_at_gmt'    => gmdate('c'),
            'site_url'       => home_url('/'),
            'health'         => $this->run_health_check(false),
            'environment'    => $this->get_environment_summary(),
            'recent_logs'    => $this->get_recent_logs_for_report(),
        );

        $ok = $this->enqueue_signed_payload('health', $payload);
        if ($ok) {
            $options['last_health_report_gmt'] = gmdate('c');
            update_option(self::OPTION_NAME, $options, false);
        }
    }

    private function get_remote_health_url($options = null)
    {
        $options = $options ? $options : $this->get_options();

        if (!empty($options['remote_health_url'])) {
            return $this->sanitize_server_url($options['remote_health_url']);
        }

        if (!empty($options['server_url'])) {
            return trailingslashit($this->sanitize_server_url($options['server_url'])) . 'api/integrations/wordpress/health';
        }

        return '';
    }

    private function get_next_health_report_gmt()
    {
        $next = wp_next_scheduled(self::HEALTH_REPORT_HOOK);
        return $next ? gmdate('c', $next) : '';
    }

    private function get_recent_logs_for_report()
    {
        $logs = get_option(self::LOG_OPTION, array());
        if (!is_array($logs)) {
            return array();
        }

        return array_slice($logs, -20);
    }

    private function store_platform_status_from_response($response)
    {
        $body = wp_remote_retrieve_body($response);
        if (!$body) {
            return;
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return;
        }

        $options = $this->get_options();
        if (!empty($data['subscriptionStatus']) && is_array($data['subscriptionStatus'])) {
            $options['last_platform_status'] = $this->sanitize_platform_status($data['subscriptionStatus']);
        }

        $remote_changed = false;
        if (!empty($data['capabilities']) && is_array($data['capabilities'])) {
            $remote_changed = $this->apply_remote_capabilities($data['capabilities'], $options, $data) || $remote_changed;
        }
        $remote_policy = !empty($data['connectorPolicy']) && is_array($data['connectorPolicy'])
            ? $data['connectorPolicy']
            : (!empty($data['policy']) && is_array($data['policy']) ? $data['policy'] : array());
        if (!empty($remote_policy)) {
            $remote_changed = $this->apply_remote_policy($remote_policy, $options) || $remote_changed;
        }

        update_option(self::OPTION_NAME, $options, false);
        if ($remote_changed && (
            $this->effective_wordpress_content_enabled($options)
            || $this->effective_wordpress_taxonomy_enabled($options)
            || ($this->effective_woocommerce_enabled($options) && $options['woo_endpoint_enabled'] === '1')
        )) {
            $this->start_initial_sync();
        }
    }

    private function sanitize_platform_status($status)
    {
        if (!is_array($status)) {
            return array();
        }

        $safe = array(
            'checkedAtUtc' => isset($status['checkedAtUtc']) ? sanitize_text_field((string) $status['checkedAtUtc']) : '',
            'hasActiveSubscription' => !empty($status['hasActiveSubscription']),
            'activePlanNames' => array(),
            'activePlans' => array(),
            'recentPlans' => array(),
        );

        if (!empty($status['activePlanNames']) && is_array($status['activePlanNames'])) {
            foreach ($status['activePlanNames'] as $name) {
                $safe['activePlanNames'][] = sanitize_text_field((string) $name);
            }
        }

        foreach (array('activePlans', 'recentPlans') as $key) {
            if (empty($status[$key]) || !is_array($status[$key])) {
                continue;
            }
            foreach ($status[$key] as $plan) {
                if (!is_array($plan)) {
                    continue;
                }
                $safe[$key][] = array(
                    'subscriptionId' => isset($plan['subscriptionId']) ? sanitize_text_field((string) $plan['subscriptionId']) : '',
                    'pricePlanId' => isset($plan['pricePlanId']) ? sanitize_text_field((string) $plan['pricePlanId']) : '',
                    'pricePlanName' => isset($plan['pricePlanName']) ? sanitize_text_field((string) $plan['pricePlanName']) : '',
                    'startUtc' => isset($plan['startUtc']) ? sanitize_text_field((string) $plan['startUtc']) : '',
                    'endUtc' => isset($plan['endUtc']) ? sanitize_text_field((string) $plan['endUtc']) : '',
                    'isActive' => isset($plan['isActive']) ? (bool) $plan['isActive'] : null,
                    'planIsActive' => isset($plan['planIsActive']) ? (bool) $plan['planIsActive'] : null,
                    'isCurrentlyValid' => isset($plan['isCurrentlyValid']) ? (bool) $plan['isCurrentlyValid'] : null,
                );
            }
        }

        return $safe;
    }

    private function get_environment_summary()
    {
        return array(
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'woocommerce_active' => $this->is_woocommerce_active(),
            'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : null,
            'currency' => $this->is_woocommerce_active() ? get_woocommerce_currency() : null,
            'action_scheduler_available' => function_exists('as_schedule_single_action'),
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'active_theme' => wp_get_theme()->get('Name'),
            'compatibility_risks' => $this->detect_compatibility_risks(),
        );
    }

    private function detect_compatibility_risks()
    {
        if (!function_exists('get_plugins') && file_exists(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $active = (array) get_option('active_plugins', array());
        $sitewide = is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', array())) : array();
        $active = array_unique(array_merge($active, $sitewide));
        $plugins = function_exists('get_plugins') ? get_plugins() : array();

        $known = array(
            'litespeed-cache/litespeed-cache.php' => array('LiteSpeed Cache', 'JS combine/defer/delay or Guest Mode can delay or alter the chatbot loader. Keep no-optimize attributes enabled and exclude the widget URL if needed.'),
            'wp-rocket/wp-rocket.php' => array('WP Rocket', 'Delay JavaScript execution/defer/minify can postpone widget loading. Exclude LoaderV3.js from delay/defer if the widget appears late or does not open.'),
            'autoptimize/autoptimize.php' => array('Autoptimize', 'JS aggregation/minification can rewrite the loader. Exclude the MetisBot widget script if errors appear.'),
            'w3-total-cache/w3-total-cache.php' => array('W3 Total Cache', 'Minify and object/page cache can cache REST responses or rewrite JavaScript. Keep product endpoints uncached.'),
            'wp-super-cache/wp-cache.php' => array('WP Super Cache', 'Full-page cache can serve stale pages. The widget script is remote, but REST endpoints must remain uncached.'),
            'sg-cachepress/sg-cachepress.php' => array('SiteGround Optimizer', 'Frontend optimization and file combination can affect async scripts. Exclude the widget script when needed.'),
            'perfmatters/perfmatters.php' => array('Perfmatters', 'Script Manager/delay JS can disable or delay the widget on selected pages.'),
            'flying-press/flying-press.php' => array('FlyingPress', 'Delay JS and preload rules can interfere with widget timing. Exclude LoaderV3.js if necessary.'),
            'wp-optimize/wp-optimize.php' => array('WP-Optimize', 'Cache/minify features may affect script output or REST endpoint freshness.'),
            'asset-cleanup/wpacu.php' => array('Asset CleanUp', 'Per-page unloading can prevent the widget loader from printing or running.'),
            'wordfence/wordfence.php' => array('Wordfence Security', 'Firewall rules may block outgoing health/log requests or protected REST endpoints.'),
            'all-in-one-wp-security-and-firewall/wp-security.php' => array('All-In-One Security', 'REST/API hardening and firewall rules may block connector routes.'),
            'disable-json-api/disable-json-api.php' => array('Disable REST API', 'Can block the plugin product/status/health REST endpoints.'),
            'disable-wp-rest-api/disable-wp-rest-api.php' => array('Disable WP REST API', 'Can block the plugin product/status/health REST endpoints.'),
            'cloudflare/cloudflare.php' => array('Cloudflare', 'Rocket Loader, WAF or cache rules may delay scripts or block signed callbacks.'),
        );

        $risks = array();
        foreach ($active as $basename) {
            $name = isset($plugins[$basename]['Name']) ? $plugins[$basename]['Name'] : $basename;
            $risk = null;
            if (isset($known[$basename])) {
                $risk = $known[$basename];
            } else {
                $lower = strtolower($basename . ' ' . $name);
                if (strpos($lower, 'cache') !== false || strpos($lower, 'optimize') !== false || strpos($lower, 'minify') !== false || strpos($lower, 'security') !== false || strpos($lower, 'firewall') !== false) {
                    $risk = array($name, 'This plugin category can affect JavaScript optimization, caching, REST access, outbound HTTP, or firewall behavior. Review exclusions if the connector has issues.');
                }
            }

            if (!$risk) {
                continue;
            }

            $risks[] = array(
                'plugin' => sanitize_text_field($risk[0]),
                'basename' => sanitize_text_field($basename),
                'risk' => sanitize_text_field($risk[1]),
                'recommendation' => 'Exclude MetisBot widget script and REST routes from optimization/cache/firewall rules when symptoms appear.',
            );
        }

        return $risks;
    }

    private function normalize_gmt_datetime($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        try {
            $dt = new DateTime($value);
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return '';
        }
    }

    private function resolve_pairing_code($options)
    {
        $server_url = isset($options['server_url']) ? $this->sanitize_server_url($options['server_url']) : '';
        $pairing_code = isset($options['pairing_code']) ? sanitize_text_field($options['pairing_code']) : '';

        if ($server_url === '' || $pairing_code === '') {
            return array('ok' => false, 'error' => 'missing_config');
        }

        $endpoint = untrailingslashit($server_url) . '/api/integrations/wordpress/pairing/resolve';
        $payload = array(
            'pairingCode' => $pairing_code,
            'siteUrl' => home_url('/'),
            'restUrl' => rest_url('metisbot/v1/'),
            'pluginVersion' => self::VERSION,
            'wordpressVersion' => get_bloginfo('version'),
            'phpVersion' => PHP_VERSION,
            'woocommerceVersion' => defined('WC_VERSION') ? WC_VERSION : null,
            'productsEndpoint' => rest_url('metisbot/v1/products'),
            'healthEndpoint' => rest_url('metisbot/v1/health'),
        );

        $response = wp_remote_post($endpoint, array(
            'timeout' => 15,
            'redirection' => 2,
            'headers' => array('Content-Type' => 'application/json; charset=utf-8', 'Accept' => 'application/json'),
            'body' => wp_json_encode($payload),
        ));

        if (is_wp_error($response)) {
            $this->log('error', 'Pairing request failed.', array('error' => $response->get_error_message()));
            return array('ok' => false, 'error' => $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['ok'])) {
            $this->log('error', 'Pairing request returned failure.', array('status' => $code, 'body' => $this->safe_substr((string) $body, 0, 500)));
            return array('ok' => false, 'error' => 'remote_failure');
        }

        $current = $this->get_options();
        $current['server_url'] = !empty($data['serverUrl']) ? $this->sanitize_server_url($data['serverUrl']) : $server_url;
        $current['api_key'] = !empty($data['apiKey']) ? sanitize_text_field($data['apiKey']) : $current['api_key'];
        $current['integration_token'] = !empty($data['integrationToken']) ? sanitize_text_field($data['integrationToken']) : $current['integration_token'];
        $current['webhook_url'] = !empty($data['webhookUrl']) ? $this->sanitize_server_url($data['webhookUrl']) : $current['webhook_url'];
        $current['remote_log_url'] = !empty($data['remoteLogUrl']) ? $this->sanitize_server_url($data['remoteLogUrl']) : $current['remote_log_url'];
        $current['remote_health_url'] = !empty($data['healthReportUrl']) ? $this->sanitize_server_url($data['healthReportUrl']) : $this->get_remote_health_url($current);
        $current['widget_enabled'] = '1';
        $remote_capabilities = !empty($data['capabilities']) && is_array($data['capabilities']) ? $data['capabilities'] : array();
        $this->apply_remote_capabilities($remote_capabilities, $current, $data);
        $remote_policy = !empty($data['connectorPolicy']) && is_array($data['connectorPolicy'])
            ? $data['connectorPolicy']
            : (!empty($data['policy']) && is_array($data['policy']) ? $data['policy'] : array());
        $this->apply_remote_policy($remote_policy, $current);
        $current['setup_completed'] = '1';
        if (!empty($current['remote_log_url'])) {
            $current['remote_logging_enabled'] = '1';
        }

        update_option(self::OPTION_NAME, $current, false);
        $this->log('info', 'Pairing completed.', array('server_url' => $current['server_url']));
        $this->start_initial_sync();
        $this->send_periodic_health_report();
        return array('ok' => true);
    }

    private function build_diagnostic_report($deep = false)
    {
        $options = $this->get_options();
        $logs = get_option(self::LOG_OPTION, array());
        if (!is_array($logs)) {
            $logs = array();
        }

        return array(
            'plugin' => array('name' => 'metisbot-ai-connector', 'version' => self::VERSION),
            'site' => array('home_url' => home_url('/'), 'site_url' => site_url('/'), 'rest_url' => rest_url('metisbot/v1/')),
            'environment' => $this->get_environment_summary(),
            'settings' => $this->redact_options($options),
            'endpoints' => array(
                'status' => rest_url('metisbot/v1/status'),
                'health' => rest_url('metisbot/v1/health'),
                'products' => rest_url('metisbot/v1/products'),
                'diagnostic' => rest_url('metisbot/v1/diagnostic'),
            ),
            'health' => $this->run_health_check((bool) $deep),
            'recent_logs' => array_slice($logs, -20),
            'generated_at_gmt' => gmdate('c'),
        );
    }

    private function redact_options($options)
    {
        $safe = is_array($options) ? $options : array();
        foreach (array('api_key', 'integration_token', 'pairing_code') as $key) {
            if (isset($safe[$key]) && $safe[$key] !== '') {
                $safe[$key] = '[redacted]';
            }
        }
        return $safe;
    }

    private function health_item($label_key, $status, $message)
    {
        return array('label' => $this->t($label_key), 'status' => $status, 'message' => (string) $message);
    }

    private function log($level, $message, $context = array(), $allow_remote = true)
    {
        $options = $this->get_options();
        $level = in_array($level, array('error', 'info', 'debug'), true) ? $level : 'error';
        if (!$this->should_log_level($level, $options['log_level'])) {
            return;
        }

        $entry = array(
            'time_gmt' => gmdate('c'),
            'level' => $level,
            'message' => sanitize_text_field((string) $message),
            'context' => $this->sanitize_log_context($context),
            'site_url' => home_url('/'),
            'plugin_version' => self::VERSION,
        );

        if ($options['local_logging_enabled'] === '1') {
            $logs = get_option(self::LOG_OPTION, array());
            if (!is_array($logs)) {
                $logs = array();
            }
            $logs[] = $entry;
            if (count($logs) > 100) {
                $logs = array_slice($logs, -100);
            }
            update_option(self::LOG_OPTION, $logs, false);
        }

        if ($allow_remote && $options['remote_logging_enabled'] === '1' && !$this->remote_log_guard) {
            $this->remote_log_guard = true;
            $payload = array(
                'event' => 'wordpress.connector.log',
                'sent_at_gmt' => gmdate('c'),
                'log' => $entry,
                'environment' => array('wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION, 'site_url' => home_url('/')),
            );
            $this->enqueue_signed_payload('remote_log', $payload);
            $this->remote_log_guard = false;
        }
    }

    private function should_log_level($level, $configured)
    {
        $weights = array('error' => 1, 'info' => 2, 'debug' => 3);
        $configured = isset($weights[$configured]) ? $configured : 'error';
        return $weights[$level] <= $weights[$configured];
    }

    private function sanitize_log_context($context)
    {
        if (!is_array($context)) {
            return array();
        }

        $safe = array();
        foreach ($context as $key => $value) {
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }
            if (preg_match('/token|secret|password|api.?key|authorization/i', $key)) {
                $safe[$key] = '[redacted]';
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $safe[$key] = is_string($value) ? $this->safe_substr(sanitize_text_field($value), 0, 500) : $value;
            } else {
                $encoded = wp_json_encode($value);
                $safe[$key] = $encoded ? $this->safe_substr($encoded, 0, 500) : '[unserializable]';
            }
        }

        return $safe;
    }

    private function safe_substr($value, $start, $length)
    {
        $value = (string) $value;
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length);
        }

        return substr($value, $start, $length);
    }

    private function get_client_ip()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return $ip;
    }
}

register_activation_hook(__FILE__, array('MetisBot_AI_Connector', 'activate'));
register_deactivation_hook(__FILE__, array('MetisBot_AI_Connector', 'deactivate'));

MetisBot_AI_Connector::instance();
