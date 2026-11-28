<?php

// Public canonical pages and the published cottages. The private guest guide
// at /experiences is deliberately omitted.
require_once __DIR__ . '/public-pages-lib.php';

header('Content-Type: application/xml; charset=UTF-8');
$data = public_pages_catalogue();
$pages = [
    ['path' => '/', 'photo' => $data['hero']],
    ['path' => '/cottages', 'photo' => $data['cottages'][0]['photo'] ?? ''],
    ['path' => '/staying-in-blakeney', 'photo' => ''],
];
foreach ($data['cottages'] as $cottage) {
    $pages[] = ['path' => $cottage['path'], 'photo' => $cottage['galleryPhoto']];
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

foreach ($pages as $page) {
    echo "  <url>\n";
    echo '    <loc>' . ssr_esc(SEO_ORIGIN . $page['path']) . "</loc>\n";
    if ($page['photo'] !== '') {
        echo "    <image:image>\n";
        echo '      <image:loc>' . ssr_esc(SEO_ORIGIN . '/' . $page['photo']) . "</image:loc>\n";
        echo "    </image:image>\n";
    }
    echo "  </url>\n";
}
echo "</urlset>\n";
