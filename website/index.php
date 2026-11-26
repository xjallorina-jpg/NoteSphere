<?php
// Derive the app base from the current URL so the site also works when
// deployed at the domain root instead of a /NoteSphere subfolder.
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
$base = ($scriptDir === '/' || $scriptDir === '.') ? '' : rtrim(dirname($scriptDir), '/');
$year = date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#080713">
    <meta name="description" content="NoteSphere — one academic workspace for class notes, announcements, messaging, and student support at Colegio de Montalban.">
    <meta name="application-name" content="NoteSphere">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NoteSphere">
    <title>NoteSphere | Colegio de Montalban</title>
    <link rel="manifest" href="<?= $base ?>/manifest.json">
    <link rel="icon" type="image/png" href="<?= $base ?>/assets/icon-512-maskable.png?v=8">
    <link rel="apple-touch-icon" href="<?= $base ?>/assets/icon-512-maskable.png?v=8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script>document.documentElement.classList.add('js');</script>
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
        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth}
        body{min-height:100vh;background:var(--bg);color:var(--text);font-family:var(--font);line-height:1.6;overflow-x:hidden;position:relative;transition:background .3s ease,color .3s ease}
        a{color:inherit}
        :focus-visible{outline:2px solid var(--violet);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:100;padding:10px 16px;border-radius:10px;background:var(--panel-solid);color:var(--text);font-size:.85rem;font-weight:700;text-decoration:none;transition:top .2s ease}
        .skip-link:focus{top:12px}
        .ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--grid) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--grid) 0 1px,transparent 1px 36px);mask-image:linear-gradient(to bottom,black,transparent 85%)}
        .ambient::after{content:'';position:absolute;inset:0;background:radial-gradient(circle at 50% -5%,rgba(160,107,255,.14),transparent 55%)}
        .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.38;animation:float 10s ease-in-out infinite}
        .blob.b1{width:420px;height:420px;background:#e33d92;top:-140px;left:-110px}
        .blob.b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.32}
        .blob.b3{width:300px;height:300px;background:#8b5cf6;top:44%;left:58%;animation-delay:5s;opacity:.26}
        [data-theme="light"] .blob{opacity:.2}
        @keyframes float{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}
        .container{width:calc(100% - 48px);max-width:var(--container);margin-inline:auto}
        main{position:relative;z-index:2}
        section[id]{scroll-margin-top:84px}

        /* Header + navigation */
        .site-header{position:sticky;top:0;z-index:50;border-bottom:1px solid transparent;transition:background .25s ease,border-color .25s ease,box-shadow .25s ease}
        .site-header.is-scrolled{background:rgba(8,7,19,.82);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-bottom-color:var(--line);box-shadow:0 12px 34px rgba(0,0,0,.2)}
        [data-theme="light"] .site-header.is-scrolled{background:rgba(247,245,255,.85)}
        .header-inner{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:74px}
        .brand{display:inline-flex;align-items:center;gap:11px;text-decoration:none;color:var(--text);flex-shrink:0}
        .brand img{width:38px;height:38px;filter:drop-shadow(0 5px 12px var(--glow))}
        .brand strong{font-size:1.05rem;font-weight:800;letter-spacing:-.03em}
        .brand small{display:block;color:var(--muted);font-size:.58rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;line-height:1.2}
        .nav{display:flex;align-items:center;gap:4px}
        .nav a{padding:9px 13px;border-radius:10px;color:var(--muted-strong);font-size:.84rem;font-weight:600;text-decoration:none;transition:color .2s ease,background .2s ease}
        .nav a:hover{color:var(--text);background:var(--panel)}
        .nav-actions{display:flex;align-items:center;gap:9px}
        .icon-btn{display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:0 12px;border:1px solid var(--line);border-radius:11px;background:var(--panel);color:var(--muted-strong);font-family:inherit;font-size:.78rem;font-weight:700;cursor:pointer;transition:color .2s ease,border-color .2s ease,background .2s ease}
        .icon-btn:hover{color:var(--text);border-color:var(--line-strong);background:rgba(160,107,255,.1)}
        .icon-btn svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
        .nav-toggle{display:none}

        /* Shared UI */
        .eyebrow{display:inline-flex;align-items:center;gap:9px;padding:7px 13px;border:1px solid var(--line);border-radius:999px;background:var(--panel);color:var(--muted-strong);font-size:.66rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
        .eyebrow-dot{width:7px;height:7px;border-radius:50%;background:var(--pink);box-shadow:0 0 0 4px rgba(255,110,180,.14)}
        .gradient-text{background:var(--gradient);-webkit-background-clip:text;background-clip:text;color:transparent}
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;min-height:52px;padding:14px 24px;border:1px solid transparent;border-radius:13px;font-family:inherit;font-size:.88rem;font-weight:800;cursor:pointer;text-decoration:none;transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease,background .2s ease,filter .2s ease}
        .btn:hover{transform:translateY(-2px)}
        .btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}
        .btn-primary{background:var(--gradient);color:#160a24;box-shadow:0 14px 38px var(--glow)}
        .btn-primary:hover{filter:brightness(1.08);box-shadow:0 18px 46px rgba(160,107,255,.45)}
        .section{padding:100px 0}
        .section-alt{border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:var(--bg-soft)}
        .section-head{max-width:700px;margin:0 auto 46px;text-align:center}
        .section-head h2{margin:18px 0 14px;font-size:clamp(1.9rem,3.6vw,3.05rem);font-weight:800;letter-spacing:-.045em;line-height:1.1}
        .section-head p{max-width:620px;margin:0 auto;color:var(--muted);font-size:.94rem;line-height:1.75}
        .reveal{opacity:1;transform:none}
        .js .reveal{opacity:0;transform:translateY(20px);transition:opacity .65s ease,transform .65s ease}
        .js .reveal.is-visible{opacity:1;transform:none}

        /* Hero */
        .hero{padding:96px 0 40px;text-align:center}
        .hero h1{margin:24px auto 22px;max-width:880px;font-size:clamp(2.7rem,5.6vw,4.8rem);font-weight:800;letter-spacing:-.055em;line-height:1.02}
        .hero-lead{max-width:600px;margin:0 auto 32px;color:var(--muted-strong);font-size:1.02rem;line-height:1.75}
        .hero-actions{display:flex;justify-content:center;align-items:center;gap:12px;flex-wrap:wrap}
        .hero-note{margin-top:16px;color:var(--muted);font-size:.8rem}
        .trust-row{display:flex;justify-content:center;gap:38px;flex-wrap:wrap;margin:52px auto 0}
        .trust-row div{min-width:100px}
        .trust-row strong{display:block;font-size:1.6rem;font-weight:800;letter-spacing:-.04em;line-height:1.2}
        .trust-row span{color:var(--muted);font-size:.74rem;font-weight:600;letter-spacing:.06em;text-transform:uppercase}

        /* Features */
        .feature-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px}
        .feature-card{position:relative;overflow:hidden;padding:26px 24px;border:1px solid var(--line);border-radius:var(--radius);background:var(--panel);transition:transform .25s ease,border-color .25s ease,background .25s ease,box-shadow .25s ease}
        .feature-card:hover,.feature-card[open]{border-color:rgba(160,107,255,.42);background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.1),transparent 62%),var(--panel);transform:translateY(-4px);box-shadow:var(--shadow)}
        .feature-card summary{display:flex;flex-direction:column;align-items:center;gap:14px;list-style:none;cursor:pointer;text-align:center}
        .feature-card summary::-webkit-details-marker{display:none}
        .feature-icon{display:grid;place-items:center;width:52px;height:52px;border:1px solid rgba(255,110,180,.28);border-radius:15px;background:linear-gradient(140deg,rgba(255,110,180,.14),rgba(76,201,255,.1));color:var(--pink)}
        .feature-icon svg{width:24px;height:24px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .feature-title{font-size:1.02rem;font-weight:800;letter-spacing:-.025em;line-height:1.3}
        .feature-card p{margin-top:16px;color:var(--muted);font-size:.84rem;line-height:1.7}
        .feature-card ol{margin-top:12px;padding-left:20px;color:var(--muted-strong);font-size:.8rem;line-height:1.75;text-align:left}
        .feature-card ol li::marker{color:var(--pink);font-weight:800}
        .chevron{width:16px;height:16px;color:var(--violet);transition:transform .25s ease}
        .feature-card[open] .chevron{transform:rotate(180deg)}
        .hint{display:block;margin-top:4px;color:var(--muted);font-size:.68rem;font-weight:600}
        .feature-card[open] .hint{display:none}

        /* Roles */
        .role-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;align-items:stretch}
        .role-card{display:flex;flex-direction:column;padding:28px 26px;border:1px solid var(--line);border-radius:var(--radius);background:var(--panel);transition:transform .25s ease,border-color .25s ease}
        .role-card:hover{transform:translateY(-4px);border-color:rgba(76,201,255,.4)}
        .role-card-featured{border-color:rgba(160,107,255,.42);background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.14),transparent 58%),var(--panel);box-shadow:var(--shadow)}
        .role-card-top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:22px}
        .role-avatar{display:grid;place-items:center;width:48px;height:48px;border:1px solid var(--line);border-radius:14px;background:linear-gradient(140deg,rgba(255,110,180,.12),rgba(76,201,255,.1))}
        .role-avatar svg{width:23px;height:23px;fill:none;stroke:var(--violet);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
        .role-badge{padding:5px 10px;border:1px solid var(--line);border-radius:999px;color:var(--muted-strong);font-size:.58rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;white-space:nowrap}
        .role-badge-lock{border-color:rgba(255,110,180,.32);background:rgba(255,110,180,.09);color:var(--pink)}
        .role-card h3{margin-bottom:11px;font-size:1.35rem;font-weight:800;letter-spacing:-.035em}
        .role-description{min-height:78px;margin-bottom:19px;color:var(--muted);font-size:.84rem;line-height:1.7}
        .role-list{display:grid;gap:10px;margin-bottom:4px;list-style:none}
        .role-list li{position:relative;padding-left:23px;color:var(--muted-strong);font-size:.78rem;line-height:1.55}
        .role-list li::before{content:"\2713";position:absolute;top:0;left:0;background:var(--gradient);-webkit-background-clip:text;background-clip:text;color:transparent;font-size:.76rem;font-weight:800}

        /* Install */
        .install-card{max-width:640px;margin-inline:auto;text-align:center;padding:38px;border:1px solid rgba(160,107,255,.3);border-radius:28px;background:radial-gradient(circle at 15% 10%,rgba(255,110,180,.12),transparent 45%),radial-gradient(circle at 85% 90%,rgba(76,201,255,.12),transparent 45%),var(--panel);box-shadow:var(--shadow)}
        .install-card h2{margin:16px 0 12px;font-size:clamp(1.6rem,3vw,2.3rem);font-weight:800;letter-spacing:-.04em;line-height:1.15}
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
            .nav{position:absolute;top:100%;left:16px;right:16px;display:none;flex-direction:column;align-items:stretch;gap:2px;padding:12px;border:1px solid var(--line);border-radius:18px;background:var(--panel-solid);box-shadow:var(--shadow)}
            .nav.is-open{display:flex}
            .nav a{padding:12px 14px;font-size:.9rem}
            .role-grid{grid-template-columns:1fr}
            .role-description{min-height:0}
            .install-card{padding:28px}
        }
        @media (max-width:640px){
            .container{width:calc(100% - 36px)}
            .hero{padding-top:70px}
            .section{padding:76px 0}
            .trust-row{gap:22px}
            .theme-toggle-label{display:none}
            .icon-btn{padding:0 11px}
            .hero-actions .btn{width:100%;max-width:340px}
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
    <div class="ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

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
            </nav>
            <div class="nav-actions">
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
                <span class="eyebrow"><span class="eyebrow-dot"></span>Academic Workspace</span>
                <h1>Your academic workspace, <span class="gradient-text">all in one sphere.</span></h1>
                <p class="hero-lead">NoteSphere brings class notes, professor announcements, messaging, and student support together for the Colegio de Montalban community.</p>
                <div class="hero-actions">
                    <a class="btn btn-primary" href="<?= $base ?>/portal.php">
                        Open System
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"></path></svg>
                    </a>
                </div>
                <p class="hero-note">📱 Installable as a PWA — access your notes anytime, on any device.</p>
                <div class="trust-row" aria-label="At a glance">
                    <div><strong class="gradient-text">5</strong><span>core features</span></div>
                    <div><strong class="gradient-text">3</strong><span>user roles</span></div>
                    <div><strong class="gradient-text">1</strong><span>shared space</span></div>
                </div>
            </div>
        </section>

        <section class="section" id="features">
            <div class="container">
                <div class="section-head reveal">
                    <span class="eyebrow"><span class="eyebrow-dot"></span>Core features</span>
                    <h2>Everything you need, <span class="gradient-text">in one place.</span></h2>
                    <p>Choose a feature to see what it does and how to use it, step by step.</p>
                </div>
                <div class="feature-grid">
                    <?php
                    $features = [
                        ['title'=>'Notes worth sharing','desc'=>'Upload, review, preview, download, and rate approved notes.','icon'=>'<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"></path><polyline points="14 3 14 7 18 7"></polyline>','steps'=>['Go to View Notes and choose your Institute.','Choose Upload, then fill in the title and description.','Submit your note for admin review.','Once approved, browse, preview, download and rate it.']],
                        ['title'=>'Announcements','desc'=>'Professors post important updates by course and section.','icon'=>'<path d="M3 11l18-5v12L3 13v-2z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path>','steps'=>['Your professor creates an announcement.','They select the institute, course, and section.','You get notified as soon as it is posted.','View it and dismiss it once you have read it.']],
                        ['title'=>'Messaging','desc'=>'Direct and group conversations with attachments.','icon'=>'<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>','steps'=>['Open Messages from the portal.','Start a direct chat or join a group conversation.','Send text messages and share attachments.']],
                        ['title'=>'Help board','desc'=>'Ask questions and get notified when someone replies.','icon'=>'<circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line>','steps'=>['Post your question on the Help Board.','Professors and peers can reply with answers.','Mark your question resolved when done.']],
                        ['title'=>'Feedback','desc'=>'Ratings and satisfaction feedback for admins.','icon'=>'<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>','steps'=>['Rate a note after reading it.','Submit the satisfaction survey.','Admins review the aggregated results.']],
                    ];
                    foreach ($features as $f): ?>
                    <details class="feature-card reveal">
                        <summary>
                            <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $f['icon'] ?></svg></span>
                            <span class="feature-title"><?= htmlspecialchars($f['title']) ?></span>
                            <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                            <span class="hint">Tap to see how it works</span>
                        </summary>
                        <p><?= htmlspecialchars($f['desc']) ?></p>
                        <ol><?php foreach ($f['steps'] as $s): ?><li><?= htmlspecialchars($s) ?></li><?php endforeach; ?></ol>
                    </details>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="section section-alt" id="roles">
            <div class="container">
                <div class="section-head reveal">
                    <span class="eyebrow"><span class="eyebrow-dot"></span>Role-based access</span>
                    <h2>Built for <span class="gradient-text">every role.</span></h2>
                    <p>Students can access notes on any device, professors on PC or mobile, and admins on desktop.</p>
                </div>
                <div class="role-grid">
                    <article class="role-card reveal">
                        <div class="role-card-top">
                            <span class="role-avatar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg></span>
                            <span class="role-badge">Any device</span>
                        </div>
                        <h3>Student</h3>
                        <p class="role-description">Access notes, announcements, and messaging on the go or on desktop.</p>
                        <ul class="role-list"><li>View announcements</li><li>Browse and rate notes</li><li>Message professors</li></ul>
                    </article>
                    <article class="role-card role-card-featured reveal">
                        <div class="role-card-top">
                            <span class="role-avatar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg></span>
                            <span class="role-badge">PC or mobile</span>
                        </div>
                        <h3>Professor</h3>
                        <p class="role-description">Publish and manage academic content for your classes.</p>
                        <ul class="role-list"><li>Publish announcements</li><li>Review submitted notes</li><li>Set deadlines</li></ul>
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
                    <div>
                        <span class="eyebrow"><span class="eyebrow-dot"></span>Take it with you</span>
                        <h2>Use NoteSphere like an <span class="gradient-text">app.</span></h2>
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
