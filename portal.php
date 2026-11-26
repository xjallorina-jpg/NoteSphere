<?php
if (session_status() === PHP_SESSION_NONE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/includes/db_config.php';
require_once __DIR__ . '/includes/signup_settings.php';

/** @var PDO $conn */
$signupOpen = ns_signup_enabled($conn);

// Redirect authenticated users to their respective dashboards.
if (isset($_SESSION['user_id'])) {
    $role = $_SESSION['role'] ?? 'student';

    if ($role === 'admin') {
        header('Location: admin/admin_landing.php');
    } elseif ($role === 'professor') {
        header('Location: professor/professor_dashboard.php');
    } else {
        header('Location: dashboard/student_home.php');
    }

    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">

    <title>NoteSphere | Authenticate</title>
    <meta name="description" content="NoteSphere LMS - A web-based academic note sharing, rating, messaging, and announcement platform for Colegio de Montalban.">
    <meta name="theme-color" content="#080713">
    <meta name="application-name" content="NoteSphere">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NoteSphere">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="format-detection" content="telephone=no">

    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" href="assets/icon-512-maskable.png?v=8">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icon-512-maskable.png?v=8">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script>
        // Apply the saved theme before first paint so portal.php matches the website.
        (function () {
            try {
                if (localStorage.getItem('notesphere-theme') === 'light') {
                    document.documentElement.setAttribute('data-theme', 'light');
                }
            } catch (error) {
                // Storage may be blocked; dark remains the default.
            }
        })();
    </script>

    <style>
        :root {
            --bg:#080713; --bg-soft:#0c0a1c; --panel:rgba(255,255,255,.035);
            --panel-solid:#14112a; --text:#f8f6ff; --muted:#a7a2c3; --muted-strong:#d8d3ec;
            --line:rgba(255,255,255,.10); --line-strong:rgba(255,255,255,.18);
            --grid:rgba(255,255,255,.035);
            --pink:#ff6eb4; --violet:#a06bff; --blue:#4cc9ff;
            --gradient:linear-gradient(105deg,#ff6eb4 0%,#a06bff 50%,#4cc9ff 100%);
            --glow:rgba(160,107,255,.35);
            --radius:22px; --radius-sm:14px; --container:1180px;
            --font:'Plus Jakarta Sans',system-ui,sans-serif;
            --shadow:0 24px 60px rgba(4,2,16,.45);
        }
        [data-theme="light"] {
            --bg:#f7f5ff; --bg-soft:#f0edfb; --panel:rgba(255,255,255,.74);
            --panel-solid:#ffffff; --text:#1b1533; --muted:#66617f; --muted-strong:#453e63;
            --line:rgba(27,21,51,.11); --line-strong:rgba(27,21,51,.2);
            --grid:rgba(70,40,120,.055); --glow:rgba(160,107,255,.18);
            --shadow:0 20px 50px rgba(70,40,140,.12);
        }
        [data-theme="light"] .site-header.is-scrolled{background:rgba(247,245,255,.85)}
        [data-theme="light"] .blob{opacity:.2}
        [data-theme="light"] .eyebrow,[data-theme="light"] .btn-ghost{background:rgba(255,255,255,.65)}
        [data-theme="light"] .modal{background:rgba(27,21,51,.45)}
        [data-theme="light"] .pwa-floating-card{background:rgba(255,255,255,.96)}
        [data-theme="light"] .btn-pwa-close:hover{background:rgba(27,21,51,.06)}
        body{transition:background .3s ease,color .3s ease}
        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth;-webkit-text-size-adjust:100%}
        body{min-height:100vh;min-height:100dvh;display:flex;flex-direction:column;position:relative;overflow-x:hidden;background:var(--bg);color:var(--text);font-family:var(--font);line-height:1.6;-webkit-tap-highlight-color:transparent;touch-action:manipulation}
        a{color:inherit}
        :focus-visible{outline:2px solid var(--violet);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:10001;padding:10px 16px;border-radius:10px;background:var(--panel-solid);color:var(--text);font-size:.85rem;font-weight:700;text-decoration:none;transition:top .2s ease}
        .skip-link:focus{top:12px}
        .ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--grid) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--grid) 0 1px,transparent 1px 36px);mask-image:linear-gradient(to bottom,black,transparent 85%)}
        .ambient::after{content:'';position:absolute;inset:0;background:radial-gradient(circle at 50% -5%,rgba(160,107,255,.14),transparent 55%)}
        .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.38;animation:float 10s ease-in-out infinite}
        .blob.b1{width:420px;height:420px;background:#e33d92;top:-140px;left:-110px}
        .blob.b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.32}
        .blob.b3{width:300px;height:300px;background:#8b5cf6;top:44%;left:58%;animation-delay:5s;opacity:.26}
        @keyframes float{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}
        .container{width:calc(100% - 48px);max-width:var(--container);margin-inline:auto}

        /* Header */
        .site-header{position:sticky;top:0;z-index:50;border-bottom:1px solid transparent;transition:background .25s ease,border-color .25s ease,box-shadow .25s ease}
        .site-header.is-scrolled{background:rgba(8,7,19,.82);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-bottom-color:var(--line);box-shadow:0 12px 34px rgba(0,0,0,.2)}
        .header-inner{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:74px}
        .brand{display:inline-flex;align-items:center;gap:11px;text-decoration:none;color:var(--text);flex-shrink:0}
        .brand img{width:38px;height:38px;filter:drop-shadow(0 5px 12px var(--glow))}
        .brand strong{display:block;font-size:1.05rem;font-weight:800;letter-spacing:-.03em;line-height:1.2}
        .brand small{display:block;color:var(--muted);font-size:.58rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;line-height:1.2}
        .nav-actions{display:flex;align-items:center;gap:9px}
        .icon-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;padding:0 12px;border:1px solid var(--line);border-radius:11px;background:var(--panel);color:var(--muted-strong);font-family:inherit;font-size:.78rem;font-weight:700;text-decoration:none;cursor:pointer;transition:color .2s ease,border-color .2s ease,background .2s ease}
        .icon-btn:hover{color:var(--text);border-color:var(--line-strong);background:rgba(160,107,255,.1)}
        .icon-btn svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
        .close-nav-btn{width:40px;padding:0;border-radius:50%}

        /* Auth card */
        .auth-main{position:relative;z-index:2;flex:1;display:grid;place-items:center;padding:56px 0}
        .auth-card{width:100%;max-width:470px;padding:42px 38px;text-align:center;border:1px solid var(--line);border-radius:28px;background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.12),transparent 58%),var(--panel);box-shadow:var(--shadow);animation:modalIn .35s ease-out}
        .auth-icon{display:grid;place-items:center;width:76px;height:76px;margin:0 auto 22px;border:1px solid rgba(255,110,180,.28);border-radius:22px;background:linear-gradient(140deg,rgba(255,110,180,.14),rgba(76,201,255,.1));box-shadow:0 10px 28px var(--glow)}
        .auth-icon img{width:56px;height:56px;filter:drop-shadow(0 4px 10px var(--glow))}
        .eyebrow{display:inline-flex;align-items:center;gap:9px;padding:7px 13px;border:1px solid var(--line);border-radius:999px;background:rgba(255,255,255,.03);color:var(--muted-strong);font-size:.66rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
        .eyebrow-dot{width:7px;height:7px;border-radius:50%;background:var(--pink);box-shadow:0 0 0 4px rgba(255,110,180,.14)}
        .gradient-text{background:var(--gradient);-webkit-background-clip:text;background-clip:text;color:transparent}
        .auth-card h1{margin:20px 0 12px;font-size:clamp(2.2rem,7vw,3.1rem);font-weight:800;letter-spacing:-.05em;line-height:1.05}
        .auth-lead{max-width:360px;margin:0 auto 30px;color:var(--muted);font-size:.92rem;line-height:1.7}
        .button-group{display:grid;gap:12px;width:100%}
        .btn{display:flex;align-items:center;justify-content:center;gap:10px;min-height:52px;padding:14px 22px;border:1px solid transparent;border-radius:13px;font-family:inherit;font-size:.88rem;font-weight:800;text-decoration:none;cursor:pointer;transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease,background .2s ease,filter .2s ease}
        .btn:hover{transform:translateY(-2px)}
        .btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}
        .btn-primary{background:var(--gradient);color:#160a24;box-shadow:0 14px 38px var(--glow)}
        .btn-primary:hover{filter:brightness(1.08);box-shadow:0 18px 46px rgba(160,107,255,.45)}
        .btn-ghost{border-color:var(--line-strong);background:rgba(255,255,255,.03);color:var(--text)}
        .btn-ghost:hover{border-color:var(--violet);background:rgba(160,107,255,.1)}
        .auth-note{margin-top:22px;color:var(--muted);font-size:.78rem}

        /* Modals */
        .modal{display:none;position:fixed;inset:0;width:100%;height:100%;height:100dvh;background:rgba(4,2,16,.82);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);z-index:10000;justify-content:center;align-items:center;padding:calc(20px + env(safe-area-inset-top,0px)) calc(20px + env(safe-area-inset-right,0px)) calc(20px + env(safe-area-inset-bottom,0px)) calc(20px + env(safe-area-inset-left,0px));overflow-y:auto;-webkit-overflow-scrolling:touch}
        .modal.show{display:flex}
        .modal-content{width:100%;max-width:480px;max-height:85vh;max-height:85dvh;overflow-y:auto;overscroll-behavior:contain;padding:30px;border:1px solid rgba(160,107,255,.35);border-radius:24px;background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.12),transparent 55%),var(--panel-solid);box-shadow:var(--shadow);text-align:left;animation:modalIn .22s ease-out}
        .modal-content::-webkit-scrollbar{width:6px}
        .modal-content::-webkit-scrollbar-thumb{background:rgba(160,107,255,.4);border-radius:4px}
        .modal-content h2{margin:0 0 12px;font-size:1.25rem;font-weight:800;letter-spacing:-.03em;text-align:center}
        .modal-content>p{color:var(--muted);font-size:.86rem;line-height:1.65}
        .guide-details{display:flex;flex-direction:column;gap:14px;margin-top:18px;color:var(--muted-strong);font-size:.82rem;line-height:1.7}
        .guide-details strong{color:var(--text)}
        .guide-details .highlight{background:var(--gradient);-webkit-background-clip:text;background-clip:text;color:transparent;font-weight:800}
        .close-btn{display:block;margin:22px auto 0;padding:11px 26px;border:1px solid var(--violet);border-radius:10px;background:rgba(160,107,255,.1);color:var(--text);font-family:inherit;font-size:.84rem;font-weight:800;cursor:pointer;transition:background .2s ease,transform .2s ease}
        .close-btn:hover{background:rgba(160,107,255,.22);transform:translateY(-1px)}

        /* PWA install card */
        .pwa-floating-card{position:fixed;bottom:calc(20px + env(safe-area-inset-bottom,0px));right:calc(20px + env(safe-area-inset-right,0px));width:300px;display:none;flex-direction:column;gap:14px;padding:16px;border:1px solid rgba(160,107,255,.38);border-radius:18px;background:rgba(20,17,42,.96);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:var(--shadow);z-index:9999;animation:slideUp .3s ease-out}
        .pwa-card-content{display:flex;align-items:center;gap:12px}
        .pwa-card-icon img{width:40px;height:40px;object-fit:contain;filter:drop-shadow(0 4px 10px var(--glow))}
        .pwa-card-text{min-width:0}
        .pwa-card-text h4{margin:0 0 4px;color:var(--text);font-size:.9rem;font-weight:800}
        .pwa-card-text p{margin:0;color:var(--muted);font-size:.72rem;line-height:1.5}
        .pwa-card-actions{display:flex;justify-content:flex-end;gap:8px}
        .btn-pwa-install,.btn-pwa-close{padding:8px 13px;border-radius:9px;font-family:inherit;font-size:.75rem;font-weight:800;cursor:pointer;transition:filter .2s ease,background .2s ease,color .2s ease}
        .btn-pwa-install{border:0;background:var(--gradient);color:#160a24}
        .btn-pwa-install:hover{filter:brightness(1.08)}
        .btn-pwa-close{border:1px solid var(--line);background:transparent;color:var(--muted)}
        .btn-pwa-close:hover{background:rgba(255,255,255,.06);color:var(--text)}
        @keyframes slideUp{from{transform:translateY(20px);opacity:0}to{transform:translateY(0);opacity:1}}
        @keyframes modalIn{from{transform:translateY(12px);opacity:0}to{transform:translateY(0);opacity:1}}
        @keyframes slideDown{from{transform:translateY(-15px);opacity:0}to{transform:translateY(0);opacity:1}}

        @media (max-width:768px){
            .pwa-floating-card{top:auto;bottom:calc(16px + env(safe-area-inset-bottom,0px));left:calc(16px + env(safe-area-inset-left,0px));right:calc(16px + env(safe-area-inset-right,0px));width:auto;max-width:450px;margin:0 auto;animation:slideUp .3s ease-out}
        }
        @media (max-width:640px){
            .container{width:calc(100% - 36px)}
            .auth-main{padding:36px 0}
            .auth-card{padding:32px 24px;border-radius:22px}
            .theme-toggle-label{display:none}
            .icon-btn{padding:0 11px}
        }
        @media (max-height:650px){
            .auth-main{padding:24px 0}
            .auth-card{padding:24px}
            .auth-icon{width:64px;height:64px;margin-bottom:14px}
            .auth-icon img{width:46px;height:46px}
            .auth-card h1{margin-bottom:8px}
            .auth-lead{margin-bottom:20px}
        }
        @media (prefers-reduced-motion:reduce){
            html{scroll-behavior:auto}
            *,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}
        }
    </style>
    <link rel="stylesheet" href="assets/back-button.css">
    <script src="assets/display-settings-head.js"></script>
