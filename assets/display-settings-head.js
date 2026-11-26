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
