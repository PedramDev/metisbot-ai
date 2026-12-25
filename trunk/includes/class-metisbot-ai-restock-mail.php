<?php
/**
 * Back-in-stock mails («tell me when it is back», 25 Dec 2026).
 *
 * MetisBot keeps the waiting list and decides when somebody is told. This site sends the mail with its own mail setup
 * (WooCommerce's mailer and sender, wp_mail underneath). MetisBot sends ids only, never texts: the mail is written here from
 * the shop's own product, so nothing a visitor typed can be in it, and its confirm/cancel link must be a MetisBot address.
 *
 * Every mail has an id and is sent once. «started» is stored before the hand-over and the result after it; a repeated id
 * gets the stored result, and an id that was started without a result is answered with "unknown", never sent again.
 * The address is neither stored nor logged here. «accepted» means that WordPress took the mail over, not that it arrived.
 *
 * GET  metisbot/v1/restock/status -> { ready, sender_name, sender_address, other_plugin }
 * POST metisbot/v1/restock/mail   -> { result: accepted | not_accepted | not_in_stock | product_missing | unknown }
 *
 * @package MetisBotAI
 */

if (!defined('ABSPATH')) {
    exit;
}

final class MetisBot_AI_Restock_Mail
{
    const STATE_PREFIX = 'restock_mail_';
    const KEEP_SECONDS = 10368000; // 120 days, longer than MetisBot keeps a request.
    const LOCK_SECONDS = 120;
    const LINK_PATH = '/stock-notice';

    /** @var callable|null the connector's own check of the product routes (key, plan, panel, WooCommerce) */
    private static $permission = null;

    public static function register($permission)
    {
        self::$permission = is_callable($permission) ? $permission : null;
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
    }

