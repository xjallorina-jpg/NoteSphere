<?php
// =========================================================
// NoteSphere - Secure Logout
//
// Sign out and go straight to the login page. No rating step,
// no confirmation page — the dashboard's own confirmation
// handles the "Yes, log out" click before reaching here.
// =========================================================

if (session_status() === PHP_SESSION_NONE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

// Prevent the browser from showing cached pages after logout.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');

// Clear all session data.
$_SESSION = [];

// Remove the session cookie.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires'  => time() - 42000,
            'path'     => $params['path'] ?? '/',
            'domain'   => $params['domain'] ?? '',
            'secure'   => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax'
        ]
    );
}

session_destroy();

// Clear the student theme identity cookie.
setcookie('ns_theme_user', '', [
    'expires'  => time() - 42000,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => false,
    'samesite' => 'Lax'
]);

// logout.php is inside the auth folder.
header('Location: login.php');
exit;
