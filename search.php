<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

// ── CONFIGURATION ─────────────────────────────────────────────────────────────
$db_path = '/home/yourusername/private/randomwire_index.db';
// ─────────────────────────────────────────────────────────────────────────────

if (!file_exists($db_path)) {
    http_response_code(500);
    echo json_encode(['error' => 'Database not found']);
    exit;
}

$q     = trim($_GET['q'] ?? '');
$year  = trim($_GET['year'] ?? '');
$type  = trim($_GET['type'] ?? '');
$limit = min((int)($_GET['limit'] ?? 50), 100);

function fts_safe(string $q): string {
    // Normalize smart/curly quotes to straight quotes
    $q = str_replace(["\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"], '"', $q);
    // Convert hyphens between word characters to spaces so WIRES-X works without quotes
    $q = preg_replace('/(\w)-(\w)/', '$1 $2', $q);
    // Strip remaining FTS5 special characters except quotes and spaces
    $q = preg_replace('/[^\w\s"\'\.@#\/]/', ' ', $q);
    return trim($q);
}

try {
    $db = new SQLite3($db_path, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(3000);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Cannot open database']);
    exit;
}

try {
    if ($q !== '') {
        $safe_q = fts_safe($q);
        if ($safe_q === '') {
            echo json_encode(['query' => $q, 'count' => 0, 'results' => []]);
            exit;
        }

        $year_filter = '';
        $type_filter = '';
        if ($year !== '') $year_filter = "AND strftime('%Y', p.post_date) = '" . $db->escapeString($year) . "'";
        if ($type !== '' && in_array($type, ['newsletter','podcast','page']))
            $type_filter = "AND p.type = '" . $db->escapeString($type) . "'";

        $stmt = $db->prepare("
            SELECT p.post_id, p.slug, p.title, p.subtitle, p.post_date, p.type, p.word_count,
                   snippet(posts_fts, 3, '<mark>', '</mark>', '…', 30) AS snippet,
                   f.rank
            FROM posts_fts f
            JOIN posts p ON p.post_id = f.post_id
            WHERE posts_fts MATCH :q
            $year_filter
            $type_filter
            ORDER BY f.rank
            LIMIT :limit
        ");
        $stmt->bindValue(':q',     $safe_q, SQLITE3_TEXT);
        $stmt->bindValue(':limit', $limit,  SQLITE3_INTEGER);

    } else {
        $year_filter = '';
        $type_filter = '';
        if ($year !== '') $year_filter = "AND strftime('%Y', post_date) = '" . $db->escapeString($year) . "'";
        if ($type !== '' && in_array($type, ['newsletter','podcast','page']))
            $type_filter = "AND type = '" . $db->escapeString($type) . "'";

        $stmt = $db->prepare("
            SELECT post_id, slug, title, subtitle, post_date, type, word_count,
                   substr(body_text, 1, 300) AS snippet
            FROM posts
            WHERE 1=1
            $year_filter
            $type_filter
            ORDER BY post_date DESC
            LIMIT :limit
        ");
        $stmt->bindValue(':limit', $limit, SQLITE3_INTEGER);
    }

    $result = $stmt->execute();
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[] = $row;
    }

    $db->close();
    echo json_encode(['query' => $q, 'count' => count($rows), 'results' => $rows]);

} catch (Exception $e) {
    $db->close();
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
