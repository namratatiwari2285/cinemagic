<?php
/**
 * Live movie search JSON endpoint (?q=...).
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
$q = trim((string)($_GET['q'] ?? ''));

if (mb_strlen($q, 'UTF-8') < 1) {
    echo json_encode(['ok' => true, 'results' => []]);
    exit;
}

$pdo = db();
$like = '%' . $q . '%';
$stmt = $pdo->prepare("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url,
           ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(r.id) AS review_count
    FROM movies m
    LEFT JOIN reviews r ON r.movie_id = m.id
    WHERE m.is_active = 1
      AND (m.title LIKE ? OR m.genre LIKE ? OR m.language LIKE ?)
    GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url
    ORDER BY m.release_date DESC, m.id ASC
    LIMIT 8
");
$stmt->execute([$like, $like, $like]);
$rows = $stmt->fetchAll();

$results = [];
foreach ($rows as $row) {
    $results[] = [
        'id'           => (int)$row['id'],
        'title'        => $row['title'],
        'genre'        => $row['genre'] ?: '',
        'language'     => $row['language'] ?: '',
        'duration_min' => (int)$row['duration_min'],
        'rating'       => $row['rating'] ?: '',
        'avg_rating'   => $row['avg_rating'] !== null ? (float)$row['avg_rating'] : null,
        'poster'       => poster_src($row['poster_url']),
        'url'          => url('movie.php?id=' . (int)$row['id']),
    ];
}

echo json_encode(['ok' => true, 'results' => $results]);
