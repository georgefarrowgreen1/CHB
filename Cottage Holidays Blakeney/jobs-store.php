<?php
// The dispatcher holds the daily lock throughout. A claimed job with no
// final result may already have sent messages or taken money.
function daily_attempts(PDO $pdo, string $day): array
{
    $st = $pdo->prepare("SELECT id, script, state, started_at, duration_ms, http_code, origin
        FROM job_attempts WHERE run_day = ? AND origin <> 'owner' ORDER BY id");
    $st->execute([$day]);
    $latest = [];
    foreach ($st as $r) {
        $r['attempts'] = 1 + ($latest[$r['script']]['attempts'] ?? 0);
        $latest[$r['script']] = $r;
    }
    return $latest;
}

function job_claim(PDO $pdo, string $day, string $script, string $origin): int
{
    $pdo->prepare("INSERT INTO job_attempts (run_day,script,origin,state,started_at) VALUES (?,?,?,'running',UTC_TIMESTAMP())")
        ->execute([$day, $script, $origin]);
    return (int) $pdo->lastInsertId();
}

function job_finish(PDO $pdo, int $id, string $state, int $status, int $ms): void
{
    $pdo->prepare('UPDATE job_attempts SET state=?, http_code=?, duration_ms=?, finished_at=UTC_TIMESTAMP() WHERE id=?')
        ->execute([$state, $status, $ms, $id]);
}

// Show the last scheduled result per job and the attempt count for that day.
// An abandoned attempt must never look like a running job indefinitely.
function job_health(PDO $pdo): array
{
    $day = $pdo->query("SELECT MAX(run_day) FROM job_attempts WHERE origin <> 'owner'")->fetchColumn();
    if (!$day) {
        return [];
    }
    $rows = daily_attempts($pdo, $day);
    $out = [];
    foreach (daily_jobs() as $path => $name) {
        $script = explode('?', $path)[0];
        if (!isset($rows[$script])) {
            continue;
        }
        $row = $rows[$script];
        $at = strtotime($row['started_at'] . ' UTC');
        if ($row['state'] === 'running' && $at < time() - 600) {
            $row['state'] = 'uncertain';
        }
        $out[] = ['label' => $name, 'at' => gmdate('c', $at)] + $row;
    }
    return $out;
}

function job_history(PDO $pdo): array
{
    $runs = $latest = [];
    foreach ($pdo->query("SELECT run_day, script, state, origin, TIME_FORMAT(started_at,'%H:%i') hm
        FROM job_attempts WHERE run_day >= UTC_DATE() - INTERVAL 13 DAY AND origin <> 'owner' ORDER BY id") as $row) {
        $d = $row['run_day'];
        $runs[$d] ??= ['origin' => $row['origin'], 'time' => $row['hm']];
        if ($row['origin'] === 'recovery') {
            $runs[$d]['recovered'] = true;
        }
        $latest[$d][$row['script']] = $row['state'];
    }
    foreach ($latest as $day => $states) {
        $runs[$day]['failed'] = array_intersect($states, ['failed', 'uncertain', 'blocked']);
    }
    return job_calendar((array) content_json('uptime-history', []), $runs, time());
}

function storage_sample(PDO $pdo): void
{
    $total = 0;
    $dir = __DIR__ . '/uploads';
    if (is_dir($dir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $total += $file->getSize();
            }
        }
    }
    $pdo->prepare('INSERT INTO storage_daily (day_utc,db_bytes,upload_bytes)
        SELECT UTC_DATE(),COALESCE(SUM(data_length+index_length),0),? FROM information_schema.tables WHERE table_schema=DATABASE()
        ON DUPLICATE KEY UPDATE db_bytes=VALUES(db_bytes),upload_bytes=VALUES(upload_bytes)')->execute([$total]);
    $pdo->exec('DELETE FROM storage_daily WHERE day_utc < UTC_DATE() - INTERVAL 365 DAY');
}

function storage_projection(PDO $pdo): ?int
{
    $rows = $pdo->query('SELECT DATEDIFF(UTC_DATE(),day_utc) age, db_bytes+upload_bytes bytes FROM storage_daily
        WHERE day_utc >= UTC_DATE() - INTERVAL 90 DAY ORDER BY day_utc')->fetchAll();
    if (count($rows) < 7) {
        return null;
    }
    $end = end($rows);
    if ($end['age'] > 2) {
        return null;
    }
    $slope = ($end['bytes'] - $rows[0]['bytes']) / ($rows[0]['age'] - $end['age']);
    return (int) round($end['bytes'] + 90 * max(0, $slope));
}
