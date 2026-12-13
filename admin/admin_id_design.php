<?php
/**
 * Admin - Update CDM ID Reference Images
 *
 * Allows administrators to upload new front and back reference images
 * for the CDM student ID validation. These images are used by the
 * Gemini AI to compare against submitted student IDs during registration.
 *
 * Reference images stored as:
 *   assets/id-small.jpg   (front reference)
 *   assets/id2-small.jpg  (back reference)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../auth/login.php');
    exit();
}

$adminName = 'Administrator';
try {
    $adminStmt = $conn->prepare('SELECT full_name FROM users WHERE user_id = ? LIMIT 1');
    $adminStmt->execute([(int) ($_SESSION['user_id'] ?? 0)]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);
    if ($adminRow && trim((string) ($adminRow['full_name'] ?? '')) !== '') {
        $adminName = trim((string) $adminRow['full_name']);
    }
} catch (Throwable $e) {
    // Keep the default administrator name.
}

$frontTarget = dirname(__DIR__) . '/assets/id-small.jpg';
$backTarget  = dirname(__DIR__) . '/assets/id2-small.jpg';
$frontVersion = is_file($frontTarget) ? (string) filemtime($frontTarget) : (string) time();
$backVersion  = is_file($backTarget) ? (string) filemtime($backTarget) : (string) time();
$frontUpdated = is_file($frontTarget) ? date('M j, Y g:i A', (int) filemtime($frontTarget)) : 'Not uploaded';
$backUpdated  = is_file($backTarget) ? date('M j, Y g:i A', (int) filemtime($backTarget)) : 'Not uploaded';

$successMessage = '';
$errorMessage = '';

/** Detect the real MIME type of an uploaded image. */
function adminIdDesignMime(string $tmpPath): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string) finfo_file($finfo, $tmpPath);
            finfo_close($finfo);
            return $mime;
        }
    }

    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_id_design'])) {
    $messages = [];
    $errors = [];
    $uploadedAny = false;

    $uploads = [
        'front' => ['field' => 'id_front_ref', 'target' => $frontTarget, 'label' => 'Front'],
        'back'  => ['field' => 'id_back_ref',  'target' => $backTarget,  'label' => 'Back'],
    ];

    foreach ($uploads as $upload) {
        $field = $upload['field'];

        if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
            continue;
        }

        $errorCode = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        $uploadedAny = true;
        $label = $upload['label'];

        if ($errorCode !== UPLOAD_ERR_OK) {
            $errors[] = $label . ' reference image could not be uploaded (error ' . $errorCode . ').';
            continue;
        }

        $tmp = (string) ($_FILES[$field]['tmp_name'] ?? '');
        $size = (int) ($_FILES[$field]['size'] ?? 0);

        if ($tmp === '' || !is_uploaded_file($tmp) || !is_file($tmp)) {
            $errors[] = $label . ' reference image could not be read.';
            continue;
        }

        if ($size < 1000 || $size > 8 * 1024 * 1024) {
            $errors[] = $label . ' reference image must be between 1 KB and 8 MB.';
            continue;
        }

        $mime = adminIdDesignMime($tmp);

        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $errors[] = $label . ' reference image must be JPG, PNG, or WEBP.';
            continue;
        }

        $imageData = compressImage($tmp, $mime);

        if ($imageData === false || $imageData === '') {
            $errors[] = $label . ' reference image could not be processed.';
            continue;
        }

        if (file_put_contents($upload['target'], $imageData) === false) {
            $errors[] = $label . ' reference image could not be saved.';
            continue;
        }

        $messages[] = $label . ' reference image updated.';
    }

    if (!$uploadedAny) {
        $errors[] = 'Choose at least one reference image to update.';
    }

    if ($messages !== []) {
        $successMessage = implode(' ', $messages);
    }

    if ($errors !== []) {
        $errorMessage = implode(' ', $errors);
    }

    // Refresh cache-busting versions after any successful write.
    $frontVersion = is_file($frontTarget) ? (string) filemtime($frontTarget) : $frontVersion;
    $backVersion  = is_file($backTarget) ? (string) filemtime($backTarget) : $backVersion;
    $frontUpdated = is_file($frontTarget) ? date('M j, Y g:i A', (int) filemtime($frontTarget)) : $frontUpdated;
    $backUpdated  = is_file($backTarget) ? date('M j, Y g:i A', (int) filemtime($backTarget)) : $backUpdated;
}

