<?php
session_name('NOTESPHERESESSID');
session_start();
require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/gemini_content_moderation.php';
require_once __DIR__ . '/../includes/note_ai_review.php';
require_once __DIR__ . '/../includes/id_alert.php';
require_once __DIR__ . '/../includes/user_notifications.php';

/* NoteSphere - Student Upload / Create Note
   Upgrade: camera capture + multi-image attachments in one note.
   Existing theme, storage quota, institute routing, CSRF, and pending review are retained.
*/
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: ../auth/login.php'); exit;
}
$userId = (int)$_SESSION['user_id'];
if (empty($_SESSION['notesphere_upload_csrf'])) $_SESSION['notesphere_upload_csrf'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['notesphere_upload_csrf'];
$projectRoot = dirname(__DIR__);
$uploadDirectory = $projectRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'notes';
$uploadRelativeDirectory = 'uploads/notes';
$allowedExtensions = ['pdf','doc','docx','ppt','jpg','jpeg','png'];
$imageExtensions = ['jpg','jpeg','png'];
ns_note_ai_ensure_columns($conn);

$error = ''; $success = ''; $rejectNotice = ''; $activeType = '';
$title = ''; $description = ''; $institute = strtoupper(trim($_GET['institute'] ?? '')); $content = '';
$storageLimitBytes = 0; $usedStorageBytes = 0; $remainingStorageBytes = 0; $storageLoaded = false;

function getInstituteBackUrl(): string {
    $fallback = 'student_home.php'; $allowed = ['ICS','IBE','ITE']; $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer === '') return $fallback;
    $parts = parse_url($referer); if (!is_array($parts)) return $fallback;
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $refHost = strtolower((string)($parts['host'] ?? $host));
    if ($host !== '' && $refHost !== $host) return $fallback;
    if (basename(str_replace('\\','/',(string)($parts['path'] ?? ''))) !== 'view_notes.php') return $fallback;
    $query = []; parse_str((string)($parts['query'] ?? ''), $query);
    $origin = strtoupper(trim((string)($query['institute'] ?? '')));
    return in_array($origin, $allowed, true) ? 'view_notes.php?institute=' . rawurlencode($origin) : $fallback;
}
$backUrl = getInstituteBackUrl();
function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function formatBytes(mixed $bytes): string {
    $bytes = max(0,(float)$bytes);
    if ($bytes >= 1099511627776) return number_format($bytes/1099511627776,2).' TB';
    if ($bytes >= 1073741824) return number_format($bytes/1073741824,2).' GB';
    if ($bytes >= 1048576) return number_format($bytes/1048576,2).' MB';
    if ($bytes >= 1024) return number_format($bytes/1024,2).' KB';
    return number_format($bytes,0).' bytes';
}
function resolveNoteFile(string $path, string $root): ?string {
    $path = trim(str_replace('\\','/',$path));
    if ($path === '' || strpos($path,'://') !== false) return null;
    $path = ltrim($path,'/'); if (strpos($path,'../') !== false) return null;
    $full = $root . DIRECTORY_SEPARATOR . str_replace('/',DIRECTORY_SEPARATOR,$path);
    $realRoot = realpath($root); $realFile = realpath($full);
    if ($realRoot === false || $realFile === false || !is_file($realFile)) return null;
    $prefix = rtrim($realRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
    return strpos($realFile,$prefix) === 0 ? $realFile : null;
}
function getStudentUsedStorage(PDO $conn, int $userId, string $root): int {
    $unique = []; $total = 0;
    $stmt = $conn->prepare('SELECT file_path, thumbnail FROM notes WHERE user_id = ?');
    $stmt->execute([$userId]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) foreach (['file_path','thumbnail'] as $col) {
        $path = (string)($row[$col] ?? '');
        // Cloudinary assets are not on this filesystem; their size is tracked
        // through note_attachments below when available.
        if (ns_is_remote_file($path)) continue;
        $full = resolveNoteFile($path,$root);
        if ($full === null || isset($unique[$full])) continue;
        $unique[$full] = true; clearstatcache(true,$full); $size = filesize($full);
        if ($size !== false) $total += (int)$size;
    }
    // The migration creates this table. If it is missing, surface a clear setup error rather than silently excluding attachment storage.
    $stmt = $conn->prepare('SELECT file_path, file_size FROM note_attachments WHERE user_id = ?');
    $stmt->execute([$userId]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $path = (string)($row['file_path'] ?? '');
        if (ns_is_remote_file($path)) { $total += max(0,(int)($row['file_size'] ?? 0)); continue; }
        $full = resolveNoteFile($path,$root);
        if ($full === null || isset($unique[$full])) continue;
        $unique[$full] = true; clearstatcache(true,$full); $size = filesize($full);
        if ($size !== false) $total += (int)$size;
    }
    return $total;
}
function refreshStudentStorage(PDO $conn, int $userId, string $root): array {
    if (!ns_storage_limit_active()) {
        // No total quota: keep usage display, but never block an upload.
        try { $used = getStudentUsedStorage($conn, $userId, $root); } catch (Throwable $ignore) { $used = 0; }
        return ['limit' => PHP_INT_MAX, 'used' => $used, 'remaining' => PHP_INT_MAX];
    }

    $row = $conn->query('SELECT student_storage_gb FROM system_storage WHERE id = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$row || !isset($row['student_storage_gb'])) throw new RuntimeException('Student storage settings were not found. Please contact the administrator.');
    $gb = (float)$row['student_storage_gb'];
    if (!is_finite($gb) || $gb < 0) throw new RuntimeException('The configured student storage limit is invalid.');
    $limit = (int)round($gb * 1024 * 1024 * 1024); $used = getStudentUsedStorage($conn,$userId,$root);
    return ['limit'=>$limit,'used'=>$used,'remaining'=>max(0,$limit-$used)];
}
function ensureStorageAvailable(int $size, int $remaining): void {
    if (!ns_storage_limit_active()) return;

    if ($size < 0) throw new RuntimeException('Unable to determine the file size.');
    if ($size > $remaining) throw new RuntimeException('Not enough storage space. Your remaining storage is '.formatBytes($remaining).'. Please remove some files or contact the administrator.');
}
function noteUploadFailureReason(string $tmpName, string $destination): string {
    $reasons=[];
    $destinationDirectory=dirname($destination);
    if ($tmpName==='') $reasons[]='PHP did not provide a temporary upload path.';
    elseif (!is_file($tmpName)) $reasons[]='The temporary uploaded file no longer exists.';
    elseif (!is_readable($tmpName)) $reasons[]='The temporary uploaded file is not readable.';
    elseif (!is_uploaded_file($tmpName)) $reasons[]='PHP cannot verify that this file was uploaded in this request.';

    if (!is_dir($destinationDirectory)) $reasons[]='The destination directory does not exist.';
    elseif (!is_writable($destinationDirectory)) $reasons[]='The destination directory is not writable.';
    elseif (is_file($destination) && !is_writable($destination)) $reasons[]='The destination file exists and is not writable.';

    $lastError=error_get_last();
    if (is_array($lastError) && trim((string)($lastError['message'] ?? '')) !== '') {
        $reasons[]='PHP last error: '.trim((string)$lastError['message']);
    }

    if (!$reasons) $reasons[]='PHP move_uploaded_file() returned false. Check PHP upload limits, server permissions, or try Cloudinary/cloud storage.';

    $message='Unable to save one of the selected files. Reason: '.implode(' ',$reasons);
    error_log($message.' | Temporary: '.$tmpName.' | Destination: '.$destination);
    return $message;
}
function uploadErrorMessage(int $code): string {
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) return 'A selected file exceeds the configured PHP upload limit. This is a server setting, not your NoteSphere storage quota.';
    if ($code === UPLOAD_ERR_PARTIAL) return 'A file was only partially uploaded. Please try again.';
    if ($code === UPLOAD_ERR_NO_TMP_DIR) return 'The server temporary upload directory is missing.';
    if ($code === UPLOAD_ERR_CANT_WRITE) return 'The server could not write an uploaded file.';
    return 'The upload failed. Please check your files and try again.';
}
function normalizeMultiFiles(array $files): array {
    $out = []; if (!isset($files['name']) || !is_array($files['name'])) return $out;
    $count = count($files['name']);
    for ($i=0; $i<$count; $i++) {
        $out[] = ['name'=>$files['name'][$i] ?? '', 'type'=>$files['type'][$i] ?? '', 'tmp_name'=>$files['tmp_name'][$i] ?? '', 'error'=>(int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE), 'size'=>(int)($files['size'][$i] ?? 0)];
    }
    return $out;
}
try {
    $s = refreshStudentStorage($conn,$userId,$projectRoot);
    $storageLimitBytes=$s['limit']; $usedStorageBytes=$s['used']; $remainingStorageBytes=$s['remaining']; $storageLoaded=true;
} catch (Throwable $e) {
    error_log('NoteSphere upload storage error: '.$e->getMessage());
    $error = (strpos(strtolower($e->getMessage()),'note_attachments') !== false) ? 'Please import the NoteSphere multi-image database migration before uploading notes.' : 'Unable to load your storage information. Please try again later.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $activeType=(string)($_POST['note_type'] ?? 'upload'); $title=trim((string)($_POST['title'] ?? ''));
    $description=trim((string)($_POST['description'] ?? '')); $institute=trim((string)($_POST['institute'] ?? ''));
    $content=trim((string)($_POST['content'] ?? '')); $postedToken=(string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)($_SESSION['notesphere_upload_csrf'] ?? ''),$postedToken)) $error='Your session verification failed. Please refresh the page and try again.';
    elseif (!$storageLoaded) $error='Storage information is unavailable. Please import the multi-image migration if it has not been installed, then try again.';
    elseif (!in_array($activeType,['upload','created'],true)) $error='Please select a valid note creation method.';
    elseif ($title === '' || mb_strlen($title)>255) $error='Please enter a title with no more than 255 characters.';
    elseif (!in_array($institute,['ICS','IBE','ITE'],true)) $error='Please select a valid institute.';
    elseif (mb_strlen($description)>10000) $error='Your description is too long.';
    else {
        $savedPaths=[]; $savedAbsolutePaths=[]; $attachmentPaths=[]; $transactionStarted=false;
        try {
            $s=refreshStudentStorage($conn,$userId,$projectRoot); $storageLimitBytes=$s['limit']; $usedStorageBytes=$s['used']; $remainingStorageBytes=$s['remaining'];
            if (!ns_cloudinary_enabled()) {
                if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory,0755,true) && !is_dir($uploadDirectory)) throw new RuntimeException('Unable to create the notes upload directory.');
                if (!is_writable($uploadDirectory)) throw new RuntimeException('The notes upload directory is not writable.');
            }
            $noteContent=null; $mainPath=null; $totalIncomingBytes=0; $uploadedItems=[];
            if ($activeType === 'created') {
                if ($content==='') throw new RuntimeException('Please write something in your note before saving.');
                $noteContent=$content;
                $plainText=$title.PHP_EOL.str_repeat('=',min(60,max(1,mb_strlen($title)))).PHP_EOL.PHP_EOL.$content;
                $totalIncomingBytes=strlen($plainText); ensureStorageAvailable($totalIncomingBytes,$remainingStorageBytes);
                $name='created_'.$userId.'_'.bin2hex(random_bytes(12)).'.txt';
                $mainPath=ns_store_text_file($plainText,$name,'notes');
                $savedPaths[]=$mainPath;
                if (!ns_is_remote_file($mainPath)) $savedAbsolutePaths[]=$uploadDirectory.DIRECTORY_SEPARATOR.basename($mainPath);
            } else {
                // Existing single-file field remains supported. A photo-only submission may use the multiple-photo picker instead.
                $cloudSingle=ns_cloud_upload_from_request('note_file');
                $cloudImages=ns_cloud_uploads_from_request('note_images');
                $single=$_FILES['note_file'] ?? null;
                $hasSingle=$cloudSingle!==null || (is_array($single) && (int)($single['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE);
                $images=normalizeMultiFiles($_FILES['note_images'] ?? []);
                $images=array_values(array_filter($images,fn($f)=>$f['error']!==UPLOAD_ERR_NO_FILE));
                if (count($images)+count($cloudImages) > 30) throw new RuntimeException('You can upload a maximum of 30 images per note.');
                if (!$hasSingle && !$images && !$cloudImages) throw new RuntimeException('Please choose a file or add at least one photo.');
                if ($cloudSingle !== null) {
                    $original=(string)$cloudSingle['name']; $size=(int)$cloudSingle['size']; $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
                    if ($size<=0) throw new RuntimeException('The selected file is empty.');
                    if ($size > 1024 * 1024 * 1024) throw new RuntimeException('File too large. Max 1 GB per file.');
                    if (!in_array($ext,$allowedExtensions,true)) throw new RuntimeException('This file type is not supported.');
                    $uploadedItems[]=['cloud'=>true,'path'=>$cloudSingle['path'],'original'=>$original,'size'=>$size,'ext'=>$ext,'mime'=>(string)$cloudSingle['mime'],'main'=>true]; $totalIncomingBytes += $size;
                } elseif (is_array($single) && $hasSingle) {
                    $code=(int)($single['error'] ?? UPLOAD_ERR_NO_FILE); if ($code!==UPLOAD_ERR_OK) throw new RuntimeException(uploadErrorMessage($code));
                    $tmp=(string)($single['tmp_name'] ?? ''); $original=(string)($single['name'] ?? ''); $size=(int)($single['size'] ?? 0); $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
                    if ($tmp==='' || !is_uploaded_file($tmp)) throw new RuntimeException('The uploaded file could not be verified.');
                    if ($size<=0) throw new RuntimeException('The selected file is empty.');
                    if ($size > 1024 * 1024 * 1024) throw new RuntimeException('File too large. Max 1 GB per file.');
                    if (!in_array($ext,$allowedExtensions,true)) throw new RuntimeException('This file type is not supported.');
                    $uploadedItems[]=['cloud'=>false,'tmp'=>$tmp,'original'=>$original,'size'=>$size,'ext'=>$ext,'main'=>true]; $totalIncomingBytes += $size;
                }
                foreach ($cloudImages as $img) {
                    $original=(string)$img['name']; $size=(int)$img['size']; $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
                    if ($size<=0) throw new RuntimeException('One of the selected photos is empty.');
                    if ($size > 1024 * 1024 * 1024) throw new RuntimeException('Photo too large. Max 1 GB per file.');
                    if (!in_array($ext,$imageExtensions,true)) throw new RuntimeException('Only JPG, JPEG, and PNG files are accepted in the photo picker.');
                    $uploadedItems[]=['cloud'=>true,'path'=>$img['path'],'original'=>$original,'size'=>$size,'ext'=>$ext,'mime'=>(string)$img['mime'],'main'=>false]; $totalIncomingBytes += $size;
                }
                foreach ($images as $idx=>$img) {
                    if ($img['error']!==UPLOAD_ERR_OK) throw new RuntimeException(uploadErrorMessage($img['error']));
                    $tmp=(string)$img['tmp_name']; $original=(string)$img['name']; $size=(int)$img['size']; $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
                    if ($tmp==='' || !is_uploaded_file($tmp)) throw new RuntimeException('One of the selected photos could not be verified.');
                    if ($size<=0) throw new RuntimeException('One of the selected photos is empty.');
                    if ($size > 1024 * 1024 * 1024) throw new RuntimeException('Photo too large. Max 1 GB per file.');
                    if (!in_array($ext,$imageExtensions,true)) throw new RuntimeException('Only JPG, JPEG, and PNG files are accepted in the photo picker.');
                    $uploadedItems[]=['cloud'=>false,'tmp'=>$tmp,'original'=>$original,'size'=>$size,'ext'=>$ext,'main'=>false]; $totalIncomingBytes += $size;
                }
                ensureStorageAvailable($totalIncomingBytes,$remainingStorageBytes);
                foreach ($uploadedItems as $item) {
                    if (!empty($item['cloud'])) {
                        $relative=(string)$item['path'];
                        $savedPaths[]=$relative;
                        if (!empty($item['main'])) $mainPath=$relative;
                        else $attachmentPaths[]=['path'=>$relative,'original'=>$item['original'],'mime'=>$item['mime']!==''?$item['mime']:'application/octet-stream','size'=>(int)$item['size']];
                        continue;
                    }
                    $originalName=(string)$item['original']; $tmpName=(string)$item['tmp'];
                    $mime=function_exists('mime_content_type') ? (mime_content_type($tmpName) ?: 'application/octet-stream') : 'application/octet-stream';

                    if (ns_cloudinary_enabled()) {
                        // Server-side fallback when the browser did not send a
                        // Cloudinary hidden URL. Also avoids writing to Vercel's
                        // read-only deployment filesystem.
                        $cloudUploadedUrl=ns_cloudinary_upload_file($tmpName,$originalName,'notes');
                        if ($cloudUploadedUrl===null) {
                            $cloudinaryReason=ns_cloudinary_last_error();
                            throw new RuntimeException(
                                'Unable to save one of the selected files. Reason: cloud storage upload failed. '
                                .($cloudinaryReason!=='' ? 'Cloudinary said: '.$cloudinaryReason.' ' : '')
                                .'Check the Cloudinary upload preset, allowed file type/size, service response, or try a smaller file.'
                            );
                        }
                        $relative=$cloudUploadedUrl;
                        $savedPaths[]=$relative;
                        if (!empty($item['main'])) $mainPath=$relative;
                        else $attachmentPaths[]=['path'=>$relative,'original'=>$originalName,'mime'=>$mime,'size'=>(int)$item['size']];
                    } else {
                        $fileName='upload_'.$userId.'_'.bin2hex(random_bytes(12)).'.'.$item['ext'];
                        $relative=$uploadRelativeDirectory.'/'.$fileName; $absolute=$uploadDirectory.DIRECTORY_SEPARATOR.$fileName;
                        if (function_exists('error_clear_last')) error_clear_last();
                        if (!move_uploaded_file($tmpName,$absolute)) throw new RuntimeException(noteUploadFailureReason($tmpName,$absolute));
                        $savedPaths[]=$relative; $savedAbsolutePaths[]=$absolute;
                        if (!empty($item['main'])) $mainPath=$relative;
                        else $attachmentPaths[]=['path'=>$relative,'original'=>$originalName,'mime'=>$mime,'size'=>(int)filesize($absolute)];
                    }
                }
                if ($mainPath===null && $savedPaths) $mainPath=$savedPaths[0];
            }
            if ($mainPath===null) throw new RuntimeException('Unable to identify the main note file.');

            // Fingerprint the note so the same student cannot upload it twice.
            $dedupeSource = '';

            if ($activeType === 'created') {
                $dedupeSource = 'text:' . trim((string) $plainText);
            } else {
                foreach ($uploadedItems as $dedupeItem) {
                    if (empty($dedupeItem['main'])) continue;

                    if (!empty($dedupeItem['cloud'])) {
                        $dedupeSource = 'cloud:' . strtolower((string) $dedupeItem['original'])
                            . ':' . (int) $dedupeItem['size'];
                    } else {
                        $dedupeTmp = (string) ($dedupeItem['tmp'] ?? '');
                        $dedupeSource = $dedupeTmp !== '' && is_file($dedupeTmp)
                            ? 'file:' . hash_file('sha256', $dedupeTmp)
                            : '';
                    }

                    break;
                }

                if ($dedupeSource === '') {
                    $dedupeSource = 'path:' . (string) $mainPath;
                }
            }

            $dedupeKey = $dedupeSource !== '' ? hash('sha256', $dedupeSource) : '';
            ns_note_ai_ensure_columns($conn);

            if ($dedupeKey !== '') {
                $duplicateStmt = $conn->prepare(
                    "SELECT id
                     FROM notes
                     WHERE user_id = ?
                       AND dedupe_key = ?
                       AND status IN ('pending', 'approved')
                     LIMIT 1"
                );
                $duplicateStmt->execute([$userId, $dedupeKey]);

                if ($duplicateStmt->fetchColumn()) {
                    throw new RuntimeException(
                        'You already uploaded this note. Only one copy is accepted while the first one is pending or approved.'
                    );
                }
            }

            $s=refreshStudentStorage($conn,$userId,$projectRoot); $storageLimitBytes=$s['limit']; $usedStorageBytes=$s['used']; $remainingStorageBytes=$s['remaining'];
            ensureStorageAvailable($totalIncomingBytes,$remainingStorageBytes);
            $conn->beginTransaction(); $transactionStarted=true;
            $insert=$conn->prepare("INSERT INTO notes (user_id,title,description,content,institute,file_path,thumbnail,note_type,status,dedupe_key,created_at) VALUES (:user_id,:title,:description,:content,:institute,:file_path,NULL,:note_type,'pending',:dedupe_key,NOW())");
            $insert->execute([':user_id'=>$userId,':title'=>$title,':description'=>$description!==''?$description:null,':content'=>$noteContent,':institute'=>$institute,':file_path'=>$mainPath,':note_type'=>$activeType,':dedupe_key'=>$dedupeKey!==''?$dedupeKey:null]);
            $noteId=(int)$conn->lastInsertId();
            if ($noteId<=0 && $attachmentPaths) throw new RuntimeException('The note was saved without a usable note ID. Check that the notes table has an auto-increment primary key.');
            if ($attachmentPaths) {
                $attach=$conn->prepare('INSERT INTO note_attachments (note_id,user_id,file_path,original_name,mime_type,file_size,created_at) VALUES (:note_id,:user_id,:file_path,:original_name,:mime_type,:file_size,NOW())');
                foreach ($attachmentPaths as $a) $attach->execute([':note_id'=>$noteId,':user_id'=>$userId,':file_path'=>$a['path'],':original_name'=>$a['original'],':mime_type'=>$a['mime'],':file_size'=>$a['size']]);
            }
            $conn->commit(); $transactionStarted=false;

            /*
             * Read the note with AI right away, even when no admin page is
             * open. If the AI cannot decide, the note waits in Manage Notes.
             */
            $aiFinalStatus = 'pending';
            $aiReason = '';

            try {
                $aiReview = ns_ai_review_note(
                    $title,
                    $description,
                    $institute,
                    $noteContent,
                    $savedPaths,
                    8
                );
                $aiReason = trim((string) ($aiReview['reason'] ?? ''));
                $aiFinalStatus = ns_note_apply_ai_review(
                    $conn,
                    $noteId,
                    $userId,
                    $title,
                    $aiReview
                );
            } catch (Throwable $aiError) {
                error_log('NoteSphere upload AI review: ' . $aiError->getMessage());
            }

            $_SESSION['notesphere_upload_csrf']=bin2hex(random_bytes(32));

            if ($aiFinalStatus === 'approved') {
                header('Location: upload_notes.php?success=1&auto=1');
                exit;
            }

            if ($aiFinalStatus === 'rejected') {
                $_SESSION['notesphere_reject_notice'] = $aiReason !== ''
                    ? $aiReason
                    : 'Your note did not pass the academic review.';
                header('Location: upload_notes.php');
                exit;
            }

            $reviewMessage = 'Note: ' . $title . ' | Submitted by user #' . $userId
                . ' | Institute: ' . $institute
                . ' | Waiting for AI/admin review.';

            // Every upload needs a final administrator decision.
            ns_notify_admins_review(
                $conn,
                'Note awaiting admin approval',
                $reviewMessage,
                '/NoteSphere/admin/manage_notes.php?filter=pending',
                'notesphere-approval-note-' . $noteId,
                'content_review'
            );

            ns_notify_user(
                $conn,
                $userId,
                'Note Submitted',
                'Your note "' . $title . '" was uploaded. AI has assisted the review, '
                    . 'and it is waiting for administrator approval.',
                'note_pending',
                'notesphere-note-pending-' . $noteId
            );

            header('Location: upload_notes.php?success=1&pending=1');
            exit;
        } catch (Throwable $e) {
            if ($transactionStarted && $conn->inTransaction()) $conn->rollBack();
            foreach ($savedAbsolutePaths as $path) if (is_file($path)) @unlink($path);
            if ($e instanceof RuntimeException) $error=$e->getMessage();
            else { error_log('NoteSphere note submission error: '.$e->getMessage()); $error=(stripos($e->getMessage(),'note_attachments')!==false) ? 'The multi-image database table is missing. Import notesphere_multi_image_migration.sql, then try again.' : 'Unable to save your note right now. Please check your database setup and try again.'; }
            try { $s=refreshStudentStorage($conn,$userId,$projectRoot); $storageLimitBytes=$s['limit']; $usedStorageBytes=$s['used']; $remainingStorageBytes=$s['remaining']; $storageLoaded=true; } catch(Throwable $ignore) {}
        }
    }
}
if (isset($_GET['success']) && $_GET['success']==='1') {
    $success =
        'Your note was uploaded and is now in the review queue. ' .
        'Please wait for approval - the AI and an administrator will check that it is genuinely academic before it is published. ' .
        'You will get a notification once it is approved or rejected.';
}

