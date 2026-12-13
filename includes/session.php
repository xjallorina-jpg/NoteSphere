<?php
/**
 * NoteSphere - Session bootstrap
 *
 * Vercel Functions are short-lived and do not share a writable filesystem, so
 * PHP's default file-based sessions would randomly log users out. On Vercel
 * (or when DB_SESSIONS=1) sessions are stored in the MySQL database instead.
 *
 * Locally, PHP's native file sessions are still used unless DB_SESSIONS=1.
 */

if (!defined('NOTESPHERE_SESSION_LOADED')) {
    define('NOTESPHERE_SESSION_LOADED', true);

    if (!class_exists('NsDbSessionHandler', false)) {
        class NsDbSessionHandler implements SessionHandlerInterface
        {
            private PDO $pdo;
            private int $lifetime;

            public function __construct(PDO $pdo, int $lifetime = 0)
            {
                $this->pdo = $pdo;
                $this->lifetime = $lifetime > 0 ? $lifetime : 43200;
            }

            public function open(string $path, string $name): bool
            {
                return true;
            }

            public function close(): bool
            {
                return true;
            }

            public function read(string $id): string|false
            {
                try {
                    $stmt = $this->pdo->prepare(
                        'SELECT data FROM php_sessions
                         WHERE id = ? AND last_activity >= ? LIMIT 1'
                    );
                    $stmt->execute([$id, time() - $this->lifetime]);
                    $data = $stmt->fetchColumn();

                    return is_string($data) ? $data : '';
                } catch (Throwable $e) {
                    error_log('NoteSphere session read failed: ' . $e->getMessage());

                    return '';
                }
            }

            public function write(string $id, string $data): bool
            {
                try {
                    $stmt = $this->pdo->prepare(
                        'INSERT INTO php_sessions (id, data, last_activity)
                         VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                             data = VALUES(data),
                             last_activity = VALUES(last_activity)'
                    );

                    return $stmt->execute([$id, $data, time()]);
                } catch (Throwable $e) {
                    error_log('NoteSphere session write failed: ' . $e->getMessage());

                    return false;
                }
            }

            public function destroy(string $id): bool
            {
                try {
                    $stmt = $this->pdo->prepare(
                        'DELETE FROM php_sessions WHERE id = ?'
                    );

                    return $stmt->execute([$id]);
                } catch (Throwable $e) {
                    error_log('NoteSphere session destroy failed: ' . $e->getMessage());

                    return false;
                }
            }

            public function gc(int $max_lifetime): int|false
            {
                try {
                    $stmt = $this->pdo->prepare(
                        'DELETE FROM php_sessions WHERE last_activity < ?'
                    );
                    $stmt->execute([time() - max(1, $max_lifetime)]);

                    return $stmt->rowCount();
                } catch (Throwable $e) {
                    error_log('NoteSphere session gc failed: ' . $e->getMessage());

                    return false;
                }
            }
        }
    }

    /**
     * Create the shared session table once per process/request when needed.
     */
    function ns_ensure_session_table(PDO $pdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }

        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS php_sessions (
                    id VARCHAR(128) NOT NULL,
                    data MEDIUMBLOB NOT NULL,
                    last_activity INT UNSIGNED NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_php_sessions_last_activity (last_activity)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $ready = true;
            return true;
        } catch (Throwable $e) {
            error_log('NoteSphere session table setup failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * How long a sign-in survives browser restarts (and idle time).
     * Default: 30 days. Override with SESSION_LIFETIME in .env.
     */
    function ns_session_lifetime(): int
    {
        $lifetime = ns_env_int('SESSION_LIFETIME', 30 * 24 * 60 * 60);

        return $lifetime > 0 ? $lifetime : (30 * 24 * 60 * 60);
    }

    function ns_request_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));

        return $forwarded === 'https' || ns_is_vercel();
    }

    /**
     * Start a session, using the database handler when required.
     *
     * Some legacy pages call session_start() before including db_config.php.
     * On Vercel that would create a file-based session that disappears between
     * requests, so an already-active native session is closed and restarted
     * with the database handler. Its data is preserved.
     */
    function ns_start_session(PDO $pdo): void
    {
        // Security hardening: cookie-only sessions with strict id validation.
        // These settings are additive and keep the existing behaviour.
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.cookie_samesite', 'Lax');

        if (ns_request_is_https()) {
            @ini_set('session.cookie_secure', '1');
        }

        @ini_set('session.sid_length', '48');
        @ini_set('session.sid_bits_per_character', '6');

        $useDb = ns_env_bool('DB_SESSIONS', ns_is_vercel());
        $preserved = [];

        if ($useDb && session_status() === PHP_SESSION_ACTIVE) {
            $preserved = is_array($_SESSION ?? null) ? $_SESSION : [];
            @session_write_close();

            // Some legacy pages call session_start() before this helper runs.
            // Clear that temporary session id so the next session_start() reads
            // the real NOTESPHERESESSID cookie instead of reusing the old id.
            session_id('');
        }

        $lifetime = ns_session_lifetime();

        // Keep file-backed and database-backed sessions alive for the same
        // period, so closing the browser does not sign the user out.
        ini_set('session.gc_maxlifetime', (string) $lifetime);

        if ($useDb && ns_ensure_session_table($pdo)) {
            session_set_save_handler(
                new NsDbSessionHandler($pdo, $lifetime),
                true
            );

            ini_set('session.use_strict_mode', '1');
        } elseif (session_status() === PHP_SESSION_ACTIVE) {
            // A legacy page started the session before this helper ran, so the
            // cookie may still have PHP's permissive defaults. Re-issue it with
            // hardened attributes (same id, same session data).
            $activeParams = session_get_cookie_params();
            $isHttps = ns_request_is_https();
            $activeSameSite = strtolower((string) ($activeParams['samesite'] ?? ''));

            $needsHardening = (int) ($activeParams['lifetime'] ?? 0) <= 0
                || empty($activeParams['httponly'])
                || !in_array($activeSameSite, ['lax', 'strict'], true)
                || ($isHttps && empty($activeParams['secure']));

            if (
                ini_get('session.use_cookies') &&
                $needsHardening &&
                !headers_sent()
            ) {
                setcookie(
                    session_name(),
                    session_id(),
                    [
                        'expires' => time() + $lifetime,
                        'path' => '/',
                        'domain' => (string) ($activeParams['domain'] ?? ''),
                        'secure' => $isHttps,
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]
                );
            }

            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            $params = session_get_cookie_params();

            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path' => '/',
                'domain' => $params['domain'] ?? '',
                'secure' => ns_request_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            session_name('NOTESPHERESESSID');

            // Explicitly adopt the real session cookie id. Calling session_id('')
            // above is not enough once PHP has already handled a session in this
            // request, and a fresh id would silently lose the logged-in user.
            $cookieId = $_COOKIE['NOTESPHERESESSID'] ?? '';
            if (is_string($cookieId) && preg_match('/^[a-zA-Z0-9,-]+$/', $cookieId)) {
                session_id($cookieId);
            }

            if (!@session_start()) {
                error_log('NoteSphere session_start() failed.');
            }

            if ($preserved) {
                $_SESSION = array_merge($_SESSION, $preserved);
            }
        }
    }
}
