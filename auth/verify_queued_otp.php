<?php
/**
 * NoteSphere - finish registration after the admin approved a queued ID.
 * The verification link (with a one-time token) is emailed by the admin.
 */
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/pending_registrations.php';

/** @var PDO $conn */

$token = trim((string) ($_REQUEST['token'] ?? ''));
$error = '';
$verified = false;

$row = $token !== '' && preg_match('/^[a-f0-9]{48}$/i', $token)
    ? ns_pending_get_by_token($conn, $token)
    : null;

if ($row === null) {
    $error = 'This verification link is invalid or has expired. Please contact the administrator.';
} elseif ((string) $row['status'] === 'verified') {
    $verified = true;
} elseif ((string) $row['status'] !== 'approved') {
    $error = 'Your ID is still under admin review. A verification code will be emailed to you once it is approved.';
} elseif ((int) ($row['otp_attempts'] ?? 0) >= 5) {
    $error = 'Too many incorrect attempts. Please ask the administrator to send a new code.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $result = ns_pending_verify_otp(
        $conn,
        $token,
        (string) ($_POST['otp_code'] ?? '')
    );

    if ($result['ok']) {
        $verified = true;
    } else {
        $error = (string) ($result['error'] ?? 'Verification failed. Please try again.');
    }
}

function queuedSafe(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#070b0a">
    <title>Complete Registration | NoteSphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root{--bg:#070b0a;--card:#101716;--line:#22302c;--text:#f4fbf7;--muted:#9bb3a9;--accent:#c1d300;--danger:#ff6b6b}
        *{box-sizing:border-box}
        body{min-height:100vh;margin:0;display:flex;align-items:center;justify-content:center;padding:24px;background:radial-gradient(circle at top,#12201b,var(--bg) 60%);color:var(--text);font-family:'Plus Jakarta Sans',sans-serif}
        .card{width:100%;max-width:480px;padding:32px;border:1px solid var(--line);border-radius:24px;background:var(--card);box-shadow:0 20px 50px rgba(0,0,0,.45)}
        h1{font-size:1.6rem;color:var(--accent);margin-bottom:10px}
        p{color:var(--muted);font-size:.9rem;line-height:1.6;margin-bottom:18px}
        label{display:block;font-size:.78rem;font-weight:800;margin-bottom:8px;letter-spacing:.06em;text-transform:uppercase}
        input[type=text]{width:100%;padding:16px;border:1px solid var(--line);border-radius:12px;background:#0a100e;color:var(--text);font-family:inherit;font-size:1.6rem;letter-spacing:.4em;text-align:center}
        input[type=text]:focus{outline:none;border-color:var(--accent)}
        button{width:100%;margin-top:18px;padding:14px;border:0;border-radius:12px;background:var(--accent);color:#0a0a0a;font-family:inherit;font-weight:800;font-size:.95rem;cursor:pointer}
        a{color:var(--accent);font-weight:800;text-decoration:none}
        .note{margin-top:18px;font-size:.78rem}
        .ok{color:#2ecc71}
    </style>
    <link rel="stylesheet" href="../assets/auth-theme.css">
    <script>try{if(localStorage.getItem("notesphere-theme")==="light")document.documentElement.setAttribute("data-theme","light")}catch(e){}</script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
<a class="btn-back-fixed" href="login.php" aria-label="Close" title="Close">
    <span class="back-circle"></span>
</a>
<div class="card">
    <?php if ($verified): ?>
        <h1>Registration complete</h1>
        <p class="ok">Your email was verified and your NoteSphere account has been created.</p>
        <p>You can now log in using the email and password you registered with.</p>
        <a href="login.php">Go to login &rarr;</a>

    <?php elseif ($error !== '' && $row === null): ?>
        <h1>Invalid link</h1>
        <p><?= queuedSafe($error) ?></p>
        <a href="register.php">Back to registration &rarr;</a>

    <?php elseif ($error !== ''): ?>
        <h1>Verification</h1>
        <p><?= queuedSafe($error) ?></p>
        <p class="note">Need a new code? Ask the administrator to resend it from the ID Approvals page.</p>

    <?php else: ?>
        <h1>Verify your email</h1>
        <p>
            Your ID was approved by an admin. Enter the 6-digit code sent to
            <strong><?= queuedSafe((string) $row['email']) ?></strong>.
            The code expires after 10 minutes.
        </p>

        <form method="POST">
            <input type="hidden" name="token" value="<?= queuedSafe($token) ?>">
            <label for="otp_code">Verification code</label>
            <input type="text" id="otp_code" name="otp_code"
                   inputmode="numeric" autocomplete="one-time-code"
                   maxlength="6" required autofocus>
            <button type="submit">Complete registration</button>
        </form>

        <p class="note">Did not receive a code? Ask the administrator to resend it.</p>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
    <script>
    Swal.fire({
        icon: 'error',
        title: 'Verification issue',
        text: <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
        confirmButtonText: 'OK'
    });
    </script>
    <?php endif; ?>
</div>
<script src="../assets/auth-theme.js" defer></script>
</body>
</html>
