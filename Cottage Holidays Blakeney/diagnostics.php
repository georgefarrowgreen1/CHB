<?php
// ============================================================
//  diagnostics.php — admin "System check". Runs a read-only health check across
//  every feature (tables, migrations, config) and returns a pass/warn/fail
//  report. Also supports a one-off test email.
//
//  POST {action:'run'}         -> the full report (admin only)
//  POST {action:'test_email'}  -> send a test email to OWNER_NOTIFY_EMAIL
//  POST {action:'sms_status'}  -> Manage → Text messages: is Twilio wired up?
//  POST {action:'sms_test'}    -> send one test text to a number the owner types
//
//  Read-only: it never writes data (other than the optional test sends).
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/webpush.php';
require_once __DIR__ . '/jobs-lib.php';
require_once __DIR__ . '/jobs-store.php';
require_admin();

$in = body();
$action = $in['action'] ?? 'run';

if ($action === 'test_email') {
    require_once __DIR__ . '/mailer.php';
    // To the person who asked (their own email), else the config owner address.
    $to = admin_me() ? admin_contact_email(admin_me()) : '';
    if ($to === '' && defined('OWNER_NOTIFY_EMAIL') && OWNER_NOTIFY_EMAIL) {
        $to = (string) OWNER_NOTIFY_EMAIL;
    }
    if ($to === '') {
        json_out(['ok' => false, 'error' => 'No email to send it to: add yours in Your details.']);
    }
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
        json_out(['ok' => false, 'error' => 'Email is switched off (MAIL_ENABLED is false).']);
    }
    // Composed by owner_mail_test_body() in mailer.php, so the owner can PREVIEW this
    // one alongside every other template and the render gate can prove it builds.
    $m = owner_mail_test_body();
    $res = smtp_send($to, people_display_name(admin_me() ?: []), $m['subject'], $m['text'], $m['html']);
    json_out(['ok' => !empty($res['ok']), 'error' => $res['error'] ?? null, 'to' => $to]);
}

// ---- Manage → Text messages --------------------------------------------
// The settings page reads its state from here rather than from the content GET,
// because the auth token must never leave the server: sms_status() reports only
// whether one is STORED. Same call answers "is it on", "which account", and
// "is a config.php const overriding all of this".
if ($action === 'sms_status') {
    require_once __DIR__ . '/sms.php';
    json_out(['ok' => true, 'sms' => sms_status()]);
}
// A test text to a number the OWNER types — never a guest's. This is the only
// way to find out that a Twilio number isn't SMS-capable, or that the account is
// still in trial and can only text verified numbers, without waiting for a real
// balance reminder to go missing. sms_send() carries Twilio's own sentence back
// on failure, which is what makes the answer actionable.
if ($action === 'sms_test') {
    require_once __DIR__ . '/sms.php';
    if (!sms_enabled()) {
        json_out(['ok' => false, 'error' => 'Text messages are not switched on yet — fill in all three Twilio details and tick the box first.']);
    }
    $to = clean($in['to'] ?? '');
    if ($to === '') {
        json_out(['ok' => false, 'error' => 'Type the mobile number to test.']);
    }
    if (sms_normalize_uk($to) === '') {
        json_out(['ok' => false, 'error' => "That doesn't look like a UK mobile number."]);
    }
    $res = sms_send($to, sms_body_test());
    json_out(['ok' => !empty($res['ok']), 'error' => $res['error'] ?? null, 'to' => sms_normalize_uk($to)]);
}

// ---- gather schema ------------------------------------------------------
$tables = [];
try {
    foreach (db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM) as $r) {
        $tables[strtolower($r[0])] = true;
    }
} catch (\Throwable $e) {
    json_out(['ok' => false, 'error' => 'Database unreachable: ' . $e->getMessage()], 500);
}

function table_cols($t)
{
    try {
        $o = [];
        foreach (
            db()
                ->query("SHOW COLUMNS FROM `$t`")
                ->fetchAll()
            as $c
        ) {
            $o[strtolower($c['Field'])] = true;
        }
        return $o;
    } catch (\Throwable $e) {
        return [];
    }
}
$bcols = isset($tables['bookings']) ? table_cols('bookings') : [];

