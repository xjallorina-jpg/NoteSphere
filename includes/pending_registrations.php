<?php
/**
 * NoteSphere - admin-reviewed registration queue.
 *
 * Registration is stored here for administrator approval, with Gemini's
 * assessment shown to help the admin. AI-unavailable and AI-suggested entries
 * are both accepted. No OTP is sent until an admin approves; on approval an OTP
 * is generated and emailed, and the student finishes at auth/verify_queued_otp.php.
 */
declare(strict_types=1);

function ns_pending_ensure_table(PDO $conn): void
{
    try {
        $conn->exec(
            "CREATE TABLE IF NOT EXISTS `pending_registrations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `queue_token` VARCHAR(64) NOT NULL,
                `full_name` VARCHAR(150) NOT NULL,
                `email` VARCHAR(255) NOT NULL,
                `course` VARCHAR(100) NOT NULL,
                `student_status` VARCHAR(50) NOT NULL,
                `year_level` VARCHAR(50) NOT NULL,
                `section` VARCHAR(100) NOT NULL,
                `enrolled_subjects` TEXT NOT NULL,
                `password` VARCHAR(255) NOT NULL,
                `id_front_path` VARCHAR(500) NOT NULL,
                `id_back_path` VARCHAR(500) NOT NULL,
                `ai_reason` TEXT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
                `admin_note` TEXT NULL,
                `otp_code` VARCHAR(10) NULL,
                `otp_created_at` INT UNSIGNED NULL,
                `otp_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_pending_token` (`queue_token`),
                KEY `idx_pending_status` (`status`),
                KEY `idx_pending_email` (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $error) {
        error_log('NoteSphere pending registrations table: ' . $error->getMessage());
    }
}

/**
 * Store a registration awaiting administrator approval. Returns the queue row id.
 */
function ns_pending_queue(PDO $conn, array $data): int
{
    ns_pending_ensure_table($conn);

    $stmt = $conn->prepare(
        "INSERT INTO `pending_registrations` (
            `queue_token`, `full_name`, `email`, `course`, `student_status`,
            `year_level`, `section`, `enrolled_subjects`, `password`,
            `id_front_path`, `id_back_path`, `ai_reason`, `status`
        ) VALUES (
            :queue_token, :full_name, :email, :course, :student_status,
            :year_level, :section, :enrolled_subjects, :password,
            :id_front_path, :id_back_path, :ai_reason, 'pending'
        )"
    );

    $stmt->execute([
        ':queue_token' => bin2hex(random_bytes(24)),
        ':full_name' => (string) ($data['full_name'] ?? ''),
        ':email' => (string) ($data['email'] ?? ''),
        ':course' => (string) ($data['course'] ?? ''),
        ':student_status' => (string) ($data['student_status'] ?? ''),
        ':year_level' => (string) ($data['year_level'] ?? ''),
        ':section' => (string) ($data['section'] ?? ''),
        ':enrolled_subjects' => (string) ($data['enrolled_subjects'] ?? ''),
        ':password' => (string) ($data['password'] ?? ''),
        ':id_front_path' => (string) ($data['id_front_path'] ?? ''),
        ':id_back_path' => (string) ($data['id_back_path'] ?? ''),
        ':ai_reason' => (string) ($data['ai_reason'] ?? '')
    ]);

    return (int) $conn->lastInsertId();
}

function ns_pending_list(PDO $conn): array
{
    ns_pending_ensure_table($conn);

    try {
        return $conn->query(
            "SELECT * FROM `pending_registrations` ORDER BY `id` DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        error_log('NoteSphere pending registrations list: ' . $error->getMessage());
        return [];
    }
}

function ns_pending_get(PDO $conn, int $id): ?array
{
    ns_pending_ensure_table($conn);

    $stmt = $conn->prepare(
        'SELECT * FROM `pending_registrations` WHERE `id` = ? LIMIT 1'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false ? $row : null;
}

function ns_pending_get_by_token(PDO $conn, string $token): ?array
{
    ns_pending_ensure_table($conn);

    $stmt = $conn->prepare(
        'SELECT * FROM `pending_registrations` WHERE `queue_token` = ? LIMIT 1'
    );
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false ? $row : null;
}

function ns_pending_count(PDO $conn): int
{
    ns_pending_ensure_table($conn);

    try {
        return (int) $conn->query(
            "SELECT COUNT(*) FROM `pending_registrations` WHERE `status` = 'pending'"
        )->fetchColumn();
    } catch (Throwable $error) {
        return 0;
    }
}

/**
 * Approve a queued ID and create a fresh OTP for the student.
 * The caller sends the email containing the verification link.
 *
 * @return array{ok:bool,error?:string,otp?:string,token?:string}
 */
function ns_pending_approve(PDO $conn, int $id): array
{
    $row = ns_pending_get($conn, $id);

    if ($row === null) {
        return ['ok' => false, 'error' => 'Registration request not found.'];
    }

    if (!in_array((string) $row['status'], ['pending', 'approved'], true)) {
        return ['ok' => false, 'error' => 'This request has already been processed.'];
    }

    // A duplicate email would make final account creation fail later.
    $stmt = $conn->prepare(
        'SELECT user_id FROM `users` WHERE `email` = ? LIMIT 1'
    );
    $stmt->execute([(string) $row['email']]);

    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
        return [
            'ok' => false,
            'error' => 'A user with this email already exists. Ask the student to log in instead.'
        ];
    }

    $otp = (string) random_int(100000, 999999);

    $update = $conn->prepare(
        "UPDATE `pending_registrations`
         SET `status` = 'approved', `otp_code` = ?, `otp_created_at` = ?,
             `otp_attempts` = 0, `admin_note` = NULL
         WHERE `id` = ?"
    );
    $update->execute([$otp, time(), $id]);

    return [
        'ok' => true,
        'otp' => $otp,
        'token' => (string) $row['queue_token'],
        'email' => (string) $row['email'],
        'full_name' => (string) $row['full_name']
    ];
}

function ns_pending_reject(PDO $conn, int $id, string $note): bool
{
    ns_pending_ensure_table($conn);

    $stmt = $conn->prepare(
        "UPDATE `pending_registrations`
         SET `status` = 'rejected', `admin_note` = ?, `otp_code` = NULL,
             `otp_created_at` = NULL
         WHERE `id` = ? AND `status` IN ('pending', 'approved')"
    );

    return $stmt->execute([$note, $id]);
}

function ns_pending_valid_subject_code(string $code): bool
{
    return $code !== '' && strlen($code) <= 30 &&
        (bool) preg_match('/^[A-Z][A-Z0-9]*(?:[ -][A-Z0-9]+)*$/', $code);
}

function ns_pending_valid_row(array $row): bool
{
    $fullName = trim((string) ($row['full_name'] ?? ''));
    $email = strtolower(trim((string) ($row['email'] ?? '')));
    $course = trim((string) ($row['course'] ?? ''));
    $status = trim((string) ($row['student_status'] ?? ''));
    $year = trim((string) ($row['year_level'] ?? ''));
    $section = strtoupper(trim((string) ($row['section'] ?? '')));
    $subjects = strtoupper(trim((string) ($row['enrolled_subjects'] ?? '')));
    $passwordHash = (string) ($row['password'] ?? '');

    $valid =
        $fullName !== '' && strlen($fullName) <= 150 &&
        filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255 &&
        in_array($course, ['BSIT', 'BSCpE', 'BSBA', 'BSE', 'BECE', 'BEE', 'BTLE', 'BSEnt'], true) &&
        in_array($status, ['Regular', 'Irregular'], true) &&
        in_array($year, ['1st Year', '2nd Year', '3rd Year', '4th Year'], true) &&
        $section !== '' && strlen($section) <= 50 &&
        $passwordHash !== '' && strlen($passwordHash) >= 20 &&
        $subjects !== '';

    if (!$valid) {
        return false;
    }

    $codes = [];
    foreach (explode(',', $subjects) as $rawCode) {
        $code = strtoupper(trim($rawCode));

        if ($code === '') {
            continue;
        }

        if (!ns_pending_valid_subject_code($code)) {
            return false;
        }

        if (!in_array($code, $codes, true)) {
            $codes[] = $code;
        }
    }

    return count($codes) > 0;
}

/**
 * Verify the post-approval OTP and create the student account.
 *
 * @return array{ok:bool,error?:string,already_verified?:bool}
 */
function ns_pending_verify_otp(PDO $conn, string $token, string $otp): array
{
    ns_pending_ensure_table($conn);

    $otp = trim($otp);

    if (!preg_match('/^[0-9]{6}$/', $otp)) {
        return ['ok' => false, 'error' => 'Please enter the complete 6-digit verification code.'];
    }

    if ($conn->inTransaction()) {
        return ['ok' => false, 'error' => 'An unexpected database transaction is already active.'];
    }

    $otpLifetime = 600;
    $maxAttempts = 5;

    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare(
            'SELECT * FROM `pending_registrations` WHERE `queue_token` = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            $conn->rollBack();
            return ['ok' => false, 'error' => 'This verification link is invalid.'];
        }

        $status = (string) $row['status'];

        if ($status === 'verified') {
            $conn->rollBack();
            return ['ok' => true, 'already_verified' => true];
        }

        if ($status !== 'approved') {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'Your ID is still under admin review. A verification code will be sent once it is approved.'
            ];
        }

        $createdAt = (int) ($row['otp_created_at'] ?? 0);

        if ($createdAt <= 0 || (time() - $createdAt) > $otpLifetime) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'Your verification code has expired. Please ask the administrator to send a new one.'
            ];
        }

        $attempts = (int) ($row['otp_attempts'] ?? 0);

        if ($attempts >= $maxAttempts) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'Too many incorrect attempts. Please ask the administrator to send a new code.'
            ];
        }

        if (!hash_equals((string) ($row['otp_code'] ?? ''), $otp)) {
            $attempts++;

            $update = $conn->prepare(
                'UPDATE `pending_registrations` SET `otp_attempts` = ? WHERE `id` = ?'
            );
            $update->execute([$attempts, (int) $row['id']]);

            $conn->commit();

            $remaining = max(0, $maxAttempts - $attempts);

            return [
                'ok' => false,
                'error' => $remaining === 0
                    ? 'Too many incorrect attempts. Please ask the administrator to send a new code.'
                    : 'Invalid verification code. You have ' . $remaining . ' attempt(s) remaining.'
            ];
        }

        if (!ns_pending_valid_row($row)) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'Your registration details are invalid. Please contact the administrator.'
            ];
        }

        $email = strtolower(trim((string) $row['email']));

        $emailStmt = $conn->prepare(
            'SELECT user_id FROM `users` WHERE `email` = ? LIMIT 1'
        );
        $emailStmt->execute([$email]);

        if ($emailStmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'This email address is already registered. Please log in instead.'
            ];
        }

        $limitStmt = $conn->query(
            'SELECT max_users FROM `system_limits` ORDER BY id ASC LIMIT 1 FOR UPDATE'
        );
        $limitRow = $limitStmt ? $limitStmt->fetch(PDO::FETCH_ASSOC) : false;

        if (!$limitRow || !is_numeric($limitRow['max_users'])) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'The registration limit is not configured. Please contact the administrator.'
            ];
        }

        $maxUsers = (int) $limitRow['max_users'];
        $countStmt = $conn->query('SELECT COUNT(*) FROM `users`');
        $registeredUsers = (int) $countStmt->fetchColumn();

        if ($maxUsers <= 0 || $registeredUsers >= $maxUsers) {
            $conn->rollBack();
            return [
                'ok' => false,
                'error' => 'The maximum number of user accounts has been reached. Please contact the administrator.'
            ];
        }

        $subjects = [];
        foreach (explode(',', strtoupper(trim((string) $row['enrolled_subjects']))) as $rawCode) {
            $code = strtoupper(trim($rawCode));

            if ($code !== '' && !in_array($code, $subjects, true)) {
                $subjects[] = $code;
            }
        }

        $insert = $conn->prepare(
            'INSERT INTO `users` (
                `full_name`, `email`, `course`, `student_status`, `year_level`,
                `section`, `enrolled_subjects`, `password`, `role`
            ) VALUES (
                :full_name, :email, :course, :student_status, :year_level,
                :section, :enrolled_subjects, :password, :role
            )'
        );

        $insert->execute([
            ':full_name' => trim((string) $row['full_name']),
            ':email' => $email,
            ':course' => trim((string) $row['course']),
            ':student_status' => trim((string) $row['student_status']),
            ':year_level' => trim((string) $row['year_level']),
            ':section' => strtoupper(trim((string) $row['section'])),
            ':enrolled_subjects' => implode(', ', $subjects),
            ':password' => (string) $row['password'],
            ':role' => 'student'
        ]);

        $update = $conn->prepare(
            "UPDATE `pending_registrations`
             SET `status` = 'verified', `otp_code` = NULL,
                 `otp_created_at` = NULL, `otp_attempts` = 0
             WHERE `id` = ?"
        );
        $update->execute([(int) $row['id']]);

        $conn->commit();

        return ['ok' => true];

    } catch (Throwable $error) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        error_log('NoteSphere queued OTP verification: ' . $error->getMessage());

        return [
            'ok' => false,
            'error' => 'A system error occurred while completing your registration. Please try again later.'
        ];
    }
}
