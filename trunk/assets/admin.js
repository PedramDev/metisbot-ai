(function () {
    'use strict';
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-metisbot-copy]');
        if (!button) {
            return;
        }
        var selector = button.getAttribute('data-metisbot-copy');
        var target = selector ? document.querySelector(selector) : null;
        if (!target) {
            return;
        }

        var value = target.value || target.textContent || '';
        var previous = button.textContent;
        var showCopied = function () {
            button.textContent = button.getAttribute('data-copied-label') || 'Copied';
            window.setTimeout(function () { button.textContent = previous; }, 1500);
        };
        var fallbackCopy = function () {
            if (typeof target.select === 'function') {
                target.focus();
                target.select();
                if (typeof target.setSelectionRange === 'function') {
                    target.setSelectionRange(0, value.length);
                }
                try {
                    if (document.execCommand('copy')) {
                        showCopied();
                    }
                } catch (ignore) {
                    // The browser does not support programmatic clipboard access.
                }
            }
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(showCopied).catch(fallbackCopy);
        } else {
            fallbackCopy();
        }
    });

    document.addEventListener('change', function (event) {
        var input = event.target.closest('[data-metisbot-confirm]');
        if (!input || !input.checked) {
            return;
        }
        var message = input.getAttribute('data-metisbot-confirm');
        if (message && !window.confirm(message)) {
            input.checked = false;
        }
    });
}());
