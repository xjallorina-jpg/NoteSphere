<?php
// =========================================================
// NoteSphere - Admin Landing Page
// =========================================================

require_once __DIR__ . '/../includes/db_config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../auth/login.php');
    exit();
}

$adminFullName = trim((string)($_SESSION['full_name'] ?? 'Administrator'));
$adminFirstName = $adminFullName !== '' ? explode(' ', $adminFullName)[0] : 'Administrator';
unset($adminFullName);

$logoFile = dirname(__DIR__) . '/assets/icon-512-maskable.png';
$backgroundFile = dirname(__DIR__) . '/assets/bg.jpg';

$logoPath = '../assets/icon-512-maskable.png?v=8';
$dashboardPath = 'admin_dashboard.php';

$logoExists = file_exists($logoFile);
$backgroundExists = file_exists($backgroundFile);

if ($backgroundExists) {
    $bodyStyle = "background-image: linear-gradient(115deg, rgba(12,25,42,.90), rgba(18,42,54,.70)), url('../assets/bg.jpg');";
} else {
    $bodyStyle = "background-image: radial-gradient(circle at 80% 25%, rgba(145,190,170,.18), transparent 30%), linear-gradient(135deg, #101e31, #1a3043 60%, #24444c);";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#080713">
    <title>Admin Portal | NoteSphere</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script>
        (function () {
            try {
                if (localStorage.getItem('notesphere-theme') === 'light') {
                    document.documentElement.setAttribute('data-theme', 'light');
                }
            } catch (error) {}
        })();
    </script>

    <style>
        /* Same design tokens as the public website / portal */
        :root {
            --bg:#080713; --bg-soft:#0c0a1c; --panel:rgba(255,255,255,.035);
            --panel-solid:#14112a; --text:#f8f6ff; --muted:#a7a2c3; --muted-strong:#d8d3ec;
            --line:rgba(255,255,255,.10); --line-strong:rgba(255,255,255,.18);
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
            --glow:rgba(160,107,255,.18);
            --shadow:0 20px 50px rgba(70,40,140,.12);
        }

        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth}
        body{min-height:100vh;position:relative;overflow-x:hidden;color:var(--text);font-family:var(--font);line-height:1.6;-webkit-tap-highlight-color:transparent}
        a{color:inherit}
        :focus-visible{outline:2px solid var(--violet);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:100;padding:10px 16px;border-radius:10px;background:var(--panel-solid);color:var(--text);font-size:.85rem;font-weight:700;text-decoration:none;transition:top .2s ease}
        .skip-link:focus{top:12px}
        .container{width:calc(100% - 48px);max-width:var(--container);margin-inline:auto}
        .page{min-height:100vh;display:flex;flex-direction:column}

        /* Header */
        .site-header{position:sticky;top:0;z-index:50;border-bottom:1px solid transparent;transition:background .25s ease,border-color .25s ease,box-shadow .25s ease}
        .site-header.is-scrolled{background:rgba(8,7,19,.82);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-bottom-color:var(--line);box-shadow:0 12px 34px rgba(0,0,0,.2)}
        [data-theme="light"] .site-header.is-scrolled{background:rgba(247,245,255,.85)}
        .header-inner{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:74px}
        .brand{display:inline-flex;align-items:center;gap:11px;text-decoration:none;flex-shrink:0}
        .brand img{width:38px;height:38px;filter:drop-shadow(0 5px 12px var(--glow))}
        .brand-mark{display:grid;place-items:center;width:38px;height:38px;border:1px solid rgba(255,110,180,.28);border-radius:12px;background:linear-gradient(140deg,rgba(255,110,180,.14),rgba(76,201,255,.1));color:var(--pink);font-size:1rem;font-weight:800}
        .brand strong{display:block;font-size:1.05rem;font-weight:800;letter-spacing:-.03em;line-height:1.2}
        .brand small{display:block;color:var(--muted);font-size:.58rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;line-height:1.2}

        /* Shared UI */
        .eyebrow{display:inline-flex;align-items:center;gap:9px;padding:7px 13px;border:1px solid var(--line);border-radius:999px;background:var(--panel);color:var(--muted-strong);font-size:.66rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
        .eyebrow-dot{width:7px;height:7px;border-radius:50%;background:var(--pink);box-shadow:0 0 0 4px rgba(255,110,180,.14)}
        .gradient-text{background:var(--gradient);-webkit-background-clip:text;background-clip:text;color:transparent}

        /* Main layout */
        .main{position:relative;z-index:2;flex:1;width:100%;margin:0 auto;padding:64px 0 72px;display:grid;grid-template-columns:1.15fr .85fr;align-items:center;gap:56px}
        .hero h1{margin:22px 0 18px;max-width:680px;font-size:clamp(2.4rem,5vw,4.1rem);font-weight:800;letter-spacing:-.055em;line-height:1.05}
        .description{max-width:560px;color:var(--muted);font-size:.94rem;line-height:1.8}

        /* Logo / action panel */
        .logo-panel{position:relative;overflow:hidden;width:100%;max-width:420px;justify-self:end;padding:34px 30px;text-align:center;border:1px solid rgba(160,107,255,.3);border-radius:28px;background:radial-gradient(circle at 15% 10%,rgba(255,110,180,.12),transparent 45%),radial-gradient(circle at 85% 90%,rgba(76,201,255,.12),transparent 45%),var(--panel-solid);box-shadow:var(--shadow);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px)}
        .panel-badge{margin-bottom:20px}
        .logo-frame{width:180px;height:180px;margin:0 auto 20px;display:flex;align-items:center;justify-content:center}
        .logo-frame img{display:block;max-width:100%;max-height:100%;object-fit:contain;filter:drop-shadow(0 4px 10px var(--glow))}
        .logo-fallback{display:grid;place-items:center;width:150px;height:150px;border:3px solid rgba(160,107,255,.45);border-radius:50%;color:var(--violet)}
        .logo-fallback strong{font-size:2rem;letter-spacing:.1em}
        .logo-fallback span{font-size:.53rem;font-weight:800;letter-spacing:.08em}
        .button-group{display:grid;gap:12px}
        .btn{display:flex;align-items:center;justify-content:center;gap:10px;min-height:52px;padding:14px 22px;border:1px solid transparent;border-radius:13px;font-family:inherit;font-size:.88rem;font-weight:800;text-decoration:none;cursor:pointer;transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease,background .2s ease,filter .2s ease}
        .btn:hover{transform:translateY(-2px)}
        .btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}
        .btn-primary{background:var(--gradient);color:#160a24;box-shadow:0 14px 38px var(--glow)}
        .btn-primary:hover{filter:brightness(1.08);box-shadow:0 18px 46px rgba(160,107,255,.45)}
        /* Footer */
        .site-footer{border-top:1px solid var(--line);background:rgba(8,7,19,.35)}
        [data-theme="light"] .site-footer{background:rgba(247,245,255,.6)}
        .footer-inner{display:flex;align-items:center;justify-content:center;gap:18px;flex-wrap:wrap;padding:24px 0;color:var(--muted);font-size:.8rem;text-align:center}

        @keyframes landingFade{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:translateY(0)}}
        .hero,.logo-panel{animation:landingFade .55s ease both}
        .logo-panel{animation-delay:.12s}
        @media (max-width:850px){
            .main{grid-template-columns:1fr;gap:38px;padding-top:48px;padding-bottom:48px}
            .logo-panel{justify-self:center}
            .hero h1{letter-spacing:-.035em}
        }
        @media (max-width:640px){
            .container{width:calc(100% - 36px)}
            .header-inner{min-height:66px}
            .hero h1{font-size:2.4rem}
            .logo-panel{padding:28px 22px}
            .logo-frame{width:150px;height:150px}
        }
        @media (prefers-reduced-motion:reduce){
            html{scroll-behavior:auto}
            .hero,.logo-panel{animation:none}
            .btn{transition:none}
        }
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body style="<?= htmlspecialchars($bodyStyle, ENT_QUOTES, 'UTF-8') ?>">
<a class="skip-link" href="#main">Skip to content</a>

