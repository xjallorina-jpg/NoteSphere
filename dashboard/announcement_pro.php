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

$settings = ns_announcement_get($conn);
$isLive = ns_announcement_is_live($settings);
$students = $isLive ? ns_announcement_top_students($conn, 10) : [];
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

$refreshLabels = [
    'manual' => 'Updated manually by the administrator',
    'daily' => 'Refreshes every day',
    'weekly' => 'Refreshes every week'
];

$publishAtRaw = trim((string) ($settings['publish_at'] ?? ''));
$publishAtTimestamp = $publishAtRaw !== '' ? strtotime($publishAtRaw) : false;
$publishAtLabel = $publishAtTimestamp !== false
    ? date('M d, Y · h:i A', $publishAtTimestamp)
    : 'No schedule set';

$statusLabel = $isLive
    ? 'Live for students'
    : ($publishAtRaw !== '' ? 'Not published yet' : 'Not published');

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
        .wrap{max-width:1120px;margin:0 auto}
        .top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:28px}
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
        .eyebrow{display:inline-flex;align-items:center;margin-bottom:14px;padding:5px 10px;border:1px solid var(--line);border-radius:999px;color:var(--muted-strong);font-size:.67rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;background:var(--bg-soft)}
        .status{
            display:inline-flex;align-items:center;gap:8px;min-height:30px;padding:5px 11px;
            border:1px solid var(--line);border-radius:999px;color:var(--muted);font-size:.7rem;font-weight:800;
        }
        .status::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--muted);box-shadow:0 0 0 3px var(--accent-soft)}
        .status.live{color:var(--accent);border-color:var(--line-strong);background:var(--accent-soft)}
        .status.live::before{background:var(--accent)}
        .hero-card,.panel{
            border:1px solid var(--line);border-radius:20px;background:var(--card);box-shadow:var(--shadow);
        }
        .hero-card{padding:clamp(28px,4vw,46px);margin-bottom:24px;overflow:hidden;position:relative;background:linear-gradient(180deg, rgba(168,85,247,.08), transparent 38%), var(--card)}
        .hero-card::after{
            content:"";position:absolute;inset:0 0 auto;height:3px;background:var(--gradient);pointer-events:none;
        }
        .hero-layout{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(240px,.75fr);gap:clamp(24px,4vw,48px);align-items:end}
        h1{max-width:22ch;font-size:clamp(1.8rem,4vw,3rem);font-weight:800;letter-spacing:-.04em;line-height:1.08;margin-bottom:14px;text-wrap:balance}

        .lead{max-width:65ch;color:var(--muted-strong);font-size:.96rem;line-height:1.75}
        .announcement-preview{padding:18px;border:1px solid var(--line);border-radius:14px;background:var(--bg-soft)}
        .announcement-preview h2{font-size:.78rem;font-weight:800;color:var(--muted-strong);margin-bottom:8px}
        .announcement-preview p{color:var(--muted);font-size:.76rem;line-height:1.6;overflow-wrap:anywhere}
        .announcement-preview .schedule{margin-top:12px;color:var(--accent);font-size:.7rem;font-weight:800}
        .announcement{margin-top:24px;padding:18px 20px;border:1px solid var(--line);border-radius:14px;background:var(--accent-soft);white-space:pre-line;font-size:.92rem;line-height:1.8;max-width:75ch;overflow-wrap:anywhere}
        .refresh{margin-top:12px;color:var(--muted);font-size:.76rem}
        .empty{padding:30px 24px;border:1px dashed var(--line-strong);border-radius:14px;color:var(--muted);text-align:center;font-size:.86rem}
        .empty strong{display:block;color:var(--muted-strong);margin-bottom:4px}
        .panel{padding:24px 24px 22px}
        .mobile-tabs{display:none}
        .panel-head{margin-bottom:18px}
        .panel-head h2{font-size:1.08rem;font-weight:800;letter-spacing:-.02em;margin-bottom:4px;text-wrap:balance}
        .panel-head p{color:var(--muted);font-size:.78rem;max-width:65ch}
        .list{display:grid;gap:9px}
        .row{box-shadow:0 1px 0 rgba(255,255,255,.02) inset;
            display:flex;align-items:center;gap:12px;min-width:0;padding:12px 14px;
            border:1px solid var(--line);border-radius:13px;background:var(--bg-soft);
            transition:border-color .18s ease-out,background .18s ease-out;
        }
        .row:hover{border-color:var(--line-strong);background:var(--accent-soft)}
        .rank,.note-rank{
            width:34px;height:34px;flex-shrink:0;display:grid;place-items:center;border-radius:10px;
            background:var(--accent-soft);color:var(--accent);font-size:.76rem;font-weight:800;font-variant-numeric:tabular-nums;
        }
        .who{flex:1;min-width:0}
        .name{font-weight:800;font-size:.9rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .level{margin-top:3px;color:var(--muted);font-size:.7rem;font-weight:700;display:flex;align-items:center;gap:7px}
        .medal-dot{width:8px;height:8px;border-radius:50%;background:var(--medal-color);flex-shrink:0}
        .points{color:var(--accent);font-weight:800;font-size:.82rem;white-space:nowrap;font-variant-numeric:tabular-nums}
        .note-link{box-shadow:0 1px 0 rgba(255,255,255,.02) inset;
            display:flex;align-items:center;gap:12px;min-width:0;padding:12px 14px;
            border:1px solid var(--line);border-radius:13px;background:var(--bg-soft);transition:border-color .18s ease-out,background .18s ease-out;
        }
        .note-link:hover{border-color:var(--line-strong);background:var(--accent-soft)}
        .note-rank svg{width:17px;height:17px;fill:currentColor;stroke:none}
        .note-title{flex:1;min-width:0;font-weight:800;font-size:.86rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .note-meta{color:var(--muted);font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:11ch}
        .note-score{color:var(--accent);font-size:.76rem;font-weight:800;white-space:nowrap;font-variant-numeric:tabular-nums;text-align:right}
        .note-score small{display:block;color:var(--muted);font-weight:700;margin-top:2px}
        .full-panel{margin-top:24px}
        @media(max-width:900px){.hero-layout{grid-template-columns:1fr}}
        @media(max-width:560px){
            body{padding:16px 12px 38px}.top{margin-bottom:16px;gap:10px}.hero-card{padding:20px 16px}.panel{padding:16px}
            .hero-layout{gap:16px}.lead{font-size:.88rem}
            .mobile-tabs{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:18px}
            .mobile-tab{min-height:40px;border:1px solid var(--line);border-radius:10px;background:var(--bg-soft);color:var(--muted);font:800 .74rem inherit;cursor:pointer}
            .mobile-tab.is-active{background:var(--accent-soft);color:var(--accent);border-color:var(--line-strong)}
            .mobile-panel[hidden]{display:none !important}
            .hero-card::after{height:3px}.announcement{padding:14px;font-size:.86rem}.row,.note-link{padding:11px 12px;gap:9px}
            .note-meta{display:none}.note-score{font-size:.72rem}.level{font-size:.66rem}.name{font-size:.84rem}.note-title{font-size:.82rem}
            .points{font-size:.76rem}.status{font-size:.64rem}.brand{font-size:.86rem}.brand-mark{width:31px;height:31px}
            .announcement-preview p{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
        }
        @media(max-width:390px){.status{max-width:120px;justify-content:center}.note-score small{display:none}}
        @media(prefers-reduced-motion:reduce){*,*::before,*::after{transition-duration:.01ms!important;animation-duration:.01ms!important;scroll-behavior:auto!important}}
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
                        <p class="refresh">
                            <?= $escape($refreshLabels[$settings['refresh_mode']] ?? 'Updated by the administrator') ?>
                        </p>
                    <?php else: ?>
                        <p class="refresh">This announcement will appear here once it is published by the administrator.</p>
                    <?php endif; ?>
                </div>

                <div class="announcement-preview">
                    <h2>Latest Update</h2>
                    <?php if ($isLive): ?>
                        <p><?= $escape($announcementText !== '' ? $announcementText : 'The announcement is live. Current rankings are shown below.') ?></p>
                    <?php else: ?>
                        <p>The announcement has not been published yet.</p>
                        <p class="schedule">Schedule: <?= $escape($publishAtLabel) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isLive && $announcementText !== ''): ?>
                <div class="announcement"><?= $escape($announcementText) ?></div>
            <?php endif; ?>
        </section>

        <div class="mobile-tabs" aria-label="Announcement sections">
            <button type="button" class="mobile-tab is-active" data-target="rankingPanel">Ranking</button>
            <button type="button" class="mobile-tab" data-target="notesPanel">Top Notes</button>
        </div>

        <section class="panel full-panel mobile-panel" id="rankingPanel" aria-labelledby="studentRankingTitle">
            <div class="panel-head">
                <h2 id="studentRankingTitle">Academic Helpers · Top 10</h2>
                <p>Ranked by verified helpful answers and ratings received on shared notes.</p>
            </div>

            <?php if ($isLive): ?>
                <div class="list" aria-label="Student ranking">
                    <?php if (!empty($students)): ?>
                        <?php foreach ($students as $index => $student): ?>
                            <?php
                            $points = (int) ($student['points'] ?? 0);
                            $level = ns_points_level($points);
                            $medal = $medals[$level['level']] ?? $medals[1];
                            ?>
                            <div class="row">
                                <span class="rank">#<?= (int) ($index + 1) ?></span>
                                <div class="who">
                                    <div class="name" title="<?= $escape($student['full_name'] ?? 'Student') ?>"><?= $escape($student['full_name'] ?? 'Student') ?></div>
                                    <div class="level">
                                        <span class="medal-dot" style="--medal-color: <?= $escape($medal[1]) ?>;" aria-hidden="true"></span>
                                        Level <?= (int) $level['level'] ?> · <?= $escape($level['name']) ?> · <?= $escape($medal[0]) ?>
                                    </div>
                                </div>
                                <span class="points"><?= number_format($points) ?> pts</span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty"><strong>No students yet.</strong>Rankings will appear as students earn points.</div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="empty"><strong>Ranking unavailable.</strong>It will appear once this announcement is published.</div>
            <?php endif; ?>
        </section>

        <section class="panel full-panel mobile-panel" id="notesPanel" aria-labelledby="topRatedNotesTitle" hidden>
            <div class="panel-head">
                <h2 id="topRatedNotesTitle">Top-Rated Notes</h2>
                <p>Approved study materials with the highest student ratings.</p>
            </div>

            <div class="list">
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
