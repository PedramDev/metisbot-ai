(function () {
    'use strict';
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-metisbot-copy]');
        if (!button) {
            return;
        }
        var selector = button.getAttribute('data-metisbot-copy');
        var target = selector ? document.querySelector(selector) : null;
        if (!target || !navigator.clipboard) {
            return;
        }
        navigator.clipboard.writeText(target.value || target.textContent || '').then(function () {
            var previous = button.textContent;
            button.textContent = button.getAttribute('data-copied-label') || 'Copied';
            window.setTimeout(function () { button.textContent = previous; }, 1500);
        });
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
