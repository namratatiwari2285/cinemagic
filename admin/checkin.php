<?php
/**
 * Auditorium Gate Ticket Verification & Check-In (Admin / Staff).
 * Verifies 8-char booking codes, displays seats + snacks, and marks checked_in_at atomically.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();
$pdo = db();

$code = strtoupper(trim((string)($_GET['code'] ?? ($_POST['code'] ?? ''))));

// Handle Mark Checked-In action
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'checkin') {
    csrf_check();
    $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
    if ($bookingId && $bookingId > 0) {
        $upd = $pdo->prepare("
            UPDATE bookings
            SET checked_in_at = NOW()
            WHERE id = ? AND status = 'confirmed' AND checked_in_at IS NULL
        ");
        $upd->execute([$bookingId]);
        if ($upd->rowCount() > 0) {
            audit('ticket_checkin', 'Checked in booking ' . $code . ' (#' . $bookingId . ')', (int)$admin['id']);
            flash('Guest checked in successfully for booking ' . $code . '!', 'ok');
        } else {
            flash('Booking could not be checked in (already checked in or not confirmed).', 'warn');
        }
    }
    redirect(url('admin/checkin.php?code=' . rawurlencode($code)), 303);
}

$ticket = null;
$seats = [];
$snacks = [];
$lookupDone = false;

if ($code !== '') {
    $lookupDone = true;
    $stmt = $pdo->prepare('
        SELECT b.*, u.name AS user_name, u.email AS user_email,
               s.show_time, m.title AS movie_title, sc.name AS screen_name
        FROM bookings b
        INNER JOIN users u ON u.id = b.user_id
        INNER JOIN shows s ON s.id = b.show_id
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE UPPER(b.booking_code) = ?
        LIMIT 1
    ');
    $stmt->execute([$code]);
    $ticket = $stmt->fetch();

    if ($ticket) {
        $sStmt = $pdo->prepare('SELECT seat_label FROM booking_seats WHERE booking_id = ? ORDER BY seat_label ASC');
        $sStmt->execute([(int)$ticket['id']]);
        $seats = $sStmt->fetchAll(PDO::FETCH_COLUMN);

        $snStmt = $pdo->prepare('
            SELECT bs.qty, sn.name
            FROM booking_snacks bs
            INNER JOIN snacks sn ON sn.id = bs.snack_id
            WHERE bs.booking_id = ?
        ');
        $snStmt->execute([(int)$ticket['id']]);
        $snacks = $snStmt->fetchAll();
    }
}

// Recent gate check-ins
$recentCheckins = $pdo->query("
    SELECT b.booking_code, b.checked_in_at, u.name AS user_name, m.title AS movie_title, sc.name AS screen_name
    FROM bookings b
    INNER JOIN users u ON u.id = b.user_id
    INNER JOIN shows s ON s.id = b.show_id
    INNER JOIN movies m ON m.id = s.movie_id
    INNER JOIN screens sc ON sc.id = s.screen_id
    WHERE b.checked_in_at IS NOT NULL
    ORDER BY b.checked_in_at DESC
    LIMIT 10
")->fetchAll();

// Sample upcoming confirmed booking codes for quick demo
$sampleCodes = $pdo->query("
    SELECT b.booking_code, m.title
    FROM bookings b
    INNER JOIN shows s ON s.id = b.show_id
    INNER JOIN movies m ON m.id = s.movie_id
    WHERE b.status = 'confirmed' AND s.show_time >= NOW()
    ORDER BY b.id DESC
    LIMIT 4
")->fetchAll();

$pageTitle = 'Gate Check-In - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'checkin';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">Auditorium Entry Scanner</div>
    <h1>Gate Ticket Check-In</h1>
    <p class="muted" style="margin: 0;">Scan or enter an 8-character booking code to verify entry &amp; pre-ordered snacks.</p>
  </div>
</div>

<section class="card" style="margin-bottom: 1.5rem;">
  <form method="get" action="<?= e(url('admin/checkin.php')) ?>" class="actions-row" style="align-items: stretch;">
    <input type="text"
           name="code"
           value="<?= e($code) ?>"
           placeholder="Enter 8-char booking code (e.g. CP3H7V9X)"
           maxlength="8"
           required
           class="mono"
           style="flex:1 1 240px; min-height:46px; padding:0.55rem 0.95rem; border-radius:10px; border:1px solid var(--border); background:var(--bg); color:var(--text); font-size:1.05rem; letter-spacing:0.12em; text-transform:uppercase;">
    <button type="submit" class="btn btn-primary">Verify Ticket</button>
    <?php if ($code !== ''): ?>
      <a class="btn btn-ghost" href="<?= e(url('admin/checkin.php')) ?>">Clear</a>
    <?php endif; ?>
  </form>

  <?php if (!empty($sampleCodes)): ?>
    <div class="chip-row" style="margin-top: 0.85rem;">
      <span class="muted" style="font-size: 0.8rem;">Quick Test Codes:</span>
      <?php foreach ($sampleCodes as $sc): ?>
        <a class="chip mono" style="min-height:32px; font-size:0.78rem;" href="<?= e(url('admin/checkin.php?code=' . rawurlencode($sc['booking_code']))) ?>">
          <?= e($sc['booking_code']) ?> (<?= e($sc['title']) ?>)
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php if ($lookupDone): ?>
  <?php if (!$ticket): ?>
    <div class="flash flash-danger" role="alert">
      <strong>Invalid Ticket:</strong> No booking found with code <span class="mono"><?= e($code) ?></span>.
    </div>
  <?php else: ?>
    <?php
      $isCancelled = $ticket['status'] === 'cancelled';
      $isCheckedIn = !empty($ticket['checked_in_at']);
      $isExpired = !$isCancelled && (strtotime($ticket['show_time']) < time() - 10800);
      $canAdmit = !$isCancelled && !$isCheckedIn && !$isExpired;
    ?>
    <section class="card" style="margin-bottom: 1.5rem; border-color: <?= $canAdmit ? 'var(--ok)' : ($isCheckedIn ? 'var(--amber)' : 'var(--red)') ?>;">
      <div class="page-head" style="margin-bottom: 1rem;">
        <div>
          <?php if ($isCancelled): ?>
            <span class="badge badge-danger">CANCELLED — DENY ENTRY</span>
          <?php elseif ($isCheckedIn): ?>
            <span class="badge badge-warn">ALREADY CHECKED IN at <?= e(date('j M Y, g:i A', strtotime($ticket['checked_in_at']))) ?></span>
          <?php elseif ($isExpired): ?>
            <span class="badge badge-danger">EXPIRED SHOW</span>
          <?php else: ?>
            <span class="badge badge-ok">&#10003; VALID PASS — READY FOR ENTRY</span>
          <?php endif; ?>
          <h2 style="margin-top: 0.5rem; margin-bottom: 0;"><?= e($ticket['movie_title']) ?></h2>
        </div>
        <div class="ticket-code-big"><?= e($ticket['booking_code']) ?></div>
      </div>

      <div class="ticket-meta-grid" style="margin-bottom: 1rem;">
        <div>
          <div class="ticket-field-label">Guest</div>
          <div class="ticket-field-val"><?= e($ticket['user_name']) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Showtime</div>
          <div class="ticket-field-val"><?= e(format_show_datetime($ticket['show_time'])) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Screen</div>
          <div class="ticket-field-val"><?= e($ticket['screen_name']) ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Seats (<?= count($seats) ?>)</div>
          <div class="ticket-field-val"><?= e(implode(', ', $seats) ?: '—') ?></div>
        </div>
        <div>
          <div class="ticket-field-label">Amount Paid</div>
          <div class="ticket-field-val"><?= e(money($ticket['total_amount'])) ?> (<?= e($ticket['payment_method'] ?: 'UPI') ?>)</div>
        </div>
        <div>
          <div class="ticket-field-label">Snacks Counter Pickup</div>
          <div class="ticket-field-val">
            <?php if (empty($snacks)): ?>
              None
            <?php else: ?>
              <?php
                $snList = array_map(static fn($x) => (int)$x['qty'] . '× ' . $x['name'], $snacks);
                echo e(implode(', ', $snList));
              ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <?php if ($canAdmit): ?>
        <form method="post" action="<?= e(url('admin/checkin.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="checkin">
          <input type="hidden" name="booking_id" value="<?= (int)$ticket['id'] ?>">
          <input type="hidden" name="code" value="<?= e($ticket['booking_code']) ?>">
          <button type="submit" class="btn btn-primary btn-lg">&#10003; Mark Checked-In &amp; Admit <?= count($seats) ?> Guest<?= count($seats) === 1 ? '' : 's' ?></button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
<?php endif; ?>

<section class="card">
  <h2>Recent Gate Check-Ins</h2>
  <?php if (empty($recentCheckins)): ?>
    <p class="muted">No guests checked in yet. Try verifying a code above!</p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="data-table">
        <thead>
          <tr><th>Booking Code</th><th>Guest</th><th>Movie</th><th>Screen</th><th>Checked-In At</th></tr>
        </thead>
        <tbody>
          <?php foreach ($recentCheckins as $rc): ?>
            <tr>
              <td data-label="Code"><span class="mono badge badge-gold"><?= e($rc['booking_code']) ?></span></td>
              <td data-label="Guest"><?= e($rc['user_name']) ?></td>
              <td data-label="Movie"><?= e($rc['movie_title']) ?></td>
              <td data-label="Screen"><?= e($rc['screen_name']) ?></td>
              <td data-label="Checked-In At" class="mono"><?= e(date('j M Y, g:i A', strtotime($rc['checked_in_at']))) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
