<?php
session_name('NOTESPHERESESSID');
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/db_config.php';
if (!isset($_SESSION['user_id'])) { header('Location: ../auth/login.php'); exit; }
require_once __DIR__ . '/../includes/db_config.php';
$pdo = $conn;
$note_id = isset($_GET['note_id']) ? (int)$_GET['note_id'] : 0;
if ($note_id <= 0) { echo 'Invalid note.'; exit; }
$stmt = $pdo->prepare("SELECT n.id, n.title, n.description, n.file_path, n.institute, n.status, u.full_name AS uploader FROM notes n LEFT JOIN users u ON n.user_id = u.user_id WHERE n.id = ? LIMIT 1");
$stmt->execute([$note_id]);
$note = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$note) { echo 'Note not found.'; exit; }
$attStmt = $pdo->prepare("SELECT file_path, original_name FROM note_attachments WHERE note_id = ? ORDER BY id ASC");
$attStmt->execute([$note_id]);
$attachments = $attStmt->fetchAll(PDO::FETCH_ASSOC);
$images = [];
foreach ($attachments as $a) {
    $ext = strtolower(pathinfo($a['file_path'], PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg','jpeg','png','gif','webp'])) $images[] = $a;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8"><meta charset="UTF-8"><title><?=htmlspecialchars($note['title'])?></title>
<style>
body{font-family:sans-serif;padding:20px;background:#111;color:#fff;}
.gallery{position:relative;max-width:600px;margin:20px auto;}
.gallery img{width:100%;border-radius:12px;}
.pdf-frame{max-width:820px;margin:16px auto;border:1px solid #2a2a2a;border-radius:12px;overflow:hidden;background:#0a0a0a;}
.pdf-frame iframe{display:block;width:100%;height:72vh;min-height:420px;border:0;background:#fff;}
.file-link{margin:10px 0;}
@media (max-width:600px){.pdf-frame iframe{height:65vh;min-height:320px;}}
.nav{position:absolute;top:50%;transform:translateY(-50%);background:rgba(0,0,0,.6);color:#fff;border:none;padding:10px 14px;font-size:24px;cursor:pointer;border-radius:8px;}
.prev{left:10px;} .next{right:10px;}
.thumbs{display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;}
.thumbs img{width:60px;height:60px;object-fit:cover;border-radius:6px;cursor:pointer;border:2px solid transparent;}
.thumbs img.active{border-color:#a855f7;}
</style>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body style="position:relative;">
<?php
$backInstitute = strtoupper(trim((string)($note['institute'] ?? '')));
$backHref = in_array($backInstitute, ['ICS', 'IBE', 'ITE'], true)
    ? 'view_notes_institutes.php?institute=' . $backInstitute
    : 'view_notes_institutes.php';
?>
<a href="<?=htmlspecialchars($backHref)?>" class="back-btn" style="position:fixed;top:calc(12px + env(safe-area-inset-top,0px));right:calc(12px + env(safe-area-inset-right,0px));z-index:1000;" title="Back to Notes" aria-label="Back to Notes">&times;</a>
<h1><?=htmlspecialchars($note['title'])?></h1>
<p><?=htmlspecialchars($note['description'] ?? '')?></p>
<p>Institute: <?=htmlspecialchars($note['institute'] ?? '')?></p>
<p>Uploader: <?=htmlspecialchars($note['uploader'] ?? '')?></p>
<?php
$filePath = (string) ($note['file_path'] ?? '');
$fileUrl  = $filePath !== '' ? ns_media_url($filePath) : '';
$filePathOnly = parse_url($filePath, PHP_URL_PATH);
$ext = strtolower(pathinfo($filePathOnly ?: $filePath, PATHINFO_EXTENSION));
$isImageFile = in_array($ext, ['jpg','jpeg','png','gif','webp'], true);
$isPdfFile = $ext === 'pdf';

// Show the uploaded image itself as the first gallery photo.
if ($isImageFile && $filePath !== '') {
    $alreadyListed = false;
    foreach ($images as $img) {
        if ((string) ($img['file_path'] ?? '') === $filePath) {
            $alreadyListed = true;
            break;
        }
    }
    if (!$alreadyListed) {
        array_unshift($images, [
            'file_path' => $filePath,
            'original_name' => basename($filePathOnly ?: $filePath),
        ]);
    }
}
?>
<?php if ($isPdfFile && $fileUrl !== ''): ?>
<div class="pdf-frame">
  <iframe src="<?=htmlspecialchars($fileUrl)?>#toolbar=1&amp;view=FitH" title="<?=htmlspecialchars($note['title'])?>" loading="lazy"></iframe>
</div>
<p class="file-link"><a href="<?=htmlspecialchars($fileUrl)?>" target="_blank" rel="noopener" style="color:#a855f7;">Open PDF in a new tab</a></p>
<?php elseif ($filePath !== '' && !$isImageFile): ?>
<p class="file-link"><a href="<?=htmlspecialchars($fileUrl)?>" target="_blank" rel="noopener" style="color:#a855f7;">Open File</a></p>
<?php endif; ?>

<?php if (count($images) > 0): ?>
<div class="gallery">
  <img id="mainImg" src="<?=htmlspecialchars(ns_media_url($images[0]['file_path']))?>" alt="photo">
  <?php if (count($images) > 1): ?>
  <button class="nav prev" onclick="prev()">&#10094;</button>
  <button class="nav next" onclick="next()">&#10095;</button>
  <?php endif; ?>
</div>
<?php if (count($images) > 1): ?>
<div class="thumbs" id="thumbs">
  <?php foreach ($images as $i => $img): ?>
  <img src="<?=htmlspecialchars(ns_media_url($img['file_path']))?>" data-idx="<?=$i?>" onclick="show(<?=$i?>)" class="<?=$i===0?'active':''?>">
  <?php endforeach; ?>
</div>
<?php endif; ?>
<script>
const imgs = <?=json_encode(array_map(function($a){return ns_media_url($a['file_path']);}, $images))?>;
let idx = 0;
function show(i){ idx=i; document.getElementById('mainImg').src=imgs[idx]; document.querySelectorAll('#thumbs img').forEach((t,j)=>t.classList.toggle('active',j===idx)); }
function next(){ show((idx+1)%imgs.length); }
function prev(){ show((idx-1+imgs.length)%imgs.length); }
</script>
<?php elseif (!$isPdfFile): ?>
<p>No attached photos.</p>
<?php endif; ?>

    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
