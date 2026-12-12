<?php
/** Dynamic sitemap: follows whatever public domain currently serves the app. */
declare(strict_types=1);

require_once __DIR__ . '/includes/site_url.php';

header('Content-Type: application/xml; charset=UTF-8');

$pages = [
    [''                    => ['weekly', '1.0']],
    ['auth/login.php'      => ['monthly', '0.6']],
    ['auth/register.php'   => ['monthly', '0.8']],
];

echo '<?xml version="1.0" encoding="UTF-8"?' . ">\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($pages as $entry): ?>
<?php foreach ($entry as $path => $meta): ?>
    <url>
        <loc><?= htmlspecialchars(ns_public_url((string) $path), ENT_QUOTES | ENT_XML1, 'UTF-8') ?></loc>
        <changefreq><?= $meta[0] ?></changefreq>
        <priority><?= $meta[1] ?></priority>
    </url>
<?php endforeach; ?>
<?php endforeach; ?>
</urlset>
