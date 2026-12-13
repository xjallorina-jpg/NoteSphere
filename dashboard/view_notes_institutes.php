<?php
// =========================================================
// NoteSphere - Institute Notes
// File: dashboard/view_notes_institutes.php
// =========================================================

session_name('NOTESPHERESESSID');
session_start();
require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/points.php';

if (!isset($_SESSION['user_id'], $_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: ../auth/login.php');
    exit();
}

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

function e(string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Best-effort extension for both local and remote note files. */
function noteFileExt(string $path): string
{
    $parsed = parse_url($path, PHP_URL_PATH);
    $target = is_string($parsed) && $parsed !== '' ? $parsed : $path;
    return strtolower(pathinfo($target, PATHINFO_EXTENSION));
}

/**
 * Card cover image. Real images render directly; documents get a generated
 * cover badge/title rendered by HTML/CSS. No thumbnail upload is required.
 */
function noteThumbnailUrl(array $note): string
{
    $explicit = trim((string)($note['thumbnail'] ?? ''));

    if ($explicit !== '' && function_exists('ns_media_url')) {
        return ns_media_url($explicit, '../');
    }

    $filePath = trim((string)($note['file_path'] ?? ''));
    $ext = noteFileExt($filePath);

    if (
        in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) &&
        $filePath !== '' &&
        function_exists('ns_media_url')
    ) {
        return ns_media_url($filePath, '../');
    }

    return '';
}

function noteCoverExt(array $note): string
{
    $ext = noteFileExt((string)($note['file_path'] ?? ''));

    if ($ext === '') {
        return 'TXT';
    }

    return strtoupper(substr($ext, 0, 5));
}

function notesphere_status_class(string $status): string
{
    $status = strtolower(trim((string)$status));

    return $status === 'approved'
        ? 'status-approved'
        : ($status === 'rejected' ? 'status-rejected' : 'status-pending');
}

$studentId = (int)$_SESSION['user_id'];

$institutes = [
    'ICS' => [
        'name' => 'Institute of Computing Studies',
        'description' => 'Programming, computing, and information technology notes.'
    ],
    'IBE' => [
        'name' => 'Institute of Business Education',
        'description' => 'Business, management, and entrepreneurship learning materials.'
    ],
    'ITE' => [
        'name' => 'Institute of Technical Education',
        'description' => 'Technical subjects, practical lessons, and study materials.'
    ],
];

$selectedInstitute = strtoupper(trim($_GET['institute'] ?? ''));
$search = trim($_GET['search'] ?? '');
$tab = $_GET['tab'] ?? 'browse';

if ($selectedInstitute !== '' && !isset($institutes[$selectedInstitute])) {
    http_response_code(400);
    exit('Invalid institute selection.');
}

if (!in_array($tab, ['browse', 'history'], true)) {
    $tab = 'browse';
}

if (empty($_SESSION['notesphere_csrf'])) {
    $_SESSION['notesphere_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['notesphere_csrf'];
$flash = null;

// =========================================================
// SAVE OR UPDATE RATING
// Students cannot rate their own notes.
// =========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rate') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $noteId = filter_var($_POST['note_id'] ?? null, FILTER_VALIDATE_INT);
    $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
    $institute = strtoupper(trim($_POST['institute'] ?? ''));
    $postedSearch = trim($_POST['search'] ?? '');

    $redirect = 'view_notes_institutes.php?institute=' .
        urlencode($institute) . '&tab=browse';

    if ($postedSearch !== '') {
        $redirect .= '&search=' . urlencode($postedSearch);
    }

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['notesphere_flash'] = [
            'type' => 'error',
            'message' => 'Your session token is invalid. Please refresh the page and try again.'
        ];
    } elseif (
        $noteId === false || !$noteId ||
        $rating === false || $rating < 1 || $rating > 5
    ) {
        $_SESSION['notesphere_flash'] = [
            'type' => 'error',
            'message' => 'Please click a star from 1 to 5 before submitting your rating.'
        ];
    } elseif (!isset($institutes[$institute])) {
        $_SESSION['notesphere_flash'] = [
            'type' => 'error',
            'message' => 'Invalid institute selection.'
        ];
    } else {
        try {
            $check = $conn->prepare(
                "SELECT id, user_id, title
                 FROM notes
                 WHERE id = ?
                   AND institute = ?
                   AND status = 'approved'
                   AND user_id <> ?
                 LIMIT 1"
            );

            $check->execute([$noteId, $institute, $studentId]);
            $ratedNote = $check->fetch(PDO::FETCH_ASSOC);

            if (!$ratedNote) {
                $_SESSION['notesphere_flash'] = [
                    'type' => 'error',
                    'message' => 'This note cannot be rated. You cannot rate your own note.'
                ];
            } else {
                $existing = $conn->prepare(
                    "SELECT id
                     FROM note_ratings
                     WHERE note_id = ? AND user_id = ?
                     LIMIT 1"
                );

                $existing->execute([$noteId, $studentId]);

                if ($existing->fetch()) {
                    $stmt = $conn->prepare(
                        "UPDATE note_ratings
                         SET rating = ?, updated_at = CURRENT_TIMESTAMP
                         WHERE note_id = ? AND user_id = ?"
                    );

                    $stmt->execute([$rating, $noteId, $studentId]);

                    $message = 'Your rating has been updated to ' .
                        $rating . ' star' . ($rating === 1 ? '' : 's') . '.';
                } else {
                    $stmt = $conn->prepare(
                        "INSERT INTO note_ratings
                            (note_id, user_id, rating, created_at, updated_at)
                         VALUES (?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
                    );

                    $stmt->execute([$noteId, $studentId, $rating]);

                    $message = 'Your ' . $rating .
                        '-star rating has been saved successfully.';
                }

                // The note owner earns points once per rater. Updating a rating
                // never creates a second award (unique user + ref_key).
                require_once __DIR__ . '/../includes/points.php';
                require_once __DIR__ . '/../includes/user_notifications.php';

                $ownerId = (int) $ratedNote['user_id'];
                $pointsForRating = ns_points_for_rating($rating);

                $awarded = ns_points_award(
                    $conn,
                    $ownerId,
                    $pointsForRating,
                    'Note rating: ' . $rating . ' stars',
                    'note_rating',
                    'note_rating:' . $noteId . ':' . $studentId
                );

                if ($awarded) {
                    try {
                        $conn->prepare(
                            'UPDATE note_ratings
                             SET points_awarded = 1
                             WHERE note_id = ? AND user_id = ?'
                        )->execute([$noteId, $studentId]);
                    } catch (Throwable $ignored) {
                        // The points ledger already prevents duplicate awards.
                    }

                    ns_notify_user(
                        $conn,
                        $ownerId,
                        'You earned points!',
                        'Your note "' . (string) $ratedNote['title'] . '" received a ' .
                            $rating . '-star rating. +' . $pointsForRating .
                            ' points were added to your progress.',
                        'points',
                        'note-rating-' . $noteId,
                        '/NoteSphere/dashboard/student_home.php'
                    );
                }

                $_SESSION['notesphere_flash'] = [
                    'type' => 'success',
                    'message' => $message
                ];
            }
        } catch (PDOException $exception) {
            error_log('NoteSphere rating error: ' . $exception->getMessage());

            $_SESSION['notesphere_flash'] = [
                'type' => 'error',
                'message' => 'Unable to save your rating. Please check the PHP error log.'
            ];
        }
    }

    if (!headers_sent()) {
        header('Location: ' . $redirect);
    } else {
        // Safety net: never leave the student on a blank screen if a stray
        // newline was echoed before the redirect.
        echo '<script>window.location.replace(' . json_encode($redirect) . ');</script>';
    }

    exit();
}

if (!empty($_SESSION['notesphere_flash'])) {
    $flash = $_SESSION['notesphere_flash'];
    unset($_SESSION['notesphere_flash']);
}

// =========================================================
// LOAD NOTES AND UPLOAD HISTORY
// =========================================================

$notes = [];
$history = [];
$noteCount = 0;
$historyPointsByNote = [];
$historyPoints = 0;
$historyLevel = ns_points_level(0);
$historyRatingTotal = 0;
$historyPointTotal = 0;
$historyFreshRatings = 0;
$historyStatusCounts = ['all' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0];
$historyStatus = 'all';
$historyVisible = [];

if ($selectedInstitute !== '') {
    try {
        if ($tab === 'browse') {
            $sql = "
                SELECT
                    n.id,
                    n.user_id,
                    n.title,
                    n.description,
                    n.institute,
                    n.file_path,
                    n.thumbnail,
                    n.created_at,
                    u.full_name AS uploader_name,
                    COALESCE(AVG(r.rating), 0) AS average_rating,
                    COUNT(r.rating) AS rating_count,
                    MAX(
                        CASE
                            WHEN r.user_id = ? THEN r.rating
                            ELSE NULL
                        END
                    ) AS my_rating
                FROM notes n
                LEFT JOIN users u
                    ON u.user_id = n.user_id
                LEFT JOIN note_ratings r
                    ON r.note_id = n.id
                WHERE n.status = 'approved'
                  AND n.institute = ?
            ";

            $params = [$studentId, $selectedInstitute];

            if ($search !== '') {
                $sql .= " AND (n.title LIKE ? OR n.description LIKE ?)";
                $term = '%' . $search . '%';
                $params[] = $term;
                $params[] = $term;
            }

            $sql .= "
                GROUP BY
                    n.id,
                    n.user_id,
                    n.title,
                    n.description,
                    n.institute,
                    n.file_path,
                    n.thumbnail,
                    n.created_at,
                    u.full_name
                ORDER BY n.created_at DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $notes = $stmt->fetchAll();
            $noteCount = count($notes);
        }

        $historyStmt = $conn->prepare(
            "SELECT
                n.id,
                n.title,
                n.description,
                n.institute,
                n.status,
                n.created_at,
                n.file_path,
                n.thumbnail,
                n.ai_status,
                n.ai_reason,
                COALESCE(r.rating_count, 0) AS rating_count,
                COALESCE(r.average_rating, 0) AS average_rating,
                r.last_rated_at
             FROM notes n
             LEFT JOIN (
                SELECT note_id,
                       COUNT(*) AS rating_count,
                       AVG(rating) AS average_rating,
                       MAX(created_at) AS last_rated_at
                FROM note_ratings
                GROUP BY note_id
             ) r ON r.note_id = n.id
             WHERE n.user_id = ?
               AND n.institute = ?
             ORDER BY n.created_at DESC"
        );

        $historyStmt->execute([$studentId, $selectedInstitute]);
        $history = $historyStmt->fetchAll();

        // Points earned per uploaded note (one entry per rater in the ledger).
        $historyPointsByNote = [];
        try {
            $pointsStmt = $conn->prepare(
                "SELECT ref_key, points
                 FROM points_history
                 WHERE user_id = ? AND ref_type = 'note_rating'"
            );
            $pointsStmt->execute([$studentId]);

            foreach ($pointsStmt->fetchAll() as $ledgerRow) {
                $parts = explode(':', (string) $ledgerRow['ref_key']);

                if (count($parts) === 3 && $parts[0] === 'note_rating') {
                    $ledgerNoteId = (int) $parts[1];
                    $historyPointsByNote[$ledgerNoteId] =
                        ($historyPointsByNote[$ledgerNoteId] ?? 0) + (int) $ledgerRow['points'];
                }
            }
        } catch (Throwable $ledgerError) {
            // The ledger may not exist yet; history still renders.
        }

        require_once __DIR__ . '/../includes/points.php';
        $historyPoints = ns_points_get($conn, $studentId);
        $historyLevel = ns_points_level($historyPoints);
        $historyRatingTotal = 0;
        $historyPointTotal = 0;
        $historyFreshRatings = 0;

        foreach ($history as $historyRow) {
            $historyRatingTotal += (int) $historyRow['rating_count'];
            $historyPointTotal += $historyPointsByNote[(int) $historyRow['id']] ?? 0;

            if (
                !empty($historyRow['last_rated_at'])
                && strtotime((string) $historyRow['last_rated_at']) >= time() - (7 * 86400)
            ) {
                $historyFreshRatings++;
            }
        }

        // Keep each upload in its own bucket: approved, pending, or rejected.
        $historyStatusCounts = [
            'all' => count($history),
            'approved' => 0,
            'pending' => 0,
            'rejected' => 0
        ];

        foreach ($history as $historyRow) {
            $historyRowStatus = strtolower(trim((string) $historyRow['status']));

            if (isset($historyStatusCounts[$historyRowStatus]) && $historyRowStatus !== 'all') {
                $historyStatusCounts[$historyRowStatus]++;
            }
        }

        $historyStatus = strtolower(trim((string) ($_GET['hstatus'] ?? 'all')));

        if (!isset($historyStatusCounts[$historyStatus])) {
            $historyStatus = 'all';
        }

        $historyVisible = $historyStatus === 'all'
            ? $history
            : array_values(array_filter(
                $history,
                static function (array $historyRow) use ($historyStatus): bool {
                    return strtolower(trim((string) $historyRow['status'])) === $historyStatus;
                }
            ));

    } catch (PDOException $exception) {
        error_log('NoteSphere notes loading error: ' . $exception->getMessage());

        $flash = [
            'type' => 'error',
            'message' => 'Unable to load notes. Please check the database columns and PHP error log.'
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#0b0718" id="themeColor">

<title><?= $selectedInstitute ? e($selectedInstitute . ' Notes') : 'Choose Institute' ?> | NoteSphere</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="../assets/display-settings-head.js"></script>
<script>
(function () {
    try {
        var theme = document.documentElement.getAttribute('data-theme') || 'light';
        var light = theme === 'light';
        document.documentElement.classList.toggle('light-mode', light);
        document.documentElement.classList.toggle('dark-mode', !light);
        var meta = document.getElementById('themeColor');
        if (meta) meta.setAttribute('content', light ? '#f8f5ff' : '#0b0718');
    } catch (error) {}
})();
</script>

<style>
:root {
    color-scheme: dark;
    --accent: #a855f7;
    --accent-soft: rgba(168,85,247,.11);
    --text: #eff3f8;
    --muted: #a8b2c1;
    --border: rgba(148,163,184,.18);
    --card: rgba(12,14,14,.88);
    --panel: rgba(12,14,14,.66);
    --field: rgba(7,9,9,.72);
    --shadow: 0 18px 48px rgba(0,0,0,.20);
    --close-bg: rgba(12,14,14,.90);
    --surface-hover: rgba(168,85,247,.07);
    --overlay-start: rgba(7,10,9,.82);
    --overlay-end: rgba(7,10,9,.91);
}

html.light-mode,
html[data-theme="light"] {
    color-scheme: light;
    --accent: #233961;
    --accent-soft: rgba(35,57,97,.09);
    --text: #000000;
    --muted: #000000;
    --border: rgba(15,23,42,.12);
    --card: rgba(255,255,255,.94);
    --panel: rgba(255,255,255,.80);
    --field: rgba(255,255,255,.94);
    --shadow: 0 18px 45px rgba(15,23,42,.075);
    --close-bg: rgba(255,255,255,.95);
    --surface-hover: rgba(35,57,97,.055);
    
    --overlay-end: rgba(255,255,255,.88);
}

* { box-sizing: border-box; }

html {
    min-height: 100%;
    background: #080808;
    scroll-behavior: smooth;
}

html.light-mode,
html[data-theme="light"] { background: #fff; }

body {
    min-height: 100vh;
    margin: 0;
    position: relative;
    isolation: isolate;
    overflow-x: hidden;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 13px;
    color: var(--text);
    background: transparent;
    transition: color .22s ease;
}

body::before {
    content: none;
}

a { color: inherit; text-decoration: none; }
button, input, select { font: inherit; }
button, a { -webkit-tap-highlight-color: transparent; }

button:focus-visible,
a:focus-visible,
input:focus-visible,
select:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 3px;
}

.close-button {
    position: fixed;
    top: 17px;
    right: 20px;
    z-index: 100;
    width: 41px;
    height: 41px;
    display: grid;
    place-items: center;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--close-bg);
    color: var(--text);
    font: 27px/1 Arial, sans-serif;
    box-shadow: var(--shadow);
    backdrop-filter: blur(14px);
    transition: color .2s, border-color .2s, background .2s;
}

.close-button:hover {
    color: var(--accent);
    border-color: var(--accent);
    background: var(--accent-soft);
}

.page {
    width: min(1080px, calc(100% - 40px));
    margin: 0 auto;
    padding: 76px 0 32px;
}

.hero {
    max-width: 700px;
    margin: 0 auto 30px;
    text-align: center;
}

.eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
    padding: 7px 12px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: var(--accent-soft);
    color: var(--accent);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.15px;
    text-transform: uppercase;
}

.eyebrow-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--accent);
    box-shadow: 0 0 12px var(--accent);
}

h1 {
    margin: 0 0 12px;
    color: var(--text);
    font-size: clamp(30px, 4.2vw, 44px);
    font-weight: 800;
    letter-spacing: -1.7px;
    line-height: 1.15;
}

h1 span { color: var(--accent); }

.hero p {
    max-width: 580px;
    margin: 0 auto;
    color: var(--muted);
    font-size: 12.5px;
    line-height: 1.85;
}

.section-heading {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 14px;
    margin-bottom: 16px;
}

.section-heading h2 {
    margin: 0 0 5px;
    font-size: 19px;
    letter-spacing: -.45px;
    font-weight: 800;
}

.section-heading p {
    margin: 0;
    color: var(--muted);
    font-size: 11.5px;
    line-height: 1.7;
}

.institute-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 17px;
}

