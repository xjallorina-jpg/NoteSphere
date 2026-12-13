<?php
// =========================================================
// NoteSphere - Admin System Quality / Diagnostics
// =========================================================
// Read-only view of the quality layer:
//   - live health snapshot (health.php logic)
//   - structured application / slow-query logs
//   - security checklist and rate-limit activity
//   - PHP / extension / UTF-8 compatibility
//   - ISO/IEC 25010 module summary (QUALITY.md)
//
// This page never writes application data. Admin session required.
// =========================================================

session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */

// =========================================================
// ADMIN SECURITY CHECK
// =========================================================

if (
    !isset($_SESSION['user_id'], $_SESSION['role']) ||
    $_SESSION['role'] !== 'admin'
) {
    header('Location: ../auth/login.php');
    exit();
}

// =========================================================
// HELPERS
// =========================================================

function sq_e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Show a path relative to the project root (never an absolute path).
 */
function sq_relative_path(string $path, string $root): string
{
    if ($path === '') {
        return 'unavailable';
    }

    $normalPath = str_replace('\\', '/', $path);
    $normalRoot = rtrim(str_replace('\\', '/', $root), '/');

    if ($normalRoot !== '' && stripos($normalPath, $normalRoot) === 0) {
        $relative = ltrim(substr($normalPath, strlen($normalRoot)), '/');

        return $relative === '' ? '.' : $relative;
    }

    return basename($normalPath);
}

/**
 * Mask absolute paths and credential-looking values before display.
 */
function sq_mask_text(string $text, string $root): string
{
    $text = str_replace(
        array($root, str_replace('\\', '/', $root)),
        '[project]',
        $text
    );

    $text = preg_replace(
        '/(password|passwd|pwd|secret|token|api[_-]?key)\s*[=:]\s*\S+/i',
        '$1=[redacted]',
        $text
    ) ?? $text;

    $parts = preg_split('/(\s+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

    if (is_array($parts)) {
        foreach ($parts as $index => $part) {
            $probe = trim($part, "\"'`,;()[]{}");

            if ($probe === '') {
                continue;
            }

            $isWindowsPath = preg_match('/^[A-Za-z]:[\\\\\/]/', $probe) === 1;
            $isUnixPath = $probe[0] === '/' && strpos($probe, '//') !== 0;

            if ($isWindowsPath || $isUnixPath) {
                $parts[$index] = str_replace($probe, '[path]', $part);
            }
        }

        $text = implode('', $parts);
    }

    return $text;
}

function sq_bytes($bytes): string
{
    if (!is_numeric($bytes) || (float) $bytes < 0) {
        return 'n/a';
    }

    $value = (float) $bytes;
    $units = array('B', 'KB', 'MB', 'GB', 'TB', 'PB');
    $index = 0;

    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        $index++;
    }

    return ($index === 0 ? number_format($value) : number_format($value, 2))
        . ' ' . $units[$index];
}

function sq_truncate(string $text, int $limit): string
{
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return mb_strlen($text, 'UTF-8') > $limit
            ? mb_substr($text, 0, $limit, 'UTF-8') . '…'
            : $text;
    }

    return strlen($text) > $limit ? substr($text, 0, $limit) . '…' : $text;
}

function sq_format_time(string $iso): string
{
    if ($iso === '') {
        return '—';
    }

    $timestamp = strtotime($iso);

    return $timestamp ? date('M j, H:i:s', $timestamp) : $iso;
}

/**
 * Derive a readable level from a structured log entry.
 */
function sq_log_level(array $entry): string
{
    $haystack = strtolower(
        (string) ($entry['channel'] ?? '') . ' ' . (string) ($entry['message'] ?? '')
    );

    if (strpos($haystack, 'slow query') !== false) {
        return 'slow';
    }

    if (preg_match('/fail|error|exception|fatal|denied/', $haystack) === 1) {
        return 'error';
    }

    if (strpos($haystack, 'warn') !== false) {
        return 'warning';
    }

    return 'info';
}

function sq_status_badge(string $status, string $okLabel = 'Active'): string
{
    $labels = array(
        'ok' => $okLabel,
        'warn' => 'Review',
        'info' => 'Info',
        'danger' => 'Risk',
    );

    return '<span class="badge ' . sq_e($status) . '">'
        . sq_e($labels[$status] ?? ucfirst($status))
        . '</span>';
}

function sq_health_detail(string $key, array $check): string
{
    switch ($key) {
        case 'php':
            return !empty($check['version'])
                ? 'PHP ' . $check['version']
                : 'PHP ' . PHP_VERSION;

        case 'extensions':
            return empty($check['missing'])
                ? 'All required extensions loaded'
                : 'Missing: ' . implode(', ', (array) $check['missing']);

        case 'database':
            return !empty($check['ok']) ? 'Connected' : 'Unavailable';

        case 'uploads':
            return !empty($check['ok']) ? 'Writable' : 'Not writable';

        case 'logs':
            return !empty($check['ok']) ? 'Writable' : 'Not writable';

        case 'cache':
            return (string) ($check['driver'] ?? 'request-local');

        default:
            return !empty($check['ok']) ? 'Available' : 'Unavailable';
    }
}

/**
 * Read the newest structured log entries from storage/logs.
 *
 * @return array<int, array<string, mixed>>
 */
