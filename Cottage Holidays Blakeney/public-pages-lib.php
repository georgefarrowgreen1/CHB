<?php

require_once __DIR__ . '/ssr-lib.php';
require_once __DIR__ . '/seo-lib.php';
require_once __DIR__ . '/shell-etag.php';

function public_pages_photo($value): string
{
    if (!is_string($value)) {
        return '';
    }
    $path = ltrim(trim($value), '/');
    if (!preg_match('#^uploads/[a-z0-9][a-z0-9_.-]*\.(jpe?g|png|webp)$#i', $path)
        || preg_match('#^uploads/(chat|deposit-evidence)-#i', $path)) {
        return '';
    }
    return $path;
}

function public_pages_excerpt(string $text): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(ssr_text($text))));
    if (preg_match('/^(.{1,180}[.!?])(?: |$)/u', $text, $m)) {
        return $m[1];
    }
    return (string) preg_replace('/^(\S.{0,159}\S)\s.+$/u', '$1…', $text);
}

// Use a whole sentence or a short amenity label, preserving qualifications
// such as "no designated parking" instead of inferring access from keywords.
function public_pages_matching_fact(array $sources, string $pattern): string
{
    foreach ($sources as $source) {
        if (!is_string($source)) {
            continue;
        }
        $sentences = preg_split('/\R+|(?<=[.!?])\s+/u', strip_tags(ssr_text($source))) ?: [];
        foreach ($sentences as $sentence) {
            $fact = trim((string) preg_replace('/\s+/u', ' ', $sentence));
            if (preg_match('/^.{1,185}$/u', $fact) && preg_match($pattern, $fact)) {
                return $fact;
            }
        }
    }
    return '';
}

function public_pages_comparison_facts(array $content, string $key): array
{
    $access = ssr_str($content, 'access-' . $key);
    $description = ssr_str($content, $key . '-desc');
    $amenities = $content['amenities-' . $key] ?? [];
    $amenities = is_array($amenities) ? $amenities : [];
    $sources = array_merge([$access, $description], $amenities);
    $location = trim(ssr_text(ssr_str($content, $key . '-location')));
    return array_filter([
        'Parking' => public_pages_matching_fact(array_merge([$access], $amenities, [$description]), '/\b(?:parking|car[ -]?park|off[ -]road)\b/i'),
        'Stairs and access' => public_pages_matching_fact($sources, '/\b(?:stairs?|staircases?|stairways?|step[ -]?free|wheelchair|level access|[0-9]+ steps?)\b/i')
            ?: public_pages_matching_fact($sources, '/\b(?:upstairs|downstairs|ground[ -]floor)\b/i'),
        'Location' => $location !== '' ? public_pages_excerpt(ssr_str($content, $key . '-location'))
            : public_pages_matching_fact([$description], '/\b(?:quay|coast(?:al)? (?:path|trail)|Westgate Street|High Street)\b/i'),
    ]);
}

// Explicit public fields only. The fallback links to the original cottages,
// whose pages can explain if the live details are unavailable.
function public_pages_catalogue(): array
{
    $rows = [
        ['prop_key' => '21a', 'slug' => '21a-westgate', 'name' => '21A Westgate Street'],
        ['prop_key' => 'jollyboat', 'slug' => 'jollyboat', 'name' => 'Jollyboat Cottage'],
        ['prop_key' => 'pimpernel', 'slug' => 'pimpernel', 'name' => 'Pimpernel Cottage'],
    ];
    $content = [];
    try {
        if (!is_file(__DIR__ . '/config.php')) {
            throw new RuntimeException('No site configuration');
        }
        require_once __DIR__ . '/config.php';
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $rows = $pdo->query(
            'SELECT prop_key, slug, name, couple_rate, max_adults, max_total FROM properties
             WHERE archived_at IS NULL AND unlisted = 0 ORDER BY sort_order, name',
        )->fetchAll();

        $keys = ['hero-bg'];
        foreach ($rows as $row) {
            $key = $row['prop_key'];
            $card = ssr_card_keys($key);
            array_push(
                $keys,
                $key . '-title',
                $key . '-subtitle',
                $key . '-desc',
                $key . '-location',
                'access-' . $key,
                'amenities-' . $key,
                'occupancy-' . $key,
                'images-' . $key,
                $card['img'],
            );
        }
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $query = $pdo->prepare("SELECT item_key, item_value FROM content WHERE item_key IN ($placeholders)");
        $query->execute($keys);
        foreach ($query->fetchAll() as $row) {
            $decoded = json_decode((string) $row['item_value'], true);
            $content[$row['item_key']] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row['item_value'];
        }
    } catch (Throwable $e) {
        // Keep the names if the property query worked, even if content did not.
    }

    $cottages = [];
    foreach ($rows as $row) {
        $key = (string) $row['prop_key'];
        $slug = strtolower((string) ($row['slug'] ?: $key));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $slug)) {
            continue;
        }
        $name = trim(ssr_text(ssr_str($content, $key . '-title'))) ?: (string) $row['name'];
        $description = public_pages_excerpt(ssr_str($content, $key . '-desc'));
        $subtitle = trim(ssr_text(ssr_str($content, $key . '-subtitle')));
        $limit = isset($row['max_total']) ? ssr_sleeps($row, $content) : '';
        $rate = (float) ($row['couple_rate'] ?? 0);
        $gallery = $content['images-' . $key] ?? [];
        $gallery = is_array($gallery) ? array_values(array_filter(array_map('public_pages_photo', $gallery))) : [];
        $card = ssr_card_keys($key);
        $photo = public_pages_photo($content[$card['img']] ?? null) ?: ($gallery[0] ?? '');
        $cottages[] = [
            'path' => '/cottages/' . $slug,
            'name' => $name,
            'description' => $description,
            'facts' => $subtitle ?: $limit,
            'comparisonFacts' => public_pages_comparison_facts($content, $key),
            'rate' => $rate > 0 ? ssr_gbp($rate) : '',
            'photo' => $photo,
            'galleryPhoto' => $gallery[0] ?? '',
        ];
    }
    return ['cottages' => $cottages, 'hero' => public_pages_photo($content['hero-bg'] ?? null)];
}

