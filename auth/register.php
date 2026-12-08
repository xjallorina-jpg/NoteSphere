
<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/signup_settings.php';

require_once __DIR__ . '/../includes/gemini_id_validator.php';

/** @var PDO $conn */
if (!ns_signup_enabled($conn)) {
    http_response_code(403);

    $closedMessage =
        'Registration is currently closed by the administrator. '
        . 'The sign-up page will stay locked until the admin opens it again.';
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Sign-up Closed | NoteSphere</title>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
        <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
        <style>
            :root{--bg:#070b0a;--card:#101716;--line:#22302c;--text:#f4fbf7;--muted:#9bb3a9;--accent:#c1d300}
            *{box-sizing:border-box}
            body{min-height:100vh;margin:0;display:flex;align-items:center;justify-content:center;padding:24px;background:radial-gradient(circle at top,#12201b,var(--bg) 60%);color:var(--text);font-family:'Plus Jakarta Sans',sans-serif}
            .card{width:100%;max-width:460px;padding:32px;border:1px solid var(--line);border-radius:24px;background:var(--card);text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.45)}
            h1{font-size:1.5rem;color:var(--accent);margin-bottom:12px}
            p{color:var(--muted);font-size:.9rem;line-height:1.6;margin-bottom:20px}
            a{color:var(--accent);font-weight:800;text-decoration:none}
        </style>
        <link rel="stylesheet" href="../assets/back-button.css">
        <script src="../assets/display-settings-head.js"></script>
    </head>
    <body>
        <a class="btn-back-fixed" href="login.php" aria-label="Close" title="Close">
            <span class="back-circle"></span>
        </a>
        <div class="card">
            <h1>Sign-up closed</h1>
            <p><?= htmlspecialchars($closedMessage, ENT_QUOTES, 'UTF-8') ?></p>
            <a href="login.php">Back to login &rarr;</a>
        </div>
        <script>
        Swal.fire({
            icon: 'info',
            title: 'Sign-up is temporarily closed',
            text: <?= json_encode(
                $closedMessage,
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
            ) ?>,
            confirmButtonText: 'OK'
        });
        </script>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/Exception.php';
require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/PHPMailer.php';
require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/SMTP.php';

/** @var PDO $conn */

$error = '';

$firstName = '';
$lastName = '';
$fullName = '';
$email = '';
$course = '';
$studentStatus = '';
$yearLevel = '';
$section = '';
$regularOther = '';
$irregularOther = '';
$subjects = '';

/* =========================================================
   HELPERS
========================================================= */

function registerLog(string $message): void
{
    error_log('[NoteSphere Registration] ' . $message);
}

function postValue(string $key): string
{
    return trim((string) ($_POST[$key] ?? ''));
}

function safeOutput(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function textLength(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

/** Store upload paths relative to the project root (works on Windows too). */
function registerRelativePath(string $path): string
{
    $normalized = str_replace('\\', '/', $path);
    $root = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/';

    if (strpos($normalized, $root) === 0) {
        return substr($normalized, strlen($root));
    }

    return ltrim($normalized, '/');
}

/** Remove rejected or incomplete ID uploads; retain images only for accepted registration. */
function registerRemoveUploadedIds(array $uploadedIds): void
{
    foreach ($uploadedIds as $path) {
        if (is_string($path) && is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Checks subject-code format only.
 * It does not confirm whether a subject is officially offered.
 */
function isValidSubjectCode(string $code): bool
{
    if ($code === '' || textLength($code) > 30) {
        return false;
    }

    return (bool) preg_match(
        '/^[A-Z][A-Z0-9]*(?:[ -][A-Z0-9]+)*$/',
        $code
    );
}

/* =========================================================
   REGISTRATION PROCESS
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $firstName = postValue('first_name');
    $lastName = postValue('last_name');
    $fullName = trim($firstName . ' ' . $lastName);
    $email = strtolower(postValue('email'));
    $course = postValue('course');
    $studentStatus = postValue('student_status');
    $yearLevel = postValue('year_level');

    $regularOther = strtoupper(postValue('regular_other_section'));
    $irregularOther = strtoupper(postValue('irregular_other'));

    $section = strtoupper(
        postValue(
            $studentStatus === 'Irregular'
                ? 'irregular_section'
                : 'regular_section'
        )
    );

    if ($studentStatus === 'Regular' && $section === 'OTHERS') {
        $section = $regularOther;
    }

    $subjects = strtoupper(postValue('enrolled_subjects'));

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    try {

        /* 1. REQUIRED FIELDS */

        if (
            $fullName === '' ||
            $email === '' ||
            $course === '' ||
            $studentStatus === '' ||
            $yearLevel === '' ||
            $section === '' ||
            $subjects === '' ||
            $password === '' ||
            $confirmPassword === ''
        ) {
            throw new RuntimeException(
                'Please complete all required fields.'
            );
        }

        /* 2. FIRST / LAST NAME */

        if ($firstName === '' || $lastName === '') {
            throw new RuntimeException(
                'Please enter both your first name and last name.'
            );
        }

        if (textLength($fullName) > 150) {
            throw new RuntimeException(
                'Full name must not exceed 150 characters.'
            );
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $fullName)) {
            throw new RuntimeException(
                'Please enter a valid full name.'
            );
        }

        /* 3. EMAIL */

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($email) > 255
        ) {
            throw new RuntimeException(
                'Please enter a valid email address.'
            );
        }

        /* 4. COURSE */

        $allowedCourses = [
            'BSIT',
            'BSCpE',
            'BSBA',
            'BSE',
            'BECE',
            'BEE',
            'BTLE',
            'BSEnt'
        ];

        if (!in_array($course, $allowedCourses, true)) {
            throw new RuntimeException(
                'Please select a valid course.'
            );
        }

        /* 5. STUDENT STATUS */

        if (!in_array(
            $studentStatus,
            ['Regular', 'Irregular'],
            true
        )) {
            throw new RuntimeException(
                'Please select a valid student status.'
            );
        }

        /* 6. YEAR LEVEL */

        $allowedYears = [
            '1st Year',
            '2nd Year',
            '3rd Year',
            '4th Year'
        ];

        if (!in_array($yearLevel, $allowedYears, true)) {
            throw new RuntimeException(
                'Please select a valid year level.'
            );
        }

        /* 7. SECTION */

        if ($section === '' || textLength($section) > 50) {
            throw new RuntimeException(
                'Please enter a valid section.'
            );
        }

        if (
            $studentStatus === 'Regular' &&
            !in_array($section, ['A', 'B', 'C', 'D'], true) &&
            ($section === '' || textLength($section) > 50)
        ) {
            throw new RuntimeException(
                'Please select or enter a valid section.'
            );
        }

        /* 8. PASSWORD */

        if (strlen($password) < 8) {
            throw new RuntimeException(
                'Password must be at least 8 characters long.'
            );
        }

        if ($password !== $confirmPassword) {
            throw new RuntimeException(
                'Passwords do not match.'
            );
        }

        /* 9. SUBJECT-CODE VALIDATION */

        $rawSubjectCodes = explode(',', $subjects);
        $subjectList = [];

        foreach ($rawSubjectCodes as $rawCode) {

            $code = strtoupper(trim($rawCode));

            if ($code === '') {
                continue;
            }

            // Remove duplicate subject codes.
            if (in_array($code, $subjectList, true)) {
                continue;
            }

            if (!isValidSubjectCode($code)) {
                throw new RuntimeException(
                    'The subject code "' . $code .
                    '" has an invalid format. Use letters/numbers ' .
                    'and separate multiple codes with commas. ' .
                    'Example: IT101, MATH101, GE 1.'
                );
            }

            $subjectList[] = $code;
        }

        if (count($subjectList) === 0) {
            throw new RuntimeException(
                'Please enter at least one valid subject code.'
            );
        }

        $subjects = implode(', ', $subjectList);

        if (strlen($subjects) > 65535) {
            throw new RuntimeException(
                'The subject list is too long.'
            );
        }

        /* 9B. STUDENT ID VERIFICATION (AI + MATCHING DETAILS) */

        $idUploadDir = dirname(__DIR__) . '/uploads/ids';

        if (!is_dir($idUploadDir)) {
            @mkdir($idUploadDir, 0755, true);
        }

        $uploadedIds = [];
        $uploadedMimes = [];

        foreach (['front' => 'id_front', 'back' => 'id_back'] as $side => $field) {
            $sideLabel = $side === 'front' ? 'Front' : 'Back';

            if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    $sideLabel . ' ID image was not uploaded. ' .
                    'Please upload both the front and back photos of your CDM ID.'
                );
            }

            $uploadError = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);

            if ($uploadError !== UPLOAD_ERR_OK) {
                registerRemoveUploadedIds($uploadedIds);

                switch ($uploadError) {
                    case UPLOAD_ERR_INI_SIZE:
                    case UPLOAD_ERR_FORM_SIZE:
                        $uploadReason =
                            $sideLabel . ' ID image exceeds the upload size limit. ' .
                            'Choose a smaller, clear image.';
                        break;

                    case UPLOAD_ERR_PARTIAL:
                        $uploadReason =
                            $sideLabel . ' ID image upload was incomplete. Please try again.';
                        break;

                    case UPLOAD_ERR_NO_FILE:
                        $uploadReason =
                            $sideLabel . ' ID image was not selected. ' .
                            'Please upload both sides of your CDM ID.';
                        break;

                    case UPLOAD_ERR_NO_TMP_DIR:
                    case UPLOAD_ERR_CANT_WRITE:
                    case UPLOAD_ERR_EXTENSION:
                        $uploadReason =
                            $sideLabel . ' ID image could not be saved by the server. ' .
                            'Please try again later.';
                        break;

                    default:
                        $uploadReason =
                            $sideLabel . ' ID image upload failed. Please try again.';
                }

                throw new RuntimeException($uploadReason);
            }

            $tmp = (string) $_FILES[$field]['tmp_name'];
            $size = (int) ($_FILES[$field]['size'] ?? 0);

            if ($size < 1000 || $size > 8 * 1024 * 1024) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    'Each ID image must be between 1 KB and 8 MB.'
                );
            }

            $mime = 'image/jpeg';

            if (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);

                if ($finfo !== false) {
                    $mime = (string) finfo_file($finfo, $tmp);
                    finfo_close($finfo);
                }
            }

            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp'
            ];

            if (!isset($allowedMimes[$mime])) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    'ID images must be JPG, PNG, or WEBP files.'
                );
            }

            $fileName = 'id_' . $side . '_'
                . bin2hex(random_bytes(10)) . '.'
                . $allowedMimes[$mime];

            $destination = $idUploadDir . DIRECTORY_SEPARATOR . $fileName;

            if (!move_uploaded_file($tmp, $destination)) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    'Could not save your ID image. Please try again.'
                );
            }

            $uploadedIds[$side] = $destination;
            $uploadedMimes[$side] = $mime;

        }

        // The ID must pass AI verification before registration can continue.
        $networkProfile = strtolower(postValue('network_profile'));

        if (!in_array($networkProfile, ['slow', 'normal', 'fast', 'offline'], true)) {
            $networkProfile = 'normal';
        }

        $submittedDetails = [
            'full_name' => $fullName,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'course' => $course,
            'student_status' => $studentStatus,
            'year_level' => $yearLevel,
            'section' => $section
        ];

        $idValidation = ns_gemini_id_validate(
            $uploadedIds['front'],
            $uploadedIds['back'],
            $uploadedMimes['front'],
            $uploadedMimes['back'],
            $submittedDetails,
            $networkProfile
        );

        if (($idValidation['status'] ?? '') !== 'valid') {
            $idStatus = (string) ($idValidation['status'] ?? 'unavailable');
            $idReasons = [];

            if (isset($idValidation['reasons']) && is_array($idValidation['reasons'])) {
                foreach ($idValidation['reasons'] as $idReason) {
                    if (!is_scalar($idReason)) {
                        continue;
                    }

                    $idReason = trim((string) $idReason);

                    if ($idReason !== '') {
                        $idReasons[] = $idReason;
                    }
                }
            }

            if ($idReasons === []) {
                $idReason = isset($idValidation['reason']) && is_scalar($idValidation['reason'])
                    ? trim((string) $idValidation['reason'])
                    : '';

                if ($idReason !== '') {
                    $idReasons[] = $idReason;
                }
            }

            if ($idReasons === []) {
                $idReasons[] = $idStatus === 'invalid'
                    ? 'The ID did not match the official CDM ID requirements.'
                    : 'AI validation could not complete. Please check your connection and try again.';
            }

            $idReasons = array_values(array_unique($idReasons));

            if ($idStatus === 'invalid') {
                $idMessage =
                    'Your CDM ID was not accepted. Please correct the following and try again:';
            } else {
                $idMessage =
                    'We could not verify your CDM ID. Please return to sign up and try again. Reason:';
            }

            $idMessage .= "\n- " . implode("\n- ", $idReasons);

            registerLog(
                'ID verification ' . $idStatus . ': '
                . implode(' | ', $idReasons)
            );

            registerRemoveUploadedIds($uploadedIds);

            // No OTP, temporary registration, or next procedure is started.
            // The same sign-up page returns with SweetAlert reasons.
            throw new RuntimeException($idMessage);
        }

        // AI-approved ID: continue with normal registration and OTP verification.

        $limitQuery = $conn->query(
            'SELECT max_users
             FROM system_limits
             ORDER BY id DESC
             LIMIT 1'
        );

        $limitRow = $limitQuery->fetch(PDO::FETCH_ASSOC);

        if (
            !$limitRow ||
            !isset($limitRow['max_users'])
        ) {
            throw new RuntimeException(
                'The registration limit is not configured. ' .
                'Please contact the administrator.'
            );
        }

        $maxUsers = (int) $limitRow['max_users'];

        if ($maxUsers < 1) {
            throw new RuntimeException(
                'Student registration is currently unavailable. ' .
                'Please contact the administrator.'
            );
        }

        $countQuery = $conn->query(
            'SELECT COUNT(*) FROM users'
        );

        $currentUsers = (int) $countQuery->fetchColumn();

        if ($currentUsers >= $maxUsers) {
            throw new RuntimeException(
                'The system has reached its maximum registered-user ' .
                'limit. Please contact the administrator.'
            );
        }

        /* 11. CHECK EXISTING EMAIL */

        $checkEmail = $conn->prepare(
            'SELECT user_id
             FROM users
             WHERE email = :email
             LIMIT 1'
        );

        $checkEmail->execute([
            ':email' => $email
        ]);

        if ($checkEmail->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException(
                'This email address is already registered. ' .
                'Please use another email or log in.'
            );
        }

        /* 12. LOAD EMAIL CONFIGURATION */

        $mailConfigPath = __DIR__ . '/../includes/mail_config.php';

        if (!is_file($mailConfigPath)) {
            throw new RuntimeException(
                'Mail configuration is missing. ' .
                'Please check includes/mail_config.php.'
            );
        }

        $mailConfig = require $mailConfigPath;

        if (!is_array($mailConfig)) {
            throw new RuntimeException(
                'The mail configuration is invalid.'
            );
        }

        $mailUsername = trim(
            (string) ($mailConfig['username'] ?? '')
        );

        $appPassword = preg_replace(
            '/\s+/',
            '',
            trim((string) ($mailConfig['app_password'] ?? ''))
        );

        if (
            $mailUsername === '' ||
            $appPassword === '' ||
            $appPassword === 'ILAGAY_DITO_ANG_BAGO_MONG_GMAIL_APP_PASSWORD'
        ) {
            throw new RuntimeException(
                'Gmail credentials are missing. ' .
                'Please configure includes/mail_config.php.'
            );
        }

        if (!filter_var($mailUsername, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(
                'The Gmail username in mail_config.php is invalid.'
            );
        }

        /* 13. GENERATE OTP */

        $otp = (string) random_int(100000, 999999);

        $mail = new PHPMailer(true);

        try {

            $mail->isSMTP();
            $mail->Host = 'smtp.gmail.com';
            $mail->SMTPAuth = true;
            $mail->Username = $mailUsername;
            $mail->Password = $appPassword;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = 587;
            $mail->SMTPKeepAlive = false;
            $mail->Timeout = 20;
            $mail->CharSet = 'UTF-8';

            $mail->setFrom($mailUsername, 'NoteSphere');
            $mail->addAddress($email, $fullName);

            $mail->isHTML(true);
            $mail->Subject = 'NoteSphere - Email Verification Code';

            $safeName = safeOutput($fullName);
            $safeOtp = safeOutput($otp);

            $mail->Body = '
                <div style="
                    font-family:Arial,sans-serif;
                    max-width:600px;
                    margin:auto;
                    padding:24px;
                    color:#222;
                ">
                    <h2 style="color:#10b981;">
                        Welcome to NoteSphere!
                    </h2>

                    <p>Hello ' . $safeName . ',</p>

                    <p>
                        Use the verification code below to complete
                        your student registration.
                    </p>

                    <div style="
                        padding:18px;
                        text-align:center;
                        background:#f3f4f6;
                        border-radius:10px;
                    ">
                        <span style="
                            font-size:32px;
                            font-weight:bold;
                            letter-spacing:8px;
                            color:#111827;
                        ">' . $safeOtp . '</span>
                    </div>

                    <p>
                        Do not share this verification code with anyone.
                    </p>

                    <p>
                        If you did not request this code, you can
                        ignore this email.
                    </p>

                    <p>
                        Thank you,<br>
                        <strong>NoteSphere Team</strong>
                    </p>
                </div>
            ';

            $mail->AltBody =
                "Hello {$fullName},\n\n" .
                "Your NoteSphere verification code is: {$otp}\n\n" .
                "Enter this code on the verification page to " .
                "complete registration.";

            $mail->send();

        } catch (MailException $mailError) {

            registerLog(
                'PHPMailer error: ' . $mailError->getMessage() .
                ' | SMTP: ' . (string) $mail->ErrorInfo
            );

            throw new RuntimeException(
                'We could not send the verification email. ' .
                'Please check the Gmail configuration and try again.'
            );
        }

        /* 14. SAVE TEMPORARY REGISTRATION */

        $_SESSION['temp_user'] = [
            'full_name' => $fullName,
            'email' => $email,
            'course' => $course,
            'student_status' => $studentStatus,
            'year_level' => $yearLevel,
            'section' => $section,
            'enrolled_subjects' => $subjects,
            'id_front_path' => registerRelativePath($uploadedIds['front']),
            'id_back_path' => registerRelativePath($uploadedIds['back']),
            'password' => password_hash(
                $password,
                PASSWORD_DEFAULT
            ),
            'otp_code' => $otp,
            'otp_created_at' => time()
        ];

        $_SESSION['verify_email'] = $email;
        $_SESSION['verify_user'] = true;

        session_write_close();

        header('Location: verify_otp.php');
        exit;

    } catch (PDOException $e) {

        registerLog(
            'Database error: ' . $e->getMessage() .
            ' | SQLSTATE: ' . $e->getCode()
        );

        if ($e->getCode() === '23000') {
            $error =
                'This email address may already be registered. ' .
                'Please check your details.';
        } else {
            $error =
                'A database error occurred. Please check the ' .
                'database configuration and try again.';
        }

    } catch (RuntimeException $e) {

        $error = $e->getMessage();

        registerLog(
            'Registration rejected: ' . $e->getMessage()
        );

    } catch (Throwable $e) {

        registerLog(
            'Unexpected error: ' . get_class($e) .
            ' - ' . $e->getMessage() .
            ' | File: ' . $e->getFile() .
            ' | Line: ' . $e->getLine()
        );

        $error =
            'A system error occurred during registration. ' .
            'Please try again later.';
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
        content="width=device-width, initial-scale=1.0, viewport-fit=cover"
    >

    <meta name="theme-color" content="#070b0a">
    <meta name="application-name" content="NoteSphere">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="NoteSphere">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <link rel="apple-touch-icon" sizes="180x180" href="../assets/icon-512-maskable.png?v=8">

    <title>Student Registration | NoteSphere</title>

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>

        :root {
            --green: #39FF14;
            --green-dark: #10b981;
            --background: #070b0a;
            --card: rgba(12, 18, 15, 0.96);
            --text: #f4f7f5;
            --muted: #a0aaa4;
            --border: rgba(255, 255, 255, .12);
            --input: #111815;
            --danger: #fb7185;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100dvh;
            padding: calc(35px + env(safe-area-inset-top, 0px))
                     calc(16px + env(safe-area-inset-right, 0px))
                     calc(35px + env(safe-area-inset-bottom, 0px))
                     calc(16px + env(safe-area-inset-left, 0px));

            display: flex;
            align-items: center;
            justify-content: center;

            font-family: 'Plus Jakarta Sans', sans-serif;
            color: var(--text);

            background:
                linear-gradient(
                    rgba(3, 7, 5, .78),
                    rgba(3, 7, 5, .91)
                ),
                url('../assets/login.jpg') center / cover fixed no-repeat,
                var(--background);
        }

        /* =====================================================
           REGISTER CARD
        ===================================================== */

        .register-card {
            position: relative;
            width: 100%;
            max-width: 680px;
            padding: 35px;

            border: 1px solid rgba(57, 255, 20, .22);
            border-radius: 22px;

            background: var(--card);

            box-shadow: 0 20px 65px rgba(0, 0, 0, .48);

            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        /* =====================================================
           BACK BUTTON
        ===================================================== */

        .back-btn {
            position: absolute;
            top: 20px;
            left: 20px;

            width: 40px;
            height: 40px;

            display: inline-flex;
            align-items: center;
            justify-content: center;

            border: 1px solid rgba(57, 255, 20, .35);
            border-radius: 50%;

            background: rgba(57, 255, 20, .08);
            color: var(--green);

            font-size: 22px;
            text-decoration: none;
            cursor: pointer;

            transition: background .3s, color .3s, transform .3s;
        }

        .back-btn:hover {
            background: var(--green);
            color: #061006;
            transform: translateX(-3px);
        }

        .back-btn:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible {
            outline: 2px solid var(--green);
            outline-offset: 3px;
        }

        /* =====================================================
           HEADER
        ===================================================== */

        .brand {
            margin: 0 0 8px;

            color: var(--green);

            font-size: 30px;
            font-weight: 800;
            letter-spacing: -.8px;

            text-align: center;
        }

        .subtitle {
            margin: 0 0 28px;

            color: var(--muted);

            font-size: 13px;
            line-height: 1.7;

            text-align: center;
        }

        /* =====================================================
           SECTION TITLES
        ===================================================== */

        .section-title {
            margin: 25px 0 15px;
            padding-bottom: 10px;

            border-bottom: 1px solid var(--border);

            color: var(--green);

            font-size: 13px;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        /* =====================================================
           FORM GRID
        ===================================================== */

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px;
        }

        .field {
            min-width: 0;

            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        label {
            color: #e3e9e5;

            font-size: 12px;
            font-weight: 700;
        }

        /* =====================================================
           INPUTS
        ===================================================== */

        input,
        select {
            width: 100%;
            min-height: 46px;
            padding: 12px 13px;

            border: 1px solid var(--border);
            border-radius: 10px;

            outline: none;

            background: var(--input);
            color: var(--text);

            font-family: inherit;
            font-size: 16px;

            transition: border-color .3s, box-shadow .3s;
            -webkit-appearance: none;
            appearance: none;
        }

        input:focus,
        select:focus {
            border-color: var(--green);

            box-shadow: 0 0 0 4px rgba(57, 255, 20, .08);
        }

        input::placeholder {
            color: #6f7a73;
        }

        /* =====================================================
           PASSWORD
        ===================================================== */

        .password-wrap {
            position: relative;
        }

        .password-wrap input {
            padding-right: 72px;
        }

        .toggle-password {
            position: absolute;
            top: 50%;
            right: 12px;

            transform: translateY(-50%);

            border: none;
            background: transparent;

            color: var(--green);

            cursor: pointer;

            font-family: inherit;
            font-size: 11px;
            font-weight: 800;
        }

        .toggle-password:hover {
            color: #32e010;
        }

        /* =====================================================
           HELPER TEXT
        ===================================================== */

        .hint {
            margin: 0;

            color: var(--muted);

            font-size: 11px;
            line-height: 1.6;
        }

        .subject-status {
            display: block;
            min-height: 16px;

            font-size: 11px;
            line-height: 1.5;
        }

        .subject-status.valid {
            color: #6ee7b7;
        }

        .subject-status.invalid {
            color: var(--danger);
        }

        /* =====================================================
           CREATE ACCOUNT BUTTON
           MATCHED TO LOGIN BUTTON
        ===================================================== */

        .submit-btn {
            width: 100%;
            padding: 14px;
            margin-top: 25px;

            border: none;
            border-radius: 12px;

            background: #39FF14;
            color: #000;

            font-family: 'Plus Jakarta Sans', sans-serif;
            font-weight: 800;
            font-size: 0.95rem;

            cursor: pointer;

            transition: 0.3s;
        }

        .submit-btn:hover {
            background: #32e010;

            transform: translateY(-2px);

            box-shadow: 0 5px 20px rgba(57, 255, 20, 0.3);
        }

        .submit-btn:disabled {
            opacity: 0.65;
            cursor: wait;
            transform: none;
            box-shadow: none;
        }

        /* =====================================================
           LOGIN LINK
        ===================================================== */

        .login-link {
            margin: 20px 0 0;

            color: var(--muted);

            font-size: 12px;
            text-align: center;
        }

        .login-link a {
            color: var(--green);

            font-weight: 800;
            text-decoration: none;
        }

        .login-link a:hover {
            text-decoration: underline;
        }

        /* =====================================================
           MOBILE
        ===================================================== */

        @media (max-width: 560px) {

            body {
                padding: calc(18px + env(safe-area-inset-top, 0px))
                        calc(10px + env(safe-area-inset-right, 0px))
                        calc(18px + env(safe-area-inset-bottom, 0px))
                        calc(10px + env(safe-area-inset-left, 0px));
                align-items: flex-start;
                background-attachment: scroll;
            }

            .register-card {
                margin: 8px 0;
                padding: 65px 18px 24px;
                border-radius: 17px;
            }

            .back-btn {
                top: 15px;
                left: 15px;

                width: 37px;
                height: 37px;

                font-size: 21px;
            }

            .brand {
                font-size: 26px;
            }

            .subtitle {
                font-size: 12px;
                margin-bottom: 23px;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .field.full {
                grid-column: auto;
            }

            .section-title {
                margin-top: 23px;
            }

            .submit-btn {
                padding: 14px;
            }
        }

        @supports (-webkit-touch-callout: none) {

            body {
                background-attachment: scroll;
            }

            input,
            select,
            textarea {
                font-size: 16px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                transition-duration: .01ms !important;
                animation-duration: .01ms !important;
            }
        }

    </style>

    <link rel="stylesheet" href="../assets/auth-theme.css">
    <script>try{if(localStorage.getItem("notesphere-theme")==="light")document.documentElement.setAttribute("data-theme","light")}catch(e){}</script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body>

<main class="register-card">

    <!-- BACK BUTTON -->

    <button
        type="button"
        class="back-btn"
        id="backButton"
        aria-label="Go back"
        title="Go back"
    ></button>

    <!-- HEADER -->

    <div class="brand">NoteSphere</div>

    <p class="subtitle">
        Create your student account to access and share academic learning materials.
    </p>

    <form
        id="registerForm"
        method="POST"
        action=""
        autocomplete="on"
        enctype="multipart/form-data"
    >

        <!-- PERSONAL INFORMATION -->

        <h2 class="section-title">Personal Information</h2>

        <div class="form-grid">

            <div class="field">

                <label for="first_name">First Name</label>

                <input
                    type="text"
                    id="first_name"
                    name="first_name"
                    maxlength="80"
                    placeholder="Enter your first name"
                    value="<?= safeOutput($firstName) ?>"
                    autocomplete="given-name"
                    required
                >

            </div>

            <div class="field">

                <label for="last_name">Last Name</label>

                <input
                    type="text"
                    id="last_name"
                    name="last_name"
                    maxlength="80"
                    placeholder="Enter your last name"
                    value="<?= safeOutput($lastName) ?>"
                    autocomplete="family-name"
                    required
                >

            </div>

            <div class="field full">

                <label for="email">School Email Address</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="255"
                    placeholder="Enter your email address"
                    value="<?= safeOutput($email) ?>"
                    autocomplete="email"
                    required
                >

                <p class="hint">
                    A six-digit verification code will be sent to this email.
                </p>

            </div>

        </div>

        <!-- ACADEMIC INFORMATION -->

        <h2 class="section-title">Academic Information</h2>

        <div class="form-grid">

            <div class="field">

                <label for="course">Course</label>

                <select id="course" name="course" required>

                    <option value="">Select Course</option>

                    <?php foreach (
                        ['BSIT', 'BSCpE', 'BSBA', 'BSE', 'BECE', 'BEE', 'BTLE', 'BSEnt']
                        as $item
                    ): ?>

                        <option
                            value="<?= safeOutput($item) ?>"
                            <?= $course === $item ? 'selected' : '' ?>
                        ><?= safeOutput($item) ?></option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="field">

                <label for="student_status">Student Status</label>

                <select id="student_status" name="student_status" required>

                    <option value="">Select Status</option>

                    <option
                        value="Regular"
                        <?= $studentStatus === 'Regular' ? 'selected' : '' ?>
                    >Regular</option>

                    <option
                        value="Irregular"
                        <?= $studentStatus === 'Irregular' ? 'selected' : '' ?>
                    >Irregular</option>

                </select>

            </div>

            <div class="field">

                <label for="year_level">Year Level</label>

                <select id="year_level" name="year_level" required>

                    <option value="">Select Year</option>

                    <?php foreach (
                        ['1st Year', '2nd Year', '3rd Year', '4th Year']
                        as $item
                    ): ?>

                        <option
                            value="<?= safeOutput($item) ?>"
                            <?= $yearLevel === $item ? 'selected' : '' ?>
                        ><?= safeOutput($item) ?></option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="field" id="regularSectionField">

                <label for="regular_section">Section</label>

                <select
                    id="regular_section"
                    name="regular_section"
                >

                    <option value="">Select Section</option>

                    <?php foreach (['A', 'B', 'C', 'D'] as $item): ?>

                        <option
                            value="<?= $item ?>"
                            <?= $studentStatus === 'Regular' && $section === $item
                                ? 'selected'
                                : '' ?>
                        ><?= $item ?></option>

                    <?php endforeach; ?>

                    <option
                        value="Others"
                        <?= $studentStatus === 'Regular' &&
                            !in_array($section, ['A', 'B', 'C', 'D'], true) &&
                            $section !== ''
                            ? 'selected'
                            : '' ?>
                    >Others</option>

                </select>

            </div>

            <div
                class="field"
                id="regularOtherField"
                style="display:none;"
            >

                <label for="regular_other_section">Specify Section</label>

                <input
                    type="text"
                    id="regular_other_section"
                    name="regular_other_section"
                    maxlength="50"
                    placeholder="Enter your section"
                    value="<?= safeOutput($regularOther) ?>"
                >

            </div>

            <div
                class="field full"
                id="irregularSectionField"
                style="display:none;"
            >

                <label>Sections / Blocks (select any)</label>

                <div class="section-chips" id="irregularSectionChips">
                    <?php foreach (['A', 'B', 'C', 'D'] as $item): ?>
                        <label class="subject-chip">
                            <input type="checkbox" class="irregular-section-option" value="<?= $item ?>">
                            <?= $item ?>
                        </label>
                    <?php endforeach; ?>
                </div>

                <input
                    type="hidden"
                    id="irregular_section"
                    name="irregular_section"
                    value="<?= $studentStatus === 'Irregular'
                        ? safeOutput($section)
                        : '' ?>"
                >

                <label for="irregular_other" style="margin-top:10px;">Others (type if not listed)</label>

                <input
                    type="text"
                    id="irregular_other"
                    maxlength="50"
                    placeholder="ex: 1A,2B,3C, NIGHT"
                    value="<?= $studentStatus === 'Irregular'
                        ? safeOutput($irregularOther)
                        : '' ?>"
                >

                <p class="hint">
                    Select any number of sections, or type custom ones separated by comma.
                </p>

            </div>

            <div class="field full">

                <label>
                    Enrolled Subject Codes
                    <span class="subject-count" id="subjectCount">0 selected</span>
                </label>

                <div
                    class="subject-picker"
                    id="subjectPicker"
                    aria-describedby="subjectHint subjectStatus"
                ></div>

                <input
                    type="hidden"
                    id="enrolled_subjects"
                    name="enrolled_subjects"
                    value="<?= safeOutput($subjects) ?>"
                >

                <p class="hint" id="subjectHint">
                    Select the subjects you are currently enrolled in.
                </p>

                <span
                    id="subjectStatus"
                    class="subject-status"
                    aria-live="polite"
                ></span>

            </div>

        </div>

        <!-- STUDENT ID VERIFICATION -->

        <h2 class="section-title">Student ID Verification</h2>

        <div class="form-grid">

            <div class="field">

                <label>ID Front</label>

                <div class="photo-actions">
                    <label class="photo-btn" for="id_front">Choose Photo</label>
                    <label class="photo-btn photo-take">Take Photo
                        <input type="file" id="id_front_camera" accept="image/*" capture="environment" hidden>
                    </label>
                </div>

                <input
                    type="file"
                    id="id_front"
                    name="id_front"
                    accept="image/jpeg,image/png,image/webp"
                    hidden
                >

                <p class="photo-name" id="id_front_name">No photo selected</p>
                <img class="photo-preview" id="id_front_preview" alt="ID front preview" hidden>

            </div>

            <div class="field">

                <label>ID Back</label>

                <div class="photo-actions">
                    <label class="photo-btn" for="id_back">Choose Photo</label>
                    <label class="photo-btn photo-take">Take Photo
                        <input type="file" id="id_back_camera" accept="image/*" capture="environment" hidden>
                    </label>
                </div>

                <input
                    type="file"
                    id="id_back"
                    name="id_back"
                    accept="image/jpeg,image/png,image/webp"
                    hidden
                >

                <p class="photo-name" id="id_back_name">No photo selected</p>
                <img class="photo-preview" id="id_back_preview" alt="ID back preview" hidden>

            </div>

        </div>

        <p class="hint">
            Take clear, uncropped photos on the spot or choose them from your device. Upload both sides of your CDM ID.
            Your printed name, course, school details, logo, and other readable information must match your ID and registration.
        </p>

        <div class="verify-note" role="note">
            <strong>AI verification required.</strong>
            We check both sides against an official CDM ID reference. If anything does not match,
            you will see every reason here on sign up. Failed or unclear IDs cannot proceed.
        </div>

        <input type="hidden" id="network_profile" name="network_profile" value="normal">

        <!-- ACCOUNT SECURITY -->

        <h2 class="section-title">Account Security</h2>

        <div class="form-grid">

            <div class="field">

                <label for="password">Password</label>

                <div class="password-wrap">

                    <input
                        type="password"
                        id="password"
                        name="password"
                        minlength="8"
                        placeholder="At least 8 characters"
                        autocomplete="new-password"
                        required
                    >

                    <button
                        class="toggle-password"
                        type="button"
                        data-target="password"
                        aria-label="Show password"
                    >Show</button>

                </div>

            </div>

            <div class="field">

                <label for="confirm_password">Confirm Password</label>

                <div class="password-wrap">

                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        minlength="8"
                        placeholder="Re-enter password"
                        autocomplete="new-password"
                        required
                    >

                    <button
                        class="toggle-password"
                        type="button"
                        data-target="confirm_password"
                        aria-label="Show password"
                    >Show</button>

                </div>

            </div>

        </div>

        <!-- CREATE ACCOUNT -->

        <button
            type="submit"
            class="submit-btn"
            id="submitBtn"
        >CREATE ACCOUNT</button>

        <!-- LOGIN LINK -->

        <p class="login-link">
            Already have an account?
            <a href="login.php">Sign in</a>
        </p>

    </form>

</main>

<script src="../assets/curriculum.js"></script>

<script>

    const studentStatusSelect =
        document.getElementById('student_status');

    const regularSectionField =
        document.getElementById('regularSectionField');

    const irregularSectionField =
        document.getElementById('irregularSectionField');

    const regularSection =
        document.getElementById('regular_section');

    const irregularSection =
        document.getElementById('irregular_section');

    const regularOtherField =
        document.getElementById('regularOtherField');

    const regularOther =
        document.getElementById('regular_other_section');

    const irregularOther =
        document.getElementById('irregular_other');

    const irregularOptions =
        document.querySelectorAll('.irregular-section-option');

    function upperCaseWhileTyping(input) {
        if (!input) {
            return;
        }
        input.addEventListener('input', function () {
            const cursor = this.selectionStart;
            this.value = this.value.toUpperCase();
            try {
                this.setSelectionRange(cursor, cursor);
            } catch (error) {
                // Some browsers do not expose selection on this input type.
            }
        });
    }

    upperCaseWhileTyping(regularOther);
    upperCaseWhileTyping(irregularOther);

    function syncIrregularSections() {

        if (!irregularSection) {
            return;
        }

        const values = [];

        irregularOptions.forEach(function (option) {
            if (option.checked) {
                values.push(option.value);
            }
        });

        const custom = irregularOther
            ? irregularOther.value.trim().toUpperCase()
            : '';

        if (custom !== '') {
            custom.split(',').forEach(function (part) {
                const value = part.trim();
                if (value !== '') {
                    values.push(value);
                }
            });
        }

        irregularSection.value = Array.from(new Set(values)).join(', ');

    }

    irregularOptions.forEach(function (option) {
        option.addEventListener('change', syncIrregularSections);
    });

    if (irregularOther) {
        irregularOther.addEventListener('input', syncIrregularSections);
    }

    if (regularSection) {
        regularSection.addEventListener('change', function () {
            const showOther = regularSection.value === 'Others';

            if (regularOtherField) {
                regularOtherField.style.display = showOther ? 'flex' : 'none';
            }

            if (!showOther && regularOther) {
                regularOther.value = '';
            }
        });
    }

    const form =
        document.getElementById('registerForm');

    const submitBtn =
        document.getElementById('submitBtn');

    const subjectInput =
        document.getElementById('enrolled_subjects');

    const subjectStatus =
        document.getElementById('subjectStatus');

    const courseSelect =
        document.getElementById('course');

    const yearSelect =
        document.getElementById('year_level');

    const subjectPicker =
        document.getElementById('subjectPicker');

    const subjectCount =
        document.getElementById('subjectCount');

    const curriculum =
        window.NoteSphereCurriculum || {};

    /* =====================================================
       NETWORK-AWARE ID PROCESSING + CHOOSE OR TAKE
    ===================================================== */

    function detectNetworkProfile() {

        const connection =
            navigator.connection ||
            navigator.mozConnection ||
            navigator.webkitConnection ||
            null;

        const effectiveType = connection && connection.effectiveType
            ? String(connection.effectiveType).toLowerCase()
            : '';

        const downlink = connection && Number.isFinite(Number(connection.downlink))
            ? Number(connection.downlink)
            : 0;

        const rtt = connection && Number.isFinite(Number(connection.rtt))
            ? Number(connection.rtt)
            : 0;

        const saveData = Boolean(connection && connection.saveData);
        const online = navigator.onLine !== false;

        let level = 'normal';

        if (!online) {
            level = 'offline';
        } else if (
            saveData ||
            effectiveType === 'slow-2g' ||
            effectiveType === '2g' ||
            effectiveType === '3g' ||
            rtt >= 500 ||
            (downlink > 0 && downlink < 1.5)
        ) {
            level = 'slow';
        } else if (
            rtt > 0 &&
            rtt <= 100 &&
            downlink >= 4 &&
            (effectiveType === '4g' || effectiveType === '')
        ) {
            level = 'fast';
        }

        return {
            level: level,
            effectiveType: effectiveType,
            downlink: downlink,
            rtt: rtt,
            saveData: saveData,
            online: online
        };

    }

    function syncNetworkProfile() {

        const profile = detectNetworkProfile();
        const hidden = document.getElementById('network_profile');

        if (hidden) {
            hidden.value = profile.level;
        }

        return profile;

    }

    function networkLoadingCopy(profile) {

        if (profile.level === 'slow') {
            return {
                title: 'Validating your ID on a slow connection',
                text: 'Your network/signal appears slow. We are reading both sides; please keep this page open. ' +
                    'If anything fails, you will return here with the full reason.'
            };
        }

        if (profile.level === 'fast') {
            return {
                title: 'Validating your ID',
                text: 'Good connection. Checking CDM school name, logo, matching details, CDM President name, and signature.'
            };
        }

        return {
            title: 'Validating your ID',
            text: 'Checking both sides, your matching details, CDM school name/logo, CDM President name, and signature. ' +
                'Speed depends on your network/signal.'
        };

    }

    /* =====================================================
       ID PHOTO - CHOOSE OR TAKE
    ===================================================== */

    function setupIdPhoto(inputId, cameraId, nameId, previewId) {

        const main = document.getElementById(inputId);
        const camera = document.getElementById(cameraId);
        const nameEl = document.getElementById(nameId);
        const preview = document.getElementById(previewId);

        if (!main || !camera) {
            return;
        }

        // Compress locally before upload. Slower connections use a smaller,
        // still-readable image; faster connections can preserve more detail.
        function compressPhoto(file, done, profileLevel) {

            if (!file || file.type.indexOf('image/') !== 0 || typeof Image === 'undefined') {
                done(file);
                return;
            }

            const url = URL.createObjectURL(file);
            const image = new Image();

            image.onload = function () {

                let maxSide = 1000;
                let quality = 0.78;

                if (profileLevel === 'slow') {
                    maxSide = 900;
                    quality = 0.74;
                } else if (profileLevel === 'fast') {
                    maxSide = 1200;
                    quality = 0.84;
                }

                const scale = Math.min(1, maxSide / Math.max(image.width, image.height));
                const width = Math.max(1, Math.round(image.width * scale));
                const height = Math.max(1, Math.round(image.height * scale));

                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;

                const context = canvas.getContext('2d');
                context.drawImage(image, 0, 0, width, height);

                canvas.toBlob(function (blob) {
                    URL.revokeObjectURL(url);

                    if (!blob) {
                        done(file);
                        return;
                    }

                    const safeName = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    done(new File([blob], safeName, {
                        type: 'image/jpeg',
                        lastModified: Date.now()
                    }));

                }, 'image/jpeg', quality);

            };

            image.onerror = function () {
                URL.revokeObjectURL(url);
                done(file);
            };

            image.src = url;

        }

        function showPhoto(file) {

            if (!file) {
                return;
            }

            if (nameEl) {
                nameEl.textContent = 'Preparing photo...';
            }

            const profileLevel = syncNetworkProfile().level;

            compressPhoto(file, function (compressed) {

                const transfer = new DataTransfer();
                transfer.items.add(compressed);
                main.files = transfer.files;

                if (nameEl) {
                    nameEl.textContent = file.name + ' (optimized)';
                    nameEl.classList.add('has-photo');
                }

                if (preview) {
                    preview.src = URL.createObjectURL(compressed);
                    preview.hidden = false;
                }

            }, profileLevel);

        }

        main.addEventListener('change', function () {
            showPhoto(main.files[0]);
        });

        camera.addEventListener('change', function () {
            showPhoto(camera.files[0]);
            camera.value = '';
        });

    }

    setupIdPhoto('id_front', 'id_front_camera', 'id_front_name', 'id_front_preview');
    setupIdPhoto('id_back', 'id_back_camera', 'id_back_name', 'id_back_preview');

    /* =====================================================
       COURSE-BASED SUBJECT PICKER
    ===================================================== */

    Object.keys(curriculum).forEach(function (code) {

        const option = courseSelect.querySelector(
            'option[value="' + code + '"]'
        );

        if (option && curriculum[code].label) {
            option.textContent =
                code + ' — ' + curriculum[code].label;
        }

    });

    function selectedSubjectCodes() {

        return subjectInput.value
            .split(',')
            .map(code => code.trim())
            .filter(code => code.length > 0);

    }

    function updateSubjectCount(codes) {

        if (!subjectCount) {
            return;
        }

        subjectCount.textContent =
            codes.length + (codes.length === 1 ? ' subject' : ' subjects');

        subjectCount.classList.toggle('has-selection', codes.length > 0);

    }

    function setSelectedSubjectCodes(codes) {

        subjectInput.value = codes.join(', ');
        updateSubjectCount(codes);
        checkSubjectCodes(false);

    }

    function toggleSubjectCode(code, checked) {

        const codes = selectedSubjectCodes()
            .filter(item => item !== code);

        if (checked) {
            codes.push(code);
        }

        setSelectedSubjectCodes(codes);

    }

    function renderSubjectPicker() {

        const program = curriculum[courseSelect.value];
        const isIrregular = studentStatusSelect.value === 'Irregular';
        const yearsToRender = {};

        if (program) {
            if (isIrregular) {
                Object.assign(yearsToRender, program.years);
            } else if (program.years[yearSelect.value]) {
                yearsToRender[yearSelect.value] =
                    program.years[yearSelect.value];
            }
        }

        subjectPicker.innerHTML = '';

        const hint = document.getElementById('subjectHint');

        if (hint) {
            hint.textContent = isIrregular
                ? 'Irregular students may select subjects from any year level, including back subjects.'
                : 'Select the subjects you are currently enrolled in.';
        }

        if (!program || Object.keys(yearsToRender).length === 0) {

            subjectPicker.classList.add('is-empty');
            subjectPicker.innerHTML =
                '<p class="hint">Choose your course and year level above to see available subjects.</p>';

            setSelectedSubjectCodes([]);
            return;

        }

        subjectPicker.classList.remove('is-empty');

        const allowed = new Set();

        Object.keys(yearsToRender).forEach(function (yearName) {
            Object.keys(yearsToRender[yearName]).forEach(function (semester) {
                yearsToRender[yearName][semester].forEach(function (code) {
                    allowed.add(code);
                });
            });
        });

        const selected = selectedSubjectCodes();
        const kept = selected.filter(code => allowed.has(code));

        if (kept.length !== selected.length) {
            setSelectedSubjectCodes(kept);
        } else {
            updateSubjectCount(kept);
        }

        Object.keys(yearsToRender).forEach(function (yearName) {

            Object.keys(yearsToRender[yearName]).forEach(function (semester) {

                const group = document.createElement('div');
                group.className = 'subject-group';

                const title = document.createElement('div');
                title.className = 'subject-group-title';
                title.textContent = isIrregular
                    ? yearName + ' · ' + semester
                    : semester;

                const grid = document.createElement('div');
                grid.className = 'subject-grid';

                yearsToRender[yearName][semester].forEach(function (code) {

                    const label = document.createElement('label');
                    label.className = 'subject-chip';

                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.value = code;
                    checkbox.checked = kept.includes(code);

                    checkbox.addEventListener('change', function () {
                        toggleSubjectCode(code, checkbox.checked);
                    });

                    const text = document.createElement('span');
                    text.textContent = code;

                    label.appendChild(checkbox);
                    label.appendChild(text);
                    grid.appendChild(label);

                });

                group.appendChild(title);
                group.appendChild(grid);
                subjectPicker.appendChild(group);

            });

        });

        checkSubjectCodes(false);

    }

    courseSelect.addEventListener('change', renderSubjectPicker);
    yearSelect.addEventListener('change', renderSubjectPicker);
    studentStatusSelect.addEventListener('change', renderSubjectPicker);

    updateSection();
    renderSubjectPicker();

    /* =====================================================
       SWEETALERT THEME
    ===================================================== */

    const alertTheme = {
        confirmButtonColor: '#39FF14',
        cancelButtonColor: '#4b5563',
        background: '#0a0a0a',
        color: '#fff'
    };

    /* =====================================================
       BACK BUTTON
    ===================================================== */

    document.getElementById('backButton').addEventListener(
        'click',
        function () {

            if (window.history.length > 1) {
                window.history.back();
            } else {
                window.location.href = 'login.php';
            }

        }
    );

    /* =====================================================
       REGULAR / IRREGULAR SECTION
    ===================================================== */

    function updateSection() {

        const isRegular =
            studentStatusSelect.value === 'Regular';

        const isIrregular =
            studentStatusSelect.value === 'Irregular';

        // Keep the regular section visible by default so students can see it
        // even before choosing a status.
        regularSectionField.style.display =
            isIrregular ? 'none' : 'flex';

        irregularSectionField.style.display =
            isIrregular ? 'flex' : 'none';

        regularSection.disabled = isIrregular;
        regularSection.required = false;

        irregularSection.disabled = false;
        irregularSection.required = false;

        if (isIrregular) {
            regularSection.value = '';

            if (regularOtherField) {
                regularOtherField.style.display = 'none';
            }

            syncIrregularSections();
        } else {
            irregularSection.value = '';
        }
    }

    studentStatusSelect.addEventListener(
        'change',
        updateSection
    );

    /* =====================================================
       SUBJECT-CODE VALIDATION
    ===================================================== */

    function normalizeSubjectCodes(value) {

        return value
            .split(',')
            .map(code => code.trim().toUpperCase())
            .filter(code => code.length > 0)
            .filter(
                (code, index, array) =>
                    array.indexOf(code) === index
            );
    }

    function isValidSubjectCode(code) {

        return code.length <= 30 &&
            /^[A-Z][A-Z0-9]*(?:[ -][A-Z0-9]+)*$/.test(code);
    }

    function checkSubjectCodes(showEmptyMessage = false) {

        const rawValue = subjectInput.value.trim();

        if (rawValue === '') {

            subjectStatus.textContent = showEmptyMessage
                ? 'Please enter at least one subject code.'
                : '';

            subjectStatus.className = showEmptyMessage
                ? 'subject-status invalid'
                : 'subject-status';

            return false;
        }

        const codes = normalizeSubjectCodes(rawValue);

        if (codes.length === 0) {

            subjectStatus.textContent =
                'Please enter at least one subject code.';

            subjectStatus.className =
                'subject-status invalid';

            return false;
        }

        const invalidCodes =
            codes.filter(code => !isValidSubjectCode(code));

        if (invalidCodes.length > 0) {

            subjectStatus.textContent =
                'Check the format of: ' + invalidCodes.join(', ');

            subjectStatus.className =
                'subject-status invalid';

            return false;
        }

        subjectStatus.textContent =
            codes.length +
            ' subject code(s) detected. Format looks valid.';

        subjectStatus.className =
            'subject-status valid';

        return true;
    }

    subjectInput.addEventListener('input', function () {
        checkSubjectCodes(false);
    });

    subjectInput.addEventListener('blur', function () {

        if (subjectInput.value.trim() !== '') {
            checkSubjectCodes(false);
        }

    });

    /* =====================================================
       PASSWORD SHOW / HIDE
    ===================================================== */

    document.querySelectorAll('.toggle-password').forEach(
        button => {

            button.addEventListener('click', function () {

                const target = document.getElementById(
                    this.dataset.target
                );

                const showing = target.type === 'text';

                target.type = showing ? 'password' : 'text';

                this.textContent = showing ? 'Show' : 'Hide';

                this.setAttribute(
                    'aria-label',
                    showing ? 'Show password' : 'Hide password'
                );

            });

        }
    );

    /* =====================================================
       REGISTRATION VALIDATION + CONFIRMATION
    ===================================================== */

    form.addEventListener('submit', function (event) {

        event.preventDefault();

        const idFront = document.getElementById('id_front');
        const idBack = document.getElementById('id_back');

        if (!idFront.files.length || !idBack.files.length) {

            Swal.fire({
                ...alertTheme,
                icon: 'warning',
                title: 'ID Photos Required',
                text: 'Please take or choose photos of both sides of your CDM ID.'
            });

            return;

        }

        const password =
            document.getElementById('password').value;

        const confirmPassword =
            document.getElementById('confirm_password').value;

        const selectedSection =
            studentStatusSelect.value === 'Irregular'
                ? irregularSection.value.trim()
                : (regularSection.value === 'Others' && regularOther
                    ? regularOther.value.trim()
                    : regularSection.value);

        if (!selectedSection) {

            Swal.fire({
                ...alertTheme,
                icon: 'warning',
                title: 'Section Required',
                text: 'Please select or enter your section.'
            });

            return;
        }

        if (
            studentStatusSelect.value === 'Irregular' &&
            selectedSection.length > 50
        ) {

            Swal.fire({
                ...alertTheme,
                icon: 'warning',
                title: 'Section Too Long',
                text: 'Your section must not exceed 50 characters.'
            });

            return;
        }

        if (password.length < 8) {

            Swal.fire({
                ...alertTheme,
                icon: 'warning',
                title: 'Password Too Short',
                text: 'Your password must contain at least 8 characters.'
            });

            return;
        }

        if (password !== confirmPassword) {

            Swal.fire({
                ...alertTheme,
                icon: 'error',
                title: 'Password Mismatch',
                text: 'The passwords you entered do not match.'
            });

            return;
        }

        if (!checkSubjectCodes(true)) {

            Swal.fire({
                ...alertTheme,
                icon: 'warning',
                title: 'Check Subject Codes',
                text: 'Please correct the subject-code format before continuing.',
                confirmButtonText: 'Review Subjects'
            }).then(() => {
                subjectPicker.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
            });

            return;
        }

        // Normalize subject codes before submitting.
        subjectInput.value =
            normalizeSubjectCodes(subjectInput.value).join(', ');

        Swal.fire({
            ...alertTheme,
            title: 'Confirm Registration',
            text: 'Please check your details. A verification code will be sent after your CDM ID is checked.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Continue',
            cancelButtonText: 'Review Details',
            reverseButtons: true,
            focusCancel: true
        }).then(result => {

            if (result.isConfirmed) {

                const networkProfile = syncNetworkProfile();

                if (!networkProfile.online) {
                    Swal.fire({
                        ...alertTheme,
                        icon: 'error',
                        title: 'No Network Connection',
                        text: 'Your network/signal is offline. Nothing was submitted. ' +
                            'Please reconnect and try again from sign up.',
                        confirmButtonText: 'OK'
                    });
                    return;
                }

                submitBtn.disabled = true;

                submitBtn.textContent =
                    'VALIDATING ID...';

                const loadingCopy = networkLoadingCopy(networkProfile);

                Swal.fire({
                    ...alertTheme,
                    icon: 'info',
                    title: loadingCopy.title,
                    text: loadingCopy.text,
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    showConfirmButton: false,
                    didOpen: function () {
                        Swal.showLoading();
                    }
                });

                // Keep the loading state until the server/AI responds. On any
                // error, registration returns to this sign-up page with reasons;
                // it never advances to the next procedure automatically.
                HTMLFormElement.prototype.submit.call(form);
            }

        });

    });

    /* =====================================================
       INITIALIZE
    ===================================================== */

    updateSection();

    if (subjectInput.value.trim() !== '') {
        checkSubjectCodes(false);
    }

    /* =====================================================
       SERVER-SIDE ERROR MESSAGE
    ===================================================== */

    <?php if ($error !== ''): ?>

    Swal.fire({
        ...alertTheme,
        icon: 'error',
        title: 'Registration Failed',
        html: <?= json_encode(
            nl2br(htmlspecialchars(
                $error,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            )),
            JSON_HEX_TAG |
            JSON_HEX_APOS |
            JSON_HEX_QUOT |
            JSON_HEX_AMP
        ) ?>,
        confirmButtonText: 'OK',
        allowOutsideClick: false
    });

    <?php endif; ?>

</script>
    <script src="../assets/auth-theme.js" defer></script>
</body>
</html>