// These settings are used by several independent checks on the same page.
content_prefetch(['apikey-tides', 'google-review-url', 'cron-last-run', 'cron-auth', 'mailbox-poll', 'mail-sent-days', 'backup-passphrase', 'backup-health']);
$checks = [];
function add(&$checks, $cat, $label, $status, $detail, $hint = '', array $extra = [])
{
    $checks[] = array_merge(['category' => $cat, 'label' => $label, 'status' => $status, 'detail' => $detail, 'hint' => $hint], $extra);
}
// Helper: a feature backed by one or more tables.
function tcheck(&$checks, $tables, $cat, $label, $needed, $okMsg)
{
    $missing = array_values(array_filter($needed, fn($t) => empty($tables[strtolower($t)])));
    if ($missing) {
        add(
            $checks,
            $cat,
            $label,
            'fail',
            'Missing table(s): ' . implode(', ', $missing),
            'Run migrate.php (deploys do this automatically).',
        );
    } else {
        add($checks, $cat, $label, 'ok', $okMsg);
    }
}
// Helper: a feature backed by booking column(s).
function ccheck(&$checks, $bcols, $cat, $label, $needed, $okMsg)
{
    $missing = array_values(array_filter($needed, fn($c) => empty($bcols[strtolower($c)])));
    if ($missing) {
        add(
            $checks,
            $cat,
            $label,
            'fail',
            'Missing column(s): ' . implode(', ', $missing),
            'Run migrate.php to apply the latest migrations.',
        );
    } else {
        add($checks, $cat, $label, 'ok', $okMsg);
    }
}

// ---- Core data ----------------------------------------------------------
tcheck(
    $checks,
    $tables,
    'Core',
    'Database & core tables',
    ['bookings', 'enquiries', 'guests', 'content', 'payments', 'properties'],
    'All core tables present.',
);

// ---- Feature tables -----------------------------------------------------
tcheck(
    $checks,
    $tables,
    'Features',
    'Guest messages & chat',
    ['messages', 'chat_threads'],
    'Messaging tables present.',
);
tcheck($checks, $tables, 'Features', 'Guest reviews', ['guest_reviews'], 'Reviews table present.');
tcheck($checks, $tables, 'Features', 'Guest photo wall', ['guest_photos'], 'Photos table present.');
tcheck($checks, $tables, 'Features', 'Newsletter', ['newsletter_subscribers'], 'Subscribers table present.');
tcheck($checks, $tables, 'Features', 'Waitlist', ['waitlist'], 'Waitlist table present.');
tcheck($checks, $tables, 'Features', 'Calendar (iCal) sync', ['ical_blocks'], 'Calendar-block table present.');
tcheck($checks, $tables, 'Features', 'Analytics', ['pageviews'], 'Analytics table present.');
tcheck($checks, $tables, 'Features', 'Expenses', ['expenses'], 'Expenses table present.');
tcheck($checks, $tables, 'Features', 'Seasonal rates', ['rate_seasons'], 'Seasons table present.');
tcheck($checks, $tables, 'Features', 'Passkeys', ['admin_passkeys', 'guest_passkeys'], 'Passkey tables present.');
tcheck($checks, $tables, 'Features', 'Tide widget cache', ['tide_cache'], 'Tide-cache table present.');

// ---- Migration-backed booking columns -----------------------------------
ccheck(
    $checks,
    $bcols,
    'Migrations',
    'Payment schedule & reminders',
    ['balance_requested_at', 'balance_reminded_at'],
    'Columns present.',
);
ccheck(
    $checks,
    $bcols,
    'Migrations',
    'Abandoned-payment recovery',
    ['deposit_requested_at', 'deposit_reminded_at'],
    'Columns present.',
);
ccheck($checks, $bcols, 'Migrations', 'Review request email', ['review_request_sent'], 'Column present.');
ccheck($checks, $bcols, 'Migrations', 'Pre-arrival emails', ['pre_arrival_sent'], 'Column present.');
ccheck($checks, $bcols, 'Migrations', 'Locked price snapshot', ['agreed_total', 'price_override'], 'Columns present.');

// ---- Configuration / integrations ---------------------------------------
$placeholderEmails = ['bookings@yourdomain.co.uk', 'sophia@yourdomain.co.uk', 'you@yourdomain.co.uk'];
$mailOn =
    defined('MAIL_ENABLED') &&
    MAIL_ENABLED &&
    defined('SMTP_USER') &&
    SMTP_USER &&
    !in_array(SMTP_USER, $placeholderEmails, true) &&
    defined('SMTP_PASS') &&
    SMTP_PASS &&
    SMTP_PASS !== 'CHANGE_ME';
add(
    $checks,
    'Email',
    'Outgoing email (SMTP)',
    $mailOn ? 'ok' : 'warn',
    $mailOn
        ? 'Configured — try the test email.'
        : 'Not configured: confirmations, reminders, digest, newsletter & review emails won\'t send.',
    $mailOn ? '' : 'Fill in the SMTP settings in config.php and set MAIL_ENABLED to true (SETUP-EMAIL.md).',
);

