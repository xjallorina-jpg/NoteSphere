<?php
/**
 * Compatibility entry point.
 *
 * Older installed PWA shortcuts use /NoteSphere/index.php as their start URL.
 * Send them to the public website while keeping the app path-agnostic
 * (works on localhost, a subfolder, or a deployed domain).
 */
$query = $_SERVER['QUERY_STRING'] ?? '';
header('Location: website/index.php' . ($query !== '' ? '?' . $query : ''), true, 302);
exit;
