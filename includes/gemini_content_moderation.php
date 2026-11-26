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
function ns_ai_moderate_content(string $kind, string $title, string $details, string $extra = ''): array
{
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
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 12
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
