<?php
// ============================================================
//  backup.php — weekly database backup.
//
//  Dumps every table with plain PDO (shared hosting has no mysqldump), gzips
//  it, keeps the last 8 dumps in backups/ (blocked from the web by
//  backups/.htaccess) and emails the fresh dump (encrypted) to whoever gets the backup — so a
//  copy always lives OFF the host. Bookings and payment history are the one
//  part of the site that can't be rebuilt; this is the insurance.
//
//  Cron (via cron.php, daily): runs on Mondays, once per ISO week.
//    backup.php?cron=JOB_KEY
//  Admin (Settings → Health check):
//    POST {action:'run'}      -> back up right now (ignores the weekly gate)
//    POST {action:'status'}   -> list stored backups
//    GET  ?action=download    -> stream the newest dump
// ============================================================
//  uploads/ (guest photos, hero images, chat attachments) is covered by a
//  separate FILES archive: a zip of the whole folder, rebuilt on the weekly
//  run only when something changed, newest 2 kept in backups/. Too big to
//  email, so the weekly email nudges the owner to download it now and then
//  (POST {action:'run_files'} / GET ?action=download_files, and the same
//  Health-check card in Settings).
require_once __DIR__ . '/db.php';

$in = body();
$action = $_GET['action'] ?? ($in['action'] ?? '');
$isCron = cron_request_ok();
if ($isCron && $action === 'verify' && isset($_GET['rehearse'])) {
    $action = 'rehearse';
}
// ONLY THE DOWNLOADS ARE READS. require_admin() enforces CSRF on a POST, so a
// signed-in owner's browser could be made to RUN a backup (and email it) by a
// link on another site — a GET carries the session cookie under SameSite=Lax.
// Everything that does work must arrive as a POST, unless it is the cron.
$readOnly = in_array($action, ['download', 'download_files', 'status'], true);
if (!$isCron && !$readOnly && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['error' => 'This action needs a POST.'], 405);
}

$dir = __DIR__ . '/backups';

require_once __DIR__ . '/backup-store.php';

// ---- Admin: stream the newest dump for download ----
if ($action === 'download') {
    require_admin();
    $f = chb_backup_latest($dir);
    if (!$f) {
        json_out(['error' => 'No backup stored yet — run one from Health check first.'], 404);
    }
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . basename($f) . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit();
}

