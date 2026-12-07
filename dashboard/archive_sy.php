
<?php

// archive_sy.php

if (session_status() === PHP_SESSION_NONE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $pdo */

date_default_timezone_set('Asia/Manila');

// ===============================
// SECURITY CHECK
// ===============================
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: ../auth/login.php");
    exit();
}

$student_id = $_SESSION['user_id'];

/**
 * Redirect back to the archive while keeping the chosen
 * School Year / Semester / Professor filter.
 */
function as_redirect_with_filters(string $status): void
{
    $params = ['status' => $status];

    foreach (['ay', 'sem', 'prof_id'] as $key) {
        if (isset($_POST[$key]) && trim((string)$_POST[$key]) !== '') {
            $params[$key] = trim((string)$_POST[$key]);
        }
    }

    header('Location: archive_sy.php?' . http_build_query($params));
    exit();
}

// ======================================================
// HANDLE PERMANENT DELETE
// ======================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    $action = $_POST['action'];
    $ann_id = isset($_POST['ann_id']) ? (int)$_POST['ann_id'] : 0;

    if ($action === 'delete') {

        if ($ann_id <= 0) {
            as_redirect_with_filters('invalid');
            exit();
        }

        try {

            $pdo->beginTransaction();

            // Remove read records first
            $stmt_reads = $pdo->prepare("
                DELETE FROM announcement_reads
                WHERE announcement_id = ?
            ");

            $stmt_reads->execute([$ann_id]);

            // Delete announcement
            $stmt_delete = $pdo->prepare("
                DELETE FROM announcements
                WHERE id = ?
            ");

            $stmt_delete->execute([$ann_id]);

            if ($stmt_delete->rowCount() > 0) {

                $pdo->commit();

                as_redirect_with_filters('deleted');
                exit();

            } else {

                $pdo->rollBack();

                as_redirect_with_filters('not_found');
                exit();
            }

        } catch (PDOException $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            as_redirect_with_filters('error');
            exit();
        }
    }
}

// ======================================================
// GET CURRENT SEMESTER AND ACADEMIC YEAR
// ======================================================
$current_semester = '';
$current_academic_year = '';

try {

    $stmt_settings = $pdo->query("
        SELECT current_semester, current_academic_year
        FROM system_settings
        LIMIT 1
    ");

    $settings = $stmt_settings->fetch();

    if ($settings) {

        $current_semester =
            $settings['current_semester'] ?? '';

        $current_academic_year =
            $settings['current_academic_year'] ?? '';
    }

} catch (PDOException $e) {

    $current_semester = '';
    $current_academic_year = '';
}

// ======================================================
// FETCH OLD / ARCHIVED ANNOUNCEMENTS
// ======================================================
$archived_posts = [];

try {

    /*
     * Archive shows announcements that are:
     *
     * - active
     * - NOT from the current semester
     * - NOT from the current academic year
     */

    if (
        $current_semester !== '' &&
        $current_academic_year !== ''
    ) {

        $stmt_arch = $pdo->prepare("
            SELECT a.*
            FROM announcements a
            WHERE a.status = 'active'
              AND NOT (
                    a.semester = ?
                    AND a.academic_year = ?
              )
            ORDER BY
                a.academic_year DESC,
                a.semester DESC,
                a.created_at DESC
        ");

        $stmt_arch->execute([
            $current_semester,
            $current_academic_year
        ]);

    } else {

        // Fallback if system settings are empty
        $stmt_arch = $pdo->query("
            SELECT a.*
            FROM announcements a
            WHERE a.status = 'active'
            ORDER BY a.created_at DESC
        ");
    }

    $archived_posts = $stmt_arch->fetchAll();

} catch (PDOException $e) {

    $archived_posts = [];
}

// ======================================================
// HELPER FUNCTIONS
// ======================================================

// Cache professor names once so the card grid does not run
// one query per professor.
$prof_names = [];
try {
    $stmt_names = $pdo->query("SELECT user_id, full_name FROM users WHERE role = 'professor'");
    foreach ($stmt_names->fetchAll() as $name_row) {
        $prof_names[(int)$name_row['user_id']] = (string)($name_row['full_name'] ?? '');
    }
} catch (PDOException $e) {
    $prof_names = [];
}

function getProfessorLabel(int $professor_id)
{
    global $pdo, $prof_names;

    if (!$professor_id) {
        return 'Professor';
    }

    if (isset($prof_names[$professor_id]) && $prof_names[$professor_id] !== '') {
        return $prof_names[$professor_id];
    }

    try {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$professor_id]);
        $row = $stmt->fetch();

        if ($row && !empty($row['full_name'])) {
            return $row['full_name'];
        }
    } catch (PDOException $e) {
    }

    return 'Professor #' . $professor_id;
}

function getInitial(int $professor_id)
{
    $label = preg_replace('/^prof\.?\s*/i', '', getProfessorLabel($professor_id));
    $label = trim((string)$label);

    return $label !== '' ? strtoupper(substr($label, 0, 1)) : 'P';
}

function as_semester_sort_key(string $semester): int
{
    $semester = strtolower($semester);

    if (strpos($semester, '1st') !== false || strpos($semester, 'first') !== false) return 1;
    if (strpos($semester, '2nd') !== false || strpos($semester, 'second') !== false) return 2;
    if (strpos($semester, 'summer') !== false || strpos($semester, 'mid') !== false) return 3;

    return 4;
}

function as_build_query(array $params): string
{
    $parts = [];

    foreach ($params as $key => $value) {
        if ($value === '' || $value === null || $value === 0) continue;
        $parts[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
    }

    return $parts ? '?' . implode('&', $parts) : '';
}

// ======================================================
// SCHOOL YEAR / SEMESTER SWITCHER
// ======================================================

$ay_options = [];
$sem_options = [];

foreach ($archived_posts as $post) {
    $ay = trim((string)($post['academic_year'] ?? ''));
    $sem = trim((string)($post['semester'] ?? ''));

    if ($ay !== '') $ay_options[$ay] = true;
    if ($sem !== '') $sem_options[$sem] = true;
}

$ay_options = array_keys($ay_options);
rsort($ay_options, SORT_NATURAL);

$sem_options = array_keys($sem_options);
usort($sem_options, static function ($a, $b) {
    $order = as_semester_sort_key($a) <=> as_semester_sort_key($b);
    return $order !== 0 ? $order : strcasecmp($a, $b);
});

$filter_ay = isset($_GET['ay']) ? trim((string)$_GET['ay']) : '';
$filter_sem = isset($_GET['sem']) ? trim((string)$_GET['sem']) : '';
$selected_prof = isset($_GET['prof_id']) ? (int)$_GET['prof_id'] : 0;

if ($filter_ay !== '' && !in_array($filter_ay, $ay_options, true)) $filter_ay = '';
if ($filter_sem !== '' && !in_array($filter_sem, $sem_options, true)) $filter_sem = '';

$has_filter = ($filter_ay !== '' || $filter_sem !== '');

// Keep only the archived posts that match the selected period.
$filtered_posts = [];

foreach ($archived_posts as $post) {
    if ($filter_ay !== '' && trim((string)($post['academic_year'] ?? '')) !== $filter_ay) continue;
    if ($filter_sem !== '' && trim((string)($post['semester'] ?? '')) !== $filter_sem) continue;

    $filtered_posts[] = $post;
}

// Group the filtered posts by professor for the dashboard-style cards.
$grouped = [];

foreach ($filtered_posts as $post) {
    $pid = (int)($post['professor_id'] ?? 0);

    if (!isset($grouped[$pid])) $grouped[$pid] = [];
    $grouped[$pid][] = $post;
}

$prof_cards = [];

foreach ($grouped as $pid => $posts) {
    $periods = [];

    foreach ($posts as $post) {
        $period = trim((string)($post['semester'] ?? 'N/A'))
            . ' | '
            . trim((string)($post['academic_year'] ?? 'N/A'));

        if (!in_array($period, $periods, true)) $periods[] = $period;
    }

    $prof_cards[] = [
        'id'      => (int)$pid,
        'label'   => getProfessorLabel((int)$pid),
        'initial' => getInitial((int)$pid),
        'count'   => count($posts),
        'periods' => $periods,
    ];
}

usort($prof_cards, static function ($a, $b) {
    return strcasecmp($a['label'], $b['label']);
});

if ($selected_prof > 0 && !isset($grouped[$selected_prof])) {
    $selected_prof = 0;
}

$base_params = [];
if ($filter_ay !== '') $base_params['ay'] = $filter_ay;
if ($filter_sem !== '') $base_params['sem'] = $filter_sem;

$all_prof_url = 'archive_sy.php' . as_build_query($base_params);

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

    <title>Archive SY | NoteSphere</title>

    <!-- FONT -->
    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <!-- SWEET ALERT 2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>

        /* ==================================================
           ROOT
        ================================================== */

        :root {
            --neon: #39FF14;
            --neon-glow: rgba(57, 255, 20, 0.12);

            --card-bg: #0c0c0c;
            --text: #f8fafc;
            --sub-text: #94a3b8;
            --border: #1f293d;

            --sidebar-width: 260px;
            --bg: #080808;
        }


        /* ==================================================
           LIGHT MODE
        ================================================== */

        body.light-mode {

            --card-bg: #ffffff;
            --text: #000000;
            --sub-text: #334155;
            --border: #e2e8f0;
            --bg: #ffffff;

            --neon: #087f3e;
            --neon-glow: rgba(8, 127, 62, 0.10);
        }


        /* ==================================================
           GLOBAL
        ================================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;

            font-family: 'Plus Jakarta Sans', sans-serif;

            word-break: break-word;
        }

        body {

            background: var(--bg);

            color: var(--text);

            display: flex;

            min-height: 100vh;

            overflow-x: hidden;

            transition: background 0.3s ease;
        }


        /* ==================================================
           SIDEBAR
        ================================================== */

        .sidebar {

            width: var(--sidebar-width);

            height: 100vh;

            background: var(--card-bg);

            border-right: 1px solid var(--border);

            padding: 30px 20px;

            position: fixed;

            top: 0;
            left: 0;

            display: flex;

            flex-direction: column;

            justify-content: space-between;

            z-index: 1002;

            transition: transform 0.3s ease;

            overflow-y: auto;
        }

        .sidebar-top {

            display: flex;

            flex-direction: column;
        }

        .sidebar-brand {

            display: flex;

            align-items: center;

            gap: 12px;

            margin-bottom: 28px;

            padding-left: 5px;
        }

        .sidebar-brand img {

            width: 35px;

            height: auto;

            object-fit: contain;
        }

        .sidebar-brand h2 {

            font-weight: 800;

            color: var(--neon);

            font-size: 1.4rem;
        }


        /* ==================================================
           MENU
        ================================================== */

        .menu {

            display: flex;

            flex-direction: column;

            gap: 5px;
        }

        .menu a {

            display: flex;

            align-items: center;

            gap: 14px;

            padding: 11px 15px;

            text-decoration: none;

            color: var(--sub-text);

            font-weight: 600;

            font-size: 0.90rem;

            border-radius: 11px;

            transition: all 0.3s ease;
        }

        .menu a svg {

            width: 20px;
            height: 20px;

            stroke: currentColor;

            stroke-width: 2;

            fill: none;

            flex-shrink: 0;
        }

        .menu a:hover,
        .menu a.active {

            background: var(--neon-glow);

            color: var(--neon);
        }

        .menu a.active {

            border: 1px solid rgba(57, 255, 20, 0.20);
        }


        /* ==================================================
           MORE MENU
        ================================================== */

        .more-toggle-btn {

            width: 100%;

            display: flex;

            align-items: center;

            justify-content: space-between;

            padding: 11px 15px;

            background: transparent;

            border: none;

            color: var(--sub-text);

            font-weight: 600;

            font-size: 0.90rem;

            border-radius: 11px;

            cursor: pointer;

            transition: all 0.3s ease;
        }

        .more-toggle-left {

            display: flex;

            align-items: center;

            gap: 14px;
        }

        .more-toggle-left svg,
        .more-chevron {

            width: 20px;
            height: 20px;

            stroke: currentColor;

            stroke-width: 2;

            fill: none;

            flex-shrink: 0;
        }

        .more-chevron {

            transition: transform 0.3s ease;
        }

        .more-toggle-btn:hover {

            background: var(--neon-glow);

            color: var(--neon);
        }

        .submenu-container {

            display: flex;

            flex-direction: column;

            gap: 3px;

            padding-left: 15px;

            margin-top: 3px;
        }

        .submenu-container a {

            padding: 9px 13px;

            font-size: 0.86rem;
        }


        /* ==================================================
           SIDEBAR FOOTER
        ================================================== */

        .sidebar-footer {

            display: flex;

            flex-direction: column;

            gap: 9px;

            margin-top: 20px;
        }

        .theme-toggle-btn {

            width: 100%;

            padding: 11px 15px;

            background: var(--card-bg);

            border: 1px solid var(--border);

            color: var(--text);

            border-radius: 11px;

            font-weight: 600;

            cursor: pointer;

            display: flex;

            align-items: center;

            gap: 12px;

            transition: 0.3s;

            font-size: 0.88rem;

            text-decoration: none;
        }

        .theme-toggle-btn:hover {

            border-color: var(--neon);

            color: var(--neon);
        }


        /* ==================================================
           MOBILE HEADER
        ================================================== */

        .mobile-header {

            display: none;

            align-items: center;

            justify-content: space-between;

            padding: 13px 18px;

            background: var(--card-bg);

            border-bottom: 1px solid var(--border);

            position: fixed;

            top: 0;
            left: 0;

            width: 100%;

            z-index: 1000;
        }

        .sidebar-toggle-btn {

            background: var(--card-bg);

            border: 1px solid var(--border);

            cursor: pointer;

            display: flex;

            align-items: center;

            justify-content: center;

            width: 40px;
            height: 40px;

            border-radius: 10px;

            color: var(--text);
        }

        .sidebar-toggle-btn svg {

            width: 20px;
            height: 20px;

            stroke: currentColor;

            stroke-width: 2;

            fill: none;
        }


        /* ==================================================
           SIDEBAR OVERLAY
        ================================================== */

        .sidebar-overlay {

            display: none;

            position: fixed;

            top: 0;
            left: 0;

            width: 100vw;
            height: 100vh;

            background: rgba(0, 0, 0, 0.60);

            z-index: 1001;

            backdrop-filter: blur(2px);
        }


        /* ==================================================
           MAIN
        ================================================== */

        main {

            flex: 1;

            padding: 35px 40px;

            max-width: 100vw;

            width: 100%;
        }


        /* ==================================================
           HEADER / X CLOSE BUTTON
        ================================================== */

        .header-nav {

            display: flex;

            align-items: center;

            justify-content: flex-end;

            margin-bottom: 17px;
        }

        .back-circle-btn {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            width: 42px;
            height: 42px;

            text-decoration: none;

            color: var(--text);

            background: var(--card-bg);

            border: 1px solid var(--border);

            border-radius: 10px;

            font-size: 29px;

            font-weight: 400;

            line-height: 1;

            transition: all 0.2s ease;
        }

        .back-circle-btn:hover {

            color: var(--neon);

            border-color: var(--neon);

            transform: scale(1.05);
        }

        .back-circle-btn:focus-visible {

            outline: 2px solid var(--neon);

            outline-offset: 3px;
        }


        /* ==================================================
           BANNER
        ================================================== */

        .class-banner {

            background: var(--card-bg);

            border: 1px solid var(--border);

            border-radius: 16px;

            padding: 19px 21px;

            color: var(--text);

            margin-bottom: 18px;

            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.15);
        }

        .class-banner h1 {

            font-size: 1.35rem;

            font-weight: 800;

            margin-bottom: 5px;

            color: var(--neon);
        }

        .class-banner p {

            font-size: 0.82rem;

            color: var(--sub-text);

            line-height: 1.5;
        }


        /* ==================================================
           FEED
        ================================================== */

        .feed-list {

            display: flex;

            flex-direction: column;

            gap: 12px;
        }

        .g-card {

            background: var(--card-bg);

            border: 1px solid var(--border);

            border-radius: 15px;

            padding: 15px 17px;

            transition: all 0.25s ease;

            box-shadow: 0 3px 15px rgba(0, 0, 0, 0.15);
        }

        .g-card:hover {

            border-color: var(--neon);

            box-shadow: 0 7px 22px var(--neon-glow);
        }


        /* ==================================================
           CARD HEADER
        ================================================== */

        .g-card-header {

            display: flex;

            align-items: flex-start;

            justify-content: space-between;

            margin-bottom: 9px;

            gap: 8px;
        }

        .g-avatar-title {

            display: flex;

            align-items: center;

            gap: 9px;
        }

        .g-icon-circle {

            width: 35px;
            height: 35px;

            border-radius: 50%;

            background: var(--neon-glow);

            color: var(--neon);

            display: flex;

            align-items: center;

            justify-content: center;

            font-weight: 800;

            font-size: 0.85rem;

            flex-shrink: 0;

            border: 1px solid rgba(57, 255, 20, 0.20);
        }

        .g-title-meta h3 {

            font-size: 0.87rem;

            font-weight: 700;

            color: var(--text);

            margin-bottom: 2px;
        }

        .g-title-meta span {

            font-size: 0.70rem;

            color: var(--sub-text);

            line-height: 1.4;
        }


        /* ==================================================
           ANNOUNCEMENT CONTENT
        ================================================== */

        .ann-content {

            font-size: 0.83rem;

            color: var(--text);

            line-height: 1.5;

            margin-bottom: 10px;

            white-space: pre-wrap;

            word-break: break-word;
        }


        /* ==================================================
           DETAILS
        ================================================== */

        .announcement-details {

            display: flex;

            flex-wrap: wrap;

            gap: 5px;

            margin-bottom: 11px;
        }

        .detail-tag {

            padding: 4px 8px;

            border: 1px solid var(--border);

            border-radius: 7px;

            font-size: 0.66rem;

            color: var(--sub-text);

            background: transparent;
        }


        /* ==================================================
           ACTIONS
        ================================================== */

        .archive-actions {

            display: flex;

            justify-content: flex-end;

            align-items: center;

            gap: 7px;

            border-top: 1px solid var(--border);

            padding-top: 10px;
        }

        .outline-btn {

            background: transparent;

            border: 1px solid var(--border);

            color: var(--text);

            padding: 6px 10px;

            border-radius: 8px;

            font-weight: 700;

            cursor: pointer;

            font-size: 0.70rem;

            transition: all 0.2s;

            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 5px;

            text-decoration: none;
        }

        .outline-btn:hover {

            background: var(--neon-glow);

            color: var(--neon);

            border-color: var(--neon);
        }

        .delete-btn {

            color: #ff4d4d;

            border-color: rgba(255, 77, 77, 0.35);
        }

        .delete-btn:hover {

            color: #ff4d4d;

            border-color: #ff4d4d;

            background: rgba(255, 77, 77, 0.08);
        }


        /* ==================================================
           EMPTY STATE
        ================================================== */

        .empty-state {

            text-align: center;

            padding: 40px 20px;

            background: var(--card-bg);

            border: 1px solid var(--border);

            border-radius: 16px;

            color: var(--sub-text);

            font-size: 0.85rem;

            line-height: 1.5;

            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.15);
        }

        .empty-state p {

            font-weight: 700;

            color: var(--text);

            margin-bottom: 4px;
        }


        /* ==================================================
           MOBILE
        ================================================== */

        @media (max-width: 768px) {

            .mobile-header {
                display: flex;
            }

            main {

                margin-left: 0;

                padding:
                    82px
                    14px
                    18px
                    14px;

                max-width: 100vw;
            }

            .sidebar {

                transform: translateX(-100%);
            }

            body.sidebar-open .sidebar {

                transform: translateX(0);
            }

            body.sidebar-open .sidebar-overlay {

                display: block;
            }

            .class-banner {

                padding: 16px;

                border-radius: 14px;

                margin-bottom: 14px;
            }

            .class-banner h1 {

                font-size: 1.08rem;
            }

            .class-banner p {

                font-size: 0.76rem;
            }

            .feed-list {

                gap: 10px;
            }

            .g-card {

                padding: 13px 14px;

                border-radius: 14px;
            }

            .g-card-header {

                flex-direction: column;

                margin-bottom: 8px;
            }

            .g-icon-circle {

                width: 33px;
                height: 33px;

                font-size: 0.80rem;
            }

            .g-title-meta h3 {

                font-size: 0.82rem;
            }

            .g-title-meta span {

                font-size: 0.65rem;
            }

            .ann-content {

                font-size: 0.78rem;

                line-height: 1.45;

                margin-bottom: 9px;
            }

            .detail-tag {

                font-size: 0.62rem;

                padding: 4px 7px;
            }

            .archive-actions {

                flex-direction: column;

                align-items: stretch !important;

                padding-top: 9px;
            }

            .archive-actions form {

                width: 100%;
            }

            .archive-actions button {

                width: 100%;

                justify-content: center;

                padding: 7px 9px;

                font-size: 0.69rem;
            }

            .empty-state {

                padding: 35px 15px;

                font-size: 0.78rem;
            }

            .header-nav {

                margin-bottom: 14px;
            }

            .back-circle-btn {

                width: 38px;
                height: 38px;

                font-size: 27px;
            }
        }


        /* ==================================================
           SMALL MOBILE
        ================================================== */

        @media (max-width: 420px) {

            main {

                padding-left: 11px;

                padding-right: 11px;
            }

            .mobile-header {

                padding-left: 13px;

                padding-right: 13px;
            }

            .mobile-header h2 {

                font-size: 1.05rem !important;
            }

            .class-banner h1 {

                font-size: 1rem;
            }

            .g-card {

                padding: 12px;
            }

            .g-avatar-title {

                gap: 8px;
            }
        }

            /* iOS: keep form fields at 16px so Safari does not zoom on focus. */
        @supports (-webkit-touch-callout: none) {
            input,
            select,
            textarea {
                font-size: 16px;
            }
        }
</style>

    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>

    <style>
        /* Same look as the student home dashboard */
        .as-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .as-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35}
        .as-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:asFloat 10s ease-in-out infinite}
        .as-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .as-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .as-ambient .b3{width:300px;height:300px;background:#8b5cf6;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes asFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}
        body > main{position:relative;z-index:1}
        .mobile-header,.sidebar{background:rgba(20,17,42,.86)!important;border-color:var(--line)!important;backdrop-filter:blur(16px)}
        [data-theme="light"] .mobile-header,[data-theme="light"] .sidebar{background:rgba(255,255,255,.92)!important}
        .sidebar-brand strong,.mobile-header .brand strong{background:var(--gradient)!important;-webkit-background-clip:text!important;background-clip:text!important;color:transparent!important}
        .menu a.active,.nav-item.active{background:rgba(160,107,255,.16)!important;border-color:var(--violet)!important;color:var(--text)!important}

        .class-banner{
            background:radial-gradient(circle at 12% 10%,rgba(255,110,180,.14),transparent 45%),radial-gradient(circle at 88% 90%,rgba(76,201,255,.14),transparent 45%),var(--card)!important;
            border:1px solid rgba(160,107,255,.32)!important;border-radius:24px!important;
            box-shadow:0 24px 60px rgba(4,2,16,.45)!important;backdrop-filter:blur(16px);
        }
        .class-banner::before{content:'ACADEMIC ARCHIVE';display:inline-block;margin-bottom:12px;padding:6px 12px;border:1px solid var(--line);border-radius:999px;background:rgba(255,255,255,.04);color:var(--muted-strong);font-size:.64rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase}
        .class-banner h1,.class-banner h2{font-size:clamp(1.8rem,3.6vw,2.6rem)!important;font-weight:800!important;letter-spacing:-.045em;line-height:1.1}
        .class-banner p{color:var(--muted)!important;line-height:1.7}

        .g-card{background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.1),transparent 58%),var(--card)!important;border:1px solid var(--line)!important;border-radius:18px!important;box-shadow:0 18px 44px rgba(4,2,16,.3);backdrop-filter:blur(14px)}
        .g-card-header{color:var(--text)!important;border-bottom-color:var(--line)!important;font-weight:800!important}
        .ann-content,.section-title{color:var(--muted)!important;line-height:1.65}
        .outline-btn{border:1px solid var(--line-strong)!important;background:rgba(255,255,255,.04)!important;color:var(--text)!important;border-radius:10px!important}
        .outline-btn:hover{border-color:var(--violet)!important;background:rgba(160,107,255,.12)!important}
        .delete-btn{color:var(--pink)!important;border-color:rgba(255,110,180,.35)!important}

        /* ==================================================
           SCHOOL YEAR / SEMESTER SWITCHER
        ================================================== */
        .as-filter{
            display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px;
            margin:0 0 20px;padding:16px 18px;
            border:1px solid var(--line)!important;border-radius:18px!important;
            background:radial-gradient(circle at 10% 0%,rgba(255,110,180,.10),transparent 50%),var(--card)!important;
            box-shadow:0 18px 44px rgba(4,2,16,.26);backdrop-filter:blur(14px);
        }
        .as-filter-field{display:flex;flex-direction:column;gap:7px;flex:1 1 190px;min-width:170px}
        .as-filter-field label{
            color:var(--muted-strong)!important;font-size:.64rem;font-weight:800;
            letter-spacing:.13em;text-transform:uppercase;
        }
        .as-filter select{
            width:100%;min-height:42px;padding:9px 12px;
            border:1px solid var(--line-strong)!important;border-radius:10px!important;
            background:rgba(255,255,255,.05)!important;color:var(--text)!important;
            font-family:inherit;font-size:.82rem;font-weight:600;cursor:pointer;
        }
        .as-filter select option{background:#15112c;color:#fff}
        .as-filter-btn{
            min-height:42px;padding:9px 18px;border:0;border-radius:10px!important;
            background:var(--gradient)!important;color:#160a24!important;
            font-family:inherit;font-size:.78rem;font-weight:800;cursor:pointer;
            box-shadow:0 10px 28px var(--glow);
        }
        .as-filter-btn:hover{filter:brightness(1.08)}
        .as-filter-reset{
            min-height:42px;display:inline-flex;align-items:center;
            padding:9px 14px;border-radius:10px;
            color:var(--muted)!important;font-size:.78rem;font-weight:700;text-decoration:none;
        }
        .as-filter-reset:hover{color:var(--pink)!important}

        /* ==================================================
           PROFESSOR CARDS (same feel as the student dashboard)
        ================================================== */
        .as-section-head{margin:0 0 16px}
        .as-section-head h2{
            color:var(--text)!important;font-size:clamp(1.3rem,2.8vw,1.7rem)!important;
            font-weight:800!important;letter-spacing:-.03em;
        }
        .as-section-head p{color:var(--muted)!important;font-size:.82rem;line-height:1.6;margin-top:4px}
        .as-back-link{
            display:inline-flex;align-items:center;gap:6px;margin-bottom:12px;
            color:var(--violet)!important;font-size:.78rem;font-weight:800;text-decoration:none;
        }
        .as-back-link:hover{text-decoration:underline}
        [data-theme="light"] .as-back-link{color:#6d28d9!important}

        .as-prof-grid{grid-template-columns:repeat(auto-fill,minmax(250px,1fr))!important;gap:16px!important}
        .as-prof-card{
            display:flex!important;flex-direction:column;justify-content:space-between;gap:18px;
            padding:22px!important;border-radius:18px!important;
            color:var(--text)!important;text-decoration:none;
            background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.12),transparent 58%),var(--card)!important;
        }
        .as-prof-card:hover{
            border-color:rgba(160,107,255,.5)!important;transform:translateY(-4px)!important;
            box-shadow:0 18px 44px rgba(160,107,255,.18)!important;
        }
        .as-prof-top{display:flex;align-items:center;gap:12px;min-width:0}
        .as-prof-card .g-icon-circle{
            background:rgba(160,107,255,.16)!important;color:#c4b5fd!important;
            border:1px solid rgba(160,107,255,.35)!important;
            width:42px!important;height:42px!important;font-size:1rem!important;
        }
        [data-theme="light"] .as-prof-card .g-icon-circle{color:#6d28d9!important}
        .as-prof-card h3{
            color:var(--text)!important;font-size:1rem!important;font-weight:800!important;
            letter-spacing:-.02em;margin:0!important;word-break:break-word;
        }
        .as-prof-card p{color:var(--muted)!important;font-size:.75rem;line-height:1.5;margin:4px 0 0!important}
        .as-card-arrow{color:var(--violet)!important;font-size:1.1rem;font-weight:800;line-height:1}
        [data-theme="light"] .as-card-arrow{color:#6d28d9!important}

        .as-detail-head{display:flex;align-items:center;gap:12px;margin-bottom:6px}
        .as-detail-head .g-icon-circle{
            background:rgba(160,107,255,.16)!important;color:#c4b5fd!important;
            border-color:rgba(160,107,255,.35)!important;
        }
        [data-theme="light"] .as-detail-head .g-icon-circle{color:#6d28d9!important}

        @media (max-width:768px){
            .as-filter{padding:14px;gap:10px;border-radius:16px!important}
            .as-filter-field{flex-basis:100%;min-width:0}
            .as-filter select{font-size:16px}
            .as-prof-grid{grid-template-columns:1fr!important}
        }
        @media (prefers-reduced-motion:reduce){.as-ambient .blob{animation:none}}
    </style>
</head>


<body>

<div class="as-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

<!-- =========================================
     MOBILE HEADER
========================================= -->

<header class="mobile-header">

    <div style="display:flex;align-items:center;gap:9px;">

        <img
            src="../assets/icon-512-maskable.png?v=8"
            alt="Logo"
            style="width:30px;height:auto;"
        >

        <h2 style="
            font-size:1.15rem;
            color:var(--neon);
        ">
            NoteSphere
        </h2>

    </div>



</header>




<!-- =========================================
     MAIN CONTENT
========================================= -->

<main>


    <!-- X / CLOSE BUTTON -->

    <div class="header-nav">

        <a
            href="system_settings.php"
            class="back-circle-btn"
            title="Back to System Settings"
            aria-label="Back to System Settings"
        >&times;</a>

    </div>


    <!-- BANNER -->

    <div class="class-banner">

        <h1>
            Archive Semester & Academic Year
        </h1>

        <p>
            Review past class announcements, previous semester posts,
            and manage your archived records.
        </p>

    </div>


    <!-- =========================================
         SCHOOL YEAR / SEMESTER SWITCHER
    ========================================= -->

    <?php if (!empty($ay_options) || !empty($sem_options)): ?>

        <form class="as-filter" method="get" action="archive_sy.php">

            <div class="as-filter-field">

                <label for="asAy">School Year</label>

                <select
                    id="asAy"
                    name="ay"
                    onchange="this.form.submit()"
                >
                    <option value="">All School Years</option>

                    <?php foreach ($ay_options as $ay): ?>

                        <option
                            value="<?= htmlspecialchars($ay) ?>"
                            <?= $filter_ay === $ay ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($ay) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="as-filter-field">

                <label for="asSem">Semester</label>

                <select
                    id="asSem"
                    name="sem"
                    onchange="this.form.submit()"
                >
                    <option value="">All Semesters</option>

                    <?php foreach ($sem_options as $sem): ?>

                        <option
                            value="<?= htmlspecialchars($sem) ?>"
                            <?= $filter_sem === $sem ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($sem) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <button type="submit" class="as-filter-btn">
                Apply Filter
            </button>

            <?php if ($has_filter): ?>

                <a href="archive_sy.php" class="as-filter-reset">
                    Clear filter
                </a>

            <?php endif; ?>

        </form>

    <?php endif; ?>


    <!-- =========================================
         NO ARCHIVE AT ALL
    ========================================= -->

    <?php if (empty($archived_posts)): ?>

        <div class="empty-state">

            <p>
                No archived posts found
            </p>

            There are no announcements from previous
            semesters or academic years.

        </div>


    <!-- =========================================
         NO RESULTS FOR THE SELECTED PERIOD
    ========================================= -->

    <?php elseif (empty($filtered_posts)): ?>

        <div class="empty-state">

            <p>
                No archived posts for this period
            </p>

            Try a different School Year or Semester.

            <div style="margin-top:12px;">
                <a href="archive_sy.php" class="outline-btn">
                    Show all archives
                </a>
            </div>

        </div>


    <!-- =========================================
         ONE PROFESSOR - ARCHIVED POST CARDS
    ========================================= -->

    <?php elseif ($selected_prof > 0): ?>

        <?php
            $selected_label = getProfessorLabel($selected_prof);
            $selected_initial = getInitial($selected_prof);
            $selected_posts = $grouped[$selected_prof];
        ?>

        <a href="<?= htmlspecialchars($all_prof_url) ?>" class="as-back-link back-btn">
            &larr; All professors
        </a>

        <div class="as-section-head">

            <div class="as-detail-head">

                <div class="g-icon-circle">
                    <?= htmlspecialchars($selected_initial) ?>
                </div>

                <h2>Prof. <?= htmlspecialchars($selected_label) ?></h2>

            </div>

            <p>
                <?= count($selected_posts) ?>
                archived announcement(s)
                <?php if ($has_filter): ?>
                    for
                    <?= htmlspecialchars(
                        ($filter_sem !== '' ? $filter_sem : 'All Semesters')
                        . ' | '
                        . ($filter_ay !== '' ? $filter_ay : 'All School Years')
                    ) ?>
                <?php endif; ?>
            </p>

        </div>

        <div class="feed-list">

            <?php foreach ($selected_posts as $post): ?>


                <!-- CARD -->

                <div class="g-card">


                    <!-- HEADER -->

                    <div class="g-card-header">

                        <div class="g-avatar-title">


                            <!-- AVATAR -->

                            <div class="g-icon-circle">

                                <?= htmlspecialchars($selected_initial) ?>

                            </div>


                            <!-- META -->

                            <div class="g-title-meta">

                                <h3>

                                    Prof.
                                    <?= htmlspecialchars($selected_label) ?>

                                    <?php if (!empty($post['subject'])): ?>

                                        (
                                        <?= htmlspecialchars(
                                            $post['subject']
                                        ) ?>
                                        )

                                    <?php endif; ?>

                                </h3>


                                <span>

                                    <?=
                                        date(
                                            'M d, Y - h:i A',
                                            strtotime(
                                                $post['created_at']
                                            )
                                        )
                                    ?>

                                    &nbsp;|&nbsp;

                                    Semester:

                                    <?= htmlspecialchars(
                                        $post['semester'] ?? 'N/A'
                                    ) ?>

                                    &nbsp;(

                                    <?= htmlspecialchars(
                                        $post['academic_year'] ?? 'N/A'
                                    ) ?>

                                    )

                                </span>

                            </div>

                        </div>

                    </div>


                    <!-- TITLE -->

                    <?php if (!empty($post['title'])): ?>

                        <div
                            style="
                                font-size:0.92rem;
                                font-weight:800;
                                color:var(--neon);
                                margin-bottom:6px;
                            "
                        >

                            <?= htmlspecialchars(
                                $post['title']
                            ) ?>

                        </div>

                    <?php endif; ?>


                    <!-- MESSAGE -->

                    <div class="ann-content">

                        <?= nl2br(
                            htmlspecialchars(
                                $post['message'] ?? ''
                            )
                        ) ?>

                    </div>


                    <!-- DETAILS -->

                    <div class="announcement-details">


                        <?php if (!empty($post['category'])): ?>

                            <span class="detail-tag">

                                Category:

                                <?= htmlspecialchars(
                                    $post['category']
                                ) ?>

                            </span>

                        <?php endif; ?>


                        <?php if (!empty($post['year_level'])): ?>

                            <span class="detail-tag">

                                Year:

                                <?= htmlspecialchars(
                                    $post['year_level']
                                ) ?>

                            </span>

                        <?php endif; ?>


                        <?php if (!empty($post['section'])): ?>

                            <span class="detail-tag">

                                Section:

                                <?= htmlspecialchars(
                                    $post['section']
                                ) ?>

                            </span>

                        <?php endif; ?>


                    </div>


                    <!-- ACTION -->

                    <div class="archive-actions">


                        <!-- DELETE -->

                        <form
                            method="POST"
                            class="delete-form"
                            style="margin:0;"
                        >

                            <input
                                type="hidden"
                                name="action"
                                value="delete"
                            >

                            <input
                                type="hidden"
                                name="ann_id"
                                value="<?= (int)$post['id'] ?>"
                            >

                            <input
                                type="hidden"
                                name="ay"
                                value="<?= htmlspecialchars($filter_ay) ?>"
                            >

                            <input
                                type="hidden"
                                name="sem"
                                value="<?= htmlspecialchars($filter_sem) ?>"
                            >

                            <input
                                type="hidden"
                                name="prof_id"
                                value="<?= (int)$selected_prof ?>"
                            >


                            <button
                                type="submit"
                                class="outline-btn delete-btn"
                            >

                                🗑 Delete Permanently

                            </button>

                        </form>

                    </div>

                </div>

            <?php endforeach; ?>

        </div>


    <!-- =========================================
         PROFESSOR CARDS (dashboard style)
    ========================================= -->

    <?php else: ?>

        <div class="as-section-head">

            <h2>Professors</h2>

            <p>
                Tap a professor to view their archived
                announcements, modules, and updates.
            </p>

        </div>

        <div class="prof-grid as-prof-grid">

            <?php foreach ($prof_cards as $card): ?>

                <?php
                    $card_url = 'archive_sy.php'
                        . as_build_query(
                            $base_params + ['prof_id' => $card['id']]
                        );
                ?>

                <a
                    href="<?= htmlspecialchars($card_url) ?>"
                    class="prof-card as-prof-card"
                >

                    <div class="as-prof-top">

                        <div class="g-icon-circle">
                            <?= htmlspecialchars($card['initial']) ?>
                        </div>

                        <div style="min-width:0;">

                            <h3>
                                Prof. <?= htmlspecialchars($card['label']) ?>
                            </h3>

                            <p>
                                <?php if (!empty($card['periods'])): ?>
                                    <?= implode(
                                        ' &nbsp;&bull;&nbsp; ',
                                        array_map('htmlspecialchars', array_slice($card['periods'], 0, 2))
                                    ) ?>
                                    <?php if (count($card['periods']) > 2): ?>
                                        <br>+<?= count($card['periods']) - 2 ?> more
                                    <?php endif; ?>
                                <?php else: ?>
                                    Tap to view archived announcements
                                <?php endif; ?>
                            </p>

                        </div>

                    </div>

                    <div class="prof-footer">

                        <span class="badge">
                            <?= (int)$card['count'] ?> Announcements
                        </span>

                        <span class="as-card-arrow" aria-hidden="true">&rarr;</span>

                    </div>

                </a>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>


</main>


<script>


/* ==================================================
   MOBILE SIDEBAR
================================================== */

function toggleMobileSidebar() {

    document.body.classList.toggle(
        'sidebar-open'
    );
}


/* ==================================================
   MORE MENU
================================================== */

function toggleMoreMenu(event) {

    event.preventDefault();

    const submenu =
        document.getElementById(
            'moreSubmenu'
        );

    const chevron =
        document.getElementById(
            'moreChevron'
        );


    if (
        submenu.style.display === 'none' ||
        submenu.style.display === ''
    ) {

        submenu.style.display = 'flex';

        chevron.style.transform =
            'rotate(180deg)';

    } else {

        submenu.style.display = 'none';

        chevron.style.transform =
            'rotate(0deg)';
    }
}


/* ==================================================
   THEME
================================================== */

function toggleGlobalTheme() {

    document.body.classList.toggle(
        'light-mode'
    );

    const isLight =
        document.body.classList.contains(
            'light-mode'
        );


    localStorage.setItem(
        'notesphere_theme',
        isLight ? 'light' : 'dark'
    );


    updateThemeButton(isLight);
}


function updateThemeButton(isLight) {

    document.getElementById(
        'themeIcon'
    ).textContent =
        isLight ? '🌙' : '🌞';


    document.getElementById(
        'themeText'
    ).textContent =
        isLight ? 'Dark Mode' : 'Light Mode';
}


/* ==================================================
   LOAD SAVED THEME
================================================== */

if (
    localStorage.getItem(
        'notesphere_theme'
    ) === 'light'
) {

    document.body.classList.add(
        'light-mode'
    );

    updateThemeButton(true);
}


/* ==================================================
   SWEET ALERT DELETE CONFIRMATION
================================================== */

document
    .querySelectorAll('.delete-form')
    .forEach(function(form) {

        form.addEventListener(
            'submit',
            function(event) {

                event.preventDefault();


                Swal.fire({

                    title:
                        'Delete permanently?',

                    text:
                        'This announcement will be permanently deleted and cannot be recovered.',

                    icon:
                        'warning',

                    showCancelButton:
                        true,

                    confirmButtonText:
                        'Yes, delete it',

                    cancelButtonText:
                        'Cancel',

                    confirmButtonColor:
                        '#ff4d4d',

                    cancelButtonColor:
                        '#6c757d',

                    reverseButtons:
                        true,

                    theme:
                        document.body.classList.contains(
                            'light-mode'
                        )
                            ? 'light'
                            : 'dark'

                }).then(function(result) {

                    if (
                        result.isConfirmed
                    ) {

                        form.submit();
                    }

                });

            }
        );

    });


/* ==================================================
   SWEET ALERT STATUS
================================================== */

/* Remove only the status flag so the chosen School Year,
   Semester, and Professor filter stay in the URL. */
function clearStatusParam() {

    const url = new URL(window.location.href);

    url.searchParams.delete('status');

    window.history.replaceState(
        {},
        document.title,
        url.pathname + (url.search || '')
    );
}

const urlParams =
    new URLSearchParams(
        window.location.search
    );

const status =
    urlParams.get('status');


/* ==================================================
   DELETED
================================================== */

if (status === 'deleted') {

    Swal.fire({

        icon:
            'success',

        title:
            'Deleted!',

        text:
            'The announcement has been permanently deleted.',

        confirmButtonText:
            'OK',

        confirmButtonColor:
            '#2ecc71',

        theme:
            document.body.classList.contains(
                'light-mode'
            )
                ? 'light'
                : 'dark'

    }).then(function() {

        clearStatusParam();

    });
}


/* ==================================================
   NOT FOUND
================================================== */

else if (status === 'not_found') {

    Swal.fire({

        icon:
            'info',

        title:
            'Not Found',

        text:
            'The announcement was already deleted or no longer exists.',

        confirmButtonText:
            'OK',

        confirmButtonColor:
            '#2ecc71',

        theme:
            document.body.classList.contains(
                'light-mode'
            )
                ? 'light'
                : 'dark'

    }).then(function() {

        clearStatusParam();

    });
}


/* ==================================================
   INVALID
================================================== */

else if (status === 'invalid') {

    Swal.fire({

        icon:
            'warning',

        title:
            'Invalid Request',

        text:
            'The selected announcement is invalid.',

        confirmButtonText:
            'OK',

        confirmButtonColor:
            '#2ecc71',

        theme:
            document.body.classList.contains(
                'light-mode'
            )
                ? 'light'
                : 'dark'

    }).then(function() {

        clearStatusParam();

    });
}


/* ==================================================
   ERROR
================================================== */

else if (status === 'error') {

    Swal.fire({

        icon:
            'error',

        title:
            'Something went wrong',

        text:
            'The announcement could not be deleted. Please try again.',

        confirmButtonText:
            'OK',

        confirmButtonColor:
            '#ff4d4d',

        theme:
            document.body.classList.contains(
                'light-mode'
            )
                ? 'light'
                : 'dark'

    }).then(function() {

        clearStatusParam();

    });
}

</script>
    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>

