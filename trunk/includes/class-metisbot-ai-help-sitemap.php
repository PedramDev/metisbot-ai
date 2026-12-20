<?php
/**
 * Help center page (2.4.0): the help center's pages in the site's own sitemap (wp-sitemap.xml, WordPress 5.5+).
 * Loaded only by MetisBot_AI_Help_Center::register_sitemap_provider(), when WordPress has its sitemaps.
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Help_Sitemap_Provider extends WP_Sitemaps_Provider
{
    public function __construct()
    {
        $this->name = 'metisbothelp';
        $this->object_type = 'metisbothelp';
    }

    public function get_url_list($page_num, $object_subtype = '')
    {
        return (int) $page_num === 1 ? MetisBot_AI_Help_Center::sitemap_entries() : array();
    }

    public function get_max_num_pages($object_subtype = '')
    {
        return MetisBot_AI_Help_Center::page_url() === '' ? 0 : 1;
    }
}
