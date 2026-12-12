<?php
// Every writer, including a webhook, a command-line import or a second
// device, moves these counters in the SAME transaction as the affected row.
// Some shared hosting plans deny CREATE TRIGGER. Keep the checksum reader
// until the complete set has been installed and seen on this connection.
function sync_triggers(): array
{
    $triggers = [];
    foreach (['bookings' => 'id', 'payments' => 'booking_id', 'guest_ratings' => 'booking_id',
        'guest_registrations' => 'booking_id', 'properties' => '', 'guests' => '', 'enquiries' => ''] as $table => $key) {
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) {
            $name = 'chb_sync1_' . $table . '_' . strtolower($op);
            $values = [];
            if ($key === '') {
                $values[] = "('$table',0,0)";
            } else {
                foreach ($op === 'UPDATE' ? ['OLD', 'NEW'] : [$op === 'INSERT' ? 'NEW' : 'OLD'] as $side) {
                    $id = "COALESCE($side.$key,0)";
                    $values[] = "('stay',FLOOR($id/32),$id)";
                }
                if ($table === 'bookings') {
                    // Enquiries depend on prior stays, not on the amount a guest paid.
                    $values[] = $op === 'UPDATE'
                        ? "('history',IF(OLD.email <=> NEW.email AND OLD.check_out <=> NEW.check_out AND OLD.prop_key <=> NEW.prop_key,1,0),0)"
                        : "('history',0,0)";
                }
            }
            $triggers[$name] = "CREATE TRIGGER $name AFTER $op ON $table FOR EACH ROW "
                . 'INSERT INTO sync_versions (scope,bucket,record_id) VALUES ' . implode(',', $values)
                . ' ON DUPLICATE KEY UPDATE revision=revision+1, record_id=VALUES(record_id)';
        }
    }
    return $triggers;
}

function sync_installed(PDO $pdo): array
{
    return $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'chb_sync1_%'")->fetchAll(PDO::FETCH_COLUMN);
}

function sync_install(PDO $pdo): bool
{
    try {
        $missing = array_diff_key(sync_triggers(), array_flip(sync_installed($pdo)));
        if (!$missing) {
            return true;
        }
        // Invalidate every saved copy before filling a gap in tracking.
        $pdo->exec("INSERT INTO sync_versions(scope,bucket) VALUES ('epoch',0) ON DUPLICATE KEY UPDATE revision=revision+1");
        foreach ($missing as $sql) {
            $pdo->exec($sql);
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function sync_versions(PDO $pdo): ?array
{
    try {
        if (array_diff_key(sync_triggers(), array_flip(sync_installed($pdo)))) {
            return null;
        }
        $result = [];
        foreach ($pdo->query('SELECT scope,bucket,revision FROM sync_versions ORDER BY scope,bucket') as $r) {
            $result[$r['scope']][(int) $r['bucket']] = (string) $r['revision'];
        }
        return $result;
    } catch (Throwable $e) {
        return null;
    }
}

// The 32-ID ranges are the same ones the phone already knows how to merge.
// Read the version vector and its dependent rows under one consistent snapshot.
function sync_owner_parts(array $have, string $claim): ?array
{
    $pdo = db();
    if ($pdo->inTransaction() || HELD_BUCKET !== 32) {
        return null;
    }
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        $v = sync_versions($pdo);
        if ($v === null) {
            return null;
        }
        $base = [chb_payload_code_fp(), site_base_url(), date('Y-m-d H'), $v['epoch'] ?? []];
        $context = [$base, $v['properties'] ?? [], $v['guests'] ?? [], content_value('square-deposit-pct')];
        $eh = payload_hash([$base, $v['enquiries'] ?? [], $v['history'][0] ?? 0]);
        $h = payload_hash([$context, $v['stay'] ?? []]);
        if (($have['bookings'] ?? '') === $h) {
            $bookings = ['same' => true];
        } else {
            $old = held_have_buckets($claim);
            $bh = $ranges = [];
            $n = 0;
            $hash = static fn(int $k) => payload_hash([$context, $k, $v['stay'][$k] ?? 0]);
            if ($old) {
                // Read only the primary index. Empty ranges disappear on deletion.
                foreach ($pdo->query('SELECT FLOOR(id/32) bucket, COUNT(*) n FROM bookings GROUP BY FLOOR(id/32) ORDER BY bucket') as $r) {
                    $k = (int) $r['bucket'];
                    $n += (int) $r['n'];
                    $bh[$k] = $hash($k);
                    if (($old[$k] ?? '') !== $bh[$k]) {
                        $ranges[] = $k;
                    }
                }
            }
            $delta = $old && count($ranges) < 128;
            $bookings = bookings_admin_payload($delta ? $ranges : null);
            $cutoff = date('Y-m-d', strtotime('-30 days'));
            foreach ($bookings['bookings'] as &$row) {
                if (!$delta) {
                    $k = intdiv((int) $row['id'], HELD_BUCKET);
                    $bh[$k] ??= $hash($k);
                    $n++;
                }
                // History stays searchable and available to accounting. Fetch
                // old compliance records only with the individual stay.
                if ($row['check_out'] < $cutoff) {
                    unset($row['terms_accepted_at'], $row['terms_version'], $row['no_dogs_at'], $row['reg_count'], $row['reg_submitted']);
                    $row['archived_facts'] = true;
                }
                // The client mapper treats null and missing columns identically.
                $row = array_filter($row, static fn($value) => $value !== null && $value !== '');
            }
            unset($row);
            ksort($bh);
            $bookings += ['bh' => (object) $bh, 'bs' => HELD_BUCKET, 'n' => $n];
            if ($delta) {
                $bookings['delta'] = true;
            }
        }
        $enquiries = ($have['enquiries'] ?? '') === $eh ? ['same' => true] : enquiries_admin_payload();
        $pdo->commit();
        return ['bookings' => $bookings, 'enquiries' => $enquiries, 'hashes' => ['bookings' => $h, 'enquiries' => $eh]];
    } catch (Throwable $e) {
        return null;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

// Short-lived server-side report cache. Never use a cached report to post
// a payment. Invalidate on source revision, business date and deployment.
function cached_report(string $name, array $revision, int $seconds, callable $build): array
{
    $fp = md5(serialize([chb_payload_code_fp(), date('Y-m-d'), $revision]));
    try {
        $read = db()->prepare('SELECT payload FROM report_cache WHERE report_key=? AND revision=? AND expires_at>UTC_TIMESTAMP()');
        $read->execute([$name, $fp]);
        $bytes = $read->fetchColumn();
        if (is_string($bytes) && ($raw = @gzdecode((string) base64_decode($bytes, true))) !== false) {
            $cached = json_decode($raw, true);
            if (is_array($cached)) {
                return $cached;
            }
        }
    } catch (Throwable $e) {
        return $build();
    }
    $result = $build();
    try {
        $bytes = gzencode(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 2);
        if ($bytes !== false && strlen($bytes) < 1000000) {
            db()->prepare('INSERT INTO report_cache(report_key,revision,expires_at,payload) VALUES (?,?,UTC_TIMESTAMP()+INTERVAL ? SECOND,?)
                ON DUPLICATE KEY UPDATE revision=VALUES(revision),expires_at=VALUES(expires_at),payload=VALUES(payload)')
                ->execute([$name, $fp, $seconds, base64_encode($bytes)]);
        }
    } catch (Throwable $e) {
        // Optional. The caller still has the complete live report.
    }
    return $result;
}
