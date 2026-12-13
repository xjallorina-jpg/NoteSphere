<?php

ob_start();

/**
 * NoteSphere - Student Help Board
 * Facebook-style Help Board
 *
 * - No sidebar
 * - No storage widget
 * - Student posts/questions
 * - Anonymous posting
 * - Comments
 * - Hide post
 * - Admin warnings with X button
 * - Admin-controlled student posting
 * - Admin approval required for new questions
 * - Automatic profanity/spam filtering and warnings
 * - Help Board-only student ban protection
 * - Does NOT block the whole student account
 */

session_name('NOTESPHERESESSID');
session_start();

// Help Board must always return to a usable page, never a blank/raw-error page.
set_exception_handler(static function (Throwable $error): void {
    error_log('[NoteSphere Help Board] Uncaught ' . get_class($error) . ': ' . $error->getMessage());

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['help_board_message'] =
            'We couldn\'t complete that action on Help Board. Please check your connection and try again.';
        $_SESSION['help_board_message_type'] = 'error';
    }

    // Discard partial output (including partial HTML) and return safely.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            header('Location: help_board.php');
        } else {
            http_response_code(500);
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Help Board</title></head>'
                . '<body><main><h1>Help Board is temporarily unavailable</h1>'
                . '<p>We couldn\'t complete that action. Please check your connection and try again.</p>'
                . '<p><a href="help_board.php">Back to Help Board</a></p></main></body></html>';
        }
    } else {
        echo 'Help Board could not complete this action. Please return to Help Board and try again.';
    }
    exit;
});

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/notification_counts.php';
require_once __DIR__ . '/../includes/help_board_schema.php';
require_once __DIR__ . '/../includes/gemini_content_moderation.php';
require_once __DIR__ . '/../includes/points.php';
ns_points_ensure_schema($conn);

require_once __DIR__ . '/../includes/id_alert.php';
require_once __DIR__ . '/../includes/user_notifications.php';

/** @var PDO $conn */

