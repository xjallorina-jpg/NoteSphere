<?php
/**
 * NoteSphere - AI-assisted moderation for student submissions.
 *
 * Conservative by design: it only approves content that is clearly academic
 * and school-related. Anything unclear, non-academic, or unreadable is left
 * pending for the administrator.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * @return array{approve: ?bool, reason: string}
 *         approve = true (auto-approve), false (flag), null (wait for admin)
 */
function ns_ai_moderate_content(
    string $kind,
    string $title,
    string $details,
    string $extra = '',
    int $timeoutSeconds = 6
): array {
    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));
    $undecided = ['approve' => null, 'reason' => 'AI unavailable; waiting for admin review.'];

    if ($apiKey === '') {
        return $undecided;
    }

    $label = $kind === 'note' ? 'an uploaded academic note' : 'a Help Board question';

    $prompt =
        'You are assisting moderation for Colegio de Montalban, a school in the Philippines. ' .
        'You are reviewing ' . $label . ' submitted by a student. ' .
        'Approve ONLY when it is clearly academic, educational, or school-related ' .
        '(lessons, reviewers, notes, homework, course questions, school activities, or respectful peer help). ' .
        'The text may be written in English, Filipino/Tagalog, Taglish, or a mix; understand it before deciding. ' .
        'Do NOT approve spam, selling or advertising, personal ads, unrelated promotions, ' .
        'profanity, harassment, gossip, or anything not related to school or academics. ' .
        'If the content is unclear, too short, unreadable, or you are not confident, set undecided=true. ' .
        'Never guess. Reply ONLY with JSON: ' .
        '{"approve":true|false,"undecided":true|false,"reason":"short explanation"}.' . "\n\n" .
        'Title: ' . mb_substr($title, 0, 400) . "\n" .
        'Details: ' . mb_substr($details, 0, 1200) . "\n" .
        'Additional content: ' . mb_substr($extra, 0, 1200);

    $model = trim((string) ns_env('GEMINI_MODEL', 'gemini-3.8-flash'));
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model)
        . ':generateContent?key=' . rawurlencode($apiKey);

    $payload = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => [
            'temperature' => 0,
            'maxOutputTokens' => 150,
            'responseMimeType' => 'application/json'
        ]
    ], JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    if ($ch === false) {
        return $undecided;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        // Fast path: never keep the student waiting on a slow AI call.
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => max(2, min(6, $timeoutSeconds))
    ]);

    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    if ($response === false || $error !== '' || $code !== 200) {
        return $undecided;
    }

    $data = json_decode($response, true);
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

    if ($text === '') {
        return $undecided;
    }

    $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
    $result = json_decode($text, true);

    if (!is_array($result) || !empty($result['undecided']) || !array_key_exists('approve', $result)) {
        return $undecided;
    }

    return [
        'approve' => (bool) $result['approve'],
        'reason' => trim((string) ($result['reason'] ?? ''))
    ];
}

/* =========================================================
   NOTE REVIEW (title + written text + images + PDF + Office + archives)
   ========================================================= */

function ns_note_ai_read_bytes(string $path): string
{
    // Never pull an entire 1 GB upload into memory for a review.
    $maxBytes = 16 * 1024 * 1024;

    if (function_exists('ns_is_remote_file') && ns_is_remote_file($path)) {
        if (!function_exists('curl_init')) {
            return '';
        }

        $ch = curl_init($path);

        if ($ch === false) {
            return '';
        }

        $buffer = '';

        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'NoteSphere-AI-Review/1.0',
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$buffer, $maxBytes): int {
                $buffer .= $chunk;

                if (strlen($buffer) >= $maxBytes) {
                    $buffer = substr($buffer, 0, $maxBytes);
                    return 0; // stop downloading
                }

                return strlen($chunk);
            }
        ]);

        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $code >= 200 && $code < 300 ? $buffer : '';
    }

    if (!is_readable($path)) {
        return '';
    }

    $handle = fopen($path, 'rb');

    if ($handle === false) {
        return '';
    }

    $data = (string) fread($handle, $maxBytes);
    fclose($handle);

    return $data;
}

function ns_note_ai_local_path(string $path): string
{
    if (function_exists('ns_is_remote_file') && ns_is_remote_file($path)) {
        return $path;
    }

    return dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $path), '/');
}

