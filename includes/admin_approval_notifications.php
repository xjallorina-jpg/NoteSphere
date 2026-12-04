<?php
// =============================================================
// NoteSphere - Admin approval notification counters
// Single source of truth for the admin dashboard approval bell.
// Include after includes/db_config.php.
// =============================================================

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

        // Unread admin review notices already written by ns_notify_admins_review()
        try {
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
        } catch (Throwable $ignored) {
            $review = 0;
            $latest = 0;
        }

        // Registrations whose CDM ID could not be checked by AI.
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
            'total' => $notes + $help + $registrations,
            'latest' => $latest,
        ];
    }
}