.institute-card {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 240px;
    padding: 24px 22px 20px;
    border: 1px solid var(--border);
    border-radius: 20px;
    background: var(--card);
    color: var(--text);
    box-shadow: 0 8px 24px rgba(0,0,0,.08);
    backdrop-filter: blur(14px);
    transition: transform .22s, border-color .22s, background .22s, box-shadow .22s;
}
.institute-card:hover {
    transform: translateY(-6px);
    border-color: var(--accent);
    box-shadow: 0 14px 32px rgba(0,0,0,.12);
}

.institute-icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    flex: 0 0 auto;
    margin-bottom: 16px;
    border: 1px solid var(--border);
    border-radius: 13px;
    background: var(--accent-soft);
    color: var(--accent);
}

.institute-icon svg {
    width: 23px;
    height: 23px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.institute-code {
    margin-bottom: 6px;
    color: var(--accent);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.6px;
}

.institute-name {
    margin-bottom: 8px;
    font-size: 14px;
    font-weight: 800;
    line-height: 1.5;
}

.institute-description {
    margin: 0 0 16px;
    color: var(--muted);
    font-size: 11.5px;
    line-height: 1.8;
}

.card-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: auto;
    padding-top: 13px;
    border-top: 1px solid var(--border);
}

.explore-label { font-size: 11px; font-weight: 800; }

