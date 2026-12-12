<?php
// ============================================================
//  db.php — shared bootstrap: DB connection, session, helpers.
//  Every API endpoint includes this first.
// ============================================================

// ---- Keep API responses clean JSON on shared hosting. ----
// Display errors would otherwise print HTML before our JSON and break the
// front end's JSON.parse(). We log them instead (visible in IONOS error logs).
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
// The rules about people (who may do what) — pure, so test-people.php can drive
// them with no database. Needed before the session check below runs.
require_once __DIR__ . '/people-lib.php';
// Which endpoints keep the session lock, and the session folder's sweep.
require_once __DIR__ . '/session-lib.php';
// Every device a person is signed in on (admin_session_check asks it).
require_once __DIR__ . '/devices-lib.php';
// Private photos (the chat's, and wall photos waiting for approval) and their links.
require_once __DIR__ . '/photo-lib.php';
// The scheduled jobs' own key (cron_request_ok below).
require_once __DIR__ . '/cron-lib.php';
// A number per table that moves whenever a row in it changes (db() hands out a ChbPDO).
require_once __DIR__ . '/stamps-lib.php';

// Pin all server date/time logic to UK time (the business operates in the UK),
// so PHP date() and MySQL NOW()/CURDATE() agree regardless of the server locale.
date_default_timezone_set('Europe/London');

// ---- Detect HTTPS robustly (IONOS terminates SSL at a proxy, so $_SERVER['HTTPS']
//      is often unset even on https://). Check forwarded headers too. ----
function request_is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
        return true;
    }
    if (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    return false;
}

// ---- Session cookie. The Secure flag must match the real scheme, or the browser
//      silently drops the cookie and logins won't "stick". ----
// CLI tools can load the data helpers after printing progress. At that point
// PHP cannot start a cookie session. HTTP requests still initialise it here.
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    $secure = request_is_https();
    // "Stay logged in" — keep the owner AND guests signed in across app/browser
    // closes, spells of inactivity, and site updates. Without this the cookie was a
    // browser-session cookie (gone on close) and PHP's default ~24-min idle GC could
    // expire the session server-side, so a post-deploy reload looked like a logout.
    // (Logging out still clears the session; login still regenerates the id.)
    $sess_ttl = CHB_SESSION_TTL; // 60 days

    // Store our session files in an app-local, web-denied folder (see sessions/
    // .htaccess) so the shared host's own GC of the server-default path can't quietly
    // sign people out. Only switch to it if it's genuinely writable — otherwise stay
    // on the default path rather than risk breaking login.
    $sess_dir = __DIR__ . '/sessions';
    if (!is_dir($sess_dir)) {
        @mkdir($sess_dir, 0700, true);
    }
    // Belt-and-braces: if the folder was created fresh (shipped .htaccess missing),
    // drop a deny-all .htaccess so session files can never be served over the web.
    if (is_dir($sess_dir) && !is_file($sess_dir . '/.htaccess')) {
        @file_put_contents(
            $sess_dir . '/.htaccess',
            "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
        );
    }
    if (is_dir($sess_dir) && is_writable($sess_dir)) {
        @ini_set('session.save_path', $sess_dir);
    }
    @ini_set('session.gc_maxlifetime', (string) $sess_ttl);
    // Only ids this server issued: a session id planted in someone's browser
    // (fixation) is refused and replaced rather than adopted.
    @ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => $sess_ttl,
        'path' => '/',
        'secure' => $secure, // matches actual scheme (proxy-aware)
        'httponly' => true, // not readable by JavaScript
        'samesite' => 'Lax',
    ]);
    @session_start();

    // Sliding expiry: push the cookie's clock forward on every visit so an active
    // user never lapses (session_start likewise refreshes the file's mtime, keeping
    // it clear of GC).
    // Only for a session that HOLDS something: a request already in flight when
    // sign-in regenerated the id arrives on the old, deleted one — re-sending
    // that id put the browser back on an empty session and signed a fresh
    // account straight out (reported as My Stays failing just after sign-up).
    if (session_id() !== '' && isset($_COOKIE[session_name()]) && !empty($_SESSION)) {
        @setcookie(session_name(), session_id(), [
            'expires' => time() + $sess_ttl,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
// ---- CORS (only needed if API is on a different origin) ----
if (!headers_sent() && ALLOWED_ORIGIN !== '') {
    header('Access-Control-Allow-Origin: ' . ALLOWED_ORIGIN);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit();
    }
}

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

// A signed-in person's session is checked against their row once per request, so
// one removed, or signed out everywhere by a password reset, is out on their next
// request whatever page they are on.
admin_session_check();
// Give a logged-in admin a CSRF token in a JS-readable cookie (the token also lives
// in the session). The admin UI echoes it back in an X-CSRF-Token header on writes;
// require_admin() checks they match — defence-in-depth on top of SameSite cookies.
csrf_issue_cookie();
// Let go of the session lock unless this endpoint writes the session — it says so
// with define('CHB_KEEPS_SESSION', true) before requiring this file (the why is at
// the top of session-lib.php). $_SESSION stays readable; a write after this point
// would be lost, which test-session-lock.php prevents.
if (session_status() === PHP_SESSION_ACTIVE && !defined('CHB_KEEPS_SESSION')) {
    session_write_close();
}

// ---- PDO connection ----
function db()
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        try {
            $pdo = new ChbPDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            // Align MySQL NOW()/CURDATE() with UK time (handles BST/GMT via the
            // current Europe/London offset). Ignored silently if not permitted.
            $tzOffset = (new DateTime('now', new DateTimeZone('Europe/London')))->format('P');
            if (!preg_match('/^[+-]\d{2}:\d{2}$/', $tzOffset)) {
                $tzOffset = '+00:00';
            } // validate before use
            try {
                $pdo->exec("SET time_zone = '" . $tzOffset . "'");
            } catch (\Throwable $e) {
            }
        } catch (PDOException $e) {
            // From the command line json_out would end the script with status 0, so a
            // gate that reached the database by mistake (the test config has none)
            // stopped partway and still passed. Same rule as the exception handler.
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Database connection failed\n");
                exit(255);
            }
            json_out(['error' => 'Database connection failed'], 500);
        }
        // Lets the error-capture handlers (end of this file) know a connection
        // EXISTS — they must never be the first db() caller, because a failed
        // connect json_out+exits, which inside a shutdown handler would corrupt
        // whatever response is already on the wire.
        $GLOBALS['__chb_db_up'] = true;
    }
    return $pdo;
}

// ---- Per-property write lock (race safety for bookings) ----
// Serialises booking creation/edit per property so two near-simultaneous
// confirmations can't both pass the clash check. The lock is connection-scoped,
// so it auto-frees if a request dies; no-ops gracefully without GET_LOCK.
function book_lock($propKey)
{
    $name = 'chb_book_' . preg_replace('/[^a-z0-9_]/i', '', (string) $propKey);
    try {
        // Wait longer than the Square API timeout (20s) so the lock can't lapse while
        // the holder is mid-charge — otherwise a second request could slip past it.
        $s = db()->prepare('SELECT GET_LOCK(?, 30)');
        $s->execute([$name]);
        $r = $s->fetchColumn();
        // 1 = acquired; 0 = genuine timeout (contention) → false; NULL = GET_LOCK not
        // available on this host → treat as acquired so the flow still proceeds
        // (best-effort, as before). Callers that care reject only on a real timeout.
        return $r === null ? true : (int) $r === 1;
    } catch (\Throwable $e) {
        return true; // GET_LOCK unsupported/unavailable — proceed unprotected (best-effort)
    }
}
function book_unlock($propKey)
{
    $name = 'chb_book_' . preg_replace('/[^a-z0-9_]/i', '', (string) $propKey);
    try {
        db()
            ->prepare('SELECT RELEASE_LOCK(?)')
            ->execute([$name]);
    } catch (\Throwable $e) {
    }
}

// ---- The op ledger: exactly-once for replayed writes ----
// A phone on one bar can land a request whose REPLY dies on the way back; the
// client cannot tell that from a request that never arrived, so it queues the
// write and retries with the SAME client-generated op_id. op_claim() answers a
// repeat from the stored response instead of re-running — without it a retry
// double-applies (a second expense row, a duplicated chat message, set_payment
// regressing a newer figure with a stale one). Usage, in a queueable action:
//     $opTok = op_claim($in);              // '' when no op_id rode the request
//     ... the action's own work ...
//     json_out(op_finish($opTok, ['ok' => true]));
// Three rules the pair keeps:
//  * ERRORS ARE NEVER STORED — a json_out(4xx/5xx) exits before op_finish, so a
//    retry re-runs and meets the same (deterministic) refusal or succeeds once
//    the state allows. Storing refusals would freeze a fixable one forever.
//  * CONCURRENT REPEATS SERIALISE on a GET_LOCK per op (the book_lock pattern —
//    auto-freed if a request dies, best-effort where GET_LOCK is unavailable):
//    the second runner takes the lock after the first stored, finds the row,
//    and answers from it. A repeat that is STILL WAITING when the wait runs out
//    is refused (409, code 'in_flight'), never run: the first may be stuck in a
//    slow email after a refund has already gone, and a second run would refund
//    again — Square's idempotency key changes once money has gone back.
//  * AN UN-MIGRATED TABLE DEGRADES to exactly the old behaviour (no dedupe)
//    rather than blocking the write — the brief window after a deploy before
//    migrate.php runs must not refuse payments.
function op_claim(array $in)
{
    $id = (string) ($in['op_id'] ?? '');
    if ($id === '' || !preg_match('/^[a-z0-9][a-z0-9-]{7,46}$/i', $id)) {
        return '';
    }
    // THE LEDGER KEY IS THE CALLER'S, NOT JUST THE CLIENT'S ID. Keyed on op_id
    // alone, anyone could pre-store a response under an id another caller would
    // later send — and some ids are guessable by design (the check-out tap's is
    // gco-<booking>-<date>), so a stranger could make a guest's real tap "replay"
    // a success that never happened. Scoped to who is asking and which endpoint,
    // hashed to fit the column (VARCHAR 48).
    $who = !empty($_SESSION['admin_id']) ? 'a:' . (int) $_SESSION['admin_id']
        : (!empty($_SESSION['guest_id']) ? 'g:' . (int) $_SESSION['guest_id']
        : 's:' . (session_id() !== '' ? session_id() : 'none'));
    $id = 'k' . substr(hash('sha256', $who . '|' . basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) . '|' . $id), 0, 46);
    $got = null;
    try {
        $s = db()->prepare('SELECT GET_LOCK(?, ?)');
        $s->execute(['chb_op_' . $id, defined('CHB_OP_LOCK_WAIT') ? (int) CHB_OP_LOCK_WAIT : 15]);
        $got = $s->fetchColumn();
    } catch (\Throwable $e) {
        // no lock support — proceed unprotected, same posture as book_lock
    }
    // 0 = the same op is still running elsewhere. NULL (no lock support) proceeds.
    if ($got !== null && $got !== false && (int) $got === 0) {
        json_out(['error' => "That's still being saved from a moment ago. Give it a minute, then check before trying again.", 'code' => 'in_flight'], 409);
    }
    try {
        $q = db()->prepare('SELECT response FROM op_ledger WHERE op_id = ?');
        $q->execute([$id]);
        $row = $q->fetch();
        if ($row && $row['response'] !== null && $row['response'] !== '') {
            $res = json_decode((string) $row['response'], true);
            op_release($id);
            // `replayed` lets the client say "already went" rather than "sent".
            json_out(is_array($res) ? $res + ['replayed' => true] : ['ok' => true, 'replayed' => true]);
        }
    } catch (\Throwable $e) {
        op_release($id);
        return ''; // table not migrated yet — no dedupe, never a blocked write
    }
    return $id;
}
function op_finish($opId, array $res)
{
    if ($opId === '') {
        return $res;
    }
    try {
        db()
            ->prepare('INSERT IGNORE INTO op_ledger (op_id, response) VALUES (?, ?)')
            ->execute([$opId, json_encode($res)]);
    } catch (\Throwable $e) {
    }
    op_release($opId);
    return $res;
}
function op_release($opId)
{
    try {
        $s = db()->prepare('SELECT RELEASE_LOCK(?)');
        $s->execute(['chb_op_' . (string) $opId]);
        $s->fetchColumn();
    } catch (\Throwable $e) {
    }
}

// Photo evidence for a deposit decision — the offline capture's photo, uploaded
// with the confirmed keep/return. BEST-EFFORT BY CONTRACT: the money op must
// never fail because a photo was malformed, so this returns the photo's logical
// path ('uploads/deposit-evidence-…', photo-lib.php) or '' and never throws.
// JPEG data URIs only (the client encodes to JPEG), magic bytes checked, decoded
// size capped at 2MB. Kept in the private folder, encrypted, and shown on the
// booking's page through a link that expires; never at a public address.
function deposit_evidence_store($bookingId, $dataUri)
{
    try {
        if (!is_string($dataUri) || strncmp($dataUri, 'data:image/jpeg;base64,', 23) !== 0) {
            return '';
        }
        $raw = base64_decode(substr($dataUri, 23), true);
        if ($raw === false || strlen($raw) < 100 || strlen($raw) > 2 * 1024 * 1024) {
            return '';
        }
        if (substr($raw, 0, 2) !== "\xFF\xD8") {
            return '';
        }
        $name = 'deposit-evidence-' . (int) $bookingId . '-' . bin2hex(random_bytes(6)) . '.jpg';
        return photo_put_private($raw, $name) ? 'uploads/' . $name : '';
    } catch (\Throwable $e) {
        return '';
    }
}

// ---- UPLOADED IMAGES: staged privately, published deliberately, deleted with
// the record that owns them.
// THE STAGING FOLDER IS PRIVATE (deny-all). Every upload waits there while its
// metadata is stripped, so a request that dies half-way leaves the original, phone
// location and all, where nobody can fetch it; a chat photo waits there until a
// message carries it, so a photo nobody sent is nobody's to see. Self-repair
// empties what is left.
const UPLOAD_PENDING_DIR = 'uploads/pending';
function upload_pending_dir(): string
{
    $dir = __DIR__ . '/' . UPLOAD_PENDING_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return '';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}
// A guest's wall photo, or the picture with their suggestion, goes public when it
// is approved: from the private folder (decrypted) or the staging folder into
// uploads/. Returns the public path; one that is already public comes back as it
// is; '' when there is nothing under that name. Never a chat or deposit photo:
// those stay private for good.
function upload_publish($rel): string
{
    if (!preg_match('#^uploads/(?:pending/|private/)?((?:guest|experience)-[A-Za-z0-9._-]+\.(?:jpe?g|png|gif|webp))$#i', (string) $rel, $m)) {
        return '';
    }
    $to = __DIR__ . '/uploads/' . $m[1];
    foreach ([UPLOAD_PRIVATE_DIR, UPLOAD_PENDING_DIR] as $dir) {
        if (photo_release(__DIR__ . '/' . $dir . '/' . $m[1], $to)) {
            return 'uploads/' . $m[1];
        }
    }
    return is_file($to) ? 'uploads/' . $m[1] : '';
}
// ONE WAY TO DELETE AN UPLOADED IMAGE: the file and its WebP companion, wherever
// it is (public, staged or private), and every size img.php cached of it. The path
// is rebuilt from its basename, so it can never reach outside uploads/. Returns
// whether a file was removed.
function upload_delete($rel): bool
{
    if (!preg_match('#^uploads/(?:pending/|private/)?([A-Za-z0-9._-]+\.(?:jpe?g|png|gif|webp))$#i', trim((string) $rel), $m)) {
        return false;
    }
    // Only what a GUEST sent is deleted with their records: a chat photo, a wall
    // photo, a suggestion's picture. The owner's own uploads (galleries, the hero,
    // the host photo) are never reachable from here, whatever path reaches it.
    if (!preg_match('/^(chat|guest|experience)-/', $m[1])) {
        return false;
    }
    $gone = false;
    foreach (['uploads', UPLOAD_PENDING_DIR, UPLOAD_PRIVATE_DIR] as $dir) {
        $p = __DIR__ . '/' . $dir . '/' . $m[1];
        foreach ([$p, $p . '.webp'] as $f) {
            if (is_file($f) && @unlink($f)) {
                $gone = true;
            }
        }
    }
    foreach (glob(__DIR__ . '/uploads/cache/' . preg_replace('/[^A-Za-z0-9._-]/', '_', 'uploads/' . $m[1]) . '.w*.webp') ?: [] as $c) {
        @unlink($c);
    }
    return $gone;
}

// PHOTOS KEPT BEFORE THEY WERE PRIVATE. Every chat photo and deposit photo still in
// public uploads/ moves into the private folder, encrypted, and so does every
// guest wall photo whose row is not approved and every suggestion picture whose
// suggestion is still waiting (approved ones stay public). Their resized copies go.
// Run after each deploy (migrate.php) and daily (self-repair); once everything has
// moved it moves nothing. A wall photo or a suggestion's picture is moved only
// when its row says it is waiting: an unreadable table moves none, so nothing
// approved is ever hidden. Returns how many photos moved.
function photos_make_private(): int
{
    $up = __DIR__ . '/uploads';
    if (!is_dir($up)) {
        return 0;
    }
    $waiting = null;
    $moved = 0;
    foreach (scandir($up) ?: [] as $f) {
        if (!photo_name_ok($f) || !is_file($up . '/' . $f)) {
            continue;
        }
        if (!photo_never_public($f)) {
            if ($waiting === null) {
                $waiting = [];
                foreach (["SELECT url FROM guest_photos WHERE status <> 'approved'", "SELECT image_url FROM experiences WHERE status = 'pending' AND image_url LIKE 'uploads/experience-%'"] as $sql) {
                    try {
                        $waiting += array_flip(db()->query($sql)->fetchAll(PDO::FETCH_COLUMN));
                    } catch (\Throwable $e) {
                        // not readable: none of that kind moves
                    }
                }
            }
            if (!isset($waiting['uploads/' . $f])) {
                continue;
            }
        }
        if (!photo_take_private($up . '/' . $f, $f)) {
            continue;
        }
        $moved++;
        foreach (glob($up . '/cache/' . preg_replace('/[^A-Za-z0-9._-]/', '_', 'uploads/' . $f) . '.w*.webp') ?: [] as $c) {
            @unlink($c);
        }
    }
    return $moved;
}

// A picture a guest's suggestion brought with it (uploads/experience-…) goes when
// the suggestion does, unless another card shows it too. The owner's own uploads
// are never touched here: one may be in use somewhere this cannot see.
function experience_image_drop($url, $exceptId = 0): void
{
    $url = (string) $url;
    if (!preg_match('#^uploads/experience-[A-Za-z0-9._-]+$#', $url)) {
        return;
    }
    try {
        $q = db()->prepare('SELECT COUNT(*) FROM experiences WHERE image_url = ? AND id <> ?');
        $q->execute([$url, (int) $exceptId]);
        if ((int) $q->fetchColumn() > 0) {
            return;
        }
    } catch (\Throwable $e) {
        return;
    }
    upload_delete($url);
}

// ---- A GUEST'S PROFILE PHOTO. Seen only by that guest and by the owner, so it is
// served through avatar.php (auth-checked), never by its path: the directory carries
// its own deny-all .htaccess and every file a random name. The client crops to a
// square and sends a JPEG data URI; GD re-encodes it to 256px when present, which
// also drops any EXIF (a phone photo's location). Every refusal returns '' and the
// helpers never throw — a photo is never worth a failed request.
const AVATAR_DIR = 'uploads/avatars';
function avatar_dir()
{
    $dir = __DIR__ . '/' . AVATAR_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return '';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    return $dir;
}
function avatar_name_ok($name)
{
    return is_string($name) && preg_match('/^[a-f0-9]{32}\.jpg$/', $name) === 1;
}
function avatar_store($dataUri)
{
    try {
        if (!is_string($dataUri) || strncmp($dataUri, 'data:image/jpeg;base64,', 23) !== 0) {
            return '';
        }
        $raw = base64_decode(substr($dataUri, 23), true);
        if ($raw === false || strlen($raw) < 100 || strlen($raw) > 600 * 1024 || substr($raw, 0, 2) !== "\xFF\xD8") {
            return '';
        }
        // GD is REQUIRED, not optional: the re-encode is what strips EXIF (a phone
        // photo's location), so storing the raw file would break the promise.
        if (!function_exists('imagecreatefromstring')) {
            return '';
        }
        // Read the dimensions BEFORE decoding: a small JPEG can declare a huge
        // canvas and exhaust memory when GD allocates it (a decompression bomb).
        // The cropper sends 512px, so 2048 is generous and stays well inside memory.
        $dim = @getimagesizefromstring($raw);
        if (!$dim || ($dim[2] ?? 0) !== IMAGETYPE_JPEG || $dim[0] < 16 || $dim[1] < 16 || $dim[0] > 2048 || $dim[1] > 2048) {
            return '';
        }
        {
            $im = @imagecreatefromstring($raw);
            if (!$im) {
                return '';
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $side = min($w, $h);
            $out = imagecreatetruecolor(256, 256);
            imagecopyresampled($out, $im, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), 256, 256, $side, $side);
            ob_start();
            imagejpeg($out, null, 85);
            $raw = (string) ob_get_clean();
            if ($raw === '') {
                return '';
            }
        }
        $dir = avatar_dir();
        if ($dir === '') {
            return '';
        }
        $name = bin2hex(random_bytes(16)) . '.jpg';
        if (@file_put_contents($dir . '/' . $name, $raw) === false) {
            return '';
        }
        @chmod($dir . '/' . $name, 0600); // read only through avatar.php, never by other local users
        return $name;
    } catch (\Throwable $e) {
        return '';
    }
}
function avatar_delete($name)
{
    if (avatar_name_ok($name)) {
        @unlink(__DIR__ . '/' . AVATAR_DIR . '/' . $name);
    }
}
// The guest's stored photo name, or '' (no photo, or the column not migrated yet).
function guest_avatar_name($gid)
{
    try {
        $q = db()->prepare('SELECT avatar FROM guests WHERE id = ?');
        $q->execute([(int) $gid]);
        $n = (string) $q->fetchColumn();
        return avatar_name_ok($n) ? $n : '';
    } catch (\Throwable $e) {
        return '';
    }
}
// What the client is told: a short VERSION of the photo (so a changed photo busts
// the browser cache), or '' — never the stored name.
function guest_avatar_v($gid)
{
    $n = guest_avatar_name($gid);
    return $n === '' ? '' : substr($n, 0, 10);
}
// What the browser is told about the guest signed in, by guest_status and by every
// way in (a password, an emailed code or link, a passkey). Each
// built its own; the passkey's had no address, postcode or password, so Your
// details asked for an address already on the account. null: no such guest.
function guest_me_payload($gid)
{
    $q = db()->prepare("SELECT name, email, phone, address, postcode, password_hash <> '' AS has_password FROM guests WHERE id = ?");
    $q->execute([(int) $gid]);
    $g = $q->fetch();
    if (!$g) {
        return null;
    }
    // An account made with an emailed code has no password, so its security page
    // offers to SET one rather than change it.
    $g['has_password'] = !empty($g['has_password']);
    $g['avatar'] = guest_avatar_v((int) $gid);
    $g['username'] = guest_username_of((int) $gid);
    return $g;
}
// The username a guest chose, or '' (none, or the column not migrated yet).
function guest_username_of($gid)
{
    try {
        $q = db()->prepare('SELECT username FROM guests WHERE id = ?');
        $q->execute([(int) $gid]);
        return (string) ($q->fetchColumn() ?: '');
    } catch (\Throwable $e) {
        return '';
    }
}

