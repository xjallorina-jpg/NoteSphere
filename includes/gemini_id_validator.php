<?php
/**
 * NoteSphere - CDM ID validation with Google Gemini.
 *
 * Compares uploaded student ID photos against the reference images in assets/
 * (id.jpg = front, id2.jpg = back). Requires GEMINI_API_KEY in .env.
 *
 * Result statuses:
 *   valid       - Gemini confirmed the submitted ID matches the references.
 *   invalid     - Gemini confirmed the submitted ID does NOT match.
 *   unavailable - Gemini could not be reached/read the images (error, timeout,
 *                 rate limit, 503, bad API response, missing key). The caller
 *                 must NOT issue an OTP: the ID is queued for admin review.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function ns_gemini_id_validate(
    string $frontPath,
    string $backPath,
    string $frontMime = 'image/jpeg',
    string $backMime = 'image/jpeg'
): array {
    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));

    if ($apiKey === '') {
        return [
            'status' => 'unavailable',
            'valid' => false,
            'skipped' => true,
            'reason' => 'Gemini API key is not configured. The ID was queued for manual admin review.'
        ];
    }

    // Downscaled references keep the request small and the check quick,
    // while still preserving the design and the president's signature.
    $referenceFront = dirname(__DIR__) . '/assets/id-small.jpg';
    $referenceBack = dirname(__DIR__) . '/assets/id2-small.jpg';

    foreach ([$referenceFront, $referenceBack, $frontPath, $backPath] as $file) {
        if (!is_file($file) || !is_readable($file)) {
            return [
                'status' => 'invalid',
                'valid' => false,
                'skipped' => false,
                'reason' => 'One or more ID images could not be read. Please upload clear photos of both sides.'
            ];
        }
    }

    $prompt =
        'You are validating a Colegio de Montalban (CDM) student ID for registration. ' .
        'Image 1 is the official FRONT reference example. Image 2 is the official BACK reference example. ' .
        'Image 3 is the submitted FRONT. Image 4 is the submitted BACK. ' .
        'Decide if the submitted images are genuine CDM student ID cards matching the reference examples. ' .
        'Checks: the front must show COLEGIO DE MONtalban branding with the green/yellow design, ' .
        'a student photo, student name, student number, course/program and a student signature. ' .
        'The back must show the school-year table, student details/terms and conditions, and most importantly ' .
        'the CDM President signature line for DR. JOY U. MERCADO (CDM President). ' .
        'If the submitted design is different, not CDM, missing the president signature, or the signature is not ' .
        'consistent with the reference example, return valid=false. ' .
        'Reply ONLY with JSON: {"valid":true|false,"reason":"short explanation"}.';

    $parts = [['text' => $prompt]];

    $images = [
        [$referenceFront, 'image/jpeg'],
        [$referenceBack, 'image/jpeg'],
        [$frontPath, $frontMime],
        [$backPath, $backMime]
    ];

    foreach ($images as [$file, $mime]) {
        $parts[] = [
            'inline_data' => [
                'mime_type' => $mime,
                'data' => base64_encode((string) file_get_contents($file))
            ]
        ];
    }

    $payload = json_encode([
        'contents' => [['parts' => $parts]],
        'generationConfig' => [
            'temperature' => 0,
            'maxOutputTokens' => 200,
            'responseMimeType' => 'application/json'
        ]
    ], JSON_UNESCAPED_SLASHES);

    $primary = trim((string) ns_env('GEMINI_MODEL', 'gemini-3.8-flash'));

    // Fallbacks only cover an unavailable/deployed model name; they do not
    // give a student multiple chances when the service itself is down.
    $models = [$primary, 'gemini-flash-latest', 'gemini-2.5-flash'];
    $models = array_values(array_unique(array_filter($models)));

    $lastReason = '';

    foreach ($models as $model) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key=' . rawurlencode($apiKey);

        $ch = curl_init($url);

        if ($ch === false) {
            $lastReason = 'Could not start the AI validation request.';
            continue;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            // Fast ID check; an unavailable AI falls back to admin review.
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 6
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        // No connection / timeout / cURL failure: this is a service problem,
        // not a bad ID. Stop immediately and queue for admin review.
        if ($response === false || $error !== '' || $httpCode === 0) {
            $lastReason = 'Gemini could not be reached (connection error).';
            break;
        }

        // Model unavailable for this key/project — try the next model.
        if ($httpCode === 404) {
            $lastReason = 'The AI validation model is unavailable.';
            continue;
        }

        // Service-wide outage/rate limit: extra attempts only make students wait.
        if ($httpCode === 429 || $httpCode >= 500) {
            $lastReason = 'Gemini is temporarily busy. The ID was queued for manual admin review.';
            break;
        }

        if ($httpCode >= 400) {
            $lastReason = 'AI validation request failed (HTTP ' . $httpCode . ').';
            break;
        }

        $data = json_decode($response, true);
        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

        if ($text === '') {
            $lastReason = 'AI validation returned no result (HTTP ' . $httpCode . ').';
            continue;
        }

        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
        $result = json_decode($text, true);

        if (!is_array($result) || !array_key_exists('valid', $result)) {
            $lastReason = 'AI validation returned an unreadable result.';
            continue;
        }

        $isInvalid = !(bool) $result['valid'];

        return [
            'status' => $isInvalid ? 'invalid' : 'valid',
            'valid' => !$isInvalid,
            'skipped' => false,
            'reason' => trim((string) ($result['reason'] ?? ''))
        ];
    }

    return [
        'status' => 'unavailable',
        'valid' => false,
        'skipped' => true,
        'reason' => $lastReason !== ''
            ? $lastReason
            : 'AI validation could not be completed; the ID was queued for manual admin review.'
    ];
}