.arrow {
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    border-radius: 9px;
    background: var(--accent-soft);
    color: var(--accent);
    font-size: 17px;
    transition: transform .2s;
}

.institute-card:hover .arrow { transform: translateX(3px); }

.content-panel {
    padding: 20px;
    border: 1px solid var(--border);
    border-radius: 17px;
    background: var(--panel);
    box-shadow: var(--shadow);
    backdrop-filter: blur(14px);
}

.toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 17px;
}

.toolbar-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
}

.institute-label {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
}

.institute-label .institute-icon {
    width: 40px;
    height: 40px;
    margin: 0;
}

.institute-label h2 {
    margin: 0 0 3px;
    font-size: 15px;
    font-weight: 800;
}

.institute-label p {
    margin: 0;
    color: var(--muted);
    font-size: 10.5px;
    line-height: 1.6;
}

.text-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 35px;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 9px;
    background: var(--card);
    color: var(--text);
    font-size: 10.5px;
    font-weight: 700;
    transition: color .2s, border-color .2s, background .2s;
}

.text-link:hover {
    color: var(--accent);
    border-color: var(--accent);
    background: var(--surface-hover);
}

.tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    width: fit-content;
    max-width: 100%;
    margin: 0 0 15px;
    padding: 4px;
    border: 1px solid var(--border);
    border-radius: 11px;
    background: var(--card);
}

.tab {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 9px 13px;
    border-radius: 8px;
    color: var(--muted);
    font-size: 10.5px;
    font-weight: 800;
    transition: background .2s, color .2s;
}

.tab:hover { color: var(--accent); }
.tab.active { background: var(--accent-soft); color: var(--accent); }

.search-form {
    display: flex;
    gap: 8px;
    margin-bottom: 19px;
}

.search-input {
    width: 100%;
    min-width: 0;
    height: 40px;
    padding: 0 13px;
    border: 1px solid var(--border);
    border-radius: 10px;
    outline: none;
    background: var(--field);
    color: var(--text);
    font-size: 11.5px;
    transition: border-color .2s, box-shadow .2s;
}

.search-input::placeholder { color: var(--muted); opacity: .8; }

.search-input:focus {
    border-color: var(--accent);
    box-shadow: 0 0 0 3px var(--accent-soft);
}

.primary-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 39px;
    padding: 0 15px;
    border: 1px solid var(--accent);
    border-radius: 9px;
    background: var(--accent);
    color: #07150a;
    font-size: 10.5px;
    font-weight: 800;
    white-space: nowrap;
    cursor: pointer;
    transition: filter .2s, transform .2s;
}

html.light-mode .primary-button, html[data-theme="light"] .primary-button { color: #fff; }
.primary-button:hover { filter: brightness(.94); }
.primary-button:active { transform: scale(.98); }

.notes-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
}

.note-card {
    display: flex;
    flex-direction: column;
    min-width: 0;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--card);
    transition: border-color .2s, transform .2s, background .2s;
}

.note-card:hover {
    border-color: var(--accent);
    transform: translateY(-2px);
}

.note-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 8px;
}

.note-title {
    min-width: 0;
    margin: 0;
    overflow-wrap: anywhere;
    font-size: 12px;
    line-height: 1.45;
    font-weight: 800;
}

.file-badge {
    flex: 0 0 auto;
    padding: 5px 7px;
    border: 1px solid var(--border);
    border-radius: 7px;
    background: var(--accent-soft);
    color: var(--accent);
    font-size: 9px;
    font-weight: 800;
    text-transform: uppercase;
}

/* =========================================================
   NOTE COVER / THUMBNAIL
========================================================= */

.note-thumbnail-wrap {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: -4px -4px 12px;
    border: 1px solid var(--border);
    border-radius: 11px;
    overflow: hidden;
    background:
        radial-gradient(120% 120% at 50% 0%, rgba(168, 85, 247, .12), transparent 62%),
        var(--card);
    aspect-ratio: 16 / 9;
    text-decoration: none;
}

.note-thumbnail-wrap img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
}

.note-cover {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 9px;
    width: 100%;
    height: 100%;
    padding: 14px;
    background:
        linear-gradient(135deg, var(--accent-soft), rgba(139, 92, 246, .06)),
        var(--card);
    color: var(--text);
    text-align: center;
}

.note-cover[hidden] {
    display: none !important;
}

.note-cover-icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 1px solid rgba(168, 85, 247, .28);
    border-radius: 12px;
    background: rgba(168, 85, 247, .14);
    color: var(--accent);
}

.note-cover-icon svg {
    width: 24px;
    height: 24px;
}

.note-cover-badge {
    padding: 3px 8px;
    border-radius: 6px;
    background: var(--gradient);
    color: #ffffff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .04em;
}

.note-cover-title {
    overflow: hidden;
    max-width: 100%;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.35;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
}

.note-pdf-canvas {
    max-width: 100%;
    max-height: 100%;
    border-radius: 4px;
    background: #ffffff;
    box-shadow: 0 2px 10px rgba(0, 0, 0, .18);
}

.note-pdf-canvas[hidden] {
    display: none !important;
}

/* =========================================================
   NOTE CARD HEADER
========================================================= */

.note-top-right {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    flex: 0 0 auto;
}

.note-description {
    margin: 0 0 9px;
    color: var(--muted);
    font-size: 10px;
    line-height: 1.55;
    overflow-wrap: anywhere;
    white-space: pre-line;
    display: -webkit-box;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.note-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 12px;
    margin-bottom: 11px;
    color: var(--muted);
    font-size: 10px;
}

.rating-line {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: auto;
    padding: 10px 0;
    border-top: 1px solid var(--border);
    color: var(--muted);
    font-size: 10.5px;
}

.rating-line strong { color: var(--text); }

.stars {
    color: #f5b82e;
    font-size: 14px;
    letter-spacing: 1px;
    white-space: nowrap;
}

/* =========================================================
   CLICKABLE STAR RATING
========================================================= */

.rating-form {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 9px;
    padding-top: 10px;
}

.rating-prompt {
    color: var(--text);
    font-size: 10.5px;
}

.star-picker {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    direction: ltr;
}

.star-choice {
    position: relative;
    display: inline-grid;
    place-items: center;
    width: 35px;
    height: 38px;
    border: 1px solid transparent;
    border-radius: 9px;
    cursor: pointer;
    user-select: none;
    transition: background .18s, transform .18s, border-color .18s;
}

.star-choice input {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}

.star-choice span {
    display: block;
    color: #87909d;
    font-size: 27px;
    line-height: 1;
    pointer-events: none;
    transition: color .18s, transform .18s;
}

.star-choice:hover {
    background: rgba(245,184,46,.10);
    transform: translateY(-2px);
}

.star-choice:hover span,
.star-choice.selected span,
.star-choice.preview span {
    color: #f5b82e;
}

.star-choice input:focus-visible + span {
    outline: 2px solid var(--accent);
    outline-offset: 3px;
    border-radius: 3px;
}

.rating-hint {
    color: var(--muted);
    font-size: 10px;
    line-height: 1.6;
}

