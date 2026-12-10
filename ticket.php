<?php
/**
 * Confirmation & printable digital ticket view (?code=XXXXXXXX).
 * Shows seats, snacks pre-ordered, promo discount, payment method, 1-click Copy Code,
 * Print / Save as PDF, and scannable QR code.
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
               s.show_time, m.title AS movie_title, m.language, m.rating, m.duration_min, m.poster_url,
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
               s.show_time, m.title AS movie_title, m.language, m.rating, m.duration_min, m.poster_url,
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

$snackStmt = $pdo->prepare('
    SELECT bs.qty, bs.unit_price, sn.name
    FROM booking_snacks bs
    INNER JOIN snacks sn ON sn.id = bs.snack_id
    WHERE bs.booking_id = ?
    ORDER BY bs.id ASC
');
$snackStmt->execute([(int)$ticket['id']]);
$snackRows = $snackStmt->fetchAll();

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

$pageTitle = 'Ticket ' . $ticket['booking_code'] . ' - CineMagic';
$bookingStep = 4;
$extraScripts = ['assets/qr.min.js'];
require __DIR__ . '/includes/header.php';
$fallbackPoster = url('assets/img/poster-fallback.svg');
?>

<div class="ticket-wrapper">
  <div class="page-head no-print">
    <div>
      <div class="section-eyebrow">Digital Cinema Pass</div>
      <h1>Your Ticket</h1>
      <p class="muted" style="margin: 0;">Present this booking code or QR at the auditorium entrance.</p>
    </div>
    <div class="actions-row">
      <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save PDF</button>
      <button type="button" class="btn btn-ghost" data-copy-code="<?= e($ticket['booking_code']) ?>">Copy Code</button>
      <a class="btn btn-ghost" href="<?= e(url('my-tickets.php')) ?>">My Tickets</a>
    </div>
  </div>

  <article class="physical-ticket <?= $isCancelled ? 'is-cancelled' : '' ?> <?= $isExpired ? 'is-expired' : '' ?>">
    <div class="ticket-main">
      <div class="ticket-header">
        <div class="ticket-movie-row">
          <img class="ticket-poster-thumb no-print"
               src="<?= e(poster_src($ticket['poster_url'] ?? '')) ?>"
               alt="<?= e($ticket['movie_title']) ?> poster"
               onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
          <div>
            <span class="badge <?= $badgeClass ?>"><?= e($badgeText) ?></span>
            <?php if (!empty($ticket['checked_in_at'])): ?>
              <span class="badge badge-gold">Checked In</span>
            <?php endif; ?>
            <h2 style="margin-top: 0.45rem; margin-bottom: 0.2rem;"><?= e($ticket['movie_title']) ?></h2>
            <p class="muted" style="margin: 0; font-size: 0.9rem;">
              <?= e($ticket['language'] ?: '') ?>
              <?php if (!empty($ticket['rating'])): ?>&bull; <?= e($ticket['rating']) ?><?php endif; ?>
              &bull; <?= (int)$ticket['duration_min'] ?> min
            </p>
          </div>
        </div>
        <div class="brand" aria-hidden="true">
          <?= cinemagic_icon_svg(30) ?>
          <span>Cine<span class="brand-dot">Magic</span></span>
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
          <div class="ticket-field-label">Payment</div>
          <div class="ticket-field-val"><?= e($ticket['payment_method'] ?: 'UPI') ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Guest</div>
          <div class="ticket-field-val"><?= e($ticket['user_name']) ?></div>
        </div>
      </div>

      <?php if (!empty($snackRows) || (float)($ticket['discount_amount'] ?? 0) > 0): ?>
        <div style="padding-top: 0.75rem; border-top: 1px dashed var(--border); font-size: 0.86rem; display: grid; gap: 0.35rem;">
          <?php if (!empty($snackRows)): ?>
            <div>
              <span class="ticket-field-label" style="margin-right: 0.4rem;">Snacks Pre-Ordered:</span>
              <?php
                $snParts = [];
                foreach ($snackRows as $sr) {
                    $snParts[] = (int)$sr['qty'] . '× ' . $sr['name'];
                }
              ?>
              <span class="mono"><?= e(implode(' · ', $snParts)) ?></span>
            </div>
          <?php endif; ?>
          <?php if ((float)($ticket['discount_amount'] ?? 0) > 0): ?>
            <div style="color: var(--ok);">
              Total Savings: <?= e(money($ticket['discount_amount'])) ?>
              <?php if (!empty($ticket['promo_code'])): ?>
                (Promo <?= e($ticket['promo_code']) ?>)
              <?php endif; ?>
              <?php if ((int)($ticket['points_redeemed'] ?? 0) > 0): ?>
                &middot; <?= (int)$ticket['points_redeemed'] ?> Magic Points redeemed
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="ticket-stub">
      <div class="ticket-field-label">Admit <?= count($seatLabels) ?></div>
      <div id="ticket-qr"
           class="qr-box <?= $qrDimmed ? 'is-dimmed' : '' ?>"
           data-code="<?= e($ticket['booking_code']) ?>"
           aria-label="QR code for booking <?= e($ticket['booking_code']) ?>">
        <span class="mono" style="color: #08090D; font-weight: 700; font-size: 1.15rem;"><?= e($ticket['booking_code']) ?></span>
      </div>
      <div class="ticket-code-big"><?= e($ticket['booking_code']) ?></div>
      <div class="muted" style="font-size: 0.78rem;">Show ID #<?= (int)$ticket['show_id'] ?></div>
    </div>
  </article>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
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
    } catch (err) {}
  });
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
