/*
 * MetisBot AI Connector 2.3.6: adds the MetisBot chat loader only after this page has finished loading.
 * This file is served by this site itself, so the page never waits for MetisBot: when MetisBot cannot be reached
 * (an outage, or an international internet cut), the store's own menus, sliders and cart still work at full speed,
 * and the chat appears by itself once MetisBot answers. The loader URL and the WooCommerce cart hints come from this
 * script tag's data-* attributes, written by the plugin.
 */
(function (w, d) {
    'use strict';
    var boot = d.currentScript;
    if (!boot || typeof boot.getAttribute !== 'function') {
        return;
    }
    var src = boot.getAttribute('data-metisbot-loader');
    if (!src || !/^https?:\/\//i.test(src)) {
        return;
    }
    var copied = [
        'data-metisbot-store-api', 'data-metisbot-cart-url', 'data-metisbot-checkout-url',
        'data-metisbot-page-type', 'data-metisbot-product-id', 'data-metisbot-page-language',
        'data-cfasync', 'data-no-optimize', 'data-no-defer', 'data-no-minify', 'data-litespeed-no-optimize', 'data-nowprocket'
    ];
    var added = false;
    function addLoader() {
        if (added || d.getElementById('metisbot-ai-widget-loader-v3')) {
            return;
        }
        added = true;
        var s = d.createElement('script');
        s.id = 'metisbot-ai-widget-loader-v3';
        for (var i = 0; i < copied.length; i++) {
            var value = boot.getAttribute(copied[i]);
            if (value !== null) {
                s.setAttribute(copied[i], value);
            }
        }
        s.async = true;
        s.src = src;
        (d.body || d.documentElement).appendChild(s);
    }
    if (d.readyState === 'complete') {
        addLoader();
    } else {
        w.addEventListener('load', addLoader);
    }
})(window, document);
