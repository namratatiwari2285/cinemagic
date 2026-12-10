<?php
/**
 * Logged-in user's bookings (paginated 10 per page) with self-cancellation up to 2 hours before showtime.
 */

require_once __DIR__ . '/includes/auth.php';

$user = require_login();
$pdo = db();

// Handle user self-cancellation (POST + CSRF)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'cancel_my_booking') {
    csrf_check();
    $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
    if ($bookingId && $bookingId > 0) {
        $bStmt = $pdo->prepare('
            SELECT b.id, b.booking_code, b.status, s.show_time
            FROM bookings b
            INNER JOIN shows s ON s.id = b.show_id
            WHERE b.id = ? AND b.user_id = ?
            LIMIT 1
        ');
        $bStmt->execute([$bookingId, (int)$user['id']]);
        $bk = $bStmt->fetch();

        if (!$bk || $bk['status'] !== 'confirmed') {
            flash('This booking cannot be cancelled.', 'warn');
        } elseif ((strtotime($bk['show_time']) - time()) < 7200) {
            flash('Self-cancellation is only available up to 2 hours before showtime.', 'warn');
        } else {
            try {
                // Uses MySQL Stored Procedure sp_cancel_booking (which also triggers trg_bookings_after_update_cancel)
                $spStmt = $pdo->prepare('CALL sp_cancel_booking(?, ?)');
                $spStmt->execute([(int)$bk['id'], (int)$user['id']]);
                $spStmt->closeCursor();
                flash('Booking ' . $bk['booking_code'] . ' has been cancelled and seats released.', 'ok');
            } catch (Throwable $ex) {
                error_log('[CineMagic User Cancel Error] ' . $ex->getMessage());
                flash('Could not cancel booking right now. Please try again.', 'danger');
            }
        }
    }
    redirect(url('my-tickets.php'), 303);
}

