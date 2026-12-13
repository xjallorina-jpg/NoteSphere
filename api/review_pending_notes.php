<?php
declare(strict_types=1);

session_name('NOTESPHERESESSID');
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/gemini_content_moderation.php';
require_once __DIR__ . '/../includes/note_ai_review.php';
require_once __DIR__ . '/../includes/user_notifications.php';

/** @var PDO $conn */

ns_note_ai_ensure_columns($conn);

$limit = 1;
$reviewed = 0;
$approved = 0;
$rejected = 0;
$pending = 0;

// Oldest uploads are checked first; a new upload simply joins the end.
// Notes the AI already looked at are skipped for a day so one unclear note
// cannot block the whole queue.
try {
    $stmt = $conn->prepare(
        "SELECT id, user_id, title, description, content, institute, file_path, note_type, dedupe_key
         FROM notes
         WHERE status = 'pending'
           AND (ai_checked_at IS NULL OR ai_checked_at < NOW() - INTERVAL 1 DAY)
         ORDER BY created_at ASC, id ASC
         LIMIT " . (int) $limit
    );
    $stmt->execute();
    $notes = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load pending notes.']);
    exit;
}

foreach ($notes as $note) {
    $noteId = (int) ($note['id'] ?? 0);
    $ownerId = (int) ($note['user_id'] ?? 0);
    $title = (string) ($note['title'] ?? '');
    $description = (string) ($note['description'] ?? '');
    $content = (string) ($note['content'] ?? '');
    $institute = strtoupper(trim((string) ($note['institute'] ?? '')));
    $filePath = trim((string) ($note['file_path'] ?? ''));
    $noteType = (string) ($note['note_type'] ?? 'upload');

    // Claim the note first so two tabs or two admins can never review and
    // approve the same note twice.
    try {
        $claim = $conn->prepare(
            "UPDATE notes
             SET ai_checked_at = NOW()
             WHERE id = ?
               AND status = 'pending'
               AND (ai_checked_at IS NULL OR ai_checked_at < NOW() - INTERVAL 1 DAY)"
        );
        $claim->execute([$noteId]);

        if ($claim->rowCount() === 0) {
            continue;
        }
    } catch (Throwable $e) {
        continue;
    }

    $files = [];
    if ($noteType !== 'created' && $filePath !== '') {
        $files[] = $filePath;
    }

    try {
        $att = $conn->prepare('SELECT file_path FROM note_attachments WHERE note_id = ? ORDER BY id ASC LIMIT 8');
        $att->execute([$noteId]);
        foreach ($att->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $p = trim((string) ($row['file_path'] ?? ''));
            if ($p !== '' && !in_array($p, $files, true)) {
                $files[] = $p;
            }
        }
    } catch (Throwable $e) {
        // attachment table may be unavailable; main file is enough
    }

    // Read the note (text + images + PDF/Office) with enough time for the AI.
    $review = ns_ai_review_note($title, $description, $institute, $content, $files, 10);
    $reviewed++;

    $finalStatus = ns_note_apply_ai_review($conn, $noteId, $ownerId, $title, $review);

    if ($finalStatus === 'approved') {
        $approved++;
    } elseif ($finalStatus === 'rejected') {
        $rejected++;
    } else {
        $pending++;
    }
}

try {
    $remaining = (int) $conn->query(
        "SELECT COUNT(*) FROM notes WHERE status = 'pending'"
    )->fetchColumn();
} catch (Throwable $e) {
    $remaining = 0;
}

echo json_encode([
    'ok' => true,
    'reviewed' => $reviewed,
    'approved' => $approved,
    'rejected' => $rejected,
    'pending' => $pending,
    'remaining' => $remaining
]);
