<?php
/**
 * NoteSphere System Evaluation Questionnaire (student / professor / admin).
 */
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('NOTESPHERESESSID');
    session_start();
}

require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/survey.php';

/** @var PDO $conn */

$role = strtolower(trim((string) ($_SESSION['role'] ?? '')));

if (
    !isset($_SESSION['user_id']) ||
    !in_array($role, ['student', 'professor', 'admin'], true)
) {
    header('Location: ../auth/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$questions = ns_survey_questions_for_role($role);

if (empty($_SESSION['survey_csrf'])) {
    $_SESSION['survey_csrf'] = bin2hex(random_bytes(32));
}

$surveyCsrf = (string) $_SESSION['survey_csrf'];

$notice = '';
$noticeType = 'success';

if (isset($_SESSION['survey_flash'])) {
    $notice = (string) $_SESSION['survey_flash']['message'];
    $noticeType = (string) $_SESSION['survey_flash']['type'];
    unset($_SESSION['survey_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $postedDevice = trim((string) ($_POST['device'] ?? ''));
    $postedInternet = trim((string) ($_POST['internet'] ?? ''));

    if (!hash_equals($surveyCsrf, $postedToken)) {
        $_SESSION['survey_flash'] = [
            'message' => 'Your session verification failed. Please reload the page and try again.',
            'type' => 'error'
        ];

        header('Location: survey.php');
        exit;
    }

    $result = ns_survey_submit(
        $conn,
        $userId,
        $role,
        $postedDevice,
        $postedInternet,
        is_array($_POST['answer'] ?? null) ? $_POST['answer'] : []
    );

    $_SESSION['survey_flash'] = [
        'message' => $result['ok']
            ? 'Thank you! Your evaluation has been recorded.'
            : $result['error'],
        'type' => $result['ok'] ? 'success' : 'error'
    ];

    header('Location: survey.php');
    exit;
}

$closed = !ns_survey_enabled($conn);
$eligibility = $closed
    ? ['ok' => false, 'error' => 'The survey is currently closed by the administrator.']
    : ns_survey_check_eligibility($conn, $userId, $role);

$surveyCounts = ns_survey_counts($conn);
$surveyLimits = ns_survey_limits($conn);

function sv($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Evaluation | NoteSphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;padding:78px 16px 60px}
        .wrap{max-width:980px;margin:0 auto}
        .page-head{margin-bottom:22px;padding-right:56px}
        .eyebrow{display:inline-block;margin-bottom:9px;padding:5px 12px;border:1px solid rgba(160,107,255,.32);border-radius:999px;background:rgba(160,107,255,.1);color:var(--muted-strong);font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
        .eyebrow::before{content:'';display:inline-block;width:7px;height:7px;margin-right:8px;border-radius:50%;background:var(--pink);box-shadow:0 0 0 4px rgba(255,110,180,.14)}
        h1{margin:0 0 10px;font-size:clamp(1.7rem,4vw,2.3rem);line-height:1.25;letter-spacing:-.045em;background:var(--gradient)!important;-webkit-background-clip:text!important;background-clip:text!important;color:transparent!important}
        h2{margin:0 0 14px;font-size:1.05rem;color:var(--text)}
        .lead{color:var(--muted);font-size:.86rem;line-height:1.75;margin:0 0 18px}
        .card{padding:24px;margin-bottom:18px;border:1px solid var(--line)!important;border-radius:20px!important;background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.1),transparent 55%),var(--card)!important;box-shadow:var(--shadow)!important;backdrop-filter:blur(14px)}
        .badge{display:inline-block;padding:6px 12px;border:1px solid rgba(160,107,255,.35);border-radius:999px;background:rgba(160,107,255,.12);color:var(--violet);font-size:.72rem;font-weight:800}
        .scale{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin:16px 0 8px}
        .scale span{padding:10px 4px;border:1px solid var(--line);border-radius:10px;background:rgba(255,255,255,.03);text-align:center;font-size:.72rem;color:var(--muted)}
        .scale strong{display:block;margin-bottom:3px;color:var(--violet);font-size:1.1rem}
        .meta-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
        label.field{display:block;font-size:.74rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--muted)}
        select{width:100%;margin-top:8px;padding:12px;border:1px solid var(--line);border-radius:10px;background:var(--panel-solid);color:var(--text);font-family:inherit;font-size:.84rem}
        select:focus{outline:none;border-color:var(--violet)!important;box-shadow:0 0 0 3px var(--neon-glow)!important}
        table{width:100%;border-collapse:collapse;font-size:.86rem}
        th,td{padding:13px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top;line-height:1.6}
        th{color:var(--violet);font-size:.7rem;text-transform:uppercase;letter-spacing:.07em}
        td.tl{color:var(--muted);font-size:.76rem}
        .rate-cell{white-space:nowrap;text-align:center}
        .rate-cell label{display:inline-grid;place-items:center;width:32px;height:32px;margin:0 2px;border:1px solid var(--line);border-radius:9px;background:rgba(255,255,255,.03);cursor:pointer;font-weight:800;transition:.2s}
        .rate-cell label:hover{border-color:var(--violet);background:var(--neon-glow)}
        .rate-cell input{position:absolute;opacity:0;pointer-events:none}
        .rate-cell input:checked+span{display:grid;place-items:center;width:100%;height:100%;border-radius:9px;background:var(--gradient)!important;color:#160a24}
        button.submit{margin-top:22px;padding:14px 28px;border:0;border-radius:11px;background:var(--gradient)!important;color:#160a24!important;font-family:inherit;font-weight:800;cursor:pointer;box-shadow:0 12px 30px var(--glow)}
        a{color:var(--violet);font-weight:800;text-decoration:none}
        .empty{color:var(--muted);line-height:1.7}
        .sv-close{position:fixed;top:18px;right:20px;z-index:50;width:42px;height:42px;display:grid;place-items:center;border:1px solid var(--line);border-radius:50%;background:var(--panel-solid);color:var(--text);box-shadow:var(--shadow);transition:.2s}
        .sv-close:hover{border-color:var(--violet);color:var(--violet);transform:scale(1.05)}
        .sv-close svg{width:20px;height:20px;stroke:currentColor;stroke-width:2;fill:none}
        @media(max-width:760px){
            body{padding:70px 12px 50px}
            .page-head{padding-right:0}
            .sv-close{top:12px;right:12px;width:38px;height:38px}
            .meta-grid{grid-template-columns:1fr}
            .scale{grid-template-columns:repeat(5,minmax(0,1fr));gap:4px}
            .scale span{font-size:.58rem;padding:8px 2px}
            .scale strong{font-size:.95rem}
            table,thead,tbody,tr,td{display:block;width:100%}
            thead{display:none}
            tr{padding:14px 0;border-bottom:1px solid var(--line)}
            td{border:0;padding:4px 0}
            .rate-cell{text-align:left;margin-top:8px}
            .rate-cell label{width:38px;height:38px}
            .card{padding:18px}
        }
    </style>
</head>
<body>
<a class="sv-close" href="../portal.php" aria-label="Close" title="Close">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"></path></svg>
</a>

<div class="wrap">
    <div class="page-head">
        <span class="eyebrow">Student Workspace</span>
        <h1>NoteSphere System Evaluation Questionnaire</h1>
    </div>
    <p class="lead">
        Read each statement carefully and select your level of agreement using the 5-point scale.
        Your responses help us improve NoteSphere.
    </p>

    <div class="card">
        <span class="badge"><?= sv(ucfirst($role)) ?> &middot; <?= sv((string) ($_SESSION['full_name'] ?? '')) ?></span>
        <p class="lead" style="margin:12px 0 0;">
            <?= sv((int) $surveyCounts[$role]) ?> of <?= sv((int) $surveyLimits[$role]) ?>
            <?= sv($role) ?> responses recorded.
        </p>
    </div>

    <?php if ($closed): ?>
        <div class="card">
            <h2>Survey closed</h2>
            <p class="empty">The administrator has turned off the survey. Please check back later.</p>
        </div>
    <?php elseif (!$eligibility['ok']): ?>
        <div class="card">
            <h2>Thank you</h2>
            <p class="empty"><?= sv($eligibility['error']) ?></p>
        </div>
    <?php else: ?>
        <form method="POST" action="survey.php">
            <input type="hidden" name="csrf_token" value="<?= sv($surveyCsrf) ?>">
            <div class="card">
                <h2>Demographic Profile</h2>
                <div class="meta-grid">
                    <div>
                        <label class="field">Role</label>
                        <select disabled><option><?= sv(ucfirst($role)) ?></option></select>
                    </div>
                    <div>
                        <label class="field" for="device">Device Used</label>
                        <select id="device" name="device">
                            <option value="">Select...</option>
                            <option value="Desktop">Desktop</option>
                            <option value="Laptop">Laptop</option>
                            <option value="Mobile">Mobile</option>
                        </select>
                    </div>
                    <div>
                        <label class="field" for="internet">Internet Connection</label>
                        <select id="internet" name="internet">
                            <option value="">Select...</option>
                            <option value="Stable">Stable</option>
                            <option value="Unstable">Unstable</option>
                        </select>
                    </div>
                </div>

                <div class="scale">
                    <span><strong>5</strong>Strongly Agree</span>
                    <span><strong>4</strong>Agree</span>
                    <span><strong>3</strong>Neither</span>
                    <span><strong>2</strong>Disagree</span>
                    <span><strong>1</strong>Strongly Disagree</span>
                </div>
            </div>

            <?php
            $currentSection = '';
            $lastInSection = [];

            foreach ($questions as $num => $question) {
                $lastInSection[$question['section']] = (int) $num;
            }

            foreach ($questions as $num => $question):
                if ($question['section'] !== $currentSection):
                    $currentSection = $question['section'];
                    ?>
                    <div class="card">
                        <h2><?= sv($currentSection . '. ' . $NS_SURVEY_SECTIONS[$currentSection]['title']) ?></h2>
                        <table>
                            <thead>
                                <tr><th style="width:55%;">Statement</th><th class="rate-cell">5 4 3 2 1</th></tr>
                            </thead>
                            <tbody>
                    <?php endif; ?>
                                <tr>
                                    <td>
                                        <strong><?= sv($num) ?>. <?= sv($question['en']) ?></strong>
                                        <div class="tl"><?= sv($question['tl']) ?></div>
                                    </td>
                                    <td class="rate-cell">
                                        <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                                            <label>
                                                <input type="radio" name="answer[<?= (int) $num ?>]" value="<?= $rating ?>">
                                                <span><?= $rating ?></span>
                                            </label>
                                        <?php endfor; ?>
                                    </td>
                                </tr>
                    <?php if ($num === ($lastInSection[$currentSection] ?? -1)): ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
            <?php endforeach; ?>
            ?>

            <button class="submit" type="submit">Submit Evaluation</button>
        </form>
    <?php endif; ?>
</div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.querySelector('form[action="survey.php"]');
            if (!form) {
                return;
            }

            function collectSurveyState() {
                var groups = {};
                var inputs = form.querySelectorAll('input[name^="answer["]');
                for (var i = 0; i < inputs.length; i++) {
                    var input = inputs[i];
                    if (!input.name || input.type !== 'radio') {
                        continue;
                    }
                    var key = input.name;
                    if (!Object.prototype.hasOwnProperty.call(groups, key)) {
                        groups[key] = { num: parseInt(key.replace('answer[', '').replace(']', ''), 10), checked: false };
                    }
                    if (input.checked) {
                        groups[key].checked = true;
                    }
                }

                var missingItems = [];
                Object.keys(groups).forEach(function (key) {
                    if (!groups[key].checked) {
                        missingItems.push(groups[key].num);
                    }
                });

                var device = form.querySelector('select[name="device"]');
                var internet = form.querySelector('select[name="internet"]');
                var missingFields = [];
                if (device && (!device.value || !device.value.trim())) {
                    missingFields.push('Device Used');
                }
                if (internet && (!internet.value || !internet.value.trim())) {
                    missingFields.push('Internet Connection');
                }

                return { missingItems: missingItems.sort(function (a, b) { return a - b; }), missingFields: missingFields };
            }

            form.addEventListener('submit', function (event) {
                var state = collectSurveyState();
                if (state.missingItems.length > 0 || state.missingFields.length > 0) {
                    event.preventDefault();
                    var text = 'Kailangan mong sagutin lahat ng survey items bago mag-submit.';
                    if (state.missingFields.length > 0) {
                        text += ' Kailangan mong pumili ng ' + state.missingFields.join(' at ') + '.';
                    }
                    if (state.missingItems.length > 0) {
                        text += ' Kailangan mong sagutin ang mga item na hindi mo nakumpirma: #' + state.missingItems.join(', #');
                    }
                    Swal.fire({
                        icon: 'error',
                        title: 'Kulang ang mga Sagot',
                        text: text,
                        confirmButtonText: 'OK'
                    });
                    return;
                }
            });
        });
    </script>

<?php if ($notice !== ''): ?>
<script>
Swal.fire({
    icon: <?= $noticeType === 'error' ? "'error'" : "'success'" ?>,
    title: <?= $noticeType === 'error' ? "'Notice'" : "'Thank you'" ?>,
    text: <?= json_encode($notice, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
    confirmButtonText: 'OK'
});
</script>
<?php endif; ?>
</body>
</html>
