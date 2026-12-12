<?php
// ============================================================
//  api/rates.php — property rates & fees (and the cottage list itself).
//  GET                          -> list all properties (public; pricing needs it)
//  POST {action:'save', ...}    -> update one property (admin only)
//  POST {action:'create', ...}  -> add a new cottage (admin only)
//  POST {action:'archive'|'unarchive'} -> hide/restore a cottage (admin only)
//
//  Cottages are dynamic: the owner can add/remove them from the back office.
//  Removal is a SOFT ARCHIVE (archived_at) so past bookings, payments and
//  confirmation emails that reference the cottage stay intact — all the
//  payment/booking logic keys off the prop_key row, which is never deleted.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/pricing.php'; // square_deposit_pct() / payment_balance_days()
require_once __DIR__ . '/sms.php'; // sms_enabled() — see the `sms` flag below

// The public GET payload, as a function so bootstrap.php can serve the SAME data
// in its combined first-paint response without duplicating this logic.
function rates_public_payload()
{
    $rows = db()->query('SELECT * FROM properties ORDER BY sort_order, name')->fetchAll();
    // Cast numerics for clean JSON
    foreach ($rows as &$r) {
        $r['couple_rate'] = (float) $r['couple_rate'];
        $r['extra_adult_rate'] = (float) $r['extra_adult_rate'];
        $r['child_rate'] = (float) $r['child_rate'];
        $r['booking_fee'] = (float) $r['booking_fee'];
        $r['transaction_pct'] = (float) $r['transaction_pct'];
        if (array_key_exists('weekend_pct', $r)) {
            $r['weekend_pct'] = (float) $r['weekend_pct'];
        }
        if (array_key_exists('short_fee', $r)) {
            $r['short_fee'] = (float) $r['short_fee'];
            $r['short_max'] = (int) ($r['short_max'] ?? 2);
        }
        if (array_key_exists('sort_order', $r)) {
            $r['sort_order'] = (int) $r['sort_order'];
        }
        // Surface the archived flag plainly so the front end can hide archived
        // cottages from the public site but still let the admin restore them.
        $r['archived'] = !empty($r['archived_at']);
        // A stored colour that is not #RRGGBB is never served (prop_accent_ok).
        if (array_key_exists('accent', $r) && !prop_accent_ok($r['accent'])) {
            $r['accent'] = '';
        }
        // "Unlisted" (private) cottages are managed in the back office but hidden
        // from the public site. Surface the flag for the admin front end.
        $r['unlisted'] = !empty($r['unlisted']);
    }
    unset($r);
    // Never send unlisted (private) cottages to a NON-admin visitor — they must
    // not exist on the public site at all. The admin client still receives them
    // (flagged) so the calendar / money / booking picker can manage them.
    if (empty($_SESSION['admin_id'])) {
        $rows = array_values(array_filter($rows, fn($r) => empty($r['unlisted'])));
    }
    // Seasonal rates (table may not exist yet — then no seasons key is sent).
    // KEYED TO THE ROWS WE ARE ACTUALLY SENDING. The filter above removes an
    // unlisted cottage from `properties`, but this query reads every season for
    // every cottage — so an anonymous visitor was handed seasons keyed by the
    // private cottage's prop_key, publishing its existence, its season labels
    // ("Christmas week") and its nightly rates on a screen that never shows the
    // cottage. Restricting to the visible keys makes the two halves of the
    // payload state the same thing.
    $visible = [];
    foreach ($rows as $r2) {
        $visible[(string) ($r2['prop_key'] ?? '')] = true;
    }
    $seasons = [];
    try {
        foreach (
            db()
                ->query(
                    'SELECT prop_key, label, start_date, end_date, couple_rate FROM rate_seasons ORDER BY start_date, id',
                )
                ->fetchAll()
            as $s
        ) {
            if (!isset($visible[(string) $s['prop_key']])) {
                continue; // an unlisted cottage's rates are not public
            }
            $s['couple_rate'] = (float) $s['couple_rate'];
            $seasons[$s['prop_key']][] = $s;
        }
    } catch (\Throwable $e) {
    }
    // The PAYMENT SCHEDULE, so the terms the guest signs can state the numbers the
    // server actually enforces rather than repeating them as prose. Both are
    // published payment terms, not secrets, and they ride the payload the client
    // already fetches at boot — a second request for two integers would be a poor
    // trade (the `feeds` precedent in admin-bootstrap.php).
    return [
        'properties' => $rows,
        'seasons' => $seasons,
        'occupancy' => occupancy_limits($rows), // the rows fetched at the top of this function
        'quoteRules' => QUOTE_RULES,
        'payment' => [
            'deposit_pct' => square_deposit_pct(),
            'balance_days' => payment_balance_days(),
            // The OPTIONAL saved-card collection, so the terms can DISCLOSE the
            // facility with the numbers the collector actually uses — a
            // continuous payment authority belongs in the contract document,
            // not only in the checkout consent that grants it. Facts only
            // (a flag and two integers), nothing about the Square account.
            'autopay' => (function () {
                require_once __DIR__ . '/autopay-lib.php';
                return [
                    'enabled' => function_exists('square_enabled') && square_enabled(),
                    'notice_days' => AUTOPAY_NOTICE_DAYS,
                    'max_instalments' => AUTOPAY_INSTALMENTS_MAX,
                ];
            })(),
        ],
        // Can this site actually text a guest? The enquiry form offers "Text me
        // booking updates", and offered it unconditionally — so with Twilio
        // unconfigured (the shipped default) a guest ticked a box that could
        // never do anything, and might then watch their phone instead of the
        // email that carries the payment link. A DERIVED boolean, never the
        // settings themselves: nothing about the owner's Twilio account belongs
        // on a public payload.
        'sms' => sms_enabled(),
    ];
}

