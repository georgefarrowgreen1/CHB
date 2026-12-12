<?php
// The dispatcher holds the daily lock throughout. A claimed job with no
// final result may already have sent messages or taken money.
function daily_attempts(PDO $pdo, string $day): array
{
    $st = $pdo->prepare("SELECT script, state, started_at, duration_ms, http_code, origin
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
