<?php
// Optional dedicated WebDAV folder. The key is a separate random 32-byte
// value held outside the database. Never include a URL or filename in a log.
function archive_enabled(): bool
{
    return defined('CHB_ARCHIVE_URL') && CHB_ARCHIVE_URL !== '';
}

function archive_key(): string
{
    if (!defined('CHB_ARCHIVE_KEY') || !preg_match('/^[0-9a-f]{64}$/iD', CHB_ARCHIVE_KEY)) {
        throw new RuntimeException('Archive encryption is not configured.');
    }
    return (string) hex2bin(CHB_ARCHIVE_KEY);
}

function archive_request(string $method, string $object, string $bytes = ''): ?string
{
    if (!defined('CHB_ARCHIVE_URL') || !defined('CHB_ARCHIVE_TOKEN') || !CHB_ARCHIVE_TOKEN
        || !preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?/[a-z0-9/_%-]*$~iD', CHB_ARCHIVE_URL)
        || !preg_match('/^[a-f0-9]{64}\.(block|index)$/D', $object)) {
        throw new RuntimeException('Archive configuration incomplete.');
    }
    $handle = curl_init(rtrim(CHB_ARCHIVE_URL, '/') . '/' . $object);
    $out = '';
    curl_setopt_array($handle, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . CHB_ARCHIVE_TOKEN, 'Content-Type: application/octet-stream'],
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
        CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$out) {
            if (strlen($out) + strlen($chunk) > 8388608) {
                return 0;
            }
            $out .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($method === 'PUT') {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $bytes);
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, 'PUT');
    }
    $ok = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($method === 'GET' && $status === 404) {
        return null;
    }
    if (!$ok || $status < 200 || $status >= 300) {
        throw new RuntimeException('Archive transport failed.');
    }
    return $out;
}

function archive_open(string $key, string $name, string $blob): string
{
    if (strlen($blob) < 29) {
        throw new RuntimeException('Incomplete archive object.');
    }
    $plain = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($blob, 0, 12), substr($blob, 12, 16), $name);
    if ($plain === false) {
        throw new RuntimeException('Archive verification failed.');
    }
    return $plain;
}

// The object name is authenticated too. A new snapshot commits only when
// every block, including unchanged photos, can be read and decrypted.
function archive_store(string $key, string $type, string $plain, callable $request): string
{
    $name = hash_hmac('sha256', $type . $plain, $key) . '.' . $type;
    $existing = $request('GET', $name);
    if ($existing === null) {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $name);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Archive encryption failed.');
        }
        $request('PUT', $name, $iv . $tag . $cipher);
        $existing = $request('GET', $name);
    }
    if ($existing === null || archive_open($key, $name, $existing) !== $plain) {
        throw new RuntimeException('No verified archive copy.');
    }
    return $name;
}

function archive_publish(string $key, array $files, callable $request): string
{
    $manifest = ['v' => 1, 'created' => gmdate('c'), 'files' => []];
    foreach ($files as $relative => $path) {
        $stream = fopen($path, 'rb');
        if (!$stream) {
            throw new RuntimeException('Cannot read a backup source.');
        }
        try {
            $chunks = [];
            $hash = hash_init('sha256');
            $length = 0;
            $size = fstat($stream)['size'];
            while (!feof($stream)) {
                $plain = fread($stream, 2097152);
                if ($plain === false || ($plain === '' && !feof($stream))) {
                    throw new RuntimeException('Archive read interrupted.');
                }
                if ($plain !== '') {
                    $chunks[] = archive_store($key, 'block', $plain, $request);
                    hash_update($hash, $plain);
                    $length += strlen($plain);
                }
            }
            if ($length !== $size || $length !== fstat($stream)['size']) {
                throw new RuntimeException('File changed during backup.');
            }
            $manifest['files'][$relative] = ['sha256' => hash_final($hash), 'blocks' => $chunks];
        } finally {
            fclose($stream);
        }
    }
    $data = json_encode($manifest, JSON_THROW_ON_ERROR);
    if (strlen($data) > 8388500) {
        throw new RuntimeException('Archive index exceeds the read limit.');
    }
    return archive_store($key, 'index', $data, $request);
}

function archive_snapshot(string $file, array &$health): void
{
    $health['archiveEnabled'] = archive_enabled();
    if (!archive_enabled()) {
        return;
    }
    $health['archiveOk'] = false;
    content_set_scalar('backup-health', $health);
    try {
        $files = [basename($file) => $file];
        foreach (chb_uploads_files() as $path) {
            $files[substr($path, strlen(__DIR__) + 1)] = $path;
        }
        $health['archiveIndex'] = archive_publish(archive_key(), $files, 'archive_request');
        $health['lastArchive'] = gmdate('c');
        $health['archiveOk'] = true;
    } catch (Throwable $e) {
        log_activity('system', 'backup.archive_fail', 'Could not verify encrypted storage', ['severity' => 'warn', 'entity' => 'backup']);
    }
    content_set_scalar('backup-health', $health);
}
