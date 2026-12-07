
<?php

// =========================================================
// NoteSphere - Professor Announcements Management
// =========================================================

session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */
$pdo = $conn;

date_default_timezone_set('Asia/Manila');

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
// HELPER
// =========================================================

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// =========================================================
// SAFE ATTACHMENT PATH RESOLVER
// =========================================================

function ns_admin_resolve_upload_file($storedPath)
{
    if (!is_string($storedPath) || trim($storedPath) === '') {
        return null;
    }

    $path = trim(str_replace('\\', '/', $storedPath));

    if (preg_match('~^(https?://|www\.)~i', $path)) {
        return null;
    }

    if (preg_match('~^[A-Za-z]:/~', $path) || strpos($path, '/') === 0) {
        return null;
    }

    $projectRoot = realpath(dirname(__DIR__));
    $uploadsRoot = realpath(dirname(__DIR__) . '/uploads');

    if ($projectRoot === false || $uploadsRoot === false) {
        return null;
    }

    while (strpos($path, '../') === 0) {
        $path = substr($path, 3);
    }

    while (strpos($path, './') === 0) {
        $path = substr($path, 2);
    }

    $candidate = $projectRoot . '/' . ltrim($path, '/');
    $realFile = realpath($candidate);

    if ($realFile === false || !is_file($realFile)) {
        return null;
    }

    $allowedPrefix = rtrim($uploadsRoot, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR;

    if (stripos($realFile, $allowedPrefix) !== 0) {
        return null;
    }

    return $realFile;
}

// =========================================================
// CHECK IF ANOTHER DATABASE RECORD USES THE FILE
// =========================================================

function ns_admin_upload_is_referenced(PDO $pdo, $realFile)
{
    $tables = [
        'announcements' => [
            'attachment',
            'attachment_path',
            'file_path',
            'filepath',
            'file_name',
            'filename'
        ],
        'notes' => [
            'file_path',
            'filepath',
            'file_name',
            'filename',
            'attachment',
            'attachment_path'
        ],
        'announcement_submissions' => [
            'file_path',
            'filepath',
            'file_name',
            'filename',
            'attachment',
            'attachment_path'
        ]
    ];

    foreach ($tables as $table => $possibleColumns) {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `" . $table . "`");
            $existingColumns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            continue;
        }

        foreach ($possibleColumns as $column) {
            if (!in_array($column, $existingColumns, true)) {
                continue;
            }

            try {
                $stmt = $pdo->query("
                    SELECT `" . $column . "`
                    FROM `" . $table . "`
                    WHERE `" . $column . "` IS NOT NULL
                      AND `" . $column . "` <> ''
                ");

                while (($storedPath = $stmt->fetchColumn()) !== false) {
                    $referencedFile = ns_admin_resolve_upload_file($storedPath);

                    if (
                        $referencedFile !== null &&
                        strcasecmp($referencedFile, $realFile) === 0
                    ) {
                        return true;
                    }
                }
            } catch (PDOException $e) {
                continue;
            }
        }
    }

    return false;
}

// =========================================================
// DELETE ATTACHMENT IF NO DATABASE RECORD USES IT
// =========================================================

function ns_admin_delete_upload_if_unused(PDO $pdo, $storedPath)
{
    $realFile = ns_admin_resolve_upload_file($storedPath);

    if ($realFile === null) {
        return;
    }

    if (ns_admin_upload_is_referenced($pdo, $realFile)) {
        return;
    }

    if (is_file($realFile) && !@unlink($realFile)) {
        error_log(
            'NoteSphere: Unable to delete announcement attachment: ' . $realFile
        );
    }
}

// =========================================================
// CSRF TOKEN
// =========================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['csrf_token'];

// =========================================================
// ADMIN INFORMATION
// =========================================================

$admin_name = 'Administrator';

try {
    $stmt = $pdo->prepare("
        SELECT full_name
        FROM users
        WHERE user_id = ?
          AND role = 'admin'
        LIMIT 1
    ");

    $stmt->execute([(int) $_SESSION['user_id']]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($admin && !empty($admin['full_name'])) {
        $admin_name = trim($admin['full_name']);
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
// MESSAGES
// =========================================================

$message = '';
$error = '';
$flash = $_SESSION['manage_announcements_flash'] ?? null;
unset($_SESSION['manage_announcements_flash']);

if (is_array($flash) && !empty($flash['message'])) {
    if (($flash['type'] ?? '') === 'success') {
        $message = (string) $flash['message'];
    } else {
        $error = (string) $flash['message'];
    }
}

// =========================================================
// HANDLE POST ACTIONS
// =========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submitted_token) ||
        $submitted_token === '' ||
        !hash_equals($csrf_token, $submitted_token)
    ) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        // DELETE ONE ANNOUNCEMENT

        if ($action === 'delete') {
            $announcement_id = isset($_POST['announcement_id'])
                ? (int) $_POST['announcement_id']
                : 0;

            if ($announcement_id <= 0) {
                $error = 'Invalid announcement ID.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT attachment
                        FROM announcements
                        WHERE id = ?
                        LIMIT 1
                    ");

                    $stmt->execute([$announcement_id]);
                    $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$announcement) {
                        $error = 'The announcement was not found.';
                    } else {
                        $storedAttachment = $announcement['attachment'] ?? '';

                        $deleteStmt = $pdo->prepare("
                            DELETE FROM announcements
                            WHERE id = ?
                        ");

                        $deleteStmt->execute([$announcement_id]);

                        if ($deleteStmt->rowCount() > 0) {
                            if (
                                is_string($storedAttachment) &&
                                trim($storedAttachment) !== ''
                            ) {
                                ns_admin_delete_upload_if_unused(
                                    $pdo,
                                    $storedAttachment
                                );
                            }

                            $message = 'Professor announcement successfully deleted.';
                        } else {
                            $error = 'The announcement could not be deleted.';
                        }
                    }
                } catch (PDOException $e) {
                    error_log(
                        'NoteSphere announcement delete error: ' . $e->getMessage()
                    );

                    $error = 'Error deleting the announcement.';
                }
            }

        // DELETE ALL ANNOUNCEMENTS

        } elseif ($action === 'delete_all') {
            try {
                $stmt = $pdo->query("
                    SELECT attachment
                    FROM announcements
                    WHERE attachment IS NOT NULL
                      AND attachment <> ''
                ");

                $attachmentPaths = $stmt->fetchAll(PDO::FETCH_COLUMN);

                $deleteStmt = $pdo->prepare("DELETE FROM announcements");
                $deleteStmt->execute();

                $deleted_count = $deleteStmt->rowCount();

                foreach (array_unique($attachmentPaths) as $path) {
                    ns_admin_delete_upload_if_unused($pdo, $path);
                }

                if ($deleted_count > 0) {
                    $message = $deleted_count . ' announcement' .
                        ($deleted_count > 1 ? 's' : '') .
                        ' successfully deleted.';
                } else {
                    $message = 'There are no professor announcements to delete.';
                }
            } catch (PDOException $e) {
                error_log(
                    'NoteSphere delete-all announcements error: ' . $e->getMessage()
                );

                $error = 'Error deleting professor announcements.';
            }
        } else {
            $error = 'Invalid action.';
        }
    }
}

// After a delete action, go back to the announcements page (keeping any
// active summary filter) so the SweetAlert appears on a normal page instead
// of a raw POST response.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($message !== '' || $error !== '')
) {
    $_SESSION['manage_announcements_flash'] = [
        'type' => $message !== '' ? 'success' : 'error',
        'message' => $message !== '' ? $message : $error
    ];

    $keep = [];

    foreach (['period', 'sy', 'sem', 'month', 'week'] as $queryKey) {
        $queryValue = trim((string) ($_GET[$queryKey] ?? ''));

        if ($queryValue !== '') {
            $keep[$queryKey] = $queryValue;
        }
    }

    $redirectUrl = 'manage_announcements.php';

    if ($keep) {
        $redirectUrl .= '?' . http_build_query($keep);
    }

    header('Location: ' . $redirectUrl);
    exit();
}

// =========================================================
// FETCH ALL PROFESSOR ANNOUNCEMENTS
// =========================================================

$announcements = [];

try {
    $stmt = $pdo->query("
        SELECT
            a.*,
            u.full_name AS professor_name,
            u.email AS professor_email,
            u.role AS professor_role
        FROM announcements a
        LEFT JOIN users u
            ON a.professor_id = u.user_id
        ORDER BY a.created_at DESC
    ");

    $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('NoteSphere announcement listing error: ' . $e->getMessage());

    $announcements = [];

    if (empty($error)) {
        $error = 'Unable to load professor announcements.';
    }
}

$all_announcements = $announcements;
$professor_count = count($all_announcements);

// =========================================================
// ANNOUNCEMENT SUMMARY (SEMESTER / MONTH / WEEK)
// =========================================================

$period = strtolower(trim((string) ($_GET['period'] ?? 'all')));

if (!in_array($period, ['all', 'semester', 'month', 'week'], true)) {
    $period = 'all';
}

$filterSy = trim((string) ($_GET['sy'] ?? ''));
$filterSem = trim((string) ($_GET['sem'] ?? ''));
$filterMonth = trim((string) ($_GET['month'] ?? ''));
$filterWeek = trim((string) ($_GET['week'] ?? ''));

$summarySemesters = [];
$summaryMonths = [];
$summaryWeeks = [];
$professorSet = [];

foreach ($all_announcements as $row) {
    $timestamp = !empty($row['created_at'])
        ? strtotime((string) $row['created_at'])
        : false;

    if ($timestamp === false) {
        $timestamp = time();
    }

    $sy = trim((string) ($row['academic_year'] ?? ''));
    $sem = trim((string) ($row['semester'] ?? ''));

    if ($sy === '') {
        $sy = 'Unassigned school year';
    }

    if ($sem === '') {
        $sem = 'Unassigned semester';
    }

    $professor = trim((string) ($row['professor_name'] ?? ''));

    if ($professor === '') {
        $professor = 'Unknown professor';
    }

    $professorKey = strtolower($professor);
    $professorSet[$professorKey] = $professor;

    $semesterKey = $sy . '||' . $sem;

    if (!isset($summarySemesters[$semesterKey])) {
        $summarySemesters[$semesterKey] = [
            'label' => $sy . ' · ' . $sem,
            'sy' => $sy,
            'sem' => $sem,
            'count' => 0,
            'professors' => [],
            'latest' => 0
        ];
    }

    $summarySemesters[$semesterKey]['count']++;
    $summarySemesters[$semesterKey]['professors'][$professorKey] = true;
    $summarySemesters[$semesterKey]['latest'] = max(
        $summarySemesters[$semesterKey]['latest'],
        $timestamp
    );

    $monthKey = date('Y-m', $timestamp);

    if (!isset($summaryMonths[$monthKey])) {
        $summaryMonths[$monthKey] = [
            'label' => date('F Y', $timestamp),
            'count' => 0,
            'professors' => []
        ];
    }

    $summaryMonths[$monthKey]['count']++;
    $summaryMonths[$monthKey]['professors'][$professorKey] = true;

    $weekKey = date('o-\WW', $timestamp);

    if (!isset($summaryWeeks[$weekKey])) {
        $weekStart = strtotime($weekKey . '-1');
        $weekEnd = strtotime($weekKey . '-7');

        $summaryWeeks[$weekKey] = [
            'label' => 'Week ' . date('W', $timestamp) . ' · '
                . date('M d', $weekStart) . ' – '
                . date('M d, Y', $weekEnd),
            'count' => 0,
            'professors' => []
        ];
    }

    $summaryWeeks[$weekKey]['count']++;
    $summaryWeeks[$weekKey]['professors'][$professorKey] = true;
}

krsort($summarySemesters);
krsort($summaryMonths);
krsort($summaryWeeks);

// Filter the visible list without changing the summary totals.
$filteredAnnouncements = [];

foreach ($all_announcements as $row) {
    $timestamp = !empty($row['created_at'])
        ? strtotime((string) $row['created_at'])
        : false;

    if ($timestamp === false) {
        $timestamp = time();
    }

    if ($period === 'semester') {
        $rowSy = trim((string) ($row['academic_year'] ?? ''));
        $rowSem = trim((string) ($row['semester'] ?? ''));

        $syMatches = $filterSy === 'Unassigned school year'
            ? $rowSy === ''
            : $rowSy === $filterSy;
        $semMatches = $filterSem === 'Unassigned semester'
            ? $rowSem === ''
            : $rowSem === $filterSem;

        if ($filterSy !== '' && !$syMatches) {
            continue;
        }

        if ($filterSem !== '' && !$semMatches) {
            continue;
        }
    } elseif ($period === 'month') {
        $wantedMonth = $filterMonth !== '' ? $filterMonth : date('Y-m');

        if (date('Y-m', $timestamp) !== $wantedMonth) {
            continue;
        }
    } elseif ($period === 'week') {
        $wantedWeek = $filterWeek !== '' ? $filterWeek : date('o-\WW');

        if (date('o-\WW', $timestamp) !== $wantedWeek) {
            continue;
        }
    }

    $filteredAnnouncements[] = $row;
}

$announcements = $filteredAnnouncements;
$filtered_count = count($announcements);
$active_filter_label = '';

if ($period === 'semester') {
    $parts = [];

    if ($filterSy !== '') {
        $parts[] = 'SY ' . $filterSy;
    }

    if ($filterSem !== '') {
        $parts[] = $filterSem;
    }

    $active_filter_label = $parts ? implode(' · ', $parts) : 'All semesters';
} elseif ($period === 'month') {
    $monthLabelKey = $filterMonth !== '' ? $filterMonth : date('Y-m');
    $monthLabelDate = strtotime($monthLabelKey . '-01');
    $active_filter_label = $monthLabelDate !== false
        ? date('F Y', $monthLabelDate)
        : $monthLabelKey;
} elseif ($period === 'week') {
    $weekLabelKey = $filterWeek !== '' ? $filterWeek : date('o-\WW');
    $weekStart = strtotime($weekLabelKey . '-1');
    $weekEnd = strtotime($weekLabelKey . '-7');

    if ($weekStart !== false && $weekEnd !== false) {
        $active_filter_label = 'Week ' . date('W', $weekStart) . ' · '
            . date('M d', $weekStart) . ' – ' . date('M d, Y', $weekEnd);
    } else {
        $active_filter_label = $weekLabelKey;
    }
}

$syOptions = [];
$semOptions = [];

foreach ($summarySemesters as $semesterGroup) {
    $syOptions[$semesterGroup['sy']] = true;
    $semOptions[$semesterGroup['sem']] = true;
}

ksort($syOptions);
ksort($semOptions);

$latestAnnouncementTs = 0;

foreach ($all_announcements as $row) {
    $timestamp = !empty($row['created_at'])
        ? strtotime((string) $row['created_at'])
        : false;

    if ($timestamp !== false) {
        $latestAnnouncementTs = max($latestAnnouncementTs, $timestamp);
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>NoteSphere - Professor Announcements</title>

    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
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

            --danger: #dc2626;
            --success: #16a34a;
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
           TOPBAR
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
            background: #dc2626;
            border-color: #dc2626;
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

        /* PAGE */

        .page {
            width: 100%;
            max-width: 1400px;
            margin: 0 auto;
            padding: 34px 38px 50px;
        }

        /* HIDE OLD BACK BUTTON */

        .back-btn {
            display: none;
        }

        /* PAGE HEADER */

        .page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
        }

        .page-title {
            color: var(--text);
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -0.5px;
        }

        .page-description {
            color: var(--muted);
            font-size: 12px;
            margin-top: 5px;
            line-height: 1.6;
        }

        /* COUNT CARD */

        .count-card {
            min-width: 160px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 15px;
            padding: 13px 16px;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .count-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: rgba(61, 139, 255, 0.10);
            color: var(--primary-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
        }

        .count-label {
            color: var(--muted);
            font-size: 9px;
            font-weight: 700;
        }

        .count-number {
            color: var(--text);
            font-size: 18px;
            font-weight: 800;
            margin-top: 2px;
        }

        /* MAIN CARD */

        .announcement-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 18px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .card-header {
            padding: 19px 22px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
        }

        .card-title {
            color: var(--text);
            font-size: 14px;
            font-weight: 800;
        }

        .card-subtitle {
            color: var(--muted);
            font-size: 10px;
            margin-top: 4px;
        }

        /* DELETE ALL */

        .delete-all-form {
            margin: 0;
        }

        .delete-all-btn {
            border: 1px solid rgba(220, 38, 38, 0.25);
            background: rgba(220, 38, 38, 0.06);
            color: var(--danger);
            border-radius: 9px;
            padding: 9px 13px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            font-size: 10px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .delete-all-btn:hover {
            background: var(--danger);
            border-color: var(--danger);
            color: #ffffff;
        }

        .delete-all-btn:disabled {
            opacity: 0.45;
            cursor: not-allowed;
            color: var(--muted);
            background: rgba(107, 114, 128, 0.06);
            border-color: var(--border);
        }

        /* TABLE */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1100px;
        }

        th {
            padding: 13px 20px;
            background: rgba(107, 114, 128, 0.04);
            color: var(--muted);
            border-bottom: 1px solid var(--border);
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            text-align: left;
            white-space: nowrap;
        }

        td {
            padding: 17px 20px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
            color: var(--text);
            font-size: 11px;
        }

        tbody tr {
            transition: background 0.2s ease;
        }

        tbody tr:hover {
            background: rgba(61, 139, 255, 0.025);
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        /* PROFESSOR */

        .professor {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 190px;
        }

        .professor-avatar {
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: rgba(61, 139, 255, 0.10);
            color: var(--primary-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .professor-name {
            color: var(--text);
            font-size: 11px;
            font-weight: 800;
        }

        .professor-label {
            display: inline-block;
            margin-top: 4px;
            padding: 3px 7px;
            border-radius: 5px;
            background: rgba(61, 139, 255, 0.10);
            border: 1px solid rgba(61, 139, 255, 0.18);
            color: var(--primary-light);
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
        }

        /* ANNOUNCEMENT */

        .announcement-title {
            color: var(--text);
            font-size: 11px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .announcement-content {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.7;
            max-width: 500px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        /* DETAILS */

        .details {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            margin-top: 8px;
        }

        .detail-badge {
            display: inline-flex;
            align-items: center;
            padding: 4px 7px;
            border-radius: 6px;
            background: rgba(61, 139, 255, 0.07);
            border: 1px solid rgba(61, 139, 255, 0.12);
            color: var(--primary-light);
            font-size: 8px;
            font-weight: 700;
        }

        /* DATE */

        .date {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.6;
            white-space: nowrap;
        }

        /* STATUS */

        .status {
            display: inline-flex;
            align-items: center;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
            margin-top: 8px;
        }

        .status-active {
            background: rgba(22, 163, 74, 0.10);
            color: #16a34a;
        }

        .status-inactive {
            background: rgba(220, 38, 38, 0.10);
            color: #dc2626;
        }

        /* DELETE BUTTON */

        .delete-btn {
            border: 1px solid rgba(220, 38, 38, 0.25);
            background: rgba(220, 38, 38, 0.05);
            color: var(--danger);
            border-radius: 7px;
            padding: 7px 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            font-size: 9px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .delete-btn:hover {
            background: var(--danger);
            color: #ffffff;
            border-color: var(--danger);
        }

        .delete-icon {
            width: 13px;
            height: 13px;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
            fill: none;
        }

        /* EMPTY STATE */

        .empty {
            text-align: center;
            padding: 70px 25px;
        }

        .empty-icon {
            width: 62px;
            height: 62px;
            margin: 0 auto 13px;
            border-radius: 17px;
            background: rgba(61, 139, 255, 0.08);
            color: var(--primary-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 25px;
        }

        .empty-title {
            color: var(--text);
            font-size: 15px;
            font-weight: 800;
        }

        .empty-text {
            color: var(--muted);
            font-size: 11px;
            margin-top: 5px;
        }

        /* RESPONSIVE */

        @media (max-width: 700px) {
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

            .page {
                padding: 25px 16px 35px;
            }

            .page-header {
                align-items: stretch;
                flex-direction: column;
            }

            .page-title {
                font-size: 22px;
            }

            .count-card {
                width: 100%;
            }

            .card-header {
                align-items: stretch;
                flex-direction: column;
            }

            .delete-all-btn {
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

            .profile-avatar {
                width: 35px;
                height: 35px;
            }

            .page {
                padding-right: 12px;
                padding-left: 12px;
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

        .page {
            margin-left: 250px;
            margin-right: auto;
            max-width: 1400px;
        }

        .topbar {
            display: none;
        }

        /* Keep the table inside the card instead of sliding sideways */
        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 0;
            table-layout: fixed;
        }

        th,
        td {
            white-space: normal;
            word-break: break-word;
            overflow-wrap: anywhere;
        }

        th:nth-child(1),
        td:nth-child(1) {
            width: 19%;
        }

        th:nth-child(2),
        td:nth-child(2) {
            width: 33%;
        }

        th:nth-child(3),
        td:nth-child(3) {
            width: 23%;
        }

        th:nth-child(4),
        td:nth-child(4) {
            width: 13%;
        }

        th:nth-child(5),
        td:nth-child(5) {
            width: 12%;
        }

        @media (min-width: 1650px) {
            .page {
                margin-left: calc(250px + (100vw - 250px - 1400px) / 2);
            }
        }

        @media (max-width: 768px) {
            .sidebar {
                display: none;
            }

            .page {
                margin: 0 auto;
                max-width: 1400px;
            }

            .topbar {
                display: flex;
            }

            th {
                padding: 10px 8px;
                font-size: 8px;
            }

            td {
                padding: 12px 8px;
                font-size: 10px;
            }

            .professor {
                min-width: 0;
            }

            .announcement-content {
                max-width: none;
            }

            .date {
                white-space: normal;
            }
        }

        /* Stack table rows as cards on phones — no sideways sliding */
        @media (max-width: 700px) {
            .table-wrapper {
                overflow-x: visible;
            }

            table {
                display: block;
                width: 100%;
                min-width: 0;
                table-layout: auto;
            }

            thead {
                display: none;
            }

            tbody {
                display: block;
            }

            tbody tr {
                display: block;
                margin: 0 0 14px;
                border: 1px solid var(--border);
                border-radius: 14px;
                background: var(--card);
                overflow: hidden;
            }

            tbody tr:last-child {
                margin-bottom: 0;
            }

            td {
                display: block;
                width: auto !important;
                min-height: 40px;
                padding: 12px 14px 12px 120px;
                position: relative;
                border-bottom: 1px solid var(--border);
                font-size: 11px;
            }

            td:last-child {
                border-bottom: 0;
            }

            td::before {
                position: absolute;
                top: 12px;
                left: 14px;
                width: 92px;
                color: var(--muted);
                font-size: 9px;
                font-weight: 800;
                letter-spacing: .04em;
                text-transform: uppercase;
            }

            td:nth-child(1)::before { content: 'Professor'; }
            td:nth-child(2)::before { content: 'Announcement'; }
            td:nth-child(3)::before { content: 'Class Details'; }
            td:nth-child(4)::before { content: 'Date Posted'; }
            td:nth-child(5)::before { content: 'Action'; }

            td[colspan] {
                padding: 0;
            }

            td[colspan]::before {
                display: none;
            }

            td[colspan] .empty {
                padding: 40px 20px;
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

        .count-card,
        .announcement-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 20px;
            box-shadow: var(--shadow);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .count-icon {
            border-radius: 13px;
            background: linear-gradient(
                140deg,
                rgba(255, 110, 180, .16),
                rgba(76, 201, 255, .12)
            );
            color: var(--pink);
        }

        .page-title {
            font-weight: 800;
            letter-spacing: -.04em;
        }

        th {
            background: rgba(160, 107, 255, .04);
        }

        tbody tr:hover {
            background: rgba(160, 107, 255, .06);
        }

        .detail-badge {
            background: rgba(160, 107, 255, .10);
            border-color: rgba(160, 107, 255, .18);
            color: var(--violet);
        }

        .status-active {
            background: rgba(22, 163, 74, .12);
            color: #22c55e;
        }

        .status-inactive {
            background: rgba(220, 38, 38, .12);
            color: #f87171;
        }

        .empty-icon {
            border-radius: 13px;
            background: linear-gradient(
                140deg,
                rgba(255, 110, 180, .16),
                rgba(76, 201, 255, .12)
            );
            color: var(--pink);
            box-shadow: 0 10px 28px var(--glow);
        }

        /* =================================================
           ANNOUNCEMENT SUMMARY
        ================================================= */

        .summary-card {
            overflow: hidden;
        }

        .summary-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
        }

        .summary-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            padding: 0 26px 20px;
        }

        .summary-stat {
            padding: 14px 16px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: linear-gradient(
                150deg,
                rgba(255, 255, 255, .7),
                rgba(160, 107, 255, .06)
            );
        }

        .summary-stat span {
            display: block;
            color: var(--muted);
            font-size: .64rem;
            font-weight: 800;
            letter-spacing: .09em;
            text-transform: uppercase;
        }

        .summary-stat strong {
            display: block;
            margin-top: 6px;
            color: var(--text);
            font-size: 1.3rem;
            font-weight: 800;
            letter-spacing: -.03em;
        }

        .summary-filter {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            padding: 0 26px 18px;
        }

        .summary-filter select {
            min-height: 38px;
            padding: 8px 11px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: var(--card);
            color: var(--text);
            font: inherit;
            font-size: .74rem;
            font-weight: 600;
        }

        .summary-filter button {
            min-height: 38px;
            padding: 8px 13px;
            border: 0;
            border-radius: 9px;
            background: var(--gradient);
            color: #fff;
            font: inherit;
            font-size: .72rem;
            font-weight: 800;
            cursor: pointer;
        }

        .summary-clear {
            display: inline-flex;
            align-items: center;
            min-height: 38px;
            padding: 8px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            color: var(--muted);
            font-size: .72rem;
            font-weight: 700;
            text-decoration: none;
        }

        .summary-clear:hover {
            color: var(--text);
            border-color: rgba(160, 107, 255, .4);
        }

        .summary-active {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin: 0 26px 18px;
            padding: 11px 14px;
            border: 1px solid rgba(160, 107, 255, .3);
            border-radius: 11px;
            background: rgba(160, 107, 255, .08);
            color: var(--muted);
            font-size: .72rem;
            font-weight: 600;
        }

        .summary-active strong {
            color: var(--violet);
        }

        .summary-groups {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            padding: 0 26px 26px;
        }

        .summary-group {
            border: 1px solid var(--border);
            border-radius: 14px;
            background: rgba(255, 255, 255, .38);
            overflow: hidden;
        }

        .summary-group h4 {
            margin: 0;
            padding: 13px 15px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            font-size: .7rem;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .summary-list {
            max-height: 266px;
            overflow-y: auto;
        }

        .summary-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 15px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            text-decoration: none;
            transition: background .18s ease;
        }

        .summary-item:last-child {
            border-bottom: 0;
        }

        .summary-item:hover {
            background: rgba(160, 107, 255, .09);
        }

        .summary-item-label {
            display: block;
            font-size: .72rem;
            font-weight: 700;
            line-height: 1.35;
        }

        .summary-item-meta {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: .62rem;
            font-weight: 600;
        }

        .summary-count {
            flex-shrink: 0;
            min-width: 30px;
            padding: 4px 8px;
            border-radius: 999px;
            background: rgba(160, 107, 255, .13);
            color: var(--violet);
            text-align: center;
            font-size: .68rem;
            font-weight: 800;
        }

        .summary-empty {
            padding: 22px 15px;
            color: var(--muted);
            font-size: .7rem;
            text-align: center;
        }

        @media (max-width: 1050px) {
            .summary-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .summary-groups {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 620px) {
            .summary-stats {
                grid-template-columns: 1fr;
                padding-left: 18px;
                padding-right: 18px;
            }

            .summary-filter,
            .summary-groups {
                padding-left: 18px;
                padding-right: 18px;
            }

            .summary-active {
                margin-left: 18px;
                margin-right: 18px;
            }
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
            <?php echo e($admin_name); ?>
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
                class="sidebar-link active"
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

            <!-- STORAGE -->

            <a
                href="manage_storage.php"
                class="sidebar-link"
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
         DIRECT LINK TO ADMIN DASHBOARD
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

    <main class="page">

        <!-- PAGE HEADER -->

        <section class="page-header">

            <div>
                <h1 class="page-title">Professor Announcements</h1>

                <p class="page-description">
                    View and manage all announcements shared by professors with their students.
                </p>
            </div>

            <div class="count-card">

                <div class="count-icon">▣</div>

                <div>
                    <div class="count-label">PROFESSOR POSTS</div>

                    <div class="count-number">
                        <?php echo number_format($professor_count); ?>
                    </div>
                </div>

            </div>

        </section>

        <!-- ANNOUNCEMENT SUMMARY -->

        <section class="announcement-card summary-card">

            <div class="card-header summary-head">
                <div>
                    <div class="card-title">Announcement Summary</div>

                    <div class="card-subtitle">
                        A professional overview of past announcements by school year,
                        semester, month, and week.
                    </div>
                </div>
            </div>

            <div class="summary-stats">

                <div class="summary-stat">
                    <span>Total posts</span>
                    <strong><?php echo number_format($professor_count); ?></strong>
                </div>

                <div class="summary-stat">
                    <span>Professors</span>
                    <strong><?php echo number_format(count($professorSet)); ?></strong>
                </div>

                <div class="summary-stat">
                    <span>Showing</span>
                    <strong><?php echo number_format($filtered_count); ?></strong>
                </div>

                <div class="summary-stat">
                    <span>Latest post</span>
                    <strong>
                        <?php echo $latestAnnouncementTs > 0
                            ? e(date('M d, Y', $latestAnnouncementTs))
                            : '—'; ?>
                    </strong>
                </div>

            </div>

            <form
                class="summary-filter"
                method="get"
                action="manage_announcements.php"
            >
                <select name="sy" aria-label="School year">
                    <option value="">All school years</option>
                    <?php foreach (array_keys($syOptions) as $syOption): ?>
                        <option value="<?php echo e($syOption); ?>" <?php echo $filterSy === $syOption ? 'selected' : ''; ?>>
                            <?php echo e($syOption); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="sem" aria-label="Semester">
                    <option value="">All semesters</option>
                    <?php foreach (array_keys($semOptions) as $semOption): ?>
                        <option value="<?php echo e($semOption); ?>" <?php echo $filterSem === $semOption ? 'selected' : ''; ?>>
                            <?php echo e($semOption); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" name="period" value="semester">
                    Filter semester
                </button>

                <select name="month" aria-label="Month">
                    <option value="">All months</option>
                    <?php foreach ($summaryMonths as $monthKey => $monthGroup): ?>
                        <option value="<?php echo e($monthKey); ?>" <?php echo $filterMonth === $monthKey ? 'selected' : ''; ?>>
                            <?php echo e($monthGroup['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" name="period" value="month">
                    Filter month
                </button>

                <select name="week" aria-label="Week">
                    <option value="">This week</option>
                    <?php foreach ($summaryWeeks as $weekKey => $weekGroup): ?>
                        <option value="<?php echo e($weekKey); ?>" <?php echo $filterWeek === $weekKey ? 'selected' : ''; ?>>
                            <?php echo e($weekGroup['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" name="period" value="week">
                    Filter week
                </button>

                <a class="summary-clear" href="manage_announcements.php">
                    View all
                </a>
            </form>

            <?php if ($period !== 'all'): ?>
                <div class="summary-active">
                    <span>Showing announcements for</span>
                    <strong><?php echo e($active_filter_label); ?></strong>
                    <a class="summary-clear" href="manage_announcements.php">Clear filter</a>
                </div>
            <?php endif; ?>

            <div class="summary-groups">

                <div class="summary-group">
                    <h4>By Semester</h4>

                    <div class="summary-list">
                        <?php if (empty($summarySemesters)): ?>
                            <div class="summary-empty">No semester data yet.</div>
                        <?php else: ?>
                            <?php foreach ($summarySemesters as $semesterGroup): ?>
                                <a
                                    class="summary-item"
                                    href="manage_announcements.php?period=semester&amp;sy=<?php echo rawurlencode($semesterGroup['sy']); ?>&amp;sem=<?php echo rawurlencode($semesterGroup['sem']); ?>"
                                >
                                    <span>
                                        <span class="summary-item-label">
                                            <?php echo e($semesterGroup['label']); ?>
                                        </span>
                                        <span class="summary-item-meta">
                                            <?php echo number_format(count($semesterGroup['professors'])); ?>
                                            professor<?php echo count($semesterGroup['professors']) === 1 ? '' : 's'; ?>
                                            <?php if ($semesterGroup['latest'] > 0): ?>
                                                · latest <?php echo e(date('M d, Y', $semesterGroup['latest'])); ?>
                                            <?php endif; ?>
                                        </span>
                                    </span>
                                    <span class="summary-count"><?php echo number_format($semesterGroup['count']); ?></span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="summary-group">
                    <h4>By Month</h4>

                    <div class="summary-list">
                        <?php if (empty($summaryMonths)): ?>
                            <div class="summary-empty">No monthly data yet.</div>
                        <?php else: ?>
                            <?php foreach ($summaryMonths as $monthKey => $monthGroup): ?>
                                <a
                                    class="summary-item"
                                    href="manage_announcements.php?period=month&amp;month=<?php echo rawurlencode($monthKey); ?>"
                                >
                                    <span>
                                        <span class="summary-item-label">
                                            <?php echo e($monthGroup['label']); ?>
                                        </span>
                                        <span class="summary-item-meta">
                                            <?php echo number_format(count($monthGroup['professors'])); ?>
                                            professor<?php echo count($monthGroup['professors']) === 1 ? '' : 's'; ?>
                                        </span>
                                    </span>
                                    <span class="summary-count"><?php echo number_format($monthGroup['count']); ?></span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="summary-group">
                    <h4>By Week</h4>

                    <div class="summary-list">
                        <?php if (empty($summaryWeeks)): ?>
                            <div class="summary-empty">No weekly data yet.</div>
                        <?php else: ?>
                            <?php foreach ($summaryWeeks as $weekKey => $weekGroup): ?>
                                <a
                                    class="summary-item"
                                    href="manage_announcements.php?period=week&amp;week=<?php echo rawurlencode($weekKey); ?>"
                                >
                                    <span>
                                        <span class="summary-item-label">
                                            <?php echo e($weekGroup['label']); ?>
                                        </span>
                                        <span class="summary-item-meta">
                                            <?php echo number_format(count($weekGroup['professors'])); ?>
                                            professor<?php echo count($weekGroup['professors']) === 1 ? '' : 's'; ?>
                                        </span>
                                    </span>
                                    <span class="summary-count"><?php echo number_format($weekGroup['count']); ?></span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

        </section>

        <!-- ANNOUNCEMENT CARD -->

        <section class="announcement-card">

            <div class="card-header">

                <div>
                    <div class="card-title">All Professor Announcements</div>

                    <div class="card-subtitle">
                        <?php if ($period !== 'all'): ?>
                            Showing <?php echo number_format($filtered_count); ?>
                            of <?php echo number_format($professor_count); ?>
                            announcements for <?php echo e($active_filter_label); ?>.
                        <?php else: ?>
                            These are the announcements currently posted by professors.
                        <?php endif; ?>
                    </div>
                </div>

                <form
                    method="POST"
                    class="delete-all-form"
                    id="deleteAllForm"
                >
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo e($csrf_token); ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="delete_all"
                    >

                    <button
                        type="submit"
                        class="delete-all-btn"
                        id="deleteAllBtn"
                        <?php echo $professor_count <= 0 ? 'disabled' : ''; ?>
                    >
                        <svg class="delete-icon" viewBox="0 0 24 24" aria-hidden="true">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                        </svg>

                        Delete All
                    </button>
                </form>

            </div>

            <div class="table-wrapper">

                <table>
                    <thead>
                        <tr>
                            <th>Professor</th>
                            <th>Announcement</th>
                            <th>Class Details</th>
                            <th>Date Posted</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!empty($announcements)): ?>

                        <?php foreach ($announcements as $row): ?>

                            <?php
                            $professor_name = trim(
                                (string) ($row['professor_name'] ?? 'Unknown Professor')
                            );

                            if ($professor_name === '') {
                                $professor_name = 'Unknown Professor';
                            }

                            $professor_initial = strtoupper(
                                substr($professor_name, 0, 1)
                            );

                            if ($professor_initial === '') {
                                $professor_initial = 'P';
                            }

                            $title = $row['title'] ?? 'Untitled Announcement';
                            $content = $row['message'] ?? '';
                            $subject = $row['subject'] ?? '';
                            $year_level = $row['year_level'] ?? '';
                            $section = $row['section'] ?? '';
                            $category = $row['category'] ?? '';
                            $semester = $row['semester'] ?? '';
                            $academic_year = $row['academic_year'] ?? '';
                            $status = $row['status'] ?? 'active';

                            $created_timestamp = !empty($row['created_at'])
                                ? strtotime($row['created_at'])
                                : false;
                            ?>

                            <tr>

                                <!-- PROFESSOR -->

                                <td>
                                    <div class="professor">

                                        <div class="professor-avatar">
                                            <?php echo e($professor_initial); ?>
                                        </div>

                                        <div>
                                            <div class="professor-name">
                                                <?php echo e($professor_name); ?>
                                            </div>

                                            <span class="professor-label">
                                                Professor
                                            </span>
                                        </div>

                                    </div>
                                </td>

                                <!-- ANNOUNCEMENT -->

                                <td>
                                    <div class="announcement-title">
                                        <?php echo e($title); ?>
                                    </div>

                                    <div class="announcement-content"><?php
                                        echo trim((string) $content) !== ''
                                            ? e($content)
                                            : 'No announcement message provided.';
                                    ?></div>
                                </td>

                                <!-- CLASS DETAILS -->

                                <td>

                                    <div class="details">

                                        <?php if ($subject !== ''): ?>
                                            <span class="detail-badge">
                                                Subject: <?php echo e($subject); ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($year_level !== ''): ?>
                                            <span class="detail-badge">
                                                <?php echo e($year_level); ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($section !== ''): ?>
                                            <span class="detail-badge">
                                                Section <?php echo e($section); ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($category !== ''): ?>
                                            <span class="detail-badge">
                                                <?php echo e($category); ?>
                                            </span>
                                        <?php endif; ?>

                                    </div>

                                    <?php if ($semester !== '' || $academic_year !== ''): ?>

                                        <div class="details">

                                            <?php if ($semester !== ''): ?>
                                                <span class="detail-badge">
                                                    <?php echo e($semester); ?>
                                                </span>
                                            <?php endif; ?>

                                            <?php if ($academic_year !== ''): ?>
                                                <span class="detail-badge">
                                                    AY <?php echo e($academic_year); ?>
                                                </span>
                                            <?php endif; ?>

                                        </div>

                                    <?php endif; ?>

                                    <span class="status <?php
                                        echo strtolower((string) $status) === 'active'
                                            ? 'status-active'
                                            : 'status-inactive';
                                    ?>">
                                        <?php echo e($status); ?>
                                    </span>

                                </td>

                                <!-- DATE POSTED -->

                                <td>
                                    <div class="date">

                                        <?php if ($created_timestamp !== false): ?>

                                            <?php echo e(date('M d, Y', $created_timestamp)); ?>

                                            <br>

                                            <?php echo e(date('h:i A', $created_timestamp)); ?>

                                        <?php else: ?>

                                            —

                                        <?php endif; ?>

                                    </div>
                                </td>

                                <!-- ACTION -->

                                <td>

                                    <form method="POST" class="delete-form">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?php echo e($csrf_token); ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete"
                                        >

                                        <input
                                            type="hidden"
                                            name="announcement_id"
                                            value="<?php echo (int) $row['id']; ?>"
                                        >

                                        <button type="submit" class="delete-btn">

                                            <svg
                                                class="delete-icon"
                                                viewBox="0 0 24 24"
                                                aria-hidden="true"
                                            >
                                                <polyline points="3 6 5 6 21 6"></polyline>
                                                <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                            </svg>

                                            Delete

                                        </button>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="5">

                                <div class="empty">

                                    <div class="empty-icon">✓</div>

                                    <div class="empty-title">
                                        No Professor Announcements
                                    </div>

                                    <div class="empty-text">
                                        <?php if ($period !== 'all'): ?>
                                            No announcements match <?php echo e($active_filter_label); ?>.
                                            Use “View all” in the summary above to see every post.
                                        <?php else: ?>
                                            There are currently no professor announcements in the system.
                                        <?php endif; ?>
                                    </div>

                                </div>

                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>

            </div>

        </section>

    </main>

    <script>
        // =====================================================
        // APPLY SAVED SYSTEM THEME
        // =====================================================

        function applySystemTheme() {
            const savedTheme = localStorage.getItem('notesphere_admin_theme');

            document.body.classList.toggle(
                'dark-mode',
                savedTheme === 'dark'
            );
        }

        applySystemTheme();

        // =====================================================
        // DELETE ONE ANNOUNCEMENT
        // =====================================================

        document.querySelectorAll('.delete-form').forEach(function(form) {
            form.addEventListener('submit', function(event) {
                event.preventDefault();

                Swal.fire({
                    title: 'Delete this announcement?',
                    text: 'This professor announcement will be permanently removed from the system.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, delete it',
                    cancelButtonText: 'Cancel',
                    reverseButtons: true,
                    confirmButtonColor: '#dc2626',
                    cancelButtonColor: '#6b7280'
                }).then(function(result) {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            });
        });

        // =====================================================
        // DELETE ALL ANNOUNCEMENTS
        // =====================================================

        const deleteAllForm = document.getElementById('deleteAllForm');

        if (deleteAllForm) {
            deleteAllForm.addEventListener('submit', function(event) {
                event.preventDefault();

                const count = <?php echo (int) $professor_count; ?>;

                if (count <= 0) {
                    Swal.fire({
                        icon: 'info',
                        title: 'Nothing to Delete',
                        text: 'There are currently no professor announcements.',
                        confirmButtonColor: '#a06bff'
                    });

                    return;
                }

                Swal.fire({
                    title: 'Delete all professor announcements?',
                    html: 'You are about to delete <strong>' +
                        count +
                        '</strong> professor announcement' +
                        (count > 1 ? 's' : '') +
                        '.<br><br><strong>This action cannot be undone.</strong>',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, delete all',
                    cancelButtonText: 'Cancel',
                    reverseButtons: true,
                    confirmButtonColor: '#dc2626',
                    cancelButtonColor: '#6b7280'
                }).then(function(result) {
                    if (result.isConfirmed) {
                        deleteAllForm.submit();
                    }
                });
            });
        }

        // =====================================================
        // SUCCESS MESSAGE
        // =====================================================

        <?php if (!empty($message)): ?>

        Swal.fire({
            icon: 'success',
            title: 'Success!',
            text: <?php echo json_encode($message); ?>,
            confirmButtonColor: '#a06bff'
        });

        <?php endif; ?>

        // =====================================================
        // ERROR MESSAGE
        // =====================================================

        <?php if (!empty($error)): ?>

        Swal.fire({
            icon: 'error',
            title: 'Something went wrong',
            text: <?php echo json_encode($error); ?>,
            confirmButtonColor: '#dc2626'
        });

        <?php endif; ?>
    </script>

    <!-- =====================================================
         SIDEBAR ACTIVE LINK
    ====================================================== -->

    <script>
        (function () {
            var path = window.location.pathname.split('/').pop() || 'manage_announcements.php';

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
