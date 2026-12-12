<?php
/**
 * Booking creation endpoint (POST only).
 * Supports both AJAX JSON (for instant seat-conflict popups without page reload) and standard form POST.
 * Enforces ACID transactions, SELECT ... FOR UPDATE locking on shows, seats, coupons & loyalty points,
 * atomic coupon usage limits + per-user redemption uniqueness, and UNIQUE active seat constraints.
 */

require_once __DIR__ . '/includes/auth.php';

$isAjax = (
    strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest' ||
    str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
);

$respondError = static function (string $message, string $redirectUrl, string $errorType = 'general', int $httpStatus = 400, array $extra = []) use ($isAjax): never {
    if ($isAjax) {
        send_no_store_headers();
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($httpStatus);
        echo json_encode(array_merge([
            'ok'         => false,
            'error_type' => $errorType,
            'message'    => $message,
        ], $extra));
        exit;
    }
    flash($message, $errorType === 'seat_taken' ? 'warn' : 'danger');
    redirect($redirectUrl, 303);
};

$respondSuccess = static function (string $ticketUrl, string $bookingCode) use ($isAjax): never {
    if ($isAjax) {
        send_no_store_headers();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'           => true,
            'booking_code' => $bookingCode,
            'redirect'     => $ticketUrl,
        ]);
        exit;
    }
    redirect($ticketUrl, 303);
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error_type' => 'method', 'message' => 'Method not allowed.']);
        exit;
    }
    render_error_page(405, 'Method Not Allowed', 'Bookings can only be submitted via the seat selection form.');
}

// Verify CSRF (JSON-friendly when AJAX)
$subCsrf = $_POST['csrf_token'] ?? '';
$expCsrf = $_SESSION['csrf_token'] ?? '';
if (!is_string($subCsrf) || !is_string($expCsrf) || $subCsrf === '' || !hash_equals($expCsrf, $subCsrf)) {
    if ($isAjax) {
        $respondError('Your security token expired. Please refresh the page and try again.', url('index.php'), 'csrf', 403);
    }
    csrf_check();
}

$user = current_user();
if (!$user) {
    $showIdForNext = filter_var($_POST['show_id'] ?? null, FILTER_VALIDATE_INT);
    $nextTarget = ($showIdForNext && $showIdForNext > 0) ? ('seats.php?show=' . $showIdForNext) : 'index.php';
    $loginDest = url('login.php?next=' . rawurlencode($nextTarget));
    if ($isAjax) {
        $respondError('Please sign in to complete your booking.', $loginDest, 'auth', 401, ['redirect' => $loginDest]);
    }
    flash('Please sign in to complete your booking.', 'info');
    redirect($loginDest);
}
send_no_store_headers();

$showId = filter_var($_POST['show_id'] ?? null, FILTER_VALIDATE_INT);
if (!$showId || $showId <= 0) {
    $respondError('Invalid show selected.', url('index.php'), 'invalid_show', 400);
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
    $respondError('This show is no longer available.', url('index.php'), 'show_closed', 410);
}

$showTs = strtotime($show['show_time']);
if (($showTs - time()) <= (BOOKING_CUTOFF_MINUTES * 60)) {
    $respondError('Online booking for this show has closed.', url('movie.php?id=' . (int)$show['movie_id']), 'show_closed', 410);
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
        $respondSuccess(url('ticket.php?code=' . rawurlencode($existing['booking_code'])), $existing['booking_code']);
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
            $respondError('Invalid seat selection format.', url('seats.php?show=' . $showId), 'validation', 400);
        }
        $seatCandidates[] = $item;
    }
} else {
    $respondError('Invalid seat selection format.', url('seats.php?show=' . $showId), 'validation', 400);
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
    $respondError('Please select at least 1 seat.', url('seats.php?show=' . $showId), 'validation', 400);
}
if (count($seats) > MAX_SEATS_PER_BOOKING) {
    $_SESSION['restore_seats'][$showId] = array_slice($seats, 0, MAX_SEATS_PER_BOOKING);
    $respondError('Maximum ' . MAX_SEATS_PER_BOOKING . ' seats allowed per booking.', url('seats.php?show=' . $showId), 'validation', 400);
}

