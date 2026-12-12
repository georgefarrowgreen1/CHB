<?php
// ============================================================
//  cron.php — one daily cron entry point that runs ALL scheduled jobs.
//  Instead of creating a separate IONOS cron job per task, point a single
//  DAILY cron at this file and it pings each job in turn. Its address carries
//  the job key (cron-lib.php), never APP_SECRET: Manage → Status shows the
//  address to use, as a path segment because the IONOS panel refuses a "?":
//
//    https://YOURDOMAIN/YOURFOLDER/cron.php/JOB_KEY
//
//  Each job is independently safe to run daily (acts only when there's work,
//  never repeats itself). A logged-in admin can also run it while signed in.
//  Returns a per-job summary.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/jobs-lib.php'; // cron_result_ok

// The job key from the X-CHB-Cron header, ?cron= or the path (cron.php/<key>). An old
// address with the master key still works; which one arrived is noted, so Status can
// tell whether the scheduler has moved to the job key.
$cronVia = cron_auth($_SERVER, $_GET, true);
$isCron = $cronVia !== '';
$fallback = $isCron && isset($_GET['fallback']);
if ($isCron && !$fallback) {
    cron_auth_note($cronVia);
}
if (!$isCron) {
    // A manual run by a signed-in admin must be a POST so require_admin() enforces
    // the CSRF token — otherwise a GET <img>/link in the owner's browser could fire
    // the whole automation (guest emails and all) via their session. The scheduler
    // authorises with the job key above and is unaffected.
    require_admin();
    if (!admin_can('owner')) {
        json_out(['error' => 'Owner access required.'], 403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_out(['error' => 'Run this from the back office, or use the daily jobs\' address from Manage → Status.'], 405);
    }
}

// IONOS and GitHub may arrive together. Hold the connection-scoped lock
// through the final heartbeat write, including for a manual owner run.
// The request's non-persistent PDO releases it even if the request dies.
$lock = db()->query("SELECT GET_LOCK(CONCAT('chb_daily_', SHA1(DATABASE())), 0)")->fetchColumn();
if ((string) $lock !== '1') {
    json_out(['ok' => false, 'error' => 'Could not start daily jobs exclusively.'], $lock === null ? 503 : 409);
}
// The check in the workflow can race a host run. Decide again here, under
// the lock, for BOTH schedulers. An explicit owner POST can still run now.
if ($isCron && cron_completed_today()) {
    json_out(['ok' => true, 'skipped' => 'already-ran', 'ran' => 0, 'jobs' => []]);
}

// Build an absolute base URL to this folder from the current request, so the
// dispatcher works at the domain root or in any subfolder.
// site_base_url(): trusted-host + proxy-aware, ONE definition — the hand-rolled
// copy here fell back to http://localhost/ off-web and trusted any Host header.
$base = site_base_url();
// The jobs are asked with the job key in a header, out of the address the server logs
// (cron_job_request). A host that drops the header gets the key in the address from the
// first refusal on: the job key, never the master key.
$jobKey = cron_key();
$keyInAddress = false;

// The runner outlives any single job budget below; let it finish the list.
@set_time_limit(0);
@ignore_user_abort(true);

$jobs = daily_jobs();
require_once __DIR__ . '/jobs-store.php';
$jobDay = gmdate('Y-m-d');
$origin = !$isCron ? 'recovery' : ($fallback ? 'github' : 'host');
$recoveryId = null;
if (!$isCron) {
    // Resolve the attempt under the same lock as the scheduled run. Never
    // accept a job URL, a previous day's work or a batch from the browser.
    $request = body();
    $plan = recovery_plan(daily_attempts(db(), $jobDay));
    if (($request['action'] ?? '') === 'preview') {
        json_out(['ok' => true, 'day' => $jobDay, 'remaining' => $plan]);
    }
    $retry = (int) ($request['attempt'] ?? 0);
    $match = array_values(array_filter($plan, fn($row) => $retry > 0 && $row['retry'] === $retry));
    if (($request['action'] ?? '') !== 'retry' || ($request['confirm'] ?? null) !== true
        || ($request['day'] ?? '') !== $jobDay || count($match) !== 1) {
        json_out(['error' => 'Refresh the preview. This job cannot be retried.'], 409);
    }
    $script = $match[0]['script'];
    $jobs = array_filter($jobs, fn($path) => explode('?', $path)[0] === $script, ARRAY_FILTER_USE_KEY);
    $recoveryId = db_transaction(static function () use ($jobDay, $script, $retry) {
        $id = job_claim(db(), $jobDay, $script, 'recovery');
        db()->prepare('INSERT INTO job_recoveries(attempt_id,recovery_id,recorded_at) VALUES (?,?,UTC_TIMESTAMP())')
            ->execute([$retry, $id]);
        return $id;
    });
}

$askJob = function (string $path, bool $inAddress) use ($base, $jobKey): array {
    $req = cron_job_request($base, $path, $jobKey, $inAddress);
    $ch = curl_init($req['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $req['headers'],
        // A curl timeout does not stop the job — PHP keeps running it — so too
        // short a budget starts the NEXT job alongside it (autopay must finish
        // before payments-due chases). The slow ones get room.
        CURLOPT_TIMEOUT => in_array($path, ['self-repair.php?cron=', 'autopay-run.php?cron=', 'backup.php?cron=', 'mailbox-read.php?cron='], true) ? 300 : 120,
        CURLOPT_FOLLOWLOCATION => true,
        // Same-origin loopback: some shared hosts present mismatched certs.
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$raw, $status, $err];
};

$prior = [];
$bootstrapLedger = false;
try {
    if ($isCron) {
        $prior = daily_attempts(db(), $jobDay);
    }
} catch (PDOException $e) {
    // The very first migration creates this table. No later job may run
    // without a durable claim.
    if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
        throw $e;
    }
    $bootstrapLedger = true;
}
$results = [];
$collectionOk = false;
foreach ($jobs as $path => $label) {
    $script = explode('?', $path)[0];
    $old = $prior[$script] ?? null;
    $row = ['job' => $label, 'script' => $script];
    if ($old && ($script !== 'migrate.php' || $old['state'] === 'done')) {
        $ok = in_array($old['state'], ['done', 'skipped'], true);
        $results[] = $row + ['status' => (int) $old['http_code'], 'ok' => $ok,
            'note' => $ok ? '' : 'Previous attempt needs review', 'result' => ['skipped' => 'previous-attempt']];
    } elseif ($script === 'payments-due.php' && !$collectionOk) {
        // An unconfirmed collection must be reconciled before reminders go out.
        $id = job_claim(db(), $jobDay, $script, $origin);
        job_finish(db(), $id, 'blocked', 0, 0);
        $ok = false;
        $results[] = $row + ['status' => 0, 'ok' => false, 'note' => 'Check the collection first', 'result' => null];
    } else {
        for ($attempt = 1; ; $attempt++) {
            $id = $bootstrapLedger ? null : ($recoveryId ?? job_claim(db(), $jobDay, $script, $origin));
            $start = hrtime(true);
            [$raw, $status, $err] = $askJob($path, $keyInAddress);
            if (!$keyInAddress && cron_job_refused($status)) {
                $keyInAddress = true;
                log_activity('system', 'cron.key_in_address', 'The host did not pass the job header on', ['severity' => 'info', 'actor' => 'cron', 'entity' => 'cron']);
                [$raw, $status, $err] = $askJob($path, true);
            }
            $body = $raw ? json_decode($raw, true) : null;
            [$state, $note] = job_outcome($script, $status, $body, $raw);
            $elapsed = (int) round((hrtime(true) - $start) / 1000000);
            if ($id === null) {
                $id = job_claim(db(), $jobDay, $script, $origin);
                $bootstrapLedger = false;
            }
            job_finish(db(), $id, $state, $status, $elapsed);
            $ok = in_array($state, ['done', 'skipped'], true);
            if (!$isCron || $ok || $attempt >= 2 || $state !== 'failed' || !job_retryable($script, $status, $body)) {
                break;
            }
            usleep(500000);
        }
        $results[] = $row + [
            'status' => $status, 'ok' => $ok, 'note' => $note,
            'result' => is_array($body) ? $body : ($err ?: substr((string) $raw, 0, 200)),
        ];
    }
    if ($script === 'autopay-run.php') {
        $collectionOk = $ok;
    }
    if ($script === 'migrate.php' && !$ok) {
        log_activity('system', 'cron.job_fail', 'Database updates failed. Daily jobs paused.', ['severity' => 'action', 'entity' => 'cron']);
        json_out(['ok' => false, 'error' => 'Migration did not complete'], 503);
    }
}

// Surface any automation job that failed so it shows in the "Needs attention"
// stream rather than failing silently in the background.
foreach ($results as $r) {
    if (empty($r['ok'])) {
        log_activity('system', 'cron.job_fail', 'Automation job failed — ' . $r['job'] . ($r['note'] ? ': ' . $r['note'] : ''), [
            'severity' => 'warn',
            'actor' => $isCron ? 'cron' : 'owner',
            'entity' => 'cron',
            'meta' => ['detail' => 'HTTP ' . $r['status']],
        ]);
    }
}

// Heartbeat: stamp the last completed run so the back office can warn the owner
// if the daily cron ever stops (Health check + a dashboard banner read this).
// Only stamp on a real cron invocation, not an admin's manual "run now" click.
if ($isCron) {
    // A missing stamp would let another scheduler repeat the work. Surface a
    // failed write instead of telling the caller the run succeeded.
    $finished = time();
    content_set_scalar('cron-last-run', gmdate('c', $finished));

    // Rolling uptime record for the public /status page: one entry per UTC day —
    // 'ok' when every job ran clean, 'warn' when any failed. A day with NO entry
    // means the cron never ran (site or automation down) and /status shows it as
    // a gap; that absence is the signal, so only a real cron run writes here.
    try {
        $day = gmdate('Y-m-d', $finished);
        $allOk = true;
        foreach ($results as $r) {
            if (empty($r['ok'])) {
                $allOk = false;
                break;
            }
        }
        // Stores a date→state MAP (JSON object) — must be read with content_json();
        // content_value() returns '' for a non-scalar, which would reset the history
        // every run and leave /status showing only the current day.
        $hist = content_json('uptime-history', []);
        if (!is_array($hist)) {
            $hist = [];
        }
        // A failure earlier in the day sticks — a later clean re-run doesn't hide it.
        $hist[$day] = ($hist[$day] ?? '') === 'warn' ? 'warn' : ($allOk ? 'ok' : 'warn');
        ksort($hist);
        $hist = array_slice($hist, -40, null, true); // keep a little over the 30 shown
        db()
            ->prepare(
                "INSERT INTO content (item_key, item_value) VALUES ('uptime-history', ?)
                 ON DUPLICATE KEY UPDATE item_value = VALUES(item_value), updated_at = CURRENT_TIMESTAMP",
            )
            ->execute([json_encode($hist)]);
    } catch (\Throwable $e) {
        /* history is a nicety; never fail the cron over it */
    }

    // Activity log: one summary line of what the automation did today (incl. how
    // many guest emails each job sent), and keep the log bounded to ~5000 rows.
    try {
        $sentBits = [];
        foreach ($results as $r) {
            if (is_array($r['result']) && !empty($r['result']['sent'])) {
                $sentBits[] = (int) $r['result']['sent'] . ' ' . preg_replace('/\.php$/', '', $r['script']);
            }
        }
        log_activity(
            'system',
            'cron.run',
            'Daily automation ran' . ($fallback ? ' via GitHub' : '') . (count($sentBits) ? ' — sent ' . implode(', ', $sentBits) : ' (' . count($results) . ' jobs)'),
            ['actor' => 'cron'],
        );
    } catch (\Throwable $e) {
    }
    try {
        db()->exec('DELETE FROM job_attempts WHERE run_day < UTC_DATE() - INTERVAL 90 DAY');
        db()->exec('DELETE FROM slow_endpoints WHERE day_utc < UTC_DATE() - INTERVAL 30 DAY');
        db()->exec('DELETE FROM job_recoveries WHERE recorded_at < UTC_DATE() - INTERVAL 90 DAY');
        db()->exec('DELETE FROM report_cache WHERE expires_at < UTC_TIMESTAMP()');
    } catch (Throwable $e) {
    }
    // THE LOG KEEPS ITS HISTORY BY AGE, NOT BY COUNT. "Keep the newest 5,000 rows"
    // let anyone erase it: the public report endpoints add rows, and enough of them
    // pushed out every sign-in warning and each booking's email history (read from
    // this table), which this prune then deleted for good. Machine reports keep 30
    // days and at most 2,000 rows; everything else keeps three years, under a
    // 200,000-row ceiling that is there for the disk, not for routine pruning.
    try {
        $noise = "('csp.violation', 'csp.trial', 'request.blocked', 'client.error', 'client.swallow')"; // activity-lib.php's ACTIVITY_NOISE_ACTIONS
        db()->exec("DELETE FROM activity_log WHERE action IN $noise AND created_at < (NOW() - INTERVAL 30 DAY)");
        db()->exec(
            "DELETE FROM activity_log WHERE action IN $noise AND id <= (SELECT cutoff FROM (SELECT id AS cutoff FROM activity_log WHERE action IN $noise ORDER BY id DESC LIMIT 1 OFFSET 2000) x)",
        );
        db()->exec('DELETE FROM activity_log WHERE created_at < (NOW() - INTERVAL 3 YEAR)');
        db()->exec(
            'DELETE FROM activity_log WHERE id <= (SELECT cutoff FROM (SELECT id AS cutoff FROM activity_log ORDER BY id DESC LIMIT 1 OFFSET 200000) x)',
        );
        // The ADDRESS a row came from is only worth keeping while something might
        // need looking into; the row itself stays as the record.
        db()->exec('UPDATE activity_log SET ip = NULL WHERE ip IS NOT NULL AND created_at < (NOW() - INTERVAL 90 DAY)');
    } catch (\Throwable $e) {
    }

    // Config drift: config.php is edited out-of-band (host panel/FTP), so changes to
    // payments (Square live↔sandbox / on-off) or email settings never pass through an
    // endpoint we could log. Fingerprint them daily and flag any change — the answer
    // to "why did payments/email stop last week?" belongs in the log.
    try {
        $cfg = json_encode([
            'square' => function_exists('square_enabled') ? (bool) square_enabled() : false,
            'square_env' =>
                function_exists('square_api_base') && stripos(square_api_base(), 'sandbox') !== false
                    ? 'sandbox'
                    : 'live',
            'smtp' => defined('SMTP_HOST') ? SMTP_HOST : '',
            'mail' => defined('MAIL_ENABLED') && MAIL_ENABLED ? 1 : 0,
        ]);
        $prevCfg = content_value('config-fingerprint');
        if ($prevCfg !== '' && $prevCfg !== $cfg) {
            log_activity('settings', 'config.change', 'Site configuration changed (payments / email settings)', [
                'actor' => 'system',
                'severity' => 'warn',
                'entity' => 'config',
            ]);
        }
        db()
            ->prepare(
                "INSERT INTO content (item_key, item_value) VALUES ('config-fingerprint', ?)
                 ON DUPLICATE KEY UPDATE item_value = VALUES(item_value), updated_at = CURRENT_TIMESTAMP",
            )
            ->execute([json_encode($cfg)]);
    } catch (\Throwable $e) {
    }

    try {
        storage_sample(db());
    } catch (Throwable $e) {
        // Optional trend data must never change the result of a job.
    }
    // Optional external dead-man's-switch: if the owner set CRON_HEARTBEAT_URL in
    // config.php (e.g. a free healthchecks.io ping URL), tell it we ran. That
    // service emails the owner if the ping DOESN'T arrive — the only alert that
    // still fires when the whole cron is down. Best-effort, short timeout.
    if (!empty($allOk) && defined('CRON_HEARTBEAT_URL') && CRON_HEARTBEAT_URL) {
        try {
            $hb = curl_init(CRON_HEARTBEAT_URL);
            curl_setopt_array($hb, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_NOBODY => true]);
            curl_exec($hb);
            curl_close($hb);
        } catch (\Throwable $e) {
        }
    }
}

// The public workflow log only needs counts. Job details stay on the host.
if ($fallback || !$isCron) {
    json_out(['ok' => true, 'ran' => count($results), 'failed' => count(array_filter($results, fn($r) => !$r['ok']))]);
}

json_out([
    'ok' => true,
    'ran' => count($results),
    'jobs' => $results,
]);
