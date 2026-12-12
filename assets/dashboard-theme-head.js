(function () {
    var theme = 'light';
    try {
        var saved = localStorage.getItem('notesphere-theme')
            || localStorage.getItem('notesphere_theme');
        if (saved === 'dark') theme = 'dark';
    } catch (e) {}

    document.documentElement.setAttribute('data-theme', theme);
})();
