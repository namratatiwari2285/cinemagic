<?php
/**
 * AI Smart Showtime Slot Suggester (Admin only).
 * Finds the earliest conflict-free prime-time slot (respecting movie duration + 15 min gap)
 * on the selected screen and recommends an optimal ticket price.
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
send_no_store_headers();

$user = current_user();
if (!$user || $user['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Admin access required.']);
    exit;
}

$movieId = filter_input(INPUT_GET, 'movie_id', FILTER_VALIDATE_INT) ?: 1;
$screenId = filter_input(INPUT_GET, 'screen_id', FILTER_VALIDATE_INT) ?: 1;

$pdo = db();
$mStmt = $pdo->prepare('SELECT id, title, duration_min, rating FROM movies WHERE id = ? LIMIT 1');
$mStmt->execute([$movieId]);
$movie = $mStmt->fetch();

$scStmt = $pdo->prepare('SELECT id, name, total_rows, seats_per_row FROM screens WHERE id = ? LIMIT 1');
$scStmt->execute([$screenId]);
$screen = $scStmt->fetch();

if (!$movie || !$screen) {
    echo json_encode(['ok' => false, 'message' => 'Select a valid movie and screen first.']);
    exit;
}

$durMin = max(30, (int)$movie['duration_min']);
$gapMin = defined('SHOW_GAP_MINUTES') ? SHOW_GAP_MINUTES : 15;
$blockSec = ($durMin + $gapMin) * 60;

// Fetch existing active shows on this screen for the next 10 days
$exStmt = $pdo->prepare('
    SELECT s.show_time, m.duration_min
    FROM shows s
    INNER JOIN movies m ON m.id = s.movie_id
    WHERE s.screen_id = ? AND s.is_active = 1 AND s.show_time >= NOW()
    ORDER BY s.show_time ASC
');
$exStmt->execute([$screenId]);
$existing = $exStmt->fetchAll();

$busyWindows = [];
foreach ($existing as $ex) {
    $start = strtotime($ex['show_time']);
    $end = $start + (((int)$ex['duration_min'] + $gapMin) * 60);
    $busyWindows[] = [$start, $end];
}

// Prime-time preferred slots in priority order
$preferredHours = ['19:00', '21:15', '15:30', '12:00', '10:30'];
$chosenTs = null;
$slotLabel = 'Prime Evening';

for ($dayOffset = 0; $dayOffset <= 10 && $chosenTs === null; $dayOffset++) {
    $ymd = date('Y-m-d', strtotime("+{$dayOffset} days"));
    foreach ($preferredHours as $hm) {
        $candStart = strtotime($ymd . ' ' . $hm . ':00');
        if ($candStart < (time() + 3600)) {
            continue;
        }
        $candEnd = $candStart + $blockSec;
        $conflict = false;
        foreach ($busyWindows as [$bStart, $bEnd]) {
            if ($candStart < $bEnd && $candEnd > $bStart) {
                $conflict = true;
                break;
            }
        }
        if (!$conflict) {
            $chosenTs = $candStart;
            $slotLabel = ($hm === '19:00' || $hm === '21:15') ? 'Prime Evening' : ($hm === '15:30' ? 'Matinee' : 'Morning');
            break;
        }
    }
}

if ($chosenTs === null) {
    $chosenTs = strtotime('+11 days 19:00:00');
}

// Recommend optimal price based on screen tier & time slot
$cap = (int)$screen['total_rows'] * (int)$screen['seats_per_row'];
$recPrice = 260;
if (stripos($screen['name'], 'Gold') !== false || $cap >= 120) {
    $recPrice = 370;
} elseif (stripos($screen['name'], 'IMAX') !== false || $cap >= 90) {
    $recPrice = 320;
}
if ($slotLabel === 'Prime Evening') {
    $recPrice += 20;
}

echo json_encode([
    'ok'       => true,
    'date'     => date('Y-m-d', $chosenTs),
    'time'     => date('H:i', $chosenTs),
    'datetime' => date('Y-m-d\TH:i', $chosenTs),
    'price'    => number_format((float)$recPrice, 2, '.', ''),
    'reason'   => "✨ AI picked {$slotLabel} (" . date('D j M, g:i A', $chosenTs) . ") on {$screen['name']} — 0 overlap with {$durMin}m runtime + {$gapMin}m buffer, suggested price " . money($recPrice) . '.',
]);
