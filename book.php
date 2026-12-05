<?php
/**
 * Booking creation endpoint (POST only).
 * Validates CSRF, auth, show cutoff, seat coordinates, and reserves seats inside an atomic transaction.
 */

require_once __DIR__ . '/includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    render_error_page(405, 'Method Not Allowed', 'Bookings can only be submitted via the seat selection form.');
}

csrf_check();

$user = current_user();
if (!$user) {
    $showIdForNext = filter_var($_POST['show_id'] ?? null, FILTER_VALIDATE_INT);
    $nextTarget = ($showIdForNext && $showIdForNext > 0) ? ('seats.php?show=' . $showIdForNext) : 'index.php';
    flash('Please sign in to complete your booking.', 'info');
    redirect(url('login.php?next=' . rawurlencode($nextTarget)));
}
send_no_store_headers();

$showId = filter_var($_POST['show_id'] ?? null, FILTER_VALIDATE_INT);
if (!$showId || $showId <= 0) {
    flash('Invalid show selected.', 'danger');
    redirect(url('index.php'));
}

$pdo = db();

// 1. Validate show, movie, and booking cutoff
$showStmt = $pdo->prepare('
    SELECT s.id, s.movie_id, s.show_time, s.price, s.is_active AS show_active,
           m.is_active AS movie_active,
           sc.total_rows, sc.seats_per_row
    FROM shows s
    INNER JOIN movies m ON m.id = s.movie_id
    INNER JOIN screens sc ON sc.id = s.screen_id
    WHERE s.id = ?
    LIMIT 1
');
$showStmt->execute([$showId]);
$show = $showStmt->fetch();

if (!$show || (int)$show['show_active'] !== 1 || (int)$show['movie_active'] !== 1) {
    flash('This show is no longer available.', 'danger');
    redirect(url('index.php'));
}

$showTs = strtotime($show['show_time']);
if (($showTs - time()) <= (BOOKING_CUTOFF_MINUTES * 60)) {
    flash('Online booking for this show has closed.', 'warn');
    redirect(url('movie.php?id=' . (int)$show['movie_id']));
}

// 2. Duplicate-submit guard via request_token
$rawToken = $_POST['request_token'] ?? '';
$requestToken = (is_string($rawToken) && preg_match('/^[a-f0-9]{32}$/i', trim($rawToken)))
    ? strtolower(trim($rawToken))
    : null;

if ($requestToken !== null) {
    $dupStmt = $pdo->prepare('SELECT booking_code FROM bookings WHERE user_id = ? AND request_token = ? LIMIT 1');
    $dupStmt->execute([(int)$user['id'], $requestToken]);
    $existing = $dupStmt->fetch();
    if ($existing) {
        redirect(url('ticket.php?code=' . rawurlencode($existing['booking_code'])), 303);
    }
}

// 3. Validate and normalize seats input
$rawSeats = $_POST['seats'] ?? '';
$seatCandidates = [];
if (is_string($rawSeats)) {
    $seatCandidates = explode(',', $rawSeats);
} elseif (is_array($rawSeats)) {
    foreach ($rawSeats as $item) {
        if (!is_string($item)) {
            flash('Invalid seat selection format.', 'danger');
            redirect(url('seats.php?show=' . $showId));
        }
        $seatCandidates[] = $item;
    }
} else {
    flash('Invalid seat selection format.', 'danger');
    redirect(url('seats.php?show=' . $showId));
}

$seats = [];
foreach ($seatCandidates as $s) {
    $clean = strtoupper(trim($s));
    if ($clean !== '') {
        $seats[] = $clean;
    }
}
$seats = array_values(array_unique($seats));

if (count($seats) < 1) {
    flash('Please select at least 1 seat.', 'warn');
    redirect(url('seats.php?show=' . $showId));
}
if (count($seats) > MAX_SEATS_PER_BOOKING) {
    $_SESSION['restore_seats'][$showId] = array_slice($seats, 0, MAX_SEATS_PER_BOOKING);
    flash('Maximum ' . MAX_SEATS_PER_BOOKING . ' seats allowed per booking.', 'danger');
    redirect(url('seats.php?show=' . $showId));
}

$maxRow = max(1, min(26, (int)$show['total_rows']));
$maxCol = max(1, min(30, (int)$show['seats_per_row']));

foreach ($seats as $seat) {
    if (!preg_match('/^([A-Z])([1-9][0-9]?)$/', $seat, $m)) {
        flash('Invalid seat code: ' . $seat, 'danger');
        redirect(url('seats.php?show=' . $showId));
    }
    $rowNum = ord($m[1]) - 64;
    $colNum = (int)$m[2];
    if ($rowNum < 1 || $rowNum > $maxRow || $colNum < 1 || $colNum > $maxCol) {
        flash('Seat ' . $seat . ' does not exist in this auditorium.', 'danger');
        redirect(url('seats.php?show=' . $showId));
    }
}

// 4. Compute price strictly server-side
$unitPrice = (float)$show['price'];
$totalAmount = round($unitPrice * count($seats), 2);

// Helper to generate an 8-char human-friendly booking code
$generateCode = static function (): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $len = strlen($alphabet);
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, $len - 1)];
    }
    return $code;
};

