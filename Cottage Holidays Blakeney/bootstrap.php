<?php
// ============================================================
//  bootstrap.php — everything the public site needs for first paint, in ONE
//  round-trip: { ok, rates, content, reviews, square }. Replaces four separate
//  boot API calls (rates.php, content.php, reviews.php, square-config.php) —
//  on shared hosting each request is its own PHP process + DB connection, so
//  collapsing 4→1 cuts real latency, and the 30s live-update tick reuses it.
//
//  Each part is built by the SAME payload function its own endpoint serves
//  (rates_public_payload() etc. — the endpoints early-return before routing
//  when included), so this can never drift from the individual APIs. The
//  individual endpoints stay live as the front end's fallback.
//
//  ETag/304: the response carries a strong ETag with Cache-Control: no-cache
//  (store, but revalidate). The browser then sends If-None-Match on every
//  poll and an unchanged site costs a ~0-byte 304 instead of the full payload
//  — fetch() serves the cached body to the app transparently. The comparison
//  is shell-etag.php's TOLERANT one: htaccess deflates application/json, and
//  Apache then sends the tag as "abc-gzip" and gets it back that way, so the
//  byte-exact comparison this file used never matched in production and every
//  30-second poll downloaded the whole payload.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rates.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/reviews.php';
require_once __DIR__ . '/square-config.php';

// ONE BAD PART MUST NOT TAKE THE WHOLE FIRST PAINT WITH IT. Reported live: a
// host running a STALE rates.php (a mirror that finished with a file
// un-uploaded — the class deploy.yml's second pass exists for) made
// rates_public_payload() undefined, and the fatal 500'd the combined boot for
// every visitor: the site still worked, because each loader falls back to its
// own endpoint, but every anonymous first paint paid four requests instead of
// one and the owner's log filled with the same error every hour.
//
// A part that cannot be built is now OMITTED — the client's loaders already
// treat a missing part exactly as they treat no bootstrap at all, so the cost
// is one extra request for that part instead of four for everyone. It is still
// REPORTED through the same deduped channel the fatal used, because degrading
// silently for ever is how a broken deploy goes unnoticed.
$part = bootstrap_reader(__FILE__);

// Each part is byte-shape-identical to its own endpoint's GET response, so the
// front-end loaders can consume either interchangeably. An empty content map
// must encode as {} (not []) — same as json_out would produce via the assoc map.
$content = $part('content_public_payload');
if (is_array($content) && ($content['content'] ?? null) === []) {
    $content['content'] = new stdClass();
}
$payload = ['ok' => true];
foreach ([
    'rates' => $part('rates_public_payload'),
    'content' => $content,
    'reviews' => $part('reviews_public_payload'),
    'square' => $part('square_config_payload'),
] as $key => $val) {
    if ($val !== null) {
        $payload[$key] = $val;
    }
}

json_revalidate($payload);
