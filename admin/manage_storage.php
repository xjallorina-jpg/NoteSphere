
<?php

// =========================================================
// NoteSphere - Admin Academic Settings
// Academic Settings + Separate Enrollment Update Control
// =========================================================

session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';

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

date_default_timezone_set('Asia/Manila');

// =========================================================
// CSRF TOKEN
// =========================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];

// =========================================================
// HELPER
// =========================================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// =========================================================
// ADMIN INFORMATION
// =========================================================

$admin_name = 'Administrator';

try {
    $adminStmt = $conn->prepare("
        SELECT full_name
        FROM users
        WHERE user_id = ?
          AND role = 'admin'
        LIMIT 1
    ");

    $adminStmt->execute([(int) $_SESSION['user_id']]);
    $adminInfo = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!empty($adminInfo['full_name'])) {
        $admin_name = trim($adminInfo['full_name']);
    } elseif (!empty($_SESSION['full_name'])) {
        $admin_name = trim($_SESSION['full_name']);
    } elseif (!empty($_SESSION['name'])) {
        $admin_name = trim($_SESSION['name']);
    }
} catch (PDOException $e) {
    error_log('NoteSphere admin information error: ' . $e->getMessage());

    if (!empty($_SESSION['full_name'])) {
        $admin_name = trim($_SESSION['full_name']);
    } elseif (!empty($_SESSION['name'])) {
        $admin_name = trim($_SESSION['name']);
    }
}

if ($admin_name === '') {
    $admin_name = 'Administrator';
}

$admin_initial = strtoupper(substr($admin_name, 0, 1));

if ($admin_initial === '') {
    $admin_initial = 'A';
}

// =========================================================
// DEFAULT VALUES
// =========================================================

$currentAcademicYear = '2026-2027';
$currentSemester = '1st Semester';
$allowStudentUpdate = false;
$updatedAt = null;

$settingsSuccess = '';
$settingsError = '';

