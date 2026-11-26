(function () {
    'use strict';

    function readTheme() {
        try {
            return localStorage.getItem('notesphere-theme')
                || localStorage.getItem('notesphere_theme')
                || 'dark';
        } catch (error) {
            return 'dark';
        }
    }

    function applyTheme(theme) {
        document.documentElement.setAttribute(
            'data-theme',
            theme === 'light' ? 'light' : 'dark'
        );
        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', theme === 'light' ? '#f7f5ff' : '#080713');
        }
    }

    applyTheme(readTheme());

    // Mirror the two legacy keys so the website, auth pages and dashboards
    // always share one theme choice.
    try {
        var originalSetItem = localStorage.setItem.bind(localStorage);
        localStorage.setItem = function (key, value) {
            if (key === 'notesphere-theme') {
                originalSetItem('notesphere_theme', value);
            } else if (key === 'notesphere_theme') {
                originalSetItem('notesphere-theme', value);
            }
            return originalSetItem(key, value);
        };
    } catch (error) {
        // Storage may be unavailable; theme still applies for this page.
    }

    window.addEventListener('storage', function (event) {
        if (event.key === 'notesphere-theme' || event.key === 'notesphere_theme') {
            applyTheme(event.newValue || 'dark');
        }
    });
})();
