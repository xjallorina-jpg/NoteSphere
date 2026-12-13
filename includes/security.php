<?php
/**
 * NoteSphere - Security layer
 * ---------------------------------------------------------------------------
 * Quality model: SECURITY (ISO/IEC 25010)
 *
 * Additive hardening shared by every page:
 *   - safe HTTP response headers (and removal of X-Powered-By);
 *   - CSRF token helpers for new forms;
 *   - a database-backed rate limiter for the authentication pages;
 *   - a client-IP helper that only trusts proxy headers when appropriate.
 *
 * Nothing here removes or replaces the per-page checks that already exist.
 */

if (!defined('NOTESPHERE_SECURITY_LOADED')) {
    define('NOTESPHERE_SECURITY_LOADED', true);

    /**
     * HTTPS detection that also works before session.php is loaded.
     */
    function ns_security_is_https(): bool
    {
        if (function_exists('ns_request_is_https')) {
            return ns_request_is_https();
        }

        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }

        return function_exists('ns_is_vercel') && ns_is_vercel();
    }

    /**
     * Send conservative security headers. Safe for every response type and
     * never fatal when headers were already sent.
     */
    function ns_send_security_headers(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        // Do not advertise the PHP version.
        @header_remove('X-Powered-By');

        $headers = array(
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // camera/microphone stay available to the app itself (voice notes).
            'Permissions-Policy' => 'camera=(self), microphone=(self), geolocation=(self), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            // The legacy XSS auditor is removed in modern browsers; disable it
            // explicitly so it cannot corrupt pages in older ones.
            'X-XSS-Protection' => '0',
        );

        if (ns_security_is_https()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($headers as $name => $value) {
            @header($name . ': ' . $value, true);
        }

        // CSP is opt-in because the app still uses inline scripts/styles.
        if (ns_env_bool('SECURITY_CSP', false)) {
            $policy = "default-src 'self' https: data: blob: 'unsafe-inline' 'unsafe-eval'; "
                . "img-src 'self' https: data: blob:; "
                . "media-src 'self' https: blob:; "
                . "connect-src 'self' https: wss:; "
                . "frame-src 'self' https: blob:; "
                . "object-src 'self' https: blob: data:; "
                . "base-uri 'self'; "
                . "form-action 'self' https:";

            @header('Content-Security-Policy: ' . $policy);
        }
    }

    /**
     * Get (or create) a CSRF token bound to this session.
     */
    function ns_csrf_token(string $name = 'default'): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }

        $key = 'ns_csrf_' . preg_replace('/[^a-z0-9_]/i', '_', $name);

        if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
            try {
                $_SESSION[$key] = bin2hex(random_bytes(32));
            } catch (Throwable $randomError) {
                $_SESSION[$key] = sha1(uniqid('', true) . mt_rand());
            }
        }

        return (string) $_SESSION[$key];
    }

    /**
     * Hidden input for a form using ns_csrf_token().
     */
    function ns_csrf_field(string $name = 'default', string $fieldName = 'csrf_token'): string
    {
        $token = ns_csrf_token($name);

        return '<input type="hidden" name="' . htmlspecialchars($fieldName, ENT_QUOTES, 'UTF-8')
            . '" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * Constant-time CSRF verification.
     */
    function ns_csrf_verify(?string $token, string $name = 'default'): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        $key = 'ns_csrf_' . preg_replace('/[^a-z0-9_]/i', '_', $name);
        $expected = (string) ($_SESSION[$key] ?? '');

        return $expected !== ''
            && is_string($token)
            && $token !== ''
            && hash_equals($expected, $token);
    }

    /**
     * Real client IP. Proxy headers are only trusted on Vercel or when
     * TRUST_PROXY=1, so a visitor cannot spoof the address on a direct host.
     */
    function ns_client_ip(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        $trustProxy = (function_exists('ns_is_vercel') && ns_is_vercel())
            || (function_exists('ns_env_bool') && ns_env_bool('TRUST_PROXY', false));

        if ($trustProxy) {
            $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

            if ($forwarded !== '') {
                $first = trim(explode(',', $forwarded)[0]);

                if (filter_var($first, FILTER_VALIDATE_IP)) {
                    $ip = $first;
                }
            }
        }

        return ($ip !== '' && strlen($ip) <= 45) ? $ip : 'unknown';
    }

    /**
     * Fixed-window rate limiter stored in MySQL.
     *
     * Fails open (allows the request) when the database cannot be used, so a
     * monitoring/table problem can never lock users out of the system.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int, limit: int}
     */
    function ns_rate_limit(string $bucket, int $maxAttempts, int $windowSeconds, ?PDO $pdo = null): array
    {
        $windowSeconds = max(1, $windowSeconds);
        $result = array(
            'allowed' => true,
            'remaining' => max(0, $maxAttempts),
            'retry_after' => 0,
            'limit' => $maxAttempts,
        );

        if ($maxAttempts <= 0 || !($pdo instanceof PDO)) {
            return $result;
        }

        try {
            static $tableReady = false;

            if (!$tableReady) {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS request_rate_limits (
                        bucket_key CHAR(64) NOT NULL,
                        hits INT UNSIGNED NOT NULL DEFAULT 0,
                        window_started INT UNSIGNED NOT NULL,
                        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (bucket_key),
                        KEY idx_request_rate_limits_window (window_started)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                $tableReady = true;
            }

            $now = time();
            $cutoff = $now - $windowSeconds;

            // Hash the IP so the table never stores raw addresses.
            $key = hash('sha256', $bucket . '|' . ns_client_ip());

            $write = $pdo->prepare(
                'INSERT INTO request_rate_limits (bucket_key, hits, window_started)
                 VALUES (?, 1, ?)
                 ON DUPLICATE KEY UPDATE
                     hits = IF(window_started <= ?, 1, hits + 1),
                     window_started = IF(window_started <= ?, VALUES(window_started), window_started)'
            );
            $write->execute(array($key, $now, $cutoff, $cutoff));

            $read = $pdo->prepare(
                'SELECT hits, window_started FROM request_rate_limits WHERE bucket_key = ? LIMIT 1'
            );
            $read->execute(array($key));
            $row = $read->fetch(PDO::FETCH_ASSOC);

            $hits = (int) ($row['hits'] ?? 1);
            $started = (int) ($row['window_started'] ?? $now);

            $result['remaining'] = max(0, $maxAttempts - $hits);
            $result['allowed'] = $hits <= $maxAttempts;
            $result['retry_after'] = $result['allowed'] ? 0 : max(1, $started + $windowSeconds - $now);

            // Opportunistic cleanup of stale buckets (about 1% of requests).
            if (mt_rand(1, 100) === 1) {
                try {
                    $pdo->prepare('DELETE FROM request_rate_limits WHERE window_started < ?')
                        ->execute(array($now - 86400));
                } catch (Throwable $cleanupError) {
                    // Cleanup is best-effort only.
                }
            }
        } catch (Throwable $limitError) {
            if (function_exists('ns_log')) {
                ns_log('security', 'Rate limit check failed (failing open)', array(
                    'bucket' => $bucket,
                    'error' => $limitError->getMessage(),
                ));
            }
        }

        return $result;
    }

    /**
     * Throttle repeated POSTs on the authentication pages.
     *
     * Limits are deliberately generous (60 requests / 5 minutes by default)
     * and configurable through AUTH_RATE_LIMIT_MAX / AUTH_RATE_LIMIT_WINDOW.
     * Set AUTH_RATE_LIMIT_MAX=0 to disable.
     */
    function ns_apply_auth_rate_limit(PDO $pdo): void
    {
        if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return;
        }

        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $file = strtolower(basename($script));

        $protected = array(
            'login.php',
            'register.php',
            'request_pass.php',
            'forgot_password.php',
            'verify_otp.php',
            'reset_password.php',
        );

        if (!in_array($file, $protected, true)) {
            return;
        }

        $max = ns_env_int('AUTH_RATE_LIMIT_MAX', 60);
        $window = ns_env_int('AUTH_RATE_LIMIT_WINDOW', 300);

        if ($max <= 0) {
            return;
        }

        $limit = ns_rate_limit('auth:' . $file, $max, $window, $pdo);

        if ($limit['allowed']) {
            return;
        }

        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: ' . (int) $limit['retry_after']);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }

        if (function_exists('ns_friendly_error_page')) {
            ns_friendly_error_page(
                429,
                'Too many attempts. Please wait '
                . max(1, (int) ceil($limit['retry_after'] / 60))
                . ' minute(s) and try again.'
            );
        } else {
            echo 'Too many attempts. Please try again later.';
        }

        exit;
    }

    /**
     * Cryptographically strong random token (hex).
     */
    function ns_secure_token(int $bytes = 32): string
    {
        try {
            return bin2hex(random_bytes(max(16, $bytes)));
        } catch (Throwable $randomError) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }
}
