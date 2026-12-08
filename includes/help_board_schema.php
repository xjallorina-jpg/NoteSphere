<?php
/**
 * Runtime schema safeguards for Help Board on older/shared installations.
 * Existing tables are preserved; only missing tables/columns are added.
 */
declare(strict_types=1);

function ns_hb_schema_columns(PDO $conn, string $table): array
{
    // Table names passed here are fixed internally, never request input.
    $rows = $conn->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN, 0);
    return array_map('strval', $rows);
}

function ns_hb_schema_add_column(PDO $conn, string $table, string $column, string $definition): void
{
    $columns = ns_hb_schema_columns($conn, $table);

    if (!in_array($column, $columns, true)) {
        $conn->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    }
}

function ns_hb_schema_create(PDO $conn, string $table, string $definition): void
{
    $conn->exec('CREATE TABLE IF NOT EXISTS `' . $table . '` (' . $definition . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

function ns_help_board_ensure_schema(PDO $conn): void
{
    ns_hb_schema_create($conn, 'help_questions', "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `student_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `title` VARCHAR(255) NOT NULL DEFAULT '',
        `details` TEXT NULL,
        `is_anonymous` TINYINT(1) NOT NULL DEFAULT 0,
        `moderation_status` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `moderation_note` VARCHAR(500) NULL,
        `moderated_at` DATETIME NULL,
        `moderated_by` INT UNSIGNED NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_help_questions_student` (`student_id`),
        KEY `idx_help_questions_status` (`moderation_status`),
        KEY `idx_help_questions_created` (`created_at`)
    ");

    ns_hb_schema_add_column($conn, 'help_questions', 'student_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'help_questions', 'title', "VARCHAR(255) NOT NULL DEFAULT ''");
    ns_hb_schema_add_column($conn, 'help_questions', 'details', 'TEXT NULL');
    ns_hb_schema_add_column($conn, 'help_questions', 'is_anonymous', 'TINYINT(1) NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'help_questions', 'moderation_status', "VARCHAR(20) NOT NULL DEFAULT 'approved'");
    ns_hb_schema_add_column($conn, 'help_questions', 'moderation_note', 'VARCHAR(500) NULL');
    ns_hb_schema_add_column($conn, 'help_questions', 'moderated_at', 'DATETIME NULL');
    ns_hb_schema_add_column($conn, 'help_questions', 'moderated_by', 'INT UNSIGNED NULL');
    ns_hb_schema_add_column($conn, 'help_questions', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    ns_hb_schema_add_column($conn, 'help_questions', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

    ns_hb_schema_create($conn, 'help_comments', "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `question_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `comment` TEXT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_help_comments_question` (`question_id`),
        KEY `idx_help_comments_user` (`user_id`)
    ");
    ns_hb_schema_add_column($conn, 'help_comments', 'question_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'help_comments', 'user_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'help_comments', 'comment', 'TEXT NULL');
    ns_hb_schema_add_column($conn, 'help_comments', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');

    ns_hb_schema_create($conn, 'help_hidden_posts', "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `question_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_help_hidden_post` (`question_id`, `user_id`),
        KEY `idx_help_hidden_user` (`user_id`)
    ");

    ns_hb_schema_create($conn, 'student_warnings', "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `student_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `title` VARCHAR(255) NOT NULL DEFAULT '',
        `message` TEXT NULL,
        `dismissed` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_student_warnings_student` (`student_id`, `dismissed`)
    ");
    ns_hb_schema_add_column($conn, 'student_warnings', 'student_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'student_warnings', 'title', "VARCHAR(255) NOT NULL DEFAULT ''");
    ns_hb_schema_add_column($conn, 'student_warnings', 'message', 'TEXT NULL');
    ns_hb_schema_add_column($conn, 'student_warnings', 'dismissed', 'TINYINT(1) NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'student_warnings', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');

    ns_hb_schema_create($conn, 'notifications', "
        `notification_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `type` VARCHAR(50) NOT NULL DEFAULT 'general',
        `title` VARCHAR(255) NOT NULL DEFAULT '',
        `message` TEXT NULL,
        `announcement_id` INT UNSIGNED NULL,
        `question_id` INT UNSIGNED NULL,
        `comment_id` INT UNSIGNED NULL,
        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`notification_id`),
        KEY `idx_notifications_user` (`user_id`, `is_read`),
        KEY `idx_notifications_question` (`question_id`)
    ");
    ns_hb_schema_add_column($conn, 'notifications', 'user_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'notifications', 'type', "VARCHAR(50) NOT NULL DEFAULT 'general'");
    ns_hb_schema_add_column($conn, 'notifications', 'title', "VARCHAR(255) NOT NULL DEFAULT ''");
    ns_hb_schema_add_column($conn, 'notifications', 'message', 'TEXT NULL');
    ns_hb_schema_add_column($conn, 'notifications', 'announcement_id', 'INT UNSIGNED NULL');
    ns_hb_schema_add_column($conn, 'notifications', 'question_id', 'INT UNSIGNED NULL');
    ns_hb_schema_add_column($conn, 'notifications', 'comment_id', 'INT UNSIGNED NULL');
    ns_hb_schema_add_column($conn, 'notifications', 'is_read', 'TINYINT(1) NOT NULL DEFAULT 0');
    ns_hb_schema_add_column($conn, 'notifications', 'created_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');

    ns_hb_schema_create($conn, 'help_notifications', "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `actor_id` INT UNSIGNED NULL,
        `question_id` INT UNSIGNED NULL,
        `comment_id` INT UNSIGNED NULL,
        `type` VARCHAR(50) NOT NULL DEFAULT 'help_board',
        `title` VARCHAR(255) NOT NULL DEFAULT '',
        `message` TEXT NULL,
        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_help_notifications_user` (`user_id`, `is_read`)
    ");
}
