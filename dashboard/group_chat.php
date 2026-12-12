<?php
session_name('NOTESPHERESESSID');
session_start();
require_once __DIR__ . '/../includes/db_config.php';
if (!isset($_SESSION['user_id'])) { header("Location: ../auth/login.php"); exit(); }
require_once __DIR__ . '/../includes/db_config.php';
$pdo = $conn;
$uid = (int)$_SESSION['user_id'];
// List groups
$groups = $pdo->prepare("SELECT g.* FROM chat_groups g JOIN chat_group_members m ON m.group_id=g.id WHERE m.user_id=?");
$groups->execute([$uid]);
$groups = $groups->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html><html><head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8"><meta charset="UTF-8"><title>Group Chat</title>    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
    <script src="../assets/offline-guard.js"></script>
</head><body>
<a href="student_home.php" class="back-btn" title="Back to Dashboard" aria-label="Back to Dashboard">Back</a>
<h1>Group Chat</h1>
<?php foreach ($groups as $g): ?>
  <div><a href="group_chat_view.php?group_id=<?= (int)$g['id'] ?>"><?= htmlspecialchars($g['name']) ?></a></div>
<?php endforeach; ?>
    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body></html>

