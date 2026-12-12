<?php
/**
 * NoteSphere - fast AI check for Help Board comments.
 *
 * Decides whether a peer comment actually helps the student who asked.
 * Conservative: when unsure, nothing is awarded. Bound to ~1.2s so posting
 * and page loads stay fast.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * @return array{helpful: ?bool, reason: string}
 *         helpful = true (helpful), false (not helpful), null (unknown)
 */
function ns_ai_comment_helpful(
    string $questionTitle,
    string $questionDetails,
    string $comment
): array {
    $unknown = ['helpful' => null, 'reason' => 'AI could not review this comment.'];

    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));
    if ($apiKey === '') {
        return $unknown;
    }

    $prompt =
        'You are checking peer help on a school Help Board in the Philippines. ' .
        'The question and comment may be in English, Filipino/Tagalog, or Taglish. Read and understand them before deciding. ' .
        'Decide whether the comment actually helps answer or meaningfully guide ' .
        'the student who posted the question. ' .
        'Mark helpful=true ONLY when the comment actually answers the posted ' .
        'question or gives a real explanation, example, or useful direction that ' .
        'the asker can act on. Being merely polite, agreeing, or vaguely supportive ' .
        'is NOT helpful. When you mark helpful=true, the system closes the post ' .
        'and awards points, so be confident and never guess. ' .
        'Mark helpful=false for greetings, "same", jokes, "I don\'t know", "ok lang", "thanks" with no answer, ' .
        'promotions, personal chatter, or unrelated replies. ' .
        'If unsure or the text is too short/unclear, set undecided=true. ' .
        'Never guess. Reply ONLY with JSON: ' .
        '{"helpful":true|false,"undecided":true|false,"reason":"short explanation"}.' .
        "\n\nQuestion: " . mb_substr($questionTitle, 0, 300) .
        "\nDetails: " . mb_substr($questionDetails, 0, 900) .
        "\nComment: " . mb_substr($comment, 0, 900);

    $model = trim((string) ns_env('GEMINI_MODEL', 'gemini-3.5-flash-lite'));
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model)
        . ':generateContent?key=' . rawurlencode($apiKey);

    $payload = json_encode([
        'contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => [
            'temperature' => 0,
            'maxOutputTokens' => 80,
            'responseMimeType' => 'application/json'
        ]
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        return $unknown;
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return $unknown;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT_MS => 700,
        CURLOPT_TIMEOUT_MS => 1200
    ]);

    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $code !== 200) {
        return $unknown;
    }

    $data = json_decode((string) $response, true);
    $text = (string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? '');

    if ($text === '') {
        return $unknown;
    }

    $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)) ?? $text;
    $result = json_decode(trim($text), true);

    if (
        !is_array($result) ||
        !array_key_exists('helpful', $result) ||
        !empty($result['undecided'])
    ) {
        return $unknown;
    }

    return [
        'helpful' => (bool) $result['helpful'],
        'reason' => trim((string) ($result['reason'] ?? ''))
    ];
}