</head>

<body>
    <a class="skip-link" href="#main">Skip to content</a>
    <div class="ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

    <header class="site-header" id="siteHeader">
        <div class="container header-inner">
            <a class="brand" href="website/index.php" aria-label="NoteSphere home">
                <img src="assets/icon-512-maskable.png?v=8" alt="" width="38" height="38">
                <span><strong>NoteSphere</strong><small>Colegio de Montalban</small></span>
            </a>
            <div class="nav-actions">
              
                <a class="icon-btn close-nav-btn" href="website/index.php" aria-label="Close and return to website" title="Close">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"></path></svg>
                </a>
            </div>
        </div>
    </header>

    <main class="auth-main" id="main">
        <section class="auth-card" aria-labelledby="authTitle">
            <div class="auth-icon"><img src="assets/icon-512-maskable.png?v=8" alt="" width="56" height="56"></div>
            <span class="eyebrow"><span class="eyebrow-dot"></span>Student &amp; Faculty Portal</span>
            <h1 id="authTitle">Welcome to <span class="gradient-text">NoteSphere.</span></h1>
            <p class="auth-lead">Sign in to access class notes, announcements, messaging, and student support in one place.</p>

            <div class="button-group">
                <a href="auth/login.php" class="btn btn-primary" id="loginLink">
                    Sign in
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"></path></svg>
                </a>
                <?php if ($signupOpen): ?>
                    <a href="auth/register.php" id="signUpLink" class="btn btn-ghost">
                        Sign up
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
                    </a>
                <?php else: ?>
                    <button type="button" id="signUpLink" class="btn btn-ghost" disabled>
                        Sign up is temporarily closed
                    </button>
                <?php endif; ?>
            </div>

          
        </section>
    </main>

    <!-- PWA Installation Card -->
    <aside id="pwaInstallCard" class="pwa-floating-card" aria-label="Install NoteSphere" aria-live="polite">
        <div class="pwa-card-content">
            <div class="pwa-card-icon">
                <img src="assets/icon-512-maskable.png?v=8" alt="" width="40" height="40">
            </div>
            <div class="pwa-card-text">
                <h4>Install NoteSphere</h4>
                <p>Add NoteSphere to your home screen for quick and easy access.</p>
            </div>
        </div>
        <div class="pwa-card-actions">
            <button type="button" id="pwaInstallBtn" class="btn-pwa-install">Install</button>
            <button type="button" id="pwaCloseBtn" class="btn-pwa-close" aria-label="Dismiss install suggestion">✕</button>
        </div>
    </aside>

    <!-- PWA Installation Guide -->
    <div id="pwaGuideModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="pwaGuideTitle" aria-hidden="true">
        <div class="modal-content">
            <h2 id="pwaGuideTitle">How to Install NoteSphere</h2>
            <p>If your browser does not show the automatic installation option, follow the steps below.</p>
            <div class="guide-details">
                <div>
                    <strong>iPhone / iPad (Safari):</strong><br>
                    1. Open NoteSphere using <strong>Safari</strong>.<br>
                    2. Tap the <strong>Share</strong> button.<br>
                    3. Scroll down and tap <strong>Add to Home Screen</strong>.<br>
                    4. Tap <strong>Add</strong> to finish.
                </div>
                <div>
                    <strong>Android phones:</strong><br>
                    1. Open NoteSphere using Chrome.<br>
                    2. Tap the browser menu (⋮).<br>
                    3. Select <strong>Add to Home screen</strong> or <strong>Install app</strong>, if available.
                </div>
                <div>
                    <strong>Windows / desktop:</strong><br>
                    1. Open NoteSphere in a supported browser.<br>
                    2. Look for the install icon near the address bar, or open the browser menu.<br>
                    3. Select <strong>Install NoteSphere</strong>, if available.
                </div>
                <div>
                    <strong>Important:</strong><br>
                    Installation availability depends on the browser and website configuration. A secure HTTPS connection is generally required outside localhost.
                </div>
            </div>
            <button type="button" class="close-btn" id="closePwaGuideBtn">Got it!</button>
        </div>
    </div>

    <script>
    (() => {
        'use strict';

        // Derive the app base from the current URL so subfolders and custom domains work too.
        const BASE_PATH = window.location.pathname.replace(/portal\.php$/, '') || '/';
        const INSTALL_DISMISSED_KEY = 'notespherePwaInstallDismissed';
        const isIOS =
            /iPad|iPhone|iPod/.test(window.navigator.userAgent || '') ||
            (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1);

        const header = document.getElementById('siteHeader');
        const themeToggle = document.getElementById('themeToggle');
        const themeToggleLabel = themeToggle?.querySelector('.theme-toggle-label');
        const themeColorMeta = document.querySelector('meta[name="theme-color"]');
        const installCard = document.getElementById('pwaInstallCard');
        const installBtn = document.getElementById('pwaInstallBtn');
        const installCloseBtn = document.getElementById('pwaCloseBtn');
        const pwaGuideModal = document.getElementById('pwaGuideModal');
        const closePwaGuideBtn = document.getElementById('closePwaGuideBtn');

        let deferredPrompt = null;
        let previouslyFocusedElement = null;

        // Shared theme with website/index.php (saved in localStorage).
        function applyTheme(theme, persist = false) {
            const isLight = theme === 'light';
            const nextTheme = isLight ? 'light' : 'dark';

            document.documentElement.setAttribute('data-theme', nextTheme);

            const action = isLight ? 'Switch to dark mode' : 'Switch to light mode';
            if (themeToggle) {
                themeToggle.setAttribute('aria-label', action);
                themeToggle.setAttribute('title', action);
            }
            if (themeToggleLabel) {
                themeToggleLabel.textContent = isLight ? 'Dark mode' : 'Light mode';
            }
            if (themeColorMeta) {
                themeColorMeta.setAttribute('content', isLight ? '#f7f5ff' : '#080713');
            }
            if (persist) {
                try {
                    localStorage.setItem('notesphere-theme', nextTheme);
                } catch (error) {
                    // The theme still applies for this page even when storage is unavailable.
                }
            }
        }

        let savedTheme = 'dark';
        try {
            savedTheme = localStorage.getItem('notesphere-theme') === 'light' ? 'light' : 'dark';
        } catch (error) {
            // Storage may be blocked; dark remains the default.
        }
        applyTheme(savedTheme);

        themeToggle?.addEventListener('click', () => {
            const currentTheme = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
            applyTheme(currentTheme === 'light' ? 'dark' : 'light', true);
        });

        function updateHeader() {
            if (header) {
                header.classList.toggle('is-scrolled', window.scrollY > 8);
            }
        }
        updateHeader();
        window.addEventListener('scroll', updateHeader, { passive: true });

        // Determine whether NoteSphere is already installed as a PWA.
        function isAppInstalled() {
            return window.matchMedia('(display-mode: standalone)').matches ||
                window.matchMedia('(display-mode: fullscreen)').matches ||
                window.navigator.standalone === true;
        }

        function isInstallDismissed() {
            try {
                return sessionStorage.getItem(INSTALL_DISMISSED_KEY) === 'true';
            } catch (error) {
                return false;
            }
        }

        function showInstallCard() {
            if (isAppInstalled() || isInstallDismissed()) {
                installCard.style.display = 'none';
                return;
            }
            installCard.style.display = 'flex';
        }

        function hideInstallCard(rememberChoice = false) {
            installCard.style.display = 'none';
            if (rememberChoice) {
                try {
                    sessionStorage.setItem(INSTALL_DISMISSED_KEY, 'true');
                } catch (error) {
                    // The card can still be hidden when storage is unavailable.
                }
            }
        }

        function openModal(modal) {
            previouslyFocusedElement = document.activeElement;
            modal.classList.add('show');
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            const firstButton = modal.querySelector('button');
            if (firstButton) {
                firstButton.focus();
            }
        }

        function closeModal(modal) {
            modal.classList.remove('show');
            modal.setAttribute('aria-hidden', 'true');
            if (!pwaGuideModal.classList.contains('show')) {
                document.body.style.overflow = '';
            }
            if (previouslyFocusedElement && typeof previouslyFocusedElement.focus === 'function') {
                previouslyFocusedElement.focus();
            }
        }

        function showPwaGuide() {
            openModal(pwaGuideModal);
        }

        function hidePwaGuide() {
            closeModal(pwaGuideModal);
            hideInstallCard(false);
        }

        // Keep these functions available to any existing inline event handlers.
        window.showPwaGuide = showPwaGuide;
        window.hidePwaGuide = hidePwaGuide;

        closePwaGuideBtn.addEventListener('click', hidePwaGuide);

        // Close a modal when the user clicks its backdrop.
        [pwaGuideModal].forEach((modal) => {
            modal.addEventListener('click', (event) => {
                if (event.target !== modal) {
                    return;
                }
                hidePwaGuide();
            });
        });

        // Allow Escape to close open modals.
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }
            if (pwaGuideModal.classList.contains('show')) {
                hidePwaGuide();
            }
        });

        // Browser-controlled PWA installation prompt (where supported).
        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            deferredPrompt = event;
            showInstallCard();
        });

        window.addEventListener('appinstalled', () => {
            deferredPrompt = null;
            hideInstallCard(false);
        });

        installBtn.addEventListener('click', async () => {
            if (isAppInstalled()) {
                hideInstallCard(false);
                return;
            }
            if (!deferredPrompt) {
                showPwaGuide();
                return;
            }
            installBtn.disabled = true;
            try {
                deferredPrompt.prompt();
                const choice = await deferredPrompt.userChoice;
                if (choice && choice.outcome === 'accepted') {
                    hideInstallCard(false);
                }
                // The browser prompt can only be used once.
                deferredPrompt = null;
                if (!isAppInstalled() && !isInstallDismissed()) {
                    installBtn.disabled = false;
                }
            } catch (error) {
                console.error('NoteSphere installation prompt failed:', error);
                deferredPrompt = null;
                showPwaGuide();
            } finally {
                installBtn.disabled = false;
            }
        });

        installCloseBtn.addEventListener('click', () => {
            hideInstallCard(true);
        });

        // Hide the card when launched as an installed app.
        const displayMode = window.matchMedia('(display-mode: standalone)');
        if (typeof displayMode.addEventListener === 'function') {
            displayMode.addEventListener('change', () => {
                if (isAppInstalled()) {
                    hideInstallCard(false);
                }
            });
        }

        // Show a fallback installation suggestion on browsers that do not
        // dispatch beforeinstallprompt, unless already installed or dismissed.
        window.addEventListener('load', () => {
            if (isIOS && !isAppInstalled()) {
                const cardText = installCard.querySelector('.pwa-card-text p');
                if (cardText) {
                    cardText.textContent = 'In Safari, tap Share, then choose Add to Home Screen.';
                }
                installBtn.textContent = 'How to install';
            }
            if (!isAppInstalled() && !isInstallDismissed()) {
                window.setTimeout(showInstallCard, 1500);
            }
        });

        // Register the NoteSphere service worker.
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', async () => {
                try {
                    const registration = await navigator.serviceWorker.register(
                        BASE_PATH + 'sw.js',
                        { scope: BASE_PATH }
                    );
                    console.info('NoteSphere service worker registered successfully.', registration.scope);
                } catch (error) {
                    console.error('NoteSphere service worker registration failed:', error);
                }
            });
        }
    })();
    </script>
</body>
</html>