// Who a new enquiry reaches — the one back-office email that must always reach
// someone (each person chooses theirs; see People & access → Who gets which emails).
require_once __DIR__ . '/mailer.php';
$enqTo = array_values(array_filter(owner_recipients('enquiry'), fn($e) => !in_array(strtolower($e), $placeholderEmails, true)));
$ownerEmail = count($enqTo) > 0;
add(
    $checks,
    'Email',
    'Owner notifications & weekly digest',
    $ownerEmail ? 'ok' : 'warn',
    $ownerEmail
        ? 'New enquiries reach ' . count($enqTo) . ' address' . (count($enqTo) === 1 ? '' : 'es') . '.'
        : 'No real address gets the back office\'s emails — you won\'t get owner alerts or the Monday digest.',
    $ownerEmail ? '' : 'Add your email in Your details, or set OWNER_NOTIFY_EMAIL in config.php.',
);

$square = function_exists('square_enabled') && square_enabled();
add(
    $checks,
    'Payments',
    'Card payments (Square)',
    $square ? 'ok' : 'optional',
    $square
        ? 'Square is on — guests can pay deposits/balances by card.'
        : 'Off (optional). Deposit/balance requests and recovery emails are skipped.',
    $square ? '' : 'Fill in Square keys in config.php and set SQUARE_PAYMENTS_ENABLED to true (SETUP-SQUARE.md).',
);
// Automatic payment updates (webhook). Read-only: just reports whether the signing
// key is present. When absent, the on-view reconcile still fills fees/refund
// statuses in — so this is an "instant vs on-open" nicety, not an error.
if ($square) {
    $whOn = function_exists('square_webhook_signing_key') && square_webhook_signing_key() !== '';
    add(
        $checks,
        'Payments',
        'Automatic payment updates',
        $whOn ? 'ok' : 'optional',
        $whOn
            ? 'Connected — Square pushes settlement + refund updates live.'
            : 'Not connected. Fees + refund statuses still fill in when you open Payments.',
        $whOn ? '' : 'Open Manage → Payments and tap “Connect” to turn on instant updates.',
    );
}

$push = function_exists('wp_vapid_configured') && wp_vapid_configured();
add(
    $checks,
    'Notifications',
    'Web push (owner & guest alerts)',
    $push ? 'ok' : 'optional',
    $push ? 'VAPID keys configured.' : 'Off (optional). Owner alerts and guest notifications won\'t be delivered.',
    $push ? '' : 'Generate VAPID keys with vapid-keygen.php and paste them into config.php (SETUP-PUSH.md).',
);

$tideKey = trim(content_value('apikey-tides'));
add(
    $checks,
    'Integrations',
    'Tide data (WorldTides)',
    $tideKey !== '' ? 'ok' : 'optional',
    $tideKey !== ''
        ? 'API key set — tide widget & in-stay tides active.'
        : 'No key (optional). The tide widget and tide push stay hidden/idle.',
    $tideKey !== '' ? '' : 'Paste a free WorldTides key in Manage → API keys.',
);

$gReview = trim(content_value('google-review-url'));
add(
    $checks,
    'Integrations',
    'Google review link',
    $gReview !== '' ? 'ok' : 'optional',
    $gReview !== ''
        ? 'Set — review emails lead with a Google button.'
        : 'Not set (optional). Review emails use the on-site form only.',
    $gReview !== '' ? '' : 'Paste your Google "write a review" link in Manage → Reviews.',
);

// ---- Daily automation heartbeat -----------------------------------------
$attempts = [];
try {
    $attempts = job_health(db());
} catch (Throwable $e) {
    add($checks, 'Automation', 'Job history', 'warn', 'Job records unavailable');
}
foreach ($attempts as $job) {
    $state = $job['state'];
    $status = match ($state) {
        'done', 'skipped', 'running' => 'ok',
        'uncertain', 'blocked' => 'warn',
        default => 'fail',
    };
    $note = ucfirst($state);
    if ($job['duration_ms'] !== null) {
        $note .= ' · ' . round($job['duration_ms'] / 1000, 2) . 's';
    }
    if ($job['attempts'] > 1) {
        $note .= ' · ×' . $job['attempts'];
    }
    add($checks, 'Automation', $job['label'], $status, $note);
}
$backupHealth = content_json('backup-health', []);
$backupHealth = is_array($backupHealth) ? $backupHealth : [];
foreach (['lastRestore' => 'Backup restore test', 'lastSent' => 'Encrypted copy sent'] as $key => $label) {
    $when = strtotime((string) ($backupHealth[$key] ?? ''));
    $latest = !empty($backupHealth[$key === 'lastSent' ? 'offsite' : 'restoreChecked']);
    $fresh = $latest && $when && $when > time() - 8 * 86400;
    $detail = $when ? 'Last confirmed ' . gmdate('d M H:i', $when) . ' UTC' : 'No confirmation yet. Next scheduled backup will check this.';
    if (!$latest && !empty($backupHealth['verified'])) {
        $detail = $key === 'lastRestore' ? 'Database saved. The host could not confirm a temporary restore.'
            : 'Database saved. Check the backup passphrase, size and delivery settings.';
    }
    if ($key === 'lastSent' && !$fresh && !(defined('BACKUP_PASSPHRASE') && strlen((string) BACKUP_PASSPHRASE) >= 12)
        && content_value('backup-passphrase') === '') {
        $detail = 'Set a backup passphrase in Manage to enable encrypted delivery.';
    }
    add($checks, 'Automation', $label, $fresh ? 'ok' : 'warn', $detail);
}

