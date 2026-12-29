<?php
/** /robots.txt. The staff area is not named here on purpose: this file is public, and those pages already say "noindex". */
require __DIR__ . '/includes/functions.php';

header('Content-Type: text/plain; charset=utf-8');
echo "User-agent: *\nDisallow:\n\nSitemap: " . full_url('sitemap.xml') . "\n";