<div class="page">
    <header class="site-header" id="siteHeader">
        <div class="container header-inner">
            <a class="brand" href="admin_landing.php">
                <?php if ($logoExists): ?>
                    <img src="<?= htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8') ?>" alt="NoteSphere logo">
                <?php else: ?>
                    <span class="brand-mark" aria-hidden="true">N</span>
                <?php endif; ?>
                <span>
                    <strong>NoteSphere</strong>
                    <small>Academic Sharing Platform</small>
                </span>
            </a>

        </div>
    </header>

    <main class="main container" id="main">
        <section class="hero">
            <div class="eyebrow">
                <span class="eyebrow-dot" aria-hidden="true"></span>
                Administrator Control Center
            </div>

            <h1>Welcome back, <span class="gradient-text"><?= htmlspecialchars($adminFirstName, ENT_QUOTES, 'UTF-8') ?></span></h1>
            <p class="description">
                Your centralized platform for academic notes, announcements,
                and learning resources. Manage and support the NoteSphere
                community through the administrator dashboard.
            </p>

        </section>

        <aside class="logo-panel">
            <span class="eyebrow panel-badge">Admin Access</span>

            <div class="logo-frame">
                <?php if ($logoExists): ?>
                    <img
                        src="<?= htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8') ?>"
                        alt="NoteSphere logo"
                    >
                <?php else: ?>
                    <div class="logo-fallback">
                        <strong>CDM</strong>
                        <span>COLEGIO DE MONTALBAN</span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="button-group">
                <a class="btn btn-primary" href="<?= htmlspecialchars($dashboardPath, ENT_QUOTES, 'UTF-8') ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                        <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                        <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                        <rect x="14" y="14" width="7" height="7" rx="1"></rect>
                    </svg>
                    Open Admin Dashboard <span aria-hidden="true">→</span>
                </a>
            </div>
        </aside>
    </main>

    <footer class="site-footer">
        <div class="container footer-inner">
            <span>&copy; <?= date('Y') ?> NoteSphere</span>
        </div>
    </footer>
</div>

<script>
    (function () {
        var header = document.getElementById('siteHeader');
        function update() {
            if (window.scrollY > 8) {
                header.classList.add('is-scrolled');
            } else {
                header.classList.remove('is-scrolled');
            }
        }
        window.addEventListener('scroll', update, { passive: true });
        update();
    })();
</script>
</body>
</html>