// The single most important thing to know is silent: is the daily cron running?
// If it stops, pre-arrival emails, balance chasers, backups and re-invites all
// quietly stop with it. cron.php stamps 'cron-last-run' on every real run.
$jobAddress = cron_address(site_base_url());
$cronLast = content_value('cron-last-run');
$cronTs = $cronLast !== '' ? strtotime($cronLast) : false;
if ($cronTs === false) {
    add(
        $checks,
        'Automation',
        'Daily jobs (cron)',
        'warn',
        'No cron run recorded yet. If you have only just set it up, this clears after the first nightly run.',
        'Point a DAILY scheduled task at ' . $jobAddress,
    );
} else {
    $ageH = (time() - $cronTs) / 3600;
    $when = gmdate('D j M, H:i', $cronTs) . ' UTC';
    if ($ageH > 36) {
        add(
            $checks,
            'Automation',
            'Daily jobs (cron)',
            'fail',
            'Last ran ' .
                round($ageH) .
                'h ago (' .
                $when .
                ') — automation looks stopped. Pre-arrival emails, balance chasers, backups & re-invites are paused.',
            'Check the scheduled task at your host still points at ' . $jobAddress,
        );
    } else {
        add($checks, 'Automation', 'Daily jobs (cron)', 'ok', 'Last ran ' . $when . '.');
    }
}

// ---- The daily jobs' address --------------------------------------------
// The scheduler starts the jobs by asking for a web address, and the server logs
// every address. It must carry the job key (cron-lib.php), never the master key,
// which encrypts the door codes and private photos and signs every link the app
// sends. The old addresses still work so nothing stops; this row says when the
// scheduler still uses one, and hands over the new address (owner-only page).
$cronSeen = content_json('cron-auth', []);
if (cron_master_in_use(is_array($cronSeen) ? $cronSeen : [])) {
    add(
        $checks,
        'Automation',
        "Daily jobs' address",
        'warn',
        'Change your daily scheduled task in IONOS to the address below, so the master key stops appearing in the log the server keeps of every web address.',
        'Paste ' . $jobAddress . ' into the scheduled task.',
        ['copy' => $jobAddress],
    );
} else {
    add($checks, 'Automation', "Daily jobs' address", 'ok', 'The daily jobs start with their own key, so the master key is in no web address.');
}

// ---- Booking prices that lost their override ----------------------------
// A negotiated price whose price_override was lost reads as a different rental on
// different screens (booking_total_shape 'lost'). Migration-123 repaired the known
// cases; this says if any exist now. Read-only.
if (!empty($bcols['price_override']) && !empty($bcols['agreed_total'])) {
    try {
        $lost = 0;
        $q = db()->query("SELECT agreed_total, agreed_nightly, agreed_txn_fee, agreed_booking_fee, price_override
                          FROM bookings WHERE price_override IS NULL AND agreed_total > 0 AND check_out >= CURDATE()");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (booking_total_shape($r) === 'lost') { $lost++; }
        }
        add(
            $checks,
            'Data',
            'Booking prices',
            $lost ? 'warn' : 'ok',
            $lost
                ? $lost . ' upcoming booking(s) have an agreed total that matches neither the standard price nor standard + deposit, with no custom price recorded.'
                : 'Every upcoming booking\'s agreed total is consistent.',
            $lost ? 'Open them and re-enter the agreed price in Edit so the screens agree.' : '',
        );
    } catch (Throwable $e) {
        // best-effort: a diagnostics line must never break the page
    }
}

