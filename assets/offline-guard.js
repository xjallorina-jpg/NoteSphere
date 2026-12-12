/* NoteSphere - block network-only actions when the connection drops.
   Uploads, Help Board posts, and messages require a live connection. */
(function () {
    'use strict';

    var targets = [];
    var originalDisabled = new WeakMap();
    var banner = null;

    var message = 'You are offline. Uploads, questions, and messages need a network connection.';

    function collect() {
        var selectors = [
            '#noteForm button[type="submit"]',
            '#noteForm input[type="file"]',
            'form[action="help_board.php"] button[type="submit"]',
            'form[action="help_board.php"] textarea',
            '#messageForm button[type="submit"]',
            '#messageForm textarea',
            '#sendBtn',
            '.composer button[type="submit"]'
        ];

        selectors.forEach(function (selector) {
            document.querySelectorAll(selector).forEach(function (el) {
                if (targets.indexOf(el) === -1) {
                    targets.push(el);
                    originalDisabled.set(el, Boolean(el.disabled));
                }
            });
        });
    }

    function showBanner(show) {
        if (show && !banner) {
            banner = document.createElement('div');
            banner.setAttribute('role', 'status');
            banner.textContent = message;
            banner.style.cssText =
                'position:fixed;top:0;left:0;right:0;z-index:9999;' +
                'padding:12px 16px;text-align:center;font:700 13px/1.5 system-ui,sans-serif;' +
                'color:#fff;background:linear-gradient(120deg,#8b5cf6,#ec4899,#3b82f6);' +
                'box-shadow:0 8px 25px rgba(5,2,16,.42)';
            document.body.appendChild(banner);
        }

        if (!show && banner) {
            banner.remove();
            banner = null;
        }
    }

    function apply() {
        var offline = navigator.onLine === false;

        showBanner(offline);

        targets.forEach(function (el) {
            if (!el.isConnected) {
                return;
            }
            el.disabled = offline || originalDisabled.get(el);
        });
    }

    document.addEventListener('submit', function (event) {
        if (navigator.onLine !== false) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        showBanner(true);
        window.alert(message);
    }, true);

    window.addEventListener('online', apply);
    window.addEventListener('offline', apply);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            collect();
            apply();
        });
    } else {
        collect();
        apply();
    }
})();