.rating-form .small-button {
    min-height: 34px;
    padding: 0 12px;
    font-size: 10px;
}

.note-actions {
    display: flex;
    gap: 8px;
    margin-top: 11px;
}

.note-actions .primary-button {
    width: 100%;
    min-height: 36px;
}

.empty-state {
    grid-column: 1 / -1;
    padding: 36px 18px;
    border: 1px dashed var(--border);
    border-radius: 13px;
    background: var(--card);
    text-align: center;
}

.empty-state strong {
    display: block;
    margin-bottom: 7px;
    font-size: 13px;
}

.empty-state p {
    margin: 0;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.8;
}

.history-list { display: grid; gap: 9px; }

.history-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 10px;
}

.history-filter {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 10px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: var(--card);
    color: var(--muted);
    font-size: .6rem;
    font-weight: 800;
    letter-spacing: .03em;
    text-decoration: none;
    transition: border-color .18s, background .18s, color .18s;
}

.history-filter span {
    min-width: 15px;
    padding: 0 4px;
    border-radius: 999px;
    background: rgba(148, 163, 184, .16);
    font-size: .52rem;
    line-height: 1.6;
    text-align: center;
}

.history-filter:hover { border-color: var(--accent); color: var(--accent); }
.history-filter.active { border-color: var(--accent); background: var(--accent-soft); color: var(--accent); }
.history-filter.active span { background: var(--accent-soft); }

.tab-dot {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 16px;
    height: 16px;
    margin-left: 5px;
    padding: 0 4px;
    border-radius: 999px;
    background: linear-gradient(135deg, #a855f7, #6366f1);
    color: #ffffff;
    font-size: 8.5px;
    font-weight: 800;
    line-height: 1;
    box-shadow: 0 0 10px rgba(168, 85, 247, .45);
}

/* ---------- Creator dashboard (upload history) ---------- */

.history-hero {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 11px;
    padding: 16px;
    border: 1px solid var(--border);
    border-radius: 16px;
    background:
        radial-gradient(120% 150% at 0% 0%, var(--accent-soft), transparent 55%),
        var(--card);
    overflow: hidden;
}

.history-hero::after {
    content: "";
    position: absolute;
    right: -50px;
    bottom: -70px;
    width: 170px;
    height: 170px;
    border-radius: 50%;
    background: radial-gradient(circle, var(--accent-soft), transparent 70%);
    pointer-events: none;
}

.history-eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 6px;
    color: var(--accent);
    font-size: 8.5px;
    font-weight: 800;
    letter-spacing: .14em;
    text-transform: uppercase;
}

.history-eyebrow svg { width: 12px; height: 12px; }

.history-hero h2 { margin: 0 0 4px; font-size: 16px; letter-spacing: -.01em; }
.history-hero p { margin: 0; color: var(--muted); font-size: 10.5px; line-height: 1.6; }

.history-level {
    position: relative;
    z-index: 1;
    flex: 0 0 auto;
    min-width: 168px;
    text-align: right;
}

.history-level strong { display: block; font-size: 11.5px; }
.history-level span { color: var(--muted); font-size: 9px; }

.history-level-track {
    margin-top: 7px;
    height: 6px;
    border-radius: 999px;
    background: rgba(148, 163, 184, .20);
    overflow: hidden;
}

.history-level-fill {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: linear-gradient(90deg, #a855f7, #6366f1);
    box-shadow: 0 0 12px rgba(168, 85, 247, .55);
    transition: width .5s ease;
}

.history-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 9px;
    margin-bottom: 11px;
}

.hist-stat {
    position: relative;
    padding: 11px 13px 11px 15px;
    border: 1px solid var(--border);
    border-radius: 13px;
    background: var(--card);
    overflow: hidden;
}

.hist-stat::before {
    content: "";
    position: absolute;
    inset: 10px auto 10px 0;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: linear-gradient(180deg, #a855f7, #6366f1);
}

.hist-stat .hist-label {
    display: block;
    color: var(--muted);
    font-size: 8px;
    font-weight: 800;
    letter-spacing: .09em;
    text-transform: uppercase;
}

.hist-stat strong {
    display: block;
    margin-top: 3px;
    font-size: 18px;
    line-height: 1.1;
    letter-spacing: -.03em;
}

.hist-stat .hist-sub { display: block; margin-top: 2px; color: var(--muted); font-size: 8.5px; }

.history-item {
    position: relative;
    display: grid;
    grid-template-columns: 78px minmax(0, 1fr) auto;
    gap: 8px 12px;
    padding: 13px 14px;
    border: 1px solid var(--border);
    border-radius: 14px;
    background: var(--card);
    transition: border-color .2s, transform .2s, box-shadow .2s;
}

.history-thumb {
    grid-row: 1;
    align-self: start;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 78px;
    aspect-ratio: 4 / 3;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card-bg);
    overflow: hidden;
    text-decoration: none;
}

.history-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.history-cover {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 5px;
    width: 100%;
    height: 100%;
    padding: 6px;
    background:
        linear-gradient(135deg, var(--neon-glow), transparent 70%),
        var(--card-bg);
    color: var(--neon);
    text-align: center;
}

