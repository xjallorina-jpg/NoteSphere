<?php
/**
 * NoteSphere - database helpers for AI-reviewed note submissions.
 *
 * Adds AI audit columns to `notes` without requiring a manual migration, and
 * stores the decision next to the note so admins can see why it was approved,
 * rejected, or left for manual review.
 */
declare(strict_types=1);

function ns_note_ai_ensure_columns(PDO $conn): void
{
    try {
        $columns = $conn->query('SHOW COLUMNS FROM `notes`')
            ->fetchAll(PDO::FETCH_COLUMN, 0);
    } catch (Throwable $error) {
        error_log('NoteSphere note AI columns read: ' . $error->getMessage());

        return;
    }

    $wanted = [
        'ai_status' => "ALTER TABLE `notes` ADD COLUMN `ai_status` VARCHAR(20) NULL AFTER `status`",
        'ai_reason' => "ALTER TABLE `notes` ADD COLUMN `ai_reason` TEXT NULL AFTER `ai_status`",
        'ai_institute' => "ALTER TABLE `notes` ADD COLUMN `ai_institute` VARCHAR(10) NULL AFTER `ai_reason`",
        'ai_checked_at' => "ALTER TABLE `notes` ADD COLUMN `ai_checked_at` DATETIME NULL AFTER `ai_institute`",
        'dedupe_key' => "ALTER TABLE `notes` ADD COLUMN `dedupe_key` VARCHAR(80) NULL AFTER `ai_checked_at`"
    ];

    foreach ($wanted as $column => $sql) {
        if (in_array($column, $columns, true)) {
            continue;
        }

        try {
            $conn->exec($sql);
        } catch (Throwable $error) {
            error_log('NoteSphere note AI column ' . $column . ': ' . $error->getMessage());
        }
    }
}

/**
 * Persist the AI decision. Institute is corrected to the AI-detected one when
 * the AI actually approved/rejected the note (not on a manual-review fallback).
 *
 * @param array{status:string,institute:string,reason:string} $review
 * @param ?string $noteStatus Override publication status; null preserves legacy behavior.
 */
function ns_note_ai_save_review(PDO $conn, int $noteId, array $review, ?string $noteStatus = null): void
{
    ns_note_ai_ensure_columns($conn);

    $status = (string) ($review['status'] ?? 'pending');
    $institute = strtoupper(trim((string) ($review['institute'] ?? '')));
    $reason = trim((string) ($review['reason'] ?? ''));

    if (!in_array($status, ['approved', 'rejected', 'pending'], true)) {
        $status = 'pending';
    }

    if (!in_array($institute, ['ICS', 'ITE', 'IBE'], true)) {
        $institute = '';
    }

    $aiStatus = $status;
    $publicationStatus = $noteStatus ?? $status;

    if ($publicationStatus === 'approved' && $institute === '') {
        // Never auto-publish a note without a valid institute.
        $publicationStatus = 'pending';
        if ($noteStatus === null) {
            $aiStatus = 'pending';
        }
    }

    $sql = "UPDATE `notes`
            SET `status` = ?, `ai_status` = ?, `ai_reason` = ?, `ai_institute` = ?, `ai_checked_at` = NOW()";

    $params = [
        $publicationStatus,
        $aiStatus,
        $reason !== '' ? $reason : null,
        $institute !== '' ? $institute : null
    ];

    if ($institute !== '') {
        // Correct a wrong student selection using the AI classification.
        $sql .= ', `institute` = ?';
        $params[] = $institute;
    }

    $sql .= ' WHERE `id` = ?';
    $params[] = $noteId;

    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
    } catch (Throwable $error) {
        error_log('NoteSphere note AI save review: ' . $error->getMessage());
    }
}

/**
 * Apply an AI review to a note: duplicate guard, status update, and the
 * owner's notification. Shared by the upload flow and the admin queue.
 *
 * @param array{status:string,institute:string,reason:string} $review
 * @return string Final status: approved, rejected, or pending.
 */
function ns_note_apply_ai_review(
    PDO $conn,
    int $noteId,
    int $ownerId,
    string $title,
    array $review
): string {
    require_once __DIR__ . '/user_notifications.php';

    $status = (string) ($review['status'] ?? 'pending');
    $reason = trim((string) ($review['reason'] ?? ''));
    $detected = strtoupper(trim((string) ($review['institute'] ?? '')));

    // Never approve a second copy of the same upload by the same student.
    if ($status === 'approved' && in_array($detected, ['ICS', 'ITE', 'IBE'], true)) {
        try {
            $keyStmt = $conn->prepare('SELECT dedupe_key FROM notes WHERE id = ? LIMIT 1');
            $keyStmt->execute([$noteId]);
            $dedupeKey = trim((string) $keyStmt->fetchColumn());

            if ($dedupeKey !== '') {
                $duplicate = $conn->prepare(
                    "SELECT id
                     FROM notes
                     WHERE user_id = ?
                       AND dedupe_key = ?
                       AND status = 'approved'
                       AND id <> ?
                     LIMIT 1"
                );
                $duplicate->execute([$ownerId, $dedupeKey, $noteId]);

                if ($duplicate->fetchColumn()) {
                    $status = 'rejected';
                    $review['status'] = 'rejected';
                    $review['reason'] = 'Duplicate of a note that is already approved.';
                    $reason = (string) $review['reason'];
                }
            }
        } catch (Throwable $duplicateError) {
            error_log('NoteSphere note AI duplicate check: ' . $duplicateError->getMessage());
        }
    }

    if ($status === 'approved' && in_array($detected, ['ICS', 'ITE', 'IBE'], true)) {
        ns_note_ai_save_review($conn, $noteId, $review, 'approved');

        ns_notify_user(
            $conn,
            $ownerId,
            'Note Approved',
            'Your note "' . $title . '" was approved by AI review and is now published.'
                . ($reason !== '' ? ' (' . $reason . ')' : ''),
            'note_approved',
            'notesphere-note-approved-' . $noteId
        );

        return 'approved';
    }

    if ($status === 'rejected') {
        ns_note_ai_save_review($conn, $noteId, $review, 'rejected');

        ns_notify_user(
            $conn,
            $ownerId,
            'Note Not Approved',
            'Your note "' . $title . '" was not approved by AI review'
                . ($reason !== '' ? ': ' . $reason : '.'),
            'note_rejected',
            'notesphere-note-rejected-' . $noteId
        );

        return 'rejected';
    }

    // Unclear, unreadable, or AI unavailable: an admin decides.
    ns_note_ai_save_review($conn, $noteId, $review, 'pending');

    return 'pending';
}
