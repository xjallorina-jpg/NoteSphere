<?php

// =========================================================
// NoteSphere - Admin Dashboard
// =========================================================

session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/admin_approval_notifications.php';
require_once __DIR__ . '/../includes/signup_settings.php';

/** @var PDO $conn */

// =========================================================
// ADMIN SECURITY CHECK
// =========================================================

if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'admin'
) {
    header("Location: ../auth/login.php");
    exit();
}

// =========================================================
// LOGIN SECURITY ALERTS + DASHBOARD POLLING ENDPOINT
// =========================================================

try {
    $conn->exec("
        CREATE TABLE IF NOT EXISTS login_security_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email_attempted VARCHAR(255) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            user_agent VARCHAR(500) NULL,
            attempt_status VARCHAR(50) NOT NULL,
            details VARCHAR(500) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_login_security_created_at (created_at),
            INDEX idx_login_security_email (email_attempted),
            INDEX idx_login_security_status (attempt_status)
        )
    " );
} catch (PDOException $e) {
    error_log('NoteSphere dashboard security log setup error: ' . $e->getMessage());
}

// Persist login lock state and IP blocks across sessions.
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS login_security_control (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        login_locked TINYINT(1) NOT NULL DEFAULT 0,
        lock_reason VARCHAR(500) NULL,
        updated_by INT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    $conn->exec("INSERT INTO login_security_control (id, login_locked, lock_reason) VALUES (1, 0, NULL) ON DUPLICATE KEY UPDATE id = id");
    $conn->exec("CREATE TABLE IF NOT EXISTS login_security_blocklist (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        blocked_ip VARCHAR(45) NOT NULL,
        email_attempted VARCHAR(255) NULL,
        alert_id BIGINT UNSIGNED NULL,
        blocked_by INT NULL,
        blocked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_login_security_blocked_ip (blocked_ip)
    )");
} catch (PDOException $e) {
    error_log('NoteSphere security control table setup error: ' . $e->getMessage());
}

