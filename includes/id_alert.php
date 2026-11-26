<?php
/**
 * NoteSphere - alert admins about a rejected ID submission.
 */
declare(strict_types=1);

require_once __DIR__ . '/PHPMailer-master/PHPMailer-master/src/Exception.php';
require_once __DIR__ . '/PHPMailer-master/PHPMailer-master/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer-master/PHPMailer-master/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

function ns_notify_admins_review(PDO $conn, string $title, string $message): void
{
    try {
        $admins = $conn->query(
            "SELECT user_id FROM `users` WHERE `role` = 'admin'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare(
            "INSERT INTO `notifications`
                (`user_id`, `type`, `title`, `message`, `is_read`, `created_at`)
             VALUES (?, 'content_review', ?, ?, 0, NOW())"
        );

        foreach ($admins as $admin) {
            $stmt->execute([(int) $admin['user_id'], $title, $message]);
        }
    } catch (Throwable $error) {
        error_log('NoteSphere admin review notification failed: ' . $error->getMessage());
    }
}

function ns_notify_admins_invalid_id(
    PDO $conn,
    string $name,
    string $email,
    string $reason
): void {
    $title = 'Invalid CDM ID Submitted';
    $message = 'Name: ' . $name . ' | Email: ' . $email . ' | Reason: ' . $reason;
    $admins = [];

    try {
        $admins = $conn->query(
            "SELECT user_id, email, full_name FROM `users` WHERE `role` = 'admin'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare(
            "INSERT INTO `notifications`
                (`user_id`, `type`, `title`, `message`, `is_read`, `created_at`)
             VALUES (?, 'id_validation_failed', ?, ?, 0, NOW())"
        );

        foreach ($admins as $admin) {
            $stmt->execute([
                (int) $admin['user_id'],
                $title,
                $message
            ]);
        }
    } catch (Throwable $error) {
        error_log('NoteSphere admin ID notification failed: ' . $error->getMessage());
    }

    try {
        $mailConfig = require __DIR__ . '/mail_config.php';
        $username = trim((string) ($mailConfig['username'] ?? ''));
        $password = preg_replace('/\s+/', '', trim((string) ($mailConfig['app_password'] ?? '')));

        if ($username === '' || $password === '' || $password === 'ILAGAY_DITO_ANG_BAGO_MONG_GMAIL_APP_PASSWORD') {
            return;
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($username, 'NoteSphere');

        $recipientCount = 0;

        foreach ($admins as $admin) {
            if (filter_var($admin['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $mail->addAddress($admin['email'], $admin['full_name'] ?? 'Admin');
                $recipientCount++;
            }
        }

        if ($recipientCount === 0) {
            return;
        }

        $mail->isHTML(true);
        $mail->Subject = 'NoteSphere: Invalid CDM ID Submission';
        $mail->Body = '<h3>Invalid CDM ID Submission</h3><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';

        $mail->send();
    } catch (Throwable $error) {
        error_log('NoteSphere admin ID email failed: ' . $error->getMessage());
    }
}
