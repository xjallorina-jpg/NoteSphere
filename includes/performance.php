<?php
/**
 * NoteSphere - Performance efficiency layer
 * ---------------------------------------------------------------------------
 * Quality model: PERFORMANCE EFFICIENCY (ISO/IEC 25010)
 *
 * Additive improvements:
 *   - a small cache API (APCu when available, request-local otherwise);
 *   - cache-control helpers for responses that are safe to cache;
 *   - timing helpers;
 *   - slow-query instrumentation for prepared statements (opt-in threshold).
 *
 * No query, page or feature is removed or rewritten by this file.
 */

if (!defined('NOTESPHERE_PERFORMANCE_LOADED')) {
    define('NOTESPHERE_PERFORMANCE_LOADED', true);

    /**
     * True when a shared (cross-request) cache is available.
     */
    function ns_cache_enabled(): bool
    {
        return function_exists('apcu_fetch') && function_exists('apcu_store');
    }

    function ns_cache_key(string $key): string
    {
        return 'notesphere:' . preg_replace('/[^A-Za-z0-9_.:-]/', '_', $key);
    }

    /**
     * Read a cached value.
     *
     * @param mixed $default
     * @return mixed
     */
    function ns_cache_get(string $key, $default = null)
    {
        $cacheKey = ns_cache_key($key);

        if (ns_cache_enabled()) {
            $found = false;
            $value = apcu_fetch($cacheKey, $found);

            return $found ? $value : $default;
        }

        $local = isset($GLOBALS['ns_cache_local']) && is_array($GLOBALS['ns_cache_local'])
            ? $GLOBALS['ns_cache_local']
            : array();

        return array_key_exists($cacheKey, $local) ? $local[$cacheKey] : $default;
    }

    /**
     * Store a value. TTL is in seconds (0 = until the request ends for the
     * request-local store, APCu default TTL otherwise).
     *
     * @param mixed $value
     */
    function ns_cache_set(string $key, $value, int $ttl = 0): void
    {
        $cacheKey = ns_cache_key($key);

        if (ns_cache_enabled()) {
            apcu_store($cacheKey, $value, max(0, $ttl));

            return;
        }

        if (!isset($GLOBALS['ns_cache_local']) || !is_array($GLOBALS['ns_cache_local'])) {
            $GLOBALS['ns_cache_local'] = array();
        }

        $GLOBALS['ns_cache_local'][$cacheKey] = $value;
    }

    /**
     * Return the cached value or compute (and cache) it once.
     *
     * Note: null results are not cached; use a non-null sentinel if needed.
     *
     * @return mixed
     */
    function ns_cache_remember(string $key, int $ttl, callable $producer)
    {
        $cached = ns_cache_get($key, null);

        if ($cached !== null) {
            return $cached;
        }

        $value = $producer();
        ns_cache_set($key, $value, $ttl);

        return $value;
    }

    /**
     * Cache-Control helper for responses that are safe to cache.
     */
    function ns_send_cache_headers(int $maxAge = 300, bool $public = false): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        $maxAge = max(0, $maxAge);
        $scope = $public ? 'public' : 'private';

        header('Cache-Control: ' . $scope . ', max-age=' . $maxAge . ($maxAge === 0 ? ', no-store' : ''));
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT');
    }

    /**
     * Measure a callback: returns [result, milliseconds].
     *
     * @return array{0: mixed, 1: float}
     */
    function ns_measure(callable $work): array
    {
        $start = microtime(true);
        $result = $work();

        return array($result, round((microtime(true) - $start) * 1000, 2));
    }

    /**
     * Slow-query threshold in milliseconds (0 disables instrumentation).
     */
    function ns_slow_query_threshold_ms(): int
    {
        return max(0, function_exists('ns_env_int') ? ns_env_int('DB_SLOW_LOG_MS', 1000) : 1000);
    }

    if (!class_exists('NsTimedPDOStatement', false)) {
        /**
         * PDOStatement decorator that logs slow prepared statements.
         * Everything else behaves exactly like the native PDOStatement.
         */
        class NsTimedPDOStatement extends PDOStatement
        {
            protected function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                $start = microtime(true);
                $result = parent::execute($params);
                $elapsedMs = (microtime(true) - $start) * 1000;
                $threshold = ns_slow_query_threshold_ms();

                if ($threshold > 0 && $elapsedMs >= $threshold && function_exists('ns_log')) {
                    $sql = preg_replace('/\s+/', ' ', trim((string) $this->queryString));

                    if (strlen($sql) > 500) {
                        $sql = substr($sql, 0, 500) . '...';
                    }

                    ns_log('database', 'Slow query', array(
                        'ms' => round($elapsedMs, 1),
                        'sql' => $sql,
                    ));
                }

                return $result;
            }
        }
    }

    /**
     * Enable slow-query logging on an existing PDO connection.
     */
    function ns_enable_query_instrumentation(PDO $pdo): void
    {
        if (ns_slow_query_threshold_ms() <= 0) {
            return;
        }

        // PDO does not allow ATTR_STATEMENT_CLASS on persistent connections
        // (used locally). Skip silently instead of logging on every request.
        try {
            $persistent = $pdo->getAttribute(PDO::ATTR_PERSISTENT);

            if (is_array($persistent)) {
                $persistent = !empty($persistent[PDO::ATTR_PERSISTENT]);
            }

            if (!empty($persistent)) {
                return;
            }
        } catch (Throwable $attributeError) {
            // Attribute not readable: try to enable instrumentation anyway.
        }

        try {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, array(NsTimedPDOStatement::class));
        } catch (Throwable $instrumentationError) {
            if (stripos($instrumentationError->getMessage(), 'persistent') !== false) {
                return;
            }

            if (function_exists('ns_log')) {
                ns_log('database', 'Query instrumentation unavailable', array(
                    'error' => $instrumentationError->getMessage(),
                ));
            }
        }
    }
}
