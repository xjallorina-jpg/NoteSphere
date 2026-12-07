<?php
/**
 * NoteSphere - Professor Announcement History (student view)
 *
 * Standalone page (no sidebar). Shows announcements you've read plus any
 * grades/feedback the professor gave on your submitted activity work.
 */

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $pdo */

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: ../auth/login.php');
    exit();
}

$student_id = (int) $_SESSION['user_id'];

function ns_hist_escape($value = null): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

try {
    $stmt = $pdo->prepare(
        'SELECT
            ah.read_at,
            a.id AS announcement_id,
            a.professor_id,
            a.title,
            a.message,
            a.category,
            a.subject,
            a.created_at,
            u.full_name AS professor_name,
            sub.id AS submission_id,
            sub.submission_text,
            sub.file_path AS student_file,
            sub.submitted_at,
            sub.status AS sub_status,
            sub.grade,
            sub.feedback
        FROM announcement_history ah
        JOIN announcements a ON ah.announcement_id = a.id
        JOIN users u ON a.professor_id = u.user_id
        LEFT JOIN announcement_submissions sub
               ON sub.announcement_id = a.id AND sub.student_id = ?
        WHERE ah.student_id = ?
        ORDER BY ah.read_at DESC'
    );
    $stmt->execute([$student_id, $student_id]);
    $history_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $history_items = [];
}

