<?php
/**
 * NoteSphere - student points and levels.
 *
 * Points come from two verified actions:
 *   - a peer comment that AI judges helpful on the Help Board (+10)
 *   - a rating on a note the student uploaded (+0/1/3/6/10 depending on stars)
 *
 * Nothing can be awarded twice: points_history has a unique (user, ref_key).
 */
declare(strict_types=1);

require_once __DIR__ . '/gemini_helpfulness.php';

if (!function_exists('ns_points_ensure_schema')) {
    function ns_points_ensure_schema(PDO $conn): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $columnExists = static function (PDO $pdo, string $table, string $column): bool {
            try {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = ?
                       AND COLUMN_NAME = ?'
                );
                $stmt->execute([$table, $column]);
                return (int) $stmt->fetchColumn() > 0;
            } catch (Throwable $e) {
                return true; // avoid repeated DDL when information_schema is blocked
            }
        };

        try {
            if (!$columnExists($conn, 'users', 'points')) {
                $conn->exec(
                    'ALTER TABLE `users`
                     ADD COLUMN `points` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `warning_count`'
                );
            }
            if (!$columnExists($conn, 'help_comments', 'ai_helpful')) {
                $conn->exec(
                    'ALTER TABLE `help_comments`
                     ADD COLUMN `ai_helpful` TINYINT(1) NULL AFTER `comment`,
                     ADD COLUMN `ai_reason` TEXT NULL AFTER `ai_helpful`'
                );
            }
            if (!$columnExists($conn, 'help_questions', 'helpful_comment_id')) {
                $conn->exec(
                    'ALTER TABLE `help_questions`
                     ADD COLUMN `helpful_comment_id` INT UNSIGNED NULL AFTER `details`,
                     ADD COLUMN `resolved_at` DATETIME NULL AFTER `helpful_comment_id`'
                );
            }
            if (!$columnExists($conn, 'note_ratings', 'points_awarded')) {
                $conn->exec(
                    'ALTER TABLE `note_ratings`
                     ADD COLUMN `points_awarded` TINYINT(1) NOT NULL DEFAULT 0 AFTER `rating`'
                );
            }

            $conn->exec(
                'CREATE TABLE IF NOT EXISTS `points_history` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `points` INT NOT NULL DEFAULT 0,
                    `reason` VARCHAR(120) NOT NULL,
                    `ref_type` VARCHAR(40) NOT NULL,
                    `ref_key` VARCHAR(191) NOT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_points_ref` (`user_id`, `ref_key`),
                    KEY `idx_points_user` (`user_id`)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (Throwable $e) {
            error_log('[NoteSphere Points] schema setup failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ns_points_get')) {
    function ns_points_get(PDO $conn, int $userId): int
    {
        try {
            $stmt = $conn->prepare('SELECT points FROM users WHERE user_id = ? LIMIT 1');
            $stmt->execute([$userId]);
            return max(0, (int) $stmt->fetchColumn());
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('ns_points_tiers')) {
    /** The rank ladder, lowest first. Thresholds drive every points view. */
    function ns_points_tiers(): array
    {
        // Bronze 0 → Silver 100 → Gold 300 → Platinum 600 → Diamond 1000,
        // then the top recognition at 5000.
        return [
            ['level' => 1, 'min' => 0,    'name' => 'Student'],
            ['level' => 2, 'min' => 100,  'name' => 'Note Contributor'],
            ['level' => 3, 'min' => 300,  'name' => 'Peer Tutor'],
            ['level' => 4, 'min' => 600,  'name' => 'Study Leader'],
            ['level' => 5, 'min' => 1000, 'name' => 'Campus Mentor'],
            ['level' => 6, 'min' => 5000, 'name' => 'NoteSphere Master']
        ];
    }
}

if (!function_exists('ns_points_level')) {
    function ns_points_level(int $points): array
    {
        $tiers = ns_points_tiers();

        $current = $tiers[0];
        $next = null;

        foreach ($tiers as $index => $tier) {
            if ($points >= $tier['min']) {
                $current = $tier;
                $next = $tiers[$index + 1] ?? null;
            }
        }

        $span = $next ? ($next['min'] - $current['min']) : 1;
        $done = $next ? ($points - $current['min']) : $span;

        return [
            'level' => $current['level'],
            'name' => $current['name'],
            'points' => $points,
            'next' => $next ? $next['min'] : null,
            'next_name' => $next ? $next['name'] : null,
            'progress' => max(0, min(100, (int) round(($done / $span) * 100)))
        ];
    }
}

if (!function_exists('ns_points_award')) {
    /** Returns true only when a brand-new award was recorded. */
    function ns_points_award(
        PDO $conn,
        int $userId,
        int $amount,
        string $reason,
        string $refType,
        string $refKey
    ): bool {
        if ($userId <= 0 || $amount <= 0) {
            return false;
        }

        ns_points_ensure_schema($conn);

        try {
            $check = $conn->prepare(
                'SELECT 1 FROM points_history WHERE user_id = ? AND ref_key = ? LIMIT 1'
            );
            $check->execute([$userId, $refKey]);
            if ($check->fetchColumn()) {
                return false;
            }

            $conn->beginTransaction();

            $insert = $conn->prepare(
                'INSERT INTO points_history
                    (user_id, points, reason, ref_type, ref_key)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $userId,
                $amount,
                mb_substr($reason, 0, 120),
                $refType,
                $refKey
            ]);

            $update = $conn->prepare(
                'UPDATE users SET points = points + ? WHERE user_id = ?'
            );
            $update->execute([$amount, $userId]);

            $conn->commit();
            return true;
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log('[NoteSphere Points] award failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ns_points_for_rating')) {
    function ns_points_for_rating(int $rating): int
    {
        // Flat reward: every student who rates an uploaded note gives the
        // uploader 15 points, regardless of the star count.
        return ($rating >= 1 && $rating <= 5) ? 15 : 0;
    }
}

if (!function_exists('ns_points_backfill_ratings')) {
    /**
     * Ratings given before the points system was live never reached the
     * uploader. This catches the owner up (idempotent via the ledger) the next
     * time they open their progress card.
     */
    function ns_points_backfill_ratings(PDO $conn, int $ownerId, int $limit = 50): void
    {
        if ($ownerId <= 0) {
            return;
        }

        ns_points_ensure_schema($conn);

        try {
            $stmt = $conn->prepare(
                'SELECT r.note_id, r.user_id, r.rating
                 FROM note_ratings r
                 INNER JOIN notes n ON n.id = r.note_id
                 WHERE n.user_id = ?
                   AND n.status = \'approved\'
                   AND r.user_id <> n.user_id
                   AND r.points_awarded = 0
                 ORDER BY r.id ASC
                 LIMIT ' . max(1, min(100, $limit))
            );
            $stmt->execute([$ownerId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $noteId = (int) $row['note_id'];
            $raterId = (int) $row['user_id'];
            $rating = (int) $row['rating'];

            ns_points_award(
                $conn,
                $ownerId,
                ns_points_for_rating($rating),
                'Note rating: ' . $rating . ' stars',
                'note_rating',
                'note_rating:' . $noteId . ':' . $raterId
            );

            try {
                $conn->prepare(
                    'UPDATE note_ratings
                     SET points_awarded = 1
                     WHERE note_id = ? AND user_id = ?'
                )->execute([$noteId, $raterId]);
            } catch (Throwable $e) {
                // The ledger still prevents duplicates.
            }
        }
    }
}

if (!function_exists('ns_points_recent')) {
    function ns_points_recent(PDO $conn, int $userId, int $limit = 5): array
    {
        try {
            $stmt = $conn->prepare(
                'SELECT points, reason, created_at
                 FROM points_history
                 WHERE user_id = ?
                 ORDER BY id DESC
                 LIMIT ' . max(1, min(10, $limit))
            );
            $stmt->execute([$userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ns_process_pending_comment_scores')) {
    /** Score a few unreviewed comments. Called after page load, never inline. */
    function ns_process_pending_comment_scores(PDO $conn, int $limit = 5): int
    {
        ns_points_ensure_schema($conn);

        try {
            $stmt = $conn->prepare(
                'SELECT c.id, c.question_id, c.user_id, c.comment, q.student_id, q.title, q.details
                 FROM help_comments c
                 INNER JOIN help_questions q ON q.id = c.question_id
                 WHERE c.ai_helpful IS NULL
                 ORDER BY c.id ASC
                 LIMIT ' . max(1, min(10, $limit))
            );
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return 0;
        }

        $scored = 0;

        foreach ($rows as $row) {
            $commentId = (int) $row['id'];
            $commenterId = (int) $row['user_id'];

            // A reply to your own question does not earn peer-help points.
            if ($commenterId === (int) $row['student_id']) {
                $outcome = ['helpful' => false, 'reason' => 'Reply to own question'];
            } else {
                $outcome = ns_ai_comment_helpful(
                    (string) $row['title'],
                    (string) $row['details'],
                    (string) $row['comment']
                );
            }

            // A technical failure (timeout, API down) is not a judgement:
            // leave the comment pending so a later page load retries it.
            if ($outcome['helpful'] === null) {
                continue;
            }

            try {
                $update = $conn->prepare(
                    'UPDATE help_comments
                     SET ai_helpful = ?, ai_reason = ?
                     WHERE id = ? AND ai_helpful IS NULL'
                );
                $update->execute([
                    $outcome['helpful'] ? 1 : 0,
                    mb_substr((string) ($outcome['reason'] ?? ''), 0, 500),
                    $commentId
                ]);
            } catch (Throwable $e) {
                continue;
            }

            if ($outcome['helpful'] === true) {
                $awarded = ns_points_award(
                    $conn,
                    $commenterId,
                    10,
                    'Helpful Help Board answer',
                    'help_comment',
                    'help_comment:' . $commentId
                );

                if ($awarded) {
                    require_once __DIR__ . '/user_notifications.php';

                    ns_notify_user(
                        $conn,
                        $commenterId,
                        'You earned points!',
                        'Your answer on the Help Board was marked helpful. +10 points were added to your progress.',
                        'points',
                        'help-comment-' . $commentId,
                        '/NoteSphere/dashboard/student_home.php'
                    );
                }

                // One confirmed answer resolves the post. Its comment box
                // closes for everyone so the discussion does not drift.
                try {
                    $resolve = $conn->prepare(
                        'UPDATE help_questions
                         SET helpful_comment_id = ?, resolved_at = NOW()
                         WHERE id = ? AND helpful_comment_id IS NULL'
                    );
                    $resolve->execute([$commentId, (int) $row['question_id']]);
                } catch (Throwable $e) {
                    error_log('[NoteSphere Points] resolve failed: ' . $e->getMessage());
                }
            }

            $scored++;
        }

        return $scored;
    }
}