function public_pages_link(array $page, string $path, string $name): string
{
    $current = $page['path'] === $path ? ' aria-current="page"' : '';
    return '<a href="' . ssr_esc($path) . '"' . $current . '>' . ssr_esc($name) . '</a>';
}

function public_pages_send(array $page, string $main, array $entities = []): void
{
    $canonical = SEO_ORIGIN . $page['path'];
    $title = $page['title'] . ' | Cottage Holidays Blakeney';
    $image = SEO_ORIGIN . '/' . ($page['image'] ?: 'logo.png');
    $breadcrumbs = $canonical . '#breadcrumb';
    $pageNode = [
        '@type' => $page['type'] ?? 'WebPage',
        '@id' => $canonical . '#page',
        'name' => $page['title'],
        'description' => $page['description'],
        'url' => $canonical,
        'inLanguage' => 'en-GB',
        'breadcrumb' => ['@id' => $breadcrumbs],
    ];
    if (isset($page['entity'])) {
        $pageNode['mainEntity'] = ['@id' => $page['entity']];
    }
    $json = seo_json([
        '@context' => 'https://schema.org',
        '@graph' => array_merge([
            $pageNode,
            [
                '@type' => 'BreadcrumbList',
                '@id' => $breadcrumbs,
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => SEO_ORIGIN . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $page['label'], 'item' => $canonical],
                ],
            ],
        ], $entities),
    ]);

    ob_start();
    ?><!doctype html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= ssr_esc($title) ?></title>
    <meta name="description" content="<?= ssr_esc($page['description']) ?>">
    <meta name="robots" content="index, follow, max-image-preview:large">
    <link rel="canonical" href="<?= ssr_esc($canonical) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Cottage Holidays Blakeney">
    <meta property="og:title" content="<?= ssr_esc($title) ?>">
    <meta property="og:description" content="<?= ssr_esc($page['description']) ?>">
    <meta property="og:url" content="<?= ssr_esc($canonical) ?>">
    <meta property="og:image" content="<?= ssr_esc($image) ?>">
    <meta name="twitter:card" content="<?= $page['image'] !== '' ? 'summary_large_image' : 'summary' ?>">
    <link rel="icon" href="/logo.svg?v=3" type="image/svg+xml">
    <link rel="stylesheet" href="/public-seo.css?v=1">
    <script type="application/ld+json"><?= $json ?></script>
    <script defer src="/search-attribution.js?v=1"></script>
</head>
<body class="public-site">
    <a class="ps-skip" href="#content">Skip to content</a>
    <header class="ps-header">
        <div class="ps-frame ps-bar">
            <a class="ps-brand" href="/"><img src="/logo.svg?v=3" alt="" width="50" height="30"> Cottage Holidays Blakeney</a>
            <nav aria-label="Main navigation">
                <?= public_pages_link($page, '/cottages', 'Cottages') ?>
                <?= public_pages_link($page, '/staying-in-blakeney', 'Staying in Blakeney') ?>
            </nav>
        </div>
    </header>
    <main id="content" class="ps-frame">
        <nav class="ps-crumb" aria-label="Breadcrumb"><a href="/">Home</a><span aria-hidden="true">/</span><span aria-current="page"><?= ssr_esc($page['label']) ?></span></nav>
        <?= $main ?>
    </main>
    <footer class="ps-footer">
        <div class="ps-frame ps-bar">
            <a class="ps-brand" href="/">Cottage Holidays Blakeney</a>
            <nav aria-label="Footer navigation">
                <?= public_pages_link($page, '/cottages', 'Cottages') ?>
                <?= public_pages_link($page, '/staying-in-blakeney', 'Staying in Blakeney') ?>
                <a href="/#home-availability">Check availability</a>
            </nav>
        </div>
    </footer>
</body>
</html>
    <?php
    shell_send_html((string) ob_get_clean());
}