// ---- Admin: stream the newest FILES archive for download ----
if ($action === 'download_files') {
    require_admin();
    $f = chb_files_latest($dir);
    if (!$f) {
        json_out(['error' => 'No files archive stored yet — run one from Health check first.'], 404);
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($f) . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit();
}

// ---- Admin: list what's stored ----
if ($action === 'status') {
    require_admin();
    $files = array_map(
        fn($f) => ['file' => basename($f), 'bytes' => filesize($f), 'at' => date('Y-m-d H:i', filemtime($f))],
        array_reverse(glob($dir . '/chb-backup-*.sql.gz') ?: []),
    );
    $fz = chb_files_latest($dir);
    json_out([
        'ok' => true,
        'backups' => array_slice($files, 0, 8),
        'files_backup' => $fz
            ? ['file' => basename($fz), 'bytes' => filesize($fz), 'at' => date('Y-m-d H:i', filemtime($fz))]
            : null,
    ]);
}

// ---- Admin: verify the newest stored backup on demand ----
if ($action === 'verify') {
    require_admin();
    $f = chb_backup_latest($dir);
    if (!$f) {
        json_out(['error' => 'No backup stored yet — run one first.'], 404);
    }
    $v = chb_backup_verify($f);
    if (empty($v['ok'])) {
        log_activity('system', 'backup.verify_fail', 'Backup verification FAILED — ' . ($v['error'] ?? 'unknown'), ['severity' => 'action', 'entity' => 'backup']);
        json_out(['ok' => false, 'file' => basename($f), 'error' => $v['error'] ?? 'Verification failed']);
    }
    json_out([
        'ok' => true,
        'file' => basename($f),
        'tables' => $v['tables'],
        'bytes' => $v['bytes'],
        'has_bookings' => $v['has_bookings'],
    ]);
}

// ---- Run a backup: cron (weekly gate) or admin (forced) ----
if (!$isCron) {
    require_admin(); // admin session + CSRF for the manual run (cron uses the job key)
}
$force = $action === 'run' || !empty($_GET['force']);

// Both manual and scheduled archive writers use this same connection lock.
// Cron path: once per ISO week, from Monday — on the first run of the week, so a
// Monday with no cron run no longer means no off-site copy that week. One run at a
// time (two would email two backups).
$week = date('o-\WW');
try {
    if ((string) db()->query("SELECT GET_LOCK('chb_backup_run', 0)")->fetchColumn() !== '1') {
        json_out(['ok' => false, 'error' => 'A backup is already running.'], 409);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Backup lock unavailable.'], 503);
}
// ---- Admin: archive uploads/ right now ----
if ($action === 'run_files') {
    require_admin();
    $r = chb_files_backup_write($dir, true);
    if (empty($r['ok'])) {
        log_activity('system', 'backup.files_fail', 'Files archive FAILED — ' . ($r['error'] ?? 'unknown'), ['severity' => 'action', 'entity' => 'backup']);
        json_out(['ok' => false, 'error' => $r['error'] ?? 'Files archive failed'], 500);
    }
    if (empty($r['file'])) {
        json_out(['ok' => true, 'ran' => false, 'reason' => $r['reason'] ?? 'No uploads to archive.']);
    }
    // chb_files_backup_write verified every entry before publishing.
    log_activity('system', 'backup.files_run', 'Uploads archived (' . number_format(($r['bytes'] ?? 0) / 1048576, 1) . ' MB, ' . (int) ($r['files'] ?? 0) . ' files)', ['entity' => 'backup']);
    json_out(['ok' => true, 'ran' => true, 'file' => basename($r['file']), 'bytes' => $r['bytes'], 'files' => $r['files'], 'verified' => true, 'verify_error' => null]);
}

require_once __DIR__ . '/archive-store.php';
$history = content_json('backup-health', []);
$history = is_array($history) ? $history : [];
// A missing restore confirmation can be repaired independently. This path
// never sends anything, changes the week marker or runs another scheduled job.
if ($action === 'rehearse') {
    if (!$isCron && !admin_can('owner')) {
        json_out(['error' => 'Owner access required.'], 403);
    }
    if (substr($history['lastFullRestore'] ?? '', 0, 7) === gmdate('Y-m') && !empty($history['restoreChecked'])) {
        json_out(['ok' => true, 'restored' => true, 'skipped' => 'already-checked']);
    }
    @set_time_limit(300);
    $result = chb_backup_write($dir, true);
    if (empty($result['ok']) || empty($result['restored'])) {
        json_out(['ok' => false, 'error' => 'The host could not verify a restore into temporary tables.'], 503);
    }
    $history['lastFullRestore'] = $history['lastRestore'] = gmdate('c');
    $history['restoreChecked'] = true;
    content_set_scalar('backup-health', $history);
    json_out(['ok' => true, 'restored' => true]);
}
if (!$force && content_value('backup-last-week') === $week) {
    if (archive_enabled() && empty($history['archiveOk']) && ($latest = chb_backup_latest($dir))) {
        archive_snapshot($latest, $history);
        if (empty($history['archiveOk'])) {
            json_out(['ok' => false, 'error' => 'Archive verification still due.'], 500);
        }
    }
    // A file failure must not prevent delivery of the database snapshot.
    // After that delivery, retry only the files, never the database email.
    if (($history['filesOk'] ?? true) === false) {
        try {
            $files = chb_files_backup_write($dir);
        } catch (Throwable $e) {
            $files = ['ok' => false];
        }
        if (empty($files['ok'])) {
            json_out(['ok' => false, 'error' => 'Uploads archive still due.'], 500);
        }
        $history['filesOk'] = true;
        $history['lastPhotos'] = gmdate('c');
        content_set_scalar('backup-health', $history);
        json_out(['ok' => true, 'ran' => true, 'files_ran' => true]);
    }
    json_out(['ok' => true, 'ran' => false, 'reason' => 'already ran this week']);
}
@set_time_limit(300);
$full = substr((string) ($history['lastFullRestore'] ?? ''), 0, 7) !== gmdate('Y-m');
try {
    $res = chb_backup_write($dir, $full);
} catch (Throwable $e) {
    $res = ['ok' => false, 'error' => 'Could not create or verify the database snapshot.'];
}
if (!$res['ok']) {
    log_activity('system', 'backup.fail', $res['error'], ['severity' => 'action', 'entity' => 'backup']);
    json_out(['ok' => false, 'error' => $res['error'], 'retryable' => true], 500);
}
$verify = $res['verify'];

// Refresh the uploads archive on the same weekly beat (skips itself when no
// upload changed). A failure here never blocks the DB backup — just log it.
$filesRes = ['ok' => true, 'ran' => false];
try {
    $filesRes = chb_files_backup_write($dir);
    if (empty($filesRes['ok'])) {
        log_activity('system', 'backup.files_fail', 'Files archive FAILED — ' . ($filesRes['error'] ?? 'unknown'), ['severity' => 'action', 'entity' => 'backup']);
    } elseif (!empty($filesRes['ran'])) {
        log_activity('system', 'backup.files_run', 'Uploads archived (' . number_format(($filesRes['bytes'] ?? 0) / 1048576, 1) . ' MB, ' . (int) ($filesRes['files'] ?? 0) . ' files)', ['entity' => 'backup']);
    }
} catch (\Throwable $e) {
    $filesRes = ['ok' => false];
    log_activity('system', 'backup.files_fail', 'Files archive could not be built', ['severity' => 'action', 'entity' => 'backup']);
}

// Record a pending offsite result before attempting delivery, so even a
// timeout cannot leave last week's success showing for the new snapshot.
$history['verified'] = gmdate('c');
$history['offsite'] = false;
$history['filesOk'] = !empty($filesRes['ok']);
$history['restoreChecked'] = $res['restored'];
if ($res['restored']) {
    $history['lastRestore'] = gmdate('c');
    if ($full) {
        $history['lastFullRestore'] = $history['lastRestore'];
    }
}
if (!empty($filesRes['ok']) && !empty($filesRes['file'])) {
    $history['lastPhotos'] = gmdate('c');
}
content_set_scalar('backup-health', $history);
content_set_scalar('backup-last-week', $week);

// Email the dump to the owner so a copy lives off the host (best-effort; the
// stored copy above already succeeded). Attachments cap out well below what
// this database produces, but guard anyway.
$emailed = false;
$emailErr = null;
try {
    require_once __DIR__ . '/mailer.php';
    // To each person with full access who chose the backup (the first owner if
    // nobody has): never to the extra addresses, which aren't anyone's sign-in.
    if (owner_recipients('backup') && $res['bytes'] < 8 * 1024 * 1024) {
        require_once __DIR__ . '/backup-crypt.php';
        $nice = number_format($res['bytes'] / 1024, 0) . ' KB';
        // Photos/uploads are archived on the host but too big to attach —
        // remind the owner to pull a copy down now and then.
        $fz = chb_files_latest($dir);
        $filesNote = $fz
            ? 'Your photos and uploads are archived separately on the host (' .
                number_format(filesize($fz) / 1048576, 1) .
                ' MB) — download a copy occasionally from Settings → Health check → "Download files".'
            : '';
        // THE DUMP IS ENCRYPTED OR IT IS NOT ATTACHED. This file is every guest's
        // name, email, phone, address and message history, and an emailed copy
        // lives in a mailbox for ever. So: passphrase set and encryption working
        // → send the ciphertext with its recovery command; anything else → send
        // the REPORT with no attachment and say why. There is deliberately no
        // path back to a plaintext attachment, including when the passphrase is
        // missing, too short, or unreadable — "we couldn't encrypt it" must
        // never degrade into "here is everything about your guests".
        $pass = (string) content_value('backup-passphrase');
        if (defined('BACKUP_PASSPHRASE') && trim((string) BACKUP_PASSPHRASE) !== '') {
            $pass = (string) BACKUP_PASSPHRASE; // a config const wins, like every other secret here
        }
        $why = backup_crypt_available()
            ? backup_pass_problem($pass)
            : "This server can't encrypt (its OpenSSL support is missing).";
        $blob = $why === '' ? backup_encrypt(file_get_contents($res['file']), $pass) : '';
        $atts = [];
        $encNote = '';
        if ($blob !== '' && backup_decrypt($blob, $pass) !== file_get_contents($res['file'])) {
            $blob = '';
            $why = 'The encrypted copy could not be verified.';
        }
        if ($blob !== '') {
            $encName = basename($res['file']) . '.enc';
            $atts[] = ['filename' => $encName, 'mime' => 'application/octet-stream', 'content' => $blob];
            $encNote = 'Attached and encrypted with your backup passphrase. To open it: '
                . backup_recovery_command($encName)
                . ' — then unzip as usual. Keep the passphrase somewhere other than this inbox.';
        } else {
            $encNote = 'No copy is attached: ' . $why
                . ' The backup is safe on the server — set a passphrase in Manage → Backups to have it emailed to you encrypted,'
                . ' or download it from there whenever you like.';
        }
        // Composed by backup_report_body() in mailer.php — previewable, and the render
        // gate proves it builds. The attachment stays here: it is a file, not content.
        $m = backup_report_body($nice, trim($filesNote . ' ' . $encNote));
        $r = send_people('backup', $m['subject'], $m['text'], $m['html'], ['attachments' => $atts]);
        $emailed = !empty($r['ok']);
        $emailErr = $r['error'] ?? null;
    }
} catch (\Throwable $e) {
    $emailErr = $e->getMessage();
}

$sentCopy = $emailed && !empty($blob);
if ($sentCopy) {
    $history['offsite'] = true;
    $history['lastSent'] = gmdate('c');
    content_set_scalar('backup-health', $history);
}
if (!$sentCopy) {
    log_activity('system', 'backup.offsite', 'No encrypted backup confirmed by the email service', ['severity' => 'warn', 'entity' => 'backup']);
}
archive_snapshot($res['file'], $history);
if (archive_enabled() && empty($history['archiveOk'])) {
    json_out(['ok' => false, 'error' => 'Encrypted archive unconfirmed. Local snapshot retained.'], 500);
}
$verifyNote = !empty($verify['ok']) ? ' — verified, ' . (int) $verify['tables'] . ' tables' : ' — VERIFY FAILED';
log_activity('system', 'backup.run', 'Database backup created (' . number_format($res['bytes'] / 1024, 0) . ' KB)' . $verifyNote, ['entity' => 'backup']);
if (empty($filesRes['ok'])) {
    // A scheduled retry sees the week marker and can only rebuild uploads.
    json_out(['ok' => false, 'error' => 'Database verified. Files archive still due.', 'retryable' => $isCron && !$force], 500);
}
json_out([
    'ok' => true,
    'ran' => true,
    'file' => basename($res['file']),
    'bytes' => $res['bytes'],
    'verified' => !empty($verify['ok']),
    'verify_error' => $verify['error'] ?? null,
    'tables' => $verify['tables'] ?? null,
    'restore_checked' => $res['restored'],
    'emailed' => $emailed,
    // Stated so the owner (and the gate) can tell a report-only email from one
    // carrying the encrypted dump — "emailed" alone can't say which.
    'attached_encrypted' => isset($blob) && $blob !== '',
    'email_error' => $emailErr,
    'files_ran' => !empty($filesRes['ran']),
    'files_bytes' => $filesRes['bytes'] ?? null,
]);
