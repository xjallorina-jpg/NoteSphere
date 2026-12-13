<?php
/** NoteSphere - Admin Announcement: community recognition and highlights. */
declare(strict_types=1);

session_name('NOTESPHERESESSID');
session_start();
date_default_timezone_set('Asia/Manila');

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit;
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/points.php';
require_once __DIR__ . '/../includes/announcement.php';

/** @var PDO $conn */

function ns_announcement_pro_escape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** First letters of a student's name, for the ranking avatar. */
function ns_announcement_pro_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = '';

    foreach (array_slice($parts, 0, 2) as $part) {
        if ($part === '') {
            continue;
        }

        $initials .= function_exists('mb_substr')
            ? mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8')
            : strtoupper(substr($part, 0, 1));
    }

    return $initials !== '' ? $initials : 'S';
}

$settings = ns_announcement_get($conn);
$isLive = ns_announcement_is_live($settings);
$students = ns_announcement_top_students($conn, 10);
$announcementText = trim((string) ($settings['announcement_text'] ?? ''));

$topNotes = [];

try {
    $noteStmt = $conn->query(
        'SELECT n.id, n.title, n.institute,
                COALESCE(AVG(r.rating), 0) AS average_rating,
                COUNT(r.rating) AS rating_count
         FROM notes n
         LEFT JOIN note_ratings r ON r.note_id = n.id
         WHERE n.status = \'approved\'
         GROUP BY n.id
         HAVING COUNT(r.rating) > 0
         ORDER BY average_rating DESC, rating_count DESC, n.id DESC
         LIMIT 6'
    );
    $topNotes = $noteStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    error_log('[NoteSphere Announcement Pro] top notes failed: ' . $e->getMessage());
    $topNotes = [];
}

$medals = [
    1 => ['Bronze', '#cd7f32'],
    2 => ['Silver', '#b8c2d4'],
    3 => ['Gold', '#f5c542'],
    4 => ['Platinum', '#67e8f9'],
    5 => ['Diamond', '#c084fc'],
    6 => ['Official Helper', '#f0abfc']
];

$podiumColors = [
    1 => '#f5c542',
    2 => '#cbd5e1',
    3 => '#d97706'
];

$refreshLabels = [
    'manual' => 'Updated manually by the administrator',
    'daily' => 'Refreshes every day',
    'weekly' => 'Refreshes every week'
];

$publishAtRaw = trim((string) ($settings['publish_at'] ?? ''));
$publishAtTimestamp = $publishAtRaw !== '' ? strtotime($publishAtRaw) : false;
$publishAtLabel = $publishAtTimestamp !== false
    ? date('M d, Y g:i A', $publishAtTimestamp)
    : 'No schedule set';

$statusLabel = $isLive
    ? 'Live for students'
    : ($publishAtRaw !== '' ? 'Not published yet' : 'Not published');

$podium = array_slice($students, 0, 3);
$ranked = array_slice($students, 3);