// ---- Usernames: the database half (the rule is username-lib.php) ----
// ONE NAME, ONE PERSON. A guest's username may not be anyone's back-office
// username, nor the other way round. The guests' column is UNIQUE; across the two
// tables the check and the write happen inside username_locked(), so a guest and a
// back-office rename racing for one name cannot both win it.
function username_locked(callable $fn)
{
    $got = false;
    try {
        $s = db()->prepare('SELECT GET_LOCK(?, 5)');
        $s->execute(['chb_usernames']);
        $got = (int) $s->fetchColumn() === 1;
    } catch (\Throwable $e) {
    }
    try {
        return $fn();
    } finally {
        if ($got) {
            try {
                db()->prepare('SELECT RELEASE_LOCK(?)')->execute(['chb_usernames']);
            } catch (\Throwable $e) {
            }
        }
    }
}
// Who has this username: ['guest', id], ['admin', id] or null. Removed and invited
// back-office people still hold theirs. Before migration-148 no guest has one.
function username_owner(string $u): ?array
{
    if ($u === '') {
        return null;
    }
    foreach (['guest' => 'guests', 'admin' => 'admins'] as $kind => $table) {
        try {
            $q = db()->prepare("SELECT id FROM $table WHERE username = ? LIMIT 1");
            $q->execute([$u]);
            $id = $q->fetchColumn();
            if ($id !== false) {
                return [$kind, (int) $id];
            }
        } catch (\Throwable $e) {
        }
    }
    return null;
}
// Which of these names someone already has, in either table.
function usernames_in_use(array $names): array
{
    $names = array_values(array_unique(array_filter(array_map('strval', $names), fn($n) => $n !== '')));
    if (!$names) {
        return [];
    }
    $in = implode(',', array_fill(0, count($names), '?'));
    $out = [];
    foreach (['guests', 'admins'] as $table) {
        try {
            $q = db()->prepare("SELECT username FROM $table WHERE username IN ($in)");
            $q->execute($names);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $u) {
                $out[strtolower((string) $u)] = true;
            }
        } catch (\Throwable $e) {
        }
    }
    return array_keys($out);
}
// The cottages' names, kept back from guests: every cottage, removed ones too, so a
// removed cottage's name can't become a guest's.
function username_kept_extra(): array
{
    static $w = null;
    if ($w === null) {
        try {
            $w = username_kept_words(db()->query('SELECT prop_key, name, slug FROM properties')->fetchAll());
        } catch (\Throwable $e) {
            $w = username_kept_words([['prop_key' => '21a', 'name' => '21A Westgate'], ['prop_key' => 'jollyboat', 'name' => 'Jollyboat'], ['prop_key' => 'pimpernel', 'name' => 'Pimpernel']]);
        }
    }
    return $w;
}
// Up to three free names to offer in place of one that can't be had.
function username_suggest(string $u, string $name): array
{
    $cands = username_candidates($u, $name, username_kept_extra());
    return array_slice(array_values(array_diff($cands, usernames_in_use($cands))), 0, 3);
}
// A guest's verdict on a name, as the sheet shows it: 'bad' (the rule, in words),
// 'yours', 'kept', 'taken' or 'free', with names to offer when it can't be had.
function username_verdict(string $u, int $gid, string $name): array
{
    $bad = username_format_problem($u);
    if ($bad !== '') {
        return ['state' => 'bad', 'message' => $bad, 'suggestions' => []];
    }
    $own = username_owner($u);
    if ($own && $own[0] === 'guest' && $own[1] === $gid) {
        return ['state' => 'yours', 'suggestions' => []];
    }
    $state = username_kept($u, username_kept_extra()) ? 'kept' : ($own ? 'taken' : 'free');
    return ['state' => $state, 'suggestions' => $state === 'free' ? [] : username_suggest($u, $name)];
}

// ---- JSON helpers ----
// THE SERVER'S CLOCK RIDES EVERY REPLY. A browser's Date is whatever the device
// says, and a device clock can be wrong by accident or on purpose — reported
// with a screenshot of the back office reading "Monday 20 July · £865 to
// collect" on 3 August, because the Mac was two weeks behind and the app
// believed it. Every money DECISION was already server-side and therefore safe;
// what was wrong was everything the owner and guest were being SHOWN.
//
// Stamped here rather than in a boot payload because this is the one place every
// JSON response is built, so any request re-syncs and nothing has to be first.
// A plain LIST is left alone — adding a string key would turn a JSON array into
// an object under a consumer expecting a list.
function json_out($data, $code = 200)
{
    http_response_code($code);
    if (is_array($data) && $data !== [] && array_keys($data) !== range(0, count($data) - 1) && !isset($data['srv'])) {
        $data['srv'] = time();
    }
    // ONE BAD BYTE MUST NOT BLANK A LIST. Text reaches here from places that do not
    // promise UTF-8 (an email header in Windows-1252, a byte-cut preview), and
    // without the SUBSTITUTE flag json_encode refuses the WHOLE response, so one
    // bad email in a list would turn the whole list into an error. A bad byte is
    // now U+FFFD and the rest of the answer arrives.
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        // Still unencodable (a NAN or INF, say). A failure must not answer 2xx.
        http_response_code(500);
        $json = json_encode(['error' => 'Response encoding error']);
    }
    echo $json;
    exit();
}

