<?php
/**
 * NoteSphere - notify a student about their submitted content.
 *
 * Writes an in-app notification to the `notifications` table and best-effort
 * pushes the same message to the user's device. Never throws: notifications
 * must not break uploads, approvals, or posting.
 */
declare(strict_types=1);

if (!function_exists('ns_notify_user')) {
    function ns_notify_user(
        PDO $conn,
        int $userId,
        string $title,
        string $message,
        string $type = 'content_status',
        string $tag = '',
        string $url = '/NoteSphere/dashboard/student_notifications.php'
    ): void {
        if ($userId <= 0) {
            return;
        }

        try {
            $stmt = $conn->prepare(
                "INSERT INTO `notifications`
                    (`user_id`, `type`, `title`, `message`, `is_read`, `created_at`)
                 VALUES (?, ?, ?, ?, 0, NOW())"
            );
            $stmt->execute([$userId, $type, $title, $message]);
        } catch (Throwable $error) {
            error_log('NoteSphere user notification insert failed: ' . $error->getMessage());
        }

        if (
            !function_exists('curl_init') ||
            !function_exists('ns_push_server_url')
        ) {
            return;
        }

        $pushUrl = ns_push_server_url('notify');

        // A localhost push server cannot be reached from Vercel; skip the
        // attempt instead of waiting on a connection that will fail.
        if (
            $pushUrl === ''
            || (
                function_exists('ns_is_vercel')
                && ns_is_vercel()
                && preg_match('~^https?://(?:127\.0\.0\.1|localhost)(?::\d+)?(?:/|$)~i', $pushUrl) === 1
            )
        ) {
            return;
        }

        try {
            $payload = json_encode([
                'title' => $title,
                'body' => $message,
                'tag' => $tag !== ''
                    ? $tag
                    : ('notesphere-user-' . $userId . '-' . md5($title . $message)),
                'url' => $url,
                'user_ids' => [$userId]
            ]);

            $ch = curl_init($pushUrl);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Accept: application/json'
                    ],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 1,
                    CURLOPT_TIMEOUT => 2
                ]);
                curl_exec($ch);
            }
        } catch (Throwable $error) {
            error_log('NoteSphere user notification push failed: ' . $error->getMessage());
        }
    }
}
