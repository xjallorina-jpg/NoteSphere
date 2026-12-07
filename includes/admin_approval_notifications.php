<?php
// =============================================================
// NoteSphere - Admin approval notification counters
// Single source of truth for the admin dashboard approval bell.
// Include after includes/db_config.php.
// =============================================================

if (!function_exists('ns_admin_current_user_id')) {

    /** Current administrator id from the active session, or 0. */
    function ns_admin_current_user_id(): int
    {
        return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
    }
}

if (!function_exists('ns_admin_mark_review_notifications_read')) {

    /**
     * Mark flagged-content review notices as read for one administrator.
     *
     * Called when the approval bell is opened or when an administrator lands on
     * the notes/Help Board review pages, so the bell count drops once the
     * administrator has actually seen the flagged content.
     */
    function ns_admin_mark_review_notifications_read(PDO $pdo, ?int $adminId = null): int
    {
        $adminId = $adminId ?? ns_admin_current_user_id();

        if ($adminId <= 0) {
            return 0;
        }

        try {
            $stmt = $pdo->prepare(
                "UPDATE `notifications`
                 SET `is_read` = 1
                 WHERE `type` = 'content_review'
                   AND `is_read` = 0
                   AND `user_id` = ?"
            );
            $stmt->execute([$adminId]);

            return $stmt->rowCount();
        } catch (Throwable $error) {
            error_log(
                'NoteSphere mark admin review notices read failed: ' .
                $error->getMessage()
            );

            return 0;
        }
    }
}

if (!function_exists('ns_admin_approval_counts')) {

    /**
     * @return array{notes:int,help:int,review:int,registrations:int,total:int,latest:int}
     */
    function ns_admin_approval_counts(PDO $pdo): array
    {
        $notes = 0;
        $help = 0;
        $review = 0;
        $registrations = 0;
        $latest = 0;
        $adminId = ns_admin_current_user_id();

        // Pending shared notes
        try {
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM `notes`
                 WHERE LOWER(TRIM(COALESCE(`status`, ''))) = 'pending'"
            );
            $notes = (int) $stmt->fetchColumn();
        } catch (Throwable $ignored) {
            $notes = 0;
        }

        // Pending Help Board posts (schema-safe status column detection)
        try {
            $columns = $pdo->query('SHOW COLUMNS FROM `help_questions`')
                ->fetchAll(PDO::FETCH_COLUMN, 0);

            $statusColumn = null;
            foreach (
                ['moderation_status', 'status', 'approval_status', 'post_status'] as $candidate
            ) {
                if (in_array($candidate, $columns, true)) {
                    $statusColumn = $candidate;
                    break;
                }
            }

            if ($statusColumn !== null) {
                $col = '`' . str_replace('`', '``', $statusColumn) . '`';
                $normalized =
                    "REPLACE(REPLACE(LOWER(TRIM(CAST(" . $col . " AS CHAR))), '_', ' '), '-', ' ')";

                $stmt = $pdo->query(
                    "SELECT COUNT(*) FROM `help_questions`
                     WHERE " . $normalized . " IN (
                         '0', 'pending', 'for approval', 'awaiting approval',
                         'under review', 'for review', 'awaiting review',
                         'waiting for approval', 'submitted', 'unverified',
                         'unapproved'
                     )
                     OR " . $normalized . " LIKE 'pending %'"
                );
                $help = (int) $stmt->fetchColumn();
            }
        } catch (Throwable $ignored) {
            $help = 0;
        }

        // Unread admin review notices already written by ns_notify_admins_review().
        // Count only the signed-in administrator's notices so each admin sees
        // an accurate badge for their own review queue.
        try {
            if ($adminId > 0) {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM `notifications`
                     WHERE `type` = 'content_review'
                       AND `is_read` = 0
                       AND `user_id` = ?"
                );
                $stmt->execute([$adminId]);
                $review = (int) $stmt->fetchColumn();

                $stmt = $pdo->prepare(
                    "SELECT COALESCE(MAX(`notification_id`), 0)
                     FROM `notifications`
                     WHERE `type` = 'content_review'
                       AND `user_id` = ?"
                );
                $stmt->execute([$adminId]);
                $latest = (int) $stmt->fetchColumn();
            } else {
                $stmt = $pdo->query(
                    "SELECT COUNT(*) FROM `notifications`
                     WHERE `type` = 'content_review' AND `is_read` = 0"
                );
                $review = (int) $stmt->fetchColumn();

                $stmt = $pdo->query(
                    "SELECT COALESCE(MAX(`notification_id`), 0)
                     FROM `notifications` WHERE `type` = 'content_review'"
                );
                $latest = (int) $stmt->fetchColumn();
            }
        } catch (Throwable $ignored) {
            $review = 0;
            $latest = 0;
        }

        // Registrations waiting for administrator approval, including AI-assisted review.
        try {
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM `pending_registrations`
                 WHERE `status` = 'pending'"
            );
            $registrations = (int) $stmt->fetchColumn();
        } catch (Throwable $ignored) {
            $registrations = 0;
        }

        return [
            'notes' => $notes,
            'help' => $help,
            'review' => $review,
            'registrations' => $registrations,
            // Flagged-content notices are included so seeing them also clears
            // the badge once they are marked read.
            'total' => $notes + $help + $registrations + $review,
            'latest' => $latest,
        ];
    }
}
