<?php
/**
 * Help center page (2.4.0): the bot's public help center shown on this site's own domain.
 *
 * MetisBot keeps the articles; this file reads them from the platform's public help API
 * (/api/help/v1/<widget key>/..., the same key the widget loader already shows in every page)
 * and renders them server-side inside the store's theme, so search engines index the store's
 * domain. Pages: the [metisbot_help] shortcode on one WordPress page (the admin can create it),
 * with pretty sub-addresses <page>/c/<category>, <page>/a/<article> and <page>?hcq=<search> (query
 * arguments instead on sites with plain permalinks).
 * Answers are cached for five minutes in the plugin's own runtime table; when the platform cannot
 * be reached the last good copy (kept seven days) is shown. Every value from the platform is escaped; the article body is
 * already safe HTML from the platform and passes wp_kses_post() again here.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Help_Center
{
    const SHORTCODE = 'metisbot_help';
    const PAGE_CONFIG_KEY = 'help_page_id';
    const QUERY_VIEW = 'metisbot_help_view';
    const QUERY_SLUG = 'metisbot_help_slug';
    const SEARCH_PARAM = 'hcq';
    const CACHE_PREFIX = 'help_cache_';
    const FRESH_SECONDS = 300;
    const STALE_SECONDS = 604800;
    const TIMEOUT_SECONDS = 6;
    const MAX_BODY_BYTES = 1048576;
    const STYLE_HANDLE = 'metisbot-ai-help-center';

    /** @var callable|null returns the connector options (api_key) */
    private static $options_provider = null;

    /** @var array|null the page data of the current request, read once */
    private static $current = null;

    /** @var bool */
    private static $current_loaded = false;

    public static function register($options_provider)
    {
        self::$options_provider = is_callable($options_provider) ? $options_provider : null;
        add_shortcode('metisbot_help', array(__CLASS__, 'shortcode'));
        add_action('init', array(__CLASS__, 'add_rewrite_rules'), 30);
        add_filter('query_vars', array(__CLASS__, 'query_vars'));
        add_filter('document_title_parts', array(__CLASS__, 'document_title_parts'));
        add_action('wp_head', array(__CLASS__, 'print_head_tags'), 1);
        add_filter('get_canonical_url', array(__CLASS__, 'canonical_url'), 10, 2);
        add_action('wp_sitemaps_init', array(__CLASS__, 'register_sitemap_provider'));
    }

    // ------------------------------------------------------------------ routing

    public static function query_vars($vars)
    {
        $vars = is_array($vars) ? $vars : array();
        $vars[] = self::QUERY_VIEW;
        $vars[] = self::QUERY_SLUG;
        return $vars;
    }

    /** Pretty sub-addresses under the help page: <page>/c/<slug> and <page>/a/<slug>. */
    public static function add_rewrite_rules()
    {
        $page_id = self::page_id();
        if ($page_id <= 0 || !function_exists('get_page_uri') || !function_exists('add_rewrite_rule')) {
            return;
        }
        $uri = get_page_uri($page_id);
        if (!is_string($uri) || $uri === '') {
            return;
        }
        add_rewrite_rule(
            '^' . preg_quote(trim($uri, '/'), '#') . '/(c|a)/([^/]+)/?$',
            'index.php?page_id=' . $page_id . '&' . self::QUERY_VIEW . '=$matches[1]&' . self::QUERY_SLUG . '=$matches[2]',
            'top'
        );
    }

    public static function page_id()
    {
        $value = class_exists('MetisBot_AI_Storage') ? MetisBot_AI_Storage::get_config(self::PAGE_CONFIG_KEY, 0) : 0;
        return is_scalar($value) ? absint($value) : 0;
    }

    /** The help page's address (with a trailing slash), or '' when there is none. */
    public static function page_url()
    {
        $page_id = self::page_id();
        if ($page_id <= 0 || !function_exists('get_permalink')) {
            return '';
        }
        $url = get_permalink($page_id);
        if (!is_string($url) || $url === '') {
            return '';
        }
        return self::pretty_permalinks() ? trailingslashit($url) : $url;
    }

    /**
     * Creates the help page (title from the admin language, slug "help", the shortcode as content) or
     * returns the one already made. Returns the page id, or 0 when WordPress refused.
     */
    public static function create_page($title)
    {
        $existing = self::page_id();
        if ($existing > 0 && function_exists('get_post') && get_post($existing)) {
            return $existing;
        }
        if (!function_exists('wp_insert_post')) {
            return 0;
        }
        $page_id = wp_insert_post(array(
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_title'   => sanitize_text_field(is_scalar($title) ? (string) $title : 'Help center'),
            'post_name'    => 'help',
            'post_content' => '[' . self::SHORTCODE . ']',
        ), true);
        if (!is_int($page_id) || $page_id <= 0) {
            return 0;
        }
        if (!class_exists('MetisBot_AI_Storage') || !MetisBot_AI_Storage::set_config(self::PAGE_CONFIG_KEY, $page_id)) {
            return 0;
        }
        self::add_rewrite_rules();
        if (function_exists('flush_rewrite_rules')) {
            flush_rewrite_rules(false);
        }
        return $page_id;
    }

    /** Which sub-page this request shows: home, category, article or search. */
    public static function current_route()
    {
        $view = function_exists('get_query_var') ? get_query_var(self::QUERY_VIEW) : '';
        $slug = function_exists('get_query_var') ? get_query_var(self::QUERY_SLUG) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only search box.
        $query = isset($_GET[self::SEARCH_PARAM]) && is_scalar($_GET[self::SEARCH_PARAM]) ? sanitize_text_field(wp_unslash((string) $_GET[self::SEARCH_PARAM])) : '';
        $slug = is_scalar($slug) ? self::clean_slug((string) $slug) : '';
        if ($view === 'c' && $slug !== '') {
            return array('view' => 'category', 'slug' => $slug, 'query' => '');
        }
        if ($view === 'a' && $slug !== '') {
            return array('view' => 'article', 'slug' => $slug, 'query' => '');
        }
        if ($query !== '') {
            return array('view' => 'search', 'slug' => '', 'query' => self::limit($query, 100));
        }
        return array('view' => 'home', 'slug' => '', 'query' => '');
    }

    // ------------------------------------------------------------------ platform API

    public static function api_key()
    {
        $options = self::$options_provider ? call_user_func(self::$options_provider) : array();
        $key = is_array($options) && isset($options['api_key']) && is_scalar($options['api_key']) ? trim((string) $options['api_key']) : '';
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $key) ? strtolower($key) : '';
    }

    public static function api_url($path)
    {
        $key = self::api_key();
        if ($key === '' || !class_exists('MetisBot_AI_Platform')) {
            return '';
        }
        $base = trailingslashit(MetisBot_AI_Platform::origin()) . 'api/help/v1/' . $key;
        $path = is_scalar($path) ? ltrim((string) $path, '/') : '';
        return $path === '' ? $base : $base . '/' . $path;
    }

    /**
     * One platform answer as an array: fresh from cache, else from the platform, else the last good copy.
     * Returns array('data' => array|null, 'status' => 'ok'|'stale'|'missing'|'unavailable').
     */
    public static function fetch($path)
    {
        $url = self::api_url($path);
        if ($url === '' || !class_exists('MetisBot_AI_Storage')) {
            return array('data' => null, 'status' => 'unavailable');
        }
        $key = self::CACHE_PREFIX . md5($url);
        $fresh = MetisBot_AI_Storage::get_state($key, null);
        if (is_array($fresh)) {
            return array('data' => $fresh, 'status' => 'ok');
        }

        $response = wp_remote_get($url, array(
            'timeout'             => self::TIMEOUT_SECONDS,
            'redirection'         => 0,
            'limit_response_size' => self::MAX_BODY_BYTES,
            'headers'             => array('Accept' => 'application/json'),
        ));
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($code === 200) {
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (is_array($data) && isset($data['site']) && is_array($data['site']) || is_array($data) && isset($data['entries'])) {
                MetisBot_AI_Storage::set_state($key, $data, self::FRESH_SECONDS);
                MetisBot_AI_Storage::set_state($key . '_s', $data, self::STALE_SECONDS);
                return array('data' => $data, 'status' => 'ok');
            }
        }
        if ($code === 404) {
            // Turned off or removed on the platform: nothing is shown, and no old copy either.
            MetisBot_AI_Storage::delete_state($key . '_s');
            return array('data' => null, 'status' => 'missing');
        }
        $stale = MetisBot_AI_Storage::get_state($key . '_s', null);
        if (is_array($stale)) {
            return array('data' => $stale, 'status' => 'stale');
        }
        return array('data' => null, 'status' => 'unavailable');
    }

    /** The data of the current help page request (read once per request), or null when this is not the help page. */
    public static function current()
    {
        if (self::$current_loaded) {
            return self::$current;
        }
        self::$current_loaded = true;
        self::$current = null;
        $page_id = self::page_id();
        if ($page_id <= 0 || !function_exists('is_page') || !is_page($page_id)) {
            return null;
        }
        $route = self::current_route();
        $result = self::fetch(self::route_path($route));
        self::$current = array('route' => $route, 'data' => $result['data'], 'status' => $result['status']);
        return self::$current;
    }

    public static function route_path($route)
    {
        $view = is_array($route) && isset($route['view']) ? $route['view'] : 'home';
        $slug = is_array($route) && isset($route['slug']) ? rawurlencode((string) $route['slug']) : '';
        if ($view === 'category') {
            return 'categories/' . $slug;
        }
        if ($view === 'article') {
            return 'articles/' . $slug;
        }
        if ($view === 'search') {
            return 'search?q=' . rawurlencode((string) $route['query']);
        }
        return '';
    }

    /** Forget what was read for this request (tests, and a page that renders twice). */
    public static function reset_request_cache()
    {
        self::$current = null;
        self::$current_loaded = false;
    }

    // ------------------------------------------------------------------ rendering

    public static function shortcode($atts = array())
    {
        $route = self::current_route();
        $result = self::fetch(self::route_path($route));
        $data = $result['data'];
        if (!is_array($data) || !isset($data['site']) || !is_array($data['site'])) {
            return current_user_can('manage_options')
                ? '<div class="mbhc-empty"><p>' . esc_html(self::text('hc_unavailable_admin', 'en')) . '</p></div>'
                : '';
        }
        $site = $data['site'];
        $lang = self::site_language($site);
        if (function_exists('wp_enqueue_style')) {
            wp_enqueue_style(self::STYLE_HANDLE, plugins_url('assets/help-center.css', dirname(__FILE__)), array(), defined('METISBOT_AI_CONNECTOR_VERSION') ? METISBOT_AI_CONNECTOR_VERSION : null);
        }
        $ask = !empty($site['showAskBot']);
        if ($ask && function_exists('do_shortcode')) {
            // The «Ask the bot» buttons open the widget; load it here too when the site loads it per shortcode.
            do_shortcode('[metisbot_widget]');
        }

        $style = '';
        $color = isset($site['themeColor']) && is_string($site['themeColor']) ? trim($site['themeColor']) : '';
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color)) {
            $style = ' style="--mbhc-brand:' . esc_attr(strtolower($color)) . '"';
        }
        $dir = !empty($site['isRtl']) ? 'rtl' : 'ltr';
        $html = '<div class="mbhc" dir="' . esc_attr($dir) . '" lang="' . esc_attr($lang) . '"' . $style . ' data-metisbot-help>';
        if ($route['view'] === 'category') {
            $html .= self::render_category($data, $lang, $ask);
        } elseif ($route['view'] === 'article') {
            $html .= self::render_article($data, $lang, $ask);
        } elseif ($route['view'] === 'search') {
            $html .= self::render_search($data, $route['query'], $lang, $ask);
        } else {
            $html .= self::render_home($data, $lang, $ask);
        }
        if (!empty($site['showBranding'])) {
            $html .= '<p class="mbhc-by">' . esc_html(self::text('hc_made_with', $lang)) . ' <a href="https://metisbot.ir/" rel="noopener" target="_blank">MetisBot</a></p>';
        }
        return $html . '</div>';
    }

    public static function render_home($data, $lang, $ask)
    {
        $site = $data['site'];
        $html = '<section class="mbhc-hero"><h2 class="mbhc-hero__title">' . esc_html(self::text('hc_hero', $lang)) . '</h2>';
        if (!empty($site['intro']) && is_string($site['intro'])) {
            $html .= '<p>' . esc_html($site['intro']) . '</p>';
        }
        $html .= self::render_search_form('', $lang) . '</section>';
        $categories = self::rows($data, 'categories');
        if (!empty($categories)) {
            $html .= '<section class="mbhc-section"><h2>' . esc_html(self::text('hc_topics', $lang)) . '</h2><div class="mbhc-cats">';
            foreach ($categories as $category) {
                $html .= '<a class="mbhc-cat" href="' . esc_url(self::category_url(self::field($category, 'slug'))) . '"><h3>' . esc_html(self::field($category, 'name')) . '</h3>';
                if (self::field($category, 'description') !== '') {
                    $html .= '<p>' . esc_html(self::field($category, 'description')) . '</p>';
                }
                $html .= '<span class="mbhc-cat__n">' . esc_html(sprintf(self::text('hc_articles_count', $lang), number_format_i18n(isset($category['articleCount']) ? (int) $category['articleCount'] : 0))) . '</span></a>';
            }
            $html .= '</div></section>';
        }
        $popular = self::rows($data, 'popular');
        if (!empty($popular)) {
            $html .= '<section class="mbhc-section"><h2>' . esc_html(self::text('hc_popular', $lang)) . '</h2>' . self::render_list($popular) . '</section>';
        }
        if (empty($categories) && empty($popular)) {
            $html .= '<p class="mbhc-empty">' . esc_html(self::text('hc_no_articles', $lang)) . '</p>';
        }
        return $html . self::render_ask($lang, $ask);
    }

    public static function render_category($data, $lang, $ask)
    {
        $category = isset($data['category']) && is_array($data['category']) ? $data['category'] : array();
        $html = self::render_crumbs(array(array(self::text('hc_title', $lang), self::page_url()), array(self::field($category, 'name'), '')));
        $html .= '<h2 class="mbhc-title">' . esc_html(self::field($category, 'name')) . '</h2>';
        if (self::field($category, 'description') !== '') {
            $html .= '<p class="mbhc-lede">' . esc_html(self::field($category, 'description')) . '</p>';
        }
        return $html . self::render_list(self::rows($data, 'articles')) . self::render_ask($lang, $ask);
    }

    public static function render_article($data, $lang, $ask)
    {
        $article = isset($data['article']) && is_array($data['article']) ? $data['article'] : array();
        $crumbs = array(array(self::text('hc_title', $lang), self::page_url()));
        if (self::field($article, 'categorySlug') !== '') {
            $crumbs[] = array(self::field($article, 'categoryName'), self::category_url(self::field($article, 'categorySlug')));
        }
        $crumbs[] = array(self::field($article, 'title'), '');
        $html = self::render_crumbs($crumbs);
        $html .= '<article class="mbhc-article"><h2 class="mbhc-title">' . esc_html(self::field($article, 'title')) . '</h2>';
        $body = isset($article['bodyHtml']) && is_string($article['bodyHtml']) ? $article['bodyHtml'] : '';
        $html .= '<div class="mbhc-prose">' . wp_kses_post($body) . '</div></article>';
        $related = self::rows($article, 'related');
        if (!empty($related)) {
            $html .= '<section class="mbhc-section"><h2>' . esc_html(self::text('hc_related', $lang)) . '</h2>' . self::render_list($related) . '</section>';
        }
        return $html . self::render_ask($lang, $ask);
    }

    public static function render_search($data, $query, $lang, $ask)
    {
        $html = self::render_crumbs(array(array(self::text('hc_title', $lang), self::page_url()), array(self::text('hc_search', $lang), '')));
        $html .= self::render_search_form($query, $lang);
        $articles = self::rows($data, 'articles');
        $html .= '<p class="mbhc-resultbar" role="status">' . esc_html(sprintf(self::text('hc_results', $lang), number_format_i18n(count($articles)), $query)) . '</p>';
        if (!empty($articles)) {
            $html .= self::render_list($articles);
        } else {
            $html .= '<div class="mbhc-empty"><h3>' . esc_html(self::text('hc_none', $lang)) . '</h3><p>' . esc_html(self::text('hc_none_detail', $lang)) . '</p></div>';
            $popular = self::rows($data, 'popular');
            if (!empty($popular)) {
                $html .= '<section class="mbhc-section"><h2>' . esc_html(self::text('hc_popular', $lang)) . '</h2>' . self::render_list($popular) . '</section>';
            }
        }
        return $html . self::render_ask($lang, $ask);
    }

    public static function render_search_form($query, $lang)
    {
        // A GET form drops the query of its action, so a plain-permalink page address (?page_id=12) goes in hidden fields.
        $hidden = '';
        $page_query = (string) wp_parse_url(self::page_url(), PHP_URL_QUERY);
        if ($page_query !== '') {
            parse_str($page_query, $page_args);
            foreach ($page_args as $name => $value) {
                if (is_scalar($value)) {
                    $hidden .= '<input type="hidden" name="' . esc_attr((string) $name) . '" value="' . esc_attr((string) $value) . '" />';
                }
            }
        }
        return '<form class="mbhc-search" role="search" method="get" action="' . esc_url(self::page_url()) . '">' . $hidden
            . '<input type="search" name="' . esc_attr(self::SEARCH_PARAM) . '" value="' . esc_attr(is_scalar($query) ? (string) $query : '') . '" maxlength="100" placeholder="' . esc_attr(self::text('hc_search_placeholder', $lang)) . '" aria-label="' . esc_attr(self::text('hc_search', $lang)) . '" />'
            . '<button type="submit">' . esc_html(self::text('hc_search', $lang)) . '</button></form>';
    }

    public static function render_list($articles)
    {
        if (empty($articles)) {
            return '';
        }
        $html = '<ul class="mbhc-list">';
        foreach ($articles as $article) {
            $html .= '<li><a href="' . esc_url(self::article_url(self::field($article, 'slug'))) . '"><span class="mbhc-list__title">' . esc_html(self::field($article, 'title')) . '</span>';
            if (self::field($article, 'summary') !== '') {
                $html .= '<span class="mbhc-list__snip">' . esc_html(self::field($article, 'summary')) . '</span>';
            }
            $html .= '</a></li>';
        }
        return $html . '</ul>';
    }

    public static function render_crumbs($items)
    {
        $parts = array();
        foreach ((array) $items as $item) {
            $label = isset($item[0]) && is_scalar($item[0]) ? (string) $item[0] : '';
            $url = isset($item[1]) && is_string($item[1]) ? $item[1] : '';
            $parts[] = $url !== '' ? '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>' : '<span>' . esc_html($label) . '</span>';
        }
        return '<nav class="mbhc-crumbs">' . implode('<span aria-hidden="true"> › </span>', $parts) . '</nav>';
    }

    public static function render_ask($lang, $ask)
    {
        if (!$ask) {
            return '';
        }
        return '<section class="mbhc-ask"><div><p class="mbhc-ask__title">' . esc_html(self::text('hc_ask_title', $lang)) . '</p><p>' . esc_html(self::text('hc_ask_detail', $lang)) . '</p></div>'
            . '<button type="button" class="mbhc-btn" data-metisbot-open>' . esc_html(self::text('hc_ask_bot', $lang)) . '</button></section>';
    }

    // ------------------------------------------------------------------ SEO

    /** The browser title of a category, article or search sub-page. */
    public static function document_title_parts($parts)
    {
        $current = self::current();
        if (!is_array($current) || !is_array($current['data'])) {
            return $parts;
        }
        $title = self::page_title($current);
        if ($title !== '' && is_array($parts)) {
            $parts['title'] = $title;
        }
        return $parts;
    }

    public static function page_title($current)
    {
        $data = is_array($current) && is_array($current['data']) ? $current['data'] : array();
        $view = $current['route']['view'];
        if ($view === 'article' && isset($data['article'])) {
            return self::field($data['article'], 'title');
        }
        if ($view === 'category' && isset($data['category'])) {
            return self::field($data['category'], 'name');
        }
        if ($view === 'home' && isset($data['site'])) {
            return self::field($data['site'], 'title');
        }
        return '';
    }

    /** Meta description, robots for search results, and Article JSON-LD. */
    public static function print_head_tags()
    {
        $current = self::current();
        if (!is_array($current) || !is_array($current['data'])) {
            return;
        }
        $data = $current['data'];
        $view = $current['route']['view'];
        if ($view === 'search') {
            echo '<meta name="robots" content="noindex, follow" />' . "\n";
            return;
        }
        $description = '';
        if ($view === 'article' && isset($data['article'])) {
            $description = self::field($data['article'], 'summary');
        } elseif ($view === 'category' && isset($data['category'])) {
            $description = self::field($data['category'], 'description');
        } elseif (isset($data['site'])) {
            $description = self::field($data['site'], 'intro');
        }
        if ($description !== '') {
            echo '<meta name="description" content="' . esc_attr(self::limit($description, 160)) . '" />' . "\n";
        }
        if ($view === 'article' && isset($data['article'])) {
            $json = array(
                '@context' => 'https://schema.org',
                '@type'    => 'Article',
                'headline' => self::field($data['article'], 'title'),
                'mainEntityOfPage' => self::article_url(self::field($data['article'], 'slug')),
            );
            if (self::field($data['article'], 'updatedAtUtc') !== '') {
                $json['dateModified'] = self::field($data['article'], 'updatedAtUtc');
            }
            echo '<script type="application/ld+json">' . wp_json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>' . "\n";
        }
    }

    /** Category and article sub-pages are their own canonical address, not the help page's. */
    public static function canonical_url($url, $post = null)
    {
        $current = self::current();
        if (!is_array($current) || !is_array($current['data'])) {
            return $url;
        }
        $route = $current['route'];
        if ($route['view'] === 'category') {
            return self::category_url($route['slug']);
        }
        if ($route['view'] === 'article') {
            return self::article_url($route['slug']);
        }
        return $url;
    }

    public static function register_sitemap_provider($sitemaps = null)
    {
        if (self::page_id() <= 0 || !class_exists('WP_Sitemaps_Provider') || !function_exists('wp_register_sitemap_provider')) {
            return false;
        }
        require_once __DIR__ . '/class-metisbot-ai-help-sitemap.php';
        return wp_register_sitemap_provider('metisbothelp', new MetisBot_AI_Help_Sitemap_Provider());
    }

    /** Sitemap entries (absolute addresses) from the platform's list, or none when it is unavailable. */
    public static function sitemap_entries()
    {
        if (self::page_url() === '') {
            return array();
        }
        $result = self::fetch('sitemap');
        $entries = is_array($result['data']) ? self::rows($result['data'], 'entries') : array();
        $out = array();
        foreach ($entries as $entry) {
            $path = self::field($entry, 'path');
            if ($path === '') {
                $loc = self::page_url();
            } elseif (strpos($path, 'c/') === 0) {
                $loc = self::category_url(substr($path, 2));
            } elseif (strpos($path, 'a/') === 0) {
                $loc = self::article_url(substr($path, 2));
            } else {
                continue;
            }
            $row = array('loc' => $loc);
            if (self::field($entry, 'updatedAtUtc') !== '') {
                $row['lastmod'] = self::field($entry, 'updatedAtUtc');
            }
            $out[] = $row;
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    public static function category_url($slug)
    {
        return self::sub_url('c', $slug);
    }

    public static function article_url($slug)
    {
        return self::sub_url('a', $slug);
    }

    /** <page>/c/<slug>/ with pretty permalinks; <page>?metisbot_help_view=c&metisbot_help_slug=<slug> with plain ones. */
    public static function sub_url($view, $slug)
    {
        $page = self::page_url();
        if ($page === '') {
            return '';
        }
        $slug = rawurlencode(self::clean_slug($slug));
        if (!self::pretty_permalinks()) {
            return untrailingslashit($page) . (strpos($page, '?') === false ? '?' : '&') . self::QUERY_VIEW . '=' . $view . '&' . self::QUERY_SLUG . '=' . $slug;
        }
        return $page . $view . '/' . $slug . '/';
    }

    public static function pretty_permalinks()
    {
        $structure = get_option('permalink_structure', '');
        return is_string($structure) && $structure !== '';
    }

    public static function clean_slug($slug)
    {
        $slug = is_scalar($slug) ? rawurldecode((string) $slug) : '';
        $slug = preg_replace('/[^\p{L}\p{N}\-]/u', '', $slug);
        return self::limit(is_string($slug) ? $slug : '', 120);
    }

    /** A visitor-facing text in the help center's own language (the bot's), English when missing. */
    public static function text($key, $lang)
    {
        $catalog = class_exists('MetisBot_AI_Admin_Localization') ? MetisBot_AI_Admin_Localization::catalog() : array();
        if (isset($catalog[$lang][$key]) && is_string($catalog[$lang][$key])) {
            return $catalog[$lang][$key];
        }
        return isset($catalog['en'][$key]) && is_string($catalog['en'][$key]) ? $catalog['en'][$key] : $key;
    }

    public static function site_language($site)
    {
        $code = is_array($site) && isset($site['languageCode']) && is_string($site['languageCode']) ? strtolower(substr(trim($site['languageCode']), 0, 2)) : '';
        return preg_match('/^[a-z]{2}$/', $code) ? $code : 'en';
    }

    public static function rows($data, $key)
    {
        if (!is_array($data) || !isset($data[$key]) || !is_array($data[$key])) {
            return array();
        }
        return array_values(array_filter($data[$key], 'is_array'));
    }

    public static function field($row, $key)
    {
        return is_array($row) && isset($row[$key]) && is_scalar($row[$key]) ? trim((string) $row[$key]) : '';
    }

    public static function limit($text, $max)
    {
        $text = is_scalar($text) ? (string) $text : '';
        if (function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') : $text;
        }
        return strlen($text) > $max ? substr($text, 0, $max) : $text;
    }
}