if (isset($_SESSION['notesphere_reject_notice'])) {
    $rejectNotice = (string) $_SESSION['notesphere_reject_notice'];
    unset($_SESSION['notesphere_reject_notice']);
}
function iniSizeToBytes(string $v): int { $v=trim($v); if ($v==='') return 0; $u=strtolower(substr($v,-1)); $n=(float)$v; switch($u){case 'g':$n*=1024; case 'm':$n*=1024; case 'k':$n*=1024;} return (int)$n; }
$phpUploadLimit=iniSizeToBytes((string)ini_get('upload_max_filesize')); $phpPostLimit=iniSizeToBytes((string)ini_get('post_max_size')); $serverUploadLimit=$phpUploadLimit;
if ($phpPostLimit>0) $serverUploadLimit=$serverUploadLimit>0?min($serverUploadLimit,$phpPostLimit):$phpPostLimit;
$serverUploadLimitText=$serverUploadLimit>0?formatBytes($serverUploadLimit):'determined by server settings';
$storagePercent=$storageLimitBytes>0?min(100,($usedStorageBytes/$storageLimitBytes)*100):($usedStorageBytes>0?100:0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="theme-color" content="#0b0b0b" id="themeColorMeta">
<title>Upload or Create Note | NoteSphere</title>
<script>(function(){try{if(localStorage.getItem('notesphere_theme')==='light')document.documentElement.classList.add('light-mode');}catch(e){}})();</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
:root{color-scheme:dark;--neon:#a855f7;--neon-glow:rgba(168,85,247,.12);--card-bg:rgba(12,12,12,.94);--page-bg:#080808;--text:#f8fafc;--sub-text:#94a3b8;--border:rgba(148,163,184,.18);--input-bg:#111713;--soft:rgba(168,85,247,.07);--danger:#ff6464;--shadow:0 12px 35px rgba(0,0,0,.18)}
:root.light-mode,body.light-mode{color-scheme:light;--neon:#233961;--neon-glow:rgba(35,57,97,.12);--card-bg:rgba(255,255,255,.95);--page-bg:#ffffff;--text:#000000;--sub-text:#334155;--border:rgba(15,23,42,.12);--input-bg:#fff;--soft:rgba(35,57,97,.07);--danger:#dc2626;--shadow:0 12px 35px rgba(21,54,39,.07)}
*,*::before,*::after{box-sizing:border-box}html{width:100%;min-height:100%;overflow-x:clip;-webkit-text-size-adjust:100%}body{position:relative;width:100%;min-width:0;min-height:100vh;margin:0;overflow-x:clip;color:var(--text);background:var(--page-bg);font-family:'Plus Jakarta Sans',sans-serif;transition:background .25s,color .25s}body::before{content:none}button,input,select,textarea{max-width:100%;font:inherit}button,a{-webkit-tap-highlight-color:transparent}
.close-button,.back-btn{position:fixed;top:18px;right:22px;z-index:1000;display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;color:var(--sub-text);background:var(--card-bg);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow);font-size:28px;line-height:1;font-weight:500;transition:color .2s,border-color .2s,background .2s}.close-button:hover,.close-button:focus-visible,.back-btn:hover,.back-btn:focus-visible{color:var(--neon);border-color:var(--neon);background:var(--neon-glow);outline:none}
.page{width:min(1000px,calc(100% - 36px));min-width:0;margin:35px auto 55px}.page-heading{margin-bottom:24px;padding-right:48px}.eyebrow{margin-bottom:9px;color:var(--neon);font-size:11px;font-weight:800;letter-spacing:1.6px;text-transform:uppercase}h1{margin:0 0 10px;font-size:clamp(26px,4vw,35px);line-height:1.25;letter-spacing:-1.1px;overflow-wrap:anywhere}.subtitle{max-width:720px;margin:0;color:var(--sub-text);font-size:14px;line-height:1.8}
.storage-card{margin-bottom:24px;padding:21px 23px;background:var(--card-bg);border:1px solid var(--border);border-radius:18px;box-shadow:var(--shadow)}.storage-top{display:flex;align-items:flex-start;justify-content:space-between;gap:15px;margin-bottom:14px}.storage-title{margin-bottom:5px;font-size:14px;font-weight:800}.storage-caption{color:var(--sub-text);font-size:12px;line-height:1.7}.storage-number{text-align:right;font-size:13px;font-weight:800;overflow-wrap:anywhere}.storage-number small{display:block;margin-top:5px;color:var(--sub-text);font-size:11px;font-weight:500}.progress-track{width:100%;height:9px;overflow:hidden;background:var(--border);border-radius:20px}.progress-fill{height:100%;background:var(--neon);border-radius:inherit;transition:width .25s}.storage-foot{display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:10px;color:var(--sub-text);font-size:11px}
.form-card{min-width:0;padding:28px;background:var(--card-bg);border:1px solid var(--border);border-radius:20px;box-shadow:var(--shadow)}.section-heading{margin-bottom:18px}.section-heading h2{margin:0 0 6px;font-size:17px;line-height:1.5}.section-heading p{margin:0;color:var(--sub-text);font-size:12px;line-height:1.7}.method-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:27px}.method-option{position:relative;display:block;min-width:0;cursor:pointer}.method-option input{position:absolute;width:1px;height:1px;opacity:0}.method-card{height:100%;min-height:150px;padding:20px;background:var(--card-bg);border:1.5px solid var(--border);border-radius:16px;transition:background .2s,border-color .2s,box-shadow .2s}.method-option input:checked+.method-card{background:var(--soft);border-color:var(--neon);box-shadow:0 0 0 3px var(--neon-glow)}.method-option input:focus-visible+.method-card{outline:3px solid var(--neon-glow);outline-offset:3px}.method-icon{display:grid;place-items:center;width:43px;height:43px;margin-bottom:13px;color:var(--neon);background:var(--neon-glow);border-radius:13px;font-size:22px}.method-card h3{margin:0 0 7px;font-size:14px;line-height:1.5}.method-card p{margin:0;color:var(--sub-text);font-size:11px;line-height:1.7}
.form-section{min-width:0;padding-top:25px;margin-top:25px;border-top:1px solid var(--border)}.field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.field{min-width:0;margin-bottom:19px}.field.full{grid-column:1/-1}.field-label{display:block;margin-bottom:9px;font-size:12px;font-weight:800}.required{color:var(--danger)}.input,.select,.textarea{display:block;width:100%;min-width:0;padding:13px 14px;color:var(--text);background:var(--input-bg);border:1px solid var(--border);border-radius:11px;font-size:13px;outline:none;transition:border-color .2s,box-shadow .2s}.input:focus,.select:focus,.textarea:focus{border-color:var(--neon);box-shadow:0 0 0 3px var(--neon-glow)}.select option{color:var(--text);background:var(--card-bg)}.textarea{min-height:100px;resize:vertical;line-height:1.8}.note-editor{min-height:320px;font-size:14px;line-height:1.9}.help-text{display:block;margin-top:8px;color:var(--sub-text);font-size:11px;line-height:1.7;overflow-wrap:anywhere}
.file-drop{display:block;min-width:0;padding:28px 18px;background:var(--soft);border:1.5px dashed var(--neon);border-radius:15px;text-align:center;cursor:pointer;transition:background .2s,border-color .2s}.file-drop:hover{background:var(--neon-glow)}.file-icon{margin-bottom:10px;font-size:31px}.file-drop strong{display:block;margin-bottom:7px;font-size:13px;line-height:1.6}.file-drop span{display:block;color:var(--sub-text);font-size:11px;line-height:1.7;overflow-wrap:anywhere}.file-drop input{display:block;width:100%;min-width:0;margin-top:15px;color:var(--text);font-size:12px}.photo-tools{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}.photo-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:11px 15px;color:var(--text);background:var(--card-bg);border:1px solid var(--border);border-radius:11px;font-size:12px;font-weight:800;cursor:pointer;transition:border-color .2s,color .2s,background .2s}.photo-btn:hover{border-color:var(--neon);color:var(--neon);background:var(--soft)}.photo-btn .plus{display:inline-grid;place-items:center;width:22px;height:22px;color:#07110a;background:var(--neon);border-radius:50%;font-size:17px;line-height:1}.photo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(105px,1fr));gap:10px;margin-top:14px}.photo-item{position:relative;min-width:0;overflow:hidden;background:var(--input-bg);border:1px solid var(--border);border-radius:12px}.photo-item img{display:block;width:100%;height:100px;object-fit:cover}.photo-name{padding:7px;font-size:10px;color:var(--sub-text);overflow-wrap:anywhere}.remove-photo{position:absolute;top:5px;right:5px;display:grid;place-items:center;width:26px;height:26px;color:#fff;background:rgba(0,0,0,.78);border:1px solid rgba(255,255,255,.35);border-radius:50%;font-size:17px;cursor:pointer}.photo-summary{margin-top:10px;color:var(--sub-text);font-size:11px;line-height:1.7}
 /* PRO UPLOAD ZONE */
 .up-zone{position:relative;display:block;min-width:0;padding:26px 20px;background:linear-gradient(145deg,var(--soft),transparent 70%);border:1.5px dashed var(--neon);border-radius:17px;text-align:center;cursor:pointer;transition:border-color .2s,background .2s,transform .2s,box-shadow .2s}
 .up-zone:hover,.up-zone.drag-over{border-color:var(--neon);background:var(--neon-glow);transform:translateY(-2px);box-shadow:0 12px 32px rgba(0,0,0,.16)}
 .up-zone-icon{display:grid;place-items:center;width:52px;height:52px;margin:0 auto 12px;color:var(--neon);background:var(--neon-glow);border:1px solid var(--neon);border-radius:15px;font-size:24px}
 .up-zone-title{margin:0 0 6px;font-size:14px;font-weight:800;line-height:1.5}
 .up-zone-sub{margin:0;color:var(--sub-text);font-size:11px;line-height:1.7}
 .up-actions{display:flex;flex-wrap:wrap;gap:9px;justify-content:center;margin-top:16px}
 .up-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:10px 15px;color:var(--text);background:var(--card-bg);border:1px solid var(--border);border-radius:10px;font-size:11px;font-weight:800;cursor:pointer;transition:border-color .2s,color .2s,background .2s,transform .2s}
 .up-btn:hover{border-color:var(--neon);color:var(--neon);background:var(--soft);transform:translateY(-1px)}
 .up-btn.primary{color:#07110a;background:var(--neon);border-color:transparent}
 .up-btn.primary:hover{color:#07110a;filter:brightness(.94)}
 .up-tags{display:flex;flex-wrap:wrap;gap:6px;justify-content:center;margin-top:14px}
 .up-tag{padding:4px 8px;color:var(--sub-text);background:var(--card-bg);border:1px solid var(--border);border-radius:6px;font-size:9px;font-weight:800;letter-spacing:.4px}
 .main-file-card{display:none;align-items:center;gap:12px;margin-top:14px;padding:12px 14px;background:var(--card-bg);border:1px solid var(--border);border-radius:13px}
 .main-file-card.show{display:flex}
 .mf-icon{display:grid;place-items:center;flex:0 0 44px;width:44px;height:44px;color:var(--neon);background:var(--neon-glow);border:1px solid var(--border);border-radius:11px;font-size:21px}
 .mf-icon.image{color:#a855f7;background:rgba(76,201,255,.12)}
 .mf-meta{flex:1;min-width:0}
 .mf-name{margin:0;font-size:12px;font-weight:800;overflow-wrap:anywhere}
 .mf-sub{margin:3px 0 0;color:var(--sub-text);font-size:10px;line-height:1.5}
 .mf-remove{flex:0 0 auto;padding:7px 10px;color:var(--danger);background:transparent;border:1px solid var(--border);border-radius:8px;font-size:10px;font-weight:800;cursor:pointer}
 .mf-remove:hover{border-color:var(--danger);background:rgba(220,38,38,.08)}
 .up-hint{display:block;margin-top:10px;color:var(--sub-text);font-size:10px;line-height:1.6}
 #note_file{position:absolute;width:1px;height:1px;opacity:0;pointer-events:none}
.alert{margin-bottom:20px;padding:14px 16px;border-radius:12px;font-size:12px;line-height:1.7;overflow-wrap:anywhere}.alert.error{color:#ffb4b4;background:rgba(220,38,38,.12);border:1px solid rgba(220,38,38,.35)}.light-mode .alert.error{color:#991b1b;background:#fef2f2;border-color:#fecaca}.alert.success{color:#86efac;background:rgba(22,163,74,.12);border:1px solid rgba(22,163,74,.35)}.light-mode .alert.success{color:#166534;background:#f0fdf4;border-color:#bbf7d0}.notice{display:flex;align-items:flex-start;gap:10px;margin-top:8px;padding:14px;color:var(--sub-text);background:var(--soft);border:1px solid var(--border);border-radius:12px;font-size:11px;line-height:1.8}.notice>span{flex-shrink:0;color:var(--neon)}.notice strong{color:var(--text)}.actions{display:flex;align-items:center;justify-content:flex-end;flex-wrap:wrap;gap:12px;margin-top:26px}.btn{display:inline-flex;align-items:center;justify-content:center;min-height:45px;padding:12px 20px;border:1px solid transparent;border-radius:11px;font-size:12px;font-weight:800;cursor:pointer;transition:background .2s,border-color .2s,transform .2s}.btn-secondary{color:var(--text);background:var(--card-bg);border-color:var(--border)}.btn-secondary:hover{border-color:var(--neon);color:var(--neon)}.btn-primary{color:#07110a;background:var(--neon)}.btn-primary:hover{filter:brightness(.94);transform:translateY(-1px)}.btn-primary:disabled{opacity:.55;cursor:not-allowed;transform:none}.hidden{display:none!important}
@media(max-width:800px){.page{margin-top:28px}.form-card{padding:23px}}@media(max-width:650px){.close-button,.back-btn{top:12px;right:12px;width:39px;height:39px;border-radius:10px;font-size:25px}.page{width:calc(100% - 24px);margin:23px auto 35px}.page-heading{margin-bottom:20px;padding-right:38px}h1{font-size:clamp(25px,7vw,32px)}.subtitle{font-size:13px}.form-card{padding:17px;border-radius:16px}.method-grid,.field-grid{grid-template-columns:minmax(0,1fr);gap:12px}.field.full{grid-column:auto}.method-card{min-height:0;padding:17px}.storage-card{padding:16px;border-radius:15px}.storage-top{flex-direction:column;gap:12px}.storage-number{text-align:left}.storage-foot{font-size:10px}.form-section{padding-top:20px;margin-top:20px}.note-editor{min-height:250px}.file-drop{padding:22px 12px}.actions{flex-direction:column-reverse;align-items:stretch}.actions .btn{width:100%;text-align:center}.photo-tools .photo-btn{flex:1 1 140px}}@media(max-width:360px){.close-button,.back-btn{top:10px;right:10px;width:36px;height:36px}.page{width:calc(100% - 18px)}.form-card,.storage-card{padding:13px}}@media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important;animation-duration:.01ms!important}}
        /* iOS: keep form fields at 16px so Safari does not zoom on focus. */
        @supports (-webkit-touch-callout: none) {
            input,
            select,
            textarea {
                font-size: 16px;
            }
        }
</style>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>

    <style>
        /* Same look as the View Notes / NoteHub pages */
        .up-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .up-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35;mask-image:linear-gradient(to bottom,#000,transparent 85%)}
        .up-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:upFloat 10s ease-in-out infinite}
        .up-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .up-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .up-ambient .b3{width:300px;height:300px;background:#a855f7;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes upFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        .page{position:relative;z-index:1}
        .page-heading h1{
            background:var(--gradient)!important;-webkit-background-clip:text!important;
            background-clip:text!important;color:transparent!important;
            font-size:clamp(2rem,4.5vw,3rem)!important;letter-spacing:-.045em;
        }
        .page-heading .eyebrow{border-color:rgba(168,85,247,.32)!important;background:rgba(168,85,247,.1)!important;color:var(--muted-strong)!important}
        .page-heading .eyebrow::before{background:var(--pink)!important;box-shadow:0 0 0 4px rgba(168,85,247,.14)!important;content:'';display:inline-block;width:7px;height:7px;border-radius:50%;margin-right:8px}
        .subtitle,.help-text,.section-heading p{color:var(--muted)!important;line-height:1.7}

        .form-card,.storage-card{
            background:radial-gradient(circle at 50% 0%,rgba(168,85,247,.1),transparent 55%),var(--card)!important;
            border:1px solid var(--line)!important;border-radius:24px!important;
            box-shadow:0 24px 60px rgba(17,24,39,.45)!important;backdrop-filter:blur(16px);
        }
        .section-heading h2{color:var(--text)!important;font-weight:800!important;letter-spacing:-.02em}

        .method-card{background:rgba(255,255,255,.04)!important;border:1px solid var(--line)!important;border-radius:16px!important;transition:border-color .2s ease,background .2s ease,transform .2s ease!important}
        .method-card:hover{border-color:rgba(168,85,247,.45)!important;transform:translateY(-2px)!important}
        .method-option:has(input:checked) .method-card{border-color:var(--violet)!important;background:rgba(168,85,247,.12)!important;box-shadow:0 0 0 3px rgba(168,85,247,.12)!important}
        .method-icon{background:linear-gradient(140deg,rgba(168,85,247,.16),rgba(76,201,255,.12))!important;border:1px solid rgba(168,85,247,.28)!important;color:var(--pink)!important}
        .method-card h3{color:var(--text)!important}
        .method-card p{color:var(--muted)!important}

        .file-drop{border-color:rgba(168,85,247,.4)!important;background:rgba(168,85,247,.06)!important;border-radius:14px!important}
        .file-drop:hover{border-color:var(--violet)!important;background:rgba(168,85,247,.12)!important}
        .photo-btn{border:1px solid var(--line-strong)!important;border-radius:10px!important;background:rgba(255,255,255,.04)!important;color:var(--text)!important;font-weight:700!important}
        .photo-btn:hover{border-color:var(--violet)!important;background:rgba(168,85,247,.12)!important}
        .btn-primary{background:var(--gradient)!important;color:#ffffff!important;border:0!important;border-radius:11px!important;font-weight:800!important;box-shadow:0 12px 30px var(--glow)}
        .btn-secondary{background:transparent!important;border:1px solid var(--line-strong)!important;color:var(--text)!important;border-radius:11px!important}
        .notice{background:rgba(168,85,247,.08)!important;border:1px solid rgba(168,85,247,.25)!important;border-radius:14px!important;color:var(--muted-strong)!important}
        .alert{border-radius:12px!important}

        @media (prefers-reduced-motion:reduce){.up-ambient .blob{animation:none}}
    </style>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
    <script src="../assets/offline-guard.js"></script>
</head>
<body>
<div class="up-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>
<a class="back-btn" href="view_notes_institutes.php?institute=<?=h($institute)?>" aria-label="Return to institute" title="Back to Institute">&times;</a>
<main class="page">
 <div class="page-heading"><div class="eyebrow">Student Workspace</div><h1>Share Your Knowledge</h1><p class="subtitle">Upload your existing academic files or create your own notes directly in NoteSphere.</p></div>
 <?php if($error!==''):?><div class="alert error" role="alert"><strong>Unable to submit:</strong> <?=h($error)?></div><?php endif;?>
 <?php if($success!=='' && !isset($_GET['success'])):?><div class="alert success" role="status"><strong>Submission successful!</strong> <?=h($success)?></div><?php endif;?>

 <form class="form-card" id="noteForm" action="upload_notes.php" method="POST" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?=h($csrfToken)?>">
  <div class="section-heading"><h2>How would you like to add your note?</h2><p>Choose one method to continue.</p></div>
  <div class="method-grid"><label class="method-option"><input type="radio" name="note_type" value="upload" <?=$activeType==='upload'?'checked':''?>><div class="method-card"><div class="method-icon">&#8682;</div><h3>Upload Existing Note</h3><p>Choose an academic file or attach several photos to one note.</p></div></label><label class="method-option"><input type="radio" name="note_type" value="created" <?=$activeType==='created'?'checked':''?>><div class="method-card"><div class="method-icon">&#9998;</div><h3>Create a Note</h3><p>Write your own notes directly in NoteSphere without uploading an existing document.</p></div></label></div>
   <div class="form-section <?=$activeType==='upload'?'':'hidden'?>" id="uploadSection"><div class="section-heading"><h2>Add Your File or Photos</h2><p>Drop a document, pick an image, take a picture, or attach several photos — all in one note.</p></div>
    <div class="field">
     <div class="up-zone" id="upZone" role="button" tabindex="0" aria-label="Choose a main file">
      <div class="up-zone-icon">&#8682;</div>
      <p class="up-zone-title">Drag &amp; drop your file here</p>
      <p class="up-zone-sub">or choose from your device - PDF, Word, PowerPoint, or images</p>
      <div class="up-actions">
       <button type="button" class="up-btn primary" id="browseButton">&#128193; Browse Files</button>
       <button type="button" class="up-btn" id="addPhotosButton">&#128248; Add Photos</button>
       <button type="button" class="up-btn" id="cameraButton">&#128247; Take Photo</button>
      </div>
      <div class="up-tags"><span class="up-tag">PDF</span><span class="up-tag">DOC / DOCX</span><span class="up-tag">PPT</span><span class="up-tag">JPG / PNG</span></div>
     </div>
     <input type="file" id="note_file" name="note_file" accept=".pdf,.doc,.docx,.ppt,.jpg,.jpeg,.png">
     <div class="main-file-card" id="mainFileCard">
      <div class="mf-icon" id="mfIcon">&#128196;</div>
      <div class="mf-meta"><p class="mf-name" id="mfName"></p><p class="mf-sub" id="mfSub"></p></div>
      <button type="button" class="mf-remove" id="mfRemove">Remove</button>
     </div>
     <span class="help-text" id="selectedFileName">No main file selected.</span>
     <input type="file" id="note_images_picker" accept="image/jpeg,image/png" multiple hidden>
     <input type="file" id="note_camera_picker" accept="image/jpeg,image/png" capture="environment" hidden>
     <input type="file" id="note_images" name="note_images[]" accept="image/jpeg,image/png" multiple hidden>
     <div class="photo-summary" id="photoSummary">No extra photos selected. Use + Add Photos to select several images, or Take Photo to open your device camera when supported.</div><div class="photo-grid" id="photoGrid" aria-live="polite"></div>
     <span class="up-hint">Maximum 1 GB per file · up to 30 photos per note · Photos: JPG, JPEG, PNG · Documents: PDF, DOC, DOCX, PPT. Current PHP upload limit: <?=h($serverUploadLimitText)?>. A card preview/thumbnail is generated automatically; no separate thumbnail upload is needed.</span>
    </div></div>
  <div class="form-section <?=$activeType==='created'?'':'hidden'?>" id="createSection"><div class="section-heading"><h2>Write Your Note</h2><p>Enter your lesson, reviewer, summary, or other academic material below.</p></div><div class="field"><label class="field-label" for="content">Note Content <span class="required">*</span></label><textarea class="textarea note-editor" id="content" name="content" placeholder="Start writing your notes here..."><?=h($content)?></textarea><div class="storage-foot"><span>Plain-text notes</span><span id="characterCount">0 characters</span></div><span class="help-text">Your written note will be saved in NoteSphere and a text-file copy will be stored with your note.</span></div></div>
  <div class="form-section"><div class="field-grid"><div class="field full"><label class="field-label" for="title">Note Title <span class="required">*</span></label><input class="input" type="text" id="title" name="title" maxlength="255" placeholder="e.g. Introduction to Programming" value="<?=h($title)?>" required></div><div class="field"><label class="field-label" for="institute">Institute <span class="required">*</span></label><select class="select" id="institute" name="institute" required><option value="">Select Institute</option><option value="ICS" <?=$institute==='ICS'?'selected':''?>>ICS</option><option value="IBE" <?=$institute==='IBE'?'selected':''?>>IBE</option><option value="ITE" <?=$institute==='ITE'?'selected':''?>>ITE</option></select></div><div class="field"><label class="field-label" for="description">Short Description</label><input class="input" type="text" id="description" name="description" maxlength="10000" placeholder="Briefly describe your note" value="<?=h($description)?>"></div></div></div>
  <div class="notice"><span>&#9432;</span><div><strong>Admin review</strong><br>Your note is sent to the administrator for approval. AI assists the administrator in Manage Notes to review academic relevance before approval.</div></div>
  <div class="actions"><a class="btn btn-secondary" href="<?=h($backUrl)?>">Cancel</a><button class="btn btn-primary" type="submit" id="submitButton" <?=$storageLoaded?'':'disabled'?>>Submit Note for Approval</button></div>
 </form>
</main>
<script src="../assets/ns_loading_bar.js"></script>
<script src="../assets/cloudinary_upload.js"></script>
<script>
(function(){'use strict';
 const urlParams = new URLSearchParams(window.location.search);
 const lightMode = document.documentElement.classList.contains('light-mode');

 if (urlParams.get('success') === '1') {
   const autoApproved = urlParams.get('auto') === '1';
    const needsApproval = urlParams.get('pending') === '1';
    const successText = autoApproved
      ? 'AI verified your academic note and it is now published. Thank you for keeping NoteSphere school-focused.'
      : 'Your note is in the review queue. Please wait for approval - the AI and an administrator will check that it is genuinely academic before it is published. You will get a notification once it is approved or rejected.';
   const showSuccess = () => {
     if (window.NSLoadingBar) window.NSLoadingBar.hide();
     const legacyBottomLoading = document.getElementById('ns-upload-busy');
     if (legacyBottomLoading && legacyBottomLoading.parentNode) legacyBottomLoading.parentNode.removeChild(legacyBottomLoading);

     const cleanProcessedUrl = () => {
       const cleanUrl = new URL(window.location.href);
       cleanUrl.searchParams.delete('success');
       cleanUrl.searchParams.delete('auto');
       cleanUrl.searchParams.delete('pending');
       window.history.replaceState({}, document.title, cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
     };

     if (window.Swal) {
       Swal.fire({
         icon: 'success',
         title: 'Note Submitted Successfully!',
         text: successText,
         confirmButtonText: 'Okay',
         confirmButtonColor: lightMode ? '#22a447' : '#a855f7',
         color: lightMode ? '#111827' : '#f8fafc',
         background: lightMode ? '#ffffff' : '#111713',
         allowOutsideClick: false,
         allowEscapeKey: true
       }).then(() => {
         // The process is finished; remain on this upload page after OK.
         cleanProcessedUrl();
       });
     } else {
       window.alert(successText);
       cleanProcessedUrl();
     }
   };
   if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', showSuccess, {once:true});
   else showSuccess();
 }

 const rejectText = <?= json_encode(
     $rejectNotice,
     JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
 ) ?>;
 if (rejectText !== '') {
   const showReject = () => {
     if (window.Swal) {
       Swal.fire({
         icon: 'error',
         title: 'Note Not Approved',
         text: rejectText,
         confirmButtonText: 'Okay',
         confirmButtonColor: lightMode ? '#dc2626' : '#ff6464',
         color: lightMode ? '#111827' : '#f8fafc',
         background: lightMode ? '#ffffff' : '#111713'
       });
     } else {
       window.alert(rejectText);
     }
   };
   if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', showReject, {once:true});
   else showReject();
 }
 const root=document.documentElement,body=document.body,meta=document.getElementById('themeColorMeta');
 function applyTheme(t){const light=t==='light';root.classList.toggle('light-mode',light);body.classList.toggle('light-mode',light);if(meta)meta.setAttribute('content',light?'#ffffff':'#080808');}
 function readTheme(){try{return localStorage.getItem('notesphere_theme')==='light'?'light':'dark';}catch(e){return'dark';}}
 applyTheme(readTheme());window.addEventListener('storage',e=>{if(e.key==='notesphere_theme')applyTheme(e.newValue==='light'?'light':'dark');});window.addEventListener('focus',()=>applyTheme(readTheme()));document.addEventListener('visibilitychange',()=>{if(!document.hidden)applyTheme(readTheme());});
  const methods=document.querySelectorAll('input[name="note_type"]'),uploadSection=document.getElementById('uploadSection'),createSection=document.getElementById('createSection'),fileInput=document.getElementById('note_file'),content=document.getElementById('content'),fileName=document.getElementById('selectedFileName'),count=document.getElementById('characterCount'),form=document.getElementById('noteForm'),submit=document.getElementById('submitButton');
  const upZone=document.getElementById('upZone'),browseBtn=document.getElementById('browseButton'),mainCard=document.getElementById('mainFileCard'),mfIcon=document.getElementById('mfIcon'),mfName=document.getElementById('mfName'),mfSub=document.getElementById('mfSub'),mfRemove=document.getElementById('mfRemove');
  const galleryPicker=document.getElementById('note_images_picker'),cameraPicker=document.getElementById('note_camera_picker'),hiddenImages=document.getElementById('note_images'),addBtn=document.getElementById('addPhotosButton'),cameraBtn=document.getElementById('cameraButton'),grid=document.getElementById('photoGrid'),summary=document.getElementById('photoSummary');
  let photos=[]; let objectUrls=[];
  const MAX_BYTES=1024*1024*1024;
  function fmtBytes(n){n=Math.max(0,Number(n)||0);if(n>=1073741824)return (n/1073741824).toFixed(2)+' GB';if(n>=1048576)return (n/1048576).toFixed(2)+' MB';if(n>=1024)return (n/1024).toFixed(1)+' KB';return n+' B';}
  function fileKind(name,type){const ext=(name||'').split('.').pop().toLowerCase();if(['jpg','jpeg','png','gif','webp','bmp','avif','svg'].includes(ext)||String(type||'').indexOf('image/')===0)return{icon:'🖼️',label:'Image',image:true};if(ext==='pdf')return{icon:'📕',label:'PDF Document',image:false};if(['doc','docx'].includes(ext))return{icon:'📘',label:'Word Document',image:false};if(['ppt','pptx'].includes(ext))return{icon:'📙',label:'Presentation',image:false};if(['xls','xlsx','csv'].includes(ext))return{icon:'📗',label:'Spreadsheet',image:false};if(['txt','rtf'].includes(ext))return{icon:'📄',label:'Text File',image:false};if(['zip','rar','7z'].includes(ext))return{icon:'🗜️',label:'Archive',image:false};return{icon:'📎',label:'File',image:false};}
  function method(){const c=document.querySelector('input[name="note_type"]:checked');return c?c.value:'';}
  function updateMethod(){const up=method()==='upload';const created=method()==='created';uploadSection.classList.toggle('hidden',!up);createSection.classList.toggle('hidden',!created);content.required=created;fileInput.required=false;galleryPicker.disabled=!up;cameraPicker.disabled=!up;fileInput.disabled=!up;}
  function updateCount(){count.textContent=content.value.length.toLocaleString()+' characters';}
  function renderMainFile(){const f=fileInput.files&&fileInput.files[0];if(!f){mainCard.classList.remove('show');fileName.textContent='No main file selected.';return;}const k=fileKind(f.name,f.type);mfIcon.textContent=k.icon;mfIcon.classList.toggle('image',k.image);mfName.textContent=f.name;mfSub.textContent=k.label+' · '+fmtBytes(f.size);fileName.textContent='Selected main file: '+f.name;mainCard.classList.add('show');}
  function checkMainSize(){const f=fileInput.files&&fileInput.files[0];if(f&&f.size>MAX_BYTES){window.alert('The file "'+f.name+'" is '+fmtBytes(f.size)+'. The maximum allowed size is 1 GB.');fileInput.value='';renderMainFile();return false;}return true;}
  function syncFiles(){const dt=new DataTransfer();photos.forEach(p=>dt.items.add(p));try{hiddenImages.files=dt.files;}catch(e){}renderPhotos();}
  function renderPhotos(){objectUrls.forEach(URL.revokeObjectURL);objectUrls=[];grid.innerHTML='';photos.forEach((file,index)=>{const card=document.createElement('div');card.className='photo-item';const img=document.createElement('img');const url=URL.createObjectURL(file);objectUrls.push(url);img.src=url;img.alt=file.name||('Selected photo '+(index+1));const name=document.createElement('div');name.className='photo-name';name.textContent=file.name||('Photo '+(index+1));const remove=document.createElement('button');remove.type='button';remove.className='remove-photo';remove.setAttribute('aria-label','Remove '+(file.name||'photo'));remove.textContent='×';remove.addEventListener('click',()=>{photos.splice(index,1);syncFiles();});card.append(img,name,remove);grid.appendChild(card);});const bytes=photos.reduce((sum,f)=>sum+f.size,0);summary.textContent=photos.length?photos.length+' photo(s) selected · '+fmtBytes(bytes)+' total. These photos will be attached to this one note.':'No extra photos selected. Use + Add Photos to select several images, or Take Photo to open your device camera when supported.';}
  function addPhotoFiles(fileList){const incoming=Array.from(fileList||[]);for(const f of incoming){if(!f.type.startsWith('image/')){window.alert('Please select image files only in the photo picker.');continue;}if(f.size>MAX_BYTES){window.alert('A selected photo is larger than 1 GB and was skipped.');continue;}if(photos.length>=30){window.alert('You can upload a maximum of 30 images per note.');break;}const duplicate=photos.some(p=>p.name===f.name&&p.size===f.size&&p.lastModified===f.lastModified);if(!duplicate)photos.push(f);}syncFiles();}
  // main file events
  methods.forEach(i=>i.addEventListener('change',updateMethod));
  fileInput.addEventListener('change',()=>{checkMainSize();renderMainFile();});
  browseBtn.addEventListener('click',e=>{e.stopPropagation();fileInput.click();});
  mfRemove.addEventListener('click',e=>{e.stopPropagation();fileInput.value='';renderMainFile();});
  upZone.addEventListener('click',e=>{if(e.target.closest('button'))return;fileInput.click();});
  upZone.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();fileInput.click();}});
  ['dragenter','dragover'].forEach(t=>upZone.addEventListener(t,e=>{e.preventDefault();upZone.classList.add('drag-over');}));
  ['dragleave','drop'].forEach(t=>upZone.addEventListener(t,e=>{e.preventDefault();upZone.classList.remove('drag-over');}));
  upZone.addEventListener('drop',e=>{const dt=e.dataTransfer;if(!dt||!dt.files||!dt.files.length)return;const imgs=[],others=[];for(const f of dt.files){if(f.type.startsWith('image/'))imgs.push(f);else others.push(f);}if(others.length){if(others.length>1){window.alert('Please drop only one main file; use + Add Photos for multiple images.');}else{const nd=new DataTransfer();nd.items.add(others[0]);try{fileInput.files=nd.files;}catch(err){window.alert('Your browser does not allow dropping files here. Please use Browse Files.');}checkMainSize();renderMainFile();}}if(imgs.length)addPhotoFiles(imgs);});
  content.addEventListener('input',updateCount);
  // photo events
  addBtn.addEventListener('click',e=>{e.stopPropagation();galleryPicker.click();});
  cameraBtn.addEventListener('click',e=>{e.stopPropagation();cameraPicker.click();});
  galleryPicker.addEventListener('change',()=>{addPhotoFiles(galleryPicker.files);galleryPicker.value='';});
  cameraPicker.addEventListener('change',()=>{addPhotoFiles(cameraPicker.files);cameraPicker.value='';});
  form.addEventListener('submit',e=>{
    const cloudReady=form.dataset.nsCloudReady==='1'||!!form.querySelector('input[name="note_file__url"]');
    if(method()===''){
      e.preventDefault();
      if(window.Swal)Swal.fire({icon:'warning',title:'Choose a note type',text:'Please choose Upload Existing Note or Create a Note.',confirmButtonText:'OK'});
      else window.alert('Please choose Upload Existing Note or Create a Note.');
      return;
    }
    if(method()==='upload'&&!cloudReady&&fileInput.files.length===0&&photos.length===0){
      e.preventDefault();
      window.alert('Please choose a main file or add at least one photo.');
      upZone.scrollIntoView({behavior:'smooth',block:'center'});
      return;
    }
    if(method()==='created'&&content.value.trim()===''){
      e.preventDefault();
      window.alert('Please write your note before submitting.');
      content.focus();
      return;
    }
    submit.disabled=true;submit.textContent='Submitting…';if(window.NSLoadingBar)window.NSLoadingBar.show('Submitting your note…');
  });
  updateMethod();updateCount();renderPhotos();renderMainFile();
})();
</script>
    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body></html>

