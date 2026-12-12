<?php
/**
 * NoteSphere - never show a blank/white screen or a raw PHP error.
 *
 * Registered once via db_config. On any uncaught exception or fatal error,
 * render a professional, friendly page instead of a blank screen, and log
 * the real detail server-side. Normal redirects (header Location) are untouched.
 */
if (!defined('NOTESPHERE_NO_WHITE_SCREEN')) {
    define('NOTESPHERE_NO_WHITE_SCREEN', true);

    // Never dump raw PHP/MySQL errors to the student; log them instead.
    ini_set('display_errors', '0');
    ini_set('html_errors', '0');
    error_reporting(E_ALL);

    /** Render a professional error page (once). */
    function ns_friendly_error_page(int $code = 500, string $message = 'Something went wrong.'): void
    {
        if (defined('NOTESPHERE_FRIENDLY_ERROR_SENT')) {
            return;
        }
        define('NOTESPHERE_FRIENDLY_ERROR_SENT', true);

        // If a redirect was already scheduled, don't paint over it.
        if (PHP_SAPI !== 'cli') {
            foreach (headers_list() as $header) {
                if (stripos($header, 'Location:') === 0) {
                    return;
                }
            }
        }

        if (PHP_SAPI !== 'cli') {
            http_response_code($code >= 400 && $code < 600 ? $code : 500);
        }

        // Discard partial output so no half-rendered + raw error mix appears.
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $message . "\n");
            return;
        }

        header('Content-Type: text/html; charset=UTF-8');
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Something went wrong | NoteSphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{color-scheme:light dark}
        body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font-family:'Plus Jakarta Sans',system-ui,sans-serif;background:#0b0718;color:#faf7ff}
        @media(prefers-color-scheme:light){body{background:#f8f5ff;color:#1b1533}.card{background:#fff;border-color:rgba(124,58,237,.14)}}
        .card{max-width:520px;text-align:center;padding:34px 28px;border:1px solid rgba(168,85,247,.22);border-radius:18px;background:#1a1233;box-shadow:0 12px 32px rgba(5,2,16,.42)}
        .icon{font-size:2.2rem;margin-bottom:8px}
        h1{font-size:1.3rem;font-weight:800;margin:.3rem 0}
        p{color:#94a3b8;line-height:1.6;font-size:.92rem;margin:.5rem 0}
        .actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-top:18px}
        .btn{display:inline-flex;align-items:center;justify-content:center;min-height:42px;padding:10px 16px;border-radius:11px;border:1px solid rgba(168,85,247,.22);background:transparent;color:inherit;font-weight:800;text-decoration:none;cursor:pointer}
        .btn.primary{background:linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);color:#fff;border-color:transparent}
        @media(prefers-color-scheme:light){.btn.primary{background:linear-gradient(120deg,#7c3aed 0%,#db2777 52%,#2563eb 100%);color:#fff;border-color:transparent}}
    </style>
</head>
<body>
    <div class="card">
        <div class="icon" aria-hidden="true">🛠️</div>
        <h1>Something went wrong</h1>
        <p><?= htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <p>Your work is safe. Please go back and try again, or contact support if it keeps happening.</p>
        <div class="actions">
            <a class="btn" href="javascript:history.back()">← Go back</a>
            <a class="btn primary" href="/NoteSphere/dashboard/student_home.php">Dashboard</a>
        </div>
    </div>
</body>
</html>
        <?php
    }

    /** Uncaught exception anywhere in the app. */
    set_exception_handler(function (Throwable $e): void {
        error_log('NoteSphere uncaught: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        ns_friendly_error_page(500, 'We hit an unexpected problem. Please try again.');
    });

    /** Catch fatal errors + shutdown. Normal redirects + clean exits are ignored. */
    register_shutdown_function(function (): void {
        $error = error_get_last();
        if ($error === null) {
            return;
        }
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (!in_array($error['type'] ?? 0, $fatalTypes, true)) {
            return;
        }
        error_log('NoteSphere fatal: ' . ($error['message'] ?? '') . ' @ ' . ($error['file'] ?? '') . ':' . ($error['line'] ?? 0));
        ns_friendly_error_page(500, 'We hit an unexpected problem. Please try again.');
    });
}