// Public polling responses must have stable bytes, without json_out's clock.
// An owner can receive unpublished data on the same URL. Never store that copy.
function json_revalidate(array $payload): void
{
    require_once __DIR__ . '/shell-etag.php';
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($body === false) {
        json_out(['error' => 'Response encoding error'], 500);
    }
    header('Content-Type: application/json; charset=utf-8');
    if (!empty($_SESSION['admin_id'])) {
        header('Cache-Control: no-store, private');
    } else {
        $etag = '"' . md5($body) . '"';
        header_remove('Pragma');
        header_remove('Expires');
        header('Cache-Control: no-cache, private');
        header('ETag: ' . $etag);
        header('Vary: Accept-Encoding');
        if (shell_etag_matches((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $etag)) {
            http_response_code(304);
            exit();
        }
    }
    echo $body;
    exit();
}

// Both bootstraps omit a failed part so each loader can fall back to its own
// endpoint. Log the route and helper so partial deployments are diagnosable.
function bootstrap_reader(string $file): Closure
{
    $route = basename($file, '.php');
    return static function (string $fn) use ($file, $route) {
        try {
            if (!function_exists($fn)) {
                chb_log_server_error('Missing payload helper', "$route: $fn() is not defined — is the deploy complete?", $file, 0);
                return null;
            }
            return $fn();
        } catch (\Throwable $e) {
            chb_log_server_error('Payload error', "$route: $fn() failed — " . $e->getMessage(), $e->getFile(), $e->getLine());
            return null;
        }
    };
}

// AN UNCHANGED ANSWER IS NOT SENT AGAIN. A caller that already holds a part names it
// with the hash this gave it last time, and a part that hashes the same comes back as
// {"same": true}: the caller keeps what it has. Nothing is kept on the server and
// nothing reaches the browser's HTTP cache (the owner's payload is no-store on
// purpose): the copy lives in the page's memory, where it already was.
function payload_hash($value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return $json === false ? '' : substr(md5($json), 0, 16);
}
// What a caller says it holds: "bookings.<16 hex>,enquiries.<16 hex>". Anything else
// is ignored, so a malformed value costs a full answer, never a wrong one.
function payload_have(string $raw): array
{
    $have = [];
    foreach (array_slice(explode(',', $raw), 0, 12) as $item) {
        if (preg_match('/^([a-z]{1,20})\.([0-9a-f]{16})$/', trim($item), $m)) {
            $have[$m[1]] = $m[2];
        }
    }
    return $have;
}
// Replaces each named part the caller already holds with {"same": true}, and says
// every part's hash in `hashes` so the next ask can name what it holds. `$known`: a
// part left unbuilt because its fingerprint says it is the hash the caller holds.
function payload_parts_diff(array $out, array $keys, string $haveRaw, array $known = []): array
{
    $have = payload_have($haveRaw);
    $hashes = [];
    foreach ($keys as $k) {
        if (!isset($out[$k]) && isset($known[$k], $have[$k]) && hash_equals((string) $known[$k], $have[$k])) {
            $out[$k] = ['same' => true];
            $hashes[$k] = (string) $known[$k];
            continue;
        }
        if (!isset($out[$k])) {
            continue;
        }
        $h = payload_hash($out[$k]);
        if ($h === '') {
            continue;
        }
        $hashes[$k] = $h;
        if (isset($have[$k]) && hash_equals($h, $have[$k])) {
            $out[$k] = ['same' => true];
        }
    }
    $out['hashes'] = (object) $hashes;
    return $out;
}
// The same for a read that is one answer (the email log, the Sent list, the chat list,
// the settings): `$have` names the hash of the copy the page holds, and an answer that
// hashes the same is {"same": true}; a full answer carries its hash as `h`. Only a READ
// may call this: "same" says "what you hold is still true", which a write never is.
// `$list` names an answer's one long list as [field, id key (null: a map keyed by id),
// the caller's bucket claim], so a changed answer goes as its changed buckets
// (held_list below).
function json_out_held(array $out, $have, ?array $list = null, ?string $h = null): void
{
    $h = $h ?? payload_hash($out);
    if ($h !== '') {
        if (is_string($have) && preg_match('/^[0-9a-f]{16}$/', $have) && hash_equals($h, $have)) {
            json_out(['same' => true, 'h' => $h]);
        }
        $out['h'] = $h;
        if ($list !== null) {
            $out = held_list($out, (string) $list[0], $list[1] ?? null, $list[2] ?? '');
        }
    }
    json_out($out);
}
// A LIST SENT AS CHANGES (see CLAUDE.md). The answers that grow with the years (the
// owner's bookings, the email log, the chat list) went whole whenever anything in them
// changed: 2.3MB for one payment recorded on a five-year business. Such a list is cut
// into BUCKETS of HELD_BUCKET ids by id RANGE, so the old rows that never change share
// buckets that never change, and the answer says every bucket's hash (`bh`, with the
// size as `bs` and the list's length as `n`). A caller holding a copy names its
// buckets' hashes ("<size>:<key>.<hash>,…") and gets only the rows of the buckets that
// differ, marked `delta`. What it does not name (a new bucket, a claim made with another
// size, a malformed claim) comes in full. The whole answer's hash (`h`) is unchanged, so
// "same" still answers an untouched list without any of this.
const HELD_BUCKET = 32;
// [bucket key => the rows (a list's, in its order) or entries (a map's, by id)].
function held_buckets(array $list, ?string $idKey): array
{
    $b = [];
    foreach ($list as $k => $row) {
        $id = $idKey === null ? (int) $k : (int) (is_array($row) ? ($row[$idKey] ?? 0) : 0);
        $b[intdiv(max(0, $id), HELD_BUCKET)][$k] = $row;
    }
    ksort($b);
    return $b;
}
// What a caller says it holds, by bucket: [key => hash], or [] when the claim is
// malformed or was made with another bucket size.
function held_have_buckets($raw): array
{
    if (!is_string($raw) || !preg_match('/^(\d{1,4}):([0-9a-f.,]*)$/', $raw, $m) || (int) $m[1] !== HELD_BUCKET) {
        return [];
    }
    $have = [];
    foreach (array_slice(explode(',', $m[2]), 0, 4000) as $item) {
        if (preg_match('/^(\d{1,7})\.([0-9a-f]{16})$/', $item, $p)) {
            $have[(int) $p[1]] = $p[2];
        }
    }
    return $have;
}
function held_list(array $answer, string $field, ?string $idKey, $haveRaw): array
{
    $list = $answer[$field] ?? null;
    if (!is_array($list)) {
        return $answer;
    }
    $buckets = held_buckets($list, $idKey);
    $bh = [];
    foreach ($buckets as $k => $rows) {
        $bh[$k] = payload_hash($idKey === null ? (object) $rows : array_values($rows));
    }
    $answer['bh'] = (object) $bh;
    $answer['bs'] = HELD_BUCKET;
    $answer['n'] = count($list);
    $have = held_have_buckets($haveRaw);
    if (!$have) {
        return $answer;
    }
    $send = [];
    foreach ($buckets as $k => $rows) {
        if (isset($have[$k]) && hash_equals($have[$k], $bh[$k])) {
            continue;
        }
        foreach ($rows as $rk => $row) {
            if ($idKey === null) {
                $send[$rk] = $row;
            } else {
                $send[] = $row;
            }
        }
    }
    $answer[$field] = $idKey === null ? (object) $send : $send;
    $answer['delta'] = true;
    return $answer;
}
// AN UNCHANGED BOOKINGS PART IS NOT BUILT AGAIN (see CLAUDE.md). It is the whole cost
// of the owner's payload (measured on a five-year business: 48ms to build and 12ms to
// encode and hash), and the page names the copy it holds on every load. A FINGERPRINT
// of everything the part is made from is remembered beside the hash it produced
// (payload_memo_*), and admin-bootstrap answers "same" without building when both match:
//  - a checksum of each table it reads (CHECKSUM TABLE: bookings keeps no updated-at,
//    and a row checksum cannot miss a column; about 4ms for the six);
//  - the settings it reads, by name (PAYLOAD_FP_CONTENT);
//  - the hour (every date in it moves by the day; the hour bounds anything finer);
//  - the address its links are built on, and the deployed code (each PHP file's name,
//    time and size), so a deploy that changes the part's shape is never answered "same".
// test-integration §97 runs the real build under MySQL's statement log and fails if it
// reads a table or a setting the fingerprint leaves out. '' (anything unreadable) means
// no fingerprint: the part is built, as before.
const PAYLOAD_FP_TABLES = ['bookings', 'payments', 'properties', 'guest_registrations', 'guest_ratings', 'guests'];
const PAYLOAD_FP_CONTENT = ['square-deposit-pct'];
function payload_bookings_fingerprint(?int $now = null): string
{
    try {
        $sums = [];
        foreach (db()->query('CHECKSUM TABLE ' . implode(', ', PAYLOAD_FP_TABLES))->fetchAll() as $r) {
            if (!isset($r['Checksum'])) {
                return ''; // a table that is not there
            }
            $sums[] = (string) $r['Table'] . '=' . (string) $r['Checksum'];
        }
        if (count($sums) !== count(PAYLOAD_FP_TABLES)) {
            return '';
        }
        $s = db()->prepare('SELECT item_key, item_value FROM content WHERE item_key IN (' . implode(',', array_fill(0, count(PAYLOAD_FP_CONTENT), '?')) . ') ORDER BY item_key');
        $s->execute(PAYLOAD_FP_CONTENT);
        $settings = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        $json = json_encode([chb_payload_code_fp(), date('Y-m-d H', $now ?? time()), site_base_url(), $sums, $settings]);
        return $json === false ? '' : substr(hash('sha256', $json), 0, 32);
    } catch (\Throwable $e) {
        return '';
    }
}
// The fingerprint and the hash it produced, per part (internal key `payload-memo`).
function payload_memo_get(string $part): array
{
    $m = content_json('payload-memo', []);
    $e = is_array($m[$part] ?? null) ? $m[$part] : [];
    return ['fp' => (string) ($e['fp'] ?? ''), 'h' => (string) ($e['h'] ?? '')];
}
function payload_memo_put(string $part, string $fp, string $h): void
{
    if ($fp === '' || !preg_match('/^[0-9a-f]{16}$/', $h)) {
        return;
    }
    try {
        $was = payload_memo_get($part);
        if ($was['fp'] === $fp && $was['h'] === $h) {
            return;
        }
        // One read-change-save at a time: the Inbox asks for the email log and both chat
        // lists at once, and a save made from a copy read before another's landed would
        // undo it, so each visit would rebuild what the last one remembered.
        content_locked('payload-memo', function () use ($part, $fp, $h) {
            $m = content_json('payload-memo', []);
            $m = is_array($m) ? $m : [];
            if (($m[$part]['fp'] ?? '') === $fp && ($m[$part]['h'] ?? '') === $h) {
                return;
            }
            $m[$part] = ['fp' => $fp, 'h' => $h];
            content_set_scalar('payload-memo', $m);
        });
    } catch (\Throwable $e) {
    }
}
// A READ'S FINGERPRINT FROM THE STAMPS OF THE TABLES IT IS MADE FROM (stamps-lib.php), the
// deployed code and the hour (a change made outside the app, in phpMyAdmin say, is seen
// within the hour). '' when the stamps cannot be read: the answer is then built, as before.
function held_fp(string $part, array $tables, array $extra = []): string
{
    $s = held_stamps($tables);
    if ($s === null) {
        return '';
    }
    $json = json_encode([$part, chb_payload_code_fp(), date('Y-m-d H'), site_base_url(), $s, $extra]);
    return $json === false ? '' : substr(hash('sha256', $json), 0, 32);
}
// Whether a kept answer is checked against a fresh build: the integration harness sets
// CHB_PAYLOAD_FP_STRICT, so its sections test the fingerprints. A probe there may ask for the
// path production takes ($GLOBALS['__chb_fp_lenient']); no request can set it.
function chb_fp_strict(): bool
{
    return defined('CHB_PAYLOAD_FP_STRICT') && CHB_PAYLOAD_FP_STRICT && empty($GLOBALS['__chb_fp_lenient']);
}
// The named stamps as [name => number] (stamps-lib.php): from the request's content memo
// when a read already holds them (a visitor's one content read does, and json_out_held_fp
// asks for them with the remembered answers), else in one query. null when unreadable.
function held_stamps(array $names): ?array
{
    $names = array_values(array_unique(array_map('strval', $names)));
    $out = [];
    $ask = [];
    foreach ($names as $n) {
        $v = chb_stamp_moved($n) ? null : content_memo_get(CHB_STAMP_KEY . $n);
        if ($v === null) {
            $ask[] = $n;
        } else {
            $out[$n] = $v === false ? 0 : (int) $v;
        }
    }
    if ($ask) {
        try {
            $st = db()->prepare('SELECT item_key, item_value FROM content WHERE item_key IN (' . implode(',', array_fill(0, count($ask), '?')) . ')');
            $st->execute(array_map(fn($n) => CHB_STAMP_KEY . $n, $ask));
            $got = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\Throwable $e) {
            return null;
        }
        foreach ($ask as $n) {
            $out[$n] = (int) ($got[CHB_STAMP_KEY . $n] ?? 0);
        }
    }
    ksort($out);
    return $out;
}
// json_out_held for a read with a fingerprint: a page naming the hash the remembered
// fingerprint produced hears "same" with nothing built, for one query (the stamps and the
// remembered answers, read together). Every build checks the fingerprint as
// admin-bootstrap's does: a remembered one that comes back with a different answer missed
// a change, which is said loudly and refused under CHB_PAYLOAD_FP_STRICT (the integration
// harness), so every section that reads it after a change tests it.
function json_out_held_fp(string $part, array $tables, callable $build, $have, ?array $list = null): void
{
    content_prefetch(array_merge(array_map(fn($t) => CHB_STAMP_KEY . $t, $tables), ['payload-memo']));
    $fp = held_fp($part, $tables);
    $memo = $fp !== '' ? payload_memo_get($part) : ['fp' => '', 'h' => ''];
    if ($fp !== '' && $memo['h'] !== '' && hash_equals($memo['fp'], $fp) && is_string($have) && preg_match('/^[0-9a-f]{16}$/', $have) && hash_equals($memo['h'], $have)) {
        json_out(['same' => true, 'h' => $memo['h']]);
    }
    $out = $build();
    $h = payload_hash($out);
    if ($fp !== '' && $h !== '') {
        $stale = hash_equals($memo['fp'], $fp) && $memo['h'] !== '' && !hash_equals($memo['h'], $h);
        payload_memo_put($part, $fp, $h);
        if ($stale) {
            chb_log_server_error('Held answer missed a change', $part . ': the answer changed under an unchanged fingerprint; a write went round the stamps (stamps-lib.php), or the answer reads a table its fingerprint leaves out', __FILE__, __LINE__);
            if (chb_fp_strict()) {
                json_out(['error' => 'The ' . $part . ' answer changed under an unchanged fingerprint', 'code' => 'fp_stale'], 500);
            }
        }
    }
    json_out_held($out, $have, $list, $h);
}
function body()
{
    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

// ---- Auth helpers ----
// CSRF token for the current session (minted on demand, kept server-side).
function csrf_token()
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
// Mirror the token into a JS-readable cookie so the admin UI can send it back as a
// header. Only for logged-in admins; no-op once the cookie already matches.
function csrf_issue_cookie()
{
    if (empty($_SESSION['admin_id']) || headers_sent()) {
        return;
    }
    $t = csrf_token();
    if (($_COOKIE['csrf'] ?? '') !== $t) {
        setcookie('csrf', $t, [
            'expires' => 0,
            'path' => '/',
            'secure' => request_is_https(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['csrf'] = $t;
    }
}
// ============================================================================
//  STEP-UP: proving it is still YOU before money goes back out.
//
//  A signed-in admin session is a long-lived thing — sliding expiry, kept on a
//  phone in a pocket. Everything else in the back office is recoverable if that
//  session is borrowed for five minutes; a REFUND is not. So the three actions
//  that push money out of the business (refund, return_deposit, and a
//  cancellation carrying a refund) require a FRESH proof on top of the session:
//  a passkey assertion or the account password, re-entered.
//
//  It is a WINDOW, not a per-action prompt. Returning five deposits after a
//  changeover is one confirmation, not five — a control people are forced to
//  repeat is a control they route around. REAUTH_WINDOW is short enough that a
//  borrowed phone is unlikely to still be inside it.
// ============================================================================
const REAUTH_WINDOW = 300; // seconds a re-confirmation stays good

// Record that the CURRENT admin just proved themselves again. Bound to the
// admin id, so it cannot survive a switch of account within one session.
function reauth_stamp()
{
    $_SESSION['reauth_at'] = time();
    $_SESSION['reauth_admin'] = (int) ($_SESSION['admin_id'] ?? 0);
}

// Is that proof still fresh? Pure enough to test: everything it reads is the
// session and the clock.
function reauth_fresh($window = REAUTH_WINDOW)
{
    $at = (int) ($_SESSION['reauth_at'] ?? 0);
    $who = (int) ($_SESSION['reauth_admin'] ?? 0);
    $admin = (int) ($_SESSION['admin_id'] ?? 0);
    if ($at <= 0 || $admin <= 0 || $who !== $admin) {
        return false;
    }
    // A clock that has gone BACKWARDS (host time corrected) must not read as a
    // fresh confirmation for the next N minutes — treat the future as stale.
    $age = time() - $at;
    return $age >= 0 && $age < (int) $window;
}

// The gate itself. 401 with a CODE the client acts on, and a sentence for the
// owner — never a bare "Unauthorized", which would read as being logged out.
function require_reauth($what = 'this')
{
    if (!reauth_fresh()) {
        json_out([
            'error' => 'Confirm it is you before ' . $what . '.',
            'code' => 'reauth_required',
        ], 401);
    }
}
// Whether this request is the scheduler starting a job, by the job key (cron-lib.php).
// The master key still works, so a scheduler nobody has changed keeps running, and it is
// noted so Status can ask for the address to change.
function cron_request_ok(bool $allowPath = false): bool
{
    $via = cron_auth($_SERVER, $_GET, $allowPath);
    if ($via === 'master') {
        cron_auth_note('master');
    }
    return $via !== '';
}
// When a scheduled run last arrived with the master key and with the job key (internal
// key 'cron-auth', read by the Status page). Best-effort: a note that fails never stops a job.
function cron_auth_note(string $via): void
{
    if ($via !== 'master' && $via !== 'key') {
        return;
    }
    try {
        content_locked('cron-auth', function () use ($via) {
            $seen = content_json('cron-auth', []);
            $seen = is_array($seen) ? $seen : [];
            $seen[$via . '_at'] = time();
            content_set_scalar('cron-auth', $seen);
        });
    } catch (\Throwable $e) {
    }
}
function require_admin()
{
    admin_session_check();
    if (empty($_SESSION['admin_id'])) {
        json_out(['error' => 'Not authorised'], 401);
    }
    // On state-changing requests, require a matching CSRF token (header vs session).
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'OPTIONS') {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($_SESSION['csrf']) || !is_string($sent) || $sent === '' || !hash_equals($_SESSION['csrf'], $sent)) {
            json_out(['error' => 'Your session needs refreshing — please reload the page and try again.'], 403);
        }
    }
    people_enforce();
}

// ============================================================================
//  PEOPLE — each person who signs in to the back office (migration-133).
//
//  A session carries the person's id AND the auth_epoch it was minted under.
//  admin_session_check() ends it the moment the row says otherwise: the person
//  was removed, or signed out everywhere (a password reset bumps the epoch).
//  Someone with full access can do everything; anyone else is held to the
//  areas switched on for them by people_enforce(), on the server, so an old
//  link or a stray tap is refused rather than merely hidden.
//  Before the migration (no columns) every rule here changes nothing. The pure
//  rules themselves live in people-lib.php (required at the top of this file).
// ============================================================================

// One person's row, cached for the request; null if there is no such person.
function admin_row($id, $fresh = false)
{
    static $cache = [];
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    if ($fresh || !array_key_exists($id, $cache)) {
        try {
            $q = db()->prepare('SELECT * FROM admins WHERE id = ?');
            $q->execute([$id]);
            $cache[$id] = $q->fetch() ?: null;
        } catch (\Throwable $e) {
            $cache[$id] = null;
        }
    }
    return $cache[$id];
}
// The signed-in person's row, or null.
function admin_me()
{
    $id = (int) ($_SESSION['admin_id'] ?? 0);
    return $id > 0 ? admin_row($id) : null;
}
// Once per request: is this session still good for this person?
function admin_session_check(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (empty($_SESSION['admin_id'])) {
        // A back-office sign-in this browser left another way (a guest signed in
        // here: one role at a time) leaves the Devices list with it.
        if (!empty($_SESSION['admin_sess'])) {
            devices_end((int) $_SESSION['admin_sess'], 'guest');
            unset($_SESSION['admin_sess']);
        }
        return;
    }
    $done = true;
    $row = admin_row((int) $_SESSION['admin_id'], true);
    if (!$row || !people_session_ok($row, (int) ($_SESSION['admin_epoch'] ?? 0))) {
        $sid = (int) ($_SESSION['admin_sess'] ?? 0);
        // "Sign out everywhere" moves the epoch AND ends the rows, so the epoch is met
        // first: say what a device signed out from the list hears, not the bare
        // "your sign-in has ended".
        $why = devices_ended_why($sid);
        devices_end($sid, 'epoch');
        unset($_SESSION['admin_id'], $_SESSION['admin_epoch'], $_SESSION['reauth_at'], $_SESSION['reauth_admin'], $_SESSION['admin_sess']);
        if ($why === 'all' || $why === 'device') {
            $_SESSION['admin_ended'] = 'device';
        }
        return;
    }
    // THIS DEVICE WAS SIGNED OUT from a Devices list — the person's own, or a
    // Super User's — while the rest of their devices carry on. admin_status tells
    // the page why, once.
    if (!devices_session_check($row)) {
        unset($_SESSION['admin_id'], $_SESSION['admin_epoch'], $_SESSION['reauth_at'], $_SESSION['reauth_admin'], $_SESSION['admin_sess']);
        $_SESSION['admin_ended'] = 'device';
        return;
    }
    // When they were last here, for the People page — at most every five minutes.
    $seen = isset($row['last_seen_at']) ? strtotime((string) $row['last_seen_at']) : false;
    if (array_key_exists('last_seen_at', $row) && ($seen === false || $seen < time() - 300)) {
        try {
            db()->prepare('UPDATE admins SET last_seen_at = NOW() WHERE id = ?')->execute([(int) $row['id']]);
        } catch (\Throwable $e) {
        }
    }
}
// Start a person's session (callers regenerate the session id first). One role
// at a time: it ends any guest session in this browser. $how is how they signed
// in (devices_how_words). Returns the Devices row: its id, whether it is a new
// device worth telling them about (null when nothing was recorded), its label.
function admin_session_begin($id, string $how = ''): array
{
    $id = (int) $id;
    $row = admin_row($id, true);
    $_SESSION['admin_id'] = $id;
    $_SESSION['admin_epoch'] = $row ? (int) ($row['auth_epoch'] ?? 0) : 0;
    unset($_SESSION['guest_id'], $_SESSION['guest_epoch'], $_SESSION['admin_ended']);
    try {
        db()->prepare('UPDATE admins SET last_seen_at = NOW() WHERE id = ?')->execute([$id]);
    } catch (\Throwable $e) {
    }
    return devices_record($id, $how);
}
// A DEVICE'S ALERTS END WITH ITS SIGN-IN. Signing out kept the device's push
// subscription, so the next guest message (a door code among them) still reached a
// phone nobody was signed in on, and a password change that signs the other devices
// out left every one of them receiving alerts. $only drops one device, the one
// signing out (its endpoint is an unguessable push URL only that browser holds);
// $keep spares one, the device changing the password. The original owner's devices
// from before people existed carry no admin_id, so they count as theirs. Best effort:
// a sign-out must never fail on its alerts. The device re-registers at its next
// sign-in (revalidateOwnerPush).
function push_subs_drop(string $role, int $id, string $only = '', string $keep = ''): void
{
    if ($id <= 0) {
        return;
    }
    try {
        if ($role === 'guest') {
            $sql = 'DELETE FROM push_subscriptions WHERE guest_id = ?';
            $args = [$id];
        } else {
            $legacy = $id === (int) admin_original_owner_id();
            $sql = "DELETE FROM push_subscriptions WHERE role = 'admin' AND (admin_id = ?" . ($legacy ? ' OR admin_id IS NULL' : '') . ')';
            $args = [$id];
        }
        if ($only !== '') {
            $sql .= ' AND endpoint = ?';
            $args[] = $only;
        }
        if ($keep !== '') {
            $sql .= ' AND endpoint <> ?';
            $args[] = $keep;
        }
        db()->prepare($sql)->execute($args);
    } catch (\Throwable $e) {
    }
}
// The person setup.php made: the first owner. Rows from before people existed
// (trusted devices, push subscriptions, activity 'owner') belonged to them.
function admin_original_owner_id()
{
    static $id = null;
    if ($id === null) {
        try {
            $id = (int) db()->query('SELECT MIN(id) FROM admins')->fetchColumn();
        } catch (\Throwable $e) {
            $id = 0;
        }
    }
    return $id;
}
// Where a person's sign-in codes and reset links go. The first owner predates
// the column, so until they set one it is the owner address the server knows.
function admin_contact_email($row)
{
    $e = strtolower(trim((string) ($row['email'] ?? '')));
    if ($e !== '') {
        return $e;
    }
    if ((int) ($row['id'] ?? 0) === admin_original_owner_id() && defined('OWNER_NOTIFY_EMAIL') && OWNER_NOTIFY_EMAIL) {
        return strtolower((string) OWNER_NOTIFY_EMAIL);
    }
    return '';
}
// WHAT THE BROWSER IS TOLD ABOUT THE PERSON SIGNED IN, and every way in tells it
// this: a password, an emailed code, an invite or reset, a passkey, the boot's
// admin_status. It lives here, not in auth.php, so passkeys.php can use it. The
// passkey sign-in built its own and left out the email, two-step, alert settings
// and emails, so Your details offered "Add your email" over a saved address and
// the alert settings page showed (and would have saved) the wrong ones.
function admin_me_payload($row)
{
    require_once __DIR__ . '/webpush.php'; // notify_prefs_for
    $me = people_public($row, (int) $row['id']);
    $me['contact'] = admin_contact_email($row);
    $me['twofa'] = admin_twofa_wanted($row);
    $me['twofaLive'] = admin_twofa_on($row);
    $me['original'] = (int) $row['id'] === admin_original_owner_id();
    $me['notify'] = notify_prefs_for($row);
    $me += people_mail_payload($row);
    return $me;
}
// The first owner's row predates the email column: fill it once from the owner
// address the server already knows, unless someone else is using it.
function admin_backfill_owner($row)
{
    if (!is_array($row) || !array_key_exists('email', $row) || (string) $row['email'] !== '') {
        return $row;
    }
    if ((int) $row['id'] !== admin_original_owner_id() || !defined('OWNER_NOTIFY_EMAIL') || !OWNER_NOTIFY_EMAIL) {
        return $row;
    }
    $e = strtolower((string) OWNER_NOTIFY_EMAIL);
    try {
        $q = db()->prepare('SELECT COUNT(*) FROM admins WHERE email = ? AND id <> ?');
        $q->execute([$e, (int) $row['id']]);
        if ((int) $q->fetchColumn() === 0) {
            db()->prepare("UPDATE admins SET email = ? WHERE id = ? AND email = ''")->execute([$e, (int) $row['id']]);
            $row['email'] = $e;
        }
    } catch (\Throwable $e2) {
    }
    return $row;
}
// TWO-STEP: a new device asks for a code, sent to the person signing in. It is
// each person's own switch (people from before the switch moved here follow the
// old shared setting), and only when a code can actually reach them: mail
// configured and an address on their row. It can never lock anyone out.
function admin_mail_ready()
{
    return defined('MAIL_ENABLED') &&
        MAIL_ENABLED &&
        defined('SMTP_USER') &&
        SMTP_USER &&
        defined('SMTP_PASS') &&
        SMTP_PASS &&
        SMTP_PASS !== 'CHANGE_ME';
}
function admin_twofa_wanted($row)
{
    if (is_array($row) && array_key_exists('twofa', $row) && $row['twofa'] !== null) {
        return (int) $row['twofa'] === 1;
    }
    return content_value('admin-2fa-enabled') === '1';
}
function admin_twofa_on($row)
{
    return admin_twofa_wanted($row) && admin_mail_ready() && admin_contact_email($row) !== '';
}
function admin_is_full()
{
    $me = admin_me();
    return $me !== null && people_is_full($me);
}
function admin_can($cap)
{
    $me = admin_me();
    return $me !== null && people_can($me, (string) $cap);
}
// The first name of the Super User a Host would ask: the oldest one still here.
function admin_owner_first()
{
    try {
        $q = db()->query('SELECT * FROM admins WHERE removed_at IS NULL AND invited_at IS NULL AND full_access = 1 ORDER BY id LIMIT 1');
        $row = $q->fetch();
        return $row ? people_first_name($row) : '';
    } catch (\Throwable $e) {
        return '';
    }
}
// Refuse what this person's permissions do not cover. A Super User is never asked.
function people_enforce(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $me = admin_me();
    if ($me === null || people_is_full($me)) {
        return;
    }
    $in = body();
    $file = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['SCRIPT_NAME'] ?? '')));
    // Endpoints read their action from different places (some the query string
    // first, some a form field first), so EVERY place one could come from is
    // checked: the request is allowed only if each candidate is.
    $cands = [];
    foreach ([$in['action'] ?? null, $_GET['action'] ?? null, $_POST['action'] ?? null] as $a) {
        if ($a !== null) {
            $cands[] = is_scalar($a) ? (string) $a : '?'; // an array 'action' matches nothing: refused
        }
    }
    foreach (array_unique($cands ?: ['']) as $action) {
        $cap = people_cap_for($file, $action, $in + $_GET + $_POST);
        if (!people_can($me, $cap)) {
            json_out(['error' => people_refusal(admin_owner_first()), 'code' => 'not_allowed', 'area' => $cap], 403);
        }
    }
}
// Require one permission here, where the endpoint can only judge it against the
// stored row (a cancellation that refunds).
function require_cap($cap)
{
    if (!admin_can((string) $cap)) {
        json_out(['error' => people_refusal(admin_owner_first()), 'code' => 'not_allowed', 'area' => (string) $cap], 403);
    }
}
// A Host may add and edit bookings without the money permissions, but the money
// in them stays as it is: without Record payments the payment fields are dropped,
// and without Ask guests to pay the agreed price, the deposit and the plan are.
// "Absent keeps" does the rest.
function people_strip_money(array &$in): void
{
    if (!admin_can('mo.record')) {
        foreach (['payment', 'deposit', 'payment_date', 'payment_method', 'deposit_collected', 'collected'] as $k) {
            unset($in[$k]);
        }
    }
    if (!admin_can('mo.ask')) {
        // The reason goes with the price it explains: kept from a Host who cannot set
        // the price, a reason the sheet left blank wiped the owner's while the price stayed.
        foreach (['price_override', 'price_reason', 'damages_deposit', 'deposit_pct', 'deposit_amount', 'balance_due_date', 'autopay_offer'] as $k) {
            unset($in[$k]);
        }
    }
}
// Require a Super User (Permissions, and the set-up screens).
function require_full_access()
{
    require_admin();
    if (!admin_is_full()) {
        json_out(['error' => people_refusal(admin_owner_first()), 'code' => 'not_allowed', 'area' => 'owner'], 403);
    }
}
// "s•••••@example.com" — enough to recognise your own inbox, no more.
function admin_mask_email($e)
{
    $e = (string) $e;
    $at = strpos($e, '@');
    if ($at === false || $at < 1) {
        return $e;
    }
    return mb_substr($e, 0, 1) . str_repeat('•', max(3, $at - 1)) . substr($e, $at);
}
// A random link token for an invite or a reset: the link carries id.token and
// only sha256(token) is kept.
function admin_link_new($kind, $uid, $minutes)
{
    $tok = bin2hex(random_bytes(24));
    $col = $kind === 'invite' ? 'invite' : 'reset';
    db()
        ->prepare("UPDATE admins SET {$col}_hash = ?, {$col}_expires = NOW() + INTERVAL " . (int) $minutes . ' MINUTE WHERE id = ?')
        ->execute([hash('sha256', $tok), (int) $uid]);
    return site_base_url() . 'index.html?' . ($kind === 'invite' ? 'invite' : 'areset') . '=' . (int) $uid . '.' . $tok;
}
// Email someone the link to choose a password: an invite, or a reset.
function admin_send_link($row, $kind, $byFirst = '')
{
    $url = admin_link_new($kind, (int) $row['id'], $kind === 'invite' ? 7 * 24 * 60 : 30);
    $to = admin_contact_email($row);
    if ($to === '') {
        return false;
    }
    require_once __DIR__ . '/mailer.php';
    $m = $kind === 'invite'
        ? admin_invite_body(people_first_name($row), $byFirst, (string) $row['username'], $url)
        : admin_reset_body(people_first_name($row), (string) $row['username'], $url, $byFirst);
    $r = smtp_send($to, people_display_name($row), $m['subject'], $m['text'], $m['html']);
    return is_array($r) ? !empty($r['ok']) : (bool) $r;
}
// What the activity log shows as WHO: 'owner' for the person reading it (the
// client says "You"), a first name for anyone else. 'owner' rows predate people
// and were the first owner's.
function admin_actor_label($actor)
{
    $a = (string) $actor;
    if (preg_match('/^admin:(\d+)$/', $a, $m)) {
        $id = (int) $m[1];
    } elseif ($a === 'owner') {
        $id = admin_original_owner_id();
    } else {
        return $a;
    }
    if ($id > 0 && $id === (int) ($_SESSION['admin_id'] ?? 0)) {
        return 'owner';
    }
    $row = admin_row($id);
    return $row ? people_display_name($row) : 'owner';
}
// A GUEST SESSION CAN BE REVOKED (migration-127). Proving an address on an account
// whose password nobody had proven bumps guests.auth_epoch; a session carrying an
// older epoch is signed out here, on its next request. Checked once per request,
// lazily (only guest requests pay the lookup), and an un-migrated column changes
// nothing — the pre-migration behaviour.
function guest_session_check(): void
{
    static $done = false;
    if ($done || empty($_SESSION['guest_id'])) {
        return;
    }
    $done = true;
    try {
        $q = db()->prepare('SELECT auth_epoch FROM guests WHERE id = ?');
        $q->execute([(int) $_SESSION['guest_id']]);
        $epoch = $q->fetchColumn();
        if ($epoch === false || (int) $epoch !== (int) ($_SESSION['guest_epoch'] ?? 0)) {
            unset($_SESSION['guest_id'], $_SESSION['guest_epoch']); // gone, or revoked
        }
    } catch (\Throwable $e) {
        // un-migrated: no epoch to compare
    }
}
// Stamp a freshly signed-in guest session with the account's current epoch.
function guest_session_begin(int $gid): void
{
    $_SESSION['guest_id'] = $gid;
    $_SESSION['guest_epoch'] = 0;
    try {
        $q = db()->prepare('SELECT auth_epoch FROM guests WHERE id = ?');
        $q->execute([$gid]);
        $_SESSION['guest_epoch'] = (int) $q->fetchColumn();
    } catch (\Throwable $e) {
    }
}
// HAS THIS ACCOUNT PROVEN ITS ADDRESS? Every guest endpoint that matches BOOKINGS
// by email asks this first: registering an email is not owning it, and the stays
// (dates, money, arrival details, the door code) belong to whoever owns the inbox.
// Un-migrated (no column) → true, the pre-migration behaviour.
function guest_email_proven(int $gid): bool
{
    try {
        $q = db()->prepare('SELECT email_verified_at FROM guests WHERE id = ?');
        $q->execute([$gid]);
        $v = $q->fetchColumn();
        return $v !== false && $v !== null;
    } catch (\Throwable $e) {
        return true;
    }
}
// HAS THIS SESSION BOOKED WITH US? The owner, or a guest whose PROVEN address
// has at least one booking (past or future). Gates the things-to-do list, which
// is for guests who have booked and nobody else. A failing query reads as no.
function viewer_has_booked(): bool
{
    if (!empty($_SESSION['admin_id'])) {
        return true;
    }
    $gid = (int) (current_guest_id() ?? 0);
    if ($gid <= 0 || !guest_email_proven($gid)) {
        return false;
    }
    try {
        $q = db()->prepare('SELECT b.id FROM bookings b JOIN guests g ON g.email = b.email WHERE g.id = ? LIMIT 1');
        $q->execute([$gid]);
        return $q->fetchColumn() !== false;
    } catch (\Throwable $e) {
        return false;
    }
}
function require_guest_proven(): void
{
    require_guest();
    if (!guest_email_proven((int) $_SESSION['guest_id'])) {
        json_out(['error' => "Please confirm your email first — open the sign-in link we sent you, and your stays will appear.", 'code' => 'email_unproven'], 403);
    }
}
// An arrival/departure time is HH:MM or the default. Free text from a form ends up
// in emails, the .ics and every screen — vetted once, at the write.
function clean_time($v, string $dflt): string
{
    $v = trim((string) $v);
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $v, $m)) {
        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2];
    }
    return $dflt;
}
function current_guest_id()
{
    guest_session_check();
    return $_SESSION['guest_id'] ?? null;
}
function require_guest()
{
    guest_session_check();
    if (empty($_SESSION['guest_id'])) {
        json_out(['error' => 'Please log in'], 401);
    }
}