$perPage = 10;
$page = max(1, (int)(filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1));

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE user_id = ?');
$countStmt->execute([(int)$user['id']]);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare("
    SELECT b.id, b.booking_code, b.total_amount, b.status, b.created_at, b.payment_method,
           s.show_time, m.title AS movie_title, m.language, sc.name AS screen_name
    FROM bookings b
    INNER JOIN shows s ON s.id = b.show_id
    INNER JOIN movies m ON m.id = s.movie_id
    INNER JOIN screens sc ON sc.id = s.screen_id
    WHERE b.user_id = ?
    ORDER BY
      CASE
        WHEN b.status = 'confirmed' AND s.show_time >= NOW() THEN 0
        WHEN b.status = 'confirmed' THEN 1
        ELSE 2
      END ASC,
      CASE
        WHEN b.status = 'confirmed' AND s.show_time >= NOW() THEN UNIX_TIMESTAMP(s.show_time)
        ELSE -UNIX_TIMESTAMP(s.show_time)
      END ASC,
      b.id DESC
    LIMIT ? OFFSET ?
");
$listStmt->bindValue(1, (int)$user['id'], PDO::PARAM_INT);
$listStmt->bindValue(2, $perPage, PDO::PARAM_INT);
$listStmt->bindValue(3, $offset, PDO::PARAM_INT);
$listStmt->execute();
$bookings = $listStmt->fetchAll();

$seatsByBooking = [];
if (!empty($bookings)) {
    $ids = array_map(static fn($r) => (int)$r['id'], $bookings);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sStmt = $pdo->prepare("SELECT booking_id, seat_label FROM booking_seats WHERE booking_id IN ($placeholders) ORDER BY seat_label ASC");
    $sStmt->execute($ids);
    foreach ($sStmt->fetchAll() as $row) {
        $seatsByBooking[(int)$row['booking_id']][] = $row['seat_label'];
    }
}

// Fetch live Loyalty Tier & Magic Points from SQL View v_customer_loyalty
$loyStmt = $pdo->prepare('SELECT loyalty_points, confirmed_bookings, lifetime_spend, loyalty_tier FROM v_customer_loyalty WHERE user_id = ? LIMIT 1');
$loyStmt->execute([(int)$user['id']]);
$loyalty = $loyStmt->fetch() ?: ['loyalty_points' => 0, 'confirmed_bookings' => 0, 'lifetime_spend' => 0, 'loyalty_tier' => 'Bronze'];

$pageTitle = 'My Tickets - CineMagic';
$activeNav = 'tickets';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">Your Digital Passes</div>
    <h1>My Tickets</h1>
    <p class="muted" style="margin: 0;"><?= $totalRows ?> total booking<?= $totalRows === 1 ? '' : 's' ?></p>
  </div>
  <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Book a Movie</a>
</div>

<!-- Live Loyalty Pass Card (Powered by SQL View v_customer_loyalty & Booking Triggers) -->
<section class="promo-banner" style="margin-bottom: 1.5rem; padding: 1.25rem 1.5rem;" aria-label="CineMagic Loyalty Status">
  <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:1rem;">
    <div>
      <span class="badge badge-gold" style="margin-bottom:0.4rem;">&#9733; <?= e($loyalty['loyalty_tier']) ?> Member</span>
      <h2 style="margin:0; font-size:1.35rem;"><?= (int)$loyalty['loyalty_points'] ?> Magic Points</h2>
      <p class="muted" style="margin:0.2rem 0 0; font-size:0.86rem;">
        Earn 1 Magic Point per ₹100 spent &bull; Confirmed Spend: <span class="mono" style="color:var(--text);"><?= e(money($loyalty['lifetime_spend'])) ?></span>
      </p>
    </div>
    <div class="chip-row">
      <span class="badge">Bronze &lt; ₹800</span>
      <span class="badge">Silver ₹800+</span>
      <span class="badge">Gold ₹2,000+</span>
      <span class="badge badge-gold">Platinum ₹5,000+</span>
    </div>
  </div>
</section>

<?php if (empty($bookings)): ?>
  <section class="empty-state">
    <h2>No bookings yet</h2>
    <p class="muted">You haven't booked any cinema tickets yet.</p>
    <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Book your first movie</a>
  </section>
<?php else: ?>
  <div class="tickets-list">
    <?php foreach ($bookings as $b): ?>
      <?php
        $isCancelled = $b['status'] === 'cancelled';
        $showTs = strtotime($b['show_time']);
        $isExpired = !$isCancelled && ($showTs < time());
        $canCancel = !$isCancelled && (($showTs - time()) >= 7200);
        $seatList = $seatsByBooking[(int)$b['id']] ?? [];
      ?>
      <article class="ticket-list-card <?= $isExpired ? 'is-expired' : '' ?>">
        <div>
          <div class="chip-row" style="margin-bottom: 0.35rem;">
            <span class="mono badge badge-gold"><?= e($b['booking_code']) ?></span>
            <?php if ($isCancelled): ?>
              <span class="badge badge-danger">Cancelled</span>
            <?php elseif ($isExpired): ?>
              <span class="badge badge-warn">Expired</span>
            <?php else: ?>
              <span class="badge badge-ok">Confirmed</span>
            <?php endif; ?>
            <?php if (!empty($b['payment_method'])): ?>
              <span class="badge"><?= e($b['payment_method']) ?></span>
            <?php endif; ?>
          </div>
          <h2 style="margin-bottom: 0.25rem;"><?= e($b['movie_title']) ?></h2>
          <div class="muted" style="font-size: 0.9rem;">
            <?= e(format_show_datetime($b['show_time'])) ?> &bull; <?= e($b['screen_name']) ?>
          </div>
          <div class="mono" style="font-size: 0.86rem; margin-top: 0.3rem;">
            Seats: <?= e(!empty($seatList) ? implode(', ', $seatList) : '—') ?> &bull; <?= e(money($b['total_amount'])) ?>
          </div>
        </div>
        <div class="actions-row">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('ticket.php?code=' . rawurlencode($b['booking_code']))) ?>">View Ticket</a>
          <?php if ($canCancel): ?>
            <form method="post"
                  action="<?= e(url('my-tickets.php')) ?>"
                  data-confirm="Cancel booking <?= e($b['booking_code']) ?> and release your seats?">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="cancel_my_booking">
              <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
            </form>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>

  <?php if ($totalPages > 1): ?>
    <nav class="pagination" aria-label="My tickets pages">
      <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <a class="chip <?= $p === $page ? 'active' : '' ?>"
           href="<?= e(url('my-tickets.php?page=' . $p)) ?>"><?= $p ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
