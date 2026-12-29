<?php
/** /sitemap.xml: the public pages, for search engines */
require __DIR__ . '/includes/functions.php';

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach (sitemap_paths() as $p) echo '<url><loc>' . htmlspecialchars(full_url($p), ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
echo "</urlset>\n";
