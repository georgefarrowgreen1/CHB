<?php
// ============================================================
//  experiences-page.php — server-rendered shell for /experiences.
//
//  NB: since the owner restricted things to do to guests who have booked,
//  this route renders NO list and is noindex — it only keeps /experiences
//  working as a link (the app then asks experiences.php, which refuses
//  anyone who hasn't booked). The history below is why the route exists.
//
// ============================================================
require_once __DIR__ . '/ssr-lib.php';
require_once __DIR__ . '/hero-shell.php';

$html = @file_get_contents(__DIR__ . '/index.html');
if ($html === false) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

$out = $html;
try {
    require_once __DIR__ . '/ssr-store.php';
    $content = ssr_read_content(ssr_connection(), ['hero-bg']);
    $out = inject_live_hero($html, trim(ssr_str($content, 'hero-bg')), 'https://cottageholidaysblakeney.co.uk', false);
} catch (\Throwable $e) {
    $out = $html; // any hiccup → the untouched shell
}

// Conditional GET, so an installed PWA's launch costs a ~0-byte 304 instead of
// re-downloading a byte-identical 34.5KB shell. See shell-etag.php for why the
// comparison has to tolerate mod_deflate's "-gzip" suffix.
header('X-Robots-Tag: noindex');
require_once __DIR__ . '/shell-etag.php';
shell_send_html($out);
