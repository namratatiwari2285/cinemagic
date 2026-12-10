<?php
/**
 * AI Mood & Personalized Movie Recommender Endpoint (?mood=...).
 * Scores movies from MariaDB using mood-genre weights + user history (bookings/watchlist/reviews).
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

$mood = strtolower(trim((string)($_GET['mood'] ?? 'foryou')));
$pdo = db();
$user = current_user();

$moodGenres = [
    'adrenaline' => ['Action', 'Sci-Fi', 'Thriller'],
    'scifi'      => ['Sci-Fi', 'Adventure', 'Action'],
    'family'     => ['Animation', 'Drama', 'Adventure'],
    'mystery'    => ['Mystery', 'Thriller', 'Drama'],
    'romance'    => ['Romance', 'Drama', 'Animation'],
];

// Personalized user affinity genres from bookings + watchlist + reviews
$userAffinity = [];
if ($user) {
    $affStmt = $pdo->prepare("
        SELECT m.genre, COUNT(*) AS weight
        FROM movies m
        WHERE m.genre IS NOT NULL AND m.genre <> '' AND (
            m.id IN (SELECT s.movie_id FROM bookings b INNER JOIN shows s ON s.id = b.show_id WHERE b.user_id = ?)
            OR m.id IN (SELECT movie_id FROM watchlist WHERE user_id = ?)
            OR m.id IN (SELECT movie_id FROM reviews WHERE user_id = ? AND rating >= 4)
        )
        GROUP BY m.genre
    ");
    $affStmt->execute([(int)$user['id'], (int)$user['id'], (int)$user['id']]);
    foreach ($affStmt->fetchAll() as $row) {
        $userAffinity[$row['genre']] = (int)$row['weight'];
    }
}

$movies = $pdo->query("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url,
           ROUND(AVG(r.rating), 1) AS avg_rating,
           COUNT(DISTINCT CASE WHEN s.is_active = 1 AND s.show_time > NOW() THEN s.id END) AS live_shows
    FROM movies m
    LEFT JOIN reviews r ON r.movie_id = m.id
    LEFT JOIN shows s ON s.movie_id = m.id
    WHERE m.is_active = 1
    GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url
")->fetchAll();

$scored = [];
foreach ($movies as $m) {
    $score = 72;
    $reason = 'Popular on CineMagic';

    if ($m['avg_rating'] !== null) {
        $score += (int)round(((float)$m['avg_rating'] - 3.0) * 8);
    }
    if ((int)$m['live_shows'] > 0) {
        $score += 4;
    }

    if ($mood === 'foryou') {
        if (!empty($userAffinity[$m['genre']])) {
            $score += 14;
            $reason = 'Matches your ' . $m['genre'] . ' history';
        } elseif ($m['avg_rating'] !== null && (float)$m['avg_rating'] >= 4.5) {
            $score += 9;
            $reason = 'Top-rated audience pick (★ ' . $m['avg_rating'] . ')';
        }
    } elseif (isset($moodGenres[$mood])) {
        $idx = array_search($m['genre'], $moodGenres[$mood], true);
        if ($idx === 0) {
            $score += 18;
            $reason = 'Perfect ' . $m['genre'] . ' mood match';
        } elseif ($idx !== false) {
            $score += 11;
            $reason = 'Strong ' . $m['genre'] . ' vibe';
        } else {
            $score -= 10;
        }
    }

    $score = max(65, min(99, $score));
    $scored[] = [
        'id'           => (int)$m['id'],
        'title'        => $m['title'],
        'genre'        => $m['genre'] ?: 'Feature',
        'language'     => $m['language'] ?: '',
        'duration_min' => (int)$m['duration_min'],
        'avg_rating'   => $m['avg_rating'] !== null ? (float)$m['avg_rating'] : null,
        'match_pct'    => $score,
        'reason'       => $reason,
        'poster'       => poster_src($m['poster_url']),
        'url'          => url('movie.php?id=' . (int)$m['id']),
    ];
}

usort($scored, static fn($a, $b) => $b['match_pct'] <=> $a['match_pct']);
echo json_encode(['ok' => true, 'mood' => $mood, 'movies' => array_slice($scored, 0, 4)]);
