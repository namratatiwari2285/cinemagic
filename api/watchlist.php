<?php
/**
 * Toggle movie in logged-in user's watchlist (POST + CSRF).
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$submitted = $_POST['csrf_token'] ?? '';
$expected = $_SESSION['csrf_token'] ?? '';
if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Session expired. Please refresh.']);
    exit;
}

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'login_required' => true, 'message' => 'Sign in to save movies to your watchlist.']);
    exit;
}

$movieId = filter_var($_POST['movie_id'] ?? null, FILTER_VALIDATE_INT);
if (!$movieId || $movieId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid movie.']);
    exit;
}

$pdo = db();
$check = $pdo->prepare('SELECT id FROM watchlist WHERE user_id = ? AND movie_id = ? LIMIT 1');
$check->execute([(int)$user['id'], $movieId]);
$existing = $check->fetch();

if ($existing) {
    $del = $pdo->prepare('DELETE FROM watchlist WHERE id = ?');
    $del->execute([(int)$existing['id']]);
    echo json_encode(['ok' => true, 'saved' => false, 'message' => 'Removed from Watchlist']);
} else {
    $ins = $pdo->prepare('INSERT IGNORE INTO watchlist (user_id, movie_id) VALUES (?, ?)');
    $ins->execute([(int)$user['id'], $movieId]);
    echo json_encode(['ok' => true, 'saved' => true, 'message' => 'Saved to Watchlist']);
}