function sq_read_logs(string $directory, int $limit, string $root): array
{
    $entries = array();

    if ($directory === '' || !is_dir($directory)) {
        return $entries;
    }

    $files = glob($directory . DIRECTORY_SEPARATOR . 'app-*.log');

    if (!is_array($files) || empty($files)) {
        return $entries;
    }

    rsort($files, SORT_STRING);

    $remaining = max(1, $limit);

    foreach ($files as $file) {
        if ($remaining <= 0) {
            break;
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if (!is_array($lines) || empty($lines)) {
            continue;
        }

        $slice = array_reverse(array_slice($lines, -$remaining));

        foreach ($slice as $line) {
            if (strncmp($line, "\xEF\xBB\xBF", 3) === 0) {
                $line = substr($line, 3);
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $entries[] = array(
                    'time' => (string) ($decoded['time'] ?? ''),
                    'request_id' => (string) ($decoded['request_id'] ?? ''),
                    'channel' => (string) ($decoded['channel'] ?? 'app'),
                    'message' => (string) ($decoded['message'] ?? ''),
                    'context' => isset($decoded['context']) && is_array($decoded['context'])
                        ? $decoded['context']
                        : array(),
                    'raw' => false,
                    'file' => sq_relative_path($file, $root),
                );
            } else {
                $entries[] = array(
                    'time' => '',
                    'request_id' => '',
                    'channel' => 'raw',
                    'message' => substr($line, 0, 500),
                    'context' => array(),
                    'raw' => true,
                    'file' => sq_relative_path($file, $root),
                );
            }

            $remaining--;

            if ($remaining <= 0) {
                break;
            }
        }
    }

    return $entries;
}

function sq_context_text(array $context, string $root): string
{
    if (empty($context)) {
        return '';
    }

    $parts = array();

    foreach ($context as $key => $value) {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        $parts[] = sq_mask_text((string) $key . ': ' . (string) $value, $root);
    }

    return sq_truncate(implode(' · ', $parts), 320);
}

// =========================================================
// PROJECT PATHS + ADMIN NAME
// =========================================================

$project_root = realpath(dirname(__DIR__));

if ($project_root === false) {
    $project_root = dirname(__DIR__);
}

$admin_name = 'Administrator';

try {
    $admin_stmt = $conn->prepare(
        'SELECT full_name FROM users WHERE user_id = ? LIMIT 1'
    );
    $admin_stmt->execute(array((int) $_SESSION['user_id']));
    $admin_row = $admin_stmt->fetch(PDO::FETCH_ASSOC);

    if ($admin_row && trim((string) $admin_row['full_name']) !== '') {
        $admin_name = (string) $admin_row['full_name'];
    }
} catch (Throwable $admin_error) {
    // Keep the default name.
}

// =========================================================
// LIVE HEALTH SNAPSHOT
// =========================================================

$health = null;
$health_error = '';

try {
    $health = ns_health_snapshot($conn);
} catch (Throwable $snapshot_error) {
    $health_error = 'The health snapshot could not be generated.';
}

$health_ok = is_array($health) && !empty($health['ok']);
$health_checks = is_array($health['checks'] ?? null) ? $health['checks'] : array();

$health_labels = array(
    'php' => 'PHP runtime',
    'extensions' => 'PHP extensions',
    'database' => 'Database connection',
    'uploads' => 'Uploads folder',
    'logs' => 'Log storage',
    'cache' => 'Cache driver',
    'compatibility' => 'Compatibility report',
);

$maintenance_mode = ns_env_bool('MAINTENANCE_MODE', false);

$uploads_dir = function_exists('ns_uploads_root')
    ? ns_uploads_root()
    : $project_root . DIRECTORY_SEPARATOR . 'uploads';
$log_dir = ns_log_dir();
$storage_dir = $project_root . DIRECTORY_SEPARATOR . 'storage';

$uploads_writable = is_dir($uploads_dir) && is_writable($uploads_dir);
$logs_writable = $log_dir !== '' && is_dir($log_dir) && is_writable($log_dir);
$storage_writable = is_dir($storage_dir) && is_writable($storage_dir);

$disk_free = @disk_free_space($project_root);
$disk_total = @disk_total_space($project_root);
$disk_percent = null;

if (is_numeric($disk_free) && is_numeric($disk_total) && (float) $disk_total > 0) {
    $disk_percent = (((float) $disk_total - (float) $disk_free) / (float) $disk_total) * 100;
}

$extra_health = array(
    array(
        'label' => 'Maintenance mode',
        'ok' => !$maintenance_mode,
        'detail' => $maintenance_mode ? 'Enabled · 503 maintenance page active' : 'Disabled · normal traffic',
        'badge' => $maintenance_mode ? 'On' : 'Off',
    ),
    array(
        'label' => 'Server clock',
        'ok' => true,
        'detail' => date('M j, Y g:i A') . ' · ' . date_default_timezone_get(),
        'badge' => 'Live',
    ),
    array(
        'label' => 'Disk storage',
        'ok' => $disk_percent === null || $disk_percent < 90,
        'detail' => $disk_percent === null
            ? 'Disk information unavailable'
            : sq_bytes($disk_free) . ' free of ' . sq_bytes($disk_total)
                . ' (' . number_format($disk_percent, 1) . '% used)',
        'badge' => $disk_percent === null ? 'n/a' : number_format($disk_percent, 0) . '%',
    ),
    array(
        'label' => 'Storage folder',
        'ok' => $storage_writable,
        'detail' => $storage_writable ? 'storage/ is writable' : 'storage/ is not writable',
        'badge' => $storage_writable ? 'OK' : 'Check',
    ),
    array(
        'label' => 'Uploads folder',
        'ok' => $uploads_writable,
        'detail' => $uploads_writable ? 'uploads/ is writable' : 'uploads/ is not writable',
        'badge' => $uploads_writable ? 'OK' : 'Check',
    ),
    array(
        'label' => 'Log directory',
        'ok' => $logs_writable,
        'detail' => sq_relative_path($log_dir, $project_root)
            . ($logs_writable ? ' · writable' : ' · not writable'),
        'badge' => $logs_writable ? 'OK' : 'Check',
    ),
);

// =========================================================
// LOG VIEWER
// =========================================================

$log_entries = sq_read_logs($log_dir, 50, $project_root);

$log_error_count = 0;
$log_slow_count = 0;

foreach ($log_entries as $entry) {
    $level = sq_log_level($entry);

    if ($level === 'error') {
        $log_error_count++;
    } elseif ($level === 'slow') {
        $log_slow_count++;
    }
}

$log_files = array();

if ($log_dir !== '') {
    $foundLogs = glob($log_dir . DIRECTORY_SEPARATOR . 'app-*.log');

    if (is_array($foundLogs)) {
        foreach ($foundLogs as $file) {
            $log_files[] = array(
                'name' => basename($file),
                'size' => @filesize($file) ?: 0,
                'modified' => @filemtime($file) ?: 0,
            );
        }
    }
}

usort(
    $log_files,
    static function (array $a, array $b): int {
        return $b['modified'] <=> $a['modified'];
    }
);
$log_files = array_slice($log_files, 0, 5);

// =========================================================
// SECURITY CHECKLIST
// =========================================================

$https = ns_security_is_https();
$rate_max = ns_env_int('AUTH_RATE_LIMIT_MAX', 60);
$rate_window = ns_env_int('AUTH_RATE_LIMIT_WINDOW', 300);

$cookie_params = session_status() === PHP_SESSION_ACTIVE
    ? session_get_cookie_params()
    : array();
$cookie_httponly = array_key_exists('httponly', $cookie_params)
    ? (bool) $cookie_params['httponly']
    : (bool) ini_get('session.cookie_httponly');
$cookie_samesite = strtolower((string) ($cookie_params['samesite']
    ?? ini_get('session.cookie_samesite')));
$cookie_secure = array_key_exists('secure', $cookie_params)
    ? (bool) $cookie_params['secure']
    : (bool) ini_get('session.cookie_secure');
$strict_mode = (bool) ini_get('session.use_strict_mode');
$only_cookies = (bool) ini_get('session.use_only_cookies');

$security_checks = array(
    array(
        'label' => 'HttpOnly session cookie',
        'status' => $cookie_httponly ? 'ok' : 'warn',
        'detail' => $cookie_httponly ? 'Enabled' : 'Not enabled',
    ),
    array(
        'label' => 'SameSite session cookie',
        'status' => in_array($cookie_samesite, array('lax', 'strict'), true) ? 'ok' : 'warn',
        'detail' => $cookie_samesite !== '' ? ucfirst($cookie_samesite) : 'Not set',
    ),
    array(
        'label' => 'Secure cookie flag',
        'status' => $https ? ($cookie_secure ? 'ok' : 'warn') : 'info',
        'detail' => $https
            ? ($cookie_secure ? 'Enabled' : 'Not enabled')
            : 'Not required on local HTTP',
    ),
    array(
        'label' => 'Strict session mode',
        'status' => $strict_mode ? 'ok' : 'warn',
        'detail' => $strict_mode ? 'Enabled' : 'Not enabled',
    ),
    array(
        'label' => 'Cookie-only sessions',
        'status' => $only_cookies ? 'ok' : 'warn',
        'detail' => $only_cookies ? 'Enabled' : 'Not enabled',
    ),
    array(
        'label' => 'CSRF helpers',
        'status' => function_exists('ns_csrf_verify') ? 'ok' : 'warn',
        'detail' => function_exists('ns_csrf_verify') ? 'Loaded' : 'Missing',
    ),
    array(
        'label' => 'Admin CSRF token',
        'status' => !empty($_SESSION['csrf_token']) ? 'ok' : 'info',
        'detail' => !empty($_SESSION['csrf_token'])
            ? 'Present in session'
            : 'Created when an admin action form is opened',
    ),
    array(
        'label' => 'Auth rate limiter',
        'status' => $rate_max > 0 ? 'ok' : 'warn',
        'detail' => $rate_max > 0
            ? $rate_max . ' requests / ' . $rate_window . 's'
            : 'Disabled by configuration',
    ),
    array(
        'label' => 'Security headers',
        'status' => function_exists('ns_send_security_headers') ? 'ok' : 'warn',
        'detail' => 'Applied by db_config.php',
    ),
    array(
        'label' => 'HTTPS transport',
        'status' => $https ? 'ok' : 'info',
        'detail' => $https ? 'Encrypted connection' : 'Local HTTP',
    ),
);

$root_htaccess_path = $project_root . DIRECTORY_SEPARATOR . '.htaccess';
$root_htaccess = '';

if (is_file($root_htaccess_path) && is_readable($root_htaccess_path)) {
    $root_htaccess = (string) file_get_contents($root_htaccess_path);
}

$web_configs = array();

foreach (array('.', 'storage', 'includes', 'uploads') as $directory) {
    $candidate = $project_root . DIRECTORY_SEPARATOR
        . ($directory === '.' ? '' : $directory . DIRECTORY_SEPARATOR)
        . 'web.config';

    if (is_file($candidate)) {
        $web_configs[] = sq_relative_path($candidate, $project_root);
    }
}

$server_software = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
$is_iis = stripos($server_software, 'iis') !== false
    || stripos($server_software, 'microsoft') !== false;

$file_protection_checks = array(
    array(
        'label' => 'Root .htaccess',
        'status' => is_file($root_htaccess_path) ? 'ok' : 'warn',
        'detail' => is_file($root_htaccess_path) ? 'Present' : 'Missing',
    ),
    array(
        'label' => 'Blocks .env / .sql / .log',
        'status' => (strpos($root_htaccess, '.env') !== false
            && strpos($root_htaccess, '.sql') !== false) ? 'ok' : 'warn',
        'detail' => 'Sensitive file extensions',
    ),
    array(
        'label' => 'Blocks source folders',
        'status' => strpos($root_htaccess, 'includes|database|sql|push-server|storage') !== false
            ? 'ok' : 'warn',
        'detail' => 'includes/, database/, storage/',
    ),
    array(
        'label' => 'Blocks PHP in uploads/',
        'status' => strpos($root_htaccess, 'uploads/') !== false ? 'ok' : 'warn',
        'detail' => 'Uploaded files stay static',
    ),
    array(
        'label' => 'storage/.htaccess',
        'status' => is_file($storage_dir . DIRECTORY_SEPARATOR . '.htaccess') ? 'ok' : 'warn',
        'detail' => 'Deny direct access to logs',
    ),
    array(
        'label' => 'IIS web.config',
        'status' => !empty($web_configs) ? 'ok' : ($is_iis ? 'warn' : 'info'),
        'detail' => !empty($web_configs)
            ? implode(', ', $web_configs)
            : ($is_iis ? 'IIS detected, no web.config found' : 'Not needed on Apache'),
    ),
);

$security_warn_count = 0;

foreach (array_merge($security_checks, $file_protection_checks) as $check) {
    if (($check['status'] ?? '') === 'warn') {
        $security_warn_count++;
    }
}

// =========================================================
// RATE-LIMIT + LOGIN SECURITY ACTIVITY
// =========================================================

$rate_rows = array();
$rate_error = '';
$now = time();

try {
    $rate_stmt = $conn->query(
        'SELECT bucket_key, hits, window_started, updated_at
         FROM request_rate_limits
         ORDER BY updated_at DESC
         LIMIT 10'
    );
    $rate_rows = $rate_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $rate_exception) {
    $rate_error = 'No rate-limit activity recorded yet.';
}

$login_rows = array();
$login_data_error = '';
$login_lock_active = false;
$login_lock_reason = '';
$blocked_ip_count = 0;
$blocked_ips = array();

try {
    $login_rows = $conn->query(
        'SELECT email_attempted, ip_address, attempt_status, details, created_at
         FROM login_security_logs
         ORDER BY id DESC
         LIMIT 8'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $login_exception) {
    $login_data_error = 'No login-security events recorded yet.';
}

try {
    $lock_row = $conn->query(
        'SELECT login_locked, lock_reason FROM login_security_control WHERE id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    if ($lock_row) {
        $login_lock_active = (bool) $lock_row['login_locked'];
        $login_lock_reason = (string) ($lock_row['lock_reason'] ?? '');
    }
} catch (Throwable $lock_exception) {
    // Table is created by the admin dashboard when needed.
}

try {
    $blocked_ip_count = (int) $conn->query(
        'SELECT COUNT(*) FROM login_security_blocklist'
    )->fetchColumn();

    $blocked_ips = $conn->query(
        'SELECT blocked_ip, email_attempted, blocked_at
         FROM login_security_blocklist
         ORDER BY blocked_at DESC
         LIMIT 5'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $blocklist_exception) {
    // Table is created by the admin dashboard when needed.
}

// =========================================================
// COMPATIBILITY / ENVIRONMENT
// =========================================================

$required_extensions = function_exists('ns_required_extensions')
    ? ns_required_extensions()
    : array('pdo', 'pdo_mysql', 'json', 'session', 'openssl');

$optional_extensions = function_exists('ns_optional_extensions')
    ? ns_optional_extensions()
    : array('mbstring', 'curl', 'fileinfo', 'zip', 'gd', 'intl', 'apcu', 'zlib');

$default_charset = (string) ini_get('default_charset');
$utf8_ok = strcasecmp($default_charset === '' ? 'UTF-8' : $default_charset, 'UTF-8') === 0;
$mb_encoding = function_exists('mb_internal_encoding')
    ? (string) mb_internal_encoding()
    : 'n/a';
$php_supported = version_compare(PHP_VERSION, '8.0.0', '>=');

// =========================================================
// QUALITY MODEL SUMMARY
// =========================================================

$quality_modules = array(
    'Security' => array(
        'file' => 'includes/security.php',
        'ok' => function_exists('ns_send_security_headers') && function_exists('ns_rate_limit'),
        'note' => 'Response headers, CSRF helpers, rate limiting',
    ),
    'Reliability' => array(
        'file' => 'includes/reliability.php',
        'ok' => function_exists('ns_health_snapshot') && function_exists('ns_log'),
        'note' => 'Request tracing, structured logs, retry, health',
    ),
    'Functionality' => array(
        'file' => 'includes/validation.php',
        'ok' => function_exists('ns_json_response') && function_exists('ns_clean_text'),
        'note' => 'Validation, JSON responses, friendly errors',
    ),
    'Performance efficiency' => array(
        'file' => 'includes/performance.php',
        'ok' => function_exists('ns_cache_get') && function_exists('ns_measure'),
        'note' => 'Cache API, cache headers, slow-query timing',
    ),
    'Compatibility' => array(
        'file' => 'includes/compatibility.php',
        'ok' => function_exists('ns_compat_report') && function_exists('ns_missing_extensions'),
        'note' => 'PHP guard, polyfills, extension diagnostics',
    ),
);

$active_module_count = 0;

foreach ($quality_modules as $module) {
    if (!empty($module['ok'])) {
        $active_module_count++;
    }
}

$overall_status = 'ok';
$overall_label = 'Operational';

if (!$health_ok) {
    $overall_status = 'warn';
    $overall_label = 'Needs attention';
} elseif ($security_warn_count > 0) {
    $overall_status = 'info';
    $overall_label = 'Operational with notes';
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#f8f5ff">
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <title>NoteSphere - System Quality</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script>
        (function () {
            try {
                if (localStorage.getItem('notesphere_admin_theme') === 'dark') {
                    document.documentElement.classList.add('dark-mode');
                }
            } catch (error) {}
        })();
    </script>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #7c3aed;
            --primary-light: #a855f7;
            --background: #f8f5ff;
            --card: #ffffff;
            --text: #1b1533;
            --muted: #66617f;
            --border: rgba(124, 58, 237, .14);
            --sidebar: #ffffff;
            --success: #16a34a;
            --warning: #f59e0b;
            --danger: #dc2626;
            --info: #2563eb;
            --shadow: 0 10px 28px rgba(76, 29, 149, .10);
            --gradient: linear-gradient(120deg, #7c3aed 0%, #db2777 52%, #2563eb 100%);
            --code-bg: rgba(124, 58, 237, .07);
        }

        html.dark-mode {
            --primary: #8b5cf6;
            --primary-light: #c084fc;
            --background: #0b0718;
            --card: #1a1233;
            --text: #faf7ff;
            --muted: #b9aed6;
            --border: rgba(168, 85, 247, .22);
            --sidebar: #1a1233;
            --shadow: 0 12px 32px rgba(5, 2, 16, .42);
            --code-bg: rgba(168, 85, 247, .12);
        }

        body {
            min-height: 100vh;
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', sans-serif;
            background: var(--background);
            color: var(--text);
            -webkit-font-smoothing: antialiased;
        }

        a {
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        code {
            padding: 2px 6px;
            border-radius: 6px;
            background: var(--code-bg);
            font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
            font-size: .82em;
            overflow-wrap: anywhere;
        }

        /* =====================================================
           SIDEBAR (same design as the admin dashboard)
        ====================================================== */

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 250px;
            z-index: 100;
            padding: 25px 18px;
            display: flex;
            flex-direction: column;
            overflow-y: auto;
            background: var(--sidebar);
            border-right: 1px solid var(--border);
            transition: transform .25s ease;
        }

        .logo-section {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 5px 10px 25px;
            margin-bottom: 25px;
            border-bottom: 1px solid var(--border);
        }

        .logo-section img {
            width: 48px;
            height: auto;
        }

        .logo-text {
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -.03em;
            color: var(--primary);
        }

        html.dark-mode .logo-text {
            color: #ffffff;
        }

        .admin-label {
            padding: 0 10px 4px;
            font-size: 13px;
            font-weight: 700;
        }

        .admin-role-label {
            padding: 0 10px 18px;
            font-size: 11px;
            color: var(--muted);
        }

        .sidebar-menu {
            display: flex;
            flex: 1;
            flex-direction: column;
            gap: 7px;
        }

        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            border-radius: 10px;
            color: var(--muted);
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            transition: .2s ease;
        }

        .sidebar-link svg {
            width: 19px;
            height: 19px;
            flex-shrink: 0;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .sidebar-link:hover {
            background: rgba(168, 85, 247, .12);
            color: var(--primary);
        }

        .sidebar-link.active {
            background: var(--gradient);
            color: #ffffff;
        }

        .sidebar-link.logout {
            margin-top: auto;
        }

        .sidebar-link.logout:hover {
            color: #db2777;
        }

        /* =====================================================
           MAIN / TOPBAR
        ====================================================== */

        .main {
            margin-left: 250px;
            min-width: 0;
        }

        .topbar {
            position: sticky;
            top: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            min-height: 76px;
            padding: 12px 30px;
            background: var(--card);
            border-bottom: 1px solid var(--border);
        }

        .page-heading h1 {
            font-size: 22px;
            letter-spacing: -.03em;
        }

        .page-heading p {
            margin-top: 4px;
            font-size: 12px;
            color: var(--muted);
        }

        .topbar-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .icon-btn,
        .menu-toggle {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--card);
            color: var(--text);
            text-decoration: none;
            cursor: pointer;
            transition: .2s ease;
        }

        .icon-btn:hover,
        .menu-toggle:hover {
            border-color: rgba(168, 85, 247, .4);
            background: rgba(168, 85, 247, .1);
            color: var(--primary-light);
        }

        .icon-btn svg,
        .menu-toggle svg {
            width: 18px;
            height: 18px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .menu-toggle {
            display: none;
            flex-shrink: 0;
        }

        /* =====================================================
           CONTENT
        ====================================================== */

        .content {
            width: 100%;
            max-width: 1600px;
            padding: 28px 30px 46px;
        }

        .hero {
            position: relative;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 22px;
            margin-bottom: 20px;
            padding: 26px 28px;
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 20px;
            background:
                radial-gradient(circle at 8% 0%, rgba(168, 85, 247, .16), transparent 55%),
                radial-gradient(circle at 92% 100%, rgba(59, 130, 246, .14), transparent 55%),
                var(--card);
            box-shadow: var(--shadow);
        }

        .hero::before {
            content: '';
            position: absolute;
            inset: 0 0 auto;
            height: 4px;
            background: var(--gradient);
        }

        .eyebrow {
            display: inline-block;
            margin-bottom: 9px;
            padding: 4px 10px;
            border: 1px solid rgba(168, 85, 247, .35);
            border-radius: 999px;
            color: var(--primary);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .hero h2 {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            font-size: 24px;
            letter-spacing: -.04em;
        }

        .hero p {
            max-width: 760px;
            margin-top: 8px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .hero-meta {
            display: flex;
            flex-direction: column;
            gap: 6px;
            color: var(--muted);
            font-size: 11px;
            text-align: right;
        }

        .hero-meta code {
            align-self: flex-end;
        }

        /* =====================================================
           STATS
        ====================================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .stat-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 18px;
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--card);
            box-shadow: var(--shadow);
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 12px;
            background: linear-gradient(140deg, rgba(124, 58, 237, .16), rgba(168, 85, 247, .12));
            color: var(--primary);
        }

        .stat-icon svg {
            width: 20px;
            height: 20px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .stat-number {
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -.03em;
        }

        .stat-label {
            margin-top: 2px;
            font-size: 11px;
            color: var(--muted);
        }

        /* =====================================================
           CARDS / GRID
        ====================================================== */

        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            align-items: start;
        }

        .span-2 {
            grid-column: span 2;
        }

        .card {
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: var(--card);
            box-shadow: var(--shadow);
        }

        .card-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
            padding: 20px 22px;
            border-bottom: 1px solid var(--border);
            background: linear-gradient(180deg, rgba(168, 85, 247, .035), transparent);
        }

        .card-head h3 {
            font-size: 15px;
            letter-spacing: -.02em;
        }

        .card-head p {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .card-body {
            padding: 20px 22px 22px;
        }

        /* =====================================================
           BADGES
        ====================================================== */

        .badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 9px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .02em;
            white-space: nowrap;
        }

        .badge.ok {
            color: #15803d;
            background: rgba(22, 163, 74, .12);
            border-color: rgba(22, 163, 74, .25);
        }

        .badge.warn,
        .badge.warning {
            color: #b45309;
            background: rgba(245, 158, 11, .14);
            border-color: rgba(245, 158, 11, .28);
        }

        .badge.info {
            color: #1d4ed8;
            background: rgba(37, 99, 235, .12);
            border-color: rgba(37, 99, 235, .22);
        }

        .badge.error {
            color: #b91c1c;
            background: rgba(220, 38, 38, .12);
            border-color: rgba(220, 38, 38, .24);
        }

        .badge.slow {
            color: #7c3aed;
            background: rgba(124, 58, 237, .12);
            border-color: rgba(124, 58, 237, .24);
        }

        html.dark-mode .badge.ok {
            color: #4ade80;
        }

        html.dark-mode .badge.warn,
        html.dark-mode .badge.warning {
            color: #fbbf24;
        }

        html.dark-mode .badge.info {
            color: #93c5fd;
        }

        html.dark-mode .badge.error {
            color: #f87171;
        }

        html.dark-mode .badge.slow {
            color: #c084fc;
        }

        /* =====================================================
           HEALTH TILES
        ====================================================== */

        .health-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .health-tile {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: rgba(255, 255, 255, .35);
        }

        html.dark-mode .health-tile {
            background: rgba(255, 255, 255, .025);
        }

        .health-tile.ok {
            border-color: rgba(22, 163, 74, .22);
        }

        .health-tile.warn {
            border-color: rgba(245, 158, 11, .3);
        }

        .health-dot {
            width: 9px;
            height: 9px;
            flex-shrink: 0;
            border-radius: 50%;
            background: var(--success);
            box-shadow: 0 0 0 4px rgba(22, 163, 74, .13);
        }

        .health-tile.warn .health-dot {
            background: var(--warning);
            box-shadow: 0 0 0 4px rgba(245, 158, 11, .15);
        }

        .health-copy {
            flex: 1;
            min-width: 0;
        }

        .health-copy strong {
            display: block;
            font-size: 12px;
        }

        .health-copy small {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            overflow-wrap: anywhere;
        }

        /* =====================================================
           CHECK LISTS
        ====================================================== */

        .split {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 26px;
        }

        .subhead {
            margin: 22px 0 10px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .subhead:first-child {
            margin-top: 0;
        }

        .check-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            list-style: none;
        }

        .check-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .check-copy {
            min-width: 0;
        }

        .check-copy strong {
            display: block;
            font-size: 12px;
        }

        .check-copy small {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            overflow-wrap: anywhere;
        }

        /* =====================================================
           TABLES
        ====================================================== */

        .table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 12px;
        }

        .data-table {
            width: 100%;
            min-width: 560px;
            border-collapse: collapse;
            font-size: 12px;
        }

        .data-table.compact {
            min-width: 420px;
        }

        .data-table th {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border);
            background: rgba(124, 58, 237, .05);
            color: var(--muted);
            font-size: 10px;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: .06em;
            white-space: nowrap;
        }

        .data-table td {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border);
            vertical-align: top;
        }

        .data-table tbody tr:last-child td {
            border-bottom: none;
        }

        .data-table tbody tr:hover {
            background: rgba(168, 85, 247, .05);
        }

        .nowrap {
            white-space: nowrap;
        }

        .req-id {
            font-size: 10px;
            word-break: break-all;
        }

        .log-message {
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .log-context {
            margin-top: 4px;
            color: var(--muted);
            font-size: 10px;
            overflow-wrap: anywhere;
        }

        .log-source {
            margin-top: 4px;
            color: var(--muted);
            font-size: 9px;
            opacity: .8;
        }

        /* =====================================================
           MISC
        ====================================================== */

        .empty-state {
            padding: 22px;
            border: 1px dashed var(--border);
            border-radius: 12px;
            background: rgba(168, 85, 247, .03);
            color: var(--muted);
            font-size: 12px;
            text-align: center;
        }

        .empty-state.small {
            padding: 14px;
            font-size: 11px;
        }

        .file-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 14px;
        }

        .file-chip {
            display: flex;
            flex-direction: column;
            gap: 2px;
            padding: 7px 10px;
            border: 1px solid var(--border);
            border-radius: 9px;
            font-size: 10px;
        }

        .file-chip small {
            color: var(--muted);
        }

        .kv-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .kv-grid > div {
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .kv-grid span {
            display: block;
            color: var(--muted);
            font-size: 10px;
        }

        .kv-grid strong {
            display: block;
            margin-top: 3px;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .chip-row {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .chip {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 8px;
            border: 1px solid var(--border);
            border-radius: 999px;
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
        }

        .chip.ok {
            color: #15803d;
            background: rgba(22, 163, 74, .1);
            border-color: rgba(22, 163, 74, .22);
        }

        .chip.warn {
            color: #b45309;
            background: rgba(245, 158, 11, .12);
            border-color: rgba(245, 158, 11, .24);
        }

        html.dark-mode .chip.ok {
            color: #4ade80;
        }

        html.dark-mode .chip.warn {
            color: #fbbf24;
        }

        .mini-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 9px 0;
            border-bottom: 1px dashed var(--border);
            font-size: 12px;
        }

        .mini-row:last-child {
            border-bottom: none;
        }

        .mini-row span {
            color: var(--muted);
        }

        .notice {
            margin-bottom: 14px;
            padding: 11px 13px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font-size: 11px;
        }

        .notice.warn {
            color: #92400e;
            background: rgba(245, 158, 11, .1);
            border-color: rgba(245, 158, 11, .25);
        }

        html.dark-mode .notice.warn {
            color: #fbbf24;
        }

        .muted {
            color: var(--muted);
        }

        .small {
            font-size: 10px;
        }

        .footnote {
            margin-top: 20px;
            color: var(--muted);
            font-size: 10px;
            line-height: 1.6;
            text-align: center;
        }

        /* =====================================================
           RESPONSIVE
        ====================================================== */

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .grid {
                grid-template-columns: 1fr;
            }

            .span-2 {
                grid-column: auto;
            }

            .split {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 900px) {
            .sidebar {
                transform: translateX(-100%);
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main {
                margin-left: 0;
            }

            .menu-toggle {
                display: grid;
            }

            .topbar {
                padding: 12px 18px;
            }

            .hero-meta {
                text-align: left;
            }

            .hero-meta code {
                align-self: flex-start;
            }
        }

        @media (max-width: 600px) {
            .content {
                padding: 18px 14px 32px;
            }

            .stats-grid,
            .health-grid,
            .kv-grid {
                grid-template-columns: 1fr;
            }

            .card-head {
                flex-direction: column;
            }

            .page-heading p {
                display: none;
            }

            .hero {
                padding: 22px 18px;
            }

            .hero h2 {
                font-size: 20px;
            }
        }
    </style>

    <link rel="stylesheet" href="admin_dark_controls.css">
</head>

<body>

<!-- =========================================================
     SIDEBAR
========================================================== -->
<aside class="sidebar" id="adminSidebar">

    <div class="logo-section">
        <img src="../assets/icon-512-maskable.png?v=8" alt="NoteSphere logo">
        <div class="logo-text">NoteSphere</div>
    </div>

    <div class="admin-label"><?= sq_e($admin_name) ?></div>
    <div class="admin-role-label">Administrator</div>

    <nav class="sidebar-menu">

        <a href="admin_dashboard.php" class="sidebar-link">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5L12 3l9 7.5"></path><path d="M5 9.5V21h14V9.5"></path><path d="M9 21v-7h6v7"></path></svg>
            </span>
            <span>Dashboard</span>
        </a>

        <a href="manage_users.php" class="sidebar-link">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
            </span>
            <span>Manage Users</span>
        </a>

        <a href="manage_notes.php" class="sidebar-link">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v16H4z"></path><path d="M8 8h8"></path><path d="M8 12h8"></path><path d="M8 16h5"></path></svg>
            </span>
            <span>Manage Notes</span>
        </a>

        <a href="manage_helpboard.php" class="sidebar-link">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M9.5 9a2.5 2.5 0 1 1 4.2 1.8c-.9.8-1.7 1.3-1.7 2.7"></path><path d="M12 17h.01"></path></svg>
            </span>
            <span>Helpboard</span>
        </a>

        <a href="announcement_control.php" class="sidebar-link">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10v4a1 1 0 0 0 1 1h2l4 4V5L6 9H4a1 1 0 0 0-1 1z"></path><path d="M15 8a5 5 0 0 1 0 8"></path></svg>
            </span>
            <span>Admin Announcement</span>
        </a>

        <a href="system_quality.php" class="sidebar-link active">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h4l2 5 4-10 2 5h6"></path></svg>
            </span>
            <span>System Quality</span>
        </a>

        <a href="../auth/logout.php" class="sidebar-link logout">
            <span class="sidebar-icon">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5"></path><path d="M15 12H3"></path><path d="M21 3v18"></path></svg>
            </span>
            <span>Logout</span>
        </a>

    </nav>

</aside>

<main class="main">

    <!-- =====================================================
         TOPBAR
    ====================================================== -->
    <header class="topbar">

        <button class="menu-toggle" id="menuToggle" type="button" aria-label="Toggle menu">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16"></path><path d="M4 12h16"></path><path d="M4 18h16"></path></svg>
        </button>

        <div class="page-heading">
            <h1>System Quality</h1>
            <p>Read-only diagnostics for reliability, security, performance and compatibility.</p>
        </div>

        <div class="topbar-actions">
            <a class="icon-btn" href="system_quality.php" title="Refresh diagnostics" aria-label="Refresh diagnostics">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a9 9 0 1 1-2.64-6.36"></path><path d="M21 3v6h-6"></path></svg>
            </a>
            <button class="icon-btn" id="themeToggle" type="button" title="Toggle theme" aria-label="Toggle theme">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2"></path><path d="M12 20v2"></path><path d="M4.93 4.93l1.41 1.41"></path><path d="M17.66 17.66l1.41 1.41"></path><path d="M2 12h2"></path><path d="M20 12h2"></path><path d="M6.34 17.66l-1.41 1.41"></path><path d="M19.07 4.93l-1.41 1.41"></path></svg>
            </button>
        </div>

    </header>

    <section class="content">

        <!-- =================================================
             HERO
        ================================================== -->
        <section class="hero">
            <div>
                <span class="eyebrow">ISO/IEC 25010 quality monitor</span>
                <h2>
                    System status:
                    <span class="badge <?= sq_e($overall_status) ?>"><?= sq_e($overall_label) ?></span>
                </h2>
                <p>
                    Live health, recent logs, security posture and environment details in one place.
                    This page only reads information &mdash; it never changes your data.
                </p>
            </div>
            <div class="hero-meta">
                <span>Request ID</span>
                <code><?= sq_e(ns_request_id()) ?></code>
                <span>Generated <?= sq_e(date('M j, Y g:i A')) ?></span>
            </div>
        </section>

        <!-- =================================================
             QUICK STATS
        ================================================== -->
        <div class="stats-grid">

            <article class="stat-card">
                <div class="stat-icon">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h4l2 5 4-10 2 5h6"></path></svg>
                </div>
                <div>
                    <div class="stat-number"><?= $health_ok ? 'Healthy' : 'Degraded' ?></div>
                    <div class="stat-label">Live health endpoint</div>
                </div>
            </article>

            <article class="stat-card">
                <div class="stat-icon">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 4v5c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V7l7-4z"></path><path d="M9 12l2 2 4-4"></path></svg>
                </div>
                <div>
                    <div class="stat-number"><?= (int) $active_module_count ?>/5</div>
                    <div class="stat-label">ISO quality modules active</div>
                </div>
            </article>

            <article class="stat-card">
                <div class="stat-icon">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4"></path><path d="M12 17h.01"></path><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"></path></svg>
                </div>
                <div>
                    <div class="stat-number"><?= (int) $log_error_count ?></div>
                    <div class="stat-label">Errors in last 50 log lines</div>
                </div>
            </article>

            <article class="stat-card">
                <div class="stat-icon">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
                </div>
                <div>
                    <div class="stat-number"><?= (int) $log_slow_count ?></div>
                    <div class="stat-label">Slow queries in last 50 lines</div>
                </div>
            </article>

        </div>

        <div class="grid">

            <!-- =============================================
                 HEALTH
            ============================================== -->
            <section class="card span-2">

                <div class="card-head">
                    <div>
                        <h3>Reliability &amp; System Status</h3>
                        <p>Live checks from the health endpoint, filesystem writability and maintenance state.</p>
                    </div>
                    <span class="badge <?= $health_ok ? 'ok' : 'warn' ?>">
                        <?= $health_ok ? 'Healthy' : 'Degraded' ?>
                    </span>
                </div>

                <div class="card-body">

                    <?php if ($health_error !== ''): ?>
                        <div class="notice warn"><?= sq_e($health_error) ?></div>
                    <?php endif; ?>

                    <div class="health-grid">

                        <?php foreach ($health_checks as $check_key => $check): ?>
                            <?php $check = is_array($check) ? $check : array(); ?>
                            <div class="health-tile <?= !empty($check['ok']) ? 'ok' : 'warn' ?>">
                                <span class="health-dot" aria-hidden="true"></span>
                                <div class="health-copy">
                                    <strong><?= sq_e($health_labels[$check_key] ?? ucfirst((string) $check_key)) ?></strong>
                                    <small><?= sq_e(sq_health_detail((string) $check_key, $check)) ?></small>
                                </div>
                                <span class="badge <?= !empty($check['ok']) ? 'ok' : 'warn' ?>">
                                    <?= !empty($check['ok']) ? 'OK' : 'Check' ?>
                                </span>
                            </div>
                        <?php endforeach; ?>

                        <?php foreach ($extra_health as $tile): ?>
                            <div class="health-tile <?= !empty($tile['ok']) ? 'ok' : 'warn' ?>">
                                <span class="health-dot" aria-hidden="true"></span>
                                <div class="health-copy">
                                    <strong><?= sq_e($tile['label']) ?></strong>
                                    <small><?= sq_e($tile['detail']) ?></small>
                                </div>
                                <span class="badge <?= !empty($tile['ok']) ? 'ok' : 'warn' ?>">
                                    <?= sq_e($tile['badge']) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>

                    </div>
                </div>

            </section>

            <!-- =============================================
                 SECURITY
            ============================================== -->
            <section class="card span-2">

                <div class="card-head">
                    <div>
                        <h3>Security Status Checklist</h3>
                        <p>Session hardening, CSRF/rate-limit availability and sensitive-folder protection.</p>
                    </div>
                    <span class="badge <?= $security_warn_count > 0 ? 'warn' : 'ok' ?>">
                        <?= $security_warn_count > 0
                            ? (int) $security_warn_count . ' item(s) to review'
                            : 'All protected' ?>
                    </span>
                </div>

                <div class="card-body">
                    <div class="split">

                        <div>
                            <h4 class="subhead">Session &amp; application</h4>
                            <ul class="check-list">
                                <?php foreach ($security_checks as $check): ?>
                                    <li class="check-row">
                                        <div class="check-copy">
                                            <strong><?= sq_e($check['label']) ?></strong>
                                            <small><?= sq_e($check['detail']) ?></small>
                                        </div>
                                        <?= sq_status_badge((string) $check['status']) ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <div>
                            <h4 class="subhead">Sensitive file protection</h4>
                            <ul class="check-list">
                                <?php foreach ($file_protection_checks as $check): ?>
                                    <li class="check-row">
                                        <div class="check-copy">
                                            <strong><?= sq_e($check['label']) ?></strong>
                                            <small><?= sq_e($check['detail']) ?></small>
                                        </div>
                                        <?= sq_status_badge((string) $check['status'], 'Protected') ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                    </div>
                </div>

            </section>

            <!-- =============================================
                 LOGS
            ============================================== -->
            <section class="card span-2">

                <div class="card-head">
                    <div>
                        <h3>Reliability &amp; Performance Logs</h3>
                        <p>
                            Last <?= count($log_entries) ?> lines from
                            <code><?= sq_e(sq_relative_path($log_dir, $project_root)) ?></code>
                            (errors and slow queries included).
                        </p>
                    </div>
                    <span class="badge <?= $log_error_count > 0 ? 'warn' : 'ok' ?>">
                        <?= (int) $log_error_count ?> error(s)
                    </span>
                </div>

                <div class="card-body">

                    <?php if (empty($log_entries)): ?>
                        <div class="empty-state">
                            No log entries yet. Normal activity will appear here automatically.
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Time</th>
                                        <th>Request ID</th>
                                        <th>Level</th>
                                        <th>Message</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($log_entries as $entry): ?>
                                        <?php
                                        $level = sq_log_level($entry);
                                        $context_text = sq_context_text($entry['context'], $project_root);
                                        ?>
                                        <tr>
                                            <td class="nowrap"><?= sq_e(sq_format_time((string) $entry['time'])) ?></td>
                                            <td>
                                                <code class="req-id"><?= sq_e($entry['request_id'] !== '' ? $entry['request_id'] : '—') ?></code>
                                            </td>
                                            <td>
                                                <span class="badge <?= sq_e($level) ?>">
                                                    <?= sq_e($entry['raw'] ? 'RAW' : strtoupper($level)) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="log-message">
                                                    <?= sq_e(sq_mask_text((string) $entry['message'], $project_root)) ?>
                                                </div>
                                                <?php if ($context_text !== ''): ?>
                                                    <div class="log-context"><?= sq_e($context_text) ?></div>
                                                <?php endif; ?>
                                                <div class="log-source">
                                                    <?= sq_e((string) $entry['channel']) ?> &middot; <?= sq_e((string) $entry['file']) ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($log_files)): ?>
                        <div class="file-strip">
                            <?php foreach ($log_files as $log_file): ?>
                                <span class="file-chip">
                                    <strong><?= sq_e($log_file['name']) ?></strong>
                                    <small>
                                        <?= sq_e(sq_bytes($log_file['size'])) ?>
                                        &middot;
                                        <?= sq_e($log_file['modified'] ? date('M j, H:i', (int) $log_file['modified']) : 'n/a') ?>
                                    </small>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                </div>

            </section>

            <!-- =============================================
                 RATE LIMIT ACTIVITY
            ============================================== -->
            <section class="card">

                <div class="card-head">
                    <div>
                        <h3>Rate-Limit Activity</h3>
                        <p>Hashed buckets only &mdash; raw IP addresses are never stored here.</p>
                    </div>
                    <span class="badge <?= $login_lock_active ? 'warn' : 'ok' ?>">
                        <?= $login_lock_active ? 'Login locked' : 'Login open' ?>
                    </span>
                </div>

                <div class="card-body">

                    <div class="mini-row">
                        <span>Login lock</span>
                        <strong><?= $login_lock_active ? 'Locked' : 'Open' ?></strong>
                    </div>
                    <div class="mini-row">
                        <span>Blocked networks</span>
                        <strong><?= (int) $blocked_ip_count ?></strong>
                    </div>

                    <?php if ($login_lock_active && $login_lock_reason !== ''): ?>
                        <p class="muted small" style="margin-top:8px; line-height:1.6;">
                            <?= sq_e($login_lock_reason) ?>
                        </p>
                    <?php endif; ?>

                    <h4 class="subhead">Recent throttled buckets</h4>

                    <?php if (empty($rate_rows)): ?>
                        <div class="empty-state small">
                            <?= sq_e($rate_error !== '' ? $rate_error : 'No throttled requests recorded yet.') ?>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table compact">
                                <thead>
                                    <tr>
                                        <th>Bucket</th>
                                        <th>Hits</th>
                                        <th>Window started</th>
                                        <th>Updated</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rate_rows as $rate_row): ?>
                                        <?php $hits = (int) ($rate_row['hits'] ?? 0); ?>
                                        <tr>
                                            <td><code><?= sq_e(substr((string) ($rate_row['bucket_key'] ?? ''), 0, 12)) ?>…</code></td>
                                            <td><span class="badge <?= $hits >= 30 ? 'warn' : 'info' ?>"><?= $hits ?></span></td>
                                            <td class="nowrap"><?= sq_e(date('M j, H:i', (int) ($rate_row['window_started'] ?? $now))) ?></td>
                                            <td class="nowrap">
                                                <?= sq_e(!empty($rate_row['updated_at'])
                                                    ? date('M j, H:i', (int) strtotime((string) $rate_row['updated_at']))
                                                    : 'n/a') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <h4 class="subhead">Recent login security events</h4>

                    <?php if (empty($login_rows)): ?>
                        <div class="empty-state small">
                            <?= sq_e($login_data_error !== '' ? $login_data_error : 'No login-security events recorded yet.') ?>
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table compact">
                                <thead>
                                    <tr>
                                        <th>Status</th>
                                        <th>Email</th>
                                        <th>IP</th>
                                        <th>When</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($login_rows as $login_row): ?>
                                        <?php
                                        $attempt_status = (string) ($login_row['attempt_status'] ?? '');
                                        $status_class = preg_match('/fail|block|alert|throttle|lock/i', $attempt_status) === 1
                                            ? 'warn'
                                            : 'info';
                                        ?>
                                        <tr>
                                            <td><span class="badge <?= sq_e($status_class) ?>"><?= sq_e(sq_truncate($attempt_status, 24)) ?></span></td>
                                            <td><?= sq_e($login_row['email_attempted'] ?? '') ?></td>
                                            <td><code><?= sq_e($login_row['ip_address'] ?? '') ?></code></td>
                                            <td class="nowrap">
                                                <?= sq_e(!empty($login_row['created_at'])
                                                    ? date('M j, H:i', (int) strtotime((string) $login_row['created_at']))
                                                    : 'n/a') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($blocked_ips)): ?>
                        <h4 class="subhead">Blocked networks</h4>
                        <div class="table-wrap">
                            <table class="data-table compact">
                                <thead>
                                    <tr>
                                        <th>IP</th>
                                        <th>Email</th>
                                        <th>Blocked</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($blocked_ips as $blocked): ?>
                                        <tr>
                                            <td><code><?= sq_e($blocked['blocked_ip'] ?? '') ?></code></td>
                                            <td><?= sq_e($blocked['email_attempted'] ?? '') ?></td>
                                            <td class="nowrap">
                                                <?= sq_e(!empty($blocked['blocked_at'])
                                                    ? date('M j, H:i', (int) strtotime((string) $blocked['blocked_at']))
                                                    : 'n/a') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                </div>

            </section>

            <!-- =============================================
                 COMPATIBILITY
            ============================================== -->
            <section class="card">

                <div class="card-head">
                    <div>
                        <h3>Compatibility &amp; Environment</h3>
                        <p>PHP runtime, loaded extensions and UTF-8 text handling.</p>
                    </div>
                    <span class="badge <?= $php_supported ? 'ok' : 'warn' ?>">
                        PHP <?= sq_e(PHP_VERSION) ?>
                    </span>
                </div>

                <div class="card-body">

                    <div class="kv-grid">
                        <div>
                            <span>PHP SAPI</span>
                            <strong><?= sq_e(PHP_SAPI) ?></strong>
                        </div>
                        <div>
                            <span>Operating system</span>
                            <strong><?= sq_e(PHP_OS_FAMILY) ?></strong>
                        </div>
                        <div>
                            <span>Default charset</span>
                            <strong><?= sq_e($default_charset !== '' ? $default_charset : 'UTF-8') ?></strong>
                        </div>
                        <div>
                            <span>UTF-8 status</span>
                            <strong><?= $utf8_ok ? 'OK' : 'Check charset' ?></strong>
                        </div>
                        <div>
                            <span>mbstring encoding</span>
                            <strong><?= sq_e($mb_encoding) ?></strong>
                        </div>
                        <div>
                            <span>Memory limit</span>
                            <strong><?= sq_e((string) ini_get('memory_limit')) ?></strong>
                        </div>
                        <div>
                            <span>Max execution time</span>
                            <strong><?= sq_e((string) ini_get('max_execution_time')) ?>s</strong>
                        </div>
                        <div>
                            <span>Web server</span>
                            <strong><?= sq_e($server_software !== '' ? $server_software : PHP_SAPI) ?></strong>
                        </div>
                    </div>

                    <h4 class="subhead">Required extensions</h4>
                    <div class="chip-row">
                        <?php foreach ($required_extensions as $extension): ?>
                            <?php $loaded = extension_loaded($extension); ?>
                            <span class="chip <?= $loaded ? 'ok' : 'warn' ?>">
                                <?= sq_e($extension) ?><?= $loaded ? ' ✓' : ' ✕' ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                    <h4 class="subhead">Optional extensions</h4>
                    <div class="chip-row">
                        <?php foreach ($optional_extensions as $extension): ?>
                            <?php $loaded = extension_loaded($extension); ?>
                            <span class="chip <?= $loaded ? 'ok' : '' ?>">
                                <?= sq_e($extension) ?><?= $loaded ? ' ✓' : ' –' ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                </div>

            </section>

            <!-- =============================================
                 QUALITY SUMMARY
            ============================================== -->
            <section class="card span-2">

                <div class="card-head">
                    <div>
                        <h3>Functionality &amp; Traceability</h3>
                        <p>ISO/IEC 25010 attributes mapped to the modules in <code>includes/</code>.</p>
                    </div>
                    <span class="badge <?= $active_module_count === 5 ? 'ok' : 'warn' ?>">
                        <?= (int) $active_module_count ?>/5 active
                    </span>
                </div>

                <div class="card-body">

                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Attribute</th>
                                    <th>Module</th>
                                    <th>What it covers</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($quality_modules as $attribute => $module): ?>
                                    <tr>
                                        <td><strong><?= sq_e($attribute) ?></strong></td>
                                        <td><code><?= sq_e($module['file']) ?></code></td>
                                        <td><?= sq_e($module['note']) ?></td>
                                        <td><?= sq_status_badge(!empty($module['ok']) ? 'ok' : 'warn') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <p class="muted small" style="margin-top:12px; line-height:1.6;">
                        Verification steps and configuration notes are documented in <code>QUALITY.md</code>.
                    </p>

                </div>

            </section>

        </div>

        <p class="footnote">
            Read-only diagnostics. Absolute paths and credential-looking values are masked before display;
            database credentials are never shown. Administrator session required.
        </p>

    </section>

</main>

<script>
    (function () {
        var themeButton = document.getElementById('themeToggle');

        if (themeButton) {
            themeButton.addEventListener('click', function () {
                var isDark = document.documentElement.classList.toggle('dark-mode');

                try {
                    localStorage.setItem('notesphere_admin_theme', isDark ? 'dark' : 'light');
                } catch (error) {}
            });
        }

        var menuButton = document.getElementById('menuToggle');
        var sidebar = document.getElementById('adminSidebar');

        if (menuButton && sidebar) {
            menuButton.addEventListener('click', function () {
                sidebar.classList.toggle('open');
            });
        }
    })();
</script>

</body>

</html>