// ---- Reply-by-email ------------------------------------------------------
// Three states: webhook route (REPLY_INBOX), zero-setup POP3 (auto), or off.
require_once __DIR__ . '/chat-lib.php';
$replyWebhook = defined('REPLY_INBOX') && REPLY_INBOX && strpos(REPLY_INBOX, '@') !== false;
if ($replyWebhook) {
    add(
        $checks,
        'Email',
        'Reply-by-email',
        'ok',
        'On (inbound route) — replies to a message alert reach the guest on the website and by email, via ' .
            REPLY_INBOX .
            '.',
    );
} elseif (function_exists('mailbox_auto_enabled') && mailbox_auto_enabled()) {
    // Report the LAST poll's outcome (no live socket here, so Health check stays fast).
    $ps = content_json('mailbox-poll', []);
    $err = is_array($ps) ? $ps['error'] ?? '' : '';
    $when = is_array($ps) && !empty($ps['at']) ? gmdate('j M, H:i', (int) $ps['at']) . ' UTC' : 'not yet';
    $last = is_array($ps) && isset($ps['last']) && is_array($ps['last']) ? $ps['last'] : null;
    $lastLine = '';
    if ($last) {
        $rmap = [
            'delivered' => 'delivered to the guest',
            'empty-after-strip' => 'reply was empty after trimming the quote (nothing to send)',
            'sender-not-owner' => 'came from an address not on your notification list',
            'no-thread-token' => 'was not a reply to a website message',
        ];
        $lastLine =
            ' Last reply seen (' .
            htmlspecialchars($last['from'] ?? '') .
            '): ' .
            ($rmap[$last['reason'] ?? ''] ?? ($last['reason'] ?? '')) .
            '.';
    }
    if ($err) {
        add(
            $checks,
            'Email',
            'Reply-by-email (auto)',
            'warn',
            'On, but the last mailbox check failed: ' .
                $err .
                ' (host ' .
                mailbox_pop_host() .
                '). Replies still work from the back office.',
            'Confirm your mailbox allows POP3, or set MAIL_POP_HOST. See SETUP-REPLY-EMAIL.md.',
        );
    } else {
        add(
            $checks,
            'Email',
            'Reply-by-email (auto)',
            'ok',
            'On — reply to a "new website message" email and the guest gets it on the website and by email. Reads ' .
                SMTP_USER .
                ' via ' .
                mailbox_pop_host() .
                ' (last checked ' .
                $when .
                ').' .
                $lastLine,
        );
    }
} else {
    add(
        $checks,
        'Email',
        'Reply-by-email',
        'warn',
        'Off — set up SMTP email first, and it turns on automatically (reply straight from your inbox).',
        'See SETUP-REPLY-EMAIL.md.',
    );
}

$secretOk =
    defined('APP_SECRET') &&
    APP_SECRET &&
    APP_SECRET !== 'change-this-to-a-long-random-string' &&
    strlen(APP_SECRET) >= 16;
add(
    $checks,
    'Security',
    'APP_SECRET',
    $secretOk ? 'ok' : 'fail',
    $secretOk
        ? 'A strong secret is set.'
        : 'APP_SECRET is the default/too short — cron links, pay tokens and iCal links are guessable.',
    $secretOk ? '' : 'Set a long random APP_SECRET in config.php.',
);

// The reply-by-email WEBHOOK authenticates with ?key=. Without its own
// INBOUND_SECRET it falls back to APP_SECRET — the master key that signs every
// pay, invoice and iCal link — and that URL is stored at the mail provider.
if (defined('REPLY_INBOX') && REPLY_INBOX) {
    $inbOk = defined('INBOUND_SECRET') && INBOUND_SECRET && (!defined('APP_SECRET') || INBOUND_SECRET !== APP_SECRET);
    add(
        $checks,
        'Security',
        'Reply-by-email secret',
        $inbOk ? 'ok' : 'warn',
        $inbOk ? 'The inbound mail webhook has its own secret.' : 'The inbound mail webhook is using APP_SECRET, so the master key sits in a URL at your mail provider.',
        $inbOk ? '' : 'Set a separate INBOUND_SECRET in config.php and update the webhook URL at the provider.',
    );
}

// THE PHP THE SITE RUNS ON (PHP2Shell, 21/10/2026): whether it has the fix, which only the
// host can install, and while it does not, whether the temporary workaround in .user.ini
// (session upload progress off) is in force. status-lib.php decides the words.
require_once __DIR__ . '/status-lib.php';
$phpRows = status_php_rows(PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION, [
    'off' => !filter_var(ini_get('session.upload_progress.enabled'), FILTER_VALIDATE_BOOLEAN),
    'file' => is_file(__DIR__ . '/.user.ini'),
    'reads' => in_array(PHP_SAPI, ['cgi-fcgi', 'fpm-fcgi'], true) && ini_get('user_ini.filename') === '.user.ini',
    'ttl' => (int) ini_get('user_ini.cache_ttl'),
]);
foreach ($phpRows as [$phpLabel, $phpStatus, $phpDetail]) {
    add($checks, 'Security', $phpLabel, $phpStatus, $phpDetail);
}

