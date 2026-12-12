<?php
/**
 * NoteSphere - public URL helper.
 *
 * Builds absolute URLs from the host that actually served the request, so the
 * canonical URL, sitemap and robots.txt follow the live domain automatically —
 * whether that is localhost, a Vercel preview URL, or a custom short domain.
 */
declare(strict_types=1);

if (!function_exists('ns_public_url')) {
    function ns_public_url(string $path = ''): string
    {
        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        $scheme = $forwarded === 'https'
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            ? 'https'
            : 'http';

        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if ($host === '') {
            $host = 'localhost';
        }

        // App base (e.g. /NoteSphere on XAMPP, empty on a deployed domain root).
        $root = str_replace('\\', '/', dirname(__DIR__));
        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        $base = '';

        if ($docRoot !== '' && strpos($root, $docRoot) === 0) {
            $base = rtrim(substr($root, strlen($docRoot)), '/');
        }

        return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
    }
}
