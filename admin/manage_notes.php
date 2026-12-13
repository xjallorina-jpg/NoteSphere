<?php

// =========================================================
// NoteSphere - Admin Manage Notes
// =========================================================

session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/note_ai_review.php';
require_once __DIR__ . '/../includes/user_notifications.php';
require_once __DIR__ . '/../includes/admin_approval_notifications.php';

/** @var PDO $conn */
$pdo = $conn;
ns_note_ai_ensure_columns($pdo);

$admin_name = (string)($_SESSION['full_name'] ?? 'Administrator');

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

// Landing on this page means the administrator has seen the note review
// queue, so clear the matching flagged-content notices from the bell.
ns_admin_mark_review_notifications_read($pdo);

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
// SAFE UPLOAD PATH RESOLVER
// Only allows deleting files inside NoteSphere/uploads/
// =========================================================

function ns_notes_resolve_upload_file($storedPath)
{
    if (
        !is_string($storedPath) ||
        trim($storedPath) === ''
    ) {
        return null;
    }

    $path = trim(
        str_replace('\\', '/', $storedPath)
    );

    // Do not delete external URLs.
    if (
        preg_match('~^(https?://|www\.)~i', $path)
    ) {
        return null;
    }

    // Reject absolute paths.
    if (
        preg_match('~^[A-Za-z]:/~', $path) ||
        strpos($path, '/') === 0
    ) {
        return null;
    }

    $projectRoot = realpath(dirname(__DIR__));
    $uploadsRoot = realpath(
        dirname(__DIR__) . '/uploads'
    );

    if (
        $projectRoot === false ||
        $uploadsRoot === false
    ) {
        return null;
    }

    // Normalize relative paths.
    while (strpos($path, '../') === 0) {
        $path = substr($path, 3);
    }

    while (strpos($path, './') === 0) {
        $path = substr($path, 2);
    }

    $candidate = $projectRoot . '/' . ltrim($path, '/');
    $realFile = realpath($candidate);

    if (
        $realFile === false ||
        !is_file($realFile)
    ) {
        return null;
    }

    $allowedPrefix = rtrim(
        $uploadsRoot,
        DIRECTORY_SEPARATOR
    ) . DIRECTORY_SEPARATOR;

    if (
        stripos($realFile, $allowedPrefix) !== 0
    ) {
        return null;
    }

    return $realFile;
}

// =========================================================
// CHECK WHETHER A FILE IS STILL REFERENCED
// =========================================================

