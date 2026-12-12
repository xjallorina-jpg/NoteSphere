<?php
session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit();
}

$currentUserId = (int) $_SESSION['user_id'];
?>
<!DOCTYPE html>
<html lang="en" class="dark-mode">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111827">
    <title>System Settings | NoteSphere</title>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
    (function () {
        try {
            var theme = localStorage.getItem('notesphere-theme') || localStorage.getItem('notesphere_theme');
            var isDark = theme === 'dark';
            document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
            document.documentElement.classList.toggle('dark-mode', isDark);
            document.documentElement.classList.toggle('light-mode', !isDark);
        } catch (e) {}
    })();
    </script>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
    <style>
        .ss-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ss-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35}
        .ss-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:ssFloat 10s ease-in-out infinite}
        .ss-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .ss-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .ss-ambient .b3{width:300px;height:300px;background:#a855f7;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes ssFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        body > .close-button{position:fixed!important;top:calc(20px + env(safe-area-inset-top, 0px))!important;left:calc(20px + env(safe-area-inset-left, 0px))!important;z-index:50!important}
        body > main{position:relative;z-index:1}
        .page{width:min(1080px,calc(100% - 40px));margin:0 auto;padding:88px 0 40px}
        .page-heading h1{font-size:clamp(1.9rem,4vw,2.8rem)!important;font-weight:800!important;letter-spacing:-.045em;line-height:1.1}
        .page-heading p{color:var(--muted)!important;line-height:1.7}
        .section-title{margin:28px 0 14px;font-size:.78rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:var(--muted-strong)}

        .settings-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:18px}
        .settings-card{display:block;text-decoration:none;padding:26px;border:1px solid var(--line)!important;border-radius:20px!important;background:radial-gradient(circle at 50% 0%,rgba(168,85,247,.12),transparent 58%),var(--card)!important;box-shadow:0 18px 44px rgba(17,24,39,.3);backdrop-filter:blur(14px);transition:transform .25s ease,border-color .25s ease,box-shadow .25s ease!important}
        a.settings-card:hover{transform:translateY(-4px)!important;border-color:rgba(168,85,247,.5)!important;box-shadow:0 18px 44px rgba(168,85,247,.16)!important}
        .settings-icon{display:grid;place-items:center;width:52px;height:52px;margin-bottom:18px;border:1px solid rgba(168,85,247,.28);border-radius:15px;background:linear-gradient(140deg,rgba(168,85,247,.14),rgba(76,201,255,.1));color:var(--pink)}
        .settings-icon svg{width:24px;height:24px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .settings-card h2{color:var(--text)!important;font-size:1.05rem;font-weight:800;letter-spacing:-.02em;margin-bottom:8px}
        .settings-card p,.hint{color:var(--muted)!important;font-size:.82rem;line-height:1.65}
        .settings-action{display:inline-flex;align-items:center;gap:8px;color:var(--violet)!important;font-size:.8rem;font-weight:800}
        [data-theme="light"] .settings-action{color:#a855f7!important}

        .setting-row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 0;border-bottom:1px solid var(--line)}
        .setting-row:last-child{border-bottom:0}
        .setting-row label,.setting-row strong{color:var(--text)!important;font-weight:700;font-size:.88rem}
        .switch{position:relative;width:48px;height:26px;flex-shrink:0}
        .switch input{position:absolute;opacity:0;width:0;height:0}
        .switch-slider{position:absolute;inset:0;border-radius:999px;background:rgba(255,255,255,.12);border:1px solid var(--line);cursor:pointer;transition:.25s}
        .switch-slider::before{content:'';position:absolute;left:3px;top:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:.25s}
        .switch input:checked + .switch-slider{background:var(--gradient);border-color:transparent}
        .switch input:checked + .switch-slider::before{transform:translateX(22px)}
        .font-select{background:rgba(255,255,255,.05)!important;border:1px solid var(--line-strong)!important;color:var(--text)!important;border-radius:10px;padding:8px 10px;font-family:inherit;font-size:.8rem}
        .font-select option{background:#fff;color:#111}
        .theme-presets{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px}
        .theme-swatch{width:34px;height:34px;padding:0;border:2px solid transparent;border-radius:10px;cursor:pointer;transition:transform .2s ease,border-color .2s ease}
        .theme-swatch:hover{transform:translateY(-2px)}
        .theme-swatch.is-active{border-color:var(--text);box-shadow:0 0 0 3px var(--accent-soft)}
        .theme-swatch[data-preset="violet"]{background:linear-gradient(120deg,#8b5cf6,#ec4899,#3b82f6)}
        .theme-swatch[data-preset="aurora"]{background:linear-gradient(120deg,#14b8a6,#3b82f6,#22c55e)}
        .theme-swatch[data-preset="rose"]{background:linear-gradient(120deg,#f43f5e,#fb7185,#f59e0b)}
        .theme-swatch[data-preset="ocean"]{background:linear-gradient(120deg,#3b82f6,#06b6d4,#6366f1)}
        .theme-swatch[data-preset="ember"]{background:linear-gradient(120deg,#f97316,#f43f5e,#facc15)}
        .theme-swatch[data-preset="forest"]{background:linear-gradient(120deg,#22c55e,#14b8a6,#a3e635)}
        .theme-swatch[data-preset="midnight"]{background:linear-gradient(120deg,#6366f1,#8b5cf6,#3b82f6)}
        .theme-swatch[data-preset="ice"]{background:linear-gradient(120deg,#38bdf8,#818cf8,#22d3ee)}
        .setting-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;padding:9px 16px;border:0;border-radius:10px;background:var(--gradient)!important;color:#ffffff!important;font-family:inherit;font-size:.8rem;font-weight:800;cursor:pointer;box-shadow:0 10px 28px var(--glow)}
        .setting-btn:hover{filter:brightness(1.08);transform:translateY(-2px)}
        .setting-btn[disabled]{opacity:.6;cursor:wait;transform:none;box-shadow:none}
        .status-line{margin-top:10px;color:var(--muted)!important;font-size:.74rem}
        @media (prefers-reduced-motion:reduce){.ss-ambient .blob{animation:none}}
    </style>
</head>
<body>

<div class="ss-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

<a class="close-button" href="student_home.php" aria-label="Back to Student Home" title="Back to Student Home">&times;</a>

<main class="page">
    <div class="page-heading">
        <h1>System Settings</h1>
        <p>Manage your display and notification preferences.</p>
    </div>

    <div class="section-title" id="appearance">System Display</div>
    <div class="settings-grid">
        <div class="settings-card">
            <div class="settings-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg></div>
            <h2>Appearance</h2>
            <p>Make your dashboard yours. These design and font choices apply only to your student pages.</p>
            <div class="setting-row" id="appearanceRow">
                <div>
                    <strong>Theme Design</strong>
                    <span class="theme-presets" aria-label="Choose a theme design">
                        <button class="theme-swatch" type="button" data-preset="violet" aria-label="Violet Glow" title="Violet Glow"></button>
                        <button class="theme-swatch" type="button" data-preset="aurora" aria-label="Aurora" title="Aurora"></button>
                        <button class="theme-swatch" type="button" data-preset="rose" aria-label="Rose" title="Rose"></button>
                        <button class="theme-swatch" type="button" data-preset="ocean" aria-label="Ocean" title="Ocean"></button>
                        <button class="theme-swatch" type="button" data-preset="ember" aria-label="Ember" title="Ember"></button>
                        <button class="theme-swatch" type="button" data-preset="forest" aria-label="Forest" title="Forest"></button>
                        <button class="theme-swatch" type="button" data-preset="midnight" aria-label="Midnight" title="Midnight"></button>
                        <button class="theme-swatch" type="button" data-preset="ice" aria-label="Ice" title="Ice"></button>
                    </span>
                </div>
            </div>
            <div class="setting-row">
                <label for="darkModeSwitch">Dark Mode</label>
                <label class="switch"><input type="checkbox" id="darkModeSwitch"><span class="switch-slider"></span></label>
            </div>
            <div class="setting-row">
                <label for="fontFamilySelect">Font Style</label>
                <select class="font-select" id="fontFamilySelect">
                    <option value="jakarta">Plus Jakarta Sans</option>
                    <option value="inter">Inter</option>
                    <option value="outfit">Outfit</option>
                </select>
            </div>
            <div class="setting-row">
                <label for="fontSizeSelect">Text Size</label>
                <select class="font-select" id="fontSizeSelect">
                    <option value="small">Small</option>
                    <option value="default" selected>Default</option>
                    <option value="large">Large</option>
                    <option value="extra-large">Extra Large</option>
                </select>
            </div>
        </div>

        <div class="settings-card">
            <div class="settings-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path><path d="M10 21h4"></path></svg></div>
            <h2>Push Notifications</h2>
            <p>Get notified on this device when you receive new announcements, messages, or Help Board replies.</p>
            <button class="setting-btn" type="button" id="notificationBtn">Enable Notifications</button>
            <p class="status-line" id="notificationStatus">Checking notification status…</p>
        </div>
    </div>

</main>

<script src="../assets/dashboard-theme-body.js" defer></script>
<script>
(function () {
    'use strict';

    const currentUserId = <?php echo (int) $currentUserId; ?>;
    const darkSwitch = document.getElementById('darkModeSwitch');
    const fontSelect = document.getElementById('fontSizeSelect');
    const fontFamilySelect = document.getElementById('fontFamilySelect');
    const themeSwatches = Array.from(document.querySelectorAll('.theme-swatch'));
    const notificationBtn = document.getElementById('notificationBtn');
    const notificationStatus = document.getElementById('notificationStatus');

    function notify(title, text, icon) {
        if (window.Swal) {
            Swal.fire({ icon: icon || 'success', title: title, text: text,
                background: document.documentElement.getAttribute('data-theme') === 'light' ? '#ffffff' : '#1f2937',
                color: document.documentElement.getAttribute('data-theme') === 'light' ? '#1f2937' : '#f9fafb' });
        } else {
            window.alert(title + '\n' + text);
        }
    }

    // ----- Display -----
    // Theme design/font are stored per student account.
    const themeKeySuffix = '_' + <?= (int) $currentUserId ?>;

    let savedTheme = 'light';
    try {
        savedTheme = localStorage.getItem('notesphere-theme') || localStorage.getItem('notesphere_theme') || 'light';
    } catch (e) {}
    darkSwitch.checked = savedTheme === 'dark';

    darkSwitch.addEventListener('change', function () {
        const theme = darkSwitch.checked ? 'dark' : 'light';
        try {
            localStorage.setItem('notesphere-theme', theme);
            localStorage.setItem('notesphere_theme', theme);
        } catch (e) {}
        document.documentElement.setAttribute('data-theme', theme);
        document.documentElement.classList.toggle('light-mode', theme === 'light');
        document.documentElement.classList.toggle('dark-mode', theme === 'dark');
        notify('Display Updated', 'The ' + theme + ' theme is now active.', 'info');
    });

    let savedPreset = 'violet';
    try {
        const storedPreset = localStorage.getItem('notesphere_theme_style' + themeKeySuffix);
        if (['violet', 'aurora', 'rose', 'ocean', 'ember', 'forest', 'midnight', 'ice'].includes(storedPreset)) {
            savedPreset = storedPreset;
        }
    } catch (e) {}

    function applyPreset(preset) {
        document.documentElement.setAttribute('data-ns-theme', preset);
        themeSwatches.forEach(function (button) {
            button.classList.toggle('is-active', button.dataset.preset === preset);
        });
    }
    applyPreset(savedPreset);

    themeSwatches.forEach(function (button) {
        button.addEventListener('click', function () {
            const preset = button.dataset.preset;
            try { localStorage.setItem('notesphere_theme_style' + themeKeySuffix, preset); } catch (e) {}
            applyPreset(preset);
            const names = {
                violet: 'Violet Glow', aurora: 'Aurora', rose: 'Rose', ocean: 'Ocean',
                ember: 'Ember', forest: 'Forest', midnight: 'Midnight', ice: 'Ice'
            };
            notify('Design Updated', names[preset] + ' is now active.', 'info');
        });
    });

    let savedFontFamily = 'jakarta';
    try {
        const storedFamily = localStorage.getItem('notesphere_font_family' + themeKeySuffix);
        if (['jakarta', 'inter', 'outfit'].includes(storedFamily)) {
            savedFontFamily = storedFamily;
        }
    } catch (e) {}
    fontFamilySelect.value = savedFontFamily;
    document.documentElement.setAttribute('data-ns-font', savedFontFamily);

    fontFamilySelect.addEventListener('change', function () {
        const family = fontFamilySelect.value;
        document.documentElement.setAttribute('data-ns-font', family);
        try { localStorage.setItem('notesphere_font_family' + themeKeySuffix, family); } catch (e) {}
        notify('Font Updated', 'Your font style was saved for your dashboard.', 'info');
    });

    let savedFont = 'default';
    try { savedFont = localStorage.getItem('notesphere_font_size') || 'default'; } catch (e) {}
    fontSelect.value = savedFont;

    fontSelect.addEventListener('change', function () {
        const sizes = { small: '14px', default: '16px', large: '18px', 'extra-large': '20px' };
        const value = fontSelect.value;
        document.documentElement.style.fontSize = sizes[value] || '16px';
        try { localStorage.setItem('notesphere_font_size', value); } catch (e) {}
        notify('Text Size Updated', 'Your text size was saved across the system.', 'info');
    });

    // ----- Push notifications -----
    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - base64String.length % 4) % 4);
        const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) outputArray[i] = rawData.charCodeAt(i);
        return outputArray;
    }

    // Register once and reuse the promise. A timeout prevents the button from
    // hanging forever when the service worker cannot be installed.
    const swReady = ('serviceWorker' in navigator)
        ? Promise.race([
            navigator.serviceWorker.register('../sw.js', { scope: '../' }),
            new Promise(function (_, reject) {
                setTimeout(function () { reject(new Error('Service worker timeout')); }, 8000);
            })
        ]).catch(function (error) {
            console.warn('Service worker registration failed:', error);
            return null;
        })
        : Promise.resolve(null);

    async function getRegistration() {
        const own = await swReady;
        if (own) return own;
        if (!('serviceWorker' in navigator)) return null;
        try {
            return await Promise.race([
                navigator.serviceWorker.ready,
                new Promise(function (resolve) { setTimeout(function () { resolve(null); }, 8000); })
            ]);
        } catch (error) {
            return null;
        }
    }

    async function showTestNotification(registration) {
        if (!registration || typeof registration.showNotification !== 'function') return false;
        try {
            registration.showNotification('NoteSphere', {
                body: 'Notifications are working. You will be updated about new announcements and replies.',
                icon: '../assets/icon-512-maskable.png?v=8',
                tag: 'notesphere-test'
            });
            return true;
        } catch (error) {
            console.warn('Test notification failed:', error);
            return false;
        }
    }

    async function updateNotificationStatus() {
        if (!('Notification' in window)) {
            notificationStatus.textContent = 'This browser does not support notifications.';
            notificationBtn.textContent = 'Not Supported';
            notificationBtn.disabled = true;
            return;
        }
        if (Notification.permission === 'granted') {
            notificationStatus.textContent = 'Enabled. Tap to send a test notification.';
            notificationBtn.textContent = 'Send Test Notification';
            notificationBtn.disabled = false;
            return;
        }
        if (Notification.permission === 'denied') {
            notificationStatus.textContent = 'Blocked. Allow NoteSphere in your browser settings, then reload.';
            notificationBtn.textContent = 'Permission Blocked';
            notificationBtn.disabled = true;
            return;
        }
        notificationStatus.textContent = 'Not enabled yet. Tap the button to subscribe.';
        notificationBtn.textContent = 'Enable Notifications';
        notificationBtn.disabled = false;
    }

    notificationBtn.addEventListener('click', async function () {
        if (!('Notification' in window)) return;

        notificationBtn.disabled = true;

        if (Notification.permission === 'granted') {
            const registration = await getRegistration();
            const shown = await showTestNotification(registration);
            notify(
                shown ? 'Test Sent' : 'Notifications Enabled',
                shown ? 'Check your notification tray.' : 'You are subscribed. A test could not be shown by this browser.',
                shown ? 'success' : 'info'
            );
            await updateNotificationStatus();
            return;
        }

        try {
            notificationStatus.textContent = 'Requesting permission…';
            const permission = await Notification.requestPermission();

            if (permission === 'granted') {
                notificationStatus.textContent = 'Registering this device…';
                const registration = await getRegistration();

                if (registration) {
                    try {
                        notificationStatus.textContent = 'Subscribing…';
                        const response = await fetch('../api/push_proxy.php?endpoint=vapid-public', { cache: 'no-store' });
                        const vapid = await response.json();
                        if (vapid && vapid.publicKey && registration.pushManager) {
                            const subscription = await registration.pushManager.subscribe({
                                userVisibleOnly: true,
                                applicationServerKey: urlBase64ToUint8Array(vapid.publicKey)
                            });
                            await fetch('../api/push_proxy.php?endpoint=subscribe', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({ subscription: subscription, user: currentUserId })
                            });
                        }
                    } catch (pushError) {
                        console.warn('Push subscription failed:', pushError);
                        notificationStatus.textContent = 'Device notifications are on; push server is unavailable.';
                    }
                } else {
                    notificationStatus.textContent = 'Device notifications are on; service worker unavailable.';
                }

                const shown = await showTestNotification(registration);
                notify(
                    'Notifications Enabled',
                    shown ? 'A test notification was sent.' : 'You will receive NoteSphere updates on this device.',
                    'success'
                );
            } else if (permission === 'denied') {
                notify('Permission Blocked', 'Allow notifications for NoteSphere in your browser settings, then reload.', 'warning');
            }
        } catch (error) {
            console.error(error);
            notify('Unable to Enable', 'Please try again in a supported browser.', 'error');
        } finally {
            await updateNotificationStatus();
        }
    });

    updateNotificationStatus();
})();
</script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
