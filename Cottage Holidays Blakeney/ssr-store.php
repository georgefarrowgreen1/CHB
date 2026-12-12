<?php
// HTML routes choose their own fallback when the database is unavailable.
// Keep these reads independent of the session and JSON exits in db.php.
function ssr_connection(): PDO
{
    if (!is_file(__DIR__ . '/config.php')) {
        throw new RuntimeException('No site configuration');
    }
    require_once __DIR__ . '/config.php';
    return new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 3,
    ]);
}

function ssr_listings(PDO $pdo): array
{
    return $pdo->query(
        'SELECT prop_key, slug, name, couple_rate, max_adults, max_total FROM properties
         WHERE archived_at IS NULL AND unlisted = 0 ORDER BY sort_order, name',
    )->fetchAll();
}

// Each caller names exactly the fields its page needs. Older rows may contain
// plain text, while newer values are JSON (including false, zero and null).
function ssr_read_content(PDO $pdo, array $keys): array
{
    if (!$keys) {
        return [];
    }
    $keys = array_values(array_unique($keys));
    $params = implode(',', array_fill(0, count($keys), '?'));
    $query = $pdo->prepare("SELECT item_key, item_value FROM content WHERE item_key IN ($params)");
    $query->execute($keys);
    $content = [];
    foreach ($query as $row) {
        $value = json_decode((string) $row['item_value'], true);
        $content[$row['item_key']] = json_last_error() === JSON_ERROR_NONE ? $value : $row['item_value'];
    }
    return $content;
}
