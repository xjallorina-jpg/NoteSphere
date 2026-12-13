<?php
// =========================================================
// NoteSphere - Student Home Dashboard
// Existing UI preserved; announcement badge counts are cleared
// once the student marks an announcement as read or submits work.
// =========================================================
session_name('NOTESPHERESESSID');
session_start();
require_once __DIR__ . '/../includes/db_config.php';
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: ../auth/login.php');
    exit();
}

require_once __DIR__ . '/../includes/notification_counts.php';
require_once __DIR__ . '/../includes/points.php';
/** @var PDO $conn */
$pdo = $conn;
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$user_id = (int) $_SESSION['user_id'];

// Combined unread count shown on the sidebar Help Board button.
$ns_badge_counts = ns_notification_counts($conn, $user_id);

// One-time Help Board restriction notice returned from help_board.php.
$helpBoardBannedMessage = $_SESSION['help_board_banned_message'] ?? '';
unset($_SESSION['help_board_banned_message']);

// Student points, level and recent activity.
ns_points_ensure_schema($conn);
ns_points_backfill_ratings($conn, $user_id);
$studentPoints = ns_points_get($conn, $user_id);
$pointLevel = ns_points_level($studentPoints);
$recentPoints = ns_points_recent($conn, $user_id, 3);

$medalRoadmap = [
    ['level' => 1, 'name' => 'Bronze',   'color' => '#cd7f32', 'min' => 0],
    ['level' => 2, 'name' => 'Silver',   'color' => '#b8c2d4', 'min' => 100],
    ['level' => 3, 'name' => 'Gold',     'color' => '#f5c542', 'min' => 300],
    ['level' => 4, 'name' => 'Platinum', 'color' => '#67e8f9', 'min' => 600],
    ['level' => 5, 'name' => 'Diamond',  'color' => '#c084fc', 'min' => 1000],
    ['level' => 6, 'name' => 'Official Helper', 'color' => '#f0abfc', 'min' => 5000]
];
$levelMedal = $medalRoadmap[$pointLevel['level'] - 1] ?? $medalRoadmap[0];

// Rank ladder with each tier's point range and medal color.
$tierRoadmap = ns_points_tiers();

foreach ($tierRoadmap as $tierIndex => &$tier) {
    $tier['max'] = $tierRoadmap[$tierIndex + 1]['min'] ?? null;
    $tier['color'] = $medalRoadmap[$tierIndex]['color'] ?? '#a855f7';
    $tier['medal'] = $medalRoadmap[$tierIndex]['name'] ?? '';
}
unset($tier);

