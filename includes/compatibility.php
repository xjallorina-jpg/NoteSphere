<?php
/**
 * NoteSphere - Compatibility layer
 * ---------------------------------------------------------------------------
 * Quality model: COMPATIBILITY (ISO/IEC 25010)
 *
 * Guarantees that NoteSphere runs consistently across supported PHP versions,
 * operating systems and extension sets:
 *   - refuses to run on unsupported PHP with a friendly page instead of a
 *     white screen or a raw parse error;
 *   - provides fallbacks for the string/array helpers the app relies on;
 *   - provides mbstring fallbacks when the extension is unavailable;
 *   - reports missing PHP extensions once, without ever breaking the page.
 *
 * This file is intentionally written in conservative PHP syntax so it can
 * still parse (and show its message) on older PHP versions.
 */

if (!defined('NOTESPHERE_COMPAT_LOADED')) {
    define('NOTESPHERE_COMPAT_LOADED', true);

    // -----------------------------------------------------------------------
    // 1. Supported PHP version guard (the app needs PHP 8.0+).
    // -----------------------------------------------------------------------
    if (version_compare(PHP_VERSION, '8.0.0', '<')) {
        $nsCompatVersion = htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8');

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'NoteSphere requires PHP 8.0 or newer. This server runs PHP ' . PHP_VERSION . "." . PHP_EOL);
        } else {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/html; charset=UTF-8');
                header('Cache-Control: no-store');
            }
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
                . '<title>Update required | NoteSphere</title>'
                . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;'
                . 'font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#0b0718;color:#faf7ff}'
                . '.card{max-width:520px;padding:32px 28px;border:1px solid rgba(168,85,247,.24);'
                . 'border-radius:18px;background:#1a1233;text-align:center}'
                . 'h1{margin:0 0 10px;font-size:1.3rem}p{margin:.5rem 0;color:#b9aed6;line-height:1.6}'
                . 'code{color:#faf7ff;background:rgba(168,85,247,.16);padding:2px 6px;border-radius:6px}'
                . '</style></head><body><div class="card"><h1>PHP update required</h1>'
                . '<p>NoteSphere needs PHP <strong>8.0 or newer</strong>, but this server runs PHP <code>'
                . $nsCompatVersion . '</code>.</p>'
                . '<p>Please update PHP (for XAMPP: install a newer XAMPP build) and reload this page.</p>'
                . '</div></body></html>';
        }

        exit(1);
    }

    // -----------------------------------------------------------------------
    // 2. Consistent text encoding everywhere.
    // -----------------------------------------------------------------------
    if (function_exists('ini_set')) {
        @ini_set('default_charset', 'UTF-8');
    }

    // -----------------------------------------------------------------------
    // 3. String / array helper fallbacks.
    // -----------------------------------------------------------------------
    if (!function_exists('str_contains')) {
        function str_contains($haystack, $needle)
        {
            return $needle === '' || strpos((string) $haystack, (string) $needle) !== false;
        }
    }

    if (!function_exists('str_starts_with')) {
        function str_starts_with($haystack, $needle)
        {
            $needle = (string) $needle;

            return $needle === '' || strncmp((string) $haystack, $needle, strlen($needle)) === 0;
        }
    }

    if (!function_exists('str_ends_with')) {
        function str_ends_with($haystack, $needle)
        {
            $haystack = (string) $haystack;
            $needle = (string) $needle;

            if ($needle === '') {
                return true;
            }

            return substr($haystack, -strlen($needle)) === $needle;
        }
    }

    if (!function_exists('array_is_list')) {
        function array_is_list($array)
        {
            if (!is_array($array)) {
                return false;
            }

            $expected = 0;

            foreach ($array as $key => $value) {
                if ($key !== $expected) {
                    return false;
                }
                $expected++;
            }

            return true;
        }
    }

    // -----------------------------------------------------------------------
    // 4. mbstring fallbacks (single-byte safe enough to avoid fatal errors).
    // -----------------------------------------------------------------------
    if (!function_exists('mb_strlen')) {
        function mb_strlen($string, $encoding = null)
        {
            return strlen((string) $string);
        }
    }

    if (!function_exists('mb_substr')) {
        function mb_substr($string, $start, $length = null, $encoding = null)
        {
            $string = (string) $string;

            if ($length === null) {
                return substr($string, (int) $start);
            }

            return substr($string, (int) $start, (int) $length);
        }
    }

    if (!function_exists('mb_strtolower')) {
        function mb_strtolower($string, $encoding = null)
        {
            return strtolower((string) $string);
        }
    }

    if (!function_exists('mb_strtoupper')) {
        function mb_strtoupper($string, $encoding = null)
        {
            return strtoupper((string) $string);
        }
    }

    if (!function_exists('mb_check_encoding')) {
        function mb_check_encoding($value = null, $encoding = null)
        {
            if ($value === null) {
                return true;
            }

            return preg_match('//u', (string) $value) === 1;
        }
    }

    // -----------------------------------------------------------------------
    // 5. Extension diagnostics (never fatal - only logged once).
    // -----------------------------------------------------------------------
    if (!function_exists('ns_required_extensions')) {
        function ns_required_extensions()
        {
            return array('pdo', 'pdo_mysql', 'json', 'session', 'openssl');
        }
    }

    if (!function_exists('ns_optional_extensions')) {
        function ns_optional_extensions()
        {
            return array('mbstring', 'curl', 'fileinfo', 'zip', 'gd', 'intl', 'apcu', 'zlib');
        }
    }

    if (!function_exists('ns_missing_extensions')) {
        /**
         * @param bool $requiredOnly true = only the hard requirements.
         * @return string[]
         */
        function ns_missing_extensions($requiredOnly = false)
        {
            $wanted = $requiredOnly
                ? ns_required_extensions()
                : array_merge(ns_required_extensions(), ns_optional_extensions());

            $missing = array();

            foreach ($wanted as $extension) {
                if (!extension_loaded($extension)) {
                    $missing[] = $extension;
                }
            }

            return $missing;
        }
    }

    if (!function_exists('ns_compat_report')) {
        /**
         * Small, non-sensitive snapshot used by health checks and support.
         *
         * @return array<string, mixed>
         */
        function ns_compat_report()
        {
            return array(
                'php_version' => PHP_VERSION,
                'php_sapi' => PHP_SAPI,
                'os_family' => PHP_OS_FAMILY,
                'missing_required_extensions' => ns_missing_extensions(true),
                'missing_optional_extensions' => ns_missing_extensions(false),
            );
        }
    }

    // Log missing hard requirements once so an admin can see it in the log.
    $nsMissingRequired = ns_missing_extensions(true);

    if (!empty($nsMissingRequired)) {
        @error_log('NoteSphere compatibility: missing required PHP extension(s): ' . implode(', ', $nsMissingRequired));
    }

    unset($nsMissingRequired, $nsCompatVersion);
}
