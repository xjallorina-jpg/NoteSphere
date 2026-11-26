<?php
/**
 * NoteSphere - CDM ID validation with Google Gemini.
 *
 * Compares uploaded student ID photos against the reference images in assets/
 * (id.jpg = front, id2.jpg = back). Requires GEMINI_API_KEY in .env.
 * Tries several models; temporary 503 outages fall back to manual review.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function ns_gemini_id_validate(string $frontPath, string $backPath): array
{
    $apiKey = trim((string) ns_env('GEMINI_API_KEY', ''));

    if ($apiKey === '') {
        return [
            'valid' => true,
            'skipped' => true,
            'reason' => 'Gemini API key is not configured; ID was queued for manual review.'
        ];
    }

    // Downscaled references keep the request small and the check quick,
    // while still preserving the design and the president's signature.
    $referenceFront = dirname(__DIR__) . '/assets/id-small.jpg';
    $referenceBack = dirname(__DIR__) . '/assets/id2-small.jpg';

    foreach ([$referenceFront, $referenceBack, $frontPath, $backPath] as $file) {
        if (!is_file($file) || !is_readable($file)) {
            return [
                'valid' => false,
                'skipped' => false,
                'reason' => 'One or more ID images could not be read. Please upload clear photos of both sides.'
            ];
        }
    }

    $prompt =
        'You are validating a Colegio de Montalban (CDM) student ID for registration. ' .
        'Image 1 is the official FRONT reference design. Image 2 is the official BACK reference design. ' .
        'Image 3 is the submitted FRONT. Image 4 is the submitted BACK. ' .
        'Decide if the submitted images are genuine CDM student ID cards matching the reference design. ' .
        'Checks: the front must show COLEGIO DE MONtalban branding with the green/yellow design, ' .
        'a student photo, student name, student number, course/program and a student signature. ' .
        'The back must show the school-year table, student details/terms and conditions, and most importantly ' .
        'the CDM President signature line for DR. JOY U. MERCADO (CDM President). ' .
        'If the submitted design is different, not CDM, missing the president signature, or the signature is not ' .
        'consistent with the reference, return valid=false. ' .
        'Reply ONLY with JSON: {"valid":true|false,"reason":"short explanation"}.';

    $parts = [['text' => $prompt]];

    foreach ([$referenceFront, $referenceBack, $frontPath, $backPath] as $file) {
        $parts[] = [
            'inline_data' => [
                'mime_type' => 'image/jpeg',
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
    // One quick attempt only. If the service is busy, fall back to admin
    // review instead of making the student wait through multiple retries.
    $models = [$primary];

    $lastReason = '';

    foreach ($models as $model) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key=' . rawurlencode($apiKey);

        $ch = curl_init($url);

        if ($ch === false) {
            return [
                'valid' => false,
                'skipped' => false,
                'reason' => 'Could not start the AI validation request.'
            ];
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
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        // Model unavailable for this key/project — try the next one.
        if ($httpCode === 404) {
            continue;
        }

        // Temporary high demand / outage — do not reject a student for it.
        if ($httpCode === 503 || $httpCode === 429 || $httpCode === 0) {
            $lastReason = 'Gemini is temporarily busy; the ID was queued for manual review.';
            continue;
        }

        if ($response === false || $error !== '') {
            return [
                'valid' => false,
                'skipped' => false,
                'reason' => 'AI validation is temporarily unavailable. Please try again later.'
            ];
        }

        $data = json_decode($response, true);
        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

        if ($text === '') {
            return [
                'valid' => false,
                'skipped' => false,
                'reason' => 'AI validation returned no result (HTTP ' . $httpCode . ').'
            ];
        }

        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
        $result = json_decode($text, true);

        if (!is_array($result) || !array_key_exists('valid', $result)) {
            return [
                'valid' => false,
                'skipped' => false,
                'reason' => 'AI validation returned an unreadable result.'
            ];
        }

        return [
            'valid' => (bool) $result['valid'],
            'skipped' => false,
            'reason' => trim((string) ($result['reason'] ?? ''))
        ];
    }

    return [
        'valid' => true,
        'skipped' => true,
        'reason' => $lastReason !== ''
            ? $lastReason
            : 'No available Gemini model could validate the ID; queued for manual review.'
    ];
}