// Declarative action router for the JSON endpoints — the PATTERN for new ones
// (customers.php is the exemplar; the legacy if-chains migrate opportunistically
// when touched). Each handler receives the decoded body and must json_out() its
// reply; an unknown/missing action is always a 400, so a typo'd client action
// can never fall through into later code.
//      route_actions(['directory' => fn($in) => ..., 'audit' => fn($in) => ...]);
function route_actions(array $map, $in = null)
{
    $in = $in ?? body();
    $action = (string) ($in['action'] ?? '');
    if (!isset($map[$action])) {
        json_out(['error' => 'Unknown action'], 400);
    }
    $map[$action]($in);
    json_out(['error' => 'Handler for "' . $action . '" returned without replying'], 500);
}

// A CLIENT'S ADDRESS AS A LIMIT COUNTS IT. An IPv6 subscriber holds a whole /64,
// and a phone moves through it every few minutes (RFC 4941 privacy addresses), so
// counting the exact address gave every few requests a fresh allowance. IPv6 is
// counted by its /64; IPv4 (and IPv4 written as IPv6) as it is.
function client_ip_key(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (strpos($ip, ':') === false) {
        return $ip;
    }
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) !== 16) {
        return $ip;
    }
    if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return (string) inet_ntop(substr($bin, 12));
    }
    return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
}

// ---- Generic per-IP rate limiter for public POSTs (anti-spam / anti-flood) ----
// Reuses the login_attempts ledger (ip, identifier, success, attempted_at). Records
// one row per call under $key; once $max rows exist for this IP+key within the
// window it replies 429 and exits. Resilient: if the table is missing (migration
// not run) it allows the request rather than ever hard-blocking a public action.
function rate_limit($key, $max = 8, $windowMin = 10)
{
    try {
        $ip = client_ip_key();
        $win = (int) $windowMin; // not user-controlled; safe to inline in INTERVAL
        $s = db()->prepare("SELECT COUNT(*) c FROM login_attempts
                            WHERE ip = ? AND identifier = ?
                              AND attempted_at > (NOW() - INTERVAL $win MINUTE)");
        $s->execute([$ip, $key]);
        if ((int) ($s->fetch() ?: ['c' => 0])['c'] >= $max) {
            json_out(['error' => 'Too many requests. Please wait a few minutes and try again.'], 429);
        }
        db()
            ->prepare('INSERT INTO login_attempts (ip, identifier, success) VALUES (?,?,0)')
            ->execute([$ip, $key]);
        if (random_int(1, 20) === 1) {
            db()->prepare('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)')->execute();
        }
    } catch (\Throwable $e) {
        /* table missing — don't block public actions */
    }
}

// The same per-address ceiling, answered as a yes or no instead of a refusal: for
// work that should quietly stop counting (an analytics record) rather than fail.
function rate_allow($key, $max = 8, $windowMin = 10): bool
{
    try {
        $ip = client_ip_key();
        $win = (int) $windowMin;
        $s = db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND identifier = ? AND attempted_at > (NOW() - INTERVAL $win MINUTE)");
        $s->execute([$ip, $key]);
        if ((int) $s->fetchColumn() >= $max) {
            return false;
        }
        db()->prepare('INSERT INTO login_attempts (ip, identifier, success) VALUES (?,?,0)')->execute([$ip, $key]);
    } catch (\Throwable $e) {
    }
    return true;
}
// The same ceiling counted by KEY alone, whatever address the requests come from:
// for a limit that belongs to an account (a signed-in guest's chat), where a new
// address must not buy a fresh allowance.
function rate_limit_key($key, $max = 8, $windowMin = 10)
{
    try {
        $win = (int) $windowMin;
        $s = db()->prepare("SELECT COUNT(*) c FROM login_attempts
                            WHERE identifier = ? AND attempted_at > (NOW() - INTERVAL $win MINUTE)");
        $s->execute([$key]);
        if ((int) ($s->fetch() ?: ['c' => 0])['c'] >= $max) {
            json_out(['error' => 'Too many requests. Please wait a few minutes and try again.'], 429);
        }
        db()
            ->prepare('INSERT INTO login_attempts (ip, identifier, success) VALUES (?,?,0)')
            ->execute([client_ip_key(), $key]);
    } catch (\Throwable $e) {
        /* table missing — don't block */
    }
}

// ---- Simple input sanitising ----
// A request field as the text it should be. An array or object where text was
// expected becomes '' rather than reaching a string function: `name: [...]` in a
// public waitlist, enquiry or login POST threw a TypeError, logged a server error
// and pushed the owner a "Site error detected". Numbers and booleans pass through
// as before (callers cast them).
// TEXT LONGER THAN ITS COLUMN IS REFUSED BY NAME. The database rejects an
// over-long value outright, so a postcode with its country added ("D02 X285
// Ireland", 16 characters for a 12-character column) reached the owner as
// "Something went wrong on our side", logged a server error and pushed a
// site-error alert. A writer lists its fields as key => [column width, the
// field's name in words]; the first one that does not fit answers 400.
function require_fits(array $in, array $limits)
{
    foreach ($limits as $key => [$max, $label]) {
        $v = $in[$key] ?? '';
        if (is_string($v) && mb_strlen(trim($v)) > $max) {
            json_out(['error' => $label . ' can be at most ' . $max . ' characters.', 'field' => $key], 400);
        }
    }
}
// Is this database error a missing table or column (migrations not yet run)?
// Every other failure is a real error and must not be reported as an install step.
function db_schema_missing(\Throwable $e): bool
{
    return $e instanceof PDOException && in_array((string) $e->getCode(), ['42S02', '42S22'], true);
}
// Did a write break a UNIQUE key (someone got there first)?
function db_duplicate(\Throwable $e): bool
{
    return $e instanceof PDOException && (string) $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
}
// When a sign-in names an account that doesn't exist (or one with no password),
// verify against a dummy hash anyway, so the answer takes the same time either way
// and timing can't tell which usernames and emails are registered. The dummy must
// cost what a real hash costs: a fixed cost-12 one beside cost-10 accounts (PHP
// 8.3's default) made an unknown name answer four times slower (83ms against
// 360ms, measured), the opposite of its purpose. One per bcrypt cost; the one
// PASSWORD_DEFAULT would make on this PHP is used.
const AUTH_DUMMY_HASHES = [
    10 => '$2y$10$39yIocBGW.lwpKRgoid/v.gO/sQpZXWJtZ0L.AjofbgCVZIa0vC4q',
    11 => '$2y$11$CgL510UWRF1V9L6v0oNaZus4kdHh2TMgvlrHoO0svaregSDyjwJri',
    12 => '$2y$12$WDD4ZB6ziRhdid7jE9qbXeuL/LLbyjCuC4SHKnKuY5yOTYhT3z2pC',
    13 => '$2y$13$WQWbzkvorN1FCjPCQ6H1iemYeETHUUqQ5JMkIhrdfdYKyR1KFR5yS',
];
function auth_dummy_hash(): string
{
    static $pick = null;
    if ($pick === null) {
        $pick = AUTH_DUMMY_HASHES[12];
        foreach (AUTH_DUMMY_HASHES as $h) {
            if (!password_needs_rehash($h, PASSWORD_DEFAULT)) {
                $pick = $h;
                break;
            }
        }
    }
    return $pick;
}
// The hash a sign-in should check: the account's own, or the dummy when there is
// no account or it has no password (code-only accounts answered instantly).
function auth_hash_for($row): string
{
    $h = is_array($row) ? (string) ($row['password_hash'] ?? '') : '';
    return $h !== '' ? $h : auth_dummy_hash();
}
// SIGNING OUT ENDS THE SESSION, not just the name on it. Clearing the user id left
// the same session carrying every other key (a reset window, a half-finished code,
// the CSRF token) into whoever signed in next on that device.
function session_end_signed_in()
{
    // This device leaves the Devices list with the sign-in. Its two-step trust
    // stays: logging out on your own phone is not losing it.
    if (!empty($_SESSION['admin_sess'])) {
        devices_end((int) $_SESSION['admin_sess'], 'logout');
    }
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_regenerate_id(true);
    }
}
// A field that must stay exactly as typed (a password): never trimmed, and
// anything other than text is ''. password_verify() on an array threw.
function field_text($v)
{
    return is_string($v) ? $v : (is_int($v) || is_float($v) ? (string) $v : '');
}
function clean($v)
{
    if (is_string($v)) {
        return trim($v);
    }
    return is_array($v) || is_object($v) ? '' : $v;
}

// ---- Shared business rules (single source of truth) ----
// Per-property occupancy caps. Used by the public enquiry validation (enquiries.php)
// AND served to the front end via rates.php, so the two can never disagree.
// $rows: the `properties` rows the caller has ALREADY fetched. rates.php's public
// payload selects the whole table two lines earlier and this queried it again for
// four columns of the same rows. Optional, so every other caller is unchanged;
// archived/unlisted are filtered in PHP so the SET is identical either way.
function occupancy_limits($rows = null)
{
    // The cottages themselves are the single source of truth, so this works for
    // however many the owner has added — not just the original three. Each live
    // property's caps come from its row (max_adults/max_children/max_total, added
    // by migration-accommodations.sql); a saved override in content('occupancy-<key>')
    // wins when present (back office → Preferences → cottage → House rules), so
    // existing owner edits are kept. Falls back to a fixed map for the original
    // three if the properties table / new columns aren't there yet.
    $limits = [];
    try {
        // Only live (non-archived) cottages constrain the public enquiry form.
        if (!is_array($rows)) {
            $rows = db()
                ->query('SELECT prop_key, max_adults, max_children, max_total FROM properties WHERE archived_at IS NULL AND unlisted = 0')
                ->fetchAll();
        } else {
            $rows = array_values(array_filter(
                $rows,
                fn($r) => ($r['archived_at'] ?? null) === null && (int) ($r['unlisted'] ?? 0) === 0,
            ));
        }
        foreach ($rows as $row) {
            $limits[$row['prop_key']] = [
                'maxAdults' => max(1, (int) ($row['max_adults'] ?? 2)),
                'maxChildren' => max(0, (int) ($row['max_children'] ?? 0)),
                'maxTotal' => max(1, (int) ($row['max_total'] ?? 2)),
            ];
        }
    } catch (\Throwable $e) {
        /* properties table / columns not migrated yet */
    }
    if (!$limits) {
        // Pre-migration fallback so the original three keep working unchanged.
        $limits = [
            '21a' => ['maxAdults' => 2, 'maxChildren' => 0, 'maxTotal' => 2],
            'jollyboat' => ['maxAdults' => 2, 'maxChildren' => 0, 'maxTotal' => 2],
            'pimpernel' => ['maxAdults' => 3, 'maxChildren' => 1, 'maxTotal' => 3],
        ];
    }
    try {
        // The memo carries the whole table when bootstrap warmed it, so the
        // LIKE is answered from memory rather than a fifth round trip.
        $memo = $GLOBALS['__content_all'] ?? null;
        if (is_array($memo)) {
            $rows = [];
            foreach ($memo as $mk => $mv) {
                if (strpos((string) $mk, 'occupancy-') === 0) {
                    $rows[] = ['item_key' => $mk, 'item_value' => $mv];
                }
            }
        } else {
            $rows = db()->query("SELECT item_key, item_value FROM content WHERE item_key LIKE 'occupancy-%'")->fetchAll();
        }
        foreach ($rows as $row) {
            $key = substr($row['item_key'], strlen('occupancy-'));
            if (!isset($limits[$key])) {
                continue;
            } // ignore overrides for archived/unknown cottages
            $v = json_decode($row['item_value'], true);
            if (is_array($v) && isset($v['maxAdults'], $v['maxChildren'], $v['maxTotal'])) {
                $limits[$key] = [
                    'maxAdults' => max(1, (int) $v['maxAdults']),
                    'maxChildren' => max(0, (int) $v['maxChildren']),
                    'maxTotal' => max(1, (int) $v['maxTotal']),
                ];
            }
        }
    } catch (\Throwable $e) {
        /* content table unavailable — fall back to defaults */
    }
    return $limits;
}

// A cottage's colour is only ever a #RRGGBB code. It is painted into style
// attributes (the timeline, the booking sheet, the stay dot in every email) and
// into the stylesheet app.js generates for the public site, so a quote or a brace
// in it breaks out of all of them. rates.php refuses one at the write; the two
// reads below replace an old bad value rather than serve it.
function prop_accent_ok($v): bool
{
    return is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) === 1;
}

// The content keys that hold a photo the site prints into its pages: the cottage
// galleries, the home cards, the hero and the host's photo (NB `site-logo` is the
// site's NAME, a text key). The pages
// put them inside url('…') in style attributes, so a stored quote or bracket
// broke out of the attribute; app.js encodes at every sink (chbCssUrl), and this
// refuses one at the write. An upload is always `uploads/<name>`.
function content_image_key($key): bool
{
    $k = (string) $key;
    return in_array($k, ['hero-bg', 'host-photo'], true)
        || preg_match('/^(images-[a-z0-9_]+|card\d+-img|card-img-[a-z0-9_]+)$/', $k) === 1;
}
function content_image_url_ok($u): bool
{
    if (!is_string($u) || strlen($u) > 600) {
        return false;
    }
    return $u === ''
        || preg_match('#^[A-Za-z0-9_][A-Za-z0-9/_.-]*\.(?:jpe?g|png|webp|gif|avif|svg)$#i', $u) === 1
        || preg_match('#^https://[A-Za-z0-9._~:/?\#\[\]@!$&*+,;=%-]+$#', $u) === 1;
}
// A whole value for a photo key: one link, or (a gallery) a list of them.
function content_image_value_ok($key, $v): bool
{
    if ($v === null) {
        return true;
    }
    if (preg_match('/^images-/', (string) $key)) {
        if (!is_array($v) || count($v) > 60 || !array_is_list($v)) {
            return false;
        }
        foreach ($v as $u) {
            if (!is_string($u) || $u === '' || !content_image_url_ok($u)) {
                return false;
            }
        }
        return true;
    }
    return content_image_url_ok($v);
}

// Per-cottage display info (name, accent colour, URL slug) for emails/crons, so
// they label/colour/link correctly for ANY cottage the owner has added — not just
// the original three. Reads the property row; falls back to a fixed map (and finally
// to the key itself) so it never breaks pre-migration.
function prop_display($key)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (db()->query('SELECT prop_key, name, accent, slug FROM properties')->fetchAll() as $r) {
                $cache[$r['prop_key']] = [
                    'name' => $r['name'] ?: $r['prop_key'],
                    'accent' => prop_accent_ok($r['accent']) ? $r['accent'] : '#8FB3C7',
                    'slug' => $r['slug'] ?: $r['prop_key'],
                ];
            }
        } catch (\Throwable $e) {
            /* table/columns missing — use the fallback below */
        }
    }
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $fallback = [
        '21a' => ['name' => '21A Westgate', 'accent' => '#42A5F5', 'slug' => '21a-westgate'],
        'jollyboat' => ['name' => 'Jollyboat', 'accent' => '#43A047', 'slug' => 'jollyboat'],
        'pimpernel' => ['name' => 'Pimpernel', 'accent' => '#9C27B0', 'slug' => 'pimpernel'],
    ];
    return $fallback[$key] ?? ['name' => $key, 'accent' => '#8FB3C7', 'slug' => $key];
}

// Is this cottage archived (removed from the site)? The public enquiry form
// already rejects archived cottages; the booking-creation paths (manual add,
// enquiry approval) must too — get_rate() alone happily returns a rate for one.
// Tolerates the pre-migration schema (no column → not archived).
function prop_is_archived($propKey)
{
    try {
        $s = db()->prepare('SELECT archived_at FROM properties WHERE prop_key = ?');
        $s->execute([$propKey]);
        $row = $s->fetch();
        return $row && !empty($row['archived_at']);
    } catch (\Throwable $e) {
        return false;
    }
}

// Can a guest still be SENT to this cottage's page? Not archived and not
// unlisted — cottage.php 404s both, so a marketing email linking there leads
// nowhere. Pre-migration (no unlisted column) falls back to the archive test.
function prop_is_marketable($propKey)
{
    try {
        $s = db()->prepare('SELECT archived_at, unlisted FROM properties WHERE prop_key = ?');
        $s->execute([$propKey]);
        $row = $s->fetch();
        return !$row || (empty($row['archived_at']) && empty($row['unlisted']));
    } catch (\Throwable $e) {
        return !prop_is_archived($propKey);
    }
}

// THE GUEST REGISTER FOLLOWS ITS STAY. Its retention date was fixed at submission
// (checkout + 12 months), so a stay moved later was purged under a year after the
// real stay, and a cancelled one kept a party's passport numbers for a year after
// a stay that never happened. Moved: re-dated from the new checkout. Gone: deleted,
// unless the stay had begun (then someone stayed, and the record is kept for its year).
function guest_register_follow($bookingId, $checkIn, $checkOut, $gone)
{
    try {
        if (!$gone) {
            db()->prepare('UPDATE guest_registrations SET expires_at = DATE_ADD(?, INTERVAL 12 MONTH) WHERE booking_id = ?')->execute([$checkOut, (int) $bookingId]);
        } elseif ((string) $checkIn !== '' && (string) $checkIn <= date('Y-m-d')) {
            $end = min((string) $checkOut, date('Y-m-d')); // London's today, not the database's
            db()->prepare('UPDATE guest_registrations SET expires_at = DATE_ADD(?, INTERVAL 12 MONTH) WHERE booking_id = ?')->execute([$end, (int) $bookingId]);
        } else {
            db()->prepare('DELETE FROM guest_registrations WHERE booking_id = ?')->execute([(int) $bookingId]);
        }
    } catch (\Throwable $e) {
        // Pre-migration (no register table): nothing to follow. Anything else is
        // reported, not thrown: the booking change it follows has already happened.
        if (!db_schema_missing($e)) {
            log_activity('booking', 'register.follow_failed', 'The guest register could not follow booking #' . (int) $bookingId, ['severity' => 'warn', 'entity' => 'booking', 'entity_id' => (int) $bookingId]);
        }
    }
}

// True if the whole value IS a UK postcode (used for the dedicated postcode field).
// 'YYYY-MM-DD' → 'DD/MM/YYYY' — the UK display format used wherever a date
// reaches a guest or the owner (screens, emails, invoices). Storage stays ISO.
function uk_date($iso)
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $iso, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : (string) $iso;
}
// First name only, for email SALUTATIONS ("Hi John," not "Hi John Smith,").
// Falls back to $fallback when there's no name to greet.
function first_name($full, $fallback = '')
{
    $full = trim((string) $full);
    if ($full === '') {
        return $fallback;
    }
    $parts = preg_split('/\s+/', $full);
    return isset($parts[0]) && $parts[0] !== '' ? $parts[0] : $fallback;
}
function uk_postcode_valid($s)
{
    return (bool) preg_match('/^[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}$/i', trim((string) $s));
}

// Does a domain have somewhere to deliver mail? True if it has an MX record
// (or, as a fallback, an A/AAAA record — RFC 5321 implicit MX). Cached per
// request. A "@ntl-world.com"-style dead domain returns false here.
function domain_accepts_mail($domain)
{
    static $cache = [];
    $domain = strtolower(trim((string) $domain));
    if ($domain === '') {
        return false;
    }
    if (array_key_exists($domain, $cache)) {
        return $cache[$domain];
    }
    $ok = false;
    if (function_exists('checkdnsrr')) {
        $ok = @checkdnsrr($domain, 'MX') || @checkdnsrr($domain, 'A') || @checkdnsrr($domain, 'AAAA');
    }
    return $cache[$domain] = $ok;
}