function ns_note_ai_mime(string $path, string $bytes = ''): string
{
    $local = ns_note_ai_local_path($path);

    if (!function_exists('ns_is_remote_file') || !ns_is_remote_file($path)) {
        if (is_file($local) && function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = (string) finfo_file($finfo, $local);

            return $mime !== '' ? $mime : 'application/octet-stream';
        }
    }

    if ($bytes !== '' && function_exists('finfo_buffer')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_buffer($finfo, $bytes);

        return $mime !== '' ? $mime : 'application/octet-stream';
    }

    return 'application/octet-stream';
}

/**
 * Minimal ZIP reader for servers without the zip PHP extension.
 * Handles the usual stored/deflated entries written by Word and Excel.
 */
function ns_note_ai_zip_fallback_text(string $bytes): string
{
    $text = '';
    $offset = 0;
    $length = strlen($bytes);

    while ($offset + 30 <= $length) {
        $header = substr($bytes, $offset, 4);

        if ($header === 'PK' . "\x05\x06") {
            break;
        }

        if ($header !== 'PK' . "\x03\x04") {
            $offset++;
            continue;
        }

        $fields = unpack(
            'vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Voriginal/vnameLen/vextraLen',
            substr($bytes, $offset + 4, 26)
        );

        if (!is_array($fields)) {
            break;
        }

        $nameLen = (int) $fields['nameLen'];
        $extraLen = (int) $fields['extraLen'];
        $name = substr($bytes, $offset + 30, $nameLen);
        $dataStart = $offset + 30 + $nameLen + $extraLen;
        $compressed = (int) $fields['compressed'];
        $data = substr($bytes, $dataStart, $compressed);

        if ((int) $fields['method'] === 8 && function_exists('gzinflate')) {
            $data = (string) gzinflate($data);
        } elseif ((int) $fields['method'] !== 0) {
            $data = '';
        }

        if (
            $data !== '' && preg_match(
                '~(?:word/document\.xml|ppt/slides/slide\d+\.xml|xl/sharedStrings\.xml|xl/worksheets/sheet\d+\.xml)$~',
                $name
            )
        ) {
            $xml = preg_replace('/<\/(?:w:p|a:p|p|row)>/i', "\n", $data) ?? '';
            $text .= strip_tags($xml) . "\n";

            if (strlen($text) > 30000) {
                break;
            }
        }

        $offset = $dataStart + $compressed;
    }

    return $text;
}

/** Pull readable text out of DOCX / PPTX / XLSX files. */
function ns_note_ai_office_text(string $bytes): string
{
    if (!class_exists('ZipArchive')) {
        return html_entity_decode(
            ns_note_ai_zip_fallback_text($bytes),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    $tmp = tempnam(sys_get_temp_dir(), 'nsai_');

    if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
        return '';
    }

    $text = '';

    try {
        $zip = new ZipArchive();

        if ($zip->open($tmp) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (!preg_match(
                    '~(?:word/document\.xml|ppt/slides/slide\d+\.xml|xl/sharedStrings\.xml|xl/worksheets/sheet\d+\.xml)$~',
                    $name
                )) {
                    continue;
                }

                $xml = (string) $zip->getFromIndex($i);
                $xml = preg_replace('/<\/(?:w:p|a:p|p|row)>/i', "\n", $xml) ?? '';
                $text .= strip_tags($xml) . "\n";

                if (strlen($text) > 30000) {
                    break;
                }
            }

            $zip->close();
        }
    } catch (Throwable $error) {
        $text = '';
    }

    @unlink($tmp);

    if ($text === '') {
        $text = ns_note_ai_zip_fallback_text($bytes);
    }

    return html_entity_decode($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Best-effort text from binary documents (legacy DOC/PPT/XLS, RAR, 7z, ...). */
function ns_note_ai_binary_text(string $bytes, int $maxLength = 20000): string
{
    $text = '';

    // Legacy Office stores text as UTF-16LE. Only try it when the byte stream
    // really looks like UTF-16 (many zero high-bytes), so plain ASCII binary
    // is not turned into CJK garbage.
    $length = strlen($bytes);
    $pairs = intdiv($length, 2);
    $zeroHigh = 0;

    if ($pairs > 16) {
        for ($i = 1; $i < $pairs * 2; $i += 2) {
            if ($bytes[$i] === "\x00") {
                $zeroHigh++;
            }
        }
    }

    if ($pairs > 16 && ($zeroHigh / $pairs) > 0.3) {
        $utf16 = @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');

        if (is_string($utf16) && $utf16 !== '') {
            preg_match_all('/[\x{20}-\x{7E}\x{A0}-\x{24FF}\x{1E00}-\x{1EFF}]{6,}/u', $utf16, $matches);
            $text .= implode(' ', $matches[0] ?? []);
        }
    }

    // Printable ASCII runs survive in most binary formats.
    preg_match_all('/[\x20-\x7E]{6,}/', $bytes, $matches);
    $text .= ' ' . implode(' ', $matches[0] ?? []);

    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

    return mb_substr($text, 0, $maxLength);
}

/** Read text files inside a ZIP archive, falling back to raw strings. */
function ns_note_ai_archive_text(string $bytes, int $maxLength = 20000): string
{
    $text = '';

    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'nsaz_');

        if ($tmp !== false && file_put_contents($tmp, $bytes) !== false) {
            $zip = new ZipArchive();

            if ($zip->open($tmp) === true) {
                $readable = [
                    'txt', 'md', 'csv', 'json', 'xml', 'html', 'htm', 'php',
                    'js', 'css', 'sql', 'py', 'java', 'c', 'cpp', 'h', 'rtf'
                ];

                for ($i = 0; $i < min($zip->numFiles, 80); $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

                    if (!in_array($ext, $readable, true)) {
                        continue;
                    }

                    $entry = (string) $zip->getFromIndex($i);

                    if ($entry === '') {
                        continue;
                    }

                    $text .= "\n--- " . $name . " ---\n" . mb_substr($entry, 0, 4000);

                    if (strlen($text) >= $maxLength) {
                        break;
                    }
                }

                $zip->close();
            }

            @unlink($tmp);
        }
    }

    return $text !== '' ? mb_substr($text, 0, $maxLength) : ns_note_ai_binary_text($bytes, $maxLength);
}