$maxRow = max(1, min(26, (int)$show['total_rows']));
$maxCol = max(1, min(30, (int)$show['seats_per_row']));
$basePrice = (float)$show['price'];

$seatPricesMap = [];
$seatsSubtotal = 0.0;
foreach ($seats as $seat) {
    if (!preg_match('/^([A-Z])([1-9][0-9]?)$/', $seat, $m)) {
        $respondError('Invalid seat code: ' . $seat, url('seats.php?show=' . $showId), 'validation', 400);
    }
    $rowNum = ord($m[1]) - 64;
    $colNum = (int)$m[2];
    if ($rowNum < 1 || $rowNum > $maxRow || $colNum < 1 || $colNum > $maxCol) {
        $respondError('Seat ' . $seat . ' does not exist in this auditorium.', url('seats.php?show=' . $showId), 'validation', 400);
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

$subtotalBeforeDiscount = round($seatsSubtotal + $snacksTotal, 2);
$rawPromo = strtoupper(trim((string)($_POST['promo_code'] ?? '')));
$wantRedeemPoints = (($_POST['redeem_points'] ?? '0') === '1');
$rawPay = trim((string)($_POST['payment_method'] ?? 'UPI'));
$paymentMethod = in_array($rawPay, ['UPI', 'Card', 'Wallet'], true) ? $rawPay : 'UPI';

// Helper to fetch current taken seats for live map sync on conflict
$fetchAllTaken = static function () use ($pdo, $showId): array {
    $tStmt = $pdo->prepare('SELECT seat_label FROM booking_seats WHERE show_id = ? AND active = 1');
    $tStmt->execute([$showId]);
    return array_values($tStmt->fetchAll(PDO::FETCH_COLUMN));
};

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

// 5. ATOMIC ACID TRANSACTION (Shows lock -> Seat availability lock -> Coupon lock & atomic increment -> Points lock -> Inserts -> Commit)
$bookingCode = '';
$appliedCouponId = null;
$appliedPromoCode = null;
$discountAmount = 0.0;
$pointsRedeemed = 0;
$totalAmount = $subtotalBeforeDiscount;

try {
    $pdo->beginTransaction();

    // 5a. Lock show row & re-check cutoff inside transaction
    $recheck = $pdo->prepare('SELECT show_time, is_active FROM shows WHERE id = ? FOR UPDATE');
    $recheck->execute([$showId]);
    $lockedShow = $recheck->fetch();
    if (!$lockedShow || (int)$lockedShow['is_active'] !== 1 || (strtotime($lockedShow['show_time']) - time()) <= (BOOKING_CUTOFF_MINUTES * 60)) {
        $pdo->rollBack();
        $respondError('Online booking for this show has closed.', url('movie.php?id=' . (int)$show['movie_id']), 'show_closed', 410);
    }

    // 5b. Lock & verify requested seats inside transaction BEFORE touching coupon or creating booking
    $placeholders = implode(',', array_fill(0, count($seats), '?'));
    $seatLockStmt = $pdo->prepare("SELECT seat_label FROM booking_seats WHERE show_id = ? AND active = 1 AND seat_label IN ($placeholders) FOR UPDATE");
    $seatLockStmt->execute(array_merge([$showId], $seats));
    $alreadyTaken = $seatLockStmt->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($alreadyTaken)) {
        $pdo->rollBack();
        $remaining = array_values(array_diff($seats, $alreadyTaken));
        $_SESSION['restore_seats'][$showId] = $remaining;
        $respondError(
            'Sorry, this seat has just been booked by another user. Please select a different seat.',
            url('seats.php?show=' . $showId),
            'seat_taken',
            409,
            [
                'title'           => 'Seat Already Booked!',
                'taken_seats'     => array_values($alreadyTaken),
                'remaining_seats' => $remaining,
                'all_taken'       => $fetchAllTaken(),
            ]
        );
    }

    // 5c. Lock, validate & atomically increment coupon usage inside the SAME transaction
    if ($rawPromo !== '') {
        $cpStmt = $pdo->prepare('SELECT * FROM coupons WHERE UPPER(code) = ? FOR UPDATE');
        $cpStmt->execute([$rawPromo]);
        $coupon = $cpStmt->fetch();

        if (!$coupon || (int)$coupon['is_active'] !== 1) {
            $pdo->rollBack();
            $respondError('Invalid or inactive promo code.', url('seats.php?show=' . $showId), 'coupon_error', 400);
        }
        if (!empty($coupon['expires_at']) && strtotime($coupon['expires_at'] . ' 23:59:59') < time()) {
            $pdo->rollBack();
            $respondError('This promo code has expired.', url('seats.php?show=' . $showId), 'coupon_error', 400);
        }
        if ($subtotalBeforeDiscount < (float)$coupon['min_amount']) {
            $pdo->rollBack();
            $respondError('Minimum order of ' . money($coupon['min_amount']) . ' required for ' . $coupon['code'] . '.', url('seats.php?show=' . $showId), 'coupon_error', 400);
        }
        if ($coupon['max_users'] !== null && (int)$coupon['used_count'] >= (int)$coupon['max_users']) {
            $pdo->rollBack();
            $respondError('This coupon has reached its maximum usage limit.', url('seats.php?show=' . $showId), 'coupon_error', 409);
        }

        // Prevent duplicate redemption by the same user
        $dupRedStmt = $pdo->prepare('SELECT 1 FROM coupon_redemptions WHERE coupon_id = ? AND user_id = ? LIMIT 1');
        $dupRedStmt->execute([(int)$coupon['id'], (int)$user['id']]);
        if ($dupRedStmt->fetchColumn()) {
            $pdo->rollBack();
            $respondError('You have already redeemed this coupon.', url('seats.php?show=' . $showId), 'coupon_error', 409);
        }

        // Atomic conditional increment so simultaneous requests can never exceed max_users
        $incStmt = $pdo->prepare('
            UPDATE coupons
            SET used_count = used_count + 1
            WHERE id = ? AND is_active = 1 AND (max_users IS NULL OR used_count < max_users)
        ');
        $incStmt->execute([(int)$coupon['id']]);
        if ($incStmt->rowCount() !== 1) {
            $pdo->rollBack();
            $respondError('This coupon has reached its maximum usage limit.', url('seats.php?show=' . $showId), 'coupon_error', 409);
        }

        if ($coupon['discount_type'] === 'percent') {
            $disc = round($subtotalBeforeDiscount * ((float)$coupon['discount_value'] / 100.0), 2);
            if ($coupon['max_discount'] !== null && (float)$coupon['max_discount'] > 0) {
                $disc = min($disc, (float)$coupon['max_discount']);
            }
        } else {
            $disc = round((float)$coupon['discount_value'], 2);
        }
        $discountAmount = min($disc, $subtotalBeforeDiscount);
        $appliedCouponId = (int)$coupon['id'];
        $appliedPromoCode = $coupon['code'];
    }

    $totalAmount = round(max(0.0, $subtotalBeforeDiscount - $discountAmount), 2);

    // 5d. Lock user row and redeem Magic Loyalty Points atomically (1 pt = ₹5)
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

    // 5e. Insert booking header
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
                    $respondSuccess(url('ticket.php?code=' . rawurlencode($existing['booking_code'])), $existing['booking_code']);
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

    // 5f. Insert seats (enforced at DB level by UNIQUE KEY uniq_active_seat (show_id, seat_label, active))
    $insSeat = $pdo->prepare('
        INSERT INTO booking_seats (booking_id, show_id, seat_label, price, active)
        VALUES (?, ?, ?, ?, 1)
    ');
    foreach ($seats as $seat) {
        $insSeat->execute([$insertedBookingId, $showId, $seat, $seatPricesMap[$seat]]);
    }

    // 5g. Insert snacks (if any)
    if (!empty($snacksToInsert)) {
        $insSnack = $pdo->prepare('
            INSERT INTO booking_snacks (booking_id, snack_id, qty, unit_price)
            VALUES (?, ?, ?, ?)
        ');
        foreach ($snacksToInsert as $sn) {
            $insSnack->execute([$insertedBookingId, $sn['snack_id'], $sn['qty'], $sn['unit_price']]);
        }
    }

    // 5h. Record coupon redemption (enforced at DB level by UNIQUE KEY uniq_coupon_user (coupon_id, user_id))
    if ($appliedCouponId !== null) {
        $insRed = $pdo->prepare('
            INSERT INTO coupon_redemptions (coupon_id, user_id, booking_id)
            VALUES (?, ?, ?)
        ');
        $insRed->execute([$appliedCouponId, (int)$user['id'], $insertedBookingId]);
    }

    $pdo->commit();
} catch (PDOException $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $errMsg = $ex->getMessage();
    $driverCode = (int)($ex->errorInfo[1] ?? 0);
    if (($ex->getCode() === '23000' || $driverCode === 1062) && str_contains($errMsg, 'uniq_active_seat')) {
        $placeholders = implode(',', array_fill(0, count($seats), '?'));
        $takenStmt = $pdo->prepare("SELECT seat_label FROM booking_seats WHERE show_id = ? AND active = 1 AND seat_label IN ($placeholders)");
        $takenStmt->execute(array_merge([$showId], $seats));
        $nowTaken = $takenStmt->fetchAll(PDO::FETCH_COLUMN);

        $remaining = array_values(array_diff($seats, $nowTaken));
        $_SESSION['restore_seats'][$showId] = $remaining;

        $respondError(
            'Sorry, this seat has just been booked by another user. Please select a different seat.',
            url('seats.php?show=' . $showId),
            'seat_taken',
            409,
            [
                'title'           => 'Seat Already Booked!',
                'taken_seats'     => array_values($nowTaken),
                'remaining_seats' => $remaining,
                'all_taken'       => $fetchAllTaken(),
            ]
        );
    }
    if (($ex->getCode() === '23000' || $driverCode === 1062) && str_contains($errMsg, 'uniq_coupon_user')) {
        $respondError('You have already redeemed this coupon.', url('seats.php?show=' . $showId), 'coupon_error', 409);
    }
    if ($ex->getCode() === '40001' || $driverCode === 1213 || $driverCode === 1205) {
        $_SESSION['restore_seats'][$showId] = $seats;
        $respondError(
            'Another booking was being processed at the exact same moment. Please try confirming your seat again.',
            url('seats.php?show=' . $showId),
            'concurrency_retry',
            409,
            ['all_taken' => $fetchAllTaken()]
        );
    }

    error_log('[CineMagic Booking PDO Error] ' . $errMsg);
    $_SESSION['restore_seats'][$showId] = $seats;
    $respondError('Booking could not be completed due to a server error. Please try again.', url('seats.php?show=' . $showId), 'server_error', 500);
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[CineMagic Booking Error] ' . $ex->getMessage());
    $_SESSION['restore_seats'][$showId] = $seats;
    $respondError('Something went wrong while processing your booking. Please try again.', url('seats.php?show=' . $showId), 'server_error', 500);
}

audit('booking_create', 'Booked ' . $bookingCode . ' (show #' . $showId . ': ' . implode(',', $seats) . ', pay=' . $paymentMethod . ($appliedPromoCode ? ', promo=' . $appliedPromoCode : '') . ')', (int)$user['id']);
unset($_SESSION['restore_seats'][$showId]);

$respondSuccess(url('ticket.php?code=' . rawurlencode($bookingCode)), $bookingCode);