// Is the resolver even reachable? If a lookup for a domain we KNOW is live
// fails, DNS is broken/unavailable here — so deliverability checks must
// fail-open rather than cry wolf on every address. Cached per request.
function dns_resolver_working()
{
    static $w = null;
    if ($w === null) {
        $w = function_exists('checkdnsrr') ? (@checkdnsrr('gmail.com', 'MX') ?: false) : false;
    }
    return $w;
}

// "Smart" email check used before saving/sending to a recipient. Returns:
//   ['ok' => true]                                       deliverable (or DNS unavailable → fail-open)
//   ['ok' => false, 'reason' => 'format']                not a valid address shape
//   ['ok' => false, 'reason' => 'no_mail',
//    'suggest' => 'jo@ntlworld.com'|null]                domain has no mail server; suggest is a
//                                                         near-miss domain that DOES, if one is found
// Fails OPEN when the resolver is down so a flaky host never blocks real sends.
function email_deliverability($email)
{
    $email = trim((string) $email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'reason' => 'format'];
    }
    $at = strrpos($email, '@');
    $local = substr($email, 0, $at);
    $domain = strtolower(substr($email, $at + 1));

    // Disposable / throwaway addresses are technically deliverable but useless
    // for a booking (the guest can't be reached later). Flag them regardless of
    // MX. Checked BEFORE the MX short-circuit because these domains DO accept mail.
    if (is_disposable_email_domain($domain)) {
        return ['ok' => false, 'reason' => 'disposable', 'suggest' => null];
    }

    // Known misspellings of the big providers. These fire EVEN when the typo
    // domain resolves — many (gmial.com, hotmial.co.uk, yahooo.com, iclould.com)
    // are registered typosquatters WITH mail servers, so a guest's mail silently
    // lands there instead of their real inbox. A pure MX check can't catch that;
    // this curated map can. Only unambiguous misspellings of major providers.
    $known = [
        'gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gmal.com' => 'gmail.com',
        'gnail.com' => 'gmail.com', 'gmail.co' => 'gmail.com', 'gmail.con' => 'gmail.com',
        'gmail.cm' => 'gmail.com', 'googlemail.co' => 'googlemail.com',
        'hotmial.com' => 'hotmail.com', 'hotmal.com' => 'hotmail.com', 'hotmai.com' => 'hotmail.com',
        'hotmail.con' => 'hotmail.com', 'hotmial.co.uk' => 'hotmail.co.uk', 'hotmai.co.uk' => 'hotmail.co.uk',
        'yahooo.com' => 'yahoo.com', 'yaho.com' => 'yahoo.com', 'yahoo.con' => 'yahoo.com',
        'yahooo.co.uk' => 'yahoo.co.uk', 'yaho.co.uk' => 'yahoo.co.uk',
        'iclould.com' => 'icloud.com', 'iclod.com' => 'icloud.com', 'icloud.con' => 'icloud.com',
        'icloud.co' => 'icloud.com', 'outlok.com' => 'outlook.com', 'outllok.com' => 'outlook.com',
        'outlook.con' => 'outlook.com', 'ntl-world.com' => 'ntlworld.com', 'ntlwrld.com' => 'ntlworld.com',
        'ntlworld.co' => 'ntlworld.com', 'btinternet.co' => 'btinternet.com', 'btintenet.com' => 'btinternet.com',
        'sky.co' => 'sky.com', 'live.co' => 'live.com',
    ];
    if (isset($known[$domain])) {
        $corr = $known[$domain];
        // Offer it if we can't check DNS (high-confidence map) or the correction resolves.
        if (!dns_resolver_working() || domain_accepts_mail($corr)) {
            return ['ok' => false, 'reason' => 'typo', 'suggest' => $local . '@' . $corr];
        }
    }

    if (!dns_resolver_working()) {
        return ['ok' => true]; // can't check reliably — don't false-alarm
    }
    if (domain_accepts_mail($domain)) {
        return ['ok' => true];
    }

    // No mail server for this domain — almost always a typo. Build correction
    // candidates and suggest the first that CAN actually receive mail (only a
    // resolving candidate is ever offered, so a real address is never nagged).
    $candidates = [];
    if (strpos($domain, '-') !== false) {
        $candidates[] = str_replace('-', '', $domain); // ntl-world.com → ntlworld.com
    }
    // Bare TLD typos (.con/.cmo/.co → .com; .cok → .co.uk handled via fuzzy list).
    $candidates[] = preg_replace('/\.(con|cmo|comm|cim|vom|som)$/', '.com', $domain);
    $candidates[] = preg_replace('/\.co$/', '.com', $domain);

    // Fuzzy match against the domains guests actually use: if the typo is within
    // a small edit distance of a known provider, offer that provider. This
    // generalises far beyond a fixed typo table (gmial/gmai/gmal/gnail/gmail.con
    // … all collapse to gmail.com; iclould→icloud, ntlwrld→ntlworld, etc.).
    $common = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'outlook.co.uk', 'hotmail.com',
        'hotmail.co.uk', 'live.com', 'live.co.uk', 'msn.com', 'yahoo.com', 'yahoo.co.uk',
        'ymail.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'btinternet.com',
        'ntlworld.com', 'virginmedia.com', 'sky.com', 'talktalk.net', 'protonmail.com',
        'proton.me', 'gmx.com', 'gmx.co.uk',
    ];
    foreach ($common as $c) {
        if ($c === $domain) {
            continue;
        }
        // Distance scaled to length: allow 1 edit for short domains, 2 for longer.
        $max = strlen($c) >= 10 ? 2 : 1;
        if (levenshtein($domain, $c) <= $max) {
            $candidates[] = $c;
        }
    }

    $suggest = null;
    foreach (array_values(array_unique($candidates)) as $cand) {
        if ($cand !== '' && $cand !== $domain && domain_accepts_mail($cand)) {
            $suggest = $local . '@' . $cand;
            break;
        }
    }
    return ['ok' => false, 'reason' => 'no_mail', 'suggest' => $suggest];
}

// Known disposable / temporary-inbox providers. Not exhaustive (it can't be),
// but it catches the ones people actually reach for. Match the exact domain or
// any subdomain of it.
function is_disposable_email_domain($domain)
{
    static $set = null;
    if ($set === null) {
        $set = array_flip([
            'mailinator.com', 'guerrillamail.com', 'guerrillamail.info', 'sharklasers.com',
            '10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org',
            'tempmailo.com', 'throwawaymail.com', 'yopmail.com', 'getnada.com', 'nada.email',
            'dispostable.com', 'trashmail.com', 'maildrop.cc', 'mailnesia.com', 'fakeinbox.com',
            'mintemail.com', 'mohmal.com', 'emailondeck.com', 'spamgourmet.com', 'mailcatch.com',
            'moakt.com', 'tempinbox.com', 'burnermail.io', 'inboxbear.com', 'harakirimail.com',
        ]);
    }
    $domain = strtolower(trim((string) $domain));
    if (isset($set[$domain])) {
        return true;
    }
    // A subdomain of a listed provider (e.g. foo.guerrillamail.com) also counts.
    foreach (array_keys($set) as $d) {
        if (substr($domain, -(strlen($d) + 1)) === '.' . $d) {
            return true;
        }
    }
    return false;
}

