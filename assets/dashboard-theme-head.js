(function () {
    var theme = 'light';
    try {
        var saved = localStorage.getItem('notesphere-theme')
            || localStorage.getItem('notesphere_theme');
        if (saved === 'dark') theme = 'dark';
    } catch (e) {}

    document.documentElement.setAttribute('data-theme', theme);
})();

// Compatibility: load the shared polyfills next to this script (additive).
(function () {
    try {
        var script = document.currentScript;
        if (!script || !script.src) {
            return;
        }
        if (document.querySelector('script[data-notesphere-compat]')) {
            return;
        }
        var tag = document.createElement('script');
        tag.src = script.src.replace(/dashboard-theme-head\.js([?#].*)?$/, 'compat.js');
        tag.defer = true;
        tag.setAttribute('data-notesphere-compat', '1');
        (document.head || document.documentElement).appendChild(tag);
    } catch (e) {}
})();
