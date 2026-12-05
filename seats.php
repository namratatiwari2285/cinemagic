<?php
/**
 * Seat selection page (?show=ID) and live seat-availability polling endpoint (?show=ID&json=1).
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
    $pageTitle = 'Show Unavailable - CinePass';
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

$takenMap = array_flip($takenSeats);
$totalRows = max(1, min(26, (int)$show['total_rows']));
$seatsPerRow = max(1, min(30, (int)$show['seats_per_row']));
$aisleAfter = $show['aisle_after'] !== null ? (int)$show['aisle_after'] : 0;
$seatPrice = (float)$show['price'];
$formattedDateTime = format_show_datetime($show['show_time']);
$user = current_user();
$requestToken = bin2hex(random_bytes(16));

// Restore seat selection if redirected back after a booking failure
$restoreSeats = null;
if (!empty($_SESSION['restore_seats'][(int)$show['id']])) {
    $restoreSeats = array_values((array)$_SESSION['restore_seats'][(int)$show['id']]);
    unset($_SESSION['restore_seats'][(int)$show['id']]);
}

$pageTitle = 'Select Seats - ' . $show['movie_title'] . ' - CinePass';
$bookingStep = 3;
$extraScripts = ['assets/seats.js'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('movie.php?id=' . (int)$show['movie_id'])) ?>">&larr; Change Showtime</a>
    <h1 style="margin-top: 0.65rem;"><?= e($show['movie_title']) ?></h1>
    <p class="muted">
      <?= e($formattedDateTime) ?> &bull; <?= e($show['screen_name']) ?> &bull; <span class="mono"><?= e(money($seatPrice)) ?></span> / seat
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
     data-is-guest="<?= $user ? '0' : '1' ?>"
     data-login-url="<?= e(url('login.php?next=' . rawurlencode('seats.php?show=' . (int)$show['id']))) ?>"
     data-restore-seats="<?= $restoreSeats !== null ? e(json_encode($restoreSeats)) : '' ?>">

  <section class="auditorium-panel" aria-label="Seat map">
    <div id="poll-banner" class="poll-banner" role="status">
      Can't reach server, retrying&hellip;
    </div>

    <div class="quick-pick-bar" role="group" aria-label="Quick seat selection">
      <button type="button" class="chip qp-btn" data-qp="1">1</button>
      <button type="button" class="chip qp-btn" data-qp="2">2 together</button>
      <button type="button" class="chip qp-btn" data-qp="3">3 together</button>
      <button type="button" class="chip qp-btn" data-qp="4">4 together</button>
      <button type="button" class="chip qp-btn" data-qp="best">Best available</button>
      <button type="button" class="chip qp-btn" data-qp="back">Back row</button>
    </div>

    <div class="screen-wrap">
      <div class="cinema-screen" aria-hidden="true"></div>
      <div class="screen-caption">SCREEN THIS WAY</div>
    </div>

    <div class="seat-map-scroll">
      <div class="seat-grid-stage" id="seat-grid" role="grid" aria-label="Auditorium seats">
        <?php for ($r = 0; $r < $totalRows; $r++): ?>
          <?php $rowLetter = chr(65 + $r); ?>
          <div class="seat-row" role="row">
            <span class="row-label" aria-hidden="true"><?= e($rowLetter) ?></span>
            <?php for ($c = 1; $c <= $seatsPerRow; $c++): ?>
              <?php
                $label = $rowLetter . $c;
                $isTaken = isset($takenMap[$label]);
                $stateText = $isTaken ? 'taken' : 'available';
              ?>
              <button type="button"
                      class="seat-hit <?= $isTaken ? 'is-taken' : '' ?>"
                      data-seat="<?= e($label) ?>"
                      data-row="<?= $r ?>"
                      data-col="<?= $c ?>"
                      aria-label="Row <?= e($rowLetter) ?> seat <?= $c ?>, <?= $stateText ?>, <?= e(money($seatPrice)) ?>"
                      aria-pressed="false"
                      title="<?= e($label . ' • ' . ($isTaken ? 'Taken' : money($seatPrice))) ?>"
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
        <span>Available</span>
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

  <aside class="stub-panel" id="stub-panel" aria-label="Ticket summary">
    <div class="stub-mobile-bar">
      <button type="button" class="stub-mobile-toggle" id="stub-expand-btn" aria-expanded="false" aria-controls="stub-details">
        <span class="stub-mobile-summary" id="stub-mobile-summary">0 seats &middot; ₹0.00</span>
        <span class="stub-mobile-hint">Tap for ticket details</span>
      </button>
      <button type="button" class="btn btn-primary" id="mobile-continue-btn" disabled>Continue &rarr;</button>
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
      <div class="stub-row stub-total">
        <span>Total</span>
        <span class="mono" id="stub-total">₹0.00</span>
      </div>

      <?php if ($user): ?>
        <form id="booking-form" method="post" action="<?= e(url('book.php')) ?>" style="margin-top: 1rem;">
          <?= csrf_field() ?>
          <input type="hidden" name="show_id" value="<?= (int)$show['id'] ?>">
          <input type="hidden" name="seats" id="seats-input" value="">
          <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">
          <button type="submit" class="btn btn-primary" id="desktop-continue-btn" style="width: 100%;" disabled>
            Confirm Booking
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

<?php require __DIR__ . '/includes/footer.php'; ?>