.history-cover[hidden] { display: none !important; }
.history-cover svg { width: 22px; height: 22px; }
.history-cover .note-cover-badge { padding: 2px 6px; border-radius: 5px; background: var(--gradient, var(--neon)); color: #ffffff; font-size: 7.5px; font-weight: 800; letter-spacing: .04em; }

.history-body { min-width: 0; }

.history-reason {
    grid-column: 1 / -1;
    display: flex;
    flex-wrap: wrap;
    gap: 4px 6px;
    padding: 7px 10px;
    border: 1px solid var(--border);
    border-radius: 9px;
    background: var(--neon-glow);
    color: var(--sub-text);
    font-size: .58rem;
    line-height: 1.55;
}

.history-reason strong { flex: 0 0 auto; color: var(--text); }

.history-reason.is-rejected {
    border-color: rgba(239, 68, 68, .35);
    background: rgba(239, 68, 68, .08);
    color: #ef4444;
}

.history-reason.is-pending {
    border-color: rgba(245, 158, 11, .32);
    background: rgba(245, 158, 11, .08);
    color: #d99b13;
}

.history-item:hover {
    border-color: var(--accent);
    transform: translateY(-1px);
    box-shadow: 0 10px 26px rgba(0, 0, 0, .12);
}

.history-item.is-rated { border-color: rgba(168, 85, 247, .34); }

.history-item.is-rated::before {
    content: "";
    position: absolute;
    inset: 12px auto 12px 0;
    width: 2px;
    border-radius: 0 2px 2px 0;
    background: linear-gradient(180deg, #a855f7, #6366f1);
}

.history-title-row {
    display: flex;
    align-items: center;
    gap: 7px;
    flex-wrap: wrap;
    min-width: 0;
}

.history-title-row h3 {
    margin: 0;
    font-size: 11.5px;
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.history-meta {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: 3px;
    color: var(--muted);
    font-size: 9px;
    line-height: 1.5;
}

.history-new {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 7px;
    border-radius: 999px;
    background: rgba(16, 185, 129, .14);
    color: #10b981;
    font-size: 7.5px;
    font-weight: 800;
    letter-spacing: .06em;
    text-transform: uppercase;
    white-space: nowrap;
}

.history-new::before {
    content: "";
    width: 4px;
    height: 4px;
    border-radius: 50%;
    background: currentColor;
    box-shadow: 0 0 6px currentColor;
}

.history-rating {
    grid-column: 1 / -1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 7px;
    padding-top: 9px;
    border-top: 1px dashed var(--border);
}

.history-rating-left { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; min-width: 0; }

.history-stars {
    color: #f5b301;
    font-size: 12px;
    letter-spacing: 1.5px;
    line-height: 1;
}

.history-rating-note { color: var(--muted); font-size: 9px; }

.history-points {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 9px;
    border: 1px solid rgba(168, 85, 247, .28);
    border-radius: 999px;
    background: var(--accent-soft);
    color: var(--accent);
    font-size: 9px;
    font-weight: 800;
    white-space: nowrap;
}

.history-points svg { width: 10px; height: 10px; }

.history-points.is-empty {
    border-color: var(--border);
    background: transparent;
    color: var(--muted);
    font-weight: 600;
}

.status {
    flex: 0 0 auto;
    padding: 5px 9px;
    border-radius: 999px;
    font-size: 9px;
    font-weight: 800;
    text-transform: capitalize;
}

.status-approved { background: rgba(16,185,129,.13); color: #a855f7; }
.status-pending { background: rgba(245,158,11,.14); color: #d99b13; }
.status-rejected { background: rgba(239,68,68,.13); color: #ef4444; }

.bottom-note {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    margin-top: 19px;
    padding: 13px 16px;
    border: 1px solid var(--border);
    border-radius: 11px;
    background: var(--panel);
    color: var(--muted);
    font-size: 10.5px;
    line-height: 1.7;
    text-align: center;
    backdrop-filter: blur(12px);
}

.bottom-note span:first-child {
    color: var(--accent);
    font-size: 15px;
    font-weight: 800;
}

.swal2-popup {
    border: 1px solid var(--border) !important;
    border-radius: 16px !important;
    font-family: 'Plus Jakarta Sans', sans-serif !important;
}

.swal2-title { font-family: 'Plus Jakarta Sans', sans-serif !important; }
.swal2-confirm { box-shadow: none !important; }

@media (max-width: 940px) {
    .notes-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

@media (max-width: 560px) {
    .tabs { width: 100%; }
    .tab { flex: 1 1 auto; padding-left: 8px; padding-right: 8px; }
}

@media (max-width: 760px) {
    .page {
        width: calc(100% - 30px);
        padding-top: 73px;
    }

    .institute-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .institute-card { min-height: 218px; padding: 17px 15px 14px; }
    .notes-grid { grid-template-columns: 1fr; }
    .content-panel { padding: 15px; }
    .hero { margin-bottom: 25px; }
}

@media (max-width: 480px) {
    .close-button {
        top: 11px;
        right: 12px;
        width: 36px;
        height: 36px;
    }

    .page {
        width: calc(100% - 24px);
        padding-top: 63px;
        padding-bottom: 22px;
    }

    .hero h1 { font-size: 31px; letter-spacing: -1.2px; }
    .hero p { font-size: 11.5px; }
    .institute-grid { grid-template-columns: 1fr; }
    .institute-card { min-height: 0; }
    .section-heading h2 { font-size: 17px; }
    .content-panel { padding: 12px; }
    .toolbar { align-items: flex-start; }
    .toolbar-actions { width: 100%; justify-content: flex-start; }

    .search-form {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        gap: 7px;
    }

    .search-form .search-input { grid-column: 1 / -1; }
    .search-form .primary-button,
    .search-form .text-link { min-height: 37px; }

    .history-item { align-items: flex-start; grid-template-columns: 58px minmax(0, 1fr); gap: 7px 9px; }
    .history-item > .status { grid-column: 2; justify-self: start; }
    .history-thumb { width: 58px; }
    .rating-form { align-items: flex-start; }
    .star-choice { width: 34px; }
    .bottom-note { justify-content: flex-start; text-align: left; }
}

@media (prefers-reduced-motion: reduce) {
    *,
    *::before,
    *::after {
        scroll-behavior: auto !important;
        transition-duration: .01ms !important;
        animation-duration: .01ms !important;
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

    <style>
        /* Aligned with the NoteSphere dashboard / landing page */
        :root,html.light-mode,html.dark-mode,html[data-theme="light"],html[data-theme="dark"]{
            --accent:#a855f7;
            --accent-soft:rgba(168,85,247,.14);
            --surface-hover:rgba(168,85,247,.08);
        }
        html.light-mode, html[data-theme="light"]{--accent:#a855f7;--accent-soft:rgba(168,85,247,.1);--surface-hover:rgba(168,85,247,.06)}

        .ns-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ns-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--border) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--border) 0 1px,transparent 1px 36px);opacity:.4;mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .ns-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:nsFloat 10s ease-in-out infinite}
        .ns-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .ns-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .ns-ambient .b3{width:300px;height:300px;background:#a855f7;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes nsFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        .page{position:relative;z-index:1}
        .close-button{background:var(--panel-solid)!important;border-color:rgba(168,85,247,.35)!important}
        .close-button:hover{background:rgba(168,85,247,.14)!important;border-color:var(--accent)!important;transform:scale(1.05)}

        .hero h1{font-size:clamp(2.1rem,5vw,3.4rem)!important;letter-spacing:-.05em;line-height:1.05;font-weight:800!important}
        .hero h1 span{background:var(--gradient)!important;-webkit-background-clip:text!important;background-clip:text!important;color:transparent!important}
        .hero p{color:var(--muted)!important;line-height:1.75}
        .eyebrow-dot{background:var(--pink)!important;box-shadow:0 0 0 4px rgba(168,85,247,.14)!important}

        .content-panel{
            background:radial-gradient(circle at 50% 0%,rgba(168,85,247,.1),transparent 55%),var(--panel)!important;
            border:1px solid var(--line)!important;border-radius:24px!important;
            box-shadow:0 24px 60px rgba(17,24,39,.45)!important;backdrop-filter:blur(16px);
        }
        .toolbar,.section-heading h2{color:var(--text)!important}
        .primary-button{
            background:var(--gradient)!important;color:#ffffff!important;border:0!important;
            border-radius:11px!important;font-weight:800!important;box-shadow:0 12px 30px var(--glow);
        }
        .primary-button:hover{filter:brightness(1.08);transform:translateY(-2px)}

        .tabs{background:rgba(255,255,255,.04)!important;border:1px solid var(--line)!important;border-radius:12px!important;padding:4px!important}
        .tab{border-radius:9px!important;font-weight:700!important}
        .tab.active{background:var(--gradient)!important;color:#ffffff!important;box-shadow:0 8px 22px var(--glow)}

        .search-input{background:rgba(255,255,255,.05)!important;border:1px solid var(--line-strong)!important;color:var(--text)!important;border-radius:11px!important}
        html.light-mode .search-input, html[data-theme="light"] .search-input{background:rgba(255,255,255,.9)!important}
        input::placeholder{color:var(--muted)!important}

        .notes-grid{gap:10px!important}
        .note-card{
            background:rgba(255,255,255,.04)!important;border:1px solid var(--line)!important;
            border-radius:12px!important;backdrop-filter:blur(14px);
            transition:transform .25s ease,border-color .25s ease,box-shadow .25s ease!important;
        }
        .note-card:hover{
            transform:translateY(-4px)!important;border-color:rgba(168,85,247,.5)!important;
            box-shadow:0 18px 44px rgba(168,85,247,.16)!important;
        }
        .note-title{color:var(--text)!important;font-weight:800!important}
        .note-description,.note-meta{color:var(--muted)!important}
        .status{border-radius:999px!important;font-weight:700!important}
        .status-approved{background:rgba(76,201,255,.13)!important;color:#a855f7!important}
        .status-pending{background:rgba(168,85,247,.14)!important;color:#a855f7!important}
        .bottom-note{background:rgba(168,85,247,.08)!important;border:1px solid rgba(168,85,247,.25)!important;border-radius:14px!important;color:var(--muted-strong)!important}

        @media (prefers-reduced-motion:reduce){.ns-ambient .blob{animation:none}}
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body>

<div class="ns-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

<a class="back-btn"
   href="view_notes.php"
   aria-label="Back to view notes"
   title="Back to Dashboard">&times;</a>

<main class="page">

<?php if ($selectedInstitute === ''): ?>

    <section class="hero">
        <div class="eyebrow">
            <span class="eyebrow-dot"></span>
            Your Academic Library
        </div>

        <h1>Find Notes.<br>Learn <span>Better.</span></h1>

        <p>
            Browse shared academic notes by institute.
            Choose your institute to find learning materials relevant to your subjects.
        </p>
    </section>

    <section>
        <div class="section-heading">
            <div>
                <h2>Choose Your Institute</h2>
                <p>Select an institute to explore its approved notes.</p>
            </div>
        </div>

        <div class="institute-grid">
        <?php foreach ($institutes as $code => $institute): ?>
            <a class="institute-card"
               href="view_notes_institutes.php?institute=<?= e($code) ?>">

                <div class="institute-icon">
                    <?php if ($code === 'ICS'): ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <polyline points="8 17 3 12 8 7"></polyline>
                            <polyline points="16 7 21 12 16 17"></polyline>
                            <line x1="14" y1="4" x2="10" y2="20"></line>
                        </svg>
                    <?php elseif ($code === 'IBE'): ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <rect x="3" y="7" width="18" height="13" rx="2"></rect>
                            <path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <path d="M3 12h18"></path>
                            <path d="M10 12v2h4v-2"></path>
                        </svg>
                    <?php else: ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                            <path d="M8 7h8"></path>
                            <path d="M8 11h8"></path>
                        </svg>
                    <?php endif; ?>
                </div>

                <div class="institute-code"><?= e($code) ?></div>
                <div class="institute-name"><?= e($institute['name']) ?></div>
                <p class="institute-description"><?= e($institute['description']) ?></p>

                <div class="card-footer">
                    <span class="explore-label">Explore Notes</span>
                    <span class="arrow" aria-hidden="true">→</span>
                </div>
            </a>
        <?php endforeach; ?>
        </div>
    </section>

<?php else: ?>

    <section class="hero">
        <div class="eyebrow">
            <span class="eyebrow-dot"></span>
            Academic Library
        </div>

        <h1><?= e($selectedInstitute) ?> <span>Notes</span></h1>
        <p><?= e($institutes[$selectedInstitute]['description']) ?></p>
    </section>

    <section class="content-panel">
        <div class="toolbar">
            <div class="institute-label">
                <div class="institute-icon">
                    <?php if ($selectedInstitute === 'ICS'): ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <polyline points="8 17 3 12 8 7"></polyline>
                            <polyline points="16 7 21 12 16 17"></polyline>
                            <line x1="14" y1="4" x2="10" y2="20"></line>
                        </svg>
                    <?php elseif ($selectedInstitute === 'IBE'): ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <rect x="3" y="7" width="18" height="13" rx="2"></rect>
                            <path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <path d="M3 12h18"></path>
                        </svg>
                    <?php else: ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                        </svg>
                    <?php endif; ?>
                </div>

                <div>
                    <h2><?= e($selectedInstitute) ?> Learning Materials</h2>
                    <p><?= e($institutes[$selectedInstitute]['name']) ?></p>
                </div>
            </div>

            <div class="toolbar-actions">
                <a class="primary-button"
                   href="upload_notes.php?institute=<?= e($selectedInstitute) ?>">
                    + Upload Note
                </a>
            </div>
        </div>

        <nav class="tabs" aria-label="Notes navigation">
            <a class="tab <?= $tab === 'browse' ? 'active' : '' ?>"
               href="?institute=<?= e($selectedInstitute) ?>&amp;tab=browse">
                Browse Notes
            </a>

            <a class="tab <?= $tab === 'history' ? 'active' : '' ?>"
               href="?institute=<?= e($selectedInstitute) ?>&amp;tab=history">
                My Upload History
                <?php if ($historyFreshRatings > 0): ?>
                    <span class="tab-dot" aria-label="<?= (int) $historyFreshRatings ?> note(s) with new ratings"><?= (int) $historyFreshRatings ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <?php if ($tab === 'browse'): ?>

            <form class="search-form" method="GET" action="view_notes_institutes.php">
                <input type="hidden" name="institute" value="<?= e($selectedInstitute) ?>">
                <input type="hidden" name="tab" value="browse">

                <input class="search-input"
                       type="search"
                       name="search"
                       value="<?= e($search) ?>"
                       placeholder="Search by note title or description..."
                       aria-label="Search notes">

                <button class="primary-button" type="submit">Search</button>

                <?php if ($search !== ''): ?>
                    <a class="text-link"
                       href="?institute=<?= e($selectedInstitute) ?>&amp;tab=browse">
                        Clear
                    </a>
                <?php endif; ?>
            </form>

            <div class="section-heading">
                <div>
                    <h2>Available Notes</h2>
                    <p>
                        <?= (int)$noteCount ?>
                        <?= $noteCount === 1 ? 'note' : 'notes' ?> found
                        <?= $search !== '' ? ' for “' . e($search) . '”' : '' ?>.
                    </p>
                </div>
            </div>

            <div class="notes-grid">
            <?php if (!$notes): ?>
                <div class="empty-state">
                    <strong>No notes found</strong>
                    <p>
                        There are no approved notes matching this institute
                        <?= $search !== '' ? ' and your search' : '' ?> yet.
                        Try another keyword or check back later.
                    </p>
                </div>
            <?php else: ?>

                <?php foreach ($notes as $note): ?>
                    <?php
                    $extension = strtoupper(
                        pathinfo((string)$note['file_path'], PATHINFO_EXTENSION)
                    );

                    $average = (float)$note['average_rating'];
                    $rounded = (int)round($average);
                    $previewUrl = 'note_view.php?note_id=' . (int)$note['id'];
                    $isOwnNote = (int)$note['user_id'] === $studentId;
                    $myRating = isset($note['my_rating']) ? (int)$note['my_rating'] : 0;
                    $fileExtLower = noteFileExt((string)$note['file_path']);
                    $pdfUrl = ($fileExtLower === 'pdf' && function_exists('ns_media_url'))
                        ? ns_media_url((string)$note['file_path'], '../')
                        : '';
                    ?>

                    <article class="note-card">

                        <a class="note-thumbnail-wrap" href="<?= e($previewUrl) ?>" aria-label="Open <?= e($note['title']) ?>">
                            <?php $thumbnailUrl = noteThumbnailUrl($note); ?>
                            <?php if ($thumbnailUrl !== ''): ?>
                                <span class="note-cover note-cover-fallback" hidden>
                                    <span class="note-cover-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                            <path d="M14 2v6h6"></path>
                                            <path d="M8 13h6"></path>
                                            <path d="M8 17h8"></path>
                                        </svg>
                                    </span>
                                    <span class="note-cover-badge"><?= e(noteCoverExt($note)) ?></span>
                                    <span class="note-cover-title"><?= e($note['title']) ?></span>
                                </span>
                                <img
                                    src="<?= e($thumbnailUrl) ?>"
                                    alt="Preview of <?= e($note['title']) ?>"
                                    loading="lazy"
                                    decoding="async"
                                    onerror="this.hidden = true; var f = this.parentNode.querySelector('.note-cover-fallback'); if (f) f.hidden = false;"
                                >
                            <?php else: ?>
                                <span class="note-cover">
                                    <span class="note-cover-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                            <path d="M14 2v6h6"></path>
                                            <path d="M8 13h6"></path>
                                            <path d="M8 17h8"></path>
                                        </svg>
                                    </span>
                                    <span class="note-cover-badge"><?= e(noteCoverExt($note)) ?></span>
                                    <span class="note-cover-title"><?= e($note['title']) ?></span>
                                </span>
                                <?php if ($pdfUrl !== ''): ?>
                                    <canvas class="note-pdf-canvas"
                                            data-pdf-src="<?= e($pdfUrl) ?>"
                                            aria-hidden="true"
                                            hidden></canvas>
                                <?php endif; ?>
                            <?php endif; ?>
                        </a>

                        <div class="note-top">
                            <h3 class="note-title"><?= e($note['title']) ?></h3>

                            <div class="note-top-right">
                                <span class="file-badge"><?= e($extension ?: 'FILE') ?></span>
                            </div>
                        </div>

                        <p class="note-description">
                            <?= e(
                                function_exists('mb_strimwidth')
                                    ? mb_strimwidth(
                                        (string)($note['description'] ?? ''),
                                        0,
                                        120,
                                        '...'
                                    )
                                    : substr((string)($note['description'] ?? ''), 0, 120)
                            ) ?>
                        </p>

                        <div class="note-meta">
                            <span>
                                By <?= e($note['uploader_name'] ?: 'Student') ?>
                                <?= $isOwnNote ? '(You)' : '' ?>
                            </span>

                            <span>
                                <?= e(date('M d, Y', strtotime($note['created_at']))) ?>
                            </span>
                        </div>

                        <div class="rating-line">
                            <span class="stars"
                                  aria-label="<?= e(number_format($average, 1)) ?> out of 5 stars">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <?= $i <= $rounded ? '★' : '☆' ?>
                                <?php endfor; ?>
                            </span>

                            <strong><?= e(number_format($average, 1)) ?>/5</strong>
                            <span>(<?= (int)$note['rating_count'] ?> ratings)</span>
                        </div>

                        <?php if (!$isOwnNote): ?>

                            <form class="rating-form"
                                  method="POST"
                                  action="view_notes_institutes.php"
                                  data-rating-form>

                                <input type="hidden" name="action" value="rate">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
                                <input type="hidden" name="institute" value="<?= e($selectedInstitute) ?>">
                                <input type="hidden" name="search" value="<?= e($search) ?>">

                                <input type="hidden"
                                       name="rating"
                                       value="<?= $myRating > 0 ? $myRating : '' ?>"
                                       data-rating-value>

                                <div class="rating-prompt">
                                    <strong><?= $myRating > 0 ? 'Your rating' : 'Rate this note' ?></strong>
                                </div>

                                <div class="star-picker"
                                     role="radiogroup"
                                     aria-label="Select a rating from 1 to 5 stars"
                                     data-star-picker>

                                    <?php for ($r = 1; $r <= 5; $r++): ?>
                                        <label class="star-choice <?= $r <= $myRating ? 'selected' : '' ?>">
                                            <input type="radio"
                                                   name="rating_choice"
                                                   value="<?= $r ?>"
                                                   data-star="<?= $r ?>"
                                                   <?= $myRating === $r ? 'checked' : '' ?>
                                                   aria-label="<?= $r ?> star<?= $r === 1 ? '' : 's' ?>">

                                            <span aria-hidden="true"><?= $r <= $myRating ? '★' : '☆' ?></span>
                                        </label>
                                    <?php endfor; ?>

                                </div>

                                <div class="rating-hint" data-rating-hint aria-live="polite">
                                    <?= $myRating > 0
                                        ? 'You selected ' . $myRating . ' out of 5 stars. You can change your rating.'
                                        : 'Click a star to choose your rating.' ?>
                                </div>

                                <button class="primary-button small-button" type="submit">
                                    <?= $myRating > 0 ? 'Update Rating' : 'Submit Rating' ?>
                                </button>
                            </form>

                        <?php else: ?>

                            <div class="rating-line">
                                <span>Your uploaded note</span>
                                <strong>You cannot rate your own note.</strong>
                            </div>

                        <?php endif; ?>

                        <div class="note-actions">
                            <a class="primary-button"
                               href="<?= e($previewUrl) ?>"
                               data-preview-link>
                                Preview Note
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>

            <?php endif; ?>
            </div>

        <?php else: ?>

            <div class="history-hero">
                <div>
                    <span class="history-eyebrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9z"></path>
                        </svg>
                        Creator Dashboard
                    </span>
                    <h2>My Upload History</h2>
                    <p>
                        Your submissions for <?= e($selectedInstitute) ?> &mdash;
                        approval status, peer ratings, and points earned.
                    </p>
                </div>

                <div class="history-level">
                    <strong>Level <?= (int) $historyLevel['level'] ?> &middot; <?= e($historyLevel['name']) ?></strong>
                    <span>
                        <?= number_format($historyPoints) ?> pts
                        <?php if ($historyLevel['next'] !== null): ?>
                            &middot; <?= number_format($historyLevel['next'] - $historyPoints) ?> to <?= e($historyLevel['next_name']) ?>
                        <?php else: ?>
                            &middot; highest level
                        <?php endif; ?>
                    </span>
                    <div class="history-level-track" aria-hidden="true">
                        <span class="history-level-fill" style="width: <?= (int) $historyLevel['progress'] ?>%"></span>
                    </div>
                </div>
            </div>

            <div class="history-stats">
                <div class="hist-stat">
                    <span class="hist-label">Uploads</span>
                    <strong><?= count($history) ?></strong>
                    <span class="hist-sub">in <?= e($selectedInstitute) ?></span>
                </div>
                <div class="hist-stat">
                    <span class="hist-label">Ratings</span>
                    <strong><?= (int) $historyRatingTotal ?></strong>
                    <span class="hist-sub">from peers</span>
                </div>
                <div class="hist-stat">
                    <span class="hist-label">Points</span>
                    <strong><?= number_format($historyPointTotal) ?></strong>
                    <span class="hist-sub">earned from ratings</span>
                </div>
            </div>

            <div class="history-filters" aria-label="Filter your uploads">
                <?php
                $historyFilterLabels = [
                    'all' => 'All',
                    'approved' => 'Approved',
                    'pending' => 'Pending',
                    'rejected' => 'Rejected'
                ];

                foreach ($historyFilterLabels as $historyFilterKey => $historyFilterLabel):
                    $historyFilterUrl = '?institute=' . urlencode($selectedInstitute) . '&amp;tab=history';

                    if ($historyFilterKey !== 'all') {
                        $historyFilterUrl .= '&amp;hstatus=' . $historyFilterKey;
                    }
                ?>
                    <a class="history-filter <?= $historyStatus === $historyFilterKey ? 'active' : '' ?>"
                       href="<?= $historyFilterUrl ?>">
                        <?= e($historyFilterLabel) ?>
                        <span><?= (int) ($historyStatusCounts[$historyFilterKey] ?? 0) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>

            <div class="history-list">
            <?php if (!$history): ?>
                <div class="empty-state">
                    <strong>No upload history yet</strong>
                    <p>Your notes submitted under this institute will appear here.</p>
                </div>
            <?php elseif (!$historyVisible): ?>
                <div class="empty-state">
                    <strong>No <?= e($historyStatus) ?> uploads</strong>
                    <p>Choose another filter to see the rest of your notes.</p>
                </div>
            <?php else: ?>

                <?php foreach ($historyVisible as $item): ?>
                    <?php
                    $itemId = (int) $item['id'];
                    $itemRatingCount = (int) $item['rating_count'];
                    $itemAverage = (float) $item['average_rating'];
                    $itemRounded = (int) round($itemAverage);
                    $itemPoints = (int) ($historyPointsByNote[$itemId] ?? 0);
                    $itemLastRated = !empty($item['last_rated_at'])
                        ? strtotime((string) $item['last_rated_at'])
                        : false;
                    $itemIsFresh = $itemLastRated !== false
                        && $itemLastRated >= time() - (7 * 86400);
                    $itemThumb = noteThumbnailUrl($item);
                    $itemPreview = 'note_view.php?note_id=' . $itemId;
                    $itemStatus = strtolower(trim((string) $item['status']));
                    $itemAiStatus = strtolower(trim((string) ($item['ai_status'] ?? '')));
                    $itemAiReason = trim((string) ($item['ai_reason'] ?? ''));
                    $itemReasonLabel = '';
                    $itemReasonText = '';

                    if ($itemStatus === 'rejected') {
                        $itemReasonLabel = 'Not approved';
                        $itemReasonText = ($itemAiStatus === 'rejected' && $itemAiReason !== '')
                            ? $itemAiReason
                            : 'The administrator did not approve this note.';
                    } elseif ($itemStatus === 'pending') {
                        $itemReasonLabel = 'Under review';
                        $itemReasonText = 'Waiting for admin approval.';

                        if (
                            $itemAiStatus === 'pending'
                            && $itemAiReason !== ''
                            && stripos($itemAiReason, 'Waiting for AI review') === false
                        ) {
                            $itemReasonText .= ' ' . $itemAiReason;
                        }
                    }
                    ?>
                    <div class="history-item <?= $itemRatingCount > 0 ? 'is-rated' : '' ?>">
                        <a class="history-thumb" href="<?= e($itemPreview) ?>" aria-label="Open <?= e($item['title']) ?>">
                            <?php if ($itemThumb !== ''): ?>
                                <span class="history-cover" hidden>
                                    <span class="note-cover-badge"><?= e(noteCoverExt($item)) ?></span>
                                </span>
                                <img
                                    src="<?= e($itemThumb) ?>"
                                    alt=""
                                    loading="lazy"
                                    decoding="async"
                                    onerror="this.hidden = true; var f = this.parentNode.querySelector('.history-cover'); if (f) f.hidden = false;"
                                >
                            <?php else: ?>
                                <span class="history-cover">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                        <path d="M14 2v6h6"></path>
                                        <path d="M8 13h6"></path>
                                        <path d="M8 17h8"></path>
                                    </svg>
                                    <span class="note-cover-badge"><?= e(noteCoverExt($item)) ?></span>
                                </span>
                            <?php endif; ?>
                        </a>

                        <div class="history-body">
                            <div class="history-title-row">
                                <h3><?= e($item['title']) ?></h3>

                                <?php if ($itemIsFresh): ?>
                                    <span class="history-new">New rating</span>
                                <?php endif; ?>
                            </div>

                            <div class="history-meta">
                                <span><?= e(date('M d, Y', strtotime($item['created_at']))) ?></span>
                                <span>&middot;</span>
                                <span><?= e($item['institute']) ?></span>
                                <?php if ($itemLastRated !== false): ?>
                                    <span>&middot;</span>
                                    <span>last rated <?= e(date('M d', $itemLastRated)) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <span class="status <?= e(notesphere_status_class($item['status'])) ?>">
                            <?= e($item['status']) ?>
                        </span>

                        <?php if ($itemReasonText !== ''): ?>
                            <div class="history-reason <?= $itemStatus === 'rejected' ? 'is-rejected' : 'is-pending' ?>">
                                <strong><?= e($itemReasonLabel) ?>:</strong>
                                <span><?= e($itemReasonText) ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="history-rating">
                            <div class="history-rating-left">
                                <?php if ($itemRatingCount > 0): ?>
                                    <span class="history-stars" aria-hidden="true">
                                        <?php for ($star = 1; $star <= 5; $star++): ?>
                                            <?= $star <= $itemRounded ? '★' : '☆' ?>
                                        <?php endfor; ?>
                                    </span>
                                    <span class="history-rating-note">
                                        <?= e(number_format($itemAverage, 1)) ?>/5 &middot;
                                        <?= $itemRatingCount ?> rating<?= $itemRatingCount === 1 ? '' : 's' ?>
                                    </span>
                                <?php else: ?>
                                    <span class="history-rating-note">No ratings yet &mdash; share your note to get feedback.</span>
                                <?php endif; ?>
                            </div>

                            <span class="history-points <?= $itemPoints > 0 ? '' : 'is-empty' ?>">
                                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <path d="M13 2L4.5 13.5H11L10 22l9-12h-6.5z"></path>
                                </svg>
                                +<?= number_format($itemPoints) ?> pts
                            </span>
                        </div>
                    </div>
                <?php endforeach; ?>

            <?php endif; ?>
            </div>

        <?php endif; ?>
    </section>

<?php endif; ?>

<div class="bottom-note">
    <span>✓</span>
    <span>
        Notes are organized by institute. Always preview a note before downloading it.
    </span>
</div>

</main>

<script>
// Keep the page colors consistent with the saved theme.
(function () {
    try {
        const theme = document.documentElement.getAttribute('data-theme') || localStorage.getItem('notesphere-theme') || localStorage.getItem('notesphere_theme') || 'light'; const light = theme === 'light';
        const meta = document.getElementById('themeColor');

        document.body.classList.toggle('light-mode', light);
        document.body.classList.toggle('dark-mode', !light);

        if (meta) {
            meta.setAttribute('content', light ? '#ffffff' : '#0b0b0b');
        }
    } catch (error) {}
})();

function getAlertTheme() {
    const light = document.documentElement.classList.contains('light-mode');

    return {
        background: light ? '#ffffff' : '#151817',
        color: light ? '#111827' : '#eff3f8',
        confirmButtonColor: light ? '#233961' : '#a855f7',
        cancelButtonColor: light ? '#64748b' : '#475569'
    };
}

// =========================================================
// CLICKABLE STAR RATING
// =========================================================

document.querySelectorAll('[data-star-picker]').forEach(function (picker) {
    const form = picker.closest('[data-rating-form]');
    if (!form) return;

    const hiddenRating = form.querySelector('[data-rating-value]');
    const hint = form.querySelector('[data-rating-hint]');
    const submitButton = form.querySelector('button[type="submit"]');
    const labels = Array.from(picker.querySelectorAll('.star-choice'));
    const radios = Array.from(picker.querySelectorAll('input[data-star]'));
    const initialRating = Number(hiddenRating.value) || 0;

    function paintStars(value) {
        labels.forEach(function (label) {
            const radio = label.querySelector('input[data-star]');
            const starValue = Number(radio.value);
            const selected = starValue <= value;
            const span = label.querySelector('span');

            label.classList.toggle('selected', selected);
            span.textContent = selected ? '★' : '☆';
        });
    }

    function updateRating(value) {
        value = Number(value) || 0;

        hiddenRating.value = value > 0 ? String(value) : '';
        paintStars(value);

        if (hint) {
            hint.textContent = value > 0
                ? 'You selected ' + value + ' out of 5 stars.'
                : 'Click a star to choose your rating.';
        }

        if (submitButton) {
            if (initialRating > 0) {
                submitButton.textContent = value > 0
                    ? 'Update Rating'
                    : 'Choose a Rating';
            } else {
                submitButton.textContent = value > 0
                    ? 'Submit Rating'
                    : 'Choose a Rating';
            }
        }
    }

    radios.forEach(function (radio) {
        radio.addEventListener('change', function () {
            updateRating(this.value);
        });

        radio.addEventListener('keydown', function (event) {
            if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
                return;
            }

            event.preventDefault();

            let index = radios.indexOf(this);

            if (event.key === 'ArrowRight' || event.key === 'ArrowUp') {
                index = Math.min(radios.length - 1, index + 1);
            } else {
                index = Math.max(0, index - 1);
            }

            radios[index].checked = true;
            radios[index].focus();
            updateRating(radios[index].value);
        });
    });

    // Hover preview for the star picker.
    labels.forEach(function (label) {
        label.addEventListener('mouseenter', function () {
            const value = Number(label.querySelector('input').value);

            labels.forEach(function (item) {
                const itemValue = Number(item.querySelector('input').value);
                item.classList.toggle('preview', itemValue <= value);
            });
        });

        label.addEventListener('mouseleave', function () {
            labels.forEach(function (item) {
                item.classList.remove('preview');
            });
        });
    });

    const initiallySelected = radios.find(function (radio) {
        return radio.checked;
    });

    updateRating(initiallySelected ? initiallySelected.value : hiddenRating.value);
});

// =========================================================
// PREVIEW BUTTON CONFIRMATION
// =========================================================

document.querySelectorAll('[data-preview-link]').forEach(function (link) {
    link.addEventListener('click', function (event) {
        if (
            event.ctrlKey ||
            event.metaKey ||
            event.shiftKey ||
            event.button !== 0
        ) {
            return;
        }

        event.preventDefault();

        Swal.fire({
            title: 'Preview Note?',
            text: 'You can review this note before deciding to download it.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Preview Note',
            cancelButtonText: 'Cancel',
            reverseButtons: true,
            ...getAlertTheme()
        }).then(function (result) {
            if (result.isConfirmed) {
                window.location.href = link.href;
            }
        });
    });
});

// =========================================================
// VALIDATE AND SUBMIT RATING
// =========================================================

document.querySelectorAll('[data-rating-form]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        event.preventDefault();

        const hiddenRating = form.querySelector('[data-rating-value]');
        const rating = Number(hiddenRating ? hiddenRating.value : 0);

        if (!Number.isInteger(rating) || rating < 1 || rating > 5) {
            Swal.fire({
                icon: 'warning',
                title: 'Select a Rating',
                text: 'Please click one of the five stars before submitting.',
                confirmButtonText: 'OK',
                ...getAlertTheme()
            });
            return;
        }

        Swal.fire({
            title: 'Submit Rating?',
            text: 'You selected ' + rating +
                ' out of 5 stars. Your rating will help other students evaluate this note.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Submit Rating',
            cancelButtonText: 'Cancel',
            reverseButtons: true,
            ...getAlertTheme()
        }).then(function (result) {
            if (result.isConfirmed) {
                // Native submission sends the hidden rating field to PHP.
                form.submit();
            }
        });
    });
});

// =========================================================
// PDF FIRST-PAGE THUMBNAILS (lazy, rendered with PDF.js)
// =========================================================

(function () {
    const canvases = Array.from(document.querySelectorAll('canvas[data-pdf-src]'));

    if (!canvases.length) return;

    let pdfjsPromise = null;

    function loadPdfJs() {
        if (pdfjsPromise) return pdfjsPromise;

        pdfjsPromise = new Promise(function (resolve, reject) {
            const script = document.createElement('script');
            script.src = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.min.js';
            script.onload = function () {
                if (!window.pdfjsLib) {
                    reject(new Error('PDF.js did not load'));
                    return;
                }
                window.pdfjsLib.GlobalWorkerOptions.workerSrc =
                    'https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.worker.min.js';
                resolve(window.pdfjsLib);
            };
            script.onerror = reject;
            document.head.appendChild(script);
        });

        return pdfjsPromise;
    }

    async function renderThumbnail(canvas) {
        if (canvas.dataset.rendered) return;
        canvas.dataset.rendered = '1';

        const url = canvas.getAttribute('data-pdf-src');
        const frame = canvas.parentNode;

        if (!url || !frame) return;

        try {
            const pdfjs = await loadPdfJs();
            const pdf = await pdfjs.getDocument({ url: url, disableAutoFetch: true }).promise;
            const page = await pdf.getPage(1);
            const base = page.getViewport({ scale: 1 });
            const ratio = window.devicePixelRatio || 1;
            const scale = (Math.max(140, frame.clientWidth) / base.width) * ratio;
            const viewport = page.getViewport({ scale: scale });

            canvas.width = Math.max(1, Math.floor(viewport.width));
            canvas.height = Math.max(1, Math.floor(viewport.height));

            await page.render({
                canvasContext: canvas.getContext('2d'),
                viewport: viewport
            }).promise;

            canvas.hidden = false;

            const cover = frame.querySelector('.note-cover');
            if (cover) cover.hidden = true;
        } catch (error) {
            canvas.remove();
        }
    }

    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);
                renderThumbnail(entry.target);
            });
        }, { rootMargin: '200px' });

        canvases.forEach(function (canvas) {
            observer.observe(canvas);
        });
    } else {
        canvases.forEach(renderThumbnail);
    }
})();

<?php if ($flash): ?>
Swal.fire({
    icon: <?= json_encode($flash['type'] === 'success' ? 'success' : 'error') ?>,
    title: <?= json_encode($flash['type'] === 'success' ? 'Success' : 'Unable to Complete') ?>,
    text: <?= json_encode($flash['message']) ?>,
    confirmButtonText: 'OK',
    ...getAlertTheme()
});
<?php endif; ?>
</script>
    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