function ns_notes_upload_is_referenced(
    PDO $pdo,
    $realFile
) {
    $tables = [
        'notes' => [
            'file_path',
            'filepath',
            'file_name',
            'filename',
            'file',
            'document_path',
            'note_file',
            'attachment',
            'attachment_path',
            'file_url'
        ],
        'announcements' => [
            'attachment',
            'attachment_path',
            'file_path',
            'filepath',
            'file_name',
            'filename'
        ],
        'announcement_submissions' => [
            'file_path',
            'filepath',
            'file_name',
            'filename',
            'file',
            'attachment',
            'attachment_path'
        ]
    ];

    foreach ($tables as $table => $possibleColumns) {
        try {
            $stmt = $pdo->query(
                "SHOW COLUMNS FROM `" . $table . "`"
            );

            $existingColumns = $stmt->fetchAll(
                PDO::FETCH_COLUMN
            );
        } catch (PDOException $e) {
            continue;
        }

        foreach ($possibleColumns as $column) {
            if (
                !in_array(
                    $column,
                    $existingColumns,
                    true
                )
            ) {
                continue;
            }

            try {
                $stmt = $pdo->query(
                    "SELECT `" . $column . "`
                     FROM `" . $table . "`
                     WHERE `" . $column . "` IS NOT NULL
                       AND `" . $column . "` <> ''"
                );

                while (
                    ($storedPath = $stmt->fetchColumn()) !== false
                ) {
                    $referencedFile =
                        ns_notes_resolve_upload_file(
                            $storedPath
                        );

                    if (
                        $referencedFile !== null &&
                        strcasecmp(
                            $referencedFile,
                            $realFile
                        ) === 0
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
// DELETE FILE ONLY IF NO OTHER RECORD USES IT
// =========================================================

function ns_notes_delete_upload_if_unused(
    PDO $pdo,
    $storedPath
) {
    $realFile = ns_notes_resolve_upload_file(
        $storedPath
    );

    if ($realFile === null) {
        return;
    }

    if (
        ns_notes_upload_is_referenced(
            $pdo,
            $realFile
        )
    ) {
        return;
    }

    if (
        is_file($realFile) &&
        !@unlink($realFile)
    ) {
        error_log(
            'NoteSphere: Unable to delete note file: ' .
            $realFile
        );
    }
}

// =========================================================
// CSRF TOKEN
// =========================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(
        random_bytes(32)
    );
}

$csrf_token = $_SESSION['csrf_token'];

// =========================================================
// VARIABLES
// =========================================================

$message = '';
$error = '';
$flash = $_SESSION['manage_notes_flash'] ?? null;
unset($_SESSION['manage_notes_flash']);

if (is_array($flash) && !empty($flash['message'])) {
    if (($flash['type'] ?? '') === 'success') {
        $message = (string) $flash['message'];
    } else {
        $error = (string) $flash['message'];
    }
}

// =========================================================
// CURRENT PAGE
// =========================================================

$current_page = basename($_SERVER['PHP_SELF']);

// =========================================================
// HANDLE POST ACTIONS
// =========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // -----------------------------------------------------
    // CSRF CHECK
    // -----------------------------------------------------

    $submitted_token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submitted_token) ||
        $submitted_token === '' ||
        !hash_equals(
            $csrf_token,
            $submitted_token
        )
    ) {
        $error =
            'Invalid security token. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        $note_id = isset($_POST['note_id'])
            ? (int) $_POST['note_id']
            : 0;

        // -------------------------------------------------
        // VALIDATE NOTE ID
        // -------------------------------------------------

        if ($note_id <= 0) {

            $error = 'Invalid note ID.';

        } else {

            // =============================================
            // APPROVE NOTE
            // =============================================

            if ($action === 'approve') {

                try {
                    // Look up the owner and title before approving so the
                    // student can be notified once the note goes live.
                    $ownerStmt = $pdo->prepare(
                        'SELECT user_id, title FROM notes WHERE id = ? LIMIT 1'
                    );
                    $ownerStmt->execute([$note_id]);
                    $ownerRow = $ownerStmt->fetch(PDO::FETCH_ASSOC);

                    $stmt = $pdo->prepare("
                        UPDATE notes
                        SET status = 'approved'
                        WHERE id = ?
                          AND status = 'pending'
                    ");

                    $stmt->execute([
                        $note_id
                    ]);

                    if ($stmt->rowCount() > 0) {

                        if (
                            $ownerRow &&
                            (int) ($ownerRow['user_id'] ?? 0) > 0 &&
                            function_exists('ns_notify_user')
                        ) {
                            ns_notify_user(
                                $pdo,
                                (int) $ownerRow['user_id'],
                                'Your Note Is Live!',
                                'Your note "' . (string) ($ownerRow['title'] ?? '') . '" was approved by the administrator and is now published.',
                                'note_approved',
                                'notesphere-note-approved-' . $note_id
                            );
                        }

                        $message =
                            'Note successfully approved!';

                    } else {

                        // Check whether it exists and is already approved.
                        $check = $pdo->prepare("
                            SELECT status
                            FROM notes
                            WHERE id = ?
                            LIMIT 1
                        ");

                        $check->execute([
                            $note_id
                        ]);

                        $existingNote = $check->fetch(
                            PDO::FETCH_ASSOC
                        );

                        if (!$existingNote) {
                            $error = 'The note was not found.';
                        } elseif (
                            $existingNote['status'] === 'approved'
                        ) {
                            $error = 'This note is already approved.';
                        } else {
                            $error = 'The note could not be approved.';
                        }
                    }

                } catch (PDOException $e) {
                    error_log(
                        'NoteSphere approve note error: ' .
                        $e->getMessage()
                    );

                    $error = 'Error approving note.';
                }

            }

            // =============================================
            // REJECT NOTE
            // =============================================

            elseif ($action === 'reject') {

                try {
                    $ownerStmt = $pdo->prepare(
                        'SELECT user_id, title FROM notes WHERE id = ? LIMIT 1'
                    );
                    $ownerStmt->execute([$note_id]);
                    $ownerRow = $ownerStmt->fetch(PDO::FETCH_ASSOC);

                    $stmt = $pdo->prepare("
                        UPDATE notes
                        SET status = 'rejected'
                        WHERE id = ?
                          AND status = 'pending'
                    ");

                    $stmt->execute([
                        $note_id
                    ]);

                    if ($stmt->rowCount() > 0) {

                        if (
                            $ownerRow &&
                            (int) ($ownerRow['user_id'] ?? 0) > 0 &&
                            function_exists('ns_notify_user')
                        ) {
                            ns_notify_user(
                                $pdo,
                                (int) $ownerRow['user_id'],
                                'Note Not Approved',
                                'Your note "' . (string) ($ownerRow['title'] ?? '') . '" was not approved by the administrator.',
                                'note_rejected',
                                'notesphere-note-rejected-' . $note_id
                            );
                        }

                        $message = 'Note successfully rejected.';

                    } else {

                        $check = $pdo->prepare("
                            SELECT status
                            FROM notes
                            WHERE id = ?
                            LIMIT 1
                        ");

                        $check->execute([
                            $note_id
                        ]);

                        $existingNote = $check->fetch(
                            PDO::FETCH_ASSOC
                        );

                        if (!$existingNote) {
                            $error = 'The note was not found.';
                        } elseif (
                            strtolower((string) $existingNote['status']) === 'rejected'
                        ) {
                            $error = 'This note is already rejected.';
                        } else {
                            $error = 'The note could not be rejected.';
                        }
                    }

                } catch (PDOException $e) {
                    error_log(
                        'NoteSphere reject note error: ' .
                        $e->getMessage()
                    );

                    $error = 'Error rejecting note.';
                }
            }

            // =============================================
            // DELETE NOTE
            // =============================================

            elseif ($action === 'delete') {

                try {
                    // Fetch file paths before removing the database row.
                    $stmt = $pdo->prepare("
                        SELECT file_path, thumbnail
                        FROM notes
                        WHERE id = ?
                        LIMIT 1
                    ");

                    $stmt->execute([
                        $note_id
                    ]);

                    $note = $stmt->fetch(
                        PDO::FETCH_ASSOC
                    );

                    if (!$note) {

                        $error =
                            'The note could not be deleted because it no longer exists.';

                    } else {

                        $storedFile = $note['file_path'] ?? '';
                        $storedThumbnail = $note['thumbnail'] ?? '';

                        $deleteStmt = $pdo->prepare("
                            DELETE FROM notes
                            WHERE id = ?
                        ");

                        $deleteStmt->execute([
                            $note_id
                        ]);

                        if ($deleteStmt->rowCount() > 0) {

                            // Remove the main file only if unused.
                            if (
                                is_string($storedFile) &&
                                trim($storedFile) !== ''
                            ) {
                                ns_notes_delete_upload_if_unused(
                                    $pdo,
                                    $storedFile
                                );
                            }

                            // Remove the thumbnail only if unused.
                            if (
                                is_string($storedThumbnail) &&
                                trim($storedThumbnail) !== ''
                            ) {
                                ns_notes_delete_upload_if_unused(
                                    $pdo,
                                    $storedThumbnail
                                );
                            }

                            $message = 'Note successfully deleted.';

                        } else {

                            $error = 'The note could not be deleted.';
                        }
                    }

                } catch (PDOException $e) {
                    error_log(
                        'NoteSphere delete note error: ' .
                        $e->getMessage()
                    );

                    $error = 'Error deleting note.';
                }

            }

            // =============================================
            // INVALID ACTION
            // =============================================

            else {

                $error = 'Invalid action.';
            }
        }
    }
}

// After an action, redirect back to the notes list instead of leaving the
// browser on a raw POST response. The flash message then renders as the
// SweetAlert on the normal Manage Notes page.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($message !== '' || $error !== '')
) {
    $_SESSION['manage_notes_flash'] = [
        'type' => $message !== '' ? 'success' : 'error',
        'message' => $message !== '' ? $message : $error
    ];

    $redirectFilter = (string) ($_GET['filter'] ?? 'all');
    $redirectUrl = 'manage_notes.php';

    if ($redirectFilter !== '' && $redirectFilter !== 'all') {
        $redirectUrl .= '?filter=' . rawurlencode($redirectFilter);
    }

    header('Location: ' . $redirectUrl);
    exit();
}

// =========================================================
// FILTER
// =========================================================

$filter = $_GET['filter'] ?? 'all';

$allowed_filters = [
    'all',
    'pending',
    'approved',
    'rejected'
];

if (
    !in_array(
        $filter,
        $allowed_filters,
        true
    )
) {
    $filter = 'all';
}

// =========================================================
// FETCH NOTES
// =========================================================

$notes = [];

try {

    if ($filter === 'pending') {

        $query = "
            SELECT
                notes.*,
                users.full_name AS uploader_name,
                users.role AS uploader_role
            FROM notes
            INNER JOIN users
                ON notes.user_id = users.user_id
            WHERE notes.status = 'pending'
            ORDER BY notes.created_at DESC
        ";

    } elseif ($filter === 'approved') {

        $query = "
            SELECT
                notes.*,
                users.full_name AS uploader_name,
                users.role AS uploader_role
            FROM notes
            INNER JOIN users
                ON notes.user_id = users.user_id
            WHERE notes.status = 'approved'
            ORDER BY notes.created_at DESC
        ";

    } elseif ($filter === 'rejected') {

        $query = "
            SELECT
                notes.*,
                users.full_name AS uploader_name,
                users.role AS uploader_role
            FROM notes
            INNER JOIN users
                ON notes.user_id = users.user_id
            WHERE notes.status = 'rejected'
            ORDER BY notes.created_at DESC
        ";

    } else {

        $query = "
            SELECT
                notes.*,
                users.full_name AS uploader_name,
                users.role AS uploader_role
            FROM notes
            INNER JOIN users
                ON notes.user_id = users.user_id
            ORDER BY notes.created_at DESC
        ";
    }

    $stmt = $pdo->query($query);

    $notes = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

} catch (PDOException $e) {
    error_log(
        'NoteSphere fetch notes error: ' .
        $e->getMessage()
    );

    $notes = [];

    if (empty($error)) {
        $error = 'Unable to load notes.';
    }
}

// =========================================================
// COUNT NOTES
// =========================================================

$total_notes = 0;
$pending_notes = 0;
$approved_notes = 0;
$rejected_notes = 0;

try {

    $count_stmt = $pdo->query("
        SELECT
            COUNT(*) AS total_notes,

            COALESCE(
                SUM(
                    CASE
                        WHEN status = 'pending'
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS pending_notes,

            COALESCE(
                SUM(
                    CASE
                        WHEN status = 'approved'
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS approved_notes,

            COALESCE(
                SUM(
                    CASE
                        WHEN status = 'rejected'
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS rejected_notes

        FROM notes
    ");

    $count_data = $count_stmt->fetch(
        PDO::FETCH_ASSOC
    );

    if ($count_data) {
        $total_notes = (int) (
            $count_data['total_notes'] ?? 0
        );

        $pending_notes = (int) (
            $count_data['pending_notes'] ?? 0
        );

        $approved_notes = (int) (
            $count_data['approved_notes'] ?? 0
        );

        $rejected_notes = (int) (
            $count_data['rejected_notes'] ?? 0
        );
    }

} catch (PDOException $e) {
    error_log(
        'NoteSphere count notes error: ' .
        $e->getMessage()
    );
}

// =========================================================
// PAGE TITLE
// =========================================================

$page_title = 'Manage Notes';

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
        NoteSphere - <?php echo e($page_title); ?>
    </title>

    <!-- Google Font -->
    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <!-- SweetAlert2 -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>

        /* =================================================
           ROOT
        ================================================= */

        :root {

            --primary: #233961;

            --primary-light: #a855f7;

            --background: #f5f7fb;

            --card: #ffffff;

            --text: #000000;

            --muted: #000000;

            --border: #e5e7eb;

            --success: #16a34a;

            --warning: #f59e0b;

            --danger: #dc2626;

            --shadow:
                0 10px 30px rgba(15, 23, 42, 0.06);
        }


        /* =================================================
           DARK MODE
        ================================================= */

        body.dark-mode {

            --background: #0b0718;

            --card: #111827;

            --text: #f8fafc;

            --muted: #94a3b8;

            --border: #243044;

            --shadow:
                0 10px 30px rgba(0, 0, 0, 0.20);
        }


        /* =================================================
           RESET
        ================================================= */

        * {

            margin: 0;

            padding: 0;

            box-sizing: border-box;

            font-family:
                'Plus Jakarta Sans',
                sans-serif;
        }


        html {

            scroll-behavior: smooth;
        }


        body {

            background:
                var(--background);

            color:
                var(--text);

            min-height:
                100vh;

            transition:
                background 0.25s ease,
                color 0.25s ease;
        }


        a {

            text-decoration: none;
        }


        button,
        input,
        select {

            font-family: inherit;
        }


        /* =================================================
           BACK / X BUTTON
        ================================================= */

        .back-btn {

            position: fixed;

            top: 20px;

            left: 20px;

            width: 42px;

            height: 42px;

            border:
                1px solid var(--border);

            border-radius: 12px;

            background:
                var(--card);

            color:
                var(--text);

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            cursor:
                pointer;

            z-index:
                2000;

            box-shadow:
                var(--shadow);

            transition:
                background 0.2s ease,
                color 0.2s ease,
                border-color 0.2s ease,
                transform 0.2s ease;
        }


        .back-btn:hover {

            color:
                var(--primary-light);

            border-color:
                var(--primary-light);

            transform:
                translateY(-1px);
        }


        .back-btn svg {

            width:
                19px;

            height:
                19px;

            stroke:
                currentColor;
        }


        /* =================================================
           MAIN
        ================================================= */

        .main {

            min-height:
                100vh;

            width:
                100%;
        }


        /* =================================================
           TOPBAR
        ================================================= */

        .topbar {

            min-height:
                76px;

            background:
                var(--card);

            border-bottom:
                1px solid var(--border);

            display:
                flex;

            align-items:
                center;

            padding:
                0 32px 0 82px;

            position:
                sticky;

            top:
                0;

            z-index:
                900;

            transition:
                background 0.25s ease,
                border-color 0.25s ease;
        }


        .topbar-left h1 {

            font-size:
                20px;

            font-weight:
                800;

            color:
                var(--text);
        }


        .topbar-left p {

            color:
                var(--muted);

            font-size:
                11px;

            margin-top:
                3px;
        }


        /* =================================================
           CONTENT
        ================================================= */

        .content {

            padding:
                30px 32px 40px;

            max-width:
                1600px;

            margin:
                0 auto;
        }


        .page-header {

            display:
                flex;

            align-items:
                center;

            justify-content:
                space-between;

            gap:
                20px;

            margin-bottom:
                24px;
        }


        .page-title {

            font-size:
                24px;

            font-weight:
                800;

            color:
                var(--text);

            letter-spacing:
                -0.5px;
        }


        .page-description {

            color:
                var(--muted);

            font-size:
                12px;

            margin-top:
                5px;
        }


        /* =================================================
           STAT CARDS
        ================================================= */

        .stats-grid {

            display:
                grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap:
                16px;

            margin-bottom:
                22px;
        }


        .stat-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius:
                16px;

            padding:
                18px;

            box-shadow:
                var(--shadow);

            display:
                flex;

            align-items:
                center;

            gap:
                14px;

            transition:
                background 0.25s ease,
                border-color 0.25s ease;
        }


        .stat-icon {

            width:
                44px;

            height:
                44px;

            border-radius:
                12px;

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            font-size:
                19px;

            background:
                rgba(168, 85, 247, 0.10);

            color:
                var(--primary-light);

            flex-shrink:
                0;
        }


        .stat-card.pending .stat-icon {

            background:
                rgba(245, 158, 11, 0.10);

            color:
                var(--warning);
        }


        .stat-card.approved .stat-icon {

            background:
                rgba(22, 163, 74, 0.10);

            color:
                var(--success);
        }


        .stat-label {

            color:
                var(--muted);

            font-size:
                11px;

            font-weight:
                600;

            margin-bottom:
                2px;
        }


        .stat-number {

            color:
                var(--text);

            font-size:
                20px;

            font-weight:
                800;
        }


        /* =================================================
           FILTER CARD
        ================================================= */

        .filter-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius:
                16px;

            padding:
                15px;

            margin-bottom:
                18px;

            box-shadow:
                var(--shadow);

            display:
                flex;

            align-items:
                center;

            justify-content:
                space-between;

            gap:
                15px;

            flex-wrap:
                wrap;

            transition:
                background 0.25s ease,
                border-color 0.25s ease;
        }


        .filter-title {

            font-size:
                13px;

            font-weight:
                800;

            color:
                var(--text);
        }


        .filter-subtitle {

            font-size:
                10px;

            color:
                var(--muted);

            margin-top:
                2px;
        }


        .filter-buttons {

            display:
                flex;

            gap:
                7px;

            flex-wrap:
                wrap;
        }


        .filter-btn {

            display:
                inline-flex;

            align-items:
                center;

            gap:
                6px;

            padding:
                9px 13px;

            border-radius:
                9px;

            border:
                1px solid var(--border);

            background:
                var(--card);

            color:
                var(--muted);

            font-size:
                11px;

            font-weight:
                700;

            transition:
                0.2s;
        }


        .filter-btn:hover {

            border-color:
                var(--primary-light);

            color:
                var(--primary-light);
        }


        .filter-btn.active {

            background:
                rgba(168, 85, 247, 0.10);

            border-color:
                var(--primary-light);

            color:
                var(--primary-light);
        }


        .filter-count {

            min-width:
                20px;

            height:
                20px;

            padding:
                0 5px;

            border-radius:
                6px;

            background:
                rgba(107, 114, 128, 0.10);

            display:
                inline-flex;

            align-items:
                center;

            justify-content:
                center;

            font-size:
                9px;
        }


        .filter-btn.active .filter-count {

            background:
                var(--primary-light);

            color:
                #ffffff;
        }


        /* =================================================
           NOTES TABLE CARD
        ================================================= */

        .table-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius:
                16px;

            box-shadow:
                var(--shadow);

            overflow:
                hidden;

            transition:
                background 0.25s ease,
                border-color 0.25s ease;
        }


        .table-header {

            padding:
                18px 20px;

            border-bottom:
                1px solid var(--border);

            display:
                flex;

            align-items:
                center;

            justify-content:
                space-between;

            gap:
                10px;
        }


        .table-title {

            color:
                var(--text);

            font-size:
                14px;

            font-weight:
                800;
        }


        .table-description {

            color:
                var(--muted);

            font-size:
                10px;

            margin-top:
                3px;
        }

        .ai-live-chip {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-top: 9px;
            padding: 4px 10px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: rgba(168, 85, 247, .10);
            color: var(--primary-light, #a855f7);
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: .06em;
            text-transform: uppercase;
        }

        .ai-live-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 8px #22c55e;
            animation: aiPulse 2s infinite;
        }

        @keyframes aiPulse {
            0%, 100% { opacity: 1; transform: scale(1); }
            50% { opacity: .45; transform: scale(.85); }
        }


        .table-wrapper {

            width:
                100%;

            overflow-x:
                auto;
        }


        table {

            width:
                100%;

            min-width:
                900px;

            border-collapse:
                collapse;

            text-align:
                left;
        }


        th {

            padding:
                13px 18px;

            background:
                rgba(107, 114, 128, 0.04);

            color:
                var(--muted);

            font-size:
                10px;

            font-weight:
                800;

            text-transform:
                uppercase;

            letter-spacing:
                0.4px;

            border-bottom:
                1px solid var(--border);

            white-space:
                nowrap;
        }


        td {

            padding:
                16px 18px;

            border-bottom:
                1px solid var(--border);

            vertical-align:
                middle;

            font-size:
                11px;

            color:
                var(--text);
        }


        tr:last-child td {

            border-bottom:
                none;
        }


        tbody tr {

            transition:
                background 0.2s ease;
        }


        tbody tr:hover {

            background:
                rgba(168, 85, 247, 0.025);
        }


        /* =================================================
           UPLOADER
        ================================================= */

        .uploader {

            display:
                flex;

            align-items:
                center;

            gap:
                9px;

            min-width:
                150px;
        }


        .uploader-avatar {

            width:
                34px;

            height:
                34px;

            border-radius:
                10px;

            background:
                rgba(168, 85, 247, 0.10);

            color:
                var(--primary-light);

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            font-size:
                11px;

            font-weight:
                800;

            flex-shrink:
                0;
        }


        .uploader-name {

            font-weight:
                800;

            color:
                var(--text);

            font-size:
                11px;
        }


        .role-badge {

            display:
                inline-block;

            margin-top:
                4px;

            padding:
                3px 7px;

            border-radius:
                5px;

            font-size:
                8px;

            font-weight:
                800;

            text-transform:
                uppercase;

            letter-spacing:
                0.3px;
        }


        .role-admin {

            background:
                rgba(245, 158, 11, 0.10);

            color:
                var(--warning);

            border:
                1px solid rgba(245, 158, 11, 0.20);
        }


        .role-professor {

            background:
                rgba(168, 85, 247, 0.10);

            color:
                var(--primary-light);

            border:
                1px solid rgba(168, 85, 247, 0.20);
        }


        .role-student {

            background:
                rgba(22, 163, 74, 0.10);

            color:
                var(--success);

            border:
                1px solid rgba(22, 163, 74, 0.20);
        }


        /* =================================================
           NOTE DETAILS
        ================================================= */

        .note-title {

            color:
                var(--text);

            font-weight:
                800;

            font-size:
                11px;

            margin-bottom:
                3px;
        }


        .note-subject {

            color:
                var(--primary-light);

            font-size:
                9px;

            font-weight:
                800;

            text-transform:
                uppercase;
        }


        .description-text {

            color:
                var(--muted);

            font-size:
                10px;

            line-height:
                1.5;

            max-width:
                280px;

            margin-bottom:
                7px;
        }


        /* =================================================
           VIEW FILE BUTTON
        ================================================= */

        .file-link {

            display:
                inline-flex;

            align-items:
                center;

            justify-content:
                center;

            gap:
                6px;

            color:
                var(--primary-light);

            font-size:
                9px;

            font-weight:
                800;

            padding:
                7px 10px;

            border-radius:
                7px;

            border:
                1px solid rgba(168, 85, 247, 0.25);

            background:
                rgba(168, 85, 247, 0.06);

            transition:
                0.2s;

            white-space:
                nowrap;
        }


        .file-link:hover {

            color:
                #ffffff;

            background:
                var(--primary-light);

            border-color:
                var(--primary-light);

            transform:
                translateY(-1px);
        }


        .file-link svg {

            width:
                13px;

            height:
                13px;

            stroke:
                currentColor;
        }


        .date-text {

            color:
                var(--muted);

            font-size:
                10px;

            white-space:
                nowrap;
        }


        /* =================================================
           STATUS
        ================================================= */

        .status-badge {

            display:
                inline-flex;

            align-items:
                center;

            gap:
                5px;

            padding:
                5px 8px;

            border-radius:
                6px;

            font-size:
                8px;

            font-weight:
                800;

            text-transform:
                uppercase;
        }


        .status-badge::before {

            content:
                '';

            width:
                5px;

            height:
                5px;

            border-radius:
                50%;
        }


        .status-approved {

            background:
                rgba(22, 163, 74, 0.10);

            color:
                var(--success);

            border:
                1px solid rgba(22, 163, 74, 0.20);
        }


        .status-approved::before {

            background:
                var(--success);
        }


        .status-pending {

            background:
                rgba(245, 158, 11, 0.10);

            color:
                var(--warning);

            border:
                1px solid rgba(245, 158, 11, 0.20);
        }


        .status-pending::before {

            background:
                var(--warning);
        }

        .status-rejected {

            background:
                rgba(220, 38, 38, 0.10);

            color:
                #dc2626;

            border:
                1px solid rgba(220, 38, 38, 0.22);
        }

        .status-rejected::before {

            background:
                #dc2626;
        }

        .ai-note-label,
        .ai-note-reason {

            margin-top:
                6px;

            font-size:
                10px;

            line-height:
                1.5;

            overflow-wrap:
                anywhere;

            color:
                var(--muted);
        }

        .ai-note-reason {

            padding:
                6px 8px;

            border-radius:
                7px;

            background:
                rgba(168, 85, 247, 0.10);
        }


        /* =================================================
           ACTION BUTTONS
        ================================================= */

        .action-buttons {

            display:
                flex;

            align-items:
                center;

            flex-wrap:
                wrap;

            gap:
                6px;
        }


        .action-form {

            margin:
                0;
        }


        .action-btn {

            border:
                1px solid var(--border);

            background:
                var(--card);

            color:
                var(--text);

            padding:
                7px 10px;

            border-radius:
                7px;

            font-size:
                9px;

            font-weight:
                800;

            cursor:
                pointer;

            transition:
                0.2s;

            white-space:
                nowrap;
        }


        .approve-btn {

            color:
                var(--success);

            border-color:
                rgba(22, 163, 74, 0.25);

            background:
                rgba(22, 163, 74, 0.06);
        }


        .approve-btn:hover {

            background:
                var(--success);

            color:
                #ffffff;

            border-color:
                var(--success);
        }


        .reject-btn {

            color:
                #d97706;

            border-color:
                rgba(245, 158, 11, 0.35);

            background:
                rgba(245, 158, 11, 0.08);
        }


        .reject-btn:hover {

            background:
                #f59e0b;

            color:
                #ffffff;

            border-color:
                #f59e0b;
        }


        .delete-btn {

            color:
                var(--danger);

            border-color:
                rgba(220, 38, 38, 0.25);

            background:
                rgba(220, 38, 38, 0.05);
        }


        .delete-btn:hover {

            background:
                var(--danger);

            color:
                #ffffff;

            border-color:
                var(--danger);
        }


        /* =================================================
           EMPTY STATE
        ================================================= */

        .empty-state {

            text-align:
                center;

            padding:
                55px 20px;
        }


        .empty-icon {

            width:
                58px;

            height:
                58px;

            margin:
                0 auto 12px;

            border-radius:
                16px;

            background:
                rgba(168, 85, 247, 0.08);

            color:
                var(--primary-light);

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            font-size:
                24px;
        }


        .empty-title {

            color:
                var(--text);

            font-size:
                14px;

            font-weight:
                800;

            margin-bottom:
                4px;
        }


        .empty-text {

            color:
                var(--muted);

            font-size:
                11px;
        }


        /* =================================================
           MOBILE
        ================================================= */

        @media (max-width: 1000px) {

            .stats-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }
        }


        @media (max-width: 768px) {

            .topbar {

                padding:
                    20px 20px 20px 76px;
            }


            .content {

                padding:
                    24px 20px 35px;
            }


            .stats-grid {

                grid-template-columns:
                    1fr;
            }


            .back-btn {

                top:
                    17px;

                left:
                    17px;

                width:
                    40px;

                height:
                    40px;
            }
        }


        @media (max-width: 600px) {

            .topbar {

                min-height:
                    70px;

                align-items:
                    flex-start;

                padding:
                    18px 16px 18px 68px;
            }


            .page-heading h1 {

                font-size:
                    18px;
            }


            .topbar-left p {

                font-size:
                    10px;

                line-height:
                    1.4;
            }


            .content {

                padding:
                    20px 14px 30px;
            }


            .page-title {

                font-size:
                    21px;
            }


            .page-description {

                font-size:
                    11px;

                line-height:
                    1.5;
            }


            .filter-card {

                align-items:
                    flex-start;

                flex-direction:
                    column;
            }


            .filter-buttons {

                width:
                    100%;
            }


            .filter-btn {

                flex:
                    1;

                justify-content:
                    center;
            }


            .table-header {

                padding:
                    16px;
            }


            .file-link {

                font-size:
                    8px;

                padding:
                    7px 9px;
            }
        }

    /* =====================================================
       WEBSITE-MATCHED ADMIN UI + SIDEBAR
    ====================================================== */
    :root {
        --primary:#7c3aed;
        --primary-light:#c084fc;
        --pink:#db2777; --violet:#7c3aed; --blue:#2563eb;
        --gradient:linear-gradient(120deg,#7c3aed 0%,#db2777 52%,#2563eb 100%);
        --glow:rgba(124,58,237,.18);
        --background:#f8f5ff; --card:rgba(255,255,255,.78);
        --text:#1b1533; --muted:#66617f;
        --border:rgba(124,58,237,.14);
        --shadow:0 12px 32px rgba(76,29,149,.12);
    }
    body.dark-mode {
        --background:#0b0718; --card:rgba(255,255,255,.045);
        --text:#faf7ff; --muted:#b9aed6;
        --border:rgba(168,85,247,.22);
        --shadow:0 12px 32px rgba(5,2,16,.46);
    }

    .topbar { background:var(--card); border-bottom:1px solid var(--border); backdrop-filter:blur(18px); padding-left:30px; z-index:400; }
    .page-heading h1 { font-size:1.4rem; font-weight:800; letter-spacing:-.04em; }
    .page-heading p { font-size:.78rem; color:var(--muted); margin-top:4px; }
    .stat-card,.filter-card,.table-card {
        background:var(--card); border:1px solid var(--border);
        border-radius:20px; box-shadow:var(--shadow); backdrop-filter:blur(14px);
    }
    .stat-icon { background:linear-gradient(140deg,rgba(168,85,247,.16),rgba(76,201,255,.12)); color:var(--pink); }
    .stat-icon svg { width:19px; height:19px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
    .filter-btn.active { background:var(--gradient)!important; color:#ffffff!important; border-color:transparent!important; }
    .action-btn.approve-btn { background:var(--gradient)!important; color:#ffffff!important; border-color:transparent!important; }

    /* =====================================================
       FIT-TO-SCREEN: scales with the monitor size
    ====================================================== */
    .content { padding:clamp(16px,2.2vw,30px); max-width:100%; }
    .page-header { margin-bottom:clamp(14px,1.8vw,24px); }
    .stats-grid {
        grid-template-columns:repeat(auto-fit,minmax(clamp(150px,16vw,210px),1fr));
        gap:clamp(10px,1.2vw,16px);
        margin-bottom:clamp(12px,1.5vw,22px);
    }
    .stat-card { padding:clamp(12px,1.4vw,18px); gap:clamp(9px,1vw,14px); }
    .filter-card { padding:clamp(11px,1.2vw,15px); margin-bottom:clamp(12px,1.4vw,18px); gap:clamp(10px,1vw,15px); }
    .filter-buttons { gap:clamp(5px,.6vw,8px); }
    .filter-btn { padding:clamp(7px,.8vw,9px) clamp(9px,1vw,13px); font-size:clamp(.7rem,.9vw,.8rem); }
    .table-header { padding:clamp(12px,1.4vw,18px) clamp(14px,1.6vw,20px); }
    .table-wrapper { width:100%; overflow-x:auto; }
    table {
        min-width:min(900px,100%);
        table-layout:auto;
    }
    th,td {
        padding:clamp(9px,1vw,13px) clamp(9px,1.1vw,16px);
        font-size:clamp(.72rem,.9vw,.82rem);
        word-break:break-word;
        overflow-wrap:anywhere;
    }
    .action-buttons { flex-wrap:wrap; gap:6px; }
    .empty-state { padding:clamp(28px,5vw,55px) 16px; }
    .empty-icon { width:clamp(44px,5vw,58px); height:clamp(44px,5vw,58px); }
    .empty-icon svg { width:60%; height:60%; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }

    @media(max-width:760px) {
        table { min-width:0; font-size:.72rem; }
        th,td { padding:8px 9px; }
        .table-wrapper { overflow-x:visible; }
    }

    /* =====================================================
       COMPACT PRO FINISH — dense, no wasted vertical space
    ====================================================== */
    .topbar { min-height:66px; }
    .topbar::before {
        content:''; position:absolute; left:0; top:0; bottom:0; width:4px;
        background:var(--gradient);
    }
    .page-heading h1 { font-size:1.3rem; }
    .content { padding-top:20px; }

    .page-header { display:flex; align-items:end; justify-content:space-between; gap:14px; flex-wrap:wrap; }
    .page-title { font-size:1.25rem; font-weight:800; letter-spacing:-.035em; }
    .page-description { font-size:.78rem; color:var(--muted); }

    .stat-card { min-height:82px; }
    .stat-icon { width:42px; height:42px; flex:0 0 42px; }
    .stat-label { font-size:.68rem; text-transform:uppercase; letter-spacing:.08em; }
    .stat-number { font-size:1.7rem; font-weight:800; letter-spacing:-.05em; line-height:1.1; }
    .stat-card.pending .stat-icon { background:rgba(245,158,11,.14); color:#f59e0b; }
    .stat-card.approved .stat-icon { background:rgba(34,197,94,.14); color:#22c55e; }

    .filter-card { padding:12px 14px; }
    .filter-title { font-size:.78rem; }
    .filter-subtitle { font-size:.66rem; }
    .filter-btn { padding:7px 12px; font-size:.76rem; }

    .table-card { margin-top:0; }
    .table-header { padding:14px 18px; }
    .table-title { font-size:.92rem; }
    .table-description { font-size:.7rem; }
    th { font-size:.68rem; text-transform:uppercase; letter-spacing:.07em; }
    tbody tr { transition:background .15s ease; }
    tbody tr:hover { background:rgba(168,85,247,.06); }

    .empty-state { padding:34px 16px; }
    .empty-icon {
        border-radius:14px;
        background:linear-gradient(140deg,rgba(168,85,247,.14),rgba(76,201,255,.12));
        color:var(--violet);
        box-shadow:0 10px 28px var(--glow);
    }
    .empty-title { font-size:1rem; letter-spacing:-.02em; }
    .empty-text { font-size:.8rem; }

    /* =====================================================
       PRO OVERVIEW REDESIGN — visually distinct upgrade
    ====================================================== */
    .page-header {
        position:relative; overflow:hidden;
        padding:clamp(16px,2vw,24px) clamp(18px,2.2vw,28px);
        border:1px solid rgba(168,85,247,.32); border-radius:20px;
        background:
            radial-gradient(circle at 12% 10%,rgba(168,85,247,.15),transparent 45%),
            radial-gradient(circle at 88% 90%,rgba(76,201,255,.15),transparent 45%),
            var(--card);
        box-shadow:var(--shadow); backdrop-filter:blur(14px);
    }
    .page-title { font-size:clamp(1.35rem,2.4vw,1.9rem); letter-spacing:-.045em; }
    .page-description { font-size:.84rem; max-width:640px; line-height:1.6; }

    .stat-card { position:relative; overflow:hidden; border-radius:16px; }
    .stat-card::after {
        content:''; position:absolute; left:0; right:0; bottom:0; height:3px;
        background:var(--gradient); opacity:.8;
    }
    .stat-card.pending::after { background:#f59e0b; }
    .stat-card.approved::after { background:#22c55e; }

    .filter-card {
        border-radius:16px;
        background:radial-gradient(circle at 50% 0%,rgba(168,85,247,.1),transparent 60%),var(--card);
    }
    .table-card { border-radius:20px; }
    .table-header { background:linear-gradient(90deg,rgba(168,85,247,.08),transparent); }

    .empty-icon {
        width:64px; height:64px; border-radius:50%;
        border:1px solid rgba(168,85,247,.4);
        background:linear-gradient(140deg,rgba(168,85,247,.16),rgba(76,201,255,.12));
        color:var(--violet);
    }
    .empty-icon svg { width:30px; height:30px; }
    .empty-title { font-size:1.1rem; margin-bottom:6px; }
    .empty-actions { margin-top:14px; }
    .empty-actions a {
        display:inline-flex; align-items:center; gap:7px;
        padding:9px 16px; border:1px solid rgba(168,85,247,.45); border-radius:10px;
        background:rgba(168,85,247,.12); color:var(--text);
        font-size:.78rem; font-weight:800; text-decoration:none;
    }
    .empty-actions a:hover { background:rgba(168,85,247,.22); }

    /* =====================================================
       DASHBOARD-STYLE SIDEBAR
    ====================================================== */
    .sidebar {
        width:250px;
        background:var(--card);
        border-right:1px solid var(--border);
        padding:25px 18px;
        position:fixed;
        top:0; bottom:0; left:0;
        z-index:1000;
        overflow-y:auto;
        backdrop-filter:blur(18px);
        -webkit-backdrop-filter:blur(18px);
    }

    .logo-section {
        display:flex;
        align-items:center;
        gap:12px;
        padding:5px 10px 25px;
        border-bottom:1px solid var(--border);
        margin-bottom:25px;
    }

    .logo-text {
        font-size:21px;
        font-weight:800;
        letter-spacing:-.03em;
        color:var(--violet);
    }

    body.dark-mode .logo-text { color:#ffffff; }

    .admin-label {
        font-size:13px;
        font-weight:700;
        color:var(--text);
        padding:0 10px 4px;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap;
    }

    .admin-role-label {
        font-size:11px;
        color:var(--muted);
        padding:0 10px 18px;
    }

    .sidebar-menu {
        display:flex;
        flex-direction:column;
        gap:7px;
    }

    .sidebar-link {
        display:flex;
        align-items:center;
        gap:12px;
        padding:12px 14px;
        border-radius:10px;
        color:var(--muted);
        text-decoration:none;
        font-size:14px;
        font-weight:600;
        transition:0.2s ease;
    }

    .sidebar-link:hover {
        background:rgba(168,85,247,.10);
        color:var(--violet);
    }

    .sidebar-link.active {
        background:linear-gradient(105deg,rgba(168,85,247,.18),rgba(168,85,247,.28));
        color:var(--text);
    }

    .sidebar-icon {
        width:22px;
        height:22px;
        display:flex;
        align-items:center;
        justify-content:center;
        flex-shrink:0;
    }

    .sidebar-icon svg {
        width:19px;
        height:19px;
        display:block;
        fill:none;
        stroke:currentColor;
        stroke-width:2;
        stroke-linecap:round;
        stroke-linejoin:round;
    }

    .main {
        margin-left:250px;
        width:auto;
    }

    @media (max-width:768px) {
        .sidebar { display:none; }
        .main { margin-left:0; }
    }
    </style>
    <link rel="stylesheet" href="admin_dark_controls.css">
    <link rel="stylesheet" href="../assets/back-button.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
</head>


<body>

    <!-- =====================================================
         SIDEBAR
    ===================================================== -->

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
                class="sidebar-link active"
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

            <!-- ADMIN ANNOUNCEMENT -->

            <a
                href="announcement_control.php"
                class="sidebar-link"
            >

                <span class="sidebar-icon">

                    <svg viewBox="0 0 24 24">
                        <path d="M3 10v4a1 1 0 0 0 1 1h2l4 4V5L6 9H4a1 1 0 0 0-1 1z"></path>
                        <path d="M15 8a5 5 0 0 1 0 8"></path>
                    </svg>

                </span>

                <span>
                    Admin Announcement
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
         MAIN
    ===================================================== -->

    <div class="main">

        <!-- =================================================
             TOPBAR
        ================================================== -->

        <header class="topbar">

            <div class="page-heading">

                <h1>
                    Manage Notes
                </h1>

            </div>

        </header>


        <!-- =================================================
             CONTENT
        ================================================= -->

        <main class="content">

            <!-- PAGE HEADER -->

            <div class="page-header">

                <div>

                    <h2 class="page-title">
                        Shared Notes
                    </h2>

                    <p class="page-description">
                        Approve or remove shared learning materials.
                    </p>

                </div>

            </div>


            <!-- =================================================
                 STATISTICS
            ================================================== -->

            <div class="stats-grid">

                <!-- TOTAL -->

                <div class="stat-card">

                    <div class="stat-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v16H4z"></path><path d="M8 8h8"></path><path d="M8 12h8"></path><path d="M8 16h5"></path></svg>
                    </div>

                    <div>

                        <div class="stat-label">
                            Total Notes
                        </div>

                        <div class="stat-number">
                            <?php echo number_format($total_notes); ?>
                        </div>

                    </div>

                </div>


                <!-- PENDING -->

                <div class="stat-card pending">

                    <div class="stat-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v6"></path><path d="M12 17h.01"></path></svg>
                    </div>

                    <div>

                        <div class="stat-label">
                            Pending Approval
                        </div>

                        <div class="stat-number">
                            <?php echo number_format($pending_notes); ?>
                        </div>

                    </div>

                </div>


                <!-- APPROVED -->

                <div class="stat-card approved">

                    <div class="stat-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><path d="m9 15 2 2 4-4"></path></svg>
                    </div>

                    <div>

                        <div class="stat-label">
                            Approved Notes
                        </div>

                        <div class="stat-number">
                            <?php echo number_format($approved_notes); ?>
                        </div>

                    </div>

                </div>

            </div>


            <!-- =================================================
                 FILTER
            ================================================== -->

            <div class="filter-card">

                <div>

                    <div class="filter-title">
                        Filter Notes
                    </div>

                    <div class="filter-subtitle">
                        Filter notes by status.
                    </div>

                </div>


                <div class="filter-buttons">

                    <a
                        href="<?php echo e($current_page); ?>?filter=all"
                        class="filter-btn <?php echo $filter === 'all' ? 'active' : ''; ?>"
                    >

                        All Notes

                        <span class="filter-count">
                            <?php echo number_format($total_notes); ?>
                        </span>

                    </a>


                    <a
                        href="<?php echo e($current_page); ?>?filter=pending"
                        class="filter-btn <?php echo $filter === 'pending' ? 'active' : ''; ?>"
                    >

                        Pending

                        <span class="filter-count">
                            <?php echo number_format($pending_notes); ?>
                        </span>

                    </a>


                    <a
                        href="<?php echo e($current_page); ?>?filter=approved"
                        class="filter-btn <?php echo $filter === 'approved' ? 'active' : ''; ?>"
                    >

                        Approved

                        <span class="filter-count">
                            <?php echo number_format($approved_notes); ?>
                        </span>

                    </a>


                    <a
                        href="<?php echo e($current_page); ?>?filter=rejected"
                        class="filter-btn <?php echo $filter === 'rejected' ? 'active' : ''; ?>"
                    >

                        Rejected by AI

                        <span class="filter-count">
                            <?php echo number_format($rejected_notes); ?>
                        </span>

                    </a>

                </div>

            </div>


            <!-- =================================================
                 TABLE CARD
            ================================================== -->

            <div class="table-card">

                <div class="table-header">

                    <div>

                        <div class="table-title">

                            <?php

                            if ($filter === 'pending') {

                                echo 'Pending Notes';

                            } elseif ($filter === 'approved') {

                                echo 'Approved Notes';

                            } elseif ($filter === 'rejected') {

                                echo 'Rejected Notes';

                            } else {

                                echo 'All Shared Notes';
                            }

                            ?>

                        </div>


                        <div class="table-description">

                            All uploaded learning materials.

                        </div>

                        <span class="ai-live-chip" title="AI reads new uploads automatically while this page is open">
                            <span class="ai-live-dot" aria-hidden="true"></span>
                            AI Review Live<?= (int) $pending_notes > 0 ? ' · ' . (int) $pending_notes . ' pending' : '' ?>
                        </span>

                    </div>

                </div>


                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>

                                <th>
                                    Uploader
                                </th>

                                <th>
                                    Note
                                </th>

                                <th>
                                    Description / File
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Date Uploaded
                                </th>

                                <th>
                                    Actions
                                </th>

                            </tr>

                        </thead>


                        <tbody>

                            <?php if (!empty($notes)): ?>

                                <?php foreach ($notes as $note): ?>

                                    <?php

                                    $uploader_name =
                                        $note['uploader_name']
                                        ?? 'Unknown User';

                                    $uploader_role =
                                        strtolower(
                                            $note['uploader_role']
                                            ?? 'student'
                                        );

                                    $uploader_initial =
                                        strtoupper(
                                            substr(
                                                $uploader_name,
                                                0,
                                                1
                                            )
                                        );

                                    if ($uploader_initial === '') {
                                        $uploader_initial = 'U';
                                    }

                                    $note_status =
                                        strtolower(
                                            $note['status']
                                            ?? 'approved'
                                        );

                                    $note_title =
                                        $note['title']
                                        ?? 'Untitled Note';

                                    $note_subject =
                                        $note['institute']
                                        ?? 'General';

                                    $note_description =
                                        $note['description']
                                        ?? '';

                                    $file_path =
                                        $note['file_path']
                                        ?? '';

                                    ?>


                                    <tr>

                                        <!-- UPLOADER -->

                                        <td>

                                            <div class="uploader">

                                                <div class="uploader-avatar">

                                                    <?php
                                                    echo e(
                                                        $uploader_initial
                                                    );
                                                    ?>

                                                </div>


                                                <div>

                                                    <div class="uploader-name">

                                                        <?php
                                                        echo e(
                                                            $uploader_name
                                                        );
                                                        ?>

                                                    </div>


                                                    <span
                                                        class="role-badge role-<?php echo e($uploader_role); ?>"
                                                    >

                                                        <?php
                                                        echo e(
                                                            ucfirst(
                                                                $uploader_role
                                                            )
                                                        );
                                                        ?>

                                                    </span>

                                                </div>

                                            </div>

                                        </td>


                                        <!-- NOTE -->

                                        <td>

                                            <div class="note-title">

                                                <?php
                                                echo e(
                                                    $note_title
                                                );
                                                ?>

                                            </div>


                                            <div class="note-subject">

                                                <?php
                                                echo e(
                                                    $note_subject
                                                );
                                                ?>

                                            </div>

                                            <?php if (!empty($note['ai_institute'])): ?>
                                                <div class="ai-note-label">
                                                    AI institute:
                                                    <?php echo e($note['ai_institute']); ?>
                                                </div>
                                            <?php endif; ?>

                                        </td>


                                        <!-- DESCRIPTION / FILE -->

                                        <td>

                                            <div class="description-text">

                                                <?php

                                                if (
                                                    $note_description !== ''
                                                ) {

                                                    echo e(
                                                        $note_description
                                                    );

                                                } else {

                                                    echo
                                                        'No description provided.';
                                                }

                                                ?>

                                            </div>

                                            <?php if (!empty($note['ai_status'])): ?>
                                                <div class="ai-note-reason">
                                                    AI (<?php echo e($note['ai_status']); ?>):
                                                    <?php echo e($note['ai_reason'] ?? 'No details.'); ?>
                                                </div>
                                            <?php endif; ?>


                                            <?php if ($file_path !== ''): ?>

                                                <a
                                                    href="note_view.php?note_id=<?php echo (int)$note['id']; ?>"
                                                    class="file-link"
                                                    title="View this note before downloading"
                                                >

                                                    <svg
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="2"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                    >

                                                        <path
                                                            d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6z"
                                                        ></path>

                                                        <circle
                                                            cx="12"
                                                            cy="12"
                                                            r="3"
                                                        ></circle>

                                                    </svg>

                                                    View File

                                                </a>

                                            <?php endif; ?>

                                        </td>


                                        <!-- STATUS -->

                                        <td>

                                            <span
                                                class="status-badge status-<?php echo e($note_status); ?>"
                                            >

                                                <?php
                                                echo e(
                                                    ucfirst(
                                                        $note_status
                                                    )
                                                );
                                                ?>

                                            </span>

                                        </td>


                                        <!-- DATE -->

                                        <td>

                                            <div class="date-text">

                                                <?php

                                                if (
                                                    !empty(
                                                        $note['created_at']
                                                    )
                                                ) {

                                                    echo e(
                                                        date(
                                                            'M d, Y',
                                                            strtotime(
                                                                $note['created_at']
                                                            )
                                                        )
                                                    );

                                                } else {

                                                    echo '—';
                                                }

                                                ?>

                                            </div>

                                        </td>


                                        <!-- ACTIONS -->

                                        <td>

                                            <div class="action-buttons">

                                                <?php
                                                $aiStatus = strtolower(trim((string) ($note['ai_status'] ?? '')));
                                                $aiReason = trim((string) ($note['ai_reason'] ?? ''));

                                                if (
                                                    $note_status === 'pending' &&
                                                    ($aiStatus !== '' || $aiReason !== '')
                                                ):
                                                    $aiText = $aiStatus === 'approved'
                                                        ? 'AI suggests APPROVE'
                                                        : ($aiStatus === 'rejected'
                                                            ? 'AI suggests REJECT'
                                                            : 'AI unsure — needs your review');
                                                ?>

                                                    <div
                                                        class="ai-suggestion"
                                                        style="width:100%;margin:0 0 8px;padding:8px 10px;border:1px solid #a855f7;border-radius:8px;font-size:.72rem;line-height:1.5;"
                                                    >
                                                        🤖 <strong><?php echo e($aiText); ?></strong><?php echo $aiReason !== '' ? ' — ' . e($aiReason) : ''; ?>
                                                    </div>

                                                <?php endif; ?>

                                                <?php
                                                if (
                                                    $note_status === 'pending'
                                                ):
                                                ?>

                                                    <form
                                                        method="POST"
                                                        class="action-form approve-form"
                                                    >

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?php echo e($csrf_token); ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="approve"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="note_id"
                                                            value="<?php echo (int)$note['id']; ?>"
                                                        >

                                                        <button
                                                            type="submit"
                                                            class="action-btn approve-btn"
                                                        >

                                                            ✓ Approve

                                                        </button>

                                                    </form>

                                                    <form
                                                        method="POST"
                                                        class="action-form reject-form"
                                                    >

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?php echo e($csrf_token); ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="reject"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="note_id"
                                                            value="<?php echo (int)$note['id']; ?>"
                                                        >

                                                        <button
                                                            type="submit"
                                                            class="action-btn reject-btn"
                                                        >

                                                            ✕ Reject

                                                        </button>

                                                    </form>

                                                <?php endif; ?>


                                                <!-- DELETE -->

                                                <form
                                                    method="POST"
                                                    class="action-form delete-form"
                                                >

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
                                                        name="note_id"
                                                        value="<?php echo (int)$note['id']; ?>"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="action-btn delete-btn"
                                                    >

                                                        Delete

                                                    </button>

                                                </form>

                                            </div>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="6">

                                        <div class="empty-state">

                                            <div class="empty-icon">
                                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                                    <path d="M4 4h16v16H4z"></path>
                                                    <path d="M8 8h8"></path>
                                                    <path d="M8 12h8"></path>
                                                    <path d="M8 16h5"></path>
                                                </svg>
                                            </div>

                                            <div class="empty-title">
                                                No notes found
                                            </div>

                                            <div class="empty-text">
                                                No notes match this filter yet.
                                            </div>

                                            <div class="empty-actions">
                                                <a href="manage_notes.php">Refresh list</a>
                                            </div>

                                        </div>

                                    </td>

                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>

        </main>

    </div>


    <!-- =====================================================
         JAVASCRIPT
    ====================================================== -->

    <script>

        // =================================================
        // AUTOMATIC THEME
        // =================================================

        function applyNoteSphereTheme() {

            const savedTheme =
                localStorage.getItem(
                    'notesphere_admin_theme'
                );

            document.body.classList.toggle(
                'dark-mode',
                savedTheme === 'dark'
            );
        }

        applyNoteSphereTheme();


        // =================================================
        // WATCH FOR THEME CHANGES
        // =================================================

        window.addEventListener(
            'storage',
            function (event) {

                if (
                    event.key ===
                    'notesphere_admin_theme'
                ) {

                    applyNoteSphereTheme();
                }
            }
        );


        // =================================================
        // APPROVE CONFIRMATION
        // =================================================

        const approveForms =
            document.querySelectorAll(
                '.approve-form'
            );


        approveForms.forEach(
            function (form) {

                form.addEventListener(
                    'submit',
                    function (event) {

                        event.preventDefault();

                        Swal.fire({

                            title:
                                'Approve this note?',

                            text:
                                'Once approved, the note can be made available to users.',

                            icon:
                                'question',

                            showCancelButton:
                                true,

                            confirmButtonText:
                                'Yes, approve it',

                            cancelButtonText:
                                'Cancel',

                            reverseButtons:
                                true,

                            confirmButtonColor:
                                '#16a34a',

                            cancelButtonColor:
                                '#6b7280'

                        }).then(
                            function (result) {

                                if (
                                    result.isConfirmed
                                ) {

                                    form.submit();
                                }

                            }
                        );

                    }
                );

            }
        );


        // =================================================
        // REJECT CONFIRMATION
        // =================================================

        const rejectForms =
            document.querySelectorAll(
                '.reject-form'
            );


        rejectForms.forEach(
            function (form) {

                form.addEventListener(
                    'submit',
                    function (event) {

                        event.preventDefault();

                        Swal.fire({

                            title:
                                'Reject this note?',

                            text:
                                'The uploader will be told the note was not approved.',

                            icon:
                                'warning',

                            showCancelButton:
                                true,

                            confirmButtonText:
                                'Yes, reject it',

                            cancelButtonText:
                                'Cancel',

                            reverseButtons:
                                true,

                            confirmButtonColor:
                                '#f59e0b',

                            cancelButtonColor:
                                '#6b7280'

                        }).then(
                            function (result) {

                                if (
                                    result.isConfirmed
                                ) {

                                    form.submit();
                                }

                            }
                        );

                    }
                );

            }
        );


        // =================================================
        // DELETE CONFIRMATION
        // =================================================

        const deleteForms =
            document.querySelectorAll(
                '.delete-form'
            );


        deleteForms.forEach(
            function (form) {

                form.addEventListener(
                    'submit',
                    function (event) {

                        event.preventDefault();

                        Swal.fire({

                            title:
                                'Delete this note?',

                            text:
                                'This action cannot be undone.',

                            icon:
                                'warning',

                            showCancelButton:
                                true,

                            confirmButtonText:
                                'Yes, delete it',

                            cancelButtonText:
                                'Cancel',

                            reverseButtons:
                                true,

                            confirmButtonColor:
                                '#dc2626',

                            cancelButtonColor:
                                '#6b7280'

                        }).then(
                            function (result) {

                                if (
                                    result.isConfirmed
                                ) {

                                    form.submit();
                                }

                            }
                        );

                    }
                );

            }
        );


        // =================================================
        // PHP SUCCESS MESSAGE
        // =================================================

        <?php if (!empty($message)): ?>

        Swal.fire({

            icon:
                'success',

            title:
                'Success!',

            text:
                <?php echo json_encode($message); ?>,

            confirmButtonColor:
                '#233961'

        });

        <?php endif; ?>


        // =================================================
        // PHP ERROR MESSAGE
        // =================================================

        <?php if (!empty($error)): ?>

        Swal.fire({

            icon:
                'error',

            title:
                'Something went wrong',

            text:
                <?php echo json_encode($error); ?>,

            confirmButtonColor:
                '#dc2626'

        });

        <?php endif; ?>

    </script>


    <!-- =====================================================
         SIDEBAR ACTIVE LINK
    ====================================================== -->

    <script>

        (function () {

            var path =
                window.location.pathname
                    .split('/')
                    .pop() || 'manage_notes.php';

            document
                .querySelectorAll('.sidebar-link')
                .forEach(function (link) {

                    var href = (
                        link.getAttribute('href') || ''
                    )
                        .split('/')
                        .pop()
                        .split('?')[0];

                    link.classList.toggle(
                        'active',
                        Boolean(href) && href === path
                    );
                });

        })();

    </script>

<?php include __DIR__ . '/admin_guide.php'; ?>
<?php include __DIR__ . '/admin_notification_bell.php'; ?>
    <script>
        // Auto-review pending notes in Manage Notes (admin-side AI assist).
        // Runs oldest-first and keeps polling so new uploads are checked
        // while this page stays open.
        window.addEventListener('load', function () {
            var changed = false;
            var rounds = 0;
            var lastRemaining = null;
            var running = false;

            function finish() {
                running = false;

                if (changed) {
                    changed = false;
                    window.setTimeout(function () { window.location.reload(); }, 300);
                }
            }

            function reviewNext() {
                if (rounds >= 25) { finish(); return; }
                rounds++;

                fetch('../api/review_pending_notes.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                }).then(function (r) { return r.ok ? r.json() : null; })
                  .then(function (data) {
                      if (!data || !data.ok) { finish(); return; }

                      if ((data.approved || 0) + (data.rejected || 0) > 0) {
                          changed = true;
                      }

                      var remaining = Number(data.remaining || 0);
                      var advanced = lastRemaining === null || remaining < lastRemaining;
                      lastRemaining = remaining;

                      // Continue only while notes are actually being processed;
                      // a note the AI cannot decide stays for the admin.
                      if (remaining > 0 && advanced && Number(data.reviewed || 0) > 0) {
                          window.setTimeout(reviewNext, 350);
                      } else {
                          finish();
                      }
                  })
                  .catch(finish);
            }

            function start() {
                if (running || document.hidden) return;
                running = true;
                rounds = 0;
                lastRemaining = null;
                reviewNext();
            }

            start();

            // Stay live: pick up notes uploaded after this page was opened.
            window.setInterval(start, 20000);
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden) start();
            });
        });
    </script>
</body>

</html>