<?php
// Public metadata built from the same published record as the visible listing.
require_once __DIR__ . '/cottage-ssr.php';

const SEO_ORIGIN = 'https://cottageholidaysblakeney.co.uk';
const SEO_BRAND = 'Cottage Holidays Blakeney';

function seo_text($value): string
{
    if (!is_string($value)) {
        return '';
    }
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function seo_image($value): string
{
    // The owner editor's public upload paths, or an explicitly published HTTPS photo.
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    if (preg_match('#^/?uploads/[A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:jpe?g|png|webp)$#iD', $value)
        && !preg_match('#^/?uploads/(?:chat|deposit-evidence)-#i', $value)) {
        return SEO_ORIGIN . '/' . ltrim($value, '/');
    }
    if (!filter_var($value, FILTER_VALIDATE_URL) || !str_starts_with($value, 'https://')) {
        return '';
    }
    $path = (string) parse_url($value, PHP_URL_PATH);
    if (parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_QUERY) !== null
        || !preg_match('#\.(?:jpe?g|png|webp)$#iD', $path)
        || preg_match('#/(?:private|pending)/|/(?:chat|deposit-evidence)-#i', rawurldecode($path))) {
        return '';
    }
    return $value;
}

function seo_excerpt(string $text, int $limit): string
{
    if (mb_strlen($text) <= $limit) {
        return $text;
    }
    $start = mb_substr($text, 0, $limit - 1);
    $end = mb_strrpos($start, ' ');
    return $end === false ? $start . '…' : rtrim(mb_substr($start, 0, $end), ' ,;:') . '…';
}

function seo_json(array $data): string
{
    return json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function seo_property(array $p, array $content, array $images): array
{
    $key = (string) $p['prop_key'];
    $slug = strtolower((string) (($p['slug'] ?? '') ?: $key));
    $url = SEO_ORIGIN . '/cottages/' . rawurlencode($slug);
    $name = seo_text($content[$key . '-title'] ?? '') ?: (seo_text($p['name'] ?? '') ?: 'Holiday cottage');
    $desc = seo_text($content[$key . '-desc'] ?? '');
    $subtitle = seo_text($content[$key . '-subtitle'] ?? '');
    $occupancy = $content['occupancy-' . $key] ?? null;
    $sleeps = is_array($occupancy) && isset($occupancy['maxAdults'], $occupancy['maxChildren'], $occupancy['maxTotal'])
        ? (int) $occupancy['maxTotal'] : (int) ($p['max_total'] ?? 0);
    $bedrooms = preg_match('/\b([1-9][0-9]*) bedrooms?\b/i', $subtitle, $m) ? (int) $m[1] : 0;
    $amenities = $content['amenities-' . $key] ?? [];
    $amenities = is_array($amenities) ? array_values(array_filter(array_map('seo_text', $amenities))) : [];

    $hasWestgateParking = $key === '21a' && preg_match('/boasts a parking space, private patio/i', $desc);
    $title = seo_text($content[$key . '-seo-title'] ?? '');
    if ($title === '') {
        $headline = 'Blakeney holiday cottage';
        if ($hasWestgateParking) {
            $headline .= ' with parking';
        } elseif ($sleeps === 2) {
            $headline .= ' for two';
        } elseif ($bedrooms > 1) {
            $headline = $bedrooms . '-bedroom cottage in Blakeney';
        }
        $title = $name . ' | ' . $headline;
    }
    $description = seo_text($content[$key . '-seo-description'] ?? '');
    if ($description === '') {
        // Write complete sentences from confirmed listing facts. More specific
        // highlights apply only while the owner's description still supports them.
        $description = $name . ' is a self-catering cottage in Blakeney, North Norfolk.';
        if ($hasWestgateParking) {
            $description .= ' Private patio and parking. Book direct.';
        } elseif ($key === 'jollyboat' && $sleeps === 2 && str_contains(strtolower($desc), 'village bakery is only a short stroll')) {
            $description .= ' A stay for two near the quay and village bakery.';
        } else {
            $facts = [];
            if ($sleeps > 0) {
                $facts[] = 'sleeps up to ' . $sleeps;
            }
            if ($bedrooms > 0) {
                $facts[] = $bedrooms . ' bedroom' . ($bedrooms === 1 ? '' : 's');
            }
            if ($facts) {
                $description .= ' ' . ucfirst(implode(', ', $facts)) . '.';
            }
            $description .= ' Book direct.';
        }
    }
    $description = seo_excerpt($description, 160);
    $gallery = array_values(array_unique(array_filter(array_map('seo_image', $images))));
    $id = SEO_ORIGIN . '/#cottage-' . rawurlencode($key);
    $place = ['@type' => 'Accommodation'];
    if ($sleeps > 0) {
        $place['occupancy'] = ['@type' => 'QuantitativeValue', 'value' => $sleeps];
    }
    if ($bedrooms > 0) {
        $place['numberOfBedrooms'] = $bedrooms;
    }
    if ($amenities) {
        $place['amenityFeature'] = array_map(
            fn($name) => ['@type' => 'LocationFeatureSpecification', 'name' => $name, 'value' => true],
            $amenities,
        );
    }
    $rental = [
        '@type' => 'VacationRental', '@id' => $id, 'identifier' => $key,
        'name' => $name, 'url' => $url, 'description' => $desc ?: $description, 'containsPlace' => $place,
    ];
    if ($gallery) {
        $rental['image'] = $gallery;
    }
    $geo = $content['geo-' . $key] ?? null;
    if (is_array($geo) && is_numeric($geo['lat'] ?? null) && is_numeric($geo['lng'] ?? null)
        && abs((float) $geo['lat']) <= 90 && abs((float) $geo['lng']) <= 180) {
        $rental['latitude'] = (float) $geo['lat'];
        $rental['longitude'] = (float) $geo['lng'];
    }
    return [
        'title' => $title, 'description' => $description, 'name' => $name, 'url' => $url, 'image' => $gallery[0] ?? '',
        'schema' => [
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'WebPage', '@id' => $url . '#page', 'url' => $url, 'name' => $title,
                    'description' => $description, 'inLanguage' => 'en-GB',
                    'mainEntity' => ['@id' => $id], 'breadcrumb' => ['@id' => $url . '#breadcrumb'],
                ],
                $rental,
                [
                    '@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb',
                    'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => SEO_ORIGIN . '/'],
                        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Cottages', 'item' => SEO_ORIGIN . '/cottages'],
                        ['@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => $url],
                    ],
                ],
            ],
        ],
    ];
}

