<?php
// Signed-in users skip the public site and go straight to their workspace.
// The session is only loaded when a session cookie is actually present, so
// anonymous visitors keep the fast, database-free landing page.
if (!empty($_COOKIE['NOTESPHERESESSID'])) {
    require_once __DIR__ . '/../includes/db_config.php';

    if (isset($_SESSION['user_id'], $_SESSION['role'])) {
        $nsRole = (string) $_SESSION['role'];

        header(
            'Location: ' . ($nsRole === 'admin'
                ? '../admin/admin_landing.php'
                : '../dashboard/student_home.php'),
            true,
            302
        );
        exit;
    }
}

// Derive the app base from the current URL so the site also works when
// deployed at the domain root instead of a /NoteSphere subfolder.
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
$base = ($scriptDir === '/' || $scriptDir === '.') ? '' : rtrim(dirname($scriptDir), '/');
$year = date('Y');
require_once __DIR__ . '/../includes/site_url.php';

$canonical = ns_public_url('');
$ogImage = ns_public_url('assets/icon-512-maskable.png');
$ogDescription = 'NoteSphere — one academic workspace for shared class notes, messaging, and student support at Colegio de Montalban.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b0718">
    <meta name="description" content="NoteSphere — one academic workspace for shared class notes, messaging, and student support at Colegio de Montalban.">
    <meta name="application-name" content="NoteSphere">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NoteSphere">
    <title>NoteSphere | Colegio de Montalban</title>
    <link rel="canonical" href="<?= htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="robots" content="index, follow, max-image-preview:large">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="NoteSphere">
    <meta property="og:title" content="NoteSphere | Colegio de Montalban">
    <meta property="og:description" content="<?= htmlspecialchars($ogDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="NoteSphere | Colegio de Montalban">
    <meta name="twitter:description" content="<?= htmlspecialchars($ogDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <script type="application/ld+json">
        <?= json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => 'NoteSphere',
            'url' => $canonical,
            'description' => $ogDescription,
            'publisher' => [
                '@type' => 'EducationalOrganization',
                'name' => 'Colegio de Montalban'
            ]
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>
    </script>
    <link rel="manifest" href="<?= $base ?>/manifest.json">
    <link rel="icon" type="image/png" href="<?= $base ?>/assets/icon-512-maskable.png?v=8">
    <link rel="apple-touch-icon" href="<?= $base ?>/assets/icon-512-maskable.png?v=8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script>document.documentElement.classList.add('js');</script>
    <style>
        :root {
            --bg:#0b0718; --bg-soft:#130d28; --panel:rgba(255,255,255,.045);
            --panel-solid:#1a1233; --text:#faf7ff; --muted:#b9aed6; --muted-strong:#e4d9f7;
            --line:rgba(168,85,247,.22); --line-strong:rgba(236,72,153,.34);
            --grid:rgba(183,148,244,.055);
            --pink:#ec4899; --violet:#8b5cf6; --blue:#3b82f6;
            --primary:#8b5cf6; --accent:#a855f7;
            --gradient:linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);
            --glow:rgba(139,92,246,.28);
            --radius:18px; --radius-sm:12px; --container:1180px;
            --font:'Plus Jakarta Sans',system-ui,sans-serif;
            --shadow:0 12px 32px rgba(5,2,16,.42);
        }
        [data-theme="light"] {
            --bg:#f8f5ff; --bg-soft:#f1ebfb; --panel:#ffffff;
            --panel-solid:#ffffff; --text:#1b1533; --muted:#66617f; --muted-strong:#453e63;
            --line:rgba(124,58,237,.14); --line-strong:rgba(124,58,237,.24);
            --grid:rgba(124,58,237,.05); --glow:rgba(124,58,237,.16);
            --pink:#db2777; --violet:#7c3aed; --blue:#2563eb;
            --primary:#7c3aed; --accent:#7c3aed;
            --gradient:linear-gradient(120deg,#7c3aed 0%,#db2777 52%,#2563eb 100%);
            --shadow:0 10px 28px rgba(76,29,149,.10);
        }
        [data-theme="dark"] {
            --bg:#0b0718; --bg-soft:#130d28; --panel:rgba(255,255,255,.045);
            --panel-solid:#1a1233; --text:#faf7ff; --muted:#b9aed6; --muted-strong:#e4d9f7;
            --line:rgba(168,85,247,.22); --line-strong:rgba(236,72,153,.34);
            --grid:rgba(183,148,244,.055);
            --pink:#ec4899; --violet:#8b5cf6; --blue:#3b82f6;
            --primary:#8b5cf6; --accent:#a855f7;
            --gradient:linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);
            --glow:rgba(139,92,246,.28);
            --shadow:0 12px 32px rgba(5,2,16,.42);
        }
        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth}
        body{min-height:100vh;background:var(--bg);color:var(--text);font-family:var(--font);line-height:1.6;overflow-x:hidden;position:relative;transition:background .3s ease,color .3s ease}
        ::selection{background:rgba(236,72,153,.38);color:#ffffff}
        a{color:inherit}
        :focus-visible{outline:2px solid var(--violet);outline-offset:3px;border-radius:6px}
        ::-webkit-scrollbar{width:11px;height:11px}
        ::-webkit-scrollbar-track{background:var(--bg-soft)}
        ::-webkit-scrollbar-thumb{background:var(--line-strong);border-radius:99px;border:3px solid var(--bg-soft)}
        ::-webkit-scrollbar-thumb:hover{background:var(--violet)}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:100;padding:10px 16px;border-radius:10px;background:var(--panel-solid);color:var(--text);font-size:.85rem;font-weight:700;text-decoration:none;transition:top .2s ease}
        .skip-link:focus{top:12px}
        .ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--grid) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--grid) 0 1px,transparent 1px 36px);mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .ambient::after{content:'';position:absolute;top:-22%;left:50%;width:min(1100px,120vw);height:640px;transform:translateX(-50%);background:radial-gradient(circle at 28% 38%,rgba(139,92,246,.24),transparent 60%),radial-gradient(circle at 68% 28%,rgba(236,72,153,.18),transparent 58%),radial-gradient(circle at 52% 72%,rgba(59,130,246,.14),transparent 62%);filter:blur(6px)}
        .container{width:calc(100% - 48px);max-width:var(--container);margin-inline:auto}
        main{position:relative;z-index:2}
        section[id]{scroll-margin-top:84px}

        /* Header */
        .site-header{position:sticky;top:0;z-index:50;border-bottom:1px solid transparent;transition:background .25s ease,border-color .25s ease,box-shadow .25s ease}
        .site-header.is-scrolled{background:rgba(11,7,24,.94);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-bottom-color:var(--line);box-shadow:0 8px 25px rgba(0,0,0,.22)}
        [data-theme="light"] .site-header.is-scrolled{background:rgba(248,245,255,.95)}
        .header-inner{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:74px}
        .brand{display:inline-flex;align-items:center;gap:11px;text-decoration:none;color:var(--text);flex-shrink:0}
        .brand img{width:38px;height:38px;filter:drop-shadow(0 5px 12px var(--glow))}
        .brand strong{font-size:1.05rem;font-weight:800;letter-spacing:-.03em}
        .brand small{display:block;color:var(--muted);font-size:.58rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;line-height:1.2}
        .nav{display:flex;align-items:center;gap:4px}
        .nav a{padding:9px 13px;border-radius:10px;color:var(--muted-strong);font-size:.84rem;font-weight:600;text-decoration:none;transition:color .2s ease,background .2s ease}
        .nav a:hover{color:var(--text);background:var(--panel)}
        .nav-actions{display:flex;align-items:center;gap:8px}
        .nav-auth{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:0 15px;border:1px solid var(--line);border-radius:10px;font-family:inherit;font-size:.8rem;font-weight:800;text-decoration:none;white-space:nowrap;transition:color .2s ease,border-color .2s ease,background .2s ease}
        .nav-auth-login{background:transparent;color:var(--text)}
        .nav-auth-login:hover{border-color:var(--accent);color:var(--accent)}
        .nav-auth-register{background:var(--gradient);border-color:transparent;color:#ffffff}
        .nav-auth-register:hover{filter:brightness(1.1)}
        .nav-mobile-auth{display:none}
        .icon-btn{display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 12px;border:1px solid var(--line);border-radius:10px;background:var(--panel);color:var(--muted-strong);font-family:inherit;font-size:.78rem;font-weight:700;cursor:pointer;transition:color .2s ease,border-color .2s ease,background .2s ease}
        .icon-btn:hover{color:var(--accent);border-color:var(--accent);background:transparent}
        .icon-btn svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
        .nav-toggle{display:none}

        /* Shared */
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;min-height:48px;padding:12px 22px;border:1px solid transparent;border-radius:10px;font-family:inherit;font-size:.85rem;font-weight:800;cursor:pointer;text-decoration:none;transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease,background .2s ease,filter .2s ease}
        .btn:hover{transform:translateY(-1px)}
        .btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}
        .btn-primary{background:var(--gradient);color:#ffffff;box-shadow:0 8px 25px var(--glow)}
        .btn-primary:hover{filter:brightness(1.1)}
        .section{padding:100px 0}
        .section-alt{border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:var(--bg-soft)}
        .section-head{max-width:700px;margin:0 auto 46px;text-align:center}
        .section-head h2{margin:0 0 14px;font-size:clamp(1.9rem,3.6vw,3.05rem);font-weight:800;letter-spacing:-.045em;line-height:1.1}
        .section-head p{max-width:620px;margin:0 auto;color:var(--muted);font-size:.94rem;line-height:1.75}
        .reveal{opacity:1;transform:none}
        .js .reveal{opacity:1;transform:none}

        /* Hero */
        .hero{padding:104px 0 48px;text-align:center}
        .hero h1{margin:0 auto 22px;max-width:900px;font-size:clamp(2.7rem,5.6vw,4.8rem);font-weight:800;letter-spacing:-.055em;line-height:1.02}
        .hero-lead{max-width:620px;margin:0 auto;color:var(--muted-strong);font-size:1.02rem;line-height:1.75}
        .hero-note{margin-top:26px;color:var(--muted);font-size:.8rem;font-weight:600}
        .hero-note span{display:inline-block;width:7px;height:7px;margin-right:9px;border-radius:50%;background:var(--pink);vertical-align:middle}

        /* Features: intro + stacked rows */
        .feature-layout{display:grid;grid-template-columns:minmax(0,.85fr) minmax(0,1.15fr);gap:56px;align-items:start}
        .feature-intro{position:sticky;top:120px}
        .feature-intro h2{font-size:clamp(1.9rem,3.4vw,2.8rem);font-weight:800;letter-spacing:-.045em;line-height:1.1;margin-bottom:18px}
        .feature-intro p{max-width:42ch;color:var(--muted);font-size:.95rem;line-height:1.75}
        .feature-intro .feature-count{display:block;margin-top:26px;padding-top:20px;border-top:1px solid var(--line);color:var(--muted-strong);font-size:.8rem;font-weight:700}
        .feature-list{display:grid;gap:12px}
        .feature-row{overflow:hidden;padding:0 22px;border:1px solid var(--line);border-radius:var(--radius);background:var(--panel);transition:border-color .2s ease,box-shadow .2s ease,transform .2s ease}
        .feature-row:hover,.feature-row[open]{border-color:var(--accent);box-shadow:var(--shadow);transform:translateY(-2px)}
        .feature-row summary{display:flex;align-items:center;gap:16px;min-height:84px;list-style:none;cursor:pointer}
        .feature-row summary::-webkit-details-marker{display:none}
        .feature-icon{display:grid;place-items:center;width:44px;height:44px;flex-shrink:0;border:1px solid var(--line-strong);border-radius:12px;background:rgba(139,92,246,.12);color:var(--accent)}
        .feature-icon svg{width:22px;height:22px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .feature-title{flex:1;font-size:1.02rem;font-weight:800;letter-spacing:-.025em;line-height:1.3}
        .chevron{width:16px;height:16px;flex-shrink:0;color:var(--violet);transition:transform .25s ease}
        .feature-row[open] .chevron{transform:rotate(180deg)}
        .feature-body{padding:0 0 22px 60px}
        .feature-body p{color:var(--muted);font-size:.86rem;line-height:1.7}
        .feature-body ol{margin-top:12px;padding-left:20px;color:var(--muted-strong);font-size:.8rem;line-height:1.8}
        .feature-body ol li::marker{color:var(--pink);font-weight:800}

        /* Roles */
        .role-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:stretch}
        .role-card{display:flex;flex-direction:column;padding:28px 26px;border:1px solid var(--line);border-radius:var(--radius);background:var(--panel);transition:transform .25s ease,border-color .25s ease}
        .role-card:hover{transform:translateY(-2px);border-color:var(--accent)}
        .role-card-top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:22px}
        .role-avatar{display:grid;place-items:center;width:48px;height:48px;border:1px solid var(--line-strong);border-radius:12px;background:rgba(139,92,246,.12)}
        .role-avatar svg{width:23px;height:23px;fill:none;stroke:var(--accent);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .role-badge{padding:5px 10px;border:1px solid var(--line);border-radius:999px;color:var(--muted-strong);font-size:.58rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;white-space:nowrap}
        .role-badge-lock{border-color:var(--line);background:transparent;color:var(--muted-strong)}
        .role-card h3{margin-bottom:11px;font-size:1.35rem;font-weight:800;letter-spacing:-.035em}
        .role-description{min-height:78px;margin-bottom:19px;color:var(--muted);font-size:.84rem;line-height:1.7}
        .role-list{display:grid;gap:10px;margin-bottom:4px;list-style:none}
        .role-list li{position:relative;padding-left:23px;color:var(--muted-strong);font-size:.78rem;line-height:1.55}
        .role-list li::before{content:"\2713";position:absolute;top:0;left:0;color:var(--accent);font-size:.76rem;font-weight:800}

        /* Install */
        .install-card{max-width:640px;margin-inline:auto;text-align:center;padding:38px;border:1px solid var(--line);border-radius:18px;background:var(--panel);box-shadow:var(--shadow)}
        .install-card h2{margin:0 0 12px;font-size:clamp(1.6rem,3vw,2.3rem);font-weight:800;letter-spacing:-.04em;line-height:1.15}
        .install-card p{color:var(--muted);font-size:.9rem;line-height:1.75}
        .platform-list{display:flex;justify-content:center;flex-wrap:wrap;gap:10px;margin:24px 0 4px}
        .platform{display:inline-flex;align-items:center;gap:8px;padding:8px 13px;border:1px solid var(--line);border-radius:999px;background:var(--panel);color:var(--text);font-size:.76rem;font-weight:700;white-space:nowrap}
        .platform svg{width:15px;height:15px;flex-shrink:0;fill:none;stroke:var(--violet);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .platform small{color:var(--muted);font-size:.7rem;font-weight:600}
        .install-actions{display:flex;align-items:center;justify-content:center;gap:14px;flex-wrap:wrap;margin-top:22px}
        .install-status{min-height:1.3em;margin-top:12px;color:var(--muted);font-size:.8rem}
        .install-status.is-ready{color:var(--muted-strong)}

        /* Footer */
        .site-footer{border-top:1px solid var(--line);background:var(--bg-soft)}
        .footer-inner{display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap;padding:28px 0;color:var(--muted);font-size:.84rem}
        .brand-mini{display:inline-flex;align-items:center;gap:9px;text-decoration:none;color:var(--text)}
        .brand-mini img{width:30px;height:30px;border-radius:8px}
        .brand-mini strong{font-size:.95rem;font-weight:800}
        .footer-link{color:var(--muted-strong);text-decoration:none;font-weight:600}
        .footer-link:hover{color:var(--pink)}

        @media (max-width:940px){
            .nav-toggle{display:inline-flex}
            .nav-actions .nav-auth-register{display:none}
            .nav{position:absolute;top:100%;left:16px;right:16px;display:none;flex-direction:column;align-items:stretch;gap:2px;padding:12px;border:1px solid var(--line);border-radius:18px;background:var(--panel-solid);box-shadow:var(--shadow)}
            .nav.is-open{display:flex}
            .nav a{padding:12px 14px;font-size:.9rem}
            .feature-layout{grid-template-columns:1fr;gap:30px}
            .feature-intro{position:static}
            .feature-intro p{max-width:65ch}
            .role-grid{grid-template-columns:1fr}
            .role-description{min-height:0}
            .install-card{padding:28px}
        }
        @media (max-width:640px){
            .container{width:calc(100% - 36px)}
            .hero{padding-top:70px}
            .section{padding:76px 0}
            .theme-toggle-label{display:none}
            .icon-btn{padding:0 11px}
            .nav-auth{min-height:38px;padding:0 12px;font-size:.75rem}
            .feature-row{padding:0 16px}
            .feature-body{padding-left:0}
            .install-card{padding:24px 18px}
        }
        @media (max-width:560px){
            .nav .nav-mobile-auth{display:none}
            .nav-actions .nav-auth-login{display:inline-flex;min-height:38px;padding:0 14px;font-size:.78rem}
        }
        @media (prefers-reduced-motion:reduce){
            html{scroll-behavior:auto}
            *,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}
            .js .reveal{opacity:1;transform:none}
        }
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
    <a class="skip-link" href="#main">Skip to content</a>
    <div class="ambient" aria-hidden="true"></div>

    <header class="site-header" id="siteHeader">
        <div class="container header-inner">
            <a class="brand" href="<?= $base ?>/website/index.php" aria-label="NoteSphere home">
                <img src="<?= $base ?>/assets/icon-512-maskable.png?v=8" alt="" width="38" height="38">
                <span><strong>NoteSphere</strong><small>Colegio de Montalban</small></span>
            </a>
            <nav class="nav" id="navLinks" aria-label="Main navigation">
                <a href="#features">Features</a>
                <a href="#roles">For everyone</a>
                <a href="#install">Install</a>
                <a class="nav-auth nav-auth-login nav-mobile-auth" href="../auth/login.php">Log in</a>
                <a class="nav-auth nav-auth-register nav-mobile-auth" href="../auth/register.php">Register</a>
            </nav>
            <div class="nav-actions">
                <a class="nav-auth nav-auth-login" href="../auth/login.php">Log in</a>
                <a class="nav-auth nav-auth-register" href="../auth/register.php">Register</a>
                <button class="icon-btn" id="themeToggle" type="button" aria-label="Switch to light mode" title="Switch to light mode">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg>
                    <span class="theme-toggle-label">Light mode</span>
                </button>
                <button class="icon-btn nav-toggle" id="navToggle" type="button" aria-label="Open navigation menu" aria-expanded="false" aria-controls="navLinks">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"></path></svg>
                </button>
            </div>
        </div>
    </header>

    <main id="main">
        <section class="hero">
            <div class="container">
                <h1>Your academic workspace, all in one sphere.</h1>
                <p class="hero-lead">NoteSphere brings shared class notes, messaging, and student support together for the Colegio de Montalban community.</p>
                <p class="hero-note"><span aria-hidden="true"></span>Installable as a PWA — access your notes anytime, on any device.</p>
            </div>
        </section>

        <section class="section" id="features">
            <div class="container">
                <div class="feature-layout">
                    <div class="feature-intro reveal">
                        <h2>Everything you need, in one place.</h2>
                        <p>From finding a reviewer to asking a question, each part of NoteSphere is built around how students actually study together.</p>
                        <span class="feature-count">Four ways to learn together</span>
                    </div>
                    <div class="feature-list">
                        <details class="feature-row reveal">
                            <summary>
                                <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"></path><polyline points="14 3 14 7 18 7"></polyline></svg></span>
                                <span class="feature-title">Notes worth sharing</span>
                                <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                            </summary>
                            <div class="feature-body">
                                <p>Upload, review, preview, download, and rate approved study notes.</p>
                                <ol>
                                    <li>Go to View Notes and choose your institute — ICS, ITE, or IBE.</li>
                                    <li>Share a note with a title, description, and file.</li>
                                    <li>An admin reviews it before it becomes visible to everyone.</li>
                                    <li>Browse, preview, download, and rate notes that are approved.</li>
                                </ol>
                            </div>
                        </details>
                        <details class="feature-row reveal">
                            <summary>
                                <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg></span>
                                <span class="feature-title">Messaging</span>
                                <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                            </summary>
                            <div class="feature-body">
                                <p>Direct and group conversations, with file attachments when you need them.</p>
                                <ol>
                                    <li>Open Messages from your dashboard.</li>
                                    <li>Start a direct chat or join a group conversation.</li>
                                    <li>Send text and share attachments.</li>
                                </ol>
                            </div>
                        </details>
                        <details class="feature-row reveal">
                            <summary>
                                <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg></span>
                                <span class="feature-title">Help board</span>
                                <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                            </summary>
                            <div class="feature-body">
                                <p>Ask a question and get notified when someone replies.</p>
                                <ol>
                                    <li>Post your question on the Help Board.</li>
                                    <li>Other students can reply with answers.</li>
                                    <li>Mark your question resolved when you're done.</li>
                                </ol>
                            </div>
                        </details>
                        <details class="feature-row reveal">
                            <summary>
                                <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"></path><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"></path></svg></span>
                                <span class="feature-title">Your academic profile</span>
                                <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                            </summary>
                            <div class="feature-body">
                                <p>Your institute and account details follow you across every part of the system.</p>
                                <ol>
                                    <li>Register with your name, institute, email, and CDM ID.</li>
                                    <li>Verify your email with a one-time code.</li>
                                    <li>Update your display and notification settings any time.</li>
                                </ol>
                            </div>
                        </details>
                    </div>
                </div>
            </div>
        </section>

        <section class="section section-alt" id="roles">
            <div class="container">
                <div class="section-head reveal">
                    <h2>Built for every role.</h2>
                    <p>Students use NoteSphere on any device. Administrators manage the system on desktop.</p>
                </div>
                <div class="role-grid">
                    <article class="role-card reveal">
                        <div class="role-card-top">
                            <span class="role-avatar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg></span>
                            <span class="role-badge">Any device</span>
                        </div>
                        <h3>Student</h3>
                        <p class="role-description">Access notes, messaging, and the Help Board on the go or on desktop.</p>
                        <ul class="role-list"><li>Browse and rate notes</li><li>Message other users</li><li>Ask on the Help Board</li></ul>
                    </article>
                    <article class="role-card reveal">
                        <div class="role-card-top">
                            <span class="role-avatar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg></span>
                            <span class="role-badge role-badge-lock">Desktop only</span>
                        </div>
                        <h3>Administrator</h3>
                        <p class="role-description">Full control over accounts, content, and moderation.</p>
                        <ul class="role-list"><li>Manage accounts</li><li>Approve content</li><li>Moderate the board</li></ul>
                    </article>
                </div>
            </div>
        </section>

        <section class="section" id="install">
            <div class="container">
                <div class="install-card reveal">
                    <h2>Use NoteSphere like an app.</h2>
                    <p>Install it on your phone or computer for quick access — no app store needed. Your notes stay a tap away.</p>
                    <div class="platform-list" aria-label="Supported platforms">
                        <span class="platform"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="3" width="12" height="18" rx="2"></rect><path d="M11 18h2"></path></svg>Android <small>Chrome</small></span>
                        <span class="platform"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="2"></rect><path d="M11 18h2"></path></svg>iPhone / iPad <small>Safari</small></span>
                        <span class="platform"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="13" rx="2"></rect><path d="M8 21h8M12 17v4"></path></svg>Windows <small>Chrome / Edge</small></span>
                        <span class="platform"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 12a4 4 0 0 0 4-4 4 4 0 0 0-4-4 4 4 0 0 0-3.5 2M9 20a5 5 0 0 1-5-5 5 5 0 0 1 5-5h1a4 4 0 0 1 4 4 4 4 0 0 1-4 4H9z"></path></svg>macOS <small>Chrome / Edge</small></span>
                    </div>
                    <div class="install-actions">
                        <button class="btn btn-primary" id="installAppBtn" type="button">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M4 20h16"></path></svg>
                            <span id="installBtnLabel">Install app</span>
                        </button>
                    </div>
                    <p class="install-status" id="installStatus" role="status" aria-live="polite">One tap and you're all set.</p>
                </div>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="container footer-inner">
            <a class="brand-mini" href="<?= $base ?>/website/index.php"><img src="<?= $base ?>/assets/icon-512-maskable.png?v=8" alt="" width="30" height="30"><strong>NoteSphere</strong></a>
            <span>&copy; <?= $year ?> NoteSphere &middot; Colegio de Montalban</span>
            <a class="footer-link" href="#main">Back to top ↑</a>
        </div>
    </footer>

    <script src="<?= $base ?>/website/script.js" defer></script>
</body>
</html>