// THE SERVER FILE CHECK's last report (the weekly GitHub job compares every file on the
// host with what the deploy uploaded). No row until it has run once.
try {
    $scRow = db()->query("SELECT summary, severity, meta, created_at FROM activity_log WHERE action = 'server.check' ORDER BY id DESC LIMIT 1")->fetch();
} catch (\Throwable $e) {
    $scRow = false;
}
// The site looks up, in its own folder, whether what the check named is still there.
require_once __DIR__ . '/retired-lib.php';
$sc = status_server_check_row(is_array($scRow) ? $scRow : null, time(), fn($p) => file_exists(__DIR__ . '/' . $p), RETIRED_FILES);
if ($sc) {
    add($checks, 'Security', $sc[0], $sc[1], $sc[2], $sc[3]);
}

// A NARROWER OUTSIDE-CODE RULE ON TRIAL (first used for the security leftovers' Step 5,
// now enforced): what it would have stopped in the last week, so it can be switched on
// with the facts in front of you. Shown only while a trial runs (csp-trial.php, from
// htaccess.txt).
$cspTrial = is_file(__DIR__ . '/csp-trial.php') ? (string) (@include __DIR__ . '/csp-trial.php') : '';
if ($cspTrial !== '') {
    $seen = [];
    try {
        $seen = db()
            ->query("SELECT summary, MAX(created_at) AS at FROM activity_log WHERE action = 'csp.trial' AND created_at > (NOW() - INTERVAL 7 DAY) GROUP BY summary ORDER BY at DESC LIMIT 20")
            ->fetchAll();
    } catch (\Throwable $e) {
    }
    $what = function ($summary) {
        $parts = explode(' → ', preg_replace('/^Narrower rule would stop /', '', (string) $summary), 2);
        $dir = $parts[0] ?? '';
        $noun = preg_match('/^(script|worker)/', $dir) ? 'a script' : (preg_match('/^style/', $dir) ? 'a stylesheet' : ($dir === 'img-src' ? 'an image' : ($dir === 'connect-src' ? 'a download' : ($dir === 'font-src' ? 'a font' : 'something'))));
        return $noun . ' from ' . ($parts[1] ?? '?');
    };
    $list = array_map(fn($r) => $what($r['summary'] ?? ''), $seen);
    $n = count($list);
    add(
        $checks,
        'Security',
        'Outside code rule (on trial)',
        $n ? 'warn' : 'ok',
        $n
            ? ($n === 1 ? 'Would have stopped ' . $list[0] . ' in the last 7 days.' : 'Would have stopped ' . $n . ' things in the last 7 days, including ' . $list[0] . '. All of them: ' . implode('; ', $list) . '.')
            : 'Nothing in the last 7 days would have been stopped by the narrower rule.',
        $n ? 'If any of these is one of the site\'s own libraries, its address belongs in the rule before it is switched on.' : '',
    );
}

// ---- Real visitors: how fast the site was in their own browsers (perf-lib.php) ----
// A check only once a figure has enough visits behind it this week (PERF_MIN_N), and
// a warning only when a figure is poor for 1 in 4 visits: a quiet week is not a fault.
require_once __DIR__ . '/perf-lib.php';
$perf = perf_status();
if ($perf && $perf['judged']) {
    add($checks, 'Website', 'Real visitors', $perf['poor'] ? 'warn' : 'ok', $perf['sentence']);
}

// ---- Welcome book (content-backed, no table) ----------------------------
add(
    $checks,
    'Features',
    'Welcome book',
    isset($tables['content']) ? 'ok' : 'fail',
    isset($tables['content'])
        ? 'Content storage available (edit per cottage in Preferences).'
        : 'Content table missing.',
    isset($tables['content']) ? '' : 'Run migrate.php.',
);

$summary = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'optional' => 0];
foreach ($checks as $c) {
    $summary[$c['status']] = ($summary[$c['status']] ?? 0) + 1;
}

