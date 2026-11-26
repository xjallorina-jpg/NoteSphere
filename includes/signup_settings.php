<?php
/**
 * NoteSphere - sign-up availability control.
 *
 * Uses system_settings.signup_enabled so admins can close public registration
 * without affecting the existing academic-year/semester settings row.
 */
declare(strict_types=1);

function ns_ensure_signup_setting_column(PDO $conn): void
{
    $columns = $conn->query("SHOW COLUMNS FROM `system_settings` LIKE 'signup_enabled'");
    if ($columns && $columns->fetch(PDO::FETCH_ASSOC)) {
        return;
    }

    try {
        $conn->exec(
            "ALTER TABLE `system_settings`
             ADD COLUMN `signup_enabled` TINYINT(1) NOT NULL DEFAULT 1"
        );
    } catch (PDOException $error) {
        error_log('NoteSphere signup setting column: ' . $error->getMessage());
    }
}

function ns_signup_enabled(PDO $conn): bool
{
    ns_ensure_signup_setting_column($conn);

    try {
        $stmt = $conn->query(
            "SELECT `signup_enabled` FROM `system_settings` WHERE `id` = 1 LIMIT 1"
        );
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return !$row || (int) ($row['signup_enabled'] ?? 1) === 1;
    } catch (PDOException $error) {
        error_log('NoteSphere signup setting read: ' . $error->getMessage());
        return true;
    }
}

function ns_set_signup_enabled(PDO $conn, bool $enabled): void
{
    ns_ensure_signup_setting_column($conn);

    $stmt = $conn->prepare(
        "UPDATE `system_settings` SET `signup_enabled` = ? WHERE `id` = 1"
    );
    $stmt->execute([$enabled ? 1 : 0]);
}
