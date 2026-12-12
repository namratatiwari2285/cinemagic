<?php
/**
 * Seat selection page (?show=ID) and live seat-availability polling endpoint (?show=ID&json=1).
 * Features: Tiered Seat Categories (Classic / Prime / Recliner VIP), Snacks & Combos,
 * Real Promo Codes, and Simulated Payment Checkout Modal.
 */

require_once __DIR__ . '/includes/auth.php';

$showId = filter_input(INPUT_GET, 'show', FILTER_VALIDATE_INT);
$isJson = isset($_GET['json']) && $_GET['json'] === '1';

$pdo = db();

$show = null;
if ($showId && $showId > 0) {
    $stmt = $pdo->prepare('
        SELECT s.id, s.movie_id, s.screen_id, s.show_time, s.price, s.is_active AS show_active,
               m.title AS movie_title, m.language, m.duration_min, m.rating, m.is_active AS movie_active,
               sc.name AS screen_name, sc.total_rows, sc.seats_per_row, sc.aisle_after
        FROM shows s
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE s.id = ?
        LIMIT 1
    ');
    $stmt->execute([$showId]);
    $show = $stmt->fetch();
}

$nowTs = time();
$cutoffSec = BOOKING_CUTOFF_MINUTES * 60;
$showClosed = true;
$blockReason = 'This show could not be found.';

if ($show) {
    $showTs = strtotime($show['show_time']);
    if ((int)$show['movie_active'] !== 1 || (int)$show['show_active'] !== 1) {
        $blockReason = 'This show is no longer available for booking.';
    } elseif ($showTs <= $nowTs) {
        $blockReason = 'This show has already started or ended.';
    } elseif (($showTs - $nowTs) <= $cutoffSec) {
        $blockReason = 'Online booking closes ' . BOOKING_CUTOFF_MINUTES . ' minutes before showtime.';
    } else {
        $showClosed = false;
    }
}

// Fetch currently taken seat labels
$takenSeats = [];
if ($show) {
    $tStmt = $pdo->prepare('SELECT seat_label FROM booking_seats WHERE show_id = ? AND active = 1');
    $tStmt->execute([(int)$show['id']]);
    $takenSeats = $tStmt->fetchAll(PDO::FETCH_COLUMN);
}

// JSON polling response
if ($isJson) {
    send_no_store_headers();
    header('Content-Type: application/json; charset=utf-8');
    if (!$show) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'closed' => true, 'taken' => []]);
        exit;
    }
    echo json_encode([
        'ok'     => true,
        'closed' => $showClosed,
        'taken'  => array_values($takenSeats),
        'price'  => (float)$show['price'],
    ]);
    exit;
}