// ---- Insights: operational signals beyond the pass/fail checks above. Every
// query is individually guarded so a missing table/column can never break the
// diagnostics response (which also drives the header health pill).
$insights = [];
// 1) Recent issues — errors/warnings captured in the activity log.
try {
    $w = db()
        ->query("SELECT COUNT(*) c, MAX(created_at) m FROM activity_log WHERE severity = 'warn' AND created_at >= (NOW() - INTERVAL 7 DAY)")
        ->fetch();
    $anyW = db()->query("SELECT MAX(created_at) m FROM activity_log WHERE severity = 'warn'")->fetch();
    $insights['issues'] = [
        'warn7d' => (int) ($w['c'] ?? 0),
        'lastWarn' => $w['m'] ?? null,
        'lastWarnEver' => $anyW['m'] ?? null,
    ];
} catch (\Throwable $e) {
}
// 2) Automation — the daily cron heartbeat + recent job failures.
try {
    $cl = content_value('cron-last-run');
    $jf = db()
        ->query("SELECT COUNT(*) c FROM activity_log WHERE action = 'cron.job_fail' AND created_at >= (NOW() - INTERVAL 2 DAY)")
        ->fetch();
    $insights['automation'] = [
        'lastRun' => $cl !== '' ? $cl : null,
        'jobs' => count(daily_jobs()),
        'recentFails' => (int) ($jf['c'] ?? 0),
    ];
} catch (\Throwable $e) {
    $insights['automation'] = ['lastRun' => content_value('cron-last-run') ?: null, 'jobs' => count(daily_jobs()), 'recentFails' => 0];
}
$insights['automation']['attempts'] = $attempts;
try {
    $history = job_history(db());
    $insights['automation']['history'] = $history;
    $insights['automation']['external'] = defined('CRON_HEARTBEAT_URL') && CRON_HEARTBEAT_URL;
    $gaps = array_filter($history, fn($day) => in_array($day['state'], ['missed', 'overdue'], true));
    if ($gaps) {
        add($checks, 'Automation', 'Missed days', 'warn', implode(', ', array_column($gaps, 'day')) . ' UTC. Review any outstanding guest or payment work.');
    }
} catch (Throwable $e) {
}
try {
    $insights['slow'] = db()->query('SELECT route, SUM(breaches) AS breaches, MAX(max_query_ms) AS queryMs, MAX(max_request_ms) AS requestMs
        FROM slow_endpoints WHERE day_utc >= UTC_DATE() - INTERVAL 6 DAY GROUP BY route ORDER BY breaches DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $insights['slow'] = [];
}
// 3) Calendar (iCal) sync — connected feeds + imported blocks + last import.
$feedLists = [];
try {
    $feeds = 0;
    foreach (db()->query("SELECT item_key, item_value FROM content WHERE item_key LIKE 'ical-feeds-%'") as $r) {
        // DECRYPT it: `ical-feeds-*` is a PRIVATE key (content_set_secret), so the
        // raw column is ciphertext and json_decode returned null on every row —
        // Status reported "No external feeds connected" while the feeds were syncing
        // normally, which is the one page an owner opens to find out whether they are.
        $arr = json_decode(decrypt_value((string) $r['item_value']), true);
        if (is_array($arr)) {
            $feedLists[$r['item_key']] = $arr;
            $feeds += count($arr);
        }
    }
    $b = db()->query('SELECT COUNT(*) c, MAX(updated_at) m FROM ical_blocks')->fetch();
    // The action prefix also matches years of successful imports. Scan
    // only the past three days, keeping all historical failure spellings.
    $ie = db()
        ->query("SELECT COUNT(*) c FROM activity_log USE INDEX (idx_activity_created) WHERE action LIKE 'ical%fail%' AND created_at >= (NOW() - INTERVAL 3 DAY)")
        ->fetch();
    $insights['ical'] = [
        'feeds' => $feeds,
        'blocks' => (int) ($b['c'] ?? 0),
        'lastImport' => $b['m'] ?? null,
        'recentErrors' => (int) ($ie['c'] ?? 0),
    ];
} catch (\Throwable $e) {
}
// 4) Storage — database size + the uploads/ folder (photos, hero, attachments).
try {
    $dbRow = db()
        ->query('SELECT SUM(data_length + index_length) b FROM information_schema.tables WHERE table_schema = DATABASE()')
        ->fetch();
    $up = 0;
    $root = __DIR__ . '/uploads';
    if (is_dir($root)) {
        $n = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $up += $f->getSize();
            }
            if (++$n > 20000) {
                break; // safety cap — never let a runaway scan hold the request
            }
        }
    }
    $insights['storage'] = ['dbBytes' => (int) ($dbRow['b'] ?? 0), 'uploadsBytes' => $up];
    $insights['storage']['next90'] = storage_projection(db());
} catch (\Throwable $e) {
}
// 5) Deliverability — failed email sends logged in the last week.
try {
    $ef = db()
        ->query("SELECT COUNT(*) c, MAX(created_at) m FROM activity_log WHERE action = 'email.fail' AND created_at >= (NOW() - INTERVAL 7 DAY)")
        ->fetch();
    $insights['email'] = ['fails7d' => (int) ($ef['c'] ?? 0), 'lastFail' => $ef['m'] ?? null];
} catch (\Throwable $e) {
}