$escape = 'ns_announcement_pro_escape';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#f8f5ff">
    <title>Admin Announcement | NoteSphere</title>
    <style>
        *,*::before,*::after{box-sizing:border-box}
        *{margin:0;padding:0}
        html{color-scheme:dark light;scrollbar-color:var(--accent) var(--bg-soft)}
        body{
            min-height:100vh;
            padding:32px clamp(16px,4vw,52px) 56px;
            background:var(--bg);
            color:var(--text);
            font-family:'Plus Jakarta Sans',system-ui,sans-serif;
            line-height:1.6;
            -webkit-font-smoothing:antialiased;
            text-rendering:optimizeLegibility;
        }
        a{color:inherit;text-decoration:none}
        button,a{font:inherit}
        svg{display:block;flex-shrink:0}
        ::selection{background:var(--accent-soft);color:var(--text)}
        :focus-visible{outline:3px solid var(--accent);outline-offset:3px}
        .wrap{max-width:1180px;margin:0 auto}

        /* ---------- Top bar ---------- */
        .top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:22px}
        .back{
            width:42px;height:42px;display:grid;place-items:center;
            border:1px solid var(--line);border-radius:12px;background:var(--card);color:var(--muted-strong);
            transition:background .18s ease-out,color .18s ease-out,border-color .18s ease-out;
        }
        .back:hover{background:var(--accent-soft);color:var(--accent);border-color:var(--line-strong)}
        .back svg{width:19px;height:19px;stroke:currentColor;stroke-width:2;fill:none;stroke-linecap:round;stroke-linejoin:round}
        .brand{display:flex;align-items:center;gap:9px;color:var(--accent);font-size:.94rem;font-weight:800;letter-spacing:-.02em}
        .brand-mark{width:34px;height:34px;display:grid;place-items:center;border-radius:10px;background:var(--accent-soft);color:var(--accent)}
        .brand-mark svg{width:18px;height:18px;stroke:currentColor;stroke-width:2;fill:none}
        .status{
            display:inline-flex;align-items:center;gap:8px;min-height:30px;padding:5px 11px;
            border:1px solid var(--line);border-radius:999px;color:var(--muted);font-size:.7rem;font-weight:800;
        }
        .status::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--muted);box-shadow:0 0 0 3px var(--accent-soft)}
        .status.live{color:var(--accent);border-color:var(--line-strong);background:var(--accent-soft)}
        .status.live::before{background:var(--accent)}

        /* ---------- Hero ---------- */
        .hero-card{
            position:relative;overflow:hidden;margin-bottom:20px;padding:clamp(24px,4vw,40px);
            border:1px solid var(--line);border-radius:22px;box-shadow:var(--shadow);
            background:
                radial-gradient(120% 150% at 0% 0%, var(--accent-soft), transparent 55%),
                var(--card);
        }
        .hero-card::after{content:"";position:absolute;inset:0 0 auto;height:3px;background:var(--gradient);pointer-events:none}
        .hero-layout{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(250px,.65fr);gap:clamp(20px,4vw,40px);align-items:center}
        .eyebrow{
            display:inline-flex;align-items:center;gap:6px;margin-bottom:12px;padding:5px 10px;
            border:1px solid var(--line);border-radius:999px;background:var(--bg-soft);
            color:var(--muted-strong);font-size:.67rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;
        }
        h1{max-width:22ch;font-size:clamp(1.7rem,3.6vw,2.6rem);font-weight:800;letter-spacing:-.04em;line-height:1.08;margin-bottom:12px;text-wrap:balance}
        .lead{max-width:65ch;color:var(--muted-strong);font-size:.94rem;line-height:1.75}
        .refresh{margin-top:10px;color:var(--muted);font-size:.76rem}

        .live-card{padding:16px 18px;border:1px solid var(--line);border-radius:16px;background:var(--bg-soft)}
        .live-pill{
            display:inline-flex;align-items:center;gap:7px;margin-bottom:10px;padding:4px 11px;
            border:1px solid var(--line-strong);border-radius:999px;background:var(--accent-soft);
            color:var(--accent);font-size:.63rem;font-weight:800;letter-spacing:.07em;text-transform:uppercase;
        }
        .live-dot{width:7px;height:7px;border-radius:50%;background:var(--accent);box-shadow:0 0 8px var(--accent);animation:pulse 2s infinite}
        @keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.45;transform:scale(.85)}}
        .live-card h2{font-size:.78rem;font-weight:800;color:var(--muted-strong);margin-bottom:6px}
        .live-card p{color:var(--muted);font-size:.76rem;line-height:1.6;overflow-wrap:anywhere}
        .live-card .schedule{margin-top:10px;color:var(--accent);font-size:.7rem;font-weight:800}

        .announcement-banner{
            margin-top:20px;padding:15px 18px;
            border:1px solid var(--line-strong);border-left:4px solid var(--accent);border-radius:14px;
            background:linear-gradient(90deg,var(--accent-soft) 0%,transparent 62%),var(--bg-soft);
            font-size:.92rem;line-height:1.8;white-space:pre-line;overflow-wrap:anywhere;
        }
        .announcement-banner .announcement-label{
            display:flex;align-items:center;gap:7px;margin-bottom:6px;
            color:var(--accent);font-size:.68rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;
        }
        .announcement-banner p{color:var(--text)}

        /* ---------- Main grid ---------- */
        .main-grid{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(0,1fr);gap:20px;align-items:start}
        .panel{
            border:1px solid var(--line);border-radius:20px;background:var(--card);
            box-shadow:var(--shadow);padding:22px;
        }
        .panel-head{margin-bottom:16px}
        .panel-head h2{font-size:1.08rem;font-weight:800;letter-spacing:-.02em;margin-bottom:3px;text-wrap:balance}
        .panel-head p{color:var(--muted);font-size:.78rem;max-width:65ch}

        /* ---------- Podium ---------- */
        .podium-stage{display:grid;grid-template-columns:1fr 1.12fr 1fr;gap:12px;align-items:end;margin-bottom:18px;padding-top:6px}
        .podium-slot{display:flex;flex-direction:column;align-items:center;text-align:center;position:relative;transition:transform .25s ease}
        .podium-slot:hover{transform:translateY(-4px)}
        .slot-2{order:1}
        .slot-1{order:2}
        .slot-3{order:3}
        .podium-badge-tag{
            margin-bottom:10px;padding:3px 11px;border:1px solid var(--line);border-radius:999px;
            background:var(--bg-soft);color:var(--muted-strong);font-size:.65rem;font-weight:800;
            letter-spacing:.06em;text-transform:uppercase;
        }
        .slot-1 .podium-badge-tag{color:#f5c542;border-color:rgba(245,158,11,.55);background:rgba(245,158,11,.14);box-shadow:0 0 16px rgba(245,158,11,.22)}
        .slot-2 .podium-badge-tag{color:var(--text);border-color:var(--line-strong)}
        .slot-3 .podium-badge-tag{color:#fdba74;border-color:rgba(217,119,6,.4)}
        .podium-medal{width:56px;height:56px;margin-bottom:-12px;z-index:2;filter:drop-shadow(0 8px 14px rgba(0,0,0,.45))}
        .slot-1 .podium-medal{width:72px;height:72px}
        .slot-2 .podium-medal{color:#cbd5e1}
        .slot-3 .podium-medal{color:#d97706}
        .slot-1 .podium-medal{color:#f5c542}
        .pedestal-box{
            width:100%;position:relative;overflow:hidden;
            padding:24px 12px 14px;border:1px solid var(--line);border-radius:14px;
            background:linear-gradient(180deg,var(--bg-soft) 0%,var(--card) 100%);
        }
        .pedestal-box::before{
            content:"";position:absolute;top:0;left:0;right:0;height:5px;
            background:linear-gradient(90deg,transparent,rgba(255,255,255,.22),transparent);
        }
        .slot-1 .pedestal-box{
            padding-top:28px;padding-bottom:18px;
            border-color:rgba(245,158,11,.45);
            background:linear-gradient(180deg,rgba(245,158,11,.13) 0%,var(--card) 100%);
            box-shadow:0 12px 30px rgba(245,158,11,.12);
        }
        .slot-1 .pedestal-box::before{background:linear-gradient(90deg,transparent,rgba(251,191,36,.55),transparent)}
        .podium-name{font-size:.92rem;font-weight:800;color:var(--text);margin-bottom:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%}
        .podium-tier{font-size:.7rem;color:var(--muted);margin-bottom:9px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .podium-pts{
            display:inline-block;margin-bottom:10px;padding:3px 11px;border-radius:999px;
            font-size:.74rem;font-weight:800;font-variant-numeric:tabular-nums;
        }
        .pts-active{color:var(--accent);background:var(--accent-soft);border:1px solid var(--line-strong);box-shadow:0 0 12px var(--accent-soft)}
        .pts-zero{color:var(--muted);background:var(--bg-soft);border:1px solid var(--line)}
        .mini-xp-bar{width:100%;height:5px;border-radius:999px;background:rgba(148,163,184,.18);overflow:hidden}
        .mini-xp-fill{height:100%;border-radius:999px;background:var(--gradient);box-shadow:0 0 8px var(--accent-soft);transition:width .5s ease}

        /* ---------- Ranked rows ---------- */
        .rank-table{display:flex;flex-direction:column;gap:8px}
        .rank-row{
            display:grid;grid-template-columns:34px 34px minmax(0,1fr) minmax(80px,130px) 64px;
            align-items:center;gap:12px;padding:10px 12px;
            border:1px solid var(--line);border-radius:12px;background:var(--bg-soft);
            transition:background .18s ease-out,border-color .18s ease-out;
        }
        .rank-row:hover{background:var(--accent-soft);border-color:var(--line-strong)}
        .rank-index{text-align:center;color:var(--muted-strong);font-size:.8rem;font-weight:800;font-variant-numeric:tabular-nums}
        .avatar-badge{
            width:34px;height:34px;display:grid;place-items:center;border-radius:50%;
            border:1px solid var(--line);background:var(--accent-soft);
            color:var(--accent);font-size:.72rem;font-weight:800;
        }
        .user-details{min-width:0}
        .user-details .name{font-size:.88rem;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .user-details .sub{display:flex;align-items:center;gap:6px;color:var(--muted);font-size:.7rem;font-weight:700}
        .medal-dot{width:7px;height:7px;border-radius:50%;background:var(--medal-color);flex-shrink:0;box-shadow:0 0 6px var(--medal-color)}
        .row-progress{height:5px;border-radius:999px;background:rgba(148,163,184,.18);overflow:hidden}
        .row-progress-fill{height:100%;border-radius:999px;background:var(--gradient)}
        .row-pts-pill{
            text-align:center;padding:3px 8px;border:1px solid var(--line-strong);border-radius:999px;
            background:var(--accent-soft);color:var(--accent);font-size:.72rem;font-weight:800;
            font-variant-numeric:tabular-nums;white-space:nowrap;
        }
        .empty{padding:30px 24px;border:1px dashed var(--line-strong);border-radius:14px;color:var(--muted);text-align:center;font-size:.86rem}
        .empty strong{display:block;color:var(--muted-strong);margin-bottom:4px}

        /* ---------- Top notes ---------- */
        .note-list{display:grid;gap:8px}
        .note-link{
            display:flex;align-items:center;gap:11px;min-width:0;padding:11px 12px;
            border:1px solid var(--line);border-radius:12px;background:var(--bg-soft);
            transition:border-color .18s ease-out,background .18s ease-out;
        }
        .note-link:hover{border-color:var(--line-strong);background:var(--accent-soft)}
        .note-rank{
            width:32px;height:32px;flex-shrink:0;display:grid;place-items:center;border-radius:10px;
            background:var(--accent-soft);color:var(--accent);
        }
        .note-rank svg{width:16px;height:16px;fill:currentColor;stroke:none}
        .note-title{flex:1;min-width:0;font-weight:800;font-size:.84rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .note-meta{color:var(--muted);font-size:.66rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:10ch}
        .note-score{color:var(--accent);font-size:.74rem;font-weight:800;white-space:nowrap;font-variant-numeric:tabular-nums;text-align:right}
        .note-score small{display:block;color:var(--muted);font-weight:700;margin-top:2px}

        /* ---------- Mobile ---------- */
        .mobile-tabs{display:none}
        .mobile-tab{min-height:40px;border:1px solid var(--line);border-radius:10px;background:var(--bg-soft);color:var(--muted);font:800 .74rem inherit;cursor:pointer}
        .mobile-tab.is-active{background:var(--accent-soft);color:var(--accent);border-color:var(--line-strong)}

        @media(max-width:960px){
            .main-grid{grid-template-columns:1fr}
            .hero-layout{grid-template-columns:1fr}
        }
        @media(max-width:640px){
            .podium-stage{grid-template-columns:1fr;align-items:stretch}
            .slot-1,.slot-2,.slot-3{order:0}
            .podium-slot{flex-direction:column}
        }
        @media(max-width:560px){
            body{padding:16px 12px 38px}
            .top{margin-bottom:16px;gap:10px}
            .hero-card{padding:20px 16px;border-radius:18px}
            .panel{padding:16px;border-radius:16px}
            .lead{font-size:.88rem}
            .mobile-tabs{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:14px}
            .mobile-panel[hidden]{display:none !important}
            .rank-row{grid-template-columns:28px 32px minmax(0,1fr) 58px;gap:9px;padding:9px 10px}
            .row-progress{display:none}
            .user-details .name{font-size:.84rem}
            .user-details .sub{font-size:.66rem}
            .row-pts-pill{font-size:.68rem}
            .note-meta{display:none}
            .note-score{font-size:.7rem}
            .podium-name{font-size:.86rem}
            .brand{font-size:.86rem}
            .brand-mark{width:31px;height:31px}
            .status{font-size:.64rem}
        }
        @media(max-width:390px){
            .status{max-width:120px;justify-content:center}
            .note-score small{display:none}
        }
        @media(prefers-reduced-motion:reduce){
            *,*::before,*::after{transition-duration:.01ms!important;animation-duration:.01ms!important;scroll-behavior:auto!important}
            .point-fill::after{animation:none}
        }
    </style>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
    <div class="wrap">
        <div class="top">
            <a class="back" href="student_home.php" aria-label="Back to dashboard" title="Back to dashboard">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"></path></svg>
            </a>

            <span class="brand">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M6 3h12v4a6 6 0 0 1-12 0z"></path><path d="M6 5H3v2a4 4 0 0 0 4 4"></path><path d="M18 5h3v2a4 4 0 0 1-4 4"></path><path d="M12 13v4"></path><path d="M8 21h8M9 17h6"></path></svg>
                </span>
                NoteSphere
            </span>

            <span class="status <?= $isLive ? 'live' : '' ?>"><?= $escape($statusLabel) ?></span>
        </div>

        <section class="hero-card" aria-labelledby="announcementTitle">
            <div class="hero-layout">
                <div>
                    <span class="eyebrow">Community Recognition</span>
                    <h1 id="announcementTitle">Admin Announcement</h1>
                    <p class="lead">Recognizing student contributions, helpful answers, and top-rated study materials across the community.</p>

                    <?php if ($isLive): ?>
                        <p class="refresh"><?= $escape($refreshLabels[$settings['refresh_mode']] ?? 'Updated by the administrator') ?></p>
                    <?php else: ?>
                        <p class="refresh">This announcement will appear here once it is published by the administrator.</p>
                    <?php endif; ?>
                </div>

                <aside class="live-card" aria-label="Latest update">
                    <span class="live-pill"><span class="live-dot" aria-hidden="true"></span> Live update</span>
                    <h2>Latest Update</h2>
                    <?php if ($isLive): ?>
                        <p><?= $escape($announcementText !== '' ? $announcementText : 'The announcement is live. Current rankings are shown below.') ?></p>
                    <?php else: ?>
                        <p>The announcement has not been published yet.</p>
                        <p class="schedule">Schedule: <?= $escape($publishAtLabel) ?></p>
                    <?php endif; ?>
                </aside>
            </div>

            <?php if ($isLive && $announcementText !== ''): ?>
                <div class="announcement-banner">
                    <span class="announcement-label">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11v2a1 1 0 0 0 1 1h2l4 4V6L6 10H4a1 1 0 0 0-1 1z"></path><path d="M15 8a4 4 0 0 1 0 8"></path></svg>
                        Admin announcement
                    </span>
                    <p><?= $escape($announcementText) ?></p>
                </div>
            <?php endif; ?>
        </section>

        <div class="mobile-tabs" aria-label="Announcement sections">
            <button type="button" class="mobile-tab is-active" data-target="rankingPanel">Ranking</button>
            <button type="button" class="mobile-tab" data-target="notesPanel">Top Notes</button>
        </div>

        <div class="main-grid">
            <section class="panel mobile-panel" id="rankingPanel" aria-labelledby="rankingTitle">
                <div class="panel-head">
                    <h2 id="rankingTitle">Student Ranking</h2>
                    <p>Live ranking from confirmed points. Zero-point students are included.</p>
                </div>

                <?php if (!empty($students)): ?>
                    <div class="podium-stage" aria-label="Top three students">
                        <?php foreach ($podium as $index => $student): ?>
                            <?php
                            $place = $index + 1;
                            $points = (int) ($student['points'] ?? 0);
                            $level = ns_points_level($points);
                            $medal = $medals[$level['level']] ?? $medals[1];
                            ?>
                            <div class="podium-slot slot-<?= $place ?>">
                                <span class="podium-badge-tag">#<?= $place ?></span>

                                <svg class="podium-medal" viewBox="0 0 48 48" aria-hidden="true" style="color: <?= $escape($podiumColors[$place]) ?>;">
                                    <path d="M16 4l8 16-8 4-6-16z" fill="currentColor" opacity=".65"></path>
                                    <path d="M32 4l-8 16 8 4 6-16z" fill="currentColor" opacity=".65"></path>
                                    <circle cx="24" cy="31" r="13" fill="currentColor" opacity=".16" stroke="currentColor" stroke-width="2"></circle>
                                    <path d="M24 23l2.2 4.5 5 .7-3.6 3.5.9 5-4.5-2.4-4.5 2.4.9-5-3.6-3.5 5-.7z" fill="currentColor"></path>
                                </svg>

                                <div class="pedestal-box">
                                    <div class="podium-name" title="<?= $escape($student['full_name'] ?? 'Student') ?>"><?= $escape($student['full_name'] ?? 'Student') ?></div>
                                    <div class="podium-tier">Level <?= (int) $level['level'] ?> · <?= $escape($level['name']) ?></div>
                                    <span class="podium-pts <?= $points > 0 ? 'pts-active' : 'pts-zero' ?>"><?= number_format($points) ?> pts</span>
                                    <div class="mini-xp-bar" aria-hidden="true">
                                        <div class="mini-xp-fill" style="width: <?= (int) $level['progress'] ?>%"></div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (!empty($ranked)): ?>
                        <div class="rank-table" aria-label="Rank 4 and below">
                            <?php foreach ($ranked as $index => $student): ?>
                                <?php
                                $place = $index + 4;
                                $points = (int) ($student['points'] ?? 0);
                                $level = ns_points_level($points);
                                $medal = $medals[$level['level']] ?? $medals[1];
                                $name = (string) ($student['full_name'] ?? 'Student');
                                ?>
                                <div class="rank-row">
                                    <span class="rank-index">#<?= $place ?></span>
                                    <span class="avatar-badge" aria-hidden="true"><?= $escape(ns_announcement_pro_initials($name)) ?></span>
                                    <div class="user-details">
                                        <div class="name" title="<?= $escape($name) ?>"><?= $escape($name) ?></div>
                                        <div class="sub">
                                            <span class="medal-dot" style="--medal-color: <?= $escape($medal[1]) ?>;" aria-hidden="true"></span>
                                            Level <?= (int) $level['level'] ?> · <?= $escape($level['name']) ?> · <?= $escape($medal[0]) ?>
                                        </div>
                                    </div>
                                    <div class="row-progress" aria-hidden="true">
                                        <div class="row-progress-fill" style="width: <?= (int) $level['progress'] ?>%"></div>
                                    </div>
                                    <span class="row-pts-pill"><?= number_format($points) ?> pts</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="empty"><strong>No students yet.</strong>Rankings will appear as students earn points.</div>
                <?php endif; ?>
            </section>

            <section class="panel mobile-panel" id="notesPanel" aria-labelledby="topRatedNotesTitle">
                <div class="panel-head">
                    <h2 id="topRatedNotesTitle">Top-Rated Notes</h2>
                    <p>Approved study materials with the highest student ratings.</p>
                </div>

                <div class="note-list">
                    <?php if (!empty($topNotes)): ?>
                        <?php foreach ($topNotes as $note): ?>
                            <a class="note-link" href="note_view.php?note_id=<?= (int) $note['id'] ?>">
                                <span class="note-rank" aria-hidden="true">
                                    <svg viewBox="0 0 24 24"><path d="m12 2 3.1 6.3 6.9 1-5 4.9 1.2 6.8-6.2-3.3L5.8 21l1.2-6.8-5-4.9 6.9-1z"></path></svg>
                                </span>
                                <span class="note-title" title="<?= $escape($note['title'] ?? '') ?>"><?= $escape($note['title'] ?? '') ?></span>
                                <span class="note-meta"><?= $escape($note['institute'] ?: 'General') ?></span>
                                <span class="note-score">
                                    <?= number_format((float) $note['average_rating'], 1) ?> / 5
                                    <small>(<?= (int) $note['rating_count'] ?>)</small>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty"><strong>No rated notes yet.</strong>Highly rated approved notes will appear here.</div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
    <script src="../assets/dashboard-theme-body.js" defer></script>
    <script>
        (function () {
            var tabs = Array.prototype.slice.call(document.querySelectorAll('.mobile-tab[data-target]'));
            if (!tabs.length) return;
            function apply() {
                var mobile = window.matchMedia('(max-width: 560px)').matches;
                tabs.forEach(function (tab) {
                    var panel = document.getElementById(tab.getAttribute('data-target'));
                    if (!panel) return;
                    panel.hidden = mobile ? !tab.classList.contains('is-active') : false;
                });
            }
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    tabs.forEach(function (t) { t.classList.toggle('is-active', t === tab); });
                    apply();
                });
            });
            window.addEventListener('resize', apply);
            apply();
        })();
    </script>
</body>
</html>
