<?php
/**
 * Confirmation & printable ticket view (?code=XXXXXXXX).
 * Only the booking owner or an admin may view a ticket; others receive 404.
 */

require_once __DIR__ . '/includes/auth.php';

$user = require_login();

$code = strtoupper(trim((string)($_GET['code'] ?? '')));
if (!preg_match('/^[A-Z0-9]{8}$/', $code)) {
    render_error_page(404, 'Ticket Not Found', 'The requested ticket could not be found.');
}

$pdo = db();
if ($user['role'] === 'admin') {
    $stmt = $pdo->prepare('
        SELECT b.*, u.name AS user_name, u.email AS user_email,
               s.show_time, m.title AS movie_title, m.language, m.rating, m.duration_min,
               sc.name AS screen_name
        FROM bookings b
        INNER JOIN users u ON u.id = b.user_id
        INNER JOIN shows s ON s.id = b.show_id
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE b.booking_code = ?
        LIMIT 1
    ');
    $stmt->execute([$code]);
} else {
    $stmt = $pdo->prepare('
        SELECT b.*, u.name AS user_name, u.email AS user_email,
               s.show_time, m.title AS movie_title, m.language, m.rating, m.duration_min,
               sc.name AS screen_name
        FROM bookings b
        INNER JOIN users u ON u.id = b.user_id
        INNER JOIN shows s ON s.id = b.show_id
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE b.booking_code = ? AND b.user_id = ?
        LIMIT 1
    ');
    $stmt->execute([$code, (int)$user['id']]);
}

$ticket = $stmt->fetch();
if (!$ticket) {
    render_error_page(404, 'Ticket Not Found', 'The requested ticket could not be found.');
}

$seatStmt = $pdo->prepare('SELECT seat_label, price FROM booking_seats WHERE booking_id = ? ORDER BY seat_label ASC');
$seatStmt->execute([(int)$ticket['id']]);
$seatRows = $seatStmt->fetchAll();
$seatLabels = array_column($seatRows, 'seat_label');

$isCancelled = $ticket['status'] === 'cancelled';
$isExpired = !$isCancelled && (strtotime($ticket['show_time']) < time());
$qrDimmed = $isCancelled || $isExpired;

if ($isCancelled) {
    $badgeClass = 'badge-danger';
    $badgeText = 'Cancelled';
} elseif ($isExpired) {
    $badgeClass = 'badge-warn';
    $badgeText = 'Expired';
} else {
    $badgeClass = 'badge-ok';
    $badgeText = 'Confirmed';
}

$pageTitle = 'Ticket ' . $ticket['booking_code'] . ' - CinePass';
$bookingStep = 4;
$extraScripts = ['assets/qr.min.js'];
require __DIR__ . '/includes/header.php';
?>

<div class="ticket-wrapper">
  <div class="page-head no-print">
    <div>
      <h1>Your Ticket</h1>
      <p class="muted">Present this booking code or QR at the auditorium entrance.</p>
    </div>
    <div class="actions-row">
      <button type="button" class="btn btn-primary" onclick="window.print()">Print Ticket</button>
      <a class="btn btn-ghost" href="<?= e(url('my-tickets.php')) ?>">My Tickets</a>
      <a class="btn btn-ghost" href="<?= e(url('index.php')) ?>">Browse Movies</a>
    </div>
  </div>

  <article class="physical-ticket <?= $isCancelled ? 'is-cancelled' : '' ?> <?= $isExpired ? 'is-expired' : '' ?>">
    <div class="ticket-main">
      <div class="ticket-header">
        <div>
          <span class="badge <?= $badgeClass ?>"><?= e($badgeText) ?></span>
          <h2 style="margin-top: 0.5rem; margin-bottom: 0.15rem;"><?= e($ticket['movie_title']) ?></h2>
          <p class="muted" style="margin: 0;">
            <?= e($ticket['language'] ?: '') ?>
            <?php if (!empty($ticket['rating'])): ?>&bull; <?= e($ticket['rating']) ?><?php endif; ?>
            &bull; <?= (int)$ticket['duration_min'] ?> min
          </p>
        </div>
        <div class="brand" aria-hidden="true">
          <span class="brand-mark"></span>
          <span>CINEPASS</span>
        </div>
      </div>

      <div class="ticket-meta-grid">
        <div>
          <div class="ticket-field-label">Showtime</div>
          <div class="ticket-field-val"><?= e(format_show_datetime($ticket['show_time'])) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Screen</div>
          <div class="ticket-field-val"><?= e($ticket['screen_name']) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Seats (<?= count($seatLabels) ?>)</div>
          <div class="ticket-field-val"><?= e(!empty($seatLabels) ? implode(', ', $seatLabels) : '—') ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Total Paid</div>
          <div class="ticket-field-val"><?= e(money($ticket['total_amount'])) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Guest</div>
          <div class="ticket-field-val"><?= e($ticket['user_name']) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Booked On</div>
          <div class="ticket-field-val"><?= e(date('j M Y, g:i A', strtotime($ticket['created_at']))) ?></div>
        </div>
      </div>
    </div>

    <div class="ticket-stub">
      <div class="ticket-field-label">Admit <?= count($seatLabels) ?></div>
      <div id="ticket-qr"
           class="qr-box <?= $qrDimmed ? 'is-dimmed' : '' ?>"
           data-code="<?= e($ticket['booking_code']) ?>"
           aria-label="QR code for booking <?= e($ticket['booking_code']) ?>">
        <span class="mono" style="color: #0e0e12; font-weight: 700; font-size: 1.15rem;"><?= e($ticket['booking_code']) ?></span>
      </div>
      <div class="ticket-code-big"><?= e($ticket['booking_code']) ?></div>
      <div class="muted" style="font-size: 0.78rem;">Show ID #<?= (int)$ticket['show_id'] ?></div>
    </div>
  </article>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
    // Clear seat selection stored for this show after successful booking
    try {
      sessionStorage.removeItem('cinepass_seats_' + <?= json_encode((string)(int)$ticket['show_id']) ?>);
    } catch (e) {}

    var qrBox = document.getElementById('ticket-qr');
    if (!qrBox) return;
    var code = qrBox.dataset.code || '';
    if (!code || typeof window.qrcode !== 'function') return;

    try {
      var qr = window.qrcode(0, 'M');
      qr.addData(code);
      qr.make();
      qrBox.innerHTML = qr.createSvgTag(4, 2);
    } catch (err) {
      // Keep large booking code fallback text already in qrBox
    }
  });
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