// This lightweight endpoint lets an already-open admin dashboard check for new alerts.
if (isset($_GET['security_alerts_json']) && $_GET['security_alerts_json'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    try {
        $afterId = max(0, (int) ($_GET['after_id'] ?? 0));
        $alertStmt = $conn->prepare("
            SELECT id, email_attempted, ip_address, created_at, details
            FROM login_security_logs
            WHERE attempt_status = 'unknown_account_alert'
              AND id > ?
            ORDER BY id ASC
            LIMIT 30
        " );
        $alertStmt->execute([$afterId]);
        echo json_encode(['ok' => true, 'alerts' => $alertStmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (PDOException $e) {
        error_log('NoteSphere security alert polling error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'alerts' => []]);
    }
    exit();
}

if (isset($_GET['security_status_json']) && $_GET['security_status_json'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    try {
        $lockStmt = $conn->query("SELECT login_locked, lock_reason FROM login_security_control WHERE id = 1 LIMIT 1");
        $lockRow = $lockStmt->fetch(PDO::FETCH_ASSOC) ?: ['login_locked' => 0, 'lock_reason' => null];
        echo json_encode(['ok' => true, 'login_locked' => (bool)$lockRow['login_locked'], 'lock_reason' => $lockRow['lock_reason']]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['ok' => false]);
    }
    exit();
}

// Lightweight polling endpoint for pending-approval notifications.
if (isset($_GET['approval_counts_json']) && $_GET['approval_counts_json'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    try {
        // Opening the bell marks flagged-content notices as seen, which
        // immediately lowers the approval badge instead of leaving it stuck.
        if ((string) ($_REQUEST['mark_review_read'] ?? '') === '1') {
            ns_admin_mark_review_notifications_read($conn);
        }

        echo json_encode([
            'ok' => true,
            'counts' => ns_admin_approval_counts($conn)
        ]);
    } catch (Throwable $e) {
        error_log('NoteSphere approval counts polling error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false]);
    }
    exit();
}

$security_alerts = [];
$security_alert_count = 0;
$latest_security_alert_id = 0;
try {
    $securityCountStmt = $conn->query("
        SELECT COUNT(*)
        FROM login_security_logs
        WHERE attempt_status = 'unknown_account_alert'
          AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    " );
    $security_alert_count = (int) $securityCountStmt->fetchColumn();

    $securityAlertsStmt = $conn->query("
        SELECT id, email_attempted, ip_address, created_at, details
        FROM login_security_logs
        WHERE attempt_status = 'unknown_account_alert'
        ORDER BY id DESC
        LIMIT 5
    " );
    $security_alerts = $securityAlertsStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($security_alerts)) {
        $latest_security_alert_id = (int) $security_alerts[0]['id'];
    }
} catch (PDOException $e) {
    error_log('NoteSphere dashboard security alert query error: ' . $e->getMessage());
}

// =========================================================
// DEFAULT SETTINGS
// =========================================================

$default_system_storage_tb = 10.00;
$default_student_storage_gb = 500.00;
$default_professor_storage_gb = 1000.00;
$default_max_users = 1000;

// =========================================================
// CSRF TOKEN
// =========================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];


// =========================================================
// SECURITY ADMIN ACTIONS: LOCK LOGIN, BLOCK IP, UNBLOCK IP, DELETE ALERT
// =========================================================
$security_action_notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['security_action'])) {
    $actionToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $actionToken)) {
        $security_action_notice = 'Invalid security token. Please refresh and try again.';
    } else {
        $securityAction = (string)$_POST['security_action'];
        try {
            if ($securityAction === 'lock_login' || $securityAction === 'unlock_login') {
                $shouldLock = $securityAction === 'lock_login' ? 1 : 0;
                $reason = $shouldLock
                    ? 'Login access has been temporarily paused by the administrator because of repeated suspicious attempts using unregistered accounts.'
                    : null;
                $controlStmt = $conn->prepare("UPDATE login_security_control SET login_locked = ?, lock_reason = ?, updated_by = ? WHERE id = 1");
                $controlStmt->execute([$shouldLock, $reason, (int)$_SESSION['user_id']]);
                $security_action_notice = $shouldLock ? 'login_locked' : 'login_unlocked';
            } elseif ($securityAction === 'block_ip') {
                $ipToBlock = trim((string)($_POST['blocked_ip'] ?? ''));
                $emailForBlock = trim((string)($_POST['email_attempted'] ?? ''));
                $alertIdForBlock = max(0, (int)($_POST['alert_id'] ?? 0));
                if (!filter_var($ipToBlock, FILTER_VALIDATE_IP)) {
                    throw new RuntimeException('The IP address is not valid, so it was not blocked.');
                }
                $blockStmt = $conn->prepare("INSERT INTO login_security_blocklist (blocked_ip, email_attempted, alert_id, blocked_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE email_attempted = VALUES(email_attempted), alert_id = VALUES(alert_id), blocked_by = VALUES(blocked_by), blocked_at = CURRENT_TIMESTAMP");
                $blockStmt->execute([$ipToBlock, $emailForBlock, $alertIdForBlock ?: null, (int)$_SESSION['user_id']]);
                $security_action_notice = 'ip_blocked';
            } elseif ($securityAction === 'unblock_ip') {
                $ipToUnblock = trim((string)($_POST['blocked_ip'] ?? ''));
                $unblockStmt = $conn->prepare("DELETE FROM login_security_blocklist WHERE blocked_ip = ?");
                $unblockStmt->execute([$ipToUnblock]);
                $security_action_notice = 'ip_unblocked';
            } elseif ($securityAction === 'delete_alert') {
                $alertId = max(0, (int)($_POST['alert_id'] ?? 0));
                $deleteStmt = $conn->prepare("DELETE FROM login_security_logs WHERE id = ? AND attempt_status = 'unknown_account_alert'");
                $deleteStmt->execute([$alertId]);
                $security_action_notice = 'alert_deleted';
            }
        } catch (Throwable $e) {
            error_log('NoteSphere security action failed: ' . $e->getMessage());
            $security_action_notice = 'security_action_error';
        }
    }
    if ($security_action_notice !== '') {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?security_notice=' . rawurlencode($security_action_notice));
        exit();
    }
}

$login_lock_active = false;
$login_lock_reason = '';
$security_blocked_ips = [];
$security_notice_messages = [
    'login_locked' => 'Login is now closed. Students will see the lock message on the sign-in page.',
    'login_unlocked' => 'Login is open again.',
    'ip_blocked' => 'The network was blocked.',
    'ip_unblocked' => 'The network was unblocked.',
    'alert_deleted' => 'The security alert was deleted.',
    'security_action_error' => 'The security action could not be completed.'
];
$securityNoticeText = $security_notice_messages[(string) ($_GET['security_notice'] ?? '')] ?? '';
try {
    $lockStateStmt = $conn->query("SELECT login_locked, lock_reason FROM login_security_control WHERE id = 1 LIMIT 1");
    $lockState = $lockStateStmt->fetch(PDO::FETCH_ASSOC);
    $login_lock_active = (bool)($lockState['login_locked'] ?? false);
    $login_lock_reason = (string)($lockState['lock_reason'] ?? '');
    $blockedIpsStmt = $conn->query("SELECT blocked_ip, email_attempted, blocked_at FROM login_security_blocklist ORDER BY blocked_at DESC");
    $security_blocked_ips = $blockedIpsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('NoteSphere security controls read error: ' . $e->getMessage());
}

// =========================================================
// HELPER
// =========================================================

function e($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// =========================================================
// ADMIN NAME
// ACTUAL USERS TABLE:
// user_id
// full_name
// email
// role
// =========================================================

$admin_name = 'Administrator';

try {

    $admin_stmt = $conn->prepare("
        SELECT full_name
        FROM users
        WHERE user_id = ?
        LIMIT 1
    ");

    $admin_stmt->execute([
        (int) $_SESSION['user_id']
    ]);

    $admin_data = $admin_stmt->fetch(PDO::FETCH_ASSOC);

    if (
        $admin_data &&
        !empty($admin_data['full_name'])
    ) {
        $admin_name = $admin_data['full_name'];
    }

} catch (PDOException $e) {

    // Use default administrator name
}

// =========================================================
// INITIAL VALUES
// =========================================================

$approval_counts = ns_admin_approval_counts($conn);

$total_users = 0;
$approved_notes = 0;
$pending_notes = 0;

$total_storage_tb = $default_system_storage_tb;
$student_storage_gb = $default_student_storage_gb;
$professor_storage_gb = $default_professor_storage_gb;

$storage_error = '';
$storage_success = '';

// =========================================================
// CREATE SYSTEM STORAGE TABLE IF NEEDED
// =========================================================

try {

    $conn->exec("
        CREATE TABLE IF NOT EXISTS system_storage (

            id INT NOT NULL PRIMARY KEY,

            total_storage_tb
                DECIMAL(10,2)
                NOT NULL
                DEFAULT 10.00,

            student_storage_gb
                DECIMAL(10,2)
                NOT NULL
                DEFAULT 500.00,

            professor_storage_gb
                DECIMAL(10,2)
                NOT NULL
                DEFAULT 1000.00,

            updated_at
                TIMESTAMP
                DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP
        )
    ");

    // =====================================================
    // CHECK EXISTING COLUMNS
    // =====================================================

    $columns_stmt = $conn->query(
        "SHOW COLUMNS FROM system_storage"
    );

    $columns = $columns_stmt->fetchAll(
        PDO::FETCH_COLUMN
    );

    // =====================================================
    // TOTAL STORAGE
    // =====================================================

    if (!in_array(
        'total_storage_tb',
        $columns,
        true
    )) {

        $conn->exec("
            ALTER TABLE system_storage
            ADD COLUMN total_storage_tb
            DECIMAL(10,2)
            NOT NULL
            DEFAULT 10.00
        ");
    }

    // =====================================================
    // STUDENT STORAGE
    // =====================================================

    if (!in_array(
        'student_storage_gb',
        $columns,
        true
    )) {

        $conn->exec("
            ALTER TABLE system_storage
            ADD COLUMN student_storage_gb
            DECIMAL(10,2)
            NOT NULL
            DEFAULT 500.00
        ");
    }

    // =====================================================
    // PROFESSOR STORAGE
    // =====================================================

    if (!in_array(
        'professor_storage_gb',
        $columns,
        true
    )) {

        $conn->exec("
            ALTER TABLE system_storage
            ADD COLUMN professor_storage_gb
            DECIMAL(10,2)
            NOT NULL
            DEFAULT 1000.00
        ");
    }

    // =====================================================
    // DEFAULT STORAGE ROW
    // =====================================================

    $storage_insert = $conn->prepare("
        INSERT INTO system_storage (
            id,
            total_storage_tb,
            student_storage_gb,
            professor_storage_gb
        )
        VALUES (
            1,
            ?,
            ?,
            ?
        )
        ON DUPLICATE KEY UPDATE
            id = id
    ");

    $storage_insert->execute([
        $default_system_storage_tb,
        $default_student_storage_gb,
        $default_professor_storage_gb
    ]);

} catch (PDOException $e) {

    $storage_error =
        'System storage settings are not available.';
}

// =========================================================
// CREATE SYSTEM LIMITS TABLE
// =========================================================

try {

    $conn->exec("
        CREATE TABLE IF NOT EXISTS system_limits (

            id INT NOT NULL PRIMARY KEY,

            max_users
                INT
                NOT NULL
                DEFAULT 1000,

            updated_at
                TIMESTAMP
                DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP
        )
    ");

    $limit_insert = $conn->prepare("
        INSERT INTO system_limits (
            id,
            max_users
        )
        VALUES (
            1,
            ?
        )
        ON DUPLICATE KEY UPDATE
            id = id
    ");

    $limit_insert->execute([
        $default_max_users
    ]);

} catch (PDOException $e) {

    // Use default maximum users
}

// =========================================================
// GET TOTAL USERS
// =========================================================

try {

    $user_count_stmt = $conn->query("
        SELECT COUNT(*)
        FROM users
    ");

    $total_users = (int) $user_count_stmt->fetchColumn();

} catch (PDOException $e) {

    $total_users = 0;
}

// =========================================================
// MANAGE STORAGE / SYSTEM SETTINGS
// =========================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['storage_action']) &&
    $_POST['storage_action'] === 'manage_storage'
) {

    // =====================================================
    // CSRF CHECK
    // =====================================================

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $_SESSION['csrf_token'],
            $_POST['csrf_token']
        )
    ) {

        $storage_error =
            'Invalid security token. Please try again.';

    } else {

        $add_system_storage_tb =
            isset($_POST['add_system_storage_tb'])
                ? (float) $_POST['add_system_storage_tb']
                : 0;

        $new_student_storage_gb =
            isset($_POST['student_storage_gb'])
                ? (float) $_POST['student_storage_gb']
                : 0;

        $new_professor_storage_gb =
            isset($_POST['professor_storage_gb'])
                ? (float) $_POST['professor_storage_gb']
                : 0;

        // =================================================
        // VALIDATION
        // =================================================

        if ($add_system_storage_tb < 0) {

            $storage_error =
                'Additional system storage cannot be negative.';

        } elseif ($new_student_storage_gb <= 0) {

            $storage_error =
                'Student storage must be greater than 0 GB.';

        } elseif ($new_professor_storage_gb <= 0) {

            $storage_error =
                'Professor storage must be greater than 0 GB.';

        } else {

            try {

                $conn->beginTransaction();

                // =========================================
                // GET CURRENT STORAGE
                // =========================================

                $current_storage_stmt = $conn->query("
                    SELECT total_storage_tb
                    FROM system_storage
                    WHERE id = 1
                    LIMIT 1
                    FOR UPDATE
                ");

                $current_storage =
                    $current_storage_stmt->fetch(
                        PDO::FETCH_ASSOC
                    );

                if (!$current_storage) {

                    $insert_storage = $conn->prepare("
                        INSERT INTO system_storage (
                            id,
                            total_storage_tb,
                            student_storage_gb,
                            professor_storage_gb
                        )
                        VALUES (
                            1,
                            ?,
                            ?,
                            ?
                        )
                    ");

                    $insert_storage->execute([
                        $default_system_storage_tb,
                        $new_student_storage_gb,
                        $new_professor_storage_gb
                    ]);

                } else {

                    $current_total_storage =
                        (float) $current_storage[
                            'total_storage_tb'
                        ];

                    $new_total_storage =
                        $current_total_storage +
                        $add_system_storage_tb;

                    $update_storage = $conn->prepare("
                        UPDATE system_storage
                        SET
                            total_storage_tb = ?,
                            student_storage_gb = ?,
                            professor_storage_gb = ?
                        WHERE id = 1
                    ");

                    $update_storage->execute([
                        $new_total_storage,
                        $new_student_storage_gb,
                        $new_professor_storage_gb
                    ]);
                }

                // =========================================
                // COMMIT
                // =========================================

                $conn->commit();

                $storage_success =
                    'System settings updated successfully.';

            } catch (PDOException $e) {

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }

                $storage_error =
                    'Unable to update system settings. Please try again.';
            }
        }
    }
}

// =========================================================
// GET CURRENT STORAGE SETTINGS
// =========================================================

try {

    $storage_stmt = $conn->query("
        SELECT
            total_storage_tb,
            student_storage_gb,
            professor_storage_gb
        FROM system_storage
        WHERE id = 1
        LIMIT 1
    ");

    $storage_data =
        $storage_stmt->fetch(PDO::FETCH_ASSOC);

    if ($storage_data) {

        $total_storage_tb =
            (float) $storage_data['total_storage_tb'];

        $student_storage_gb =
            (float) $storage_data['student_storage_gb'];

        $professor_storage_gb =
            (float) $storage_data['professor_storage_gb'];
    }

} catch (PDOException $e) {

    // Keep default values
}

// =========================================================
// APPROVED NOTES
// =========================================================

try {

    $approved_notes_stmt = $conn->query("
        SELECT COUNT(*)
        FROM notes
        WHERE status = 'approved'
    ");

    $approved_notes =
        (int) $approved_notes_stmt->fetchColumn();

} catch (PDOException $e) {

    $approved_notes = 0;
}

// =========================================================
// PENDING NOTES
// =========================================================

try {

    $pending_notes_stmt = $conn->query("
        SELECT COUNT(*)
        FROM notes
        WHERE status = 'pending'
    ");

    $pending_notes =
        (int) $pending_notes_stmt->fetchColumn();

} catch (PDOException $e) {

    $pending_notes = 0;
}

// =========================================================
// CHART DATA
// =========================================================

$chart_notes_status = ['approved' => 0, 'pending' => 0, 'rejected' => 0];
$chart_notes_institute = ['ICS' => 0, 'ITE' => 0, 'IBE' => 0];
$chart_students_institute = ['ICS' => 0, 'ITE' => 0, 'IBE' => 0, 'Unset' => 0];
$chart_users_role = ['Student' => 0, 'Admin' => 0, 'Other' => 0];
$chart_help = ['resolved' => 0, 'open' => 0];
$chart_upload_days = [];

for ($dayOffset = 6; $dayOffset >= 0; $dayOffset--) {
    $chart_upload_days[date('M j', strtotime('-' . $dayOffset . ' day'))] = 0;
}

$chart_user_days = array_fill_keys(array_keys($chart_upload_days), 0);

try {
    foreach ($conn->query('SELECT status, COUNT(*) AS total FROM notes GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartKey = strtolower((string) ($chartRow['status'] ?? ''));

        if (isset($chart_notes_status[$chartKey])) {
            $chart_notes_status[$chartKey] = (int) $chartRow['total'];
        }
    }

    foreach ($conn->query('SELECT LOWER(TRIM(role)) AS role, COUNT(*) AS total FROM users GROUP BY LOWER(TRIM(role))')->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartRole = (string) ($chartRow['role'] ?? '');
        $chartKey = $chartRole === 'student' ? 'Student' : ($chartRole === 'admin' ? 'Admin' : 'Other');
        $chart_users_role[$chartKey] += (int) $chartRow['total'];
    }

    foreach ($conn->query('SELECT DATE(created_at) AS day, COUNT(*) AS total FROM users WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(created_at)')->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartLabel = date('M j', strtotime((string) $chartRow['day']));

        if (isset($chart_user_days[$chartLabel])) {
            $chart_user_days[$chartLabel] = (int) $chartRow['total'];
        }
    }

    foreach ($conn->query("SELECT UPPER(TRIM(institute)) AS inst, COUNT(*) AS total FROM notes WHERE status = 'approved' GROUP BY UPPER(TRIM(institute))")->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartKey = (string) ($chartRow['inst'] ?? '');

        if (isset($chart_notes_institute[$chartKey])) {
            $chart_notes_institute[$chartKey] += (int) $chartRow['total'];
        }
    }

    foreach ($conn->query("SELECT UPPER(TRIM(institute)) AS inst, COUNT(*) AS total FROM users WHERE role = 'student' GROUP BY UPPER(TRIM(institute))")->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartKey = (string) ($chartRow['inst'] ?? '');

        if (!isset($chart_students_institute[$chartKey])) {
            $chartKey = 'Unset';
        }

        $chart_students_institute[$chartKey] += (int) $chartRow['total'];
    }

    foreach ($conn->query('SELECT DATE(created_at) AS day, COUNT(*) AS total FROM notes WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(created_at)')->fetchAll(PDO::FETCH_ASSOC) as $chartRow) {
        $chartLabel = date('M j', strtotime((string) $chartRow['day']));

        if (isset($chart_upload_days[$chartLabel])) {
            $chart_upload_days[$chartLabel] = (int) $chartRow['total'];
        }
    }

    $chart_help['resolved'] = (int) $conn->query('SELECT COUNT(*) FROM help_questions WHERE helpful_comment_id IS NOT NULL')->fetchColumn();
    $chart_help['open'] = (int) $conn->query('SELECT COUNT(*) FROM help_questions WHERE helpful_comment_id IS NULL')->fetchColumn();
} catch (Throwable $chartError) {
    error_log('NoteSphere admin chart data: ' . $chartError->getMessage());
}

// =========================================================
// STORAGE SCANNING
// =========================================================

$total_used_bytes = 0;

$known_files = [];

// =========================================================
// STORAGE DIRECTORIES
// =========================================================

$storage_directories = [

    __DIR__ . '/../uploads',

    __DIR__ . '/../assets/uploads',

    __DIR__ . '/../storage',

    __DIR__ . '/../files'

];

// =========================================================
// SCAN ACTUAL FILES
// =========================================================

foreach ($storage_directories as $directory) {

    if (!is_dir($directory)) {
        continue;
    }

    try {

        $iterator =
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $directory,
                    FilesystemIterator::SKIP_DOTS
                )
            );

        foreach ($iterator as $file) {

            if (!$file->isFile()) {
                continue;
            }

            $real_path =
                $file->getRealPath();

            if (!$real_path) {
                continue;
            }

            if (isset($known_files[$real_path])) {
                continue;
            }

            $known_files[$real_path] = true;

            $file_size =
                $file->getSize();

            if (
                $file_size !== false &&
                $file_size > 0
            ) {

                $total_used_bytes +=
                    $file_size;
            }
        }

    } catch (Exception $e) {

        // Ignore inaccessible folders
    }
}

// =========================================================
// CHECK FILES REFERENCED BY NOTES
// =========================================================

$note_file_columns = [

    'file_path',
    'filepath',
    'file',
    'file_url',
    'filename',
    'file_name'

];

try {

    $note_columns_stmt =
        $conn->query(
            "SHOW COLUMNS FROM notes"
        );

    $available_note_columns =
        $note_columns_stmt->fetchAll(
            PDO::FETCH_COLUMN
        );

    foreach (
        $note_file_columns as $file_column
    ) {

        if (!in_array(
            $file_column,
            $available_note_columns,
            true
        )) {
            continue;
        }

        $safe_column =
            str_replace(
                '`',
                '',
                $file_column
            );

        $file_stmt = $conn->query("
            SELECT `$safe_column`
            FROM notes
            WHERE `$safe_column` IS NOT NULL
            AND `$safe_column` <> ''
        ");

        $file_paths =
            $file_stmt->fetchAll(
                PDO::FETCH_COLUMN
            );

        foreach ($file_paths as $file_path) {

            if (
                !is_string($file_path) ||
                trim($file_path) === ''
            ) {
                continue;
            }

            $clean_path =
                ltrim(
                    trim($file_path),
                    '/\\'
                );

            $possible_paths = [

                __DIR__ .
                '/../' .
                $clean_path,

                __DIR__ .
                '/../uploads/' .
                basename($clean_path),

                __DIR__ .
                '/../assets/uploads/' .
                basename($clean_path),

                __DIR__ .
                '/../storage/' .
                basename($clean_path),

                __DIR__ .
                '/../files/' .
                basename($clean_path)

            ];

            foreach ($possible_paths as $possible_path) {

                if (!is_file($possible_path)) {
                    continue;
                }

                $real_path =
                    realpath($possible_path);

                if (!$real_path) {
                    continue;
                }

                if (isset($known_files[$real_path])) {
                    break;
                }

                $known_files[$real_path] = true;

                $file_size =
                    filesize($real_path);

                if (
                    $file_size !== false &&
                    $file_size > 0
                ) {

                    $total_used_bytes +=
                        $file_size;
                }

                break;
            }
        }
    }

} catch (PDOException $e) {

    // Ignore notes file errors
}

// =========================================================
// STORAGE UNITS
// =========================================================

$kb_in_bytes = 1024;

$mb_in_bytes =
    1024 * 1024;

$gb_in_bytes =
    1024 * 1024 * 1024;

$tb_in_bytes =
    1024 * 1024 * 1024 * 1024;

// =========================================================
// TOTAL CAPACITY
// =========================================================

$total_capacity_bytes =
    $total_storage_tb *
    $tb_in_bytes;

// =========================================================
// USED STORAGE
// =========================================================

$used_storage_tb =
    $total_used_bytes /
    $tb_in_bytes;

$used_storage_gb =
    $total_used_bytes /
    $gb_in_bytes;

$used_storage_mb =
    $total_used_bytes /
    $mb_in_bytes;

$used_storage_kb =
    $total_used_bytes /
    $kb_in_bytes;

// =========================================================
// AVAILABLE STORAGE
// =========================================================

$available_storage_tb =
    max(
        0,
        $total_storage_tb -
        $used_storage_tb
    );

// =========================================================
// USED STORAGE DISPLAY
// =========================================================

if ($total_used_bytes >= $tb_in_bytes) {

    $used_storage_display =
        number_format(
            $used_storage_tb,
            2
        ) . ' TB';

} elseif ($total_used_bytes >= $gb_in_bytes) {

    $used_storage_display =
        number_format(
            $used_storage_gb,
            2
        ) . ' GB';

} elseif ($total_used_bytes >= $mb_in_bytes) {

    $used_storage_display =
        number_format(
            $used_storage_mb,
            2
        ) . ' MB';

} elseif ($total_used_bytes >= $kb_in_bytes) {

    $used_storage_display =
        number_format(
            $used_storage_kb,
            2
        ) . ' KB';

} elseif ($total_used_bytes > 0) {

    $used_storage_display =
        number_format(
            $total_used_bytes,
            0
        ) . ' Bytes';

} else {

    $used_storage_display =
        '0 Bytes';
}

// =========================================================
// AVAILABLE STORAGE DISPLAY
// =========================================================

if ($available_storage_tb >= 1) {

    $available_storage_display =
        number_format(
            $available_storage_tb,
            2
        ) . ' TB';

} else {

    $available_storage_gb =
        $available_storage_tb * 1024;

    $available_storage_display =
        number_format(
            $available_storage_gb,
            2
        ) . ' GB';
}

// =========================================================
// STORAGE PERCENTAGE
// =========================================================

$storage_percentage = 0;

if ($total_capacity_bytes > 0) {

    $storage_percentage =
        (
            $total_used_bytes /
            $total_capacity_bytes
        ) * 100;

    $storage_percentage =
        min(
            100,
            max(
                0,
                $storage_percentage
            )
        );
}

// =========================================================
// STORAGE BAR
// =========================================================

$storage_bar_percentage =
    $storage_percentage;

if (
    $storage_bar_percentage > 0 &&
    $storage_bar_percentage < 0.08
) {

    $storage_bar_percentage = 0.08;
}

$storage_fill_width =
    number_format(
        $storage_bar_percentage,
        2,
        '.',
        ''
    );

$storage_fill_min_width =
    $storage_percentage > 0
        ? '4px'
        : '0';

// =========================================================
// STORAGE STATUS
// =========================================================

$storage_status = 'Available';

if ($storage_percentage >= 90) {

    $storage_status = 'Almost Full';

} elseif ($storage_percentage >= 75) {

    $storage_status = 'High Usage';

} elseif ($storage_percentage >= 50) {

    $storage_status = 'Moderate Usage';
}

// =========================================================
// ADMIN INITIAL
// =========================================================

$admin_initial = 'A';

$clean_admin_name =
    trim($admin_name);

if ($clean_admin_name !== '') {

    $admin_initial =
        strtoupper(
            substr(
                $clean_admin_name,
                0,
                1
            )
        );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        NoteSphere - Admin Dashboard
    </title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <script>
        (function () {

            const savedTheme =
                localStorage.getItem(
                    'notesphere_admin_theme'
                );

            if (savedTheme === 'dark') {

                document.documentElement.classList.add(
                    'dark-mode'
                );
            }

        })();
    </script>

    <script
        src="https://cdn.jsdelivr.net/npm/sweetalert2@11"
    ></script>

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

            --shadow:
                0 10px 28px rgba(76, 29, 149, .10);
        }

        html.dark-mode {

            --background: #0b0718;
            --card: #1a1233;

            --text: #faf7ff;
            --muted: #b9aed6;

            --border: rgba(168, 85, 247, .22);
            --sidebar: #1a1233;

            --shadow:
                0 12px 32px rgba(5, 2, 16, .42);
        }

        body {

            font-family:
                Arial,
                Helvetica,
                sans-serif;

            background: var(--background);
            color: var(--text);

            min-height: 100vh;
        }

        button,
        input {
            font-family: inherit;
        }

        .dashboard-wrapper {

            display: flex;
            min-height: 100vh;
        }

        /* =====================================================
           SIDEBAR
        ====================================================== */

        .sidebar {

            width: 250px;

            background: var(--sidebar);

            border-right:
                1px solid var(--border);

            padding: 25px 18px;

            position: fixed;

            top: 0;
            bottom: 0;
            left: 0;

            z-index: 100;
        }

        .logo-section {

            display: flex;

            align-items: center;

            gap: 12px;

            padding:
                5px 10px 25px;

            border-bottom:
                1px solid var(--border);

            margin-bottom: 25px;
        }

        .logo-icon {

            width: 42px;
            height: 42px;

            border-radius: 12px;

            background: var(--primary);

            color: #ffffff;

            display: flex;

            align-items: center;
            justify-content: center;

            font-size: 20px;
            font-weight: bold;
        }

        .cdm-logo {

            font-size: 11px;

            font-weight: 800;

            letter-spacing: 0.5px;

            text-transform: uppercase;
        }

        .logo-text {

            font-size: 21px;
            font-weight: 700;

            color: var(--primary);
        }

        html.dark-mode .logo-text {
            color: #ffffff;
        }

        .admin-label {

            font-size: 13px;
            font-weight: 700;

            color: var(--text);

            padding:
                0 10px 4px;
        }

        .admin-role-label {

            font-size: 11px;

            color: var(--muted);

            padding:
                0 10px 18px;
        }

        .sidebar-menu {

            display: flex;

            flex-direction: column;

            gap: 7px;
        }

        .sidebar-link {

            display: flex;

            align-items: center;

            gap: 12px;

            padding:
                12px 14px;

            border-radius: 10px;

            color: var(--muted);

            text-decoration: none;

            font-size: 14px;

            transition: 0.2s ease;
        }

        .sidebar-link:hover {

            background:
                rgba(168, 85, 247, 0.08);

            color: var(--primary-light);
        }

        .sidebar-link.active {

            background: var(--primary);

            color: #ffffff;
        }

        .sidebar-icon {

            width: 22px;
            height: 22px;

            display: flex;

            align-items: center;
            justify-content: center;

            flex-shrink: 0;
        }

        .sidebar-icon svg {

            width: 19px;
            height: 19px;

            display: block;

            stroke: currentColor;
        }

        /* =====================================================
           MAIN CONTENT
        ====================================================== */

        .main-content {

            flex: 1;

            margin-left: 250px;

            min-width: 0;
        }

        /* =====================================================
           TOPBAR
        ====================================================== */

        .topbar {

            height: 76px;

            background: var(--card);

            border-bottom:
                1px solid var(--border);

            display: flex;

            align-items: center;

            justify-content: space-between;

            padding:
                0 30px;

            position: sticky;

            top: 0;

            z-index: 50;
        }

        .page-title h1 {

            font-size: 22px;

            color: var(--text);

            margin-bottom: 4px;
        }

        .page-title p {

            font-size: 12px;

            color: var(--muted);
        }

        .topbar-right {

            display: flex;

            align-items: center;

            gap: 18px;
        }

        .theme-button {

            width: 38px;
            height: 38px;

            border:
                1px solid var(--border);

            background: var(--card);

            color: var(--text);

            border-radius: 10px;

            cursor: pointer;

            font-size: 17px;

            display: flex;

            align-items: center;
            justify-content: center;
        }

        .theme-button:hover {

            background:
                rgba(168, 85, 247, 0.08);
        }

        /* =====================================================
           APPROVAL NOTIFICATION BELL
        ====================================================== */

        .approval-wrap {
            position: relative;
        }

        .approval-bell {
            position: relative;
            width: 38px;
            height: 38px;
            border: 1px solid var(--border);
            background: var(--card);
            color: var(--text);
            border-radius: 10px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: 0.2s ease;
        }

        .approval-bell:hover {
            background: rgba(168, 85, 247, 0.12);
            border-color: rgba(168, 85, 247, 0.45);
            color: var(--primary-light, #a855f7);
        }

        .approval-bell svg {
            width: 19px;
            height: 19px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .approval-badge {
            position: absolute;
            top: -6px;
            right: -6px;
            min-width: 18px;
            height: 18px;
            padding: 0 4px;
            border-radius: 999px;
            background: #dc2626;
            color: #ffffff;
            font-size: 10px;
            font-weight: 800;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: none;
        }

        .approval-badge[hidden],
        .approval-panel[hidden] {
            display: none !important;
        }

        .approval-panel {
            position: absolute;
            top: 48px;
            right: 0;
            width: 300px;
            max-width: calc(100vw - 32px);
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--card);
            box-shadow: var(--shadow);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            overflow: hidden;
            z-index: 200;
        }

        .approval-panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 14px 16px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            font-size: 13px;
        }

        .approval-panel-head span {
            min-width: 22px;
            height: 22px;
            padding: 0 6px;
            border-radius: 999px;
            background: rgba(168, 85, 247, 0.14);
            color: var(--primary-light, #a855f7);
            font-size: 11px;
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .approval-item {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            text-decoration: none;
            color: var(--text);
            transition: background 0.2s ease;
        }

        .approval-item:hover {
            background: rgba(168, 85, 247, 0.08);
        }

        .approval-item-icon {
            width: 34px;
            height: 34px;
            flex: 0 0 34px;
            border-radius: 10px;
            background: rgba(168, 85, 247, 0.10);
            display: grid;
            place-items: center;
            color: var(--primary, #a855f7);
        }

        .approval-item-icon svg {
            width: 17px;
            height: 17px;
        }

        .approval-item-copy {
            flex: 1;
            min-width: 0;
        }

        .approval-item-copy strong {
            display: block;
            font-size: 12px;
        }

        .approval-item-copy small {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
        }

        .approval-item-count {
            font-size: 13px;
            font-weight: 800;
            color: var(--primary-light, #a855f7);
        }

        .approval-panel-foot {
            padding: 11px 16px;
            color: var(--muted);
            font-size: 10px;
        }

        .admin-profile {

            display: flex;

            align-items: center;

            gap: 10px;
        }

        .admin-avatar {

            width: 40px;
            height: 40px;

            border-radius: 50%;

            background: var(--primary);

            color: #ffffff;

            display: flex;

            align-items: center;
            justify-content: center;

            font-weight: bold;
            font-size: 15px;
        }

        .admin-profile-name {

            font-size: 13px;

            font-weight: 700;

            color: var(--text);

            max-width: 180px;

            white-space: nowrap;

            overflow: hidden;

            text-overflow: ellipsis;
        }

        .admin-profile-role {

            font-size: 11px;

            color: var(--muted);

            margin-top: 2px;
        }

        /* =====================================================
           CONTENT
        ====================================================== */

        .content {
            padding: 30px;
        }

        /* =====================================================
           STATS
        ====================================================== */

        .stats-grid {

            display: grid;

            grid-template-columns:
                repeat(4, 1fr);

            gap: 18px;

            margin-bottom: 22px;
        }

        .stat-card {

            background: var(--card);

            border:
                1px solid var(--border);

            border-radius: 15px;

            padding: 20px;

            box-shadow: var(--shadow);
        }

        .stat-top {

            display: flex;

            align-items: center;

            justify-content: space-between;

            margin-bottom: 14px;
        }

        .stat-title {

            font-size: 12px;

            color: var(--muted);

            font-weight: 600;
        }

        .stat-icon {

            width: 38px;
            height: 38px;

            border-radius: 10px;

            background:
                rgba(168, 85, 247, 0.1);

            color: var(--primary-light);

            display: flex;

            align-items: center;
            justify-content: center;

            font-size: 17px;
        }

        .stat-number {

            font-size: 28px;

            font-weight: 700;

            color: var(--text);

            margin-bottom: 5px;
        }

        .stat-limit {

            font-size: 11px;

            color: var(--muted);
        }

        /* =====================================================
           DASHBOARD GRID
        ====================================================== */

        .dashboard-grid {

            display: grid;

            grid-template-columns:
                1.4fr 1fr;

            gap: 22px;
        }

        .dashboard-card {

            background: var(--card);

            border:
                1px solid var(--border);

            border-radius: 15px;

            box-shadow: var(--shadow);

            overflow: hidden;
        }

        /* Login security alert card */
        .security-alert-card {
            border-color: rgba(239, 68, 68, .45);
            position: relative;
        }
        .security-alert-card .card-header {
            background: rgba(239, 68, 68, .07);
        }
        .security-alert-heading {
            display: flex;
            align-items: center;
            gap: 9px;
        }
        .security-alert-symbol {
            width: 35px;
            height: 35px;
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            border-radius: 10px;
            color: #fff;
            background: #dc2626;
            font-size: 18px;
        }
        .security-alert-count {
            display: inline-flex;
            min-width: 24px;
            height: 24px;
            align-items: center;
            justify-content: center;
            padding: 0 7px;
            border-radius: 999px;
            background: #dc2626;
            color: #fff;
            font-size: 12px;
            font-weight: 800;
        }
        .security-alert-list { display: flex; flex-direction: column; gap: 10px; }
        .security-alert-item {
            padding: 11px 12px;
            border: 1px solid var(--border);
            border-left: 3px solid #dc2626;
            border-radius: 9px;
            background: var(--card);
            overflow-wrap: anywhere;
        }
        .security-alert-email { color: var(--text); font-weight: 800; font-size: 12px; }
        .security-alert-meta { color: var(--muted); font-size: 10px; margin-top: 5px; line-height: 1.5; }
        .security-alert-empty { color: var(--muted); font-size: 12px; line-height: 1.6; }
        .security-notification-button {
            border: 1px solid rgba(239, 68, 68, .45);
            border-radius: 8px;
            padding: 8px 10px;
            background: transparent;
            color: var(--text);
            font: inherit;
            font-size: 10px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
        }
        .security-notification-button:hover { background: rgba(239, 68, 68, .1); }
        .login-lock-panel { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:12px; border-radius:10px; border:1px solid var(--border); }
        .login-lock-panel.is-locked { border-color:rgba(220,38,38,.55); background:rgba(220,38,38,.07); }
        .login-lock-panel.is-open { border-color:rgba(16,185,129,.4); background:rgba(16,185,129,.06); }
        .login-lock-copy { display:flex; flex-direction:column; gap:5px; min-width:0; }
        .login-lock-copy strong { color:var(--text); font-size:12px; }
        .login-lock-copy span { color:var(--muted); font-size:10px; line-height:1.5; }
        .security-lock-button,.security-action-button { border:0; border-radius:7px; padding:8px 10px; font:inherit; font-size:10px; font-weight:800; cursor:pointer; white-space:nowrap; }
        .security-lock-button.is-lock,.security-action-button.is-block { color:#fff; background:#dc2626; }
        .security-lock-button.is-unlock,.security-action-button.is-unblock { color:#fff; background:#059669; }
        .security-action-button.is-delete { color:#fff; background:#64748b; }
        .security-alert-actions { display:flex; flex-wrap:wrap; gap:7px; margin-top:10px; }
        .security-action-form { display:inline-flex; margin:0; }
        .security-blocked-section { margin-top:14px; padding-top:12px; border-top:1px solid var(--border); }
        .security-blocked-section h3 { display:flex; align-items:center; gap:7px; font-size:11px; margin-bottom:10px; color:var(--text); }
        .security-blocked-section h3 span { border-radius:999px; padding:2px 7px; background:rgba(220,38,38,.12); color:#dc2626; }
        .security-blocked-row { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:9px 0; border-bottom:1px solid var(--border); }
        .security-blocked-row strong { display:block; color:var(--text); font-size:11px; }
        .security-blocked-row small { display:block; color:var(--muted); font-size:9px; margin-top:3px; overflow-wrap:anywhere; }
        .security-notice { margin-bottom:10px; padding:8px 10px; border-radius:8px; border:1px solid rgba(16,185,129,.35); background:rgba(16,185,129,.08); color:var(--text); font-size:11px; font-weight:700; line-height:1.5; }
        @media (max-width: 520px) { .login-lock-panel { align-items:stretch; flex-direction:column; } .security-lock-button { width:100%; } }

        .card-header {

            padding: 20px;

            border-bottom:
                1px solid var(--border);

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 15px;
        }

        .card-header h2 {

            font-size: 15px;

            color: var(--text);
        }

        .card-header p {

            font-size: 11px;

            color: var(--muted);

            margin-top: 4px;
        }

        .card-body {
            padding: 20px;
        }

        /* =====================================================
           CHARTS
        ====================================================== */

        .chart-card-wide {
            grid-column: 1 / -1;
        }

        .chart-holder {
            position: relative;
            width: 100%;
            height: 190px;
        }

        .chart-card .card-header {
            padding: 16px 18px;
        }

        .chart-card .card-header h2 {
            font-size: 13px;
        }

        .chart-card .card-header p {
            font-size: 10px;
        }

        .chart-card .card-body {
            padding: 14px 16px 16px;
        }

        .chart-badge {
            padding: 3px 9px;
            border: 1px solid var(--border);
            border-radius: 999px;
            color: var(--muted);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .06em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        @media (max-width: 520px) {
            .chart-holder { height: 165px; }
            .chart-card .card-header { padding: 14px 14px; }
            .chart-card .card-body { padding: 12px 12px 14px; }
        }

        /* =====================================================
           STORAGE
        ====================================================== */

        .storage-main {

            display: flex;

            justify-content: space-between;

            align-items: flex-end;

            margin-bottom: 14px;
        }

        .storage-used {

            font-size: 26px;

            font-weight: 700;

            color: var(--text);

            margin-bottom: 3px;
        }

        .storage-total {

            font-size: 12px;

            color: var(--muted);
        }

        .storage-bar {

            width: 100%;

            height: 10px;

            background:
                rgba(107, 114, 128, 0.14);

            border-radius: 20px;

            overflow: hidden;

            margin-bottom: 10px;
        }

        .storage-fill {

            height: 100%;

            background: var(--primary);

            border-radius: inherit;

            transition:
                width 0.5s ease;
        }

        .storage-info {

            display: flex;

            justify-content: space-between;

            gap: 10px;

            font-size: 11px;

            color: var(--muted);
        }

        .storage-status {

            font-weight: 700;

            color: var(--success);
        }

        .storage-details {

            display: grid;

            grid-template-columns:
                repeat(3, 1fr);

            gap: 10px;

            margin-top: 20px;
        }

        .storage-detail {

            border:
                1px solid var(--border);

            border-radius: 10px;

            padding: 12px;
        }

        .storage-detail-label {

            font-size: 10px;

            color: var(--muted);

            margin-bottom: 5px;
        }

        .storage-detail-value {

            font-size: 15px;

            font-weight: 700;

            color: var(--text);
        }

        /* =====================================================
           SYSTEM INFORMATION
        ====================================================== */

        .info-row {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 15px;

            padding: 3px 0;

            border-bottom:
                1px solid var(--border);
        }

        .info-row:last-of-type {
            border-bottom: none;
        }

        .info-label {

            font-size: 12px;

            color: var(--muted);
        }

        .info-value {

            font-size: 13px;

            font-weight: 700;

            color: var(--text);

            text-align: right;
        }

        /* =====================================================
           USER CAPACITY
        ====================================================== */

        .capacity-bar {

            width: 100%;

            height: 8px;

            background:
                rgba(107, 114, 128, 0.14);

            border-radius: 20px;

            overflow: hidden;

            margin-top: 15px;
        }

        .capacity-fill {

            height: 100%;

            background: var(--primary);

            border-radius: inherit;

            transition:
                width 0.5s ease;
        }

        .capacity-labels {

            display: flex;

            justify-content: space-between;

            margin-top: 8px;

            font-size: 10px;

            color: var(--muted);
        }

        /* =====================================================
           BUTTONS
        ====================================================== */

        .primary-button {

            border: none;

            background: var(--primary);

            color: #ffffff;

            padding:
                10px 15px;

            border-radius: 9px;

            font-size: 12px;

            font-weight: 600;

            cursor: pointer;

            transition: 0.2s ease;
        }

        .primary-button:hover {

            background: var(--primary-light);

            transform:
                translateY(-1px);
        }

        .secondary-button {

            border:
                1px solid var(--border);

            background: var(--card);

            color: var(--text);

            padding:
                10px 15px;

            border-radius: 9px;

            font-size: 12px;

            cursor: pointer;
        }

        /* =====================================================
           MODAL
        ====================================================== */

        .modal-overlay {

            position: fixed;

            inset: 0;

            background:
                rgba(0, 0, 0, 0.55);

            display: none;

            align-items: center;

            justify-content: center;

            padding: 20px;

            z-index: 999;
        }

        .modal-overlay.show {
            display: flex;
        }

        .modal {

            width: 100%;

            max-width: 560px;

            max-height: 90vh;

            overflow-y: auto;

            background: var(--card);

            border-radius: 16px;

            box-shadow:
                0 20px 60px
                rgba(0, 0, 0, 0.25);
        }

        .modal-header {

            display: flex;

            align-items: center;

            justify-content: space-between;

            padding: 20px;

            border-bottom:
                1px solid var(--border);
        }

        .modal-header h2 {

            font-size: 17px;

            color: var(--text);
        }

        .modal-close {

            width: 32px;
            height: 32px;

            border: none;

            border-radius: 8px;

            background:
                rgba(107, 114, 128, 0.1);

            color: var(--text);

            cursor: pointer;

            font-size: 17px;
        }

        .modal-body {
            padding: 20px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {

            display: block;

            font-size: 12px;

            font-weight: 600;

            color: var(--text);

            margin-bottom: 7px;
        }

        .form-group input {

            width: 100%;

            padding:
                11px 12px;

            border:
                1px solid var(--border);

            border-radius: 9px;

            background: var(--background);

            color: var(--text);

            outline: none;

            font-size: 13px;
        }

        .form-group input:focus {

            border-color:
                var(--primary-light);
        }

        .form-help {

            font-size: 10px;

            color: var(--muted);

            margin-top: 5px;

            line-height: 1.5;
        }

        .modal-footer {

            padding:
                15px 20px 20px;

            display: flex;

            justify-content: flex-end;

            gap: 10px;
        }

        /* =====================================================
           MOBILE
        ====================================================== */

        .mobile-header {

            display: none;

            height: 65px;

            background: var(--card);

            border-bottom:
                1px solid var(--border);

            padding:
                0 18px;

            align-items: center;

            justify-content: space-between;

            position: sticky;

            top: 0;

            z-index: 80;
        }

        .mobile-logo {

            font-weight: 700;

            color: var(--primary);

            font-size: 19px;
        }

        html.dark-mode .mobile-logo {
            color: #ffffff;
        }

        /* =====================================================
           RESPONSIVE
        ====================================================== */

        @media (max-width: 1100px) {

            .stats-grid {

                grid-template-columns:
                    repeat(2, 1fr);
            }

            .dashboard-grid {

                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {

            .sidebar {
                display: none;
            }

            .main-content {
                margin-left: 0;
            }

            .topbar {
                display: none;
            }

            .mobile-header {
                display: flex;
            }

            .content {
                padding: 18px;
            }

            .stats-grid {

                grid-template-columns:
                    1fr 1fr;

                gap: 12px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-number {
                font-size: 23px;
            }

            .storage-details {
                grid-template-columns: 1fr;
            }

            .storage-info {

                flex-direction: column;

                gap: 5px;
            }
        }

        @media (max-width: 480px) {

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .card-header {

                align-items: flex-start;

                flex-direction: column;
            }

            .modal {
                max-height: 95vh;
            }
        }

    </style>

    <style>
        /* =====================================================
           WEBSITE-MATCHED ADMIN THEME
           Same palette/components as the public site, while the
           original dashboard markup and behaviour stay untouched.
        ====================================================== */
        :root {
            --primary: #7c3aed;
            --primary-light: #c084fc;
            --pink: #db2777;
            --violet: #7c3aed;
            --blue: #2563eb;
            --gradient: linear-gradient(120deg, #7c3aed 0%, #db2777 52%, #2563eb 100%);
            --glow: rgba(124, 58, 237, .18);

            --background: #f8f5ff;
            --card: #ffffff;
            --text: #1b1533;
            --muted: #66617f;
            --border: rgba(124, 58, 237, .14);
            --sidebar: #ffffff;
            --shadow: 0 10px 28px rgba(76, 29, 149, .10);
        }

        html.dark-mode {
            --primary: #8b5cf6;
            --primary-light: #c084fc;
            --pink: #ec4899;
            --violet: #8b5cf6;
            --blue: #3b82f6;
            --gradient: linear-gradient(120deg, #8b5cf6 0%, #ec4899 52%, #3b82f6 100%);
            --glow: rgba(139, 92, 246, .28);
            --background: #0b0718;
            --card: #1a1233;
            --text: #faf7ff;
            --muted: #b9aed6;
            --border: rgba(168, 85, 247, .22);
            --sidebar: #1a1233;
            --shadow: 0 12px 32px rgba(5, 2, 16, .42);
        }

        body {
            font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .sidebar {
            background: var(--sidebar);
            border-right: 1px solid var(--border);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
        }

        .logo-section { border-bottom-color: var(--border); }

        .sidebar-link:hover {
            background: rgba(168, 85, 247, .1);
            color: var(--primary-light);
        }

        .sidebar-link.active {
            background: var(--primary);
            color: #ffffff;
        }

        .topbar {
            background: var(--card);
            border-bottom: 1px solid var(--border);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
        }

        .page-title h1 {
            font-size: 1.5rem;
            font-weight: 800;
            letter-spacing: -.04em;
        }

        .theme-button {
            border-radius: 11px;
            border-color: var(--border);
            color: var(--violet);
        }
        .theme-button:hover { background: rgba(168, 85, 247, .12); }

        .theme-button svg {
            width: 18px;
            height: 18px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }
        .theme-button .ns-icon-sun { display: none; }
        html.dark-mode .theme-button .ns-icon-moon { display: none; }
        html.dark-mode .theme-button .ns-icon-sun { display: block; }

        .stat-card,
        .dashboard-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 22px;
            box-shadow: var(--shadow);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .stat-icon {
            border-radius: 13px;
            background: rgba(168, 85, 247, .12);
            color: var(--primary-light);
        }

        .stat-icon svg {
            width: 18px;
            height: 18px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .stat-number { font-weight: 800; letter-spacing: -.04em; }
        .card-header h2 { font-weight: 800; letter-spacing: -.03em; }

    </style>

    <link rel="stylesheet" href="admin_dark_controls.css">
    <link rel="stylesheet" href="../assets/back-button.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
    <script>try{localStorage.setItem('notesphere_offline_ready','1')}catch(e){}</script>
</head>

<body>

<div class="dashboard-wrapper">

    <!-- =====================================================
         SIDEBAR
    ====================================================== -->

    <aside class="sidebar">

        <div class="logo-section">

            <img src="../assets/icon-512-maskable.png?v=8" alt="CDM Logo" style="width:48px;height:auto;">

            <div class="logo-text">
                NoteSphere
            </div>

        </div>

        <div class="admin-label">
            <?php echo e($admin_name); ?>
        </div>

        <div class="admin-role-label">
            Administrator
        </div>

        <nav class="sidebar-menu">

            <!-- DASHBOARD -->

            <a
                href="admin_dashboard.php"
                class="sidebar-link active"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M3 10.5L12 3l9 7.5"></path>
                        <path d="M5 9.5V21h14V9.5"></path>
                        <path d="M9 21v-7h6v7"></path>
                    </svg>

                </span>

                <span>
                    Dashboard
                </span>

            </a>

            <!-- MANAGE USERS -->

            <a
                href="manage_users.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                        <circle cx="9" cy="7" r="4"></circle>
                        <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                    </svg>

                </span>

                <span>
                    Manage Users
                </span>

            </a>

            <!-- ID REFERENCE -->

            <a
                href="admin_id_design.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                        <circle cx="8.5" cy="11" r="2"></circle>
                        <path d="M5.5 16c0-1.4 1.3-2.5 3-2.5s3 1.1 3 2.5"></path>
                        <path d="M14 10h4"></path>
                        <path d="M14 14h4"></path>
                    </svg>

                </span>

                <span>
                    ID Reference
                </span>

            </a>

            <!-- MANAGE NOTES -->

            <a
                href="manage_notes.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M4 4h16v16H4z"></path>
                        <path d="M8 8h8"></path>
                        <path d="M8 12h8"></path>
                        <path d="M8 16h5"></path>
                    </svg>

                </span>

                <span>
                    Manage Notes
                </span>

            </a>

            <!-- HELPBOARD -->

            <a
                href="manage_helpboard.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <circle cx="12" cy="12" r="9"></circle>
                        <path d="M9.5 9a2.5 2.5 0 1 1 4.2 1.8c-.9.8-1.7 1.3-1.7 2.7"></path>
                        <path d="M12 17h.01"></path>
                    </svg>

                </span>

                <span>
                    Helpboard
                </span>

            </a>

            <!-- ADMIN ANNOUNCEMENT -->

            <a
                href="announcement_control.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M3 10v4a1 1 0 0 0 1 1h2l4 4V5L6 9H4a1 1 0 0 0-1 1z"></path>
                        <path d="M15 8a5 5 0 0 1 0 8"></path>
                    </svg>

                </span>

                <span>
                    Admin Announcement
                </span>

            </a>

            <!-- SYSTEM QUALITY -->

            <a
                href="system_quality.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M3 12h4l2 5 4-10 2 5h6"></path>
                    </svg>

                </span>

                <span>
                    System Quality
                </span>

            </a>

            <!-- LOGOUT -->

            <a
                href="../auth/logout.php"
                class="sidebar-link"
                id="logoutLink"
            >

                <span class="sidebar-icon">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M10 17l5-5-5-5"></path>
                        <path d="M15 12H3"></path>
                        <path d="M21 3v18"></path>
                    </svg>

                </span>

                <span>
                    Logout
                </span>

            </a>

        </nav>

    </aside>

    <!-- =====================================================
         MAIN
    ====================================================== -->

    <main class="main-content">

        <!-- MOBILE HEADER -->

        <div class="mobile-header">

            <div class="mobile-logo">
                NoteSphere
            </div>

            <button
                type="button"
                class="theme-button"
                id="mobileThemeButton"
                title="Toggle theme"
                aria-label="Toggle theme"
            >
                <svg class="ns-icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"></path></svg>
                <svg class="ns-icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg>
            </button>

        </div>

        <!-- TOPBAR -->

        <header class="topbar">

            <div class="page-title">

                <h1>
                    Admin Dashboard
                </h1>

                <p>
                    Manage and monitor your NoteSphere system
                </p>

            </div>

            <div class="topbar-right">

                <div class="approval-wrap">

                    <button
                        type="button"
                        class="approval-bell"
                        id="approvalBell"
                        aria-label="Approval notifications"
                        aria-expanded="false"
                        title="Pending approvals"
                    >
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                            <path d="M10 21h4"></path>
                        </svg>

                        <span
                            class="approval-badge"
                            id="approvalBadge"
                            <?php echo $approval_counts['total'] > 0 ? '' : 'hidden'; ?>
                        >
                            <?php echo (int) $approval_counts['total']; ?>
                        </span>

                    </button>

                    <div
                        class="approval-panel"
                        id="approvalPanel"
                        hidden
                    >
                        <div class="approval-panel-head">
                            <strong>Pending approvals</strong>
                            <span id="approvalPanelTotal">
                                <?php echo (int) $approval_counts['total']; ?>
                            </span>
                        </div>

                        <a
                            href="manage_notes.php?filter=pending"
                            class="approval-item"
                        >
                            <span class="approval-item-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M8 13h8"></path><path d="M8 17h5"></path></svg></span>
                            <span class="approval-item-copy">
                                <strong>Shared notes</strong>
                                <small>Waiting for your approval</small>
                            </span>
                            <span class="approval-item-count" id="approvalNotesCount">
                                <?php echo (int) $approval_counts['notes']; ?>
                            </span>
                        </a>

                        <a
                            href="manage_helpboard.php?status=pending"
                            class="approval-item"
                        >
                            <span class="approval-item-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path><path d="M8 9h8"></path><path d="M8 13h5"></path></svg>
                            </span>
                            <span class="approval-item-copy">
                                <strong>Helpboard posts</strong>
                                <small>New student questions</small>
                            </span>
                            <span class="approval-item-count" id="approvalHelpCount">
                                <?php echo (int) $approval_counts['help']; ?>
                            </span>
                        </a>

                        <div class="approval-panel-foot">
                            <span id="approvalReviewCount">
                                <?php echo (int) $approval_counts['review']; ?>
                            </span>
                            flagged content notice(s)
                        </div>

                    </div>

                </div>

                <button
                    type="button"
                    class="theme-button"
                    id="themeButton"
                    title="Toggle theme"
                    aria-label="Toggle theme"
                >
                    <svg class="ns-icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"></path></svg>
                    <svg class="ns-icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg>
                </button>



            </div>

        </header>

        <!-- CONTENT -->

        <section class="content">


            <!-- =================================================
                 DASHBOARD GRID
            ================================================== -->

            <div class="dashboard-grid">

                <!-- WEEKLY ACTIVITY -->

                <div class="card chart-card chart-card-wide">

                    <div class="card-header">
                        <div>
                            <h2>Weekly Activity</h2>
                            <p>Notes uploaded and new users in the last 7 days.</p>
                        </div>
                        <span class="chart-badge">Last 7 days</span>
                    </div>

                    <div class="card-body">
                        <div class="chart-holder">
                            <canvas id="chartUploads" aria-label="Notes uploaded and new users per day" role="img"></canvas>
                        </div>
                    </div>

                </div>

                <!-- NOTES BY STATUS -->

                <div class="card chart-card">

                    <div class="card-header">
                        <div>
                            <h2>Notes by Status</h2>
                            <p>Approved, pending, and rejected uploads.</p>
                        </div>
                        <span class="chart-badge">Status</span>
                    </div>

                    <div class="card-body">
                        <div class="chart-holder">
                            <canvas id="chartNotesStatus" aria-label="Notes by status" role="img"></canvas>
                        </div>
                    </div>

                </div>

                <!-- STUDENTS BY INSTITUTE -->

                <div class="card chart-card">

                    <div class="card-header">
                        <div>
                            <h2>Students by Institute</h2>
                            <p>ICS, ITE, IBE, and students without one.</p>
                        </div>
                        <span class="chart-badge">Institute</span>
                    </div>

                    <div class="card-body">
                        <div class="chart-holder">
                            <canvas id="chartStudents" aria-label="Students by institute" role="img"></canvas>
                        </div>
                    </div>

                </div>

                <!-- USERS BY ROLE -->

                <div class="card chart-card">

                    <div class="card-header">
                        <div>
                            <h2>Users by Role</h2>
                            <p>Students, admins, and other accounts.</p>
                        </div>
                        <span class="chart-badge">Role</span>
                    </div>

                    <div class="card-body">
                        <div class="chart-holder">
                            <canvas id="chartUsersRole" aria-label="Users by role" role="img"></canvas>
                        </div>
                    </div>

                </div>

                <!-- HELP BOARD -->

                <div class="card chart-card">

                    <div class="card-header">
                        <div>
                            <h2>Help Board</h2>
                            <p>Resolved questions versus ones still open.</p>
                        </div>
                        <span class="chart-badge">Q&amp;A</span>
                    </div>

                    <div class="card-body">
                        <div class="chart-holder">
                            <canvas id="chartHelp" aria-label="Help Board questions" role="img"></canvas>
                        </div>
                    </div>

                </div>

                <!-- LOGIN ACCESS CONTROL -->

                <div class="card security-alert-card">

                    <div class="card-header">

                        <div class="security-alert-heading">

                            <span class="security-alert-symbol" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            </span>

                            <div>
                                <h2>Login Access</h2>
                                <p>Close sign-in during suspicious attempts. Admin accounts can still enter.</p>
                            </div>

                        </div>

                    </div>

                    <div class="card-body">

                        <?php if ($securityNoticeText !== ''): ?>
                            <div class="security-notice"><?php echo htmlspecialchars($securityNoticeText); ?></div>
                        <?php endif; ?>

                        <div class="login-lock-panel <?php echo $login_lock_active ? 'is-locked' : 'is-open'; ?>">

                            <div class="login-lock-copy">
                                <strong><?php echo $login_lock_active ? 'Login is closed' : 'Login is open'; ?></strong>
                                <span>
                                    <?php
                                    echo htmlspecialchars(
                                        $login_lock_active
                                            ? ($login_lock_reason !== ''
                                                ? $login_lock_reason
                                                : 'Students cannot sign in until you reopen it. Admins can still sign in.')
                                            : 'Everyone can sign in normally.'
                                    );
                                    ?>
                                </span>
                            </div>

                            <form method="POST" class="security-action-form">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="security_action" value="<?php echo $login_lock_active ? 'unlock_login' : 'lock_login'; ?>">
                                <button type="submit" class="security-lock-button <?php echo $login_lock_active ? 'is-unlock' : 'is-lock'; ?>">
                                    <?php echo $login_lock_active ? 'Open Login' : 'Close Login'; ?>
                                </button>
                            </form>

                        </div>

                        <?php if (!empty($security_blocked_ips)): ?>
                            <div class="security-blocked-section">
                                <h3>Blocked networks <span><?php echo count($security_blocked_ips); ?></span></h3>

                                <?php foreach ($security_blocked_ips as $blockedIp): ?>
                                    <div class="security-blocked-row">
                                        <div>
                                            <strong><?php echo htmlspecialchars((string) $blockedIp['blocked_ip']); ?></strong>
                                            <small>
                                                <?php echo htmlspecialchars((string) ($blockedIp['email_attempted'] ?: 'No email recorded')); ?>
                                                &middot; <?php echo htmlspecialchars((string) $blockedIp['blocked_at']); ?>
                                            </small>
                                        </div>

                                        <form method="POST" class="security-action-form">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                            <input type="hidden" name="security_action" value="unblock_ip">
                                            <input type="hidden" name="blocked_ip" value="<?php echo htmlspecialchars((string) $blockedIp['blocked_ip']); ?>">
                                            <button type="submit" class="security-action-button is-unblock">Unblock</button>
                                        </form>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                    </div>

                </div>

            </div>

        </section>

    </main>

</div>

<!-- =========================================================
     STORAGE MODAL
========================================================== -->

<div
    class="modal-overlay"
    id="storageModal"
>

    <div class="modal">

        <div class="modal-header">

            <h2>
                Manage System Settings
            </h2>

            <button
                type="button"
                class="modal-close"
                id="closeStorageModal"
            >
                &times;
            </button>

        </div>

        <form
            method="POST"
            id="storageForm"
        >

            <input
                type="hidden"
                name="storage_action"
                value="manage_storage"
            >

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo e($csrf_token); ?>"
            >

            <div class="modal-body">

                <!-- SYSTEM STORAGE -->

                <div class="form-group">

                    <label for="add_system_storage_tb">
                        Add System Storage (TB)
                    </label>

                    <input
                        type="number"
                        id="add_system_storage_tb"
                        name="add_system_storage_tb"
                        min="0"
                        step="0.01"
                        value="0"
                    >

                    <div class="form-help">

                        Current system storage:
                        <?php
                        echo number_format(
                            $total_storage_tb,
                            2
                        );
                        ?>
                        TB.

                        Add additional storage if the
                        system is getting full.

                    </div>

                </div>

                <!-- STUDENT STORAGE -->

                <div class="form-group">

                    <label for="student_storage_gb">
                        Student Storage Quota (GB)
                    </label>

                    <input
                        type="number"
                        id="student_storage_gb"
                        name="student_storage_gb"
                        min="0.01"
                        step="0.01"
                        value="<?php
                            echo e(
                                number_format(
                                    $student_storage_gb,
                                    2,
                                    '.',
                                    ''
                                )
                            );
                        ?>"
                        required
                    >

                    <div class="form-help">

                        Maximum storage assigned to
                        each student.

                    </div>

                </div>

                <!-- PROFESSOR STORAGE -->

                <div class="form-group">

                    <label for="professor_storage_gb">
                        Professor Storage Quota (GB)
                    </label>

                    <input
                        type="number"
                        id="professor_storage_gb"
                        name="professor_storage_gb"
                        min="0.01"
                        step="0.01"
                        value="<?php
                            echo e(
                                number_format(
                                    $professor_storage_gb,
                                    2,
                                    '.',
                                    ''
                                )
                            );
                        ?>"
                        required
                    >

                    <div class="form-help">

                        Maximum storage assigned to
                        each professor.

                    </div>

                </div>

                <!-- USER CAPACITY -->

                <div class="form-group">

                    <label>
                        Maximum System Users
                    </label>

                    <div class="form-help">

                        <strong>No maximum user limit.</strong>
                        Registration does not check a total account cap.

                        Current users:
                        <?php
                        echo number_format(
                            $total_users
                        );
                        ?>.

                    </div>

                </div>

                <!-- DEVICE NOTIFICATIONS -->

                <div class="form-group">

                    <label>
                        Device Notifications
                    </label>

                    <button
                        type="button"
                        class="security-notification-button"
                        id="storageEnableNotifications"
                    >
                        Enable Device Notifications
                    </button>

                    <div class="form-help">

                        Allow browser/device notifications for
                        security alerts and push updates.

                    </div>

                </div>

            </div>

            <div class="modal-footer">

                <button
                    type="button"
                    class="secondary-button"
                    id="cancelStorageModal"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="primary-button"
                >
                    Save Changes
                </button>

            </div>

        </form>

    </div>

</div>

<script>

    // ========================================================
    // THEME
    // ========================================================

    const themeButton =
        document.getElementById(
            'themeButton'
        );

    const mobileThemeButton =
        document.getElementById(
            'mobileThemeButton'
        );

    // The moon/sun SVGs swap through CSS on html.dark-mode.
    function toggleTheme() {

        const html =
            document.documentElement;

        const isDark =
            html.classList.toggle(
                'dark-mode'
            );

        localStorage.setItem(
            'notesphere_admin_theme',
            isDark ? 'dark' : 'light'
        );
    }

    if (themeButton) {

        themeButton.addEventListener(
            'click',
            toggleTheme
        );
    }

    if (mobileThemeButton) {

        mobileThemeButton.addEventListener(
            'click',
            toggleTheme
        );
    }

    // ========================================================
    // STORAGE MODAL
    // ========================================================

    const storageModal =
        document.getElementById(
            'storageModal'
        );

    const openStorageModal =
        document.getElementById(
            'openStorageModal'
        );

    const closeStorageModal =
        document.getElementById(
            'closeStorageModal'
        );

    const cancelStorageModal =
        document.getElementById(
            'cancelStorageModal'
        );

    function openModal() {

        if (storageModal) {

            storageModal.classList.add(
                'show'
            );
        }
    }

    function closeModal() {

        if (storageModal) {

            storageModal.classList.remove(
                'show'
            );
        }
    }

    if (openStorageModal) {

        openStorageModal.addEventListener(
            'click',
            openModal
        );
    }

    if (closeStorageModal) {

        closeStorageModal.addEventListener(
            'click',
            closeModal
        );
    }

    if (cancelStorageModal) {

        cancelStorageModal.addEventListener(
            'click',
            closeModal
        );
    }

    if (storageModal) {

        storageModal.addEventListener(
            'click',
            function (event) {

                if (
                    event.target ===
                    storageModal
                ) {

                    closeModal();
                }

            }
        );
    }

    // ========================================================
    // SAVE CONFIRMATION
    // ========================================================

    const storageForm =
        document.getElementById(
            'storageForm'
        );

    if (storageForm) {

        storageForm.addEventListener(
            'submit',
            function (event) {

                const addStorageInput =
                    document.getElementById(
                        'add_system_storage_tb'
                    );

                const studentStorageInput =
                    document.getElementById(
                        'student_storage_gb'
                    );

                const professorStorageInput =
                    document.getElementById(
                        'professor_storage_gb'
                    );

                const addStorage =
                    parseFloat(
                        addStorageInput.value
                    ) || 0;

                const studentStorage =
                    parseFloat(
                        studentStorageInput.value
                    ) || 0;

                const professorStorage =
                    parseFloat(
                        professorStorageInput.value
                    ) || 0;

                if (addStorage < 0) {

                    event.preventDefault();

                    Swal.fire({

                        icon: 'error',

                        title: 'Invalid Storage',

                        text:
                            'Additional system storage cannot be negative.'

                    });

                    return;
                }

                if (studentStorage <= 0) {

                    event.preventDefault();

                    Swal.fire({

                        icon: 'error',

                        title:
                            'Invalid Student Storage',

                        text:
                            'Student storage must be greater than 0 GB.'

                    });

                    return;
                }

                if (professorStorage <= 0) {

                    event.preventDefault();

                    Swal.fire({

                        icon: 'error',

                        title:
                            'Invalid Professor Storage',

                        text:
                            'Professor storage must be greater than 0 GB.'

                    });

                    return;
                }

                event.preventDefault();

                Swal.fire({

                    icon: 'question',

                    title:
                        'Save Changes?',

                    text:
                        'The storage settings will be updated.',

                    showCancelButton: true,

                    confirmButtonText:
                        'Yes, Save Changes',

                    cancelButtonText:
                        'Cancel',

                    reverseButtons: true

                }).then(
                    function (result) {

                        if (
                            result.isConfirmed
                        ) {

                            storageForm.submit();
                        }

                    }
                );
            }
        );
    }

    // ========================================================
    // LOGOUT CONFIRMATION
    // ========================================================

    const logoutLink =
        document.getElementById(
            'logoutLink'
        );

    if (logoutLink) {

        logoutLink.addEventListener(
            'click',
            function (event) {

                event.preventDefault();

                const logoutUrl =
                    this.getAttribute(
                        'href'
                    );

                Swal.fire({

                    icon: 'question',

                    title:
                        'Logout?',

                    text:
                        'Are you sure you want to logout?',

                    showCancelButton: true,

                    confirmButtonText:
                        'Yes, Logout',

                    cancelButtonText:
                        'Cancel',

                    reverseButtons: true

                }).then(
                    function (result) {

                        if (
                            result.isConfirmed
                        ) {

                            window.location.href =
                                logoutUrl;
                        }

                    }
                );
            }
        );
    }

</script>

<?php if ($storage_success !== ''): ?>

<script>

    Swal.fire({

        icon: 'success',

        title: 'Success',

        text:
            <?php
            echo json_encode(
                $storage_success
            );
            ?>,

        confirmButtonText:
            'OK'

    });

</script>

<?php endif; ?>

<?php if ($storage_error !== ''): ?>

<script>

    Swal.fire({

        icon: 'error',

        title:
            'Something went wrong',

        text:
            <?php
            echo json_encode(
                $storage_error
            );
            ?>,

        confirmButtonText:
            'OK'

    });

</script>

<?php endif; ?>



<script>
(function () {
    // In-app approval notifications (pending notes + Helpboard posts).
    var bell = document.getElementById('approvalBell');
    var panel = document.getElementById('approvalPanel');
    var badge = document.getElementById('approvalBadge');
    var totalEl = document.getElementById('approvalPanelTotal');
    var notesEl = document.getElementById('approvalNotesCount');
    var helpEl = document.getElementById('approvalHelpCount');
    var reviewEl = document.getElementById('approvalReviewCount');

    if (!bell || !panel || !badge) {
        return;
    }

    var lastCounts = {
        total: parseInt(badge.textContent, 10) || 0,
        notes: parseInt(notesEl ? notesEl.textContent : '0', 10) || 0,
        help: parseInt(helpEl ? helpEl.textContent : '0', 10) || 0,
        latest: <?php echo (int) $approval_counts['latest']; ?>
    };

    // Opening the bell counts as seeing the flagged-content notices, so those
    // notices are marked read and the badge drops immediately.
    function markReviewRead() {
        fetch(window.location.pathname + '?approval_counts_json=1&mark_review_read=1&t=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data.ok && data.counts) {
                    renderCounts(data.counts);
                    lastCounts.total = parseInt(data.counts.total, 10) || 0;
                    lastCounts.latest = parseInt(data.counts.latest, 10) || 0;
                }
            })
            .catch(function (error) {
                console.debug('Review notice acknowledgement unavailable.', error);
            });
    }

    // Toggle dropdown.
    bell.addEventListener('click', function (event) {
        event.stopPropagation();
        var willOpen = panel.hidden;
        panel.hidden = !willOpen;
        bell.setAttribute('aria-expanded', willOpen ? 'true' : 'false');

        if (willOpen) {
            markReviewRead();
        }
    });

    document.addEventListener('click', function (event) {
        if (!panel.hidden && !panel.contains(event.target) && event.target !== bell) {
            panel.hidden = true;
            bell.setAttribute('aria-expanded', 'false');
        }
    });

    function renderCounts(counts) {
        var total = parseInt(counts.total, 10) || 0;

        badge.textContent = total > 99 ? '99+' : String(total);
        badge.hidden = total <= 0;

        if (totalEl) {
            totalEl.textContent = String(total);
        }
        if (notesEl) {
            notesEl.textContent = String(parseInt(counts.notes, 10) || 0);
        }
        if (helpEl) {
            helpEl.textContent = String(parseInt(counts.help, 10) || 0);
        }
        if (reviewEl) {
            reviewEl.textContent = String(parseInt(counts.review, 10) || 0);
        }
    }

    function showApprovalToast(counts) {
        var notes = parseInt(counts.notes, 10) || 0;
        var help = parseInt(counts.help, 10) || 0;
        var registrations = parseInt(counts.registrations, 10) || 0;

        var parts = [];
        if (notes > 0) {
            parts.push(notes + ' note' + (notes === 1 ? '' : 's'));
        }
        if (help > 0) {
            parts.push(help + ' Helpboard post' + (help === 1 ? '' : 's'));
        }
        if (registrations > 0) {
            parts.push(registrations + ' ID approval' + (registrations === 1 ? '' : 's'));
        }

        if (!window.Swal) {
            return;
        }

        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'warning',
            title: 'New item awaiting approval',
            text: parts.length ? parts.join(' and ') + ' need review.' : 'A content review notice arrived.',
            showConfirmButton: false,
            timer: 7000,
            timerProgressBar: true
        });
    }

    var toastCooldown = false;

    function pollApprovalCounts() {
        fetch(window.location.pathname + '?approval_counts_json=1&t=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.ok || !data.counts) {
                    return;
                }

                var counts = data.counts;
                var latest = parseInt(counts.latest, 10) || 0;
                var increased =
                    (parseInt(counts.total, 10) || 0) > lastCounts.total ||
                    latest > lastCounts.latest;

                renderCounts(counts);

                if (increased && !toastCooldown) {
                    showApprovalToast(counts);
                    toastCooldown = true;
                    window.setTimeout(function () { toastCooldown = false; }, 30000);
                }

                lastCounts.total = parseInt(counts.total, 10) || 0;
                lastCounts.latest = latest;
            })
            .catch(function (error) {
                console.debug('Approval counts polling unavailable.', error);
            });
    }

    window.setInterval(pollApprovalCounts, 10000);
})();
</script>

<script>
(function () {
    var path = window.location.pathname.split('/').pop() || 'admin_dashboard.php';
    document.querySelectorAll('.sidebar-link').forEach(function (link) {
        var href = (link.getAttribute('href') || '').split('/').pop().split('?')[0];
        if (href && href === path) {
            link.classList.add('active');
        } else {
            link.classList.remove('active');
        }
    });
})();
</script>
<script>
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('../sw.js', { scope: '../' }).catch(function (error) {
            console.warn('Service worker registration failed:', error);
        });
    });
}
</script>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    if (!window.Chart) return;

    var uploadDays = <?php echo json_encode(array_keys($chart_upload_days)); ?>;
    var uploadValues = <?php echo json_encode(array_values($chart_upload_days)); ?>;
    var userValues = <?php echo json_encode(array_values($chart_user_days)); ?>;
    var notesStatus = <?php echo json_encode(array_values($chart_notes_status)); ?>;
    var studentsInstitute = <?php echo json_encode(array_values($chart_students_institute)); ?>;
    var usersRole = <?php echo json_encode(array_values($chart_users_role)); ?>;
    var helpResolved = <?php echo (int) $chart_help['resolved']; ?>;
    var helpOpen = <?php echo (int) $chart_help['open']; ?>;

    var rootStyles = getComputedStyle(document.documentElement);
    var mutedColor = (rootStyles.getPropertyValue('--muted') || '').trim() || '#6b7280';
    var gridColor = 'rgba(148, 163, 184, .16)';
    var palette = ['#a855f7', '#ec4899', '#3b82f6', '#f5c542', '#22c55e', '#67e8f9'];

    Chart.defaults.color = mutedColor;
    Chart.defaults.font.family = "'Plus Jakarta Sans', system-ui, sans-serif";
    Chart.defaults.font.size = 10;

    // Print totals in the middle of doughnuts and counts on bars/slices.
    Chart.register({
        id: 'valueLabels',
        afterDatasetsDraw: function (chart) {
            var ctx = chart.ctx;
            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.font = "800 9px 'Plus Jakarta Sans', system-ui, sans-serif";

            if (chart.config.type === 'bar') {
                chart.data.datasets.forEach(function (dataset, datasetIndex) {
                    var barMeta = chart.getDatasetMeta(datasetIndex);

                    barMeta.data.forEach(function (element, index) {
                        var value = Number(dataset.data[index]) || 0;
                        if (!value) return;

                        ctx.fillStyle = element.options.backgroundColor || '#a855f7';
                        ctx.fillText(String(value), element.x, element.y - 8);
                    });
                });
            }

            if (chart.config.type === 'doughnut') {
                var meta = chart.getDatasetMeta(0);
                var values = chart.data.datasets[0].data || [];
                var total = values.reduce(function (sum, value) { return sum + (Number(value) || 0); }, 0);

                meta.data.forEach(function (element, index) {
                    var value = Number(values[index]) || 0;
                    if (!value || !total) return;

                    var share = value / total;
                    if (share < 0.09) return; // too thin for a readable label

                    var angle = (element.startAngle + element.endAngle) / 2;
                    var radius = (element.innerRadius + element.outerRadius) / 2;
                    var x = element.x + Math.cos(angle) * radius;
                    var y = element.y + Math.sin(angle) * radius;

                    ctx.fillStyle = '#ffffff';
                    ctx.fillText(String(value), x, y);
                });
            }

            ctx.restore();
        },
        afterDraw: function (chart) {
            if (chart.config.type !== 'doughnut') return;

            var values = chart.data.datasets[0].data || [];
            var total = values.reduce(function (sum, value) { return sum + (Number(value) || 0); }, 0);
            var meta = chart.getDatasetMeta(0);

            if (!meta.data.length) return;

            var x = meta.data[0].x;
            var y = meta.data[0].y;
            var ctx = chart.ctx;

            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = mutedColor;
            ctx.font = "800 18px 'Plus Jakarta Sans', system-ui, sans-serif";
            ctx.fillText(String(total), x, y - 5);
            ctx.font = "700 8px 'Plus Jakarta Sans', system-ui, sans-serif";
            ctx.fillText('TOTAL', x, y + 11);
            ctx.restore();
        }
    });

    function doughnut(id, labels, values) {
        var node = document.getElementById(id);
        if (!node) return;

        new Chart(node, {
            type: 'doughnut',
            data: {
                labels: labels.map(function (label, index) {
                    return label + ' · ' + (Number(values[index]) || 0);
                }),
                datasets: [{
                    data: values,
                    backgroundColor: palette,
                    borderWidth: 0,
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '64%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 7,
                            boxHeight: 7,
                            padding: 12,
                            font: { size: 10, weight: '700' }
                        }
                    }
                }
            }
        });
    }

    var uploadsCanvas = document.getElementById('chartUploads');
    if (uploadsCanvas) {
        new Chart(uploadsCanvas, {
            type: 'bar',
            data: {
                labels: uploadDays,
                datasets: [{
                    label: 'Notes uploaded',
                    data: uploadValues,
                    backgroundColor: 'rgba(168, 85, 247, .6)',
                    hoverBackgroundColor: '#a855f7',
                    borderRadius: 8,
                    maxBarThickness: 30
                }, {
                    label: 'New users',
                    data: userValues,
                    backgroundColor: 'rgba(236, 72, 153, .6)',
                    hoverBackgroundColor: '#ec4899',
                    borderRadius: 8,
                    maxBarThickness: 30
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        labels: {
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 7,
                            boxHeight: 7,
                            font: { size: 10, weight: '700' }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, border: { display: false }, ticks: { color: mutedColor } },
                    y: { beginAtZero: true, ticks: { precision: 0, color: mutedColor }, grid: { color: gridColor }, border: { display: false } }
                }
            }
        });
    }

    doughnut('chartNotesStatus', ['Approved', 'Pending', 'Rejected'], notesStatus);
    doughnut('chartStudents', ['ICS', 'ITE', 'IBE', 'Unset'], studentsInstitute);
    doughnut('chartUsersRole', ['Students', 'Admins', 'Other'], usersRole);
    doughnut('chartHelp', ['Resolved', 'Open'], [helpResolved, helpOpen]);
})();
</script>

<?php include __DIR__ . '/admin_guide.php'; ?>
</body>
</html>
