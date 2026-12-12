/* NoteSphere — shared auth behavior (theme sync + unified header/background) */
(() => {
    'use strict';

    function applyTheme() {
        let theme = 'light';
        try {
            theme = localStorage.getItem('notesphere-theme') === 'dark' ? 'dark' : 'light';
        } catch (error) {
            // Storage may be blocked; light remains the default.
        }
        document.documentElement.setAttribute('data-theme', theme);

        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', theme === 'light' ? '#f8f5ff' : '#0b0718');
        }
    }

    applyTheme();

    // Keep every open auth tab in sync with the website's theme choice.
    window.addEventListener('storage', (event) => {
        if (event.key === 'notesphere-theme') {
            applyTheme();
        }
    });

    // Ambient gradient background, shared by every auth page.
    if (!document.querySelector('.ns-auth-bg')) {
        const bg = document.createElement('div');
        bg.className = 'ns-auth-bg';
        bg.setAttribute('aria-hidden', 'true');
        bg.innerHTML = '<span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span>';
        document.body.insertBefore(bg, document.body.firstChild);
    }

    // Professional top bar with a close (X) button back to the website.
    if (!document.querySelector('.ns-auth-header')) {
        const header = document.createElement('header');
        header.className = 'ns-auth-header';
        header.innerHTML =
            '<a class="ns-auth-brand" href="../website/index.php" aria-label="NoteSphere home">' +
                '<img src="../assets/icon-512-maskable.png?v=8" alt="" width="38" height="38">' +
                '<span><strong>NoteSphere</strong><small>Colegio de Montalban</small></span>' +
            '</a>' +
            '<a class="ns-auth-close" href="../website/index.php" aria-label="Close and return to website" title="Close">' +
                '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"></path></svg>' +
            '</a>';
        document.body.insertBefore(header, document.body.firstChild);

        const updateHeader = () => header.classList.toggle('is-scrolled', window.scrollY > 8);
        updateHeader();
        window.addEventListener('scroll', updateHeader, { passive: true });
    }
})();
