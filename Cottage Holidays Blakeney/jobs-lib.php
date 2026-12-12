<?php
// ============================================================
//  jobs-lib.php — when a scheduled job is due, and whether it worked. Pure (no
//  database, no clock of its own) so test-jobs.php can drive it; required by
//  cron.php and the weekly jobs (owner-digest, weekly-analytics, backup).
// ============================================================

// IS A WEEKLY JOB DUE? It runs on its day, and on the first run after it when that
// day was missed — a Monday with no cron run used to mean no off-site backup and no
// digest that week. Due when nothing has been sent since the latest $dayN (1 Monday
// … 7 Sunday) on or before $today. $last is the date it last went ('' = never).
function weekly_due(string $last, string $today, int $dayN): bool
{
    $t = strtotime($today . ' 12:00:00');
    if ($t === false || $dayN < 1 || $dayN > 7) {
        return false;
    }
    $back = ((int) date('N', $t) - $dayN + 7) % 7;
    $start = date('Y-m-d', strtotime($today . ' 12:00:00 -' . $back . ' days'));
    $last = substr(trim($last), 0, 10);
    return $last === '' || $last < $start;
}

// DID A JOB WORK? A 2xx is not always success: migrate.php reports each file on its
// own, and a job that could not do its work answers {ok:false, error:…} — no owner
// email for the digest, bookings it could not read, plans it could not query — which
// the cron recorded as a job that went fine. An ok:false WITHOUT an error is a job
// with nothing to do (the mailbox switched off, no Square), not a failure.
// Returns ['ok' => bool, 'note' => why not].
function cron_result_ok(int $status, $body): array
{
    if ($status < 200 || $status >= 300) {
        return ['ok' => false, 'note' => ''];
    }
    if (is_array($body) && is_array($body['migrations'] ?? null)) {
        $bad = array_values(array_filter($body['migrations'], fn($m) => is_array($m) && ($m['status'] ?? '') === 'ERROR'));
        if ($bad) {
            return ['ok' => false, 'note' => count($bad) . ' migration(s) failed to apply — ' . (string) ($bad[0]['file'] ?? '?')];
        }
    }
    if (is_array($body) && ($body['ok'] ?? null) === false && is_string($body['error'] ?? null) && trim($body['error']) !== '') {
        return ['ok' => false, 'note' => mb_substr(trim($body['error']), 0, 160)];
    }
    return ['ok' => true, 'note' => ''];
}

// The daily jobs, in order. Each is a relative URL; the job key travels in a header.
function daily_jobs(): array
{
    return [
        // FIRST, ALWAYS. migrate.php has always been a scheduled job — it just
        // was never in this list, so a schema change waited for the owner to
        // remember a button in Manage. Everything the deploy shipped that needs a
        // new column silently no-ops until then (measured: migrations 106 and 107
        // sat unapplied while automatic collection returned a quiet ok:false), and
        // nothing anywhere told them a migration was pending.
        //
        // Safe to run nightly by construction: the files are idempotent
        // (CREATE TABLE IF NOT EXISTS, guarded ADD COLUMN — migrate.php treats a
        // duplicate-column error as already-applied) and the ledger records what has
        // been applied, so a second run is a no-op. Ordered ahead of every other job
        // for the obvious reason: a job must never run against a schema it predates.
        'migrate.php?cron=' => 'Apply any pending database updates',
        'ical-import.php?cron=' => 'Airbnb/Vrbo calendar sync (avoid double-bookings)',
        'conflict-audit.php?cron=' => 'Double-booking safety check',
        'self-repair.php?cron=' => 'Self-repair (state checks & safe fixes)',
        'watchers-run.php?cron=' => 'Standing queries the owner set (watchers)',
        'pre-arrival.php?cron=' => 'Pre-arrival & review emails',
        // Collect BEFORE chasing: the other order emails a guest asking for money
        // that is taken ten seconds later.
        'autopay-run.php?cron=' => 'Automatic balance collections (where the guest agreed)',
        'payments-due.php?cron=' => 'Balance requests, chasers & deposit recovery',
        'enquiry-nudge.php?cron=' => 'Enquiry follow-ups',
        'anniversary-nudge.php?cron=' => 'Anniversary re-invites (past guests)',
        'direct-followup.php?cron=' => 'Book-direct re-invites (external reviewers)',
        'mailbox-read.php?cron=' => 'Reply-by-email: pull emailed replies',
        'owner-digest.php?cron=' => 'Owner weekly digest (Mondays)',
        'weekly-analytics.php?cron=' => 'Weekly analytics digest (Sundays)',
        'backup.php?cron=' => 'Weekly database backup (Mondays)',
    ];
}

