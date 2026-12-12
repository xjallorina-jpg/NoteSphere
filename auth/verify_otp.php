<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */

$error = '';

/* =========================================================
   HELPERS
========================================================= */

function otpLog(string $message): void
{
    error_log('[NoteSphere OTP Verification] ' . $message);
}

function otpSafeOutput(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

/* =========================================================
   CHECK TEMPORARY REGISTRATION SESSION
========================================================= */

if (
    !isset($_SESSION['verify_user']) ||
    $_SESSION['verify_user'] !== true ||
    !isset($_SESSION['temp_user']) ||
    !is_array($_SESSION['temp_user'])
) {
    header('Location: register.php');
    exit;
}

/* =========================================================
   VERIFY OTP
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $enteredOtp = trim((string) ($_POST['otp_code'] ?? ''));

    $userData = $_SESSION['temp_user'];

    $sessionOtp = trim(
        (string) ($userData['otp_code'] ?? '')
    );

    $otpCreatedAt = (int) (
        $userData['otp_created_at'] ?? 0
    );

    $otpLifetime = 600; // 10 minutes
    $maxAttempts = 5;

    $attempts = (int) (
        $_SESSION['otp_attempts'] ?? 0
    );

    /* -----------------------------------------
       1. OTP EXPIRATION
    ----------------------------------------- */

    if (
        $otpCreatedAt <= 0 ||
        (time() - $otpCreatedAt) > $otpLifetime
    ) {
        unset(
            $_SESSION['verify_user'],
            $_SESSION['temp_user'],
            $_SESSION['verify_email'],
            $_SESSION['otp_attempts']
        );

        $error =
            'Your verification code has expired. Please register again to receive a new code.';

    /* -----------------------------------------
       2. OTP FORMAT
    ----------------------------------------- */

    } elseif (!preg_match('/^[0-9]{6}$/', $enteredOtp)) {
        $error = 'Please enter the complete 6-digit verification code.';

    /* -----------------------------------------
       3. LIMIT OTP ATTEMPTS
    ----------------------------------------- */

    } elseif ($attempts >= $maxAttempts) {
        unset(
            $_SESSION['verify_user'],
            $_SESSION['temp_user'],
            $_SESSION['verify_email'],
            $_SESSION['otp_attempts']
        );

        $error =
            'You have exceeded the maximum number of verification attempts. Please register again.';

    /* -----------------------------------------
       4. COMPARE OTP
    ----------------------------------------- */

    } elseif (
        $sessionOtp === '' ||
        !hash_equals($sessionOtp, $enteredOtp)
    ) {
        $attempts++;
        $_SESSION['otp_attempts'] = $attempts;

        $remainingAttempts = max(
            0,
            $maxAttempts - $attempts
        );

        if ($remainingAttempts === 0) {
            unset(
                $_SESSION['verify_user'],
                $_SESSION['temp_user'],
                $_SESSION['verify_email'],
                $_SESSION['otp_attempts']
            );

            $error =
                'You have exceeded the maximum number of verification attempts. Please register again.';
        } else {
            $error =
                'Invalid verification code. You have ' .
                $remainingAttempts .
                ' attempt(s) remaining.';
        }

    } else {
        /* =====================================
           OTP IS CORRECT
        ===================================== */

        $fullName = trim(
            (string) ($userData['full_name'] ?? '')
        );

        $email = strtolower(
            trim((string) ($userData['email'] ?? ''))
        );

        $institute = strtoupper(
            trim((string) ($userData['institute'] ?? ''))
        );

        // The registration page already hashes the password.
        $passwordHash = (string) (
            $userData['password'] ?? ''
        );

        $role = 'student';

        /* -----------------------------------------
           5. VALIDATE TEMPORARY REGISTRATION DATA
        ----------------------------------------- */

        $allowedInstitutes = ['ICS', 'IBE', 'ITE'];

        $validData =
            $fullName !== '' &&
            strlen($fullName) <= 150 &&
            filter_var($email, FILTER_VALIDATE_EMAIL) &&
            strlen($email) <= 255 &&
            in_array($institute, $allowedInstitutes, true) &&
            $passwordHash !== '' &&
            strlen($passwordHash) >= 20;

        if (!$validData) {
            unset(
                $_SESSION['verify_user'],
                $_SESSION['temp_user'],
                $_SESSION['verify_email'],
                $_SESSION['otp_attempts']
            );

            $error =
                'Your temporary registration information is invalid or incomplete. Please register again.';

        } else {
            /* -----------------------------------------
               CREATE ACCOUNT
            ----------------------------------------- */

            try {
                    if ($conn->inTransaction()) {
                        throw new RuntimeException(
                            'An unexpected database transaction is already active.'
                        );
                    }

                    $conn->beginTransaction();

                    /* No maximum registered-user capacity is imposed. */

                    /* Check whether email already exists. */

                    $emailStmt = $conn->prepare(
                        'SELECT user_id
                         FROM users
                         WHERE email = :email
                         LIMIT 1'
                    );

                    $emailStmt->execute([
                        ':email' => $email
                    ]);

                    if ($emailStmt->fetch(PDO::FETCH_ASSOC)) {
                        $conn->rollBack();

                        $error =
                            'This email address is already registered. Please log in or use another email address.';

                    } else {
                        /*
                         * Insert account only after successful
                         * OTP verification and validation.
                         */
                            $insertStmt = $conn->prepare(
                                'INSERT INTO users (
                                    full_name,
                                    email,
                                    institute,
                                    password,
                                    role
                                ) VALUES (
                                    :full_name,
                                    :email,
                                    :institute,
                                    :password,
                                    :role
                                )'
                            );

                            $insertStmt->execute([
                                ':full_name' => $fullName,
                                ':email' => $email,
                                ':institute' => $institute,
                                ':password' => $passwordHash,
                                ':role' => $role
                            ]);

                            $conn->commit();

                            /*
                             * Send a welcome email informing the user
                             * that their account has been created.
                             */
                            try {
                                require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/Exception.php';
                                require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/PHPMailer.php';
                                require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/SMTP.php';

                                $mailConfigPath = __DIR__ . '/../includes/mail_config.php';

                                if (is_file($mailConfigPath)) {
                                    $mailConfig = require $mailConfigPath;

                                    if (is_array($mailConfig)) {
                                        $mailUsername = trim(
                                            (string) ($mailConfig['username'] ?? '')
                                        );

                                        $appPassword = preg_replace(
                                            '/\s+/',
                                            '',
                                            trim((string) ($mailConfig['app_password'] ?? ''))
                                        );

                                        if (
                                            $mailUsername !== '' &&
                                            $appPassword !== '' &&
                                            filter_var($mailUsername, FILTER_VALIDATE_EMAIL)
                                        ) {
                                            $loginScheme = !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
                                                ? strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO'])
                                                : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
                                            $loginBasePath = rtrim(dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
                                            $loginUrl = $loginScheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $loginBasePath . '/auth/login.php';

                                            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

                                            $mail->isSMTP();
                                            $mail->Host = 'smtp.gmail.com';
                                            $mail->SMTPAuth = true;
                                            $mail->Username = $mailUsername;
                                            $mail->Password = $appPassword;
                                            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                                            $mail->Port = 587;
                                            $mail->CharSet = 'UTF-8';

                                            $mail->setFrom($mailUsername, 'NoteSphere');
                                            $mail->addAddress($email, $fullName);

                                            $mail->isHTML(true);
                                            $mail->Subject = 'Welcome to NoteSphere';

                                            $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');

                                            $mail->Body = '
                                                <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#222;">
                                                    <h2 style="color:#10b981;">Welcome to NoteSphere!</h2>
                                                    <p>Dear ' . $safeName . ',</p>
                                                    <p>
                                                        Greetings! Since you are enrolled at CDM, you have been
                                                        added to the NoteSphere system. Your account has been
                                                        successfully created and is now ready for use.
                                                    </p>
                                                    <p>
                                                        You may access the system by clicking the link below:
                                                    </p>
                                                    <p>
                                                        <a href="' . $loginUrl . '" style="color:#10b981;font-weight:bold;">
                                                            Access NoteSphere
                                                        </a>
                                                    </p>
                                                    <p>
                                                        If you did not expect this email, please disregard it.
                                                    </p>
                                                    <p>
                                                        Sincerely,<br>
                                                        <strong>The NoteSphere Team</strong>
                                                    </p>
                                                </div>
                                            ';

                                            $mail->AltBody =
                                                "Dear {$fullName},\n\n" .
                                                "Greetings! Since you are enrolled at CDM, you have been added to the NoteSphere system. " .
                                                "Your account has been successfully created and is now ready for use.\n\n" .
                                                "Access the system here: {$loginUrl}\n\n" .
                                                "Sincerely,\nThe NoteSphere Team";

                                            $mail->send();
                                        }
                                    }
                                }
                            } catch (Throwable $mailError) {
                                otpLog('Welcome email error: ' . $mailError->getMessage());
                            }

                            /*
                             * Clear registration data and regenerate
                             * the session ID after account creation.
                             */
                            unset(
                                $_SESSION['verify_user'],
                                $_SESSION['temp_user'],
                                $_SESSION['verify_email'],
                                $_SESSION['otp_attempts']
                            );

                            session_regenerate_id(true);

                            /*
                             * Account created. Go straight to sign-in —
                             * no confirmation popup is needed.
                             */
                            $_SESSION['account_created_notice'] =
                                'Your account was created. You can now log in.';
                            session_write_close();
                            header('Location: login.php');
                            exit;
                        }

                } catch (PDOException $e) {
                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }

                    $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
                    $driverCode = (int) ($e->errorInfo[1] ?? 0);

                    if (
                        $sqlState === '23000' &&
                        $driverCode === 1062
                    ) {
                        $error =
                            'This email address is already registered. Please log in instead.';
                    } else {
                        otpLog(
                            'Database error: ' . $e->getMessage() .
                            ' | SQLSTATE: ' . $sqlState
                        );

                        $error =
                            'We could not create your account because of a database error. Please check the server error log.';
                    }

                } catch (Throwable $e) {
                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }

                    otpLog(
                        'System error: ' . get_class($e) .
                        ' - ' . $e->getMessage() .
                        ' | File: ' . $e->getFile() .
                        ' | Line: ' . $e->getLine()
                    );

                    $error =
                        'A system error occurred while creating your account. Please check the server error log.';
                }
        }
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

    <title>Email Verification | NoteSphere</title>

    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html {
            min-height: 100%;
        }

        body {
            min-height: 100vh;
            min-height: 100dvh;
            padding: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Plus Jakarta Sans', sans-serif;
            color: #f4f7f5;
            background:
                linear-gradient(
                    rgba(3, 7, 5, .72),
                    rgba(3, 7, 5, .88)
                ),
                url('../assets/login.jpg') center / cover no-repeat fixed,
                #070b0a;
        }

        .card {
            width: 100%;
            max-width: 420px;
            padding: 40px 30px;
            border: 1px solid rgba(57, 255, 20, .2);
            border-radius: 22px;
            background: rgba(17, 24, 21, .97);
            box-shadow: 0 20px 50px rgba(0, 0, 0, .5);
            text-align: center;
        }

        .brand {
            margin-bottom: 9px;
            color: #a855f7;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
        }

        h1 {
            margin-bottom: 10px;
            color: #f4f7f5;
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .subtitle {
            margin-bottom: 25px;
            color: #a0aaa4;
            font-size: 13px;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .subtitle strong {
            color: #d9e5dc;
            font-weight: 700;
        }

        form {
            display: flex;
            flex-direction: column;
            width: 100%;
        }

        .input-group {
            margin-bottom: 17px;
            width: 100%;
        }

        input {
            width: 100%;
            min-height: 58px;
            padding: 14px 12px;
            border: 1px solid rgba(255, 255, 255, .12);
            border-radius: 12px;
            outline: none;
            background: #090e0b;
            color: #f4f7f5;
            font-family: inherit;
            font-size: 25px;
            font-weight: 700;
            text-align: center;
            letter-spacing: 10px;
            transition: border-color .2s, box-shadow .2s;
        }

        input::placeholder {
            color: #4b574f;
            opacity: 1;
        }

        input:focus {
            border-color: #a855f7;
            box-shadow: 0 0 0 4px rgba(57, 255, 20, .09);
        }

        .hint {
            margin: 0 0 20px;
            color: #849087;
            font-size: 11px;
            line-height: 1.7;
        }

        .submit-btn {
            width: 100%;
            min-height: 49px;
            padding: 13px 16px;
            border: 1px solid transparent;
            border-radius: 11px;
            background: #a855f7;
            color: #061006;
            cursor: pointer;
            font-family: inherit;
            font-size: 13px;
            font-weight: 800;
            letter-spacing: .5px;
            transition: background .2s, transform .2s, box-shadow .2s;
        }

        .submit-btn:hover {
            background: #c084fc;
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(57, 255, 20, .14);
        }

        .submit-btn:disabled {
            cursor: wait;
            opacity: .65;
            transform: none;
            box-shadow: none;
        }

        .alert {
            width: 100%;
            margin-bottom: 18px;
            padding: 12px 13px;
            border: 1px solid rgba(251, 113, 133, .24);
            border-radius: 10px;
            background: rgba(251, 113, 133, .08);
            color: #fda4af;
            font-size: 12px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        /* ===== TOP LOADING BAR ===== */
        .otp-top-loader {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 5px;
            z-index: 9999;
            overflow: hidden;
            background: rgba(168, 85, 247, .15);
        }

        .otp-top-loader[hidden] { display: none !important; }

        .otp-top-loader span {
            display: block;
            width: 40%;
            height: 100%;
            border-radius: 0 6px 6px 0;
            background: linear-gradient(90deg, #a855f7, #f0abfc, #a855f7);
            box-shadow: 0 0 18px rgba(168, 85, 247, .7);
            animation: otp-slide 1.1s ease-in-out infinite;
        }

        @keyframes otp-slide {
            0%   { transform: translateX(-110%); }
            100% { transform: translateX(260%); }
        }

        .back-link {
            display: inline-block;
            margin-top: 22px;
            color: #a0aaa4;
            font-size: 12px;
            text-decoration: none;
            transition: color .2s;
        }

        .back-link:hover {
            color: #a855f7;
        }

        @media (max-width: 480px) {
            body {
                padding: 14px;
                background-attachment: scroll;
            }

            .card {
                padding: 32px 20px;
                border-radius: 18px;
            }

            h1 {
                font-size: 23px;
            }

            .subtitle {
                font-size: 12px;
            }

            input {
                min-height: 55px;
                font-size: 23px;
                letter-spacing: 8px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                transition-duration: .01ms !important;
            }
        }
    </style>
    <link rel="stylesheet" href="../assets/auth-theme.css">
    <script>try{if(localStorage.getItem("notesphere-theme")==="light")document.documentElement.setAttribute("data-theme","light")}catch(e){}</script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>

<body>
    <div class="otp-top-loader" id="otpLoader" hidden><span></span></div>

    <main class="card">
        <div class="brand">NoteSphere</div>

        <h1>Verify Your Email</h1>

        <p class="subtitle">
            Enter the six-digit verification code sent to
            <?php
            $verificationEmail = (string) (
                $_SESSION['verify_email'] ?? ''
            );
            ?>
            <strong><?= otpSafeOutput($verificationEmail) ?></strong>
        </p>

        <?php if ($error !== ''): ?>
            <div class="alert" role="alert">
                <?= otpSafeOutput($error) ?>
            </div>
        <?php endif; ?>
        <div class="alert" id="otpClientError" role="alert" hidden></div>

        <form
            method="POST"
            id="otpForm"
            autocomplete="on"
        >
            <div class="input-group">
                <input
                    type="text"
                    id="otp_code"
                    name="otp_code"
                    maxlength="6"
                    minlength="6"
                    pattern="[0-9]{6}"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    placeholder="------"
                    aria-label="Six-digit verification code"
                    aria-describedby="otpHint"
                    required
                    autofocus
                >
            </div>

            <p class="hint" id="otpHint">
                The code is valid for 10 minutes. You have up to
                five verification attempts.
            </p>

            <button
                type="submit"
                class="submit-btn"
                id="verifyBtn"
            >
                VERIFY EMAIL
            </button>
        </form>

        <a class="btn-back-fixed" href="register.php" aria-label="Back to registration" title="Back to registration">
            <span class="back-circle"></span>
        </a>
    </main>

    <script>
        const otpInput = document.getElementById('otp_code');
        const otpForm = document.getElementById('otpForm');
        const verifyBtn = document.getElementById('verifyBtn');
        const otpLoader = document.getElementById('otpLoader');
        const otpClientError = document.getElementById('otpClientError');

        // Keep only digits and limit the value to six characters.
        otpInput.addEventListener('input', function () {
            this.value = this.value
                .replace(/[^0-9]/g, '')
                .slice(0, 6);
        });

        otpForm.addEventListener('submit', function (event) {
            const value = otpInput.value.trim();

            if (!/^[0-9]{6}$/.test(value)) {
                event.preventDefault();
                otpClientError.textContent =
                    'Please enter all six digits of your verification code.';
                otpClientError.hidden = false;
                otpInput.focus();
                return;
            }

            // Inline feedback only — no confirmation popup to dismiss.
            otpClientError.hidden = true;
            otpLoader.hidden = false;
            verifyBtn.disabled = true;
            verifyBtn.textContent = 'VERIFYING...';
        });
    </script>
    <script src="../assets/auth-theme.js" defer></script>
</body>
</html>

