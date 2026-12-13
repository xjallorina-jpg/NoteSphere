<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

ob_start();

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
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Sign-up Closed | NoteSphere</title>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
        <style>
            :root{--bg:#070b0a;--card:#101716;--line:#22302c;--text:#f4fbf7;--muted:#9bb3a9;--accent:#a855f7}
            *{box-sizing:border-box}
            body{min-height:100vh;margin:0;display:flex;align-items:center;justify-content:center;padding:24px;background:radial-gradient(circle at top,#111827,var(--bg) 60%);color:var(--text);font-family:'Plus Jakarta Sans',sans-serif}
            .card{width:100%;max-width:460px;padding:32px;border:1px solid var(--line);border-radius:24px;background:var(--card);text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.45)}
            h1{font-size:1.5rem;color:var(--accent);margin-bottom:12px}
            p{color:var(--muted);font-size:.9rem;line-height:1.6;margin-bottom:20px}
            a{color:var(--accent);font-weight:800;text-decoration:none}
        </style>
        <link rel="stylesheet" href="../assets/back-button.css">
        <script src="../assets/display-settings-head.js"></script>
    </head>
    <body>
        <div class="card">
            <h1>Sign-up closed</h1>
            <p>Registration is currently closed by the administrator. The sign-up page will stay locked until the admin opens it again.</p>
            <a href="login.php">Back to login &rarr;</a>
        </div>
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

$fullName = '';
$institute = '';
$email = '';

$allowedInstitutes = ['ICS', 'IBE', 'ITE'];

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

function registerIsAjax(): bool
{
    return (string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || (string) ($_POST['ajax'] ?? '') === '1';
}

function registerRespondJson(bool $ok, string $message = '', array $extra = []): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        array_merge($extra, ['ok' => $ok, 'message' => $message]),
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
    );

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    exit;
}

/** Best-effort cleanup of temporary ID files on a rejected attempt. */
function registerRemoveUploadedIds(array $uploadedIds): void
{
    foreach ($uploadedIds as $path) {
        if (is_string($path) && is_file($path)) {
            @unlink($path);
        }
    }
}

/** Returns an array of unmet password rules (empty means strong enough). */
function registerPasswordProblems(string $password): array
{
    $problems = [];

    if (strlen($password) < 8) {
        $problems[] = 'at least 8 characters';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $problems[] = 'one uppercase letter';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $problems[] = 'one lowercase letter';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $problems[] = 'one number';
    }

    return $problems;
}

/* =========================================================
   REGISTRATION PROCESS
========================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $fullName = trim((string) preg_replace('/\s+/', ' ', postValue('full_name')));
    $email = strtolower(postValue('email'));
    $institute = strtoupper(postValue('institute'));

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $idFailureReasons = [];
    $idFailureTitle = '';

    try {

        /* 1. REQUIRED FIELDS */
        if (
            $fullName === '' ||
            $institute === '' ||
            $email === '' ||
            $password === '' ||
            $confirmPassword === ''
        ) {
            throw new RuntimeException('Please complete all required fields.');
        }

        /* 2. NAME */
        if (textLength($fullName) < 3) {
            throw new RuntimeException('Please enter your full name exactly as printed on your CDM ID.');
        }

        if (textLength($fullName) > 150) {
            throw new RuntimeException('Full name must not exceed 150 characters.');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $fullName)) {
            throw new RuntimeException('Please enter a valid full name.');
        }

        if (!preg_match("/^[\p{L}\p{M}.' -]+$/u", $fullName)) {
            throw new RuntimeException('Full name may only contain letters, spaces, periods, hyphens, and apostrophes.');
        }

        $nameParts = preg_split('/\s+/', $fullName, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($nameParts) || count($nameParts) < 2) {
            throw new RuntimeException('Please enter your complete full name (first name and last name) as printed on your CDM ID.');
        }

        /* 3. EMAIL */
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            throw new RuntimeException('Please enter a valid email address.');
        }

        /* 4. INSTITUTE */
        if (!in_array($institute, $allowedInstitutes, true)) {
            throw new RuntimeException('Please select a valid institute.');
        }

        /* 5. PASSWORD */
        $passwordProblems = registerPasswordProblems($password);

        if ($passwordProblems !== []) {
            throw new RuntimeException(
                'Please make your password stronger: ' .
                implode(', ', $passwordProblems) . '.'
            );
        }

        if ($password !== $confirmPassword) {
            throw new RuntimeException('Passwords do not match.');
        }

        /* 6. ID IMAGES (front + back, same logic as before) */
        $uploadedIds = [];
        $uploadedMimes = [];

        foreach (['front' => 'id_front', 'back' => 'id_back'] as $side => $field) {
            $sideLabel = $side === 'front' ? 'Front' : 'Back';

            if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    $sideLabel . ' ID image was not uploaded. Please upload both sides of your CDM ID.'
                );
            }

            $uploadError = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);

            if ($uploadError !== UPLOAD_ERR_OK) {
                registerRemoveUploadedIds($uploadedIds);

                switch ($uploadError) {
                    case UPLOAD_ERR_INI_SIZE:
                    case UPLOAD_ERR_FORM_SIZE:
                        $uploadReason = $sideLabel . ' ID image exceeds the upload size limit. Choose a smaller, clear image.';
                        break;
                    case UPLOAD_ERR_PARTIAL:
                        $uploadReason = $sideLabel . ' ID image upload was incomplete. Please try again.';
                        break;
                    case UPLOAD_ERR_NO_FILE:
                        $uploadReason = $sideLabel . ' ID image was not selected. Please upload both sides of your CDM ID.';
                        break;
                    case UPLOAD_ERR_NO_TMP_DIR:
                    case UPLOAD_ERR_CANT_WRITE:
                    case UPLOAD_ERR_EXTENSION:
                        $uploadReason = $sideLabel . ' ID image could not be saved by the server. Please try again later.';
                        break;
                    default:
                        $uploadReason = $sideLabel . ' ID image upload failed. Please try again.';
                }

                throw new RuntimeException($uploadReason);
            }

            $tmp = (string) ($_FILES[$field]['tmp_name'] ?? '');
            $size = (int) ($_FILES[$field]['size'] ?? 0);

            if ($tmp === '' || !is_file($tmp) || !is_readable($tmp)) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException(
                    $sideLabel . ' ID image could not be read. Please choose a clear image and try again.'
                );
            }

            if ($size < 1000 || $size > 8 * 1024 * 1024) {
                registerRemoveUploadedIds($uploadedIds);
                throw new RuntimeException('Each ID image must be between 1 KB and 8 MB.');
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
                throw new RuntimeException('ID images must be JPG, PNG, or WEBP files.');
            }

            $uploadedIds[$side] = $tmp;
            $uploadedMimes[$side] = $mime;
        }

        /* 7. AI ID CHECK (slow profile for better analysis with slow data) */
        $submittedDetails = [
            'full_name' => $fullName,
            'institute' => $institute
        ];

        // Use the 'very slow' network profile so the AI actually gets enough
        // time (15s connect / 45s total) to analyze the ID photos on mobile
        // data. Before, the validator ignored this and capped every request at
        // 1.5s, which made every ID fail with a bogus "weak signal" timeout.
        // The validator supports: 'fast' (5-15s), 'slow' (10-30s), 'very slow' (15-45s).
        $idValidation = ns_gemini_id_validate(
            $uploadedIds['front'],
            $uploadedIds['back'],
            $uploadedMimes['front'],
            $uploadedMimes['back'],
            $submittedDetails,
            'very slow'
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
                    ? 'Your CDM ID did not match the official requirements. Please check that both sides are clear and complete.'
                    : 'AI validation could not complete. This may be due to a slow internet connection. Please check your signal and try again.';
            }

            $idReasons = array_values(array_unique($idReasons));

            $idStatusMsg = $idStatus === 'invalid'
                ? 'Your CDM ID was not accepted.'
                : 'We could not verify your CDM ID.';

            $idFailureReasons = $idReasons;
            $idFailureTitle = $idStatus === 'invalid'
                ? 'Your CDM ID was not accepted'
                : 'We could not verify your CDM ID';

            $idMessage = $idStatusMsg . ' ' . implode(' | ', $idReasons);

            registerLog('ID verification ' . $idStatus . ': ' . implode(' | ', $idReasons));
            registerRemoveUploadedIds($uploadedIds);

            throw new RuntimeException($idMessage);
        }

        /* 8. CHECK EXISTING EMAIL */
        $checkEmail = $conn->prepare(
            'SELECT user_id FROM users WHERE email = :email LIMIT 1'
        );
        $checkEmail->execute([':email' => $email]);

        if ($checkEmail->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException(
                'This email address is already registered. Please use another email or log in.'
            );
        }

        /* 9. MAIL CONFIG */
        $mailConfigPath = __DIR__ . '/../includes/mail_config.php';

        if (!is_file($mailConfigPath)) {
            throw new RuntimeException(
                'Mail configuration is missing. Please check includes/mail_config.php.'
            );
        }

        $mailConfig = require $mailConfigPath;

        if (!is_array($mailConfig)) {
            throw new RuntimeException('The mail configuration is invalid.');
        }

        $mailUsername = trim((string) ($mailConfig['username'] ?? ''));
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
                'Gmail credentials are missing. Please configure includes/mail_config.php.'
            );
        }

        if (!filter_var($mailUsername, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('The Gmail username in mail_config.php is invalid.');
        }

        /* 10. SEND OTP */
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
            $mail->Timeout = 5;
            $mail->CharSet = 'UTF-8';

            $mail->setFrom($mailUsername, 'NoteSphere');
            $mail->addAddress($email, $fullName);
            $mail->isHTML(true);
            $mail->Subject = 'NoteSphere - Email Verification Code';

            $safeName = safeOutput($fullName);
            $safeOtp = safeOutput($otp);

            $mail->Body = '
                <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#222;">
                    <h2 style="color:#10b981;">Welcome to NoteSphere!</h2>
                    <p>Hello ' . $safeName . ',</p>
                    <p>Use the verification code below to complete your student registration.</p>
                    <div style="padding:18px;text-align:center;background:#f3f4f6;border-radius:10px;">
                        <span style="font-size:32px;font-weight:bold;letter-spacing:8px;color:#111827;">' . $safeOtp . '</span>
                    </div>
                    <p>Do not share this verification code with anyone.</p>
                    <p>If you did not request this code, you can ignore this email.</p>
                    <p>Thank you,<br><strong>NoteSphere Team</strong></p>
                </div>
            ';

            $mail->AltBody = "Hello {$fullName},\n\n" .
                "Your NoteSphere verification code is: {$otp}\n\n" .
                "Enter this code on the verification page to complete registration.";

            $mail->send();
        } catch (MailException $mailError) {
            registerLog(
                'PHPMailer error: ' . $mailError->getMessage() .
                ' | SMTP: ' . (string) $mail->ErrorInfo
            );
            throw new RuntimeException(
                'We could not send the verification email. Please check the Gmail configuration and try again.'
            );
        }

        /* 11. SAVE TEMPORARY REGISTRATION */
        $_SESSION['temp_user'] = [
            'full_name' => $fullName,
            'email' => $email,
            'institute' => $institute,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'otp_code' => $otp,
            'otp_created_at' => time()
        ];

        $_SESSION['verify_email'] = $email;
        $_SESSION['verify_user'] = true;
        $_SESSION['otp_attempts'] = 0;

        if (registerIsAjax()) {
            registerRespondJson(true, 'Verification code sent.');
        }

        session_write_close();
        header('Location: verify_otp.php');
        exit;

    } catch (PDOException $e) {
        registerLog('Database error: ' . $e->getMessage() . ' | SQLSTATE: ' . $e->getCode());

        $error = $e->getCode() === '23000'
            ? 'This email address may already be registered. Please check your details.'
            : 'A database error occurred. Please check the database configuration and try again.';

    } catch (RuntimeException $e) {
        $error = $e->getMessage();
        registerLog('Registration rejected: ' . $e->getMessage());

    } catch (Throwable $e) {
        registerLog(
            'Unexpected error: ' . get_class($e) . ' - ' . $e->getMessage() .
            ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine()
        );
        $error = 'A system error occurred during registration. Please try again later.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && registerIsAjax()) {
    registerRespondJson(false, $error !== '' ? $error : 'Registration failed.', [
        'title' => $idFailureTitle,
        'reasons' => $idFailureReasons
    ]);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">

    <meta name="theme-color" content="#070b0a">
    <meta name="application-name" content="NoteSphere">
    <title>Student Registration | NoteSphere</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --green: #a855f7;
            --background: #070b0a;
            --card: rgba(12, 18, 15, 0.96);
            --text: #f4f7f5;
            --muted: #a0aaa4;
            --border: rgba(255, 255, 255, .12);
            --input: #111815;
            --danger: #fb7185;
        }

        * { box-sizing: border-box; }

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
                linear-gradient(rgba(3, 7, 5, .78), rgba(3, 7, 5, .91)),
                url('../assets/login.jpg') center / cover fixed no-repeat,
                var(--background);
        }

        /* ===== TOP LOADING BAR ===== */
        .ns-top-loader {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            z-index: 9999;
        }

        .ns-top-loader[hidden] { display: none !important; }

        .ns-top-loader-track {
            height: 5px;
            width: 100%;
            overflow: hidden;
            background: rgba(168, 85, 247, .15);
        }

        .ns-top-loader-bar {
            width: 40%;
            height: 100%;
            border-radius: 0 6px 6px 0;
            background: linear-gradient(90deg, #a855f7, #f0abfc, #a855f7);
            box-shadow: 0 0 18px rgba(168, 85, 247, .7);
            animation: ns-slide 1.1s ease-in-out infinite;
        }

        @keyframes ns-slide {
            0%   { transform: translateX(-110%); }
            100% { transform: translateX(260%); }
        }

        .ns-top-loader-label {
            display: table;
            margin: 8px auto 0;
            padding: 7px 15px;
            border: 1px solid rgba(168, 85, 247, .4);
            border-radius: 999px;
            background: #0d1520;
            color: #d9ecff;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .2px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, .4);
        }

        /* ===== CARD ===== */
        .register-card {
            position: relative;
            width: 100%;
            max-width: 620px;
            padding: 32px;
            border: 1px solid rgba(168, 85, 247, .25);
            border-radius: 22px;
            background: var(--card);
            box-shadow: 0 20px 65px rgba(0, 0, 0, .48);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .back-btn {
            position: absolute;
            top: 20px;
            left: 20px;
            width: 40px;
            height: 40px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid rgba(168, 85, 247, .4);
            border-radius: 50%;
            background: rgba(168, 85, 247, .08);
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

        button:focus-visible,
        input:focus-visible,
        select:focus-visible {
            outline: 2px solid var(--green);
            outline-offset: 3px;
        }

        .brand {
            margin: 0 0 8px;
            color: var(--green);
            font-size: 30px;
            font-weight: 800;
            letter-spacing: -.8px;
            text-align: center;
        }

        .subtitle {
            margin: 0 0 24px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            text-align: center;
        }

        .section-title {
            margin: 24px 0 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border);
            color: var(--green);
            font-size: 13px;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .field { min-width: 0; display: flex; flex-direction: column; gap: 8px; }
        .field.full { grid-column: 1 / -1; }

        label { color: #e3e9e5; font-size: 12px; font-weight: 700; }

        input, select {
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

        input:focus, select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 4px rgba(168, 85, 247, .10);
        }

        input::placeholder { color: #6f7a73; }

        .hint {
            margin: 0;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }

        .password-wrap { position: relative; }
        .password-wrap input { padding-right: 72px; }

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

        /* ===== PASSWORD STRENGTH ===== */
        .pw-meter { display: flex; align-items: center; gap: 10px; margin-top: 2px; }

        .pw-bars { display: flex; gap: 4px; flex: 1; }

        .pw-bars span {
            flex: 1;
            height: 5px;
            border-radius: 99px;
            background: rgba(255, 255, 255, .12);
            transition: background .25s;
        }

        .pw-meter[data-level="1"] span:nth-child(-n+1) { background: #fb7185; }
        .pw-meter[data-level="2"] span:nth-child(-n+2) { background: #f59e0b; }
        .pw-meter[data-level="3"] span:nth-child(-n+3) { background: #22c55e; }

        .pw-level { min-width: 78px; text-align: right; font-size: 11px; font-weight: 800; color: var(--muted); }
        .pw-meter[data-level="1"] .pw-level { color: #fb7185; }
        .pw-meter[data-level="2"] .pw-level { color: #f59e0b; }
        .pw-meter[data-level="3"] .pw-level { color: #22c55e; }

        .pw-checks {
            list-style: none;
            margin: 8px 0 0;
            padding: 0;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 4px 12px;
        }

        .pw-checks li {
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .pw-checks li::before { content: '○ '; }

        .pw-checks li.met { color: #86efac; }
        .pw-checks li.met::before { content: '✓ '; }

        /* ===== PHOTO UPLOAD ===== */
        .photo-actions { display: flex; gap: 8px; flex-wrap: wrap; }

        .photo-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 0 14px;
            border: 1px solid rgba(168, 85, 247, .35);
            border-radius: 9px;
            background: rgba(168, 85, 247, .08);
            color: #cfe6ff;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .photo-btn:hover { background: rgba(168, 85, 247, .18); }

        .photo-name { margin: 0; color: var(--muted); font-size: 11px; word-break: break-all; }
        .photo-name.has-photo { color: #86efac; }

        .photo-preview {
            width: 100%;
            max-height: 150px;
            object-fit: cover;
            border-radius: 10px;
            border: 1px solid var(--border);
            margin-top: 8px;
        }

        .photo-preview[hidden] { display: none; }

        .verify-note {
            margin-top: 14px;
            padding: 12px 14px;
            border: 1px solid rgba(168, 85, 247, .22);
            border-radius: 10px;
            background: rgba(168, 85, 247, .06);
            color: #c7d9e8;
            font-size: 11px;
            line-height: 1.65;
        }

        /* ===== FLOATING ALERT MESSAGES (always visible) ===== */
        .form-message {
            position: fixed;
            top: max(14px, env(safe-area-inset-top, 0px));
            left: 50%;
            transform: translateX(-50%);
            z-index: 10000;
            display: none;
            width: min(92vw, 620px);
            max-height: min(72vh, 540px);
            overflow-y: auto;
            margin: 0;
            padding: 16px 48px 16px 18px;
            border-radius: 14px;
            font-size: 13px;
            line-height: 1.6;
            white-space: normal;
            box-shadow: 0 18px 55px rgba(0, 0, 0, .6);
            animation: ns-alert-in .22s ease-out;
        }

        .form-message[hidden] { display: none !important; }

        @keyframes ns-alert-in {
            from { opacity: 0; transform: translate(-50%, -14px); }
            to   { opacity: 1; transform: translate(-50%, 0); }
        }

        .form-message.error {
            display: block;
            border: 1px solid rgba(251, 113, 133, .55);
            background: #2a1018;
            color: #ffe4e8;
            text-align: left;
        }

        .form-message.error strong,
        .form-message.success strong {
            display: block;
            margin-bottom: 8px;
            padding-right: 8px;
            font-size: 15px;
            line-height: 1.35;
        }

        .form-message.error strong { color: #fecdd3; }

        .form-message.error .rejection-list {
            margin: 8px 0 8px;
            padding-left: 20px;
        }

        .form-message.error .rejection-list li {
            margin: 5px 0;
            line-height: 1.5;
        }

        .form-message.error small {
            display: block;
            margin-top: 8px;
            color: #fecdd3;
            opacity: .9;
        }

        .form-message.success {
            display: block;
            border: 1px solid rgba(34, 197, 94, .55);
            background: #0c2417;
            color: #d6ffe4;
            text-align: left;
        }

        .form-message.success strong { color: #86efac; }

        .form-message .alert-close {
            position: absolute;
            top: 8px;
            right: 8px;
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid rgba(255, 255, 255, .22);
            border-radius: 50%;
            background: rgba(0, 0, 0, .25);
            color: inherit;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
            transition: background .2s ease, border-color .2s ease;
        }

        .form-message .alert-close:hover {
            background: rgba(255, 255, 255, .14);
            border-color: rgba(255, 255, 255, .4);
        }

        .form-message .alert-body { display: block; }

        /* ===== SUBMIT / LINK ===== */
        .submit-btn {
            width: 100%;
            padding: 14px;
            margin-top: 24px;
            border: none;
            border-radius: 12px;
            background: #a855f7;
            color: #000;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-weight: 800;
            font-size: .95rem;
            cursor: pointer;
            transition: .3s;
        }

        .submit-btn:hover { background: #6fb0ff; transform: translateY(-2px); box-shadow: 0 5px 20px rgba(168, 85, 247, .3); }
        .submit-btn:disabled { opacity: .65; cursor: wait; transform: none; box-shadow: none; }

        .login-link { margin: 18px 0 0; color: var(--muted); font-size: 12px; text-align: center; }
        .login-link a { color: var(--green); font-weight: 800; text-decoration: none; }
        .login-link a:hover { text-decoration: underline; }

        @media (max-width: 560px) {
            body {
                padding: calc(18px + env(safe-area-inset-top, 0px))
                        calc(10px + env(safe-area-inset-right, 0px))
                        calc(18px + env(safe-area-inset-bottom, 0px))
                        calc(10px + env(safe-area-inset-left, 0px));
                align-items: flex-start;
                background-attachment: scroll;
            }
            .register-card { margin: 8px 0; padding: 65px 18px 24px; border-radius: 17px; }
            .back-btn { top: 15px; left: 15px; width: 37px; height: 37px; font-size: 21px; }
            .brand { font-size: 26px; }
            .subtitle { font-size: 12px; margin-bottom: 20px; }
            .form-grid, .pw-checks { grid-template-columns: 1fr; }
            .field.full { grid-column: auto; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { transition-duration: .01ms !important; animation-duration: .01ms !important; }
        }
    </style>

    <link rel="stylesheet" href="../assets/auth-theme.css">
    <script>try{if(localStorage.getItem("notesphere-theme")==="light")document.documentElement.setAttribute("data-theme","light")}catch(e){}</script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body>

<div class="ns-top-loader" id="topLoader" hidden>
    <div class="ns-top-loader-track"><div class="ns-top-loader-bar"></div></div>
    <div class="ns-top-loader-label" id="topLoaderLabel">Validating your ID…</div>
</div>

<!-- Floating alerts live outside .register-card so backdrop-filter cannot trap them -->
<div class="form-message error" id="formError" role="alert" aria-live="assertive" hidden></div>
<div class="form-message success" id="formSuccess" role="status" aria-live="polite" hidden></div>

<main class="register-card">

    <button type="button" class="back-btn" id="backButton" aria-label="Go back" title="Go back"></button>

    <div class="brand">NoteSphere</div>

    <p class="subtitle">Create your student account to access and share academic learning materials.</p>

    <form id="registerForm" method="POST" action="" autocomplete="on" enctype="multipart/form-data" novalidate>

        <h2 class="section-title">Personal Information</h2>

        <div class="form-grid">
            <div class="field full">
                <label for="full_name">Full Name (as printed on your CDM ID)</label>
                <input type="text" id="full_name" name="full_name" maxlength="150"
                       placeholder="e.g. Juan Dela Cruz"
                       value="<?= safeOutput($fullName) ?>"
                       autocomplete="name" required>
                <p class="hint">Type your complete name exactly as it appears on your CDM ID. The AI will compare it to the printed name on the ID.</p>
            </div>

            <div class="field">
                <label for="institute">Institute</label>
                <select id="institute" name="institute" required>
                    <option value="">Select Institute</option>
                    <?php foreach ($allowedInstitutes as $item): ?>
                        <option value="<?= safeOutput($item) ?>"
                            <?= $institute === $item ? 'selected' : '' ?>
                        ><?= safeOutput($item) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="email">School Email Address</label>
                <input type="email" id="email" name="email" maxlength="255"
                       placeholder="Enter your email address"
                       value="<?= safeOutput($email) ?>"
                       autocomplete="email" required>
                <p class="hint">A six-digit verification code will be sent to this email.</p>
            </div>
        </div>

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
                <input type="file" id="id_front" name="id_front"
                       accept="image/jpeg,image/png,image/webp" hidden>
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
                <input type="file" id="id_back" name="id_back"
                       accept="image/jpeg,image/png,image/webp" hidden>
                <p class="photo-name" id="id_back_name">No photo selected</p>
                <img class="photo-preview" id="id_back_preview" alt="ID back preview" hidden>
            </div>
        </div>

        <p class="hint" style="margin-top:12px;">
            Take clear, uncropped photos of both sides of your CDM ID. Your printed name, institute, and school details must match what you entered.
        </p>

        <div class="verify-note">
            <strong>AI verification required.</strong>
            We compare both sides against the official CDM ID reference (front design/format, school logo, printed student name and institute, plus the CDM President name and signature on the back). If anything does not match, the exact reason is shown here on this page.
        </div>

        <h2 class="section-title">Account Security</h2>

        <div class="form-grid">
            <div class="field">
                <label for="password">Password</label>
                <div class="password-wrap">
                    <input type="password" id="password" name="password"
                           minlength="8" placeholder="Create a strong password"
                           autocomplete="new-password" required>
                    <button class="toggle-password" type="button" data-target="password"
                            aria-label="Show password">Show</button>
                </div>
                <div class="pw-meter" id="pwMeter" data-level="0">
                    <div class="pw-bars"><span></span><span></span><span></span></div>
                    <span class="pw-level" id="pwLevel">Too weak</span>
                </div>
                <ul class="pw-checks" id="pwChecks">
                    <li data-check="length">At least 8 characters</li>
                    <li data-check="upper">One uppercase letter (A&ndash;Z)</li>
                    <li data-check="lower">One lowercase letter (a&ndash;z)</li>
                    <li data-check="number">One number (0&ndash;9)</li>
                    <li data-check="special">Special character (recommended)</li>
                </ul>
            </div>

            <div class="field">
                <label for="confirm_password">Confirm Password</label>
                <div class="password-wrap">
                    <input type="password" id="confirm_password" name="confirm_password"
                           minlength="8" placeholder="Re-enter password"
                           autocomplete="new-password" required>
                    <button class="toggle-password" type="button" data-target="confirm_password"
                            aria-label="Show password">Show</button>
                </div>
                <p class="hint" id="confirmHint">Re-type the same password.</p>
            </div>
        </div>

        <button type="submit" class="submit-btn" id="submitBtn">CREATE ACCOUNT</button>

        <p class="login-link">Already have an account? <a href="login.php">Log in</a></p>

    </form>
</main>

<script>
(function () {
    'use strict';

    const form = document.getElementById('registerForm');
    const submitBtn = document.getElementById('submitBtn');
    const topLoader = document.getElementById('topLoader');
    const topLoaderLabel = document.getElementById('topLoaderLabel');
    const formError = document.getElementById('formError');
    const formSuccess = document.getElementById('formSuccess');
    const passwordInput = document.getElementById('password');
    const confirmInput = document.getElementById('confirm_password');
    const confirmHint = document.getElementById('confirmHint');
    const pwMeter = document.getElementById('pwMeter');
    const pwLevel = document.getElementById('pwLevel');
    const pwChecks = document.querySelectorAll('#pwChecks li');

    /* ---------- messaging ---------- */
    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (char) {
            return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[char];
        });
    }

    function hideAlert(el) {
        if (!el) return;
        el.hidden = true;
        el.innerHTML = '';
    }

    function renderAlert(el, title, bodyHtml) {
        if (!el) return;

        el.innerHTML =
            '<button type="button" class="alert-close" aria-label="Close message">&times;</button>' +
            (title ? '<strong>' + escapeHtml(title) + '</strong>' : '') +
            '<div class="alert-body">' + bodyHtml + '</div>';

        el.hidden = false;
        el.scrollTop = 0;

        const closeBtn = el.querySelector('.alert-close');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                hideAlert(el);
            });
        }
    }

    function showError(message) {
        hideAlert(formSuccess);
        renderAlert(
            formError,
            '',
            escapeHtml(message).replace(/\n/g, '<br>')
        );
    }

    function showSuccess(email) {
        hideAlert(formError);
        renderAlert(
            formSuccess,
            'Verification code sent!',
            'We sent a six-digit code to <b>' + escapeHtml(email) + '</b>.' +
            '<br>Redirecting you to the OTP verification page…'
        );
        submitBtn.disabled = true;
        submitBtn.textContent = 'REDIRECTING…';
    }

    function showRejection(title, reasons) {
        hideAlert(formSuccess);

        const items = (Array.isArray(reasons) ? reasons : [])
            .map(function (reason) { return String(reason).trim(); })
            .filter(Boolean);

        let body = '';

        if (items.length > 0) {
            body += '<ul class="rejection-list">' +
                items.map(function (reason) {
                    return '<li>' + escapeHtml(reason) + '</li>';
                }).join('') +
                '</ul>';
        }

        body += '<small>Please correct the item(s) above, then upload clear photos of your CDM ID again.</small>';

        renderAlert(formError, title || 'ID Validation Failed', body);
    }

    function clearMessages() {
        hideAlert(formError);
        hideAlert(formSuccess);
    }

    /* ---------- loading bar ---------- */
    function showLoading() {
        topLoaderLabel.textContent = 'Validating your ID…';
        topLoader.hidden = false;
        submitBtn.disabled = true;
        submitBtn.textContent = 'PLEASE WAIT…';
    }

    function hideLoading() {
        topLoader.hidden = true;
        submitBtn.disabled = false;
        submitBtn.textContent = 'CREATE ACCOUNT';
    }

    /* ---------- password strength ---------- */
    function passwordState(value) {
        return {
            length: value.length >= 8,
            upper: /[A-Z]/.test(value),
            lower: /[a-z]/.test(value),
            number: /[0-9]/.test(value),
            special: /[^A-Za-z0-9]/.test(value)
        };
    }

    function updatePasswordMeter() {
        const state = passwordState(passwordInput.value);
        const core = [state.length, state.upper, state.lower, state.number];
        const coreCount = core.filter(Boolean).length;
        const score = coreCount + (state.special ? 1 : 0);

        let level = 1;
        let label = 'Weak';

        if (valueIsEmpty()) {
            level = 0;
            label = 'Too weak';
        } else if (score >= 5) {
            level = 3;
            label = 'Strong';
        } else if (score >= 3) {
            level = 2;
            label = 'Fair';
        }

        pwMeter.setAttribute('data-level', String(level));
        pwLevel.textContent = label;

        pwChecks.forEach(function (item) {
            const key = item.getAttribute('data-check');
            item.classList.toggle('met', Boolean(state[key]));
        });

        const missing = [];
        if (!state.length) missing.push('8 characters');
        if (!state.upper) missing.push('uppercase');
        if (!state.lower) missing.push('lowercase');
        if (!state.number) missing.push('a number');

        if (missing.length > 0) {
            confirmHint.textContent = 'Add: ' + missing.join(', ') + '.';
            confirmHint.style.color = '#fb7185';
        } else {
            confirmHint.textContent = state.special
                ? 'Strong password. Confirm it below.'
                : 'Good. Add a special character for extra strength.';
            confirmHint.style.color = '#86efac';
        }

        function valueIsEmpty() {
            return passwordInput.value.length === 0;
        }
    }

    passwordInput.addEventListener('input', updatePasswordMeter);
    updatePasswordMeter();

    /* ---------- show / hide password ---------- */
    document.querySelectorAll('.toggle-password').forEach(function (button) {
        button.addEventListener('click', function () {
            const target = document.getElementById(this.dataset.target);
            const showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';
            this.textContent = showing ? 'Show' : 'Hide';
            this.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
        });
    });

    /* ---------- ID photo: choose or take (local compression only) ---------- */
    function setupIdPhoto(inputId, cameraId, nameId, previewId) {
        const main = document.getElementById(inputId);
        const camera = document.getElementById(cameraId);
        const nameEl = document.getElementById(nameId);
        const preview = document.getElementById(previewId);

        if (!main || !camera) return;

        function compressPhoto(file, done) {
            if (!file || file.type.indexOf('image/') !== 0 || typeof Image === 'undefined') {
                done(file);
                return;
            }

            const url = URL.createObjectURL(file);
            const image = new Image();

            image.onload = function () {
                const maxSide = 900;
                const scale = Math.min(1, maxSide / Math.max(image.width, image.height));
                const width = Math.max(1, Math.round(image.width * scale));
                const height = Math.max(1, Math.round(image.height * scale));
                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;
                canvas.getContext('2d').drawImage(image, 0, 0, width, height);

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
                }, 'image/jpeg', 0.72);
            };

            image.onerror = function () {
                URL.revokeObjectURL(url);
                done(file);
            };

            image.src = url;
        }

        function showPhoto(file) {
            if (!file) return;

            if (nameEl) nameEl.textContent = 'Preparing photo…';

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
            });
        }

        main.addEventListener('change', function () { showPhoto(main.files[0]); });
        camera.addEventListener('change', function () {
            showPhoto(camera.files[0]);
            camera.value = '';
        });
    }

    setupIdPhoto('id_front', 'id_front_camera', 'id_front_name', 'id_front_preview');
    setupIdPhoto('id_back', 'id_back_camera', 'id_back_name', 'id_back_preview');

    /* ---------- back ---------- */
    document.getElementById('backButton').addEventListener('click', function () {
        if (!submitBtn.disabled) {
            window.location.href = '../website/index.php';
        }
    });

    /* ---------- submit ---------- */
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        clearMessages();

        const fullName = document.getElementById('full_name').value.trim();
        const institute = document.getElementById('institute').value;
        const email = document.getElementById('email').value.trim();
        const idFront = document.getElementById('id_front');
        const idBack = document.getElementById('id_back');
        const password = passwordInput.value;

        if (!fullName || fullName.split(/\s+/).filter(Boolean).length < 2) {
            showError('Please enter your complete full name (first name and last name) as printed on your CDM ID.');
            return;
        }
        if (!institute) {
            showError('Please select your institute.');
            return;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            showError('Please enter a valid email address.');
            return;
        }
        if (!idFront.files.length || !idBack.files.length) {
            showError('Please choose or take photos of both sides of your CDM ID.');
            return;
        }

        const state = passwordState(password);
        const missing = [];
        if (!state.length) missing.push('at least 8 characters');
        if (!state.upper) missing.push('an uppercase letter');
        if (!state.lower) missing.push('a lowercase letter');
        if (!state.number) missing.push('a number');

        if (missing.length > 0) {
            showError('Please make your password stronger: ' + missing.join(', ') + '.');
            return;
        }
        if (password !== confirmInput.value) {
            showError('The passwords you entered do not match.');
            return;
        }

        showLoading();

        try {
            const data = new FormData(form);
            data.append('ajax', '1');

            const response = await fetch(window.location.href, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            let result;
            try {
                result = await response.json();
            } catch (parseError) {
                throw new Error('The server returned an unexpected response.');
            }

            hideLoading();

            if (!response.ok || !result.ok) {
                const errorMessage = result.message || 'Registration failed. Please try again.';
                const reasons = Array.isArray(result.reasons) ? result.reasons : [];

                if (reasons.length > 0) {
                    showRejection(
                        result.title || 'ID Validation Failed',
                        reasons
                    );
                } else {
                    showError(errorMessage);
                }

                return;
            }

            showSuccess(email);
            window.setTimeout(function () {
                window.location.replace('verify_otp.php');
            }, 1200);

        } catch (error) {
            hideLoading();
            // Show the error message which includes AI validation reasons
            const errorMsg = error && error.message ? error.message : 'We could not complete registration. Please check your connection and try again.';
            showError(errorMsg);
        }
    });

    <?php if ($error !== '' && !registerIsAjax()): ?>
    showError(<?= json_encode(
        $error,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) ?>);
    <?php endif; ?>
})();
</script>
    <script src="../assets/auth-theme.js" defer></script>
</body>
</html>
