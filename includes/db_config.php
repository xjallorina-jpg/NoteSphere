<?php
/**
 * NoteSphere Database Configuration
 *
 * Works in three environments:
 *   1. Vercel          - reads DB_* variables from the project environment.
 *   2. Local XAMPP     - reads .env if present, otherwise localhost defaults.
 *   3. Any PHP host    - reads DB_* variables from the process environment.
 *
 * Required environment variables:
 *   DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
 *
 * Optional:
 *   DB_SSL=1|0            Force TLS on/off (default: on for remote hosts)
 *   DB_SSL_CA=/path/ca.pem
 *   DB_SSL_CA_PEM="-----BEGIN CERTIFICATE-----..."
 *   DB_SSL_VERIFY=1|0     Verify the server certificate (default: on when a CA exists)
 *   DB_SESSIONS=1|0       Store PHP sessions in MySQL (default: on for Vercel)
 */

require_once __DIR__ . '/env.php';

/*
 * Shared quality layer (all additive):
 *   compatibility -> PHP/extension fallbacks
 *   reliability   -> request id, logging, retry, maintenance, health
 *   security      -> response headers, CSRF, rate limiting
 *   performance   -> cache helpers, slow-query instrumentation
 *   validation    -> JSON/redirect/input helpers
 */
require_once __DIR__ . '/compatibility.php';
require_once __DIR__ . '/reliability.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/performance.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/no_white_screen.php';

// Security: safe headers before any page output.
ns_send_security_headers();

// Reliability: traceable request id (also sent as X-Request-ID).
ns_request_id();

// Reliability: optional maintenance mode (off unless MAINTENANCE_MODE=1).
if (ns_maintenance_active()) {
    ns_maintenance_page();
}

/**
 * Storage policy
 * --------------
 * Total per-user and system-wide storage quotas are no longer enforced.
 * Only the per-file size limit (1 GB) applies. Set this to false to restore
 * the Admin-configured quota checks.
 */
if (!defined('NOTESPHERE_UNLIMITED_STORAGE')) {
    define('NOTESPHERE_UNLIMITED_STORAGE', true);
}

function ns_storage_limit_active(): bool
{
    return !(defined('NOTESPHERE_UNLIMITED_STORAGE')
        && NOTESPHERE_UNLIMITED_STORAGE);
}

if (!defined('NOTESPHERE_DB_CONFIG_LOADED')) {
    define('NOTESPHERE_DB_CONFIG_LOADED', true);

    date_default_timezone_set(ns_env('APP_TIMEZONE', 'Asia/Manila'));

    $host = (string) ns_env('DB_HOST', 'localhost');
    $port = (string) ns_env('DB_PORT', '3306');
    $dbname = (string) ns_env('DB_NAME', '1notesphere_db');
    $username = (string) ns_env('DB_USER', ns_env('DB_USERNAME', 'root'));
    $password = (string) ns_env('DB_PASS', ns_env('DB_PASSWORD', ''));
    $socket = (string) ns_env('DB_SOCKET', '');
    $charset = 'utf8mb4';

    if ($socket !== '') {
        $dsn = "mysql:unix_socket={$socket};dbname={$dbname};charset={$charset}";
    } else {
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        // Reuse the TLS connection between requests on traditional hosting.
        // Serverless functions are short-lived, so keep it off there.
        PDO::ATTR_PERSISTENT => !ns_is_vercel(),
        PDO::ATTR_TIMEOUT => ns_env_int('DB_TIMEOUT', 15),
    ];

    // Aiven (and most managed MySQL providers) require TLS for remote hosts.
    $isLocalHost = in_array(
        strtolower($host),
        ['localhost', '127.0.0.1', '::1'],
        true
    );

    $useSsl = ns_env_bool('DB_SSL', !$isLocalHost);

    if ($useSsl) {
        $caPath = (string) ns_env(
            'DB_SSL_CA',
            __DIR__ . DIRECTORY_SEPARATOR . 'certs' . DIRECTORY_SEPARATOR . 'aiven-ca.pem'
        );

        // Allow the CA to be supplied inline (handy on Vercel, where files in
        // the deployment are read-only but /tmp is writable).
        $caPem = (string) ns_env('DB_SSL_CA_PEM', '');

        if ($caPem !== '') {
            $tmpCa = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . 'notesphere-db-ca.pem';

            if (@file_put_contents($tmpCa, $caPem) !== false) {
                $caPath = $tmpCa;
            }
        }

        if (defined('PDO::MYSQL_ATTR_SSL_CA')) {
            if ($caPath !== '' && is_file($caPath)) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = ns_env_bool(
                    'DB_SSL_VERIFY',
                    true
                );
            } else {
                // Encrypt the connection even when no CA file is bundled.
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
            }
        }
    }

    try {
        // Reliability: retry transient connection failures with backoff.
        $conn = ns_retry(
            static function () use ($dsn, $username, $password, $options): PDO {
                return new PDO($dsn, $username, $password, $options);
            },
            max(1, ns_env_int('DB_RETRY_ATTEMPTS', 2)),
            150,
            static function (Throwable $connectionError, int $attempt): void {
                ns_log('database', 'Connection attempt failed', [
                    'attempt' => $attempt,
                    'error' => $connectionError->getMessage(),
                ]);
            }
        );

        // Keep MySQL and PHP in the same timezone (the original XAMPP dump
        // uses +08:00).
        try {
            $conn->exec("SET time_zone = '+08:00'");
        } catch (Throwable $timezoneError) {
            // Some managed providers restrict session settings; ignore it.
            error_log('NoteSphere timezone setup skipped: ' . $timezoneError->getMessage());
        }

        // Backwards-compatible alias used by many older pages.
        $pdo = $conn;

        // Performance: log prepared statements slower than DB_SLOW_LOG_MS.
        ns_enable_query_instrumentation($conn);
    } catch (PDOException $e) {
        error_log('NoteSphere database connection failed: ' . $e->getMessage());
        ns_log('database', 'Database connection failed', ['error' => $e->getMessage()]);

        // Reliability: health.php must still answer with JSON, not a page.
        if (defined('NS_HEALTH_REQUEST')) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }

            echo json_encode([
                'status' => 'degraded',
                'ok' => false,
                'checks' => ['database' => ['ok' => false]],
            ]);
            exit;
        }

        http_response_code(500);

        if (ns_env_bool('APP_DEBUG', false)) {
            exit('Database connection failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }

        exit(
            'Unable to connect to the NoteSphere database. '
            . 'Please check the database configuration.'
        );
    }

    // Database-backed sessions are required on Vercel (no shared writable
    // filesystem between function instances).
    require_once __DIR__ . '/session.php';
    ns_start_session($conn);

    // Shared upload/storage helpers (Cloudinary + local fallback).
    require_once __DIR__ . '/cloudinary.php';

    // Security: throttle repeated POSTs on authentication pages (fail-open).
    ns_apply_auth_rate_limit($conn);
}
