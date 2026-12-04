<?php
/**
 * NoteSphere - System Evaluation Questionnaire storage & settings.
 *
 * Respondents: 98 students + 44 professors + 1 admin = 143 total.
 * One response per user. Admin can switch the survey off; the link then
 * disappears from student/professor sidebars.
 */
declare(strict_types=1);

require_once __DIR__ . '/survey_questions.php';

function ns_survey_ensure_schema(PDO $conn): void
{
    try {
        $columns = $conn->query('SHOW COLUMNS FROM `system_settings`')
            ->fetchAll(PDO::FETCH_COLUMN, 0);
    } catch (Throwable $error) {
        error_log('NoteSphere survey settings read: ' . $error->getMessage());

        return;
    }

    $wanted = [
        'survey_enabled' => "ALTER TABLE `system_settings` ADD COLUMN `survey_enabled` TINYINT(1) NOT NULL DEFAULT 1",
        'survey_student_limit' => "ALTER TABLE `system_settings` ADD COLUMN `survey_student_limit` INT NOT NULL DEFAULT 98",
        'survey_professor_limit' => "ALTER TABLE `system_settings` ADD COLUMN `survey_professor_limit` INT NOT NULL DEFAULT 44",
        'survey_admin_limit' => "ALTER TABLE `system_settings` ADD COLUMN `survey_admin_limit` INT NOT NULL DEFAULT 1"
    ];

    foreach ($wanted as $column => $sql) {
        if (in_array($column, $columns, true)) {
            continue;
        }

        try {
            $conn->exec($sql);
        } catch (Throwable $error) {
            error_log('NoteSphere survey column ' . $column . ': ' . $error->getMessage());
        }
    }

    try {
        $conn->exec(
            "CREATE TABLE IF NOT EXISTS `survey_responses` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `role` VARCHAR(20) NOT NULL,
                `device` VARCHAR(30) NOT NULL,
                `internet` VARCHAR(20) NOT NULL,
                `answers` LONGTEXT NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_survey_user` (`user_id`),
                KEY `idx_survey_role` (`role`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $error) {
        error_log('NoteSphere survey responses table: ' . $error->getMessage());
    }
}

function ns_survey_enabled(PDO $conn): bool
{
    ns_survey_ensure_schema($conn);

    try {
        $row = $conn->query(
            'SELECT `survey_enabled` FROM `system_settings` WHERE `id` = 1 LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);

        return !$row || (int) ($row['survey_enabled'] ?? 1) === 1;
    } catch (Throwable $error) {
        return true;
    }
}

function ns_survey_set_enabled(PDO $conn, bool $enabled): void
{
    ns_survey_ensure_schema($conn);

    $conn->prepare('UPDATE `system_settings` SET `survey_enabled` = ? WHERE `id` = 1')
        ->execute([$enabled ? 1 : 0]);
}

function ns_survey_limits(PDO $conn): array
{
    ns_survey_ensure_schema($conn);
    $defaults = ['student' => 98, 'professor' => 44, 'admin' => 1];

    try {
        $row = $conn->query(
            'SELECT `survey_student_limit`, `survey_professor_limit`, `survey_admin_limit`
             FROM `system_settings` WHERE `id` = 1 LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        $row = false;
    }

    return [
        'student' => max(0, (int) ($row['survey_student_limit'] ?? $defaults['student'])),
        'professor' => max(0, (int) ($row['survey_professor_limit'] ?? $defaults['professor'])),
        'admin' => max(0, (int) ($row['survey_admin_limit'] ?? $defaults['admin']))
    ];
}

function ns_survey_counts(PDO $conn): array
{
    ns_survey_ensure_schema($conn);
    $counts = ['student' => 0, 'professor' => 0, 'admin' => 0, 'total' => 0];

    try {
        foreach ($conn->query(
            'SELECT `role`, COUNT(*) AS c FROM `survey_responses` GROUP BY `role`'
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $role = (string) $row['role'];

            if (array_key_exists($role, $counts)) {
                $counts[$role] = (int) $row['c'];
                $counts['total'] += (int) $row['c'];
            }
        }
    } catch (Throwable $error) {
        // Table may not exist yet.
    }

    return $counts;
}

function ns_survey_has_responded(PDO $conn, int $userId): bool
{
    ns_survey_ensure_schema($conn);

    try {
        $stmt = $conn->prepare('SELECT 1 FROM `survey_responses` WHERE `user_id` = ? LIMIT 1');
        $stmt->execute([$userId]);

        return (bool) $stmt->fetchColumn();
    } catch (Throwable $error) {
        return false;
    }
}

/**
 * @return array{ok:bool,error:string}
 */
function ns_survey_check_eligibility(PDO $conn, int $userId, string $role): array
{
    if (!ns_survey_enabled($conn)) {
        return ['ok' => false, 'error' => 'The survey is currently closed by the administrator.'];
    }

    if (!in_array($role, ['student', 'professor', 'admin'], true)) {
        return ['ok' => false, 'error' => 'Your account role cannot answer this survey.'];
    }

    if (ns_survey_has_responded($conn, $userId)) {
        return ['ok' => false, 'error' => 'You have already submitted your answers. Thank you!'];
    }

    $counts = ns_survey_counts($conn);
    $limits = ns_survey_limits($conn);

    if ($counts[$role] >= $limits[$role]) {
        return [
            'ok' => false,
            'error' => 'The survey has already reached the target number of respondents for your role. Thank you!'
        ];
    }

    return ['ok' => true, 'error' => ''];
}

/**
 * Validate and store one response.
 *
 * @param array<int,mixed> $postAnswers raw $_POST['answer'] values
 * @return array{ok:bool,error:string}
 */
function ns_survey_submit(
    PDO $conn,
    int $userId,
    string $role,
    string $device,
    string $internet,
    array $postAnswers
): array {
    $eligibility = ns_survey_check_eligibility($conn, $userId, $role);

    if (!$eligibility['ok']) {
        return $eligibility;
    }

    if (!in_array($device, ['Desktop', 'Laptop', 'Mobile'], true)) {
        return ['ok' => false, 'error' => 'Please select the device you used.'];
    }

    if (!in_array($internet, ['Stable', 'Unstable'], true)) {
        return ['ok' => false, 'error' => 'Please select your internet connection.'];
    }

    $questions = ns_survey_questions_for_role($role);
    $answers = [];

    foreach ($questions as $num => $question) {
        $value = trim((string) ($postAnswers[$num] ?? ''));

        if (!in_array($value, ['1', '2', '3', '4', '5'], true)) {
            return [
                'ok' => false,
                'error' => 'Please answer item ' . $num . ' with a rating from 1 to 5.'
            ];
        }

        $answers[$num] = (int) $value;
    }

    try {
        $stmt = $conn->prepare(
            'INSERT INTO `survey_responses`
                (`user_id`, `role`, `device`, `internet`, `answers`)
             VALUES (?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $userId,
            $role,
            $device,
            $internet,
            json_encode($answers, JSON_UNESCAPED_UNICODE)
        ]);

        return ['ok' => true, 'error' => ''];
    } catch (Throwable $error) {
        error_log('NoteSphere survey submit: ' . $error->getMessage());

        return ['ok' => false, 'error' => 'Unable to save your answers. Please try again.'];
    }
}

/**
 * Individual responses with respondent details, newest first.
 *
 * @return array<int,array{id:int,user_id:int,name:string,email:string,role:string,device:string,internet:string,created_at:string,answers:array<int,int>}>
 */
function ns_survey_response_rows(PDO $conn): array
{
    ns_survey_ensure_schema($conn);
    $rows = [];

    try {
        $stmt = $conn->query(
            'SELECT sr.id, sr.user_id, sr.role, sr.device, sr.internet,
                    sr.answers, sr.created_at,
                    u.full_name, u.email
             FROM `survey_responses` sr
             LEFT JOIN `users` u ON u.user_id = sr.user_id
             ORDER BY sr.created_at DESC, sr.id DESC'
        );

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $answers = json_decode((string) $row['answers'], true);

            $rows[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'name' => (string) ($row['full_name'] ?? 'Unknown User'),
                'email' => (string) ($row['email'] ?? ''),
                'role' => (string) $row['role'],
                'device' => (string) $row['device'],
                'internet' => (string) $row['internet'],
                'created_at' => (string) $row['created_at'],
                'answers' => is_array($answers) ? $answers : []
            ];
        }
    } catch (Throwable $error) {
        error_log('NoteSphere survey response rows: ' . $error->getMessage());
    }

    return $rows;
}

/**
 * Google-Forms-like summary: average and 1–5 distribution per item.
 */
function ns_survey_results(PDO $conn): array
{
    ns_survey_ensure_schema($conn);

    global $NS_SURVEY_QUESTIONS, $NS_SURVEY_SECTIONS;

    $questions = [];

    foreach ($NS_SURVEY_QUESTIONS as $num => $question) {
        $questions[$num] = [
            'count' => 0,
            'sum' => 0,
            'avg' => 0.0,
            'counts' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]
        ];
    }

    try {
        $rows = $conn->query('SELECT `role`, `answers` FROM `survey_responses`')
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        $rows = [];
    }

    $allSum = 0;
    $allCount = 0;
    $sectionSum = [];
    $sectionCount = [];

    foreach ($rows as $row) {
        $answers = json_decode((string) $row['answers'], true);

        if (!is_array($answers)) {
            continue;
        }

        $role = (string) $row['role'];

        foreach ($NS_SURVEY_QUESTIONS as $num => $question) {
            if (!in_array($role, $question['roles'], true) || !isset($answers[$num])) {
                continue;
            }

            $rating = (int) $answers[$num];

            if ($rating < 1 || $rating > 5) {
                continue;
            }

            $questions[$num]['count']++;
            $questions[$num]['sum'] += $rating;
            $questions[$num]['counts'][$rating]++;

            $allSum += $rating;
            $allCount++;

            $section = $question['section'];
            $sectionSum[$section] = ($sectionSum[$section] ?? 0) + $rating;
            $sectionCount[$section] = ($sectionCount[$section] ?? 0) + 1;
        }
    }

    foreach ($questions as $num => $data) {
        $questions[$num]['avg'] = $data['count'] > 0
            ? round($data['sum'] / $data['count'], 2)
            : 0.0;
    }

    $sections = [];

    foreach ($NS_SURVEY_SECTIONS as $code => $section) {
        $sections[$code] = [
            'title' => $section['title'],
            'avg' => ($sectionCount[$code] ?? 0) > 0
                ? round($sectionSum[$code] / $sectionCount[$code], 2)
                : 0.0,
            'count' => $sectionCount[$code] ?? 0
        ];
    }

    return [
        'counts' => ns_survey_counts($conn),
        'limits' => ns_survey_limits($conn),
        'questions' => $questions,
        'sections' => $sections,
        'overall' => $allCount > 0 ? round($allSum / $allCount, 2) : 0.0,
        'answer_count' => $allCount
    ];
}