    public static function register_routes()
    {
        register_rest_route('metisbot/v1', '/restock/status', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'rest_restock_status'),
            'permission_callback' => array(__CLASS__, 'permission_check'),
        ));
        register_rest_route('metisbot/v1', '/restock/mail', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'rest_restock_mail'),
            'permission_callback' => array(__CLASS__, 'permission_check'),
        ));
    }

    public static function permission_check($request)
    {
        return self::$permission === null
            ? new WP_Error('metisbot_ai_forbidden', 'MetisBot is not ready.', array('status' => 403))
            : call_user_func(self::$permission, $request);
    }

    public static function rest_restock_status()
    {
        list($name, $address) = self::sender();
        return rest_ensure_response(array(
            'ready' => function_exists('wp_mail') && $address !== '',
            'sender_name' => $name,
            'sender_address' => $address,
            'other_plugin' => self::other_plugin(),
        ));
    }

    public static function rest_restock_mail($request)
    {
        $mail = self::read_request($request);
        if ($mail === null) {
            return new WP_Error('metisbot_ai_restock_invalid', 'The back-in-stock mail request is invalid.', array('status' => 400));
        }

        $busy = new WP_Error('metisbot_ai_restock_busy', 'The mail cannot be handled right now.', array('status' => 503));
        $key = self::STATE_PREFIX . $mail['id'];
        $lock = MetisBot_AI_Lock::acquire($key, self::LOCK_SECONDS);
        if ($lock === false) {
            return $busy;
        }
        try {
            $stored = MetisBot_AI_Storage::get_state($key, '');
            if (MetisBot_AI_Storage::last_failure_was_db_error()) {
                return $busy;
            }
            if ($stored === 'accepted') {
                return self::result('accepted');
            }
            if ($stored === 'started') {
                return self::result('unknown');
            }

            $product = null;
            if ($mail['kind'] !== 'test') {
                $product = self::product($mail['product_id'], $mail['variation_id']);
                if ($product === null) {
                    return self::result('product_missing');
                }
                if ($mail['kind'] === 'back' && !self::in_stock($product['item'])) {
                    return self::result('not_in_stock');
                }
            }
            // Without this note a repeat could send the mail a second time, so nothing is sent before it is stored.
            if (MetisBot_AI_Storage::set_state($key, 'started', self::KEEP_SECONDS) === false) {
                return $busy;
            }
            try {
                $sent = self::send($mail, $product);
            } catch (Throwable $e) {
                // The mail may have left before the error: the note stays, the mail is not repeated.
                return self::result('unknown');
            }
            MetisBot_AI_Storage::set_state($key, $sent ? 'accepted' : 'not_accepted', self::KEEP_SECONDS);
            return self::result($sent ? 'accepted' : 'not_accepted');
        } finally {
            MetisBot_AI_Lock::release($key, $lock);
        }
    }

    private static function result($result)
    {
        return rest_ensure_response(array('result' => $result));
    }

    // ------------------------------------------------------------------ the request

    /** The checked request, or null. */
    private static function read_request($request)
    {
        $read = function ($name) use ($request) {
            $value = $request->get_param($name);
            return is_scalar($value) ? trim((string) $value) : '';
        };
        $id = strtolower($read('id'));
        $kind = $read('kind');
        $to = $read('to');
        if (!preg_match('/^[0-9a-f]{32}$/D', $id) || !in_array($kind, array('confirm', 'back', 'test'), true) ||
            strlen($to) > 254 || preg_match('/[\s,;<>"]/', $to) || !is_email($to)) {
            return null;
        }
        $link = '';
        if ($kind !== 'test') {
            $link = MetisBot_AI_Platform::endpoint($read('link_url'));
            if ($link === '' || strlen($link) > 2000 || wp_parse_url($link, PHP_URL_PATH) !== self::LINK_PATH) {
                return null;
            }
        }
        return array(
            'id' => $id,
            'kind' => $kind,
            'to' => $to,
            'language' => $read('language') === 'fa' ? 'fa' : 'en',
            'product_id' => absint($read('product_id')),
            'variation_id' => absint($read('variation_id')),
            'link' => $link,
        );
    }

    /** The published product (and its variation) of this shop, or null. */
    private static function product($product_id, $variation_id)
    {
        try {
            $parent = $product_id > 0 ? wc_get_product($product_id) : null;
            if (!is_object($parent) || get_post_status($product_id) !== 'publish') {
                return null;
            }
            $item = $parent;
            if ($variation_id > 0) {
                $item = wc_get_product($variation_id);
                if (!is_object($item) || !method_exists($item, 'get_parent_id') || absint($item->get_parent_id()) !== $product_id) {
                    return null;
                }
            }
            return array('parent' => $parent, 'item' => $item);
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function in_stock($item)
    {
        return method_exists($item, 'is_in_stock') ? (bool) $item->is_in_stock() : $item->get_stock_status() !== 'outofstock';
    }

    // ------------------------------------------------------------------ the mail

    private static function send($mail, $product)
    {
        $text = self::texts($mail['language'], $mail['kind']);
        $name = $product === null ? '' : self::line($product['parent']->get_name());
        $subject = str_replace('{product}', $name, $text['subject']);
        $body = self::body($mail, $product, $name, $text);

        $direction = $mail['language'] === 'fa' ? 'rtl' : 'ltr';
        $side = $direction === 'rtl' ? 'right' : 'left';
        if (class_exists('WC_Email') && function_exists('WC') && is_object(WC()) && method_exists(WC(), 'mailer')) {
            // The shop's own WooCommerce mail: its header, colours, footer and sender.
            $mailer = WC()->mailer();
            $email = new WC_Email();
            $email->email_type = 'html';
            // The template follows the site's language; the heading follows the visitor's.
            $html = preg_replace('/<h1(?=[\s>])/', '<h1 dir="' . $direction . '" style="text-align:' . $side . '"', (string) $mailer->wrap_message($text['title'], $body), 1);
            return $email->send($mail['to'], $subject, $html, "Content-Type: text/html; charset=UTF-8\r\n", array()) === true;
        }
        $html = '<!doctype html><html><body dir="' . $direction . '" style="font-family:Tahoma,Arial,sans-serif;line-height:1.9"><h1 style="font-size:21px">' .
            esc_html($text['title']) . '</h1>' . $body . '</body></html>';
        return wp_mail($mail['to'], $subject, $html, array('Content-Type: text/html; charset=UTF-8')) === true;
    }

    private static function body($mail, $product, $name, $text)
    {
        $rtl = $mail['language'] === 'fa';
        $side = $rtl ? 'right' : 'left';
        $html = '<div dir="' . ($rtl ? 'rtl' : 'ltr') . '" lang="' . ($rtl ? 'fa' : 'en') . '" style="text-align:' . $side . '">' .
            '<p>' . esc_html($text['text']) . '</p>';
        if ($product === null) {
            return $html . '</div>';
        }

        $item = $product['item'];
        $details = array();
        if ($item !== $product['parent'] && function_exists('wc_get_formatted_variation')) {
            $details[] = self::line(wc_get_formatted_variation($item, true, true));
        }
        if ($mail['kind'] === 'back' && function_exists('wc_price') && function_exists('wc_get_price_to_display') && (string) $item->get_price() !== '') {
            $details[] = self::line(wc_price(wc_get_price_to_display($item)));
        }
        $image_id = absint($item->get_image_id());
        $image = $image_id > 0 && function_exists('wp_get_attachment_image_url') ? wp_get_attachment_image_url($image_id, 'woocommerce_thumbnail') : '';
        $html .= '<table role="presentation" cellpadding="12" cellspacing="0" style="width:100%;border:1px solid #e7eaf0;margin:0 0 18px"><tr>';
        if (is_string($image) && $image !== '') {
            $html .= '<td style="width:88px"><img src="' . esc_url($image) . '" width="88" height="88" alt="" style="margin:0"></td>';
        }
        $html .= '<td style="text-align:' . $side . '"><strong dir="auto">' . esc_html($name) . '</strong>';
        foreach (array_filter($details, 'strlen') as $detail) {
            $html .= '<br><span dir="auto">' . esc_html($detail) . '</span>';
        }
        $html .= '</td></tr></table>';

        $target = $mail['kind'] === 'confirm' ? $mail['link'] : (method_exists($item, 'get_permalink') ? $item->get_permalink() : get_permalink($mail['product_id']));
        $html .= '<p><a href="' . esc_url($target) . '" style="display:block;text-align:center;background:#1d2333;color:#ffffff;padding:12px;font-weight:bold;text-decoration:none">' .
            esc_html($text['button']) . '</a></p><p>' . esc_html($text['note']) . '</p><p style="font-size:12px">';
        if ($text['foot'] !== '') {
            $html .= esc_html($text['foot']) . '<br>';
        }
        return $html . '<a href="' . esc_url($mail['link']) . '">' . esc_html($text['cancel']) . '</a></p></div>';
    }

    /** Plain text on one line: names and prices come with entities and markup. */
    private static function line($value)
    {
        $value = html_entity_decode(wp_strip_all_tags(is_scalar($value) ? (string) $value : ''), ENT_QUOTES, 'UTF-8');
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
        return function_exists('mb_substr') ? mb_substr($value, 0, 200, 'UTF-8') : $value;
    }

    /** In the visitor's language, not the site's: MetisBot asks for Persian or English. */
    private static function texts($language, $kind)
    {
        $fa = array(
            'back' => array(
                'subject' => 'موجود شد: {product}',
                'title' => 'دوباره موجود شد',
                'text' => 'خواسته بودید وقتی این محصول موجود شد خبرتان کنیم.',
                'button' => 'دیدن و خرید',
                'note' => 'ممکن است دوباره زود تمام شود. این پیام چیزی را برای شما نگه نمی‌دارد.',
                'foot' => 'این تنها پیامی است که دربارهٔ این درخواست می‌گیرید. نشانی شما از فهرست این درخواست پاک می‌شود و برای تبلیغ استفاده نمی‌شود.',
                'cancel' => 'من این را نخواسته بودم',
            ),
            'confirm' => array(
                'subject' => 'تأیید کنید: خبر موجود شدن {product}',
                'title' => 'این درخواست از شماست؟',
                'text' => 'کسی با این نشانی خواسته وقتی محصول زیر موجود شد یک ایمیل بگیرد. اگر شما بودید، تأیید کنید.',
                'button' => 'بله، خبرم کن',
                'note' => 'اگر شما نبودید، هیچ کاری لازم نیست. بدون تأیید هیچ پیامی نمی‌آید و این نشانی بعد از ۴۸ ساعت پاک می‌شود.',
                'foot' => '',
                'cancel' => 'لغو درخواست',
            ),
            'test' => array(
                'subject' => 'ایمیل آزمایشی خبر موجود شدن',
                'title' => 'ایمیل آزمایشی رسید',
                'text' => 'اگر این پیام را می‌بینید، فروشگاه شما می‌تواند خبر موجود شدن را به مشتری‌ها بفرستد.',
            ),
        );
        $en = array(
            'back' => array(
                'subject' => 'Back in stock: {product}',
                'title' => 'It is back in stock',
                'text' => 'You asked us to tell you when this product is available again.',
                'button' => 'View and buy',
                'note' => 'It may sell out again. This email does not reserve anything for you.',
                'foot' => 'This is the only email you get about this request. Your address is removed from this request and is not used for marketing.',
                'cancel' => 'I did not ask for this',
            ),
            'confirm' => array(
                'subject' => 'Please confirm: tell me when {product} is back',
                'title' => 'Was this you?',
                'text' => 'Someone used this address to get one email when the product below is back in stock. If it was you, please confirm.',
                'button' => 'Yes, notify me',
                'note' => 'If it was not you, there is nothing to do. Without your confirmation no email follows, and this address is deleted after 48 hours.',
                'foot' => '',
                'cancel' => 'Cancel the request',
            ),
            'test' => array(
                'subject' => 'Test email: back-in-stock notice',
                'title' => 'The test email arrived',
                'text' => 'If you can read this, your shop can tell customers when a product is back in stock.',
            ),
        );
        return $language === 'fa' ? $fa[$kind] : $en[$kind];
    }

    // ------------------------------------------------------------------ the shop

    /** Name and address the shop's mails come from (WooCommerce's setting, else the site's). A mail plugin may still change them. */
    private static function sender()
    {
        $name = get_option('woocommerce_email_from_name', '');
        $address = get_option('woocommerce_email_from_address', '');
        $name = is_scalar($name) && trim((string) $name) !== '' ? $name : get_bloginfo('name');
        $address = is_scalar($address) && is_email((string) $address) ? (string) $address : get_option('admin_email', '');
        return array(self::line($name), is_scalar($address) && is_email((string) $address) ? (string) $address : '');
    }

    /** The name of an active back-in-stock list of this site (a plugin, or WooCommerce's own), or ''. */
    private static function other_plugin()
    {
        if (get_option('woocommerce_customer_stock_notifications_allow_signups', 'no') === 'yes') {
            return 'WooCommerce';
        }
        $active = get_option('active_plugins', array());
        $active = is_array($active) ? array_values($active) : array();
        if (function_exists('is_multisite') && is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', array());
            $active = array_merge($active, is_array($network) ? array_keys($network) : array());
        }
        foreach ($active as $file) {
            if (!is_string($file) || !preg_match('/back-?in-?stock|in-?stock-?noti|stock-?(noti|alert)|wait-?list|waiting-?list/i', $file) ||
                strpos($file, 'metisbot') !== false) {
                continue;
            }
            $path = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR . '/' . $file : '';
            $data = $path !== '' && is_readable($path) && function_exists('get_file_data') ? get_file_data($path, array('Name' => 'Plugin Name')) : array();
            $name = isset($data['Name']) ? self::line($data['Name']) : '';
            return $name !== '' ? $name : strtok($file, '/');
        }
        return '';
    }
}
