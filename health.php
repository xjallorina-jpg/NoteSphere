<?php
/**
 * NoteSphere - System health endpoint
 * ---------------------------------------------------------------------------
 * Quality model: RELIABILITY + FUNCTIONALITY
 *
 * Returns a small, non-sensitive JSON snapshot so an administrator (or an
 * uptime monitor) can see whether the app, database, uploads folder and log
 * folder are healthy. It never exposes credentials, hosts or file paths.
 *
 *   GET /health.php        (or /NoteSphere/health.php on XAMPP)
 *
 * Response: HTTP 200 when healthy, HTTP 503 when degraded.
 */

declare(strict_types=1);

// Tell db_config.php to answer with JSON even if the database is unreachable.
// (api/index.php defines this earlier when it routes the request.)
if (!defined('NS_HEALTH_REQUEST')) {
    define('NS_HEALTH_REQUEST', true);
}

require_once __DIR__ . '/includes/db_config.php';

$snapshot = ns_health_snapshot(isset($conn) && $conn instanceof PDO ? $conn : null);

ns_json_response($snapshot, !empty($snapshot['ok']) ? 200 : 503, array(
    'Cache-Control' => 'no-store, max-age=0',
));