// HTML escaping helper.
if (!function_exists('ns_home_escape')) {
    function ns_home_escape(mixed $value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

// Fetch student information using the current NoteSphere user_id column.
try {
    $stmt_user = $pdo->prepare('SELECT full_name FROM users WHERE user_id = ? LIMIT 1');
    $stmt_user->execute([$user_id]);
    $user_data = $stmt_user->fetch();
    $fullname = $user_data['full_name'] ?? $_SESSION['full_name'] ?? $_SESSION['fullname'] ?? 'Student';
} catch (Throwable $e) {
    $fullname = $_SESSION['full_name'] ?? $_SESSION['fullname'] ?? 'Student';
}

// =========================================================
// STUDENT STORAGE DISPLAY
// Use the central Admin-configured storage helper when available so the
// dashboard uses the same quota and usage calculation as upload validation.
// =========================================================
$student_storage_limit_bytes = 0;
$student_storage_used_bytes = 0;
$student_storage_remaining_bytes = 0;
$student_storage_percent = 0;
$student_storage_available = false;

if (!function_exists('ns_home_resolve_storage_file')) {
    function ns_home_resolve_storage_file(string $path, string $root): ?string {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || strpos($path, '://') !== false) return null;
        $path = ltrim($path, '/');
        if (strpos($path, '../') !== false) return null;
        $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $realRoot = realpath($root);
        $realFile = realpath($full);
        if ($realRoot === false || $realFile === false || !is_file($realFile)) return null;
        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return strpos($realFile, $prefix) === 0 ? $realFile : null;
    }
}

if (!function_exists('ns_home_format_storage_bytes')) {
    function ns_home_format_storage_bytes(mixed $bytes): string {
        $bytes = max(0, (float)$bytes);
        if ($bytes >= 1099511627776) return number_format($bytes / 1099511627776, 2) . ' TB';
        if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
        return number_format($bytes, 0) . ' bytes';
    }
}

try {
    $project_root = dirname(__DIR__);
    $storage_helper = $project_root . DIRECTORY_SEPARATOR . 'storage_helper.php';
    if (is_file($storage_helper)) require_once $storage_helper;

    // Prefer the shared helper, which reads the quota configured by Admin.
    if (function_exists('ns_get_user_storage')) {
        $storage_data = ns_get_user_storage($pdo, $user_id, 'student');
        $student_storage_limit_bytes = (int)($storage_data['quota_bytes'] ?? $storage_data['quota'] ?? 0);
        $student_storage_used_bytes = (int)($storage_data['used_bytes'] ?? $storage_data['used'] ?? 0);
    }

    // Resolve note attachments separately because the shared helper currently
    // does not include the note_attachments table. Count each physical file once.
    $seen_storage_files = [];
    $attachment_columns = [];
    try {
        $column_stmt = $pdo->query('SHOW COLUMNS FROM `note_attachments`');
        foreach ($column_stmt->fetchAll(PDO::FETCH_ASSOC) as $column_row) {
            if (isset($column_row['Field'])) $attachment_columns[] = (string)$column_row['Field'];
        }
    } catch (Throwable $ignored) {
        $attachment_columns = [];
    }

    if ($attachment_columns) {
        $owner_column = null;
        foreach (['user_id', 'student_id', 'owner_id', 'uploaded_by'] as $candidate) {
            if (in_array($candidate, $attachment_columns, true)) { $owner_column = $candidate; break; }
        }
        $path_column = null;
        foreach (['file_path', 'attachment_path', 'path', 'file_url'] as $candidate) {
            if (in_array($candidate, $attachment_columns, true)) { $path_column = $candidate; break; }
        }

        if ($owner_column !== null && $path_column !== null) {
            $attachment_sql = 'SELECT `' . str_replace('`', '', $path_column) . '` AS storage_path FROM `note_attachments` WHERE `' . str_replace('`', '', $owner_column) . '` = ?';
            $attachment_stmt = $pdo->prepare($attachment_sql);
            $attachment_stmt->execute([$user_id]);
            while ($attachment_row = $attachment_stmt->fetch(PDO::FETCH_ASSOC)) {
                $full_path = ns_home_resolve_storage_file((string)($attachment_row['storage_path'] ?? ''), $project_root);
                if ($full_path === null || isset($seen_storage_files[$full_path])) continue;
                $seen_storage_files[$full_path] = true;
                clearstatcache(true, $full_path);
                $file_size = filesize($full_path);
                if ($file_size !== false) $student_storage_used_bytes += (int)$file_size;
            }
        }
    }

    // Fallback for installations that do not yet have storage_helper.php.
    // Dynamically detect actual column names instead of assuming one schema.
    if (!function_exists('ns_get_user_storage')) {
        $settings_stmt = $pdo->query('SELECT student_storage_gb FROM system_storage ORDER BY id ASC LIMIT 1');
        $settings_row = $settings_stmt->fetch(PDO::FETCH_ASSOC);
        if (!$settings_row || !isset($settings_row['student_storage_gb'])) {
            throw new RuntimeException('Student storage settings were not found.');
        }
        $storage_gb = (float)$settings_row['student_storage_gb'];
        if (!is_finite($storage_gb) || $storage_gb < 0) throw new RuntimeException('Student storage limit is invalid.');
        $student_storage_limit_bytes = (int)round($storage_gb * 1024 * 1024 * 1024);
        $student_storage_used_bytes = 0;

        $tables_to_scan = [
            ['table' => 'notes', 'owners' => ['user_id','student_id','owner_id','uploaded_by'], 'paths' => ['file_path','thumbnail','thumbnail_path','preview_path']],
            ['table' => 'note_attachments', 'owners' => ['user_id','student_id','owner_id','uploaded_by'], 'paths' => ['file_path','attachment_path','path','file_url']],
            ['table' => 'announcement_submissions', 'owners' => ['student_id','user_id'], 'paths' => ['file_path','attachment_path']]
        ];
        foreach ($tables_to_scan as $table_info) {
            try {
                $cols = [];
                foreach ($pdo->query('SHOW COLUMNS FROM `' . $table_info['table'] . '`')->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                    if (isset($cr['Field'])) $cols[] = (string)$cr['Field'];
                }
                $owner = null; $path_fields = [];
                foreach ($table_info['owners'] as $candidate) if (in_array($candidate, $cols, true)) { $owner = $candidate; break; }
                foreach ($table_info['paths'] as $candidate) if (in_array($candidate, $cols, true)) $path_fields[] = $candidate;
                if ($owner === null || !$path_fields) continue;
                $select_fields = implode(', ', array_map(static function($field) { return '`' . str_replace('`', '', $field) . '`'; }, $path_fields));
                $q = $pdo->prepare('SELECT ' . $select_fields . ' FROM `' . $table_info['table'] . '` WHERE `' . str_replace('`', '', $owner) . '` = ?');
                $q->execute([$user_id]);
                while ($row = $q->fetch(PDO::FETCH_ASSOC)) foreach ($path_fields as $field) {
                    $full_path = ns_home_resolve_storage_file((string)($row[$field] ?? ''), $project_root);
                    if ($full_path === null || isset($seen_storage_files[$full_path])) continue;
                    $seen_storage_files[$full_path] = true;
                    clearstatcache(true, $full_path);
                    $file_size = filesize($full_path);
                    if ($file_size !== false) $student_storage_used_bytes += (int)$file_size;
                }
            } catch (Throwable $ignored) {
                // Missing optional tables/columns should not break the dashboard.
            }
        }
    }

    $student_storage_limit_bytes = max(0, $student_storage_limit_bytes);
    $student_storage_used_bytes = max(0, $student_storage_used_bytes);
    $student_storage_remaining_bytes = max(0, $student_storage_limit_bytes - $student_storage_used_bytes);
    $student_storage_percent = $student_storage_limit_bytes > 0
        ? min(100, max(0, ($student_storage_used_bytes / $student_storage_limit_bytes) * 100))
        : ($student_storage_used_bytes > 0 ? 100 : 0);
    $student_storage_available = $student_storage_limit_bytes > 0;
} catch (Throwable $storage_error) {
    error_log('NoteSphere student dashboard storage display: ' . $storage_error->getMessage());
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>NoteSphere - Student Dashboard</title>
    <link rel="stylesheet" href="../assets/notification_badges.css">
    <script src="../assets/notification_badges.js" data-csrf="<?php echo ns_home_escape(ns_notification_csrf_token()); ?>" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --neon: #a855f7;
            --neon-glow: rgba(168, 85, 247, 0.16);
            --card-bg: rgba(26, 18, 51, 0.88);
            --text: #faf7ff;
            --sub-text: #b9aed6;
            --border: rgba(168, 85, 247, 0.22);
            --sidebar-width: 260px;
            --bg: #0b0718;
            --sidebar-bg: #1a1233;
        }
        body.light-mode {
            --bg: #f8f5ff;
            --card-bg: rgba(255, 255, 255, 0.93);
            --text: #1b1533;
            --sidebar-bg: #ffffff;
            --border: rgba(124, 58, 237, 0.14);
            --sub-text: #66617f;
            --neon: #7c3aed;
            --neon-glow: rgba(124, 58, 237, 0.10);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        
        html, body {
            width: 100%;
            max-width: 100vw;
            overflow-x: hidden;
        }

        body { 
            position: relative;
            color: var(--text); 
            background: var(--bg);
            display: flex; 
            min-height: 100vh; 
            transition: color 0.3s ease, background 0.3s ease; 
        }

        body::before {
            content: none;
        }

        /* Sidebar Styles */
        .sidebar { width: var(--sidebar-width); height: 100vh; background: var(--sidebar-bg); border-right: 1px solid var(--border); padding: 35px 20px; position: fixed; top: 0; left: 0; display: flex; flex-direction: column; justify-content: space-between; z-index: 1002; transition: transform 0.3s ease, background 0.3s ease, border-color 0.3s ease; overflow-y: auto; backdrop-filter: blur(10px); }
        .sidebar-top { display: flex; flex-direction: column; }
        .sidebar-brand { display: flex; align-items: center; gap: 12px; margin-bottom: 30px; padding-left: 5px; }
        .sidebar-brand h2 { font-weight: 800; color: var(--neon); font-size: 1.4rem; }
        .sidebar-brand img { width: 35px; height: auto; }
        
        .menu { display: flex; flex-direction: column; gap: 6px; }
        .menu a { display: flex; align-items: center; gap: 14px; padding: 12px 16px; text-decoration: none; color: var(--sub-text); font-weight: 600; font-size: 0.92rem; border-radius: 12px; transition: all 0.3s ease; }
        .menu a svg { width: 20px; height: 20px; stroke: currentColor; stroke-width: 2; fill: none; flex-shrink: 0; }
        .menu a:hover, .menu a.active { background: var(--neon-glow); color: var(--neon); }
        .menu a.active { border: 1px solid rgba(124, 58, 237, 0.45); }

        .menu-divider { margin: 8px 16px 2px; border: 0; border-top: 1px solid var(--border); }

        .menu-link-form { margin: 0; }
        .menu-link-btn {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 12px 16px;
            border: 0;
            border-radius: 12px;
            background: transparent;
            color: var(--sub-text);
            font-family: inherit;
            font-size: 0.92rem;
            font-weight: 600;
            text-align: left;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        .menu-link-btn svg { width: 20px; height: 20px; stroke: currentColor; stroke-width: 2; fill: none; flex-shrink: 0; }
        .menu-link-btn:hover { background: var(--neon-glow); color: var(--neon); }

        .sidebar-footer { display: flex; flex-direction: column; gap: 10px; margin-top: 20px; }

        .theme-toggle-btn { width: 100%; padding: 12px 16px; background: var(--card-bg); border: 1px solid var(--border); color: var(--text); border-radius: 12px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 12px; transition: 0.3s; font-size: 0.9rem; text-decoration: none; }
        .theme-toggle-btn:hover { border-color: var(--neon); color: var(--neon); }

        /* Mobile Header */
        .mobile-header { display: none; align-items: center; justify-content: space-between; padding: 15px 20px; background: var(--sidebar-bg); border-bottom: 1px solid var(--border); position: fixed; top: 0; left: 0; width: 100%; z-index: 1000; box-sizing: border-box; backdrop-filter: blur(10px); }
        .sidebar-toggle-btn { position: relative; background: var(--card-bg); border: 1px solid var(--border); cursor: pointer; display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 10px; color: var(--text); }
        .sidebar-toggle-btn svg { width: 20px; height: 20px; stroke: currentColor; stroke-width: 2; fill: none; }

        /* Sidebar Overlay */
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0, 0, 0, 0.6); z-index: 1001; backdrop-filter: blur(2px); }

        /* Main Content */
        main { 
            margin-left: var(--sidebar-width); 
            flex: 1; 
            padding: 40px; 
            max-width: calc(100vw - var(--sidebar-width)); 
            width: 100%; 
            box-sizing: border-box;
            overflow-x: hidden;
        }
        
        .welcome-box { background: linear-gradient(135deg, var(--card-bg), rgba(168, 85, 247, 0.03)); border: 1px solid var(--border); border-radius: 20px; padding: 30px; margin-bottom: 30px; display: grid; grid-template-columns: minmax(0, 1fr) auto; justify-content: space-between; align-items: center; gap: 24px; transition: background 0.3s ease, border-color 0.3s ease; box-sizing: border-box; }
        .welcome-copy { min-width: 0; }
        .welcome-box h1 { font-size: 1.8rem; font-weight: 800; margin-bottom: 6px; line-height: 1.25; overflow-wrap: break-word; }
        .welcome-box p { color: var(--sub-text); font-size: 0.95rem; line-height: 1.55; max-width: 62ch; }
        .section-header { margin-bottom: 20px; margin-top: 10px; }
        .section-header h2 { font-size: 1.3rem; font-weight: 700; color: var(--text); opacity: 1 !important; visibility: visible !important; }
        .section-header p { color: var(--sub-text); font-size: 0.85rem; margin-top: 4px; opacity: 1 !important; visibility: visible !important; }
        body.light-mode .section-header h2, body.light-mode .section-header p { color: #000000 !important; }

        .point-card { grid-column: 1 / -1; padding: 18px 20px !important; }
        .point-head { display: flex; align-items: center; gap: 14px; }
        .point-medal { width: 52px; height: 52px; flex-shrink: 0; display: grid; place-items: center; border: 1px solid var(--border); border-radius: 50%; background: var(--neon-glow); }
        .point-medal svg { width: 40px; height: 40px; }
        .point-copy { flex: 1; min-width: 0; }
        .point-level { font-size: 1rem; font-weight: 800; letter-spacing: -.02em; }
        .point-badge { display: inline-block; margin-left: 6px; padding: 2px 8px; border: 1px solid currentColor; border-radius: 999px; font-size: .6rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; vertical-align: middle; }
        .point-total { padding: 4px 12px; border: 1px solid var(--border); border-radius: 999px; background: var(--neon-glow); color: var(--neon); font-weight: 800; font-size: 1.05rem; white-space: nowrap; }
        .point-track { height: 6px; margin-top: 12px; border-radius: 99px; background: var(--neon-glow); overflow: hidden; }
        .point-fill { height: 100%; border-radius: 99px; background: linear-gradient(120deg, #8b5cf6 0%, #ec4899 52%, #3b82f6 100%); }
        .point-meta { margin-top: 6px; color: var(--sub-text); font-size: .72rem; }

        /* Rank tier grid: one card per level, current tier highlighted. */
        .tier-grid {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 10px;
            margin-top: 16px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
        }
        .tier-card {
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            min-width: 0;
            padding: 16px 8px 14px;
            border: 1px solid var(--border);
            border-radius: 16px;
            background:
                linear-gradient(180deg, rgba(255, 255, 255, .04) 0%, transparent 55%),
                var(--card-bg);
            text-align: center;
            overflow: hidden;
            transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease;
        }
        .tier-card::before {
            content: "";
            position: absolute;
            inset: 0 0 auto;
            height: 3px;
            background: var(--tier-color);
            opacity: .45;
        }
        .tier-card:hover {
            transform: translateY(-3px);
            border-color: var(--tier-color);
            box-shadow: 0 12px 26px rgba(0, 0, 0, .18);
        }
        .tier-card.is-earned { border-color: var(--tier-color); }
        .tier-card.is-earned::before { opacity: .85; }
        .tier-card.is-current {
            border-color: var(--tier-color);
            background:
                radial-gradient(120% 130% at 50% 0%, var(--neon-glow), transparent 65%),
                var(--card-bg);
            box-shadow:
                0 0 0 1px var(--tier-color),
                0 14px 30px rgba(0, 0, 0, .24),
                0 0 26px -8px var(--tier-color);
        }
        .tier-card.is-current::before { opacity: 1; }
        .tier-card.is-locked { opacity: .62; }
        .tier-level {
            padding: 3px 9px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: rgba(255, 255, 255, .04);
            color: var(--sub-text);
            font-size: .52rem;
            font-weight: 800;
            letter-spacing: .09em;
            text-transform: uppercase;
            line-height: 1.5;
            white-space: nowrap;
        }
        .tier-card.is-current .tier-level {
            border-color: var(--tier-color);
            color: var(--tier-color);
        }
        .tier-medal {
            width: 56px;
            height: 56px;
            color: var(--tier-color);
            filter: drop-shadow(0 6px 12px rgba(0, 0, 0, .38));
        }
        .tier-card.is-locked .tier-medal { filter: grayscale(.8) drop-shadow(0 4px 8px rgba(0, 0, 0, .25)); }
        .tier-name {
            font-size: .64rem;
            font-weight: 800;
            letter-spacing: .04em;
            line-height: 1.3;
            text-transform: uppercase;
            color: var(--text);
            min-height: 2.7em;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow-wrap: anywhere;
        }
        .tier-range {
            padding: 2px 8px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: rgba(148, 163, 184, .08);
            color: var(--sub-text);
            font-size: .52rem;
            font-weight: 800;
            letter-spacing: .01em;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .tier-card.is-current .tier-range {
            border-color: var(--tier-color);
            background: transparent;
            color: var(--tier-color);
        }
        .tier-track {
            width: 100%;
            height: 5px;
            margin-top: 2px;
            border-radius: 999px;
            background: rgba(148, 163, 184, .2);
            overflow: hidden;
        }
        .tier-fill { height: 100%; border-radius: inherit; background: var(--tier-color); transition: width .4s ease; }

        .point-rules { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--border); }
        .point-rule { padding: 5px 10px; border-radius: 8px; background: var(--neon-glow); color: var(--sub-text); font-size: .68rem; }
        .point-rule b { color: var(--neon); }
        .point-recent { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .point-chip { padding: 4px 9px; border: 1px solid var(--border); border-radius: 999px; color: var(--sub-text); font-size: .66rem; }

        /* Progress polish: animated shine on the bar, glow on earned medals. */
        .point-fill { position: relative; overflow: hidden; transition: width .6s ease; }
        .point-fill::after {
            content: "";
            position: absolute;
            inset: 0;
            background: linear-gradient(110deg, transparent 25%, rgba(255,255,255,.45) 50%, transparent 75%);
            transform: translateX(-100%);
            animation: pointSheen 2.8s linear infinite;
        }
        @keyframes pointSheen { to { transform: translateX(100%); } }
        @media (prefers-reduced-motion: reduce) {
            .point-fill::after { animation: none; }
        }

        .prof-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 20px; width: 100%; }
        .prof-card { background: var(--card-bg); border: 1px solid var(--border); border-radius: 16px; padding: 24px; text-decoration: none; color: var(--text); transition: all 0.2s ease; display: flex; flex-direction: column; justify-content: space-between; box-sizing: border-box; position: relative; opacity: 1 !important; visibility: visible !important; }
        .prof-card:hover { border-color: var(--neon); transform: translateY(-3px); box-shadow: 0 10px 25px var(--neon-glow); }
        .prof-card h3 { font-size: 1.15rem; font-weight: 700; margin-bottom: 6px; color: var(--text); word-break: break-word; }
        .prof-card p { font-size: 0.85rem; color: var(--sub-text); margin-bottom: 20px; }
        
        /* Notification Badge sa Taas */
        .notif-badge {
            position: absolute;
            top: 20px;
            right: 20px;
            background: #ff4d4d;
            color: #ffffff;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 20px;
            display: flex;
            align-items: center;
            gap: 4px;
            box-shadow: 0 4px 10px rgba(255, 77, 77, 0.3);
            animation: pulse-badge 2s infinite;
        }
        @keyframes pulse-badge {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }

        .prof-footer { display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--border); padding-top: 14px; gap: 10px; }
        .badge { background: var(--neon-glow); color: var(--neon); padding: 5px 12px; font-size: 0.78rem; font-weight: 700; border-radius: 8px; }

        @media (max-width: 768px) {
            .mobile-header { display: flex; padding-left: calc(18px + env(safe-area-inset-left, 0px)); padding-right: calc(18px + env(safe-area-inset-right, 0px)); min-height: 68px; }
            main { margin-left: 0; padding: calc(88px + env(safe-area-inset-top, 0px)) 14px calc(24px + env(safe-area-inset-bottom, 0px)) 14px; max-width: 100vw; }
            .sidebar { transform: translateX(-100%); width: min(86vw, 300px); }
            body.sidebar-open .sidebar { transform: translateX(0); }
            body.sidebar-open .sidebar-overlay { display: block; }
            .sidebar { padding-bottom: calc(90px + env(safe-area-inset-bottom, 0px)); overflow-y: auto; }
            .welcome-box { padding: 16px 14px !important; gap: 8px !important; margin-bottom: 16px !important; border-radius: 14px !important; }
            .welcome-box h1 { font-size: 1.3rem !important; line-height: 1.2 !important; }
            .welcome-box p { font-size: .9rem !important; line-height: 1.65 !important; max-width: none !important; }
            .section-header { margin-bottom: 14px; }
            .section-header h2 { font-size: 1.15rem; }
            .prof-grid { grid-template-columns: 1fr !important; gap: 12px !important; }
            .point-card { padding: 14px !important; border-radius: 12px !important; }
            .point-head { display: grid !important; grid-template-columns: auto 1fr; gap: 8px 10px !important; align-items: center !important; }
            .point-total { grid-column: 1 / -1; justify-self: start; font-size: .95rem !important; color: var(--accent) !important; }
            .point-level { font-size: .85rem !important; line-height: 1.3; color: var(--sub-text) !important; }
            .medal-road { gap: 6px !important; padding-top: 6px !important; }
            .medal-item { min-width: 56px !important; padding: 5px 3px !important; font-size: .5rem !important; }
        }
        @supports (-webkit-touch-callout: none) {
            input, select, textarea { font-size: 16px; }
        }
    </style>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>

    <style>
        /* Landing-page look for the student home dashboard */
        .dash-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .dash-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35;mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .dash-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.32;animation:nsFloat 10s ease-in-out infinite}
        .dash-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .dash-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.28}
        .dash-ambient .b3{width:300px;height:300px;background:#a855f7;top:45%;left:52%;animation-delay:5s;opacity:.22}
        @keyframes nsFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        body{min-height:100vh}
        body > main{position:relative;z-index:1}

        .sidebar{
            background:var(--panel-solid)!important;
            border-right:1px solid var(--line)!important;
            box-shadow:var(--shadow);
        }
        [data-theme="light"] .sidebar{
            background:#ffffff!important;
            border-right-color:var(--line)!important;
            box-shadow:var(--shadow);
        }

        .welcome-box{
            position:relative;overflow:hidden;
            background:radial-gradient(circle at 12% 10%,rgba(168,85,247,.16),transparent 45%),radial-gradient(circle at 88% 90%,rgba(124,58,237,.14),transparent 45%),var(--card)!important;
            border:1px solid var(--line-strong)!important;
            border-radius:24px!important;padding:30px 34px!important;
            box-shadow:0 24px 60px rgba(17,24,39,.4)!important;
            backdrop-filter:blur(16px);
            display:grid!important;
            grid-template-columns:minmax(0,1fr) minmax(170px,auto)!important;
            grid-template-rows:auto!important;
            align-items:end!important;justify-content:space-between!important;
            gap:20px 28px!important;
        }
        .welcome-box .welcome-copy{
            grid-column:1!important;grid-row:1!important;align-self:end!important;
            min-width:0;max-width:min(72ch,100%);
        }
        .welcome-box h1{
            max-width:100%;margin:0 0 7px!important;
            font-size:clamp(1.65rem,3vw,2.35rem)!important;font-weight:800!important;
            letter-spacing:-.04em;line-height:1.12;
            overflow-wrap:break-word;word-break:normal;
        }
        .welcome-box p{
            max-width:68ch;margin:0!important;color:var(--muted)!important;
            font-size:.95rem!important;line-height:1.6!important;
        }
        .section-header{margin:10px 0 18px!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important}
        .section-header h2{font-size:clamp(1.6rem,3.4vw,2.3rem)!important;font-weight:800!important;letter-spacing:-.04em;line-height:1.15}
        .section-header p{font-size:1rem!important;line-height:1.6;color:var(--muted)!important;margin-top:6px!important}

        .prof-grid{gap:18px!important}
        .prof-card{
            background:var(--card)!important;border:1px solid var(--line)!important;
            border-radius:20px!important;padding:26px!important;
            backdrop-filter:blur(14px);
        }
        .prof-card:hover{
            border-color:rgba(168,85,247,.5)!important;transform:translateY(-4px)!important;
            box-shadow:0 18px 44px rgba(124,58,237,.18)!important;
        }
        .prof-card h3{font-size:1.1rem!important;font-weight:800!important;letter-spacing:-.02em}
        .badge{
            background:rgba(168,85,247,.16)!important;color:#c084fc!important;
            border:1px solid rgba(168,85,247,.38)!important;border-radius:999px!important;
            font-weight:700!important;
        }
        [data-theme="light"] .badge{color:#7c3aed!important;background:rgba(124,58,237,.10)!important;border-color:rgba(124,58,237,.28)!important}

        @media (max-width:768px){
            .welcome-box{
                padding:28px 22px!important;border-radius:20px!important;
                grid-template-columns:1fr!important;grid-template-rows:auto auto!important;
                align-items:start;gap:18px!important;
            }
            .welcome-box .welcome-copy{grid-column:1!important;grid-row:1!important;max-width:100%;}
            .welcome-box h1{font-size:1.55rem!important}
            .welcome-box p{font-size:.92rem!important}
        }
        @media (max-width:480px){
            main { padding-left: 12px; padding-right: 12px; }
            .welcome-box{padding:18px 14px!important;margin-bottom:18px}
            .welcome-box h1{font-size:1.28rem!important}
            .welcome-box::before{font-size:.66rem;letter-spacing:.1em;padding:6px 10px;margin:0}
            .point-meta, .point-rule { font-size: .74rem; }
            .point-rules { gap: 8px; }
            .medal-item span { font-size: .62rem; }
        }

        @media (prefers-reduced-motion:reduce){
            .dash-ambient .blob{animation:none}
        }
    
        /* Mobile polish overrides (after landing-look styles) */
        @media (max-width: 768px) {
            .welcome-box{
                grid-template-columns:1fr !important;
                align-items:start !important;
                gap:10px !important;
                padding:22px 18px !important;
            }
            .welcome-box .welcome-copy{ grid-column:1 !important; max-width:none !important; }
            .welcome-box p{ max-width:none !important; }
            .section-header h2{ font-size:1.35rem !important; }
            .point-card{ border-radius:16px !important; }
            .point-head{
                display:grid !important;
                grid-template-columns:44px minmax(0,1fr);
                gap:10px 12px;
                align-items:center;
            }
            .point-copy{ min-width:0; }
            .point-total{
                grid-column:1 / -1;
                justify-self:flex-start;
                margin-top:2px;
                padding:6px 10px;
                border-radius:999px;
                background:rgba(168,85,247,.10);
                font-size:.95rem !important;
            }
            .medal-road{
                flex-wrap:nowrap;
                overflow-x:auto;
                overflow-y:hidden;
                -webkit-overflow-scrolling:touch;
                padding-bottom:4px;
                gap:8px;
            }
            .medal-road::-webkit-scrollbar{ height:4px; }
            .medal-road::-webkit-scrollbar-thumb{ background:rgba(168,85,247,.35); border-radius:999px; }
            .medal-item{ flex:0 0 auto; min-width:92px; justify-content:center; }
            .point-rules{ display:grid; grid-template-columns:1fr; gap:8px; }
            .point-rule{ width:100%; box-sizing:border-box; }
            .point-recent{ gap:8px; }
            .point-chip{ max-width:100%; white-space:normal; line-height:1.45; }
            .prof-grid{ margin-bottom:20px !important; }
        }
        @media (max-width: 480px) {
            .welcome-box{ padding:18px 14px !important; border-radius:18px !important; }
            .welcome-box h1{ font-size:1.28rem !important; }
            .point-head{ grid-template-columns:40px minmax(0,1fr); }
            .point-medal, .point-medal svg{ width:38px; height:38px; }
            .point-level{ font-size:.92rem; }
            .point-badge{ margin-left:4px; }
        }

        /* ---- Mobile: make the Your Progress card match the name card ---- */
        @media (max-width: 768px) {
            main,
            .prof-grid,
            .prof-card,
            .prof-card.point-card {
                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;
                box-sizing: border-box !important;
            }
            .prof-grid { grid-template-columns: 1fr !important; gap: 12px !important; }
            .prof-card.point-card {
                padding: 22px 18px !important;
                border-radius: 20px !important;
                margin: 0 !important;
                overflow: hidden !important;
            }
            .point-head {
                display: grid !important;
                grid-template-columns: 44px minmax(0, 1fr) !important;
                gap: 10px 12px !important;
                align-items: center !important;
            }
            .point-copy,
            .point-level { min-width: 0 !important; overflow-wrap: anywhere !important; }
            .point-total { max-width: 100% !important; }
            .medal-road {
                display: flex !important;
                flex-wrap: wrap !important;
                overflow: visible !important;
                gap: 6px 12px !important;
                padding-top: 10px !important;
            }
            .medal-item {
                flex: 0 0 auto !important;
                min-width: 0 !important;
                justify-content: flex-start !important;
                padding: 0 !important;
                border: 0 !important;
                border-radius: 0 !important;
                background: none !important;
                gap: 4px !important;
                font-size: .7rem !important;
                line-height: 1.2 !important;
            }
            .medal-item svg { width: 13px !important; height: 13px !important; }
            .medal-item span:not(.medal-min) { font-size: .68rem !important; }
            .medal-item .medal-min { font-size: .6rem !important; opacity: .65 !important; }
            .medal-item.is-earned { background: none !important; }

            .point-rules {
                display: flex !important;
                flex-wrap: nowrap !important;
                gap: 5px !important;
                max-width: 100% !important;
            }
            .point-rule {
                flex: 1 1 0 !important;
                width: auto !important;
                min-width: 0 !important;
                padding: 4px 6px !important;
                border-radius: 7px !important;
                font-size: .58rem !important;
                line-height: 1.35 !important;
                text-align: center !important;
                white-space: normal !important;
                overflow-wrap: break-word !important;
            }
            .point-recent { max-width: 100% !important; }
            .tier-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 480px) {
            .prof-card.point-card {
                padding: 18px 14px !important;
                border-radius: 18px !important;
            }
            .point-head { grid-template-columns: 40px minmax(0, 1fr) !important; }
            .point-rules { gap: 4px !important; }
            .point-rule { padding: 4px 4px !important; }
            .tier-grid {
                display: flex;
                overflow-x: auto;
                gap: 8px;
                padding-bottom: 4px;
                scroll-snap-type: x mandatory;
                -webkit-overflow-scrolling: touch;
                scrollbar-width: none;
            }
            .tier-grid::-webkit-scrollbar { display: none; }
            .tier-card {
                flex: 0 0 112px;
                padding: 12px 6px 10px;
                gap: 6px;
                scroll-snap-align: start;
            }
            .tier-medal { width: 40px; height: 40px; }
            .tier-level { font-size: .47rem; padding: 2px 6px; }
            .tier-name { font-size: .56rem; }
            .tier-range { font-size: .47rem; padding: 2px 6px; }
        }
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
    <script>try{localStorage.setItem('notesphere_offline_ready','1')}catch(e){}</script>
</head>
<body>

<div class="dash-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

<!-- Mobile Header with Hamburger -->
<header class="mobile-header">
    <div style="display: flex; align-items: center; gap: 10px;">

        <img src="../assets/icon-512-maskable.png?v=8" alt="NoteSphere" style="width: 30px; height: auto;">
        <h2 style="font-size: 1.2rem; color: var(--neon);">NoteSphere</h2>
    </div>
    <button class="sidebar-toggle-btn" onclick="toggleMobileSidebar()" aria-label="Toggle Sidebar">
        <svg viewBox="0 0 24 24"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
        <span class="ns-count-badge" data-ns-count-group="help messages" <?php echo (int)$ns_badge_counts['total'] > 0 ? '' : 'hidden'; ?>><?php echo (int)$ns_badge_counts['total'] > 99 ? '99+' : (int)$ns_badge_counts['total']; ?></span>
    </button>
</header>

<!-- Sidebar Overlay -->
<div class="sidebar-overlay" onclick="toggleMobileSidebar()"></div>

<nav class="sidebar" id="sidebar">
    <div class="sidebar-top">
        <div class="sidebar-brand">
            <img src="../assets/icon-512-maskable.png?v=8" alt="NoteSphere" style="width: 35px; height: auto;">
            <h2>NoteSphere</h2>
        </div>

        <div class="menu">
            <a href="student_home.php" class="active">
                <svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
                <span>Dashboard</span>
            </a>
            
            <a href="view_notes.php">
                <svg viewBox="0 0 24 24"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                <span>View Notes</span>
            </a>

            <a href="announcement_pro.php">
                <svg viewBox="0 0 24 24"><path d="M3 10v4a1 1 0 0 0 1 1h2l4 4V5L6 9H4a1 1 0 0 0-1 1z"></path><path d="M15 8a5 5 0 0 1 0 8"></path></svg>
                <span>Admin Announcement</span>
            </a>

            <a href="help_board.php" class="ns-nav-link">
                <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path><circle cx="12" cy="10" r="1"></circle></svg>
                <span>Help Board (Q&A)</span>
                <span class="ns-count-badge ns-inline" data-ns-count-group="help messages" <?php echo (int)$ns_badge_counts['total'] > 0 ? '' : 'hidden'; ?>><?php echo (int)$ns_badge_counts['total'] > 99 ? '99+' : (int)$ns_badge_counts['total']; ?></span>
            </a>

            <hr class="menu-divider" aria-hidden="true">

            <a href="system_settings.php">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1.1-1.55 1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09A1.7 1.7 0 0 0 4.6 8.9a1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.7 1.7 0 0 0 19.4 9v.09a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.51 1z"></path></svg>
                <span>System Settings</span>
            </a>

        </div>
    </div>

    <div class="sidebar-footer">

        <a href="javascript:void(0)" onclick="confirmLogout()" class="theme-toggle-btn" style="color: #ff4d4d; border-color: rgba(255, 77, 77, 0.3);">
            <svg viewBox="0 0 24 24" style="width: 18px; height: 18px; stroke: currentColor; stroke-width: 2; fill: none;"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline></svg>
            <span>Logout</span>
        </a>
    </div>
</nav>

<main>
    <div class="welcome-box">
        <div class="welcome-copy">
            <h1>Hello, <?php echo ns_home_escape($fullname); ?>!</h1>
            <p>Browse shared study notes or ask the community for help. Everything you need is one click away.</p>
        </div>
    </div>

    <div class="section-header">
        <h2>Your Progress</h2>
        <p>Points from helpful answers and ratings on your uploaded notes.</p>
    </div>

    <div class="prof-grid" style="margin-bottom:28px;">
        <div class="prof-card point-card">
            <div class="point-head">
                <div class="point-medal" style="color: <?php echo ns_home_escape($levelMedal['color']); ?>;">
                    <svg viewBox="0 0 48 48" aria-hidden="true">
                        <path d="M16 4l8 16-8 4-6-16z" fill="currentColor" opacity=".65"></path>
                        <path d="M32 4l-8 16 8 4 6-16z" fill="currentColor" opacity=".65"></path>
                        <circle cx="24" cy="31" r="13" fill="currentColor" opacity=".16" stroke="currentColor" stroke-width="2"></circle>
                        <path d="M24 23l2.2 4.5 5 .7-3.6 3.5.9 5-4.5-2.4-4.5 2.4.9-5-3.6-3.5 5-.7z" fill="currentColor"></path>
                    </svg>
                </div>
                <div class="point-copy">
                    <div class="point-level">
                        Level <?php echo (int) $pointLevel['level']; ?> · <?php echo ns_home_escape($pointLevel['name']); ?>
                        <span class="point-badge" style="color: <?php echo ns_home_escape($levelMedal['color']); ?>;"><?php echo ns_home_escape($levelMedal['name']); ?></span>
                    </div>
                    <div class="point-meta">Points from helpful answers and rated notes.</div>
                </div>
                <div class="point-total"><?php echo number_format($studentPoints); ?> pts</div>
            </div>

            <div class="point-track" aria-hidden="true">
                <div class="point-fill" style="width: <?php echo (int) $pointLevel['progress']; ?>%;"></div>
            </div>
            <div class="point-meta">
                <?php if ($pointLevel['next'] !== null): ?>
                    <?php echo number_format($pointLevel['next'] - $studentPoints); ?> pts to Level <?php echo (int) ($pointLevel['level'] + 1); ?> · <?php echo ns_home_escape($pointLevel['next_name']); ?>
                <?php else: ?>
                    Highest level reached &mdash; thank you for helping the community.
                <?php endif; ?>
            </div>

            <div class="tier-grid" aria-label="Rank tiers and points needed">
                <?php foreach ($tierRoadmap as $tier): ?>
                    <?php
                    $tierIsCurrent = (int) $tier['level'] === (int) $pointLevel['level'];
                    $tierIsEarned = $studentPoints >= (int) $tier['min'];
                    $tierMax = $tier['max'];

                    if ($tierIsCurrent) {
                        $tierProgress = (int) $pointLevel['progress'];
                    } elseif ($tierMax === null || $studentPoints >= (int) $tierMax) {
                        $tierProgress = $tierIsEarned ? 100 : 0;
                    } else {
                        $tierProgress = 0;
                    }

                    $tierRange = $tierMax !== null
                        ? number_format((int) $tier['min']) . ' – ' . number_format(max((int) $tier['min'], (int) $tierMax - 1))
                        : number_format((int) $tier['min']) . '+';
                    ?>
                    <div class="tier-card <?php echo $tierIsCurrent ? 'is-current' : ($tierIsEarned ? 'is-earned' : 'is-locked'); ?>"
                         style="--tier-color: <?php echo ns_home_escape($tier['color']); ?>;"
                         <?php echo $tierIsCurrent ? 'aria-current="true"' : ''; ?>>
                        <span class="tier-level">Level <?php echo sprintf('%02d', (int) $tier['level']); ?></span>

                        <svg class="tier-medal" viewBox="0 0 100 100" aria-hidden="true">
                            <polygon points="50,8 86,29 86,71 50,92 14,71 14,29" fill="none" stroke="currentColor" stroke-width="3"></polygon>
                            <polygon points="50,18 77,34 77,66 50,82 23,66 23,34" fill="none" stroke="currentColor" stroke-opacity=".3" stroke-width="1.5"></polygon>
                            <text x="50" y="57" text-anchor="middle" fill="currentColor" font-size="22" font-weight="800">L<?php echo (int) $tier['level']; ?></text>
                        </svg>

                        <span class="tier-name"><?php echo ns_home_escape($tier['name']); ?></span>
                        <span class="tier-range"><?php echo $tierRange; ?> pts</span>

                        <div class="tier-track" aria-hidden="true">
                            <div class="tier-fill" style="width: <?php echo (int) $tierProgress; ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="point-rules">
                <span class="point-rule">Helpful answer <b>+10</b></span>
                <span class="point-rule">Each note rating <b>+15</b></span>
                <span class="point-rule">Awarded to the note owner</span>
            </div>

            <?php if (!empty($recentPoints)): ?>
                <div class="point-recent">
                    <?php foreach ($recentPoints as $entry): ?>
                        <span class="point-chip">+<?php echo (int) $entry['points']; ?> · <?php echo ns_home_escape($entry['reason']); ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

</main>

<script>
    function toggleMobileSidebar() {
        document.body.classList.toggle('sidebar-open');
    }

    // Theme and notification controls now live in system_settings.php.
    function confirmLogout() {
        Swal.fire({
            title: 'Logout?',
            text: 'Are you sure you want to log out?',
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#ff4d4d',
            cancelButtonColor: '#a855f7',
            confirmButtonText: 'Yes, logout'
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = '../auth/logout.php';
            }
        });
    }

    <?php if ($helpBoardBannedMessage !== ''): ?>
    const helpBoardBanMessage = <?php echo json_encode($helpBoardBannedMessage, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
    const helpBoardBanIsLight = document.body.classList.contains('light-mode');
    Swal.fire({
        icon: 'warning',
        title: 'Help Board Access Disabled',
        text: helpBoardBanMessage,
        confirmButtonText: 'OK',
        allowOutsideClick: false,
        allowEscapeKey: false,
        background: helpBoardBanIsLight ? '#ffffff' : '#111111',
        color: helpBoardBanIsLight ? '#17211b' : '#ffffff',
        confirmButtonColor: helpBoardBanIsLight ? '#24a812' : '#a855f7'
    });
    <?php endif; ?>
</script>

    <script src="../assets/dashboard-theme-body.js" defer></script>
    <script>
        // Run scoring in background without blocking or reloading the page.
        window.addEventListener('load', function () {
            window.setTimeout(function () {
                fetch('../api/score_pending.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store'
                }).catch(function () {});
            }, 1200);
        });
    </script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>