/**
 * Review a student note with Gemini.
 *
 * @param array<int,string> $files saved note file paths (main file + photos)
 * @return array{status:string,institute:string,reason:string}
 *         status: approved | rejected | pending (admin decides)
 */
function ns_ai_review_note(
    string $title,
    string $description,
    string $selectedInstitute,
    string $content,
    array $files,
    int $timeoutSeconds = 8
): array {
    $pending = [
        'status' => 'pending',
        'institute' => '',
        'reason' => 'AI could not review this note; waiting for admin approval.'
    ];

    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));

    if ($apiKey === '') {
        return $pending;
    }

    $prompt =
        'You are moderating notes for Colegio de Montalban, a school in the Philippines. ' .
        'Decide if the submitted material is clearly academic, school-related, and appropriate to share. ' .
        'Then classify it into exactly one institute: ' .
        'ICS = Institute of Computing Studies (programming, computer science, software, databases, IT), ' .
        'ITE = Institute of Technical Education (hardware, electronics, engineering technology, trades, technical drawing), ' .
        'IBE = Institute of Business Education (accounting, business, finance, marketing, management, economics). ' .
        'Approve ONLY when the content is clearly academic AND fits one of those three institutes. ' .
        'Reject spam, advertising, personal ads, gossip, harassment, profanity, puzzles, entertainment, ' .
        'or anything that does not fit an academic institute. ' .
        'If the content is unreadable, too short, ambiguous, or you are not confident, set undecided=true. ' .
        'The student selected "' . $selectedInstitute . '" but you must report the institute the content ' .
        'actually belongs to, so the system can correct a wrong selection. ' .
        'Reply ONLY with JSON: ' .
        '{"academic":true|false,"undecided":true|false,"institute":"ICS|ITE|IBE|","reason":"short explanation"}.' .
        "\n\nTitle: " . mb_substr($title, 0, 300) .
        "\nStudent's institute selection: " . $selectedInstitute .
        "\nDescription: " . mb_substr($description, 0, 800) .
        "\nWritten note: " . mb_substr($content, 0, 6000);

    $parts = [];
    $needsAdmin = false;
    $usedBytes = 0;
    $usedParts = 0;
    $extractedText = '';

    foreach ($files as $file) {
        $path = (string) $file;
        $bytes = ns_note_ai_read_bytes(ns_note_ai_local_path($path));

        if ($bytes === '') {
            // Unknown/unreadable file type: an admin must still see it.
            $needsAdmin = true;
            continue;
        }

        $mime = ns_note_ai_mime($path, $bytes);
        $ext = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));

        if ($usedParts >= 8 || $usedBytes + strlen($bytes) > 12 * 1024 * 1024) {
            $needsAdmin = true;
            continue;
        }

        $isImage = strpos($mime, 'image/') === 0 && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        $isPdf = $mime === 'application/pdf' || $ext === 'pdf';
        $isOffice = in_array($ext, ['docx', 'pptx', 'xlsx'], true);
        $isText = in_array($ext, ['txt', 'csv', 'rtf', 'md'], true) ||
            strpos($mime, 'text/') === 0;

        if ($isImage || $isPdf) {
            // Keep individual payloads small enough for a quick API call.
            if (strlen($bytes) > 4 * 1024 * 1024) {
                $needsAdmin = true;
                continue;
            }

            $parts[] = [
                'inline_data' => [
                    'mime_type' => $isPdf ? 'application/pdf' : $mime,
                    'data' => base64_encode($bytes)
                ]
            ];

            $usedParts++;
            $usedBytes += strlen($bytes);
        } elseif ($isOffice) {
            $text = ns_note_ai_office_text($bytes);

            if ($text !== '') {
                $extractedText .= "\n" . mb_substr($text, 0, 8000);
            } else {
                $needsAdmin = true;
            }
        } elseif ($isText) {
            $extractedText .= "\n" . mb_substr(strip_tags($bytes), 0, 8000);
        } elseif ($ext === 'zip') {
            $archiveText = ns_note_ai_archive_text($bytes);

            if ($archiveText !== '') {
                $extractedText .= "\n" . mb_substr($archiveText, 0, 8000);
            } else {
                $needsAdmin = true;
            }
        } else {
            // Legacy DOC/PPT/XLS, RAR, 7z and other binaries: read what text
            // the file exposes so the AI can still judge its content.
            $binaryText = ns_note_ai_binary_text($bytes);

            if ($binaryText !== '') {
                $extractedText .= "\n" . mb_substr($binaryText, 0, 8000);
            } else {
                $needsAdmin = true;
            }
        }
    }

    $prompt .= "\nText extracted from uploaded files: " . mb_substr($extractedText, 0, 12000);

    array_unshift($parts, ['text' => $prompt]);

    $payload = json_encode([
        'contents' => [['parts' => $parts]],
        'generationConfig' => [
            'temperature' => 0,
            'maxOutputTokens' => 200,
            'responseMimeType' => 'application/json'
        ]
    ], JSON_UNESCAPED_SLASHES);

    $primary = trim((string) ns_env('GEMINI_MODEL', 'gemini-3.8-flash'));
    $models = array_values(array_unique(array_filter([
        $primary,
        'gemini-flash-latest',
        'gemini-2.5-flash'
    ])));

    $text = '';

    foreach ($models as $model) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key=' . rawurlencode($apiKey);

        $ch = curl_init($url);

        if ($ch === false) {
            continue;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            // Fast note review: a slow/unavailable AI falls back to admin.
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => max(2, min(12, $timeoutSeconds))
        ]);

        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $code === 0 || $code === 404) {
            continue;
        }

        if ($code !== 200) {
            break;
        }

        $data = json_decode($response, true);
        $text = (string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? '');

        if ($text !== '') {
            break;
        }
    }

    if ($text === '') {
        return $pending;
    }

    $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
    $result = json_decode($text, true);

    if (!is_array($result) || !array_key_exists('academic', $result)) {
        return $pending;
    }

    $reason = trim((string) ($result['reason'] ?? ''));
    $institute = strtoupper(trim((string) ($result['institute'] ?? '')));
    $validInstitute = in_array($institute, ['ICS', 'ITE', 'IBE'], true);

    if (!empty($result['undecided'])) {
        return [
            'status' => 'pending',
            'institute' => $validInstitute ? $institute : '',
            'reason' => $reason !== '' ? $reason : 'AI is unsure about this note.'
        ];
    }

    if (!(bool) $result['academic']) {
        return [
            'status' => 'rejected',
            'institute' => '',
            'reason' => $reason !== ''
                ? $reason
                : 'This note is not academic or does not fit ICS, ITE, or IBE.'
        ];
    }

    if (!$validInstitute) {
        return [
            'status' => 'pending',
            'institute' => '',
            'reason' => $reason !== ''
                ? $reason
                : 'AI could not classify the note into ICS, ITE, or IBE.'
        ];
    }

    return [
        'status' => $needsAdmin ? 'pending' : 'approved',
        'institute' => $institute,
        'reason' => $needsAdmin
            ? 'AI reviewed the readable parts, but some files need manual admin confirmation.'
            : $reason
    ];
}
