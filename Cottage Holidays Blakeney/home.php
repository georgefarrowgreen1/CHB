<?php
// Serve the uploaded hero and the first screen from live public data.
// If rendering fails, the app can still hydrate the static HTML shell.
$html = @file_get_contents(__DIR__ . '/index.html');
if ($html === false) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

$out = $html;
try {
    require_once __DIR__ . '/ssr-store.php';
    require_once __DIR__ . '/ssr-lib.php';
    require_once __DIR__ . '/reviews-lib.php';
    require_once __DIR__ . '/hero-shell.php';
    $pdo = ssr_connection();
    try {
        $data = home_ssr_data($pdo, $html);
        $content = $data['content'];
    } catch (Throwable $e) {
        // Keep the uploaded hero even on a database missing listing columns.
        $content = ssr_read_content($pdo, ['hero-bg']);
    }
    $out = inject_live_hero($html, trim(ssr_str($content, 'hero-bg')), 'https://cottageholidaysblakeney.co.uk');
    if (isset($data)) {
        $out = ssr_home($out, $data);
    }
} catch (Throwable $e) {
    // Serve the best available shell even if a read or render failed.
}

// Two reads on a warm page. The same content query retrieves the hero,
// published card fields and the change stamps behind the review figures.
function home_ssr_data(PDO $pdo, string $shell): array
{
    $props = ssr_listings($pdo);
    preg_match_all('#data-edit-(?:text|img)="([a-z0-9_-]+)"#', $shell, $m);
    $keys = array_fill_keys($m[1], true);
    foreach ($props as $p) {
        $k = (string) ($p['prop_key'] ?? '');
        foreach (ssr_card_keys($k) as $ck) {
            $keys[$ck] = true;
        }
        $keys['occupancy-' . $k] = true;
        $keys['images-' . $k] = true;
    }
    $names = array_merge(array_keys($keys), ['hero-bg', 'reviews', 'reviews-memo']);
    foreach (REVIEW_SUMMARY_TABLES as $table) {
        $names[] = CHB_STAMP_KEY . $table;
    }
    $content = ssr_read_content($pdo, $names);
    $stamps = [];
    foreach (REVIEW_SUMMARY_TABLES as $table) {
        $stamps[$table] = (int) ($content[CHB_STAMP_KEY . $table] ?? 0);
        unset($content[CHB_STAMP_KEY . $table]);
    }
    $curated = reviews_curated_from($content['reviews'] ?? []);
    $reviews = reviews_cached_summary(reviews_fingerprint($stamps, $curated), $content['reviews-memo'] ?? null);
    unset($content['reviews'], $content['reviews-memo']);
    // Only bootstrap.php writes the memo. A cold or stale page can still
    // render accurate ratings immediately from the two approved-review lists.
    $reviews ??= reviews_summary(reviews_merge(reviews_guest_rows($pdo), $curated));
    return ['content' => $content, 'props' => $props, 'reviews' => $reviews, 'base' => '/'];
}

// Conditional GET, so an installed PWA's launch costs a ~0-byte 304 instead of
// re-downloading a byte-identical 34.5KB shell. See shell-etag.php for why the
// comparison has to tolerate mod_deflate's "-gzip" suffix.
require_once __DIR__ . '/shell-etag.php';
shell_send_html($out);
