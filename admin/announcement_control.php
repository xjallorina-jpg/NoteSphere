<?php
/** NoteSphere - Admin Announcement: schedule, publish, refresh and AI copy. */
declare(strict_types=1);

session_name('NOTESPHERESESSID');
session_start();
date_default_timezone_set('Asia/Manila');

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header('Location: ../auth/login.php');
    exit;
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/points.php';
require_once __DIR__ . '/../includes/announcement.php';

/** @var PDO $conn */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['csrf_token'];

$medals = [
    1 => ['Bronze', '#cd7f32'],
    2 => ['Silver', '#b8c2d4'],
    3 => ['Gold', '#f5c542'],
    4 => ['Platinum', '#67e8f9'],
    5 => ['Diamond', '#c084fc'],
    6 => ['Official Helper', '#f0abfc'],
];

$refreshLabels = [
    'manual' => 'Manual — updates only when you save',
    'daily' => 'Daily — ranking refreshes every day',
    'weekly' => 'Weekly — ranking refreshes every week',
];

function ns_ac_dt_input(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    $ts = strtotime($value);
    return $ts === false ? '' : date('Y-m-d\TH:i', $ts);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrf, $token)) {
        header('Location: announcement_control.php?msg=error');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'save');
    $current = ns_announcement_get($conn);

    $text = trim((string) ($_POST['announcement_text'] ?? ''));
    $publishAtRaw = trim((string) ($_POST['publish_at'] ?? ''));
    $publishAt = '';
    if ($publishAtRaw !== '') {
        $ts = strtotime(str_replace('T', ' ', $publishAtRaw));
        if ($ts !== false) {
            $publishAt = date('Y-m-d H:i:s', $ts);
        }
    }

    $refreshMode = (string) ($_POST['refresh_mode'] ?? 'manual');
    $isPublished = (int) ($current['is_published'] ?? 0);
    $msg = 'saved';

    switch ($action) {
        case 'publish':
            $isPublished = 1;
            if ($publishAt === '') {
                $publishAt = date('Y-m-d H:i:s');
            }
            $msg = (strtotime($publishAt) > time()) ? 'scheduled' : 'published';
            break;

        case 'pause':
            $isPublished = 0;
            $msg = 'paused';
            break;

        case 'regenerate':
            $generated = ns_announcement_generate($conn);
            $text = $generated['text'];
            $msg = $generated['ai'] ? 'ai' : 'ai_fallback';
            break;

        case 'save':
        default:
            break;
    }

    $ok = ns_announcement_save($conn, [
        'is_published' => $isPublished,
        'publish_at' => $publishAt,
        'refresh_mode' => $refreshMode,
        'announcement_text' => $text,
    ], (int) $_SESSION['user_id']);

    if (!$ok) {
        $msg = 'error';
    }

    header('Location: announcement_control.php?msg=' . urlencode($msg));
    exit;
}

$settings = ns_announcement_get($conn);
$isPublished = (int) ($settings['is_published'] ?? 0) === 1;
$isLive = ns_announcement_is_live($settings);
$students = ns_announcement_top_students($conn, 10);
$topNotes = ns_announcement_top_notes($conn, 5);

$publishAtValue = ns_ac_dt_input(isset($settings['publish_at']) ? (string) $settings['publish_at'] : null);
$publishAtTimestamp = !empty($settings['publish_at']) ? strtotime((string) $settings['publish_at']) : false;
$publishAtLabel = $publishAtTimestamp !== false ? date('M d, Y · h:i A', $publishAtTimestamp) : 'Not scheduled';
$refreshMode = (string) ($settings['refresh_mode'] ?? 'manual');
$updatedAt = !empty($settings['updated_at']) ? strtotime((string) $settings['updated_at']) : false;
$updatedLabel = $updatedAt !== false ? date('M d, Y · h:i A', $updatedAt) : 'Never';

if ($isLive) {
    $statusLabel = 'Live for students';
    $statusClass = 'is-live';
} elseif ($isPublished) {
    $statusLabel = 'Scheduled';
    $statusClass = 'is-scheduled';
} else {
    $statusLabel = 'Paused';
    $statusClass = 'is-paused';
}

$notices = [
    'saved' => ['success', 'Changes saved. If you want students to see it, click Publish.'],
    'published' => ['success', 'Announcement published. Students can see it now.'],
    'scheduled' => ['success', 'Announcement scheduled. It will go live automatically at the scheduled time.'],
    'paused' => ['success', 'Announcement paused. It is hidden from students.'],
    'ai' => ['success', 'AI generated new copy. Review it, then publish when ready.'],
    'ai_fallback' => ['warning', 'AI was unavailable, so a ready-to-use ranking summary was generated instead.'],
    'error' => ['error', 'Something went wrong. Please try again.'],
];
$msgKey = (string) ($_GET['msg'] ?? '');
$notice = $notices[$msgKey] ?? null;