// Financial and messaging work with no definitive result requires review.
// Only the backup endpoint knows whether a retry is safe for delivery.
function job_retryable(string $script, int $status, $body): bool
{
    if ($status < 500 || $status >= 600) {
        return false;
    }
    return $script === 'migrate.php' || ($script === 'backup.php' && is_array($body) && ($body['retryable'] ?? null) === true);
}

function job_outcome(string $script, int $status, $body, $raw): array
{
    $verdict = cron_result_ok($status, $body);
    $ok = $verdict['ok'];
    $note = $verdict['note'];
    if (!$status || $status === 408 || $status === 504) {
        return ['uncertain', 'No confirmed response'];
    }
    if (!$ok) {
        return ['failed', $note ?: 'HTTP ' . $status];
    }
    if (!is_array($body)) {
        return $script === 'ical-import.php' && str_starts_with((string) $raw, 'Synced')
            ? ['done', ''] : ['uncertain', 'Unexpected response'];
    }
    if (!empty($body['busy'])) {
        return ['uncertain', 'Another run is still in progress'];
    }
    if ($script === 'autopay-run.php' && !empty($body['truncated'])) {
        return ['uncertain', 'Not all due collections could be checked'];
    }
    if ($script === 'autopay-run.php' && !empty($body['unknown'])) {
        return ['uncertain', 'Check payment outcomes before chasing balances'];
    }
    if ($script === 'backup.php' && ($body['verified'] ?? true) === false) {
        return ['failed', 'Backup verification failed'];
    }
    if (($body['ok'] ?? true) === false || !empty($body['off']) || !empty($body['mail_off']) ||
        ($body['ran'] ?? true) === false || (!empty($body['skipped']) && is_string($body['skipped']))) {
        return ['skipped', ''];
    }
    return ['done', ''];
}

// Manual recovery never infers that a sent message or a charge failed.
function recovery_plan(array $attempts): array
{
    $plan = [];
    foreach (daily_jobs() as $path => $label) {
        $script = explode('?', $path)[0];
        $attempt = $attempts[$script] ?? [];
        $state = $attempt['state'] ?? 'pending';
        if (in_array($state, ['done', 'skipped'], true)) {
            continue;
        }
        $retry = $state === 'failed' && in_array($script, ['migrate.php', 'ical-import.php'], true)
            && ($script === 'migrate.php' || ($attempts['migrate.php']['state'] ?? '') === 'done');
        $plan[] = ['label' => $label, 'state' => $state, 'retry' => $retry ? (int) ($attempt['id'] ?? 0) : 0, 'script' => $script];
    }
    return $plan;
}

function job_calendar(array $history, array $runs, int $now): array
{
    $days = [];
    $first = array_keys($history + $runs);
    $since = $first ? min($first) : gmdate('Y-m-d', $now);
    for ($i = 0; $i < 14; $i++) {
        $day = gmdate('Y-m-d', $now - $i * 86400);
        if ($day < $since) {
            break;
        }
        $run = $runs[$day] ?? [];
        $state = match (true) {
            ($history[$day] ?? '') === 'warn' && !empty($run['recovered']) && empty($run['failed']) => 'recovered',
            ($history[$day] ?? '') === 'warn', !empty($run['failed']) => 'review',
            isset($history[$day]) => ($run['origin'] ?? '') === 'github' || ($run['time'] ?? '') >= '14:00' ? 'delayed' : 'completed',
            $i > 0 => 'missed',
            (int) gmdate('G', $now) >= 21 => 'overdue',
            default => $run ? 'in progress' : 'waiting',
        };
        $days[] = ['day' => $day, 'state' => $state, 'time' => $run['time'] ?? '', 'origin' => $run['origin'] ?? ''];
    }
    return $days;
}
