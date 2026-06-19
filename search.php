<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$db_path = dirname(__DIR__) . '/private/randomwire_index.db';

if (!file_exists($db_path)) {
    http_response_code(500);
    echo json_encode(['error' => 'Database not found']);
    exit;
}

$q     = trim($_GET['q'] ?? '');
$year  = trim($_GET['year'] ?? '');
$type  = trim($_GET['type'] ?? '');
$limit = min((int)($_GET['limit'] ?? 50), 100);

try {
    $db = new SQLite3($db_path, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(3000);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Cannot open database']);
    exit;
}

$conditions = [];
$params     = [];

if ($q !== '') {
    $conditions[] = 'posts_fts MATCH :q';
    $params[':q'] = $q;
}
if ($year !== '') {
    $conditions[] = "strftime('%Y', p.post_date) = :year";
    $params[':year'] = $year;
}
if ($type !== '' && in_array($type, ['newsletter','podcast','page'])) {
    $conditions[] = 'p.type = :type';
    $params[':type'] = $type;
}

$where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

if ($q !== '') {
    $sql = "
        SELECT p.post_id, p.slug, p.title, p.subtitle, p.post_date, p.type, p.word_count,
               snippet(posts_fts, 2, '<mark>', '</mark>', '…', 30) AS snippet,
               rank
        FROM posts_fts f
        JOIN posts p ON p.post_id = f.post_id
        $where
        ORDER BY rank
        LIMIT :limit
    ";
} else {
    $sql = "
        SELECT p.post_id, p.slug, p.title, p.subtitle, p.post_date, p.type, p.word_count,
               substr(p.body_text, 1, 300) AS snippet
        FROM posts p
        $where
        ORDER BY p.post_date DESC
        LIMIT :limit
    ";
}

$stmt = $db->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, SQLITE3_TEXT);
}
$stmt->bindValue(':limit', $limit, SQLITE3_INTEGER);

$result = $stmt->execute();
$rows = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $rows[] = $row;
}

$db->close();

echo json_encode([
    'query'   => $q,
    'count'   => count($rows),
    'results' => $rows,
]);
