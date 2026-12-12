<?php
/** Background scoring for Help Board comments. Called after page load. */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/points.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'scored' => 0]);
    exit;
}

try {
    $scored = ns_process_pending_comment_scores($conn, 5);
    echo json_encode(['ok' => true, 'scored' => $scored]);
} catch (Throwable $e) {
    error_log('[NoteSphere Points] background scoring failed: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'scored' => 0]);
}
