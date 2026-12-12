<?php
// Keep only one batch and the hashes of batches selected for rehearsal.
// The compressed stream and the full SQL digest are produced together.
function chb_dump_sql(PDO $pdo, array &$batches, callable $emit, bool $all): void
{
    $batches = [];
    $emit(
        "-- Cottage Holidays Blakeney database backup\n-- Created " .
        date('c') .
        "\n" .
        // The values below are quoted with backslash escapes, which only read back
        // correctly under a mode WITHOUT NO_BACKSLASH_ESCAPES: restored where that
        // mode is on, a guest's \' would end the string early and the rest of their
        // text would run as SQL. The dump states its own mode, as mysqldump does.
        "SET NAMES utf8mb4;\nSET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n\n");
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        $tq = '`' . str_replace('`', '``', $t) . '`';
        $create = $pdo->query("SHOW CREATE TABLE {$tq}")->fetch();
        $createSql = $create['Create Table'] ?? (array_values($create)[1] ?? '');
        if ($createSql === '') {
            continue;
        } // e.g. a VIEW — skip rather than break restore
        $emit("DROP TABLE IF EXISTS {$tq};\n{$createSql};\n");
        if ($all || in_array($t, ['bookings', 'properties', 'payments', 'guests'], true)) {
            $batches[$t] = [];
        }
        $batch = [];
        $cols = null;
        $size = 0;
        $flush = static function () use (&$batch, &$size, &$cols, &$batches, $t, $tq, $emit) {
            if (!$batch) {
                return;
            }
            $insert = "INSERT INTO {$tq} {$cols} VALUES\n" . implode(",\n", $batch) . ";\n";
            $offset = $emit($insert);
            if (isset($batches[$t])) {
                $batches[$t][] = [$offset, strlen($insert), count($batch), hash('sha256', $insert)];
            }
            $batch = [];
            $size = 0;
        };
        $st = $pdo->query("SELECT * FROM {$tq}");
        try {
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $cols ??= '(`' . implode('`,`', array_map(fn($c) => str_replace('`', '``', $c), array_keys($row))) . '`)';
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line;
                $size += strlen($line);
                if (count($batch) >= 200 || $size >= 524288) {
                    $flush();
                }
            }
            $flush();
        } finally {
            $st->closeCursor();
        }
        $emit("\n");
    }
    $emit("SET FOREIGN_KEY_CHECKS=1;\nSET SQL_MODE=@OLD_SQL_MODE;\n");
}

// Read forward through the verified gzip in dump order. A statement is
// replayable only if its digest matches one produced in this very request.
// LIKE copies indexes. Foreign keys and triggers require the separate
// empty-schema rehearsal in the integration suite.
function chb_restore_check(PDO $pdo, string $file, array $batches): bool
{
    if (array_diff(['bookings', 'guests', 'payments', 'properties'], array_keys($batches))) {
        throw new RuntimeException('Missing critical table in snapshot.');
    }
    $stream = gzopen($file, 'rb');
    if (!$stream) {
        throw new RuntimeException('Cannot reopen the snapshot.');
    }
    try {
        foreach ($batches as $table => $records) {
            $name = '`' . str_replace('`', '``', $table) . '`';
            $tmp = 'chb_restore_' . bin2hex(random_bytes(10));
            try {
                $pdo->exec("CREATE TEMPORARY TABLE `$tmp` LIKE $name");
            } catch (PDOException $e) {
                if (in_array((int) ($e->errorInfo[1] ?? 0), [1044, 1142], true)) {
                    return false;
                }
                // InnoDB temporary tables cannot have FULLTEXT indexes.
                // Exercise their data here and the real indexes in the
                // isolated empty-database rehearsal.
                if ((int) ($e->errorInfo[1] ?? 0) !== 1796) {
                    throw $e;
                }
                $pdo->exec("CREATE TEMPORARY TABLE `$tmp` AS SELECT * FROM $name WHERE 1=0");
            }
            try {
                $prefix = "INSERT INTO $name ";
                $count = 0;
                foreach ($records as [$offset, $length, $rows, $digest]) {
                    $insert = gzseek($stream, $offset) === 0 ? gzread($stream, $length) : false;
                    if (!$insert || !hash_equals($digest, hash('sha256', $insert)) || !str_starts_with($insert, $prefix)
                        || $pdo->exec("INSERT INTO `$tmp` " . substr($insert, strlen($prefix))) !== $rows) {
                        throw new RuntimeException('Could not replay the snapshot.');
                    }
                    $count += $rows;
                }
                if ((int) $pdo->query("SELECT COUNT(*) FROM `$tmp`")->fetchColumn() !== $count) {
                    throw new RuntimeException('Restored row count did not match the snapshot.');
                }
            } finally {
                $pdo->exec("DROP TEMPORARY TABLE `$tmp`");
            }
        }
        return true;
    } finally {
        gzclose($stream);
    }
}

