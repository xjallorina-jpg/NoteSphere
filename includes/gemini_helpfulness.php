<?php
/**
 * NoteSphere - AI check for Help Board comments.
 *
 * Decides whether a peer comment actually helps the student who asked.
 * Conservative: when unsure, nothing is awarded. Runs in the background, so
 * it can afford a few seconds for a real answer.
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
        'Your job: decide whether the comment actually helps answer or meaningfully guide ' .
        'the student who posted the question. ' .
        'First check correctness: does the comment address the actual question, and is what it says correct and relevant? ' .
        'Mark helpful=true when the comment gives a correct answer, a real explanation, an example, or clear steps ' .
        'that the asker can act on. A short but correct and specific answer can be helpful. ' .
        'Mark helpful=false when the comment is wrong or misleading, answers a different question, ' .
        'or is only polite chatter: greetings, "same", jokes, "I don\'t know", "ok lang", "thanks" with no answer, ' .
        'promotions, personal chatter, or unrelated replies. ' .
        'Being merely polite, agreeing, or vaguely supportive is NOT helpful. ' .
        'When you mark helpful=true, the system closes the post and awards points, so be confident and never guess. ' .
        'If the text is too short or unclear to judge, set undecided=true. ' .
        'Reply ONLY with JSON: ' .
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
        CURLOPT_CONNECTTIMEOUT_MS => 2500,
        CURLOPT_TIMEOUT_MS => 8000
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
        !array_key_exists('helpful', $result)
    ) {
        return $unknown;
    }

    // Undecided is a final "no points" answer, not a technical failure, so it
    // is not re-checked on every page load.
    if (!empty($result['undecided'])) {
        return [
            'helpful' => false,
            'reason' => trim((string) ($result['reason'] ?? '')) ?: 'AI was not sure this comment helps.'
        ];
    }

    return [
        'helpful' => (bool) $result['helpful'],
        'reason' => trim((string) ($result['reason'] ?? ''))
    ];
}