// ---- At-rest encryption for secrets-like values (AES-256-GCM) ----
// Used for content values that contain secrets (arrival info with key-safe
// codes, private iCal feed URLs). Key is derived from APP_SECRET.
// Format: "enc1:" + base64( 12-byte IV | 16-byte auth tag | ciphertext ).
// decrypt_value() passes legacy plaintext through unchanged, so existing
// rows keep working and become encrypted the next time they are saved.
function enc_key()
{
    return hash('sha256', APP_SECRET . '|at-rest-v1', true);
}
function encrypt_value($plain)
{
    if (!is_string($plain)) {
        return $plain;
    }
    try {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            return $plain;
        } // openssl unavailable — store as-is
        return 'enc1:' . base64_encode($iv . $tag . $ct);
    } catch (\Throwable $e) {
        return $plain;
    }
}
function decrypt_value($stored)
{
    if (!is_string($stored) || strpos($stored, 'enc1:') !== 0) {
        return $stored;
    } // legacy plaintext
    try {
        $raw = base64_decode(substr($stored, 5), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $pt = openssl_decrypt($ct, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $pt === false ? '' : $pt;
    } catch (\Throwable $e) {
        return '';
    }
}
// Content keys whose values are encrypted at rest.
function is_private_content_key($key)
{
    // The passphrase the weekly backup is encrypted under (backup-crypt.php).
    // PRIVATE, and the decrypt-failure trade that kept bacs-details plaintext
    // does not apply: an unreadable value here means the dump is NOT ATTACHED,
    // which is the safe outcome — never a plaintext database in an inbox.
    return $key === 'backup-passphrase' ||
        strpos($key, 'ical-feeds-') === 0 ||
        strpos($key, 'arrival-') === 0 ||
        strpos($key, 'apikey-') === 0 ||
        strpos($key, 'welcome-') === 0 ||
        // The owner's private per-cottage operations card (key-safe code,
        // stopcock, boiler, cleaner's number — Manage → cottage → Private
        // notes). PRIVATE like arrival-, not internal like bacs-details: it
        // holds codes that physically open the cottages and is never printed
        // into an email, so the decrypt-failure trade that kept bacs-details
        // plaintext (garbage in a guest's inbox) doesn't apply — a failed
        // decrypt here renders an empty owner-side field, which is retypable.
        strpos($key, 'ops-') === 0 ||
        // The key safe keeper's per-cottage record (keysafe.php): the current
        // code, which booking it was set for, and the rotation history. Same
        // reasoning as ops- — these open the cottages — and its one guest
        // surface (my-bookings.php's door-code reveal) degrades to "no code"
        // on a failed decrypt via keysafe_read, never to garbage.
        strpos($key, 'keysafe-') === 0 ||
        // The Monzo Business live link (monzo-sync.php): the owner's developer
        // client secret and the access + refresh tokens that read their business
        // bank account. Encrypted at rest; a failed decrypt reads as "not
        // connected", which the owner fixes by connecting again.
        $key === 'monzo-client' || $key === 'monzo-auth';
}

// Operational/internal content keys: written by server code (never the content
// editor), and several carry owner-only data — owner IP + browser
// (admin-last-login-fp), the last email correspondent (mailbox-poll), the
// deployment fingerprint (config-fingerprint), alert recipients (notify-emails),
// cron/digest watermarks, and the owner-only away-reply + 2FA toggles. The public
// GET in content.php must never return these; admin sessions still get them (the
// Settings UI reads chat-away-*/admin-2fa-enabled from siteContent).
function is_internal_content_key($key)
{
    if (strpos($key, 'chat-away-') === 0) {
        return true;
    }
    if ($key === 'pricing-limits' || $key === 'pricing-smart-off' || $key === 'pricing-changeover' || $key === 'pricing-hidden') {
        return true; // the owner's smart-pricing switch and suggestion limits (Manage →
                     // Pricing) — an operating decision about their own prices
    }
    if ($key === 'mail-sent-days') {
        return true; // Status → Email's per-day sent count (mailer.php) — the
                     // owner's own mail volume, never public
    }
    if ($key === 'reply-dated-since') {
        return true; // the day reply-by-email tokens began carrying their week
                     // (migration-145, msg_reply_dated_since_day) — server-only
    }
    if ($key === 'cron-auth') {
        return true; // when the scheduler last used the master key and the job key
                     // (cron_auth_note) — server-only
    }
    if ($key === 'payload-memo') {
        return true; // the owner payload's fingerprint and the hash it produced
                     // (payload_memo_put) — server-only
    }
    if (strpos($key, 'stamp-') === 0 || $key === 'reviews-memo') {
        return true; // a table's change stamp (stamps-lib.php) and the review figures kept
                     // beside the stamps they were made from (reviews.php) — server-only
    }
    if ($key === 'monzo-link') {
        return true; // the Monzo Business live link's state (monzo-sync.php): which
                     // account, when it last synced, the balance — never public.
                     // Its token and the developer client are PRIVATE (below).
    }
    if ($key === 'money-split') {
        return true; // whose money is whose (split.php): who holds the account, who
                     // hosts each cottage and the names they're paid as — never public
    }
    if ($key === 'bank-statements') {
        return true; // whether the business bank's statements are on, the monthly
                     // reminder, and the month it last went (statements.php) — the
                     // owner's own banking routine; never public
    }
    if ($key === 'search-watchers') {
        return true; // the owner's standing queries (watchers-lib.php) — their own
                     // reminders, naming cottages and dates; never public
    }
    if ($key === 'email-templates') {
        return true; // the owner's saved replies (admin.js reply library) — their
                     // own wording + which buttons each carries; never public
    }
    if ($key === 'arrival-review') {
        return true; // whether the arrival email waits for the owner to read and
                     // send it (pre-arrival.php). An operating decision about
                     // their own workflow — a guest has no business reading it
    }
    if ($key === 'thankyou-email') {
        return true; // whether the day-after-checkout thank-you goes (pre-arrival.php).
                     // An operating decision about their own follow-ups — a guest has
                     // no business reading it. Default OFF.
    }
    // The removed AI chat and Mac assistant kept these. Nothing writes them any more,
    // but rows already stored hold the owner's chat words and machinery, so they stay
    // classified and never reach the public content GET.
    if (in_array($key, ['night-warm-until', 'mac-chat', 'mac-chat-memory', 'chat-handoff', 'mac-chat-imports', 'mac-chat-sum', 'nightshift-latest-build', 'nightshift-app-url', 'night-shift'], true)) {
        return true;
    }
    if ($key === 'search-pins') {
        return true; // the owner's pinned landing questions (chbPinAdd) — their own
                     // phrasing about money and guests; never public
    }
    if ($key === 'plan-presets') {
        return true; // the owner's saved payment plans (chbPlanPresets) — their own
                     // commercial terms; never public
    }
    if ($key === 'instalment-floor-months') {
        return true; // the owner's floor under the monthly-instalment offer
                     // (instalment_floor_months) — a commercial term like
                     // plan-presets; the guest only ever sees its consequence
                     // (the offer pay.php derives), never the setting
    }
    if ($key === 'activity-seen') {
        return true; // the owner's "Seen it" record on the Activity log (activity_log ids)
    }
    if ($key === 'inbox-state') {
        return true; // the Inbox's own record (ibState): who is done, reminders, linked
                     // addresses — names guests by email; rides the admin boot payload
    }
    if ($key === 'duty-dismissed') {
        return true; // which Needs-you rows the owner has swiped away (chbDutyDismiss) —
                     // names guests and bookings by id; rides the admin boot payload
                     // (admin-bootstrap.php), never the public content GET
    }
    if ($key === 'search-undo') {
        return true; // the owner's reversible changes (chbUndoPush) — their own
                     // history, naming cottages and rates; never public
    }
    if ($key === 'sweep-balance') {
        return true; // what the owner's bank account held, and when they said so
                     // (payouts_balance_estimate rolls it forward). Their money;
                     // never on the anonymous content GET.
    }
    if ($key === 'sweep-moved') {
        return true; // which charges the owner has already transferred out of the
                     // bank. There is no bank feed, so this is the only record of
                     // it — their money movements; never on the public content GET.
    }
    if ($key === 'sweep-landed') {
        return true; // card payments the owner says ARE in their bank where Square's
                     // payout data is silent. Their money; never on the public GET.
    }
    if ($key === 'square-location') {
        return true; // which Square location the money screens read — back office only
    }
    if ($key === 'square-bank') {
        return true; // linked-bank-account cache: the owner's banking, never public
    }
    if ($key === 'square-payouts') {
        return true; // the cached Square payout ledger (payouts-lib.php) — what has
                     // reached the owner's bank and when. Machinery, and it names
                     // real money movements; never on the public content GET.
    }
    if ($key === 'weather-cache') {
        return true; // the cached Blakeney forecast (weather-data.php) — machinery,
                     // not content; weather.php serves the data itself publicly
    }
    if ($key === 'sms-enabled' || $key === 'sms-from') {
        return true; // Manage → Text messages: the Twilio on/off switch and the
                     // sender number. Owner-only configuration — the guest form
                     // learns whether SMS is available from a DERIVED boolean on
                     // the rates payload, never from these. (The SID and auth
                     // token are `apikey-` keys, so they are PRIVATE and
                     // encrypted at rest rather than merely internal.)
    }
    if ($key === 'notify-prefs') {
        return true; // which alerts may buzz the owner's devices, and their quiet
                     // hours. Owner-only settings, and the quiet window says when
                     // they are asleep — never on the anonymous content GET.
    }
    if ($key === 'bacs-details') {
        return true; // the owner's bank details for guests paying by transfer
                     // (payment_rail). INTERNAL, not private/encrypted-at-rest, on
                     // purpose: the value is printed verbatim into guest emails, so
                     // it is not a secret from the people who receive it — what
                     // matters is that it never rides the ANONYMOUS content GET.
                     // Encrypting it would add a failure mode with a worse outcome
                     // than the leak it guards (an unreadable value silently becomes
                     // garbage bank details in a guest's inbox).
    }
    if (strpos($key, 'ical-status-') === 0) {
        return true; // per-cottage feed sync health (ical-import.php) — owner-only
    }
    // A GUEST'S OWN PUSH TEXT. webpush.php stashes each guest's latest notification
    // under guest-ping-<id> so the service worker can fetch it; the key matched
    // neither classifier, so content_public_payload served every one of them to any
    // anonymous visitor — "Booking confirmed 🎉" with the cottage and exact dates,
    // "tap to pay your balance of £301.27", "We've received £225.00". Its exact
    // sibling `owner-ping` was already listed below; this is the same fact about
    // the other party. test-content-keys only scans LITERAL keys, so a key built by
    // concatenation could never have been caught by it.
    if (strpos($key, 'guest-ping-') === 0) {
        return true;
    }
    return in_array($key, [
        'notify-emails',
        'admin-2fa-enabled',
        'admin-last-login-fp',
        'mailbox-poll',
        'config-fingerprint',
        'anniv-sent',
        'cron-last-run',
        'cron-watchdog-seen',
        'cron-alert-sent',
        'email-optout',
        'owner-digest-last',
        'analytics-digest-last',
        'backup-last-week',
        'conflict-audit-state',
        'uptime-history',
        'error-alert-last',
        'self-repair-state',
        // The search assistant's cross-device learning (admin.js chbAssistSync*):
        // owner-taught phrasings, suppressed phrasings and the dead-end query
        // list. Owner-behaviour data — never exposed to public visitors.
        'nlu-learned',
        'nlu-suppressed',
        'search-misses',
        // The canonical-question menu the client's answer engine can compute
        // (chbCanonList) — synced so the overnight teach job and the intent
        // ask both choose from the site's OWN questions, never invented ones.
        'search-canon',
        // Guest questions the on-device FAQ assistant couldn't answer
        // (guest-faq.php) — owner-only, surfaced on the Search learning page so
        // the recurring ones can become instant answers.
        'guest-faq-misses',
        // The Square webhook subscription id the app self-provisioned (square-
        // setup.php) — operational, not secret, but owner-only (the signing key
        // itself is the encrypted 'apikey-square-webhook', never exposed).
        'square-webhook-sub-id',
        // The exact notification_url registered with Square — the string
        // square-webhook.php verifies signatures against, so it must be the one
        // Square holds, not one reconstructed per-request. Operational config.
        'square-webhook-url',
        // Found by test-content-keys.php's classification gate — all three were
        // written by server code but missing here, so the public content GET
        // served them to any visitor. owner-ping is the worst: it holds the
        // owner's LATEST push notification (title/body can carry guest names
        // and amounts) between webpush.php's set and the service worker's take.
        'owner-ping',
        'mailbox-seen', // IMAP UID watermark (mailbox.php)
        // Customer emails the poll has seen but the owner has not opened — the
        // sender's name and subject line, so never on the anonymous GET.
        'mailbox-new',
        // The staging site's Test centre (removed 30/10/2026) wrote these; rows already
        // stored still hold ids and the owner's email, so they stay off the public GET.
        'testcentre-seeded',
        'testcentre-staged',
        'testcentre-guest',
    ], true);
}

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

// The backup scheduler and the runner must agree on the same UTC day as
// uptime-history. Read directly under the runner's lock. A failed read must
// never be confused with a fresh installation that has no heartbeat yet.
function cron_completed_today(): bool
{
    $raw = db()->query("SELECT item_value FROM content WHERE item_key = 'cron-last-run'")->fetchColumn();
    if ($raw === false) {
        return false;
    }
    $last = json_decode((string) $raw, true);
    $stamp = is_string($last) ? strtotime($last) : false;
    if ($stamp === false || $stamp > time()) {
        throw new RuntimeException('Invalid daily automation heartbeat');
    }
    return gmdate('Y-m-d', $stamp) === gmdate('Y-m-d');
}

// Dead-man's-switch for the daily cron. The dashboard banner only shows when the
// owner opens the back office; this pushes them an alert even while they're away.
// It can't run from cron (cron being dead is the thing we're detecting), so it
// piggybacks on ordinary PUBLIC traffic — throttled to one real check per 6h, so
// it costs a single content read on almost every call. Fires at most once/24h.
function cron_watchdog_maybe_alert()
{
    try {
        $seen = content_value('cron-watchdog-seen');
        if ($seen !== '' && strtotime($seen) !== false && time() - strtotime($seen) < 6 * 3600) {
            return; // checked recently — stay cheap
        }
        content_set_scalar('cron-watchdog-seen', gmdate('c'));

        $last = content_value('cron-last-run');
        if ($last === '' || strtotime($last) === false) {
            return; // never run yet (fresh install / pre-heartbeat) — don't cry wolf
        }
        $ageHours = (time() - strtotime($last)) / 3600;
        if ($ageHours <= 36) {
            return; // healthy (a daily job should reappear within ~26h)
        }
        $alerted = content_value('cron-alert-sent');
        if ($alerted !== '' && strtotime($alerted) !== false && time() - strtotime($alerted) < 24 * 3600) {
            return; // already nudged in the last day
        }
        require_once __DIR__ . '/webpush.php';
        alert_owner(
            'Automation stopped',
            'Your daily automation hasn’t run in ' . round($ageHours) . 'h — pre-arrival emails, balance chasers, calendar sync and backups are paused. Check the scheduled task at your host points at cron.php.',
        );
        content_set_scalar('cron-alert-sent', gmdate('c'));
        log_activity('system', 'cron.watchdog', 'Daily automation has not run in ' . round($ageHours) . 'h — owner alerted', [
            'severity' => 'warn',
            'entity' => 'cron',
            'actor' => 'system',
        ]);
    } catch (\Throwable $e) {
        // Watchdog is best-effort — never let it disturb the page that triggered it.
    }
}

// Record one line in the back-office activity log (audit trail of owner/admin
// actions + site changes). Best-effort and fully guarded: the log is a
// convenience, so a missing table or a write error must NEVER break the action
// being logged. $opts may carry actor / prop_key / entity / entity_id / meta
// (array) / severity ('info' | 'warn' | 'action'). Read by activity-log.php.
// ONE PLACE THAT RECORDS WHETHER A GUEST EMAIL WENT. The refund and
// deposit-return endpoints mail the guest best-effort and hand the outcome to the
// client — but nothing was written to the log, so the hub's Emails fold (which reads
// comms rows) carried no trace of the one email that explains a refund, and the owner
// could not tell later whether it had gone. `$result` is the mailer's own
// ['ok'=>bool,'error'=>string] or null when there was no address to send to.
// A FAILURE is logged as a WARN so it reaches Needs attention; not sending because
// there is no email on file is a fact, not a fault.
function log_comms_outcome($action, $label, $result, $bookingId, $propKey = '')
{
    $opts = ['prop_key' => (string) $propKey, 'entity' => 'booking', 'entity_id' => (string) $bookingId];
    if ($result === null) {
        log_activity('comms', $action, $label . ' not sent — no email address on file', $opts);
        return;
    }
    if (!empty($result['ok'])) {
        log_activity('comms', $action, $label . ' sent', $opts);
        return;
    }
    $why = isset($result['error']) ? (string) $result['error'] : 'unknown error';
    log_activity('comms', $action, $label . ' FAILED to send — ' . $why, $opts + ['severity' => 'warn']);
}
function log_activity($category, $action, $summary, $opts = [])
{
    try {
        $actor = isset($opts['actor']) && $opts['actor'] !== ''
            ? (string) $opts['actor']
            : (!empty($_SESSION['admin_id'])
                ? 'admin:' . (int) $_SESSION['admin_id'] // who did it; admin_actor_label() names them
                : (!empty($_SESSION['guest_id'])
                    ? 'guest:' . (int) $_SESSION['guest_id']
                    : (defined('CHB_CRON') && CHB_CRON
                        ? 'cron'
                        : 'system')));
        $sevIn = $opts['severity'] ?? 'info';
        $sev = in_array($sevIn, ['info', 'warn', 'action'], true) ? $sevIn : 'info';
        $vals = [
            mb_substr((string) $actor, 0, 120),
            mb_substr((string) $category, 0, 32),
            mb_substr((string) $action, 0, 64),
            mb_substr((string) $summary, 0, 255),
            isset($opts['prop_key']) && $opts['prop_key'] !== '' ? mb_substr((string) $opts['prop_key'], 0, 40) : null,
            isset($opts['entity']) && $opts['entity'] !== '' ? mb_substr((string) $opts['entity'], 0, 40) : null,
            isset($opts['entity_id']) && $opts['entity_id'] !== '' ? mb_substr((string) $opts['entity_id'], 0, 64) : null,
            isset($opts['meta']) ? mb_substr((string) json_encode($opts['meta']), 0, 4000) : null,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        // The insert stamps itself (stamps-lib.php): by entity, so the email log hears
        // "same" past a day of other actions being logged.
        try {
            db()
                ->prepare(
                    CHB_STAMP_SELF . ' INSERT INTO activity_log (actor, category, action, summary, prop_key, entity, entity_id, meta, ip, severity)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
                )
                ->execute([...$vals, $sev]);
        } catch (\Throwable $eSev) {
            // severity column not migrated yet — record without it so logging still works.
            db()
                ->prepare(
                    CHB_STAMP_SELF . ' INSERT INTO activity_log (actor, category, action, summary, prop_key, entity, entity_id, meta, ip)
                     VALUES (?,?,?,?,?,?,?,?,?)',
                )
                ->execute($vals);
        }
        $pdo = db();
        if ($vals[5] !== null && in_array($vals[5], CHB_STAMPED_ENTITIES, true) && $pdo instanceof ChbPDO) {
            $pdo->chbTouch(['activity_log.' . $vals[5]]);
        }
    } catch (\Throwable $e) {
    }
}

// Token for a property's iCal export feed: unguessable, needs no login, derived
// one-way from APP_SECRET so nothing secret leaks. Shared by ical-export.php
// (validates it) and ical-import.php (builds the ready-made feed URL).
function ical_token($propKey)
{
    return substr(hash_hmac('sha256', 'ical:' . $propKey, APP_SECRET), 0, 24);
}

// ---- Reply-by-email: signed thread tokens ----
// A guest-message notification email carries this token in its Reply-To
// plus-address + Message-ID, so a reply the owner sends can be matched back to
// the exact conversation (inbound-mail.php verifies it). One-way HMAC — a
// forged token can't select an arbitrary thread.
// TWO AUDIENCES, TWO TOKENS. The owner's notification carries an OWNER token
// ("<id>x<mac>"); an email to the GUEST carries a GUEST token ("<id>y<mac>",
// its own HMAC label). Only an owner token may route a reply as the OWNER: the
// guest used to receive the very token that authorised owner replies, so a
// guest replying with a forged From: <owner> posted words in the owner's name.
// A TOKEN HAS A LIFETIME. It used to verify for ever, and the From line of an email
// can be faked, so whoever held one old alert (forwarded, in a shared mailbox, on an
// old phone) could post to that guest as the business years later. Each token folds
// the WEEK it was written into its HMAC: an owner's works for MSG_REPLY_DAYS_OWNER
// days after it was sent and a guest's for MSG_REPLY_DAYS_GUEST (never fewer; up to
// six more, the rest of its week). A week, not a day, so an alert's subject tag (and
// with it the owner's mail thread) stays the same for a week. The shape is unchanged
// (<id>x<32 hex>), so nothing that finds a token needs to know.
const MSG_REPLY_DAYS_OWNER = 30;
const MSG_REPLY_DAYS_GUEST = 180;
const MSG_REPLY_LOOKBACK_WEEKS = 160; // how far back an EXPIRED token is still recognised
function msg_reply_week($now = null): int
{
    return intdiv(intdiv((int) ($now ?? time()), 86400), 7);
}
function msg_reply_mac($tid, $guest, $week = null): string
{
    return hash_hmac('sha256', ($guest ? 'msg-reply-g|' : 'msg-reply|') . (int) $tid . ($week === null ? '' : '|w' . (int) $week), APP_SECRET);
}
function msg_reply_token($threadId, $aud = 'owner', $now = null)
{
    $tid = (int) $threadId;
    $g = $aud === 'guest';
    return $tid . ($g ? 'y' : 'x') . substr(msg_reply_mac($tid, $g, msg_reply_week($now)), 0, 32);
}
// A token written before tokens carried their week has the same lifetime, counted from
// the day the change shipped: the content key reply-dated-since (migration-145), as a
// day number. Unset (the migration not run yet) reads as today, so an undated token
// keeps working as it always did until the date exists.
function msg_reply_dated_since_day($now = null): int
{
    static $memo = null;
    if ($memo === null) {
        $memo = -1;
        try {
            $v = function_exists('content_value') ? (string) content_value('reply-dated-since') : '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $memo = intdiv((int) strtotime($v . ' 12:00:00 UTC'), 86400);
            }
        } catch (\Throwable $e) {
        }
    }
    return $memo >= 0 ? $memo : intdiv((int) ($now ?? time()), 86400);
}
// What a token is: ['tid', 'aud' => 'owner'|'guest'|'', 'state' => 'ok'|'expired'|'invalid'].
// 32-hex is current; 16-hex tokens still ride in emails sent before the widening, and
// both are checked against their own full-strength recomputation. $deep also
// RECOGNISES an expired token (it costs up to a few hundred HMACs, so only the routes
// that answer one ask). $now and $since (a day number) are for tests.
function msg_reply_check($token, $deep = false, $now = null, $since = null): array
{
    if (!preg_match('/(\d+)([xy])([0-9a-f]{16,32})/', (string) $token, $m)) {
        return ['tid' => 0, 'aud' => '', 'state' => 'invalid'];
    }
    $tid = (int) $m[1];
    $g = $m[2] === 'y';
    $aud = $g ? 'guest' : 'owner';
    $life = $g ? MSG_REPLY_DAYS_GUEST : MSG_REPLY_DAYS_OWNER;
    $today = intdiv((int) ($now ?? time()), 86400);
    $mac = $m[3];
    if (strlen($mac) === 32) {
        // A token from week $w was written by that week's last day ($w*7 + 6), so it is
        // good while today <= $w*7 + 6 + $life, i.e. while $w >= ($today - $life) / 7.
        $oldest = intdiv($today - $life, 7);
        $week = msg_reply_week($now);
        $stop = $deep ? $week - MSG_REPLY_LOOKBACK_WEEKS : $oldest;
        for ($w = $week; $w >= $stop; $w--) {
            if (hash_equals(substr(msg_reply_mac($tid, $g, $w), 0, 32), $mac)) {
                return ['tid' => $tid, 'aud' => $aud, 'state' => $w >= $oldest ? 'ok' : 'expired'];
            }
        }
    }
    if (strlen($mac) === 32 || strlen($mac) === 16) {
        if (hash_equals(substr(msg_reply_mac($tid, $g, null), 0, strlen($mac)), $mac)) {
            $from = $since ?? msg_reply_dated_since_day($now);
            return ['tid' => $tid, 'aud' => $aud, 'state' => $today <= $from + $life ? 'ok' : 'expired'];
        }
    }
    return ['tid' => 0, 'aud' => '', 'state' => 'invalid'];
}
// [tid, aud] for a token of either audience still in its lifetime; [0, ''] otherwise.
function msg_reply_parse($token, $now = null, $since = null)
{
    $c = msg_reply_check($token, false, $now, $since);
    return $c['state'] === 'ok' ? [$c['tid'], $c['aud']] : [0, ''];
}
// THE WHOLE TOKEN, FROM WHEREVER IT RIDES (the plus-address, In-Reply-To, References,
// the subject tag). Every candidate is read at its full length: one that verifies wins,
// else one that is genuine but expired (so the reply can be answered as such), else the
// first token-shaped string. Both readers took only the first 16 hex of a current 32-hex
// token, so it verified as the old short form; and the first token-shaped string in a
// field won even when it did not verify, hiding a real token later in the same email.
function msg_reply_token_in(array $hays, $now = null, $since = null): string
{
    $seen = [];
    foreach ($hays as $hay) {
        if (!preg_match_all('/\d+[xy][0-9a-f]{16,32}/', (string) $hay, $m)) {
            continue;
        }
        foreach ($m[0] as $t) {
            if (msg_reply_check($t, false, $now, $since)['state'] === 'ok') {
                return $t;
            }
            $seen[] = $t;
        }
    }
    foreach ($seen as $t) {
        if (msg_reply_check($t, true, $now, $since)['state'] === 'expired') {
            return $t;
        }
    }
    return $seen[0] ?? '';
}
// The OWNER token's thread, else 0 — what may authorise an owner reply.
function msg_reply_verify($token, $now = null, $since = null)
{
    [$tid, $aud] = msg_reply_parse($token, $now, $since);
    return $aud === 'owner' ? $tid : 0;
}
// The reply address a message-notification email points at:
//  1. If REPLY_INBOX is set → its plus-address (the webhook route).
//  2. Else, zero-setup: the mailbox the site already sends from (MAIL_FROM /
//     SMTP_USER), which mailbox-read.php polls over POP3. Replies there are
//     matched by the token in the Message-ID (In-Reply-To) + subject.
//  3. Else '' → notifications behave as before (Reply-To = owner's own address).
function msg_reply_address($threadId, $aud = 'owner')
{
    if (defined('REPLY_INBOX') && REPLY_INBOX && strpos(REPLY_INBOX, '@') !== false) {
        [$local, $domain] = explode('@', REPLY_INBOX, 2);
        return $local . '+' . msg_reply_token($threadId, $aud) . '@' . $domain;
    }
    if (function_exists('mailbox_auto_enabled') && mailbox_auto_enabled()) {
        $addr = defined('MAIL_FROM') && MAIL_FROM ? MAIL_FROM : (defined('SMTP_USER') ? SMTP_USER : '');
        if ($addr && strpos($addr, '@') !== false) {
            return $addr;
        }
    }
    return '';
}
// THE ADDRESS THIS SITE SENDS AS — one definition, because two places have to
// agree about it: the mailbox shows only CUSTOMER mail, and the reply-ingest
// must never swallow our own words. The owner reads the same inbox the site
// sends from, so every alert the site raises ("New enquiry…", "Payment
// received…") lands there too and read as guest mail: measured on the owner's
// phone, 4 of the first 7 messages were the site talking to itself.
function mailbox_own_address()
{
    $addr = defined('MAIL_FROM') && MAIL_FROM ? MAIL_FROM : (defined('SMTP_USER') ? SMTP_USER : '');
    $addr = strtolower(trim((string) $addr));
    return strpos($addr, '@') !== false ? $addr : '';
}
// Which mailbox UIDLs the owner has already opened. It lived inside mailbox.php,
// which is a ROUTED endpoint — requiring it to ask the question would run the
// route — so the one place that knows what "already read" means is here, and
// mailbox.php delegates. mailbox_new_pending() needs it to clear the new-mail
// count through the same fact rather than inventing a second one.
function mailbox_seen_uids()
{
    $v = content_json('mailbox-seen', []);
    return is_array($v['uids'] ?? null) ? $v['uids'] : [];
}
// WHAT A DECLINED GUEST SHOULD DO NEXT — the one failure a customer ever sees.
// Both refusal sites in pay.php printed Square's own `detail` verbatim, which is
// written for a developer reading an API response: it is semi-human at best and
// at worst leaks the code itself ("CARD_DECLINED_VERIFICATION_REQUIRED" was seen
// live on this site during the 3-D Secure work). A person whose payment has just
// failed needs to know WHAT TO DO, not what the gateway called it.
//
// Keyed on Square's stable error CODE, never the prose, which is theirs to
// reword. An unrecognised code keeps a plain, honest fallback rather than
// guessing — the same rule chbActErrSay follows on the owner's side, applied to
// the screen the guest is standing on.
//
// Deliberately says nothing the bank has not said. "Insufficient funds" is
// between the guest and their bank; the app only reports that the card was
// declined and offers the next move.
function payment_decline_message($code, $fallback = '')
{
    $map = [
        // The bank said no, for a reason it will not share with us.
        'CARD_DECLINED' => 'Your bank declined the payment. It is worth trying another card, or calling them — they can usually tell you why.',
        'GENERIC_DECLINE' => 'Your bank declined the payment. It is worth trying another card, or calling them — they can usually tell you why.',
        'INSUFFICIENT_FUNDS' => 'Your bank declined the payment. You could try another card, or the same one again later.',
        // The bank wants to check it is really them — a prompt they can complete.
        'CARD_DECLINED_VERIFICATION_REQUIRED' => 'Your bank wants to check it is really you. Try again and complete the check it shows you — or use another card.',
        'VERIFY_CVV_FAILURE' => 'That security code did not match. Check the three digits on the back of the card and try again.',
        'VERIFY_AVS_FAILURE' => 'That billing address did not match the one your bank has. Check it and try again.',
        // Something about the card itself.
        'INVALID_CARD' => 'Those card details were not accepted. Check the number and try again.',
        'INVALID_EXPIRATION' => 'That expiry date was not accepted. Check it and try again.',
        'CARD_EXPIRED' => 'That card has expired. Please use another one.',
        'CARD_NOT_SUPPORTED' => 'We cannot take that kind of card. Please try another.',
        'CVV_FAILURE' => 'That security code did not match. Check the three digits on the back of the card and try again.',
        'EXPIRATION_FAILURE' => 'That expiry date did not match the card. Check it and try again.',
        // Ours, not theirs — say so, and do not send them round again.
        'PAYMENT_LIMIT_EXCEEDED' => 'That is more than we can take in one payment. Please get in touch and we will sort it out.',
        'TEMPORARY_ERROR' => 'The payment system had a moment. Nothing was charged — please try again.',
        'GATEWAY_TIMEOUT' => 'The payment system did not answer in time. Nothing was charged — please try again.',
    ];
    $c = strtoupper(trim((string) $code));
    if ($c !== '' && isset($map[$c])) {
        return $map[$c];
    }
    $f = trim((string) $fallback);
    return $f !== '' ? $f : 'The payment was declined. Please check the card and try again, or use another one.';
}

// A message FROM us is one of our own notifications only when THIS SITE wrote it.
// The owner's phone sends as the same address the site does, so "from info@" also
// covers what a person typed: a test email to themselves, or a reply to a guest-chat
// alert, both of which this used to hide as the site's own voice. Given the header
// block, it asks for the site's fingerprint (mailbox_is_site_sent); with none, it
// keeps the old address-only answer. No address configured → never ours.
function mailbox_is_self_notification($fromAddr, $head = null)
{
    $own = mailbox_own_address();
    if ($own === '' || strtolower(trim((string) $fromAddr)) !== $own) {
        return false;
    }
    return $head === null || mailbox_is_site_sent($head);
}
// Did smtp_transmit write this? Mail sent from now on carries X-CHB-Origin; mail
// already in the box is recognised by what smtp_transmit has always written: its
// own MIME boundary names, or a Message-ID of 24 hex or a msg.<thread token>. A
// phone's mail app writes none of these. TOP-LEVEL headers only: a forwarded
// message carries its original's headers further down.
function mailbox_is_site_sent($head)
{
    $head = preg_replace('/\r?\n[ \t]+/', ' ', str_replace("\r\n", "\n", (string) $head));
    $head = explode("\n\n", $head, 2)[0];
    if (preg_match('/^X-CHB-Origin:\s*site\b/mi', $head)) {
        return true;
    }
    if (preg_match('/^Content-Type:.*boundary="?chb(alt|mix)_/mi', $head)) {
        return true;
    }
    return preg_match('/^Message-ID:\s*<([0-9a-f]{24}|msg\.\d+[xy][0-9a-f]{16,32})@[^>\s]+>\s*$/mi', $head) === 1;
}
// …and the OTHER kind of mail that is not a person: automated authentication
// reports. Any domain publishing a DMARC record gets these daily from every
// large mailbox provider — noreply-dmarc-support@google.com and its Yahoo /
// Microsoft / Enterprise equivalents — and they arrived in the owner's Inbox and
// raised a "someone emailed you" duty, which is the same defect the self-
// notification rule fixes: a duty about machine mail is a duty they learn to
// ignore, and the next real guest email is behind it.
//
// Matched as a CLASS, not one address. Reported live as
// noreply-dmarc-support@google.com, but the reporter differs per provider and a
// single hardcoded address would need a code change per robot. `dmarc` in the
// local part is what every one of them has in common, and no human writing to a
// holiday let has it. Deliberately NOT a blanket noreply/no-reply test: a real
// booking platform's noreply@ can carry an enquiry the owner must see.
//
// NB this HIDES rather than deletes — the report is still in the real mailbox
// for anyone who wants it. The site simply stops claiming a person wrote.
function mailbox_is_report_robot($fromAddr)
{
    $a = strtolower(trim((string) $fromAddr));
    if ($a === '' || strpos($a, '@') === false) {
        return false;
    }
    [$local, $domain] = explode('@', $a, 2);
    // 'dmarc' at a BOUNDARY, not anywhere in the string: a bare substring test
    // matches a guest called e.dmarcus@… and silently eats their booking enquiry.
    // Either the local part starts with it (dmarcreply@, dmarcreport@) or it
    // stands alone between separators (noreply-dmarc-support@, dmarc_agg@).
    // DELIVERY-FAILURE BOUNCES are the same species: "Mail Delivery System
    // emailed you — Mail delivery failed: returning message to sender" is the
    // mail server talking, not a person, and a duty for it sits above the next
    // real guest email. mailer-daemon@ and postmaster@ are reserved system
    // mailboxes (RFC 5321 §4.5.1 / RFC 2142) that no guest writes from; matched
    // as the WHOLE local part (or a `mailer-daemon` prefix), never a substring,
    // so a guest called postmaster.jones@ is not eaten. Like the DMARC reports
    // this HIDES rather than deletes — the bounce is still in the real mailbox.
    return strpos($local, 'dmarc') === 0
        || preg_match('/[^a-z0-9]dmarc([^a-z0-9]|$)/', $local) === 1
        || $domain === 'dmarc.yahoo.com'
        || $local === 'postmaster'
        || preg_match('/^mailer-daemon([^a-z0-9]|$)/', $local) === 1;
}
// True when replies are matched by header/subject token rather than a plus-
// address (the zero-setup POP3 route) — the notification then also tags the
// subject so a client that drops In-Reply-To still matches.
function msg_reply_needs_subject_tag()
{
    return !(defined('REPLY_INBOX') && REPLY_INBOX) &&
        function_exists('mailbox_auto_enabled') &&
        mailbox_auto_enabled();
}

// ---- Square online payments helpers ----
// True only when the owner has switched payments on AND filled in the keys.
function square_enabled()
{
    return defined('SQUARE_PAYMENTS_ENABLED') &&
        SQUARE_PAYMENTS_ENABLED &&
        defined('SQUARE_ACCESS_TOKEN') &&
        SQUARE_ACCESS_TOKEN !== '' &&
        defined('SQUARE_LOCATION_ID') &&
        SQUARE_LOCATION_ID !== '';
}
// Square REST host for the configured environment.
function square_api_base()
{
    return defined('SQUARE_ENVIRONMENT') && SQUARE_ENVIRONMENT === 'production'
        ? 'https://connect.squareup.com'
        : 'https://connect.squareupsandbox.com';
}
// The public URL Square POSTs webhook events to. A config.php constant wins (for
// installs that pinned it), else it's derived from the live host so the app can
// self-provision the subscription with no manual config. NB square-webhook.php
// recomputes the HMAC over THIS exact string, so it must match what we register.
const SQUARE_WEBHOOK_URL_KEY = 'square-webhook-url';
function square_webhook_url()
{
    if (defined('SQUARE_WEBHOOK_URL') && SQUARE_WEBHOOK_URL !== '') {
        return SQUARE_WEBHOOK_URL;
    }
    // The URL actually REGISTERED with Square, stored at setup — the source of
    // truth for what Square signs against. Reconstructing it per-request from
    // HTTP_HOST + the detected scheme was the bug: a server-to-server delivery
    // behind IONOS's TLS-terminating proxy reaches PHP as http (no
    // X-Forwarded-Proto) or with a www/apex host difference, so the verify URL
    // differed from the signed one and EVERY delivery 401'd (312 in a row,
    // Square about to disable the endpoint). Stored value first; reconstruct
    // only before the first Connect.
    try {
        $stored = trim((string) content_value(SQUARE_WEBHOOK_URL_KEY));
        if ($stored !== '') {
            return $stored;
        }
    } catch (\Throwable $e) {
    }
    return site_base_url() . 'square-webhook.php';
}
// The URL forms Square could legitimately have signed against for THIS endpoint,
// so verification tolerates the scheme/host variance a reverse proxy introduces
// without ever leaving our own domain. Square only ever signs an HTTPS URL (it
// refuses to register a non-HTTPS notification_url), so the scheme is forced to
// https here — which is the exact fix for the http-behind-the-proxy case — and
// both the apex and www hosts are tried. Security is unchanged: forging any of
// these still needs the secret signing key; we only widen which correct URL the
// key is checked against.
function square_webhook_url_candidates()
{
    $urls = [];
    $push = function ($u) use (&$urls) {
        $u = trim((string) $u);
        if ($u !== '' && !in_array($u, $urls, true)) {
            $urls[] = $u;
        }
    };
    // The registered URL, and a config override, are exact — try them first.
    if (defined('SQUARE_WEBHOOK_URL') && SQUARE_WEBHOOK_URL !== '') {
        $push(SQUARE_WEBHOOK_URL);
    }
    try {
        $push(content_value(SQUARE_WEBHOOK_URL_KEY));
    } catch (\Throwable $e) {
    }
    // Then every legitimate form of this endpoint: the script's own path on the
    // canonical apex + www hosts, always https.
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/square-webhook.php')), '/');
    $file = basename($_SERVER['SCRIPT_NAME'] ?? 'square-webhook.php') ?: 'square-webhook.php';
    $apex = site_canonical_host();
    $hosts = [$apex, 'www.' . $apex];
    $reqHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($reqHost !== '' && site_host_trusted($reqHost)) {
        array_unshift($hosts, $reqHost);
    }
    foreach ($hosts as $h) {
        $push('https://' . $h . $dir . '/' . $file);
    }
    return $urls;
}
// WHICH SQUARE LOCATION THIS SITE TRADES UNDER. Square scopes payouts and bank
// accounts PER LOCATION, and every one of its list endpoints quietly defaults to the
// seller's MAIN location when you don't say ("By default, payouts are returned for the
// default (main) location associated with the seller"). A seller with more than one
// location therefore gets a confident, complete-looking answer about the wrong shop:
// measured here as sixty days of "Square hasn't reported any payouts at all" on a
// business whose money was moving the whole time under a location called Online CHB,
// and a bank account named from a different location entirely.
//
// A config.php constant wins; otherwise whatever the owner picked in Manage → Payments.
// Empty means "not chosen" — the callers then read the main location as before, and the
// screen SAYS that is what it did rather than presenting it as the whole picture.
const SQUARE_LOCATION_KEY = 'square-location';
function square_location_id()
{
    if (defined('SQUARE_LOCATION_ID') && SQUARE_LOCATION_ID !== '') {
        return (string) SQUARE_LOCATION_ID;
    }
    try {
        return trim((string) content_value(SQUARE_LOCATION_KEY));
    } catch (\Throwable $e) {
        return '';
    }
}
// When Square took a payment, on the UK clock (the books date income by it). Square
// sends UTC, so a payment at 23:30 UTC in summer is the next day here. A missing or
// unreadable time is now, the moment it was recorded.
function square_taken_at(array $payment, ?string $now = null): string
{
    $fallback = $now ?? date('Y-m-d H:i:s');
    $at = trim((string) ($payment['created_at'] ?? ''));
    if ($at === '') {
        return $fallback;
    }
    try {
        return (new DateTime($at))->setTimezone(new DateTimeZone('Europe/London'))->format('Y-m-d H:i:s');
    } catch (\Throwable $e) {
        return $fallback;
    }
}
// The webhook signing key. A config.php constant wins; otherwise the key the app
// captured when it created the subscription, stored encrypted at rest under the
// private 'apikey-' content key. Empty string when the webhook isn't wired up yet.
function square_webhook_signing_key()
{
    if (defined('SQUARE_WEBHOOK_SIGNATURE_KEY') && SQUARE_WEBHOOK_SIGNATURE_KEY !== '') {
        return SQUARE_WEBHOOK_SIGNATURE_KEY;
    }
    try {
        return content_value('apikey-square-webhook');
    } catch (\Throwable $e) {
        return '';
    }
}
// Verify a Square webhook signature: base64( HMAC-SHA256( notificationUrl + rawBody,
// signingKey ) ), constant-time. Pure — unit-tested by test-webhook.php.
function square_webhook_signature_ok($url, $rawBody, $signingKey, $sig)
{
    if ($signingKey === '' || $url === '' || $sig === '') {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $url . $rawBody, $signingKey, true));
    return hash_equals($expected, (string) $sig);
}
// ---- Shared money primitives (ONE definition; every caller agrees) ----------
// WHICH RAIL A GUEST IS ON — 'card' or 'bacs'. A guest who paid their deposit in
// cash or by transfer has no use for a Square link, and chasing them with one is
// asking them to switch rails mid-booking; they get bank details instead. The
// decision is taken ONCE here so the first balance request and every reminder
// after it can never disagree about how the same guest is asked to settle up.
//
// Read off bookings.payment_method, which is FREE TEXT ("Card / Bank transfer /
// Cash …" in the Add-Booking form) except when the site writes it itself — pay.php
// and square-webhook.php both stamp 'Square card'. So the test is a match, not an
// equality, and anything unrecognised is treated as OFF the card rail: an owner
// who typed "cheque" or "paypal" meant "not through the website", and offering a
// card link there is the wrong-way error. The one case that must stay on card is
// an EMPTY method — nothing recorded means nothing paid yet, and that guest's only
// way to pay is the link.
function payment_rail($b)
{
    $m = strtolower(trim((string) ($b['payment_method'] ?? '')));
    if ($m === '') {
        return 'card';
    }
    return preg_match('/card|square|stripe|visa|mastercard|amex|contactless|apple ?pay|google ?pay/', $m) ? 'card' : 'bacs';
}
// The net card money a booking has received: settled charges MINUS refunds that
// haven't failed. This exact SQL used to live copy-pasted in reconcile_booking_
// payment(), the refund cap, pay.php and square-webhook.php — the audit's
// FAILED-refund fix had to be applied to all four by hand, and a fifth copy would
// have silently diverged. Now there is one. Callers apply their own cap/floor
// (min at $total, floor at prior−refund) on top; this returns the raw net ≥ 0,
// rounded to 2dp. Throws on a DB error so a caller with a fallback can catch it —
// matching the original inline behaviour (reconcile ran it bare; pay.php wrapped
// it and fell back to the bookings figure).
const BOOKING_LEDGER_NET_SQL = "COALESCE(SUM(CASE WHEN kind IN ('deposit','balance') AND UPPER(status) IN ('COMPLETED','APPROVED') THEN amount ELSE 0 END),0)
              - COALESCE(SUM(CASE WHEN kind = 'refund' AND (status IS NULL OR UPPER(status) NOT IN ('FAILED','REJECTED')) THEN amount ELSE 0 END),0)";
function booking_ledger_net($bookingId)
{
    if (isset($GLOBALS['__chb_ledger_net'])) {
        return $GLOBALS['__chb_ledger_net'][(int) $bookingId] ?? 0.0;
    }
    $s = db()->prepare('SELECT ' . BOOKING_LEDGER_NET_SQL . ' AS net FROM payments WHERE booking_id = ?');
    $s->execute([(int) $bookingId]);
    return round(max(0, (float) $s->fetchColumn()), 2);
}
// THE LEDGER, READ ONCE FOR A LIST. The owner's booking list asks each card plan what
// its booking still owes, and each asked the payments table on its own: on five years
// of bookings, 216 of the boot's 262 statements. A list reads every booking's figure in
// one grouped query between warm and forget; outside that window booking_ledger_net
// asks the table as before, so nothing that writes a payment can read a stale figure.
function booking_ledger_warm(): void
{
    $map = [];
    foreach (db()->query('SELECT booking_id, ' . BOOKING_LEDGER_NET_SQL . ' AS net FROM payments GROUP BY booking_id') as $r) {
        $map[(int) $r['booking_id']] = round(max(0, (float) $r['net']), 2);
    }
    $GLOBALS['__chb_ledger_net'] = $map;
}
function booking_ledger_forget(): void
{
    unset($GLOBALS['__chb_ledger_net']);
}

// HAS THIS ALREADY BEEN SENT? — the server half of the don't-send-twice guard.
//
// The client coalesces identical writes while one is in flight and disables the button
// that started it, which stops a double-tap. Neither survives a page that reloads
// mid-request, a second device, or a stale tab: the request arrives as a genuinely new
// one. So anything that puts a message in front of a GUEST also asks the ledger of what
// we have already sent — activity_log, which every send already writes to — and refuses
// a repeat inside a short window.
//
// Deliberately a WINDOW, not a permanent lock: chasing the same balance again next week
// is a legitimate, necessary thing to do. It is only the second copy in the same breath
// that is never wanted.
// Returns the timestamp of the recent send, or '' if there is none.
const CHB_RESEND_GUARD_SECONDS = 180;
// How long ago, in words, for the refusal message. Only ever spans the guard window,
// so seconds and minutes are the whole vocabulary needed. $now is injectable so the
// wording is testable without waiting for a clock.
function chb_ago($mysqlDatetime, $now = null)
{
    $t = strtotime((string) $mysqlDatetime);
    if ($t === false) {
        return 'just now';
    }
    $secs = max(0, (int) ($now === null ? time() : $now) - $t);
    if ($secs < 45) {
        return 'just now';
    }
    $mins = (int) round($secs / 60);
    return $mins <= 1 ? 'a minute ago' : $mins . ' minutes ago';
}
// THE REFUSAL HAS TO REACH THE OWNER, and the first version did not. It answered
// `json_out(['error' => …], 200)`, and apiPost only throws on a NON-2XX response — so the
// refusal came back as an ordinary payload nobody inspected: requestPayment toasted
// "Balance request sent — £NaN" (reproduced in a browser, `res.amount` being absent) and
// chbBulkRun counted it as sent and added its balance to the "chasing £X" total. A guard
// that silently reports the opposite of what happened is worse than no guard.
//
// 409 is the accurate status — the request conflicts with the state of the record, it is
// not a bad request and nothing is broken — and `code` lets a caller tell "it already
// went" from "it failed", which are different things to put in front of the owner. One
// sentence shape for every send, so the three call sites cannot drift apart.
// $what names the thing in the guest's inbox ("payment request", "arrival email").
function resend_guard($bookingId, $logAction, $who, $what)
{
    $already = recent_send_at($bookingId, $logAction);
    if ($already === '') {
        return;
    }
    json_out([
        'error' => 'That ' . $what . ' has just gone to ' . ($who !== '' ? $who : 'the guest')
            . ' (' . chb_ago($already) . ') — they have it.',
        'code' => 'already_sent',
    ], 409);
}
function recent_send_at($bookingId, $action, $withinSeconds = CHB_RESEND_GUARD_SECONDS)
{
    try {
        $s = db()->prepare(
            "SELECT created_at FROM activity_log
              WHERE entity = 'booking' AND entity_id = ? AND action = ?
                AND created_at >= (NOW() - INTERVAL ? SECOND)
           ORDER BY created_at DESC LIMIT 1",
        );
        $s->execute([(string) (int) $bookingId, (string) $action, (int) $withinSeconds]);
        return (string) ($s->fetchColumn() ?: '');
    } catch (\Throwable $e) {
        // An unreadable log must not block a send the owner is asking for — the
        // client-side guards still stand, and a duplicate email is a smaller failure
        // than being unable to chase a payment at all.
        return '';
    }
}

// HOW MUCH OF A DEPOSIT HAS ACTUALLY GONE BACK — for MANY bookings at once.
// damages_returned($id) answers this per booking and correctly ignores FAILED and
// REJECTED refunds. Three other places summed the same rows with NO status filter at
// all, so a refund that FAILED read as money returned:
//   * the admin booking rows (bookings.php) — the hub showed the deposit settled
//   * the deposit_returns action — which feeds the Money screen's "Deposits to
//     return" queue AND the Needs-you duty, so the deposit dropped off the owner's
//     to-do list and the failed refund was never re-tried
//   * my-bookings.php — the GUEST was shown money back they had never received
// The server's own return_deposit guard used the correct figure throughout, so the
// money could still be returned; nothing was telling anyone to do it.
//
// $ids limits the query to a set of bookings (my-bookings.php has one guest's few);
// null returns every booking with a return against it. Never throws.
function damages_returned_map(?array $ids = null)
{
    $out = [];
    try {
        $where = "kind = 'damages_return' AND (status IS NULL OR UPPER(status) NOT IN ('FAILED','REJECTED'))";
        if ($ids !== null) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (!$ids) {
                return [];
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $s = db()->prepare("SELECT booking_id, COALESCE(SUM(amount),0) t FROM payments WHERE $where AND booking_id IN ($ph) GROUP BY booking_id");
            $s->execute($ids);
            $rows = $s->fetchAll();
        } else {
            $rows = db()->query("SELECT booking_id, COALESCE(SUM(amount),0) t FROM payments WHERE $where GROUP BY booking_id")->fetchAll();
        }
        foreach ($rows as $r) {
            $out[(int) $r['booking_id']] = round((float) $r['t'], 2);
        }
    } catch (\Throwable $e) {
        return $out; // best-effort: an unreadable ledger must not empty a booking list
    }
    return $out;
}

// LEDGER STATUS, NORMALISED ON WRITE. Every status this app stores comes from Square
// (uppercase) or is the literal 'MANUAL', so the ledger has always been uppercase in
// practice — but the READERS disagreed about whether that was guaranteed: accounts.php
// case-folds all eleven of its filters, while booking_ledger_net (the primitive every
// paid/refund calc builds on), find_charge_for_refund and damages_returned did not. A
// single lowercase row would therefore be counted by some money queries and not
// others, and which ones would depend on the query rather than the fact.
//
// Fixed from both ends: normalised here on the way IN so it cannot happen again, and
// the four readers case-fold so rows already stored are safe too.
const PAYMENT_STATUSES = ['PENDING', 'COMPLETED', 'APPROVED', 'CAPTURED', 'FAILED', 'REJECTED', 'MANUAL'];
function payment_status_norm($s)
{
    return strtoupper(trim((string) $s));
}
// Is this a status the app recognises? Used to refuse an unrecognised value rather
// than write it over a good one — an unknown status in the ledger is worse than a
// stale one, because every money query then has to guess what it meant.
function payment_status_known($s)
{
    return in_array(payment_status_norm($s), PAYMENT_STATUSES, true);
}

// IS THIS STATUS SETTLED FOR GOOD? A row that has reached one of these is a decided
// fact, and nothing may quietly walk it back to "we're still waiting".
//
// This matters in two places. Square's events can arrive OUT OF ORDER, so a late
// `refund.updated` carrying PENDING could overwrite a COMPLETED row and put money that
// has already gone back into the ring fence. And MANUAL means a human has confirmed it
// — the whole point of that confirmation is that Square's own API is behind, so letting
// the poller answer PENDING over it would undo the confirmation the moment it was made.
//
// FAILED and REJECTED are terminal too: they are not "settled" in the money sense
// (damages_returned and ret_settled both exclude them), but they ARE decided, and a
// later PENDING must not resurrect a refund that is known not to have gone.
const PAYMENT_STATUSES_TERMINAL = ['COMPLETED', 'MANUAL', 'FAILED', 'REJECTED'];
function payment_status_terminal($s)
{
    return in_array(payment_status_norm($s), PAYMENT_STATUSES_TERMINAL, true);
}

// HOW MUCH THIS BOOKING HAS ALREADY PAID — one definition, because there were two.
// `bookings.deposit_paid` is the reconciled headline figure; `booking_ledger_net()` is
// what the card ledger actually shows. They agree once reconciliation has run, and
// diverge in exactly the window this app already handles elsewhere: a payment landed
// but reconcile_booking_payment / the webhook did not finish.
//
// The CHARGE path in pay.php always took max() of the two, so it can never take more
// than the guest was quoted. But the EMAIL (booking_amount_due) and the pay SCREEN's
// summary both read deposit_paid alone — so with the ledger ahead, the guest was asked
// for more than the card would take, and at the extreme was told £220 was due and then
// got "this booking is already paid in full". Same question, three call sites, two
// answers. This is that answer, stated once; callers still apply their own cap.
//
// Falls back to the recorded figure for a booking with no id, or when the LEDGER QUERY
// fails — which in practice means an un-migrated payments table, the same case pay.php
// already handled inline. NB it is not a guard against an unreachable database: db()
// exits with JSON on that, here as everywhere else, so there is nothing to catch.
function booking_paid_so_far($b)
{
    $recorded = round((float) ($b['deposit_paid'] ?? 0), 2);
    $id = (int) ($b['id'] ?? 0);
    if ($id <= 0) {
        return $recorded;
    }
    try {
        return round(max($recorded, booking_ledger_net($id)), 2);
    } catch (\Throwable $e) {
        return $recorded;
    }
}

// The payment STATUS a (total, paid) pair implies — the single invariant every
// writer of bookings.payment must agree on: fully covered ⇒ 'paid', some money
// but not all ⇒ 'deposit', nothing ⇒ 'unpaid'. Repeated verbatim in
// reconcile_booking_payment(), set_payment/update and the webhook; one definition
// means "paid but £0 received" (the class the audit fixed) can't be re-derived
// inconsistently. $paid is always a 2dp figure, so the £0.001 floors are just
// float guards.
function derive_payment_status($total, $paid)
{
    $total = (float) $total;
    $paid = (float) $paid;
    if ($total > 0 && $paid >= $total - 0.001) {
        return 'paid';
    }
    return $paid > 0.001 ? 'deposit' : 'unpaid';
}

// The RENTAL price of a booking from its agreed snapshot (nightly + txn fee; a
// manual override REPLACES it) — the figure the damages deposit sits above and
// accounts.php attributes income up to. One definition (JS mirror: damageHeld,
// admin.js) keeps damages_collected() and accounts.php from drifting.
// The override used to be max()'d in ("raising the floor"), which is wrong in
// the direction overrides are actually used: a DISCOUNT. Agreed £700 against a
// £910 snapshot, guest pays £750 cash (rental + £50 damages deposit,
// hold_status stays 'none' on that rail) — with the floor at 910,
// damages_collected read paid − rental as negative, so the £50 the owner was
// genuinely holding reported as NOT collected: never listed in "Deposits to
// return", unreturnable through return_deposit (capped at £0), and counted as
// taxable rental income by accounts.php. An override is the deliberate rental
// price in BOTH directions, so it replaces. Over-return is still impossible:
// damages_collected caps at the agreed deposit AND at what was actually paid
// above the rental — a legacy override with the deposit folded in has
// paid == override, so it still collects £0 there.
//
// THE SHAPE OF A BOOKING'S STORED MONEY decides which snapshot line IS the rental:
// a booking whose price_override was lost (the Edit form used to post it back
// blank) keeps agreed_total at the negotiated figure while nightly + fee still
// read the standard price, so "the rental" had two answers — the hub and the
// accounts measured a cash deposit against the STANDARD one while set_payment and
// the emails used the agreed total, and a fully paid guest read as owing the
// deposit. The decision is stated once, here, and booking_total_shape() is the
// same predicate migration-123 repairs on (JS mirror: bookingRentalPure, app.js —
// both driven by rental-fixtures.json).
function booking_total_shape($b)
{
    $total = $b['agreed_total'] ?? null;
    $nightly = $b['agreed_nightly'] ?? null;
    $fee = $b['agreed_txn_fee'] ?? null;
    if ($total === null || $total === '' || $nightly === null || $fee === null) {
        return 'unsnapshotted'; // legacy / half-snapshotted: nothing to judge
    }
    $total = (float) $total;
    $std = (float) $nightly + (float) $fee;
    if (($b['price_override'] ?? null) !== null && $b['price_override'] !== '') {
        return abs((float) $b['price_override'] - $total) > 0.005 ? 'mismatch' : 'custom';
    }
    if ($total <= 0 || abs($std - $total) <= 0.005) {
        return 'standard';
    }
    // The older shape folded the refundable deposit INTO the total: standard + deposit.
    if (abs($std + (float) ($b['agreed_booking_fee'] ?? 0) - $total) <= 0.005) {
        return 'folded';
    }
    return 'lost'; // a negotiated total with no override recorded
}

// What the guest owes for the stay AS STORED: the override if there is one, else
// the agreed total (0 with no snapshot). For a legacy 'folded' row this includes
// the deposit, which is what that era's paid-status maths measures against; every
// other shape it IS the rental. ONE definition of the read that eleven sites
// spelled out inline (SQL COALESCE(price_override, agreed_total) is the same read).
function booking_agreed_total($b)
{
    if (($b['price_override'] ?? null) !== null && $b['price_override'] !== '') {
        return (float) $b['price_override'];
    }
    return (float) ($b['agreed_total'] ?? 0);
}

function booking_rental_price($b)
{
    if (($b['price_override'] ?? null) !== null && $b['price_override'] !== '') {
        return (float) $b['price_override']; // deliberate, whatever the snapshot says
    }
    if (booking_total_shape($b) === 'lost') {
        return (float) $b['agreed_total']; // the same figure set_payment and the emails use
    }
    return (float) ($b['agreed_nightly'] ?? 0) + (float) ($b['agreed_txn_fee'] ?? 0);
}

// DO THE ITEMISED LINES EXPLAIN THE TOTAL? A custom price (price_override, or an
// enquiry's agreed price) replaces the rental TOTAL while the per-night snapshot
// stays put — so "£130.00 × 7 nights: £910.00 / fee £0.00 / Total £750.00" went
// out on a guest's own confirmation, lines and total contradicting each other.
// When this is true, every renderer of the price box prints ONE "Agreed price"
// line instead of the per-night + fee lines, so the sum is coherent AND the
// custom price is stated as what it is. One definition (JS mirror:
// priceIsCustom, app.js) because the email, the invoice, My Stays and the hub
// breakdown are one booking's documents and must agree about which shape they
// take. Half-penny tolerance: an override typed EQUAL to the standard price
// leaves the standard lines, which then add up and need no relabelling.
function booking_price_is_custom($nightly, $txFee, $rentalTotal)
{
    return abs(((float) $nightly + (float) $txFee) - (float) $rentalTotal) > 0.005;
}

// WHERE A RECEIPT WENT, without handing the address to whoever holds the link:
// "d•••@example.co.uk". The pay screen is reached by a login-free link that can be
// forwarded, so it names the inbox to look in and no more. '' for no address.
function email_hint($email)
{
    $e = trim((string) $email);
    $at = strrpos($e, '@');
    if ($at === false || $at < 1 || $at === strlen($e) - 1) {
        return '';
    }
    return mb_substr($e, 0, 1) . '•••' . substr($e, $at);
}

// Unguessable, login-free token that authorises PAYING a specific booking.
// One-way from APP_SECRET (same idea as ical_token) — leaks nothing if seen.
function pay_token($bookingId)
{
    return substr(hash_hmac('sha256', 'pay:' . (int) $bookingId, APP_SECRET), 0, 32);
}
// ---- THE PAYMENT QUOTE: what the guest agreed to pay ------------------------
// pay.php derives the amount twice — once for the SUMMARY the guest reads, and
// again under the booking lock when they tap Pay. Server-derived both times, so
// neither can be tampered with; but they can legitimately DISAGREE, because
// between the two the owner can edit the payment plan, change the price or the
// refundable deposit, or another payment can land. The guest then reads one
// figure, consents to it, and a different sum leaves their card — the one thing
// a payment screen must never do.
//
// So the summary SIGNS the figure it showed, and the charge checks the sum it is
// about to take against it. The quote is NOT an instruction: the server's own
// arithmetic stays authoritative, and a mismatch only ever REFUSES — it can turn
// a charge into a stop, never into a different amount. That is what makes it safe
// to hand to the client at all; a quote that could authorise a figure would be a
// way to underpay.
//
// Deliberately NO expiry. The obvious next thought is to time-bound it, but the
// check is amount equality and the server figure is the one that charges — so a
// quote that still matches is still true however old it is, and refusing one that
// matches would tell the guest "the amount has changed" when it has not. A guest
// who leaves the pay screen open over lunch is not a threat model.
function payment_quote_sign($bookingId, $kind, $chargeTotal)
{
    $body = (int) $bookingId . ':' . (string) $kind . ':' . number_format((float) $chargeTotal, 2, '.', '');
    return $body . ':' . substr(hash_hmac('sha256', 'payquote|' . $body, APP_SECRET), 0, 32);
}
// TRUE  — the quote is ours and names this exact charge.
// FALSE — it is ours (or forged) but does not name this charge: REFUSE.
// NULL  — there is no quote. The caller proceeds as it did before quotes existed:
//         a client too old to send one must still be able to pay, and since a
//         quote can only ever refuse, its absence costs no guarantee that the
//         pre-quote code had.
function payment_quote_check($quote, $bookingId, $kind, $chargeTotal)
{
    $q = trim((string) $quote);
    if ($q === '') {
        return null;
    }
    return hash_equals(payment_quote_sign($bookingId, $kind, $chargeTotal), $q);
}
// What the quote SAYS it is worth, for the refusal's wording ("you were shown
// £225.00"). Returns null unless the string is one of ours — an unsigned figure
// is a claim, and a claim is not something to quote back at a guest as fact.
function payment_quote_amount($quote, $bookingId, $kind)
{
    $parts = explode(':', trim((string) $quote));
    if (count($parts) !== 4) {
        return null;
    }
    $amt = (float) $parts[2];
    return payment_quote_check($quote, $bookingId, $kind, $amt) === true ? round($amt, 2) : null;
}

// Unguessable, login-free token for a booking's guest invoice page (invoice.php).
// Same one-way HMAC as pay_token but a distinct purpose so the two links can't be
// swapped; leaks nothing if seen.
function invoice_token($bookingId)
{
    return substr(hash_hmac('sha256', 'invoice:' . (int) $bookingId, APP_SECRET), 0, 32);
}
// Unguessable, login-free token for a booking's guest-registration form
// (guest-details.php) where the lead guest records the party for the UK hotel
// records duty. Distinct purpose so it can't be swapped with the pay/invoice
// links; leaks nothing if seen.
function guest_reg_token($bookingId)
{
    return substr(hash_hmac('sha256', 'guestreg:' . (int) $bookingId, APP_SECRET), 0, 32);
}
// ---- Marketing-email opt-out (anniversary re-invites etc.) ----------------
// Past guests aren't newsletter subscribers, so they need their own one-click
// unsubscribe: a signed link (email-optout.php) adds their address to a small
// suppression list in the content table; marketing-ish senders check it.
function email_optout_token($email)
{
    return substr(hash_hmac('sha256', 'optout:' . strtolower(trim((string) $email)), APP_SECRET), 0, 32);
}
function email_optout_has($email)
{
    $email = strtolower(trim((string) $email));
    return $email !== '' && in_array($email, content_json('email-optout', []), true);
}
function email_optout_add($email)
{
    $email = strtolower(trim((string) $email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    // Locked: two people opting out at once must not lose one of them, or that
    // person keeps getting the emails they asked to stop.
    return content_locked('email-optout', function () use ($email) {
        $list = content_json('email-optout', []);
        if (in_array($email, $list, true)) {
            return true; // idempotent
        }
        $list[] = $email;
        if (count($list) > 2000) {
            $list = array_slice($list, -2000); // bounded — never balloons
        }
        content_set_scalar('email-optout', $list);
        return true;
    });
}
// Unguessable token for a passwordless email sign-in link. Binds a guest id to
// an issue-time so it expires (checked in auth.php), and leaks nothing if seen —
// same one-way HMAC idea as pay_token. The timestamp travels in the link too.
function login_token($guestId, $ts)
{
    return substr(hash_hmac('sha256', 'login:' . (int) $guestId . ':' . (int) $ts, APP_SECRET), 0, 32);
}
// The canonical public host, chosen from a SERVER-SIDE signal (an explicit
// CANONICAL_HOST constant, else the site's own) — never the client-controlled Host
// header.
function site_canonical_host()
{
    if (defined('CANONICAL_HOST') && CANONICAL_HOST) {
        return strtolower(CANONICAL_HOST);
    }
    return 'cottageholidaysblakeney.co.uk';
}
// Is a request Host header one of OURS (apex / www / localhost)? The Host header
// is attacker-controlled, so anything else must not be trusted.
function site_host_trusted($host)
{
    $host = strtolower(preg_replace('/:\d+$/', '', (string) $host)); // strip :port
    if ($host === '') {
        return false;
    }
    if ($host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]') {
        return true; // dev
    }
    $apex = site_canonical_host();
    return $host === $apex || $host === 'www.' . $apex;
}
// Public site root (scheme + host + the folder this script runs from), used to
// build the guest links we EMAIL (sign-in / pay / invoice / guest-reg). Because
// those links carry capability tokens, an attacker who could spoof the Host header
// would otherwise mint genuine-looking emails pointing at their own domain
// (phishing / token capture). So we only honour the request Host when it is one of
// ours; any other value falls back to the canonical host over https.
// Proxy-aware HTTPS via request_is_https().
function site_base_url()
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $scheme = request_is_https() ? 'https' : 'http';
    if (!site_host_trusted($host)) {
        $host = site_canonical_host();
        $scheme = 'https';
    }
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $dir . '/';
}
// A GUEST MUST NEVER BE TOLD TO RUN A DATABASE MIGRATION. Three guest-facing
// endpoints — a review, a photo, a suggested experience — answered a failed INSERT
// with "run migration-guest-reviews.sql first" / "has migrate.php been run?", which
// is an instruction to somebody else, on a screen the customer cannot act from. Say
// what it means for THEM, and tell the OWNER, who is the only one who can fix it:
// these throws are CAUGHT, so db.php's exception handler never sees them and nothing
// reached the activity log. $what names the thing they were trying to save.
function guest_save_failed($what, \Throwable $e)
{
    log_activity('system', 'guest_save_failed', 'A guest could not save their ' . $what, [
        'severity' => 'warn',
        'actor' => 'system',
        'meta' => ['what' => $what, 'error' => mb_substr($e->getMessage(), 0, 300)],
    ]);
    json_out(
        ['error' => 'Sorry — we couldn’t save your ' . $what . ' just now. Please try again in a few minutes, or send it to us in a message and we’ll add it for you.'],
        500,
    );
}
// THE ERROR PAGE AT THE END OF AN EMAILED LINK, stated once.
// invoice.php and guest-details.php each hand-rolled two of these, and all four
// were the same two defects: no viewport meta — so a phone laid the page out at
// 980px and scaled it down, rendering the one sentence at ~6.4px — and no way
// forward, which on the ONLY page a guest reaches from an email is a dead end.
// A link that has stopped working is nearly always a stale email or a changed
// booking, so the remedy is the same in every case: the newest email, a reply to
// it, or the site itself. $what names the thing ("invoice"), $why the situation.
function token_link_error_page($what, $why, $code = 403)
{
    // Guarded so this stays callable from a test harness that has already echoed
    // (the status is the page's own business, not the sentence's).
    if (!headers_sent()) {
        http_response_code($code);
    }
    $home = htmlspecialchars(site_base_url(), ENT_QUOTES, 'UTF-8');
    $t = htmlspecialchars($what, ENT_QUOTES, 'UTF-8');
    $w = htmlspecialchars($why, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
        '<meta name="viewport" content="width=device-width, initial-scale=1">' .
        '<meta name="robots" content="noindex"><title>' . $t . '</title></head>' .
        '<body style="margin:0;padding:40px 22px;font-family:system-ui,-apple-system,\'Segoe UI\',sans-serif;' .
        'font-size:17px;line-height:1.6;color:#2c2c2c;background:#faf7f2;">' .
        '<div style="max-width:34em;margin:0 auto;">' .
        '<h1 style="font-size:1.3rem;margin:0 0 12px;">' . $t . '</h1>' .
        '<p style="margin:0 0 14px;">' . $w . '</p>' .
        '<p style="margin:0 0 20px;">Links like this one are personal to a booking, and a new one is sent ' .
        'whenever the booking changes — so the newest email you have from us should work. ' .
        'If it doesn&rsquo;t, just reply to that email and we&rsquo;ll sort it out.</p>' .
        '<p style="margin:0;"><a href="' . $home . '" style="color:#0b5f74;">Go to Cottage Holidays Blakeney</a></p>' .
        '</div></body></html>';
}
// Minimal Square REST call over cURL (no Composer/SDK needed on shared hosting,
// matching the raw SMTP/webpush approach). Returns ['status'=>int,'body'=>array].
// Never throws; a transport failure comes back as status 0 with an 'error' body.
// WHICH CARD A PAYMENT WAS TAKEN ON — brand + last four, from Square's payment
// object. PURE (test-payrail drives it): anything that is not exactly four digits
// is refused, so a surprising response can never print line noise to a guest.
function card_from_payment($payment)
{
    $c = is_array($payment) ? $payment['card_details']['card'] ?? null : null;
    $last4 = is_array($c) ? (string) ($c['last_4'] ?? '') : '';
    if (!preg_match('/^\d{4}$/', $last4)) {
        return ['last4' => '', 'brand' => ''];
    }
    $raw = strtoupper((string) ($c['card_brand'] ?? ''));
    $names = [
        'VISA' => 'Visa',
        'MASTERCARD' => 'Mastercard',
        'AMERICAN_EXPRESS' => 'American Express',
        'DISCOVER' => 'Discover',
        'JCB' => 'JCB',
        'DISCOVER_DINERS' => 'Diners Club',
        'UNION_PAY' => 'UnionPay',
        'CHINA_UNIONPAY' => 'UnionPay',
        'MAESTRO' => 'Maestro',
    ];
    return ['last4' => $last4, 'brand' => $names[$raw] ?? ''];
}
// The card on a booking, stored or fetched ONCE. A booking charged before the
// columns existed has none, so the first ask reads Square's payment and keeps it.
// Never throws and never blocks money: unreachable/unmigrated → empty.
function booking_card_info($b)
{
    $last4 = trim((string) ($b['card_last4'] ?? ''));
    if ($last4 !== '') {
        return ['last4' => $last4, 'brand' => (string) ($b['card_brand'] ?? '')];
    }
    $pid = trim((string) ($b['hold_payment_id'] ?? ''));
    if ($pid === '' || empty($b['id']) || !function_exists('square_enabled') || !square_enabled()) {
        return ['last4' => '', 'brand' => ''];
    }
    try {
        $res = square_api('GET', '/v2/payments/' . rawurlencode($pid));
        $card = card_from_payment($res['body']['payment'] ?? null);
        if ($card['last4'] !== '') {
            db()
                ->prepare('UPDATE bookings SET card_last4 = ?, card_brand = ? WHERE id = ?')
                ->execute([$card['last4'], $card['brand'], (int) $b['id']]);
        }
        return $card;
    } catch (\Throwable $e) {
        return ['last4' => '', 'brand' => ''];
    }
}
function square_api($method, $path, $payload = null)
{
    $url = square_api_base() . $path;
    $headers = [
        'Authorization: Bearer ' . SQUARE_ACCESS_TOKEN,
        'Square-Version: ' . (defined('SQUARE_API_VERSION') ? SQUARE_API_VERSION : '2024-01-18'),
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => 0, 'body' => ['error' => 'Square unreachable: ' . $err]];
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $body = json_decode($raw, true);
    return ['status' => $status, 'body' => is_array($body) ? $body : []];
}

// True if [checkIn, checkOut) overlaps a confirmed booking OR an imported
// platform (Airbnb/Vrbo) block for this property. Overlap test:
// existing.start < new.end AND existing.end > new.start. The ical_blocks table
// may not exist on older installs, so that check degrades gracefully.
function dates_clash($propKey, $checkIn, $checkOut, $ignoreId = null)
{
    $sql = 'SELECT COUNT(*) c FROM bookings WHERE prop_key = ? AND check_in < ? AND check_out > ?';
    $args = [$propKey, $checkOut, $checkIn];
    if ($ignoreId) {
        $sql .= ' AND id <> ?';
        $args[] = $ignoreId;
    }
    $s = db()->prepare($sql);
    $s->execute($args);
    if ((int) $s->fetch()['c'] > 0) {
        return true;
    }
    try {
        $s2 = db()->prepare('SELECT COUNT(*) c FROM ical_blocks WHERE prop_key = ? AND check_in < ? AND check_out > ?');
        $s2->execute([$propKey, $checkOut, $checkIn]);
        return (int) $s2->fetch()['c'] > 0;
    } catch (\Throwable $e) {
        // A missing table (an install before the sync existed) has no blocks. Any
        // other failure is a check that did not run, never "free".
        if (db_schema_missing($e)) {
            return false;
        }
        throw $e;
    }
}

// ---- Server-side error capture --------------------------------------------
// display_errors is off, so an uncaught exception or fatal in any endpoint was
// a blank 500 the owner never heard about. These handlers put it in the
// activity log (severity warn → the "Needs attention" stream + weekly digest)
// and nudge the owner's devices — deduped and throttled so a hot loop can't
// flood either. Logging is skipped entirely if this request never reached the
// database (a failed connect inside a handler would corrupt the response).
function chb_log_server_error($kind, $msg, $file, $line)
{
    static $loggedThisRequest = 0;
    if ($loggedThisRequest >= 3) {
        return; // one broken request must not spam the log
    }
    if (empty($GLOBALS['__chb_db_up'])) {
        return; // DB never connected — nothing safe to do
    }
    $loggedThisRequest++;
    try {
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'php'));
        $summary = mb_substr('Server error in ' . $script . ' — ' . trim((string) $msg), 0, 255);
        // Dedup: the same error within the last hour is logged once, however
        // many visitors hit the broken page.
        try {
            $s = db()->prepare(
                "SELECT 1 FROM activity_log WHERE action = 'server.error' AND summary = ?
                   AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR) LIMIT 1",
            );
            $s->execute([$summary]);
            if ($s->fetchColumn()) {
                return;
            }
        } catch (\Throwable $e) {
        }
        log_activity('system', 'server.error', $summary, [
            'actor' => 'system',
            'severity' => 'warn',
            'entity' => 'server',
            'meta' => ['detail' => $kind . ' at ' . basename((string) $file) . ':' . (int) $line],
        ]);
        chb_maybe_alert_owner_error($summary);
    } catch (\Throwable $e) {
        /* the error handler must never error the request further */
    }
}

