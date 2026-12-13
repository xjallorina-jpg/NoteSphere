<?php
/**
 * NoteSphere - Reliability layer
 * ---------------------------------------------------------------------------
 * Quality model: RELIABILITY (ISO/IEC 25010)
 *
 * Adds fault tolerance and observability without changing any existing
 * behaviour:
 *   - a request id for tracing one request across logs;
 *   - structured, redacted logging that never throws;
 *   - retry-with-backoff for transient failures (used by the DB connection);
 *   - a safe transaction helper;
 *   - an optional maintenance mode with a friendly page;
 *   - a health snapshot used by health.php.
 */

if (!defined('NOTESPHERE_RELIABILITY_LOADED')) {
    define('NOTESPHERE_RELIABILITY_LOADED', true);

    /**
     * Unique id for this request, also exposed as the X-Request-ID header.
     */
    function ns_request_id(): string
    {
        static $requestId = null;

        if ($requestId !== null) {
            return $requestId;
        }

        try {
            $requestId = bin2hex(random_bytes(8));
        } catch (Throwable $randomError) {
            $requestId = substr(sha1(uniqid('', true)), 0, 16);
        }

        if (
            PHP_SAPI !== 'cli'
            && !headers_sent()
            && !defined('NS_REQUEST_ID_HEADER_SENT')
        ) {
            define('NS_REQUEST_ID_HEADER_SENT', true);
            @header('X-Request-ID: ' . $requestId);
        }

        return $requestId;
    }

    /**
     * Writable directory for application logs.
     *
     * Tries (in order): NOTESPHERE_LOG_DIR, <project>/storage/logs, system temp.
     * Returns '' when nothing is writable; callers then fall back to error_log.
     */
    function ns_log_dir(): string
    {
        static $resolved = null;

        if ($resolved !== null) {
            return $resolved;
        }

        $candidates = array();

        $configured = function_exists('ns_env') ? trim((string) ns_env('NOTESPHERE_LOG_DIR', '')) : '';

        if ($configured !== '') {
            $candidates[] = rtrim($configured, '/\\');
        }

        $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        $candidates[] = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'notesphere-logs';

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            if (!is_dir($candidate)) {
                @mkdir($candidate, 0775, true);
            }

            if (is_dir($candidate) && is_writable($candidate)) {
                $resolved = $candidate;

                return $resolved;
            }
        }

        $resolved = '';

        return $resolved;
    }

    /**
     * Remove secrets from log context (recursively).
     *
     * @param mixed $value
     * @return mixed
     */
    function ns_redact($value, int $depth = 0)
    {
        if ($depth > 6) {
            return '[depth-limit]';
        }

        if (is_array($value)) {
            $clean = array();

            foreach ($value as $key => $item) {
                $keyString = strtolower((string) $key);

                if (preg_match('/pass|secret|token|api[_-]?key|authorization|cookie|session|csrf|private[_-]?key/', $keyString)) {
                    $clean[$key] = '[redacted]';
                    continue;
                }

                $clean[$key] = ns_redact($item, $depth + 1);
            }

            return $clean;
        }

        if (is_object($value)) {
            return '[object ' . get_class($value) . ']';
        }

        if (is_string($value) && strlen($value) > 2000) {
            return substr($value, 0, 2000) . '...[truncated]';
        }

        return $value;
    }

    /**
     * Write one structured log line. Never throws and never exposes secrets.
     *
     * @param array<string, mixed> $context
     */
    function ns_log(string $channel, string $message, array $context = array()): void
    {
        try {
            $record = array(
                'time' => gmdate('c'),
                'request_id' => ns_request_id(),
                'channel' => $channel,
                'message' => $message,
            );

            if (!empty($context)) {
                $record['context'] = ns_redact($context);
            }

            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

            if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
                $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
            }

            $line = json_encode($record, $flags);

            if ($line === false) {
                $line = '{"time":"' . gmdate('c') . '","channel":"' . $channel . '","message":"[unencodable log record]"}';
            }

            if (strlen($line) > 8000) {
                $line = substr($line, 0, 8000) . '...[truncated]';
            }

            $directory = ns_log_dir();

            if ($directory !== '') {
                $file = $directory . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';

                if (@file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX) !== false) {
                    return;
                }
            }

            @error_log('NoteSphere [' . $channel . '] ' . $message . ' ' . $line);
        } catch (Throwable $logError) {
            // Logging must never take the application down.
            @error_log('NoteSphere log failure: ' . $logError->getMessage());
        }
    }

    /**
     * Run an operation and retry it on failure with exponential backoff.
     *
     * @param callable $operation  Receives the attempt number (1-based).
     * @param callable|null $onError Receives the Throwable and the attempt number.
     * @return mixed The operation result.
     */
    function ns_retry(callable $operation, int $attempts = 3, int $baseDelayMs = 100, ?callable $onError = null)
    {
        $attempts = max(1, $attempts);
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $operation($attempt);
            } catch (Throwable $error) {
                $lastError = $error;

                if ($onError !== null) {
                    try {
                        $onError($error, $attempt);
                    } catch (Throwable $ignored) {
                        // A failing error callback must not mask the real error.
                    }
                }

                if ($attempt < $attempts) {
                    $delay = $baseDelayMs * (2 ** ($attempt - 1));
                    $delay += mt_rand(0, max(1, (int) ($delay / 2)));
                    usleep($delay * 1000);
                }
            }
        }

        throw $lastError;
    }

    /**
     * Run a callback inside a transaction, rolling back on any error.
     *
     * @return mixed The callback result.
     */
    function ns_db_transaction(PDO $pdo, callable $work)
    {
        $startedHere = false;

        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedHere = true;
            }

            $result = $work($pdo);

            if ($startedHere) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $error) {
            if ($startedHere && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                    ns_log('database', 'Transaction rollback failed', array('error' => $rollbackError->getMessage()));
                }
            }

            throw $error;
        }
    }

    /**
     * True when the optional maintenance page should be shown.
     */
    function ns_maintenance_active(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }

        if (!ns_env_bool('MAINTENANCE_MODE', false)) {
            return false;
        }

        // Health checks must always work so monitoring can see the state.
        $path = strtolower((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

        if ($path !== '' && substr($path, -11) === '/health.php') {
            return false;
        }

        // Optional bypass for the administrator: /page.php?ns_bypass=TOKEN.
        $expected = trim((string) ns_env('MAINTENANCE_BYPASS', ''));

        if ($expected !== '') {
            $provided = (string) ($_GET['ns_bypass'] ?? $_COOKIE['ns_maintenance_bypass'] ?? '');

            if ($provided !== '' && hash_equals($expected, $provided)) {
                if (!headers_sent()) {
                    setcookie('ns_maintenance_bypass', $provided, array(
                        'expires' => time() + 3600,
                        'path' => '/',
                        'secure' => function_exists('ns_security_is_https') ? ns_security_is_https() : false,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ));
                }

                return false;
            }
        }

        return true;
    }

    /**
     * Friendly 503 page for maintenance mode, then stop the request.
     */
    function ns_maintenance_page(): void
    {
        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 3600');
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>Under maintenance | NoteSphere</title>'
            . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;'
            . 'font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#0b0718;color:#faf7ff}'
            . '.card{max-width:520px;padding:34px 28px;border:1px solid rgba(168,85,247,.24);'
            . 'border-radius:18px;background:#1a1233;text-align:center;box-shadow:0 12px 32px rgba(5,2,16,.42)}'
            . '.dot{display:inline-block;width:10px;height:10px;border-radius:50%;background:#ec4899;'
            . 'box-shadow:0 0 0 5px rgba(236,72,153,.14);margin-bottom:14px}'
            . 'h1{margin:0 0 10px;font-size:1.35rem}p{margin:.5rem 0;color:#b9aed6;line-height:1.6}'
            . '.btn{display:inline-block;margin-top:18px;padding:11px 18px;border-radius:11px;'
            . 'background:linear-gradient(120deg,#8b5cf6,#ec4899 52%,#3b82f6);color:#fff;'
            . 'font-weight:700;text-decoration:none}</style></head><body><div class="card">'
            . '<span class="dot" aria-hidden="true"></span>'
            . '<h1>NoteSphere is under maintenance</h1>'
            . '<p>We are upgrading the system right now. Your data is safe.</p>'
            . '<p>Please check back in a few minutes.</p>'
            . '<a class="btn" href="/">Try again</a>'
            . '</div></body></html>';

        exit;
    }

    /**
     * Non-sensitive health snapshot for health.php and support tooling.
     *
     * @return array<string, mixed>
     */
    function ns_health_snapshot(?PDO $pdo = null): array
    {
        $checks = array();

        // Version/extension details are only exposed when explicitly enabled.
        $showDetails = ns_env_bool('HEALTH_DETAILS', ns_env_bool('APP_DEBUG', false));

        $phpCheck = array('ok' => version_compare(PHP_VERSION, '8.0.0', '>='));

        if ($showDetails) {
            $phpCheck['version'] = PHP_VERSION;
        }

        $checks['php'] = $phpCheck;

        $missingExtensions = function_exists('ns_missing_extensions') ? ns_missing_extensions(true) : array();
        $checks['extensions'] = array(
            'ok' => empty($missingExtensions),
            'missing' => array_values($missingExtensions),
        );

        if ($pdo instanceof PDO) {
            try {
                $pdo->query('SELECT 1')->fetchColumn();
                $checks['database'] = array('ok' => true);
            } catch (Throwable $databaseError) {
                $checks['database'] = array('ok' => false);
                ns_log('database', 'Health check query failed', array('error' => $databaseError->getMessage()));
            }
        }

        $uploadsDirectory = function_exists('ns_uploads_root')
            ? ns_uploads_root()
            : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';

        if (!is_dir($uploadsDirectory)) {
            @mkdir($uploadsDirectory, 0775, true);
        }

        $checks['uploads'] = array(
            'ok' => is_dir($uploadsDirectory) && is_writable($uploadsDirectory),
        );

        $checks['logs'] = array(
            'ok' => ns_log_dir() !== '',
        );

        $checks['cache'] = array(
            'ok' => function_exists('apcu_fetch'),
            'driver' => function_exists('apcu_fetch') ? 'apcu' : 'request',
        );

        if ($showDetails && function_exists('ns_compat_report')) {
            $checks['compatibility'] = ns_compat_report();
        }

        $ok = true;

        foreach (array('php', 'extensions', 'database', 'uploads', 'logs') as $requiredCheck) {
            if (isset($checks[$requiredCheck]) && empty($checks[$requiredCheck]['ok'])) {
                $ok = false;
            }
        }

        return array(
            'status' => $ok ? 'ok' : 'degraded',
            'ok' => $ok,
            'time' => gmdate('c'),
            'request_id' => ns_request_id(),
            'checks' => $checks,
        );
    }
}