function chb_backup_write($dir, bool $full = false)
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Self-heal the deny-all guard even if the folder was created by hand.
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n",
        );
    }
    $batches = [];
    $pdo = db();
    $file = $dir . '/chb-backup-' . date('Ymd-His') . '.sql.gz';
    $tmp = $file . '.part';
    try {
        $stream = gzopen($tmp, 'wb6');
        if (!$stream) {
            return ['ok' => false, 'error' => 'Could not write the backup.'];
        }
        $hash = hash_init('sha256');
        $position = 0;
        $emit = static function (string $chunk) use ($hash, &$position, $stream): int {
            $offset = $position;
            if (gzwrite($stream, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Incomplete backup write.');
            }
            hash_update($hash, $chunk);
            $position += strlen($chunk);
            return $offset;
        };
        $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        try {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
            chb_dump_sql($pdo, $batches, $emit, $full);
            $pdo->commit();
        } finally {
            gzclose($stream);
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $verify = chb_backup_verify($tmp);
        if (!$verify['ok'] || $verify['sha256'] !== hash_final($hash)) {
            return ['ok' => false, 'error' => $verify['error'] ?? 'Backup contents did not match.'];
        }
        $restored = chb_restore_check($pdo, $tmp, $batches);
        if (!@rename($tmp, $file)) {
            return ['ok' => false, 'error' => 'Could not publish the verified backup.'];
        }
    } finally {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }
    // Keep the newest 8.
    $all = glob($dir . '/chb-backup-*.sql.gz') ?: [];
    sort($all);
    while (count($all) > 8) {
        @unlink(array_shift($all));
    }
    return ['ok' => true, 'file' => $file, 'bytes' => filesize($file), 'verify' => $verify, 'restored' => $restored];
}

function chb_backup_latest($dir)
{
    $all = glob($dir . '/chb-backup-*.sql.gz') ?: [];
    sort($all);
    return $all ? end($all) : null;
}

// ---- FILES archive: zip uploads/ into backups/, rotating, change-aware ----
function chb_files_latest($dir)
{
    $all = glob($dir . '/chb-files-*.zip') ?: [];
    sort($all);
    return $all ? end($all) : null;
}

// Every regular file under uploads/ (flat today, but walk subfolders so a
// future re-organisation doesn't silently shrink the archive).
function chb_uploads_files()
{
    $root = __DIR__ . '/uploads';
    if (!is_dir($root)) {
        return [];
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && !$f->isLink()) {
            $files[] = $f->getPathname();
        }
    }
    sort($files);
    return $files;
}

function chb_files_backup_write($dir, $force = false)
{
    $files = chb_uploads_files();
    if (!$files) {
        return ['ok' => true, 'ran' => false, 'reason' => 'uploads/ is empty — nothing to archive'];
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Skip the (potentially slow) re-zip when nothing changed since the last
    // archive — compare the newest upload mtime against the zip's.
    $latest = chb_files_latest($dir);
    if (!$force && $latest) {
        $newest = 0;
        foreach ($files as $f) {
            $newest = max($newest, (int) @filemtime($f));
        }
        if ($newest <= (int) filemtime($latest) && chb_files_verify($latest, count($files))['ok']) {
            return ['ok' => true, 'ran' => false, 'reason' => 'no uploads changed since the last archive', 'file' => $latest, 'bytes' => filesize($latest), 'files' => null];
        }
    }
    @set_time_limit(300);
    $file = $dir . '/chb-files-' . date('Ymd-His') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($file . '.part', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => 'Could not create the files archive — check backups/ permissions.'];
    }
    $root = __DIR__ . '/uploads';
    $added = 0;
    foreach ($files as $f) {
        // Images are already compressed — store, don't deflate (much faster).
        if ($zip->addFile($f, 'uploads/' . ltrim(substr($f, strlen($root)), '/'))) {
            $zip->setCompressionIndex($added, ZipArchive::CM_STORE);
            $added++;
        }
    }
    if (!$zip->close() || $added !== count($files) || !chb_files_verify($file . '.part', $added)['ok'] || !@rename($file . '.part', $file)) {
        @unlink($file . '.part');
        return ['ok' => false, 'error' => 'Files archive could not be verified and saved.'];
    }
    // Keep the newest 2 — these are big, and the DB dumps carry the history.
    $all = glob($dir . '/chb-files-*.zip') ?: [];
    sort($all);
    while (count($all) > 2) {
        @unlink(array_shift($all));
    }
    return ['ok' => true, 'ran' => true, 'file' => $file, 'bytes' => filesize($file), 'files' => $added];
}

