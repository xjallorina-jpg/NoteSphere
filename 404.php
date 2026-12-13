<?php
/**
 * NoteSphere - Branded 404 page
 * ---------------------------------------------------------------------------
 * Quality model: FUNCTIONALITY + COMPATIBILITY
 *
 * Shown by the Vercel front controller when a path does not exist, and usable
 * directly on XAMPP. It is self-contained: it only loads the env/security
 * helpers when they are not already available, so it works with or without
 * the database.
 */

if (!function_exists('ns_send_security_headers')) {
    require_once __DIR__ . '/includes/env.php';
    require_once __DIR__ . '/includes/security.php';
    ns_send_security_headers();
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Page not found | NoteSphere</title>
    <style>
        :root { color-scheme: dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', sans-serif;
            background: #0b0718; color: #faf7ff;
        }
        .card {
            width: 100%; max-width: 520px; padding: 36px 28px; text-align: center;
            border: 1px solid rgba(168, 85, 247, .22); border-radius: 20px;
            background: #1a1233; box-shadow: 0 12px 32px rgba(5, 2, 16, .42);
        }
        .code {
            font-size: 3rem; font-weight: 800; letter-spacing: -.04em; line-height: 1;
            background: linear-gradient(120deg, #8b5cf6 0%, #ec4899 52%, #3b82f6 100%);
            -webkit-background-clip: text; background-clip: text; color: transparent;
        }
        h1 { margin: 10px 0 6px; font-size: 1.3rem; font-weight: 800; }
        p { margin: .5rem 0; color: #b9aed6; line-height: 1.6; font-size: .94rem; }
        .actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; margin-top: 22px; }
        .btn {
            display: inline-flex; align-items: center; justify-content: center; min-height: 44px;
            padding: 10px 18px; border-radius: 11px; border: 1px solid rgba(168, 85, 247, .28);
            background: transparent; color: inherit; font-weight: 800; font-size: .88rem;
            text-decoration: none; cursor: pointer;
        }
        .btn.primary {
            border-color: transparent; color: #fff;
            background: linear-gradient(120deg, #8b5cf6 0%, #ec4899 52%, #3b82f6 100%);
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="code" aria-hidden="true">404</div>
        <h1>We couldn't find that page</h1>
        <p>The link may be old, mistyped, or the page may have moved.</p>
        <p>Your notes and account are safe.</p>
        <div class="actions">
            <a class="btn" href="javascript:history.back()">&larr; Go back</a>
            <a class="btn primary" href="/">Home</a>
        </div>
    </div>
</body>
</html>
