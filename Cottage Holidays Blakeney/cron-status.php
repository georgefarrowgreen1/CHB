<?php
// ============================================================
//  cron-status.php — has the daily cron been running? (admin, read-only)
//  The dashboard polls this and shows a warning banner if the automation
//  has gone quiet, so the owner notices BEFORE a guest misses a pre-arrival
//  email, a balance chaser, or a backup.
//
//  GET/POST → {ok, lastRun, ageHours|null, stale, everRan, heartbeat}
//  stale = true once it's been more than ~36h (a daily cron should be <26h).
// ============================================================
require_once __DIR__ . '/db.php';

// The payload, as a function so admin-bootstrap.php can serve the SAME data in
// its combined back-office boot response. Caller must require_admin.
function cron_status_payload()
{
    $last = content_value('cron-last-run'); // ISO-8601 UTC, or '' if never
    $ageHours = null;
    $stale = true;
    $everRan = false;
    if ($last !== '') {
        $ts = strtotime($last);
        if ($ts !== false) {
            $everRan = true;
            $ageHours = round((time() - $ts) / 3600, 1);
            $stale = $ageHours > 36; // a daily job should reappear within ~26h
        }
    }
    return [
        'ok' => true,
        'lastRun' => $last ?: null,
        'ageHours' => $ageHours,
        'stale' => $stale,
        'everRan' => $everRan,
        'heartbeat' => defined('CRON_HEARTBEAT_URL') && CRON_HEARTBEAT_URL ? true : false,
    ];
}

// Serve only when this file is the request (admin-bootstrap.php includes it as a lib).
if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'cron-status.php') {
    return;
}

// A separate read-only check lets the backup scheduler confirm the result
// without ever calling the dispatcher on a dry run. Only aggregate signals leave the host.
if (isset($_GET['daily']) && cron_auth($_SERVER, $_GET) === 'key') {
    header('Cache-Control: no-store');
    require_once __DIR__ . '/jobs-store.php';
    $complete = cron_completed_today();
    $failed = 0;
    if ($complete) {
        foreach (daily_attempts(db(), gmdate('Y-m-d')) as $attempt) {
            if (!in_array($attempt['state'], ['done', 'skipped'], true)) {
                $failed++;
            }
        }
    }
    $backup = content_json('backup-health', []);
    $seen = content_json('cron-auth', []);
    $hostAt = max((int) ($seen['key_at'] ?? 0), (int) ($seen['master_at'] ?? 0));
    $result = ['ok' => true, 'completedToday' => $complete, 'failed' => $failed,
        'hostToday' => gmdate('Y-m-d', $hostAt) === gmdate('Y-m-d')];
    if (is_array($backup) && !empty($backup['verified'])) {
        $mail = !empty($backup['offsite']) && strtotime($backup['lastSent'] ?? '') > time() - 8 * 86400;
        $archive = !empty($backup['archiveEnabled']) && !empty($backup['archiveOk'])
            && strtotime($backup['lastArchive'] ?? '') > time() - 8 * 86400;
        $result['offsite'] = $mail || $archive;
        $result['restored'] = !empty($backup['restoreChecked']) && strtotime($backup['lastRestore'] ?? '') > time() - 8 * 86400;
    }
    json_out($result);
}

require_admin();
json_out(cron_status_payload());
