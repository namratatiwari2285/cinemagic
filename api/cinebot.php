<?php
/**
 * CineBot AI Assistant Endpoint (POST + CSRF).
 * Hybrid Engine: Grounds answers in live MariaDB data, optionally calls Gemini API
 * if a valid key is configured and reachable, and seamlessly falls back to
 * an intelligent local SQL NLP engine so it NEVER fails offline or at exhibitions.
 */
require_once __DIR__ . '/../includes/auth.php';
if (file_exists(__DIR__ . '/../includes/ai_secret.local.php')) {
    require_once __DIR__ . '/../includes/ai_secret.local.php';
}

header('Content-Type: application/json; charset=utf-8');
send_no_store_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'reply' => 'Method not allowed.']);
    exit;
}

$submitted = $_POST['csrf_token'] ?? '';
$expected = $_SESSION['csrf_token'] ?? '';
if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'reply' => 'Session expired. Please refresh the page.']);
    exit;
}

$message = trim((string)($_POST['message'] ?? ''));
if ($message === '' || mb_strlen($message, 'UTF-8') > 300) {
    echo json_encode(['ok' => false, 'reply' => 'Please ask a short question about movies, showtimes, snacks, or promo codes!']);
    exit;
}

$pdo = db();
$lower = mb_strtolower($message, 'UTF-8');