/**
 * Compress an image file to JPEG format.
 */
function compressImage(string $tmpPath, string $mime): string|false
{
    // Supported source MIME types
    $supported = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $supported, true)) {
        return false;
    }

    // Create image from source
    $imageFunc = match (str_replace('image/', '', $mime)) {
        'jpeg' => 'imagecreatefromjpeg',
        'png' => 'imagecreatefrompng',
        'webp' => 'imagecreatefromwebp',
        default => null
    };

    if ($imageFunc === null || !function_exists($imageFunc)) {
        return false;
    }

    $src = $imageFunc($tmpPath);
    if ($src === false) {
        return false;
    }

    // Get original dimensions
    $origW = imagesx($src);
    $origH = imagesy($src);

    // Resize to max 900px while maintaining aspect ratio (matching validator)
    $maxSide = 900;
    $scale = min(1, $maxSide / max($origW, $origH));
    $newW = max(1, round($origW * $scale));
    $newH = max(1, round($origH * $scale));

    $dst = imagecreatetruecolor($newW, $newH);
    // Copy and resize with good quality
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

    // Output as JPEG with quality 85
    ob_start();
    $result = imagejpeg($dst, null, 85);
    if ($result === false) {
        ob_end_clean();
        imagedestroy($src);
        imagedestroy($dst);
        return false;
    }
    $content = ob_get_clean();

    imagedestroy($src);
    imagedestroy($dst);

    return $content;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b0718">
    <title>Admin - Update CDM ID Reference Images | NoteSphere</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <title>NoteSphere | Admin</title>
    <style>
        :root {
            --bg:#0b0718; --bg-soft:#130d28; --panel:rgba(255,255,255,.045);
            --panel-solid:#1a1233; --text:#faf7ff; --muted:#b9aed6; --muted-strong:#e4d9f7;
            --line:rgba(168,85,247,.22); --line-strong:rgba(236,72,153,.34);
            --gradient:linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);
            --primary:#8b5cf6; --accent:#a855f7;
            --radius:18px; --radius-sm:12px;
        }
        [data-theme="light"] {
            --bg:#f8f5ff; --bg-soft:#f1ebfb; --panel:#ffffff;
            --panel-solid:#ffffff; --text:#1b1533; --muted:#66617f; --muted-strong:#453e63;
            --line:rgba(124,58,237,.14); --line-strong:rgba(124,58,237,.24);
            --grid:rgba(124,58,237,.05); --glow:rgba(124,58,237,.16);
            --pink:#db2777; --violet:#7c3aed; --blue:#2563eb;
            --primary:#7c3aed; --accent:#7c3aed;
            --gradient:linear-gradient(120deg,#7c3aed 0%,#db2777 52%,#2563eb 100%);
            --shadow:0 10px 28px rgba(76,29,149,.10);
        }
        [data-theme="dark"] {
            --bg:#0b0718; --bg-soft:#130d28; --panel:rgba(255,255,255,.045);
            --panel-solid:#1a1233; --text:#faf7ff; --muted:#b9aed6; --muted-strong:#e4d9f7;
            --line:rgba(168,85,247,.22); --line-strong:rgba(236,72,153,.34);
            --grid:rgba(183,148,244,.055);
            --pink:#ec4899; --violet:#8b5cf6; --blue:#3b82f6;
            --primary:#8b5cf6; --accent:#a855f7;
            --gradient:linear-gradient(120deg,#8b5cf6 0%,#ec4899 52%,#3b82f6 100%);
            --shadow:0 12px 32px rgba(5,2,16,.42);
        }
        *{box-sizing:border-box;margin:0;padding:0}
        html{scroll-behavior:smooth}
        body{min-height:100vh;background:var(--bg);color:var(--text);font-family:'Plus Jakarta Sans',system-ui,sans-serif;line-height:1.6;overflow-x:hidden;position:relative;transition:background .3s ease,color .3s ease}
        ::selection{background:rgba(236,72,153,.38);color:#ffffff}
        a{color:inherit}
        :focus-visible{outline:2px solid var(--violet);outline-offset:3px;border-radius:6px}
        .skip-link{position:fixed;top:-60px;left:16px;z-index:100;padding:10px 16px;border-radius:10px;background:var(--panel-solid);color:var(--text);font-size:.85rem;font-weight:700;text-decoration:none;transition:top .2s ease}
        .skip-link:focus{top:12px}
        .ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--grid) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--grid) 0 1px,transparent 1px 36px);mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .ambient::after{content:'';position:absolute;top:-22%;left:50%;width:min(1100px,120vw);height:640px;transform:translateX(-50%);background:radial-gradient(circle at 28% 38%,rgba(139,92,246,.24),transparent 60%),radial-gradient(circle at 68% 28%,rgba(236,72,153,.18),transparent 58%),radial-gradient(circle at 52% 72%,rgba(59,130,246,.14),transparent 62%);filter:blur(6px)}
        .container{width:calc(100% - 48px);max-width:1200px;margin-inline:auto}
        main{position:relative;z-index:2}

        /* ===== Admin sidebar layout (matches the admin dashboard) ===== */
        .dashboard-wrapper{display:flex;min-height:100vh}
        .sidebar{position:fixed;top:0;bottom:0;left:0;width:250px;padding:25px 18px;background:var(--panel-solid);border-right:1px solid var(--line);z-index:100;overflow-y:auto}
        .logo-section{display:flex;align-items:center;gap:12px;padding:5px 10px 25px;border-bottom:1px solid var(--line);margin-bottom:25px}
        .logo-text{font-size:21px;font-weight:800;color:var(--text);letter-spacing:-.03em}
        .admin-label{font-size:13px;font-weight:700;color:var(--text);padding:0 10px 4px;overflow-wrap:anywhere}
        .admin-role-label{font-size:11px;color:var(--muted);padding:0 10px 18px}
        .sidebar-menu{display:flex;flex-direction:column;gap:7px}
        .sidebar-link{display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:10px;color:var(--muted-strong);text-decoration:none;font-size:14px;font-weight:600;transition:background .2s ease,color .2s ease}
        .sidebar-link:hover{background:rgba(168,85,247,.12);color:var(--text)}
        .sidebar-link.active{background:var(--gradient);color:#ffffff;box-shadow:0 8px 20px rgba(139,92,246,.28)}
        .sidebar-icon{width:22px;height:22px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
        .sidebar-icon svg{width:19px;height:19px;display:block;stroke:currentColor;fill:none}
        .main-content{flex:1;margin-left:250px;min-width:0;padding:40px 24px;position:relative;z-index:2}
        .main-content .container{width:100%;max-width:1100px;margin:0 auto;padding:0}
        .mobile-header{display:none}
        @media (max-width:768px){
            .sidebar{display:none}
            .main-content{margin-left:0;padding:0}
            .main-content .container{padding:20px 16px}
            .mobile-header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 18px;background:var(--panel-solid);border-bottom:1px solid var(--line);position:sticky;top:0;z-index:80}
            .mobile-logo{font-size:18px;font-weight:800;color:var(--text)}
            .mobile-header .btn{min-height:36px;padding:8px 14px;font-size:.78rem}
        }
        section[id]{scroll-margin-top:84px}
        .page-header{max-width:720px;margin:0 auto 48px;padding:24px;border-radius:var(--radius);background:var(--panel);border:1px solid var(--line)}
        .page-header h1{margin:0 0 8px;font-size:clamp(1.75rem,3.5vw,2.5rem);font-weight:800;letter-spacing:-.04em;line-height:1.1}
        .page-header p{margin:0;color:var(--muted);font-size:.92rem}
        .card{margin:0 0 24px;padding:24px;border-radius:var(--radius);background:var(--panel);border:1px solid var(--line)}
        .card h2{margin:0 0 16px;font-size:1.25rem;font-weight:700;letter-spacing:-.02em;line-height:1.3}
        .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin:0 0 24px}
        .form-group{margin:0}
        .form-group label{display:block;margin-bottom:8px;font-size:.85rem;font-weight:600;color:var(--muted-strong)}
        .form-group input[type=file]{padding:12px;border-radius:var(--radius-sm);border:1px solid var(--line);background:var(--panel-solid);color:var(--text);font-size:.85rem}
        .form-group input[type=file]:hover{border-color:var(--accent)}
        .preview-area{border:1px dashed var(--line);border-radius:var(--radius);padding:32px;text-align:center;background:var(--panel-solid);min-height:200px;display:flex;align-items:center;justify-content:center}
        .preview-area img{max-width:100%;max-height:300px;object-fit:contain;background:var(--bg);width:auto}
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:12px 24px;border:none;border-radius:var(--radius);font-family:'Plus Jakarta Sans',system-ui,sans-serif;font-size:.87rem;font-weight:700;cursor:pointer;transition:transform .2s ease,box-shadow .2s ease,border-color .2s ease,background .2s ease,filter .2s ease}
        .btn-primary{background:var(--gradient);color:#ffffff;box-shadow:0 8px 25px var(--glow)}
        .btn-primary:hover{filter:brightness(1.1)}
        .btn-secondary{background:var(--panel);color:var(--text);border:1px solid var(--line)}
        .btn-secondary:hover{border-color:var(--accent)}
        .status{padding:12px;border-radius:var(--radius);margin:16px 0;font-size:.87rem}
        .status.success{background:rgba(34,197,94,.12);color:#d6ffe4;border:1px solid rgba(34,197,94,.45)}
        .status.error{background:rgba(251,113,133,.12);color:#ffd5dd;border:1px solid rgba(251,113,133,.45)}
        /* Currently used reference gallery */
        .currently-used{margin-top:24px;padding:20px;border-radius:var(--radius);background:var(--panel-solid);border:1px solid var(--line)}
        .currently-used > h3{margin:0 0 4px;font-size:1.05rem;font-weight:800;color:var(--text);display:flex;align-items:center;gap:10px}
        .currently-used > h3::before{content:'';flex:0 0 auto;width:4px;height:18px;border-radius:999px;background:var(--gradient)}
        .currently-used > p{margin:0;color:var(--muted);font-size:.85rem;line-height:1.55}
        .ref-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-top:18px}
        .ref-card{display:flex;flex-direction:column;gap:10px;min-width:0;padding:14px;border:1px solid var(--line);border-radius:var(--radius);background:var(--panel)}
        .ref-card-head{display:flex;align-items:center;justify-content:space-between;gap:10px}
        .ref-title{display:inline-flex;align-items:center;gap:8px;font-size:.9rem;font-weight:700;color:var(--text)}
        .ref-tag{display:inline-flex;align-items:center;justify-content:center;min-width:54px;padding:3px 9px;border-radius:999px;border:1px solid var(--line-strong);background:rgba(168,85,247,.12);color:#c084fc;font-size:.62rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
        [data-theme="light"] .ref-tag{color:#7c3aed;background:rgba(124,58,237,.08)}
        .ref-frame{display:flex;align-items:center;justify-content:center;width:100%;height:clamp(320px,70vw,500px);padding:10px;border:1px dashed var(--line);border-radius:14px;background:var(--bg);overflow:hidden;text-decoration:none;transition:border-color .2s ease,box-shadow .2s ease}
        .ref-frame:hover{border-color:var(--accent);box-shadow:0 0 0 3px var(--glow)}
        .ref-frame img{display:block;width:auto;height:auto;max-width:100%;max-height:100%;object-fit:contain;border-radius:8px}
        .ref-meta{display:flex;align-items:center;justify-content:space-between;gap:10px;min-width:0;font-size:.72rem;color:var(--muted)}
        .ref-file{min-width:0;padding:3px 8px;border:1px solid var(--line);border-radius:8px;background:rgba(0,0,0,.18);color:var(--muted-strong);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        [data-theme="light"] .ref-file{background:rgba(124,58,237,.05)}
        .ref-updated{flex:0 0 auto;white-space:nowrap}
        @media (max-width:940px){
            .form-grid{grid-template-columns:1fr}
        }
        @media (max-width:700px){
            .ref-grid{grid-template-columns:1fr}
        }
        @media (max-width:560px){
            .container{padding:0 16px}
            .page-header{padding:16px}
            .currently-used{padding:16px}
            .ref-meta{flex-direction:column;align-items:flex-start;gap:6px}
        }
    </style>
</head>
<body>
    <a class="skip-link" href="#main">Skip to content</a>
    <div class="ambient" aria-hidden="true"></div>

    <div class="dashboard-wrapper">

        <!-- ===== ADMIN SIDEBAR ===== -->
        <aside class="sidebar">

            <div class="logo-section">
                <img src="../assets/icon-512-maskable.png?v=8" alt="NoteSphere logo" style="width:48px;height:auto;">
                <div class="logo-text">NoteSphere</div>
            </div>

            <div class="admin-label"><?= htmlspecialchars($adminName) ?></div>
            <div class="admin-role-label">Administrator</div>

            <nav class="sidebar-menu" aria-label="Admin navigation">

                <a href="admin_dashboard.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M3 10.5L12 3l9 7.5"></path>
                            <path d="M5 9.5V21h14V9.5"></path>
                            <path d="M9 21v-7h6v7"></path>
                        </svg>
                    </span>
                    <span>Dashboard</span>
                </a>

                <a href="manage_users.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                            <circle cx="9" cy="7" r="4"></circle>
                            <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                    </span>
                    <span>Manage Users</span>
                </a>

                <a href="admin_id_design.php" class="sidebar-link active" aria-current="page">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                            <circle cx="8.5" cy="11" r="2"></circle>
                            <path d="M5.5 16c0-1.4 1.3-2.5 3-2.5s3 1.1 3 2.5"></path>
                            <path d="M14 10h4"></path>
                            <path d="M14 14h4"></path>
                        </svg>
                    </span>
                    <span>ID Reference</span>
                </a>

                <a href="manage_notes.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 4h16v16H4z"></path>
                            <path d="M8 8h8"></path>
                            <path d="M8 12h8"></path>
                            <path d="M8 16h5"></path>
                        </svg>
                    </span>
                    <span>Manage Notes</span>
                </a>

                <a href="manage_helpboard.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"></circle>
                            <path d="M9.5 9a2.5 2.5 0 1 1 4.2 1.8c-.9.8-1.7 1.3-1.7 2.7"></path>
                            <path d="M12 17h.01"></path>
                        </svg>
                    </span>
                    <span>Helpboard</span>
                </a>

                <a href="announcement_control.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M3 10v4a1 1 0 0 0 1 1h2l4 4V5L6 9H4a1 1 0 0 0-1 1z"></path>
                            <path d="M15 8a5 5 0 0 1 0 8"></path>
                        </svg>
                    </span>
                    <span>Admin Announcement</span>
                </a>

                <a href="../auth/logout.php" class="sidebar-link">
                    <span class="sidebar-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10 17l5-5-5-5"></path>
                            <path d="M15 12H3"></path>
                            <path d="M21 3v18"></path>
                        </svg>
                    </span>
                    <span>Logout</span>
                </a>

            </nav>

        </aside>

        <main class="main-content">

            <div class="mobile-header">
                <div class="mobile-logo">NoteSphere</div>
                <a href="admin_dashboard.php" class="btn btn-secondary">Dashboard</a>
            </div>

            <div class="container">
                <div class="page-header" id="main">
                    <h1>Update CDM ID Reference Images</h1>
                    <p>Upload new front and back reference images for student ID validation. The AI follows whatever is uploaded here, so changes take effect immediately for new registrations.</p>
                </div>

        <?php if ($successMessage): ?>
            <div class="status success"><?= htmlspecialchars($successMessage) ?></div>
        <?php endif; ?>

        <?php if ($errorMessage): ?>
            <div class="status error"><?= htmlspecialchars($errorMessage) ?></div>
        <?php endif; ?>

        <div class="card">
            <h2>Upload New Reference Images</h2>

            <form method="POST" enctype="multipart/form-data">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="id_front_ref">Front ID Reference Image</label>
                        <input type="file" id="id_front_ref" name="id_front_ref" accept="image/jpeg,image/png,image/webp">
                        <div class="preview-area" id="frontPreview">
                            <span>No preview available</span>
                        </div>
                        <small class="hint">Leave blank to keep the current front reference. Max 8 MB. JPG, PNG, or WEBP.</small>
                    </div>

                    <div class="form-group">
                        <label for="id_back_ref">Back ID Reference Image</label>
                        <input type="file" id="id_back_ref" name="id_back_ref" accept="image/jpeg,image/png,image/webp">
                        <div class="preview-area" id="backPreview">
                            <span>No preview available</span>
                        </div>
                        <small class="hint">Leave blank to keep the current back reference. Max 8 MB. JPG, PNG, or WEBP.</small>
                    </div>
                </div>

                <div style="margin-top:32px">
                    <button type="submit" name="update_id_design" class="btn btn-primary">
                        Update ID Reference Images
                    </button>
                    <a href="../website/index.php" class="btn btn-secondary">Cancel</a>
                </div>
            </form>
        </div>

        <div class="card currently-used">
            <h3>Currently Used Reference Images</h3>
            <p>These are the exact images the AI compares against during registration. The full ID is shown below, uncropped. Click an image to open it at full size.</p>

            <div class="ref-grid">
                <div class="ref-card">
                    <div class="ref-card-head">
                        <span class="ref-title"><span class="ref-tag">Front</span> Student ID (front)</span>
                    </div>
                    <a class="ref-frame" href="../assets/id-small.jpg?v=<?= htmlspecialchars($frontVersion) ?>" target="_blank" rel="noopener" title="Open front reference at full size">
                        <img src="../assets/id-small.jpg?v=<?= htmlspecialchars($frontVersion) ?>" alt="Front ID reference">
                    </a>
                    <div class="ref-meta">
                        <span class="ref-file">assets/id-small.jpg</span>
                        <span class="ref-updated">Updated <?= htmlspecialchars($frontUpdated) ?></span>
                    </div>
                </div>

                <div class="ref-card">
                    <div class="ref-card-head">
                        <span class="ref-title"><span class="ref-tag">Back</span> Student ID (back)</span>
                    </div>
                    <a class="ref-frame" href="../assets/id2-small.jpg?v=<?= htmlspecialchars($backVersion) ?>" target="_blank" rel="noopener" title="Open back reference at full size">
                        <img src="../assets/id2-small.jpg?v=<?= htmlspecialchars($backVersion) ?>" alt="Back ID reference">
                    </a>
                    <div class="ref-meta">
                        <span class="ref-file">assets/id2-small.jpg</span>
                        <span class="ref-updated">Updated <?= htmlspecialchars($backUpdated) ?></span>
                    </div>
                </div>
            </div>
        </div>
            </div><!-- /.container -->
        </main>

    </div><!-- /.dashboard-wrapper -->

    <script>
        // Preview images before upload
        const previewMap = {
            id_front_ref: 'frontPreview',
            id_back_ref: 'backPreview'
        };

        document.querySelectorAll('input[type=file]').forEach(function(input) {
            input.addEventListener('change', function() {
                const preview = document.getElementById(previewMap[this.id]);
                const file = this.files[0];
                if (!file) {
                    if (preview) preview.innerHTML = '<span>No preview available</span>';
                    return;
                }
                const reader = new FileReader();
                reader.onload = function(e) {
                    if (preview) preview.innerHTML = '<img src="' + e.target.result + '" alt="Preview">';
                };
                reader.readAsDataURL(file);
            });
        });
    </script>
</body>
</html>