// When bootstrap.php includes this file for the payload helper, stop before the
// HTTP routing — the routes below run only when this file IS the request.
if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'rates.php') {
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_out(rates_public_payload());
}

$in = body();
if (($in['action'] ?? '') === 'seasons_save') {
    require_admin();
    $propKey = clean($in['prop_key'] ?? '');
    if (!get_rate_exists($propKey)) {
        json_out(['error' => 'Unknown property'], 400);
    }
    $list = is_array($in['seasons'] ?? null) ? $in['seasons'] : [];
    $cleaned = [];
    foreach ($list as $s) {
        $label = clean($s['label'] ?? '');
        $start = clean($s['start'] ?? '');
        $end = clean($s['end'] ?? '');
        $rate = (float) ($s['rate'] ?? 0);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            json_out(['error' => 'Each season needs valid start and end dates'], 400);
        }
        if ($end < $start) {
            json_out(['error' => 'A season\'s end date is before its start date'], 400);
        }
        if ($rate <= 0) {
            json_out(['error' => 'Each season needs a couple rate above £0'], 400);
        }
        $cleaned[] = [$propKey, mb_substr($label, 0, 100), $start, $end, $rate];
    }
    // Replace-all for this property (simple + predictable) — in ONE transaction,
    // because this table decides PRICE: a failure between the bare DELETE and
    // the last INSERT left the cottage with no or partial seasons, durably, and
    // every quote until the next save priced peak dates at the base rate. The
    // iCal sync's DELETE+INSERT got a transaction for the availability twin of
    // this; the price twin was still bare.
    try {
        db()->beginTransaction();
        db()
            ->prepare('DELETE FROM rate_seasons WHERE prop_key = ?')
            ->execute([$propKey]);
        if ($cleaned) {
            $ins = db()->prepare(
                'INSERT INTO rate_seasons (prop_key, label, start_date, end_date, couple_rate) VALUES (?,?,?,?,?)',
            );
            foreach ($cleaned as $row) {
                $ins->execute($row);
            }
        }
        db()->commit();
    } catch (\Throwable $e) {
        try {
            db()->rollBack();
        } catch (\Throwable $e2) {
        }
        json_out(['error' => 'Seasonal rates table missing — run migration-seasons.sql in phpMyAdmin first'], 500);
    }
    log_activity('rates', 'rates.seasons_save', 'Seasonal rates updated (' . count($cleaned) . ')', ['prop_key' => $propKey]);
    json_out(['ok' => true, 'count' => count($cleaned)]);
}

