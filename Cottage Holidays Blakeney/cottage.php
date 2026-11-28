<?php
// A public cottage is an HTML document first. The guest app hydrates its gallery,
// booking controls and account features after the first paint.
require_once __DIR__ . '/cottage-ssr.php';
require_once __DIR__ . '/hero-shell.php';
require_once __DIR__ . '/seo-lib.php';
require_once __DIR__ . '/shell-etag.php';

function cottage_status_page(int $status, string $title, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    if ($status === 503) {
        header('Retry-After: 120');
    }
    $title = ssr_esc($title);
    echo '<!doctype html><html lang="en-GB"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $title . ' | Cottage Holidays Blakeney</title></head>'
        . '<body><main><h1>' . $title . '</h1><p>' . ssr_esc($message) . '</p>'
        . '<p><a href="/cottages">Browse our cottages</a> · <a href="/">Home</a></p></main></body></html>';
}

$request = $_SERVER['REQUEST_URI'] ?? '';
$path = (string) parse_url($request, PHP_URL_PATH);
$slug = cottage_route_slug($path);
if ($slug === null) {
    cottage_status_page(404, 'Cottage not found', 'This cottage link does not match a page.');
    return;
}

try {
    // Do not use db.php here: it opens a session and can return a JSON error
    // before this route has a chance to send an HTML response.
    if (!is_file(__DIR__ . '/config.php')) {
        throw new RuntimeException('No database configuration.');
    }
    require_once __DIR__ . '/config.php';
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 3,
    ]);

    $st = $pdo->prepare('SELECT prop_key, name, slug, max_total, max_adults, address
                         FROM properties
                         WHERE (slug = ? OR prop_key = ?) AND archived_at IS NULL AND unlisted = 0
                         ORDER BY CASE WHEN slug = ? THEN 0 ELSE 1 END LIMIT 1');
    $st->execute([$slug, $slug, $slug]);
    $property = $st->fetch();
    if (!$property) {
        cottage_status_page(404, 'Cottage not found', 'This cottage may have moved or is no longer listed.');
        return;
    }

    $key = $property['prop_key'];
    $property['slug'] = strtolower((string) ($property['slug'] ?: $key));
    $canonicalPath = '/cottages/' . rawurlencode($property['slug']);
    if ($path !== $canonicalPath) {
        $query = (string) parse_url($request, PHP_URL_QUERY);
        $keep = $query !== '' && !preg_match('/[\r\n]/', $query) ? '?' . $query : '';
        header('Location: ' . $canonicalPath . $keep, true, 301);
        return;
    }

    // Only this property's public fields are read. In particular, don't load
    // welcome instructions, arrival details or operational content for SSR.
    $wanted = cottage_public_content_keys($key);
    $stmt = $pdo->prepare('SELECT item_key, item_value FROM content WHERE item_key IN (' . implode(',', array_fill(0, count($wanted), '?')) . ')');
    $stmt->execute($wanted);
    $content = [];
    foreach ($stmt->fetchAll() as $row) {
        $raw = $row['item_value'];
        $value = json_decode((string) $raw, true);
        $content[$row['item_key']] = $value === null && $raw !== 'null' ? $raw : $value;
    }
    $images = cottage_public_images($content['images-' . $key] ?? []);
    if (!$images) {
        $images = cottage_public_images([$content[ssr_card_keys($key)['img']] ?? '']);
    }
    $seo = seo_property($property, $content, $images);
    if (($_GET['metadata'] ?? '') === '1') {
        $json = seo_json($seo);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo $json;
        return;
    }

    $html = file_get_contents(__DIR__ . '/index.html');
    if (!is_string($html)) {
        throw new RuntimeException('The public page shell is unavailable.');
    }
    // Keep the home hero available if the guest navigates back, without
    // preloading it on a route whose initial view is the cottage.
    $html = inject_live_hero($html, ssr_str($content, 'hero-bg'), 'https://cottageholidaysblakeney.co.uk', false);
    $out = cottage_ssr_body(seo_head($html, $seo), cottage_public_data($property, $content, $images, $seo));
} catch (\Throwable $e) {
    // A temporary database or build problem is not an indexable homepage at a
    // second URL, nor evidence that an existing cottage has gone away.
    cottage_status_page(503, 'This cottage page is temporarily unavailable', 'Please try again shortly.');
    return;
}

shell_send_html($out);