// =========================================================
// POST ACTIONS
// =========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // =====================================================
    // CSRF CHECK
    // =====================================================

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        $submittedToken === '' ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $_SESSION['settings_error'] =
            'Invalid security token. Please try again.';

        header("Location: manage_storage.php");
        exit();
    }

    $action = $_POST['action'] ?? '';

    // =====================================================
    // UPDATE ACADEMIC SETTINGS
    // =====================================================

    if ($action === 'update_academic_settings') {

        $academicYear = trim(
            (string) ($_POST['current_academic_year'] ?? '')
        );

        $semester = trim(
            (string) ($_POST['current_semester'] ?? '')
        );

        // VALIDATE SCHOOL YEAR

        if (
            $academicYear === '' ||
            !preg_match(
                '/^\d{4}-\d{4}$/',
                $academicYear
            )
        ) {
            $_SESSION['settings_error'] =
                'Please enter a valid academic year, such as 2026-2027.';

            header("Location: manage_storage.php");
            exit();
        }

        // VALIDATE SEMESTER

        $allowedSemesters = [
            '1st Semester',
            '2nd Semester',
            'Summer'
        ];

        if (!in_array($semester, $allowedSemesters, true)) {
            $_SESSION['settings_error'] =
                'Invalid semester selected.';

            header("Location: manage_storage.php");
            exit();
        }

        // UPDATE DATABASE + NOTIFY STUDENTS WHEN THE ACADEMIC PERIOD CHANGES

        try {
            $oldAcademicYear = '2026-2027';
            $oldSemester = '1st Semester';

            $currentTermStmt = $conn->prepare("
                SELECT current_academic_year, current_semester
                FROM system_settings
                WHERE id = 1
                LIMIT 1
            ");
            $currentTermStmt->execute();
            $currentTerm = $currentTermStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            if (!empty($currentTerm['current_academic_year'])) {
                $oldAcademicYear = trim((string) $currentTerm['current_academic_year']);
            }
            if (!empty($currentTerm['current_semester'])) {
                $oldSemester = trim((string) $currentTerm['current_semester']);
            }

            $yearChanged = $academicYear !== $oldAcademicYear;
            $semesterChanged = $semester !== $oldSemester;
            $periodChanged = $yearChanged || $semesterChanged;

            $conn->beginTransaction();

            $updateStmt = $conn->prepare("
                UPDATE system_settings
                SET
                    current_academic_year = ?,
                    current_semester = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = 1
            ");

            $updateStmt->execute([
                $academicYear,
                $semester
            ]);

            if ($periodChanged) {
                $changedFields = [];
                if ($yearChanged) {
                    $changedFields[] = 'School Year';
                }
                if ($semesterChanged) {
                    $changedFields[] = 'Semester';
                }

                $notificationTitle = 'School Year and Semester Updated';
                if (count($changedFields) === 1) {
                    $notificationTitle = $changedFields[0] . ' Updated';
                }

                $notificationMessage =
                    'The administrator changed the academic period. ' .
                    'Current School Year: ' . $academicYear . '. ' .
                    'Current Semester: ' . $semester . '.';

                if ($yearChanged) {
                    $notificationMessage .=
                        ' School Year changed from ' . $oldAcademicYear .
                        ' to ' . $academicYear . '.';
                }
                if ($semesterChanged) {
                    $notificationMessage .=
                        ' Semester changed from ' . $oldSemester .
                        ' to ' . $semester . '.';
                }

                $notificationMessage .=
                    ' Announcements from other academic periods are available in Archive SY.';

                $notifyStmt = $conn->prepare("
                    INSERT INTO notifications
                        (user_id, type, title, message, is_read, created_at)
                    SELECT
                        user_id,
                        'academic_period',
                        ?,
                        ?,
                        0,
                        NOW()
                    FROM users
                    WHERE role = 'student'
                ");
                $notifyStmt->execute([$notificationTitle, $notificationMessage]);
            }

            $conn->commit();

            $_SESSION['settings_success'] =
                'School Year and Semester successfully updated!' .
                ($periodChanged ? ' Students were notified.' : '');

        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log(
                'NoteSphere academic settings update error: ' .
                $e->getMessage()
            );

            $_SESSION['settings_error'] =
                'Unable to update the academic settings.';
        }

        header("Location: manage_storage.php");
        exit();
    }

    // =====================================================
    // UPDATE ENROLLMENT ACCESS
    // =====================================================

    if ($action === 'update_enrollment_access') {

        $enrollmentAccess = isset($_POST['allow_student_update'])
            ? 1
            : 0;

        try {
            $updateEnrollmentStmt = $conn->prepare("
                UPDATE system_settings
                SET
                    allow_student_update = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = 1
            ");

            $updateEnrollmentStmt->execute([
                $enrollmentAccess
            ]);

            if ($enrollmentAccess === 1) {
                $_SESSION['settings_success'] =
                    'Student Enrollment Update has been opened.';
            } else {
                $_SESSION['settings_success'] =
                    'Student Enrollment Update has been locked.';
            }

        } catch (PDOException $e) {
            error_log(
                'NoteSphere enrollment access update error: ' .
                $e->getMessage()
            );

            $_SESSION['settings_error'] =
                'Unable to update the enrollment access setting.';
        }

        header("Location: manage_storage.php");
        exit();
    }

    // INVALID ACTION

    $_SESSION['settings_error'] = 'Invalid action.';
    header("Location: manage_storage.php");
    exit();
}

// =========================================================
// GET CURRENT SYSTEM SETTINGS
// =========================================================

try {
    $settingsStmt = $conn->prepare("
        SELECT
            current_academic_year,
            current_semester,
            allow_student_update,
            updated_at
        FROM system_settings
        WHERE id = 1
        LIMIT 1
    ");

    $settingsStmt->execute();

    $settings = $settingsStmt->fetch(PDO::FETCH_ASSOC);

    if ($settings) {

        if (!empty($settings['current_academic_year'])) {
            $currentAcademicYear =
                trim($settings['current_academic_year']);
        }

        if (!empty($settings['current_semester'])) {
            $currentSemester =
                trim($settings['current_semester']);
        }

        $allowStudentUpdate =
            isset($settings['allow_student_update']) &&
            (int) $settings['allow_student_update'] === 1;

        $updatedAt = $settings['updated_at'] ?? null;
    }

} catch (PDOException $e) {
    error_log(
        'NoteSphere settings retrieval error: ' . $e->getMessage()
    );

    $currentAcademicYear = '2026-2027';
    $currentSemester = '1st Semester';
    $allowStudentUpdate = false;
}

// =========================================================
// SESSION MESSAGES
// =========================================================

if (isset($_SESSION['settings_success'])) {
    $settingsSuccess = $_SESSION['settings_success'];
    unset($_SESSION['settings_success']);
}

if (isset($_SESSION['settings_error'])) {
    $settingsError = $_SESSION['settings_error'];
    unset($_SESSION['settings_error']);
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

    <title>NoteSphere - Academic Settings</title>

    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        /* =====================================================
           ROOT VARIABLES
        ===================================================== */

        :root {
            /* Dashboard / website-matched palette */
            --primary: #a06bff;
            --primary-light: #ff6eb4;
            --pink: #ff6eb4;
            --violet: #a06bff;
            --blue: #4cc9ff;
            --gradient:
                linear-gradient(
                    105deg,
                    #ff6eb4 0%,
                    #a06bff 50%,
                    #4cc9ff 100%
                );
            --glow: rgba(160, 107, 255, .35);

            --background: #f7f5ff;
            --card: rgba(255, 255, 255, .74);

            --text: #1b1533;
            --muted: #66617f;

            --border: rgba(27, 21, 51, .11);
            --sidebar: #ffffff;

            --success: #16a34a;
            --warning: #f59e0b;
            --danger: #dc2626;

            --shadow: 0 20px 50px rgba(70, 40, 140, .12);
        }

        body.dark-mode {
            --background: #080713;
            --card: rgba(255, 255, 255, .035);

            --text: #f8f6ff;
            --muted: #a7a2c3;

            --border: rgba(255, 255, 255, .10);
            --sidebar: rgba(20, 17, 42, .88);

            --shadow: 0 24px 60px rgba(4, 2, 16, .45);
        }

        /* =====================================================
           RESET
        ===================================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Plus Jakarta Sans', sans-serif;
        }

        body {
            min-height: 100vh;
            background: var(--background);
            color: var(--text);
            transition: background 0.25s ease, color 0.25s ease;
        }

        /* =====================================================
           TOPBAR - MATCH PROFESSOR ANNOUNCEMENTS PAGE
        ===================================================== */

        .topbar {
            width: 100%;
            min-height: 76px;
            background: transparent;
            border-bottom: none;

            display: flex;
            align-items: center;
            justify-content: space-between;

            padding: 0 38px;

            position: sticky;
            top: 0;
            z-index: 100;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .brand-name {
            font-size: 20px;
            font-weight: 800;
            letter-spacing: -0.5px;
            color: var(--primary);
        }

        body.dark-mode .brand-name {
            color: #ffffff;
        }

        /* X BUTTON BESIDE NOTESPHERE */

        .close-dashboard-btn {
            width: 36px;
            height: 36px;
            flex-shrink: 0;

            display: inline-flex;
            align-items: center;
            justify-content: center;

            border: 1px solid var(--border);
            border-radius: 10px;

            background: var(--card);
            color: var(--muted);

            text-decoration: none;
            transition: all 0.2s ease;
        }

        .close-dashboard-btn:hover {
            background: var(--danger);
            border-color: var(--danger);
            color: #ffffff;
            transform: scale(1.04);
        }

        .close-dashboard-btn:focus-visible {
            outline: 3px solid rgba(61, 139, 255, 0.35);
            outline-offset: 3px;
        }

        .close-dashboard-btn svg {
            width: 18px;
            height: 18px;
            fill: none;
            stroke: currentColor;
            stroke-width: 2.2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        /* ADMIN PROFILE */

        .profile {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .profile-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;

            background: var(--primary);
            color: #ffffff;

            display: flex;
            align-items: center;
            justify-content: center;

            font-size: 13px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .profile-details {
            text-align: right;
        }

        .profile-name {
            color: var(--text);
            font-size: 12px;
            font-weight: 800;
        }

        .profile-role {
            color: var(--muted);
            font-size: 10px;
            margin-top: 3px;
        }

        /* =====================================================
           MAIN PAGE
        ===================================================== */

        .main {
            width: 100%;
            min-height: calc(100vh - 76px);
            padding: 34px 38px 50px;
        }

        .page-container {
            width: 100%;
            max-width: 1100px;
            margin: 0 auto;
        }

        .page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
        }

        .page-title h1 {
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -0.5px;
            color: var(--text);
        }

        .page-title p {
            margin-top: 6px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        /* =====================================================
           CURRENT SETTINGS
        ===================================================== */

        .current-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 22px;
        }

        .current-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 20px;
            box-shadow: var(--shadow);
            transition: background 0.25s ease, border-color 0.25s ease;
        }

        .current-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-bottom: 7px;
        }

        .current-value {
            font-size: 19px;
            font-weight: 800;
            color: var(--text);
            overflow-wrap: anywhere;
        }

        /* =====================================================
           CARD
        ===================================================== */

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 17px;
            padding: 25px;
            margin-bottom: 22px;
            box-shadow: var(--shadow);
            transition: background 0.25s ease, border-color 0.25s ease;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 20px;
        }

        .card-title h2 {
            font-size: 15px;
            font-weight: 800;
            color: var(--text);
        }

        .card-title p {
            margin-top: 5px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }

        /* =====================================================
           FORM
        ===================================================== */

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 18px;
        }

        .form-group label {
            font-size: 11px;
            font-weight: 800;
            color: var(--text);
        }

        input,
        select {
            width: 100%;
            padding: 12px 13px;

            border: 1px solid var(--border);
            border-radius: 10px;

            background: var(--card);
            color: var(--text);

            outline: none;
            font-size: 12px;

            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        input:focus,
        select:focus {
            border-color: var(--primary-light);
            box-shadow: 0 0 0 3px rgba(61, 139, 255, 0.10);
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        /* =====================================================
           INFO BOX
        ===================================================== */

        .info-box {
            padding: 13px 15px;
            border: 1px solid rgba(61, 139, 255, 0.20);
            background: rgba(61, 139, 255, 0.06);
            border-radius: 11px;

            color: var(--muted);
            font-size: 11px;
            line-height: 1.7;

            margin-bottom: 20px;
        }

        .info-box strong {
            color: var(--text);
        }

        /* =====================================================
           FORM ACTIONS
        ===================================================== */

        .form-actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 5px;
        }

        .save-btn {
            border: none;
            background: var(--primary-light);
            color: #ffffff;

            padding: 11px 20px;
            border-radius: 10px;

            font-size: 11px;
            font-weight: 800;

            cursor: pointer;
            transition: 0.2s ease;
        }

        .save-btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 7px 18px rgba(61, 139, 255, 0.22);
        }

        .save-btn:focus-visible {
            outline: 3px solid rgba(61, 139, 255, 0.35);
            outline-offset: 3px;
        }

        /* =====================================================
           ENROLLMENT CONTROL
        ===================================================== */

        .enrollment-card {
            border: 1px solid var(--border);
        }

        .enrollment-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 18px;
        }

        .enrollment-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;

            padding: 7px 12px;
            border-radius: 20px;

            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .enrollment-open {
            color: var(--success);
            background: rgba(22, 163, 74, 0.10);
            border: 1px solid rgba(22, 163, 74, 0.25);
        }

        .enrollment-locked {
            color: var(--danger);
            background: rgba(220, 38, 38, 0.08);
            border: 1px solid rgba(220, 38, 38, 0.20);
        }

        /* =====================================================
           TOGGLE
        ===================================================== */

        .toggle-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;

            padding: 17px;
            border: 1px solid var(--border);
            border-radius: 13px;
            margin-bottom: 18px;
        }

        .toggle-text {
            flex: 1;
        }

        .toggle-title {
            font-size: 12px;
            font-weight: 800;
            color: var(--text);
            margin-bottom: 5px;
        }

        .toggle-description {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.7;
        }

        /* =====================================================
           SWITCH
        ===================================================== */

        .switch {
            position: relative;
            display: inline-block;
            width: 50px;
            height: 28px;
            flex-shrink: 0;
        }

        .switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }

        .slider {
            position: absolute;
            cursor: pointer;
            inset: 0;
            background: #9ca3af;
            border-radius: 30px;
            transition: 0.25s;
        }

        .slider::before {
            content: '';
            position: absolute;
            width: 22px;
            height: 22px;
            left: 3px;
            top: 3px;

            background: #ffffff;
            border-radius: 50%;
            transition: 0.25s;

            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.18);
        }

        .switch input:checked + .slider {
            background: var(--success);
        }

        .switch input:checked + .slider::before {
            transform: translateX(22px);
        }

        .switch input:focus-visible + .slider {
            outline: 3px solid rgba(61, 139, 255, 0.35);
            outline-offset: 3px;
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 800px) {
            .main {
                padding: 25px 22px 35px;
            }

            .current-grid {
                grid-template-columns: 1fr;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }
        }

        @media (max-width: 600px) {
            .topbar {
                min-height: 70px;
                padding: 12px 18px;
            }

            .brand {
                gap: 9px;
            }

            .brand-name {
                font-size: 18px;
            }

            .close-dashboard-btn {
                width: 33px;
                height: 33px;
            }

            .profile {
                gap: 8px;
            }

            .profile-details {
                display: none;
            }

            .profile-avatar {
                width: 36px;
                height: 36px;
            }

            .main {
                padding: 25px 16px 35px;
            }

            .page-header {
                align-items: stretch;
            }

            .page-title h1 {
                font-size: 22px;
            }

            .card {
                padding: 18px;
            }

            .enrollment-header {
                flex-direction: column;
                align-items: flex-start;
            }

            .toggle-row {
                align-items: flex-start;
                padding: 14px;
            }

            .form-actions {
                justify-content: stretch;
            }

            .save-btn {
                width: 100%;
            }
        }

        @media (max-width: 380px) {
            .topbar {
                padding: 12px;
            }

            .brand-name {
                font-size: 16px;
            }

            .close-dashboard-btn {
                width: 31px;
                height: 31px;
            }

            .main {
                padding: 20px 12px 30px;
            }

            .card {
                padding: 15px;
            }

            .current-card {
                padding: 16px;
            }
        }

        /* =====================================================
           DASHBOARD-STYLE SIDEBAR
        ===================================================== */

        .sidebar {
            width: 250px;
            background: var(--card);
            border-right: 1px solid var(--border);
            padding: 25px 18px;
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            z-index: 1100;
            overflow-y: auto;
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            box-shadow: var(--shadow);
        }

        .logo-section {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 5px 10px 25px;
            border-bottom: 1px solid var(--border);
            margin-bottom: 25px;
        }

        .logo-text {
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -.03em;
            color: #a06bff;
        }

        body.dark-mode .logo-text {
            color: #ffffff;
        }

        .admin-label {
            font-size: 13px;
            font-weight: 700;
            color: var(--text);
            padding: 0 10px 4px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .admin-role-label {
            font-size: 11px;
            color: var(--muted);
            padding: 0 10px 18px;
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
            padding: 12px 14px;
            border-radius: 10px;
            color: var(--muted);
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            transition: .2s ease;
        }

        .sidebar-link:hover {
            background: rgba(160, 107, 255, .10);
            color: #a06bff;
        }

        .sidebar-link.active {
            background: linear-gradient(105deg, rgba(255, 110, 180, .18), rgba(160, 107, 255, .28));
            color: var(--text);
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
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .main {
            margin-left: 250px;
            width: auto;
        }

        .topbar {
            display: none;
        }

        @media (max-width: 768px) {
            .sidebar {
                display: none;
            }

            .main {
                margin-left: 0;
                width: 100%;
            }

            .topbar {
                display: flex;
            }
        }

        /* =====================================================
           DASHBOARD-MATCHED COMPONENTS
        ===================================================== */

        .sidebar {
            background: var(--sidebar);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
        }

        .logo-section {
            border-bottom-color: var(--border);
        }

        .current-card,
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 20px;
            box-shadow: var(--shadow);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .page-title h1 {
            font-weight: 800;
            letter-spacing: -.04em;
        }

        .current-label {
            text-transform: uppercase;
            letter-spacing: .08em;
        }

        .current-value {
            font-weight: 800;
            letter-spacing: -.04em;
        }

        .info-box {
            border-color: rgba(160, 107, 255, .20);
            background: rgba(160, 107, 255, .06);
        }

        input:focus,
        select:focus {
            border-color: var(--violet);
            box-shadow: 0 0 0 3px rgba(160, 107, 255, .15);
        }

        .save-btn {
            background: var(--gradient);
            color: #160a24;
        }

        .save-btn:hover {
            box-shadow: 0 7px 18px var(--glow);
        }

        .enrollment-open {
            background: rgba(22, 163, 74, .12);
            border-color: rgba(22, 163, 74, .25);
            color: #22c55e;
        }

        .enrollment-locked {
            background: rgba(220, 38, 38, .12);
            border-color: rgba(220, 38, 38, .25);
            color: #f87171;
        }

        .switch input:checked + .slider {
            background: var(--gradient);
        }

        .switch input:focus-visible + .slider,
        .close-dashboard-btn:focus-visible {
            outline: 3px solid rgba(160, 107, 255, .35);
        }
    </style>

    <link rel="stylesheet" href="admin_dark_controls.css">
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body>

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
            <?= e($admin_name) ?>
        </div>

        <div class="admin-role-label">
            Administrator
        </div>

        <nav class="sidebar-menu">

            <!-- DASHBOARD -->

            <a
                href="admin_dashboard.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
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

                    <svg viewBox="0 0 24 24">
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

            <!-- MANAGE NOTES -->

            <a
                href="manage_notes.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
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

                    <svg viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="9"></circle>
                        <path d="M9.5 9a2.5 2.5 0 1 1 4.2 1.8c-.9.8-1.7 1.3-1.7 2.7"></path>
                        <path d="M12 17h.01"></path>
                    </svg>

                </span>

                <span>
                    Helpboard
                </span>

            </a>

            <!-- ANNOUNCEMENTS -->

            <a
                href="manage_announcements.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
                        <path d="M4 11h4l9-5v12l-9-5H4z"></path>
                        <path d="M8 13v5"></path>
                        <path d="M20 9v6"></path>
                    </svg>

                </span>

                <span>
                    Announcements
                </span>

            </a>

            <!-- STORAGE / ACADEMIC SETTINGS -->

            <a
                href="manage_storage.php"
                class="sidebar-link active"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
                        <ellipse cx="12" cy="5" rx="8" ry="3"></ellipse>
                        <path d="M4 5v7c0 1.7 3.6 3 8 3s8-1.3 8-3V5"></path>
                        <path d="M4 12v7c0 1.7 3.6 3 8 3s8-1.3 8-3v-7"></path>
                    </svg>

                </span>

                <span>
                    Academic Settings
                </span>

            </a>

            <!-- LOGOUT -->

            <a
                href="../auth/logout.php"
                class="sidebar-link"
                id="logoutLink"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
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
         TOPBAR
         X BUTTON BESIDE NOTESPHERE
         CLICKING X GOES DIRECTLY TO ADMIN DASHBOARD
    ====================================================== -->

    <header class="topbar">

        <div class="brand">

            <a
                href="admin_dashboard.php"
                class="close-dashboard-btn"
                title="Back to Admin Dashboard"
                aria-label="Back to Admin Dashboard"
            >
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M18 6L6 18"></path>
                    <path d="M6 6l12 12"></path>
                </svg>
            </a>

        </div>

    </header>


    <main class="main">

        <div class="page-container">

            <!-- =================================================
                 PAGE HEADER
            ================================================== -->

            <section class="page-header">

                <div class="page-title">

                    <h1>Academic Settings</h1>

                    <p>
                        Manage the active school year, semester,
                        and student enrollment access.
                    </p>

                </div>

            </section>


            <!-- =================================================
                 CURRENT ACADEMIC SETTINGS
            ================================================== -->

            <section class="current-grid">

                <div class="current-card">

                    <div class="current-label">
                        Active School Year
                    </div>

                    <div class="current-value">
                        <?= e($currentAcademicYear) ?>
                    </div>

                </div>

                <div class="current-card">

                    <div class="current-label">
                        Active Semester
                    </div>

                    <div class="current-value">
                        <?= e($currentSemester) ?>
                    </div>

                </div>

            </section>


            <!-- =================================================
                 CARD 1 - ACADEMIC SETTINGS
            ================================================== -->

            <section class="card">

                <div class="card-header">

                    <div class="card-title">

                        <h2>Academic Settings</h2>

                        <p>
                            Change the active school year and semester
                            used by NoteSphere.
                        </p>

                    </div>

                </div>

                <div class="info-box">
                    These settings determine the current academic
                    period displayed to students and used for
                    enrollment updates and academic records.
                </div>

                <form
                    method="POST"
                    action="manage_storage.php"
                    id="academicSettingsForm"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrf_token) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="update_academic_settings"
                    >

                    <div class="form-grid">

                        <div class="form-group">

                            <label for="current_academic_year">
                                School Year
                            </label>

                            <input
                                type="text"
                                id="current_academic_year"
                                name="current_academic_year"
                                value="<?= e($currentAcademicYear) ?>"
                                placeholder="Example: 2026-2027"
                                maxlength="9"
                                pattern="\d{4}-\d{4}"
                                title="Enter the school year in YYYY-YYYY format, such as 2026-2027."
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label for="current_semester">
                                Semester
                            </label>

                            <select
                                id="current_semester"
                                name="current_semester"
                                required
                            >

                                <option
                                    value="1st Semester"
                                    <?= $currentSemester === '1st Semester'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    1st Semester
                                </option>

                                <option
                                    value="2nd Semester"
                                    <?= $currentSemester === '2nd Semester'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    2nd Semester
                                </option>

                                <option
                                    value="Summer"
                                    <?= $currentSemester === 'Summer'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Summer
                                </option>

                            </select>

                        </div>

                    </div>

                    <div class="form-actions">

                        <button
                            type="submit"
                            class="save-btn"
                        >
                            Save Academic Settings
                        </button>

                    </div>

                </form>

            </section>


            <!-- =================================================
                 CARD 2 - ENROLLMENT UPDATE CONTROL
            ================================================== -->

            <section class="card enrollment-card">

                <div class="enrollment-header">

                    <div class="card-title">

                        <h2>Enrollment Update Control</h2>

                        <p>
                            Control whether students can update
                            their enrollment information.
                        </p>

                    </div>

                    <?php if ($allowStudentUpdate): ?>

                        <span class="enrollment-status enrollment-open">
                            ● Open
                        </span>

                    <?php else: ?>

                        <span class="enrollment-status enrollment-locked">
                            ● Locked
                        </span>

                    <?php endif; ?>

                </div>

                <div class="info-box">
                    When this setting is <strong>Open</strong>,
                    students can submit enrollment update requests.
                    When it is <strong>Locked</strong>, students
                    cannot submit new requests through the enrollment
                    update feature.
                </div>

                <form
                    method="POST"
                    action="manage_storage.php"
                    id="enrollmentAccessForm"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrf_token) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="update_enrollment_access"
                    >

                    <div class="toggle-row">

                        <div class="toggle-text">

                            <div class="toggle-title">
                                Allow Student Enrollment Update
                            </div>

                            <div class="toggle-description">
                                Turn this on to allow enrollment update
                                requests. Turn it off to lock this feature.
                            </div>

                        </div>

                        <label class="switch">

                            <input
                                type="checkbox"
                                name="allow_student_update"
                                id="allow_student_update"
                                value="1"
                                <?= $allowStudentUpdate ? 'checked' : '' ?>
                            >

                            <span class="slider"></span>

                        </label>

                    </div>

                    <div class="form-actions">

                        <button
                            type="submit"
                            class="save-btn"
                        >
                            Save Enrollment Setting
                        </button>

                    </div>

                </form>

            </section>

        </div>

    </main>


    <script>
        // =====================================================
        // APPLY SAVED NOTESPHERE ADMIN THEME
        // =====================================================

        function applySystemTheme() {
            const savedTheme =
                localStorage.getItem('notesphere_admin_theme');

            document.body.classList.toggle(
                'dark-mode',
                savedTheme === 'dark'
            );
        }

        applySystemTheme();


        // =====================================================
        // ACADEMIC SETTINGS CONFIRMATION
        // =====================================================

        const academicForm =
            document.getElementById('academicSettingsForm');

        if (academicForm) {

            academicForm.addEventListener('submit', function(event) {

                event.preventDefault();

                const yearInput =
                    document.getElementById('current_academic_year');

                const semesterInput =
                    document.getElementById('current_semester');

                const yearValue = yearInput
                    ? yearInput.value.trim()
                    : '';

                const semesterValue = semesterInput
                    ? semesterInput.value
                    : '';

                Swal.fire({
                    icon: 'question',

                    title: 'Save academic settings?',

                    text:
                        'School Year: ' + yearValue +
                        ' | Semester: ' + semesterValue +
                        '. Students will be notified when the academic period changes.',

                    showCancelButton: true,

                    confirmButtonText: 'Yes, save settings',

                    cancelButtonText: 'Cancel',

                    reverseButtons: true,

                    confirmButtonColor: '#a06bff',

                    cancelButtonColor: '#6b7280'

                }).then(function(result) {

                    if (result.isConfirmed) {
                        HTMLFormElement.prototype.submit.call(
                            academicForm
                        );
                    }

                });

            });

        }


        // =====================================================
        // ENROLLMENT SETTING CONFIRMATION
        // =====================================================

        const enrollmentForm =
            document.getElementById('enrollmentAccessForm');

        const enrollmentToggle =
            document.getElementById('allow_student_update');

        const originalEnrollmentAccess =
            <?= $allowStudentUpdate ? 'true' : 'false' ?>;

        if (enrollmentForm && enrollmentToggle) {

            enrollmentForm.addEventListener('submit', function(event) {

                event.preventDefault();

                const isOpening = enrollmentToggle.checked;

                Swal.fire({
                    icon: isOpening ? 'question' : 'warning',

                    title: isOpening
                        ? 'Open Enrollment Update?'
                        : 'Lock Enrollment Update?',

                    text: isOpening
                        ? 'Students will be allowed to submit enrollment update requests.'
                        : 'Students will no longer be allowed to submit enrollment update requests.',

                    showCancelButton: true,

                    confirmButtonText: isOpening
                        ? 'Yes, Open It'
                        : 'Yes, Lock It',

                    cancelButtonText: 'Cancel',

                    reverseButtons: true,

                    confirmButtonColor: isOpening
                        ? '#16a34a'
                        : '#dc2626',

                    cancelButtonColor: '#6b7280'

                }).then(function(result) {

                    if (result.isConfirmed) {
                        enrollmentForm.submit();
                    } else {
                        enrollmentToggle.checked =
                            originalEnrollmentAccess;
                    }

                });

            });

        }


        // =====================================================
        // SUCCESS MESSAGE
        // =====================================================

        <?php if (!empty($settingsSuccess)): ?>

        Swal.fire({
            icon: 'success',
            title: 'Settings Updated',
            text: <?= json_encode($settingsSuccess) ?>,
            confirmButtonText: 'Okay',
            confirmButtonColor: '#a06bff'
        });

        <?php endif; ?>


        // =====================================================
        // ERROR MESSAGE
        // =====================================================

        <?php if (!empty($settingsError)): ?>

        Swal.fire({
            icon: 'error',
            title: 'Update Failed',
            text: <?= json_encode($settingsError) ?>,
            confirmButtonText: 'Okay',
            confirmButtonColor: '#dc2626'
        });

        <?php endif; ?>
    </script>

    <!-- =====================================================
         SIDEBAR ACTIVE LINK
    ====================================================== -->

    <script>
        (function () {
            var path = window.location.pathname.split('/').pop() || 'manage_storage.php';

            document.querySelectorAll('.sidebar-link').forEach(function (link) {
                var href = (link.getAttribute('href') || '')
                    .split('/')
                    .pop()
                    .split('?')[0];

                link.classList.toggle('active', Boolean(href) && href === path);
            });
        })();
    </script>

<?php include __DIR__ . '/admin_guide.php'; ?>
<?php include __DIR__ . '/admin_notification_bell.php'; ?>
</body>

</html>
