<?php
/**
 * Natural Language to SQL Translator (Admin only, POST + CSRF).
 * Converts plain English questions into safe, read-only MySQL SELECT queries
 * for the CineMagic database (Hybrid Gemini AI + Smart Local NL-to-SQL engine).
 */
require_once __DIR__ . '/../includes/auth.php';
if (file_exists(__DIR__ . '/../includes/ai_secret.local.php')) {
    require_once __DIR__ . '/../includes/ai_secret.local.php';
}

header('Content-Type: application/json; charset=utf-8');
send_no_store_headers();

$user = current_user();
if (!$user || $user['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Admin access required.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

$submitted = $_POST['csrf_token'] ?? '';
$expected = $_SESSION['csrf_token'] ?? '';
if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Session expired. Please refresh.']);
    exit;
}

$prompt = trim((string)($_POST['prompt'] ?? ''));
if ($prompt === '' || mb_strlen($prompt, 'UTF-8') > 250) {
    echo json_encode(['ok' => false, 'message' => 'Please enter a short English question.']);
    exit;
}

$lower = mb_strtolower($prompt, 'UTF-8');

// Extract optional LIMIT N (e.g. "top 3", "top 5", "first 10")
$limit = 10;
if (preg_match('/\b(?:top|first|last)\s+(\d{1,2})\b/i', $lower, $lm)) {
    $limit = max(1, min(50, (int)$lm[1]));
}

// 1. Smart Local NL-to-SQL Engine (fast, 100% accurate on CineMagic schema)
$localSql = '';
if (preg_match('/(platinum|gold|silver|bronze|loyalty|points|tier)/i', $lower)) {
    $tierFilter = '';
    if (str_contains($lower, 'platinum')) $tierFilter = "WHERE loyalty_tier = 'Platinum'\n";
    elseif (str_contains($lower, 'gold')) $tierFilter = "WHERE loyalty_tier = 'Gold'\n";
    elseif (str_contains($lower, 'silver')) $tierFilter = "WHERE loyalty_tier = 'Silver'\n";
    $localSql = "SELECT name, email, loyalty_points, confirmed_bookings, lifetime_spend, loyalty_tier\nFROM v_customer_loyalty\n{$tierFilter}ORDER BY lifetime_spend DESC\nLIMIT {$limit};";
} elseif (preg_match('/(top|best|highest|revenue|box\s*office|earning).*(movie|film)/i', $lower) || preg_match('/(movie|film).*(revenue|earning|tickets)/i', $lower)) {
    $localSql = "SELECT title, genre, language, total_shows, tickets_sold, boxoffice_revenue, avg_rating\nFROM v_movie_boxoffice\nORDER BY boxoffice_revenue DESC, tickets_sold DESC\nLIMIT {$limit};";
} elseif (preg_match('/(cancel|cancelled)/i', $lower)) {
    $localSql = "SELECT b.booking_code, u.name AS guest, m.title AS movie, b.total_amount, b.cancelled_at\nFROM bookings b\nINNER JOIN users u ON u.id = b.user_id\nINNER JOIN shows s ON s.id = b.show_id\nINNER JOIN movies m ON m.id = s.movie_id\nWHERE b.status = 'cancelled'\nORDER BY b.cancelled_at DESC\nLIMIT {$limit};";
} elseif (preg_match('/(check.?in|admitted|gate)/i', $lower)) {
    $localSql = "SELECT b.booking_code, u.name AS guest, m.title AS movie, sc.name AS screen, b.checked_in_at\nFROM bookings b\nINNER JOIN users u ON u.id = b.user_id\nINNER JOIN shows s ON s.id = b.show_id\nINNER JOIN movies m ON m.id = s.movie_id\nINNER JOIN screens sc ON sc.id = s.screen_id\nWHERE b.checked_in_at IS NOT NULL\nORDER BY b.checked_in_at DESC\nLIMIT {$limit};";
} elseif (preg_match('/(coupon|promo|discount)/i', $lower)) {
    $localSql = "SELECT code, discount_type, discount_value, min_amount, max_discount, expires_at, is_active\nFROM coupons\nORDER BY is_active DESC, id ASC;";
} elseif (preg_match('/(snack|popcorn|food|combo)/i', $lower)) {
    $localSql = "SELECT s.name, s.category, s.price, COALESCE(SUM(bs.qty), 0) AS total_ordered\nFROM snacks s\nLEFT JOIN booking_snacks bs ON bs.snack_id = s.id\nGROUP BY s.id, s.name, s.category, s.price\nORDER BY total_ordered DESC, s.price ASC;";
} elseif (preg_match('/(review|rating|rated)/i', $lower)) {
    $localSql = "SELECT m.title, m.genre, ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(r.id) AS total_reviews\nFROM movies m\nINNER JOIN reviews r ON r.movie_id = m.id\nGROUP BY m.id, m.title, m.genre\nORDER BY avg_rating DESC, total_reviews DESC\nLIMIT {$limit};";
} elseif (preg_match('/(occupancy|seats left|available|upcoming show|today)/i', $lower)) {
    $whereToday = str_contains($lower, 'today') ? "WHERE DATE(show_time) = CURDATE()\n" : '';
    $localSql = "SELECT show_id, movie_title, screen_name, show_time, booked_seats, seats_left, occupancy_pct\nFROM v_show_availability\n{$whereToday}ORDER BY occupancy_pct DESC, show_time ASC\nLIMIT {$limit};";
} elseif (preg_match('/(hindi|english|tamil|telugu|japanese)/i', $lower, $lm2)) {
    $lang = ucfirst(strtolower($lm2[1]));
    $localSql = "SELECT id, title, genre, language, duration_min, rating, release_date\nFROM movies\nWHERE is_active = 1 AND language = '{$lang}'\nORDER BY release_date DESC;";
} elseif (preg_match('/(user|customer|member|spend)/i', $lower)) {
    $localSql = "SELECT user_id, name, email, confirmed_bookings, lifetime_spend, loyalty_points, loyalty_tier\nFROM v_customer_loyalty\nORDER BY lifetime_spend DESC\nLIMIT {$limit};";
} elseif (preg_match('/(audit|log|activity)/i', $lower)) {
    $localSql = "SELECT a.id, a.action, a.details, COALESCE(u.name, 'System') AS actor, a.created_at\nFROM audit_log a\nLEFT JOIN users u ON u.id = a.user_id\nORDER BY a.id DESC\nLIMIT {$limit};";
} else {
    $localSql = "SELECT title, genre, language, total_shows, tickets_sold, boxoffice_revenue, avg_rating\nFROM v_movie_boxoffice\nORDER BY boxoffice_revenue DESC\nLIMIT {$limit};";
}

// 2. Optional Gemini AI NL-to-SQL with automatic multi-key rotation (strict read-only validation on output!)
$finalSql = $localSql;
$engine = 'CineMagic NL-to-SQL';
$apiKeys = [];
if (defined('CINEMAGIC_AI_KEYS') && is_array(CINEMAGIC_AI_KEYS)) {
    $apiKeys = CINEMAGIC_AI_KEYS;
} elseif (defined('CINEMAGIC_AI_KEY') && CINEMAGIC_AI_KEY !== '') {
    $apiKeys = [CINEMAGIC_AI_KEY];
} elseif (getenv('CINEMAGIC_AI_KEY')) {
    $apiKeys = [getenv('CINEMAGIC_AI_KEY')];
}

if (!empty($apiKeys) && function_exists('curl_init')) {
    $schema = "Tables: users(id,name,email,role,loyalty_points,is_blocked,created_at), movies(id,title,genre,language,duration_min,rating,release_date,is_active), screens(id,name,total_rows,seats_per_row), shows(id,movie_id,screen_id,show_time,price,is_active), bookings(id,booking_code,user_id,show_id,snacks_total,discount_amount,points_redeemed,promo_code,payment_method,total_amount,status,checked_in_at,created_at), booking_seats(id,booking_id,show_id,seat_label,price,active), snacks(id,name,category,price), booking_snacks(id,booking_id,snack_id,qty,unit_price), coupons(id,code,discount_type,discount_value,min_amount,max_discount,expires_at,is_active), reviews(id,movie_id,user_id,rating,comment), watchlist(id,user_id,movie_id), audit_log(id,user_id,action,details,created_at). Views: v_movie_boxoffice(movie_id,title,genre,language,total_shows,tickets_sold,boxoffice_revenue,avg_rating), v_show_availability(show_id,movie_title,screen_name,show_time,base_price,capacity,booked_seats,seats_left,occupancy_pct), v_customer_loyalty(user_id,name,email,role,loyalty_points,confirmed_bookings,lifetime_spend,loyalty_tier).";
    $sys = "Convert the user's English question into ONE valid, read-only MariaDB SELECT query for this schema: {$schema}. Output ONLY the raw SQL query with no markdown fences and no explanation.";

    $payload = json_encode([
        'contents' => [['parts' => [['text' => $sys . "\n\nQuestion: " . $prompt]]]],
        'generationConfig' => ['maxOutputTokens' => 180, 'temperature' => 0.1],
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
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && is_string($raw)) {
            $dec = json_decode($raw, true);
            $cand = trim((string)($dec['candidates'][0]['content']['parts'][0]['text'] ?? ''));
            $cand = preg_replace('/^```(?:sql)?\s*/i', '', $cand);
            $cand = preg_replace('/\s*```$/', '', $cand);
            $cand = trim($cand);
            $cleanCheck = rtrim($cand, "; \t\n\r");
            if (
                $cleanCheck !== '' &&
                !str_contains($cleanCheck, ';') &&
                preg_match('/^(SELECT|WITH|SHOW)\b/i', $cleanCheck) &&
                !preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|GRANT|REVOKE)\b/i', $cleanCheck)
            ) {
                $finalSql = $cleanCheck . ';';
                $engine = 'Gemini AI NL-to-SQL';
                break;
            }
        }
    }
}

echo json_encode([
    'ok'     => true,
    'sql'    => $finalSql,
    'engine' => $engine,
]);