$historyProfId = max(0, (int) ($_GET['prof_id'] ?? 0));
$professorAnnouncementUrl = 'professor_announcements.php';
if ($historyProfId > 0) {
    $professorAnnouncementUrl .= '?prof_id=' . $historyProfId;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Announcement History | NoteSphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <script src="../assets/display-settings-head.js"></script>
    <style>
        :root {
            --neon:#39ff14; --neon-glow:rgba(57,255,20,.12);
            --bg:#080808; --card-bg:#0e0e0e; --text:#f8fafc; --sub-text:#94a3b8;
            --border:#212936; --soft:rgba(127,127,127,.045);
            --danger:#f87171; --warning:#fbbf24; --info:#60a5fa; --shadow:0 14px 34px rgba(0,0,0,.24);
        }
        body.light-mode {
            --neon:#087f3e; --neon-glow:rgba(8,127,62,.13);
            --bg:#f5f7f5; --card-bg:#fff; --text:#0f172a; --sub-text:#64748b;
            --border:#dde5dc; --soft:rgba(15,23,42,.03); --danger:#dc2626; --warning:#b45309; --info:#2563eb;
            --shadow:0 12px 28px rgba(15,23,42,.09);
        }
        * { margin:0; padding:0; box-sizing:border-box; font-family:'Plus Jakarta Sans',sans-serif; }
        body { min-height:100vh; background:var(--bg); color:var(--text); }
        .shell { width:min(100%,1080px); margin:0 auto; padding:26px 20px 56px; }

        /* professional back button */
        .top { display:flex; align-items:center; justify-content:flex-start; gap:12px; margin-bottom:20px; }
        .icon-btn {
            display:inline-flex; align-items:center; justify-content:center;
            width:42px; height:42px; border-radius:13px;
            border:1px solid var(--border); background:var(--card-bg); color:var(--text);
            font-size:1rem; text-decoration:none; transition:.2s ease;
        }
        .icon-btn.danger:hover { border-color:var(--danger); color:var(--danger); box-shadow:0 0 14px rgba(248,113,113,.15); }
        .back {
            display:inline-flex; align-items:center; justify-content:center; gap:8px;
            min-height:42px; padding:10px 16px;
            border:1px solid var(--border); border-radius:12px;
            background:var(--card-bg); color:var(--text);
            font-size:.86rem; font-weight:800; text-decoration:none; transition:.2s ease;
        }
        .back:hover { border-color:var(--neon); color:var(--neon); box-shadow:0 0 14px var(--neon-glow); }
        .back-arrow { font-size:1.05rem; line-height:1; }

        h1 { font-size:clamp(1.4rem,3vw,1.9rem); font-weight:800; letter-spacing:-.035em; line-height:1.2; }
        .sub { margin-top:6px; color:var(--sub-text); font-size:.9rem; line-height:1.6; }

        .list { display:grid; gap:16px; margin-top:20px; }
        .card {
            display:grid; grid-template-columns:2fr 1.2fr; gap:18px;
            padding:20px 22px; border:1px solid var(--border); border-radius:18px;
            background:var(--card-bg); box-shadow:var(--shadow); word-break:break-word;
        }
        @media (max-width:900px){ .card { grid-template-columns:1fr; } }
        .prof { font-size:.8rem; color:var(--neon); font-weight:700; }
        .card h3 { margin-top:4px; font-size:1.08rem; font-weight:800; line-height:1.4; }
        .msg { margin-top:6px; color:var(--sub-text); font-size:.88rem; line-height:1.6; white-space:pre-wrap; }
        .meta { margin-top:8px; color:var(--sub-text); font-size:.74rem; }
        .chips { display:flex; gap:6px; flex-wrap:wrap; margin-top:8px; }
        .chip { padding:4px 10px; border:1px solid var(--border); border-radius:8px; background:var(--soft); color:var(--sub-text); font-size:.71rem; font-weight:700; }

        .side { display:flex; flex-direction:column; justify-content:space-between; gap:10px; padding:14px; border:1px solid var(--border); border-radius:12px; background:var(--soft); }
        .side-label { font-size:.74rem; color:var(--sub-text); margin-bottom:5px; font-weight:700; }
        .badge { display:inline-block; padding:4px 10px; border-radius:6px; font-size:.72rem; font-weight:800; text-transform:uppercase; }
        .badge-pending { background:rgba(234,179,8,.12); color:var(--warning); border:1px solid rgba(234,179,8,.25); }
        .badge-submitted { background:rgba(96,165,250,.12); color:var(--info); border:1px solid rgba(96,165,250,.25); }
        .badge-graded { background:var(--neon-glow); color:var(--neon); border:1px solid var(--neon); }
        .grade { margin-top:6px; font-size:.95rem; font-weight:800; }
        .feedback { margin-top:5px; color:var(--sub-text); font-size:.81rem; font-style:italic; }
        .view { color:var(--neon); text-decoration:none; font-weight:800; font-size:.78rem; border:1px solid var(--border); border-radius:8px; padding:6px 11px; display:inline-block; margin-top:8px; }
        .view:hover { border-color:var(--neon); }
        .side-note { color:var(--sub-text); font-size:.78rem; margin-top:5px; }

        .empty { padding:44px 24px; text-align:center; border:1px dashed var(--border); border-radius:18px; background:var(--card-bg); color:var(--sub-text); }
    </style>
</head>
<body>
<div class="shell">

    <div class="top">
        <!-- Shared back-button design; return only to Professor Announcements. -->
        <a href="<?= ns_hist_escape($professorAnnouncementUrl) ?>"
           class="back-btn"
           title="Back to Professor Announcements"
           aria-label="Back to Professor Announcements">✕</a>
    </div>

    <header>
        <h1>Announcement History</h1>
        <p class="sub">Announcements you've read, plus <strong>grades and feedback your teacher gave on your submitted activities</strong>.</p>
    </header>

    <div class="list">
        <?php if (!empty($history_items)): ?>
            <?php foreach ($history_items as $item): ?>
                <article class="card">
                    <div>
                        <span class="prof">Prof. <?= ns_hist_escape($item['professor_name']) ?></span>
                        <h3><?= ns_hist_escape($item['title']) ?></h3>
                        <p class="msg"><?= ns_hist_escape($item['message'] ?? '') ?></p>
                        <div class="chips">
                            <?php if (!empty($item['category'])): ?><span class="chip"><?= ns_hist_escape($item['category']) ?></span><?php endif; ?>
                            <?php if (!empty($item['subject'])): ?><span class="chip">📘 <?= ns_hist_escape($item['subject']) ?></span><?php endif; ?>
                        </div>
                        <div class="meta">Read on: <?= ns_hist_escape(date('M d, Y · h:i A', strtotime((string) $item['read_at']))) ?></div>
                    </div>

                    <div class="side">
                        <div>
                            <div class="side-label">Submission &amp; grade</div>
                            <?php if (!empty($item['submission_id'])): ?>
                                <?php if ($item['grade'] !== null && $item['grade'] !== ''): ?>
                                    <span class="badge badge-graded">Graded</span>
                                    <div class="grade">Grade: <?= ns_hist_escape($item['grade']) ?></div>
                                    <?php if (!empty($item['feedback'])): ?>
                                        <div class="feedback">“<?= ns_hist_escape($item['feedback']) ?>”</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge badge-submitted">Submitted</span>
                                    <div class="side-note">Waiting for your teacher's grade.</div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="badge badge-pending">No work submitted</span>
                                <div class="side-note">Read-only announcement or not yet turned in.</div>
                            <?php endif; ?>
                        </div>
                        <a class="view" href="professor_announcements.php?prof_id=<?= (int) $item['professor_id'] ?>&amp;view=<?= (int) $item['announcement_id'] ?>">View →</a>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty">You haven't read any announcements yet. Browse your professors' announcements to populate this history.</div>
        <?php endif; ?>
    </div>
</div>
<script src="../assets/dashboard-theme-body.js" defer></script>
<script>
/* Keep BOTH theming hooks in sync with the user's saved choice (light/dark),
   so text + buttons stay visible in either mode across the system. */
(function () {
    function readTheme() {
        try {
            return (localStorage.getItem('notesphere-theme')
                || localStorage.getItem('notesphere_theme')
                || 'dark').toLowerCase();
        } catch (e) { return 'dark'; }
    }
    function apply() {
        var light = readTheme() === 'light';
        document.body.classList.toggle('light-mode', light);
        document.documentElement.setAttribute('data-theme', light ? 'light' : 'dark');
        document.documentElement.classList.toggle('light-mode', light);
    }
    apply();
    window.addEventListener('storage', apply);
})();
</script>
</body>
</html>
