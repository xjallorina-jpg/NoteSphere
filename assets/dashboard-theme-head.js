(function () {
    try {
        var theme = localStorage.getItem('notesphere-theme') || localStorage.getItem('notesphere_theme');
        if (theme === 'light') {
            document.documentElement.setAttribute('data-theme', 'light');
        }
    } catch (e) {}
})();
