<?php
/**
 * Logged-in user's bookings (paginated 10 per page).
 * Upcoming confirmed shows first, then past (expired), then cancelled.
 */

require_once __DIR__ . '/includes/auth.php';

$user = require_login();
$pdo = db();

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
    SELECT b.id, b.booking_code, b.total_amount, b.status, b.created_at,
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

// Fetch seats for displayed bookings in a single query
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

$pageTitle = 'My Tickets - CinePass';
$activeNav = 'tickets';
require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>My Tickets</h1>
    <p class="muted"><?= $totalRows ?> total booking<?= $totalRows === 1 ? '' : 's' ?></p>
  </div>
  <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Book a Movie</a>
</div>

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
        $isExpired = !$isCancelled && (strtotime($b['show_time']) < time());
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
          </div>
          <h2 style="margin-bottom: 0.25rem;"><?= e($b['movie_title']) ?></h2>
          <div class="muted" style="font-size: 0.9rem;">
            <?= e(format_show_datetime($b['show_time'])) ?> &bull; <?= e($b['screen_name']) ?>
          </div>
          <div class="mono" style="font-size: 0.86rem; margin-top: 0.3rem;">
            Seats: <?= e(!empty($seatList) ? implode(', ', $seatList) : '—') ?> &bull; <?= e(money($b['total_amount'])) ?>
          </div>
        </div>
        <div>
          <a class="btn btn-ghost" href="<?= e(url('ticket.php?code=' . rawurlencode($b['booking_code']))) ?>">View Ticket</a>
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