if (!$show || $showClosed) {
    $pageTitle = 'Show Unavailable - CineMagic';
    require __DIR__ . '/includes/header.php';
    $backHref = ($show && (int)$show['movie_active'] === 1)
        ? url('movie.php?id=' . (int)$show['movie_id'])
        : url('index.php');
    echo '<section class="empty-state">'
       . '<h1>Show Unavailable</h1>'
       . '<p class="muted">' . e($blockReason) . '</p>'
       . '<div class="actions-row" style="justify-content:center;">'
       . '<a class="btn btn-primary" href="' . e($backHref) . '">Back to Showtimes</a>'
       . '</div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

// Fetch active snacks for add-on tray
$snacks = $pdo->query('SELECT id, name, category, price, description FROM snacks WHERE is_active = 1 ORDER BY id ASC')->fetchAll();

// Fetch active promo hints (excluding exhausted coupons)
$promoHints = $pdo->query('SELECT code FROM coupons WHERE is_active = 1 AND (expires_at IS NULL OR expires_at >= CURDATE()) AND (max_users IS NULL OR used_count < max_users) ORDER BY id ASC LIMIT 3')->fetchAll(PDO::FETCH_COLUMN);

$takenMap = array_flip($takenSeats);
$totalRows = max(1, min(26, (int)$show['total_rows']));
$seatsPerRow = max(1, min(30, (int)$show['seats_per_row']));
$aisleAfter = $show['aisle_after'] !== null ? (int)$show['aisle_after'] : 0;
$seatPrice = (float)$show['price'];
$formattedDateTime = format_show_datetime($show['show_time']);
$user = current_user();
$userLoyaltyPoints = 0;
if ($user) {
    $lpStmt = $pdo->prepare('SELECT loyalty_points FROM users WHERE id = ? LIMIT 1');
    $lpStmt->execute([(int)$user['id']]);
    $userLoyaltyPoints = max(0, (int)$lpStmt->fetchColumn());
}
$requestToken = bin2hex(random_bytes(16));

// Restore seat selection if redirected back after a booking failure
$restoreSeats = null;
if (!empty($_SESSION['restore_seats'][(int)$show['id']])) {
    $restoreSeats = array_values((array)$_SESSION['restore_seats'][(int)$show['id']]);
    unset($_SESSION['restore_seats'][(int)$show['id']]);
}

$pageTitle = 'Select Seats - ' . $show['movie_title'] . ' - CineMagic';
$bookingStep = 3;
$extraScripts = ['assets/sweetalert2.min.js', 'assets/seats.js?v=3'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('movie.php?id=' . (int)$show['movie_id'])) ?>">&larr; Change Showtime</a>
    <h1 style="margin-top: 0.65rem;"><?= e($show['movie_title']) ?></h1>
    <p class="muted" style="margin: 0;">
      <?= e($formattedDateTime) ?> &bull; <?= e($show['screen_name']) ?> &bull; Starting <span class="mono"><?= e(money($seatPrice)) ?></span>
    </p>
  </div>
</div>

<div id="seat-app"
     class="seats-page-layout"
     data-show-id="<?= (int)$show['id'] ?>"
     data-price="<?= e(number_format($seatPrice, 2, '.', '')) ?>"
     data-max-seats="<?= (int)MAX_SEATS_PER_BOOKING ?>"
     data-rows="<?= $totalRows ?>"
     data-cols="<?= $seatsPerRow ?>"
     data-aisle-after="<?= $aisleAfter ?>"
     data-poll-url="<?= e(url('seats.php?show=' . (int)$show['id'] . '&json=1')) ?>"
     data-coupon-url="<?= e(url('api/validate-coupon.php')) ?>"
     data-is-guest="<?= $user ? '0' : '1' ?>"
     data-login-url="<?= e(url('login.php?next=' . rawurlencode('seats.php?show=' . (int)$show['id']))) ?>"
     data-restore-seats="<?= $restoreSeats !== null ? e(json_encode($restoreSeats)) : '' ?>">

  <div class="auditorium-stack">
    <section class="auditorium-panel" aria-label="Seat map">
      <div id="poll-banner" class="poll-banner" role="status">
        Can't reach server, retrying&hellip;
      </div>
      <div id="seat-conflict-alert" class="flash flash-danger" role="alert" style="display:none; margin-bottom:0.85rem;"></div>

      <div class="quick-pick-bar" role="group" aria-label="Quick seat selection">
        <button type="button" class="chip active qp-btn" data-qp="ai" title="AI calculates optical sweet-spot viewing angle">&#10024; AI Best View</button>
        <button type="button" class="chip qp-btn" data-qp="1">1</button>
        <button type="button" class="chip qp-btn" data-qp="2">2 together</button>
        <button type="button" class="chip qp-btn" data-qp="3">3 together</button>
        <button type="button" class="chip qp-btn" data-qp="4">4 together</button>
        <button type="button" class="chip qp-btn" data-qp="best">Best available</button>
        <button type="button" class="chip qp-btn" data-qp="back">Recliner row</button>
      </div>
      <div id="ai-seat-insight" class="flash flash-info" style="display:none; margin-bottom: 0.9rem; font-size: 0.84rem;"></div>

      <div class="screen-wrap">
        <div class="cinema-screen" aria-hidden="true"></div>
        <div class="screen-caption">SCREEN THIS WAY</div>
      </div>

      <div class="seat-map-scroll">
        <div class="seat-grid-stage" id="seat-grid" role="grid" aria-label="Auditorium seats">
          <?php $prevTierKey = ''; ?>
          <?php for ($r = 0; $r < $totalRows; $r++): ?>
            <?php
              $rowLetter = chr(65 + $r);
              $tier = seat_tier_for_row($r, $totalRows, $seatPrice);
              if ($tier['key'] !== $prevTierKey):
                $prevTierKey = $tier['key'];
            ?>
              <div class="seat-tier-divider tier-<?= e($tier['key']) ?>">
                <span><?= e($tier['label']) ?> &middot; <?= e(money($tier['price'])) ?></span>
              </div>
            <?php endif; ?>
            <div class="seat-row" role="row">
              <span class="row-label" aria-hidden="true"><?= e($rowLetter) ?></span>
              <?php for ($c = 1; $c <= $seatsPerRow; $c++): ?>
                <?php
                  $label = $rowLetter . $c;
                  $isTaken = isset($takenMap[$label]);
                  $stateText = $isTaken ? 'taken' : 'available';
                ?>
                <button type="button"
                        class="seat-hit tier-<?= e($tier['key']) ?> <?= $isTaken ? 'is-taken' : '' ?>"
                        data-seat="<?= e($label) ?>"
                        data-row="<?= $r ?>"
                        data-col="<?= $c ?>"
                        data-tier="<?= e($tier['label']) ?>"
                        data-seat-price="<?= e(number_format($tier['price'], 2, '.', '')) ?>"
                        aria-label="Row <?= e($rowLetter) ?> seat <?= $c ?>, <?= e($tier['label']) ?>, <?= $stateText ?>, <?= e(money($tier['price'])) ?>"
                        aria-pressed="false"
                        title="<?= e($label . ' • ' . $tier['label'] . ' • ' . ($isTaken ? 'Taken' : money($tier['price']))) ?>"
                        <?= $isTaken ? 'disabled tabindex="-1"' : '' ?>>
                  <span class="seat-shape" aria-hidden="true"><?= $isTaken ? '&times;' : $c ?></span>
                </button>
                <?php if ($aisleAfter > 0 && $c === $aisleAfter && $c < $seatsPerRow): ?>
                  <div class="seat-aisle" aria-hidden="true"></div>
                <?php endif; ?>
              <?php endfor; ?>
            </div>
          <?php endfor; ?>
        </div>
      </div>

      <div class="seat-legend" aria-label="Seat legend">
        <div class="legend-item">
          <span class="legend-box legend-avail" aria-hidden="true"></span>
          <span>Classic</span>
        </div>
        <div class="legend-item">
          <span class="legend-box legend-prime" aria-hidden="true"></span>
          <span>Prime</span>
        </div>
        <div class="legend-item">
          <span class="legend-box legend-recliner" aria-hidden="true"></span>
          <span>Recliner VIP</span>
        </div>
        <div class="legend-item">
          <span class="legend-box legend-selected" aria-hidden="true">&#10003;</span>
          <span>Selected</span>
        </div>
        <div class="legend-item">
          <span class="legend-box legend-taken" aria-hidden="true">&times;</span>
          <span>Taken</span>
        </div>
      </div>

      <div id="seat-live-announcer" class="sr-only" aria-live="polite" aria-atomic="true"></div>
    </section>

    <!-- ===================================================================
         FOOD & BEVERAGES (SNACKS & COMBOS ADD-ON)
         =================================================================== -->
    <?php if (!empty($snacks)): ?>
    <section class="auditorium-panel snacks-panel" aria-label="Pre-order snacks and combos">
      <div class="page-head" style="margin-bottom: 0.9rem;">
        <div>
          <div class="section-eyebrow">Grab A Bite</div>
          <h2 style="margin-bottom: 0.15rem;">Snacks &amp; Combos</h2>
          <p class="muted" style="margin: 0; font-size: 0.86rem;">Pre-order now and pick up with zero queue using your QR pass.</p>
        </div>
      </div>

      <div class="snacks-grid">
        <?php foreach ($snacks as $sn): ?>
          <div class="snack-card" data-snack-id="<?= (int)$sn['id'] ?>" data-snack-price="<?= e(number_format((float)$sn['price'], 2, '.', '')) ?>" data-snack-name="<?= e($sn['name']) ?>">
            <div>
              <span class="badge" style="margin-bottom: 0.35rem;"><?= e($sn['category']) ?></span>
              <h3 class="snack-title"><?= e($sn['name']) ?></h3>
              <?php if (!empty($sn['description'])): ?>
                <p class="muted" style="margin: 0.25rem 0 0; font-size: 0.8rem;"><?= e($sn['description']) ?></p>
              <?php endif; ?>
            </div>
            <div class="snack-card-foot">
              <span class="mono" style="color: var(--yellow); font-weight: 700;"><?= e(money($sn['price'])) ?></span>
              <div class="qty-stepper">
                <button type="button" class="qty-btn snack-dec" aria-label="Decrease <?= e($sn['name']) ?>">&minus;</button>
                <span class="qty-val mono" data-snack-qty>0</span>
                <button type="button" class="qty-btn snack-inc" aria-label="Add <?= e($sn['name']) ?>">+</button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <aside class="stub-panel" id="stub-panel" aria-label="Ticket summary">
    <div class="stub-mobile-bar">
      <button type="button" class="stub-mobile-toggle" id="stub-expand-btn" aria-expanded="false" aria-controls="stub-details">
        <span class="stub-mobile-summary" id="stub-mobile-summary">0 seats &middot; ₹0.00</span>
        <span class="stub-mobile-hint">Tap for ticket details</span>
      </button>
      <button type="button" class="btn btn-primary btn-sm" id="mobile-continue-btn" disabled>Continue &rarr;</button>
    </div>

    <div class="stub-details" id="stub-details">
      <h2 style="margin-bottom: 0.75rem;">Your Ticket Stub</h2>
      <div class="stub-row">
        <span class="stub-row-label">Movie</span>
        <span class="stub-row-value"><?= e($show['movie_title']) ?></span>
      </div>
      <div class="stub-row">
        <span class="stub-row-label">Showtime</span>
        <span class="stub-row-value"><?= e($formattedDateTime) ?></span>
      </div>
      <div class="stub-row">
        <span class="stub-row-label">Screen</span>
        <span class="stub-row-value"><?= e($show['screen_name']) ?></span>
      </div>
      <div class="stub-row">
        <span class="stub-row-label">Seats (<span id="stub-count">0</span>/<?= (int)MAX_SEATS_PER_BOOKING ?>)</span>
        <span class="stub-row-value" id="stub-seats">&mdash;</span>
      </div>
      <div class="stub-row">
        <span class="stub-row-label">Tickets Subtotal</span>
        <span class="stub-row-value" id="stub-seats-sub">₹0.00</span>
      </div>
      <div class="stub-row" id="stub-snacks-row" style="display: none;">
        <span class="stub-row-label">Snacks &amp; Combos</span>
        <span class="stub-row-value" id="stub-snacks-sub">₹0.00</span>
      </div>
      <div class="stub-row" id="stub-discount-row" style="display: none; color: var(--ok);">
        <span class="stub-row-label" style="color: var(--ok);">Promo (<span id="stub-promo-label"></span>)</span>
        <span class="stub-row-value" id="stub-discount-val">-₹0.00</span>
      </div>
      <div class="stub-row" id="stub-points-row" style="display: none; color: var(--ok);">
        <span class="stub-row-label" style="color: var(--ok);">Magic Points (<span id="stub-points-used">0</span> pts)</span>
        <span class="stub-row-value" id="stub-points-val">-₹0.00</span>
      </div>

      <?php if ($user && $userLoyaltyPoints > 0): ?>
        <label class="promo-box" style="display:flex; align-items:center; gap:0.55rem; cursor:pointer; font-size:0.84rem;">
          <input type="checkbox" id="redeem-points-chk" data-user-points="<?= $userLoyaltyPoints ?>" style="width:18px; height:18px; accent-color:var(--orange);">
          <span>Redeem <strong><?= $userLoyaltyPoints ?> Magic Points</strong> <small class="muted">(1 pt = ₹5 off)</small></span>
        </label>
      <?php endif; ?>

      <!-- Promo Code Box -->
      <div class="promo-box">
        <div class="promo-input-row">
          <input type="text" id="promo-input" placeholder="Promo code (e.g. MAGIC20)" maxlength="30" aria-label="Promo code">
          <button type="button" class="btn btn-ghost btn-sm" id="promo-apply-btn">Apply</button>
        </div>
        <div id="promo-msg" class="promo-msg"></div>
        <?php if (!empty($promoHints)): ?>
          <div class="muted" style="font-size: 0.72rem; margin-top: 0.25rem;">
            Try: <?= e(implode(' · ', $promoHints)) ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="stub-row stub-total">
        <span>Total Payable</span>
        <span class="mono" id="stub-total">₹0.00</span>
      </div>

      <?php if ($user): ?>
        <form id="booking-form" method="post" action="<?= e(url('book.php')) ?>" style="margin-top: 1rem;">
          <?= csrf_field() ?>
          <input type="hidden" name="show_id" value="<?= (int)$show['id'] ?>">
          <input type="hidden" name="seats" id="seats-input" value="">
          <input type="hidden" name="snacks_json" id="snacks-input" value="{}">
          <input type="hidden" name="promo_code" id="promo-code-input" value="">
          <input type="hidden" name="redeem_points" id="redeem-points-input" value="0">
          <input type="hidden" name="payment_method" id="payment-method-input" value="UPI">
          <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">
          <button type="button" class="btn btn-primary" id="desktop-continue-btn" style="width: 100%;" disabled>
            Proceed to Pay &rarr;
          </button>
        </form>
      <?php else: ?>
        <div style="margin-top: 1rem;">
          <button type="button" class="btn btn-primary" id="desktop-continue-btn" style="width: 100%;" disabled>
            Sign in to Book
          </button>
          <p class="muted" style="font-size: 0.78rem; margin: 0.5rem 0 0;">
            Your selected seats will be kept when you sign in.
          </p>
        </div>
      <?php endif; ?>
    </div>
  </aside>
</div>

<!-- Simulated Payment Checkout Modal (Logged-in Users) -->
<?php if ($user): ?>
<dialog id="payment-modal" class="confirm-dialog payment-dialog" aria-labelledby="payment-modal-title">
  <div class="confirm-dialog-box">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
      <div>
        <div class="section-eyebrow" style="margin-bottom:0.15rem;">CineMagic Express Pay</div>
        <h2 id="payment-modal-title" style="margin:0;">Complete Payment</h2>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="pay-close-btn" aria-label="Close payment">&times;</button>
    </div>

    <div class="pay-summary-box">
      <div class="stub-row">
        <span class="stub-row-label">Seats</span>
        <span class="stub-row-value" id="pay-seats-text">&mdash;</span>
      </div>
      <div class="stub-row">
        <span class="stub-row-label">Amount Payable</span>
        <span class="stub-row-value" id="pay-total-text" style="color: var(--yellow); font-size: 1.05rem;">₹0.00</span>
      </div>
    </div>

    <div class="pay-methods" role="radiogroup" aria-label="Payment method">
      <label class="pay-method-opt is-active">
        <input type="radio" name="pay_mode" value="UPI" checked>
        <span><strong>UPI</strong> <small class="muted">GPay · PhonePe · Paytm</small></span>
      </label>
      <label class="pay-method-opt">
        <input type="radio" name="pay_mode" value="Card">
        <span><strong>Credit / Debit Card</strong> <small class="muted">Visa · Mastercard · RuPay</small></span>
      </label>
      <label class="pay-method-opt">
        <input type="radio" name="pay_mode" value="Wallet">
        <span><strong>CineMagic Wallet</strong> <small class="muted">Instant 1-Tap Pay</small></span>
      </label>
    </div>

    <p class="muted" style="font-size: 0.78rem; margin: 0.75rem 0 1rem;">
      Demo checkout mode: no real money is charged. Your seats will be locked atomically on confirmation.
    </p>

    <div class="actions-row" style="justify-content: flex-end;">
      <button type="button" class="btn btn-ghost btn-sm" id="pay-cancel-btn">Cancel</button>
      <button type="button" class="btn btn-primary" id="pay-confirm-btn">Pay &amp; Confirm Tickets</button>
    </div>
  </div>
</dialog>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