// 1. Fetch live database context
$movies = $pdo->query("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.release_date,
           ROUND(AVG(r.rating), 1) AS avg_rating,
           MIN(CASE WHEN s.is_active = 1 AND s.show_time > NOW() THEN s.price END) AS min_price,
           COUNT(DISTINCT CASE WHEN s.is_active = 1 AND s.show_time > NOW() THEN s.id END) AS upcoming_shows
    FROM movies m
    LEFT JOIN reviews r ON r.movie_id = m.id
    LEFT JOIN shows s ON s.movie_id = m.id
    WHERE m.is_active = 1
    GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.release_date
    ORDER BY avg_rating DESC, m.release_date DESC
")->fetchAll();

$coupons = $pdo->query("
    SELECT code, discount_type, discount_value, min_amount, max_discount
    FROM coupons
    WHERE is_active = 1 AND (expires_at IS NULL OR expires_at >= CURDATE())
")->fetchAll();

$snacks = $pdo->query("SELECT name, price FROM snacks WHERE is_active = 1 ORDER BY price ASC")->fetchAll();

// 2. Smart Local SQL Intent Engine (instant, works offline & matches English + Hinglish)
$links = [];
$localReply = '';

// Check if user mentioned a specific movie title
$matchedMovie = null;
foreach ($movies as $m) {
    if (mb_stripos($lower, mb_strtolower($m['title'], 'UTF-8')) !== false) {
        $matchedMovie = $m;
        break;
    }
}

if ($matchedMovie) {
    $shStmt = $pdo->prepare("
        SELECT s.id, s.show_time, s.price, sc.name AS screen_name,
               ((sc.total_rows * sc.seats_per_row) - COUNT(bs.id)) AS seats_left
        FROM shows s
        INNER JOIN screens sc ON sc.id = s.screen_id
        LEFT JOIN booking_seats bs ON bs.show_id = s.id AND bs.active = 1
        WHERE s.movie_id = ? AND s.is_active = 1 AND s.show_time > NOW()
        GROUP BY s.id, s.show_time, s.price, sc.name, sc.total_rows, sc.seats_per_row
        ORDER BY s.show_time ASC
        LIMIT 3
    ");
    $shStmt->execute([(int)$matchedMovie['id']]);
    $mShows = $shStmt->fetchAll();

    $star = $matchedMovie['avg_rating'] ? ('★ ' . $matchedMovie['avg_rating'] . '/5') : 'New Release';
    $localReply = "🎬 **{$matchedMovie['title']}** ({$matchedMovie['language']} · {$matchedMovie['genre']} · {$matchedMovie['duration_min']} min · {$star}). ";
    if (!empty($mShows)) {
        $parts = [];
        foreach ($mShows as $ms) {
            $parts[] = format_show_datetime($ms['show_time']) . ' (' . $ms['screen_name'] . ', ' . (int)$ms['seats_left'] . ' seats left, from ' . money($ms['price']) . ')';
        }
        $localReply .= 'Next showtimes: ' . implode(' | ', $parts) . '.';
    } else {
        $localReply .= 'Upcoming release — releasing ' . date('j M Y', strtotime($matchedMovie['release_date'])) . '!';
    }
    $links[] = ['label' => 'Book ' . $matchedMovie['title'], 'url' => url('movie.php?id=' . (int)$matchedMovie['id'])];
} elseif (preg_match('/(promo|coupon|discount|offer|code|deal|sasta)/i', $lower)) {
    if (!empty($coupons)) {
        $cParts = [];
        foreach ($coupons as $c) {
            $desc = $c['discount_type'] === 'percent' ? ((int)$c['discount_value'] . '% OFF') : (money($c['discount_value']) . ' OFF');
            $cParts[] = "{$c['code']} ({$desc}, min " . money($c['min_amount']) . ")";
        }
        $localReply = '🎟️ Active CineMagic promo codes you can apply at checkout right now: ' . implode(' • ', $cParts) . '. Plus earn 1 Magic Point per ₹100 spent!';
    } else {
        $localReply = 'No active promo codes right now, but you still earn Magic Loyalty Points on every booking!';
    }
} elseif (preg_match('/(snack|popcorn|food|combo|nacho|drink|khana)/i', $lower)) {
    $snParts = array_map(static fn($s) => $s['name'] . ' (' . money($s['price']) . ')', array_slice($snacks, 0, 5));
    $localReply = '🍿 Pre-order snacks during seat selection with zero queue: ' . implode(' • ', $snParts) . '.';
} elseif (preg_match('/(cheap|budget|low|kam|price|sasta|affordable)/i', $lower)) {
    $cheapShow = $pdo->query("
        SELECT s.id, s.price, s.show_time, m.title, m.id AS movie_id, sc.name AS screen_name
        FROM shows s
        INNER JOIN movies m ON m.id = s.movie_id AND m.is_active = 1
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE s.is_active = 1 AND s.show_time > DATE_ADD(NOW(), INTERVAL 15 MINUTE)
        ORDER BY s.price ASC, s.show_time ASC
        LIMIT 3
    ")->fetchAll();
    if (!empty($cheapShow)) {
        $top = $cheapShow[0];
        $localReply = "💸 Most affordable upcoming screening: **{$top['title']}** at " . format_show_datetime($top['show_time']) . " ({$top['screen_name']}) starting at just **" . money($top['price']) . "**! Apply code `FIRST50` for ₹50 extra off.";
        $links[] = ['label' => 'Pick Seats (' . money($top['price']) . ')', 'url' => url('seats.php?show=' . (int)$top['id'])];
    } else {
        $localReply = 'Browse Now Showing to see all current ticket prices!';
    }
} elseif (preg_match('/(upcoming|coming soon|new release|aane wali)/i', $lower)) {
    $up = array_values(array_filter($movies, static fn($m) => !empty($m['release_date']) && strtotime($m['release_date']) > time()));
    if (!empty($up)) {
        $names = array_map(static fn($m) => $m['title'] . ' (' . date('j M', strtotime($m['release_date'])) . ')', $up);
        $localReply = '🗓️ Upcoming releases at CineMagic: ' . implode(' • ', $names) . '. Save them to your Watchlist!';
        foreach (array_slice($up, 0, 2) as $u) {
            $links[] = ['label' => $u['title'], 'url' => url('movie.php?id=' . (int)$u['id'])];
        }
    } else {
        $localReply = 'Check the Coming Soon tab for upcoming releases!';
    }
} elseif (preg_match('/(hindi|english|tamil|telugu|japanese|action|sci-fi|scifi|thriller|drama|romance|animation|mystery|adventure)/i', $lower, $langMatch)) {
    $kw = strtolower($langMatch[1]);
    if ($kw === 'scifi') $kw = 'sci-fi';
    $hits = array_values(array_filter($movies, static function ($m) use ($kw) {
        return strtolower((string)$m['language']) === $kw || strtolower((string)$m['genre']) === $kw;
    }));
    if (!empty($hits)) {
        $list = array_map(static fn($m) => $m['title'] . ($m['avg_rating'] ? " (★ {$m['avg_rating']})" : ''), array_slice($hits, 0, 4));
        $localReply = '✨ Top ' . ucfirst($kw) . ' picks on CineMagic: ' . implode(' • ', $list) . '.';
        foreach (array_slice($hits, 0, 3) as $h) {
            $links[] = ['label' => 'Book ' . $h['title'], 'url' => url('movie.php?id=' . (int)$h['id'])];
        }
    }
}

if ($localReply === '') {
    // Best rated / general recommendation fallback
    $topMovies = array_slice($movies, 0, 3);
    $list = array_map(static fn($m) => $m['title'] . ' (' . $m['genre'] . ', ★ ' . ($m['avg_rating'] ?: '4.5') . ')', $topMovies);
    $localReply = '✨ Here are the highest-rated movies playing on CineMagic right now: ' . implode(' • ', $list) . '. Ask me about showtimes, promo codes, snacks, or any genre/language!';
    foreach ($topMovies as $tm) {
        $links[] = ['label' => 'Book ' . $tm['title'], 'url' => url('movie.php?id=' . (int)$tm['id'])];
    }
}

// 3. Optional live Gemini API with automatic multi-key rotation (strict 3s timeout per key)
$finalReply = $localReply;
$engine = 'CineMagic SQL AI';
$apiKeys = [];
if (defined('CINEMAGIC_AI_KEYS') && is_array(CINEMAGIC_AI_KEYS)) {
    $apiKeys = CINEMAGIC_AI_KEYS;
} elseif (defined('CINEMAGIC_AI_KEY') && CINEMAGIC_AI_KEY !== '') {
    $apiKeys = [CINEMAGIC_AI_KEY];
} elseif (getenv('CINEMAGIC_AI_KEY')) {
    $apiKeys = [getenv('CINEMAGIC_AI_KEY')];
}

if (!empty($apiKeys) && function_exists('curl_init')) {
    $movieSummary = [];
    foreach (array_slice($movies, 0, 8) as $m) {
        $movieSummary[] = "{$m['title']} ({$m['language']}, {$m['genre']}, rating " . ($m['avg_rating'] ?: 'new') . ", from " . ($m['min_price'] ? 'Rs.' . $m['min_price'] : 'upcoming') . ")";
    }
    $couponSummary = array_map(static fn($c) => $c['code'], $coupons);
    $sysPrompt = "You are CineBot, the friendly AI assistant for CineMagic cinema booking website. Reply in 2-3 short, crisp sentences (English or Hinglish matching the user). ONLY use these real database facts: Movies: " . implode('; ', $movieSummary) . ". Active Promo Codes: " . implode(', ', $couponSummary) . ". Never invent fake movies or prices.";

    $payload = json_encode([
        'contents' => [
            ['parts' => [['text' => $sysPrompt . "\n\nUser asks: " . $message]]]
        ],
        'generationConfig' => ['maxOutputTokens' => 140, 'temperature' => 0.5],
    ]);

    foreach ($apiKeys as $tryKey) {
        $tryKey = trim((string)$tryKey);
        if ($tryKey === '') continue;

        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . rawurlencode($tryKey));
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
        ]);
        $rawResp = @curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && is_string($rawResp)) {
            $decoded = json_decode($rawResp, true);
            $aiText = trim((string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? ''));
            if ($aiText !== '') {
                $finalReply = $aiText;
                $engine = 'Gemini AI + Live MariaDB';
                break;
            }
        }
    }
}

echo json_encode([
    'ok'     => true,
    'reply'  => $finalReply,
    'engine' => $engine,
    'links'  => $links,
]);
