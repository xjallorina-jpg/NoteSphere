<?php
/**
 * NoteSphere - Admin Announcement Pro helpers.
 *
 * Stores one announcement row (id = 1) with schedule, publish state, refresh
 * mode and copy. Student rankings are always computed live from the points
 * system, so a student with zero points still appears in the top 10.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * Align the database session clock with PHP so publish_at comparisons and
 * NOW() use the same offset as the schedule the administrator typed.
 */
function ns_announcement_sync_timezone(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }

    try {
        $offset = (new DateTimeImmutable('now'))->format('P');
        $stmt = $conn->prepare('SET time_zone = ?');
        $stmt->execute([$offset]);
        $done = true;
    } catch (Throwable $e) {
        // Numeric offsets can be rejected on some hosts; NOW() still works,
        // only the offset alignment is skipped.
        error_log('[NoteSphere Announcement] timezone sync failed: ' . $e->getMessage());
    }
}

function ns_announcement_ensure_schema(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }

    try {
        $conn->exec(
            "CREATE TABLE IF NOT EXISTS `announcement_settings` (
                `id` TINYINT UNSIGNED NOT NULL,
                `is_published` TINYINT(1) NOT NULL DEFAULT 0,
                `publish_at` DATETIME NULL,
                `refresh_mode` VARCHAR(20) NOT NULL DEFAULT 'manual',
                `announcement_text` TEXT NULL,
                `updated_by` INT UNSIGNED NULL,
                `updated_at` DATETIME NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $conn->exec(
            "INSERT IGNORE INTO `announcement_settings` (`id`, `is_published`, `refresh_mode`)
             VALUES (1, 0, 'manual')"
        );
        $done = true;
    } catch (Throwable $e) {
        error_log('[NoteSphere Announcement] schema check failed: ' . $e->getMessage());
    }
}

/**
 * Current announcement settings, including a server-computed live flag.
 *
 * @return array<string, mixed>
 */
function ns_announcement_get(PDO $conn): array
{
    ns_announcement_sync_timezone($conn);
    ns_announcement_ensure_schema($conn);

    $defaults = [
        'id' => 1,
        'is_published' => 0,
        'publish_at' => null,
        'refresh_mode' => 'manual',
        'announcement_text' => '',
        'updated_by' => null,
        'updated_at' => null,
        'is_live' => 0,
    ];

    try {
        $stmt = $conn->query(
            "SELECT s.*,
                    CASE
                        WHEN s.is_published = 1
                         AND (s.publish_at IS NULL OR s.publish_at <= NOW())
                        THEN 1 ELSE 0
                    END AS is_live
             FROM announcement_settings s
             WHERE s.id = 1
             LIMIT 1"
        );
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return is_array($row) ? array_merge($defaults, $row) : $defaults;
    } catch (Throwable $e) {
        error_log('[NoteSphere Announcement] load failed: ' . $e->getMessage());
        return $defaults;
    }
}

/** @param array<string, mixed> $settings */
function ns_announcement_is_live(array $settings): bool
{
    if (array_key_exists('is_live', $settings)) {
        return (int) $settings['is_live'] === 1;
    }

    return (int) ($settings['is_published'] ?? 0) === 1;
}

/**
 * Top students by points, always padded to the requested size with
 * zero-point students so the ranking is never empty while students exist.
 *
 * @return array<int, array{user_id:int, full_name:string, points:int}>
 */
