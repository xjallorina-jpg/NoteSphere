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
