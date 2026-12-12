<?php
/** Dynamic robots.txt: sitemap URL follows the live domain. */
declare(strict_types=1);

require_once __DIR__ . '/includes/site_url.php';

header('Content-Type: text/plain; charset=UTF-8');

echo "User-agent: *\n";
echo "Allow: /\n";
echo "\n";
echo "Sitemap: " . ns_public_url('sitemap.xml') . "\n";
