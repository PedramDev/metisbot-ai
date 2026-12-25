<?php
/**
 * Plugin Name: MetisBot AI Connector
 * Plugin URI: https://metisbot.ir/
 * Description: Adds the MetisBot AI chat assistant to your site and keeps its knowledge in sync with your WordPress content and WooCommerce catalog.
 * Version: 2.6.0
 * Author: MetisBot
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 7.4
 * WC tested up to: 11.3.1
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
    define('METISBOT_AI_CONNECTOR_VERSION', '2.6.0');
}
if (!defined('METISBOT_AI_CONNECTOR_DIR')) {
    define('METISBOT_AI_CONNECTOR_DIR', plugin_dir_path(__FILE__));
}
if (!defined('METISBOT_AI_CONNECTOR_FILE')) {
    define('METISBOT_AI_CONNECTOR_FILE', __FILE__);
}

require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-storage.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-lock.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-runtime-diagnostics.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-circuit-breaker.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-platform.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-languages.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-build-integrity.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-admin-localization.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-webhook-store.php';
require_once METISBOT_AI_CONNECTOR_DIR . 'includes/class-metisbot-ai-help-center.php';

add_action('before_woocommerce_init', function () {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

final class MetisBot_AI_Connector
{
    const VERSION = '2.6.0';
    const OPTION_NAME = 'metisbot_ai_connector_options';
    const DB_VERSION_OPTION = MetisBot_AI_Build_Integrity::DB_VERSION_OPTION;
    const PLATFORM_URL = 'https://metisbot.ir';
    const LOG_OPTION = 'metisbot_ai_connector_logs';
    /** Admin tabs that hold synchronization switches; saving one records the admin's choice (2.3.4). */
    const SYNC_SETTING_TABS = array('dashboard', 'wordpress', 'woocommerce', 'webhooks');
    /** What the first pairing may turn on, in notice order (2.3.4). */
    const AUTO_ENABLE_PARTS = array('wordpress_content', 'wordpress_taxonomies', 'woocommerce_products', 'webhooks');
    const HANDLE = 'metisbot-ai-widget-loader';
    const CRON_HOOK = 'metisbot_ai_send_product_webhook';
    const QUEUE_HOOK = 'metisbot_ai_process_http_queue';
    const HEALTH_REPORT_HOOK = 'metisbot_ai_send_health_report';
    const INITIAL_SYNC_HOOK = 'metisbot_ai_initial_sync_slice';
    const TAXONOMY_FANOUT_HOOK = 'metisbot_ai_taxonomy_fanout_slice';
    const INITIAL_SYNC_STATE_OPTION = 'metisbot_ai_initial_sync_state';
    const TAXONOMY_FANOUT_STATE_OPTION = 'metisbot_ai_taxonomy_fanout_state';
    const HEALTH_INTERVAL_SECONDS = 300;
    /**
     * metisbot-ai#16: how long after its expiry a capability/policy lease keeps the last grants the platform sent.
     * Every accepted delivery renews the lease, so an active store never gets here; a quiet store whose health
     * reports cannot get through keeps queuing its changes for a week instead of dropping them.
     */
    const LEASE_STALE_GRACE_SECONDS = 604800;
    /** Automatic health reports older than this count as late in Diagnostics (three report intervals). */
    const AUTOMATIC_HEALTH_REPORT_LATE_SECONDS = 900;
    const WEBHOOK_WORKER_HOOK = MetisBot_AI_Webhook_Store::WORKER_HOOK;
    const WEBHOOK_CLEANUP_HOOK = MetisBot_AI_Webhook_Store::CLEANUP_HOOK;
    const SETUP_REDIRECT_TRANSIENT = 'metisbot_ai_connector_setup_redirect';
    const HEALTH_TRANSIENT_PREFIX = 'metisbot_ai_health_';

    private static $instance = null;

    /** Variation ids deleted in this request (left out of their parent's payload). */
    private $variations_being_deleted = array();
    /**
     * Bug hunt 2 (BH2-P4): product ids permanently deleted in this request. wp_delete_post() deletes the product's meta
     * rows (deleted_post_meta for _price, _stock...) and WooCommerce deletes its variations AFTER before_delete_post queued
     * product.deleted; without this guard each of those hooks queued a full product snapshot that replaced the delete
     * (the queue keeps the latest event per product), so the product stayed in the MetisBot catalog.
     */
    private $products_being_deleted = array();
    /**
     * 2.6.0 (WPML, Polylang): what this request found about translations. 'before' holds a post's translation and its
     * translations' ids before it was saved; 'rebuild' the post ids to send again when the request ends.
     */
    private $language_changes = array();
    /** 2.6.0: translations of products whose price, stock or variations changed in this request, id => event to send. */
    private $product_translations_to_refresh = array();
    private $remote_log_guard = false;
    private $woocommerce_hooks_registered = false;
    /**
     * metisbot-ai#20: posts published in this request, post id => event and fingerprint of what was queued.
     * REST, importers and WP-CLI save a post's meta (Elementor data) after transition_post_status, so each one
     * is built again when the request ends and queued again only if its text changed.
     */
    private $deferred_content_rebuilds = array();
    /**
     * Page caches asked to clear in this request because what the widget embeds changed (cache ids), or null when
     * nothing changed. handle_admin_actions() turns it into the «clear your CDN» notice.
     */
    private $widget_cache_purged = null;
    /** Re-entry guard: logging from the purge reads the options, which may persist them again. */
    private $widget_cache_purge_running = false;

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
        add_action('init', array($this, 'maybe_finalize_database_version'), 22);
        add_action('init', array($this, 'ensure_initial_sync_schedule'), 23);
        add_action('init', array($this, 'ensure_taxonomy_fanout_schedule'), 24);

        add_action('wp_enqueue_scripts', array($this, 'enqueue_widget'));
        add_filter('script_loader_tag', array($this, 'filter_widget_script_tag'), 10, 3);
        add_shortcode('metisbot_widget', array($this, 'shortcode_widget'));
        // 2.4.0: the bot's help center on this site's own domain ([metisbot_help], <page>/c/..., <page>/a/...).
        MetisBot_AI_Help_Center::register(array($this, 'help_center_options'));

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
        // 2.6.0: translations. Polylang and WPML save a post's language after WordPress and WooCommerce announce the
        // save, so an item whose language or translation group changed is sent again when the request ends. Without
        // these plugins the hooks never fire, or find no language.
        add_action('pre_post_update', array($this, 'remember_post_translation'), 5, 1);
        add_action('before_delete_post', array($this, 'remember_post_translation'), 5, 1);
        add_action('add_term_relationship', array($this, 'remember_polylang_relation'), 5, 3);
        add_action('delete_term_relationships', array($this, 'remember_polylang_relation'), 5, 3);
        add_action('edit_terms', array($this, 'remember_polylang_group'), 5, 2);
        add_action('pre_delete_term', array($this, 'remember_polylang_group'), 5, 2);
        add_action('pll_save_post', array($this, 'handle_polylang_post_saved'), 20, 1);
        add_action('pll_save_term', array($this, 'handle_polylang_term_saved'), 20, 2);
        add_action('wpml_translation_update', array($this, 'handle_wpml_translation_update'), 20, 1);
        add_action(self::HEALTH_REPORT_HOOK, array($this, 'sync_when_languages_changed'), 5);
        add_action(self::QUEUE_HOOK, array($this, 'process_queued_http_job'), 10, 1);
        add_action(self::HEALTH_REPORT_HOOK, array($this, 'send_periodic_health_report'));
        add_action(self::WEBHOOK_WORKER_HOOK, array($this, 'run_webhook_worker'));
        add_action(self::WEBHOOK_CLEANUP_HOOK, array($this, 'cleanup_webhook_logs'));
    }

    /**
     * Kept for the init hook contract. Admin text comes from the built-in language packs
     * (MetisBot_AI_Admin_Localization), and WordPress loads any translation of the plugin
     * header itself, so there is no gettext catalog to load (WordPress 4.6+).
     */
    public function load_textdomain()
    {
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
        // 2.3.4 (gap 9): WooCommerce writes order stock (checkout, cancellation, refund restock, order item edits) through
        // wc_update_product_stock(), whose data store runs a direct SQL UPDATE on _stock: no *_post_meta hook fires for it.
        // These two actions fire after every such write (and after admin/REST stock edits), once per product or variation
        // whose stock changed, so woocommerce_reduce_order_stock / _restore_order_stock add nothing on top of them.
        add_action('woocommerce_product_set_stock', array($this, 'schedule_product_stock_webhook'), 20, 1);
        add_action('woocommerce_variation_set_stock', array($this, 'schedule_product_stock_webhook'), 20, 1);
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
        return $this->ensure_single_cron_event(self::HEALTH_REPORT_HOOK, 60);
    }

    public function ensure_webhook_worker_schedule()
    {
        if (!class_exists('MetisBot_AI_Webhook_Store')) {
            return false;
        }
        return MetisBot_AI_Webhook_Store::schedule_events();
    }

    private function ensure_single_cron_event($hook, $delay_seconds)
    {
        if (!function_exists('wp_get_scheduled_event')) {
            return false;
        }

        $event = wp_get_scheduled_event($hook);

        // Previous 1.4.x builds used a recurring custom 300-second schedule.
        // Some hardened sites can lose the custom interval during WP-Cron reschedule,
        // which produces invalid_schedule errors. Convert those old events to
        // one-shot self-rescheduling events.
        if ($event && !empty($event->schedule)) {
            $cleared = wp_clear_scheduled_hook($hook);
            if ($cleared === false || is_wp_error($cleared)) {
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::increment('scheduler_failures');
                }
                return false;
            }
            $event = false;
        }

        if (!$event) {
            $scheduled = wp_schedule_single_event(time() + max(30, absint($delay_seconds)), $hook);
            if ($scheduled === false || is_wp_error($scheduled)) {
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::increment('scheduler_failures');
                }
                return false;
            }
        }
        return true;
    }

    public function maybe_install_webhook_tables()
    {
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::maybe_install();
        }
    }

    public function maybe_finalize_database_version()
    {
        if (!class_exists('MetisBot_AI_Webhook_Store')) {
            return;
        }
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            return false;
        }
        $schema_version_raw = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY, '');
        $schema_version = is_scalar($schema_version_raw) ? trim((string) $schema_version_raw) : '';
        if ($schema_version !== MetisBot_AI_Webhook_Store::DB_VERSION) {
            return false;
        }
        $db_version_raw = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY, '');
        $db_version = is_scalar($db_version_raw) ? trim((string) $db_version_raw) : '';
        if ($db_version !== self::VERSION) {
            if ($db_version !== '' && version_compare($db_version, '2.3.2', '<') && !$this->restore_basic_variation_event_option()) {
                return false;
            }
            if (!$this->keep_sync_choices_on_upgrade($db_version)) {
                return false;
            }
            return MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY, self::VERSION);
        }
        return true;
    }

    /**
     * 2.3.2: up to 2.3.1 the Synchronization tab locked "Variation changes" behind WooCommerce Pro, so saving that tab
     * on a WooCommerce Basic plan stored the event as off although the site owner never had the choice. The platform
     * syncs variations with WooCommerce Basic, so such a site gets the default (on) back once, when it updates.
     * A site with WooCommerce Pro could choose, and a site whose MetisBot panel turns variations off keeps it off.
     */
    private function restore_basic_variation_event_option()
    {
        $options = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array());
        if (!is_array($options) || !isset($options['webhook_event_variation_changed']) || $options['webhook_event_variation_changed'] !== '0') {
            return true;
        }
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        if ((isset($capabilities['woocommerce_pro']) && $capabilities['woocommerce_pro'] === true)
            || !isset($policy['variation_changed_enabled']) || $policy['variation_changed_enabled'] !== true) {
            return true;
        }
        $options['webhook_event_variation_changed'] = '1';
        return $this->persist_option_verified(self::OPTION_NAME, $options, false);
    }

    /**
     * Bug hunt 3 (16 Dec 2026), owner decision of 15 Dec: the first pairing turns on the synchronization switches the
     * plan grants only where the admin never chose them; a choice is never overridden. Before 2.3.4 the plugin did not
     * record that an admin saved a synchronization tab (sync_settings_saved), so on a site updated from an older version
     * that was never paired, switches saved off cannot be told from untouched ones. Such a site keeps its switches as
     * they are, as before 2.3.4 (nothing turns on by itself); a new install still gets the first-pairing switches.
     */
    private static function sync_choices_kept_from_before_2_3_4($options, $db_version)
    {
        $db_version = is_scalar($db_version) ? trim((string) $db_version) : '';
        if (!is_array($options) || $db_version === '' || version_compare($db_version, '2.3.4', '>=')) {
            return $options;
        }
        if ((isset($options['setup_completed']) && $options['setup_completed'] === '1')
            || (isset($options['sync_settings_saved']) && $options['sync_settings_saved'] === '1')) {
            return $options;
        }
        $options['sync_settings_saved'] = '1';
        return $options;
    }

    private function keep_sync_choices_on_upgrade($db_version)
    {
        $options = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array());
        if (!is_array($options) || empty($options)) {
            return true;
        }
        $kept = self::sync_choices_kept_from_before_2_3_4($options, $db_version);
        return $kept === $options ? true : $this->persist_option_verified(self::OPTION_NAME, $kept, false);
    }

    /**
     * Bug hunt 3 (16 Dec 2026): WordPress core's sanitize_textarea_field() removes every percent-encoded octet (%D9),
     * so a Persian product URL copied from the address bar (/product/%D9%85.../) was saved as /product, which hid the
     * widget on every product page. Each line is percent-decoded first when the result is valid UTF-8 without control
     * characters (the compare decodes both sides anyway, row 47); any other line is left for the sanitizer as it is.
     */
    private function decode_excluded_paths_input($raw)
    {
        $raw = (string) $raw;
        if (strpos($raw, '%') === false) {
            return $raw;
        }
        $lines = preg_split('/(\r\n|\r|\n)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($lines as $i => $line) {
            if ($line === '' || !preg_match('/%[0-9A-Fa-f]{2}/', $line)) {
                continue;
            }
            $decoded = rawurldecode($line);
            if (preg_match('//u', $decoded) === 1 && !preg_match('/[\x00-\x1F\x7F]/', $decoded)) {
                $lines[$i] = $decoded;
            }
        }
        return implode('', $lines);
    }

    public static function activate()
    {
        if (!class_exists('MetisBot_AI_Storage') || MetisBot_AI_Storage::maybe_install() === false) {
            return false;
        }
        $options = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array());
        if (!is_array($options)) {
            $options = array();
        }

        $options = array_merge(self::default_options(), $options);
        unset($options['server_url']);
        foreach (array('webhook_url', 'remote_log_url', 'remote_health_url') as $endpoint_key) {
            if (!empty($options[$endpoint_key])) {
                $canonical_endpoint = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::endpoint($options[$endpoint_key]) : '';
                $options[$endpoint_key] = $canonical_endpoint !== '' ? $canonical_endpoint : '';
            }
        }
        $integration_token = isset($options['integration_token']) && is_scalar($options['integration_token']) ? trim((string) $options['integration_token']) : '';
        if ($integration_token === '') {
            $options['integration_token'] = self::generate_token();
        } else {
            $options['integration_token'] = $integration_token;
        }

        // Bug hunt 3: reactivating a site updated from before 2.3.4 must not skip the guard that the version check runs.
        $options = self::sync_choices_kept_from_before_2_3_4($options, MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY, ''));
        if (!MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, $options)) {
            return false;
        }

        if (class_exists('MetisBot_AI_Webhook_Store')) {
            $store_installed = MetisBot_AI_Webhook_Store::maybe_install();
            if ($store_installed === false) {
                return false;
            }
            $schema_version_raw = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::WEBHOOK_DB_VERSION_KEY, '');
            $schema_version = is_scalar($schema_version_raw) ? trim((string) $schema_version_raw) : '';
            if ($schema_version !== MetisBot_AI_Webhook_Store::DB_VERSION) {
                return false;
            }
            if (!MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::PLUGIN_DB_VERSION_KEY, self::VERSION)) {
                return false;
            }
        }

        // Reactivated with a configured widget: cached pages were stored without it while the plugin was off.
        self::purge_page_cache_for_stored_widget($options);

        // Bug hunt 5 C1 (WordPress.org guideline): no setup redirect after a bulk or WP-CLI activation.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; WordPress core verified the activation request.
        $metisbot_ai_bulk_activation = isset($_GET['activate-multi']) || (defined('WP_CLI') && WP_CLI);
        if (!$metisbot_ai_bulk_activation && !MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY, '1', 60)) { return false; }
        wp_clear_scheduled_hook(self::HEALTH_REPORT_HOOK);
        $health_scheduled = self::instance()->ensure_health_report_schedule();
        $store_scheduled = true;
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            $store_scheduled = MetisBot_AI_Webhook_Store::schedule_events();
        }
        return $health_scheduled && $store_scheduled;
    }

    public static function deactivate()
    {
        // Deactivated: cached pages would keep loading the widget for visitors although the plugin is off.
        if (class_exists('MetisBot_AI_Storage')) {
            self::purge_page_cache_for_stored_widget(MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array()));
        }
        // Bug hunt 5 C1: jobs queued in WooCommerce's Action Scheduler (with their payloads) go too.
        if (function_exists('as_unschedule_all_actions')) {
            foreach (array(self::CRON_HOOK, self::QUEUE_HOOK) as $metisbot_ai_as_hook) {
                as_unschedule_all_actions($metisbot_ai_as_hook, array(), 'metisbot-ai');
            }
        }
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

    /** Activation and deactivation: clears page caches when the stored configuration embeds the widget. */
    private static function purge_page_cache_for_stored_widget($options)
    {
        try {
            $connector = self::instance();
            if ($connector->widget_embed_signature(is_array($options) ? $options : array()) === '') {
                return false;
            }
            $connector->purge_widget_page_cache();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function uninstall()
    {
        self::deactivate();
        if (class_exists('MetisBot_AI_Lock')) {
            MetisBot_AI_Lock::delete_all();
        }
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            MetisBot_AI_Webhook_Store::unschedule_events();
        }
        if (class_exists('MetisBot_AI_Storage')) {
            MetisBot_AI_Storage::uninstall();
        }
    }

    public static function default_options()
    {
        return array(
            'ui_language'              => 'auto',
            'widget_enabled'           => '0',
            'pairing_code'            => '',
            'setup_completed'         => '0',
            'sync_settings_saved'     => '0',
            'api_key'                  => '',
            'load_mode'                => 'global',
            'anti_optimization_attrs'  => '1',
            'exclude_cart'             => '0',
            'exclude_checkout'         => '1',
            'exclude_my_account'       => '0',
            'excluded_paths'           => '',
            'wordpress_sync_enabled'   => '0',
            'wordpress_taxonomy_sync_enabled' => '0',
            // 2.6.0, WPML and Polylang sites: '' = posts and pages of every language, or "fa,en" (see MetisBot_AI_Languages).
            'content_languages'        => '',
            'woo_endpoint_enabled'     => '0',
            'integration_token'        => '',
            'integration_account_id'   => '',
            'woo_include_unpublished'  => '0',
            'webhook_enabled'          => '0',
            'webhook_url'              => '',
            'local_logging_enabled'    => '1',
            'remote_logging_enabled'   => '0',
            'remote_log_url'           => '',
            'remote_health_url'        => '',
            'last_health_report_gmt'   => '',
            'last_automatic_health_report_gmt' => '',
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
                // Contacts (owner approval 22 Dec 2026): both are off until MetisBot's panel turns them on.
                'contact_orders_enabled' => false,
                'recognize_logged_in_users_enabled' => false,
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
        $options = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array()) : array();
        if (!is_array($options)) {
            $options = array();
        }

        $defaults = self::default_options();
        $options = array_merge($defaults, $options);
        $changed = false;

        foreach (array('capabilities', 'remote_policy') as $structured_key) {
            $raw_structured = isset($options[$structured_key]) && is_array($options[$structured_key]) ? $options[$structured_key] : array();
            $safe_structured = $defaults[$structured_key];
            foreach (array_keys($safe_structured) as $allowed_key) {
                if (array_key_exists($allowed_key, $raw_structured) && (is_scalar($raw_structured[$allowed_key]) || is_bool($raw_structured[$allowed_key]) || $raw_structured[$allowed_key] === null)) {
                    $safe_structured[$allowed_key] = $raw_structured[$allowed_key];
                }
            }
            if ($options[$structured_key] !== $safe_structured) {
                $options[$structured_key] = $safe_structured;
                $changed = true;
            }
        }
        $safe_platform_status = $this->sanitize_platform_status(isset($options['last_platform_status']) && is_array($options['last_platform_status']) ? $options['last_platform_status'] : array());
        if ($options['last_platform_status'] !== $safe_platform_status) {
            $options['last_platform_status'] = $safe_platform_status;
            $changed = true;
        }
        foreach (array('server_url', 'delta_sync_window_minutes') as $legacy_key) {
            if (array_key_exists($legacy_key, $options)) {
                unset($options[$legacy_key]);
                $changed = true;
            }
        }

        // Legacy endpoint values may only target the canonical MetisBot origin.
        // Invalid historical/custom hosts are discarded instead of being retried.
        foreach (array('webhook_url', 'remote_log_url', 'remote_health_url') as $endpoint_key) {
            if (empty($options[$endpoint_key])) {
                continue;
            }
            $canonical_endpoint = $this->sanitize_platform_endpoint($options[$endpoint_key]);
            if ($canonical_endpoint === '') {
                $options[$endpoint_key] = '';
                $changed = true;
            } elseif ($canonical_endpoint !== $options[$endpoint_key]) {
                $options[$endpoint_key] = $canonical_endpoint;
                $changed = true;
            }
        }

        if ($changed) {
            $this->persist_option_verified(self::OPTION_NAME, $options, false);
        }
        return $options;
    }

    /** Persist a legacy-named internal value into canonical Metis tables. */
    private function persist_option_verified($name, $value, $autoload = false)
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return false;
        }
        $missing = new stdClass();
        $current = $missing;
        $ok = false;
        if ($name === self::OPTION_NAME) {
            $current = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, $missing);
            $ok = $current !== $missing && $current === $value
                ? true
                : MetisBot_AI_Storage::set_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, $value);
            // Every write of the connector options goes through here (pairing, the widget tab, the setup tab,
            // platform updates), so this is the one place that notices when cached pages embed a stale widget.
            if ($ok && $current !== $value) {
                $this->purge_page_cache_if_widget_changed($current === $missing ? array() : $current, $value);
            }
        } elseif ($name === self::LOG_OPTION) {
            $current = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, $missing);
            $ok = $current !== $missing && $current === $value
                ? true
                : MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, $value);
        } elseif ($name === self::INITIAL_SYNC_STATE_OPTION) {
            $current = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, $missing);
            $ok = $current !== $missing && $current === $value
                ? true
                : MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, $value);
        } elseif ($name === self::TAXONOMY_FANOUT_STATE_OPTION) {
            $current = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY, $missing);
            $ok = $current !== $missing && $current === $value
                ? true
                : MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY, $value);
        }
        if (!$ok && class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
        }
        return $ok;
    }

    private function delete_option_verified($name)
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return false;
        }
        if ($name === self::LOG_OPTION) {
            return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY);
        }
        if ($name === self::INITIAL_SYNC_STATE_OPTION) {
            return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY);
        }
        if ($name === self::TAXONOMY_FANOUT_STATE_OPTION) {
            return MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY);
        }
        if ($name === self::OPTION_NAME) {
            return MetisBot_AI_Storage::delete_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY);
        }
        return false;
    }

    private function schedule_wp_single_event_verified($hook, $args = array(), $delay = 5)
    {
        $args = is_array($args) ? $args : array();
        if (wp_next_scheduled($hook, $args)) {
            return true;
        }
        return wp_schedule_single_event(time() + max(0, absint($delay)), $hook, $args) !== false;
    }

    private function initial_sync_state_needs_run($state)
    {
        return is_array($state) && !empty($state) && (
            empty($state['content_done'])
            || empty($state['product_done'])
            || empty($state['taxonomy_done'])
            || !empty($state['completion_pending'])
        );
    }

    public function ensure_initial_sync_schedule()
    {
        $state = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
        if (!$this->initial_sync_state_needs_run($state)) {
            return true;
        }
        $ok = $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 5);
        if (!$ok) {
            $this->log('error', 'Initial synchronization recovery scheduling failed; durable state remains pending.', array(), false);
        }
        return $ok;
    }

    private function taxonomy_fanout_key($taxonomy, $term_id)
    {
        return sanitize_key((string) $taxonomy) . ':' . absint($term_id);
    }

    private function get_taxonomy_fanout_state()
    {
        $raw = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::TAXONOMY_FANOUT_STATE_KEY, array());
        if (!is_array($raw)) {
            return array();
        }
        $safe = array();
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $taxonomy = isset($entry['taxonomy']) && is_scalar($entry['taxonomy']) ? sanitize_key((string) $entry['taxonomy']) : '';
            $term_id = isset($entry['term_id']) && is_scalar($entry['term_id']) ? absint($entry['term_id']) : 0;
            $page = isset($entry['page']) && is_scalar($entry['page']) ? max(1, absint($entry['page'])) : 1;
            if ($taxonomy === '' || !$term_id) {
                continue;
            }
            $safe[$this->taxonomy_fanout_key($taxonomy, $term_id)] = array(
                'taxonomy' => $taxonomy,
                'term_id' => $term_id,
                'page' => $page,
                'updated_at_gmt' => isset($entry['updated_at_gmt']) && is_scalar($entry['updated_at_gmt']) ? sanitize_text_field((string) $entry['updated_at_gmt']) : '',
            );
        }
        return $safe;
    }

    private function persist_taxonomy_fanout_item($taxonomy, $term_id, $page)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        $page = max(1, absint($page));
        if ($taxonomy === '' || !$term_id) {
            return false;
        }
        $state = $this->get_taxonomy_fanout_state();
        $state[$this->taxonomy_fanout_key($taxonomy, $term_id)] = array(
            'taxonomy' => $taxonomy,
            'term_id' => $term_id,
            'page' => $page,
            'updated_at_gmt' => gmdate('c'),
        );
        return $this->persist_option_verified(self::TAXONOMY_FANOUT_STATE_OPTION, $state, false);
    }

    private function remove_taxonomy_fanout_item($taxonomy, $term_id)
    {
        $state = $this->get_taxonomy_fanout_state();
        $key = $this->taxonomy_fanout_key($taxonomy, $term_id);
        if (!isset($state[$key])) {
            return true;
        }
        unset($state[$key]);
        if (empty($state)) {
            return $this->delete_option_verified(self::TAXONOMY_FANOUT_STATE_OPTION);
        }
        return $this->persist_option_verified(self::TAXONOMY_FANOUT_STATE_OPTION, $state, false);
    }

    public function ensure_taxonomy_fanout_schedule()
    {
        $all_ok = true;
        foreach ($this->get_taxonomy_fanout_state() as $entry) {
            $args = array($entry['taxonomy'], $entry['term_id'], $entry['page']);
            if (!$this->schedule_wp_single_event_verified(self::TAXONOMY_FANOUT_HOOK, $args, 5)) {
                $all_ok = false;
            }
        }
        if (!$all_ok) {
            $this->log('error', 'Taxonomy fanout recovery scheduling failed; durable checkpoints remain pending.', array(), false);
        }
        return $all_ok;
    }

    private function capability_enabled($key, $options = null)
    {
        $allowed = array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking', 'auto_learning');
        if (!is_string($key) || !in_array($key, $allowed, true)) {
            return false;
        }
        $options = $options ? $options : $this->get_options();
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        if (!isset($capabilities[$key]) || $capabilities[$key] !== true) {
            return false;
        }

        return self::lease_usable(self::lease_state($capabilities));
    }

    private function capability_lease_expired($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $has_enabled_capability = false;
        foreach (array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking', 'auto_learning') as $key) {
            if (isset($capabilities[$key]) && $capabilities[$key] === true) {
                $has_enabled_capability = true;
                break;
            }
        }
        if (!$has_enabled_capability) {
            return false;
        }
        // metisbot-ai#16: "expired" here means out of date (not renewed within its lease). The last grants stay
        // usable for LEASE_STALE_GRACE_SECONDS; capability_enabled() says whether they still apply.
        return self::lease_state($capabilities) !== 'fresh';
    }

    private function remote_policy_enabled($key, $options = null)
    {
        $allowed = array(
            'master_enabled', 'wordpress_content_enabled', 'wordpress_taxonomies_enabled', 'woocommerce_products_enabled',
            'product_created_enabled', 'product_updated_enabled', 'product_deleted_enabled', 'price_changed_enabled',
            'stock_changed_enabled', 'product_url_changed_enabled', 'variation_changed_enabled', 'taxonomy_changed_enabled',
            'related_changed_enabled', 'contact_orders_enabled', 'recognize_logged_in_users_enabled'
        );
        if (!is_string($key) || !in_array($key, $allowed, true)) {
            return false;
        }
        $options = $options ? $options : $this->get_options();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        if (!isset($policy['master_enabled']) || $policy['master_enabled'] !== true || !isset($policy[$key]) || $policy[$key] !== true) {
            return false;
        }

        return self::lease_usable(self::lease_state($policy));
    }

    private function remote_policy_lease_expired($options = null)
    {
        $options = $options ? $options : $this->get_options();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        if (!isset($policy['master_enabled']) || $policy['master_enabled'] !== true) {
            return false;
        }
        return self::lease_state($policy) !== 'fresh';
    }

    /** True when a granted capability or the enabled policy has a lease that no longer applies (expired or unreadable). */
    private function plan_lease_unusable($options)
    {
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        return ($this->capability_lease_expired($options) && !self::lease_usable(self::lease_state($capabilities)))
            || ($this->remote_policy_lease_expired($options) && !self::lease_usable(self::lease_state($policy)));
    }

    /**
     * State of a stored capability or connector-policy lease (metisbot-ai#16), shared with the webhook store:
     * - "fresh": within its lease, as issued by the last health/pairing answer or renewed by an accepted delivery;
     * - "stale": past it, but less than LEASE_STALE_GRACE_SECONDS ago: the last grants still apply, so changes are
     *   queued and delivered (the platform still drops what the plan does not allow);
     * - "expired": stale for longer than the grace period: fails closed;
     * - "invalid": never issued or unreadable: fails closed.
     */
    public static function lease_state($lease, $now = null)
    {
        $now = is_int($now) ? $now : time();
        $lease = is_array($lease) ? $lease : array();
        $expires = self::parse_lease_expiry(isset($lease['expires_at_gmt']) ? $lease['expires_at_gmt'] : '');
        if ($expires === false) {
            return 'invalid';
        }
        if ($expires < $now) {
            // Only a lease past its expiry reads the delivery evidence, so a fresh lease costs no query.
            $accepted = self::platform_accepted_at();
            if ($accepted > 0 && $accepted <= $now + 300) {
                $refresh = isset($lease['refresh_after_seconds']) && is_scalar($lease['refresh_after_seconds']) ? absint($lease['refresh_after_seconds']) : 300;
                $expires = max($expires, $accepted + self::lease_seconds_for_refresh($refresh));
            }
        }
        if ($expires >= $now) {
            return 'fresh';
        }
        return ($now - $expires) <= self::LEASE_STALE_GRACE_SECONDS ? 'stale' : 'expired';
    }

    public static function lease_usable($state)
    {
        return $state === 'fresh' || $state === 'stale';
    }

    /** Lease length the platform's refresh interval implies (6 refreshes, between 15 minutes and one day). */
    public static function lease_seconds_for_refresh($refresh_after_seconds)
    {
        $refresh = min(3600, max(60, absint($refresh_after_seconds)));
        return min(DAY_IN_SECONDS, max(15 * MINUTE_IN_SECONDS, $refresh * 6));
    }

    /**
     * Records that the platform accepted a signed request just now (a webhook delivered without a drop reason, or a
     * health/log report answered 2xx). This renews the capability and policy leases (metisbot-ai#16), so they no
     * longer depend on the health report alone. Written at most once a minute.
     */
    public static function record_platform_accepted()
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return false;
        }
        $now = time();
        $last = self::platform_accepted_at();
        if ($last > 0 && $last <= $now && ($now - $last) < 60) {
            return true;
        }
        $connector = self::instance();
        $was_unusable = $connector->plan_lease_unusable($connector->get_options());
        if (!MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::PLATFORM_ACCEPTED_KEY, $now)) {
            return false;
        }
        if ($was_unusable) {
            // Back from an expired lease: changes made meanwhile were not queued, so synchronize everything again.
            $options = $connector->get_options();
            if (!$connector->plan_lease_unusable($options)) {
                $connector->start_initial_sync_if_sync_enabled($options);
            }
        }
        return true;
    }

    /** Unix time of the last platform acceptance, or 0. */
    public static function platform_accepted_at()
    {
        if (!class_exists('MetisBot_AI_Storage')) {
            return 0;
        }
        $value = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::PLATFORM_ACCEPTED_KEY, 0);
        return is_scalar($value) && is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private function remote_lease_expiry_timestamp($value)
    {
        return self::parse_lease_expiry($value);
    }

    private static function parse_lease_expiry($value)
    {
        if (!is_scalar($value)) {
            return false;
        }
        $value = trim((string) $value);
        if ($value === '' || strpos($value, "\0") !== false) {
            return false;
        }

        $formats = array('Y-m-d H:i:s', DateTime::ATOM, 'Y-m-d\TH:i:s\Z');
        foreach ($formats as $format) {
            $timezone = $format === 'Y-m-d H:i:s' || $format === 'Y-m-d\TH:i:s\Z' ? new DateTimeZone('UTC') : null;
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone ?: null);
            $errors = DateTimeImmutable::getLastErrors();
            $valid = $dt instanceof DateTimeImmutable && (!is_array($errors) || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0));
            if ($valid) {
                return $dt->getTimestamp();
            }
        }
        return false;
    }

    private function sanitize_remote_policy($data)
    {
        $data = is_array($data) ? $data : array();
        $read_scalar = static function ($camel, $pascal, $default = null) use ($data) {
            if (array_key_exists($camel, $data) && is_scalar($data[$camel])) {
                return $data[$camel];
            }
            if (array_key_exists($pascal, $data) && is_scalar($data[$pascal])) {
                return $data[$pascal];
            }
            return $default;
        };
        $read_bool = static function ($camel, $pascal) use ($read_scalar) {
            $value = $read_scalar($camel, $pascal, false);
            if (is_bool($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value)) {
                return ((int) $value) === 1;
            }
            if (is_string($value)) {
                return in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
            }
            return false;
        };

        $refresh_value = $read_scalar('refreshAfterSeconds', 'RefreshAfterSeconds', 300);
        $refresh = min(3600, max(60, absint($refresh_value)));
        $issued_value = $read_scalar('issuedAtUtc', 'IssuedAtUtc', gmdate('c'));
        $version_value = $read_scalar('version', 'Version', 0);
        $lease_seconds = self::lease_seconds_for_refresh($refresh);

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
            'taxonomy_changed_enabled' => $read_bool('wooCommerceTaxonomyChangedEnabled', 'WooCommerceTaxonomyChangedEnabled'),
            'related_changed_enabled' => $read_bool('relatedChangedEnabled', 'RelatedChangedEnabled'),
            'contact_orders_enabled' => $read_bool('contactOrdersEnabled', 'ContactOrdersEnabled'),
            'recognize_logged_in_users_enabled' => $read_bool('recognizeLoggedInUsersEnabled', 'RecognizeLoggedInUsersEnabled'),
            'issued_at_gmt' => sanitize_text_field((string) $issued_value),
            'expires_at_gmt' => gmdate('Y-m-d H:i:s', time() + $lease_seconds),
            'refresh_after_seconds' => $refresh,
            'version' => absint($version_value),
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
        return isset($options['integration_token']) && is_scalar($options['integration_token']) && trim((string) $options['integration_token']) !== ''
            && isset($options['webhook_url']) && is_scalar($options['webhook_url']) && trim((string) $options['webhook_url']) !== ''
            && $this->sanitize_platform_endpoint($options['webhook_url']) !== '';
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

        if ($after_effective['wordpress_content']
            && MetisBot_AI_Languages::learned_languages($before['content_languages']) !== MetisBot_AI_Languages::learned_languages($after['content_languages'])) {
            return true;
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
        $read_scalar = static function ($camel, $pascal, $default = null) use ($data) {
            if (array_key_exists($camel, $data) && is_scalar($data[$camel])) {
                return $data[$camel];
            }
            if (array_key_exists($pascal, $data) && is_scalar($data[$pascal])) {
                return $data[$pascal];
            }
            return $default;
        };
        $read_bool = static function ($camel, $pascal) use ($read_scalar) {
            $value = $read_scalar($camel, $pascal, false);
            if (is_bool($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value)) {
                return ((int) $value) === 1;
            }
            if (is_string($value)) {
                return in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
            }
            return false;
        };

        $refresh_value = $read_scalar('refreshAfterSeconds', 'RefreshAfterSeconds', 300);
        $refresh = min(3600, max(60, absint($refresh_value)));
        $issued_value = $read_scalar('issuedAtUtc', 'IssuedAtUtc', gmdate('c'));
        $lease_seconds = self::lease_seconds_for_refresh($refresh);

        return array(
            'wordpress_content' => $read_bool('wordPressContentEnabled', 'WordPressContentEnabled'),
            'woocommerce_basic' => $read_bool('wooCommerceBasicEnabled', 'WooCommerceBasicEnabled'),
            'woocommerce_pro' => $read_bool('wooCommerceProEnabled', 'WooCommerceProEnabled'),
            'woocommerce_order_tracking' => $read_bool('wooCommerceOrderTrackingEnabled', 'WooCommerceOrderTrackingEnabled'),
            'auto_learning' => $read_bool('autoLearningEnabled', 'AutoLearningEnabled'),
            'issued_at_gmt' => sanitize_text_field((string) $issued_value),
            'expires_at_gmt' => gmdate('Y-m-d H:i:s', time() + $lease_seconds),
            'refresh_after_seconds' => $refresh,
        );
    }

    private function apply_remote_capabilities($data, &$options, $legacy = array())
    {
        $previous = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        if (!is_array($data) || empty($data)) {
            $legacy_bool = static function ($key) use ($legacy) {
                if (!array_key_exists($key, $legacy) || !is_scalar($legacy[$key])) {
                    return false;
                }
                $value = $legacy[$key];
                if (is_bool($value)) {
                    return $value;
                }
                if (is_int($value) || is_float($value)) {
                    return ((int) $value) === 1;
                }
                return is_string($value) && in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
            };
            $data = array(
                'wordPressContentEnabled' => $legacy_bool('wordPressAddonEnabled'),
                'wooCommerceBasicEnabled' => $legacy_bool('wooCommerceAddonEnabled'),
                'wooCommerceProEnabled' => $legacy_bool('wooCommerceProAddonEnabled'),
                'wooCommerceOrderTrackingEnabled' => $legacy_bool('wooCommerceOrderTrackingEnabled'),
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
            // 2.1: variations travel inside their parent product with WooCommerce Basic; only related products are Pro.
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
        $language = isset($options['ui_language']) && is_scalar($options['ui_language']) ? (string) $options['ui_language'] : 'auto';
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $supported = self::admin_languages();

        // A Persian WordPress administration always receives the complete built-in
        // Persian manager UI.
        if (strpos(strtolower((string) $locale), 'fa') === 0) {
            return 'fa';
        }

        if (in_array($language, $supported, true)) {
            return $language;
        }

        $from_locale = class_exists('MetisBot_AI_Admin_Localization')
            ? MetisBot_AI_Admin_Localization::language_for_locale($locale)
            : '';
        return $from_locale !== '' ? $from_locale : 'en';
    }

    /** Admin languages the connector offers (the MetisBot platform languages). */
    private static function admin_languages()
    {
        return class_exists('MetisBot_AI_Admin_Localization')
            ? MetisBot_AI_Admin_Localization::LANGUAGES
            : array('en', 'fa');
    }

    private function is_rtl_language($language)
    {
        $rtl = class_exists('MetisBot_AI_Admin_Localization') ? MetisBot_AI_Admin_Localization::RTL_LANGUAGES : array('fa');
        return in_array($language, $rtl, true);
    }

    private function t($key, $args = array())
    {
        $strings = class_exists('MetisBot_AI_Admin_Localization')
            ? MetisBot_AI_Admin_Localization::catalog()
            : array('en' => array(), 'fa' => array(), 'fr' => array());

        $lang = $this->current_language();
        $text = isset($strings[$lang][$key]) ? $strings[$lang][$key] : (isset($strings['en'][$key]) ? $strings['en'][$key] : $key);
        $text = apply_filters('metisbot_ai_translation', $text, $key, $lang);

        if (!empty($args)) {
            $text = vsprintf($text, $args);
        }

        return $text;
    }








    private function sanitize_platform_endpoint($url, $fallback_path = '')
    {
        return class_exists('MetisBot_AI_Platform')
            ? MetisBot_AI_Platform::endpoint($url, $fallback_path)
            : '';
    }

    private function rest_scalar_param($request, $key, $default = '')
    {
        if (!is_object($request) || !method_exists($request, 'get_param')) {
            return $default;
        }
        $value = $request->get_param($key);
        return is_scalar($value) ? $value : $default;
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
        $scalar = static function ($key, $default = '') use ($input) {
            return array_key_exists($key, $input) && is_scalar($input[$key]) ? $input[$key] : $default;
        };
        $checked = static function ($key) use ($scalar) {
            $value = $scalar($key, '');
            if (is_bool($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value)) {
                return ((int) $value) === 1;
            }
            return is_string($value) && in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
        };
        $integer = static function ($key, $default) use ($scalar) {
            return absint($scalar($key, $default));
        };

        if ($tab === 'dashboard') {
            $has_push_capability = (
                $this->capability_enabled('wordpress_content', $output)
                || $this->capability_enabled('woocommerce_basic', $output)
            ) && $this->remote_policy_enabled('master_enabled', $output);
            $output['webhook_enabled'] = $has_push_capability && $checked('webhook_enabled') ? '1' : '0';
        }

        if ($tab === 'setup') {
            $output['pairing_code'] = sanitize_text_field((string) $scalar('pairing_code', $output['pairing_code']));
        }

        if ($tab === 'widget') {
            $output['widget_enabled'] = $checked('widget_enabled') ? '1' : '0';
            $output['api_key'] = sanitize_text_field((string) $scalar('api_key', ''));
            $output['load_mode'] = $scalar('load_mode', 'global') === 'shortcode' ? 'shortcode' : 'global';
            $output['anti_optimization_attrs'] = $checked('anti_optimization_attrs') ? '1' : '0';
            if ($this->is_woocommerce_active()) {
                $output['exclude_cart'] = $checked('exclude_cart') ? '1' : '0';
                $output['exclude_checkout'] = $checked('exclude_checkout') ? '1' : '0';
                $output['exclude_my_account'] = $checked('exclude_my_account') ? '1' : '0';
            }
            $output['excluded_paths'] = sanitize_textarea_field($this->decode_excluded_paths_input((string) $scalar('excluded_paths', '')));
        }

        if ($tab === 'wordpress') {
            $output['wordpress_sync_enabled'] = $this->capability_enabled('wordpress_content', $output)
                && $this->remote_policy_enabled('wordpress_content_enabled', $output)
                && $checked('wordpress_sync_enabled') ? '1' : '0';
            $output['wordpress_taxonomy_sync_enabled'] = $this->capability_enabled('wordpress_content', $output)
                && $this->remote_policy_enabled('wordpress_taxonomies_enabled', $output)
                && $checked('wordpress_taxonomy_sync_enabled') ? '1' : '0';
            // Not posted when the row is not shown (one language, plugin off) or locked: the saved choice stays.
            $mode = $scalar('content_languages_mode');
            if ($mode === 'all') {
                $output['content_languages'] = '';
            } elseif ($mode === 'chosen') {
                $output['content_languages'] = MetisBot_AI_Languages::choice_from_input(isset($input['content_languages']) ? $input['content_languages'] : array());
            }
        }

        if ($tab === 'woocommerce') {
            $woo_allowed = $this->is_woocommerce_active()
                && $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output);
            $output['woo_endpoint_enabled'] = $woo_allowed && $checked('woo_endpoint_enabled') ? '1' : '0';
            $output['woo_include_unpublished'] = $woo_allowed && $checked('woo_include_unpublished') ? '1' : '0';

        }

        if ($tab === 'webhooks') {
            $has_push_capability = (
                $this->capability_enabled('wordpress_content', $output)
                && ($this->remote_policy_enabled('wordpress_content_enabled', $output) || $this->remote_policy_enabled('wordpress_taxonomies_enabled', $output))
            ) || (
                $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output)
            );
            $output['webhook_enabled'] = $has_push_capability && $checked('webhook_enabled') ? '1' : '0';
            $output['local_logging_enabled'] = $checked('local_logging_enabled') ? '1' : '0';
            $output['remote_logging_enabled'] = $checked('remote_logging_enabled') ? '1' : '0';
            $output['queue_enabled'] = $checked('queue_enabled') ? '1' : '0';
            $output['self_runner_enabled'] = $checked('self_runner_enabled') ? '1' : '0';
            $output['webhook_debounce_seconds'] = (string) min(300, max(0, $integer('webhook_debounce_seconds', 15)));
            $output['webhook_log_retention_days'] = (string) min(365, max(1, $integer('webhook_log_retention_days', 30)));
            $output['webhook_worker_batch_size'] = (string) min(50, max(1, $integer('webhook_worker_batch_size', $output['webhook_worker_batch_size'])));
            $output['webhook_max_attempts'] = (string) min(20, max(1, $integer('webhook_max_attempts', $output['webhook_max_attempts'])));
            $output['webhook_http_timeout_seconds'] = (string) min(30, max(1, $integer('webhook_http_timeout_seconds', $output['webhook_http_timeout_seconds'])));
            $woo_allowed = $this->is_woocommerce_active()
                && $this->capability_enabled('woocommerce_basic', $output)
                && $this->remote_policy_enabled('woocommerce_products_enabled', $output);
            foreach (self::webhook_event_option_keys() as $event_option) {
                $output[$event_option] = $woo_allowed && $checked($event_option) ? '1' : '0';
            }
            if (!$this->capability_enabled('woocommerce_pro', $output)) {
                $output['webhook_event_related_changed'] = '0';
            }

            $level = sanitize_key((string) $scalar('log_level', 'error'));
            $output['log_level'] = in_array($level, array('error', 'info', 'debug'), true) ? $level : 'error';
        }

        if ($tab === 'language') {
            $language = sanitize_key((string) $scalar('ui_language', 'auto'));
            $output['ui_language'] = in_array($language, array_merge(array('auto'), self::admin_languages()), true) ? $language : 'auto';
        }

        if (empty($output['integration_token'])) {
            $output['integration_token'] = self::generate_token();
        }

        unset($output['server_url'], $output['delta_sync_window_minutes']);
        return $output;
    }

    private static function webhook_event_option_keys()
    {
        return array(
            'webhook_event_product_created',
            'webhook_event_product_updated',
            'webhook_event_product_deleted',
            'webhook_event_price_changed',
            'webhook_event_stock_changed',
            'webhook_event_product_url_changed',
            'webhook_event_variation_changed',
            'webhook_event_taxonomy_changed',
            'webhook_event_related_changed',
        );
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

        if (!MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY, false)) {
            return;
        }

        // Bug hunt 5 C1: a network admin screen or a bulk activation is never taken over by the setup page.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only.
        if ((function_exists('is_network_admin') && is_network_admin()) || isset($_GET['activate-multi'])) {
            MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY);
            return;
        }

        $request_method = isset($_SERVER['REQUEST_METHOD']) && is_scalar($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';
        if ('POST' === $request_method) {
            return;
        }

        MetisBot_AI_Storage::delete_state(MetisBot_AI_Storage::SETUP_REDIRECT_KEY);
        wp_safe_redirect(add_query_arg(array('page' => 'metisbot-ai', 'tab' => 'setup'), admin_url('options-general.php')));
        exit;
    }

    public function handle_admin_actions()
    {
        if (!is_admin()) {
            return;
        }

        $request_method = isset($_SERVER['REQUEST_METHOD']) && is_scalar($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : '';
        if ('POST' !== $request_method) {
            return;
        }

        $nonce = isset($_POST['metisbot_ai_nonce']) && is_scalar($_POST['metisbot_ai_nonce'])
            ? sanitize_text_field(wp_unslash((string) $_POST['metisbot_ai_nonce']))
            : '';
        if ('' === $nonce || !wp_verify_nonce($nonce, 'metisbot_ai_admin_action')) {
            return;
        }

        $action = isset($_POST['metisbot_ai_action']) && is_scalar($_POST['metisbot_ai_action'])
            ? sanitize_key(wp_unslash((string) $_POST['metisbot_ai_action']))
            : '';
        if ('' === $action) {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('no_permission')));
        }

        $posted_tab = isset($_POST['metisbot_ai_tab']) && is_scalar($_POST['metisbot_ai_tab'])
            ? sanitize_text_field(wp_unslash((string) $_POST['metisbot_ai_tab']))
            : 'widget';
        $tab = $this->sanitize_tab($posted_tab);
        $redirect_args = array('page' => 'metisbot-ai', 'tab' => $tab);

        $posted_settings = array();
        // The request nonce has already been verified above. Each setting is
        // sanitized according to its field type by sanitize_options_for_tab().
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $settings_required = in_array($action, array('save_settings', 'connect_pairing_code'), true);
        if ($settings_required && (!isset($_POST['metisbot_ai']) || !is_array($_POST['metisbot_ai']))) {
            return;
        }
        if (isset($_POST['metisbot_ai']) && is_array($_POST['metisbot_ai'])) {
            $posted_settings = wp_unslash($_POST['metisbot_ai']);
        }
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        if ($action === 'save_settings') {
            $current = $this->get_options();
            $input = $posted_settings;
            $options = $this->sanitize_options_for_tab($input, $current, $tab);
            if (in_array($tab, self::SYNC_SETTING_TABS, true)) {
                // 2.3.4: the admin has made a choice on a synchronization tab; a later first pairing respects it.
                $options['sync_settings_saved'] = '1';
            }
            $start_initial_sync = $this->should_start_initial_sync_after_settings_save($current, $options, $tab);
            if ($this->persist_option_verified(self::OPTION_NAME, $options, false)) {
                // persist_option_verified() already purged the page caches if what the widget embeds changed.
                $redirect_args = array_merge($redirect_args, $this->widget_cache_notice_args());
                if ($start_initial_sync) {
                    $this->start_initial_sync();
                    $redirect_args['sync_started'] = '1';
                }
                $this->log('info', 'Settings saved.', array('tab' => $tab, 'initial_sync_started' => $start_initial_sync));
                $redirect_args['updated'] = '1';
            } else {
                $this->log('error', 'Settings persistence failed; no follow-up synchronization was started.', array('tab' => $tab), false);
                $redirect_args['update_failed'] = '1';
            }
        } elseif ($action === 'connect_pairing_code') {
            $current = $this->get_options();
            $input = $posted_settings;
            $options = $this->sanitize_options_for_tab($input, $current, 'setup');
            if (!$this->persist_option_verified(self::OPTION_NAME, $options, false)) {
                $result = array('ok' => false, 'error' => 'config_persistence_failed');
                $redirect_args['pairing_failed'] = '1';
                $redirect_args['persistence_failed'] = '1';
                $redirect_args['tab'] = 'setup';
                $this->log('error', 'Pairing code could not be persisted; remote pairing was not attempted.', array(), false);
            } else {
                $result = $this->resolve_pairing_code($options);
                if ($result['ok']) {
                    $redirect_args['pairing_success'] = '1';
                    if (!empty($result['auto_enabled']) && is_array($result['auto_enabled'])) {
                        $redirect_args['auto_enabled'] = implode(',', $result['auto_enabled']);
                    }
                    $redirect_args['tab'] = 'health';
                    // A host CDN (Hostinger hCDN and others) may keep serving pages with the previous bot's widget
                    // for days, and PHP cannot always clear it, so every successful pairing asks the owner to check.
                    $redirect_args = array_merge($redirect_args, $this->widget_cache_notice_args(true));
                } else {
                    $redirect_args['pairing_failed'] = '1';
                    $redirect_args['pairing_error'] = isset($result['remote_error']) && is_scalar($result['remote_error'])
                        ? sanitize_key((string) $result['remote_error'])
                        : (isset($result['error']) && $result['error'] === 'invalid_pairing_payload' ? 'payload' : '');
                    if (!empty($result['retry_after'])) {
                        $redirect_args['retry_minutes'] = (string) max(1, (int) ceil(absint($result['retry_after']) / 60));
                    }
                    if (isset($result['error']) && $result['error'] === 'config_persistence_failed') {
                        $redirect_args['persistence_failed'] = '1';
                    }
                    $redirect_args['tab'] = 'setup';
                }
            }
        } elseif ($action === 'create_help_page') {
            // 2.4.0: one WordPress page with [metisbot_help]; an existing one is kept.
            $page_id = MetisBot_AI_Help_Center::create_page($this->t('help_center_page_title'));
            $redirect_args[$page_id > 0 ? 'help_page_created' : 'help_page_failed'] = '1';
            $redirect_args['tab'] = 'widget';
        } elseif ($action === 'start_initial_sync') {
            if ($this->start_initial_sync()) {
                $redirect_args['sync_started'] = '1';
            } else {
                $redirect_args['sync_failed'] = '1';
            }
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
            MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::HEALTH_RESULT_PREFIX . absint(get_current_user_id()), $result, 10 * MINUTE_IN_SECONDS);
            $redirect_args['health'] = '1';
            $redirect_args['tab'] = 'health';
        } elseif ($action === 'retry_failed_item') {
            $queue_id = isset($_POST['queue_id']) && is_scalar($_POST['queue_id']) ? absint($_POST['queue_id']) : 0;
            $retried = class_exists('MetisBot_AI_Webhook_Store') && MetisBot_AI_Webhook_Store::retry_failed_item($queue_id);
            $redirect_args[$retried ? 'retry_success' : 'retry_failed'] = '1';
            $redirect_args['tab'] = 'webhooks';
        } elseif ($action === 'retry_all_failed') {
            $count = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::retry_all_failed() : false;
            if ($count === false) {
                $redirect_args['retry_failed'] = '1';
            } else {
                $redirect_args['retry_all_count'] = (string) absint($count);
            }
            $redirect_args['tab'] = 'webhooks';
        } elseif ($action === 'clear_logs') {
            if ($this->delete_option_verified(self::LOG_OPTION)) {
                $redirect_args['logs_cleared'] = '1';
            } else {
                $redirect_args['logs_clear_failed'] = '1';
            }
            $redirect_args['tab'] = 'webhooks';
        } elseif ($action === 'send_test_log') {
            $this->log('info', 'MetisBot test diagnostic log.', array('source' => 'admin-test'));
            $redirect_args['test_log'] = '1';
            $redirect_args['tab'] = 'webhooks';
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('options-general.php')));
        exit;
    }

    /**
     * The sentence after "Pairing completed": what the first pairing turned on, or, when it turned on nothing,
     * how to turn synchronization on by hand. A re-pair where both switches that sentence names ("Send WordPress
     * content" and "Automatic synchronization") are already on gets no instruction at all.
     */
    private function pairing_follow_up_text($auto_enabled)
    {
        $labels = array();
        foreach (explode(',', is_scalar($auto_enabled) ? (string) $auto_enabled : '') as $part) {
            $part = sanitize_key($part);
            if (in_array($part, self::AUTO_ENABLE_PARTS, true)) {
                $labels[$part] = $this->t('auto_enabled_' . $part);
            }
        }
        if (empty($labels)) {
            $options = $this->get_options();
            if ('1' === $options['wordpress_sync_enabled'] && '1' === $options['webhook_enabled']) {
                return '';
            }
            return $this->t('pairing_next_steps');
        }

        return sprintf($this->t('pairing_auto_enabled'), implode($this->t('auto_enabled_separator'), array_values($labels)));
    }

    private function get_admin_query_arg($key)
    {
        $key = (string) $key;
        $value = filter_input(INPUT_GET, $key, FILTER_UNSAFE_RAW);
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display flags set by this plugin's own redirects; no state changes.
        if (!is_string($value) && isset($_GET[$key]) && is_scalar($_GET[$key])) {
            $value = sanitize_text_field(wp_unslash((string) $_GET[$key]));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (!is_string($value)) {
            return '';
        }

        return sanitize_text_field($value);
    }

    public function admin_notices()
    {
        if (!is_admin() || 'metisbot-ai' !== $this->get_admin_query_arg('page')) {
            return;
        }

        $build_integrity = class_exists('MetisBot_AI_Build_Integrity') ? MetisBot_AI_Build_Integrity::current(self::VERSION) : array('allMatch' => false);
        if (empty($build_integrity['allMatch'])) {
            echo '<div class="notice notice-error"><p><strong>' . esc_html($this->t('build_integrity_bad')) . '</strong> ' . esc_html($this->t('build_integrity_reload')) . '</p></div>';
        }

        $dev_origin = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::dev_origin() : '';
        if ($dev_origin !== '') {
            echo '<div class="notice notice-warning"><p>' . esc_html($this->t('dev_origin_active', array($dev_origin))) . '</p></div>';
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
        if ('1' === $this->get_admin_query_arg('logs_clear_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('logs_clear_failed')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('update_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('update_failed')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('sync_started')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('sync_started')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('sync_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('sync_failed')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('persistence_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('persistence_failed')) . '</p></div>';
        }

        if ('1' === $this->get_admin_query_arg('test_log')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('test_log_sent')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('pairing_success')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(trim($this->t('pairing_success') . ' ' . $this->pairing_follow_up_text($this->get_admin_query_arg('auto_enabled')))) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('cache_notice')) {
            $this->render_widget_cache_notice($this->get_admin_query_arg('cache_cleared'));
        }
        if ('1' === $this->get_admin_query_arg('pairing_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->pairing_failure_message($this->get_admin_query_arg('pairing_error'), $this->get_admin_query_arg('retry_minutes'))) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('retry_success')) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('retry_success')) . '</p></div>';
        }
        if ('1' === $this->get_admin_query_arg('retry_failed')) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($this->t('retry_failed')) . '</p></div>';
        }
        $retry_all_count = absint($this->get_admin_query_arg('retry_all_count'));
        if ($retry_all_count > 0) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf($this->t('retry_all_success'), number_format_i18n($retry_all_count))) . '</p></div>';
        }
    }

    private function admin_url_for_tab($tab)
    {
        return add_query_arg(array('page' => 'metisbot-ai', 'tab' => $this->sanitize_tab($tab)), admin_url('options-general.php'));
    }

    private function get_connection_ui_state($options)
    {
        $configured = isset($options['setup_completed']) && $options['setup_completed'] === '1' && !empty($options['api_key']) && !empty($options['integration_token']);
        $delivery_ready = $this->connector_delivery_is_configured($options);
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $platform_enabled = !empty($policy['master_enabled']) && !$this->remote_policy_lease_expired($options);
        $runtime = MetisBot_AI_Runtime_Diagnostics::snapshot();
        $runtime = is_array($runtime) ? $runtime : array();
        $connection = isset($runtime['connection']) && is_array($runtime['connection']) ? $runtime['connection'] : array();
        $connection_status = isset($connection['status']) ? sanitize_key((string) $connection['status']) : 'not_checked';
        $verified = $connection_status === 'verified';

        if ($configured && $delivery_ready && $platform_enabled && !$this->capability_lease_expired($options) && $verified) {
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
            'variation_changed' => array('capability' => 'woocommerce_basic', 'policy' => 'variation_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_variation_changed'), 'woo' => true),
            'related_changed' => array('capability' => 'woocommerce_pro', 'policy' => 'related_changed_enabled', 'local' => array('woo_endpoint_enabled', 'webhook_event_related_changed'), 'woo' => true),
        );
        $definition = isset($map[$feature]) ? $map[$feature] : $map['wordpress_content'];
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $plan_allowed = $this->capability_enabled($definition['capability'], $options);
        // metisbot-ai#16: a stale lease keeps the last grants (see lease_state); only an expired one blocks.
        $panel_master = $this->remote_policy_enabled('master_enabled', $options);
        $panel_allowed = $panel_master && !empty($policy[$definition['policy']]);
        $local_allowed = isset($options['webhook_enabled']) && $options['webhook_enabled'] === '1';
        foreach ($definition['local'] as $option_key) {
            $local_allowed = $local_allowed && isset($options[$option_key]) && $options[$option_key] === '1';
        }
        $delivery_ready = $this->connector_delivery_is_configured($options);
        $woo_ready = !$definition['woo'] || $this->is_woocommerce_active();
        $active = $plan_allowed && $panel_allowed && $local_allowed && $delivery_ready && $woo_ready;

        if (!$active && $this->plan_lease_unusable($options)) {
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
        $status = is_scalar($status) ? sanitize_key((string) $status) : '';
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
        if (isset($map[$status])) {
            return $this->t($map[$status]);
        }
        if ($this->current_language() === 'fa') {
            return $status !== '' ? 'وضعیت نامشخص' : '—';
        }
        return $status !== '' ? $status : '—';
    }

    private function status_badge_class($status)
    {
        $status = is_scalar($status) ? sanitize_key((string) $status) : '';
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
        $event = is_scalar($event) ? sanitize_text_field((string) $event) : '';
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
            'woocommerce_taxonomy_created' => 'human_event_woocommerce_taxonomy_created',
            'woocommerce_taxonomy_updated' => 'human_event_woocommerce_taxonomy_updated',
            'woocommerce_taxonomy_deleted' => 'human_event_woocommerce_taxonomy_deleted',
        );
        if (isset($map[$normalized])) {
            return $this->t($map[$normalized]);
        }
        if ($this->current_language() === 'fa') {
            return $event !== '' ? 'رویداد دیگر' : '—';
        }
        return $event !== '' ? $event : '—';
    }

    private function get_sync_object_display($item)
    {
        $object_type = isset($item['object_type']) && is_scalar($item['object_type']) ? sanitize_key((string) $item['object_type']) : '';
        $object_id = isset($item['object_id']) && is_scalar($item['object_id']) ? absint($item['object_id']) : 0;
        $object_key = isset($item['object_key']) && is_scalar($item['object_key']) ? (string) $item['object_key'] : (isset($item['dedupe_key']) && is_scalar($item['dedupe_key']) ? (string) $item['dedupe_key'] : '');
        $title = '';
        $url = '';

        if (in_array($object_type, array('product', 'variation', 'wordpress_content'), true) && $object_id > 0) {
            $title = get_the_title($object_id);
            $url = get_edit_post_link($object_id, 'raw');
        } elseif (($object_type === 'taxonomy' || strpos($object_key, 'taxonomy:') === 0 || strpos($object_key, 'wordpress_taxonomy:') === 0) && $object_id > 0) {
            $taxonomy = isset($item['subtype']) && is_scalar($item['subtype']) ? sanitize_key((string) $item['subtype']) : '';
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
        $gmt = is_scalar($gmt) ? trim((string) $gmt) : '';
        if ($gmt === '') {
            return '—';
        }
        $timestamp = strtotime($gmt . (strpos($gmt, 'T') === false && strpos($gmt, 'Z') === false ? ' UTC' : ''));
        if (!$timestamp) {
            return $gmt;
        }
        if ($this->current_language() === 'fa') {
            return $this->format_persian_admin_time($timestamp);
        }
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }

    private function format_persian_admin_time($timestamp)
    {
        if (!is_scalar($timestamp)) {
            return '—';
        }
        try {
            $date = new DateTimeImmutable('@' . absint($timestamp));
            $date = $date->setTimezone(new DateTimeZone('Asia/Tehran'));
        } catch (Exception $e) {
            return '—';
        }

        list($jy, $jm, $jd) = $this->gregorian_to_jalali(
            (int) $date->format('Y'),
            (int) $date->format('n'),
            (int) $date->format('j')
        );
        $value = sprintf('%04d/%02d/%02d %02d:%02d', $jy, $jm, $jd, (int) $date->format('H'), (int) $date->format('i'));
        return $this->persian_digits($value);
    }

    private function persian_digits($value)
    {
        if (!is_scalar($value)) {
            return '';
        }
        return strtr((string) $value, array(
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ));
    }

    private function gregorian_to_jalali($gy, $gm, $gd)
    {
        $g_days_in_month = array(31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
        $j_days_in_month = array(31, 31, 31, 31, 31, 31, 30, 30, 30, 30, 30, 29);
        $gy -= 1600;
        $gm -= 1;
        $gd -= 1;
        $g_day_no = 365 * $gy + intdiv($gy + 3, 4) - intdiv($gy + 99, 100) + intdiv($gy + 399, 400);
        for ($i = 0; $i < $gm; ++$i) { $g_day_no += $g_days_in_month[$i]; }
        if ($gm > 1 && ((0 === $gy % 4 && 0 !== $gy % 100) || 0 === $gy % 400)) { ++$g_day_no; }
        $g_day_no += $gd;
        $j_day_no = $g_day_no - 79;
        $j_np = intdiv($j_day_no, 12053);
        $j_day_no %= 12053;
        $jy = 979 + 33 * $j_np + 4 * intdiv($j_day_no, 1461);
        $j_day_no %= 1461;
        if ($j_day_no >= 366) {
            $jy += intdiv($j_day_no - 1, 365);
            $j_day_no = ($j_day_no - 1) % 365;
        }
        for ($i = 0; $i < 11 && $j_day_no >= $j_days_in_month[$i]; ++$i) { $j_day_no -= $j_days_in_month[$i]; }
        return array($jy, $i + 1, $j_day_no + 1);
    }

    private function humanize_health_message($message)
    {
        $message = (string) $message;
        $map = array(
            'Server URL or API key is missing.' => array('en' => 'The platform address or bot key is missing.', 'fa' => 'کلید ربات دریافت نشده است.', 'fr' => 'L’adresse de la plateforme ou la clé du bot est manquante.'),
            'Deep check not requested.' => array('en' => 'A deep network check was not requested.', 'fa' => 'بررسی عمیق شبکه اجرا نشده است.', 'fr' => 'Le contrôle réseau approfondi n’a pas été demandé.'),
            'Widget script URL is not available.' => array('en' => 'The widget address is not available.', 'fa' => 'نشانی فایل ابزارک گفتگو در دسترس نیست.', 'fr' => 'L’adresse du script du widget n’est pas disponible.'),
            'WooCommerce is active.' => array('en' => 'WooCommerce is active.', 'fa' => 'ووکامرس فعال است.', 'fr' => 'WooCommerce est actif.'),
            'WooCommerce is not active.' => array('en' => 'WooCommerce is not active.', 'fa' => 'ووکامرس فعال نیست.', 'fr' => 'WooCommerce n’est pas actif.'),
            'Token exists.' => array('en' => 'The secure connection token exists.', 'fa' => 'کلید امن اتصال موجود است.', 'fr' => 'Le jeton de connexion sécurisé existe.'),
            'Token is missing.' => array('en' => 'The secure connection token is missing.', 'fa' => 'کلید امن اتصال وجود ندارد.', 'fr' => 'Le jeton de connexion sécurisé est manquant.'),
            'Webhooks are disabled.' => array('en' => 'Automatic synchronization is disabled.', 'fa' => 'همگام‌سازی خودکار غیرفعال است.', 'fr' => 'La synchronisation automatique est désactivée.'),
            'Queue/retry is disabled.' => array('en' => 'The delivery queue and automatic retry are disabled.', 'fa' => 'صف ارسال و تلاش مجدد خودکار غیرفعال است.', 'fr' => 'La file d’envoi et les nouvelles tentatives sont désactivées.'),
            'Action Scheduler available.' => array('en' => 'The reliable background scheduler is available.', 'fa' => 'زمان‌بند مطمئن پس‌زمینه در دسترس است.', 'fr' => 'Le planificateur fiable en arrière-plan est disponible.'),
            'Action Scheduler not available; WP-Cron fallback will be used.' => array('en' => 'The plugin will use WP-Cron as the fallback scheduler.', 'fa' => 'افزونه از زمان‌بندی داخلی وردپرس به‌عنوان مسیر جایگزین استفاده می‌کند.', 'fr' => 'Le plugin utilisera WP-Cron comme planificateur de secours.'),
            'No known plugin conflict risk detected.' => array('en' => 'No known plugin conflict was detected.', 'fa' => 'تداخل شناخته‌شده‌ای با افزونه‌های دیگر تشخیص داده نشد.', 'fr' => 'Aucun conflit connu avec un autre plugin n’a été détecté.'),
            'Health report URL is configured.' => array('en' => 'Automatic platform status reporting is configured.', 'fa' => 'ارسال خودکار وضعیت به پلتفرم تنظیم شده است.', 'fr' => 'L’envoi automatique de l’état à la plateforme est configuré.'),
            'Health report endpoint is not available until site pairing is completed.' => array('en' => 'Complete pairing before automatic status reports can be sent.', 'fa' => 'برای ارسال خودکار وضعیت، ابتدا اتصال را کامل کنید.', 'fr' => 'Terminez le jumelage avant d’envoyer les rapports automatiques.'),
            'Logging is enabled.' => array('en' => 'Diagnostic logging is enabled.', 'fa' => 'ثبت گزارش عیب‌یابی فعال است.', 'fr' => 'La journalisation de diagnostic est activée.'),
            'All diagnostic logging is disabled.' => array('en' => 'All diagnostic logging is disabled.', 'fa' => 'ثبت گزارش‌های عیب‌یابی غیرفعال است.', 'fr' => 'Toute la journalisation de diagnostic est désactivée.'),
        );
        if (isset($map[$message])) {
            $lang = $this->current_language();
            return isset($map[$message][$lang]) ? $map[$message][$lang] : $map[$message]['en'];
        }
        if (preg_match('/^(\d+) possible compatibility risk\(s\) detected\.$/', $message, $matches)) {
            $count = absint($matches[1]);
            if ($this->current_language() === 'fa') return $this->persian_digits($count) . ' مورد احتمال تداخل با افزونه‌های دیگر شناسایی شد.';
            if ($this->current_language() === 'fr') return $count . ' risque(s) possible(s) de compatibilité détecté(s).';
        }
        if ($this->current_language() === 'fa') {
            if (strpos($message, 'DISABLE_WP_CRON is true.') === 0) return 'زمان‌بندی داخلی وردپرس غیرفعال است؛ زمان‌بندی واقعی سرور باید فعال باشد.';
            if (strpos($message, 'WP-Cron is enabled.') === 0) return 'زمان‌بندی داخلی وردپرس فعال است.';
            if (strpos($message, 'Webhook URL is missing.') === 0) return 'نشانی دریافت تغییرات هنوز از پلتفرم دریافت نشده است.';
            if (preg_match('/[A-Za-z]{3,}/', $message)) return 'نتیجه فنی این بررسی ثبت شد؛ برای بررسی دقیق‌تر از گزارش عیب‌یابی استفاده کنید.';
        }
        return $message;
    }

    private function humanize_log_message($message)
    {
        $message = (string) $message;
        $map = array(
            'Settings saved.' => array('en' => 'Settings saved.', 'fa' => 'تنظیمات ذخیره شد.', 'fr' => 'Paramètres enregistrés.'),
            'MetisBot test diagnostic log.' => array('en' => 'Test diagnostic entry.', 'fa' => 'رکورد آزمایشی عیب‌یابی.', 'fr' => 'Entrée de diagnostic de test.'),
            'Webhook log cleanup completed.' => array('en' => 'Old synchronization logs were cleaned.', 'fa' => 'گزارش‌های قدیمی همگام‌سازی پاک‌سازی شدند.', 'fr' => 'Les anciens journaux de synchronisation ont été nettoyés.'),
            'Self-runner kick dispatched.' => array('en' => 'The background sender was started.', 'fa' => 'ارسال‌کننده پس‌زمینه اجرا شد.', 'fr' => 'L’envoyeur en arrière-plan a été lancé.'),
            'Self-runner kick failed.' => array('en' => 'The background sender could not start.', 'fa' => 'ارسال‌کننده پس‌زمینه اجرا نشد.', 'fr' => 'L’envoyeur en arrière-plan n’a pas pu démarrer.'),
            'REST authentication failed.' => array('en' => 'Secure request authentication failed.', 'fa' => 'احراز هویت درخواست امن ناموفق بود.', 'fr' => 'L’authentification de la requête sécurisée a échoué.'),
            'Products endpoint served.' => array('en' => 'Products were served successfully.', 'fa' => 'اطلاعات محصولات با موفقیت ارائه شد.', 'fr' => 'Les produits ont été servis avec succès.'),
            'Products endpoint failed.' => array('en' => 'Product access failed.', 'fa' => 'دسترسی به اطلاعات محصولات با خطا روبه‌رو شد.', 'fr' => 'L’accès aux produits a échoué.'),
            'Single product endpoint failed.' => array('en' => 'Single product access failed.', 'fa' => 'دسترسی به اطلاعات محصول با خطا روبه‌رو شد.', 'fr' => 'L’accès au produit a échoué.'),
            'Product webhook scheduled.' => array('en' => 'Product synchronization was scheduled.', 'fa' => 'همگام‌سازی محصول زمان‌بندی شد.', 'fr' => 'La synchronisation du produit a été planifiée.'),
            'Dedicated product delete webhook queued.' => array('en' => 'Product deletion was queued.', 'fa' => 'حذف محصول برای ارسال در صف قرار گرفت.', 'fr' => 'La suppression du produit a été mise en file.'),
            'Outbound HTTP job queued.' => array('en' => 'An outgoing request was queued.', 'fa' => 'درخواست خروجی در صف ارسال قرار گرفت.', 'fr' => 'Une requête sortante a été mise en file.'),
            'Queued HTTP job permanently failed.' => array('en' => 'A queued request failed permanently.', 'fa' => 'یک درخواست صف‌شده پس از چند تلاش ناموفق متوقف شد.', 'fr' => 'Une requête en file a échoué définitivement.'),
            'Queued HTTP job failed and was rescheduled.' => array('en' => 'A queued request failed and will retry.', 'fa' => 'ارسال درخواست ناموفق بود و دوباره تلاش خواهد شد.', 'fr' => 'Une requête a échoué et sera retentée.'),
            'Signed HTTP request failed.' => array('en' => 'A secure outgoing request failed.', 'fa' => 'ارسال امن درخواست با خطا روبه‌رو شد.', 'fr' => 'Une requête sortante sécurisée a échoué.'),
            'Signed HTTP request returned non-2xx status.' => array('en' => 'The platform rejected a secure request.', 'fa' => 'پلتفرم درخواست امن را نپذیرفت.', 'fr' => 'La plateforme a rejeté une requête sécurisée.'),
            'Signed HTTP request succeeded.' => array('en' => 'The secure outgoing request succeeded.', 'fa' => 'درخواست امن با موفقیت ارسال شد.', 'fr' => 'La requête sortante sécurisée a réussi.'),
            'Health check completed.' => array('en' => 'Health check completed.', 'fa' => 'بررسی سلامت تکمیل شد.', 'fr' => 'Le contrôle de santé est terminé.'),
            'Pairing request failed.' => array('en' => 'Connection request failed.', 'fa' => 'درخواست اتصال سایت با خطا روبه‌رو شد.', 'fr' => 'La demande de connexion a échoué.'),
            'Pairing request returned failure.' => array('en' => 'The platform rejected the connection request.', 'fa' => 'پلتفرم درخواست اتصال سایت را نپذیرفت.', 'fr' => 'La plateforme a rejeté la demande de connexion.'),
            'Pairing completed.' => array('en' => 'Connection completed.', 'fa' => 'اتصال سایت با موفقیت انجام شد.', 'fr' => 'La connexion est terminée.'),
        );
        if (isset($map[$message])) {
            $lang = $this->current_language();
            return isset($map[$message][$lang]) ? $map[$message][$lang] : $map[$message]['en'];
        }
        if ($this->current_language() === 'fa' && preg_match('/[A-Za-z]{3,}/', $message)) {
            return 'رویداد فنی ثبت شد؛ جزئیات بیشتر در بخش «نمایش جزئیات فنی» موجود است.';
        }
        return $message;
    }

    private function friendly_log_level($level)
    {
        $level = sanitize_key((string) $level);
        if ($this->current_language() === 'fa') {
            $map = array('error' => 'خطا', 'warning' => 'هشدار', 'warn' => 'هشدار', 'info' => 'اطلاعات', 'debug' => 'عیب‌یابی');
            return isset($map[$level]) ? $map[$level] : 'فنی';
        }
        return $level !== '' ? strtoupper($level) : '—';
    }

    public function render_settings_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $options = $this->get_options();
        $requested_tab = $this->get_admin_query_arg('tab');
        $tab = $this->sanitize_tab($requested_tab !== '' ? $requested_tab : ($options['setup_completed'] === '1' ? 'dashboard' : 'setup'));
        $is_rtl = $this->is_rtl_language($this->current_language($options));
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
        );
        if ($this->current_language() !== 'fa') {
            $tabs['cron'] = $this->t('tab_cron');
            $tabs['language'] = $this->t('tab_language');
        }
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
        if ($this->current_language() === 'fa') {
            echo '<details class="mb-secondary-nav"><summary>' . esc_html($this->t('technical_navigation')) . '</summary><div class="mb-actions">';
            echo '<a class="button" href="' . esc_url($this->admin_url_for_tab('cron')) . '">' . esc_html($this->t('tab_cron')) . '</a>';
            echo '</div></details>';
        }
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
        <?php $this->render_build_integrity_card(); ?>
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
        $health_url = rest_url('metisbot/v1/health');
        $products_url = rest_url('metisbot/v1/products');
        $connection = $this->get_connection_ui_state($options);
        $widget_ok = $options['widget_enabled'] !== '1' || !empty($options['api_key']);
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
                <tr><th scope="row"><label for="metisbot-ai-pairing-code"><?php echo esc_html($this->t('pairing_code')); ?></label></th><td><input type="text" class="regular-text code" id="metisbot-ai-pairing-code" name="metisbot_ai[pairing_code]" value="<?php echo esc_attr($options['pairing_code']); ?>" placeholder="TS-XXXX-XXXX" /><p class="description"><?php echo esc_html($this->t('pairing_desc')); ?></p></td></tr>
            </table>
            <?php submit_button($this->t('connect_pairing')); ?>
        </form>

        <?php $this->render_capability_card($options); ?>
        <details class="mb-card mb-advanced">
            <summary><?php echo esc_html($this->t('advanced_settings')); ?></summary>
            <p><?php echo esc_html($this->t('advanced_settings_desc')); ?></p>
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
                <tr><th scope="row"><?php echo esc_html($this->t('load_mode')); ?></th><td><select name="metisbot_ai[load_mode]"><option value="global" <?php selected($options['load_mode'], 'global'); ?>><?php echo esc_html($this->t('load_global')); ?></option><option value="shortcode" <?php selected($options['load_mode'], 'shortcode'); ?>><?php echo esc_html($this->t('load_shortcode')); ?></option></select><p class="description"><?php echo esc_html($this->t('shortcode_desc')); ?></p></td></tr>
            </table>
            <details class="mb-advanced">
                <summary><?php echo esc_html($this->t('advanced_settings')); ?></summary>
                <p><?php echo esc_html($this->t('advanced_settings_desc')); ?></p>
                <p class="mb-inline-notice info"><?php echo esc_html($this->t('technical_endpoint_managed')); ?></p>
                <details class="mb-technical-inline"><summary><?php echo esc_html($this->t('technical_details')); ?></summary><p><code><?php echo esc_html(!empty($options['webhook_url']) ? $options['webhook_url'] : self::PLATFORM_URL); ?></code></p></details>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="metisbot-ai-api-key"><?php echo esc_html($this->t('api_key')); ?></label></th><td><input type="text" class="regular-text code" id="metisbot-ai-api-key" name="metisbot_ai[api_key]" value="<?php echo esc_attr($options['api_key']); ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" /></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('compat')); ?></th><td><label><input type="checkbox" name="metisbot_ai[anti_optimization_attrs]" value="1" <?php checked($options['anti_optimization_attrs'], '1'); ?> /> <?php echo esc_html($this->t('compat_desc')); ?></label></td></tr>
                    <?php if ($this->is_woocommerce_active()): ?>
                        <tr><th scope="row"><?php echo esc_html($this->t('wc_exclusions')); ?></th><td><label><input type="checkbox" name="metisbot_ai[exclude_checkout]" value="1" <?php checked($options['exclude_checkout'], '1'); ?> /> <?php echo esc_html($this->t('exclude_checkout')); ?></label><br /><label><input type="checkbox" name="metisbot_ai[exclude_cart]" value="1" <?php checked($options['exclude_cart'], '1'); ?> /> <?php echo esc_html($this->t('exclude_cart')); ?></label><br /><label><input type="checkbox" name="metisbot_ai[exclude_my_account]" value="1" <?php checked($options['exclude_my_account'], '1'); ?> /> <?php echo esc_html($this->t('exclude_account')); ?></label></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row"><label for="metisbot-ai-excluded-paths"><?php echo esc_html($this->t('excluded_paths')); ?></label></th><td><textarea id="metisbot-ai-excluded-paths" name="metisbot_ai[excluded_paths]" rows="5" class="large-text code" placeholder="/checkout/&#10;/private-page/"><?php echo esc_textarea($options['excluded_paths']); ?></textarea><p class="description"><?php echo esc_html($this->t('excluded_paths_desc')); ?></p></td></tr>
                </table>
                <p><strong><?php echo esc_html($this->t('generated_script')); ?></strong></p>
                <textarea class="large-text code" rows="2" readonly><?php echo esc_textarea($script_example); ?></textarea>
            </details>
        </div>
        <?php $this->close_form(); $this->render_help_center_card($options); $this->render_help_box(array('help_widget_1', 'help_widget_2')); ?>
        <?php
    }

    /**
     * 2.4.0: the connector options for the help center page (it reads only the public widget key).
     */
    public function help_center_options()
    {
        return $this->get_options();
    }

    /**
     * 2.4.0: the help center card on the widget tab: the help page's address, or a button that creates it.
     * The articles are written in the MetisBot panel (Help center tab); this page only shows them.
     */
    private function render_help_center_card($options)
    {
        $page_url = MetisBot_AI_Help_Center::page_url();
        $has_key = MetisBot_AI_Help_Center::api_key() !== '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result flags of the admin redirect.
        $created = isset($_GET['help_page_created']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result flags of the admin redirect.
        $failed = isset($_GET['help_page_failed']);
        ?>
        <div class="mb-card" data-metisbot-help-card>
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('help_center_heading')); ?></h2><p><?php echo esc_html($this->t('help_center_desc')); ?></p></div><span class="mb-badge <?php echo $page_url !== '' ? 'mb-success' : 'mb-neutral'; ?>"><?php echo esc_html($page_url !== '' ? $this->t('help_center_page_ready') : $this->t('help_center_page_missing')); ?></span></div>
            <?php if ($created): ?><p class="mb-inline-notice success"><?php echo esc_html($this->t('help_center_created')); ?></p><?php endif; ?>
            <?php if ($failed): ?><p class="mb-inline-notice danger"><?php echo esc_html($this->t('help_center_create_failed')); ?></p><?php endif; ?>
            <?php if ($page_url !== ''): ?>
                <p><a href="<?php echo esc_url($page_url); ?>" target="_blank" rel="noopener"><code><?php echo esc_html($page_url); ?></code></a></p>
            <?php elseif ($has_key): ?>
                <form method="post" action="">
                    <?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?>
                    <input type="hidden" name="metisbot_ai_action" value="create_help_page" />
                    <input type="hidden" name="metisbot_ai_tab" value="widget" />
                    <?php submit_button($this->t('help_center_create'), 'secondary', 'submit', false); ?>
                </form>
            <?php else: ?>
                <p class="mb-inline-notice info"><?php echo esc_html($this->t('help_center_needs_connection')); ?></p>
            <?php endif; ?>
            <p class="description"><?php echo esc_html($this->t('help_center_shortcode')); ?> <code>[metisbot_help]</code></p>
        </div>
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
                <?php $this->render_content_languages_row($options, $allowed); ?>
            </table>
        </div>
        <?php $this->close_form(); ?>
        <div class="mb-card"><div class="mb-feature-list"><?php $this->render_feature_gate('wordpress_content', $options, true); $this->render_feature_gate('wordpress_taxonomies', $options, true); ?></div></div>
        <?php $this->render_help_box(array('help_content_1', 'help_content_2')); ?>
        <?php
    }

    /** WPML and Polylang sites with more than one language: which languages of posts and pages the bot learns. */
    private function render_content_languages_row($options, $allowed)
    {
        $names = MetisBot_AI_Languages::active_language_names();
        $main = MetisBot_AI_Languages::default_language();
        if (count($names) < 2 || !isset($names[$main])) {
            return;
        }
        $learned = MetisBot_AI_Languages::learned_languages($options['content_languages']);
        ?>
                <tr><th scope="row"><?php echo esc_html($this->t('content_languages')); ?></th><td><fieldset class="mb-languages" <?php disabled(!$allowed); ?>>
                    <legend class="screen-reader-text"><?php echo esc_html($this->t('content_languages')); ?></legend>
                    <input type="radio" id="mb-languages-all" name="metisbot_ai[content_languages_mode]" value="all" <?php checked($learned === null); ?> /> <label for="mb-languages-all"><?php echo esc_html($this->t('content_languages_all')); ?></label><br />
                    <input type="radio" id="mb-languages-chosen" name="metisbot_ai[content_languages_mode]" value="chosen" <?php checked($learned !== null); ?> /> <label for="mb-languages-chosen"><?php echo esc_html($this->t('content_languages_chosen')); ?></label>
                    <div class="mb-language-list">
                        <label><input type="checkbox" checked disabled /> <bdi><?php echo esc_html($names[$main]); ?></bdi> <span class="mb-muted">(<?php echo esc_html($this->t('content_languages_main')); ?>)</span></label>
                        <?php foreach ($names as $code => $name): if ($code === $main) continue; ?>
                        <label><input type="checkbox" name="metisbot_ai[content_languages][]" value="<?php echo esc_attr($code); ?>" <?php checked($learned !== null && in_array($code, $learned, true)); ?> /> <bdi><?php echo esc_html($name); ?></bdi></label>
                        <?php endforeach; ?>
                        <p class="description"><?php echo esc_html($this->t('content_languages_only')); ?></p>
                    </div>
                    <p class="description"><?php echo esc_html($this->t('content_languages_desc')); ?></p>
                </fieldset></td></tr>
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
        if ($key === 'related_changed'
            && !$this->capability_enabled('woocommerce_pro', $options)) {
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
        $logs = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, array());
        if (!is_array($logs)) $logs = array();
        $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $has_push_capability = !empty($policy['master_enabled']) && ($this->capability_enabled('wordpress_content', $options) || $this->capability_enabled('woocommerce_basic', $options));
        $woo_active = $this->is_woocommerce_active();
        $woo_allowed = $woo_active && $this->capability_enabled('woocommerce_basic', $options) && $this->remote_policy_enabled('woocommerce_products_enabled', $options);
        $woo_pro_allowed = $this->capability_enabled('woocommerce_pro', $options) && $woo_allowed;
        $queue_status = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status() : array();
        $queued_items = isset($queue_status['queuedItems']) && is_array($queue_status['queuedItems']) ? $queue_status['queuedItems'] : array();
        $queued_items = array_values(array_filter($queued_items, static function ($item) { return !is_array($item) || !isset($item['status']) || $item['status'] !== 'failed'; }));
        $failed_items = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_queue_items(50, 'failed') : array();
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
                        array('webhook_event_variation_changed','event_variation_changed','variation_changed_enabled',false),
                        array('webhook_event_taxonomy_changed','event_taxonomy_changed','taxonomy_changed_enabled',false),
                        array('webhook_event_related_changed','event_related_changed','related_changed_enabled',true),
                    );
                    // 2.3.2: only related, up-sell and cross-sell events need WooCommerce Pro (the platform's rule since
                    // #1112 phase 2); variations and attributes are WooCommerce Basic.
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
                    <tr><th scope="row"><?php echo esc_html($this->t('local_logs')); ?></th><td><label><input type="checkbox" name="metisbot_ai[local_logging_enabled]" value="1" <?php checked($options['local_logging_enabled'], '1'); ?> /> <?php echo esc_html($this->t('local_logs_desc')); ?></label></td></tr>
                    <tr><th scope="row"><?php echo esc_html($this->t('remote_logs')); ?></th><td><label><input type="checkbox" name="metisbot_ai[remote_logging_enabled]" value="1" <?php checked($options['remote_logging_enabled'], '1'); ?> /> <?php echo esc_html($this->t('remote_logs_desc')); ?></label></td></tr>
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
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('dlq_heading')); ?></h3><p><?php echo esc_html($this->t('dlq_desc')); ?></p></div><?php if (!empty($failed_items)): ?><div class="mb-actions"><form method="post" action="" onsubmit="return confirm('<?php echo esc_js($this->t('retry_all_confirm')); ?>');"><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="retry_all_failed" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><?php submit_button($this->t('retry_all_failed'), 'secondary', 'submit', false); ?></form></div><?php endif; ?></div>
            <?php $this->render_failed_items_table($failed_items); ?>
        </div>

        <div class="mb-card">
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('recent_logs')); ?></h3><p><?php echo esc_html($this->t('local_logs_desc')); ?></p></div><div class="mb-actions">
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="send_test_log" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><?php submit_button($this->t('send_test_log'), 'secondary', 'submit', false); ?></form>
                <form method="post" action=""><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="clear_logs" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><?php submit_button($this->t('clear_logs'), 'delete', 'submit', false); ?></form>
            </div></div>
            <?php if (empty($logs)): ?><div class="mb-empty"><?php echo esc_html($this->t('no_logs')); ?></div><?php else: ?>
                <div class="mb-table-wrap"><table class="widefat striped"><thead><tr><th><?php echo esc_html($this->t('time_gmt')); ?></th><th><?php echo esc_html($this->t('level')); ?></th><th><?php echo esc_html($this->t('message')); ?></th><th><?php echo esc_html($this->t('context')); ?></th></tr></thead><tbody>
                <?php foreach (array_slice(array_reverse($logs), 0, 30) as $entry): ?><tr><td><?php echo esc_html($this->format_admin_time(isset($entry['time_gmt']) ? $entry['time_gmt'] : '')); ?></td><td><?php echo esc_html(isset($entry['level']) ? $this->friendly_log_level($entry['level']) : '—'); ?></td><td><?php echo esc_html($this->humanize_log_message(isset($entry['message']) ? $entry['message'] : '')); ?></td><td><details><summary><?php echo esc_html($this->t('logs_context_hidden')); ?></summary><code><?php echo esc_html(wp_json_encode(isset($entry['context']) ? $entry['context'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></code></details></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div>
        <?php $this->render_help_box(array('help_sync_1', 'help_sync_2')); ?>
        <?php
    }
    private function humanize_sync_error($error)
    {
        $error = is_scalar($error) ? trim((string) $error) : '';
        if ($error === '') {
            return '—';
        }
        if ($error === 'Never queued for synchronization.') {
            return $this->t('human_status_not_queued');
        }
        if ($this->current_language() === 'fa' && preg_match('/[A-Za-z]{3,}/', $error)) {
            return 'آخرین تلاش با خطا روبه‌رو شد؛ جزئیات فنی در گزارش عیب‌یابی موجود است.';
        }
        return $error;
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
                $error = isset($item['last_error']) && is_scalar($item['last_error']) ? (string) $item['last_error'] : '';
                $error = $this->humanize_sync_error($error);
                ?>
                <tr>
                    <td><div class="mb-object"><?php if ($display['url'] !== ''): ?><a href="<?php echo esc_url($display['url']); ?>"><strong><?php echo esc_html($display['title']); ?></strong></a><?php else: ?><strong><?php echo esc_html($display['title']); ?></strong><?php endif; ?><details class="mb-technical-inline"><summary><?php echo esc_html($this->t('technical_id')); ?></summary><code><?php echo esc_html($display['technical']); ?></code></details></div></td>
                    <td><?php echo esc_html($this->friendly_event($event)); ?></td>
                    <td><span class="mb-badge <?php echo esc_attr($this->status_badge_class($status)); ?>"><?php echo esc_html($this->friendly_status($status)); ?></span></td>
                    <td><?php echo esc_html($this->format_admin_time($updated)); ?></td>
                    <td><?php echo esc_html($error); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php
    }
    private function render_failed_items_table($items)
    {
        if (empty($items)) {
            echo '<div class="mb-empty">' . esc_html($this->t('no_failed_items')) . '</div>';
            return;
        }
        ?>
        <div class="mb-table-wrap"><table class="widefat striped">
            <thead><tr><th><?php echo esc_html($this->t('item_title')); ?></th><th><?php echo esc_html($this->t('event_label')); ?></th><th><?php echo esc_html($this->t('attempts_label')); ?></th><th><?php echo esc_html($this->t('updated_gmt_label')); ?></th><th><?php echo esc_html($this->t('error_label')); ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($items, 0, 50) as $item):
                $display = $this->get_sync_object_display($item);
                $event = isset($item['event_name']) && is_scalar($item['event_name']) ? (string) $item['event_name'] : '';
                $error = $this->humanize_sync_error(isset($item['last_error']) && is_scalar($item['last_error']) ? (string) $item['last_error'] : '');
                ?>
                <tr>
                    <td><div class="mb-object"><?php if ($display['url'] !== ''): ?><a href="<?php echo esc_url($display['url']); ?>"><strong><?php echo esc_html($display['title']); ?></strong></a><?php else: ?><strong><?php echo esc_html($display['title']); ?></strong><?php endif; ?><details class="mb-technical-inline"><summary><?php echo esc_html($this->t('technical_id')); ?></summary><code><?php echo esc_html($display['technical']); ?></code></details></div></td>
                    <td><?php echo esc_html($this->friendly_event($event)); ?></td>
                    <td><?php echo esc_html(number_format_i18n(absint(isset($item['attempts']) && is_scalar($item['attempts']) ? $item['attempts'] : 0))); ?></td>
                    <td><?php echo esc_html($this->format_admin_time(isset($item['updated_at_gmt']) ? $item['updated_at_gmt'] : '')); ?></td>
                    <td><?php echo esc_html($error); ?></td>
                    <td><form method="post" action="" onsubmit="return confirm('<?php echo esc_js($this->t('retry_confirm')); ?>');"><?php wp_nonce_field('metisbot_ai_admin_action', 'metisbot_ai_nonce'); ?><input type="hidden" name="metisbot_ai_action" value="retry_failed_item" /><input type="hidden" name="metisbot_ai_tab" value="webhooks" /><input type="hidden" name="queue_id" value="<?php echo esc_attr(absint(isset($item['id']) && is_scalar($item['id']) ? $item['id'] : 0)); ?>" /><?php submit_button($this->t('retry_item'), 'secondary small', 'submit', false); ?></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php
    }

    private function render_operational_status($options, $queue)
    {
        $runtime = class_exists('MetisBot_AI_Runtime_Diagnostics') ? MetisBot_AI_Runtime_Diagnostics::snapshot() : array();
        $runtime = is_array($runtime) ? $runtime : array();
        $connection = isset($runtime['connection']) && is_array($runtime['connection']) ? $runtime['connection'] : array();
        $connection_status = isset($connection['status']) ? sanitize_key((string) $connection['status']) : 'not_checked';
        $connection_map = array(
            'verified' => array('connection_verified', 'mb-success'),
            'auth_failed' => array('connection_auth_failed', 'mb-danger'),
            'unreachable' => array('connection_unreachable', 'mb-warning'),
            'config_incomplete' => array('connection_config_incomplete', 'mb-danger'),
            'not_checked' => array('connection_not_checked', 'mb-neutral'),
        );
        $connection_view = isset($connection_map[$connection_status]) ? $connection_map[$connection_status] : $connection_map['not_checked'];

        $by_status = isset($queue['byStatus']) && is_array($queue['byStatus']) ? $queue['byStatus'] : array();
        $pending = absint(isset($by_status['pending']) ? $by_status['pending'] : 0) + absint(isset($by_status['processing']) ? $by_status['processing'] : 0);
        $failed = absint(isset($by_status['failed']) ? $by_status['failed'] : 0);
        $last_sent = isset($queue['lastSentGmt']) ? (string) $queue['lastSentGmt'] : '';
        $oldest_pending = isset($queue['oldestPendingGmt']) ? (string) $queue['oldestPendingGmt'] : '';

        $worker = isset($runtime['worker']) && is_array($runtime['worker']) ? $runtime['worker'] : array();
        $last_worker_success = absint(isset($worker['lastSuccessAt']) ? $worker['lastSuccessAt'] : 0);
        $worker_healthy = $last_worker_success > 0 && (time() - $last_worker_success) <= HOUR_IN_SECONDS;

        $circuit = class_exists('MetisBot_AI_Circuit_Breaker') ? MetisBot_AI_Circuit_Breaker::get_state() : array();
        $circuit_state = isset($circuit['state']) ? sanitize_key((string) $circuit['state']) : 'closed';
        if ($circuit_state === 'open' && !empty($circuit['openUntil']) && absint($circuit['openUntil']) <= time()) {
            $circuit_state = 'half_open';
        }
        $circuit_map = array(
            'closed' => array('circuit_closed', 'mb-success'),
            'open' => array('circuit_open', 'mb-warning'),
            'half_open' => array('circuit_half_open', 'mb-warning'),
        );
        $circuit_view = isset($circuit_map[$circuit_state]) ? $circuit_map[$circuit_state] : $circuit_map['closed'];

        $counters = isset($runtime['counters']) && is_array($runtime['counters']) ? $runtime['counters'] : array();
        $transport = isset($runtime['transport']) && is_array($runtime['transport']) ? $runtime['transport'] : array();
        $transport_count = absint(isset($transport['count']) ? $transport['count'] : 0);
        $avg_transport = $transport_count > 0 ? (int) round(absint(isset($transport['totalMs']) ? $transport['totalMs'] : 0) / $transport_count) : 0;
        $actions = array();
        if ($connection_status === 'auth_failed' || $connection_status === 'config_incomplete') {
            $actions[] = $this->t('action_auth_failed');
        }
        if ($failed > 0) {
            $actions[] = $this->t('action_failed_items');
        }
        if ($circuit_state !== 'closed') {
            $actions[] = $this->t('action_circuit_open');
        }
        if (!$worker_healthy && ($pending > 0 || $failed > 0)) {
            $actions[] = $this->t('action_worker_unknown');
        }
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('system_status_heading')); ?></h2><p><?php echo esc_html($this->t('system_status_desc')); ?></p></div><span class="mb-small mb-muted"><?php echo esc_html($this->t('platform_fixed_note', array(class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::origin() : 'https://metisbot.ir'))); ?></span></div>
            <?php if (!empty($actions)): ?><div class="mb-inline-notice warning"><strong><?php echo esc_html($this->t('action_required')); ?>:</strong><ul><?php foreach (array_unique($actions) as $action): ?><li><?php echo esc_html($action); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <div class="mb-grid">
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('connection_auth_status')); ?></div><div><span class="mb-badge <?php echo esc_attr($connection_view[1]); ?>"><?php echo esc_html($this->t($connection_view[0])); ?></span></div><div class="mb-stat-meta"><?php echo esc_html($this->t('last_verified') . ': ' . (!empty($connection['checkedAtGmt']) ? $this->format_admin_time($connection['checkedAtGmt']) : '—')); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('pending_delivery')); ?></div><div class="mb-stat-value"><?php echo esc_html(number_format_i18n($pending)); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('oldest_pending') . ': ' . ($oldest_pending !== '' ? $this->format_admin_time($oldest_pending) : '—')); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('failed_delivery')); ?></div><div class="mb-stat-value"><?php echo esc_html(number_format_i18n($failed)); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('last_successful_delivery') . ': ' . ($last_sent !== '' ? $this->format_admin_time($last_sent) : '—')); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('worker_status')); ?></div><div><span class="mb-badge <?php echo $worker_healthy ? 'mb-success' : 'mb-warning'; ?>"><?php echo esc_html($this->t($worker_healthy ? 'worker_healthy' : 'worker_unknown')); ?></span></div><div class="mb-stat-meta"><?php echo esc_html($last_worker_success > 0 ? $this->format_admin_time(gmdate('c', $last_worker_success)) : '—'); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('circuit_status')); ?></div><div><span class="mb-badge <?php echo esc_attr($circuit_view[1]); ?>"><?php echo esc_html($this->t($circuit_view[0])); ?></span></div><div class="mb-stat-meta"><?php echo esc_html($circuit_state === 'open' && !empty($circuit['openUntil']) ? $this->format_admin_time(gmdate('c', absint($circuit['openUntil']))) : ''); ?></div></div>
                <div class="mb-card mb-stat mb-col-4"><div class="mb-stat-label"><?php echo esc_html($this->t('operational_metrics')); ?></div><div class="mb-stat-meta"><?php echo esc_html($this->t('sent_24h') . ': ' . number_format_i18n(absint(isset($counters['sent']) ? $counters['sent'] : 0))); ?><br /><?php echo esc_html($this->t('failed_24h') . ': ' . number_format_i18n(absint(isset($counters['terminal_failed']) ? $counters['terminal_failed'] : 0))); ?></div></div>
            </div>
            <details class="mb-advanced"><summary><?php echo esc_html($this->t('operational_metrics')); ?></summary><div class="mb-table-wrap"><table class="widefat striped"><tbody>
                <tr><th><?php echo esc_html($this->t('worker_runs_24h')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($worker['runs']) ? $worker['runs'] : 0))); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('sent_24h')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($counters['sent']) ? $counters['sent'] : 0))); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('failed_24h')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($counters['terminal_failed']) ? $counters['terminal_failed'] : 0))); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('recovered_24h')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($counters['recovered_processing']) ? $counters['recovered_processing'] : 0))); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('manual_retries_24h')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($counters['manual_retries']) ? $counters['manual_retries'] : 0))); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('avg_transport')); ?></th><td><?php echo esc_html(number_format_i18n($avg_transport) . ' ' . $this->t('milliseconds')); ?></td></tr>
                <tr><th><?php echo esc_html($this->t('max_transport')); ?></th><td><?php echo esc_html(number_format_i18n(absint(isset($transport['maxMs']) ? $transport['maxMs'] : 0)) . ' ' . $this->t('milliseconds')); ?></td></tr>
            </tbody></table></div></details>
        </div>
        <?php
    }

    private function render_build_integrity_card($status = null)
    {
        if (!is_array($status)) {
            $status = class_exists('MetisBot_AI_Build_Integrity') ? MetisBot_AI_Build_Integrity::current(self::VERSION) : array();
        }
        $runtime = isset($status['runtimeVersion']) ? $status['runtimeVersion'] : '—';
        $file = isset($status['fileVersion']) ? $status['fileVersion'] : '—';
        $database = isset($status['databaseVersion']) ? $status['databaseVersion'] : '—';
        $ok = !empty($status['allMatch']);
        ?>
        <div class="mb-card mb-build-integrity">
            <div class="mb-card-header"><div><h3><?php echo esc_html($this->t('build_version_heading')); ?></h3><p><?php echo esc_html($this->t('build_version_desc')); ?></p></div><span class="mb-badge <?php echo esc_attr($ok ? 'mb-success' : 'mb-danger'); ?>"><?php echo esc_html($this->t($ok ? 'build_integrity_good' : 'build_integrity_bad')); ?></span></div>
            <div class="mb-grid">
                <div class="mb-col-4"><strong><?php echo esc_html($this->t('runtime_version')); ?></strong><div class="mb-stat-meta" dir="ltr"><?php echo esc_html($runtime); ?></div></div>
                <div class="mb-col-4"><strong><?php echo esc_html($this->t('file_version')); ?></strong><div class="mb-stat-meta" dir="ltr"><?php echo esc_html($file); ?></div></div>
                <div class="mb-col-4"><strong><?php echo esc_html($this->t('database_version')); ?></strong><div class="mb-stat-meta" dir="ltr"><?php echo esc_html($database); ?></div></div>
            </div>
            <?php if (!$ok): ?><div class="mb-inline-notice error"><?php echo esc_html($this->t('build_integrity_reload')); ?></div><?php endif; ?>
        </div>
        <?php
    }

    private function render_health_tab($options)
    {
        $result = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::HEALTH_RESULT_PREFIX . absint(get_current_user_id()), false);
        $queue = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status(10, true) : array();
        $initial_sync = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
        $sync_running = is_array($initial_sync) && (!empty($initial_sync['content_done']) === false || !empty($initial_sync['product_done']) === false || !empty($initial_sync['taxonomy_done']) === false) && !empty($initial_sync);
        $this->render_operational_status($options, $queue);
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
        <details class="mb-card mb-advanced"><summary><?php echo esc_html($this->t('technical_details')); ?></summary><pre class="code-block"><?php echo esc_html(wp_json_encode(array('subscription' => $options['last_platform_status'], 'capabilities' => $options['capabilities'], 'policy' => $options['remote_policy'], 'initialSync' => $initial_sync, 'queue' => $queue, 'runtime' => class_exists('MetisBot_AI_Runtime_Diagnostics') ? MetisBot_AI_Runtime_Diagnostics::snapshot() : array(), 'circuit' => class_exists('MetisBot_AI_Circuit_Breaker') ? MetisBot_AI_Circuit_Breaker::get_state() : array()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre></details>
        <?php $this->render_help_box(array('help_diagnostics_1', 'help_diagnostics_2')); ?>
        <?php
    }
    private function render_cron_tab($options)
    {
        $site_url = MetisBot_AI_Languages::site_home_url();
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
            <p class="description"><?php echo esc_html($this->t('cron_path_note')); ?></p>
            <pre class="code-block"><?php echo esc_html($wp_path); ?>/wp-cron.php</pre>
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
        if ($this->current_language($options) === 'fa') {
            ?>
            <div class="mb-card">
                <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('persian_language_locked')); ?></h2><p><?php echo esc_html($this->t('persian_language_locked_desc')); ?></p></div></div>
            </div>
            <?php
            return;
        }
        $this->open_form('language');
        ?>
        <div class="mb-card">
            <div class="mb-card-header"><div><h2><?php echo esc_html($this->t('language_heading')); ?></h2><p><?php echo esc_html($this->t('language_help')); ?></p></div></div>
            <table class="form-table" role="presentation"><tr><th scope="row"><?php echo esc_html($this->t('ui_language')); ?></th><td><select name="metisbot_ai[ui_language]"><option value="auto" <?php selected($options['ui_language'], 'auto'); ?>><?php echo esc_html($this->t('lang_auto')); ?></option><?php foreach (self::admin_languages() as $code) : ?><option value="<?php echo esc_attr($code); ?>" lang="<?php echo esc_attr($code); ?>" <?php selected($options['ui_language'], $code); ?>><?php echo esc_html(isset(MetisBot_AI_Admin_Localization::NATIVE_NAMES[$code]) ? MetisBot_AI_Admin_Localization::NATIVE_NAMES[$code] : $code); ?></option><?php endforeach; ?></select><p class="description"><?php echo esc_html($this->t('language_native_note')); ?></p></td></tr></table>
        </div>
        <?php $this->close_form(); ?>
        <?php
    }
    private function get_widget_script_src($options = null)
    {
        $options = is_array($options) ? $options : $this->get_options();
        $api_key = isset($options['api_key']) && is_scalar($options['api_key']) ? trim((string) $options['api_key']) : '';

        if ($api_key === '') {
            return '';
        }

        return add_query_arg(
            'apiKey',
            $api_key,
            trailingslashit(MetisBot_AI_Platform::origin()) . 'Widget/download/LoaderV3.js'
        );
    }

    /**
     * The small file this site serves itself that adds the MetisBot loader only after the page has finished loading
     * (assets/widget-boot.js, 2.3.6). The page never waits for MetisBot: a script tag pointing at MetisBot, even async,
     * held the page's load event until MetisBot answered or the connection timed out, which during an international
     * internet cut took 20 seconds to 2 minutes. The loader URL travels in data-metisbot-loader.
     */
    private function get_widget_boot_src()
    {
        return plugins_url('assets/widget-boot.js', __FILE__);
    }

    /** The MetisBot loader URL the boot file adds, with the connection's ?ver= so a new pairing never reuses an old copy. */
    private function get_widget_loader_url($options = null)
    {
        $options = is_array($options) ? $options : $this->get_options();
        $src = $this->get_widget_script_src($options);
        if (!$src) {
            return '';
        }
        return add_query_arg('ver', $this->get_widget_script_version($options), $src);
    }

    public function enqueue_widget()
    {
        if (!$this->should_load_widget_globally()) {
            return;
        }

        $options = $this->get_options();
        if (!$this->get_widget_script_src($options)) {
            return;
        }

        wp_register_script(self::HANDLE, $this->get_widget_boot_src(), array(), $this->get_widget_script_version($options), true);
        wp_enqueue_script(self::HANDLE);
        $this->add_widget_identity_script($options);
    }

    /**
     * Contacts (22 Dec 2026): the signed identity of the logged-in WordPress user for the chat widget, or null.
     * Only when the panel's recognize_logged_in_users_enabled is on, the site is paired (connector token) and a user
     * is logged in; never on admin, AJAX, REST or feed requests (the widget never loads there). See
     * MetisBot_AI_Platform::widget_identity_signature for the signature.
     */
    private function get_widget_identity($options = null)
    {
        $options = is_array($options) ? $options : $this->get_options();
        if (is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed()) {
            return null;
        }
        $token = isset($options['integration_token']) && is_scalar($options['integration_token']) ? trim((string) $options['integration_token']) : '';
        if ($token === '' || !$this->remote_policy_enabled('recognize_logged_in_users_enabled', $options)) {
            return null;
        }
        if (!function_exists('is_user_logged_in') || !function_exists('wp_get_current_user') || !is_user_logged_in()) {
            return null;
        }
        $user = wp_get_current_user();
        if (!is_object($user) || empty($user->ID) || (int) $user->ID <= 0) {
            return null;
        }
        $text = static function ($value) {
            return is_scalar($value) ? (string) $value : '';
        };
        $registered_raw = isset($user->user_registered) ? $text($user->user_registered) : '';
        $registered = $registered_raw !== '' ? strtotime($registered_raw . ' UTC') : false;
        $identity = array(
            'v' => 1,
            'uid' => (int) $user->ID,
            'login' => isset($user->user_login) ? $text($user->user_login) : '',
            'email' => isset($user->user_email) ? $text($user->user_email) : '',
            'name' => isset($user->display_name) ? $text($user->display_name) : '',
            'registered' => $registered !== false && $registered > 0 ? (int) $registered : 0,
            'ts' => time(),
        );
        $identity['sig'] = MetisBot_AI_Platform::widget_identity_signature($token, $identity['uid'], $identity['login'], $identity['email'], $identity['name'], $identity['registered'], $identity['ts']);
        return $identity['sig'] === '' ? null : $identity;
    }

    /**
     * Prints window.metisBotIdentity = {...}; right before the widget's boot script (wp_add_inline_script 'before',
     * so WordPress adds the CSP nonce or attributes that wp_inline_script_attributes gives). The JSON escapes <, >,
     * &, quotes and = so nothing in a user's name can close the script or meet filter_widget_script_tag's " src=".
     * Logged-in output only, and marked not cacheable (DONOTCACHEPAGE and no-cache headers when still possible), so
     * a page cache never serves one user's identity to someone else. Guests get nothing.
     */
    private function add_widget_identity_script($options = null)
    {
        $identity = $this->get_widget_identity($options);
        if ($identity === null || !function_exists('wp_add_inline_script')) {
            return false;
        }
        $json = wp_json_encode($identity, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (!is_string($json) || $json === '') {
            return false;
        }
        $json = str_replace('=', '\\u003d', $json);
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent() && function_exists('nocache_headers')) {
            nocache_headers();
        }
        return (bool) wp_add_inline_script(self::HANDLE, 'window.metisBotIdentity = ' . $json . ';', 'before');
    }

    /**
     * The loader's ?ver=: the plugin version plus a short revision of the connection (bot key and integration id).
     * After pairing to another bot, or pairing again, the loader URL is new, so no browser or CDN copy of the old
     * loader URL is reused. The bot key is already public in the same URL (apiKey=), so the hash reveals nothing.
     */
    private function get_widget_script_version($options = null)
    {
        $options = is_array($options) ? $options : $this->get_options();
        $api_key = isset($options['api_key']) && is_scalar($options['api_key']) ? trim((string) $options['api_key']) : '';
        $integration = isset($options['integration_account_id']) && is_scalar($options['integration_account_id']) ? trim((string) $options['integration_account_id']) : '';
        if ($api_key === '') {
            return self::VERSION;
        }
        return self::VERSION . '-' . substr(hash('sha256', $api_key . '|' . $integration), 0, 10);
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
            // 2.3.6: the boot file (this site's own) adds this loader after the page's load event.
            'data-metisbot-loader' => $this->get_widget_loader_url($options),
        );

        if ($options['anti_optimization_attrs'] === '1') {
            $attrs['data-cfasync'] = 'false';
            $attrs['data-no-optimize'] = '1';
            $attrs['data-no-defer'] = '1';
            $attrs['data-no-minify'] = '1';
            $attrs['data-litespeed-no-optimize'] = '1';
            $attrs['data-nowprocket'] = '1';
        }

        foreach ($this->get_store_cart_attributes() as $name => $value) {
            $attrs[$name] = $value;
        }
        foreach ($this->get_page_context_attributes() as $name => $value) {
            $attrs[$name] = $value;
        }
        // 2.6.0: the language of this page on a WPML or Polylang site ('' elsewhere, and then not written).
        $attrs['data-metisbot-page-language'] = MetisBot_AI_Languages::page_language();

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

    /**
     * Widget «Add to cart»: the loader adds the visitor's pick to this store's own WooCommerce cart through the Store API,
     * on this page's origin and with the visitor's cookies. These attributes tell it where that API, the cart page and
     * the checkout page are. Only public URLs; the loader ignores any that are not on the page's origin.
     */
    private function get_store_cart_attributes()
    {
        if (!$this->is_woocommerce_active() || !function_exists('wc_get_cart_url') || !function_exists('wc_get_checkout_url')) {
            return array();
        }

        try {
            $urls = array(
                'data-metisbot-store-api'    => rest_url('wc/store/v1'),
                'data-metisbot-cart-url'     => wc_get_cart_url(),
                'data-metisbot-checkout-url' => wc_get_checkout_url(),
            );
        } catch (Throwable $e) {
            return array();
        }

        $attrs = array();
        foreach ($urls as $name => $url) {
            $url = is_string($url) ? esc_url_raw(trim($url), array('http', 'https')) : '';
            if ($url !== '' && strlen($url) <= 2048 && preg_match('#^https?://#i', $url)) {
                $attrs[$name] = $url;
            }
        }
        return $attrs;
    }

    /**
     * 2.4.1 «پیام‌های هوشمند» (proactive messages): what kind of WooCommerce page this is, so the widget can match the
     * owner's rules without guessing from the address. data-metisbot-page-type is cart, checkout or order-received (the
     * widget never shows a proactive message on the last two); data-metisbot-product-id is the product's own id on a
     * single product page. Both are per page, like the page's HTML, so page caches keep them right. Nothing about the
     * visitor is written; without WooCommerce, or when WooCommerce throws, nothing is added.
     */
    private function get_page_context_attributes()
    {
        if (!$this->is_woocommerce_active()) {
            return array();
        }

        $attrs = array();
        try {
            if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received')) {
                $attrs['data-metisbot-page-type'] = 'order-received';
            } elseif (function_exists('is_checkout') && is_checkout()) {
                $attrs['data-metisbot-page-type'] = 'checkout';
            } elseif (function_exists('is_cart') && is_cart()) {
                $attrs['data-metisbot-page-type'] = 'cart';
            }
            if (function_exists('is_product') && is_product() && function_exists('get_queried_object_id')) {
                $id = get_queried_object_id();
                if (is_int($id) && $id > 0) {
                    $attrs['data-metisbot-product-id'] = (string) $id;
                }
            }
        } catch (Throwable $e) {
            return array();
        }
        return $attrs;
    }

    private function widget_cache_fingerprint($options)
    {
        $options = is_array($options) ? $options : array();
        $keys = array('widget_enabled', 'api_key', 'integration_account_id', 'load_mode', 'anti_optimization_attrs', 'exclude_cart', 'exclude_checkout', 'exclude_my_account', 'excluded_paths');
        $render = array();
        foreach ($keys as $key) {
            $value = array_key_exists($key, $options) && is_scalar($options[$key]) ? (string) $options[$key] : '';
            $render[$key] = $value;
        }
        $json = wp_json_encode($render, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? hash('sha256', $json) : '';
    }

    /**
     * What cached public pages contain because of the widget: '' when no page embeds it (widget off or no bot key),
     * otherwise the fingerprint of every setting that changes the embed (bot key, connection, where it loads).
     */
    private function widget_embed_signature($options)
    {
        $options = is_array($options) ? $options : array();
        $enabled = isset($options['widget_enabled']) && $options['widget_enabled'] === '1';
        $api_key = isset($options['api_key']) && is_scalar($options['api_key']) ? trim((string) $options['api_key']) : '';
        if (!$enabled || $api_key === '') {
            return '';
        }
        return $this->widget_cache_fingerprint($options);
    }

    /**
     * Called after every durable write of the connector options. When cached pages would now embed the wrong widget
     * (another bot after pairing, a widget turned on or off, a changed key or load rule), asks every page cache
     * this site has to clear itself, once per request.
     */
    private function purge_page_cache_if_widget_changed($before, $after)
    {
        if ($this->widget_cache_purge_running || $this->widget_embed_signature($before) === $this->widget_embed_signature($after)) {
            return false;
        }
        $this->widget_cache_purge_running = true;
        try {
            $purged = $this->purge_widget_page_cache();
            $this->widget_cache_purged = $purged;
            $this->log('info', 'Widget embed changed; page caches asked to clear.', array('caches' => empty($purged) ? 'none detected' : implode(',', $purged)), false);
        } finally {
            $this->widget_cache_purge_running = false;
        }
        return true;
    }

    /**
     * Page caches and host caches this plugin can clear, cache id => name shown to the site owner. Each one is
     * called only when its plugin or host API is present (function_exists, class_exists, has_action).
     */
    private static function widget_cache_labels()
    {
        return array(
            'litespeed'     => 'LiteSpeed Cache',
            'hostinger_cdn' => 'Hostinger CDN (Hostinger Tools)',
            'rocket'        => 'WP Rocket',
            'w3tc'          => 'W3 Total Cache',
            'supercache'    => 'WP Super Cache',
            'fastest'       => 'WP Fastest Cache',
            'cache_enabler' => 'Cache Enabler',
            'siteground'    => 'SiteGround Speed Optimizer',
            'breeze'        => 'Breeze',
            'nginx_helper'  => 'Nginx Helper',
            'kinsta'        => 'Kinsta',
            'wpengine'      => 'WP Engine',
            'cloudflare'    => 'Cloudflare',
            'hummingbird'   => 'Hummingbird',
            'wp_optimize'   => 'WP-Optimize',
            'comet'         => 'Comet Cache',
            'swift'         => 'Swift Performance',
            'pantheon'      => 'Pantheon',
            'varnish'       => 'Proxy Cache Purge (Varnish)',
            'autoptimize'   => 'Autoptimize',
        );
    }

    /**
     * Best effort: asks every page cache present on this site to clear all pages, so visitors stop getting pages
     * whose HTML still embeds an old widget. Returns the ids (widget_cache_labels()) of the caches that were asked.
     * A failing or missing cache never throws and never rolls back the saved configuration.
     *
     * Hostinger: Hostinger Tools (3.0.79+) clears the Hostinger CDN (hCDN) when LiteSpeed Cache purges everything,
     * so litespeed_purge_all covers both there. Without LiteSpeed Cache no PHP call clears hCDN; the admin notice
     * after pairing tells the owner how to flush it in hPanel.
     */
    private function purge_widget_page_cache()
    {
        $reason = 'MetisBot widget configuration changed';
        $attempts = array(
            // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party caches' own public purge hooks.
            'litespeed' => function () use ($reason) {
                if (!has_action('litespeed_purge_all')) {
                    return false;
                }
                do_action('litespeed_purge_all', $reason);
                return true;
            },
            'rocket' => function () {
                if (!function_exists('rocket_clean_domain')) {
                    return false;
                }
                rocket_clean_domain();
                return true;
            },
            'w3tc' => function () {
                if (!function_exists('w3tc_flush_all')) {
                    return false;
                }
                w3tc_flush_all();
                return true;
            },
            'supercache' => function () {
                if (!function_exists('wp_cache_clear_cache')) {
                    return false;
                }
                wp_cache_clear_cache(is_multisite() ? get_current_blog_id() : 0);
                return true;
            },
            'fastest' => function () {
                if (has_action('wpfc_clear_all_cache')) {
                    do_action('wpfc_clear_all_cache');
                    return true;
                }
                if (isset($GLOBALS['wp_fastest_cache']) && is_object($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
                    $GLOBALS['wp_fastest_cache']->deleteCache();
                    return true;
                }
                return false;
            },
            'cache_enabler' => function () {
                if (has_action('cache_enabler_clear_site_cache')) {
                    do_action('cache_enabler_clear_site_cache');
                    return true;
                }
                if (class_exists('Cache_Enabler') && method_exists('Cache_Enabler', 'clear_complete_cache')) {
                    call_user_func(array('Cache_Enabler', 'clear_complete_cache'));
                    return true;
                }
                return false;
            },
            'siteground' => function () {
                if (function_exists('sg_cachepress_purge_everything')) {
                    sg_cachepress_purge_everything();
                    return true;
                }
                if (function_exists('sg_cachepress_purge_cache')) {
                    sg_cachepress_purge_cache();
                    return true;
                }
                return false;
            },
            'breeze' => function () {
                if (!has_action('breeze_clear_all_cache')) {
                    return false;
                }
                do_action('breeze_clear_all_cache');
                return true;
            },
            'nginx_helper' => function () {
                if (!has_action('rt_nginx_helper_purge_all')) {
                    return false;
                }
                do_action('rt_nginx_helper_purge_all');
                return true;
            },
            'kinsta' => function () {
                $kinsta = isset($GLOBALS['kinsta_cache']) && is_object($GLOBALS['kinsta_cache']) && isset($GLOBALS['kinsta_cache']->kinsta_cache_purge)
                    ? $GLOBALS['kinsta_cache']->kinsta_cache_purge
                    : null;
                if (!is_object($kinsta) || !method_exists($kinsta, 'purge_complete_caches')) {
                    return false;
                }
                $kinsta->purge_complete_caches();
                return true;
            },
            'wpengine' => function () {
                if (!class_exists('WpeCommon') || !method_exists('WpeCommon', 'purge_varnish_cache')) {
                    return false;
                }
                call_user_func(array('WpeCommon', 'purge_varnish_cache'));
                if (method_exists('WpeCommon', 'purge_memcached')) {
                    call_user_func(array('WpeCommon', 'purge_memcached'));
                }
                return true;
            },
            'cloudflare' => function () {
                $hooks = isset($GLOBALS['cloudflareHooks']) && is_object($GLOBALS['cloudflareHooks']) ? $GLOBALS['cloudflareHooks'] : null;
                if ($hooks === null) {
                    foreach (array('\\Cloudflare\\APO\\WordPress\\Hooks', '\\CF\\WordPress\\Hooks') as $class) {
                        if (class_exists($class)) {
                            $hooks = new $class();
                            break;
                        }
                    }
                }
                if (!is_object($hooks) || !method_exists($hooks, 'purgeCacheEverything')) {
                    return false;
                }
                $hooks->purgeCacheEverything();
                return true;
            },
            'hummingbird' => function () {
                if (!has_action('wphb_clear_page_cache')) {
                    return false;
                }
                do_action('wphb_clear_page_cache');
                return true;
            },
            'wp_optimize' => function () {
                if (!function_exists('WP_Optimize')) {
                    return false;
                }
                $wpo = WP_Optimize();
                if (!is_object($wpo) || !method_exists($wpo, 'get_page_cache')) {
                    return false;
                }
                $cache = $wpo->get_page_cache();
                if (!is_object($cache) || !method_exists($cache, 'purge')) {
                    return false;
                }
                $cache->purge();
                return true;
            },
            'comet' => function () {
                if (!class_exists('comet_cache') || !method_exists('comet_cache', 'clear')) {
                    return false;
                }
                call_user_func(array('comet_cache', 'clear'));
                return true;
            },
            'swift' => function () {
                if (!class_exists('Swift_Performance_Cache') || !method_exists('Swift_Performance_Cache', 'clear_all_cache')) {
                    return false;
                }
                call_user_func(array('Swift_Performance_Cache', 'clear_all_cache'));
                return true;
            },
            'pantheon' => function () {
                if (function_exists('pantheon_wp_clear_edge_all')) {
                    pantheon_wp_clear_edge_all();
                    return true;
                }
                if (function_exists('pantheon_clear_edge_all')) {
                    pantheon_clear_edge_all();
                    return true;
                }
                return false;
            },
            'varnish' => function () {
                if (!class_exists('VarnishPurger') || !method_exists('VarnishPurger', 'purge_url') || !method_exists('VarnishPurger', 'the_home_url')) {
                    return false;
                }
                call_user_func(array('VarnishPurger', 'purge_url'), call_user_func(array('VarnishPurger', 'the_home_url')) . '/?vhp-regex');
                return true;
            },
            // Autoptimize is not a page cache, but clearing it tells about fifteen page caches (and Cloudflare)
            // to clear as well, which reaches caches this list does not know.
            'autoptimize' => function () {
                if (!class_exists('autoptimizeCache') || !method_exists('autoptimizeCache', 'clearall')) {
                    return false;
                }
                call_user_func(array('autoptimizeCache', 'clearall'));
                return true;
            },
            // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        );

        $purged = array();
        foreach ($attempts as $id => $attempt) {
            try {
                if ($attempt() === true) {
                    $purged[] = $id;
                }
            } catch (Throwable $e) {
                // Cache invalidation is best-effort and must never roll back saved MetisBot configuration.
            }
        }
        if (in_array('litespeed', $purged, true) && class_exists('Hostinger\\Cdn\\LiteSpeedHooks') && !empty($_SERVER['H_PLATFORM'])) {
            $purged[] = 'hostinger_cdn';
        }
        try {
            /**
             * Lets a host or a site's own code clear a cache this plugin does not know (a CDN API, a reverse proxy).
             *
             * @param string[] $purged Ids of the caches already asked to clear.
             */
            do_action('metisbot_ai_purge_page_cache', $purged);
        } catch (Throwable $e) {
            // Same rule for site-specific purge code.
        }
        return $purged;
    }

    /**
     * Redirect arguments for the «clear your CDN» notice: after a widget change that purged caches, and after
     * every successful pairing ($always).
     */
    private function widget_cache_notice_args($always = false)
    {
        if ($this->widget_cache_purged === null && !$always) {
            return array();
        }
        $args = array('cache_notice' => '1');
        if (!empty($this->widget_cache_purged)) {
            $args['cache_cleared'] = implode(',', $this->widget_cache_purged);
        }
        return $args;
    }

    /** The «clear your CDN» notice: what was cleared automatically, and how to flush a host CDN (Hostinger). */
    private function render_widget_cache_notice($cleared_raw)
    {
        $labels = self::widget_cache_labels();
        $names = array();
        foreach (explode(',', is_scalar($cleared_raw) ? (string) $cleared_raw : '') as $id) {
            $id = sanitize_key($id);
            if ($id !== '' && isset($labels[$id]) && !in_array($labels[$id], $names, true)) {
                $names[] = $labels[$id];
            }
        }
        echo '<div class="notice notice-warning is-dismissible metisbot-ai-cache-notice"><p><strong>' . esc_html($this->t('widget_cache_notice')) . '</strong></p>';
        if (!empty($names)) {
            echo '<p>' . esc_html($this->t('widget_cache_cleared', array(implode(', ', $names)))) . '</p>';
        }
        echo '<p>' . esc_html($this->t('widget_cache_hostinger_howto')) . '</p>';
        echo '<p>' . esc_html($this->t('widget_cache_other_hosts')) . '</p></div>';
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
        if (!is_array($options) || is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed()) {
            return false;
        }

        $api_key = isset($options['api_key']) && is_scalar($options['api_key']) ? trim((string) $options['api_key']) : '';
        if ($api_key === '') {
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

        $excluded_paths = $this->parse_excluded_paths(isset($options['excluded_paths']) ? $options['excluded_paths'] : '');
        if (!empty($excluded_paths)) {
            if (isset($_SERVER['REQUEST_URI']) && !is_scalar($_SERVER['REQUEST_URI'])) {
                return false;
            }
            $current_path = isset($_SERVER['REQUEST_URI']) ? $this->excluded_paths_url_path(esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI']))) : '';
            $current_path = '/' . ltrim($current_path, '/');
            $current_path = $this->normalize_excluded_path_for_compare($current_path);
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
        if (!is_scalar($raw)) {
            return array();
        }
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
            // A whole URL pasted from the address bar: keep its path only.
            if (preg_match('#^https?://#i', $line)) {
                $url_path = $this->excluded_paths_url_path($line);
                $line = $url_path !== '' ? $url_path : '/';
            }
            $line = $this->normalize_excluded_path_for_compare('/' . trim($line, '/'));
            $line = '/' . trim($line, '/');
            $paths[] = $line . '/';
            $paths[] = rtrim($line, '/');
        }

        return array_unique(array_filter($paths));
    }

    /**
     * Excluded paths (TEST_GAPS 15 Dec 2026, row 47): browsers send a Persian path percent-encoded
     * (/%D9%85%D8%AD%D8%B5%D9%88%D9%84) while the admin types it in Persian letters, and the old byte-exact,
     * case-sensitive compare never matched. Both sides are percent-decoded and ASCII letters are lowercased
     * (Persian and other scripts have no case in URLs here and are kept exactly), so /Private, /private,
     * /محصول and its encoded form compare equal. Prefix matching itself is unchanged.
     */
    /**
     * The path of a request URI or a pasted URL, for the excluded-paths compare. PHP 7.4's parse_url (which
     * wp_parse_url calls) is not byte-safe on raw non-ASCII input: it turns one byte of «ح» into "_", so /محصول
     * came back as a broken path (PHP 8 keeps it). Every byte from 0x80 up is percent-encoded first, so the parser
     * only ever sees ASCII and still splits off the query and fragment itself; normalize_excluded_path_for_compare
     * decodes the bytes again. Returns '' when there is no path.
     */
    private function excluded_paths_url_path($url)
    {
        $ascii = preg_replace_callback('/[\x80-\xFF]/', function ($byte) {
            return '%' . strtoupper(bin2hex($byte[0]));
        }, (string) $url);
        $path = wp_parse_url(is_string($ascii) ? $ascii : '', PHP_URL_PATH);
        return is_string($path) ? $path : '';
    }

    private function normalize_excluded_path_for_compare($path)
    {
        $path = rawurldecode((string) $path);
        return strtr($path, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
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

        if (!$this->get_widget_script_src($options)) {
            return '';
        }

        if (!wp_script_is(self::HANDLE, 'registered')) {
            wp_register_script(self::HANDLE, $this->get_widget_boot_src(), array(), $this->get_widget_script_version($options), true);
        }
        wp_enqueue_script(self::HANDLE);
        $this->add_widget_identity_script($options);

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
            // Contacts (22 Dec 2026): the last orders of one contact, by billing email and/or phone.
            register_rest_route($namespace, '/customer-orders', array(
                'methods' => 'GET',
                'callback' => array($this, 'rest_customer_orders'),
                'permission_callback' => array($this, 'rest_customer_orders_permission_check'),
                'args' => array(
                    'email' => array('sanitize_callback' => 'sanitize_text_field'),
                    'phone' => array('sanitize_callback' => 'sanitize_text_field'),
                ),
            ));
            register_rest_route($namespace, '/worker/run', array('methods' => 'POST', 'callback' => array($this, 'rest_webhook_worker'), 'permission_callback' => array($this, 'rest_token_permission_check')));
            register_rest_route($namespace, '/webhooks/status', array('methods' => 'GET', 'callback' => array($this, 'rest_webhook_queue_status'), 'permission_callback' => array($this, 'rest_token_permission_check')));
        }
    }

    public function rest_token_permission_check($request)
    {
        $options = $this->get_options();
        $expected = isset($options['integration_token']) && is_scalar($options['integration_token']) ? trim((string) $options['integration_token']) : '';

        if ($expected === '') {
            return new WP_Error('metisbot_ai_no_token', 'Integration token is not configured.', array('status' => 403));
        }

        $provided = $request->get_header('x-metisbot-key');
        $provided = is_string($provided) ? trim($provided) : '';

        if ($provided === '') {
            $authorization = $request->get_header('authorization');
            if (is_string($authorization) && stripos($authorization, 'bearer ') === 0) {
                $provided = trim(substr($authorization, 7));
            }
        }

        // #449 / security Q6: only the token's outbound key (MetisBot and the self-runner send it); the token itself is refused.
        if ($provided === '' || !MetisBot_AI_Platform::connector_key_matches($expected, $provided)) {
            // Never persist attacker-controlled authentication failures. These
            // public REST routes can be probed without a valid token; writing a
            // durable log entry for every rejection would turn unauthenticated
            // traffic into database write amplification. Web-server/WAF access
            // logs remain the appropriate boundary for rejected requests.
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

    /**
     * Contacts (22 Dec 2026): the same gates as order tracking (connector key, plan, panel, WooCommerce endpoint,
     * WooCommerce active, order-tracking plan), plus the panel's own contact_orders_enabled switch.
     */
    public function rest_customer_orders_permission_check($request)
    {
        $order_check = $this->rest_order_permission_check($request);
        if ($order_check !== true) {
            return $order_check;
        }
        if (!$this->remote_policy_enabled('contact_orders_enabled')) {
            return new WP_Error('metisbot_ai_panel_disabled', 'Contact orders are disabled in the MetisBot panel.', array('status' => 403));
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

        $source = sanitize_key((string) $this->rest_scalar_param($request, 'source', ''));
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
        $last_health_report_gmt = isset($options['last_health_report_gmt']) && is_scalar($options['last_health_report_gmt']) ? sanitize_text_field((string) $options['last_health_report_gmt']) : '';
        $platform_status_raw = isset($options['last_platform_status']) && is_array($options['last_platform_status']) ? $options['last_platform_status'] : array();
        $platform_status = $this->sanitize_platform_status($platform_status_raw);

        $capabilities_raw = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $capabilities = array();
        foreach (array('wordpress_content', 'woocommerce_basic', 'woocommerce_pro', 'woocommerce_order_tracking', 'auto_learning') as $key) {
            $capabilities[$key] = isset($capabilities_raw[$key]) && $capabilities_raw[$key] === true;
        }
        $capabilities['issued_at_gmt'] = isset($capabilities_raw['issued_at_gmt']) && is_scalar($capabilities_raw['issued_at_gmt']) ? sanitize_text_field((string) $capabilities_raw['issued_at_gmt']) : '';
        $capabilities['expires_at_gmt'] = isset($capabilities_raw['expires_at_gmt']) && is_scalar($capabilities_raw['expires_at_gmt']) ? sanitize_text_field((string) $capabilities_raw['expires_at_gmt']) : '';
        $capabilities['refresh_after_seconds'] = isset($capabilities_raw['refresh_after_seconds']) && is_scalar($capabilities_raw['refresh_after_seconds']) ? min(3600, max(0, absint($capabilities_raw['refresh_after_seconds']))) : 0;

        $policy_raw = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $remote_policy = array();
        foreach (array('master_enabled', 'wordpress_content_enabled', 'wordpress_taxonomies_enabled', 'woocommerce_products_enabled', 'product_created_enabled', 'product_updated_enabled', 'product_deleted_enabled', 'price_changed_enabled', 'stock_changed_enabled', 'product_url_changed_enabled', 'variation_changed_enabled', 'taxonomy_changed_enabled', 'related_changed_enabled', 'contact_orders_enabled', 'recognize_logged_in_users_enabled') as $key) {
            $remote_policy[$key] = isset($policy_raw[$key]) && $policy_raw[$key] === true;
        }
        $remote_policy['issued_at_gmt'] = isset($policy_raw['issued_at_gmt']) && is_scalar($policy_raw['issued_at_gmt']) ? sanitize_text_field((string) $policy_raw['issued_at_gmt']) : '';
        $remote_policy['expires_at_gmt'] = isset($policy_raw['expires_at_gmt']) && is_scalar($policy_raw['expires_at_gmt']) ? sanitize_text_field((string) $policy_raw['expires_at_gmt']) : '';
        $remote_policy['refresh_after_seconds'] = isset($policy_raw['refresh_after_seconds']) && is_scalar($policy_raw['refresh_after_seconds']) ? min(3600, max(0, absint($policy_raw['refresh_after_seconds']))) : 0;
        $remote_policy['version'] = isset($policy_raw['version']) && is_scalar($policy_raw['version']) ? absint($policy_raw['version']) : 0;

        $initial_raw = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
        $initial_raw = is_array($initial_raw) ? $initial_raw : array();
        $initial_sync = array();
        foreach (array('content_page', 'product_page', 'taxonomy_index', 'taxonomy_offset') as $key) {
            $initial_sync[$key] = isset($initial_raw[$key]) && is_scalar($initial_raw[$key]) ? absint($initial_raw[$key]) : 0;
        }
        foreach (array('content_done', 'product_done', 'taxonomy_done') as $key) {
            $initial_sync[$key] = isset($initial_raw[$key]) && $initial_raw[$key] === true;
        }
        $initial_sync['product_event'] = isset($initial_raw['product_event']) && is_scalar($initial_raw['product_event']) ? self::sanitize_product_snapshot_event($initial_raw['product_event']) : '';
        $initial_sync['taxonomy_names'] = array();
        if (isset($initial_raw['taxonomy_names']) && is_array($initial_raw['taxonomy_names'])) {
            foreach (array_slice($initial_raw['taxonomy_names'], 0, 50) as $taxonomy) {
                if (!is_scalar($taxonomy)) {
                    continue;
                }
                $taxonomy = sanitize_key((string) $taxonomy);
                if ($taxonomy !== '') {
                    $initial_sync['taxonomy_names'][] = $taxonomy;
                }
            }
            $initial_sync['taxonomy_names'] = array_values(array_unique($initial_sync['taxonomy_names']));
        }
        foreach (array('started_at_gmt', 'updated_at_gmt') as $key) {
            $initial_sync[$key] = isset($initial_raw[$key]) && is_scalar($initial_raw[$key]) ? sanitize_text_field((string) $initial_raw[$key]) : '';
        }
        $response = rest_ensure_response(array(
            'ok' => true,
            'plugin' => 'metisbot-ai-connector',
            'version' => self::VERSION,
            'site_url' => MetisBot_AI_Languages::site_home_url(),
            'woocommerce_active' => $this->is_woocommerce_active(),
            'widget_enabled' => $options['widget_enabled'] === '1',
            'wordpress_sync_enabled' => $options['wordpress_sync_enabled'] === '1',
            'wordpress_taxonomy_sync_enabled' => $options['wordpress_taxonomy_sync_enabled'] === '1',
            'product_endpoint_enabled' => $options['woo_endpoint_enabled'] === '1',
            'webhook_enabled' => $options['webhook_enabled'] === '1',
            'remote_logging_enabled' => $options['remote_logging_enabled'] === '1',
            'platform_url' => MetisBot_AI_Platform::origin(),
            'currency' => $this->is_woocommerce_active() ? get_woocommerce_currency() : null,
            'health_report_enabled' => $this->get_remote_health_url($options) !== '',
            'last_health_report_gmt' => $last_health_report_gmt,
            'next_health_report_gmt' => $this->get_next_health_report_gmt(),
            'platform_subscription_status' => $platform_status,
            'capabilities' => $capabilities,
            'connector_policy' => $remote_policy,
            'effective_sync' => array('wordpressContent' => $this->effective_wordpress_content_enabled($options), 'wordpressTaxonomies' => $this->effective_wordpress_taxonomy_enabled($options), 'woocommerce' => $this->effective_woocommerce_enabled($options)),
            'initial_sync' => $initial_sync,
            'webhook_queue' => class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status() : array(),
            'webhook_event_subscriptions' => $this->get_webhook_event_subscriptions($options),
            'compatibility_risks' => $this->detect_compatibility_risks(),
            'time_gmt' => gmdate('c'),
        ));
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function rest_health($request)
    {
        $deep_param = $this->rest_scalar_param($request, 'deep', '');
        $deep = $deep_param === '1' || $deep_param === 'true';
        $response = rest_ensure_response($this->run_health_check($deep));
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function rest_diagnostic($request)
    {
        $response = rest_ensure_response($this->build_diagnostic_report(false));
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        return $response;
    }

    public function rest_products($request)
    {
        $page = max(1, absint($this->rest_scalar_param($request, 'page', 1)));
        $per_page = absint($this->rest_scalar_param($request, 'per_page', 50));
        if ($per_page < 1) {
            $per_page = 50;
        }
        if ($per_page > 100) {
            $per_page = 100;
        }

        $options = $this->get_options();
        $statuses = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
        $requested_status = sanitize_text_field((string) $this->rest_scalar_param($request, 'status', ''));
        if ($requested_status !== '') {
            $requested = array_filter(array_map('sanitize_key', array_map('trim', explode(',', $requested_status))));
            $allowed = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
            $statuses = array_values(array_unique(array_intersect($requested, $allowed)));
            if (empty($statuses)) {
                $statuses = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
            }
        }

        $post_types = array('product');
        $include_variations = in_array(strtolower((string) $this->rest_scalar_param($request, 'include_variations', '')), array('1', 'true', 'yes'), true);
        if ($include_variations && $this->capability_enabled('woocommerce_pro', $options)) {
            $post_types[] = 'product_variation';
        }

        $date_query = array();
        $modified_after = $this->normalize_gmt_datetime($this->rest_scalar_param($request, 'modified_after', ''));
        $modified_before = $this->normalize_gmt_datetime($this->rest_scalar_param($request, 'modified_before', ''));
        if ($modified_after) {
            $date_query[] = array('column' => 'post_modified_gmt', 'after' => $modified_after, 'inclusive' => false);
        }
        if ($modified_before) {
            $date_query[] = array('column' => 'post_modified_gmt', 'before' => $modified_before, 'inclusive' => true);
        }

        $orderby = sanitize_key((string) $this->rest_scalar_param($request, 'orderby', ''));
        $orderby = in_array($orderby, array('ID', 'id', 'modified', 'date', 'title'), true) ? $orderby : 'ID';
        if ($orderby === 'id') {
            $orderby = 'ID';
        }
        $order = strtoupper(sanitize_key((string) $this->rest_scalar_param($request, 'order', '')));
        $order = in_array($order, array('ASC', 'DESC'), true) ? $order : 'ASC';

        try {
            $query = $this->query_in_all_languages(array(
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
                if (MetisBot_AI_Languages::is_in_inactive_language($product_id)) {
                    continue;
                }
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
        $product_id = absint($this->rest_scalar_param($request, 'id', 0));

        try {
            $product = wc_get_product($product_id);
            if (!$product) {
                return new WP_Error('metisbot_ai_product_not_found', 'Product not found.', array('status' => 404));
            }

            $options = $this->get_options();
            if ($product instanceof WC_Product_Variation) {
                // 2.1: the catalog takes variations inside their parent product.
                $parent = wc_get_product(absint($product->get_parent_id()));
                if (!$parent) {
                    return new WP_Error('metisbot_ai_product_not_found', 'Product not found.', array('status' => 404));
                }
                $product = $parent;
                $product_id = absint($product->get_id());
            }
            // Bug hunt 2 (BH2-P12): the same statuses as the products list; "include unpublished" never meant trash,
            // auto-draft or scheduled (future) products.
            $allowed_statuses = $options['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
            if (!in_array(get_post_status($product_id), $allowed_statuses, true) || MetisBot_AI_Languages::is_in_inactive_language($product_id)) {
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

        $order_id = absint($this->rest_scalar_param($request, 'id', 0));
        $customer = sanitize_text_field((string) $this->rest_scalar_param($request, 'customer', ''));

        if (!$order_id || $customer === '') {
            return new WP_Error('metisbot_ai_order_bad_request', 'Order id and customer verifier are required.', array('status' => 400));
        }

        try {
            $order = wc_get_order($order_id);
            // Bug hunt 5 C1: a refund id gives a WC_Order_Refund, which has no billing data; it is not an order.
            if (!$order || (class_exists('WC_Order') && !($order instanceof WC_Order))) {
                return new WP_Error('metisbot_ai_order_not_found', 'Order not found.', array('status' => 404));
            }

            if (!$this->is_order_tracking_customer_authorized($order, $customer)) {
                return new WP_Error('metisbot_ai_order_forbidden', 'Order verification failed.', array('status' => 403));
            }

            $response = rest_ensure_response($this->map_order_for_ai($order));
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            return $response;
        } catch (Throwable $e) {
            $this->log('error', 'Order endpoint failed.', array('order_id' => $order_id, 'error' => $e->getMessage()));
            return new WP_Error('metisbot_ai_order_failed', 'Order endpoint failed.', array('status' => 500));
        }
    }

    /** Contacts: how many orders customer-orders returns (the newest ones). */
    const CUSTOMER_ORDERS_LIMIT = 10;

    /**
     * Contacts (22 Dec 2026): GET metisbot/v1/customer-orders?email=...&phone=... (at least one; email up to 254
     * characters, phone up to 32). The last ten orders whose billing email is the email (trimmed, any case) or whose
     * billing phone is the phone (see normalize_contact_phone), newest first, any status but trash, auto-draft and
     * checkout-draft. Each order carries only id, number, status, its label, total, currency, creation time (UTC),
     * its wp-admin edit URL and item count: no name, address, payment method or items. No match is an empty list.
     */
    public function rest_customer_orders($request)
    {
        if (!function_exists('wc_get_orders')) {
            return new WP_Error('metisbot_ai_woocommerce_missing', 'WooCommerce is not active.', array('status' => 503));
        }

        $bad_request = new WP_Error('metisbot_ai_customer_orders_bad_request', 'A valid email or phone is required.', array('status' => 400));
        $email_raw = is_object($request) && method_exists($request, 'get_param') ? $request->get_param('email') : null;
        $phone_raw = is_object($request) && method_exists($request, 'get_param') ? $request->get_param('phone') : null;
        if (($email_raw !== null && !is_scalar($email_raw)) || ($phone_raw !== null && !is_scalar($phone_raw))) {
            return $bad_request;
        }
        $email = $email_raw === null ? '' : trim((string) $email_raw);
        $phone_input = $phone_raw === null ? '' : trim((string) $phone_raw);
        if ($email === '' && $phone_input === '') {
            return $bad_request;
        }
        $email_length = self::contact_text_length($email);
        $phone_length = self::contact_text_length($phone_input);
        if ($email_length === false || $email_length > 254 || $phone_length === false || $phone_length > 32) {
            return $bad_request;
        }
        if ($email !== '' && !preg_match('/^[^\s@<>"\x00-\x1F\x7F]+@[^\s@<>"\x00-\x1F\x7F]+$/u', $email)) {
            return $bad_request;
        }
        $email = strtolower($email);
        $phone = '';
        if ($phone_input !== '') {
            if (!preg_match('/^[0-9\s+\-().\x{06F0}-\x{06F9}\x{0660}-\x{0669}]+$/u', $phone_input)) {
                return $bad_request;
            }
            $phone = self::normalize_contact_phone($phone_input);
            if (strlen($phone) < 8 || strlen($phone) > 15) {
                return $bad_request;
            }
        }

        try {
            $orders = $this->find_contact_orders($email, $phone);
            $mapped = array();
            foreach ($orders as $order) {
                $mapped[] = $this->map_contact_order($order);
            }
            $response = rest_ensure_response(array('orders' => $mapped, 'count' => count($mapped)));
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            return $response;
        } catch (Throwable $e) {
            // Never the email or phone: the log is not a place for customer contact data.
            $this->log('error', 'Customer orders endpoint failed.', array('error' => $e->getMessage()));
            return new WP_Error('metisbot_ai_customer_orders_failed', 'Customer orders endpoint failed.', array('status' => 500));
        }
    }

    /** Characters in a UTF-8 string, or false when it is not valid UTF-8. */
    private static function contact_text_length($value)
    {
        $value = (string) $value;
        if ($value === '') {
            return 0;
        }
        if (!preg_match('//u', $value)) {
            return false;
        }
        $count = preg_match_all('/./us', $value);
        return $count === false ? false : (int) $count;
    }

    /**
     * Contacts: one form per phone number. Persian and Arabic-Indic digits become ASCII, everything else but digits
     * goes, and the Iranian forms 0098 9XX..., 98 9XX... and 09XX... all become the 10-digit 9XXXXXXXXX. Other numbers
     * stay as their digits.
     */
    private static function normalize_contact_phone($value)
    {
        $digits = self::order_phone_digits($value);
        if (strlen($digits) === 14 && strpos($digits, '00989') === 0) {
            return substr($digits, 4);
        }
        if (strlen($digits) === 12 && strpos($digits, '989') === 0) {
            return substr($digits, 2);
        }
        if (strlen($digits) === 11 && strpos($digits, '09') === 0) {
            return substr($digits, 1);
        }
        return $digits;
    }

    /**
     * The ways a store usually has a normalized phone in _billing_phone, for the database lookup. The final match
     * is always normalize_contact_phone on both sides, so a form missing here only means a store number written in
     * an unusual way is not found.
     */
    private static function contact_phone_candidates($phone)
    {
        $phone = (string) $phone;
        if (preg_match('/^9\d{9}$/', $phone)) {
            $local = '0' . $phone;
            $candidates = array(
                $local,
                $phone,
                '98' . $phone,
                '+98' . $phone,
                '0098' . $phone,
                '+98 ' . substr($phone, 0, 3) . ' ' . substr($phone, 3, 3) . ' ' . substr($phone, 6),
                substr($local, 0, 4) . ' ' . substr($local, 4, 3) . ' ' . substr($local, 7),
                substr($local, 0, 4) . '-' . substr($local, 4, 3) . '-' . substr($local, 7),
                strtr($local, array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹')),
            );
        } else {
            $candidates = array($phone, '+' . $phone, '00' . $phone, '0' . $phone);
        }
        return array_values(array_unique($candidates));
    }

    /** True when WooCommerce keeps orders in its own tables (HPOS) rather than in posts and post meta. */
    private static function orders_use_custom_tables()
    {
        $class = 'Automattic\\WooCommerce\\Utilities\\OrderUtil';
        if (!class_exists($class) || !method_exists($class, 'custom_orders_table_usage_is_enabled')) {
            return false;
        }
        try {
            return (bool) call_user_func(array($class, 'custom_orders_table_usage_is_enabled'));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Order statuses customer-orders lists: every registered one but trash, auto-draft and checkout-draft. */
    private static function contact_order_statuses()
    {
        $statuses = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : array();
        $statuses = is_array($statuses) ? array_keys($statuses) : array();
        $statuses = array_values(array_diff(array_filter($statuses, 'is_string'), array('wc-trash', 'wc-auto-draft', 'wc-checkout-draft', 'trash', 'auto-draft', 'checkout-draft')));
        if (empty($statuses)) {
            $statuses = array('wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed');
        }
        return $statuses;
    }

    /**
     * Contacts: the newest orders of a contact through WooCommerce's CRUD API (wc_get_orders), posts or HPOS.
     * Email: billing_email (an orders-table column under HPOS, the _billing_email meta otherwise). Phone: the
     * candidate forms against _billing_phone (the billing_phone query var, an IN meta query) or, under HPOS, the
     * billing address phone (field_query). Every order is then checked again in PHP with the normalized forms, so
     * a query argument a WooCommerce version ignores can only lose matches, never return someone else's orders.
     */
    private function find_contact_orders($email, $phone)
    {
        $base = array(
            'limit' => self::CUSTOMER_ORDERS_LIMIT,
            'orderby' => 'date',
            'order' => 'DESC',
            'type' => 'shop_order',
            'status' => self::contact_order_statuses(),
            'return' => 'objects',
        );
        $queries = array();
        if ($email !== '') {
            $queries[] = array_merge($base, array('billing_email' => $email));
        }
        if ($phone !== '') {
            $candidates = self::contact_phone_candidates($phone);
            if (self::orders_use_custom_tables()) {
                $queries[] = array_merge($base, array('field_query' => array(array('field' => 'billing_phone', 'value' => $candidates, 'compare' => 'IN'))));
            } else {
                $queries[] = array_merge($base, array('billing_phone' => $candidates));
            }
        }

        $excluded = array('trash', 'auto-draft', 'checkout-draft');
        $found = array();
        foreach ($queries as $query) {
            $result = wc_get_orders($query);
            if (is_object($result) && isset($result->orders)) {
                $result = $result->orders;
            }
            foreach (is_array($result) ? $result : array() as $order) {
                if (!is_object($order) || (class_exists('WC_Order') && !($order instanceof WC_Order))) {
                    continue;
                }
                $id = (int) $order->get_id();
                $status = $order->get_status();
                if ($id <= 0 || isset($found[$id]) || !is_scalar($status) || in_array((string) $status, $excluded, true)) {
                    continue;
                }
                $billing_email = $order->get_billing_email();
                $billing_phone = $order->get_billing_phone();
                $email_match = $email !== '' && is_scalar($billing_email) && strtolower(trim((string) $billing_email)) === $email;
                $phone_match = $phone !== '' && is_scalar($billing_phone) && self::normalize_contact_phone((string) $billing_phone) === $phone;
                if ($email_match || $phone_match) {
                    $found[$id] = $order;
                }
            }
        }

        $orders = array_values($found);
        usort($orders, static function ($a, $b) {
            $created_a = $a->get_date_created();
            $created_b = $b->get_date_created();
            $time_a = $created_a instanceof DateTimeInterface ? $created_a->getTimestamp() : 0;
            $time_b = $created_b instanceof DateTimeInterface ? $created_b->getTimestamp() : 0;
            if ($time_a !== $time_b) {
                return $time_b <=> $time_a;
            }
            return (int) $b->get_id() <=> (int) $a->get_id();
        });
        return array_slice($orders, 0, self::CUSTOMER_ORDERS_LIMIT);
    }

    /** Contacts: one order for MetisBot's contact card (data minimisation: no name, address, payment or items). */
    private function map_contact_order($order)
    {
        $id = (int) $order->get_id();
        $number = $order->get_order_number();
        $status = $order->get_status();
        $status = is_scalar($status) ? (string) $status : '';
        $label = function_exists('wc_get_order_status_name') ? wc_get_order_status_name($status) : $status;
        $total = $order->get_total();
        $currency = $order->get_currency();
        $created = $order->get_date_created();
        $admin_url = method_exists($order, 'get_edit_order_url')
            ? $order->get_edit_order_url()
            : admin_url('post.php?post=' . $id . '&action=edit');
        $item_count = method_exists($order, 'get_item_count') ? $order->get_item_count() : 0;

        return array(
            'id' => $id,
            'number' => is_scalar($number) && (string) $number !== '' ? (string) $number : (string) $id,
            'status' => $status,
            'status_label' => is_scalar($label) ? sanitize_text_field((string) $label) : $status,
            'total' => is_scalar($total) && is_numeric($total) ? (string) $total : '0',
            'currency' => is_scalar($currency) ? (string) $currency : '',
            'created_at' => $created instanceof DateTimeInterface ? gmdate('Y-m-d\TH:i:s\Z', $created->getTimestamp()) : null,
            'admin_url' => is_string($admin_url) ? esc_url_raw($admin_url) : '',
            'item_count' => is_scalar($item_count) && is_numeric($item_count) ? (int) $item_count : 0,
        );
    }

    /** Digits of a phone number; Persian and Arabic-Indic digits count as digits. */
    private static function order_phone_digits($value)
    {
        $value = strtr((string) $value, array(
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ));
        return preg_replace('/\D+/', '', $value);
    }

    /**
     * 2.1.3: whether two phone numbers are the same number written in different forms.
     * Both sides lose separators, the international prefix 00 and the trunk zero (09121234567 -> 9121234567,
     * +98 912 123 4567 / 0098... -> 989121234567). They match when those national numbers are equal, or when one is
     * the other plus a 1-3 digit country code, and the matched part has at least 8 digits. A shorter caller number
     * of 8-9 digits only counts as the store number minus its country code when the store wrote that number with
     * + or 00; otherwise it is a bare suffix. No partial or last-digits matches.
     */
    private static function order_phones_match($billing_raw, $customer_raw)
    {
        $billing = ltrim(self::order_phone_digits($billing_raw), '0');
        $customer = ltrim(self::order_phone_digits($customer_raw), '0');
        if (strlen($billing) < 8 || strlen($customer) < 8) {
            return false;
        }
        if (hash_equals($billing, $customer)) {
            return true;
        }

        $extra = strlen($customer) - strlen($billing);
        if ($extra >= 1 && $extra <= 3) {
            // The caller added a country code to the whole store number.
            return hash_equals($billing, substr($customer, $extra));
        }
        if ($extra <= -1 && $extra >= -3) {
            // The caller left out the country code the store number carries.
            $billing_international = (bool) preg_match('/^(\+|00)/', preg_replace('/[^\d+]+/', '', strtr((string) $billing_raw, array('۰' => '0', '٠' => '0'))));
            if (strlen($customer) < 10 && !$billing_international) {
                return false;
            }
            return hash_equals($customer, substr($billing, -$extra));
        }
        return false;
    }

    private function is_order_tracking_customer_authorized($order, $customer)
    {
        if (!is_scalar($customer)) {
            return false;
        }
        $customer = trim((string) $customer);
        if ($customer === '') {
            return false;
        }

        $normalized = strtolower($customer);
        $digits = self::order_phone_digits($customer);
        $billing_email_raw = $order->get_billing_email();
        $billing_phone_raw = $order->get_billing_phone();
        $order_key_raw = $order->get_order_key();
        $billing_email = is_scalar($billing_email_raw) ? strtolower((string) $billing_email_raw) : '';
        $billing_phone = is_scalar($billing_phone_raw) ? self::order_phone_digits((string) $billing_phone_raw) : '';
        $order_key = is_scalar($order_key_raw) ? (string) $order_key_raw : '';

        if ($billing_email !== '' && hash_equals($billing_email, $normalized)) {
            return true;
        }

        if ($billing_phone !== '' && $digits !== '' && hash_equals($billing_phone, $digits)) {
            return true;
        }
        // 2.1.3: the same number with or without the country code, 00 or trunk zero (09121234567, +98 912 123 4567,
        // 00989121234567, 989121234567, Persian digits). See order_phones_match.
        if ($billing_phone !== '' && $digits !== '' && self::order_phones_match((string) $billing_phone_raw, $customer)) {
            return true;
        }

        if ($order_key !== '' && hash_equals($order_key, $customer)) {
            return true;
        }

        return false;
    }

    private function map_order_for_ai($order)
    {
        $string_value = static function ($value) {
            return is_scalar($value) ? (string) $value : '';
        };
        $int_value = static function ($value) {
            return is_scalar($value) && is_numeric($value) ? (int) $value : 0;
        };
        $float_value = static function ($value) {
            return is_scalar($value) && is_numeric($value) ? (float) $value : 0.0;
        };

        $items = array();
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $items[] = array(
                'name'     => self::plain_text_for_ai($item->get_name()),
                'sku'      => $product ? $string_value($product->get_sku()) : '',
                'quantity' => $int_value($item->get_quantity()),
                'total'    => $float_value($item->get_total()),
            );
        }

        $tracking = self::order_tracking_from_meta($order);
        $estimated_delivery = self::order_estimated_delivery($order);

        $created = $order->get_date_created();

        return array(
            'found'          => true,
            'authorized'     => true,
            'order_id'       => (int) $order->get_id(),
            'order_number'   => $string_value($order->get_order_number()),
            'status'         => $string_value($order->get_status()),
            'created_at_utc' => $created ? $created->date('c') : null,
            'total'          => $float_value($order->get_total()),
            'currency'       => $string_value($order->get_currency()),
            'payment_method' => $string_value($order->get_payment_method_title()),
            'customer_name'  => trim($string_value($order->get_billing_first_name()) . ' ' . $string_value($order->get_billing_last_name())),
            'tracking_number'=> $tracking['number'],
            'tracking_url'   => $tracking['url'],
            'items'          => $items,
            // 2.2.0: 'iran_post' when the code is an Iran Post parcel code (MetisBot then links tracking.post.ir), else
            // the shipment-tracking provider slug or ''. Never personal data.
            'tracking_carrier' => $tracking['carrier'],
            // 2.2.0: the expected delivery day (Y-m-d, store time) when a delivery-date plugin or the
            // metisbot_ai_order_estimated_delivery filter gives one, else ''.
            'estimated_delivery' => $estimated_delivery,
        );
    }

    /**
     * 2.2.0: the order's parcel tracking code, link and carrier, in this order of sources:
     * 1. post_barcode (Persian WooCommerce Shipping / Tapin): an Iran Post parcel code, carrier 'iran_post';
     * 2. _wc_shipment_tracking_items (WooCommerce Shipment Tracking / Advanced Shipment Tracking): the newest entry with
     *    a tracking number, its custom_tracking_link or tracking_url, and its provider slug ('iran_post' for Iran Post);
     * 3. 2.3.5: the Iranian shipping plugins that keep the code under their own key (read from each plugin's source, 8 Dec 2026):
     *    postex_shipping_data (Postex: one entry per parcel, the newest with a tracking_code, carrier from courier_name);
     *    _cod24_info['barcode'] (COD24: carrier 'iran_post' for shipping_type post, 'tipax' for Tipax);
     *    _salam_gate_tracking_code, then _basalam_order_tracking_code (Woosalam / Basalam: Iran Post codes);
     *    _iranot_tracking_code (+ _iranot_carrier, 'post-*' ids are Iran Post), _jetexir_ir_post_tracking_code and
     *    _todpir_tracking_code (small Iran Post tracking plugins);
     * 4. the plain _tracking_number / _tracking_url meta (older stores).
     * Only scalar values are read; anything else is ignored. Returns array('number' => '', 'url' => '', 'carrier' => '').
     */
    private static function order_tracking_from_meta($order)
    {
        $scalar = static function ($value) {
            return is_scalar($value) ? trim((string) $value) : '';
        };
        $result = array('number' => '', 'url' => '', 'carrier' => '');

        $barcode = $scalar($order->get_meta('post_barcode', true));
        if ($barcode !== '') {
            $result['number'] = $barcode;
            $result['carrier'] = 'iran_post';
            return $result;
        }

        $shipment_items = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($shipment_items) && !empty($shipment_items)) {
            foreach (array_reverse(array_values($shipment_items)) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $number = isset($entry['tracking_number']) ? $scalar($entry['tracking_number']) : '';
                if ($number === '') {
                    continue;
                }
                $url = isset($entry['custom_tracking_link']) ? $scalar($entry['custom_tracking_link']) : '';
                if ($url === '' && isset($entry['tracking_url'])) {
                    $url = $scalar($entry['tracking_url']);
                }
                $provider = isset($entry['tracking_provider']) ? $scalar($entry['tracking_provider']) : '';
                if ($provider === '' && isset($entry['custom_tracking_provider'])) {
                    $provider = $scalar($entry['custom_tracking_provider']);
                }
                $result['number'] = $number;
                $result['url'] = $url;
                $result['carrier'] = self::tracking_carrier_slug($provider);
                return $result;
            }
        }

        $iranian = self::order_tracking_from_iranian_meta($order, $scalar);
        if ($iranian !== null) {
            return $iranian;
        }

        $result['number'] = $scalar($order->get_meta('_tracking_number', true));
        $result['url'] = $scalar($order->get_meta('_tracking_url', true));
        return $result;
    }

    /**
     * 2.3.5: source 3 of order_tracking_from_meta, the Iranian shipping plugins with their own meta key, in this order:
     * Postex, COD24, Woosalam / Basalam, hoomanostadmehri (iranot), Jetexir, track-order-details-for-post-ir.
     * Returns the first code found as array('number', 'url' => '', 'carrier'), or null when none of them has one.
     */
    private static function order_tracking_from_iranian_meta($order, $scalar)
    {
        $found = static function ($number, $carrier) {
            return array('number' => $number, 'url' => '', 'carrier' => $carrier);
        };

        $parcels = $order->get_meta('postex_shipping_data', true);
        if (is_array($parcels) && !empty($parcels)) {
            foreach (array_reverse(array_values($parcels)) as $parcel) {
                if (!is_array($parcel) || !isset($parcel['tracking_code'])) {
                    continue;
                }
                $number = $scalar($parcel['tracking_code']);
                if ($number !== '') {
                    $courier = isset($parcel['courier_name']) ? $scalar($parcel['courier_name']) : '';
                    return $found($number, self::tracking_carrier_slug($courier));
                }
            }
        }

        $cod24 = $order->get_meta('_cod24_info', true);
        if (is_array($cod24) && isset($cod24['barcode'])) {
            $number = $scalar($cod24['barcode']);
            if ($number !== '') {
                $type = isset($cod24['shipping_type']) ? strtolower($scalar($cod24['shipping_type'])) : '';
                return $found($number, $type === 'post' ? 'iran_post' : ($type === 'tipax' ? 'tipax' : ''));
            }
        }

        foreach (array('_salam_gate_tracking_code', '_basalam_order_tracking_code') as $key) {
            $number = $scalar($order->get_meta($key, true));
            if ($number !== '') {
                return $found($number, 'iran_post');
            }
        }

        $number = $scalar($order->get_meta('_iranot_tracking_code', true));
        if ($number !== '') {
            $carrier = $scalar($order->get_meta('_iranot_carrier', true));
            return $found($number, ($carrier === '' || preg_match('/^post([_-]|$)/i', $carrier)) ? 'iran_post' : self::tracking_carrier_slug($carrier));
        }

        foreach (array('_jetexir_ir_post_tracking_code', '_todpir_tracking_code') as $key) {
            $number = $scalar($order->get_meta($key, true));
            if ($number !== '') {
                return $found($number, 'iran_post');
            }
        }

        return null;
    }

    /** 2.2.0: 'iran_post' for an Iran Post provider name or slug, else a lower-case a-z0-9_- slug of at most 40 characters. */
    private static function tracking_carrier_slug($provider)
    {
        $provider = trim((string) $provider);
        if ($provider === '') {
            return '';
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($provider, 'UTF-8') : strtolower($provider);
        if (preg_match('/iran[\s_-]*post|post[\s_-]*(of[\s_-]*)?iran|^post[\s_-]*ir$|tracking\.post\.ir|پست/u', $lower)) {
            return 'iran_post';
        }
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $lower);
        $slug = trim((string) $slug, '-');
        return substr($slug, 0, 40);
    }

    /**
     * 2.2.0: the order's expected delivery day as Y-m-d, or ''. Read from the delivery-date plugins that store it on the
     * order (checked 8 Dec 2026 against their wordpress.org source or vendor docs):
     * Order Delivery Date Pro / Lite (_orddd_timestamp / _orddd_lite_timestamp: midnight UTC of the day),
     * Orderable (_orderable_order_timestamp: already shifted to the site's time zone), Iconic Delivery Slots
     * (jckwds_timestamp, _jckwds_timestamp before 1.24: a real timestamp, read in the site's time zone) and
     * Coderockz Delivery & Pickup (delivery_date: Y-m-d). Persian Woo Shipping / Tapin and the shipment-tracking
     * plugins store no delivery date. A site can give its own date through the metisbot_ai_order_estimated_delivery
     * filter (Y-m-d or a timestamp). Only a real calendar date is returned.
     */
    private static function order_estimated_delivery($order)
    {
        $date = '';
        $utc_day_keys = array('_orddd_timestamp', '_orddd_lite_timestamp', '_orderable_order_timestamp');
        foreach ($utc_day_keys as $key) {
            $date = self::delivery_day_from_value($order->get_meta($key, true), false);
            if ($date !== '') {
                break;
            }
        }
        if ($date === '') {
            foreach (array('jckwds_timestamp', '_jckwds_timestamp') as $key) {
                $date = self::delivery_day_from_value($order->get_meta($key, true), true);
                if ($date !== '') {
                    break;
                }
            }
        }
        if ($date === '') {
            $date = self::delivery_day_from_value($order->get_meta('delivery_date', true), false);
        }

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('metisbot_ai_order_estimated_delivery', $date, $order);
            $date = self::delivery_day_from_value($filtered, true);
        }
        return $date;
    }

    /**
     * 2.2.0: a Y-m-d day from a Y-m-d string or a unix timestamp ($site_time_zone: read the timestamp in the site's time
     * zone, else as a UTC day), or '' for anything else (non-scalar, impossible date, before 2000 or after 2100).
     */
    private static function delivery_day_from_value($value, $site_time_zone)
    {
        if (!is_scalar($value) || is_bool($value)) {
            return '';
        }
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
        } elseif (preg_match('/^\d{9,11}$/', $text)) {
            $timestamp = (int) $text;
            $formatted = ($site_time_zone && function_exists('wp_date')) ? wp_date('Y-m-d', $timestamp) : gmdate('Y-m-d', $timestamp);
            if (!is_string($formatted) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $formatted, $m)) {
                return '';
            }
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
        } else {
            return '';
        }
        if ($year < 2000 || $year > 2100 || !checkdate($month, $day, $year)) {
            return '';
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * One product as MetisBot reads it. On a WPML site it is read in the product's own language, so category names,
     * attribute names and links are not those of the page or job that sends it.
     */
    private function map_product_for_ai($product)
    {
        $payload = MetisBot_AI_Languages::in_language_of($product->get_id(), function () use ($product) {
            return $this->map_product_fields_for_ai($product);
        });
        $translation = MetisBot_AI_Languages::payload(MetisBot_AI_Languages::post_translation($product->get_id()));
        if ($translation !== null && is_array($payload)) {
            $payload['translation'] = $translation;
        }
        return $payload;
    }

    private function map_product_fields_for_ai($product)
    {
        $string_value = static function ($value) {
            return is_scalar($value) ? (string) $value : '';
        };
        $numeric_or_null = static function ($value) {
            return is_scalar($value) && is_numeric($value) ? $value + 0 : null;
        };
        $int_list = static function ($values) {
            $result = array();
            foreach (is_array($values) ? $values : array() as $value) {
                if (is_scalar($value) && absint($value) > 0) {
                    $result[] = absint($value);
                }
            }
            return array_values(array_unique($result));
        };
        $product_id = $product->get_id();
        $is_variation = $product instanceof WC_Product_Variation;
        $woo_pro = $this->capability_enabled('woocommerce_pro');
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
                'name'     => self::plain_text_for_ai(get_the_title($image_id)),
                'alt'      => self::plain_text_for_ai(get_post_meta($image_id, '_wp_attachment_image_alt', true)),
                'position' => $position,
            );
            $position++;
        }

        $attributes = array();
        if ($is_variation) {
            foreach ($product->get_variation_attributes() as $raw_name => $raw_value) {
                $taxonomy = is_scalar($raw_name) ? str_replace('attribute_', '', (string) $raw_name) : '';
                $value = is_scalar($raw_value) ? (string) $raw_value : '';
                $store_value = $value;
                $label = $taxonomy !== '' ? MetisBot_AI_Languages::attribute_label($string_value(wc_attribute_label($taxonomy)), $product_id) : '';

                if (taxonomy_exists($taxonomy)) {
                    $term = get_term_by('slug', $raw_value, $taxonomy);
                    if ($term && !is_wp_error($term)) {
                        $value = isset($term->name) && is_scalar($term->name) ? (string) $term->name : '';
                    }
                }

                $attributes[] = array(
                    'id'           => 0,
                    'name'         => self::plain_text_for_ai($label ?: $taxonomy),
                    'slug'         => $taxonomy,
                    'options'      => array_values(array_filter(array(self::plain_text_for_ai($value)), 'strlen')),
                    'option_slugs' => $value !== '' && $store_value !== '' ? array($store_value) : array(),
                );
            }
        } else {
            foreach ($product->get_attributes() as $attribute) {
                if (!is_object($attribute) || !method_exists($attribute, 'get_name')) {
                    continue;
                }

                $attribute_slug_raw = $attribute->get_name();
                $attribute_slug = is_scalar($attribute_slug_raw) ? (string) $attribute_slug_raw : '';
                if ($attribute_slug === '') {
                    continue;
                }
                $name = MetisBot_AI_Languages::attribute_label($string_value(wc_attribute_label($attribute_slug)), $product_id);
                $attr_options = array();
                // #9: the value WooCommerce itself stores and accepts for each option, in the same order as the options:
                // a global attribute's term slug (the name can be Persian while the slug is "red"), a local attribute's
                // option text.
                $attr_option_slugs = array();

                if (method_exists($attribute, 'is_taxonomy') && $attribute->is_taxonomy()) {
                    $terms = wc_get_product_terms($product_id, $attribute_slug, array('fields' => 'all'));
                    if (is_array($terms)) {
                        foreach ($terms as $term) {
                            if (!is_object($term) || !isset($term->name, $term->slug) || !is_scalar($term->name) || !is_scalar($term->slug)) {
                                continue;
                            }
                            if ((string) $term->name !== '' && (string) $term->slug !== '') {
                                $attr_options[] = (string) $term->name;
                                $attr_option_slugs[] = (string) $term->slug;
                            }
                        }
                    }
                } elseif (method_exists($attribute, 'get_options')) {
                    $raw_options = $attribute->get_options();
                    if (is_array($raw_options)) {
                        foreach ($raw_options as $raw_option) {
                            if (is_scalar($raw_option) && (string) $raw_option !== '') {
                                $attr_options[] = (string) $raw_option;
                                $attr_option_slugs[] = (string) $raw_option;
                            }
                        }
                    }
                }

                $attributes[] = array(
                    'id'        => method_exists($attribute, 'get_id') && is_scalar($attribute->get_id()) ? absint($attribute->get_id()) : 0,
                    'name'      => self::plain_text_for_ai($name),
                    'slug'      => $attribute_slug,
                    'options'   => array_map(array(__CLASS__, 'plain_text_for_ai'), $attr_options),
                    'option_slugs' => $attr_option_slugs,
                    'variation' => method_exists($attribute, 'get_variation') ? (bool) $attribute->get_variation() : false,
                    'visible'   => method_exists($attribute, 'get_visible') ? (bool) $attribute->get_visible() : true,
                    'position'  => method_exists($attribute, 'get_position') && is_scalar($attribute->get_position()) ? absint($attribute->get_position()) : 0,
                );
            }
        }

        $categories = array();
        $terms = wp_get_post_terms($taxonomy_source_id, 'product_cat');
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                if (!is_object($term) || !isset($term->term_id, $term->name) || !is_scalar($term->term_id) || !is_scalar($term->name)) {
                    continue;
                }
                $categories[] = array('id' => absint($term->term_id), 'name' => self::plain_text_for_ai($term->name), 'menu_order' => 0);
            }
        }

        $tags = array();
        $tag_terms = wp_get_post_terms($taxonomy_source_id, 'product_tag');
        if (!is_wp_error($tag_terms)) {
            foreach ($tag_terms as $term) {
                if (!is_object($term) || !isset($term->term_id, $term->name) || !is_scalar($term->term_id) || !is_scalar($term->name)) {
                    continue;
                }
                $tags[] = array('id' => absint($term->term_id), 'name' => self::plain_text_for_ai($term->name), 'menu_order' => 0);
            }
        }

        $related_source_id = $parent_id ?: $product_id;

        // Bug hunt 2 (BH2-P1): a password-protected product (Visibility "Password protected", which a variation takes
        // from its parent) shows its name and price in the shop, but its texts only to readers who know the password.
        // The public assistant must not learn them, as for password-protected posts.
        $texts_protected = $this->is_password_protected_post(get_post($parent_id ?: $product_id));

        $payload = array(
            'id'                => (int) $product_id,
            'parent_id'         => $parent_id ?: null,
            'parent_name'       => $parent_product ? self::plain_text_for_ai($parent_product->get_name()) : '',
            'name'              => self::plain_text_for_ai($product->get_name()),
            'slug'              => $string_value($product->get_slug()),
            'permalink'         => get_permalink($product_id),
            'type'              => $string_value($product->get_type()),
            'status'            => get_post_status($product_id),
            'modified_gmt'      => get_post_modified_time('c', true, $product_id),
            // #17: the same cleaning as post content (#11): <script>/<style>/<noscript>... go with their inner text
            // before wp_kses_post, which would drop only the tags and keep the code as product text.
            'short_description' => $texts_protected ? '' : wp_kses_post(self::clean_content_for_ai($string_value($product->get_short_description()))),
            'description'       => $texts_protected ? '' : wp_kses_post(self::clean_content_for_ai($string_value($product->get_description()))),
            'sku'               => $string_value($product->get_sku()),
            'price'             => $string_value($product->get_price()),
            'regular_price'     => $string_value($product->get_regular_price()),
            'sale_price'        => $string_value($product->get_sale_price()),
            'currency'          => $string_value(get_woocommerce_currency()),
            'on_sale'           => (bool) $product->is_on_sale(),
            'stock_status'      => $string_value($product->get_stock_status()),
            'stock_quantity'    => $product->managing_stock() ? $numeric_or_null($product->get_stock_quantity()) : null,
            'manage_stock'      => (bool) $product->managing_stock(),
            // #10: WooCommerce "Catalog visibility" (visible / catalog / search / hidden): a hidden product is not offered.
            'catalog_visibility' => method_exists($product, 'get_catalog_visibility') ? $string_value($product->get_catalog_visibility()) : '',
            // #10: whether the store takes orders without stock (no / notify / yes); with stock_status "onbackorder" the
            // product is a pre-order that ships later.
            'backorders'        => method_exists($product, 'get_backorders') ? $string_value($product->get_backorders()) : '',
            'related_ids'       => $int_list(wc_get_related_products($related_source_id, 10)),
            'upsell_ids'        => $parent_product ? $int_list($parent_product->get_upsell_ids()) : $int_list($product->get_upsell_ids()),
            'cross_sell_ids'    => $parent_product ? $int_list($parent_product->get_cross_sell_ids()) : $int_list($product->get_cross_sell_ids()),
            'images'            => $images,
            'attributes'        => $attributes,
            'categories'        => $categories,
            'tags'              => $tags,
        );

        // 2.1 (MetisBot product catalog): a variable product carries its variations, so one payload is one whole
        // catalog product with every variant, whatever the plan (WooCommerce Basic).
        if (!$is_variation && $string_value($product->get_type()) === 'variable') {
            $payload['variations'] = $this->map_variations_for_ai($product);
        }

        // #10: a grouped product is not bought itself (WooCommerce's price is only its cheapest child's price): it names
        // its children so MetisBot can show them with their own prices.
        if (!$is_variation && $string_value($product->get_type()) === 'grouped') {
            $payload['grouped_children'] = $this->map_grouped_children_for_ai($product);
        }

        // #10: an external (affiliate) product is bought on the partner's website, through its own link and button.
        if (!$is_variation && $string_value($product->get_type()) === 'external') {
            $external_url = method_exists($product, 'get_product_url') ? $string_value($product->get_product_url()) : '';
            $payload['product_url'] = $external_url !== '' ? esc_url_raw($external_url, array('http', 'https')) : '';
            $payload['button_text'] = method_exists($product, 'get_button_text') ? sanitize_text_field(self::plain_text_for_ai($product->get_button_text())) : '';
        }

        // 2.2 (complementary products): cross-sells are part of WooCommerce Basic, so the chat can offer what is
        // usually bought with a product. Related products and up-sells stay WooCommerce Pro.
        if (!$woo_pro) {
            $payload['related_ids'] = array();
            $payload['upsell_ids'] = array();
        }

        return $payload;
    }

    /**
     * The variations of a variable product for the MetisBot catalog (at most 250, the catalog limit). A variation being
     * deleted right now (before_delete_post) is left out. An empty option means "any value" of that attribute.
     */
    private function map_variations_for_ai($product)
    {
        $string_value = static function ($value) {
            return is_scalar($value) ? (string) $value : '';
        };
        $children = method_exists($product, 'get_children') ? $product->get_children() : array();
        $variations = array();
        foreach (is_array($children) ? $children : array() as $child_id) {
            $child_id = is_scalar($child_id) ? absint($child_id) : 0;
            if (!$child_id || isset($this->variations_being_deleted[$child_id])) {
                continue;
            }
            if (count($variations) >= 250) {
                break;
            }
            $variation = wc_get_product($child_id);
            if (!$variation || !($variation instanceof WC_Product_Variation)) {
                continue;
            }
            $status = get_post_status($child_id);
            if ($status === 'trash') {
                continue;
            }

            $attributes = array();
            foreach ((array) $variation->get_variation_attributes() as $raw_name => $raw_value) {
                $taxonomy = is_scalar($raw_name) ? str_replace('attribute_', '', (string) $raw_name) : '';
                if ($taxonomy === '') {
                    continue;
                }
                $value = is_scalar($raw_value) ? (string) $raw_value : '';
                // #9: option_slug is what WooCommerce stores and accepts for this value (a term slug, or a local
                // attribute's option text); option stays the display name.
                $option_slug = $value;
                if ($value !== '' && taxonomy_exists($taxonomy)) {
                    $term = get_term_by('slug', $value, $taxonomy);
                    if ($term && !is_wp_error($term) && isset($term->name) && is_scalar($term->name)) {
                        $value = (string) $term->name;
                    }
                }
                $label = $string_value(wc_attribute_label($taxonomy));
                $attributes[] = array('name' => self::plain_text_for_ai($label !== '' ? $label : $taxonomy), 'slug' => $taxonomy, 'option' => self::plain_text_for_ai($value), 'option_slug' => $option_slug);
            }

            $image = null;
            $image_id = $variation->get_image_id();
            if ($image_id && $image_id !== $product->get_image_id()) {
                $src = wp_get_attachment_image_url($image_id, 'full');
                if ($src) {
                    $image = array(
                        'id'  => (int) $image_id,
                        'src' => esc_url_raw($src),
                        'alt' => self::plain_text_for_ai(get_post_meta($image_id, '_wp_attachment_image_alt', true)),
                    );
                }
            }

            $quantity = $variation->get_stock_quantity();
            $variations[] = array(
                'id'             => (int) $child_id,
                'sku'            => $string_value($variation->get_sku()),
                'status'         => $string_value($status),
                'price'          => $string_value($variation->get_price()),
                'regular_price'  => $string_value($variation->get_regular_price()),
                'sale_price'     => $string_value($variation->get_sale_price()),
                'on_sale'        => (bool) $variation->is_on_sale(),
                'stock_status'   => $string_value($variation->get_stock_status()),
                'manage_stock'   => (bool) $variation->managing_stock(),
                'stock_quantity' => $variation->managing_stock() && is_numeric($quantity) ? (int) $quantity : null,
                'purchasable'    => method_exists($variation, 'is_purchasable') ? (bool) $variation->is_purchasable() : true,
                'menu_order'     => method_exists($variation, 'get_menu_order') ? (int) $variation->get_menu_order() : 0,
                'image'          => $image,
                'attributes'     => $attributes,
            );
        }
        return $variations;
    }

    /**
     * #10: the published children of a grouped product (id and name, at most 50) for the MetisBot catalog. The children
     * are synced as products of their own; a draft, private or trashed child is left out.
     */
    private function map_grouped_children_for_ai($product)
    {
        $children = method_exists($product, 'get_children') ? $product->get_children() : array();
        $result = array();
        foreach (is_array($children) ? $children : array() as $child_id) {
            $child_id = is_scalar($child_id) ? absint($child_id) : 0;
            if (!$child_id || get_post_status($child_id) !== 'publish') {
                continue;
            }
            $child = wc_get_product($child_id);
            if (!$child || !is_object($child) || !method_exists($child, 'get_name')) {
                continue;
            }
            $name = $child->get_name();
            $result[] = array('id' => (int) $child_id, 'name' => self::plain_text_for_ai($name));
            if (count($result) >= 50) {
                break;
            }
        }
        return $result;
    }

    private function is_woocommerce_active()
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    /**
     * Public post types whose posts are visitor content. Page-builder template and
     * library types (Elementor's «Default Kit», reusable blocks, Divi/Beaver/Oxygen
     * layouts...) are public in WordPress but are not pages anyone reads, so they are
     * never knowledge (metisbot-ai#11). Site owners can adjust the list with the
     * `metisbot_ai_syncable_post_types` filter; Woo product types are always excluded.
     */
    private function get_syncable_wordpress_post_types()
    {
        $types = get_post_types(array('public' => true), 'names');
        $excluded = array_merge(array('attachment', 'product', 'product_variation'), self::non_content_post_types());
        $syncable = array_values(array_diff(array_keys(is_array($types) ? $types : array()), $excluded));
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('metisbot_ai_syncable_post_types', $syncable);
            if (is_array($filtered)) {
                $clean = array();
                foreach ($filtered as $type) {
                    if (is_scalar($type)) {
                        $type = sanitize_key((string) $type);
                        if ($type !== '' && !in_array($type, array('attachment', 'product', 'product_variation'), true)) {
                            $clean[] = $type;
                        }
                    }
                }
                $syncable = array_values(array_unique($clean));
            }
        }
        return $syncable;
    }

    /**
     * Template, library and layout post types of WordPress core and common page
     * builders. They hold building blocks, global styles or theme parts, not text a
     * visitor reads on its own page.
     */
    public static function non_content_post_types()
    {
        return array(
            // WordPress core
            'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face',
            // Elementor (library: kits, saved templates, popups, theme parts)
            'elementor_library', 'elementor_snippet', 'elementor_font', 'elementor_icons',
            // Divi, Beaver Builder, Oxygen, Brizy, Bricks, Kadence, GeneratePress, Astra, JetEngine/JetThemeCore, ElementsKit
            'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_theme_builder',
            'fl-builder-template', 'fl-theme-layout', 'ct_template', 'brizy_template', 'bricks_template',
            'kadence_element', 'kadence_form', 'gp_elements', 'astra-advanced-hook', 'jet-theme-core', 'jet-engine',
            'elementskit_template', 'elementskit_content',
            // Forms and popups that some plugins register as public
            'wpcf7_contact_form', 'popup', 'popup_theme',
        );
    }

    /**
     * WooCommerce system pages (shop, cart, checkout, my account) carry only a
     * shortcode or block that renders the store; their own text is empty, so they are
     * never knowledge (metisbot-ai#11).
     */
    private function is_woocommerce_system_page($post_id)
    {
        $post_id = absint($post_id);
        if ($post_id < 1 || !function_exists('wc_get_page_id')) {
            return false;
        }
        // 2.6.0: WooCommerce knows one page of each kind; its translations are the same system page.
        $ids = MetisBot_AI_Languages::post_translation_ids($post_id);
        foreach (array('shop', 'cart', 'checkout', 'myaccount') as $page) {
            $page_id = wc_get_page_id($page);
            if (is_scalar($page_id) && (int) $page_id > 0 && in_array((int) $page_id, $ids, true)) {
                return true;
            }
        }
        return false;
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
        $taxonomy = is_scalar($taxonomy) ? sanitize_key((string) $taxonomy) : '';
        $term = $term instanceof WP_Term ? $term : get_term(is_scalar($term) ? absint($term) : 0, $taxonomy);
        if (!$term instanceof WP_Term || is_wp_error($term) || $taxonomy === '') {
            return null;
        }

        $name = isset($term->name) && is_scalar($term->name) ? self::plain_text_for_ai((string) $term->name) : '';
        $slug = isset($term->slug) && is_scalar($term->slug) ? sanitize_title((string) $term->slug) : '';
        $description = isset($term->description) && is_scalar($term->description) ? wp_kses_post(self::clean_content_for_ai((string) $term->description)) : '';
        $term_id = isset($term->term_id) && is_scalar($term->term_id) ? absint($term->term_id) : 0;
        $parent_id = isset($term->parent) && is_scalar($term->parent) ? absint($term->parent) : 0;
        $count = isset($term->count) && is_scalar($term->count) ? (int) $term->count : 0;
        $url = '';
        if ($term_id > 0 && $slug !== '') {
            $candidate_url = get_term_link($term);
            if (!is_wp_error($candidate_url) && is_scalar($candidate_url)) {
                $url = esc_url_raw((string) $candidate_url);
            }
        }

        $payload = array(
            'id' => $term_id,
            'taxonomy' => $taxonomy,
            'scope' => $this->is_woocommerce_taxonomy($taxonomy) ? 'woocommerce' : 'wordpress',
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'parent_id' => $parent_id,
            'count' => $count,
            'url' => $url,
            'modified_gmt' => gmdate('c'),
        );
        $payload['checksum'] = hash('sha256', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $translation = MetisBot_AI_Languages::payload(MetisBot_AI_Languages::term_translation($term));
        if ($translation !== null) {
            $payload['translation'] = $translation;
        }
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
                if (!is_object($term)
                    || !isset($term->term_id, $term->name, $term->slug, $term->parent)
                    || !is_scalar($term->term_id) || !is_scalar($term->name) || !is_scalar($term->slug) || !is_scalar($term->parent)) {
                    continue;
                }
                $result[$taxonomy][] = array(
                    'id' => absint($term->term_id),
                    'name' => self::plain_text_for_ai((string) $term->name),
                    'slug' => sanitize_title((string) $term->slug),
                    'parent_id' => absint($term->parent),
                );
            }
            if (empty($result[$taxonomy])) {
                unset($result[$taxonomy]);
            }
        }
        return $result;
    }

    private function is_syncable_wordpress_post($post)
    {
        if (!$post instanceof WP_Post
            || !isset($post->ID, $post->post_type)
            || !is_scalar($post->ID) || absint($post->ID) < 1
            || !is_scalar($post->post_type)) {
            return false;
        }
        $post_id = absint($post->ID);
        $post_type = (string) $post->post_type;
        return in_array($post_type, $this->get_syncable_wordpress_post_types(), true) && !wp_is_post_revision($post_id) && !wp_is_post_autosave($post_id);
    }

    /**
     * Password-protected posts are private to readers who know the password, so the
     * public assistant must never learn them.
     */
    private function is_password_protected_post($post)
    {
        return $post instanceof WP_Post && isset($post->post_password) && is_scalar($post->post_password) && (string) $post->post_password !== '';
    }

    /**
     * A published post with nothing to learn (metisbot-ai#11): a WooCommerce system page,
     * a post in a language that is not learned (2.6.0), or a post whose cleaned content and
     * excerpt have no visible text (only a shortcode, a block, an embed or styles). Such a post is not sent as knowledge, and
     * an earlier copy is removed.
     */
    private function is_content_free_post($post)
    {
        if (!$post instanceof WP_Post || !isset($post->ID) || !is_scalar($post->ID)) {
            return false;
        }
        // 2.6.0: a language the site switched off (its posts stay published, but visitors cannot open them), or one the
        // owner did not choose for posts and pages.
        if ($this->is_woocommerce_system_page($post->ID) || MetisBot_AI_Languages::is_in_inactive_language($post->ID)
            || MetisBot_AI_Languages::is_in_unlearned_language($post->ID)) {
            return true;
        }
        $content_raw = isset($post->post_content) && is_scalar($post->post_content) ? (string) $post->post_content : '';
        $excerpt_raw = isset($post->post_excerpt) && is_scalar($post->post_excerpt) ? (string) $post->post_excerpt : '';
        $content = self::clean_content_for_ai($content_raw, $this->elementor_text_for_post($post));
        return self::plain_text($content) === '' && self::plain_text(self::strip_non_text_markup($excerpt_raw)) === '';
    }

    /**
     * Queues the removal of a published post that has nothing to learn, so a copy
     * learned by an earlier plugin version (or before its text was removed) leaves the
     * knowledge. Returns false only when the queue write failed.
     */
    private function queue_removal_of_content_free_post($post, $source)
    {
        if (!$this->is_syncable_wordpress_post($post) || !$this->is_content_free_post($post) || !class_exists('MetisBot_AI_Webhook_Store')) {
            return true;
        }
        $payload = $this->map_wordpress_content_for_ai($post, true);
        if (!$payload) {
            return true;
        }
        if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, $source, $payload)) {
            $this->log('error', 'Removal of a WordPress post without knowledge text could not be durably queued.', array('post_id' => absint($post->ID)), false);
            return false;
        }
        return true;
    }

    /**
     * A full synchronization removes published posts of template/library types
     * (non_content_post_types) that an earlier plugin version sent as knowledge,
     * for example Elementor's «Default Kit» (metisbot-ai#11). Bounded to 200 posts; a
     * removal for a post MetisBot never learned is a no-op there. Returns false only
     * when a queue write failed.
     */
    private function queue_removal_of_template_posts()
    {
        if (!class_exists('MetisBot_AI_Webhook_Store') || !function_exists('post_type_exists')) {
            return true;
        }
        $types = array();
        foreach (self::non_content_post_types() as $type) {
            if (post_type_exists($type) && !in_array($type, $this->get_syncable_wordpress_post_types(), true)) {
                $types[] = $type;
            }
        }
        if (empty($types)) {
            return true;
        }
        $query = $this->query_in_all_languages(array(
            'post_type' => $types,
            'post_status' => array('publish'),
            'posts_per_page' => 200,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));
        foreach ((array) $query->posts as $post_id) {
            $post = get_post(absint($post_id));
            if (!$post instanceof WP_Post || !isset($post->post_type) || !in_array((string) $post->post_type, $types, true)) {
                continue;
            }
            $payload = $this->map_wordpress_content_for_ai($post, true, true);
            if ($payload && !MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'initial-sync-template-cleanup', $payload)) {
                $this->log('error', 'Removal of a template post from the knowledge could not be durably queued.', array('post_id' => absint($post->ID)), false);
                return false;
            }
        }
        return true;
    }

    private function map_wordpress_content_for_ai($post, $for_delete = false, $template_removal = false)
    {
        $post = $post instanceof WP_Post ? $post : get_post(absint($post));
        $removable_template = $for_delete && $template_removal && $post instanceof WP_Post && isset($post->ID, $post->post_type)
            && is_scalar($post->post_type) && in_array((string) $post->post_type, self::non_content_post_types(), true);
        if (!$removable_template && !$this->is_syncable_wordpress_post($post)) {
            return null;
        }
        if ($this->is_password_protected_post($post) && !$for_delete) {
            return null;
        }
        if (!$for_delete && $this->is_content_free_post($post)) {
            return null;
        }

        $url = get_permalink($post);
        if (!$url) {
            return null;
        }

        $content_raw = isset($post->post_content) && is_scalar($post->post_content) ? (string) $post->post_content : '';
        $excerpt_raw = isset($post->post_excerpt) && is_scalar($post->post_excerpt) ? (string) $post->post_excerpt : '';
        $content = $for_delete ? '' : wp_kses_post(self::clean_content_for_ai($content_raw, $this->elementor_text_for_post($post)));
        $excerpt = $for_delete ? '' : wp_strip_all_tags($excerpt_raw, true);
        $max_chars = 250000;
        if (function_exists('mb_substr')) {
            $content = mb_substr($content, 0, $max_chars);
            $excerpt = mb_substr($excerpt, 0, 20000);
        } else {
            $content = substr($content, 0, $max_chars);
            $excerpt = substr($excerpt, 0, 20000);
        }

        $modified_raw = isset($post->post_modified_gmt) && is_scalar($post->post_modified_gmt) ? trim((string) $post->post_modified_gmt) : '';
        $modified_time = $modified_raw !== '' && $modified_raw !== '0000-00-00 00:00:00' ? get_post_modified_time('c', true, $post) : false;
        $modified_gmt = is_string($modified_time) && $modified_time !== '' ? $modified_time : gmdate('c');
        $title_raw = get_the_title($post);
        $payload = array(
            'id' => absint($post->ID),
            'post_type' => sanitize_key((string) $post->post_type),
            'status' => isset($post->post_status) && is_scalar($post->post_status) ? sanitize_key((string) $post->post_status) : '',
            // Plain text (metisbot-ai#19): get_the_title() returns HTML-ready text (&#8217; for ').
            'title' => self::plain_text_for_ai($title_raw),
            'excerpt' => $excerpt,
            'content' => $content,
            // Always a JSON object: an empty PHP array would encode as [] and the platform
            // expects a map of taxonomy => terms.
            'taxonomies' => (object) $this->get_post_taxonomy_payload($post->ID),
            'url' => esc_url_raw($url),
            'modified_gmt' => $modified_gmt,
        );
        $payload['checksum'] = hash('sha256', wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // 2.6.0: outside the checksum, which stands for the text: a page that only gains a language is not learned again.
        $translation = $for_delete ? null : MetisBot_AI_Languages::payload(MetisBot_AI_Languages::post_translation($post->ID));
        if ($translation !== null) {
            $payload['translation'] = $translation;
        }
        return $payload;
    }

    /**
     * Content as the assistant should learn it: block-editor comments and shortcode tags
     * are removed (the text inside enclosing shortcodes is kept, which covers Divi and
     * WPBakery), and Elementor text is used when the page was built with Elementor.
     */
    public static function clean_content_for_ai($content, $builder_text = '')
    {
        $content = self::strip_non_text_markup(is_scalar($content) ? (string) $content : '');
        $builder_text = is_scalar($builder_text) ? trim((string) $builder_text) : '';
        $content = preg_replace('/\[\/?[A-Za-z][A-Za-z0-9_\-]*(?:\s[^\[\]]*)?\/?\]/u', ' ', $content);
        $content = is_string($content) ? trim($content) : '';
        if ($builder_text === '') {
            return $content;
        }
        $plain = self::plain_text($content);
        $builder_plain = self::plain_text($builder_text);
        // Elementor also writes a rendered copy to post_content. That copy repeats
        // titles (tabs render their title for desktop and again for mobile), so the
        // structured builder text is used unless it is clearly missing widgets
        // (metisbot-ai#11): under 60% of the rendered copy's text.
        return self::text_length($builder_plain) * 10 >= self::text_length($plain) * 6 ? $builder_text : $content;
    }

    /**
     * One title or name (post title, term name, product name, attribute label or option, image text) as
     * plain text for MetisBot. <script>, <style>, <noscript>, <template>, <svg> and <iframe> go with their
     * inner text, as in post content (metisbot-ai#11, #17). Other tags are stripped, and HTML entities are
     * decoded: get_the_title() turns ' into &#8217; and WordPress stores "&" in term names as &amp;
     * (metisbot-ai#19). Whitespace becomes single spaces.
     */
    public static function plain_text_for_ai($value)
    {
        $text = is_scalar($value) ? (string) $value : '';
        if ($text === '') {
            return '';
        }
        if (function_exists('wp_check_invalid_utf8')) {
            $text = (string) wp_check_invalid_utf8($text);
        }
        $text = self::plain_text(self::strip_non_text_markup($text));
        // An encoded tag (&lt;b&gt;) is text after decoding; it must not reach MetisBot as markup either.
        if (strpos($text, '<') !== false) {
            $text = self::plain_text(self::strip_non_text_markup($text));
        }
        return $text;
    }

    /**
     * Removes markup whose inner text is not visible text: <style>, <script>,
     * <noscript>, <template>, <svg> and <iframe> with their content, every HTML comment
     * (block-editor comments included) and [embed] / [video] / [audio] shortcodes
     * with the media URL inside them (metisbot-ai#11). Tag stripping later keeps inner
     * text, so these must go first.
     */
    public static function strip_non_text_markup($content)
    {
        $content = is_scalar($content) ? (string) $content : '';
        if ($content === '') {
            return '';
        }
        $patterns = array(
            '/<(style|script|noscript|template|svg|iframe)\b[^>]*>.*?<\/\1\s*>/is',
            '/<(style|script|noscript|template|svg|iframe)\b[^>]*\/?>/i',
            '/<!--.*?-->/s',
            '/\[(embed|video|audio|playlist)\b[^\]]*\].*?\[\/\1\]/is',
        );
        foreach ($patterns as $pattern) {
            $next = preg_replace($pattern, ' ', $content);
            if (is_string($next)) {
                $content = $next;
            }
        }
        return $content;
    }

    /** Visible text of an HTML fragment on one line (entities decoded, non-breaking spaces as spaces). */
    private static function plain_text($html)
    {
        $text = html_entity_decode(wp_strip_all_tags(is_scalar($html) ? (string) $html : '', true), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text);
        return trim(is_string($text) ? $text : '');
    }

    private static function text_length($text)
    {
        return function_exists('mb_strlen') ? mb_strlen((string) $text, 'UTF-8') : strlen((string) $text);
    }

    /**
     * Visible text of an Elementor page, as simple HTML paragraphs, or an empty string.
     */
    private function elementor_text_for_post($post)
    {
        if (!$post instanceof WP_Post || get_post_meta($post->ID, '_elementor_edit_mode', true) !== 'builder') {
            return '';
        }
        return self::elementor_text_from_data(get_post_meta($post->ID, '_elementor_data', true));
    }

    /**
     * Extracts visible text from Elementor's JSON element tree (headings, text editors,
     * buttons, lists, tabs, accordions, testimonials...). Bounded in depth and size.
     */
    public static function elementor_text_from_data($raw)
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return '';
        }
        $parts = array();
        $budget = 250000;
        $walk = function ($node, $depth) use (&$walk, &$parts, &$budget) {
            if ($depth > 40 || $budget <= 0 || !is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if ($budget <= 0) {
                    return;
                }
                if (is_array($value)) {
                    $walk($value, $depth + 1);
                    continue;
                }
                // Keys starting with "_" are Elementor's editor labels ("_title":
                // "Accordion item"), never visible text.
                if (!is_string($value) || !is_string($key) || $value === '' || $key[0] === '_') {
                    continue;
                }
                if (!preg_match('/(^|_)(title|editor|text|description|content|heading|caption|question|answer|label|subtitle|prefix|suffix)$/', $key)) {
                    continue;
                }
                if (preg_match('/^(https?:|#|\{|var\(|[0-9.]+(px|em|rem|%)?$)/i', trim($value))) {
                    continue;
                }
                $text = trim(wp_strip_all_tags(self::strip_non_text_markup($value), false));
                if ($text === '') {
                    continue;
                }
                $budget -= strlen($text);
                $parts[] = '<p>' . esc_html($text) . '</p>';
            }
        };
        $walk($raw, 0);
        return implode("\n", $parts);
    }

    public function handle_wordpress_content_transition($new_status, $old_status, $post)
    {
        if (!$this->effective_wordpress_content_enabled() || !$this->is_syncable_wordpress_post($post)) {
            return;
        }

        if ($new_status === 'publish' && $this->is_password_protected_post($post)) {
            // A post that became password-protected is removed from the knowledge base.
            $payload = $this->map_wordpress_content_for_ai($post, true);
            if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'wordpress-password-protected', $payload)) {
                    $this->log('error', 'Removal of a password-protected post could not be durably queued.', array('post_id' => absint($post->ID)), false);
                }
            }
        } elseif ($new_status === 'publish') {
            $event = $old_status === 'publish' ? 'wordpress.content.updated' : 'wordpress.content.created';
            $payload = $this->map_wordpress_content_for_ai($post);
            $queued = null;
            if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                if (MetisBot_AI_Webhook_Store::enqueue_content_event($event, $post->ID, 'wordpress-transition', $payload)) {
                    $queued = $payload;
                } else {
                    $this->log('error', 'WordPress content transition could not be durably queued.', array('event' => $event, 'post_id' => absint($post->ID)), false);
                }
            } elseif (!$payload && $old_status === 'publish') {
                // An edit removed every visible text (or the page became a Woo system page): the earlier copy goes.
                $this->queue_removal_of_content_free_post($post, 'wordpress-content-free');
            }
            $this->defer_wordpress_content_rebuild($post->ID, $event, $queued);
        } elseif ($old_status === 'publish') {
            $payload = $this->map_wordpress_content_for_ai($post, true);
            if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'wordpress-transition-delete', $payload)) {
                    $this->log('error', 'WordPress content transition delete could not be durably queued.', array('post_id' => absint($post->ID)), false);
                }
            }
        }
    }

    /**
     * metisbot-ai#20: remembers a post published in this request so it is built again once the request has saved
     * its meta. The first event of the request is kept (created stays created).
     */
    private function defer_wordpress_content_rebuild($post_id, $event, $queued_payload)
    {
        $post_id = is_scalar($post_id) ? absint($post_id) : 0;
        if (!$post_id) {
            return;
        }
        if (empty($this->deferred_content_rebuilds)) {
            add_action('shutdown', array($this, 'flush_deferred_wordpress_content'), 1);
        }
        $first_event = isset($this->deferred_content_rebuilds[$post_id]) ? $this->deferred_content_rebuilds[$post_id]['event'] : $event;
        $this->deferred_content_rebuilds[$post_id] = array(
            'event' => $first_event,
            'fingerprint' => self::content_payload_fingerprint($queued_payload),
        );
    }

    /**
     * metisbot-ai#20, on shutdown: each post published in this request is built again from its saved state. It is
     * queued again only when its text differs from what was queued at the status change (REST, importers and
     * WP-CLI write builder meta after it). The queue keeps one item per post, so a pending item is replaced, not
     * sent twice.
     */
    public function flush_deferred_wordpress_content()
    {
        $pending = $this->deferred_content_rebuilds;
        $this->deferred_content_rebuilds = array();
        if (empty($pending) || !class_exists('MetisBot_AI_Webhook_Store') || !$this->effective_wordpress_content_enabled()) {
            return;
        }
        foreach ($pending as $post_id => $entry) {
            $post = get_post(absint($post_id));
            if (!$this->is_syncable_wordpress_post($post) || (string) $post->post_status !== 'publish' || $this->is_password_protected_post($post)) {
                continue;
            }
            $payload = $this->map_wordpress_content_for_ai($post);
            if (!$payload || self::content_payload_fingerprint($payload) === $entry['fingerprint']) {
                continue;
            }
            if (!MetisBot_AI_Webhook_Store::enqueue_content_event($entry['event'], $post->ID, 'wordpress-after-save', $payload)) {
                $this->log('error', 'WordPress content saved after publishing could not be durably queued.', array('event' => $entry['event'], 'post_id' => absint($post->ID)), false);
            }
        }
    }

    /** What a content payload says, without its time stamp and checksum; '' when nothing was queued. */
    private static function content_payload_fingerprint($payload)
    {
        if (!is_array($payload)) {
            return '';
        }
        unset($payload['modified_gmt'], $payload['checksum']);
        return hash('sha256', (string) wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function send_wordpress_content_deleted($post_id)
    {
        if (!is_scalar($post_id) || !$this->effective_wordpress_content_enabled()) {
            return;
        }
        $post = get_post(absint($post_id));
        if (!$this->is_syncable_wordpress_post($post) || $post->post_status !== 'publish') {
            return;
        }
        $payload = $this->map_wordpress_content_for_ai($post, true);
        if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
            if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.deleted', $post->ID, 'wordpress-delete', $payload)) {
                $this->log('error', 'WordPress content delete could not be durably queued.', array('post_id' => absint($post->ID)), false);
                return false;
            }
            return true;
        }
        return false;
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
            $safe_object_ids = array();
            foreach (array_slice($object_ids, 0, 500) as $object_id) {
                if (is_scalar($object_id) && absint($object_id) > 0) {
                    $safe_object_ids[] = absint($object_id);
                }
            }
            if (!empty($safe_object_ids) && !$this->enqueue_taxonomy_affected_objects($taxonomy, $safe_object_ids, 'taxonomy-delete-fanout')) {
                $this->log('error', 'Taxonomy delete affected-object fanout could not be fully queued.', array('taxonomy' => sanitize_key((string) $taxonomy), 'term_id' => absint($term_id)), false);
            }
        }
    }

    public function handle_taxonomy_meta_changed($meta_id, $term_id, $meta_key, $meta_value)
    {
        if (!is_scalar($term_id)) {
            return;
        }
        // Bug hunt 2 (BH2-P8): WooCommerce rewrites product_count_<taxonomy> on the term and all its ancestors whenever a
        // product is published, unpublished, trashed or re-categorised (_wc_term_recount), and 'order' / 'order_<attribute>'
        // when terms are sorted. None of them is in any payload, yet each one sent the term and re-sent every product in
        // it (a 5,000-product category: 5,000 webhooks for one new product).
        $meta_key = is_scalar($meta_key) ? (string) $meta_key : '';
        if (strpos($meta_key, 'product_count_') === 0 || $meta_key === 'order' || strpos($meta_key, 'order_') === 0) {
            return;
        }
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
        if (!is_scalar($term_id) || !is_scalar($taxonomy)) {
            return;
        }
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
                'name' => $deleted_term instanceof WP_Term ? self::plain_text_for_ai($deleted_term->name) : '',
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
        if (!MetisBot_AI_Webhook_Store::enqueue_taxonomy_event($event, $taxonomy, $term_id, 'taxonomy-hook', $payload)) {
            $this->log('error', 'Taxonomy event could not be durably queued.', array('event' => $event, 'taxonomy' => $taxonomy, 'term_id' => $term_id), false);
        }

        if ($operation !== 'deleted') {
            if (!$this->persist_taxonomy_fanout_item($taxonomy, $term_id, 1)) {
                $this->log('error', 'Taxonomy fanout checkpoint could not be persisted; fanout was not scheduled.', array('taxonomy' => $taxonomy, 'term_id' => $term_id), false);
                return;
            }
            if (!$this->schedule_wp_single_event_verified(self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, 1), 5)) {
                $this->log('error', 'Taxonomy fanout scheduling failed; durable checkpoint will be recovered on init.', array('taxonomy' => $taxonomy, 'term_id' => $term_id), false);
            }
        } else {
            if (!$this->remove_taxonomy_fanout_item($taxonomy, $term_id)) {
                $this->log('error', 'Deleted taxonomy fanout checkpoint could not be removed; recovery cleanup remains pending.', array('taxonomy' => $taxonomy, 'term_id' => $term_id), false);
            }
        }
    }

    public function run_taxonomy_fanout_slice($taxonomy, $term_id, $page = 1)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        $term_id = absint($term_id);
        $page = max(1, absint($page));
        if (!$term_id || $taxonomy === '') {
            return;
        }
        if (!taxonomy_exists($taxonomy)) {
            $this->remove_taxonomy_fanout_item($taxonomy, $term_id);
            return;
        }

        if (!$this->persist_taxonomy_fanout_item($taxonomy, $term_id, $page)) {
            $this->log('error', 'Taxonomy fanout slice could not establish a durable checkpoint.', array('taxonomy' => $taxonomy, 'term_id' => $term_id, 'page' => $page), false);
            return;
        }

        $post_types = $this->is_woocommerce_taxonomy($taxonomy)
            ? array('product', 'product_variation')
            : $this->get_syncable_wordpress_post_types();

        try {
            $query = $this->query_in_all_languages(array(
                'post_type' => $post_types,
                'post_status' => array('publish'),
                'posts_per_page' => 50,
                'paged' => $page,
                'fields' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => false,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Taxonomy fan-out needs the posts of one term, in bounded pages of 50.
                'tax_query' => array(array(
                    'taxonomy' => $taxonomy,
                    'field' => 'term_id',
                    'terms' => array($term_id),
                    'include_children' => false,
                )),
            ));
        } catch (Throwable $e) {
            $this->log('error', 'Taxonomy fanout query failed; durable checkpoint remains pending.', array('taxonomy' => $taxonomy, 'term_id' => $term_id, 'page' => $page, 'error' => $e->getMessage()), false);
            $this->schedule_wp_single_event_verified(self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, $page), 30);
            return;
        }

        if (!$this->enqueue_taxonomy_affected_objects($taxonomy, $query->posts, 'taxonomy-update-fanout')) {
            $this->log('error', 'Taxonomy fanout enqueue failed; the current durable page will be replayed.', array('taxonomy' => $taxonomy, 'term_id' => $term_id, 'page' => $page), false);
            $this->schedule_wp_single_event_verified(self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, $page), 30);
            return;
        }
        if ($page < (int) $query->max_num_pages) {
            $next_page = $page + 1;
            if (!$this->persist_taxonomy_fanout_item($taxonomy, $term_id, $next_page)) {
                $this->log('error', 'Taxonomy fanout next-page checkpoint could not be persisted.', array('taxonomy' => $taxonomy, 'term_id' => $term_id, 'page' => $next_page), false);
                return;
            }
            if (!$this->schedule_wp_single_event_verified(self::TAXONOMY_FANOUT_HOOK, array($taxonomy, $term_id, $next_page), 5)) {
                $this->log('error', 'Taxonomy fanout continuation scheduling failed; durable checkpoint will be recovered on init.', array('taxonomy' => $taxonomy, 'term_id' => $term_id, 'page' => $next_page), false);
            }
        } else {
            if (!$this->remove_taxonomy_fanout_item($taxonomy, $term_id)) {
                $this->log('error', 'Taxonomy fanout completion checkpoint cleanup failed; the final page may be replayed safely.', array('taxonomy' => $taxonomy, 'term_id' => $term_id), false);
            }
        }
    }

    private function enqueue_taxonomy_affected_objects($taxonomy, $object_ids, $source)
    {
        $all_enqueued = true;
        foreach (array_unique(array_map('absint', is_array($object_ids) ? $object_ids : array())) as $object_id) {
            if (!$object_id) {
                continue;
            }
            if ($this->is_woocommerce_taxonomy($taxonomy)) {
                if (get_post_type($object_id) === 'product_variation') {
                    if ($this->is_webhook_subscription_enabled('variation_changed') && !$this->schedule_variation_updated_webhook($object_id)) {
                        $all_enqueued = false;
                    }
                } elseif (get_post_type($object_id) === 'product') {
                    if (!$this->enqueue_dedicated_product_event('product.taxonomy_changed', $object_id, $source)) {
                        $all_enqueued = false;
                    }
                }
                continue;
            }

            $post = get_post($object_id);
            if ($this->effective_wordpress_content_enabled() && $this->is_syncable_wordpress_post($post) && $post->post_status === 'publish') {
                $payload = $this->map_wordpress_content_for_ai($post);
                if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                    if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $object_id, $source, $payload)) {
                        $all_enqueued = false;
                    }
                }
            }
        }
        return $all_enqueued;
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

    /** A query over the posts of every language: WPML and Polylang otherwise narrow it to the request's language. */
    private function query_in_all_languages($args)
    {
        $args = MetisBot_AI_Languages::all_languages_args($args);
        return MetisBot_AI_Languages::across_languages(static function () use ($args) {
            return new WP_Query($args);
        });
    }

    /**
     * 2.6.0, on every health report run (cron, about every five minutes, no logged-in user): when WPML or Polylang was
     * switched on or off, the site's languages changed, or other languages were chosen for posts and pages (normally the
     * save has started that already), the whole site is sent again. Items then carry the new language, lose the old one,
     * or leave MetisBot when their language is switched off or no longer chosen.
     */
    public function sync_when_languages_changed()
    {
        $current = MetisBot_AI_Languages::signature();
        $known = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY, '');
        if ($current === (is_string($known) ? $known : '')) {
            return false;
        }
        $options = $this->get_options();
        if (!$this->effective_wordpress_content_enabled($options)
            && !$this->effective_wordpress_taxonomy_enabled($options)
            && !$this->effective_woocommerce_enabled($options)) {
            return false;
        }
        if (!$this->start_initial_sync('product.updated')) {
            return false;
        }
        $this->log('info', 'The languages of the site changed; a resumable synchronization was scheduled.', array('languages' => $current));
        return true;
    }

    /**
     * Before a post, its language or its translation group changes: how it and its translations are known to MetisBot
     * now. flush_language_rebuilds() compares at the end of the request and sends only what became different.
     */
    public function remember_post_translation($post_id)
    {
        if (MetisBot_AI_Languages::provider() === '') {
            return;
        }
        foreach (MetisBot_AI_Languages::post_translation_ids($post_id) as $id) {
            if (!array_key_exists($id, $this->language_changes)) {
                $this->track_language_change($id, MetisBot_AI_Languages::post_translation($id));
            }
        }
    }

    /**
     * Polylang keeps a post's language and its group as terms, and code (an importer, a translation service) may set them
     * without saving the post. These are WordPress's own hooks that run before such a relation is added or removed.
     */
    public function remember_polylang_relation($post_id, $tt_ids, $taxonomy)
    {
        if (in_array($taxonomy, array('language', 'post_translations'), true)) {
            $this->remember_post_translation($post_id);
        }
    }

    /** Before Polylang rewrites or deletes the term that lists a group: everything in that group. */
    public function remember_polylang_group($term_id, $taxonomy)
    {
        $post_ids = $taxonomy === 'post_translations' ? get_objects_in_term(absint($term_id), $taxonomy) : array();
        foreach (is_array($post_ids) ? $post_ids : array() as $post_id) {
            $this->remember_post_translation($post_id);
        }
    }

    /** A post Polylang saved that was not seen before the save (a new one) is sent with its language. */
    public function handle_polylang_post_saved($post_id)
    {
        $post_id = is_scalar($post_id) ? absint($post_id) : 0;
        if ($post_id > 0 && !array_key_exists($post_id, $this->language_changes)) {
            $this->track_language_change($post_id, null);
        }
    }

    /** Polylang stores a term's language after WordPress announced the term, so the term is queued again (latest wins). */
    public function handle_polylang_term_saved($term_id, $taxonomy)
    {
        if (is_scalar($term_id) && is_scalar($taxonomy)) {
            $this->queue_term_with_language(get_term(absint($term_id), sanitize_key((string) $taxonomy)));
        }
    }

    /** WPML changed the language or the translation group of one post, product or term. */
    public function handle_wpml_translation_update($args)
    {
        if (!is_array($args) || !isset($args['element_id'], $args['context']) || !is_scalar($args['element_id'])) {
            return;
        }
        $id = absint($args['element_id']);
        if ($id < 1) {
            return;
        }
        if ($args['context'] === 'post') {
            $this->track_language_change($id, false);
        } elseif ($args['context'] === 'tax') {
            $type = isset($args['element_type']) && is_scalar($args['element_type']) ? (string) $args['element_type'] : '';
            $this->queue_term_with_language(get_term_by('term_taxonomy_id', $id, preg_replace('/^tax_/', '', $type)));
        }
    }

    private function queue_term_with_language($term)
    {
        if (!$term instanceof WP_Term || !class_exists('MetisBot_AI_Webhook_Store')) {
            return;
        }
        $taxonomy = (string) $term->taxonomy;
        $is_woo = $this->is_woocommerce_taxonomy($taxonomy);
        if ($is_woo ? !$this->is_webhook_subscription_enabled('taxonomy_changed') : !in_array($taxonomy, $this->get_syncable_wordpress_taxonomies(), true)) {
            return;
        }
        $payload = $this->map_taxonomy_term_for_ai($term, $taxonomy);
        if ($payload) {
            MetisBot_AI_Webhook_Store::enqueue_taxonomy_event(($is_woo ? 'woocommerce' : 'wordpress') . '.taxonomy.updated', $taxonomy, $term->term_id, 'translation-hook', $payload);
        }
    }

    /** $before is what MetisBot was told about the post: a translation, null (no language), or false (send it anyway). */
    private function track_language_change($post_id, $before)
    {
        if (empty($this->language_changes)) {
            // After flush_deferred_wordpress_content (1): the queue keeps the latest state of each post.
            add_action('shutdown', array($this, 'flush_language_rebuilds'), 2);
        }
        $this->language_changes[$post_id] = $before;
    }

    /** On shutdown: every published post and product whose language or group changed in this request is sent again. */
    public function flush_language_rebuilds()
    {
        $changes = $this->language_changes;
        $this->language_changes = array();
        foreach ($changes as $post_id => $before) {
            if ($before === MetisBot_AI_Languages::post_translation($post_id)) {
                continue;
            }
            $post = get_post($post_id);
            if (!$post instanceof WP_Post) {
                continue;
            }
            if (in_array((string) $post->post_type, array('product', 'product_variation'), true)) {
                $event = $this->get_initial_product_snapshot_event('product.updated');
                if ($event !== '' && $this->is_woocommerce_active() && $this->is_synced_product_status($post->post_status)) {
                    $this->enqueue_dedicated_product_event($event, $post_id, 'translation-hook');
                }
                continue;
            }
            if (!$this->effective_wordpress_content_enabled() || !$this->is_syncable_wordpress_post($post) || $post->post_status !== 'publish' || $this->is_password_protected_post($post)) {
                continue;
            }
            $payload = $this->map_wordpress_content_for_ai($post);
            if (!$payload) {
                $this->queue_removal_of_content_free_post($post, 'translation-hook');
            } elseif (class_exists('MetisBot_AI_Webhook_Store') && !MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $post_id, 'translation-hook', $payload)) {
                $this->log('error', 'WordPress content with a changed language could not be durably queued.', array('post_id' => $post_id), false);
            }
        }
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
            // A slice that is still working on an earlier run sees this and stops (initial_sync_was_restarted).
            'run' => uniqid('', true),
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
            'completion_pending' => false,
        );
        if (!$this->persist_option_verified(self::INITIAL_SYNC_STATE_OPTION, $state, false)) {
            $this->log('error', 'Initial synchronization state could not be persisted; synchronization was not started.', array(), false);
            return false;
        }
        wp_clear_scheduled_hook(self::INITIAL_SYNC_HOOK);
        if (!$this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 5)) {
            $this->log('error', 'Initial synchronization scheduling failed; durable state will be recovered on init.', array(), false);
            return false;
        }
        // Everything is sent with the languages of now, so sync_when_languages_changed() has nothing left to do for them.
        $languages = MetisBot_AI_Languages::signature();
        if (MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY, '') !== $languages) {
            MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::LANGUAGE_SIGNATURE_KEY, $languages);
        }
        return true;
    }

    /**
     * Bug hunt 2 (BH2-P7): true when an initial-sync enqueue returned false without a database failure and the storage
     * schema is there, so the store refused the item (switch off, no delivery settings, payload not buildable). Replaying
     * the page in 30 seconds cannot change that; it re-sent the same page every 30 seconds and never finished.
     */
    private function initial_sync_refusal_is_final($db_failures_before)
    {
        if (!class_exists('MetisBot_AI_Webhook_Store')) {
            return false;
        }
        if (MetisBot_AI_Webhook_Store::database_failure_count() !== $db_failures_before) {
            return false;
        }
        return MetisBot_AI_Webhook_Store::maybe_install() !== false;
    }

    /**
     * 2.6.0: true when the synchronization was started again while this slice worked on the previous run, for example
     * because other languages were chosen. Saving this slice's progress would skip the pages it had already passed.
     */
    private function initial_sync_was_restarted($state)
    {
        $stored = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
        $run = static function ($value) {
            return is_array($value) && isset($value['run']) && is_string($value['run']) ? $value['run'] : '';
        };
        if ($run($stored) === '' || $run($stored) === $run($state)) {
            return false;
        }
        $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 5);
        return true;
    }

    public function run_initial_sync_slice()
    {
        $token = class_exists('MetisBot_AI_Lock') ? MetisBot_AI_Lock::acquire('initial_sync', 90) : false;
        if (!$token) {
            if (class_exists('MetisBot_AI_Lock') && MetisBot_AI_Lock::last_failure_was_db_error()) {
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
                }
                $state = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
                if (is_array($state) && !empty($state)) {
                    $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                }
                $this->log('error', 'Initial synchronization lock database operation failed; the slice was deferred.', array(), false);
            }
            return;
        }

        try {
            $state = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
            if (!is_array($state) || empty($state)) {
                return;
            }
            $options = $this->get_options();
            $batch = 20;

            if (empty($state['content_done']) && $this->effective_wordpress_content_enabled($options)) {
                $query = $this->query_in_all_languages(array(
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
                    if (!$payload && !$this->queue_removal_of_content_free_post(get_post(absint($post_id)), 'initial-sync-content-free')) {
                        $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                        return;
                    }
                    if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                        $db_failures = MetisBot_AI_Webhook_Store::database_failure_count();
                        if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $post_id, 'initial-sync', $payload)) {
                            if ($this->initial_sync_refusal_is_final($db_failures)) {
                                $this->log('warning', 'Initial WordPress content item was not queued (refused, not a database failure); the first synchronization goes on without it.', array('post_id' => absint($post_id)), false);
                                continue;
                            }
                            $this->log('error', 'Initial WordPress content enqueue failed; the current durable page will be replayed.', array('post_id' => absint($post_id), 'page' => absint($state['content_page'])), false);
                            $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                            return;
                        }
                    }
                }
                $state['content_done'] = count($query->posts) < $batch || absint($state['content_page']) >= (int) $query->max_num_pages;
                $state['content_page'] = absint($state['content_page']) + 1;
                if ($state['content_done'] && !$this->queue_removal_of_template_posts()) {
                    if ($this->initial_sync_was_restarted($state)) {
                        return;
                    }
                    $state['content_done'] = false;
                    $state['content_page'] = max(1, absint($state['content_page']) - 1);
                    MetisBot_AI_Storage::set_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, $state);
                    $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                    return;
                }
            } else {
                $state['content_done'] = true;
            }

            if (empty($state['product_done']) && $this->effective_woocommerce_enabled($options) && $this->is_woocommerce_active()) {
                $post_types = array('product');
                // 2.1: variations are sent inside their parent product, never on their own.
                $query = $this->query_in_all_languages(array(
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
                // Bug hunt 2 (BH2-P7): the event chosen when the sync started may have been switched off since; the store
                // then refuses every product and the slice replayed its page every 30 seconds for ever. Use what is on now.
                $current_snapshot_event = $this->get_initial_product_snapshot_event($product_snapshot_event);
                if ($current_snapshot_event !== $product_snapshot_event) {
                    $product_snapshot_event = $current_snapshot_event;
                    $state['product_event'] = $current_snapshot_event;
                }
                foreach ($query->posts as $product_id) {
                    $event_name = get_post_type($product_id) === 'product_variation'
                        ? 'product.variation_changed'
                        : $product_snapshot_event;
                    $db_failures = class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::database_failure_count() : 0;
                    if ($event_name !== '' && !$this->enqueue_dedicated_product_event($event_name, $product_id, 'initial-sync')) {
                        if ($this->initial_sync_refusal_is_final($db_failures)) {
                            $this->log('warning', 'Initial WooCommerce product was not queued (refused, not a database failure); the first synchronization goes on without it.', array('product_id' => absint($product_id), 'event' => $event_name), false);
                            continue;
                        }
                        $this->log('error', 'Initial WooCommerce product enqueue failed; the current durable page will be replayed.', array('product_id' => absint($product_id), 'page' => absint($state['product_page']), 'event' => $event_name), false);
                        $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                        return;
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
                    $terms = MetisBot_AI_Languages::across_languages(static function () use ($taxonomy, $batch, $offset) {
                        return get_terms(MetisBot_AI_Languages::all_languages_args(array('taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => $batch, 'offset' => $offset, 'orderby' => 'term_id', 'order' => 'ASC')));
                    });
                    if (is_wp_error($terms)) {
                        $this->log('error', 'Initial taxonomy sync query failed.', array('taxonomy' => $taxonomy, 'error' => $terms->get_error_message()), false);
                        if ($this->initial_sync_was_restarted($state)) {
                            return;
                        }
                        $state['updated_at_gmt'] = gmdate('c');
                        $this->persist_option_verified(self::INITIAL_SYNC_STATE_OPTION, $state, false);
                        $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                        return;
                    }
                    foreach ((array) $terms as $term) {
                        $payload = $this->map_taxonomy_term_for_ai($term, $taxonomy);
                        if ($payload && class_exists('MetisBot_AI_Webhook_Store')) {
                            $prefix = $this->is_woocommerce_taxonomy($taxonomy) ? 'woocommerce' : 'wordpress';
                            $db_failures = MetisBot_AI_Webhook_Store::database_failure_count();
                            if (!MetisBot_AI_Webhook_Store::enqueue_taxonomy_event($prefix . '.taxonomy.updated', $taxonomy, $term->term_id, 'initial-sync', $payload)) {
                                if ($this->initial_sync_refusal_is_final($db_failures)) {
                                    // BH2-P7: taxonomy sync (or the taxonomy event) switched off during the sync.
                                    $this->log('warning', 'Initial taxonomy term was not queued (refused, not a database failure); the first synchronization goes on without it.', array('taxonomy' => $taxonomy, 'term_id' => absint($term->term_id)), false);
                                    continue;
                                }
                                $this->log('error', 'Initial taxonomy enqueue failed; the current durable offset will be replayed.', array('taxonomy' => $taxonomy, 'term_id' => absint($term->term_id), 'offset' => $offset), false);
                                $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                                return;
                            }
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

            if ($this->initial_sync_was_restarted($state)) {
                return;
            }
            $state['updated_at_gmt'] = gmdate('c');
            $unfinished = empty($state['content_done']) || empty($state['product_done']) || empty($state['taxonomy_done']);
            $state['completion_pending'] = !$unfinished;
            if (!$this->persist_option_verified(self::INITIAL_SYNC_STATE_OPTION, $state, false)) {
                $this->log('error', 'Initial synchronization checkpoint persistence failed; progress will be retried from the last durable checkpoint.', array(), false);
                return;
            }

            if ($unfinished) {
                if (!$this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 5)) {
                    $this->log('error', 'Initial synchronization continuation scheduling failed; durable state will be recovered on init.', array(), false);
                }
            } else {
                // Bug hunt 2 (BH2-P11): read the options again. $options was read when the slice started; a pairing or a
                // policy update from a health report saved meanwhile would be overwritten with the old token and policy.
                $options = $this->get_options();
                $options['last_initial_sync_gmt'] = gmdate('c');
                if ($this->persist_option_verified(self::OPTION_NAME, $options, false)) {
                    $state['completion_pending'] = false;
                    $state['updated_at_gmt'] = gmdate('c');
                    $this->persist_option_verified(self::INITIAL_SYNC_STATE_OPTION, $state, false);
                } else {
                    $this->log('error', 'Initial synchronization completed but completion metadata could not be persisted; completion will be retried.', array(), false);
                    $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                }
            }
        } catch (Throwable $e) {
            $this->log('error', 'Initial synchronization slice failed and will be retried.', array('error' => $e->getMessage()), false);
            $failed_state = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
            if (is_array($failed_state) && !empty($failed_state)) {
                $failed_state['updated_at_gmt'] = gmdate('c');
                $this->persist_option_verified(self::INITIAL_SYNC_STATE_OPTION, $failed_state, false);
                $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
            }
        } finally {
            if (class_exists('MetisBot_AI_Lock')) {
                $released = MetisBot_AI_Lock::release('initial_sync', $token);
                if (!$released && MetisBot_AI_Lock::last_failure_was_db_error()) {
                    if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                        MetisBot_AI_Runtime_Diagnostics::increment('db_failures');
                    }
                    $state = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
                    $unfinished = is_array($state) && !empty($state)
                        && (empty($state['content_done']) || empty($state['product_done']) || empty($state['taxonomy_done']));
                    if ($unfinished) {
                        $this->schedule_wp_single_event_verified(self::INITIAL_SYNC_HOOK, array(), 30);
                    }
                    $this->log('error', 'Initial synchronization lock release hit a database error; recovery remains lease-based.', array(), false);
                }
            }
        }
    }

    public function schedule_product_created_webhook($product_id)
    {
        if (!is_scalar($product_id) || !$this->is_woocommerce_active()) {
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
        if (!is_scalar($product_id) || !$this->is_woocommerce_active()) {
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
        if (!is_scalar($product_id) || !$this->is_woocommerce_active()) {
            return false;
        }

        $product_id = absint($product_id);
        if (!$product_id || get_post_type($product_id) !== 'product_variation') {
            return false;
        }

        if (!$this->is_webhook_subscription_enabled('variation_changed')) {
            return false;
        }

        return $this->enqueue_dedicated_product_event('product.variation_changed', $product_id, 'woo-variation-hook');
    }

    public function schedule_product_content_webhook($post_id, $post_after, $post_before)
    {
        if (!is_scalar($post_id) || !$this->is_woocommerce_active()) {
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
        if (!is_scalar($object_id) || !is_scalar($meta_key) || !$this->is_woocommerce_active()) {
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
            } elseif ($meta_key === '_crosssell_ids' && $this->is_webhook_subscription_enabled('product_updated')) {
                // 2.2: without WooCommerce Pro (no related_changed event) a cross-sell change still reaches MetisBot as
                // a WooCommerce Basic product update, because complementary products are part of Basic.
                $this->enqueue_dedicated_product_event('product.updated', $object_id, 'wp-meta-crosssell-hook');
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

    /**
     * 2.3.4 (gap 9): stock written by WooCommerce itself (orders, refunds, cancellations) bypasses the meta hooks.
     * Queues the product (a variation's parent) as product.stock_changed. The queue is latest-wins per product and
     * debounced, so a stock edit that also fires the _stock meta hook or woocommerce_update_product still sends once.
     *
     * @param WC_Product|int $product Product or variation whose stock changed.
     */
    public function schedule_product_stock_webhook($product)
    {
        if (!$this->is_woocommerce_active()) {
            return false;
        }
        $product_id = 0;
        if (is_object($product) && method_exists($product, 'get_id')) {
            try {
                $product_id = absint($product->get_id());
            } catch (Throwable $e) {
                $product_id = 0;
            }
        } elseif (is_scalar($product)) {
            $product_id = absint($product);
        }
        if (!$product_id || !in_array(get_post_type($product_id), array('product', 'product_variation'), true)) {
            return false;
        }
        if (!$this->is_webhook_subscription_enabled('stock_changed')) {
            return false;
        }
        return $this->enqueue_dedicated_product_event('product.stock_changed', $product_id, 'woo-set-stock-hook');
    }

    public function schedule_product_terms_webhook($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids)
    {
        if (!is_scalar($object_id) || !is_scalar($taxonomy)) {
            return;
        }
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
            if (!MetisBot_AI_Webhook_Store::enqueue_content_event('wordpress.content.updated', $object_id, 'wp-terms-hook', $payload)) {
                $this->log('error', 'WordPress content taxonomy assignment could not be durably queued.', array('post_id' => $object_id, 'taxonomy' => $taxonomy), false);
            }
        }
    }

    public function send_product_trashed_webhook($post_id)
    {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        $result = $this->send_product_deleted_webhook($post_id);
        if (is_scalar($post_id)) {
            unset($this->products_being_deleted[absint($post_id)]);
        }
        return $result;
    }

    private function enqueue_dedicated_product_event($event_name, $product_id, $source)
    {
        if (!$this->effective_woocommerce_enabled()) {
            return false;
        }
        if (strpos($event_name, 'related') !== false && !$this->capability_enabled('woocommerce_pro')) {
            return false;
        }
        // 2.1 (MetisBot product catalog): a variation is never sent on its own. Its change sends the parent product,
        // which carries every variation, as product.variation_changed.
        if (get_post_type(absint($product_id)) === 'product_variation') {
            $parent_id = absint(wp_get_post_parent_id(absint($product_id)));
            if (!$parent_id && $this->is_woocommerce_active()) {
                $variation = wc_get_product(absint($product_id));
                $parent_id = $variation && method_exists($variation, 'get_parent_id') ? absint($variation->get_parent_id()) : 0;
            }
            if (!$parent_id || get_post_type($parent_id) !== 'product') {
                return false;
            }
            $product_id = $parent_id;
            // 2.3.4 (gap 9): a variation's stock change keeps its own event, so it reaches MetisBot whenever the stock
            // subscription is on, even with variation updates switched off. The payload is still the whole parent.
            if ($event_name !== 'product.stock_changed') {
                $event_name = 'product.variation_changed';
            }
        }
        // Bug hunt 2 (BH2-P4/P5): a product deleted in this request, or already in the trash, was sent as product.deleted;
        // a later snapshot (meta deleted by wp_delete_post, the trash status update with its __trashed slug, a variation
        // removed with its parent) must not replace that delete. Nothing to send, so this is not a failure.
        // Bug hunt 3 (16 Dec 2026): a product in the trash is skipped only while product.deleted is subscribed (that event
        // went, or goes, to MetisBot). With "delete product" off, its snapshot with status trash is sent as before
        // 2.3.4, so MetisBot moves it to the trash instead of keeping it published.
        if (isset($this->products_being_deleted[absint($product_id)])
            || (get_post_status(absint($product_id)) === 'trash' && $this->is_webhook_subscription_enabled('product_deleted'))) {
            $this->log('debug', 'Product webhook skipped because the product is deleted or in the trash.', array('event' => $event_name, 'product_id' => absint($product_id), 'source' => $source));
            return true;
        }
        // 2.6.0: a product in a language the site switched off leaves the catalog, like a product in the trash.
        $inactive_language = MetisBot_AI_Languages::is_in_inactive_language($product_id);
        if ($inactive_language && $this->is_webhook_subscription_enabled('product_deleted') && class_exists('MetisBot_AI_Webhook_Store')) {
            return MetisBot_AI_Webhook_Store::enqueue_deleted_product($product_id, $source);
        }
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            $product_payload = null;
            try {
                $product = $this->is_woocommerce_active() ? wc_get_product(absint($product_id)) : null;
                if ($product) {
                    $product_payload = $this->map_product_for_ai($product);
                    if ($inactive_language && is_array($product_payload)) {
                        $product_payload['status'] = 'trash';
                    }
                }
            } catch (Throwable $e) {
                $this->log('error', 'Dedicated product webhook payload mapping failed.', array('event' => $event_name, 'product_id' => $product_id, 'error' => $e->getMessage()));
            }

            if (!$product_payload) {
                $this->log('error', 'Dedicated product webhook skipped because product payload could not be built.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
                return false;
            }

            if (!MetisBot_AI_Webhook_Store::enqueue_product_event($event_name, $product_id, $source, $product_payload)) {
                $this->log('error', 'Dedicated product webhook queue persistence failed.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source), false);
                return false;
            }
            $this->log('debug', 'Dedicated product webhook queued with pushed product payload.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
            if (!in_array($source, array('initial-sync', 'translation-refresh'), true)
                && in_array($event_name, array('product.price_changed', 'product.stock_changed', 'product.variation_changed'), true)) {
                $this->remember_product_translations($product_id, $event_name);
            }
            return true;
        }

        $options = $this->get_options();
        if ($options['webhook_enabled'] !== '1' || empty($options['webhook_url'])) {
            return false;
        }

        if ($this->schedule_single_action(self::CRON_HOOK, array($event_name, $product_id), 15)) {
            $this->log('debug', 'Product webhook scheduled.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source));
            return true;
        }
        $this->log('error', 'Product webhook scheduling failed.', array('event' => $event_name, 'product_id' => $product_id, 'source' => $source), false);
        return false;
    }

    /**
     * WooCommerce Multilingual and Polylang for WooCommerce keep price and stock equal in every language and may write the
     * other languages without WooCommerce's hooks, so a change of one translation sends the others when the request ends.
     */
    private function remember_product_translations($product_id, $event_name)
    {
        foreach (MetisBot_AI_Languages::post_translation_ids($product_id) as $id) {
            if ($id === absint($product_id)) {
                continue;
            }
            if (empty($this->product_translations_to_refresh)) {
                add_action('shutdown', array($this, 'flush_product_translations'), 3);
            }
            $this->product_translations_to_refresh[$id] = $event_name;
        }
    }

    /** On shutdown: the translations of the changed products, as they are now. */
    public function flush_product_translations()
    {
        $refresh = $this->product_translations_to_refresh;
        $this->product_translations_to_refresh = array();
        foreach ($refresh as $product_id => $event_name) {
            if (get_post_type($product_id) === 'product' && $this->is_synced_product_status(get_post_status($product_id))) {
                $this->enqueue_dedicated_product_event($event_name, $product_id, 'translation-refresh');
            }
        }
    }

    private function is_synced_product_status($status)
    {
        $statuses = $this->get_options()['woo_include_unpublished'] === '1' ? array('publish', 'private', 'draft', 'pending') : array('publish');
        return in_array((string) $status, $statuses, true);
    }

    public function send_scheduled_product_webhook($event_name, $product_id)
    {
        if (!is_scalar($event_name) || !is_scalar($product_id) || !$this->is_woocommerce_active()) {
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
            'site_url'    => MetisBot_AI_Languages::site_home_url(),
            'sent_at_gmt' => gmdate('c'),
            'product'     => $this->map_product_for_ai($product),
        );

        return $this->enqueue_signed_payload('webhook', $payload);
    }

    public function send_product_deleted_webhook($post_id)
    {
        if (!is_scalar($post_id) || !$this->is_woocommerce_active()) {
            return;
        }

        if (!$this->capability_enabled('woocommerce_basic')) {
            return;
        }
        $post_id = absint($post_id);
        if (!$post_id || !in_array(get_post_type($post_id), array('product', 'product_variation'), true)) {
            return;
        }

        if (get_post_type($post_id) === 'product_variation') {
            // 2.1: a deleted variation changes its parent product, which is sent without it.
            // Bug hunt 2 (BH2-P6): it stays left out for the rest of the request. wp_delete_post() deletes the variation's
            // meta afterwards (deleted_post_meta for _price, _stock), and each of those hooks sends the parent again; while
            // the variation row still exists it must not come back into that payload.
            $this->variations_being_deleted[$post_id] = true;
            if (!$this->is_webhook_subscription_enabled('variation_changed')) {
                return;
            }
            return $this->enqueue_dedicated_product_event('product.variation_changed', $post_id, 'woo-variation-delete-hook');
        }

        // BH2-P4: before_delete_post (permanent delete). send_product_trashed_webhook takes the mark off again: a trashed
        // product's status becomes 'trash' (checked by enqueue_dedicated_product_event) and it can still be restored.
        $this->products_being_deleted[$post_id] = true;

        if (!$this->is_webhook_subscription_enabled('product_deleted')) {
            return;
        }

        if (class_exists('MetisBot_AI_Webhook_Store')) {
            if (MetisBot_AI_Webhook_Store::enqueue_deleted_product($post_id, 'woo-delete-hook')) {
                $this->log('debug', 'Dedicated product delete webhook queued.', array('event' => 'product.deleted', 'product_id' => $post_id));
                return true;
            }
            $this->log('error', 'Dedicated product delete webhook queue persistence failed.', array('event' => 'product.deleted', 'product_id' => $post_id), false);
            return false;
        }

        $options = $this->get_options();
        if ($options['webhook_enabled'] !== '1' || empty($options['webhook_url'])) {
            return;
        }

        $payload = array(
            'event'       => 'product.deleted',
            'provider'    => 'woocommerce',
            'site_url'    => MetisBot_AI_Languages::site_home_url(),
            'sent_at_gmt' => gmdate('c'),
            'product'     => array('id' => (int) $post_id, 'name' => self::plain_text_for_ai(get_the_title($post_id)), 'permalink' => get_permalink($post_id), 'status' => get_post_status($post_id)),
        );

        return $this->enqueue_signed_payload('webhook', $payload);
    }

    private function schedule_single_action($hook, $args = array(), $delay = 0)
    {
        $timestamp = time() + max(0, (int) $delay);
        $group = 'metisbot-ai';

        if (function_exists('as_next_scheduled_action') && function_exists('as_schedule_single_action')) {
            if (as_next_scheduled_action($hook, $args, $group)) {
                return true;
            }
            $scheduled = as_schedule_single_action($timestamp, $hook, $args, $group);
            if (is_int($scheduled) ? $scheduled > 0 : (bool) $scheduled) {
                return true;
            }
            // metisbot-ai#16: Action Scheduler refuses some jobs (for example arguments over its 8000-character
            // limit) and returns 0; WP-Cron takes the job instead of losing it.
        }

        if (wp_next_scheduled($hook, $args)) {
            return true;
        }
        return wp_schedule_single_event($timestamp, $hook, $args) !== false;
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

        if (!$this->schedule_single_action(self::QUEUE_HOOK, array($job), $delay)) {
            $this->log('error', 'Outbound HTTP job scheduling failed.', array('target' => $target, 'attempt' => $attempt), false);
            return false;
        }
        $this->log('debug', 'Outbound HTTP job queued.', array('target' => $target, 'attempt' => $attempt), false);
        return true;
    }

    public function process_queued_http_job($job)
    {
        if (!is_array($job)) {
            $this->log('error', 'Queued HTTP job skipped because payload is invalid.', array(), false);
            return;
        }

        $target = isset($job['target']) && is_scalar($job['target']) ? sanitize_key((string) $job['target']) : '';
        $payload = isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : array();
        $attempt = isset($job['attempt']) && is_scalar($job['attempt']) ? max(1, absint($job['attempt'])) : 0;
        if (!in_array($target, array('webhook', 'remote_log', 'health'), true) || empty($payload) || $attempt < 1) {
            $this->log('error', 'Queued HTTP job skipped because target or payload is missing.', array('target' => $target), false);
            return;
        }

        $result = $this->post_signed_payload_result($target, $payload);
        if (!empty($result['success'])) {
            return;
        }

        $options = $this->get_options();
        $max_attempts = isset($options['webhook_max_attempts']) && is_scalar($options['webhook_max_attempts'])
            ? min(20, max(1, absint($options['webhook_max_attempts'])))
            : 5;
        $retryable = !empty($result['retryable']);
        if (!$retryable || $attempt >= $max_attempts) {
            $this->log('error', 'Queued HTTP job permanently failed.', array('target' => $target, 'attempt' => $attempt, 'status' => isset($result['status']) ? absint($result['status']) : 0), false);
            return;
        }

        $retry_after = isset($result['retryAfter']) ? min(3600, max(0, absint($result['retryAfter']))) : 0;
        $delay = $retry_after > 0 ? $retry_after : min(3600, 60 * (int) pow(2, $attempt - 1));
        $job['attempt'] = $attempt + 1;
        if ($this->schedule_single_action(self::QUEUE_HOOK, array($job), $delay)) {
            $this->log('error', 'Queued HTTP job failed and was rescheduled.', array('target' => $target, 'attempt' => $attempt, 'next_delay_seconds' => $delay), false);
        } else {
            $this->log('error', 'Queued HTTP job retry scheduling failed.', array('target' => $target, 'attempt' => $attempt, 'next_delay_seconds' => $delay), false);
        }
    }

    private function post_signed_payload($target, $payload)
    {
        $result = $this->post_signed_payload_result($target, $payload);
        return !empty($result['success']);
    }

    private function post_signed_payload_result($target, $payload, $automatic_health = false)
    {
        if (!is_scalar($target) || !is_array($payload)) {
            return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
        }
        $target = sanitize_key((string) $target);
        $options = $this->get_options();
        $url = '';
        if ($target === 'webhook') {
            if ($options['webhook_enabled'] !== '1') {
                return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
            }
            $url = $options['webhook_url'];
        } elseif ($target === 'remote_log') {
            if ($options['remote_logging_enabled'] !== '1') {
                return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
            }
            $url = $options['remote_log_url'];
        } elseif ($target === 'health') {
            $url = $this->get_remote_health_url($options);
        } else {
            return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
        }

        if (!is_scalar($url) || trim((string) $url) === '') {
            return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
        }
        $url = trim((string) $url);

        $integration_token = isset($options['integration_token']) && is_scalar($options['integration_token'])
            ? trim((string) $options['integration_token'])
            : '';
        $integration_id = isset($options['integration_account_id']) ? self::normalize_integration_id($options['integration_account_id']) : '';
        if ($integration_token === '' || $integration_id === '') {
            return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
        }

        $body = wp_json_encode($payload);
        if (!$body) {
            $this->log('error', 'Could not JSON encode payload.', array('target' => $target), false);
            return array('success' => false, 'retryable' => false, 'retryAfter' => 0, 'status' => 0);
        }

        $response = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::post($url, array(
            'timeout'     => 8,
            'redirection' => 2,
            'blocking'    => true,
            'headers'     => array_merge(array(
                'Content-Type'               => 'application/json; charset=utf-8',
                'X-MetisBot-Site'            => MetisBot_AI_Languages::site_home_url(),
                'X-MetisBot-Plugin'          => self::VERSION,
                'X-MetisBot-Integration-Id'  => $integration_id,
            ), MetisBot_AI_Platform::signed_headers($url, $body, $integration_token, $integration_id)),
            'body'        => $body,
        ), true) : new WP_Error('metisbot_platform_unavailable', 'MetisBot platform transport is unavailable.');
        if (class_exists('MetisBot_AI_Platform')) {
            MetisBot_AI_Platform::note_protocol($response);
        }

        if (is_wp_error($response)) {
            $this->log('error', 'Signed HTTP request failed.', array('target' => $target, 'url' => $url, 'error' => $response->get_error_message()), false);
            $meta = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::failure_meta($response) : array('status' => 0, 'retryable' => true, 'retryAfter' => 0);
            return array('success' => false, 'retryable' => !empty($meta['retryable']), 'retryAfter' => isset($meta['retryAfter']) ? absint($meta['retryAfter']) : 0, 'status' => isset($meta['status']) ? absint($meta['status']) : 0);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $this->log('error', 'Signed HTTP request returned non-2xx status.', array('target' => $target, 'url' => $url, 'status' => $code), false);
            $meta = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::failure_meta($response) : array('status' => $code, 'retryable' => $code === 408 || $code === 429 || $code >= 500, 'retryAfter' => 0);
            return array('success' => false, 'retryable' => !empty($meta['retryable']), 'retryAfter' => isset($meta['retryAfter']) ? absint($meta['retryAfter']) : 0, 'status' => $code);
        }

        if ($target === 'health') {
            $this->store_platform_status_from_response($response);
            $this->record_health_report_delivered($automatic_health);
        }
        // metisbot-ai#16: any accepted request renews the plan leases.
        self::record_platform_accepted();

        $this->log('info', 'Signed HTTP request succeeded.', array('target' => $target, 'status' => $code), false);
        return array('success' => true, 'retryable' => false, 'retryAfter' => 0, 'status' => $code);
    }

    private function run_health_check($deep = false)
    {
        $options = $this->get_options();
        $checks = array();

        $checks[] = $this->health_item('health_wordpress', 'pass', 'WordPress ' . get_bloginfo('version') . ' / ' . home_url('/'));
        $checks[] = $this->health_item('health_php', version_compare(PHP_VERSION, '7.4', '>=') ? 'pass' : 'fail', 'PHP ' . PHP_VERSION);
        $checks[] = $this->health_item('health_rest', function_exists('rest_url') ? 'pass' : 'fail', rest_url('metisbot/v1/status'));

        $build_integrity = class_exists('MetisBot_AI_Build_Integrity') ? MetisBot_AI_Build_Integrity::current(self::VERSION) : array('allMatch' => false);
        $checks[] = $this->health_item('health_build_integrity', !empty($build_integrity['allMatch']) ? 'pass' : 'fail', !empty($build_integrity['allMatch']) ? $this->t('build_integrity_good') : $this->t('build_integrity_reload'));

        if (!empty($options['api_key'])) {
            $checks[] = $this->health_item('health_widget_config', 'pass', MetisBot_AI_Platform::origin());
        } else {
            $checks[] = $this->health_item('health_widget_config', $options['widget_enabled'] === '1' ? 'fail' : 'warn', 'Bot API key is missing.');
        }

        $script_src = $this->get_widget_script_src($options);
        if ($deep && $script_src) {
            $response = wp_remote_get($script_src, array('timeout' => 8, 'redirection' => 3, 'limit_response_size' => 2048));
            if (is_wp_error($response)) {
                $checks[] = $this->health_item('health_widget_script', $options['widget_enabled'] === '1' ? 'fail' : 'warn', $response->get_error_message());
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                $display_script_src = preg_replace('/[?#].*$/', '', (string) $script_src);
                $checks[] = $this->health_item('health_widget_script', ($code >= 200 && $code < 400) ? 'pass' : 'fail', 'HTTP ' . $code . ' - ' . $display_script_src);
            }
        } else {
            $checks[] = $this->health_item('health_widget_script', $script_src ? 'warn' : 'fail', $script_src ? 'Deep check not requested.' : 'Widget script URL is not available.');
        }

        $checks[] = $this->health_item('health_woocommerce', $this->is_woocommerce_active() ? 'pass' : 'warn', $this->is_woocommerce_active() ? 'WooCommerce is active.' : 'WooCommerce is not active.');
        $checks[] = $this->health_item('health_product_endpoint', $options['woo_endpoint_enabled'] === '1' ? 'pass' : 'warn', rest_url('metisbot/v1/products'));
        $checks[] = $this->health_item('health_token', !empty($options['integration_token']) ? 'pass' : 'fail', !empty($options['integration_token']) ? 'Token exists.' : 'Token is missing.');

        if ($deep && !empty($options['integration_token'])) {
            $probe_ok = $this->post_signed_payload('health', array(
                'event' => 'wordpress.connector.health',
                'sent_at_gmt' => gmdate('c'),
                'site_url' => MetisBot_AI_Languages::site_home_url(),
                'health' => array('ok' => true, 'probe' => true, 'pluginVersion' => self::VERSION),
                'environment' => $this->get_environment_summary(),
                'recent_logs' => array(),
            ));
            $checks[] = $this->health_item('health_platform_auth', $probe_ok ? 'pass' : 'fail', $probe_ok ? $this->t('health_platform_auth_ok') : $this->t('health_platform_auth_fail'));
        }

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
        $checks[] = $this->automatic_health_report_check($options, $health_report_url);

        $logging_enabled = $options['local_logging_enabled'] === '1' || $options['remote_logging_enabled'] === '1';
        $checks[] = $this->health_item('health_logging', $logging_enabled ? 'pass' : 'warn', $logging_enabled ? 'Logging is enabled.' : 'All diagnostic logging is disabled.');

        $ok = true;
        foreach ($checks as $check) {
            if ($check['status'] === 'fail') {
                $ok = false;
                break;
            }
        }

        $platform_status = isset($options['last_platform_status']) && is_array($options['last_platform_status']) ? $options['last_platform_status'] : array();
        $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
        $remote_policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
        $initial_sync_raw = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::INITIAL_SYNC_STATE_KEY, array());
        $initial_sync_raw = is_array($initial_sync_raw) ? $initial_sync_raw : array();
        $initial_sync = array();
        foreach (array('content_done','product_done','taxonomy_done','completion_pending','content_page','product_page','taxonomy_page','started_at_gmt','updated_at_gmt','completed_at_gmt','preferred_product_event') as $initial_sync_key) {
            if (array_key_exists($initial_sync_key, $initial_sync_raw) && (is_scalar($initial_sync_raw[$initial_sync_key]) || $initial_sync_raw[$initial_sync_key] === null)) {
                $initial_sync[$initial_sync_key] = $initial_sync_raw[$initial_sync_key];
            }
        }
        $last_health_report_gmt = isset($options['last_health_report_gmt']) && is_scalar($options['last_health_report_gmt']) ? (string) $options['last_health_report_gmt'] : '';
        $last_automatic_health_report_gmt = isset($options['last_automatic_health_report_gmt']) && is_scalar($options['last_automatic_health_report_gmt']) ? (string) $options['last_automatic_health_report_gmt'] : '';

        $result = array(
            'ok' => $ok,
            'plugin' => 'metisbot-ai-connector',
            'version' => self::VERSION,
            'site_url' => MetisBot_AI_Languages::site_home_url(),
            'time_gmt' => gmdate('c'),
            'deep' => (bool) $deep,
            'environment' => $this->get_environment_summary(),
            'compatibility_risks' => $compatibility_risks,
            'platform_subscription_status' => $platform_status,
            'capabilities' => $capabilities,
            'connector_policy' => $remote_policy,
            'effective_sync' => array('wordpressContent' => $this->effective_wordpress_content_enabled($options), 'wordpressTaxonomies' => $this->effective_wordpress_taxonomy_enabled($options), 'woocommerce' => $this->effective_woocommerce_enabled($options)),
            'initial_sync' => $initial_sync,
            'webhook_event_subscriptions' => $this->get_webhook_event_subscriptions($options),
            'queue_status' => class_exists('MetisBot_AI_Webhook_Store') ? MetisBot_AI_Webhook_Store::get_status(10, true) : array(),
            'runtime_diagnostics' => class_exists('MetisBot_AI_Runtime_Diagnostics') ? MetisBot_AI_Runtime_Diagnostics::snapshot() : array(),
            'circuit_breaker' => class_exists('MetisBot_AI_Circuit_Breaker') ? MetisBot_AI_Circuit_Breaker::get_state() : array(),
            'build_integrity' => $build_integrity,
            'last_health_report_gmt' => $last_health_report_gmt,
            'last_automatic_health_report_gmt' => $last_automatic_health_report_gmt,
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

        // metisbot-ai#16: the report is built and sent here, in this background (WP-Cron) event. Up to 2.2.0 the
        // whole report went into an Action Scheduler job's arguments, which Action Scheduler limits to 8000
        // characters, so on stores with Action Scheduler the job could not be scheduled at all and the plan leases
        // (renewed by the report's answer) ran out. A failed send is retried by the next event, a minute later.
        $this->post_signed_payload_result('health', $this->build_health_report_payload(), true);
    }

    /** The automatic health report, built when it is sent. */
    private function build_health_report_payload()
    {
        return array(
            'event'          => 'wordpress.connector.health',
            'sent_at_gmt'    => gmdate('c'),
            'site_url'       => MetisBot_AI_Languages::site_home_url(),
            'health'         => $this->run_health_check(false),
            'environment'    => $this->get_environment_summary(),
            'recent_logs'    => $this->get_recent_logs_for_report(),
        );
    }

    /** Records when a health report reached the platform (and, for the automatic one, when it last did). */
    private function record_health_report_delivered($automatic)
    {
        $options = $this->get_options();
        $now = gmdate('c');
        $options['last_health_report_gmt'] = $now;
        if ($automatic) {
            $options['last_automatic_health_report_gmt'] = $now;
        }
        if (!$this->persist_option_verified(self::OPTION_NAME, $options, false)) {
            $this->log('error', 'Health report was delivered but its local completion timestamp could not be persisted.', array(), false);
            return false;
        }
        return true;
    }

    /**
     * Diagnostics row "Automatic health reports" (metisbot-ai#16): from evidence, i.e. how long ago an automatic
     * report last reached MetisBot, not from whether a scheduler exists.
     */
    private function automatic_health_report_check($options, $health_report_url)
    {
        if ($health_report_url === '' || empty($options['integration_token'])) {
            return $this->health_item('health_report_status', 'warn', 'Health report endpoint is not available until site pairing is completed.');
        }
        $last_raw = isset($options['last_automatic_health_report_gmt']) && is_scalar($options['last_automatic_health_report_gmt']) ? trim((string) $options['last_automatic_health_report_gmt']) : '';
        $last = $last_raw !== '' ? strtotime($last_raw) : false;
        if ($last !== false && $last > 0) {
            $age = max(0, time() - $last);
            $minutes = intdiv($age, 60);
            if ($age <= self::AUTOMATIC_HEALTH_REPORT_LATE_SECONDS) {
                return $this->health_item('health_report_status', 'pass', $this->t('health_auto_report_recent', array($minutes)));
            }
            // Late reports are a failure only when nothing else (an accepted delivery) keeps the plan leases fresh.
            $capabilities = isset($options['capabilities']) && is_array($options['capabilities']) ? $options['capabilities'] : array();
            $policy = isset($options['remote_policy']) && is_array($options['remote_policy']) ? $options['remote_policy'] : array();
            $contact_fresh = self::lease_state($capabilities) === 'fresh' || self::lease_state($policy) === 'fresh';
            return $this->health_item('health_report_status', $contact_fresh ? 'warn' : 'fail', $this->t('health_auto_report_late', array($minutes)));
        }
        return $this->health_item('health_report_status', 'warn', $this->t('health_auto_report_never'));
    }

    private function get_remote_health_url($options = null)
    {
        $options = $options ? $options : $this->get_options();

        if (!empty($options['remote_health_url'])) {
            $remote = $this->sanitize_platform_endpoint($options['remote_health_url']);
            if ($remote !== '') {
                return $remote;
            }
        }

        return $this->sanitize_platform_endpoint('', 'api/integrations/wordpress/health');
    }

    private function get_next_health_report_gmt()
    {
        $next = wp_next_scheduled(self::HEALTH_REPORT_HOOK);
        return $next ? gmdate('c', $next) : '';
    }

    private function get_recent_logs_for_report()
    {
        $logs = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, array());
        if (!is_array($logs)) {
            return array();
        }

        return array_map(array($this, 'sanitize_existing_log_entry'), array_slice($logs, -20));
    }

    private function store_platform_status_from_response($response)
    {
        $body = wp_remote_retrieve_body($response);
        if (!$body) {
            return false;
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return false;
        }

        $options = $this->get_options();
        if (!empty($data['subscriptionStatus']) && is_array($data['subscriptionStatus'])) {
            $options['last_platform_status'] = $this->sanitize_platform_status($data['subscriptionStatus']);
        }

        // metisbot-ai#16: changes made while the leases were expired (past the stale grace period) were not queued;
        // a full synchronization after the leases come back sends them.
        $remote_changed = $this->plan_lease_unusable($options);
        if (!empty($data['capabilities']) && is_array($data['capabilities'])) {
            $remote_changed = $this->apply_remote_capabilities($data['capabilities'], $options, $data) || $remote_changed;
        }
        $remote_policy = !empty($data['connectorPolicy']) && is_array($data['connectorPolicy'])
            ? $data['connectorPolicy']
            : (!empty($data['policy']) && is_array($data['policy']) ? $data['policy'] : array());
        if (!empty($remote_policy)) {
            $remote_changed = $this->apply_remote_policy($remote_policy, $options) || $remote_changed;
        }

        if (!$this->persist_option_verified(self::OPTION_NAME, $options, false)) {
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'platform_state_persistence_failed');
            }
            $this->log('error', 'Platform capability/policy state could not be persisted; follow-up sync was suppressed.', array(), false);
            return false;
        }
        if ($remote_changed) {
            $this->start_initial_sync_if_sync_enabled($options);
        }
        return true;
    }

    private function start_initial_sync_if_sync_enabled($options)
    {
        if ($this->effective_wordpress_content_enabled($options)
            || $this->effective_wordpress_taxonomy_enabled($options)
            || ($this->effective_woocommerce_enabled($options) && $options['woo_endpoint_enabled'] === '1')) {
            return $this->start_initial_sync();
        }
        return false;
    }

    private function sanitize_platform_status($status)
    {
        if (!is_array($status)) {
            return array();
        }
        $scalar = static function ($value, $default = '') {
            return is_scalar($value) ? $value : $default;
        };
        $bool = static function ($value) use ($scalar) {
            $value = $scalar($value, false);
            if (is_bool($value)) return $value;
            if (is_int($value) || is_float($value)) return ((int) $value) === 1;
            return is_string($value) && in_array(strtolower(trim($value)), array('1','true','yes','on'), true);
        };

        $safe = array(
            'checkedAtUtc' => isset($status['checkedAtUtc']) ? sanitize_text_field((string) $scalar($status['checkedAtUtc'], '')) : '',
            'hasActiveSubscription' => isset($status['hasActiveSubscription']) ? $bool($status['hasActiveSubscription']) : false,
            'activePlanNames' => array(),
            'activePlans' => array(),
            'recentPlans' => array(),
        );

        if (!empty($status['activePlanNames']) && is_array($status['activePlanNames'])) {
            foreach ($status['activePlanNames'] as $name) {
                if (!is_scalar($name)) continue;
                $name = sanitize_text_field((string) $name);
                if ($name !== '') $safe['activePlanNames'][] = $name;
            }
        }

        // The platform reports the recent subscriptions as "subscriptionSample" (and the
        // catalog flag as "catalogPlanIsActive"); older answers used "recentPlans".
        if (empty($status['recentPlans']) && !empty($status['subscriptionSample']) && is_array($status['subscriptionSample'])) {
            $status['recentPlans'] = $status['subscriptionSample'];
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
                    'subscriptionId' => isset($plan['subscriptionId']) ? sanitize_text_field((string) $scalar($plan['subscriptionId'], '')) : '',
                    'pricePlanId' => isset($plan['pricePlanId']) ? sanitize_text_field((string) $scalar($plan['pricePlanId'], '')) : '',
                    'pricePlanName' => isset($plan['pricePlanName']) ? sanitize_text_field((string) $scalar($plan['pricePlanName'], '')) : '',
                    'startUtc' => isset($plan['startUtc']) ? sanitize_text_field((string) $scalar($plan['startUtc'], '')) : '',
                    'endUtc' => isset($plan['endUtc']) ? sanitize_text_field((string) $scalar($plan['endUtc'], '')) : '',
                    'isActive' => isset($plan['isActive']) && is_scalar($plan['isActive']) ? $bool($plan['isActive']) : null,
                    'planIsActive' => isset($plan['planIsActive']) && is_scalar($plan['planIsActive']) ? $bool($plan['planIsActive']) : (isset($plan['catalogPlanIsActive']) && is_scalar($plan['catalogPlanIsActive']) ? $bool($plan['catalogPlanIsActive']) : null),
                    'isCurrentlyValid' => isset($plan['isCurrentlyValid']) && is_scalar($plan['isCurrentlyValid']) ? $bool($plan['isCurrentlyValid']) : null,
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
        if (!is_array($plugins)) {
            $plugins = array();
        }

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
            if (!is_scalar($basename)) {
                continue;
            }
            $basename = (string) $basename;
            $plugin_data = isset($plugins[$basename]) && is_array($plugins[$basename]) ? $plugins[$basename] : array();
            $name = isset($plugin_data['Name']) && is_scalar($plugin_data['Name']) ? trim((string) $plugin_data['Name']) : $basename;
            if ($name === '') {
                $name = $basename;
            }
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
        if (!is_scalar($value)) {
            return '';
        }
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        try {
            $dt = new DateTime($value);
            $errors = DateTime::getLastErrors();
            if (is_array($errors) && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0)) {
                return '';
            }
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Lower-case GUID of the platform integration account, or an empty string.
     */
    public static function normalize_integration_id($value)
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = strtolower(trim((string) $value, " \t\n\r\0\x0B{}"));
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1 && $value !== '00000000-0000-0000-0000-000000000000' ? $value : '';
    }

    /**
     * Maps a platform pairing error to a stable kind the admin notice can explain.
     */
    public static function pairing_error_kind($status, $error)
    {
        $error = is_scalar($error) ? sanitize_key((string) $error) : '';
        $map = array(
            'pairing_not_available' => 'pairing_closed',
            'missing_pairing_code' => 'code_invalid',
            'invalid_pairing_code' => 'code_invalid',
            'pairing_code_not_found' => 'code_invalid',
            'pairing_code_already_used' => 'code_used',
            'pairing_ip_rate_limited' => 'rate_limited',
            'pairing_code_rate_limited' => 'rate_limited',
            'integration_inactive' => 'bot_not_ready',
            'integration_bot_not_attached' => 'bot_not_ready',
            'integration_bot_not_ready' => 'bot_not_ready',
            'pairing_rate_limit_unavailable' => 'platform_busy',
            'pairing_capabilities_unavailable' => 'platform_busy',
        );
        if (isset($map[$error])) {
            return $map[$error];
        }
        $status = (int) $status;
        if ($status === 429) {
            return 'rate_limited';
        }
        if ($status === 404) {
            return 'pairing_closed';
        }
        if ($status >= 500 || $status === 0) {
            return 'platform_busy';
        }
        return 'unknown';
    }

    /**
     * Admin text for a failed pairing: one message per platform error kind
     * (pairing_error_kind()), with the wait time when the platform asked to retry later.
     */
    private function pairing_failure_message($kind, $retry_minutes = '')
    {
        $kind = is_scalar($kind) ? sanitize_key((string) $kind) : '';
        $known = array('pairing_closed', 'code_invalid', 'code_used', 'rate_limited', 'bot_not_ready', 'platform_busy', 'payload');
        if (!in_array($kind, $known, true)) {
            return $this->t('pairing_failed');
        }
        $message = $this->t('pairing_error_' . $kind);
        $minutes = is_scalar($retry_minutes) ? absint($retry_minutes) : 0;
        if ($minutes > 0 && in_array($kind, array('rate_limited', 'platform_busy'), true)) {
            $message .= ' ' . $this->t('pairing_retry_after_minutes', array($minutes));
        }
        return $message;
    }

    private function resolve_pairing_code($options)
    {
        $pairing_code = isset($options['pairing_code']) && is_scalar($options['pairing_code']) ? sanitize_text_field((string) $options['pairing_code']) : '';

        if ($pairing_code === '') {
            return array('ok' => false, 'error' => 'missing_config');
        }

        $endpoint = $this->sanitize_platform_endpoint('', 'api/integrations/wordpress/pairing/exchange');
        $payload = array(
            'pairingCode' => $pairing_code,
            'siteUrl' => MetisBot_AI_Languages::site_home_url(),
            'restUrl' => rest_url('metisbot/v1/'),
            'pluginVersion' => self::VERSION,
            'wordPressVersion' => get_bloginfo('version'),
            'phpVersion' => PHP_VERSION,
            'wooCommerceVersion' => defined('WC_VERSION') ? WC_VERSION : null,
            'productsEndpoint' => rest_url('metisbot/v1/products'),
            'healthEndpoint' => rest_url('metisbot/v1/health'),
            // #449: this plugin speaks connector protocol 2.
            'connectorProtocol' => MetisBot_AI_Platform::PROTOCOL_V2,
        );

        // Pairing is a one-off user action: its answers (wrong code, rate limit, pairing
        // closed) must not open the transport circuit that protects background traffic.
        $response = class_exists('MetisBot_AI_Platform') ? MetisBot_AI_Platform::post($endpoint, array(
            'timeout' => 15,
            'headers' => array('Content-Type' => 'application/json; charset=utf-8', 'Accept' => 'application/json'),
            'body' => wp_json_encode($payload),
        ), false, false) : new WP_Error('metisbot_platform_unavailable', 'MetisBot platform transport is unavailable.');

        if (is_wp_error($response)) {
            $this->log('error', 'Pairing request failed.', array('error' => $response->get_error_message()));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('unreachable', 0, 'pairing_transport_error');
            }
            return array('ok' => false, 'error' => $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code < 200 || $code >= 300 || !is_array($data) || !isset($data['ok']) || $data['ok'] !== true) {
            $remote_error = is_array($data) && isset($data['error']) && is_scalar($data['error']) ? sanitize_key((string) $data['error']) : '';
            $retry_after = 0;
            if ($code === 429 || $code === 503) {
                $retry_after = is_array($data) && isset($data['retryAfterSeconds']) && is_scalar($data['retryAfterSeconds']) ? absint($data['retryAfterSeconds']) : 0;
                if ($retry_after === 0 && class_exists('MetisBot_AI_Platform')) {
                    $meta = MetisBot_AI_Platform::failure_meta($response);
                    $retry_after = absint($meta['retryAfter']);
                }
                $retry_after = min(3600, $retry_after);
            }
            $this->log('error', 'Pairing request returned failure.', array('status' => $code, 'error' => $remote_error, 'body' => $this->safe_substr((string) $body, 0, 500)));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection(($code === 401 || $code === 403) ? 'auth_failed' : 'not_checked', $code, 'pairing_rejected');
            }
            return array('ok' => false, 'error' => 'remote_failure', 'remote_error' => $this->pairing_error_kind($code, $remote_error), 'retry_after' => $retry_after);
        }

        foreach (array('webhookUrl', 'remoteLogUrl', 'healthReportUrl', 'apiKey', 'connectorToken', 'integrationAccountId') as $scalar_key) {
            if (array_key_exists($scalar_key, $data) && $data[$scalar_key] !== null && !is_scalar($data[$scalar_key])) {
                $this->log('error', 'Pairing response contained malformed scalar data.', array('field' => $scalar_key));
                if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                    MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'pairing_payload_rejected');
                }
                return array('ok' => false, 'error' => 'invalid_pairing_payload');
            }
        }

        // The connector token and integration id are issued only by the platform. Without
        // both, every signed call would be rejected, so pairing fails instead of keeping a
        // locally generated token and reporting success.
        $connector_token = isset($data['connectorToken']) && is_scalar($data['connectorToken']) ? trim((string) $data['connectorToken']) : '';
        $integration_id = isset($data['integrationAccountId']) && is_scalar($data['integrationAccountId']) ? self::normalize_integration_id($data['integrationAccountId']) : '';
        if ($connector_token === '' || strlen($connector_token) > 256 || preg_match('/[^\x21-\x7E]/', $connector_token) || $integration_id === '') {
            $this->log('error', 'Pairing response did not contain a usable connector token and integration id.', array('token' => $connector_token !== '', 'integration' => $integration_id !== ''));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'pairing_payload_rejected');
            }
            return array('ok' => false, 'error' => 'invalid_pairing_payload');
        }

        $current = $this->get_options();
        // 2.3.4 (owner decision, 15 Dec): only a site that was never paired and whose admin never saved a
        // synchronization tab gets the plan-granted switches turned on. A re-pair keeps the admin's choices.
        $first_pairing = (!isset($current['setup_completed']) || $current['setup_completed'] !== '1')
            && (!isset($current['sync_settings_saved']) || $current['sync_settings_saved'] !== '1');
        $webhook_value = isset($data['webhookUrl']) && is_scalar($data['webhookUrl']) ? trim((string) $data['webhookUrl']) : '';
        $remote_log_value = isset($data['remoteLogUrl']) && is_scalar($data['remoteLogUrl']) ? trim((string) $data['remoteLogUrl']) : '';
        $remote_health_value = isset($data['healthReportUrl']) && is_scalar($data['healthReportUrl']) ? trim((string) $data['healthReportUrl']) : '';
        $webhook_url = $webhook_value !== '' ? $this->sanitize_platform_endpoint($webhook_value) : $current['webhook_url'];
        $remote_log_url = $remote_log_value !== '' ? $this->sanitize_platform_endpoint($remote_log_value) : $current['remote_log_url'];
        $remote_health_url = $remote_health_value !== '' ? $this->sanitize_platform_endpoint($remote_health_value) : $this->get_remote_health_url($current);
        if (($webhook_value !== '' && $webhook_url === '') || ($remote_log_value !== '' && $remote_log_url === '') || ($remote_health_value !== '' && $remote_health_url === '')) {
            $this->log('error', 'Pairing response contained an endpoint outside the canonical MetisBot platform origin.', array('platform' => MetisBot_AI_Platform::origin()));
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'pairing_endpoint_rejected');
            }
            return array('ok' => false, 'error' => 'invalid_platform_endpoint');
        }
        $current['api_key'] = isset($data['apiKey']) && is_scalar($data['apiKey']) && trim((string) $data['apiKey']) !== '' ? sanitize_text_field((string) $data['apiKey']) : $current['api_key'];
        $current['integration_token'] = $connector_token;
        $current['integration_account_id'] = $integration_id;
        MetisBot_AI_Platform::remember_pairing_protocol(isset($data['connectorProtocol']) ? $data['connectorProtocol'] : 0);
        $current['webhook_url'] = $webhook_url;
        $current['remote_log_url'] = $remote_log_url;
        $current['remote_health_url'] = $remote_health_url;
        // Bug hunt 5 C1: only a site that was never paired gets the widget turned on; a re-pair keeps the administrator's choice.
        $never_paired = !isset($current['setup_completed']) || $current['setup_completed'] !== '1';
        if ($never_paired) {
            $current['widget_enabled'] = '1';
        }
        $remote_capabilities = !empty($data['capabilities']) && is_array($data['capabilities']) ? $data['capabilities'] : array();
        $this->apply_remote_capabilities($remote_capabilities, $current, $data);
        $remote_policy = !empty($data['connectorPolicy']) && is_array($data['connectorPolicy'])
            ? $data['connectorPolicy']
            : (!empty($data['policy']) && is_array($data['policy']) ? $data['policy'] : array());
        $this->apply_remote_policy($remote_policy, $current);
        $auto_enabled = $first_pairing ? $this->auto_enable_granted_sync_switches($current) : array();
        $current['setup_completed'] = '1';
        if ($never_paired && !empty($current['remote_log_url'])) {
            $current['remote_logging_enabled'] = '1';
        }

        if (class_exists('MetisBot_AI_Circuit_Breaker') && !MetisBot_AI_Circuit_Breaker::reset()) {
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'circuit_reset_persistence_failed');
            }
            $this->log('error', 'Pairing could not commit because the transport circuit state could not be reset.', array(), false);
            return array('ok' => false, 'error' => 'circuit_reset_failed');
        }
        // Bug hunt 3: the rate-limit window of the previous connection is opened too (best effort: it never lasts more
        // than 15 minutes, so a failed write does not stop the pairing).
        if (class_exists('MetisBot_AI_Webhook_Store') && !MetisBot_AI_Webhook_Store::clear_platform_throttle()) {
            $this->log('warning', 'Pairing could not clear the previous rate-limit window; sending resumes when it ends.', array(), false);
        }

        if (!$this->persist_option_verified(self::OPTION_NAME, $current, false)) {
            if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
                MetisBot_AI_Runtime_Diagnostics::record_connection('config_incomplete', 0, 'pairing_persistence_failed');
            }
            $this->log('error', 'Pairing response was valid but credentials could not be persisted.', array(), false);
            return array('ok' => false, 'error' => 'config_persistence_failed');
        }
        if (class_exists('MetisBot_AI_Runtime_Diagnostics')) {
            MetisBot_AI_Runtime_Diagnostics::record_connection('verified', 200, 'pairing_succeeded');
        }
        $this->log('info', 'Pairing completed.', array('platform' => MetisBot_AI_Platform::origin(), 'first_pairing' => $first_pairing, 'auto_enabled' => $auto_enabled));
        // Bug hunt 2 (BH2-P9): MetisBot answers 401/403 while a connection is disconnected or its token was replaced, and
        // every queued event then failed for good. The initial sync below re-sends objects that still exist (its upserts
        // replace their failed rows), but a delete has no object left to re-send: without this the deleted product or post
        // stayed in MetisBot after the site was paired again. The new connection gets every failed event once more.
        if (class_exists('MetisBot_AI_Webhook_Store')) {
            $requeued = MetisBot_AI_Webhook_Store::retry_all_failed();
            if ($requeued === false) {
                $this->log('error', 'Failed queue items could not be queued again after pairing.', array(), false);
            } elseif ($requeued > 0) {
                $this->log('info', 'Failed queue items were queued again after pairing.', array('count' => absint($requeued)));
            }
        }
        $this->start_initial_sync();
        $this->send_periodic_health_report();
        return array('ok' => true, 'auto_enabled' => $auto_enabled);
    }

    /**
     * Turns on the synchronization switches the plan and the connector policy grant, for the first pairing only
     * (see resolve_pairing_code()). It never turns anything off and the admin can change every switch afterwards.
     *
     * @return string[] The parts that were turned on, from AUTO_ENABLE_PARTS.
     */
    private function auto_enable_granted_sync_switches(&$options)
    {
        $enabled = array();
        if (!$this->remote_policy_enabled('master_enabled', $options)) {
            return $enabled;
        }
        if ($this->capability_enabled('wordpress_content', $options)
            && $this->remote_policy_enabled('wordpress_content_enabled', $options)) {
            $options['wordpress_sync_enabled'] = '1';
            $enabled[] = 'wordpress_content';
        }
        if ($this->capability_enabled('wordpress_content', $options)
            && $this->remote_policy_enabled('wordpress_taxonomies_enabled', $options)) {
            $options['wordpress_taxonomy_sync_enabled'] = '1';
            $enabled[] = 'wordpress_taxonomies';
        }
        if ($this->is_woocommerce_active()
            && $this->capability_enabled('woocommerce_basic', $options)
            && $this->remote_policy_enabled('woocommerce_products_enabled', $options)) {
            $options['woo_endpoint_enabled'] = '1';
            $enabled[] = 'woocommerce_products';
        }
        if (!empty($enabled)) {
            $options['webhook_enabled'] = '1';
            $enabled[] = 'webhooks';
        }

        return $enabled;
    }

    private function build_diagnostic_report($deep = false)
    {
        $options = $this->get_options();
        $logs = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, array());
        if (!is_array($logs)) {
            $logs = array();
        }

        return array(
            'plugin' => array('name' => 'metisbot-ai-connector', 'version' => self::VERSION),
            'site' => array('home_url' => home_url('/'), 'site_url' => site_url('/'), 'rest_url' => rest_url('metisbot/v1/')),
            'environment' => $this->get_environment_summary(),
            'runtime_diagnostics' => class_exists('MetisBot_AI_Runtime_Diagnostics') ? MetisBot_AI_Runtime_Diagnostics::snapshot() : array(),
            'circuit_breaker' => class_exists('MetisBot_AI_Circuit_Breaker') ? MetisBot_AI_Circuit_Breaker::get_state() : array(),
            'build_integrity' => class_exists('MetisBot_AI_Build_Integrity') ? MetisBot_AI_Build_Integrity::current(self::VERSION) : array(),
            'settings' => $this->redact_options($options),
            'endpoints' => array(
                'status' => rest_url('metisbot/v1/status'),
                'health' => rest_url('metisbot/v1/health'),
                'products' => rest_url('metisbot/v1/products'),
                'diagnostic' => rest_url('metisbot/v1/diagnostic'),
            ),
            'health' => $this->run_health_check((bool) $deep),
            'recent_logs' => array_map(array($this, 'sanitize_existing_log_entry'), array_slice($logs, -20)),
            'generated_at_gmt' => gmdate('c'),
        );
    }

    private function redact_options($options)
    {
        $safe = is_array($options) ? $options : array();
        foreach (array('api_key', 'integration_token', 'integration_account_id', 'pairing_code') as $key) {
            if (isset($safe[$key]) && $safe[$key] !== '') {
                $safe[$key] = '[redacted]';
            }
        }
        return $safe;
    }

    private function health_item($label_key, $status, $message)
    {
        return array('label' => $this->t($label_key), 'status' => $status, 'message' => $this->redact_sensitive_text((string) $message));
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
            'message' => $this->redact_sensitive_text(sanitize_text_field((string) $message)),
            'context' => $this->sanitize_log_context($context),
            'site_url' => MetisBot_AI_Languages::site_home_url(),
            'plugin_version' => self::VERSION,
        );

        if ($options['local_logging_enabled'] === '1') {
            $logs = MetisBot_AI_Storage::get_state(MetisBot_AI_Storage::CONNECTOR_LOGS_KEY, array());
            if (!is_array($logs)) {
                $logs = array();
            }
            $logs[] = $entry;
            if (count($logs) > 100) {
                $logs = array_slice($logs, -100);
            }
            $this->persist_option_verified(self::LOG_OPTION, $logs, false);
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
            $safe[$key] = $this->sanitize_log_value($value, 0);
        }

        return $safe;
    }

    private function sanitize_log_value($value, $depth = 0)
    {
        if ($depth >= 4) {
            return '[bounded]';
        }
        if (is_array($value)) {
            $safe = array();
            $count = 0;
            foreach ($value as $key => $item) {
                if ($count++ >= 25) {
                    $safe['__truncated'] = true;
                    break;
                }
                $safe_key = sanitize_key((string) $key);
                if ($safe_key === '') {
                    continue;
                }
                if (preg_match('/token|secret|password|api.?key|authorization/i', $safe_key)) {
                    $safe[$safe_key] = '[redacted]';
                } else {
                    $safe[$safe_key] = $this->sanitize_log_value($item, $depth + 1);
                }
            }
            return $safe;
        }
        if (is_object($value)) {
            return $this->sanitize_log_value((array) $value, $depth + 1);
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        return $this->safe_substr($this->redact_sensitive_text(sanitize_text_field((string) $value)), 0, 500);
    }

    private function redact_sensitive_text($value)
    {
        $value = (string) $value;
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=:-]+/i', 'Bearer [redacted]', $value);
        $value = preg_replace('/([?&](?:api[_-]?key|access[_-]?token|token|secret|password|authorization)=)[^&#\s]*/i', '$1[redacted]', $value);
        $value = preg_replace('/\b((?:api[_-]?key|access[_-]?token|token|secret|password|authorization)\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1[redacted]', $value);
        $value = preg_replace_callback('/\b(api[_-]?key|access[_-]?token|token|secret|password|authorization)\s*[:=]\s*([^\s,;]+)/i', static function ($m) {
            return $m[1] . '=[redacted]';
        }, $value);
        return $value;
    }

    private function sanitize_existing_log_entry($entry)
    {
        if (!is_array($entry)) {
            return array();
        }
        $safe = array(
            'time_gmt' => isset($entry['time_gmt']) && is_scalar($entry['time_gmt']) ? sanitize_text_field((string) $entry['time_gmt']) : '',
            'level' => isset($entry['level']) && is_scalar($entry['level']) ? sanitize_key((string) $entry['level']) : 'error',
            'message' => isset($entry['message']) && is_scalar($entry['message']) ? $this->redact_sensitive_text(sanitize_text_field((string) $entry['message'])) : '',
            'context' => isset($entry['context']) && is_array($entry['context']) ? $this->sanitize_log_context($entry['context']) : array(),
            'site_url' => isset($entry['site_url']) && is_scalar($entry['site_url']) ? $this->redact_sensitive_text(sanitize_text_field((string) $entry['site_url'])) : '',
            'plugin_version' => isset($entry['plugin_version']) && is_scalar($entry['plugin_version']) ? sanitize_text_field((string) $entry['plugin_version']) : '',
        );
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
        if (!isset($_SERVER['REMOTE_ADDR']) || !is_scalar($_SERVER['REMOTE_ADDR'])) {
            return '';
        }
        return sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']));
    }
}

register_activation_hook(__FILE__, array('MetisBot_AI_Connector', 'activate'));
register_deactivation_hook(__FILE__, array('MetisBot_AI_Connector', 'deactivate'));

MetisBot_AI_Connector::instance();