if (($in['action'] ?? '') === 'create') {
    require_admin();
    // "Create then fill in": just a name + nightly couple rate are required; the
    // key, slug and accent colour are generated, and the rest is completed later
    // in the cottage's Preferences folders. The row is all the payment/booking
    // logic needs to start working for the new cottage.
    $name = trim(clean($in['name'] ?? ''));
    $rate = max(0, (float) ($in['couple_rate'] ?? 0));
    // Optional at create time (the Add-Booking "new property" setup sends these;
    // Settings → Add accommodation sends only name + couple rate → defaults).
    $extraAdult = max(0, (float) ($in['extra_adult_rate'] ?? 0));
    $childRate = max(0, (float) ($in['child_rate'] ?? 0));
    $deposit = array_key_exists('booking_fee', $in) ? max(0, (float) $in['booking_fee']) : 75;
    $txnPct = array_key_exists('transaction_pct', $in) ? max(0, (float) $in['transaction_pct']) : 3;
    // Occupancy caps: default sleeps-2, but the Add-Booking flow passes the
    // booking's own party so a one-off cottage fits its booking with no extra
    // "over limit" prompt and no trip into the cottage's Preferences.
    $maxAdults = array_key_exists('max_adults', $in) ? max(1, (int) $in['max_adults']) : 2;
    $maxChildren = array_key_exists('max_children', $in) ? max(0, (int) $in['max_children']) : 0;
    $maxTotal = array_key_exists('max_total', $in)
        ? max(1, (int) $in['max_total'])
        : $maxAdults + $maxChildren;
    if ($name === '') {
        json_out(['error' => 'Please give the accommodation a name'], 400);
    }
    require_fits($in, ['name' => [120, 'The name']]);
    if ($rate <= 0) {
        json_out(['error' => 'Please set a nightly couple rate above £0'], 400);
    }

    $key = unique_prop_key($name);
    $slug = unique_prop_slug($name, $key);
    $accent = next_prop_accent();
    // Private/unlisted: bookable in the back office, never shown on the site.
    $unlisted = !empty($in['unlisted']) ? 1 : 0;
    // Place it after the existing cottages.
    $ord = 100;
    try {
        $ord = (int) db()->query('SELECT COALESCE(MAX(sort_order),0)+10 FROM properties')->fetchColumn();
    } catch (\Throwable $e) {
    }

    try {
        db()
            ->prepare(
                'INSERT INTO properties (prop_key, name, couple_rate, extra_adult_rate, child_rate, booking_fee, transaction_pct, address, slug, accent, sort_order, max_adults, max_children, max_total, unlisted)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            )
            ->execute([$key, $name, $rate, $extraAdult, $childRate, $deposit, $txnPct, '', $slug, $accent, $ord, $maxAdults, $maxChildren, $maxTotal, $unlisted]);
    } catch (\Throwable $e) {
        json_out(
            [
                'error' =>
                    'Could not create the cottage — install the updates first (Manage → Status → More tools → Install updates).',
            ],
            500,
        );
    }
    log_activity('rates', 'rates.create', ($unlisted ? 'Private accommodation added' : 'Accommodation added') . ' — ' . $name, ['prop_key' => $key, 'entity' => 'property']);
    json_out(['ok' => true, 'prop_key' => $key, 'slug' => $slug, 'accent' => $accent, 'unlisted' => (bool) $unlisted]);
}

// Toggle a cottage's PRIVATE (unlisted) state — hides it from the public site
// while keeping it fully bookable in the back office. Its own action (like
// archive) so it never rides the field-by-field 'save'.
if (($in['action'] ?? '') === 'set_unlisted') {
    require_admin();
    $propKey = clean($in['prop_key'] ?? '');
    if (!get_rate_exists($propKey)) {
        json_out(['error' => 'Unknown property'], 400);
    }
    $unlisted = !empty($in['unlisted']) ? 1 : 0;
    // Don't let the owner hide their last PUBLIC cottage — the website needs one.
    if ($unlisted) {
        try {
            $pub = (int) db()
                ->query('SELECT COUNT(*) FROM properties WHERE archived_at IS NULL AND unlisted = 0')
                ->fetchColumn();
            if ($pub <= 1) {
                json_out(['error' => 'You can’t make your only public cottage private — the website needs at least one.'], 400);
            }
        } catch (\Throwable $e) {
        }
    }
    try {
        db()
            ->prepare('UPDATE properties SET unlisted = ? WHERE prop_key = ?')
            ->execute([$unlisted, $propKey]);
    } catch (\Throwable $e) {
        json_out(
            ['error' => 'Could not update — please run updates first (Manage → Health check → Install updates).'],
            500,
        );
    }
    log_activity('rates', 'rates.unlisted', ($unlisted ? 'Cottage made private' : 'Cottage made public') . ' — ' . $propKey, ['prop_key' => $propKey, 'entity' => 'property']);
    json_out(['ok' => true, 'unlisted' => (bool) $unlisted]);
}

if (($in['action'] ?? '') === 'archive' || ($in['action'] ?? '') === 'unarchive') {
    require_admin();
    $propKey = clean($in['prop_key'] ?? '');
    if (!get_rate_exists($propKey)) {
        json_out(['error' => 'Unknown property'], 400);
    }
    $archiving = $in['action'] === 'archive';
    // A COTTAGE WITH STAYS STILL TO COME IS NOT REMOVED IN ONE TAP. Archived, it drops
    // out of the key safes and their rotation duty (its arriving guest is promised a
    // door code nobody can set), the timeline, the platform calendar import and the
    // nightly double-booking audit — each reads only live cottages. Refused until the
    // owner has read that and confirmed (confirm_stays), the clash override's rule.
    if ($archiving && empty($in['confirm_stays'])) {
        try {
            $today = date('Y-m-d');
            $ahead = db()->prepare("SELECT check_in FROM bookings WHERE prop_key = ? AND check_out >= ?
                                    UNION ALL SELECT check_in FROM ical_blocks WHERE prop_key = ? AND check_out >= ? AND source <> 'owner' AND kind <> 'blocked'
                                    ORDER BY check_in");
            $ahead->execute([$propKey, $today, $propKey, $today]);
            $stays = $ahead->fetchAll(PDO::FETCH_COLUMN);
            if ($stays) {
                $n = count($stays);
                json_out(['error' => prop_display($propKey)['name'] . ' has ' . $n . ' stay' . ($n === 1 ? '' : 's') . ' still to come, the first on ' . uk_date($stays[0]) . '. Removing it takes ' . ($n === 1 ? 'that stay' : 'them') . ' off the key safes, the calendar and the nightly double-booking check.', 'code' => 'stays_ahead'], 409);
            }
        } catch (\Throwable $e) {
            // Unreadable stays never block a removal the owner asked for.
        }
    }
    // Don't let the owner archive their last live cottage — the public site needs one.
    if ($archiving) {
        try {
            $live = (int) db()->query('SELECT COUNT(*) FROM properties WHERE archived_at IS NULL')->fetchColumn();
            if ($live <= 1) {
                json_out(['error' => 'You can’t remove your only live accommodation.'], 400);
            }
            // …AND THE SITE STILL NEEDS A PUBLIC ONE. This count includes unlisted
            // cottages, so with one private + one public, removing the public one
            // passed ($live = 2) and left the website with nothing on it — exactly
            // the state set_unlisted's own guard refuses ("the website needs at
            // least one"). Only fires when the cottage being removed IS public, so
            // archiving a private one is unaffected. NB archiveAccommodation has no
            // confirm dialog at all, so this is one tap.
            $tgt = db()->prepare('SELECT unlisted FROM properties WHERE prop_key = ?');
            $tgt->execute([$propKey]);
            if (!(int) $tgt->fetchColumn()) {
                $pub = (int) db()
                    ->query('SELECT COUNT(*) FROM properties WHERE archived_at IS NULL AND unlisted = 0')
                    ->fetchColumn();
                if ($pub <= 1) {
                    json_out(['error' => 'You can’t remove your only public accommodation — the website needs at least one.'], 400);
                }
            }
        } catch (\Throwable $e) {
        }
    }
    try {
        // archived_at is a bound value (UTC timestamp or NULL) rather than concatenated SQL.
        $archivedAt = $archiving ? gmdate('Y-m-d H:i:s') : null;
        db()
            ->prepare('UPDATE properties SET archived_at = ? WHERE prop_key = ?')
            ->execute([$archivedAt, $propKey]);
    } catch (\Throwable $e) {
        json_out(
            ['error' => 'Could not update — please run updates first (Manage → Health check → Install updates).'],
            500,
        );
    }
    log_activity(
        'rates',
        $archiving ? 'rates.archive' : 'rates.unarchive',
        ($archiving ? 'Accommodation removed' : 'Accommodation restored') . ' — ' . $propKey,
        ['prop_key' => $propKey, 'entity' => 'property'],
    );
    json_out(['ok' => true, 'archived' => $archiving]);
}

if (($in['action'] ?? '') === 'save') {
    require_admin();
    $propKey = clean($in['prop_key'] ?? '');
    if (!get_rate_exists($propKey)) {
        json_out(['error' => 'Unknown property'], 400);
    }

    $numeric = ['couple_rate', 'extra_adult_rate', 'child_rate', 'booking_fee', 'transaction_pct', 'weekend_pct', 'lastmin_pct', 'short_fee'];
    $ints = ['sort_order', 'max_adults', 'max_children', 'max_total', 'lastmin_days', 'short_max'];
    $text = ['address', 'name', 'slug', 'accent', 'weekend_days'];
    $set = [];
    $vals = [];
    foreach (array_merge($numeric, $ints, $text) as $f) {
        if (!array_key_exists($f, $in)) {
            continue;
        }
        if (in_array($f, $numeric, true)) {
            $v = max(0, (float) $in[$f]);
            // THE NIGHTLY RATE MAY NOT BE ZERO — `create` already refuses it, and
            // `save` accepting it meant one blurred edit gave a cottage away: the
            // couple-rate field saves on BLUR, so selecting the figure to retype it,
            // deleting it and tapping away stored 0. Every quote for that cottage
            // then reads "from £0.00", the calendar prints no prices, and an enquiry
            // approved against it snapshots agreed_total = £0.00 — a free stay, with
            // the confirmation email stating £0.00. (The fold summary keeps showing
            // the OLD rate, because acrSync guards on couple > 0, so one surface
            // actively contradicts the stored value.) Same sentence as `create`.
            if ($f === 'couple_rate' && $v <= 0) {
                json_out(['error' => 'Please set a nightly couple rate above £0'], 400);
            }
            // Last-minute discount can't exceed the engine's 90% cap — clamp at save
            // so the stored value never silently diverges from what guests are charged.
            if ($f === 'lastmin_pct') {
                $v = min(90.0, $v);
            }
            // A per-night short-stay charge above £500 is a typo, not a policy.
            if ($f === 'short_fee') {
                $v = min(500.0, $v);
            }
            $set[] = "$f = ?";
            $vals[] = $v;
        } elseif (in_array($f, $ints, true)) {
            $v = max(0, (int) $in[$f]);
            // A sane ceiling on the last-minute window (a "discount" for a booking
            // 99999 days out would be permanent).
            if ($f === 'lastmin_days') {
                $v = min(60, $v);
            }
            if ($f === 'short_max') {
                $v = max(1, min(14, $v));
            }
            $set[] = "$f = ?";
            $vals[] = $v;
        } elseif ($f === 'accent') {
            if (!prop_accent_ok($in[$f])) {
                json_out(['error' => 'A cottage colour must be a #RRGGBB code'], 400);
            }
            $set[] = "$f = ?";
            $vals[] = strtoupper((string) $in[$f]);
        } elseif ($f === 'slug') {
            $set[] = "$f = ?";
            $vals[] = rtrim(substr(slugify(clean($in[$f])), 0, 80), '-') ?: $propKey;
        } else {
            if ($f === 'name') {
                require_fits($in, ['name' => [120, 'The name']]);
            }
            $set[] = "$f = ?";
            $vals[] = clean($in[$f]);
        }
    }
    if (!$set) {
        json_out(['error' => 'Nothing to update'], 400);
    }
    // Note the current nightly rate so we can flag a big (>20%) change — a fat-finger
    // guard, since the rate drives every quote.
    $oldRate = 0.0;
    try {
        $rs = db()->prepare('SELECT couple_rate FROM properties WHERE prop_key = ?');
        $rs->execute([$propKey]);
        $oldRate = (float) $rs->fetchColumn();
    } catch (\Throwable $e) {
    }
    $vals[] = $propKey;
    db()
        ->prepare('UPDATE properties SET ' . implode(', ', $set) . ' WHERE prop_key = ?')
        ->execute($vals);
    $bigJump =
        array_key_exists('couple_rate', $in) &&
        $oldRate > 0 &&
        abs(max(0, (float) $in['couple_rate']) - $oldRate) / $oldRate > 0.2;
    $opts = ['prop_key' => $propKey, 'entity' => 'property'];
    if ($bigJump) {
        $opts['severity'] = 'warn';
        $opts['meta'] = ['detail' => '£' . number_format($oldRate, 2) . ' → £' . number_format(max(0, (float) $in['couple_rate']), 2)];
    }
    log_activity(
        'rates',
        'rates.save',
        ($bigJump ? 'Nightly rate changed by more than 20% — ' : 'Cottage settings/rates updated — ') . $propKey,
        $opts,
    );
    json_out(['ok' => true]);
}

function get_rate_exists($k)
{
    $s = db()->prepare('SELECT 1 FROM properties WHERE prop_key = ?');
    $s->execute([$k]);
    return (bool) $s->fetch();
}

// Lowercase, hyphen-separated, alnum-only slug (e.g. "The Boat House" -> "the-boat-house").
function slugify($s)
{
    $s = strtolower(trim((string) $s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

// A short, unique prop_key derived from the name (the DB primary key, ≤32 chars).
function unique_prop_key($name)
{
    $base = preg_replace('/[^a-z0-9]/', '', strtolower($name));
    if ($base === '') {
        $base = 'cottage';
    }
    $base = substr($base, 0, 24);
    $key = $base;
    $n = 2;
    while (get_rate_exists($key)) {
        $key = substr($base, 0, 22) . $n;
        $n++;
    }
    return $key;
}

// A unique URL slug (falls back to the key when the name has no usable letters).
function unique_prop_slug($name, $key)
{
    // Room for a "-N" suffix inside the 80-character column.
    $base = rtrim(substr(slugify($name), 0, 72), '-') ?: $key;
    $slug = $base;
    $n = 2;
    $exists = function ($s) {
        try {
            $q = db()->prepare('SELECT 1 FROM properties WHERE slug = ?');
            $q->execute([$s]);
            return (bool) $q->fetch();
        } catch (\Throwable $e) {
            return false;
        }
    };
    while ($exists($slug)) {
        $slug = $base . '-' . $n;
        $n++;
    }
    return $slug;
}

// Pick the next accent colour from a palette, preferring one not already in use.
function next_prop_accent()
{
    $palette = [
        '#8FB3C7',
        '#7CA982',
        '#9B8FC7',
        '#C7A27C',
        '#C77C9B',
        '#7C9BC7',
        '#A9C77C',
        '#C7B97C',
        '#7CC7B9',
        '#B97CC7',
    ];
    $used = [];
    try {
        foreach (db()->query('SELECT accent FROM properties')->fetchAll(\PDO::FETCH_COLUMN) as $a) {
            if ($a) {
                $used[strtoupper($a)] = true;
            }
        }
    } catch (\Throwable $e) {
    }
    foreach ($palette as $c) {
        if (!isset($used[strtoupper($c)])) {
            return $c;
        }
    }
    return $palette[count($used) % count($palette)];
}

json_out(['error' => 'Unknown action'], 400);