// Push "Site error detected" to the owner's devices — at most one per 6 hours
// (a reporting aid, not a pager; the log keeps every deduped occurrence).
function chb_maybe_alert_owner_error($summary)
{
    try {
        $last = content_value('error-alert-last');
        if ($last !== '' && strtotime($last) !== false && time() - strtotime($last) < 6 * 3600) {
            return;
        }
        db()
            ->prepare(
                "INSERT INTO content (item_key, item_value) VALUES ('error-alert-last', ?)
                 ON DUPLICATE KEY UPDATE item_value = VALUES(item_value), updated_at = CURRENT_TIMESTAMP",
            )
            ->execute([json_encode(gmdate('c'))]);
        require_once __DIR__ . '/webpush.php';
        if (function_exists('alert_owner')) {
            alert_owner('Site error detected', mb_substr((string) $summary, 0, 120), ['category' => 'system', 'tag' => 'site-error', 'url' => './?open=diagnostics']);
        }
    } catch (\Throwable $e) {
    }
}

set_exception_handler(function ($e) {
    chb_log_server_error(get_class($e), $e->getMessage(), $e->getFile(), $e->getLine());
    // From the command line, a handled exception would otherwise end the script
    // with status 0. Six test gates load this file, and in each one a crash
    // partway through stopped the checks and still reported a pass.
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename((string) $e->getFile()) . ':' . (int) $e->getLine() . "\n");
        exit(255);
    }
    // Only shape the response when nothing has been sent — non-JSON endpoints
    // (sitemap XML, iCal, backup download) mid-stream just get the log entry.
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Something went wrong on our side — please try again.']);
    }
});

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        chb_log_server_error('Fatal', $err['message'], $err['file'], $err['line']);
    }
});