function ns_announcement_top_students(PDO $conn, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));

    try {
        $stmt = $conn->prepare(
            "SELECT user_id, full_name, COALESCE(points, 0) AS points
             FROM users
             WHERE role = 'student'
             ORDER BY COALESCE(points, 0) DESC, full_name ASC, user_id ASC
             LIMIT {$limit}"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(static function (array $row): array {
            return [
                'user_id' => (int) ($row['user_id'] ?? 0),
                'full_name' => (string) ($row['full_name'] ?? 'Student'),
                'points' => (int) ($row['points'] ?? 0),
            ];
        }, $rows);
    } catch (Throwable $e) {
        error_log('[NoteSphere Announcement] student ranking failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * Highest rated approved notes.
 *
 * @return array<int, array<string, mixed>>
 */
function ns_announcement_top_notes(PDO $conn, int $limit = 6): array
{
    $limit = max(1, min(20, $limit));

    try {
        $stmt = $conn->query(
            "SELECT n.id, n.title, n.institute,
                    COALESCE(AVG(r.rating), 0) AS average_rating,
                    COUNT(r.rating) AS rating_count
             FROM notes n
             LEFT JOIN note_ratings r ON r.note_id = n.id
             WHERE n.status = 'approved'
             GROUP BY n.id, n.title, n.institute
             HAVING COUNT(r.rating) > 0
             ORDER BY average_rating DESC, rating_count DESC, n.id DESC
             LIMIT {$limit}"
        );

        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (Throwable $e) {
        error_log('[NoteSphere Announcement] top notes failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * Save announcement settings.
 *
 * @param array<string, mixed> $values
 */
function ns_announcement_save(PDO $conn, array $values, ?int $adminId = null): bool
{
    ns_announcement_sync_timezone($conn);
    ns_announcement_ensure_schema($conn);

    $published = (int) ($values['is_published'] ?? 0) === 1 ? 1 : 0;
    $publishAt = trim((string) ($values['publish_at'] ?? ''));
    $refreshMode = (string) ($values['refresh_mode'] ?? 'manual');
    if (!in_array($refreshMode, ['manual', 'daily', 'weekly'], true)) {
        $refreshMode = 'manual';
    }
    $text = trim((string) ($values['announcement_text'] ?? ''));

    try {
        $stmt = $conn->prepare(
            "UPDATE announcement_settings
             SET is_published = :published,
                 publish_at = :publish_at,
                 refresh_mode = :refresh_mode,
                 announcement_text = :text,
                 updated_by = :admin,
                 updated_at = NOW()
             WHERE id = 1"
        );
        $stmt->execute([
            ':published' => $published,
            ':publish_at' => $publishAt !== '' ? $publishAt : null,
            ':refresh_mode' => $refreshMode,
            ':text' => $text,
            ':admin' => $adminId,
        ]);

        return true;
    } catch (Throwable $e) {
        error_log('[NoteSphere Announcement] save failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Deterministic fallback copy used when AI is unavailable.
 *
 * @param array<int, array{user_id:int, full_name:string, points:int}> $students
 */
function ns_announcement_fallback_copy(array $students): string
{
    if ($students === []) {
        return "The community ranking is being prepared. Keep sharing notes and helping classmates — the next update will highlight the students leading the board.";
    }

    $top = $students[0];
    $names = array_map(
        static fn(array $s): string => (string) $s['full_name'],
        array_slice($students, 0, 3)
    );

    $lead = sprintf(
        '%s currently leads the community with %s points.',
        $top['full_name'],
        number_format((int) $top['points'])
    );
    $rest = count($names) > 1
        ? ' Close behind: ' . implode(', ', array_slice($names, 1)) . '.'
        : '';

    return $lead . $rest
        . ' Points come from AI-confirmed helpful answers and ratings on your notes.'
        . ' Keep contributing to climb the ranking.';
}

/**
 * Generate announcement copy from the current ranking.
 *
 * Returns ['text' => string, 'ai' => bool]. Falls back to a deterministic
 * message when Gemini is not configured or does not answer in time.
 *
 * @return array{text:string, ai:bool}
 */
function ns_announcement_generate(PDO $conn): array
{
    $students = ns_announcement_top_students($conn, 10);
    $fallback = ns_announcement_fallback_copy($students);

    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));
    if ($apiKey === '' || !function_exists('curl_init')) {
        return ['text' => $fallback, 'ai' => false];
    }

    $lines = [];
    foreach (array_slice($students, 0, 10) as $index => $student) {
        $lines[] = sprintf(
            '%d. %s — %s pts',
            $index + 1,
            $student['full_name'],
            number_format((int) $student['points'])
        );
    }

    $prompt = "You write short announcements for NoteSphere, a student note-sharing community.\n"
        . "Write 2-3 friendly sentences (maximum 60 words) announcing the current helper ranking.\n"
        . "Use only the facts below. Do not invent names, numbers, prizes, or dates. "
        . "Plain text only, no markdown, no emojis, no quotes.\n\n"
        . "Current top students by points:\n" . implode("\n", $lines) . "\n\n"
        . "Mention that points come from AI-confirmed helpful answers and note ratings.";

    $model = trim((string) ns_env('GEMINI_MODEL', 'gemini-3.5-flash-lite'));
    if ($model === '') {
        $model = 'gemini-3.5-flash-lite';
    }

    $payload = json_encode([
        'contents' => [[
            'parts' => [['text' => $prompt]],
        ]],
        'generationConfig' => [
            'temperature' => 0.6,
            'maxOutputTokens' => 220,
        ],
    ]);

    if ($payload === false) {
        return ['text' => $fallback, 'ai' => false];
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model)
        . ':generateContent?key=' . rawurlencode($apiKey);

    $ch = curl_init($url);
    if ($ch === false) {
        return ['text' => $fallback, 'ai' => false];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT_MS => 4000,
        CURLOPT_TIMEOUT_MS => 12000,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return ['text' => $fallback, 'ai' => false];
    }

    $data = json_decode((string) $response, true);
    $text = '';

    if (is_array($data)) {
        foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) {
            if (is_array($part) && isset($part['text'])) {
                $text .= (string) $part['text'];
            }
        }
    }

    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if ($text === '' || mb_strlen($text) > 600) {
        return ['text' => $fallback, 'ai' => false];
    }

    return ['text' => $text, 'ai' => true];
}
