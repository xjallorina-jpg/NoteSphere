<?php
/**
 * NoteSphere - Professor Announcements / Student Class Stream
 *
 * Student view of everything a professor publishes through "Add Announcement":
 * title, instructions, metadata, attachments (PDF, images, video, documents),
 * Google Meet / Google Form / YouTube links, deadline and the submission form.
 */

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $pdo */

date_default_timezone_set('Asia/Manila');

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: ../auth/login.php');
    exit();
}

$student_id = (int) $_SESSION['user_id'];
$prof_id    = isset($_GET['prof_id']) ? (int) $_GET['prof_id'] : 2;
if ($prof_id <= 0) {
    $prof_id = 2;
}

/* ============================================================
   SHARED HELPERS
   ============================================================ */

/** Escape untrusted values for HTML output. */
function ns_escape($value = null): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Render professor text and turn plain HTTP(S) URLs into safe links. */
function ns_render_message($value = null): string
{
    $raw = (string) ($value ?? '');
    $parts = preg_split('~(https?://[^\s<>"\']+)~iu', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return nl2br(ns_escape($raw), false);
    }

    $html = '';
    foreach ($parts as $index => $part) {
        if ($index % 2 === 1 && preg_match('~^https?://~i', $part)) {
            $url    = rtrim($part, '.,!?;:)]}');
            $ending = substr($part, strlen($url));
            $parsed = parse_url($url);
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            if (in_array($scheme, ['http', 'https'], true) && !empty($parsed['host'])) {
                $html .= '<a href="' . ns_escape($url) . '" target="_blank" rel="noopener noreferrer">'
                    . ns_escape($url) . '</a>' . ns_escape($ending);
            } else {
                $html .= ns_escape($part);
            }
        } else {
            $html .= ns_escape($part);
        }
    }
    return nl2br($html, false);
}

/** Get the legacy single attachment plus the newer multiple attachment records. */
function ns_get_attachments(PDO $pdo, int $announcementId, $legacyPath = null): array
{
    $items  = [];
    $legacy = trim((string) ($legacyPath ?? ''));
    if ($legacy !== '') {
        $items[] = [
            'file_path'     => $legacy,
            'original_name' => basename(str_replace('\\', '/', $legacy)),
        ];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT file_path, original_name FROM announcement_attachments '
            . 'WHERE announcement_id = ? ORDER BY id ASC'
        );
        $stmt->execute([$announcementId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $path = trim((string) ($row['file_path'] ?? ''));
            if ($path === '') {
                continue;
            }
            $alreadyAdded = false;
            foreach ($items as $existing) {
                if ((string) ($existing['file_path'] ?? '') === $path) {
                    $alreadyAdded = true;
                    break;
                }
            }
            if (!$alreadyAdded) {
                $row['original_name'] = $row['original_name'] ?? basename(str_replace('\\', '/', $path));
                $items[] = $row;
            }
        }
    } catch (Throwable $e) {
        // Legacy installations without announcement_attachments remain supported.
    }
    return $items;
}

/** Resolve stored project-relative paths while permitting safe HTTP(S) URLs. */
function ns_attachment_url(string $path): string
{
    $path = trim(str_replace('\\', '/', $path));
    if (preg_match('~^https?://~i', $path)) {
        $parsed = parse_url($path);
        if (
            in_array(strtolower((string) ($parsed['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parsed['host'])
        ) {
            return $path;
        }
        return '#';
    }
    $path = preg_replace('~^(?:\./|(?:\.\./))+~', '', $path);
    return '../' . ltrim((string) $path, '/');
}

function ns_video_mime(string $extension): ?string
{
    $types = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm',
        'ogv' => 'video/ogg', 'ogg' => 'video/ogg', 'mov' => 'video/quicktime',
    ];
    return $types[strtolower($extension)] ?? null;
}

/* ============================================================
   LIBREOFFICE PREVIEW (office documents -> PDF, server-side)
   ============================================================ */

/** Office formats LibreOffice can convert to PDF for preview. */
const NS_OFFICE_EXTENSIONS = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp'];

/** Can we spawn an external process on this host? (Not allowed on Vercel serverless.) */
function ns_proc_available(): bool
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $execDisabled = in_array('exec', $disabled, true) || in_array('shell_exec', $disabled, true);
    return !$execDisabled
        && function_exists('exec')
        && !ns_is_vercel();
}

/** Locate the LibreOffice `soffice` binary on this server, if present. */
function ns_soffice_bin(): ?string
{
    // Admin can pin the location; works even where auto-detection can't reach it.
    foreach (['LIBREOFFICE_BIN', 'SOFFICE_BIN', 'LIBREOFFICE_PATH'] as $envKey) {
        $value = trim((string) (getenv($envKey) ?: ''));
        if ($value !== '' && is_file($value)) {
            return $value;
        }
    }

    $paths = [
        'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
        'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
        'C:\\Program Files\\LibreOffice\\program\\soffice.com',
        'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.com',
        '/usr/bin/soffice',
        '/usr/local/bin/soffice',
        '/usr/lib/libreoffice/program/soffice',
        '/opt/libreoffice/program/soffice',
    ];
    foreach ($paths as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    // Fall back to PATH lookup when process spawning is allowed.
    if (ns_proc_available()) {
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where soffice' : 'command -v soffice';
        $out = [];
        @exec($cmd . ' 2>&1', $out, $code);
        if (isset($out[0])) {
            $found = trim((string) $out[0]);
            if ($found !== '' && is_file($found)) {
                return $found;
            }
        }
    }

    return null;
}

/** Resolve a stored attachment to a real local file, downloading remote files when needed. */
function ns_resolve_local_file(string $storedPath, string $workDir): ?string
{
    $storedPath = trim(str_replace('\\', '/', $storedPath));
    if ($storedPath === '') {
        return null;
    }

    if (preg_match('~^https?://~i', $storedPath)) {
        // Remote (e.g. Cloudinary) file: download a temp copy for LibreOffice.
        $ext = strtolower(pathinfo((string) parse_url($storedPath, PHP_URL_PATH), PATHINFO_EXTENSION));
        $tmp = rtrim($workDir, '/\\') . DIRECTORY_SEPARATOR . 'src_' . bin2hex(random_bytes(6)) . ($ext !== '' ? '.' . $ext : '');
        $copied = @copy($storedPath, $tmp);
        if (!$copied) {
            // cURL fallback for hosts where copy() can't fetch streams.
            $ch = @curl_init($storedPath);
            if ($ch) {
                @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                @curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                @curl_setopt($ch, CURLOPT_TIMEOUT, 30);
                $data = @curl_exec($ch);
                @curl_close($ch);
                if (is_string($data) && $data !== '') {
                    $copied = (bool) @file_put_contents($tmp, $data);
                }
            }
        }
        return $copied && is_file($tmp) ? $tmp : null;
    }

    $rel = ltrim($storedPath, '/');
    $rel = preg_replace('~^(?:\./|(?:\.\./))+~', '', $rel) ?? $rel;
    $root = realpath(__DIR__ . '/..');
    $candidates = [
        __DIR__ . '/../' . $rel,
        __DIR__ . '/../uploads/' . basename($rel),
        ($root !== false ? $root : __DIR__ . '/..') . DIRECTORY_SEPARATOR . $rel,
        $storedPath,
    ];
    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real !== false && is_file($real)) {
            return $real;
        }
    }
    return null;
}

/** Convert an office document to PDF with LibreOffice. Returns cached PDF path or null. */
function ns_office_to_pdf(string $storedPath, string $ext): ?string
{
    if (!in_array(strtolower($ext), NS_OFFICE_EXTENSIONS, true)) {
        return null;
    }

    $workDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'notesphere-office-preview';
    if (!is_dir($workDir) && !@mkdir($workDir, 0777, true) && !is_dir($workDir)) {
        return null;
    }
    if (!is_writable($workDir)) {
        return null;
    }

    $source = ns_resolve_local_file($storedPath, $workDir);
    if ($source === null || !is_file($source)) {
        return null;
    }

    $mtime = @filemtime($source) ?: 0;
    $size  = @filesize($source) ?: 0;
    $cacheKey = md5($source . '|' . $mtime . '|' . $size . '|' . strtolower($ext));
    $cachedPdf = $workDir . DIRECTORY_SEPARATOR . $cacheKey . '.pdf';

    if (is_file($cachedPdf) && filesize($cachedPdf) > 0) {
        return $cachedPdf;
    }

    // Optional remote LibreOffice-as-a-service (e.g. Gotenberg) for Vercel,
    // where `soffice` cannot run. Set LIBREOFFICE_REMOTE_URL to enable.
    $remoteUrl = trim((string) (getenv('LIBREOFFICE_REMOTE_URL') ?: ''));
    if ($remoteUrl !== '' && class_exists('CURLFile')) {
        if (ns_office_to_pdf_remote($remoteUrl, $source, $cachedPdf)) {
            return is_file($cachedPdf) && filesize($cachedPdf) > 0 ? $cachedPdf : null;
        }
        return null;
    }

    $soffice = ns_soffice_bin();
    if ($soffice === null || !ns_proc_available()) {
        // No local LibreOffice and no remote converter (e.g. Vercel serverless).
        return null;
    }

    // LibreOffice outputs PDF next to a copied input with a clean basename.
    $tmpInput = $workDir . DIRECTORY_SEPARATOR . $cacheKey . '_input.' . strtolower($ext);
    @copy($source, $tmpInput);
    if (!is_file($tmpInput)) {
        return null;
    }

    // Isolated profile dir avoids lock/profile conflicts across parallel calls.
    $profileDir = $workDir . DIRECTORY_SEPARATOR . 'lo-profile-' . $cacheKey;
    @mkdir($profileDir, 0777, true);

    $command =
        escapeshellarg($soffice)
        . ' -env:UserInstallation=' . escapeshellarg('file:///' . str_replace('\\', '/', $profileDir))
        . ' --headless --norestore --nolockcheck --convert-to pdf --outdir '
        . escapeshellarg($workDir) . ' '
        . escapeshellarg($tmpInput) . ' 2>&1';

    $out = [];
    @exec($command, $out, $code);

    $generated = $workDir . DIRECTORY_SEPARATOR . $cacheKey . '_input.pdf';
    if (is_file($generated) && filesize($generated) > 0) {
        @rename($generated, $cachedPdf);
    }

    @unlink($tmpInput);

    return is_file($cachedPdf) && filesize($cachedPdf) > 0 ? $cachedPdf : null;
}

/** Send an office document to a remote LibreOffice converter (Gotenberg-compatible). */
function ns_office_to_pdf_remote(string $remoteUrl, string $sourceFile, string $targetPdf): bool
{
    $ch = @curl_init(rtrim($remoteUrl, '/') . '/forms/libreoffice/convert');
    if (!$ch) {
        return false;
    }
    $fields = ['files' => new CURLFile($sourceFile)];
    @curl_setopt($ch, CURLOPT_POST, true);
    @curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
    @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    @curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $data = @curl_exec($ch);
    $code = (int) @curl_getinfo($ch, CURLINFO_HTTP_CODE);
    @curl_close($ch);
    if ($code >= 200 && $code < 300 && is_string($data) && $data !== '' && substr($data, 0, 4) === '%PDF') {
        return (bool) @file_put_contents($targetPdf, $data);
    }
    return false;
}

/** Stream a generated PDF file to the browser as an inline preview. */
function ns_serve_pdf(string $pdfPath, string $downloadName): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . preg_replace('~[^A-Za-z0-9._-]+~', '_', $downloadName) . '.pdf"');
    header('Content-Length: ' . (string) filesize($pdfPath));
    header('X-Content-Type-Options: nosniff');
    @readfile($pdfPath);
    exit();
}

