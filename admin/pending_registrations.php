<?php
/**
 * NoteSphere - manual ID review queue.
 *
 * Registrations land here for administrator approval, with Gemini's
 * assessment shown to assist review. Approving sends the student a one-time
 * code; no account exists until that code is verified.
 */
session_name('NOTESPHERESESSID');
session_start();

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/pending_registrations.php';
require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/Exception.php';
require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/PHPMailer.php';
require_once __DIR__ . '/../includes/PHPMailer-master/PHPMailer-master/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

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

$flash = ['ok' => true, 'message' => ''];

function pendingVerificationUrl(string $token): string
{
    $scheme = !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        ? strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO'])
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
    $basePath = rtrim(dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');

    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
        . $basePath . '/auth/verify_queued_otp.php?token=' . rawurlencode($token);
}

function pendingSendOtpMail(string $email, string $fullName, string $otp, string $link): array
{
    $configPath = __DIR__ . '/../includes/mail_config.php';

    if (!is_file($configPath)) {
        return ['ok' => false, 'error' => 'Mail configuration is missing.'];
    }

    $config = require $configPath;
    $username = trim((string) ($config['username'] ?? ''));
    $password = preg_replace('/\s+/', '', trim((string) ($config['app_password'] ?? '')));

    if (
        $username === '' || $password === '' ||
        $password === 'ILAGAY_DITO_ANG_BAGO_MONG_GMAIL_APP_PASSWORD' ||
        !filter_var($username, FILTER_VALIDATE_EMAIL)
    ) {
        return ['ok' => false, 'error' => 'Gmail credentials are not configured.'];
    }

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($username, 'NoteSphere');
        $mail->addAddress($email, $fullName);
        $mail->isHTML(true);
        $mail->Subject = 'NoteSphere - Verify your registration';

        $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
        $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
        $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

        $mail->Body =
            '<div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#222;">'
            . '<h2 style="color:#10b981;">Your ID was approved</h2>'
            . '<p>Hello ' . $safeName . ',</p>'
            . '<p>Your CDM student ID has been reviewed and approved. '
            . 'Use the code below to finish your registration.</p>'
            . '<div style="padding:18px;text-align:center;background:#f3f4f6;border-radius:10px;">'
            . '<span style="font-size:32px;font-weight:bold;letter-spacing:8px;color:#111827;">'
            . $safeOtp . '</span></div>'
            . '<p><a href="' . $safeLink . '" style="color:#10b981;font-weight:bold;">'
            . 'Complete your verification</a></p>'
            . '<p>This code expires in 10 minutes and must not be shared with anyone.</p>'
            . '<p>Thank you,<br><strong>NoteSphere Team</strong></p></div>';

        $mail->AltBody =
            "Hello {$fullName},\n\nYour CDM student ID was approved. "
            . "Your verification code is: {$otp}\n"
            . "Complete your verification here: {$link}\n\n"
            . "This code expires in 10 minutes.\n\nThe NoteSphere Team";

        $mail->send();

        return ['ok' => true];
    } catch (Throwable $error) {
        error_log('NoteSphere queued OTP email: ' . $error->getMessage());
        return ['ok' => false, 'error' => 'Email could not be sent: ' . $error->getMessage()];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        $flash = ['ok' => false, 'message' => 'Invalid security token. Please reload the page.'];
    } else {
        $queueId = (int) ($_POST['queue_id'] ?? 0);
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'approve') {
            $result = ns_pending_approve($conn, $queueId);

            if (!$result['ok']) {
                $flash = ['ok' => false, 'message' => (string) $result['error']];
            } else {
                $link = pendingVerificationUrl((string) $result['token']);
                $mailResult = pendingSendOtpMail(
                    (string) $result['email'],
                    (string) $result['full_name'],
                    (string) $result['otp'],
                    $link
                );

                $flash = $mailResult['ok']
                    ? [
                        'ok' => true,
                        'message' => 'Approved. A verification code was emailed to '
                            . (string) $result['email'] . '.'
                    ]
                    : [
                        'ok' => false,
                        'message' => 'Approved, but the email failed: '
                            . (string) $mailResult['error']
                            . ' Verification code: ' . (string) $result['otp']
                    ];
            }
        } elseif ($action === 'reject') {
            $note = trim((string) ($_POST['admin_note'] ?? ''));

            if ($note === '') {
                $note = 'ID did not match the CDM student ID example after manual review.';
            }

            $flash = ns_pending_reject($conn, $queueId, $note)
                ? ['ok' => true, 'message' => 'Registration rejected.']
                : ['ok' => false, 'message' => 'Could not reject this request. It may have been processed already.'];
        } else {
            $flash = ['ok' => false, 'message' => 'Unknown action.'];
        }
    }
}

$filter = (string) ($_GET['filter'] ?? 'pending');

if (!in_array($filter, ['pending', 'approved', 'rejected', 'verified', 'all'], true)) {
    $filter = 'pending';
}

$allRows = ns_pending_list($conn);
$rows = $allRows;

