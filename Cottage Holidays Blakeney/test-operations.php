<?php
require_once __DIR__ . '/archive-store.php';
require_once __DIR__ . '/jobs-lib.php';

function operations_check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "  ✓ $label\n";
}

$attempts = [
    'migrate.php' => ['state' => 'done', 'id' => 11],
    'autopay-run.php' => ['state' => 'failed', 'id' => 12],
    'ical-import.php' => ['state' => 'failed', 'id' => 13],
    'pre-arrival.php' => ['state' => 'uncertain', 'id' => 14],
    'backup.php' => ['state' => 'failed', 'id' => 15],
];
operations_check(array_values(array_filter(array_column(recovery_plan($attempts), 'retry'))) === [13],
    'Only the confirmed calendar failure is retryable');
$attempts['migrate.php']['state'] = 'uncertain';
operations_check(!array_filter(array_column(recovery_plan($attempts), 'retry')), 'An uncertain migration blocks dependent work');
$days = job_calendar(['2026-01-02' => 'ok', '2026-01-04' => 'ok'], ['2026-01-04' => ['origin' => 'github']], strtotime('2026-01-05 21:30 UTC'));
operations_check(array_column($days, 'state') === ['overdue', 'delayed', 'missed', 'completed'], 'Missed days remain visible after recovery');
$objects = [];
$writes = 0;
$store = static function ($method, $name, $body = '') use (&$objects, &$writes) {
    if ($method === 'PUT') {
        $objects[$name] = $body;
        $writes++;
    }
    return $objects[$name] ?? null;
};
$key = random_bytes(32);
$tmp = tempnam(sys_get_temp_dir(), 'archive-test-');
try {
    $content = "synthetic-photo\n" . random_bytes(2100000);
    file_put_contents($tmp, $content);
    $index = archive_publish($key, ['uploads/test.jpg' => $tmp], $store);
    $manifest = json_decode(archive_open($key, $index, $objects[$index]), true, 512, JSON_THROW_ON_ERROR);
    $parts = $manifest['files']['uploads/test.jpg']['blocks'];
    $bytes = implode('', array_map(fn($id) => archive_open($key, $id, $objects[$id]), $parts));
    operations_check($bytes === $content && $writes === 3 && count($parts) === 2, 'The encrypted manifest restores a multi-part upload');
    archive_publish($key, ['uploads/test.jpg' => $tmp], $store);
    operations_check(count(array_filter(array_keys($objects), fn($k) => str_ends_with($k, '.block'))) === 2 && $writes <= 4,
        'Unchanged photos are verified without a second upload');
    $objects[$parts[0]][40] = ~$objects[$parts[0]][40];
    $rejected = false;
    $before = $writes;
    try {
        archive_publish($key, ['uploads/test.jpg' => $tmp], $store);
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    operations_check($rejected && $writes === $before, 'Corrupt remote bytes cannot publish a new manifest');
} finally {
    unlink($tmp);
}
