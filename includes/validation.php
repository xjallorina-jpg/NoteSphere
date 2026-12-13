<?php
/**
 * NoteSphere - Functionality helpers
 * ---------------------------------------------------------------------------
 * Quality model: FUNCTIONALITY (ISO/IEC 25010)
 *
 * Reusable, additive helpers for consistent behaviour:
 *   - JSON / redirect responses with the right headers;
 *   - input validation and normalisation;
 *   - password policy checks;
 *   - uploaded-file verification.
 *
 * Existing pages keep their own logic; these helpers are available for new
 * code and for the quality endpoints (health.php, 404.php).
 */

if (!defined('NOTESPHERE_VALIDATION_LOADED')) {
    define('NOTESPHERE_VALIDATION_LOADED', true);

    /**
     * Send a JSON response and stop.
     *
     * @param mixed $data
     * @param array<string, string> $headers Extra headers.
     */
    function ns_json_response($data, int $status = 200, array $headers = array()): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }

        echo json_encode($data, $flags);
        exit;
    }

    /**
     * Redirect and stop.
     */
    function ns_redirect(string $url, int $status = 302): void
    {
        if (!headers_sent()) {
            header('Location: ' . $url, true, $status);
        }

        exit;
    }

    /**
     * Stop with a plain-text / JSON error.
     */
    function ns_abort(int $status, string $message, bool $json = false): void
    {
        if ($json) {
            ns_json_response(array('ok' => false, 'error' => $message), $status);
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=UTF-8');
            header('Cache-Control: no-store');
        }

        echo $message;
        exit;
    }

    function ns_valid_email(string $email): bool
    {
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * True for a positive integer id (used for note/user ids).
     *
     * @param mixed $value
     */
    function ns_valid_int_id($value): bool
    {
        return is_scalar($value) && preg_match('/^[1-9][0-9]{0,18}$/', (string) $value) === 1;
    }

    /**
     * Trim text, enforce valid UTF-8 and optionally cap its length.
     *
     * @param mixed $value
     */
    function ns_clean_text($value, int $maxLength = 0): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = trim($text);

        if ($text !== '' && function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) {
            $text = function_exists('mb_convert_encoding')
                ? mb_convert_encoding($text, 'UTF-8', 'UTF-8')
                : (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
        }

        if ($maxLength > 0) {
            $text = function_exists('mb_substr') ? mb_substr($text, 0, $maxLength) : substr($text, 0, $maxLength);
        }

        return $text;
    }

    /**
     * Human-readable password policy violations (empty array = accepted).
     *
     * @return string[]
     */
    function ns_password_policy_errors(string $password): array
    {
        $errors = array();

        if (strlen($password) < 8) {
            $errors[] = 'at least 8 characters';
        }

        if (!preg_match('/[A-Za-z]/', $password)) {
            $errors[] = 'at least one letter';
        }

        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'at least one number';
        }

        return $errors;
    }

    /**
     * Verify one entry of $_FILES against an extension allow-list.
     *
     * @param array<string, mixed> $file
     * @param string[] $allowedExtensions
     * @return string|null Error message, or null when the file is acceptable.
     */
    function ns_upload_error(array $file, array $allowedExtensions, int $maxBytes = 1073741824): ?string
    {
        $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($code === UPLOAD_ERR_NO_FILE) {
            return 'No file was selected.';
        }

        if ($code !== UPLOAD_ERR_OK) {
            return 'The file could not be uploaded (error code ' . $code . ').';
        }

        $tmp = (string) ($file['tmp_name'] ?? '');

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return 'The uploaded file could not be verified.';
        }

        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0) {
            return 'The selected file is empty.';
        }

        if ($size > $maxBytes) {
            return 'The file is too large.';
        }

        $extension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

        if (!in_array($extension, array_map('strtolower', $allowedExtensions), true)) {
            return 'This file type is not supported.';
        }

        return null;
    }
}
