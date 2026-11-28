<?php
// Public data and first paint for a live cottage. No database or session access.
require_once __DIR__ . '/ssr-lib.php';

function cottage_route_slug(string $path): ?string
{
    return preg_match('#^/cottages/([a-z0-9-]+)/?$#iD', $path, $match)
        ? strtolower($match[1])
        : null;
}

function cottage_public_content_keys(string $key): array
{
    return [
        $key . '-title', $key . '-subtitle', $key . '-desc', $key . '-location',
        $key . '-seo-title', $key . '-seo-description',
        'images-' . $key, 'amenities-' . $key, 'access-' . $key,
        'geo-' . $key, 'occupancy-' . $key, 'hero-bg',
        ssr_card_keys($key)['img'],
    ];
}

function cottage_public_images($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $images = [];
    foreach ($raw as $value) {
        if (!is_string($value) || trim($value) === '') {
            continue;
        }
        $url = trim($value);
        if (preg_match('#^https://#i', $url)) {
            $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
            if (filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_USER) === null
                && !preg_match('#/(?:private|pending)/|/(?:chat|deposit-evidence)-#i', $path)) {
                $images[] = $url;
            }
            continue;
        }
        if (str_starts_with($url, '//')) {
            continue;
        }
        $url = ltrim($url, '/');
        if (
            preg_match('#^(?:[a-z0-9_-]+/)*[a-z0-9][a-z0-9_.-]*\.(?:avif|gif|jpe?g|png|webp)$#iD', $url)
            && !preg_match('#^uploads/(?:(?:private|pending|cache)/|(?:chat|deposit-evidence)-)#i', $url)
        ) {
            $images[] = $url;
        }
    }
    return array_values(array_unique($images));
}

function cottage_public_data(array $p, array $content, array $images, array $seo): array
{
    $key = (string) $p['prop_key'];
    $text = fn($k) => trim(ssr_text(ssr_str($content, $k)));
    $name = $text($key . '-title') ?: (string) ($p['name'] ?: $key);
    $description = $text($key . '-desc');
    if ($description === '') {
        $description = $name . ' — self-catering holiday cottage in Blakeney, North Norfolk. Book directly with the owner.';
    }
    $amenities = $content['amenities-' . $key] ?? [];
    if (!is_array($amenities)) {
        $amenities = [];
    }
    return [
        'key' => $key,
        'slug' => strtolower((string) ($p['slug'] ?: $key)),
        'name' => $name,
        'subtitle' => $text($key . '-subtitle') ?: ssr_sleeps($p, $content),
        'description' => $description,
        'images' => $images,
        'amenities' => array_values(array_filter(array_map(
            fn($amenity) => is_string($amenity) ? trim(ssr_text($amenity)) : '',
            $amenities,
        ), fn($amenity) => $amenity !== '')),
        'access' => $text('access-' . $key),
        'location' => $text($key . '-location') ?: 'Blakeney, North Norfolk',
        'seo' => $seo,
    ];
}

function cottage_ssr_photo(string $photo, string $name): string
{
    if ($photo === '') {
        return '';
    }
    $src = ssr_resized($photo, 900, '/');
    $responsive = '';
    if ($src !== $photo) {
        $variants = [];
        foreach ([320, 480, 640, 900, 1200, 1600] as $width) {
            $variants[] = ssr_resized($photo, $width, '/') . ' ' . $width . 'w';
        }
        $responsive = ' srcset="' . ssr_esc(implode(', ', $variants)) . '"'
            . ' sizes="(max-width: 899px) 100vw, (max-width: 1199px) 50vw, 600px"';
    }
    return '<figure id="cottage-ssr-photo"><img src="' . ssr_esc($src) . '"' . $responsive
        . ' alt="' . ssr_esc('Photo of ' . $name) . '" fetchpriority="high"></figure>';
}

function cottage_ssr_body(string $html, array $data): string
{
    $html = str_replace('<main id="view-main" class="page-view active">', '<main id="view-main" class="page-view">', $html, $homeCount);
    $html = str_replace('<main id="view-21a" class="page-view container">', '<main id="view-21a" class="page-view container active">', $html, $cottageCount);
    $html = str_replace('<html lang="en-GB">', '<html lang="en-GB" data-ssr="cottage">', $html, $markCount);
    if ($homeCount !== 1 || $cottageCount !== 1 || $markCount !== 1) {
        throw new LogicException('The cottage view is missing from the page shell.');
    }

    $fields = [
        'prop-title' => ['h1', $data['name']],
        'prop-subtitle' => ['p', preg_replace('/ ([·•]) /u', " $1\u{00a0}", $data['subtitle']) ?? $data['subtitle']],
        'prop-desc' => ['p', $data['description']],
        'prop-access' => ['p', $data['access']],
        'prop-location' => ['p', $data['location']],
    ];
    foreach ($fields as $id => [$tag, $content]) {
        $html = preg_replace_callback(
            '#(<' . $tag . '\b[^>]*\bid="' . $id . '"[^>]*>).*?(</' . $tag . '>)#s',
            fn($match) => $match[1] . ssr_esc($content) . $match[2],
            $html,
            1,
            $matched,
        ) ?? $html;
        if (!$matched) {
            throw new LogicException('The cottage view is missing ' . $id . '.');
        }
    }

    $photo = cottage_ssr_photo($data['images'][0] ?? '', $data['name']);
    $html = ssr_between($html, 'cottage-photo', $photo, $photoMatched);
    $amenities = implode('', array_map(
        fn($amenity) => '<div class="amenity-pill"><span class="amenity-text">' . ssr_esc($amenity) . '</span></div>',
        $data['amenities'],
    ));
    $html = ssr_between($html, 'cottage-amenities', $amenities, $amenitiesMatched);
    if (!$photoMatched || !$amenitiesMatched) {
        throw new LogicException('The cottage view is missing its photo or amenities anchor.');
    }

    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    return str_replace('</head>', '<script type="application/json" id="cottage-ssr-data">' . $json . '</script>' . "\n</head>", $html);
}
