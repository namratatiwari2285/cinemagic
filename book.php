<?php
/**
 * Booking creation endpoint (POST only).
 * Validates CSRF, auth, show cutoff, tiered seat pricing, snacks add-ons, promo coupons,
 * payment method, and reserves seats inside an atomic transaction.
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
$basePrice = (float)$show['price'];

$seatPricesMap = [];
$seatsSubtotal = 0.0;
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
    $tier = seat_tier_for_row($rowNum - 1, $maxRow, $basePrice);
    $seatPricesMap[$seat] = $tier['price'];
    $seatsSubtotal += $tier['price'];
}

// 4. Validate optional snacks add-ons server-side
$snacksToInsert = [];
$snacksTotal = 0.0;
$rawSnacksJson = $_POST['snacks_json'] ?? '';
if (is_string($rawSnacksJson) && trim($rawSnacksJson) !== '') {
    $decodedSnacks = json_decode($rawSnacksJson, true);
    if (is_array($decodedSnacks)) {
        $wantedIds = [];
        foreach ($decodedSnacks as $sid => $qty) {
            $idInt = filter_var($sid, FILTER_VALIDATE_INT);
            $qtyInt = filter_var($qty, FILTER_VALIDATE_INT);
            if ($idInt && $idInt > 0 && $qtyInt && $qtyInt > 0 && $qtyInt <= 10) {
                $wantedIds[$idInt] = $qtyInt;
            }
        }
        if (!empty($wantedIds)) {
            $ph = implode(',', array_fill(0, count($wantedIds), '?'));
            $snStmt = $pdo->prepare("SELECT id, price FROM snacks WHERE is_active = 1 AND id IN ($ph)");
            $snStmt->execute(array_keys($wantedIds));
            foreach ($snStmt->fetchAll() as $snRow) {
                $sid = (int)$snRow['id'];
                $q = $wantedIds[$sid];
                $uPrice = (float)$snRow['price'];
                $snacksToInsert[] = ['snack_id' => $sid, 'qty' => $q, 'unit_price' => $uPrice];
                $snacksTotal += round($uPrice * $q, 2);
            }
        }
    }
}

// 5. Validate optional promo code strictly server-side
$subtotalBeforeDiscount = round($seatsSubtotal + $snacksTotal, 2);
$discountAmount = 0.0;
$appliedPromoCode = null;
$rawPromo = strtoupper(trim((string)($_POST['promo_code'] ?? '')));
if ($rawPromo !== '') {
    $cpStmt = $pdo->prepare('SELECT * FROM coupons WHERE UPPER(code) = ? AND is_active = 1 LIMIT 1');
    $cpStmt->execute([$rawPromo]);
    $coupon = $cpStmt->fetch();
    if ($coupon) {
        $notExpired = empty($coupon['expires_at']) || strtotime($coupon['expires_at'] . ' 23:59:59') >= time();
        if ($notExpired && $subtotalBeforeDiscount >= (float)$coupon['min_amount']) {
            if ($coupon['discount_type'] === 'percent') {
                $disc = round($subtotalBeforeDiscount * ((float)$coupon['discount_value'] / 100.0), 2);
                if ($coupon['max_discount'] !== null && (float)$coupon['max_discount'] > 0) {
                    $disc = min($disc, (float)$coupon['max_discount']);
                }
            } else {
                $disc = round((float)$coupon['discount_value'], 2);
            }
            $discountAmount = min($disc, $subtotalBeforeDiscount);
            $appliedPromoCode = $coupon['code'];
        }
    }
}

$wantRedeemPoints = (($_POST['redeem_points'] ?? '0') === '1');
$pointsRedeemed = 0;
$pointsDiscount = 0.0;
$totalAmount = round(max(0.0, $subtotalBeforeDiscount - $discountAmount), 2);

$rawPay = trim((string)($_POST['payment_method'] ?? 'UPI'));
$paymentMethod = in_array($rawPay, ['UPI', 'Card', 'Wallet'], true) ? $rawPay : 'UPI';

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

// 6. Atomic transaction
$bookingCode = '';
try {
    $pdo->beginTransaction();

    $recheck = $pdo->prepare('SELECT show_time, is_active FROM shows WHERE id = ? FOR UPDATE');
    $recheck->execute([$showId]);
    $lockedShow = $recheck->fetch();
    if (!$lockedShow || (int)$lockedShow['is_active'] !== 1 || (strtotime($lockedShow['show_time']) - time()) <= (BOOKING_CUTOFF_MINUTES * 60)) {
        $pdo->rollBack();
        flash('Online booking for this show has closed.', 'warn');
        redirect(url('movie.php?id=' . (int)$show['movie_id']), 303);
    }

    // Lock user row and redeem Magic Loyalty Points atomically (1 pt = ₹5)
    if ($wantRedeemPoints && $totalAmount > 0) {
        $uLock = $pdo->prepare('SELECT loyalty_points FROM users WHERE id = ? FOR UPDATE');
        $uLock->execute([(int)$user['id']]);
        $availPts = max(0, (int)$uLock->fetchColumn());
        $maxPtsByAmt = (int)floor($totalAmount / 5.0);
        $pointsRedeemed = min($availPts, $maxPtsByAmt);
        if ($pointsRedeemed > 0) {
            $pointsDiscount = round($pointsRedeemed * 5.0, 2);
            $discountAmount = round($discountAmount + $pointsDiscount, 2);
            $totalAmount = round(max(0.0, $totalAmount - $pointsDiscount), 2);
            $deduct = $pdo->prepare('UPDATE users SET loyalty_points = loyalty_points - ? WHERE id = ?');
            $deduct->execute([$pointsRedeemed, (int)$user['id']]);
        }
    }

    $insertedBookingId = 0;
    $insBooking = $pdo->prepare('
        INSERT INTO bookings (booking_code, user_id, show_id, snacks_total, discount_amount, points_redeemed, promo_code, payment_method, total_amount, status, request_token)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'confirmed\', ?)
    ');

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $bookingCode = $generateCode();
        try {
            $insBooking->execute([
                $bookingCode,
                (int)$user['id'],
                $showId,
                $snacksTotal,
                $discountAmount,
                $pointsRedeemed,
                $appliedPromoCode,
                $paymentMethod,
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
        $insSeat->execute([$insertedBookingId, $showId, $seat, $seatPricesMap[$seat]]);
    }

    if (!empty($snacksToInsert)) {
        $insSnack = $pdo->prepare('
            INSERT INTO booking_snacks (booking_id, snack_id, qty, unit_price)
            VALUES (?, ?, ?, ?)
        ');
        foreach ($snacksToInsert as $sn) {
            $insSnack->execute([$insertedBookingId, $sn['snack_id'], $sn['qty'], $sn['unit_price']]);
        }
    }

    $pdo->commit();
} catch (PDOException $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($ex->getCode() === '23000' && str_contains($ex->getMessage(), 'uniq_active_seat')) {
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

    error_log('[CineMagic Booking PDO Error] ' . $ex->getMessage());
    $_SESSION['restore_seats'][$showId] = $seats;
    flash('Something went wrong, try again.', 'danger');
    redirect(url('seats.php?show=' . $showId), 303);
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[CineMagic Booking Error] ' . $ex->getMessage());
    $_SESSION['restore_seats'][$showId] = $seats;
    flash('Something went wrong, try again.', 'danger');
    redirect(url('seats.php?show=' . $showId), 303);
}

audit('booking_create', 'Booked ' . $bookingCode . ' (show #' . $showId . ': ' . implode(',', $seats) . ', pay=' . $paymentMethod . ')', (int)$user['id']);
unset($_SESSION['restore_seats'][$showId]);

redirect(url('ticket.php?code=' . rawurlencode($bookingCode)), 303);