/** Small presentation helper for file chips. */
function ns_file_icon(string $extension): string
{
    $map = [
        'pdf' => '📕', 'doc' => '📘', 'docx' => '📘', 'txt' => '📄',
        'xls' => '📗', 'xlsx' => '📗', 'csv' => '📗', 'ppt' => '📙', 'pptx' => '📙',
        'zip' => '🗜️', 'rar' => '🗜️', '7z' => '🗜️',
        'jpg' => '🖼️', 'jpeg' => '🖼️', 'png' => '🖼️', 'gif' => '🖼️',
        'webp' => '🖼️', 'bmp' => '🖼️', 'avif' => '🖼️', 'svg' => '🖼️',
        'mp4' => '🎬', 'm4v' => '🎬', 'webm' => '🎬', 'mov' => '🎬', 'ogv' => '🎬',
        'mp3' => '🎵', 'wav' => '🎵', 'm4a' => '🎵', 'aac' => '🎵', 'flac' => '🎵',
    ];
    return $map[strtolower($extension)] ?? '📎';
}

/** Extract a YouTube video ID from the link formats professors usually paste. */
function ns_youtube_id(string $url): ?string
{
    if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/|v/)|youtu\.be/)([A-Za-z0-9_-]{6,})~i', $url, $m)) {
        return $m[1];
    }
    if (preg_match('~[?&]v=([A-Za-z0-9_-]{6,})~i', $url, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Classify a professor link and, where possible, build an embeddable preview URL.
 * Google Form, Google Drive and YouTube can be previewed inside the page.
 */
function ns_link_info(string $url): array
{
    $url  = trim($url);
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $host = preg_replace('~^www\.~', '', $host) ?? $host;
    $path = (string) parse_url($url, PHP_URL_PATH);

    $embed = null;

    $youtubeId = ns_youtube_id($url);
    if ($youtubeId !== null) {
        $kind  = 'youtube';
        $embed = 'https://www.youtube-nocookie.com/embed/' . $youtubeId;
    } elseif (strpos($host, 'forms.gle') !== false || strpos($path, '/forms/') !== false) {
        $kind  = 'form';
        $embed = $url;
        if (strpos($host, 'docs.google.com') !== false) {
            $converted = preg_replace('~/edit\??[^#]*$~', '/viewform?embedded=1', $url);
            $embed = $converted ?: $url;
            if (strpos($embed, '/viewform') === false) {
                $embed .= (strpos($embed, '?') === false ? '?' : '&') . 'embedded=1';
            }
        }
    } elseif (strpos($host, 'meet.google.com') !== false) {
        $kind = 'meet';
    } elseif (strpos($host, 'drive.google.com') !== false) {
        $kind  = 'drive';
        $embed = $url;
    } else {
        $kind = 'link';
    }

    $meta = [
        'youtube' => ['icon' => '▶️', 'label' => 'YouTube lesson video', 'hint' => 'Watch the video shared by your professor.'],
        'form'    => ['icon' => '📝', 'label' => 'Google Form / Quiz', 'hint' => 'Open the quiz or exam prepared by your professor.'],
        'meet'    => ['icon' => '📹', 'label' => 'Google Meet class', 'hint' => 'Join the online class at the scheduled time.'],
        'drive'   => ['icon' => '📁', 'label' => 'Google Drive material', 'hint' => 'View the shared file or folder.'],
        'link'    => ['icon' => '🔗', 'label' => 'Professor link', 'hint' => 'Open the resource shared by your professor.'],
    ];

    $current = $meta[$kind] ?? $meta['link'];
    return [
        'kind'  => $kind,
        'icon'  => $current['icon'],
        'label' => $current['label'],
        'hint'  => $current['hint'],
        'url'   => $url,
        'embed' => $embed,
        'host'  => $host !== '' ? $host : (string) parse_url($url, PHP_URL_HOST),
    ];
}

/** Keep the read receipt and the history page in sync. */
function markAnnouncementAsRead(PDO $pdo, int $student_id, int $ann_id): void
{
    $check = $pdo->prepare(
        'SELECT 1 FROM announcement_reads
         WHERE student_id = ? AND announcement_id = ? LIMIT 1'
    );
    $check->execute([$student_id, $ann_id]);

    if (!$check->fetch()) {
        $insert = $pdo->prepare(
            'INSERT INTO announcement_reads (student_id, announcement_id) VALUES (?, ?)'
        );
        $insert->execute([$student_id, $ann_id]);
    }

    try {
        $history = $pdo->prepare(
            'INSERT INTO announcement_history (student_id, announcement_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE student_id = VALUES(student_id)'
        );
        $history->execute([$student_id, $ann_id]);
    } catch (Throwable $e) {
        // Reading announcements must never fail because of history logging.
        error_log('NoteSphere announcement history error: ' . $e->getMessage());
    }
}

/* ============================================================
   FULL-PAGE ATTACHMENT PREVIEW
   ============================================================ */

if (isset($_GET['preview_attachment'])) {
    $previewAnnouncementId = (int) $_GET['preview_attachment'];
    $previewFileIndex      = max(0, (int) ($_GET['preview_file'] ?? 0));

    try {
        $stmt = $pdo->prepare(
            'SELECT id, professor_id, title, attachment, status
             FROM announcements
             WHERE id = ? AND professor_id = ? AND (status = \'active\' OR status IS NULL)
             LIMIT 1'
        );
        $stmt->execute([$previewAnnouncementId, $prof_id]);
        $previewAnnouncement = $stmt->fetch();

        if (!$previewAnnouncement) {
            http_response_code(404);
            exit('This announcement or its attachment is not available.');
        }

        $attachments = ns_get_attachments(
            $pdo,
            $previewAnnouncementId,
            $previewAnnouncement['attachment'] ?? null
        );
        if (!isset($attachments[$previewFileIndex])) {
            http_response_code(404);
            exit('The requested attachment could not be found.');
        }

        $attachment   = $attachments[$previewFileIndex];
        $storedPath   = trim((string) ($attachment['file_path'] ?? ''));
        $previewUrl   = ns_attachment_url($storedPath);
        $previewName  = trim((string) ($attachment['original_name'] ?? basename(str_replace('\\', '/', $storedPath))));
        if ($previewName === '') {
            $previewName = 'Attachment';
        }

        $pathForExt   = (string) (parse_url($storedPath, PHP_URL_PATH) ?: $storedPath);
        $ext          = strtolower(pathinfo($pathForExt, PATHINFO_EXTENSION));
        $videoMime    = ns_video_mime($ext);
        $isRemote     = (bool) preg_match('~^https?://~i', $storedPath);
        $isImage      = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'svg'], true);
        $isAudio      = in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac'], true);
        $isPdf        = $ext === 'pdf';
        $isText       = in_array($ext, ['txt', 'log', 'md', 'json', 'xml', 'csv'], true);
        $isOffice     = in_array($ext, NS_OFFICE_EXTENSIONS, true);
        $isDocx       = $ext === 'docx';
        $isSheet      = in_array($ext, ['xlsx', 'xls', 'csv'], true);
        $isPptx       = $ext === 'pptx';
        $backUrl      = 'professor_announcements.php?prof_id=' . $prof_id . '#announcement-' . $previewAnnouncementId;
        $previewTitle = (string) ($previewAnnouncement['title'] ?? 'Announcement');

        // LibreOffice: convert office documents (DOC/DOCX/XLS/XLSX/PPT/PPTX/ODT/ODS/ODP)
        // to a real PDF on the server and stream it. No client-side office libraries.
        // Falls back to the browser-side preview below when LibreOffice isn't available.
        if ($isOffice) {
            $officePdf = ns_office_to_pdf($storedPath, $ext);
            if ($officePdf !== null) {
                ns_serve_pdf($officePdf, pathinfo($previewName, PATHINFO_FILENAME));
            }
        }
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= ns_escape($previewName) ?> | NoteSphere Preview</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/back-button.css">
    <style>
        :root{--bg:#080808;--surface:#181d18;--text:#f4f7f4;--muted:#9aa59b;--border:#2a332b;--accent:#39ff14;--accent-text:#071007;--danger:#f87171}
        body.light-mode{--bg:#f6f8f6;--surface:#fff;--text:#0f172a;--muted:#475569;--border:#dbe3db;--accent:#087f3e;--accent-text:#fff}
        *{box-sizing:border-box}
        html,body{margin:0;min-height:100%;font-family:'Plus Jakarta Sans',sans-serif;background:var(--bg);color:var(--text)}
        .pv-top{min-height:60px;padding:10px 16px;display:flex;align-items:center;gap:12px;border-bottom:1px solid var(--border);background:var(--surface)}
        .pv-close{width:36px;height:36px;flex:0 0 36px;border:1px solid var(--border);border-radius:9px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;color:var(--text);font-size:22px;line-height:1;background:transparent}
        .pv-close:hover{border-color:var(--danger);color:var(--danger)}
        .pv-heading{min-width:0;flex:1}
        .pv-name{font-size:.92rem;font-weight:800;overflow-wrap:anywhere}
        .pv-sub{margin-top:3px;color:var(--muted);font-size:.73rem;overflow-wrap:anywhere}
        .pv-page{width:100%;max-width:1280px;margin:0 auto;padding:14px 16px 26px}
        .pv-stage{width:100%;min-height:62vh;border:1px solid var(--border);border-radius:10px;background:var(--surface);display:flex;align-items:center;justify-content:center;overflow:hidden}
        .pv-pdf{display:block;width:100%;height:calc(100vh - 190px);min-height:480px;border:0;background:#fff}
        .pv-image{display:block;max-width:100%;max-height:calc(100vh - 195px);width:auto;height:auto;object-fit:contain;margin:auto}
        .pv-video-wrap{width:100%;padding:10px;display:flex;justify-content:center;background:#070707}
        .pv-video{display:block;width:100%;max-height:calc(100vh - 205px);background:#000}
        .pv-audio{width:min(760px,calc(100% - 32px));margin:40px auto}
        .pv-text{width:100%;max-height:calc(100vh - 195px);overflow:auto;margin:0;padding:18px;white-space:pre-wrap;overflow-wrap:anywhere;font:14px/1.65 ui-monospace,Consolas,monospace}
        .pv-office{width:100%;min-height:60vh;padding:16px;overflow:auto;background:var(--surface);color:var(--text)}
        .pv-office img{max-width:100%;height:auto}
        .pv-office table{border-collapse:collapse;width:100%;font-size:13px;background:#fff;color:#172033}
        .pv-office td,.pv-office th{border:1px solid #cbd5e1;padding:6px;text-align:left}
        .tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
        .tab{padding:7px 11px;border:1px solid var(--border);border-radius:7px;background:var(--surface);color:var(--text);cursor:pointer}
        .tab.active{border-color:var(--accent);color:var(--accent)}
        .slides{display:grid;gap:16px}
        .slide{padding:8px;border:1px solid var(--border);border-radius:8px}
        .slide canvas{display:block;width:100%;height:auto;background:#fff}
        .slide-cap{font-size:.75rem;color:var(--muted);margin-bottom:8px}
        .pv-status{padding:26px 16px;text-align:center;color:var(--muted);font-size:.88rem;line-height:1.6}
        .pv-status a{color:var(--accent)}
        .pv-actions{display:flex;flex-direction:column;align-items:flex-start;gap:9px;padding:12px 0 0}
        .pv-help{font-size:.76rem;color:var(--muted)}
        .pv-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:37px;padding:8px 13px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font-size:.82rem;font-weight:800;text-decoration:none;white-space:nowrap}
        .pv-btn:hover{border-color:var(--accent);color:var(--accent)}
        @media(max-width:650px){.pv-top{padding:8px 10px}.pv-page{padding:9px 8px 18px}.pv-stage{min-height:52vh}.pv-pdf{height:calc(100vh - 150px);min-height:400px}.pv-image{max-height:calc(100vh - 155px)}.pv-video-wrap{padding:4px}.pv-text{padding:11px;font-size:12px}}
    </style>
</head>
<body>
    <header class="pv-top">
        <a class="pv-close back-btn" href="<?= ns_escape($backUrl) ?>" title="Close preview" aria-label="Close preview">×</a>
        <div class="pv-heading">
            <div class="pv-name"><?= ns_escape($previewName) ?></div>
            <div class="pv-sub"><?= ns_escape($previewTitle) ?><?= $ext !== '' ? ' · ' . ns_escape(strtoupper($ext)) : '' ?></div>
        </div>
    </header>
    <main class="pv-page">
        <section class="pv-stage" aria-label="File preview">
            <?php if ($isPdf): ?>
                <iframe class="pv-pdf" src="<?= ns_escape($previewUrl) ?>#toolbar=1&navpanes=0&view=FitH" title="<?= ns_escape($previewName) ?>"></iframe>
            <?php elseif ($isImage): ?>
                <img class="pv-image" src="<?= ns_escape($previewUrl) ?>" alt="<?= ns_escape($previewName) ?>">
            <?php elseif ($videoMime): ?>
                <div class="pv-video-wrap"><video class="pv-video" controls playsinline preload="metadata"><source src="<?= ns_escape($previewUrl) ?>" type="<?= ns_escape($videoMime) ?>">Your browser cannot preview this video format.</video></div>
            <?php elseif ($isAudio): ?>
                <audio class="pv-audio" controls preload="metadata" src="<?= ns_escape($previewUrl) ?>">Your browser cannot preview this audio format.</audio>
            <?php elseif ($isText): ?>
                <pre class="pv-text" id="pvText" data-url="<?= ns_escape($previewUrl) ?>">Loading preview…</pre>
            <?php elseif ($isDocx): ?>
                <div class="pv-office" id="pvOffice" data-kind="docx" data-url="<?= ns_escape($previewUrl) ?>"><div class="pv-status">Loading Word document…</div></div>
            <?php elseif ($isSheet): ?>
                <div class="pv-office" id="pvOffice" data-kind="sheet" data-url="<?= ns_escape($previewUrl) ?>"><div class="pv-status">Loading spreadsheet…</div></div>
            <?php elseif ($isPptx): ?>
                <div class="pv-office" id="pvOffice" data-kind="pptx" data-url="<?= ns_escape($previewUrl) ?>" data-name="<?= ns_escape($previewName) ?>"><div class="pv-status">Loading presentation…</div></div>
            <?php else: ?>
                <div class="pv-status">
                    <strong>Preview isn't available for this file type.</strong><br>
                    Download the file below to open it in a compatible application.
                    <?php if ($isRemote): ?><p><a href="<?= ns_escape($previewUrl) ?>" target="_blank" rel="noopener noreferrer">Open original link</a></p><?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
        <div class="pv-actions">
            <div class="pv-help">You are viewing the professor's file. Download only if you need a copy.</div>
            <?php if (!$isRemote && $previewUrl !== '#'): ?>
                <a class="pv-btn" href="<?= ns_escape($previewUrl) ?>" download="<?= ns_escape($previewName) ?>"><span aria-hidden="true">↓</span> Download</a>
            <?php elseif ($isRemote): ?>
                <a class="pv-btn" href="<?= ns_escape($previewUrl) ?>" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">↗</span> Open original link</a>
            <?php endif; ?>
        </div>
    </main>
    <script>
    (function(){
        const textTarget=document.getElementById('pvText');
        if(textTarget){fetch(textTarget.dataset.url,{credentials:'same-origin'}).then(r=>{if(!r.ok)throw new Error();return r.text()}).then(t=>{textTarget.textContent=t.length>1000000?t.slice(0,1000000)+'\n\n[Preview truncated.]':t}).catch(()=>{textTarget.textContent='Could not load preview. Please use Download.';});}
        const target=document.getElementById('pvOffice');if(!target)return;
        function loadScript(src,name){return new Promise((resolve,reject)=>{if(window[name])return resolve(window[name]);const s=document.createElement('script');s.src=src;s.onload=()=>window[name]?resolve(window[name]):reject(new Error('Library unavailable'));s.onerror=reject;document.head.appendChild(s);});}
        async function run(){
            try{
                if(target.dataset.kind==='docx'){
                    const mammoth=await loadScript('https://cdn.jsdelivr.net/npm/mammoth@1.13.0/mammoth.browser.min.js','mammoth');
                    const DOMPurify=await loadScript('https://cdn.jsdelivr.net/npm/dompurify@3.2.6/dist/purify.min.js','DOMPurify');
                    const res=await fetch(target.dataset.url,{credentials:'same-origin'});if(!res.ok)throw new Error();
                    const result=await mammoth.convertToHtml({arrayBuffer:await res.arrayBuffer()});
                    target.innerHTML=DOMPurify.sanitize(result.value,{USE_PROFILES:{html:true}});
                    target.querySelectorAll('a').forEach(a=>{a.target='_blank';a.rel='noopener noreferrer'});
                }else if(target.dataset.kind==='sheet'){
                    const XLSX=await loadScript('https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js','XLSX');
                    const DOMPurify=await loadScript('https://cdn.jsdelivr.net/npm/dompurify@3.2.6/dist/purify.min.js','DOMPurify');
                    const res=await fetch(target.dataset.url,{credentials:'same-origin'});if(!res.ok)throw new Error();
                    const wb=XLSX.read(await res.arrayBuffer(),{type:'array'});target.innerHTML='';
                    const tabs=document.createElement('div');tabs.className='tabs';const out=document.createElement('div');
                    wb.SheetNames.forEach((name,i)=>{const b=document.createElement('button');b.type='button';b.className='tab'+(i===0?' active':'');b.textContent=name;b.onclick=()=>{tabs.querySelectorAll('button').forEach(x=>x.classList.toggle('active',x===b));out.innerHTML=DOMPurify.sanitize(XLSX.utils.sheet_to_html(wb.Sheets[name]),{USE_PROFILES:{html:true}})};tabs.appendChild(b)});
                    target.append(tabs,out);tabs.querySelector('button')?.click();
                }else if(target.dataset.kind==='pptx'){
                    const {PptxRenderer}=await import('https://cdn.jsdelivr.net/npm/pptx-browser@4.1.5/+esm');
                    const res=await fetch(target.dataset.url,{credentials:'same-origin'});if(!res.ok)throw new Error();
                    const bytes=await res.arrayBuffer();
                    const file=new File([bytes],target.dataset.name||'presentation.pptx',{type:'application/vnd.openxmlformats-officedocument.presentationml.presentation'});
                    const renderer=new PptxRenderer();await renderer.load(file);
                    target.innerHTML='';const stack=document.createElement('div');stack.className='slides';target.appendChild(stack);
                    for(let i=0;i<renderer.slideCount;i++){const frame=document.createElement('div');frame.className='slide';const cap=document.createElement('div');cap.className='slide-cap';cap.textContent='Slide '+(i+1)+' of '+renderer.slideCount;const canvas=document.createElement('canvas');frame.append(cap,canvas);stack.appendChild(frame);await renderer.renderSlide(i,canvas,1440);}
                }
            }catch(e){target.innerHTML='<div class="pv-status">Could not load this preview. Check your connection or download the file below.</div>';}
        }
        run();
    })();
    (function(){const read=()=>{let t='dark';try{t=localStorage.getItem('notesphere-theme')||localStorage.getItem('notesphere_theme')||localStorage.getItem('theme')||'dark'}catch(e){}document.body.classList.toggle('light-mode',String(t).toLowerCase()==='light')};read();window.addEventListener('storage',read);})();
    </script>
</body>
</html>
        <?php
        exit();
    } catch (Throwable $previewError) {
        error_log('NoteSphere attachment preview: ' . $previewError->getMessage());
        http_response_code(500);
        exit('Unable to open this attachment preview. Please return to announcements and try again.');
    }
}

/* ============================================================
   HANDLE STUDENT WORK SUBMISSION
   ============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    (isset($_POST['submit_task']) || isset($_POST['announcement_id']))
) {
    $ann_id = isset($_POST['announcement_id']) ? (int) $_POST['announcement_id'] : 0;
    if ($ann_id <= 0) {
        header('Location: professor_announcements.php?prof_id=' . $prof_id);
        exit();
    }

    $student_note = trim($_POST['student_note'] ?? '');

    // A submission must contain either a comment or an attached file.
    $cloudSubmission = ns_cloud_upload_from_request('submission_file');
    $localSubmission = $_FILES['submission_file'] ?? null;
    $hasLocalSubmission = is_array($localSubmission)
        && (int) ($localSubmission['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

    if ($student_note === '' && $cloudSubmission === null && !$hasLocalSubmission) {
        header(
            'Location: professor_announcements.php?prof_id=' . $prof_id
            . '&error=empty_work#announcement-' . $ann_id
        );
        exit();
    }

    // Deadline check.
    $stmtDeadline = $pdo->prepare('SELECT deadline FROM announcements WHERE id = ? LIMIT 1');
    $stmtDeadline->execute([$ann_id]);
    $deadlineData = $stmtDeadline->fetch();

    if ($deadlineData && !empty($deadlineData['deadline'])) {
        $deadlineTimestamp = strtotime($deadlineData['deadline']);
        if ($deadlineTimestamp !== false && time() > $deadlineTimestamp) {
            header(
                'Location: professor_announcements.php?prof_id=' . $prof_id
                . '&error=deadline_passed#announcement-' . $ann_id
            );
            exit();
        }
    }

    $file_path = null;
    $maxFileBytes = 1024 * 1024 * 1024; // 1 GB

    if ($cloudSubmission !== null || $hasLocalSubmission) {
        $submission_size = $cloudSubmission !== null
            ? (int) ($cloudSubmission['size'] ?? 0)
            : (int) ($localSubmission['size'] ?? 0);

        if ($submission_size <= 0) {
            header('Location: professor_announcements.php?prof_id=' . $prof_id . '&error=empty_file');
            exit();
        }
        if ($submission_size > $maxFileBytes) {
            header('Location: professor_announcements.php?prof_id=' . $prof_id . '&error=file_too_large');
            exit();
        }

        $original_name = $cloudSubmission !== null
            ? (string) $cloudSubmission['name']
            : (string) ($localSubmission['name'] ?? '');
        $file_extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
        // Accept common document, archive and image/photo formats.
        $allowed_extensions = [
            'pdf', 'docx', 'doc', 'zip', 'rar', 'txt',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif',
        ];

        if (!in_array($file_extension, $allowed_extensions, true)) {
            header('Location: professor_announcements.php?prof_id=' . $prof_id . '&error=invalid_type');
            exit();
        }

        if ($cloudSubmission !== null) {
            $file_path = $cloudSubmission['path'];
        } else {
            $upload_dir = __DIR__ . '/../uploads/submissions/';
            if (!is_dir($upload_dir)) {
                @mkdir($upload_dir, 0777, true);
            }
            $file_name = 'sub_' . $ann_id . '_' . $student_id . '_' . time() . '.' . $file_extension;
            $tmp_name = (string) ($localSubmission['tmp_name'] ?? '');
            $moved = $tmp_name !== ''
                && is_uploaded_file($tmp_name)
                && @move_uploaded_file($tmp_name, $upload_dir . $file_name);
            if ($moved) {
                // Store a project-relative URL, not an absolute disk path.
                $file_path = 'uploads/submissions/' . $file_name;
            } else {
                header('Location: professor_announcements.php?prof_id=' . $prof_id . '&error=upload_failed');
                exit();
            }
        }
    }

    try {
        $check = $pdo->prepare(
            'SELECT id, file_path FROM announcement_submissions
             WHERE announcement_id = ? AND student_id = ? LIMIT 1'
        );
        $check->execute([$ann_id, $student_id]);
        $existing = $check->fetch();

        if ($existing) {
            if ($file_path === null) {
                $file_path = $existing['file_path'];
            }
            $update = $pdo->prepare(
                'UPDATE announcement_submissions
                 SET submission_text = ?, file_path = ?, submitted_at = NOW()
                 WHERE id = ?'
            );
            $update->execute([$student_note, $file_path, $existing['id']]);
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO announcement_submissions
                    (announcement_id, student_id, submission_text, file_path, submitted_at)
                 VALUES (?, ?, ?, ?, NOW())'
            );
            $insert->execute([$ann_id, $student_id, $student_note, $file_path]);
        }

        markAnnouncementAsRead($pdo, $student_id, $ann_id);
    } catch (Throwable $submissionError) {
        error_log('NoteSphere submission error: ' . $submissionError->getMessage());
        // Clean up a file we stored for this request so nothing orphaned is left.
        if (
            $cloudSubmission === null
            && !empty($file_path)
            && strpos($file_path, 'uploads/submissions/') === 0
            && !ns_is_remote_file($file_path)
            && is_file(__DIR__ . '/../' . $file_path)
        ) {
            @unlink(__DIR__ . '/../' . $file_path);
        }
        header('Location: professor_announcements.php?prof_id=' . $prof_id . '&error=submit_failed#announcement-' . $ann_id);
        exit();
    }

    header(
        'Location: professor_announcements.php?prof_id=' . $prof_id
        . '&submitted=1#announcement-' . $ann_id
    );
    exit();
}

/* ============================================================
   MARK AS READ
   ============================================================ */

if (isset($_GET['mark_done'])) {
    $ann_id = (int) $_GET['mark_done'];
    if ($ann_id > 0) {
        markAnnouncementAsRead($pdo, $student_id, $ann_id);
    }
    header('Location: professor_announcements.php?prof_id=' . $prof_id);
    exit();
}

/* ============================================================
   PAGE DATA
   ============================================================ */

$stmtProf = $pdo->prepare('SELECT full_name FROM users WHERE user_id = ? LIMIT 1');
$stmtProf->execute([$prof_id]);
$profName = $stmtProf->fetchColumn() ?: 'Professor';

$settings = [];
try {
    $settings = $pdo->query('SELECT * FROM system_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $settings = [];
}
// Academic period is managed by the admin (System Settings → school year / semester).
$active_semester = trim((string) (
    $settings['current_semester']
    ?? $settings['current_sem']
    ?? $settings['setting_value']
    ?? '1st Semester'
)) ?: '1st Semester';
$active_year     = trim((string) (
    $settings['current_academic_year']
    ?? $settings['current_sy']
    ?? '2026-2027'
)) ?: '2026-2027';

// ?view=<id> opens a single announcement (e.g. from History), even if already
// read and even if it belongs to another academic period, with all attachments.
$viewAnnId = isset($_GET['view']) ? (int) $_GET['view'] : 0;

$selectAnn =
    'SELECT a.*,
            s.submission_text, s.file_path, s.grade, s.feedback,
            s.submitted_at AS sub_date,
            CASE WHEN s.id IS NOT NULL THEN 1 ELSE 0 END AS has_submission
     FROM announcements a
     LEFT JOIN announcement_submissions s
            ON a.id = s.announcement_id AND s.student_id = ?
     WHERE a.professor_id = ? ';

if ($viewAnnId > 0) {
    $stmtAnn = $pdo->prepare(
        $selectAnn
        . 'AND a.id = ?
           AND (a.status = \'active\' OR a.status IS NULL)
         ORDER BY a.created_at DESC'
    );
    $stmtAnn->execute([$student_id, $prof_id, $viewAnnId]);
} else {
    $stmtAnn = $pdo->prepare(
        $selectAnn
        . 'AND NOT EXISTS (
               SELECT 1 FROM announcement_reads ar
               WHERE ar.announcement_id = a.id AND ar.student_id = ?
           )
           AND (a.status = \'active\' OR a.status IS NULL)
           AND NOT (
               COALESCE(TRIM(a.semester), \'\') <> \'\'
               AND COALESCE(TRIM(a.academic_year), \'\') <> \'\'
               AND (TRIM(a.semester) <> ? OR TRIM(a.academic_year) <> ?)
           )
         ORDER BY a.created_at DESC'
    );
    // Only show announcements for the admin-set current semester + school year;
    // untagged posts stay visible, posts pinned to another period are hidden.
    $stmtAnn->execute([$student_id, $prof_id, $student_id, $active_semester, $active_year]);
}
$announcements = $stmtAnn->fetchAll(PDO::FETCH_ASSOC);

$unreadCount = count($announcements);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prof. <?= ns_escape($profName) ?> · Class Stream | NoteSphere</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <script src="../assets/display-settings-head.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --neon: #39ff14;
            --neon-glow: rgba(57, 255, 20, .12);
            --bg: #080808;
            --card-bg: #0e0e0e;
            --text: #f8fafc;
            --sub-text: #94a3b8;
            --border: #212936;
            --soft: rgba(127, 127, 127, .045);
            --danger: #f87171;
            --warning: #fbbf24;
            --info: #60a5fa;
            --shadow: 0 14px 34px rgba(0, 0, 0, .24);
            --radius: 18px;
        }
        body.light-mode {
            --neon: #087f3e;
            --neon-glow: rgba(8, 127, 62, .13);
            --bg: #f5f7f5;
            --card-bg: #ffffff;
            --text: #0f172a;
            --sub-text: #64748b;
            --border: #dde5dc;
            --soft: rgba(15, 23, 42, .03);
            --danger: #dc2626;
            --warning: #b45309;
            --info: #2563eb;
            --shadow: 0 12px 28px rgba(15, 23, 42, .09);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Plus Jakarta Sans', sans-serif; }
        body {
            min-height: 100vh;
            background: var(--bg);
            color: var(--text);
            overflow-x: hidden;
            transition: background .25s ease, color .25s ease;
        }
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background: radial-gradient(circle at 12% -10%, var(--neon-glow), transparent 42%);
        }
        .shell { width: min(100%, 1080px); margin: 0 auto; padding: 26px 20px 56px; }

        /* Top bar */
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; flex-wrap: wrap; }
        .top-actions { display: flex; align-items: center; gap: 9px; flex-wrap: wrap; }
        .icon-btn {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 42px; height: 42px; padding: 0 12px;
            border: 1px solid var(--border); border-radius: 12px;
            background: var(--card-bg); color: var(--text);
            font-size: .9rem; font-weight: 800; text-decoration: none;
            transition: .2s ease;
        }
        .icon-btn:hover { border-color: var(--neon); color: var(--neon); box-shadow: 0 0 14px var(--neon-glow); }
        .icon-btn.danger:hover { border-color: var(--danger); color: var(--danger); box-shadow: none; }
        .count-pill { border-color: var(--neon); color: var(--neon); background: var(--neon-glow); }

        /* Hero */
        .hero {
            position: relative;
            display: flex; align-items: center; gap: 18px;
            padding: 26px 28px; margin-bottom: 20px;
            border: 1px solid var(--border); border-radius: 20px;
            background: linear-gradient(125deg, var(--card-bg), var(--neon-glow));
            box-shadow: var(--shadow);
        }
        .hero-avatar {
            flex: 0 0 58px; width: 58px; height: 58px;
            display: grid; place-items: center;
            border-radius: 16px; border: 1px solid var(--neon);
            background: var(--neon-glow); color: var(--neon);
            font-size: 1.5rem; font-weight: 800;
        }
        .hero-body { min-width: 0; flex: 1; }
        .hero h1 { font-size: clamp(1.45rem, 3vw, 1.95rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.2; }
        .hero p { margin-top: 5px; color: var(--sub-text); font-size: .9rem; }
        .hero-meta { display: flex; flex-wrap: wrap; gap: 7px; margin-top: 11px; }
        .hero-chip {
            padding: 5px 11px; border: 1px solid var(--border); border-radius: 999px;
            background: var(--card-bg); color: var(--sub-text);
            font-size: .74rem; font-weight: 700;
        }
        .hero-chip.live { border-color: var(--neon); color: var(--neon); background: var(--neon-glow); }

        /* Alerts */
        .alert {
            display: flex; align-items: flex-start; gap: 9px;
            margin-bottom: 16px; padding: 12px 15px;
            border: 1px solid var(--danger); border-radius: 12px;
            background: rgba(248, 113, 113, .1); color: var(--danger);
            font-size: .86rem; font-weight: 700; line-height: 1.5;
        }
        .alert.success { border-color: var(--neon); background: var(--neon-glow); color: var(--neon); }

        /* Feed cards */
        .feed { display: grid; gap: 18px; }
        .card {
            border: 1px solid var(--border); border-radius: var(--radius);
            background: var(--card-bg); box-shadow: var(--shadow);
            padding: 22px 24px;
            transition: border-color .2s ease, transform .2s ease;
        }
        .card:hover { border-color: color-mix(in srgb, var(--neon) 55%, var(--border)); }
        .card-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding-bottom: 15px; margin-bottom: 15px; border-bottom: 1px solid var(--border); }
        .head-left { display: flex; align-items: center; gap: 13px; min-width: 0; }
        .avatar {
            flex: 0 0 42px; width: 42px; height: 42px; border-radius: 12px;
            display: grid; place-items: center;
            border: 1px solid var(--neon); background: var(--neon-glow);
            color: var(--neon); font-weight: 800; font-size: 1.05rem;
        }
        .head-left h2 { font-size: 1.02rem; font-weight: 800; line-height: 1.4; overflow-wrap: anywhere; }
        .posted { display: block; margin-top: 3px; color: var(--sub-text); font-size: .77rem; }
        .status {
            flex: 0 0 auto; padding: 6px 12px; border-radius: 999px;
            border: 1px solid var(--neon); background: var(--neon-glow); color: var(--neon);
            font-size: .72rem; font-weight: 800; letter-spacing: .02em;
        }
        .status.submitted { border-color: var(--info); background: rgba(96, 165, 250, .12); color: var(--info); }
        .status.closed { border-color: var(--warning); background: rgba(251, 191, 36, .12); color: var(--warning); }
        .chips { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
        .chip {
            padding: 4px 10px; border: 1px solid var(--border); border-radius: 8px;
            background: var(--soft); color: var(--sub-text);
            font-size: .72rem; font-weight: 700;
        }
        .chip.category { border-color: var(--neon); color: var(--neon); background: var(--neon-glow); }
        .chip.subject { border-color: var(--info); color: var(--info); background: rgba(96, 165, 250, .1); }
        .message {
            margin-bottom: 14px; padding: 15px 16px;
            border: 1px solid var(--border); border-radius: 13px;
            background: var(--soft);
            font-size: .92rem; line-height: 1.75; overflow-wrap: anywhere;
        }
        .message a { color: var(--neon); font-weight: 700; text-decoration: underline; overflow-wrap: anywhere; }

        /* Resources */
        .resources { margin-bottom: 14px; padding: 14px; border: 1px solid var(--border); border-radius: 14px; background: var(--soft); }
        .res-title { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-bottom: 11px; font-size: .8rem; font-weight: 800; }
        .res-title small { color: var(--sub-text); font-size: .71rem; font-weight: 600; }
        .media-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 8px; margin-bottom: 10px; }
        .thumb {
            position: relative; display: block; overflow: hidden;
            border: 1px solid var(--border); border-radius: 10px; background: #000;
            aspect-ratio: 4 / 3;
        }
        .thumb img { width: 100%; height: 100%; object-fit: cover; opacity: .82; transition: transform .25s ease, opacity .25s ease; }
        .thumb:hover img { transform: scale(1.05); opacity: 1; }
        .thumb-cap {
            position: absolute; inset: auto 0 0 0; padding: 7px 8px;
            background: linear-gradient(transparent, rgba(0, 0, 0, .82));
            color: #fff; font-size: .7rem; font-weight: 800; overflow-wrap: anywhere;
        }
        .res-row {
            display: flex; align-items: center; gap: 11px; flex-wrap: wrap;
            padding: 10px 11px; margin-top: 8px;
            border: 1px solid var(--border); border-radius: 12px; background: var(--card-bg);
        }
        .res-icon {
            flex: 0 0 38px; width: 38px; height: 38px; border-radius: 10px;
            display: grid; place-items: center; font-size: 1.1rem;
            border: 1px solid var(--border); background: var(--neon-glow);
        }
        .res-body { min-width: 0; flex: 1 1 180px; }
        .res-name { font-size: .83rem; font-weight: 800; line-height: 1.45; overflow-wrap: anywhere; }
        .res-sub { margin-top: 3px; color: var(--sub-text); font-size: .71rem; line-height: 1.45; overflow-wrap: anywhere; }
        .res-actions { display: flex; gap: 7px; flex-wrap: wrap; }
        .yt-thumb { position: relative; flex: 0 0 96px; height: 58px; border-radius: 9px; overflow: hidden; border: 1px solid var(--border); background: #111; }
        .yt-thumb img { width: 100%; height: 100%; object-fit: cover; opacity: .85; }
        .yt-play { position: absolute; inset: 0; display: grid; place-items: center; color: #fff; font-size: 1.35rem; text-shadow: 0 2px 8px #000; }

        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            min-height: 34px; padding: 7px 12px;
            border: 1px solid var(--border); border-radius: 9px;
            background: var(--card-bg); color: var(--text);
            font-size: .75rem; font-weight: 800; text-decoration: none;
            cursor: pointer; transition: .2s ease; white-space: nowrap;
        }
        .btn:hover { border-color: var(--neon); color: var(--neon); background: var(--neon-glow); }
        .btn.primary { border-color: var(--neon); background: var(--neon); color: #061006; }
        .btn.primary:hover { opacity: .85; color: #061006; }
        .btn.ghost { background: transparent; }

        /* Deadline + footer */
        .deadline {
            display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
            padding: 12px 0; margin-bottom: 12px; border-top: 1px solid var(--border);
        }
        .due { color: var(--warning); font-size: .83rem; font-weight: 800; }
        .due.over { color: var(--danger); }
        .due-note { color: var(--sub-text); font-size: .74rem; }
        .card-foot {
            display: flex; align-items: center; justify-content: flex-end; gap: 8px; flex-wrap: wrap;
            padding-top: 13px; border-top: 1px solid var(--border);
        }
        .done-note { margin-left: auto; color: var(--info); font-size: .76rem; font-weight: 700; }

        /* Submission form */
        .work-box { display: none; margin-top: 15px; padding-top: 16px; border-top: 1px dashed var(--border); }
        .work-box.open { display: block; }
        .work-box h3 { font-size: .88rem; margin-bottom: 4px; }
        .work-hint { color: var(--sub-text); font-size: .74rem; margin-bottom: 12px; }
        .field { margin-bottom: 12px; }
        .field label { display: block; margin-bottom: 6px; font-size: .78rem; font-weight: 800; }
        .field textarea, .field input[type="file"] {
            width: 100%; padding: 11px 12px;
            border: 1px solid var(--border); border-radius: 10px;
            background: var(--bg); color: var(--text);
            font-size: .88rem; outline: none;
        }
        .field textarea { min-height: 96px; resize: vertical; line-height: 1.6; }
        .field textarea:focus, .field input[type="file"]:focus { border-color: var(--neon); }
        .field-note { margin-top: 5px; color: var(--sub-text); font-size: .71rem; }
        .field-error {
            margin-top: 6px; color: var(--danger); font-size: .75rem; font-weight: 700;
        }
        .work-actions { display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap; margin-top: 6px; }

        /* Empty state */
        .empty {
            padding: 46px 24px; text-align: center;
            border: 1px dashed var(--border); border-radius: var(--radius);
            background: var(--card-bg);
        }
        .empty-icon { font-size: 2rem; }
        .empty strong { display: block; margin-top: 8px; font-size: 1rem; }
        .empty p { margin-top: 7px; color: var(--sub-text); font-size: .85rem; }

        /* Preview modal */
        .modal { position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; padding: 18px; background: rgba(0, 0, 0, .78); }
        .modal.open { display: flex; }
        .modal-box {
            display: flex; flex-direction: column;
            width: min(100%, 940px); height: min(88vh, 820px);
            border: 1px solid var(--border); border-radius: 14px;
            background: var(--card-bg); overflow: hidden;
        }
        .modal-head { display: flex; align-items: center; gap: 10px; padding: 11px 14px; border-bottom: 1px solid var(--border); }
        .modal-title { flex: 1; min-width: 0; font-size: .88rem; font-weight: 800; overflow-wrap: anywhere; }
        .modal-sub { color: var(--sub-text); font-size: .72rem; }
        .modal-body { flex: 1; min-height: 0; background: #fff; }
        .modal-body iframe { display: block; width: 100%; height: 100%; border: 0; }
        .modal-fallback { height: 100%; display: grid; place-items: center; padding: 24px; text-align: center; background: var(--card-bg); color: var(--text); }
        .modal-fallback p { color: var(--sub-text); font-size: .86rem; line-height: 1.6; max-width: 460px; margin-bottom: 14px; }
        .modal-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 11px 14px; border-top: 1px solid var(--border); }
        .modal-foot small { color: var(--sub-text); font-size: .73rem; overflow-wrap: anywhere; }

        @media (max-width: 700px) {
            .shell { padding: 18px 13px 40px; }
            .hero { padding: 20px 18px; gap: 13px; }
            .hero-avatar { flex-basis: 46px; width: 46px; height: 46px; font-size: 1.2rem; }
            .card { padding: 16px 14px; }
            .card-head { gap: 9px; }
            .res-row { align-items: flex-start; }
            .res-actions { width: 100%; }
            .res-actions .btn { flex: 1 1 120px; }
            .modal { padding: 8px; }
            .modal-box { height: 92vh; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { transition-duration: .01ms !important; animation-duration: .01ms !important; }
        }
        @supports (-webkit-touch-callout: none) {
            input, textarea { font-size: 16px; }
        }
    </style>
</head>
<body>
<div class="shell">

    <div class="topbar">
        <a href="student_home.php" class="back-btn" title="Back to Dashboard" aria-label="Back to Dashboard">✕</a>
        <div class="top-actions">
            <a href="professor_announcement_history.php?prof_id=<?= (int) $prof_id ?>" class="icon-btn" title="Announcement history">🕘 History</a>
            <a href="messages.php?prof_id=<?= (int) $prof_id ?>" class="icon-btn" title="Consultation chat">💬</a>
            <span class="icon-btn count-pill" title="Unread announcements"><?= $unreadCount ?> new</span>
        </div>
    </div>

    <header class="hero">
        <div class="hero-avatar"><?= ns_escape(strtoupper(substr($profName, 0, 1))) ?></div>
        <div class="hero-body">
            <h1>Prof. <?= ns_escape($profName) ?></h1>
            <p>Class stream &amp; coursework updates — everything your professor shares is here.</p>
            <div class="hero-meta">
                <span class="hero-chip live"><?= ns_escape($active_semester . ' | ' . $active_year) ?></span>
                <span class="hero-chip"><?= $unreadCount ?> unread post<?= $unreadCount === 1 ? '' : 's' ?></span>
            </div>
        </div>
    </header>

    <?php if (isset($_GET['error'])): ?>
        <?php
        $errorTexts = [
            'empty_work'     => 'Your work is empty. Write a comment or attach a file before turning it in.',
            'deadline_passed' => 'This task can no longer be submitted because the deadline has passed.',
            'empty_file'     => 'The selected file is empty. Please choose a valid file.',
            'file_too_large' => 'The file is too large. The maximum submission size is 1 GB.',
            'invalid_type'   => 'Unsupported file type. Accepted: PDF, DOC, DOCX, ZIP, RAR, TXT + images (JPG, JPEG, PNG, GIF, WEBP, BMP, HEIC).',
            'upload_failed'  => 'The file could not be saved. Please try again or contact the administrator.',
            'submit_failed'  => 'Your work could not be submitted. Please try again.',
        ];
        $errorKey = (string) $_GET['error'];
        ?>
        <?php if (isset($errorTexts[$errorKey]) && $errorKey !== 'empty_work'): ?>
            <div class="alert" role="alert"><span aria-hidden="true">⚠️</span><span><?= ns_escape($errorTexts[$errorKey]) ?></span></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (isset($_GET['submitted'])): ?>
        <div class="alert success" role="status"><span aria-hidden="true">✅</span><span>Your work has been submitted successfully.</span></div>
    <?php endif; ?>

    <?php if (empty($announcements)): ?>
        <div class="empty">
            <div class="empty-icon">📭</div>
            <strong>You're all caught up.</strong>
            <p>No new active announcements. Read posts and grades are in Announcement History.</p>
        </div>
    <?php else: ?>
        <div class="feed">
            <?php foreach ($announcements as $ann): ?>
                <?php
                $annId       = (int) ($ann['id'] ?? 0);
                $hasDeadline = !empty($ann['deadline']);
                $deadlineTs  = $hasDeadline ? strtotime($ann['deadline']) : false;
                $isExpired   = $hasDeadline && $deadlineTs !== false && time() > $deadlineTs;
                $hasWork     = !empty($ann['has_submission']);
                $category    = trim((string) ($ann['category'] ?? 'Announcement'));
                $subject     = trim((string) ($ann['subject'] ?? ''));
                $course      = trim((string) ($ann['target_course'] ?? ''));
                $yearLevel   = trim((string) ($ann['year_level'] ?? ''));
                $section     = trim((string) ($ann['section'] ?? ''));
                $attachments = ns_get_attachments($pdo, $annId, $ann['attachment'] ?? null);

                $images = [];
                $files  = [];
                foreach ($attachments as $index => $attachment) {
                    $stored = trim((string) ($attachment['file_path'] ?? ''));
                    $ext    = strtolower(pathinfo((string) (parse_url($stored, PHP_URL_PATH) ?: $stored), PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'svg'], true)) {
                        $images[$index] = $attachment;
                    } else {
                        $files[$index] = $attachment;
                    }
                }

                // Every link field the professor can fill in "Add Announcement".
                $links = [];
                $linkFields = [
                    'meet_link'    => 'meet',
                    'quiz_link'    => 'form',
                    'youtube_link' => 'youtube',
                    'video_link'   => 'link',
                ];
                foreach ($linkFields as $field => $forcedKind) {
                    $raw = trim((string) ($ann[$field] ?? ''));
                    if ($raw === '') {
                        continue;
                    }
                    $parsed = parse_url($raw);
                    if (
                        !in_array(strtolower((string) ($parsed['scheme'] ?? '')), ['http', 'https'], true)
                        || empty($parsed['host'])
                    ) {
                        continue;
                    }
                    $info = ns_link_info($raw);
                    if ($forcedKind === 'meet' && $info['kind'] === 'link') {
                        $info['kind'] = 'meet';
                        $info['icon'] = '📹';
                        $info['label'] = 'Google Meet class';
                        $info['hint'] = 'Join the online class at the scheduled time.';
                    }
                    if ($forcedKind === 'form' && $info['kind'] === 'link') {
                        $info['kind'] = 'form';
                        $info['icon'] = '📝';
                        $info['label'] = 'Google Form / Quiz';
                        $info['hint'] = 'Open the quiz or exam prepared by your professor.';
                    }
                    $links[] = $info;
                }

                $statusClass = $hasWork ? 'submitted' : ($isExpired ? 'closed' : '');
                $statusText  = $hasWork ? 'Submitted' : ($isExpired ? 'Closed' : 'New');
                ?>
                <article class="card" id="announcement-<?= $annId ?>">
                    <div class="card-head">
                        <div class="head-left">
                            <div class="avatar" aria-hidden="true"><?= ns_escape(strtoupper(substr($profName, 0, 1))) ?></div>
                            <div>
                                <h2><?= ns_escape($ann['title'] ?? 'Announcement') ?></h2>
                                <span class="posted">Posted <?= ns_escape(date('M d, Y · h:i A', strtotime((string) ($ann['created_at'] ?? 'now')))) ?></span>
                            </div>
                        </div>
                        <span class="status <?= $statusClass ?>"><?= $statusText ?></span>
                    </div>

                    <div class="chips">
                        <?php if ($category !== ''): ?><span class="chip category"><?= ns_escape($category) ?></span><?php endif; ?>
                        <?php if ($subject !== ''): ?><span class="chip subject">📘 <?= ns_escape($subject) ?></span><?php endif; ?>
                        <?php if ($course !== ''): ?><span class="chip">🎓 <?= ns_escape($course) ?></span><?php endif; ?>
                        <?php if ($yearLevel !== ''): ?><span class="chip">📅 <?= ns_escape($yearLevel) ?></span><?php endif; ?>
                        <?php if ($section !== ''): ?><span class="chip">👥 Section <?= ns_escape($section) ?></span><?php endif; ?>
                    </div>

                    <div class="message"><?= ns_render_message($ann['message'] ?? '') ?></div>

                    <?php if (!empty($attachments) || !empty($links)): ?>
                        <section class="resources">
                            <div class="res-title">
                                <span>📎 Materials from your professor</span>
                                <small>Preview first — download only when you need a copy.</small>
                            </div>

                            <?php if (!empty($images)): ?>
                                <div class="media-grid">
                                    <?php foreach ($images as $index => $attachment): ?>
                                        <?php
                                        $stored = trim((string) ($attachment['file_path'] ?? ''));
                                        $name   = trim((string) ($attachment['original_name'] ?? basename(str_replace('\\', '/', $stored))));
                                        if ($name === '') { $name = 'Image'; }
                                        $previewHref = 'professor_announcements.php?prof_id=' . $prof_id
                                            . '&preview_attachment=' . $annId . '&preview_file=' . (int) $index;
                                        ?>
                                        <a class="thumb" href="<?= ns_escape($previewHref) ?>" title="Preview <?= ns_escape($name) ?>">
                                            <img src="<?= ns_escape(ns_attachment_url($stored)) ?>" alt="<?= ns_escape($name) ?>" loading="lazy">
                                            <span class="thumb-cap">◉ <?= ns_escape($name) ?></span>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <?php foreach ($files as $index => $attachment): ?>
                                <?php
                                $stored    = trim((string) ($attachment['file_path'] ?? ''));
                                $name      = trim((string) ($attachment['original_name'] ?? basename(str_replace('\\', '/', $stored))));
                                if ($name === '') { $name = 'Attachment'; }
                                $pathExt   = (string) (parse_url($stored, PHP_URL_PATH) ?: $stored);
                                $ext       = strtolower(pathinfo($pathExt, PATHINFO_EXTENSION));
                                $url       = ns_attachment_url($stored);
                                $canPreview = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'svg', 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'mp3', 'wav', 'm4a', 'aac', 'flac', 'txt', 'log', 'md', 'json', 'xml', 'csv'], true)
                                    || in_array($ext, NS_OFFICE_EXTENSIONS, true);
                                $previewHref = 'professor_announcements.php?prof_id=' . $prof_id
                                    . '&preview_attachment=' . $annId . '&preview_file=' . (int) $index;
                                $isRemote = (bool) preg_match('~^https?://~i', $stored);
                                ?>
                                <div class="res-row">
                                    <div class="res-icon" aria-hidden="true"><?= ns_escape(ns_file_icon($ext)) ?></div>
                                    <div class="res-body">
                                        <div class="res-name"><?= ns_escape($name) ?></div>
                                        <div class="res-sub">
                                            <?= $ext !== '' ? ns_escape(strtoupper($ext)) . ' file' : 'Attachment' ?>
                                            · <?= $canPreview ? 'Preview available' : 'Download to open' ?>
                                        </div>
                                    </div>
                                    <div class="res-actions">
                                        <a class="btn" href="<?= ns_escape($previewHref) ?>"><span aria-hidden="true">◉</span> Preview</a>
                                        <?php if (!$isRemote && $url !== '#'): ?>
                                            <a class="btn" href="<?= ns_escape($url) ?>" download="<?= ns_escape($name) ?>"><span aria-hidden="true">⬇</span> Download</a>
                                        <?php else: ?>
                                            <a class="btn" href="<?= ns_escape($url) ?>" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">↗</span> Open</a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <?php foreach ($links as $link): ?>
                                <?php
                                $youtubeThumb = $link['kind'] === 'youtube' && ns_youtube_id($link['url']) !== null
                                    ? 'https://i.ytimg.com/vi/' . ns_youtube_id($link['url']) . '/hqdefault.jpg'
                                    : '';
                                ?>
                                <div class="res-row">
                                    <?php if ($youtubeThumb !== ''): ?>
                                        <div class="yt-thumb" aria-hidden="true">
                                            <img src="<?= ns_escape($youtubeThumb) ?>" alt="" loading="lazy" onerror="this.style.display='none'">
                                            <span class="yt-play">▶</span>
                                        </div>
                                    <?php else: ?>
                                        <div class="res-icon" aria-hidden="true"><?= ns_escape($link['icon']) ?></div>
                                    <?php endif; ?>
                                    <div class="res-body">
                                        <div class="res-name"><?= ns_escape($link['label']) ?></div>
                                        <div class="res-sub"><?= ns_escape($link['hint']) ?><?= $link['host'] !== '' ? ' · ' . ns_escape($link['host']) : '' ?></div>
                                    </div>
                                    <div class="res-actions">
                                        <button type="button" class="btn"
                                            data-preview-title="<?= ns_escape($link['label']) ?>"
                                            data-preview-url="<?= ns_escape($link['url']) ?>"
                                            data-preview-embed="<?= ns_escape($link['embed'] ?? '') ?>"
                                            onclick="nsOpenPreview(this)">
                                            <span aria-hidden="true">◉</span> Preview
                                        </button>
                                        <a class="btn" href="<?= ns_escape($link['url']) ?>" target="_blank" rel="noopener noreferrer">
                                            <span aria-hidden="true">↗</span> Open
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </section>
                    <?php endif; ?>

                    <?php if ($hasDeadline): ?>
                        <div class="deadline">
                            <span class="due <?= $isExpired ? 'over' : '' ?>">
                                ⏳ Due <?= ns_escape(date('M d, Y · h:i A', $deadlineTs ?: time())) ?>
                                <?= $isExpired ? ' — deadline passed' : '' ?>
                            </span>
                            <span class="due-note"><?= $isExpired ? 'Submissions are closed.' : 'Submit your work before the deadline.' ?></span>
                        </div>
                    <?php endif; ?>

                    <div class="card-foot">
                        <?php if ($hasWork): ?>
                            <span class="done-note">✅ Work submitted</span>
                        <?php endif; ?>
                        <a href="professor_announcements.php?prof_id=<?= (int) $prof_id ?>&amp;mark_done=<?= $annId ?>"
                           class="btn ghost">Mark as Read</a>
                        <?php if (!$isExpired && !$hasWork): ?>
                            <button type="button" class="btn primary" onclick="nsToggleWork(<?= $annId ?>)" aria-controls="work-<?= $annId ?>">
                                Add Work
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if (!$isExpired && !$hasWork): ?>
                        <div class="work-box" id="work-<?= $annId ?>">
                            <h3>Turn in your work</h3>
                            <p class="work-hint">Add a comment, attach a file, or both. An empty submission cannot be sent.</p>
                            <form method="POST" enctype="multipart/form-data" onsubmit="return nsValidateWork(this)">
                                <input type="hidden" name="announcement_id" value="<?= $annId ?>">
                                <input type="hidden" name="submit_task" value="1">
                                <div class="field">
                                    <label for="note-<?= $annId ?>">Your comment / answer</label>
                                    <textarea id="note-<?= $annId ?>" name="student_note" placeholder="Type your answer, questions, or submission details..."></textarea>
                                    <p class="field-error" aria-live="polite" hidden></p>
                                </div>
                                <div class="field">
                                    <label for="file-<?= $annId ?>">Attach a file (optional)</label>
                                    <input type="file" id="file-<?= $annId ?>" name="submission_file"
                                           accept=".pdf,.doc,.docx,.zip,.rar,.txt,.jpg,.jpeg,.png,.gif,.webp,.bmp,.heic,.heif,image/*"
                                           data-max-bytes="1073741824"
                                           onchange="nsCheckWorkFile(this)">
                                    <p class="field-note file-size-hint">Accepted: PDF, DOC, DOCX, ZIP, RAR, TXT + images (JPG, JPEG, PNG, GIF, WEBP, BMP, HEIC) · Max 1 GB.</p>
                                </div>
                                <div class="work-actions">
                                    <button type="button" class="btn ghost" onclick="nsToggleWork(<?= $annId ?>)">Cancel</button>
                                    <button type="submit" name="submit_task" value="1" class="btn primary" onclick="nsOnTurnIn(this)">
                                        Turn In Work
                                    </button>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Link preview dialog (YouTube, Google Forms, Drive and other resources) -->
<div class="modal" id="nsPreviewModal" role="dialog" aria-modal="true" aria-label="Resource preview" onclick="if(event.target===this)nsClosePreview()">
    <div class="modal-box">
        <div class="modal-head">
            <span aria-hidden="true">◉</span>
            <div style="min-width:0;flex:1">
                <div class="modal-title" id="nsPreviewTitle">Preview</div>
                <div class="modal-sub">Shared by your professor</div>
            </div>
            <button type="button" class="btn" onclick="nsClosePreview()" aria-label="Close preview">✕</button>
        </div>
        <div class="modal-body" id="nsPreviewBody"></div>
        <div class="modal-foot">
            <small id="nsPreviewUrl"></small>
            <a class="btn" id="nsPreviewOpen" href="#" target="_blank" rel="noopener noreferrer">↗ Open original</a>
        </div>
    </div>
</div>

<script>
    /* ---------- Work box ---------- */
    function nsToggleWork(id) {
        const box = document.getElementById('work-' + id);
        if (box) {
            const opening = !box.classList.contains('open');
            box.classList.toggle('open', opening);
            if (opening) {
                const field = box.querySelector('textarea');
                if (field) field.focus();
            }
        }
    }

    /* ---------- Empty-work validation (client side + server fallback) ---------- */
    const nsProfessorAnnouncementUrl = 'professor_announcements.php?prof_id=<?= (int) $prof_id ?>';
    const NS_MAX_WORK_BYTES = 1024 * 1024 * 1024;

    function nsFormatBytes(bytes) {
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(2) + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(2) + ' MB';
        if (bytes >= 1024) return (bytes / 1024).toFixed(2) + ' KB';
        return bytes + ' bytes';
    }

    function nsShowWorkError(form, message) {
        const error = form.querySelector('.field-error');
        if (error) { error.textContent = message; error.hidden = false; }
        const submit = form.querySelector('button[type="submit"]');
        if (submit && submit.dataset.originalText) {
            submit.textContent = submit.dataset.originalText;
        }
        if (window.NSLoadingBar) window.NSLoadingBar.hide();
    }

    function nsShowEmptyWork() {
        const message = 'Please write a comment or attach a file before turning in your work.';
        if (window.NSLoadingBar) window.NSLoadingBar.hide();

        if (window.Swal) {
            Swal.fire({
                icon: 'warning',
                title: 'No Work to Submit',
                text: message,
                confirmButtonText: 'OK',
                showCancelButton: false,
                allowOutsideClick: false
            }).then(function () {
                // Empty work was not sent; return only to Professor Announcements.
                window.location.href = nsProfessorAnnouncementUrl;
            });
        } else {
            window.alert(message);
            window.location.href = nsProfessorAnnouncementUrl;
        }
    }

    function nsCheckWorkFile(input) {
        const hint = input.parentElement.querySelector('.file-size-hint');
        const file = input.files && input.files[0];
        if (!file) {
            if (hint) hint.textContent = 'Accepted: PDF, DOC, DOCX, ZIP, RAR, TXT + images (JPG, JPEG, PNG, GIF, WEBP, BMP, HEIC) · Max 1 GB.';
            return true;
        }
        if (file.size > NS_MAX_WORK_BYTES) {
            const message = 'The selected file is ' + nsFormatBytes(file.size) + '. The maximum size is 1 GB.';
            window.alert(message);
            input.value = '';
            if (hint) hint.textContent = message;
            return false;
        }
        if (hint) hint.textContent = 'Selected: ' + file.name + ' (' + nsFormatBytes(file.size) + ')';
        const form = input.closest('form');
        if (form) { const error = form.querySelector('.field-error'); if (error) error.hidden = true; }
        return true;
    }

    function nsValidateWork(form) {
        const note = form.querySelector('textarea[name="student_note"]');
        const file = form.querySelector('input[name="submission_file"]');
        const hasNote = !!note && note.value.trim() !== '';
        const hasFile = !!file && file.files && file.files.length > 0;
        const hasCloudFile = Array.prototype.some.call(
            form.querySelectorAll('input[type="hidden"]'),
            function (hidden) {
                return (hidden.name === 'submission_file__url' || hidden.name === 'submission_file__urls[]')
                    && hidden.value.trim() !== '';
            }
        );

        if (!hasNote && !hasFile && !hasCloudFile) {
            nsShowEmptyWork();
            return false;
        }
        if (hasFile && !nsCheckWorkFile(file)) {
            nsShowWorkError(form, 'Please choose a smaller file before turning in your work.');
            return false;
        }
        const error = form.querySelector('.field-error');
        if (error) error.hidden = true;
        return true;
    }

<?php if (($_GET['error'] ?? '') === 'empty_work'): ?>
    nsShowEmptyWork();
<?php endif; ?>

    document.addEventListener('input', function (event) {
        if (event.target && event.target.name === 'student_note') {
            const form = event.target.closest('form');
            if (form) { const error = form.querySelector('.field-error'); if (error) error.hidden = true; }
        }
    });

    function nsOnTurnIn(button) {
        if (window.NSLoadingBar) window.NSLoadingBar.show('Submitting your work…');
        button.dataset.originalText = button.textContent;
        button.textContent = 'Submitting…';
        setTimeout(function () {
            if (button.isConnected) {
                button.textContent = button.dataset.originalText || 'Turn In Work';
                if (window.NSLoadingBar) window.NSLoadingBar.hide();
            }
        }, 30000);
    }

    /* ---------- Resource link preview ---------- */
    function nsOpenPreview(button) {
        const title = button.dataset.previewTitle || 'Preview';
        const url   = button.dataset.previewUrl || '';
        const embed = button.dataset.previewEmbed || '';
        const modal = document.getElementById('nsPreviewModal');
        const body  = document.getElementById('nsPreviewBody');

        document.getElementById('nsPreviewTitle').textContent = title;
        document.getElementById('nsPreviewUrl').textContent = url;
        document.getElementById('nsPreviewOpen').href = url || '#';
        body.innerHTML = '';

        if (embed) {
            const frame = document.createElement('iframe');
            frame.src = embed;
            frame.title = title;
            frame.allow = 'camera; microphone; fullscreen; autoplay';
            frame.setAttribute('allowfullscreen', '');
            frame.referrerPolicy = 'no-referrer-when-downgrade';
            body.appendChild(frame);
        } else {
            const fallback = document.createElement('div');
            fallback.className = 'modal-fallback';
            fallback.innerHTML = '<div><p style="font-size:1.6rem;margin-bottom:8px">🔗</p>'
                + '<p>This link cannot be shown inside NoteSphere. Open it in a new tab to view it.</p></div>';
            body.appendChild(fallback);
        }
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }

    function nsClosePreview() {
        const modal = document.getElementById('nsPreviewModal');
        const body  = document.getElementById('nsPreviewBody');
        if (!modal) return;
        modal.classList.remove('open');
        body.innerHTML = '';
        document.body.style.overflow = '';
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') nsClosePreview();
    });

    /* ---------- Theme (works with the shared NoteSphere theme control) ---------- */
    function nsApplyTheme() {
        let theme = 'dark';
        try {
            theme = localStorage.getItem('notesphere-theme')
                || localStorage.getItem('notesphere_theme')
                || localStorage.getItem('theme')
                || 'dark';
        } catch (e) {}
        document.body.classList.toggle('light-mode', String(theme).toLowerCase() === 'light');
    }
    nsApplyTheme();
    window.addEventListener('storage', nsApplyTheme);
</script>
<script src="../assets/ns_loading_bar.js"></script>
<script src="../assets/cloudinary_upload.js"></script>
<script src="../assets/dashboard-theme-body.js" defer></script>
<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
