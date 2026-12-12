<?php
/**
 * Validate a promo code against the coupons & coupon_redemptions tables (POST + CSRF).
 * Checks: existence, active status, expiry, maximum usage limit, one-per-user redemption, and min order.
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
send_no_store_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$submitted = $_POST['csrf_token'] ?? '';
$expected = $_SESSION['csrf_token'] ?? '';
if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid security token. Please refresh.']);
    exit;
}

$code = strtoupper(trim((string)($_POST['code'] ?? '')));
$subtotal = max(0.0, (float)($_POST['subtotal'] ?? 0));

if ($code === '') {
    echo json_encode(['ok' => false, 'message' => 'Please enter a promo code.']);
    exit;
}

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM coupons WHERE UPPER(code) = ? LIMIT 1');
$stmt->execute([$code]);
$coupon = $stmt->fetch();

if (!$coupon || (int)$coupon['is_active'] !== 1) {
    echo json_encode(['ok' => false, 'message' => 'Invalid or inactive promo code.']);
    exit;
}

if (!empty($coupon['expires_at']) && strtotime($coupon['expires_at'] . ' 23:59:59') < time()) {
    echo json_encode(['ok' => false, 'message' => 'This promo code has expired.']);
    exit;
}

// Check maximum usage limit
if ($coupon['max_users'] !== null && (int)$coupon['used_count'] >= (int)$coupon['max_users']) {
    echo json_encode(['ok' => false, 'message' => 'This coupon has reached its maximum usage limit.']);
    exit;
}

// Check one-redemption-per-user policy
$user = current_user();
if ($user) {
    $rdStmt = $pdo->prepare('SELECT 1 FROM coupon_redemptions WHERE coupon_id = ? AND user_id = ? LIMIT 1');
    $rdStmt->execute([(int)$coupon['id'], (int)$user['id']]);
    if ($rdStmt->fetchColumn()) {
        echo json_encode(['ok' => false, 'message' => 'You have already redeemed this coupon.']);
        exit;
    }
}

$minAmt = (float)$coupon['min_amount'];
if ($subtotal < $minAmt) {
    echo json_encode([
        'ok'      => false,
        'message' => 'Minimum order of ' . money($minAmt) . ' required for ' . $coupon['code'] . '.',
    ]);
    exit;
}

$discount = 0.0;
if ($coupon['discount_type'] === 'percent') {
    $discount = round($subtotal * ((float)$coupon['discount_value'] / 100.0), 2);
    if ($coupon['max_discount'] !== null && (float)$coupon['max_discount'] > 0) {
        $discount = min($discount, (float)$coupon['max_discount']);
    }
} else {
    $discount = round((float)$coupon['discount_value'], 2);
}
$discount = min($discount, $subtotal);

echo json_encode([
    'ok'       => true,
    'code'     => $coupon['code'],
    'discount' => $discount,
    'message'  => $coupon['code'] . ' applied — you saved ' . money($discount) . '!',
]);
