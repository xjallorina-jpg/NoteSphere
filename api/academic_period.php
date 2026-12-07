<?php
/**
 * Current admin-controlled academic period for live dashboard updates.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (session_status() === PHP_SESSION_NONE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please sign in again.']);
    exit;
}

try {
    $stmt = $conn->query("
        SELECT current_academic_year, current_semester
        FROM system_settings
        WHERE id = 1
        LIMIT 1
    ");
    $settings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $academicYear = trim((string) ($settings['current_academic_year'] ?? '2026-2027'));
    $semester = trim((string) ($settings['current_semester'] ?? '1st Semester'));

    if ($academicYear === '') {
        $academicYear = '2026-2027';
    }
    if ($semester === '') {
        $semester = '1st Semester';
    }

    echo json_encode([
        'ok' => true,
        'school_year' => $academicYear,
        'current_academic_year' => $academicYear,
        'semester' => $semester,
        'current_semester' => $semester,
        'period' => $semester . ' | ' . $academicYear,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('NoteSphere academic period API: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load the academic period.']);
}