// A zip that won't open or whose entry count disagrees with uploads/ is not a
// backup — same philosophy as chb_backup_verify.
function chb_files_verify($file, ?int $expected = null)
{
    if (!$file || !is_file($file)) {
        return ['ok' => false, 'error' => 'No files archive stored yet.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CHECKCONS) !== true) {
        return ['ok' => false, 'error' => 'Corrupt — the files archive fails its consistency check.'];
    }
    $n = $zip->numFiles;
    $readable = $n > 0;
    // A central directory can survive damage to the actual images. Stream
    // each entry so the check uses constant memory, even for large videos.
    for ($i = 0; $readable && $i < $n; $i++) {
        $stat = $zip->statIndex($i);
        $stream = $stat ? $zip->getStream($stat['name']) : false;
        if (!$stat || !$stream) {
            $readable = false;
            break;
        }
        $crc = hash_init('crc32b');
        $len = @hash_update_stream($crc, $stream);
        fclose($stream);
        $readable = $len === $stat['size'] && hash_final($crc) === sprintf('%08x', $stat['crc']);
    }
    $zip->close();
    if (!$readable || ($expected !== null && $n !== $expected)) {
        return ['ok' => false, 'error' => 'Files archive is empty or unreadable.'];
    }
    return ['ok' => true, 'files' => $n];
}

// ---- Verify a backup is sound WITHOUT a second database (shared hosting has
//      none to restore into). We fully decompress the dump — which catches a
//      truncated or corrupt gzip — and confirm it actually contains table
//      definitions (incl. bookings) and finished writing (the end marker). That's
//      what makes "we have backups" trustworthy rather than hopeful. ----
function chb_backup_verify($file)
{
    if (!$file || !is_file($file)) {
        return ['ok' => false, 'error' => 'No backup file to verify.'];
    }
    $gz = @gzopen($file, 'rb');
    if (!$gz) {
        return ['ok' => false, 'error' => 'Could not open the backup (gzip).'];
    }
    $bytes = 0;
    $tables = 0;
    $hasBookings = false;
    $hash = hash_init('sha256');
    $crc = hash_init('crc32b');
    $tail = '';
    while (!gzeof($gz)) {
        $chunk = gzread($gz, 262144);
        if ($chunk === false) {
            gzclose($gz);
            return ['ok' => false, 'error' => 'Corrupt — the backup would not fully decompress.'];
        }
        hash_update($hash, $chunk);
        hash_update($crc, $chunk);
        $bytes += strlen($chunk);
        $tables += substr_count($chunk, 'CREATE TABLE');
        if (str_contains($tail . $chunk, 'CREATE TABLE `bookings`')) {
            $hasBookings = true;
        }
        $tail = substr($tail . $chunk, -200); // keep only the end, to check the marker
    }
    gzclose($gz);
    // gzread can return all the SQL even if the gzip trailer was truncated.
    $trailer = @file_get_contents($file, false, null, -8);
    if ($trailer !== strrev(hash_final($crc, true)) . pack('V', $bytes)) {
        return ['ok' => false, 'error' => 'The gzip checksum or original length is missing or wrong.'];
    }
    if ($bytes < 500) {
        return ['ok' => false, 'error' => 'Backup looks empty (' . $bytes . ' bytes decompressed).'];
    }
    if ($tables < 1) {
        return ['ok' => false, 'error' => 'Backup contains no table definitions.'];
    }
    if (!$hasBookings) {
        return ['ok' => false, 'error' => 'Bookings table missing from backup.'];
    }
    if (strpos($tail, 'SET FOREIGN_KEY_CHECKS=1;') === false) {
        return ['ok' => false, 'error' => 'Backup looks truncated — the end marker is missing.'];
    }
    return ['ok' => true, 'tables' => $tables, 'bytes' => $bytes, 'has_bookings' => $hasBookings, 'sha256' => hash_final($hash)];
}