// 6) THE STATUS PAGE'S OWN READS (the approved redesign): the week's warnings
//    grouped with a verdict, a seven-day trace per vital, every calendar feed, the
//    newest backup and how much the uploads grew. Each is guarded on its own.
require_once __DIR__ . '/status-lib.php';
$today7 = date('Y-m-d');
try {
    $wr = db()->query("SELECT action, summary, DATE(created_at) day FROM activity_log WHERE severity = 'warn' AND created_at >= (CURDATE() - INTERVAL 6 DAY)")->fetchAll(PDO::FETCH_ASSOC);
    $insights['week'] = status_week($wr, $today7);
} catch (\Throwable $e) {
}
try {
    $cr = db()->query("SELECT created_at FROM activity_log WHERE action = 'cron.run' AND created_at >= (CURDATE() - INTERVAL 6 DAY)")->fetchAll(PDO::FETCH_COLUMN);
    if (isset($insights['automation'])) {
        $insights['automation']['days'] = status_daily($cr, $today7);
    }
    $is = db()->query("SELECT created_at FROM activity_log WHERE action = 'ical.sync' AND created_at >= (CURDATE() - INTERVAL 6 DAY)")->fetchAll(PDO::FETCH_COLUMN);
    if (isset($insights['ical'])) {
        $insights['ical']['days'] = status_daily($is, $today7);
    }
} catch (\Throwable $e) {
}
try {
    $sentDays = content_json('mail-sent-days', []);
    $sentDays = is_array($sentDays) ? $sentDays : [];
    $sd = [];
    $base7 = strtotime($today7 . ' 12:00:00 UTC');
    for ($i = 6; $i >= 0; $i--) {
        $sd[] = (int) ($sentDays[gmdate('Y-m-d', $base7 - $i * 86400)] ?? 0);
    }
    $insights['email'] = array_merge($insights['email'] ?? [], ['sent7d' => array_sum($sd), 'days' => $sd]);
} catch (\Throwable $e) {
}
try {
    $feedsOut = [];
    $cotSet = [];
    $lastOk = '';
    $propsList = db()->query('SELECT prop_key FROM properties WHERE archived_at IS NULL')->fetchAll(PDO::FETCH_COLUMN);
    content_prefetch(array_map(fn($pk) => 'ical-status-' . $pk, $propsList));
    foreach ($propsList as $pk) {
        $fl = $feedLists['ical-feeds-' . $pk] ?? [];
        $stat = content_json('ical-status-' . $pk, []);
        $src = is_array($stat) && is_array($stat['sources'] ?? null) ? $stat['sources'] : [];
        foreach ($fl as $f) {
            if (empty($f['url'])) {
                continue;
            }
            $s0 = $src[$f['source']] ?? null;
            $feedsOut[] = [
                'cottage' => prop_display($pk)['name'] ?: $pk,
                'source' => (string) $f['source'],
                'ok' => $s0 ? (bool) $s0['ok'] : null,
                'at' => $s0['at'] ?? null,
                'okAt' => $s0['ok_at'] ?? null,
                'events' => (int) ($s0['events'] ?? 0),
            ];
            $cotSet[$pk] = true;
            if ($s0 && (string) ($s0['ok_at'] ?? '') > $lastOk) {
                $lastOk = (string) $s0['ok_at'];
            }
        }
    }
    if (isset($insights['ical'])) {
        $insights['ical']['list'] = $feedsOut;
        $insights['ical']['cottages'] = count($cotSet);
        // "Synced" means the last import that WORKED, from each feed's own record.
        // The newest block's timestamp stood in for it, and the sync no longer
        // rewrites a calendar that has not changed, so that would age a healthy
        // feed. It stays the answer only on an install with no record yet.
        if ($lastOk !== '') {
            $insights['ical']['lastImport'] = $lastOk;
        }
    }
} catch (\Throwable $e) {
}
try {
    $bdir = __DIR__ . '/backups';
    $bf = glob($bdir . '/chb-backup-*.sql.gz') ?: [];
    usort($bf, fn($x, $y) => filemtime($y) <=> filemtime($x));
    $passSet = (defined('BACKUP_PASSPHRASE') && strlen((string) BACKUP_PASSPHRASE) >= 12) || strlen((string) content_value('backup-passphrase')) > 0;
    $insights['backup'] = [
        'health' => $backupHealth,
        'at' => $bf ? date('Y-m-d H:i:s', filemtime($bf[0])) : null,
        'bytes' => $bf ? filesize($bf[0]) : 0,
        'encrypted' => $passSet,
        'days' => status_daily(array_map(fn($f) => date('Y-m-d', filemtime($f)), $bf), $today7),
    ];
} catch (\Throwable $e) {
}
try {
    if (isset($insights['storage']) && is_dir(__DIR__ . '/uploads')) {
        $grew = 0;
        $cut = time() - 30 * 86400;
        $n = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/uploads', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getMTime() >= $cut) {
                $grew += $f->getSize();
            }
            if (++$n > 20000) {
                break;
            }
        }
        $insights['storage']['grew30d'] = $grew;
    }
} catch (\Throwable $e) {
}

if ($perf) {
    $insights['perf'] = $perf;
}
json_out(['ok' => true, 'summary' => $summary, 'checks' => $checks, 'mail_ready' => $mailOn, 'insights' => $insights]);
