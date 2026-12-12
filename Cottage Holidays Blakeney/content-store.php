<?php
// Request-local reads, serialization and locked writes for site settings.
// Read a single content value as a plain string (decrypting private keys), '' if unset.
// Used server-side (e.g. tides.php reads the owner-pasted tide API key).
// A REQUEST-SCOPED MEMO OF THE WHOLE content TABLE, warmed by exactly ONE caller.
// bootstrap.php's public payload already SELECTs every row, and content_value()/
// content_json() then went back to the database for keys sitting in that result
// set — 4 of the request's 11 round trips were re-reads of data already in memory.
//
// Scoping it to that one READ-ONLY builder is what makes it safe: content.php's
// write paths and every other request never warm it, so there is no
// write-then-read staleness to invalidate. It holds RAW values (pre-decrypt,
// pre-filter), so private keys are still decrypted per read exactly as before.
// A key ABSENT from the table memoises as false — the same thing fetchColumn()
// returns — so a miss is answered from memory too rather than re-querying.
function content_memo_warm(array $raw, array $skipKeys = [], array $skipPrefixes = []): void
{
    $GLOBALS['__content_all'] = $raw;
    $GLOBALS['__content_skip'] = [array_flip($skipKeys), $skipPrefixes];
}
// A FEW NAMED SETTINGS READ IN ONE QUERY (CLAUDE.md '"Nothing new" costs almost nothing').
// The owner's boot read a dozen, each with a query of its own (each cottage's calendar
// state, the payout cache, the mailbox's new list, the duties dismissed, the Inbox's
// record, ...); admin-bootstrap names them first and they are read together. A key not in
// the table is held as not set, as fetchColumn() answers. Warmed by that one read-only
// caller; a write to a key in the same request drops it, so a later read asks again.
function content_prefetch(array $keys): void
{
    $keys = array_values(array_unique(array_filter(array_map('strval', $keys), fn($k) => $k !== '')));
    if (!$keys) {
        return;
    }
    try {
        $s = db()->prepare('SELECT item_key, item_value FROM content WHERE item_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $s->execute($keys);
        $got = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (\Throwable $e) {
        return; // each read asks for itself, as before
    }
    $pre = $GLOBALS['__content_pre'] ?? [];
    foreach ($keys as $k) {
        $pre[$k] = array_key_exists($k, $got) ? $got[$k] : false;
    }
    $GLOBALS['__content_pre'] = $pre;
}
function content_memo_get(string $key)
{
    if (isset($GLOBALS['__content_pre']) && array_key_exists($key, $GLOBALS['__content_pre'])) {
        return $GLOBALS['__content_pre'][$key];
    }
    if (!isset($GLOBALS['__content_all']) || !is_array($GLOBALS['__content_all'])) {
        return null; // not warmed — the caller falls back to its own SELECT
    }
    // A key the warming read left in the database (a visitor's leaves the operational
    // caches there) is asked for by itself: the memo cannot say it is "not set".
    [$skipKeys, $skipPrefixes] = $GLOBALS['__content_skip'] ?? [[], []];
    if (isset($skipKeys[$key])) {
        return null;
    }
    foreach ($skipPrefixes as $p) {
        if (strpos($key, $p) === 0) {
            return null;
        }
    }
    return array_key_exists($key, $GLOBALS['__content_all']) ? $GLOBALS['__content_all'][$key] : false;
}

function content_value($key)
{
    try {
        // Answer from the request-scoped memo when bootstrap's payload has
        // already read the whole table (see content_memo_warm).
        $v = content_memo_get((string) $key);
        if ($v === null) {
            $s = db()->prepare('SELECT item_value FROM content WHERE item_key = ?');
            $s->execute([$key]);
            $v = $s->fetchColumn();
        }
        if ($v === false) {
            return '';
        }
        if (is_private_content_key($key)) {
            $v = decrypt_value($v);
        }
        $d = json_decode($v, true);
        if (is_string($d)) {
            return $d;
        }
        return is_scalar($d) ? (string) $d : '';
    } catch (\Throwable $e) {
        return '';
    }
}

// Read a content value that stores an ARRAY/object (watermarks, sent-maps).
// content_value() only ever returns strings/scalars — decoding an array-valued
// key there yields '' — so those keys MUST be read with this instead. Tolerates
// a legacy double-encoded value (a JSON string of JSON) by decoding twice.
function content_json($key, $default = [])
{
    try {
        // Answer from the request-scoped memo when bootstrap's payload has
        // already read the whole table (see content_memo_warm).
        $v = content_memo_get((string) $key);
        if ($v === null) {
            $s = db()->prepare('SELECT item_value FROM content WHERE item_key = ?');
            $s->execute([$key]);
            $v = $s->fetchColumn();
        }
        if ($v === false || $v === null || $v === '') {
            return $default;
        }
        $d = json_decode($v, true);
        if (is_string($d)) {
            $d = json_decode($d, true);
        } // unwrap legacy double-encoding
        return is_array($d) ? $d : $default;
    } catch (\Throwable $e) {
        return $default;
    }
}

// Read an ARRAY/object stored under a PRIVATE (encrypted-at-rest) key —
// content_json's sibling for the keys content_set_secret writes. content_json
// reads the ciphertext raw and decodes garbage to $default, which happens to be
// safe but is an accident; this decrypts first, the way content_value does for
// scalars. A failed decrypt returns $default: absent, never garbage.
function content_secret_json($key, $default = [])
{
    try {
        // Answer from the request-scoped memo when bootstrap's payload has
        // already read the whole table (see content_memo_warm).
        $v = content_memo_get((string) $key);
        if ($v === null) {
            $s = db()->prepare('SELECT item_value FROM content WHERE item_key = ?');
            $s->execute([$key]);
            $v = $s->fetchColumn();
        }
        if ($v === false || $v === null || $v === '') {
            return $default;
        }
        $d = json_decode(decrypt_value($v), true);
        return is_array($d) ? $d : $default;
    } catch (\Throwable $e) {
        return $default;
    }
}

// Store a scalar content value (json-encoded, matching content_value()'s read).
// A value json_encode refuses must never be stored: PDO would write '' and the
// next read would see an empty list, so one guest question with a byte cut
// mid-character erased every question stored before it. Bad bytes become U+FFFD;
// anything still unencodable throws for the caller's own error handling.
function content_set_scalar($key, $val)
{
    $json = json_encode($val, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        throw new RuntimeException('content_set_scalar: ' . (string) $key . ' could not be encoded');
    }
    unset($GLOBALS['__content_pre'][(string) $key]);
    db()
        ->prepare(
            'INSERT INTO content (item_key, item_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE item_value = VALUES(item_value), updated_at = CURRENT_TIMESTAMP',
        )
        ->execute([$key, $json]);
}
// READ, CHANGE AND SAVE ONE CONTENT KEY AS ONE STEP. Requests from one browser no
// longer wait for each other (db.php releases the session early), so two that
// each read a list, add to it and save it back can each lose the other's change
// (the Inbox opens several emails at once, and each adds to the seen list). A
// named lock per key closes that gap. A request that dies frees its lock, and a
// host without GET_LOCK runs the change unlocked, as before.
function content_locked($key, callable $fn, $wait = 5)
{
    $name = 'chb_ck_' . substr(sha1((string) $key), 0, 40);
    $got = false;
    try {
        $s = db()->prepare('SELECT GET_LOCK(?, ?)');
        $s->execute([$name, (int) $wait]);
        $got = (int) $s->fetchColumn() === 1;
    } catch (\Throwable $e) {
    }
    // The request memo (bootstrap's whole-table read) would answer the read
    // from before the lock was taken.
    unset($GLOBALS['__content_all'], $GLOBALS['__content_pre']);
    try {
        return $fn();
    } finally {
        if ($got) {
            try {
                db()->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
            } catch (\Throwable $e) {
            }
        }
    }
}
// Store a SECRET content value ENCRYPTED at rest (for a private 'apikey-'/'arrival-'
// key), matching content_value()'s decrypt-then-decode read. Mirrors content.php's
// 'set' path so a self-captured key (e.g. the Square webhook signing key) round-trips.
function content_set_secret($key, $val)
{
    $json = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        throw new RuntimeException('content_set_secret: ' . (string) $key . ' could not be encoded');
    }
    $enc = encrypt_value($json);
    unset($GLOBALS['__content_pre'][(string) $key]);
    db()
        ->prepare(
            'INSERT INTO content (item_key, item_value) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE item_value = VALUES(item_value), updated_at = CURRENT_TIMESTAMP',
        )
        ->execute([$key, $enc]);
}