// 5. Atomic transaction
$bookingCode = '';
try {
    $pdo->beginTransaction();

    // Re-check show & cutoff inside transaction
    $recheck = $pdo->prepare('SELECT show_time, is_active FROM shows WHERE id = ? FOR UPDATE');
    $recheck->execute([$showId]);
    $lockedShow = $recheck->fetch();
    if (!$lockedShow || (int)$lockedShow['is_active'] !== 1 || (strtotime($lockedShow['show_time']) - time()) <= (BOOKING_CUTOFF_MINUTES * 60)) {
        $pdo->rollBack();
        flash('Online booking for this show has closed.', 'warn');
        redirect(url('movie.php?id=' . (int)$show['movie_id']), 303);
    }

    $insertedBookingId = 0;
    $insBooking = $pdo->prepare('
        INSERT INTO bookings (booking_code, user_id, show_id, total_amount, status, request_token)
        VALUES (?, ?, ?, ?, \'confirmed\', ?)
    ');

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $bookingCode = $generateCode();
        try {
            $insBooking->execute([
                $bookingCode,
                (int)$user['id'],
                $showId,
                $totalAmount,
                $requestToken,
            ]);
            $insertedBookingId = (int)$pdo->lastInsertId();
            break;
        } catch (PDOException $ex) {
            $msg = $ex->getMessage();
            if ($ex->getCode() === '23000' && str_contains($msg, 'uniq_user_token') && $requestToken !== null) {
                $pdo->rollBack();
                $dupStmt = $pdo->prepare('SELECT booking_code FROM bookings WHERE user_id = ? AND request_token = ? LIMIT 1');
                $dupStmt->execute([(int)$user['id'], $requestToken]);
                $existing = $dupStmt->fetch();
                if ($existing) {
                    redirect(url('ticket.php?code=' . rawurlencode($existing['booking_code'])), 303);
                }
                throw $ex;
            }
            if ($ex->getCode() === '23000' && str_contains($msg, 'uniq_booking_code') && $attempt < 2) {
                continue;
            }
            throw $ex;
        }
    }

    if ($insertedBookingId <= 0) {
        throw new RuntimeException('Failed to allocate unique booking code.');
    }

    $insSeat = $pdo->prepare('
        INSERT INTO booking_seats (booking_id, show_id, seat_label, price, active)
        VALUES (?, ?, ?, ?, 1)
    ');
    foreach ($seats as $seat) {
        $insSeat->execute([$insertedBookingId, $showId, $seat, $unitPrice]);
    }

    $pdo->commit();
} catch (PDOException $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($ex->getCode() === '23000' && str_contains($ex->getMessage(), 'uniq_active_seat')) {
        // Find which requested seats are already held so we can restore the rest
        $placeholders = implode(',', array_fill(0, count($seats), '?'));
        $takenStmt = $pdo->prepare("SELECT seat_label FROM booking_seats WHERE show_id = ? AND active = 1 AND seat_label IN ($placeholders)");
        $takenStmt->execute(array_merge([$showId], $seats));
        $nowTaken = $takenStmt->fetchAll(PDO::FETCH_COLUMN);

        $remaining = array_values(array_diff($seats, $nowTaken));
        $_SESSION['restore_seats'][$showId] = $remaining;

        $takenDisplay = !empty($nowTaken) ? implode(', ', $nowTaken) : 'one of your selected seats';
        flash('Seat ' . $takenDisplay . ' was just taken. Please pick another.', 'warn');
        redirect(url('seats.php?show=' . $showId), 303);
    }

    error_log('[CinePass Booking PDO Error] ' . $ex->getMessage());
    $_SESSION['restore_seats'][$showId] = $seats;
    flash('Something went wrong, try again.', 'danger');
    redirect(url('seats.php?show=' . $showId), 303);
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[CinePass Booking Error] ' . $ex->getMessage());
    $_SESSION['restore_seats'][$showId] = $seats;
    flash('Something went wrong, try again.', 'danger');
    redirect(url('seats.php?show=' . $showId), 303);
}

audit('booking_create', 'Booked ' . $bookingCode . ' (show #' . $showId . ': ' . implode(',', $seats) . ')', (int)$user['id']);
unset($_SESSION['restore_seats'][$showId]);

redirect(url('ticket.php?code=' . rawurlencode($bookingCode)), 303);
