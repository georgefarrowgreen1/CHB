<?php
// Offline only. Download the chosen .index and .block files into one
// directory and supply CHB_ARCHIVE_KEY in the local recovery environment.
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit("Usage: php restore-archive.php /path/to/snapshot.index /new/empty/folder\n");
}
require_once __DIR__ . '/../../Cottage Holidays Blakeney/archive-store.php';
define('CHB_ARCHIVE_KEY', getenv('CHB_ARCHIVE_KEY') ?: '');
$key = archive_key();
$dir = dirname($argv[1]);
$read = static function (string $name, string $type) use ($dir, $key): string {
    if (!preg_match('/^[a-f0-9]{64}\.' . $type . '$/D', $name)) {
        throw new RuntimeException('Invalid object name.');
    }
    $data = archive_open($key, $name, (string) file_get_contents($dir . '/' . $name));
    if (hash_hmac('sha256', $type . $data, $key) . '.' . $type !== $name) {
        throw new RuntimeException('The content hash is wrong.');
    }
    return $data;
};
$manifest = json_decode($read(basename($argv[1]), 'index'), true, 512, JSON_THROW_ON_ERROR);
if ($manifest['v'] !== 1 || empty($manifest['files']) || !mkdir($argv[2], 0700)) {
    throw new RuntimeException('Choose a new output directory and a valid index.');
}
umask(0077);
foreach ($manifest['files'] as $relative => $entry) {
    if (!preg_match('~^(uploads/.+|chb-backup-[0-9-]+\.sql\.gz)$~D', $relative)
        || in_array('..', explode('/', $relative), true) || str_contains($relative, '\\')) {
        throw new RuntimeException('Invalid archive path.');
    }
    $target = $argv[2] . '/' . $relative;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
        throw new RuntimeException('Cannot create output directory.');
    }
    $stream = fopen($target . '.part', 'xb');
    try {
        foreach ($entry['blocks'] as $name) {
            $chunk = $read($name, 'block');
            if (fwrite($stream, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Incomplete write.');
            }
        }
    } finally {
        fclose($stream);
    }
    if (!hash_equals($entry['sha256'], hash_file('sha256', $target . '.part')) || !rename($target . '.part', $target)) {
        throw new RuntimeException('Recovery verification failed.');
    }
}
echo "All files restored and verified. SQL has not been executed.\n";