// =========================================================
// STUDENT SECURITY CHECK
// =========================================================
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'student'
) {
    header("Location: ../auth/login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

// Shared unread counters for the Help Board / Messages nav badges.
$ns_badge_counts = ns_notification_counts($conn, $user_id);

// =========================================================
// HELP BOARD MODERATION SCHEMA
// =========================================================
// These fields are specific to Help Board moderation. They do not
// disable the student's NoteSphere account.
try {
    // Create missing Help Board tables/columns on older or shared installations.
    ns_help_board_ensure_schema($conn);

    $conn->exec("
        CREATE TABLE IF NOT EXISTS help_board_bans (
            student_id INT NOT NULL PRIMARY KEY,
            is_banned TINYINT(1) NOT NULL DEFAULT 0,
            reason VARCHAR(500) NULL,
            banned_at DATETIME NULL,
            banned_by INT NULL,
            unbanned_at DATETIME NULL,
            unbanned_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_help_board_bans_status (is_banned)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (PDOException $schemaError) {
    error_log('[NoteSphere Help Board] Moderation schema setup failed: ' . $schemaError->getMessage());
}

/**
 * Returns true when content contains a blocked profanity, abusive term,
 * or common promotional/spam phrase. Admin approval remains the final
 * decision for academic relevance because automatic classification is imperfect.
 */
function helpBoardContentViolation(string $content): ?string
{
    $normalized = mb_strtolower(trim($content), 'UTF-8');

    $blockedPatterns = [
        '/\b(?:putang\s*ina|putangina|tangina|tang\s*ina|p[u\*]+t[a\*]+|gago|bobo|tanga|ulol|leche|bwisit|shit|fuck(?:er|ing)?|bitch|asshole|motherfucker)\b/iu',
        '/\b(?:online casino|casino bonus|sports betting|betting site|buy now|sell now|for sale|loan offer|crypto investment|follow my page|click this link|free money|giveaway promo)\b/iu',
        '/(?:https?:\/\/\S+\s*){3,}/iu'
    ];

    foreach ($blockedPatterns as $pattern) {
        if (preg_match($pattern, $normalized)) {
            return 'Your content appears to contain profanity, harassment, spam, or unrelated promotional material.';
        }
    }

    return null;
}

/** Adds a persistent warning and automatically applies a Help Board-only ban at 3 warnings. */
function helpBoardRecordWarning(PDO $conn, int $studentId, string $title, string $message): bool
{
    try {
        $warningStmt = $conn->prepare("INSERT INTO student_warnings (student_id, title, message, dismissed) VALUES (?, ?, ?, 0)");
        $warningStmt->execute([$studentId, $title, $message]);

        // Count every warning, including dismissed ones. Dismissing a warning
        // only hides its card; it does not erase the disciplinary record.
        $countStmt = $conn->prepare("SELECT COUNT(*) FROM student_warnings WHERE student_id = ?");
        $countStmt->execute([$studentId]);
        $warningCount = (int) $countStmt->fetchColumn();

        if ($warningCount >= 3) {
            $banStmt = $conn->prepare("
                INSERT INTO help_board_bans (student_id, is_banned, reason, banned_at, banned_by)
                VALUES (?, 1, ?, NOW(), NULL)
                ON DUPLICATE KEY UPDATE
                    is_banned = 1,
                    reason = VALUES(reason),
                    banned_at = COALESCE(banned_at, NOW()),
                    banned_by = NULL
            ");
            $banStmt->execute([$studentId, 'Automatically restricted after reaching 3 Help Board warnings.']);
            return true;
        }
    } catch (PDOException $warningError) {
        error_log('[NoteSphere Help Board] Unable to record moderation warning: ' . $warningError->getMessage());
    }

    return false;
}

// =========================================================
// CHECK HELP BOARD-ONLY BAN AND STUDENT NAME
// =========================================================
$student_name = 'Student';
$is_banned = false;
$my_profile_pic = '';

if (!function_exists('ns_hb_avatar_url')) {
    function ns_hb_avatar_url(mixed $value): string
    {
        $value = trim((string) $value);
        if ($value === '' || $value === 'profile') return '';
        if (strpos($value, 'http') === 0) return $value;
        if (preg_match('#^(?:assets|uploads)/#', $value)) return '../' . $value;
        return '../' . ltrim($value, '/');
    }
}

try {
    $stmt = $conn->prepare("SELECT full_name, profile_pic FROM users WHERE user_id = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($student) {
        $student_name = $student['full_name'] ?? 'Student';
        $my_profile_pic = ns_hb_avatar_url($student['profile_pic'] ?? '');
    }

    // Three warnings trigger a Help Board-only restriction. Warning dismissal
    // never reduces the total count.
    $warningCountStmt = $conn->prepare("SELECT COUNT(*) FROM student_warnings WHERE student_id = ?");
    $warningCountStmt->execute([$user_id]);
    if ((int) $warningCountStmt->fetchColumn() >= 3) {
        $conn->prepare("
            INSERT INTO help_board_bans (student_id, is_banned, reason, banned_at)
            VALUES (?, 1, 'Automatically restricted after reaching 3 Help Board warnings.', NOW())
            ON DUPLICATE KEY UPDATE is_banned = 1, reason = VALUES(reason), banned_at = COALESCE(banned_at, NOW())
        ")->execute([$user_id]);
    }

    $banStmt = $conn->prepare("SELECT is_banned FROM help_board_bans WHERE student_id = ? LIMIT 1");
    $banStmt->execute([$user_id]);
    $banRow = $banStmt->fetch(PDO::FETCH_ASSOC);
    $is_banned = $banRow && (int) $banRow['is_banned'] === 1;

    if ($is_banned) {
        $_SESSION['help_board_banned_message'] =
            'Your access to the Help Board has been disabled because you reached the warning limit or an administrator restricted your Help Board access. Your NoteSphere account is still active. Contact the administrator if you believe this is a mistake.';
        header("Location: student_home.php");
        exit();
    }
} catch (PDOException $e) {
    // Fail closed if the moderation table cannot be checked. Do not use a
    // generic users.is_banned field, which could affect the whole account.
    error_log('[NoteSphere Help Board] Ban check failed: ' . $e->getMessage());
    $_SESSION['help_board_message'] = 'Help Board moderation could not be verified. Please try again later.';
    $_SESSION['help_board_message_type'] = 'error';
    header("Location: student_home.php");
    exit();
}

// =========================================================
// CSRF TOKEN
// =========================================================
if (empty($_SESSION['help_board_csrf'])) {
    $_SESSION['help_board_csrf'] =
        bin2hex(random_bytes(32));
}

$csrf_token =
    $_SESSION['help_board_csrf'];

// =========================================================
// FLASH MESSAGE
// =========================================================
$flash_message =
    $_SESSION['help_board_message'] ?? '';

$flash_type =
    $_SESSION['help_board_message_type'] ?? 'success';

$showFlashSweetAlert = $flash_message !== '';

unset($_SESSION['help_board_message']);
unset($_SESSION['help_board_message_type']);

// =========================================================
// HELPER FUNCTION
// =========================================================
function h($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// =========================================================
// ADMIN HELP BOARD POSTING SETTING
// =========================================================
try {

    $conn->exec("
        CREATE TABLE IF NOT EXISTS help_board_settings (
            id INT NOT NULL PRIMARY KEY,
            posting_enabled TINYINT(1) NOT NULL DEFAULT 1,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
    ");

    $conn->exec("
        INSERT IGNORE INTO help_board_settings
        (
            id,
            posting_enabled
        )
        VALUES
        (
            1,
            1
        )
    ");

} catch (PDOException $e) {
    // Do nothing.
}

// =========================================================
// GET CURRENT ADMIN POSTING STATUS
// =========================================================
$posting_enabled = 1;

try {

    $posting_stmt = $conn->query("
        SELECT posting_enabled
        FROM help_board_settings
        WHERE id = 1
        LIMIT 1
    ");

    $posting_setting =
        $posting_stmt->fetch(PDO::FETCH_ASSOC);

    if ($posting_setting) {
        $posting_enabled =
            (int) $posting_setting['posting_enabled'];
    }

} catch (PDOException $e) {

    // Fail-safe:
    // Do not allow new student posts.
    $posting_enabled = 0;
}

// =========================================================
// POST ACTIONS
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // =====================================================
    // RE-CHECK HELP BOARD-ONLY BAN BEFORE ANY POST ACTION
    // =====================================================
    try {
        $ban_check_stmt = $conn->prepare("SELECT is_banned FROM help_board_bans WHERE student_id = ? LIMIT 1");
        $ban_check_stmt->execute([$user_id]);
        $ban_check = $ban_check_stmt->fetch(PDO::FETCH_ASSOC);
        if ($ban_check && (int) $ban_check['is_banned'] === 1) {
            $_SESSION['help_board_banned_message'] =
                'Your access to the Help Board has been disabled by the administrator or because you reached 3 warnings. Your NoteSphere account remains active.';
            header("Location: student_home.php");
            exit();
        }
    } catch (PDOException $e) {
        error_log('[NoteSphere Help Board] POST ban check failed: ' . $e->getMessage());
        $_SESSION['help_board_message'] = 'Help Board moderation could not be verified. Please try again later.';
        $_SESSION['help_board_message_type'] = 'error';
        header("Location: student_home.php");
        exit();
    }

    // =====================================================
    // CSRF CHECK
    // =====================================================
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $csrf_token,
            $_POST['csrf_token']
        )
    ) {

        $_SESSION['help_board_message'] =
            'Invalid request. Please try again.';

        $_SESSION['help_board_message_type'] =
            'error';

        header("Location: help_board.php");
        exit();
    }

    $action =
        $_POST['action'] ?? '';

    // =====================================================
    // CREATE QUESTION / POST
    // =====================================================
    if ($action === 'create_question') {

        // Re-check admin posting setting server-side
        $current_posting_enabled = 0;

        try {

            $check_posting_stmt =
                $conn->query("
                    SELECT posting_enabled
                    FROM help_board_settings
                    WHERE id = 1
                    LIMIT 1
                ");

            $check_posting =
                $check_posting_stmt->fetch(PDO::FETCH_ASSOC);

            if ($check_posting) {

                $current_posting_enabled =
                    (int)
                    $check_posting['posting_enabled'];
            }

        } catch (PDOException $e) {

            $current_posting_enabled = 0;
        }

        if ($current_posting_enabled !== 1) {

            $_SESSION['help_board_message'] =
                'Student posting is currently disabled by the administrator.';

            $_SESSION['help_board_message_type'] =
                'error';

            header("Location: help_board.php");
            exit();
        }

        $title =
            trim($_POST['title'] ?? '');

        $details =
            trim($_POST['details'] ?? '');

        $is_anonymous =
            isset($_POST['is_anonymous'])
                ? 1
                : 0;

        if (
            $title === '' ||
            $details === ''
        ) {

            $_SESSION['help_board_message'] =
                'Please complete the question title and details.';

            $_SESSION['help_board_message_type'] =
                'error';

            header("Location: help_board.php");
            exit();
        }

        if (mb_strlen($title) > 255) {

            $_SESSION['help_board_message'] =
                'Question title is too long.';

            $_SESSION['help_board_message_type'] =
                'error';

            header("Location: help_board.php");
            exit();
        }

        $violation = helpBoardContentViolation($title . "\n" . $details);
        if ($violation !== null) {
            $autoBanned = helpBoardRecordWarning(
                $conn,
                $user_id,
                'Help Board Content Warning',
                $violation . ' Please keep Help Board posts respectful, academic, and relevant to school-related discussions.'
            );

            $_SESSION['help_board_message'] = $autoBanned
                ? 'Your content was blocked and your Help Board access has been restricted after reaching 3 warnings. Your NoteSphere account is not banned.'
                : 'Your content was blocked by the automatic Help Board filter. A warning has been added. Please keep posts academic, respectful, and school-related.';
            $_SESSION['help_board_message_type'] = 'error';
            header('Location: ' . ($autoBanned ? 'student_home.php' : 'help_board.php'));
            exit();
        }

        /*
         * Read the question before it is published. The AI must understand
         * English, Filipino/Tagalog, and Taglish. It auto-approves clearly
         * academic posts, blocks clearly non-academic ones, and leaves
         * anything unclear for the administrator.
         */
        $moderation = ns_ai_moderate_content('question', $title, $details, '', 4);

        if ($moderation['approve'] === false) {
            $moderationReason = trim((string) ($moderation['reason'] ?? ''));

            $_SESSION['help_board_message'] =
                'Your post was rejected because it does not look academic or school-related.'
                . ($moderationReason !== '' ? ' AI reason: ' . $moderationReason : '')
                . ' Please rewrite it so it is about your lessons, schoolwork, or campus concerns.';
            $_SESSION['help_board_message_type'] = 'error';
            header('Location: help_board.php?open=1');
            exit();
        }

        $moderationStatus = $moderation['approve'] === true ? 'approved' : 'pending';

        try {

            $stmt = $conn->prepare("
                INSERT INTO help_questions
                (
                    student_id,
                    title,
                    details,
                    is_anonymous,
                    moderation_status
                )
                VALUES (?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $user_id,
                $title,
                $details,
                $is_anonymous,
                $moderationStatus
            ]);

            $questionId = (int) $conn->lastInsertId();

            if ($moderationStatus === 'approved') {
                $_SESSION['help_board_message'] =
                    'Your question is academic, so it is now live on the Help Board.';
            } else {
                /*
                 * The AI could not confirm relevance; an admin decides.
                 * The student is never blocked while waiting.
                 */
                ns_notify_admins_review(
                    $conn,
                    'Help Board post awaiting approval',
                    'Title: ' . $title . ' | Submitted by user #' . $user_id,
                    '/NoteSphere/admin/manage_helpboard.php?status=pending',
                    'notesphere-approval-help-' . $questionId
                );

                $_SESSION['help_board_message'] =
                    'Your post was sent to an admin for review. You can keep using NoteSphere in the meantime.';
            }

            $_SESSION['help_board_message_type'] = 'success';

        } catch (PDOException $e) {

            $_SESSION['help_board_message'] =
                'Unable to post your question. Please try again.';

            $_SESSION['help_board_message_type'] =
                'error';
        }

        // Return to Help Board and show one SweetAlert success message.
        header("Location: help_board.php?posted=1");
        exit();
    }

    // =====================================================
    // ADD COMMENT + CREATE NOTIFICATION
    // =====================================================
    if ($action === 'add_comment') {

        ns_points_ensure_schema($conn);

        $question_id =
            (int) ($_POST['question_id'] ?? 0);

        $comment =
            trim($_POST['comment'] ?? '');

        if (
            $question_id <= 0 ||
            $comment === ''
        ) {

            $_SESSION['help_board_message'] =
                'Please enter a comment.';

            $_SESSION['help_board_message_type'] =
                'error';

            header("Location: help_board.php");
            exit();
        }

        $commentViolation = helpBoardContentViolation($comment);
        if ($commentViolation !== null) {
            $autoBanned = helpBoardRecordWarning(
                $conn,
                $user_id,
                'Help Board Comment Warning',
                $commentViolation . ' Please keep comments respectful and relevant to school-related discussions.'
            );
            $_SESSION['help_board_message'] = $autoBanned
                ? 'Your comment was blocked and your Help Board access has been restricted after reaching 3 warnings. Your NoteSphere account is not banned.'
                : 'Your comment was blocked by the automatic filter and a warning has been added.';
            $_SESSION['help_board_message_type'] = 'error';
            header('Location: ' . ($autoBanned ? 'student_home.php' : 'help_board.php'));
            exit();
        }

        try {

            $check = $conn->prepare("
                SELECT
                    id,
                    student_id,
                    title,
                    helpful_comment_id
                FROM help_questions
                WHERE id = ?
                  AND moderation_status = 'approved'
                LIMIT 1
            ");

            $check->execute([
                $question_id
            ]);

            $question =
                $check->fetch(PDO::FETCH_ASSOC);

            if (!$question) {

                $_SESSION['help_board_message'] =
                    'The post no longer exists.';

                $_SESSION['help_board_message_type'] =
                    'error';

                header("Location: help_board.php");
                exit();
            }

            if (!empty($question['helpful_comment_id'])) {
                $_SESSION['help_board_message'] =
                    'This question was already helped, so comments are closed.';
                $_SESSION['help_board_message_type'] = 'error';
                header("Location: help_board.php#post-" . $question_id);
                exit();
            }

            $post_owner_id =
                (int) $question['student_id'];

            $stmt = $conn->prepare("
                INSERT INTO help_comments
                (
                    question_id,
                    user_id,
                    comment
                )
                VALUES (?, ?, ?)
            ");

            $stmt->execute([
                $question_id,
                $user_id,
                $comment
            ]);

            $comment_id =
                (int) $conn->lastInsertId();

            // =================================================
            // CREATE NOTIFICATION FOR POST OWNER
            // Notification errors must not undo/report failure
            // after the comment itself has been saved.
            // =================================================
            if ($post_owner_id !== $user_id) {
                try {
                    $user_stmt = $conn->prepare("
                        SELECT full_name
                        FROM users
                        WHERE user_id = ?
                        LIMIT 1
                    ");

                    $user_stmt->execute([$user_id]);
                    $commenter = $user_stmt->fetch(PDO::FETCH_ASSOC);
                    $commenter_name = $commenter['full_name'] ?? 'A student';

                    $notification_title = 'New comment on your post';
                    $notification_message = $commenter_name .
                        ' commented on "' . $question['title'] . '".';

                    $notification_stmt = $conn->prepare("
                        INSERT INTO notifications
                        (user_id, type, title, message, question_id, comment_id)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");

                    $notification_stmt->execute([
                        $post_owner_id,
                        'comment',
                        $notification_title,
                        $notification_message,
                        $question_id,
                        $comment_id
                    ]);

                    if (function_exists('curl_init')) {
                        $pushPayload = json_encode([
                            'title' => $notification_title,
                            'body' => $notification_message,
                            'tag' => 'notesphere-comment-' . $comment_id,
                            'url' => '/NoteSphere/dashboard/help_board.php#comment-' . $comment_id,
                            'user_ids' => [$post_owner_id]
                        ]);
                        $ch = curl_init(ns_push_server_url('notify'));
                        if ($ch !== false) {
                            curl_setopt($ch, CURLOPT_POST, true);
                            curl_setopt($ch, CURLOPT_POSTFIELDS, $pushPayload);
                            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Accept: application/json']);
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
                            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
                            curl_exec($ch);
                        }
                    }
                } catch (PDOException $notificationError) {
                    error_log('Help Board comment notification failed: ' . $notificationError->getMessage());
                }
            }

            $_SESSION['help_board_message'] =
                'Comment added successfully.';

            $_SESSION['help_board_message_type'] =
                'success';

        } catch (Throwable $e) {

            // Comment itself failed: friendly message, NO white screen / raw error.
            $_SESSION['help_board_message'] =
                'We couldn\'t add your comment just now. Please check your connection and try again.';

            $_SESSION['help_board_message_type'] =
                'error';
        }

        // No blank/white screen: return to this post on Help Board.
        // Keep the application base path (/NoteSphere locally; project root on Vercel).
        header("Location: help_board.php#post-" . $question_id);
        exit();
    }

    // =====================================================
    // DISMISS WARNING
    // =====================================================
    if ($action === 'dismiss_warning') {

        $warning_id =
            (int) ($_POST['warning_id'] ?? 0);

        if ($warning_id <= 0) {
            $_SESSION['help_board_message'] = 'Invalid warning.';
            $_SESSION['help_board_message_type'] = 'error';
            header("Location: help_board.php");
            exit();
        }

        try {
            $stmt = $conn->prepare("
                UPDATE student_warnings
                SET dismissed = 1
                WHERE id = ?
                AND student_id = ?
            ");

            $stmt->execute([
                $warning_id,
                $user_id
            ]);

            $_SESSION['help_board_message'] = 'Warning dismissed.';
            $_SESSION['help_board_message_type'] = 'success';
        } catch (PDOException $e) {
            error_log('[NoteSphere Help Board] Dismiss warning failed: ' . $e->getMessage());
            $_SESSION['help_board_message'] = 'Unable to dismiss this warning. Please try again.';
            $_SESSION['help_board_message_type'] = 'error';
        }

        header("Location: help_board.php");
        exit();
    }

    // =====================================================
    // HIDE POST
    // =====================================================
    if ($action === 'hide_post') {

        $question_id =
            (int) ($_POST['question_id'] ?? 0);

        if ($question_id <= 0) {

            $_SESSION['help_board_message'] =
                'Invalid post.';

            $_SESSION['help_board_message_type'] =
                'error';

            header("Location: help_board.php");
            exit();
        }

        try {

            // Check if post exists
            $check_post = $conn->prepare("
                SELECT id
                FROM help_questions
                WHERE id = ?
                LIMIT 1
            ");

            $check_post->execute([
                $question_id
            ]);

            $existing_post =
                $check_post->fetch(PDO::FETCH_ASSOC);

            if (!$existing_post) {

                $_SESSION['help_board_message'] =
                    'The post no longer exists.';

                $_SESSION['help_board_message_type'] =
                    'error';

                header("Location: help_board.php");
                exit();
            }

            // Create hidden-post record
            $hide_stmt = $conn->prepare("
                SELECT id
                FROM help_hidden_posts
                WHERE question_id = ?
                AND user_id = ?
                LIMIT 1
            ");

            $hide_stmt->execute([
                $question_id,
                $user_id
            ]);

            $already_hidden =
                $hide_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$already_hidden) {

                $insert_hide =
                    $conn->prepare("
                        INSERT INTO help_hidden_posts
                        (
                            question_id,
                            user_id
                        )
                        VALUES (?, ?)
                    ");

                $insert_hide->execute([
                    $question_id,
                    $user_id
                ]);
            }

            $_SESSION['help_board_message'] =
                'Post hidden from your Help Board.';

            $_SESSION['help_board_message_type'] =
                'success';

        } catch (PDOException $e) {

            $_SESSION['help_board_message'] =
                'Unable to hide this post. Please try again.';

            $_SESSION['help_board_message_type'] =
                'error';
        }

        header("Location: help_board.php");
        exit();
    }

    // Unknown/forged POST actions always return to Help Board with feedback.
    $_SESSION['help_board_message'] = 'Invalid action. Please try again.';
    $_SESSION['help_board_message_type'] = 'error';
    header("Location: help_board.php");
    exit();
}

// =========================================================
// SEARCH
// =========================================================
$search =
    trim($_GET['search'] ?? '');

// =========================================================
// GET ADMIN WARNINGS
// =========================================================
$warnings = [];

try {

    $warning_stmt = $conn->prepare("
        SELECT
            id,
            title,
            message,
            created_at
        FROM student_warnings
        WHERE student_id = ?
        AND dismissed = 0
        ORDER BY created_at DESC
    ");

    $warning_stmt->execute([
        $user_id
    ]);

    $warnings =
        $warning_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    $warnings = [];
}

// =========================================================
// GET HELP BOARD POSTS
// =========================================================
$questions = [];

try {

    $sql = "
        SELECT
            q.id,
            q.student_id,
            q.title,
            q.details,
            q.is_anonymous,
            q.helpful_comment_id,
            q.resolved_at,
            q.created_at,
            u.full_name,
            u.profile_pic
        FROM help_questions q
        LEFT JOIN users u
            ON u.user_id = q.student_id
        LEFT JOIN help_hidden_posts hp
            ON hp.question_id = q.id
            AND hp.user_id = ?
        WHERE q.moderation_status = 'approved'
    ";

    $params = [
        $user_id
    ];

    // Hide previously hidden posts in the default feed only.
    // Search results may include them when they match the query.
    if ($search === '') {
        $sql .= " AND hp.id IS NULL ";
    }

    if ($search !== '') {

        $sql .= "
            AND (
                q.title LIKE ?
                OR q.details LIKE ?
                OR u.full_name LIKE ?
            )
        ";

        $search_value =
            '%' . $search . '%';

        $params[] =
            $search_value;

        $params[] =
            $search_value;

        $params[] =
            $search_value;
    }

    $sql .= "
        ORDER BY q.created_at DESC
    ";

    $stmt =
        $conn->prepare($sql);

    $stmt->execute($params);

    $questions =
        $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    $questions = [];
}

// Posts owned by the signed-in student. Opening their comment thread counts
// as reading those comment notifications.
$own_question_ids = [];
foreach ($questions as $own_question) {
    if ((int)($own_question['student_id'] ?? 0) === $user_id) {
        $own_question_ids[] = (int)$own_question['id'];
    }
}

// =========================================================
// GET COMMENTS
// =========================================================
$comments_by_question = [];

if (!empty($questions)) {

    $question_ids =
        array_column(
            $questions,
            'id'
        );

    $placeholders =
        implode(
            ',',
            array_fill(
                0,
                count($question_ids),
                '?'
            )
        );

    try {

        $comment_stmt =
            $conn->prepare("
                SELECT
                    c.id,
                    c.question_id,
                    c.user_id,
                    c.comment,
                    c.created_at,
                    u.full_name,
                    u.profile_pic
                FROM help_comments c
                LEFT JOIN users u
                    ON u.user_id = c.user_id
                WHERE c.question_id IN ($placeholders)
                ORDER BY c.created_at ASC
            ");

        $comment_stmt->execute(
            $question_ids
        );

        $all_comments =
            $comment_stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

        foreach (
            $all_comments as $comment
        ) {

            $comments_by_question[
                $comment['question_id']
            ][] = $comment;
        }

    } catch (PDOException $e) {

        $comments_by_question = [];
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Help Board | NoteSphere</title>

    <link rel="stylesheet" href="../assets/notification_badges.css">
    <script src="../assets/notification_badges.js" data-csrf="<?php echo htmlspecialchars(ns_notification_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>" defer></script>

    <!-- =====================================================
         AUTOMATIC THEME
    ====================================================== -->
    <script>
        (function () {

            const savedTheme =
                localStorage.getItem('notesphere_theme') ||
                localStorage.getItem('theme') ||
                'light';

            const normalizedTheme =
                savedTheme === 'light'
                    ? 'light'
                    : 'dark';

            document.documentElement.setAttribute(
                'data-theme',
                normalizedTheme
            );

        })();
    </script>

    <!-- One top loading bar + SweetAlert2 + shared upload processing -->
    <script src="../assets/ns_loading_bar.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="../assets/cloudinary_upload.js"></script>

    <style>

        /* =========================================================
           NOTESPHERE HELP BOARD
           RESPONSIVE + DARK/LIGHT THEME
        ========================================================= */

        :root {

            --bg: #080808;

            --topbar: rgba(8, 8, 8, 0.94);

            --card: #0d0d0d;

            --card-hover: #151515;

            --border: #252525;

            --border-hover: #383838;

            --text: #f8fafc;

            --sub-text: #bdbdbd;

            --muted: #777777;

            --input-bg: #151515;

            --input-border: #303030;

            --button-bg: #171717;

            --button-hover: #2b2b2b;

            --green: #a855f7;

            --green-text: #050505;

            --green-soft: #0e170c;

            --warning-bg:
                linear-gradient(
                    135deg,
                    #2b1600,
                    #171008
                );

            --warning-border: #9a5b00;

            --warning-text: #ffb300;

            --warning-message: #e5e7eb;

            --warning-close-bg:
                rgba(255,255,255,0.08);

            --warning-close-hover:
                rgba(255,255,255,0.18);

            --shadow:
                rgba(0,0,0,0.35);
        }

        /* =========================================================
           LIGHT THEME
        ========================================================= */

        html[data-theme="light"] {

            --bg: #ffffff;

            --topbar:
                rgba(255,255,255,0.94);

            --card: #ffffff;

            --card-hover: #f3f6f4;

            --border: #dfe6e1;

            --border-hover: #cbd6cf;

            --text: #17211b;

            --sub-text: #59635d;

            --muted: #7a847e;

            --input-bg: #f8fafc;

            --input-border: #dfe6e1;

            --button-bg: #edf1ee;

            --button-hover: #e1e7e3;

            --green: #24a812;

            --green-text: #ffffff;

            --green-soft: #edf9ea;

            --warning-bg:
                linear-gradient(
                    135deg,
                    #fff7df,
                    #fffaf0
                );

            --warning-border: #d89a00;

            --warning-text: #a96c00;

            --warning-message: #5b4b2a;

            --warning-close-bg:
                rgba(0,0,0,0.06);

            --warning-close-hover:
                rgba(0,0,0,0.12);

            --shadow:
                rgba(0,0,0,0.10);
        }

        /* =========================================================
           RESET
        ========================================================= */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html {
            min-height: 100%;
            scroll-behavior: smooth;
            background: #0b0b0b;
        }

        html[data-theme="light"] {
            background: #ffffff;
        }

        /* =========================================================
           BACKGROUND - SAME AS VIEW NOTES
        ========================================================= */

        body {
            position: relative;
            min-height: 100vh;
            font-family:
                Arial,
                Helvetica,
                sans-serif;
            color: var(--text);
            overflow-x: hidden;
            background: var(--bg);
            transition:
                background-color 0.25s ease,
                color 0.25s ease;
        }

        body::before {
            content: none;
        }

        /* =========================================================
           TOP BAR
        ========================================================= */

        .topbar {

            position: sticky;

            top: 0;

            z-index: 1000;

            width: 100%;

            min-height: 70px;

            background: var(--topbar);

            border-bottom:
                1px solid var(--border);

            display: flex;

            align-items: center;

            justify-content: space-between;

            padding:
                0 22px;

            backdrop-filter: blur(16px);

            -webkit-backdrop-filter:
                blur(16px);

            transition:
                background 0.25s ease,
                border-color 0.25s ease;
        }

        .top-left {

            display: flex;

            align-items: center;

            flex:
                0 0 180px;

            min-width: 0;
        }

        .back-btn {

            width: 42px;

            height: 42px;

            flex-shrink: 0;

            border: none;

            border-radius: 50%;

            background: var(--button-bg);

            color: var(--text);

            font-size: 23px;

            line-height: 1;

            cursor: pointer;

            display: flex;

            align-items: center;

            justify-content: center;

            transition:
                background 0.2s ease,
                transform 0.2s ease;
        }

        .back-btn:hover {

            background:
                var(--button-hover);

            transform:
                scale(1.06);
        }

        .brand {

            margin-left: 12px;

            font-size: 19px;

            font-weight: 700;

            color: var(--green);

            white-space: nowrap;
        }

        /* =========================================================
           TOP NAV
        ========================================================= */

        .top-nav {

            display: flex;

            align-items: center;

            justify-content: center;

            gap: 6px;

            flex: 1;

            min-width: 0;
        }

        .nav-item {

            width: 105px;

            height: 58px;

            flex-shrink: 1;

            border-radius: 10px;

            display: flex;

            flex-direction: column;

            align-items: center;

            justify-content: center;

            text-decoration: none;

            color: var(--muted);

            transition:
                background 0.2s ease,
                color 0.2s ease;

            position: relative;

            min-width: 0;
        }

        .nav-item svg {

            width: 22px;

            height: 22px;

            margin-bottom: 3px;

            flex-shrink: 0;
        }

        .nav-item span {

            font-size: 11px;

            white-space: nowrap;

            overflow: hidden;

            text-overflow: ellipsis;

            max-width: 100%;
        }

        .nav-item:hover {

            background:
                var(--card-hover);

            color: var(--text);
        }

        .nav-item.active {

            color: var(--green);
        }

        .nav-item.active::after {

            content: "";

            position: absolute;

            bottom: 0;

            left: 20px;

            right: 20px;

            height: 3px;

            border-radius: 10px;

            background:
                var(--green);
        }

        /* =========================================================
           RIGHT SIDE
        ========================================================= */

        .top-right {

            flex:
                0 0 180px;

            min-width: 0;

            display: flex;

            justify-content: flex-end;
        }

        .profile-btn {

            display: flex;

            align-items: center;

            gap: 8px;

            max-width: 100%;

            text-decoration: none;

            color: var(--text);

            padding:
                7px 10px;

            border-radius: 10px;

            transition:
                background 0.2s ease;
        }

        .profile-btn:hover {

            background:
                var(--button-bg);
        }

        .profile-circle {

            width: 36px;

            height: 36px;

            flex-shrink: 0;

            border-radius: 50%;

            background:
                var(--green);

            color:
                var(--green-text);

            display: flex;

            align-items: center;

            justify-content: center;

            font-weight: 700;

            font-size: 15px;

            overflow: hidden;
        }

        .profile-circle img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 50%;
            display: block;
        }

        .profile-name {

            max-width: 105px;

            white-space: nowrap;

            overflow: hidden;

            text-overflow: ellipsis;

            font-size: 13px;
        }

        /* =========================================================
           MAIN PAGE
        ========================================================= */

        .page {

            width: 100%;

            max-width: 800px;

            margin:
                0 auto;

            padding:
                28px 15px 70px;
        }

        .page-heading {

            margin-bottom: 20px;
        }

        .page-heading h1 {

            font-size: 27px;

            line-height: 1.2;

            margin-bottom: 6px;
        }

        .page-heading p {

            color: var(--muted);

            font-size: 14px;

            line-height: 1.5;
        }

        /* =========================================================
           WARNING
        ========================================================= */

        .warning-card {

            position: relative;

            background:
                var(--warning-bg);

            border:
                1px solid var(--warning-border);

            border-left:
                4px solid var(--warning-text);

            border-radius: 14px;

            padding:
                16px 48px 16px 18px;

            margin-bottom: 15px;

            overflow: hidden;
        }

        .warning-title {

            color:
                var(--warning-text);

            font-weight: 700;

            font-size: 15px;

            line-height: 1.4;

            margin-bottom: 7px;
        }

        .warning-message {

            color:
                var(--warning-message);

            line-height: 1.55;

            font-size: 14px;

            white-space: pre-wrap;

            word-break: break-word;
        }

        .warning-date {

            margin-top: 9px;

            color:
                var(--muted);

            font-size: 11px;
        }

        .warning-close {

            position: absolute;

            top: 12px;

            right: 12px;

            width: 30px;

            height: 30px;

            border: none;

            border-radius: 50%;

            background:
                var(--warning-close-bg);

            color:
                var(--text);

            font-size: 18px;

            line-height: 1;

            cursor: pointer;

            display: flex;

            align-items: center;

            justify-content: center;
        }

        .warning-close:hover {

            background:
                var(--warning-close-hover);
        }

        /* =========================================================
           SEARCH
        ========================================================= */

        .search-box {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius: 14px;

            padding: 12px;

            margin-bottom: 15px;

            box-shadow:
                0 8px 25px var(--shadow);
        }

        .search-form {

            display: flex;

            gap: 8px;

            width: 100%;
        }

        .search-input {

            flex: 1;

            min-width: 0;

            width: 100%;

            background:
                var(--input-bg);

            border:
                1px solid var(--input-border);

            border-radius: 10px;

            padding:
                12px 14px;

            color:
                var(--text);

            outline: none;

            font-size: 14px;

            transition:
                border-color 0.2s ease,
                background 0.2s ease;
        }

        .search-input::placeholder {

            color:
                var(--muted);
        }

        .search-input:focus {

            border-color:
                var(--green);
        }

        .search-btn {

            flex-shrink: 0;

            border: none;

            background:
                var(--green);

            color:
                var(--green-text);

            font-weight: 700;

            border-radius: 10px;

            padding:
                0 18px;

            min-height: 42px;

            cursor: pointer;

            transition:
                filter 0.2s ease,
                transform 0.15s ease;
        }

        .search-btn:hover {

            filter: brightness(0.92);

            transform:
                translateY(-1px);
        }

        /* =========================================================
           CREATE POST
        ========================================================= */

        .create-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius: 15px;

            padding: 18px;

            margin-bottom: 18px;

            box-shadow:
                0 8px 25px var(--shadow);
        }

        .create-card[hidden] {
            display: none !important;
        }

        .create-trigger {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            margin-bottom: 18px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 15px;
            box-shadow: 0 8px 25px var(--shadow);
        }

        .create-trigger-btn {
            flex: 1;
            min-width: 0;
            text-align: left;
            padding: 11px 16px;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: var(--input-bg);
            color: var(--muted);
            font: inherit;
            font-size: 13px;
            cursor: pointer;
            transition: border-color .15s ease, color .15s ease, background .15s ease;
        }

        .create-trigger-btn:hover,
        .create-trigger-btn:focus-visible {
            border-color: var(--green);
            color: var(--text);
        }

        .create-trigger-btn:disabled {
            cursor: not-allowed;
            opacity: .65;
        }

        .create-close {
            width: 34px;
            height: 34px;
            min-width: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: transparent;
            color: var(--muted);
            font-size: 22px;
            line-height: 1;
            cursor: pointer;
        }

        .create-close:hover,
        .create-close:focus-visible {
            color: var(--text);
            border-color: var(--green);
        }

        .create-top {

            display: flex;

            align-items: center;

            gap: 12px;

            margin-bottom: 15px;

            min-width: 0;
        }

        .avatar {

            width: 42px;

            height: 42px;

            flex-shrink: 0;

            border-radius: 50%;

            background:
                var(--green);

            color:
                var(--green-text);

            display: flex;

            align-items: center;

            justify-content: center;

            font-weight: 800;
        }

        .create-name {

            font-weight: 700;

            font-size: 14px;

            overflow: hidden;

            text-overflow: ellipsis;

            white-space: nowrap;
        }

        .create-sub {

            color:
                var(--muted);

            font-size: 12px;

            margin-top: 2px;

            line-height: 1.4;
        }

        .create-input {

            display: block;

            width: 100%;

            background:
                var(--input-bg);

            border:
                1px solid var(--input-border);

            border-radius: 10px;

            color:
                var(--text);

            padding:
                12px 13px;

            margin-bottom: 10px;

            outline: none;

            font-family: inherit;

            font-size: 14px;

            transition:
                border-color 0.2s ease,
                background 0.2s ease;
        }

        .create-input::placeholder {

            color:
                var(--muted);
        }

        .create-input:focus {

            border-color:
                var(--green);
        }

        textarea.create-input {

            min-height: 110px;

            resize: vertical;
        }

        .create-bottom {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 10px;

            padding-top: 4px;
        }

        .anonymous-label {

            display: flex;

            align-items: center;

            gap: 8px;

            color:
                var(--sub-text);

            font-size: 13px;

            cursor: pointer;

            min-width: 0;
        }

        .anonymous-label input {

            accent-color:
                var(--green);

            width: 16px;

            height: 16px;

            flex-shrink: 0;
        }

        .post-btn {

            flex-shrink: 0;

            border: none;

            border-radius: 9px;

            background:
                var(--green);

            color:
                var(--green-text);

            font-weight: 800;

            padding:
                11px 20px;

            cursor: pointer;

            transition:
                filter 0.2s ease,
                transform 0.15s ease;
        }

        .post-btn:hover {

            filter: brightness(0.9);

            transform:
                translateY(-1px);
        }

        .post-btn:disabled {

            opacity: 0.55;

            cursor: not-allowed;

            transform: none;
        }

        /* =========================================================
           FEED
        ========================================================= */

        .feed-title {

            color:
                var(--sub-text);

            font-size: 13px;

            font-weight: 700;

            margin:
                20px 3px 10px;

            text-transform: uppercase;

            letter-spacing: 0.5px;
        }

        /* =========================================================
           POST CARD
        ========================================================= */

        .post-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius: 15px;

            margin-bottom: 15px;

            overflow: visible;

            box-shadow:
                0 8px 25px var(--shadow);
        }

        .post-header {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 10px;

            padding:
                17px 18px 10px;
        }

        .post-user {

            display: flex;

            align-items: center;

            gap: 11px;

            min-width: 0;
        }

        .post-user > div:last-child {

            min-width: 0;
        }

        .post-user-name {

            font-size: 14px;

            font-weight: 700;

            overflow: hidden;

            text-overflow: ellipsis;

            white-space: nowrap;
        }

        .post-time {

            color:
                var(--muted);

            font-size: 11px;

            margin-top: 3px;
        }

        /* =========================================================
           POST MENU
        ========================================================= */

        .post-menu {

            position: relative;

            flex-shrink: 0;
        }

        .menu-btn {

            width: 34px;

            height: 34px;

            border: none;

            border-radius: 50%;

            background: transparent;

            color:
                var(--muted);

            cursor: pointer;

            font-size: 20px;

            display: flex;

            align-items: center;

            justify-content: center;
        }

        .menu-btn:hover {

            background:
                var(--button-bg);

            color:
                var(--text);
        }

        .menu-form {

            position: absolute;

            top: 38px;

            right: 0;

            display: none;

            background:
                var(--card);

            border:
                1px solid var(--border-hover);

            border-radius: 10px;

            overflow: hidden;

            min-width: 130px;

            z-index: 100;

            box-shadow:
                0 8px 25px var(--shadow);
        }

        .menu-form.show {

            display: block;
        }

        .hide-btn {

            width: 100%;

            border: none;

            background: transparent;

            color:
                var(--text);

            text-align: left;

            padding:
                11px 13px;

            cursor: pointer;
        }

        .hide-btn:hover {

            background:
                var(--button-hover);
        }

        /* =========================================================
           POST CONTENT
        ========================================================= */

        .post-content {

            padding:
                3px 18px 17px;
        }

        .post-title {

            font-size: 19px;

            line-height: 1.35;

            font-weight: 700;

            margin-bottom: 8px;

            color:
                var(--text);

            overflow-wrap: anywhere;
        }

        .post-details {

            color:
                var(--sub-text);

            font-size: 14px;

            line-height: 1.6;

            white-space: pre-wrap;

            word-break: break-word;

            overflow-wrap: anywhere;
        }

        .post-footer {

            border-top:
                1px solid var(--border);

            padding:
                10px 18px;

            color:
                var(--muted);

            font-size: 12px;
        }

        .comments-toggle {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            border: 0;
            padding: 0;
            margin: 0;
            background: transparent;
            color: var(--muted);
            font: inherit;
            cursor: pointer;
            text-align: left;
        }

        .comments-toggle:hover,
        .comments-toggle:focus-visible {
            color: var(--green);
        }

        .comments-toggle:focus-visible {
            outline: 2px solid var(--green);
            outline-offset: 4px;
            border-radius: 3px;
        }

        /* =========================================================
           COMMENTS
        ========================================================= */

        .comments {

            display: none;

            border-top:
                1px solid var(--border);

            padding:
                12px 18px 16px;
        }

        .comments.open {
            display: block;
        }

        .comment {

            display: flex;

            gap: 9px;

            margin-bottom: 10px;

            min-width: 0;
        }

        .comment-avatar {

            width: 30px;

            height: 30px;

            flex-shrink: 0;

            border-radius: 50%;

            background:
                var(--button-hover);

            color:
                var(--text);

            display: flex;

            align-items: center;

            justify-content: center;

            font-size: 11px;

            font-weight: 700;
        }

        .comment-body {

            background:
                var(--card-hover);

            border-radius: 12px;

            padding:
                8px 11px;

            flex: 1;

            min-width: 0;
        }

                .accepted-badge{display:inline-flex;align-items:center;margin-left:8px;padding:2px 8px;border-radius:999px;background:rgba(168,85,247,.14);color:var(--accent);font-size:10px;font-weight:800;white-space:nowrap}

.comment-name {

            font-weight: 700;

            font-size: 12px;

            margin-bottom: 3px;
        }

        .comment-text {

            color:
                var(--sub-text);

            font-size: 13px;

            line-height: 1.45;

            white-space: pre-wrap;

            word-break: break-word;

            overflow-wrap: anywhere;
        }

        .comment-time {

            color:
                var(--muted);

            font-size: 10px;

            margin-top: 4px;
        }

        .post-resolved {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 8px;
            padding: 5px 11px;
            border: 1px solid rgba(34, 197, 94, .35);
            border-radius: 999px;
            background: rgba(34, 197, 94, .12);
            color: #86efac;
            font-size: .7rem;
            font-weight: 800;
        }

        .comments-closed {
            margin-top: 10px;
            padding: 12px 14px;
            border: 1px solid var(--line);
            border-radius: 10px;
            color: var(--muted-strong);
            font-size: .8rem;
            line-height: 1.6;
        }

        .comment-form {

            display: flex;

            gap: 8px;

            margin-top: 8px;

            width: 100%;
        }

        .comment-input {

            flex: 1;

            min-width: 0;

            width: 100%;

            border:
                1px solid var(--input-border);

            background:
                var(--input-bg);

            color:
                var(--text);

            border-radius: 18px;

            padding:
                9px 13px;

            outline: none;

            font-family: inherit;

            font-size: 13px;
        }

        .comment-input::placeholder {

            color:
                var(--muted);
        }

        .comment-input:focus {

            border-color:
                var(--green);
        }

        .comment-btn {

            width: 38px;

            height: 38px;

            flex-shrink: 0;

            border: none;

            border-radius: 50%;

            background:
                var(--green);

            color:
                var(--green-text);

            cursor: pointer;

            font-weight: 900;

            font-size: 15px;

            display: flex;

            align-items: center;

            justify-content: center;
        }

        /* =========================================================
           EMPTY STATE
        ========================================================= */

        .empty-card {

            background:
                var(--card);

            border:
                1px solid var(--border);

            border-radius: 15px;

            text-align: center;

            padding:
                45px 20px;

            color:
                var(--muted);

            box-shadow:
                0 8px 25px var(--shadow);
        }

        .empty-icon {

            font-size: 42px;

            margin-bottom: 12px;
        }

        .empty-card h3 {

            color:
                var(--text);

            margin-bottom: 6px;
        }

        /* =========================================================
           TABLET
        ========================================================= */

        @media (max-width: 900px) {

            .top-left {
                flex-basis: 130px;
            }

            .top-right {
                flex-basis: 130px;
            }

            .nav-item {
                width: 82px;
            }

            .profile-name {
                max-width: 75px;
            }
        }

        /* =========================================================
           MOBILE
        ========================================================= */

        @media (max-width: 750px) {

            .topbar {

                min-height: 64px;

                padding:
                    0 10px;

                gap: 5px;
            }

            .top-left {

                flex:
                    0 0 auto;
            }

            .brand {

                display: none;
            }

            .back-btn {

                width: 38px;

                height: 38px;

                font-size: 21px;
            }

            .top-nav {

                flex: 1;

                gap: 2px;

                justify-content: center;
            }

            .nav-item {

                width: 64px;

                height: 54px;

                border-radius: 9px;
            }

            .nav-item svg {

                width: 20px;

                height: 20px;
            }

            .nav-item span {

                font-size: 9px;
            }

            .nav-item.active::after {

                left: 15px;

                right: 15px;

                height: 2px;
            }

            .top-right {

                flex:
                    0 0 auto;

                width: auto;
            }

            .profile-name {

                display: none;
            }

            .profile-btn {

                padding:
                    4px;
            }

            .profile-circle {

                width: 36px;

                height: 36px;
            }

            .page {

                width: 100%;

                padding:
                    20px 10px 50px;
            }

            .page-heading {

                margin-bottom: 16px;
            }

            .page-heading h1 {

                font-size: 24px;
            }

            .page-heading p {

                font-size: 13px;
            }

            .warning-card {

                padding:
                    15px 45px 15px 15px;

                border-radius: 12px;
            }

            .search-box {

                padding: 10px;

                border-radius: 12px;
            }

            .create-card {

                padding: 15px;

                border-radius: 13px;
            }

            .post-card {

                border-radius: 13px;
            }

            .post-header {

                padding:
                    14px 14px 9px;
            }

            .post-content {

                padding:
                    3px 14px 15px;
            }

            .comments {

                padding:
                    11px 14px 14px;
            }

            .post-title {

                font-size: 17px;
            }

            .post-details {

                font-size: 13px;

                line-height: 1.55;
            }
        }

        /* =========================================================
           SMALL PHONES
        ========================================================= */

        @media (max-width: 480px) {

            .topbar {

                min-height: 60px;

                padding:
                    0 7px;
            }

            .back-btn {

                width: 34px;

                height: 34px;

                font-size: 19px;
            }

            .top-nav {

                gap: 0;
            }

            .nav-item {

                width: 58px;

                height: 50px;
            }

            .nav-item svg {

                width: 18px;

                height: 18px;

                margin-bottom: 2px;
            }

            .nav-item span {

                font-size: 8px;
            }

            .profile-circle {

                width: 34px;

                height: 34px;

                font-size: 14px;
            }

            .page {

                padding:
                    17px 8px 45px;
            }

            .page-heading h1 {

                font-size: 22px;
            }

            .page-heading p {

                font-size: 12px;
            }

            /* Search */

            .search-form {

                flex-direction: column;

                gap: 7px;
            }

            .search-input {

                min-height: 42px;
            }

            .search-btn {

                width: 100%;

                height: 42px;

                padding: 0;
            }

            /* Create post */

            .create-card {

                padding: 13px;
            }

            .create-top {

                gap: 9px;
            }

            .avatar {

                width: 38px;

                height: 38px;
            }

            .create-name {

                font-size: 13px;
            }

            .create-sub {

                font-size: 11px;
            }

            textarea.create-input {

                min-height: 100px;
            }

            .create-bottom {

                align-items:
                    stretch;

                flex-direction:
                    column;

                gap: 12px;
            }

            .anonymous-label {

                padding:
                    2px 0;
            }

            .post-btn {

                width: 100%;

                min-height: 42px;
            }

            /* Post */

            .post-header {

                padding:
                    12px 12px 8px;
            }

            .post-content {

                padding:
                    3px 12px 14px;
            }

            .post-title {

                font-size: 16px;

                line-height: 1.4;
            }

            .post-details {

                font-size: 13px;
            }

            .post-footer {

                padding:
                    9px 12px;
            }

            .comments {

                padding:
                    10px 12px 13px;
            }

            .comment {

                gap: 7px;
            }

            .comment-avatar {

                width: 28px;

                height: 28px;
            }

            .comment-body {

                padding:
                    7px 9px;
            }

            .comment-text {

                font-size: 12px;
            }

            .comment-form {

                gap: 6px;
            }

            .comment-input {

                font-size: 12px;

                padding:
                    9px 11px;
            }

            .comment-btn {

                width: 36px;

                height: 36px;
            }

            .empty-card {

                padding:
                    38px 15px;
            }
        }

        /* =========================================================
           VERY SMALL PHONES
        ========================================================= */

        @media (max-width: 350px) {

            .topbar {

                padding:
                    0 5px;
            }

            .back-btn {

                width: 32px;

                height: 32px;
            }

            .nav-item {

                width: 52px;
            }

            .nav-item span {

                font-size: 7px;
            }

            .profile-circle {

                width: 32px;

                height: 32px;
            }

            .page {

                padding-left: 6px;

                padding-right: 6px;
            }
        }

        /* =========================================================
           TOUCH DEVICES
        ========================================================= */

        @media (hover: none) {

            .nav-item:hover,
            .back-btn:hover,
            .menu-btn:hover,
            .post-btn:hover,
            .search-btn:hover {

                transform: none;

                filter: none;
            }
        }

        /* =========================================================
           ACCESSIBILITY
        ========================================================= */

        button,
        input,
        textarea {

            -webkit-tap-highlight-color:
                transparent;
        }

        button:focus-visible,
        a:focus-visible,
        input:focus-visible,
        textarea:focus-visible {

            outline:
                2px solid var(--green);

            outline-offset:
                2px;
        }
        /* MESSAGE NAVIGATION BADGE */
.nav-item.message-nav {
    position: relative;
}

.nav-item.message-nav svg {
    width: 22px;
    height: 22px;
    margin-bottom: 3px;
}

@media (max-width: 750px) {
    .nav-item.message-nav svg {
        width: 20px;
        height: 20px;
    }
}

@media (max-width: 480px) {
    .nav-item.message-nav svg {
        width: 18px;
        height: 18px;
        margin-bottom: 2px;
    }
}

            /* iOS: keep form fields at 16px so Safari does not zoom on focus. */
        @supports (-webkit-touch-callout: none) {
            input,
            select,
            textarea {
                font-size: 16px;
            }
        }
</style>

    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>

    <style>
        /* Help Board — same look as the student home dashboard */
        .hb-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .hb-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35;mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .hb-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:hbFloat 10s ease-in-out infinite}
        .hb-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .hb-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .hb-ambient .b3{width:300px;height:300px;background:#a855f7;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes hbFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        body > .topbar,body > main{position:relative;z-index:1}

        .topbar{
            background:var(--panel-solid)!important;
            border-bottom:1px solid var(--line)!important;
            box-shadow:var(--shadow);
        }
        [data-theme="light"] .topbar{background:var(--panel-solid)!important}
        .top-left .brand{color:var(--accent)!important;background:none!important;-webkit-background-clip:border-box!important;background-clip:border-box!important;font-weight:800!important;letter-spacing:-.02em}

        .page-heading::before{
            content:'COMMUNITY SUPPORT';display:inline-block;margin-bottom:12px;padding:6px 12px;
            border:1px solid var(--line);border-radius:999px;background:rgba(255,255,255,.04);
            color:var(--muted-strong);font-size:.64rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase;
        }
        .page-heading h1{font-size:clamp(1.9rem,4vw,2.8rem)!important;font-weight:800!important;letter-spacing:-.045em;line-height:1.1}
        .page-heading p{color:var(--muted)!important;line-height:1.7}

        .post-result-banner{display:flex;align-items:flex-start;gap:11px;margin:0 0 22px;padding:14px 17px;border-radius:13px;font-size:.85rem;line-height:1.6;font-weight:600;background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.35);color:#86efac}
        .post-result-banner.info{background:rgba(76,201,255,.1);border-color:rgba(76,201,255,.35);color:#7dd3fc}
        .post-result-banner.error{background:rgba(239,68,68,.1);border-color:rgba(239,68,68,.35);color:#fca5a5}
        [data-theme="light"] .post-result-banner{color:#166534;background:#f0fdf4;border-color:#bbf7d0}
        [data-theme="light"] .post-result-banner.info{color:#075985;background:#f0f9ff;border-color:#bae6fd}
        [data-theme="light"] .post-result-banner.error{color:#991b1b;background:#fef2f2;border-color:#fecaca}
        .post-result-banner .prb-icon{flex:0 0 auto;font-size:1rem;line-height:1.4}

        .search-box,.create-card,.warning-card,.post-card,.empty-card{
            background:radial-gradient(circle at 50% 0%,rgba(168,85,247,.09),transparent 55%),var(--card)!important;
            border:1px solid var(--line)!important;border-radius:18px!important;
            backdrop-filter:blur(14px);box-shadow:0 18px 44px rgba(6,3,18,.3);
        }
        .search-input{background:rgba(255,255,255,.05)!important;border:1px solid var(--line-strong)!important;color:var(--text)!important;border-radius:11px!important}
        [data-theme="light"] .search-input{background:rgba(255,255,255,.9)!important}
        input::placeholder{color:var(--muted)!important}
        .search-btn,.post-btn,.comment-btn{
            background:var(--gradient)!important;color:#ffffff!important;border:0!important;
            border-radius:10px!important;font-weight:800!important;box-shadow:0 10px 28px var(--glow);
        }
        .search-btn:hover,.post-btn:hover{filter:brightness(1.08);transform:translateY(-2px)}

        .create-top{border-bottom-color:var(--line)!important}
        .avatar{background:var(--gradient)!important;color:#ffffff!important;font-weight:800!important;overflow:hidden}
        .avatar-photo{width:100%;height:100%;object-fit:cover;display:block;border-radius:inherit}
        .comment-avatar{overflow:hidden}
        .create-name{color:var(--text)!important;font-weight:800!important}
        .create-sub{color:var(--muted)!important;line-height:1.6}
        .post-card{transition:border-color .25s ease,box-shadow .25s ease,transform .25s ease!important}
        .post-card:hover{border-color:rgba(168,85,247,.45)!important;box-shadow:0 18px 44px rgba(168,85,247,.16)!important}
        .post-title,.post-author{color:var(--text)!important}
        .post-excerpt,.post-meta{color:var(--muted)!important}
        .warning-card{border-color:rgba(168,85,247,.35)!important;background:rgba(168,85,247,.08)!important}
        .warning-title{color:var(--pink)!important;font-weight:800!important}
        .warning-message,.warning-date{color:var(--muted-strong)!important}


        /* =========================================================
           NOTESPHERE NEON PURPLE THEME
           Visual-only overrides. Existing PHP, database, forms,
           moderation, notifications and JavaScript remain unchanged.
        ========================================================= */
        :root {
            --hb-purple: #8b35ff;
            --hb-purple-bright: #b65cff;
            --hb-purple-deep: #4210a8;
            --hb-neon: #39f5b2;
            --hb-glow: rgba(153, 75, 255, .28);
        }

        html[data-theme="dark"] body,
        html:not([data-theme]) body {
            background:
                radial-gradient(ellipse at 12% 0%, rgba(93, 25, 190, .22), transparent 38%),
                radial-gradient(ellipse at 95% 85%, rgba(43, 19, 112, .24), transparent 38%),
                #09051a !important;
            color: #f7f2ff !important;
        }
        html[data-theme="dark"] {
            --bg: #09051a;
            --card: #15102b;
            --card-hover: #21163c;
            --border: rgba(171, 111, 255, .24);
            --border-hover: rgba(190, 133, 255, .55);
            --text: #f7f2ff;
            --sub-text: #d5c8ed;
            --muted: #a99abb;
            --input-bg: #100b22;
            --input-border: rgba(171, 111, 255, .3);
            --button-bg: #211638;
            --button-hover: #33204f;
            --green: #a855f7;
            --green-text: #ffffff;
            --green-soft: rgba(168, 85, 247, .14);
        }
        html[data-theme="light"] {
            --green: #8738df;
            --green-text: #ffffff;
            --green-soft: #f3eaff;
        }

        .hb-ambient .b1 {
            background: #8b35ff !important;
            opacity: .27 !important;
        }
        .hb-ambient .b2 {
            background: #4b20c9 !important;
            opacity: .22 !important;
        }
        .hb-ambient .b3 {
            background: #c04cff !important;
            opacity: .17 !important;
        }
        .hb-ambient::before {
            background:
                repeating-linear-gradient(0deg, rgba(176,119,255,.055) 0 1px, transparent 1px 38px),
                repeating-linear-gradient(90deg, rgba(176,119,255,.055) 0 1px, transparent 1px 38px) !important;
        }

        .topbar {
            background: rgba(13, 8, 31, .88) !important;
            border-bottom: 1px solid rgba(169, 104, 255, .25) !important;
            box-shadow: 0 10px 35px rgba(4, 1, 15, .28) !important;
        }
        html[data-theme="light"] .topbar {
            background: rgba(255,255,255,.92) !important;
            border-bottom-color: rgba(135,56,223,.18) !important;
        }
        .brand,
        .nav-item.active {
            color: #bd7aff !important;
        }
        .nav-item.active::after {
            background: linear-gradient(90deg, #8b35ff, #d06bff) !important;
            box-shadow: 0 0 14px rgba(176,92,255,.65) !important;
        }
        .back-btn {
            border: 1px solid rgba(176, 112, 255, .25) !important;
            background: rgba(137, 56, 223, .13) !important;
        }
        .back-btn:hover {
            background: rgba(137, 56, 223, .28) !important;
            box-shadow: 0 0 18px rgba(168,85,247,.2);
        }

        .page-heading::before {
            color: #d2a8ff !important;
            border-color: rgba(176,112,255,.32) !important;
            background: rgba(137,56,223,.12) !important;
        }
        .page-heading h1 {
            background: linear-gradient(100deg, #ffffff 12%, #d8b5ff 58%, #a66aff 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent !important;
        }
        html[data-theme="light"] .page-heading h1 {
            background: linear-gradient(100deg, #281044, #7834c6 72%, #a04cff);
            -webkit-background-clip: text;
            background-clip: text;
        }

        .search-box,
        .create-card,
        .warning-card,
        .post-card,
        .empty-card {
            border: 1px solid rgba(171,111,255,.24) !important;
            border-radius: 18px !important;
            background:
                radial-gradient(ellipse at 50% 0%, rgba(137,56,223,.13), transparent 58%),
                rgba(20, 14, 42, .94) !important;
            box-shadow: 0 16px 42px rgba(5, 2, 19, .28),
                        inset 0 1px 0 rgba(255,255,255,.035) !important;
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
        }
        html[data-theme="light"] .search-box,
        html[data-theme="light"] .create-card,
        html[data-theme="light"] .warning-card,
        html[data-theme="light"] .post-card,
        html[data-theme="light"] .empty-card {
            background:
                radial-gradient(ellipse at 50% 0%, rgba(168,85,247,.07), transparent 60%),
                #ffffff !important;
            border-color: rgba(135,56,223,.2) !important;
            box-shadow: 0 12px 32px rgba(69,35,105,.08) !important;
        }
        .post-card:hover {
            border-color: rgba(190,125,255,.62) !important;
            box-shadow: 0 18px 46px rgba(118,50,210,.2),
                        0 0 0 1px rgba(190,125,255,.08) !important;
            transform: translateY(-2px);
        }
        .post-title,
        .post-author,
        .create-name {
            color: var(--text) !important;
        }
        .post-excerpt,
        .post-meta,
        .create-sub {
            color: var(--muted) !important;
        }

        .search-input,
        .create-input,
        .comment-input {
            background: rgba(12, 8, 28, .78) !important;
            border: 1px solid rgba(171,111,255,.27) !important;
            color: #f7f2ff !important;
            border-radius: 12px !important;
        }
        .search-input:focus,
        .create-input:focus,
        .comment-input:focus {
            border-color: #b46aff !important;
            box-shadow: 0 0 0 3px rgba(168,85,247,.14) !important;
        }
        html[data-theme="light"] .search-input,
        html[data-theme="light"] .create-input,
        html[data-theme="light"] .comment-input {
            background: #fbf9ff !important;
            color: #241632 !important;
            border-color: rgba(135,56,223,.23) !important;
        }

        .search-btn,
        .post-btn,
        .comment-btn {
            background: linear-gradient(115deg, #7024d8, #a344f2 58%, #c05bff) !important;
            color: #ffffff !important;
            border: 1px solid rgba(226,194,255,.2) !important;
            box-shadow: 0 8px 22px rgba(128,48,220,.28) !important;
        }
        .search-btn:hover,
        .post-btn:hover,
        .comment-btn:hover {
            filter: brightness(1.12) !important;
            box-shadow: 0 10px 28px rgba(168,85,247,.4) !important;
        }
        .avatar {
            background: linear-gradient(135deg, #7b2be0, #c05bff) !important;
            color: #fff !important;
            box-shadow: 0 0 0 3px rgba(168,85,247,.13);
        }
        .create-trigger,
        .create-trigger-btn {
            border-color: rgba(171,111,255,.24) !important;
        }
        .create-trigger-btn:hover,
        .create-trigger-btn:focus-visible {
            border-color: #a855f7 !important;
            background: rgba(137,56,223,.09) !important;
        }

        .warning-card {
            border-color: rgba(245,178,72,.35) !important;
            background: linear-gradient(135deg, rgba(91,51,15,.24), rgba(20,14,42,.95)) !important;
        }
        .warning-title { color: #ffc66d !important; }
        .warning-message { color: #f3e7d5 !important; }
        html[data-theme="light"] .warning-card {
            background: linear-gradient(135deg, #fff8e9, #fffdf8) !important;
        }
        html[data-theme="light"] .warning-message { color: #66543b !important; }

        .comments,
        .comment {
            border-color: rgba(171,111,255,.18) !important;
        }
        .comments-toggle,
        .hide-btn,
        .menu-btn,
        .create-close {
            color: var(--muted) !important;
        }
        .comments-toggle:hover,
        .hide-btn:hover,
        .menu-btn:hover,
        .create-close:hover {
            color: #c58aff !important;
        }
        .accepted-badge,
        .post-resolved {
            border-color: rgba(57,245,178,.3) !important;
            background: rgba(57,245,178,.1) !important;
            color: #72f2c4 !important;
        }
        .post-result-banner {
            border-color: rgba(168,85,247,.3) !important;
            background: rgba(137,56,223,.1) !important;
            color: #d9b8ff !important;
        }
        .post-result-banner.error {
            border-color: rgba(239,68,68,.35) !important;
            background: rgba(239,68,68,.1) !important;
            color: #fca5a5 !important;
        }
        html[data-theme="light"] .post-result-banner {
            color: #6730a5 !important;
            background: #f7f0ff !important;
        }
        html[data-theme="light"] .post-result-banner.error {
            color: #991b1b !important;
            background: #fef2f2 !important;
        }

        @media (max-width: 600px) {
            .search-box, .create-card, .post-card, .warning-card, .empty-card {
                border-radius: 15px !important;
            }
            .page-heading h1 { letter-spacing: -.03em; }
        }
        @media (prefers-reduced-motion: reduce) {
            .post-card, .search-btn, .post-btn, .comment-btn { transition: none !important; }
            .post-card:hover { transform: none !important; }
        }

        @media (prefers-reduced-motion:reduce){.hb-ambient .blob{animation:none}}
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <link rel="stylesheet" href="../assets/nav-theme.css">
    <script src="../assets/display-settings-head.js"></script>
    <script src="../assets/offline-guard.js"></script>
</head>

<body>

<div class="hb-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

    <!-- =====================================================
         TOP NAVIGATION
    ===================================================== -->

    <header class="topbar">

        <div class="top-left">

            <button
                type="button"
                class="back-btn"
                onclick="window.location.href='student_home.php';"
                title="Back"
            >
                ×
            </button>

            <div class="brand">
                NoteSphere
            </div>

        </div>

        <nav class="top-nav">

            <!-- HOME -->

            <a
                href="help_board.php"
                class="nav-item active"
                title="Home"
            >

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                >

                    <path
                        d="M3 10.5L12 3l9 7.5"
                    />

                    <path
                        d="M5 9.5V21h14V9.5"
                    />

                    <path
                        d="M9 21v-7h6v7"
                    />

                </svg>

                <span>
                    Home
                </span>

            </a>
<!-- MESSAGES -->
<a
    href="student_messages.php"
    class="nav-item message-nav ns-nav-link"
    title="Messages"
    aria-label="Open messages"
>
    <svg
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
    >
        <path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8
                 8.5 8.5 0 0 1-7.6 4.7
                 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7
                 a8.4 8.4 0 0 1-.9-3.8
                 8.5 8.5 0 0 1 4.7-7.6
                 8.4 8.4 0 0 1 3.8-.9h.5
                 a8.5 8.5 0 0 1 8 8v.5z"
        />
    </svg>
    <?php echo ns_notification_badge_html((int)($ns_badge_counts['messages'] ?? 0), 'messages'); ?>

    <span>Messages</span>
</a>
            <!-- HISTORY -->

            <a
                href="student_history.php"
                class="nav-item"
                title="History"
            >

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                >

                    <circle
                        cx="12"
                        cy="12"
                        r="9"
                    />

                    <path
                        d="M12 7v5l3 2"
                    />

                </svg>

                <span>
                    History
                </span>

            </a>

            <!-- NOTIFICATIONS -->

            <a
                href="student_notifications.php"
                class="nav-item ns-nav-link"
                title="Notifications"
            >

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                >

                    <path
                        d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"
                    />

                    <path
                        d="M10 21h4"
                    />

                </svg>
                <?php echo ns_notification_badge_html((int)($ns_badge_counts['help'] ?? 0), 'help'); ?>

                <span>
                    Notifications
                </span>

            </a>

        </nav>

        <div class="top-right">

            <a
                href="student_profile.php"
                class="profile-btn"
            >

                <div class="profile-circle">

                    <?php if ($my_profile_pic !== ''): ?>

                        <img src="<?php echo h($my_profile_pic); ?>" alt="">

                    <?php else: ?>

                        <?php

                        echo h(
                            strtoupper(
                                mb_substr(
                                    $student_name,
                                    0,
                                    1
                                )
                            )
                        );

                        ?>

                    <?php endif; ?>

                </div>

                <span class="profile-name">

                    <?php
                    echo h($student_name);
                    ?>

                </span>

            </a>

        </div>

    </header>

    <!-- =====================================================
         MAIN CONTENT
    ===================================================== -->

    <main class="page">

        <!-- PAGE TITLE -->

        <div class="page-heading">

            <h1>
                Help Board
            </h1>

            <p>
                Ask questions, share ideas, and help your fellow students.
            </p>

        </div>

        <!-- =================================================
             POST RESULT BANNER (server-rendered, always visible)
        ================================================= -->

        <?php if ($flash_message !== '' && !$showFlashSweetAlert): ?>

            <div
                class="post-result-banner <?php echo $flash_type === 'error' ? 'error' : ($flash_type === 'info' ? 'info' : 'success'); ?>"
                role="status"
            >
                <span class="prb-icon"><?php echo $flash_type === 'error' ? '⚠' : ($flash_type === 'info' ? '⏳' : '✓'); ?></span>
                <span><?php echo h($flash_message); ?></span>
            </div>

        <?php endif; ?>

        <!-- =================================================
             ADMIN WARNINGS
        ================================================= -->

        <?php if (!empty($warnings)): ?>

            <?php foreach ($warnings as $warning): ?>

                <div
                    class="warning-card"
                    id="warning-<?php echo (int) $warning['id']; ?>"
                >

                    <form
                        method="POST"
                        class="warning-dismiss-form"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?php echo h($csrf_token); ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="dismiss_warning"
                        >

                        <input
                            type="hidden"
                            name="warning_id"
                            value="<?php echo (int) $warning['id']; ?>"
                        >

                        <button
                            type="submit"
                            class="warning-close"
                            title="Close warning"
                        >
                            ×
                        </button>

                    </form>

                    <div class="warning-title">

                        ⚠️

                        <?php

                        echo h(
                            $warning['title']
                            ?: 'Admin Warning'
                        );

                        ?>

                    </div>

                    <div class="warning-message">

                        <?php

                        echo h(
                            $warning['message']
                        );

                        ?>

                    </div>

                    <div class="warning-date">

                        Sent on

                        <?php

                        echo date(
                            'M d, Y · h:i A',
                            strtotime(
                                $warning['created_at']
                            )
                        );

                        ?>

                    </div>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

        <!-- =================================================
             SEARCH
        ================================================= -->

        <div class="search-box">

            <form
                method="GET"
                class="search-form"
            >

                <input
                    type="text"
                    name="search"
                    class="search-input"
                    placeholder="Search questions or students..."
                    value="<?php echo h($search); ?>"
                >

                <button
                    type="submit"
                    class="search-btn"
                >
                    Search
                </button>

            </form>

        </div>

        <!-- =================================================
             CREATE POST
        ================================================= -->

        <?php
        $createAvatar = '<div class="avatar">'
            . ($my_profile_pic !== ''
                ? '<img src="' . h($my_profile_pic) . '" alt="" class="avatar-photo">'
                : h(strtoupper(mb_substr($student_name, 0, 1))))
            . '</div>';
        ?>

        <div class="create-trigger">

            <?php echo $createAvatar; ?>

            <button
                type="button"
                class="create-trigger-btn"
                id="openCreatePost"
                aria-expanded="false"
                aria-controls="createCard"
                <?php echo $posting_enabled === 1 ? '' : 'disabled'; ?>
            >
                <?php echo $posting_enabled === 1
                    ? 'Ask an academic question…'
                    : 'Student posting is currently disabled'; ?>
            </button>

        </div>

        <div class="create-card" id="createCard" <?php echo (isset($_GET['open']) || $flash_type === 'error') ? '' : 'hidden'; ?>>

            <div class="create-top">

                <?php echo $createAvatar; ?>

                <div style="min-width:0;flex:1;">

                    <div class="create-name">

                        <?php
                        echo h($student_name);
                        ?>

                    </div>

                    <div class="create-sub">

                        <?php if ($posting_enabled === 1): ?>

                            Your question is read by AI first. Clearly academic posts appear right away; unclear ones go to the administrator.

                        <?php else: ?>

                            Student posting is currently disabled by the administrator.

                        <?php endif; ?>

                    </div>

                </div>

                <button
                    type="button"
                    class="create-close"
                    id="closeCreatePost"
                    aria-label="Close question form"
                    title="Close"
                >&times;</button>

            </div>

            <div class="create-sub" style="margin:0 0 12px;padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--green-soft);color:var(--sub-text);">
                <strong>Help Board rules:</strong> Academic and school-related discussions only. No profanity, harassment, spam, selling, or unrelated promotions. Filipino, Taglish, or English are welcome.
            </div>

            <form
                method="POST"
                id="createPostForm"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo h($csrf_token); ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="create_question"
                >

                <input
                    type="text"
                    name="title"
                    class="create-input"
                    placeholder="Ask an academic or school-related question..."
                    maxlength="255"
                    <?php
                    echo $posting_enabled === 1
                        ? 'required'
                        : 'disabled';
                    ?>
                >

                <textarea
                    name="details"
                    class="create-input"
                    placeholder="Explain your school-related question or discussion..."
                    <?php
                    echo $posting_enabled === 1
                        ? 'required'
                        : 'disabled';
                    ?>
                ></textarea>

                <div class="create-bottom">

                    <label class="anonymous-label">

                        <input
                            type="checkbox"
                            name="is_anonymous"
                            value="1"
                            <?php
                            echo $posting_enabled === 1
                                ? ''
                                : 'disabled';
                            ?>
                        >

                        Post anonymously

                    </label>

                    <button
                        type="submit"
                        class="post-btn"
                        <?php
                        echo $posting_enabled === 1
                            ? ''
                            : 'disabled';
                        ?>
                    >

                        <?php if ($posting_enabled === 1): ?>

                            Post Question

                        <?php else: ?>

                            Posting Disabled

                        <?php endif; ?>

                    </button>

                </div>

            </form>

        </div>

        <!-- =================================================
             FEED TITLE
        ================================================= -->

        <div class="feed-title">

            <?php

            if ($search !== '') {

                echo 'Search Results';

            } else {

                echo 'Latest Questions';

            }

            ?>

        </div>

        <!-- =================================================
             QUESTIONS
        ================================================= -->

        <?php if (!empty($questions)): ?>

            <?php foreach ($questions as $question): ?>

                <?php

                $question_id =
                    (int) $question['id'];

                $display_name =
                    $question['is_anonymous']
                        ? 'Anonymous Student'
                        : (
                            $question['full_name']
                            ?: 'Student'
                        );

                $initial =
                    strtoupper(
                        mb_substr(
                            $display_name,
                            0,
                            1
                        )
                    );

                $author_photo = $question['is_anonymous']
                    ? ''
                    : ns_hb_avatar_url($question['profile_pic'] ?? '');

                ?>

                <article class="post-card" id="post-<?php echo (int) $question_id; ?>">

                    <!-- POST HEADER -->

                    <div class="post-header">

                        <div class="post-user">

                            <div class="avatar">

                                <?php if ($author_photo !== ''): ?>

                                    <img src="<?php echo h($author_photo); ?>" alt="" class="avatar-photo">

                                <?php else: ?>

                                    <?php echo h($initial); ?>

                                <?php endif; ?>

                            </div>

                            <div>

                                <div class="post-user-name">

                                    <?php

                                    echo h(
                                        $display_name
                                    );

                                    ?>

                                </div>

                                <div class="post-time">

                                    <?php

                                    echo date(
                                        'M d, Y · h:i A',
                                        strtotime(
                                            $question['created_at']
                                        )
                                    );

                                    ?>

                                </div>

                            </div>

                        </div>

                        <!-- POST MENU -->

                        <div class="post-menu">

                            <button
                                type="button"
                                class="menu-btn"
                                onclick="toggleMenu(<?php echo $question_id; ?>)"
                                aria-label="Post actions"
                                title="Post actions"
                            >
                                ⋯
                            </button>

                            <div
                                class="menu-form"
                                id="menu-<?php echo $question_id; ?>"
                            >

                                <form
                                    method="POST"
                                    onsubmit="return confirmHidePost();"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?php echo h($csrf_token); ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="hide_post"
                                    >

                                    <input
                                        type="hidden"
                                        name="question_id"
                                        value="<?php echo $question_id; ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="hide-btn"
                                    >
                                        Hide post
                                    </button>

                                </form>

                            </div>

                        </div>

                    </div>

                    <!-- POST CONTENT -->

                    <div class="post-content">

                        <div class="post-title">

                            <?php

                            echo h(
                                $question['title']
                            );

                            ?>

                        </div>

                        <?php if (!empty($question['helpful_comment_id'])): ?>
                            <div class="post-resolved">
                                <span aria-hidden="true">✓</span>
                                Natulungan na &middot; comments are closed
                            </div>
                        <?php endif; ?>

                        <div class="post-details">

                            <?php

                            echo h(
                                $question['details']
                            );

                            ?>

                        </div>

                    </div>

                    <!-- POST FOOTER -->

                    <div class="post-footer">

                        <button
                            type="button"
                            class="comments-toggle"
                            onclick="toggleComments(<?php echo $question_id; ?>)"
                            aria-expanded="false"
                            aria-controls="comments-<?php echo $question_id; ?>"
                        >
                            💬
                            <span>
                                <?php
                                echo count(
                                    $comments_by_question[
                                        $question_id
                                    ] ?? []
                                );
                                ?>
                            </span>
                        </button>

                    </div>

                    <!-- COMMENTS (collapsed until the comment icon is clicked) -->

                    <div class="comments" id="comments-<?php echo $question_id; ?>">

                        <?php

                        $post_comments =
                            $comments_by_question[
                                $question_id
                            ] ?? [];

                        ?>

                        <?php if (!empty($post_comments)): ?>

                            <?php foreach ($post_comments as $comment): ?>

                                <?php

                                $comment_name =
                                    $comment['full_name']
                                    ?: 'Student';

                                $comment_initial =
                                    strtoupper(
                                        mb_substr(
                                            $comment_name,
                                            0,
                                            1
                                        )
                                    );

                                $comment_photo =
                                    ns_hb_avatar_url(
                                        $comment['profile_pic'] ?? ''
                                    );

                                $is_accepted_answer =
                                    !empty($question['helpful_comment_id'])
                                    && (int) $comment['id'] === (int) $question['helpful_comment_id'];

                                ?>

                                <div class="comment" id="comment-<?php echo (int) $comment['id']; ?>">

                                    <div class="comment-avatar">

                                        <?php if ($comment_photo !== ''): ?>

                                            <img src="<?php echo h($comment_photo); ?>" alt="" class="avatar-photo">

                                        <?php else: ?>

                                            <?php echo h($comment_initial); ?>

                                        <?php endif; ?>

                                    </div>

                                    <div class="comment-body">

                                        <div class="comment-name">

                                            <?php

                                            echo h(
                                                $comment_name
                                            );

                                            ?>

                                            <?php if ($is_accepted_answer): ?>

                                                <span class="accepted-badge">✓ Accepted answer</span>

                                            <?php endif; ?>

                                        </div>

                                        <div class="comment-text">

                                            <?php

                                            echo h(
                                                $comment['comment']
                                            );

                                            ?>

                                        </div>

                                        <div class="comment-time">

                                            <?php

                                            echo date(
                                                'M d, Y · h:i A',
                                                strtotime(
                                                    $comment['created_at']
                                                )
                                            );

                                            ?>

                                        </div>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        <!-- COMMENT FORM (closed once AI confirms a helpful answer) -->

                        <?php if (empty($question['helpful_comment_id'])): ?>

                            <form
                                method="POST"
                                class="comment-form"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo h($csrf_token); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="add_comment"
                                >

                                <input
                                    type="hidden"
                                    name="question_id"
                                    value="<?php echo $question_id; ?>"
                                >

                                <input
                                    type="text"
                                    name="comment"
                                    class="comment-input"
                                    placeholder="Write a comment..."
                                    maxlength="2000"
                                    required
                                >

                                <button
                                    type="submit"
                                    class="comment-btn"
                                    title="Send comment"
                                    aria-label="Send comment"
                                >
                                    ➤
                                </button>

                            </form>

                        <?php else: ?>

                            <div class="comments-closed">
                                This question was already helped. Comments are now closed.
                            </div>

                        <?php endif; ?>

                    </div>

                </article>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="empty-card">

                <div class="empty-icon">
                    💬
                </div>

                <h3>
                    No questions found
                </h3>

                <p>
                    No approved questions are available yet. New student posts appear after admin approval.
                </p>

            </div>

        <?php endif; ?>

    </main>

    <script>

        // =====================================================
        // SYSTEM THEME SYNC
        // =====================================================

        function applySystemTheme(theme) {

            const normalizedTheme =
                theme === 'light'
                    ? 'light'
                    : 'dark';

            document.documentElement.setAttribute(
                'data-theme',
                normalizedTheme
            );
        }

        window.addEventListener(
            'storage',
            function (event) {

                if (
                    event.key === 'notesphere_theme' ||
                    event.key === 'theme'
                ) {

                    if (event.newValue) {

                        applySystemTheme(
                            event.newValue
                        );
                    }
                }
            }
        );

        window.addEventListener(
            'notesphere-theme-change',
            function (event) {

                if (
                    event.detail &&
                    event.detail.theme
                ) {

                    applySystemTheme(
                        event.detail.theme
                    );
                }
            }
        );

        // =====================================================
        // BACK BUTTON
        // =====================================================

// The header back button uses a direct link (onclick) instead of history.back().
            
        

        // =====================================================
        // POST MENU
        // =====================================================

        function toggleMenu(id) {

            const menu =
                document.getElementById(
                    'menu-' + id
                );

            document
                .querySelectorAll('.menu-form')
                .forEach(function(item) {

                    if (item !== menu) {

                        item.classList.remove(
                            'show'
                        );
                    }
                });

            if (menu) {

                menu.classList.toggle('show');
            }
        }

        // =====================================================
        // CLOSE MENU WHEN CLICKING OUTSIDE
        // =====================================================

        document.addEventListener(
            'click',
            function(event) {

                if (
                    !event.target.closest(
                        '.post-menu'
                    )
                ) {

                    document
                        .querySelectorAll(
                            '.menu-form'
                        )
                        .forEach(
                            function(menu) {

                                menu.classList.remove(
                                    'show'
                                );
                            }
                        );
                }
            }
        );

        // =====================================================
        // COMMENTS PANEL: TOGGLE AND SWIPE-DOWN TO CLOSE
        // =====================================================

        function toggleComments(questionId) {
            const panel = document.getElementById('comments-' + questionId);
            const button = document.querySelector(
                '.comments-toggle[aria-controls="comments-' + questionId + '"]'
            );

            if (!panel) return;

            const isOpen = panel.classList.toggle('open');
            if (button) {
                button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }

            // Reading the comments on your own post clears that post's
            // unread comment count in the notification icon.
            if (isOpen && window.NSMarkCommentRead) {
                const ownPostIds = <?php echo json_encode($own_question_ids); ?>;
                if (ownPostIds.includes(Number(questionId))) {
                    window.NSMarkCommentRead(Number(questionId), 0);
                }
            }
        }

        function closeComments(questionId) {
            const panel = document.getElementById('comments-' + questionId);
            const button = document.querySelector(
                '.comments-toggle[aria-controls="comments-' + questionId + '"]'
            );

            if (panel) panel.classList.remove('open');
            if (button) button.setAttribute('aria-expanded', 'false');
        }

        document.querySelectorAll('.comments').forEach(function(panel) {
            let touchStartY = 0;

            panel.addEventListener('touchstart', function(event) {
                if (event.touches && event.touches.length > 0) {
                    touchStartY = event.touches[0].clientY;
                }
            }, { passive: true });

            panel.addEventListener('touchend', function(event) {
                if (!event.changedTouches || event.changedTouches.length === 0) return;

                const touchEndY = event.changedTouches[0].clientY;
                if (touchEndY - touchStartY > 80 && panel.classList.contains('open')) {
                    const questionId = panel.id.replace('comments-', '');
                    closeComments(questionId);
                }
            }, { passive: true });
        });

        // =====================================================
        // HIDE POST CONFIRMATION
        // =====================================================

        function confirmHidePost() {

            return confirm(
                'Hide this post from your Help Board?'
            );
        }

        // =====================================================
        // PREVENT SUBMISSION IF POSTING IS DISABLED
        // =====================================================

        const createPostForm =
            document.getElementById(
                'createPostForm'
            );

        const postingEnabled =
            <?php
            echo $posting_enabled === 1
                ? 'true'
                : 'false';
            ?>;

        if (
            createPostForm &&
            !postingEnabled
        ) {

            createPostForm.addEventListener(
                'submit',
                function(event) {

                    event.preventDefault();

                    const currentTheme =
                        document.documentElement
                            .getAttribute(
                                'data-theme'
                            ) || 'light';

                    const isLightTheme =
                        currentTheme === 'light';

                    Swal.fire({

                        icon: 'warning',

                        title: 'Posting Disabled',

                        text:
                            'Student posting is currently disabled by the administrator.',

                        background:
                            isLightTheme
                                ? '#ffffff'
                                : '#111111',

                        color:
                            isLightTheme
                                ? '#17211b'
                                : '#ffffff',

                        confirmButtonColor:
                            isLightTheme
                                ? '#24a812'
                                : '#a855f7',

                        confirmButtonText:
                            'OK'
                    });
                }
            );
        }

        // =====================================================
        // SHOW HELP BOARD BAN MESSAGE
        // =====================================================

        <?php if (
            !empty(
                $_SESSION[
                    'help_board_banned_message'
                ]
            )
        ): ?>

            const bannedMessage =
                <?php
                echo json_encode(
                    $_SESSION[
                        'help_board_banned_message'
                    ]
                );
                ?>;

            <?php
            unset(
                $_SESSION[
                    'help_board_banned_message'
                ]
            );
            ?>

            const bannedTheme =
                document.documentElement
                    .getAttribute(
                        'data-theme'
                    ) || 'light';

            const bannedIsLight =
                bannedTheme === 'light';

            Swal.fire({

                icon: 'warning',

                title: 'Help Board Access Disabled',

                text: bannedMessage,

                background:
                    bannedIsLight
                        ? '#ffffff'
                        : '#111111',

                color:
                    bannedIsLight
                        ? '#17211b'
                        : '#ffffff',

                confirmButtonColor:
                    bannedIsLight
                        ? '#24a812'
                        : '#a855f7',

                confirmButtonText:
                    'OK'
            });

        <?php endif; ?>



        // =====================================================
        // OPEN A NOTIFIED COMMENT AND CLEAR ITS UNREAD BADGE
        // =====================================================
        (function () {
            const hash = window.location.hash || '';
            const match = hash.match(/^#(comment|post)-(\d+)$/);
            if (!match) return;

            const target = document.getElementById(hash.slice(1));
            if (target) {
                const panel = target.closest('.comments');
                if (panel && !panel.classList.contains('open')) {
                    toggleComments(panel.id.replace('comments-', ''));
                }
                target.scrollIntoView({behavior: 'smooth', block: 'center'});
            }

            if (window.NSMarkCommentRead) {
                window.NSMarkCommentRead(
                    match[1] === 'post' ? Number(match[2]) : 0,
                    match[1] === 'comment' ? Number(match[2]) : 0
                );
            }
        })();
    </script>
    <script>
    // Show the non-blocking top loading bar whenever the post/comment forms
    // are submitted so the user always gets feedback while the server works.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.dataset.nsLoadingSkip === '1') return;
        if (form.id === 'createPostForm' || form.id === 'addCommentForm' || form.querySelector('[name="question_id"]')) {
            if (window.NSLoadingBar) window.NSLoadingBar.show('Posting to Help Board…');
        }
    }, true);
    </script>

    <?php if ($showFlashSweetAlert): ?>
    <script>
    (function () {
        'use strict';
        var isError = <?= json_encode($flash_type === 'error') ?>;
        var message = <?= json_encode(
            $flash_message,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        ) ?>;
        var currentTheme = document.documentElement.getAttribute('data-theme') || 'light';
        var isLightTheme = currentTheme === 'light';

        if (window.NSLoadingBar) window.NSLoadingBar.hide();
        var legacyBottomLoading = document.getElementById('ns-upload-busy');
        if (legacyBottomLoading && legacyBottomLoading.parentNode) {
            legacyBottomLoading.parentNode.removeChild(legacyBottomLoading);
        }

        var returnToHelpBoard = function () {
            var cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.delete('posted');
            window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
        };

        if (window.Swal) {
            Swal.fire({
                icon: isError ? 'error' : 'success',
                title: isError ? 'Unable to Complete Action' : 'Success',
                text: message,
                confirmButtonText: 'OK',
                confirmButtonColor: isLightTheme ? (isError ? '#dc2626' : '#24a812') : (isError ? '#ff6464' : '#a855f7'),
                color: isLightTheme ? '#17211b' : '#ffffff',
                background: isLightTheme ? '#ffffff' : '#111111',
                allowOutsideClick: false
            }).then(returnToHelpBoard);
        } else {
            window.alert(message);
            returnToHelpBoard();
        }
    })();
    </script>
    <?php endif; ?>
    <script src="../assets/dashboard-theme-body.js" defer></script>
    <script>
        // The question form stays collapsed until the student presses the
        // post button, so the feed stays organized.
        (function () {
            var card = document.getElementById('createCard');
            var openBtn = document.getElementById('openCreatePost');
            var closeBtn = document.getElementById('closeCreatePost');

            if (!card || !openBtn) return;

            function setOpen(isOpen, focusField) {
                card.hidden = !isOpen;
                openBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

                if (isOpen && focusField) {
                    var title = card.querySelector('[name="title"]');
                    if (title) title.focus();
                }
            }

            setOpen(!card.hidden, false);

            openBtn.addEventListener('click', function () {
                setOpen(true, true);
            });

            if (closeBtn) {
                closeBtn.addEventListener('click', function () {
                    setOpen(false, false);
                    openBtn.focus();
                });
            }
        })();

        // Score unreviewed comments in the background so posting stays instant.
        window.addEventListener('load', function () {
            fetch('../api/score_pending.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store'
            }).catch(function () {});
        });
    </script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>

</html>