if ($filter !== 'all') {
    $rows = array_values(array_filter(
        $rows,
        static fn (array $row): bool => (string) $row['status'] === $filter
    ));
}

function pendingCount(array $rows, string $status): int
{
    return count(array_filter(
        $rows,
        static fn (array $row): bool => (string) $row['status'] === $status
    ));
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ID Approvals | NoteSphere</title>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root{--bg:#080713;--text:#f8f6ff;--muted:#a7a2c3;--line:rgba(255,255,255,.12);--panel:rgba(255,255,255,.04);--accent:#a06bff;--green:#2ecc71;--red:#ff6b6b;--amber:#ffc107}
        *{box-sizing:border-box;margin:0;padding:0}
        body{min-height:100vh;background:var(--bg);color:var(--text);font-family:'Plus Jakarta Sans',sans-serif;padding:32px 20px}
        .wrap{max-width:1200px;margin:0 auto}
        h1{font-size:2rem;letter-spacing:-.04em;margin-bottom:8px}
        .lead{color:var(--muted);font-size:.9rem;margin-bottom:24px;line-height:1.6}
        .card{padding:24px;margin-bottom:20px;border:1px solid var(--line);border-radius:20px;background:var(--panel)}
        .filters{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:20px}
        .filters a{padding:9px 16px;border:1px solid var(--line);border-radius:999px;color:var(--muted);text-decoration:none;font-size:.8rem;font-weight:700}
        .filters a.active{border-color:var(--accent);color:#fff;background:rgba(160,107,255,.18)}
        .item{border-top:1px solid var(--line);padding:20px 0}
        .item:first-of-type{border-top:0}
        .item-head{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:12px}
        .item-head strong{font-size:1rem}
        .meta{color:var(--muted);font-size:.8rem;margin:4px 0;line-height:1.6;word-break:break-word}
        .reason{color:var(--amber)}
        .badge{padding:5px 11px;border-radius:999px;border:1px solid var(--line);font-size:.72rem;font-weight:800;text-transform:uppercase}
        .badge.pending{color:var(--amber);border-color:rgba(255,193,7,.5)}
        .badge.approved{color:var(--green);border-color:rgba(46,204,113,.5)}
        .badge.rejected{color:var(--red);border-color:rgba(255,107,107,.5)}
        .badge.verified{color:#4cc9ff;border-color:rgba(76,201,255,.5)}
        .photos{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:16px 0}
        .photo{border:1px solid var(--line);border-radius:14px;padding:10px;background:rgba(0,0,0,.25)}
        .photo span{display:block;color:var(--muted);font-size:.74rem;margin-bottom:8px;font-weight:700}
        .photo a{display:block}
        .photo img{width:100%;height:260px;object-fit:contain;border-radius:8px;background:#111;display:block}
        .actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
        button,input[type=text]{font-family:inherit;font-size:.84rem}
        button{padding:11px 18px;border:0;border-radius:11px;background:var(--accent);color:#fff;font-weight:800;cursor:pointer}
        button.reject{background:transparent;border:1px solid var(--red);color:var(--red)}
        button.resend{background:transparent;border:1px solid var(--line);color:var(--text)}
        input[type=text]{padding:11px 14px;border:1px solid var(--line);border-radius:11px;background:rgba(255,255,255,.05);color:var(--text);min-width:220px;flex:1}
        .empty{color:var(--muted);font-size:.9rem;padding:18px 0}
        .linkbox{width:100%;margin-top:10px;font-size:.72rem}
        a.back{color:var(--accent);text-decoration:none;font-size:.82rem;font-weight:700}
        @media(max-width:700px){.photos{grid-template-columns:1fr}.photo img{height:220px}}
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
<div class="wrap">
    <h1>ID Approvals</h1>
    <p class="lead">
        Registration requests are held here for admin approval.
        Review the submitted ID, AI notes, and reference examples, then approve or reject.
        <strong>No verification code is sent until you approve.</strong>
    </p>

    <a href="admin_dashboard.php" class="btn-back-fixed" aria-label="Back to Admin Dashboard" title="Back to Admin Dashboard">
        <div class="back-circle"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg></div>
    </a>

    <?php if ($flash['message'] !== ''): ?>
        <div class="card"><p class="meta <?= $flash['ok'] ? '' : 'reason' ?>">
            <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
        </p></div>
    <?php endif; ?>

    <div class="card">
        <nav class="filters">
            <a href="?filter=pending" class="<?= $filter === 'pending' ? 'active' : '' ?>">
                Pending (<?= pendingCount($allRows, 'pending') ?>)
            </a>
            <a href="?filter=approved" class="<?= $filter === 'approved' ? 'active' : '' ?>">Approved</a>
            <a href="?filter=rejected" class="<?= $filter === 'rejected' ? 'active' : '' ?>">Rejected</a>
            <a href="?filter=verified" class="<?= $filter === 'verified' ? 'active' : '' ?>">Verified</a>
            <a href="?filter=all" class="<?= $filter === 'all' ? 'active' : '' ?>">All</a>
        </nav>

        <?php if (count($rows) === 0): ?>
            <p class="empty">No registration requests in this category.</p>
        <?php endif; ?>

        <?php foreach ($rows as $row): ?>
            <?php
                $rowId = (int) $row['id'];
                $status = (string) $row['status'];
                $frontUrl = ns_media_url((string) $row['id_front_path']);
                $backUrl = ns_media_url((string) $row['id_back_path']);
                $verifyLink = pendingVerificationUrl((string) $row['queue_token']);
            ?>
            <article class="item">
                <div class="item-head">
                    <strong>#<?= $rowId ?> &mdash;
                        <?= htmlspecialchars((string) $row['full_name'], ENT_QUOTES, 'UTF-8') ?>
                    </strong>
                    <span class="badge <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>

                <p class="meta">
                    <?= htmlspecialchars((string) $row['email'], ENT_QUOTES, 'UTF-8') ?>
                    &middot; <?= htmlspecialchars((string) $row['course'], ENT_QUOTES, 'UTF-8') ?>
                    &middot; <?= htmlspecialchars((string) $row['year_level'], ENT_QUOTES, 'UTF-8') ?>
                    &middot; <?= htmlspecialchars((string) $row['section'], ENT_QUOTES, 'UTF-8') ?>
                    &middot; Subjects: <?= htmlspecialchars((string) $row['enrolled_subjects'], ENT_QUOTES, 'UTF-8') ?>
                </p>
                <p class="meta reason">
                    AI note: <?= htmlspecialchars((string) ($row['ai_reason'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                </p>
                <?php if ((string) ($row['admin_note'] ?? '') !== ''): ?>
                    <p class="meta">Admin note: <?= htmlspecialchars((string) $row['admin_note'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <p class="meta">Submitted: <?= htmlspecialchars((string) $row['created_at'], ENT_QUOTES, 'UTF-8') ?></p>

                <div class="photos">
                    <div class="photo">
                        <span>FRONT (submitted)</span>
                        <a href="<?= htmlspecialchars($frontUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            <img src="<?= htmlspecialchars($frontUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Submitted front of ID">
                        </a>
                    </div>
                    <div class="photo">
                        <span>BACK (submitted)</span>
                        <a href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            <img src="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Submitted back of ID">
                        </a>
                    </div>
                </div>

                <div class="photos reference-photos" aria-label="Reference CDM ID examples">
                    <div class="photo">
                        <span>FRONT (reference example)</span>
                        <a href="../assets/id-small.jpg" target="_blank" rel="noopener">
                            <img src="../assets/id-small.jpg" alt="Official front ID reference example">
                        </a>
                    </div>
                    <div class="photo">
                        <span>BACK (reference example)</span>
                        <a href="../assets/id2-small.jpg" target="_blank" rel="noopener">
                            <img src="../assets/id2-small.jpg" alt="Official back ID reference example">
                        </a>
                    </div>
                </div>

                <div class="actions">
                    <form method="POST" class="confirm-form"
                          data-title="Approve this ID?"
                          data-text="A 6-digit verification code will be emailed to the student."
                          data-icon="question">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="queue_id" value="<?= $rowId ?>">
                        <input type="hidden" name="action" value="approve">
                        <button type="submit">
                            <?= $status === 'approved' ? 'Resend code' : 'Approve &amp; send code' ?>
                        </button>
                    </form>

                    <?php if (in_array($status, ['pending', 'approved'], true)): ?>
                        <form method="POST" class="confirm-form"
                              data-title="Reject this registration?"
                              data-text="The student will not receive a verification code."
                              data-icon="warning">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="queue_id" value="<?= $rowId ?>">
                            <input type="hidden" name="action" value="reject">
                            <input type="text" name="admin_note" placeholder="Reason (optional)" maxlength="255">
                            <button type="submit" class="reject">Reject</button>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'approved'): ?>
                        <input class="linkbox" type="text" readonly
                               value="<?= htmlspecialchars($verifyLink, ENT_QUOTES, 'UTF-8') ?>"
                               onclick="this.select()">
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</div>

<script>
document.querySelectorAll('.confirm-form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        event.preventDefault();

        Swal.fire({
            icon: form.dataset.icon || 'question',
            title: form.dataset.title || 'Confirm',
            text: form.dataset.text || '',
            showCancelButton: true,
            confirmButtonText: 'Yes, continue',
            cancelButtonText: 'Cancel',
            reverseButtons: true
        }).then(function (result) {
            if (result.isConfirmed) {
                form.submit();
            }
        });
    });
});

<?php if ($flash['message'] !== ''): ?>
Swal.fire({
    icon: <?= $flash['ok'] ? "'success'" : "'error'" ?>,
    title: <?= $flash['ok'] ? "'Done'" : "'Notice'" ?>,
    text: <?= json_encode($flash['message'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    confirmButtonText: 'OK'
});
<?php endif; ?>
</script>
</body>
</html>
