/* Theme follows the user. Light is the default; dark only when chosen. */
(function () {
    var theme = 'light';
    try {
        var saved = localStorage.getItem('notesphere-theme')
            || localStorage.getItem('notesphere_theme');
        if (saved === 'dark') theme = 'dark';
    } catch (e) {}

    document.documentElement.setAttribute('data-theme', theme);

    // Theme design is a student-only preference, scoped to their own account
    // and applied only while browsing student dashboard pages.
    var isStudentPage = location.pathname.indexOf('/dashboard/') !== -1;

    if (isStudentPage) {
        var userId = '';
        var cookies = document.cookie ? document.cookie.split(';') : [];
        for (var i = 0; i < cookies.length; i++) {
            var pair = cookies[i].trim();
            if (pair.indexOf('ns_theme_user=') === 0) {
                userId = pair.slice('ns_theme_user='.length);
                break;
            }
        }

        var suffix = userId ? '_' + userId : '';
        var preset = 'violet';
        var font = 'jakarta';

        try {
            var savedPreset = localStorage.getItem('notesphere_theme_style' + suffix);
            if (['violet', 'aurora', 'rose', 'ocean', 'ember', 'forest', 'midnight', 'ice'].indexOf(savedPreset) !== -1) {
                preset = savedPreset;
            }
            var savedFont = localStorage.getItem('notesphere_font_family' + suffix);
            if (['jakarta', 'inter', 'outfit'].indexOf(savedFont) !== -1) {
                font = savedFont;
            }
        } catch (e) {}

        document.documentElement.setAttribute('data-ns-theme', preset);
        document.documentElement.setAttribute('data-ns-font', font);

        var presetLink = document.createElement('link');
        presetLink.rel = 'stylesheet';
        presetLink.href = new URL('theme-presets.css', document.currentScript ? document.currentScript.src : document.baseURI).href;
        document.head.appendChild(presetLink);
    }

    if (theme === 'light') {
        document.addEventListener('DOMContentLoaded', function () {
            if (document.body) document.body.classList.add('light-mode');
        });
    }
})();

/* Apply the saved text size before the page paints. */
(function () {
    try {
        var size = localStorage.getItem('notesphere_font_size') || 'default';
        var sizes = {
            small: '14px',
            default: '16px',
            large: '18px',
            'extra-large': '20px'
        };
        document.documentElement.style.fontSize = sizes[size] || '16px';
    } catch (e) {}
})();

/* Service worker registration is disabled: it was caching stale pages and
   blocking navigation. The offline files remain for manual use only. */

/* Global top loading bar for navigation, form submits, fetch and XHR. */
(function () {
    var script = document.currentScript;
    if (!script || !script.src) return;

    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = new URL('loading-bar.css', script.src).href;
    document.head.appendChild(link);

    var active = new Set();
    var bar = null;
    var slowTimer = null;
    var hasOwnLoader = false;

    function render() {
        if (!bar) return;

        if (active.size > 0) {
            bar.classList.add('is-active');
            if (!slowTimer) {
                slowTimer = window.setTimeout(function () {
                    if (active.size > 0) bar.classList.add('is-slow');
                }, 150);
            }
        } else {
            bar.classList.remove('is-active', 'is-slow');
            window.clearTimeout(slowTimer);
            slowTimer = null;
        }
    }

    function show(key) {
        if (hasOwnLoader) return;
        active.add(key || 'action');
        render();
    }

    function hide(key) {
        active.delete(key || 'action');
        render();
    }

    function hideAll() {
        active.clear();
        render();
    }

    function ensureBar() {
        if (bar || hasOwnLoader) return;
        if (!document.body) return;

        bar = document.createElement('div');
        bar.className = 'ns-progress';
        bar.setAttribute('aria-hidden', 'true');
        bar.innerHTML =
            '<div class="ns-progress-bar"></div>' +
            '<span class="ns-progress-label">Loading…</span>';
        document.body.appendChild(bar);
        render();
    }

    /* Fetch: one key per request so parallel calls never clear each other. */
    var originalFetch = window.fetch;
    if (typeof originalFetch === 'function') {
        window.fetch = function () {
            var key = 'fetch-' + Math.random().toString(36).slice(2);
            show(key);

            return originalFetch.apply(this, arguments).then(
                function (response) { hide(key); return response; },
                function (error) { hide(key); throw error; }
            );
        };
    }

    /* XMLHttpRequest: covers legacy async calls. */
    if (window.XMLHttpRequest) {
        var originalOpen = XMLHttpRequest.prototype.open;
        var originalSend = XMLHttpRequest.prototype.send;

        XMLHttpRequest.prototype.open = function () {
            this.__nsLoadingKey = null;
            return originalOpen.apply(this, arguments);
        };

        XMLHttpRequest.prototype.send = function () {
            var key = 'xhr-' + Math.random().toString(36).slice(2);
            this.__nsLoadingKey = key;
            show(key);

            this.addEventListener('loadend', function () {
                if (this.__nsLoadingKey) {
                    hide(this.__nsLoadingKey);
                    this.__nsLoadingKey = null;
                }
            });

            return originalSend.apply(this, arguments);
        };
    }

    function init() {
        hasOwnLoader = Boolean(document.getElementById('topLoader'));
        ensureBar();

        /* Ordinary form POST navigation. Drop the key if a fetch/XHR
           took over the submit in the same task. */
        document.addEventListener('submit', function () {
            show('form');
            window.setTimeout(function () {
                if (active.size > 1) hide('form');
            }, 0);
        }, true);

        // Link clicks navigate natively: no loading key is held here.
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.addEventListener('load', hideAll);
    window.addEventListener('pageshow', hideAll);
    window.addEventListener('pagehide', hideAll);
})();
