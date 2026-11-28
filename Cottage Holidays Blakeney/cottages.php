<?php

require_once __DIR__ . '/public-pages-lib.php';

$catalogue = public_pages_catalogue();
$cottages = $catalogue['cottages'];
$page = [
    'path' => '/cottages',
    'title' => 'Holiday cottages in Blakeney, North Norfolk',
    'label' => 'Cottages',
    'description' => 'Compare family-run self-catering cottages in Blakeney, North Norfolk. Find the right place for your stay and check dates directly with us.',
    'image' => ($cottages[0]['photo'] ?? '') ?: $catalogue['hero'],
    'type' => 'CollectionPage',
];

$list = [];
foreach ($cottages as $index => $cottage) {
    $list[] = [
        '@type' => 'ListItem',
        'position' => $index + 1,
        'url' => SEO_ORIGIN . $cottage['path'],
        'name' => $cottage['name'],
    ];
}

ob_start();
?>
<section class="ps-intro">
    <p class="ps-kicker">Self-catering · North Norfolk</p>
    <h1>Holiday cottages in Blakeney</h1>
    <p>Compare our family-run cottages and find the right base for your stay near Blakeney Quay and the Norfolk Coast Path.</p>
    <div class="ps-actions ps-intro-actions">
        <a class="ps-action" href="/#home-availability">Check availability</a>
        <a class="ps-link ps-map-link" href="/#cottages">View cottages on a map <span aria-hidden="true">→</span></a>
    </div>
</section>
<?php if ($cottages): ?>
<section aria-labelledby="compare-cottages">
    <h2 id="compare-cottages">Compare our cottages</h2>
    <ul class="ps-cottages">
        <?php foreach ($cottages as $index => $cottage): ?>
        <li>
            <article class="ps-cottage">
                <?php if ($cottage['photo'] !== ''): ?>
                <img
                    src="<?= ssr_esc(ssr_resized($cottage['photo'], 640, '/')) ?>"
                    srcset="<?= ssr_esc(ssr_resized($cottage['photo'], 320, '/')) ?> 320w,
                            <?= ssr_esc(ssr_resized($cottage['photo'], 480, '/')) ?> 480w,
                            <?= ssr_esc(ssr_resized($cottage['photo'], 640, '/')) ?> 640w"
                    sizes="(max-width: 640px) 92vw, (max-width: 960px) 46vw, 360px"
                    alt="<?= ssr_esc('Photo of ' . $cottage['name']) ?>" width="640" height="440" decoding="async"
                    <?= $index === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
                <?php endif; ?>
                <div class="ps-cottage-copy">
                    <h3><a href="<?= ssr_esc($cottage['path']) ?>"><?= ssr_esc($cottage['name']) ?></a></h3>
                    <?php if ($cottage['facts'] !== ''): ?><p class="ps-facts"><?= ssr_esc($cottage['facts']) ?></p><?php endif; ?>
                    <?php if ($cottage['description'] !== ''): ?><p><?= ssr_esc($cottage['description']) ?></p><?php endif; ?>
                    <?php if ($cottage['comparisonFacts']): ?>
                    <dl class="ps-details">
                        <?php foreach ($cottage['comparisonFacts'] as $label => $value): ?>
                        <div><dt><?= ssr_esc($label) ?></dt><dd><?= ssr_esc($value) ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                    <?php endif; ?>
                    <?php if ($cottage['rate'] !== ''): ?><p class="ps-rate"><strong>From <?= ssr_esc($cottage['rate']) ?></strong> per night for two</p><?php endif; ?>
                    <a class="ps-link" href="<?= ssr_esc($cottage['path']) ?>" aria-label="<?= ssr_esc('View cottage: ' . $cottage['name']) ?>">View cottage <span aria-hidden="true">→</span></a>
                </div>
            </article>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php else: ?>
<p>There are no cottages listed right now. You can still <a href="/#home-availability">check availability</a>.</p>
<?php endif; ?>
<aside class="ps-banner">
    <h2>Planning your time here?</h2>
    <p>Find out where the seal boats leave from, what to check before a coastal walk, and how tides can affect your plans.</p>
    <a class="ps-link" href="/staying-in-blakeney">Read our guide to staying in Blakeney <span aria-hidden="true">→</span></a>
</aside>
<?php
$main = (string) ob_get_clean();
$entities = $list ? [[
    '@type' => 'ItemList',
    '@id' => SEO_ORIGIN . '/cottages#list',
    'name' => 'Holiday cottages in Blakeney',
    'mainEntityOfPage' => ['@id' => SEO_ORIGIN . '/cottages#page'],
    'itemListElement' => $list,
]] : [];
if ($entities) {
    $page['entity'] = $entities[0]['@id'];
}
public_pages_send($page, $main, $entities);
