<?php
/**
 * Multilingual sites (WPML and Polylang): which language a post, product or term is in, which translations belong
 * together, and which language the current page is in (metisbot-ai 2.6.0).
 *
 * Only the public functions and hooks of the two plugins are used, and every call is guarded: with neither plugin
 * active each method returns "no language", and what the connector sends is exactly what it sent before.
 *
 * PHP 7.4 compatible.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Languages
{
    const POLYLANG = 'polylang';
    const WPML = 'wpml';

    /**
     * The multilingual plugin that answers in this request, or ''. Polylang first: it also registers the WPML hooks
     * for compatibility, so their presence alone does not mean WPML.
     */
    public static function provider()
    {
        if (function_exists('pll_get_post_language') && function_exists('pll_languages_list')) {
            return self::POLYLANG;
        }
        if (defined('ICL_SITEPRESS_VERSION') && function_exists('has_filter') && has_filter('wpml_element_language_details')) {
            return self::WPML;
        }
        return '';
    }

    /** Language and translation group of a post, page or product for the payload, or null when it has no language. */
    public static function post_translation($post_id)
    {
        $post_id = is_scalar($post_id) ? absint($post_id) : 0;
        if ($post_id < 1) {
            return null;
        }
        return self::translation(self::provider(), 'post', $post_id, $post_id, (string) get_post_type($post_id));
    }

    /** The same for a term (WordPress stores a term's WPML language under its term_taxonomy_id). */
    public static function term_translation($term)
    {
        if (!$term instanceof WP_Term || !isset($term->term_id, $term->taxonomy) || !is_scalar($term->term_id) || !is_scalar($term->taxonomy)) {
            return null;
        }
        $tt_id = isset($term->term_taxonomy_id) && is_scalar($term->term_taxonomy_id) ? absint($term->term_taxonomy_id) : 0;
        return self::translation(self::provider(), 'term', absint($term->term_id), $tt_id, (string) $term->taxonomy);
    }

    /** Ids of the published or unpublished translations of a post, itself included; only itself without translations. */
    public static function post_translation_ids($post_id)
    {
        $post_id = is_scalar($post_id) ? absint($post_id) : 0;
        if ($post_id < 1) {
            return array();
        }
        $ids = array();
        try {
            $provider = self::provider();
            if ($provider === self::POLYLANG && function_exists('pll_get_post_translations')) {
                $ids = pll_get_post_translations($post_id);
            } elseif ($provider === self::WPML) {
                $type = (string) get_post_type($post_id);
                $details = self::wpml_details($post_id, $type);
                if ($details !== null && $details['trid'] > 0) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
                    $elements = apply_filters('wpml_get_element_translations', null, $details['trid'], 'post_' . $type);
                    foreach (is_array($elements) ? $elements : array() as $element) {
                        if (is_object($element) && isset($element->element_id)) {
                            $ids[] = $element->element_id;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $ids = array();
        }
        $ids = array_filter(array_map(static function ($id) {
            return is_scalar($id) ? absint($id) : 0;
        }, is_array($ids) ? array_values($ids) : array()));
        $ids[] = $post_id;
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    /**
     * True when the post is in a language the site has switched off, so visitors cannot open it. Unknown (no language,
     * or a language list that does not even hold the default language) is never "switched off".
     */
    public static function is_in_inactive_language($post_id)
    {
        $translation = self::post_translation($post_id);
        if ($translation === null) {
            return false;
        }
        $active = self::active_languages();
        return in_array(self::default_language(), $active, true) && !in_array($translation['language'], $active, true);
    }

    /**
     * True when the owner chose which languages of posts and pages are learned and this post is in another one. A post
     * without a language is always learned.
     */
    public static function is_in_unlearned_language($post_id)
    {
        $translation = self::post_translation($post_id);
        if ($translation === null) {
            return false;
        }
        $learned = self::learned_languages(self::saved_choice());
        return $learned !== null && !in_array($translation['language'], $learned, true);
    }

    /**
     * The languages of posts and pages that are learned under this setting, or null for all of them. The site's main
     * language is always one of them, whatever it is now; when it is unknown nothing is left out.
     */
    public static function learned_languages($choice)
    {
        $choice = is_string($choice) ? array_filter(explode(',', $choice), 'strlen') : array();
        $active = self::active_languages();
        $main = self::default_language();
        if (empty($choice) || !in_array($main, $active, true)) {
            return null;
        }
        $choice[] = $main;
        return array_values(array_intersect($active, $choice));
    }

    /** What is saved for the languages picked on the settings page: "fa,en", with the main language always in it. */
    public static function choice_from_input($picked)
    {
        $picked = array_filter(is_array($picked) ? $picked : array(), 'is_string');
        $picked[] = self::default_language();
        return implode(',', array_intersect(self::active_languages(), $picked));
    }

    private static function saved_choice()
    {
        $options = MetisBot_AI_Storage::get_config(MetisBot_AI_Storage::CONNECTOR_OPTIONS_KEY, array());
        return is_array($options) && isset($options['content_languages']) ? $options['content_languages'] : '';
    }

    /** Language of the page being shown, for the widget, or ''. */
    public static function page_language()
    {
        try {
            $provider = self::provider();
            if ($provider === self::POLYLANG && function_exists('pll_current_language')) {
                return self::code(pll_current_language('slug'), pll_current_language('locale'));
            }
            if ($provider === self::WPML) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
                return self::code(apply_filters('wpml_current_language', null), '');
            }
        } catch (Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * What the site's language set-up is, as one string; '' on a single-language site. A change (plugin switched on or
     * off, a language added or removed, another default language, other languages chosen for posts and pages) means the
     * whole site must be sent again.
     */
    public static function signature()
    {
        $provider = self::provider();
        if ($provider === '') {
            return '';
        }
        $active = self::active_languages();
        if (empty($active)) {
            return '';
        }
        $learned = self::learned_languages(self::saved_choice());
        sort($active);
        $signature = $provider . '|' . self::default_language() . '|' . implode(',', $active);
        if ($learned === null) {
            return $signature;
        }
        sort($learned);
        return $signature . '|' . implode(',', $learned);
    }

    /** Arguments that make a WP_Query or get_terms() read every language; unchanged without Polylang. */
    public static function all_languages_args($args)
    {
        if (self::provider() === self::POLYLANG) {
            $args['lang'] = '';
        }
        return $args;
    }

    /** Runs $callback with every language visible to queries, then puts the request's language back. */
    public static function across_languages($callback)
    {
        return self::with_wpml_language('all', $callback);
    }

    /** Runs $callback in the language of this post, so names, labels and links come out in it. */
    public static function in_language_of($post_id, $callback)
    {
        $translation = self::provider() === self::WPML ? self::post_translation($post_id) : null;
        return $translation === null ? call_user_func($callback) : self::with_wpml_language($translation['wpml'], $callback);
    }

    /** A WooCommerce attribute name in the product's language (Polylang keeps it as a translated string). */
    public static function attribute_label($label, $post_id)
    {
        if (!is_string($label) || $label === '' || self::provider() !== self::POLYLANG || !function_exists('pll_translate_string')) {
            return $label;
        }
        try {
            $language = pll_get_post_language($post_id, 'slug');
            $translated = is_string($language) && $language !== '' ? pll_translate_string($label, $language) : $label;
            return is_string($translated) && $translated !== '' ? $translated : $label;
        } catch (Throwable $e) {
            return $label;
        }
    }

    /**
     * The address of the site itself. home_url() is the current page's language address on a multilingual site
     * (example.com/en/), which would name another site to MetisBot; without such a plugin it is home_url('/').
     */
    public static function site_home_url()
    {
        if (self::provider() === '') {
            return home_url('/');
        }
        $home = get_option('home');
        if (!is_string($home) || trim($home) === '') {
            return home_url('/');
        }
        if (is_ssl()) {
            $home = preg_replace('#^http://#i', 'https://', $home);
        }
        return rtrim($home, '/') . '/';
    }

    /** fa_IR, FA, pt-br, pt_BR => fa-ir, fa, pt-br, pt-br; $locale when the code is a free text of the site owner. */
    public static function code($code, $locale = '')
    {
        foreach (array($code, $locale) as $candidate) {
            $candidate = is_string($candidate) ? str_replace('_', '-', strtolower(trim($candidate))) : '';
            // "all" is WPML's own word for "no language chosen".
            if ($candidate !== '' && $candidate !== 'all' && strlen($candidate) <= 16 && preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    private static function translation($provider, $kind, $id, $wpml_id, $type)
    {
        if ($provider === '' || $id < 1) {
            return null;
        }
        try {
            if ($provider === self::POLYLANG) {
                $is_post = $kind === 'post';
                if (!$is_post && (!function_exists('pll_get_term_language') || !function_exists('pll_get_term_translations'))) {
                    return null;
                }
                $slug = $is_post ? pll_get_post_language($id, 'slug') : pll_get_term_language($id, 'slug');
                $locale = $is_post ? pll_get_post_language($id, 'locale') : pll_get_term_language($id, 'locale');
                $language = self::code($slug, $locale);
                if ($language === '') {
                    return null;
                }
                if ($is_post) {
                    $ids = self::post_translation_ids($id);
                } else {
                    $ids = pll_get_term_translations($id);
                    $ids = array_filter(array_map('absint', is_array($ids) ? $ids : array()));
                    $ids[] = $id;
                }
                return array('language' => $language, 'group' => 'pll-' . min($ids), 'wpml' => '');
            }
            $details = self::wpml_details($wpml_id, $type);
            if ($details === null) {
                return null;
            }
            return array(
                'language' => $details['language'],
                'group' => $details['trid'] > 0 ? 'wpml-' . $details['trid'] : '',
                'wpml' => $details['code'],
            );
        } catch (Throwable $e) {
            return null;
        }
    }

    /** What goes into a payload from post_translation() or term_translation(), or null. */
    public static function payload($translation)
    {
        if (!is_array($translation) || empty($translation['language'])) {
            return null;
        }
        return array(
            'language' => $translation['language'],
            'group' => $translation['group'],
            'is_default' => $translation['language'] === self::default_language(),
        );
    }

    private static function wpml_details($element_id, $element_type)
    {
        if ($element_id < 1 || $element_type === '') {
            return null;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
        $details = apply_filters('wpml_element_language_details', null, array('element_id' => $element_id, 'element_type' => $element_type));
        $details = is_object($details) ? get_object_vars($details) : $details;
        if (!is_array($details) || !isset($details['language_code']) || !is_string($details['language_code'])) {
            return null;
        }
        $language = self::code($details['language_code'], '');
        if ($language === '') {
            return null;
        }
        return array(
            'language' => $language,
            'code' => $details['language_code'],
            'trid' => isset($details['trid']) && is_scalar($details['trid']) ? absint($details['trid']) : 0,
        );
    }

    public static function default_language()
    {
        try {
            $provider = self::provider();
            if ($provider === self::POLYLANG && function_exists('pll_default_language')) {
                return self::code(pll_default_language('slug'), pll_default_language('locale'));
            }
            if ($provider === self::WPML) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
                return self::code(apply_filters('wpml_default_language', null), '');
            }
        } catch (Throwable $e) {
            return '';
        }
        return '';
    }

    /** Codes of the languages visitors can open. */
    private static function active_languages()
    {
        return array_map('strval', array_keys(self::active_language_names()));
    }

    /** Active languages as code => the name the site gives them, in the site's order. */
    public static function active_language_names()
    {
        $names = array();
        $add = static function ($code, $name) use (&$names) {
            if ($code !== '' && !isset($names[$code])) {
                $names[$code] = is_string($name) && trim($name) !== '' ? trim($name) : $code;
            }
        };
        try {
            $provider = self::provider();
            if ($provider === self::POLYLANG) {
                // Language objects, because Polylang Pro keeps a switched-off language in the list with active = false.
                foreach ((array) pll_languages_list(array('fields' => '')) as $language) {
                    if (is_object($language)) {
                        if (isset($language->active) && $language->active === false) {
                            continue;
                        }
                        $add(self::code(isset($language->slug) ? $language->slug : '', isset($language->locale) ? $language->locale : ''), isset($language->name) ? $language->name : '');
                    } else {
                        $add(self::code($language, ''), '');
                    }
                }
            } elseif ($provider === self::WPML) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
                $languages = apply_filters('wpml_active_languages', null, 'skip_missing=0');
                foreach (is_array($languages) ? $languages : array() as $key => $language) {
                    $code = is_array($language) && isset($language['language_code']) ? $language['language_code'] : $key;
                    $add(self::code($code, ''), is_array($language) && isset($language['native_name']) ? $language['native_name'] : '');
                }
            }
        } catch (Throwable $e) {
            return array();
        }
        return $names;
    }

    private static function with_wpml_language($code, $callback)
    {
        if (self::provider() !== self::WPML || !is_string($code) || $code === '') {
            return call_user_func($callback);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
        $before = apply_filters('wpml_current_language', null);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
        do_action('wpml_switch_language', $code);
        try {
            return call_user_func($callback);
        } finally {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
            do_action('wpml_switch_language', is_string($before) && $before !== '' ? $before : null);
        }
    }
}