// The client uses this same PHP output for in-app navigation. No extra queries,
// and no archived or private cottages in the search metadata.
function seo_catalog(array $properties, array $content): array
{
    $out = [];
    foreach ($properties as $p) {
        if (empty($p['prop_key']) || !empty($p['archived_at']) || !empty($p['archived']) || !empty($p['unlisted'])) {
            continue;
        }
        $key = $p['prop_key'];
        $images = cottage_public_images($content['images-' . $key] ?? []);
        if (!$images) {
            $images = cottage_public_images([$content[ssr_card_keys($key)['img']] ?? '']);
        }
        $out[$key] = seo_property($p, $content, $images);
    }
    return $out;
}

function seo_head(string $html, array $seo): string
{
    $replace = static function (string $pattern, string $value) use (&$html): void {
        $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = (string) preg_replace_callback($pattern, fn($m) => $m[1] . $value . $m[2], $html, 1);
    };
    $replace('#(<title>).*?(</title>)#s', $seo['title']);
    $replace('#(<link rel="canonical" href=")[^"]*(")#', $seo['url']);
    foreach ([
        'name="description"' => $seo['description'],
        'property="og:url"' => $seo['url'],
        'property="og:title"' => $seo['title'],
        'property="og:description"' => $seo['description'],
        'property="og:image:alt"' => $seo['name'],
        'name="twitter:title"' => $seo['title'],
        'name="twitter:description"' => $seo['description'],
        'name="twitter:image:alt"' => $seo['name'],
    ] as $attr => $value) {
        $replace('#(<meta ' . $attr . ' content=")[^"]*(")#', $value);
    }
    if ($seo['image'] !== '') {
        $replace('#(<meta property="og:image" content=")[^"]*(")#', $seo['image']);
        $replace('#(<meta name="twitter:image" content=")[^"]*(")#', $seo['image']);
    }
    return (string) preg_replace_callback(
        '#(<script type="application/ld\+json" id="seo-graph">).*?(</script>)#s',
        fn($m) => $m[1] . seo_json($seo['schema']) . $m[2],
        $html,
        1,
    );
}