$e = static fn(mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b0718">
    <title>Admin Announcement | NoteSphere</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
    <style>
        *,*::before,*::after{box-sizing:border-box}
        body{margin:0;min-height:100vh;padding:clamp(18px,3vw,36px);background:var(--bg);color:var(--text);font-family:'Plus Jakarta Sans',system-ui,sans-serif;line-height:1.6}
        a{color:inherit;text-decoration:none}
        button{font:inherit}
        svg{display:block;flex-shrink:0}
        :focus-visible{outline:3px solid var(--accent);outline-offset:2px}
        .wrap{max-width:1180px;margin:0 auto}
        .topbar{display:flex;align-items:center;gap:12px;margin-bottom:24px;flex-wrap:wrap}
        .back{width:42px;height:42px;display:grid;place-items:center;border:1px solid var(--line);border-radius:12px;background:var(--card);color:var(--muted-strong);transition:background .18s ease,color .18s ease,border-color .18s ease}
        .back:hover{background:var(--accent-soft);color:var(--accent);border-color:var(--line-strong)}
        .back svg{width:19px;height:19px;stroke:currentColor;stroke-width:2;fill:none;stroke-linecap:round;stroke-linejoin:round}
        .titles{flex:1;min-width:200px}
        .titles h1{margin:0;font-size:clamp(1.5rem,2.6vw,2.1rem);font-weight:800;letter-spacing:-.035em;line-height:1.15}
        .titles p{margin:3px 0 0;color:var(--muted);font-size:.86rem}
        .status{display:inline-flex;align-items:center;gap:8px;padding:7px 13px;border:1px solid var(--line);border-radius:999px;background:var(--card);font-size:.72rem;font-weight:800;color:var(--muted)}
        .status::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--muted)}
        .status.is-live{color:#34d399;border-color:rgba(52,211,153,.4);background:rgba(52,211,153,.1)}
        .status.is-live::before{background:#34d399;box-shadow:0 0 0 3px rgba(52,211,153,.18)}
        .status.is-scheduled{color:var(--accent);border-color:var(--line-strong);background:var(--accent-soft)}
        .status.is-scheduled::before{background:var(--accent)}
        .notice{display:flex;align-items:flex-start;gap:10px;margin-bottom:18px;padding:12px 15px;border-radius:12px;border:1px solid var(--line);background:var(--card);font-size:.84rem;font-weight:600}
        .notice.success{border-color:rgba(52,211,153,.38);background:rgba(52,211,153,.09);color:#6ee7b7}
        .notice.warning{border-color:rgba(245,197,66,.4);background:rgba(245,197,66,.1);color:#fcd34d}
        .notice.error{border-color:rgba(248,113,113,.42);background:rgba(248,113,113,.1);color:#fca5a5}
        .layout{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,.85fr);gap:20px;align-items:start}
        .card{border:1px solid var(--line);border-radius:18px;background:var(--card);box-shadow:var(--shadow);padding:clamp(18px,2.4vw,26px)}
        .card + .card{margin-top:20px}
        .card h2{margin:0 0 4px;font-size:1.02rem;font-weight:800;letter-spacing:-.02em}
        .card .hint{margin:0 0 18px;color:var(--muted);font-size:.8rem}
        .field{display:grid;gap:7px;margin-bottom:16px}
        .field label{font-size:.78rem;font-weight:800;color:var(--muted-strong)}
        .field small{color:var(--muted);font-size:.72rem;line-height:1.45}
        .input,select,textarea{width:100%;padding:11px 13px;border:1px solid var(--line);border-radius:11px;background:var(--bg-soft);color:var(--text);font:inherit;font-size:.88rem;transition:border-color .18s ease,box-shadow .18s ease}
        textarea{min-height:150px;resize:vertical;line-height:1.65}
        .input:focus,select:focus,textarea:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-soft)}
        .facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:20px}
        .fact{padding:11px 13px;border:1px solid var(--line);border-radius:11px;background:var(--bg-soft)}
        .fact span{display:block;color:var(--muted);font-size:.68rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em}
        .fact strong{display:block;margin-top:3px;font-size:.8rem;font-weight:700;overflow-wrap:anywhere}
        .actions{display:flex;flex-wrap:wrap;gap:9px;padding-top:4px}
        .btn{display:inline-flex;align-items:center;gap:7px;min-height:40px;padding:9px 15px;border:1px solid var(--line);border-radius:11px;background:var(--bg-soft);color:var(--text);font-size:.82rem;font-weight:800;cursor:pointer;transition:transform .15s ease,background .18s ease,border-color .18s ease}
        .btn:hover{background:var(--accent-soft);border-color:var(--line-strong)}
        .btn:active{transform:translateY(1px)}
        .btn.primary{background:var(--gradient);border-color:transparent;color:#fff}
        .btn.ghost{background:transparent}
        .btn svg{width:15px;height:15px;stroke:currentColor;stroke-width:2;fill:none;stroke-linecap:round;stroke-linejoin:round}
        .rank-list{display:grid;gap:8px}
        .rank-row{display:flex;align-items:center;gap:11px;padding:10px 12px;border:1px solid var(--line);border-radius:12px;background:var(--bg-soft)}
        .rank-no{width:30px;height:30px;flex-shrink:0;display:grid;place-items:center;border-radius:9px;background:var(--accent-soft);color:var(--accent);font-size:.72rem;font-weight:800;font-variant-numeric:tabular-nums}
        .rank-who{flex:1;min-width:0}
        .rank-name{font-size:.85rem;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .rank-level{display:flex;align-items:center;gap:6px;margin-top:2px;color:var(--muted);font-size:.68rem;font-weight:700}
        .dot{width:7px;height:7px;border-radius:50%;background:var(--medal-color);flex-shrink:0}
        .rank-pts{color:var(--accent);font-size:.78rem;font-weight:800;white-space:nowrap;font-variant-numeric:tabular-nums}
        .note-row{display:flex;align-items:center;gap:11px;padding:10px 12px;border:1px solid var(--line);border-radius:12px;background:var(--bg-soft);transition:border-color .18s ease,background .18s ease}
        .note-row:hover{border-color:var(--line-strong);background:var(--accent-soft)}
        .note-title{flex:1;min-width:0;font-size:.83rem;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .note-score{color:var(--accent);font-size:.75rem;font-weight:800;white-space:nowrap}
        .empty{padding:20px;border:1px dashed var(--line-strong);border-radius:12px;text-align:center;color:var(--muted);font-size:.8rem}
        .empty strong{display:block;color:var(--muted-strong);margin-bottom:3px}
        @media(max-width:900px){.layout{grid-template-columns:1fr}}
        @media(max-width:520px){
            body{padding:16px 13px 34px}
            .actions .btn{flex:1 1 100%;justify-content:center}
            .titles h1{font-size:1.4rem}
            .status{order:3;width:100%;justify-content:center}
            .facts{grid-template-columns:1fr 1fr}
        }
        @media(prefers-reduced-motion:reduce){*,*::before,*::after{transition-duration:.01ms!important;animation-duration:.01ms!important}}
    </style>
</head>
<body>
<div class="wrap">
    <div class="topbar">
        <a class="back" href="admin_dashboard.php" aria-label="Back to admin dashboard" title="Back to admin dashboard">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"></path></svg>
        </a>
        <div class="titles">
            <h1>Admin Announcement</h1>
            <p>Schedule, publish, and refresh the student helper announcement.</p>
        </div>
        <span class="status <?= $e($statusClass) ?>"><?= $e($statusLabel) ?></span>
    </div>

    <?php if ($notice !== null): ?>
        <div class="notice <?= $e($notice[0]) ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <div class="layout">
        <div>
            <form class="card" method="post" action="announcement_control.php">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">

                <h2>Announcement settings</h2>
                <p class="hint">Students only see this when it is published and its schedule has been reached. <strong>Save draft</strong> keeps your changes; <strong>Publish</strong> makes it visible.</p>

                <div class="facts">
                    <div class="fact"><span>Status</span><strong><?= $e($statusLabel) ?></strong></div>
                    <div class="fact"><span>Schedule</span><strong><?= $e($publishAtLabel) ?></strong></div>
                    <div class="fact"><span>Refresh</span><strong><?= $e(ucfirst($refreshMode)) ?></strong></div>
                    <div class="fact"><span>Last update</span><strong><?= $e($updatedLabel) ?></strong></div>
                </div>

                <div class="field">
                    <label for="publish_at">Publish date and time</label>
                    <input class="input" type="datetime-local" id="publish_at" name="publish_at" value="<?= $e($publishAtValue) ?>">
                    <small>Leave empty to publish immediately when you press Publish.</small>
                </div>

                <div class="field">
                    <label for="refresh_mode">Refresh mode</label>
                    <select id="refresh_mode" name="refresh_mode">
                        <?php foreach ($refreshLabels as $value => $label): ?>
                            <option value="<?= $e($value) ?>" <?= $refreshMode === $value ? 'selected' : '' ?>><?= $e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="announcement_text">Announcement copy</label>
                    <textarea id="announcement_text" name="announcement_text" maxlength="600" placeholder="Write the announcement, or use Regenerate with AI to draft it from the current ranking."><?= $e($settings['announcement_text'] ?? '') ?></textarea>
                    <small>Maximum 600 characters. Plain text; line breaks are preserved.</small>
                </div>

                <div class="actions">
                    <button class="btn primary" type="submit" name="action" value="save">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><path d="M17 21v-8H7v8M7 3v5h8"></path></svg>
                        Save draft
                    </button>
                    <button class="btn" type="submit" name="action" value="regenerate">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 4.6L18.5 9.5l-4.6 1.9L12 16l-1.9-4.6L5.5 9.5l4.6-1.9z"></path><path d="M18 15l.9 2.1 2.1.9-2.1.9L18 21l-.9-2.1-2.1-.9 2.1-.9z"></path></svg>
                        Regenerate with AI
                    </button>
                    <?php if ($isPublished): ?>
                        <button class="btn ghost" type="submit" name="action" value="pause">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5v14M15 5v14"></path></svg>
                            Pause
                        </button>
                    <?php else: ?>
                        <button class="btn ghost" type="submit" name="action" value="publish">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12l5 5L20 7"></path></svg>
                            Publish
                        </button>
                    <?php endif; ?>
                </div>
            </form>

            <section class="card" aria-labelledby="previewTitle">
                <h2 id="previewTitle">What students will read</h2>
                <p class="hint"><?= $isLive ? 'This copy is currently live.' : 'This copy stays hidden until the announcement is live.' ?></p>
                <?php if (trim((string) ($settings['announcement_text'] ?? '')) !== ''): ?>
                    <div style="padding:14px 16px;border:1px solid var(--line);border-left:3px solid var(--accent);border-radius:0 12px 12px 0;background:var(--accent-soft);white-space:pre-line;font-size:.88rem;line-height:1.7;overflow-wrap:anywhere;"><?= $e($settings['announcement_text']) ?></div>
                <?php else: ?>
                    <div class="empty"><strong>No copy yet.</strong>Write one above or generate it with AI.</div>
                <?php endif; ?>
            </section>
        </div>

        <div>
            <section class="card" aria-labelledby="studentsTitle">
                <h2 id="studentsTitle">Top 10 students</h2>
                <p class="hint">Live ranking from confirmed points. Zero-point students are included.</p>
                <div class="rank-list">
                    <?php if ($students !== []): ?>
                        <?php foreach ($students as $index => $student): ?>
                            <?php
                            $level = ns_points_level((int) $student['points']);
                            $medal = $medals[$level['level']] ?? $medals[1];
                            ?>
                            <div class="rank-row">
                                <span class="rank-no">#<?= (int) ($index + 1) ?></span>
                                <div class="rank-who">
                                    <div class="rank-name" title="<?= $e($student['full_name']) ?>"><?= $e($student['full_name']) ?></div>
                                    <div class="rank-level">
                                        <span class="dot" style="--medal-color: <?= $e($medal[1]) ?>;"></span>
                                        Lv <?= (int) $level['level'] ?> · <?= $e($level['name']) ?> · <?= $e($medal[0]) ?>
                                    </div>
                                </div>
                                <span class="rank-pts"><?= number_format((int) $student['points']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty"><strong>No students yet.</strong>The ranking appears once students register.</div>
                    <?php endif; ?>
                </div>
            </section>

            <section class="card" aria-labelledby="notesTitle">
                <h2 id="notesTitle">Top-rated notes</h2>
                <p class="hint">Approved notes with the highest student ratings.</p>
                <div class="rank-list">
                    <?php if ($topNotes !== []): ?>
                        <?php foreach ($topNotes as $note): ?>
                            <a class="note-row" href="note_view.php?note_id=<?= (int) $note['id'] ?>">
                                <span class="rank-no">★</span>
                                <span class="note-title" title="<?= $e($note['title'] ?? '') ?>"><?= $e($note['title'] ?? '') ?></span>
                                <span class="note-score"><?= number_format((float) $note['average_rating'], 1) ?> / 5</span>
                            </a>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="empty"><strong>No rated notes yet.</strong>Ratings will surface the best notes here.</div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
</div>
<script src="../assets/dashboard-theme-body.js" defer></script>
</body>
</html>
