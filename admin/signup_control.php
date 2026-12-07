<?php
/**
 * NoteSphere - Admin sign-up control and ID validation alerts.
 */
session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/signup_settings.php';

/** @var PDO $conn */

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header('Location: ../auth/login.php');
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $token)) {
        $message = 'Invalid security token. Please reload the page.';
    } else {
        ns_set_signup_enabled($conn, isset($_POST['signup_enabled']));
        $message = isset($_POST['signup_enabled'])
            ? 'Sign-up is now OPEN.'
            : 'Sign-up is now CLOSED. New students can no longer register.';
    }
}

$signupOpen = ns_signup_enabled($conn);

$alerts = [];
try {
    $alerts = $conn->query(
        "SELECT `notification_id`, `title`, `message`, `created_at`, `is_read`
         FROM `notifications`
         WHERE `type` IN ('id_validation_failed', 'content_review', 'id_review', 'content_published')
         ORDER BY `created_at` DESC
         LIMIT 20"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    $message = 'Could not load ID alerts: ' . $error->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#080713">
    <title>Sign-up Control | NoteSphere</title>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{--bg:#080713;--text:#f8f6ff;--muted:#a7a2c3;--line:rgba(255,255,255,.12);--panel:rgba(255,255,255,.04);--gradient:linear-gradient(105deg,#ff6eb4,#a06bff,#4cc9ff)}
        *{box-sizing:border-box;margin:0;padding:0}
        body{min-height:100vh;background:var(--bg);color:var(--text);font-family:'Plus Jakarta Sans',sans-serif;padding:32px 20px}
        .wrap{max-width:880px;margin:0 auto}
        h1{font-size:2rem;letter-spacing:-.04em;margin-bottom:8px}
        .lead{color:var(--muted);font-size:.9rem;margin-bottom:28px}
        .card{padding:26px;margin-bottom:20px;border:1px solid var(--line);border-radius:20px;background:var(--panel)}
        .status{display:inline-block;margin-bottom:16px;padding:6px 12px;border:1px solid var(--line);border-radius:999px;font-size:.74rem;font-weight:800}
        .status.open{border-color:rgba(76,201,255,.5);color:#4cc9ff}
        .status.closed{border-color:rgba(255,110,180,.5);color:#ff6eb4}
        button{padding:12px 20px;border:0;border-radius:11px;background:var(--gradient);color:#160a24;font-family:inherit;font-weight:800;cursor:pointer}
        button.closed{background:transparent;border:1px solid var(--line);color:var(--text)}
        .msg{margin-top:14px;color:#4cc9ff;font-size:.84rem}
        .alert{padding:14px 0;border-bottom:1px solid var(--line)}
        .alert:last-child{border-bottom:0}
        .alert strong{font-size:.9rem}
        .alert p{color:var(--muted);font-size:.82rem;margin:4px 0}
        .alert time{color:var(--muted);font-size:.72rem}
        .empty{color:var(--muted);font-size:.86rem}
        a{color:#a06bff;text-decoration:none}
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
<div class="wrap">
    <h1>Sign-up Control</h1>
    <p class="lead">Open or close public registration. Invalid CDM ID attempts appear below.</p>

    <section class="card">
        <span class="status <?= $signupOpen ? 'open' : 'closed' ?>">
            <?= $signupOpen ? 'SIGN-UP OPEN' : 'SIGN-UP CLOSED' ?>
        </span>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <?php if ($signupOpen): ?>
                <button type="submit" name="signup_closed" value="1" class="closed">Close sign-up</button>
            <?php else: ?>
                <button type="submit" name="signup_enabled" value="1">Open sign-up</button>
            <?php endif; ?>
        </form>

        <?php if ($message !== ''): ?>
            <p class="msg"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2 style="font-size:1.1rem;margin-bottom:12px;">ID &amp; Content Review Alerts</h2>
        <?php if (count($alerts) === 0): ?>
            <p class="empty">No invalid ID submissions yet.</p>
        <?php else: ?>
            <?php foreach ($alerts as $alert): ?>
                <div class="alert">
                    <strong><?= htmlspecialchars($alert['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <p><?= htmlspecialchars($alert['message'], ENT_QUOTES, 'UTF-8') ?></p>
                    <time><?= htmlspecialchars($alert['created_at'], ENT_QUOTES, 'UTF-8') ?></time>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <p><a href="admin_landing.php" class="back-btn" title="Back to admin portal" aria-label="Back to admin portal">← Back to admin portal</a></p>
</div>
</body>
</html>
