<?php
/**
 * Admin Bookings management: search/filter, view seat details, cancel confirmed future bookings, CSV export.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

// Handle booking cancellation (POST + CSRF)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'cancel') {
        $bid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($bid && $bid > 0) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('
                    SELECT b.id, b.booking_code, b.status, s.show_time
                    FROM bookings b
                    INNER JOIN shows s ON s.id = b.show_id
                    WHERE b.id = ?
                    FOR UPDATE
                ');
                $stmt->execute([$bid]);
                $bk = $stmt->fetch();

                if (!$bk) {
                    $pdo->rollBack();
                    flash('Booking not found.', 'danger');
                } elseif ($bk['status'] !== 'confirmed') {
                    $pdo->rollBack();
                    flash('Booking ' . $bk['booking_code'] . ' is already cancelled.', 'warn');
                } elseif (strtotime($bk['show_time']) <= time()) {
                    $pdo->rollBack();
                    flash('Cannot cancel booking ' . $bk['booking_code'] . ' because the show has already started or passed.', 'danger');
                } else {
                    $pdo->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = ? WHERE id = ?")
                        ->execute([(int)$admin['id'], $bid]);
                    $pdo->prepare('UPDATE booking_seats SET active = NULL WHERE booking_id = ?')
                        ->execute([$bid]);
                    $pdo->commit();
                    audit('booking_cancel', 'Cancelled booking ' . $bk['booking_code'] . ' (id #' . $bid . ')');
                    flash('Booking ' . $bk['booking_code'] . ' cancelled and seats released.', 'ok');
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[CinePass Admin Booking Cancel] ' . $ex->getMessage());
                flash('Failed to cancel booking.', 'danger');
            }
        }
        redirect(url('admin/bookings.php'));
    }
}

// Optional booking detail modal/card (?view=ID)
$viewBooking = null;
$viewId = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);
if ($viewId && $viewId > 0) {
    $vStmt = $pdo->prepare('
        SELECT b.*, u.name AS user_name, u.email AS user_email,
               s.show_time, m.title AS movie_title, sc.name AS screen_name,
               cb.name AS cancelled_by_name
        FROM bookings b
        INNER JOIN users u ON u.id = b.user_id
        INNER JOIN shows s ON s.id = b.show_id
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        LEFT JOIN users cb ON cb.id = b.cancelled_by
        WHERE b.id = ?
        LIMIT 1
    ');
    $vStmt->execute([$viewId]);
    $viewBooking = $vStmt->fetch();
    if ($viewBooking) {
        $vs = $pdo->prepare('SELECT seat_label, price FROM booking_seats WHERE booking_id = ? ORDER BY seat_label ASC');
        $vs->execute([$viewId]);
        $viewBooking['seats'] = $vs->fetchAll();
    }
}

// Filters
$qField = (string)($_GET['q_field'] ?? 'booking_code');
if (!in_array($qField, ['booking_code', 'user_name', 'user_email', 'movie_title'], true)) {
    $qField = 'booking_code';
}
$qOp = (string)($_GET['q_op'] ?? 'starts');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'starts';
}
$qVal = trim((string)($_GET['q_val'] ?? ''));
$fStatus = (string)($_GET['status'] ?? '');
$bFrom = trim((string)($_GET['b_from'] ?? ''));
$bTo = trim((string)($_GET['b_to'] ?? ''));
$sFrom = trim((string)($_GET['s_from'] ?? ''));
$sTo = trim((string)($_GET['s_to'] ?? ''));
$amtMin = trim((string)($_GET['amt_min'] ?? ''));
$amtMax = trim((string)($_GET['amt_max'] ?? ''));

$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => $qField, 'op' => $qOp, 'val' => $qVal];
}
if (in_array($fStatus, ['confirmed', 'cancelled'], true)) {
    $rules[] = ['field' => 'status', 'op' => 'eq', 'val' => $fStatus];
}
if ($bFrom !== '' || $bTo !== '') {
    $rules[] = ['field' => 'created_at', 'op' => 'between', 'val' => $bFrom, 'val2' => $bTo];
}
if ($sFrom !== '' || $sTo !== '') {
    $rules[] = ['field' => 'show_time', 'op' => 'between', 'val' => $sFrom, 'val2' => $sTo];
}
if ($amtMin !== '' || $amtMax !== '') {
    $rules[] = ['field' => 'total_amount', 'op' => 'between', 'val' => $amtMin, 'val2' => $amtMax];
}

// Also merge explicit rules[...] if passed (e.g. deep link from Users page)
if (!empty($_GET['rules']) && is_array($_GET['rules'])) {
    try {
        $extraRules = qb_rules_from_request($_GET);
        $rules = array_merge($rules, $extraRules);
    } catch (QueryBuilderException $ex) {
        // Handled below
    }
}

$sort = (string)($_GET['sort'] ?? 'created_at');
$dir = (string)($_GET['dir'] ?? 'DESC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'created_at', 'dir' => 'DESC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'bookings', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'bookings',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/bookings.php?' . http_build_query($q));
};

$pageTitle = 'Bookings - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'bookings';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Bookings</h1>
    <p class="muted"><?= (int)$result['total'] ?> booking<?= (int)$result['total'] === 1 ? '' : 's' ?> matched</p>
  </div>
</div>

<?php if ($qbError !== ''): ?>
  <div class="flash flash-danger" role="alert"><?= e($qbError) ?></div>
<?php endif; ?>
<?php foreach ($result['notices'] as $notice): ?>
  <div class="flash flash-warn" role="status"><?= e($notice) ?></div>
<?php endforeach; ?>

<?php if ($viewBooking): ?>
  <section class="card" style="margin-bottom: 1.25rem; border-color: var(--accent);">
    <div class="page-head" style="margin-bottom: 0.75rem;">
      <h2 style="margin:0;">Booking <?= e($viewBooking['booking_code']) ?> Details</h2>
      <div class="actions-row">
        <a class="btn btn-primary btn-sm" href="<?= e(url('ticket.php?code=' . rawurlencode($viewBooking['booking_code']))) ?>">Open Ticket</a>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/bookings.php')) ?>">Close</a>
      </div>
    </div>
    <p>
      <strong>Customer:</strong> <?= e($viewBooking['user_name']) ?> (<?= e($viewBooking['user_email']) ?>)<br>
      <strong>Show:</strong> <?= e($viewBooking['movie_title']) ?> &bull; <?= e($viewBooking['screen_name']) ?> &bull; <?= e(date('j M Y, g:i A', strtotime($viewBooking['show_time']))) ?><br>
      <strong>Seats:</strong>
      <span class="mono">
        <?php
          $sLabels = array_column($viewBooking['seats'], 'seat_label');
          echo e(implode(', ', $sLabels));
        ?>
      </span><br>
      <strong>Total:</strong> <span class="mono"><?= e(money($viewBooking['total_amount'])) ?></span>
      &bull; <strong>Status:</strong> <?= e(ucfirst($viewBooking['status'])) ?>
      <?php if ($viewBooking['status'] === 'cancelled' && !empty($viewBooking['cancelled_at'])): ?>
        (Cancelled on <?= e(date('j M Y, g:i A', strtotime($viewBooking['cancelled_at']))) ?>
        <?= !empty($viewBooking['cancelled_by_name']) ? ' by ' . e($viewBooking['cancelled_by_name']) : '' ?>)
      <?php endif; ?>
    </p>
  </section>
<?php endif; ?>

<form method="get" action="<?= e(url('admin/bookings.php')) ?>" class="filter-bar">
  <div class="filter-fields">
    <div class="field">
      <label for="b-qfield">Search Field</label>
      <select id="b-qfield" name="q_field">
        <option value="booking_code" <?= $qField === 'booking_code' ? 'selected' : '' ?>>Booking Code</option>
        <option value="user_name" <?= $qField === 'user_name' ? 'selected' : '' ?>>Customer Name</option>
        <option value="user_email" <?= $qField === 'user_email' ? 'selected' : '' ?>>Customer Email</option>
        <option value="movie_title" <?= $qField === 'movie_title' ? 'selected' : '' ?>>Movie Title</option>
      </select>
    </div>
    <div class="field">
      <label for="b-qop">Match</label>
      <select id="b-qop" name="q_op">
        <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
        <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
        <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
        <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
        <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
      </select>
    </div>
    <div class="field">
      <label for="b-qval">Value</label>
      <input type="text" id="b-qval" name="q_val" value="<?= e($qVal) ?>" placeholder="Code, name, movie...">
    </div>
    <div class="field">
      <label for="b-status">Status</label>
      <select id="b-status" name="status">
        <option value="">Any</option>
        <option value="confirmed" <?= $fStatus === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
        <option value="cancelled" <?= $fStatus === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
      </select>
    </div>
    <div class="field">
      <label for="b-bfrom">Booked From</label>
      <input type="date" id="b-bfrom" name="b_from" value="<?= e($bFrom) ?>">
    </div>
    <div class="field">
      <label for="b-bto">Booked To</label>
      <input type="date" id="b-bto" name="b_to" value="<?= e($bTo) ?>">
    </div>
    <div class="field">
      <label for="b-sfrom">Show From</label>
      <input type="date" id="b-sfrom" name="s_from" value="<?= e($sFrom) ?>">
    </div>
    <div class="field">
      <label for="b-sto">Show To</label>
      <input type="date" id="b-sto" name="s_to" value="<?= e($sTo) ?>">
    </div>
    <div class="field">
      <label for="b-amin">Amount Min (₹)</label>
      <input type="number" id="b-amin" name="amt_min" step="any" value="<?= e($amtMin) ?>">
    </div>
    <div class="field">
      <label for="b-amax">Amount Max (₹)</label>
      <input type="number" id="b-amax" name="amt_max" step="any" value="<?= e($amtMax) ?>">
    </div>
    <div class="field">
      <label for="b-pp">Rows</label>
      <select id="b-pp" name="per_page">
        <?php foreach ([10, 25, 50, 100] as $pp): ?>
          <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/bookings.php')) ?>">Clear filters</a>
    <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
  </div>
</form>

<?php if (empty($result['rows'])): ?>
  <div class="empty-state"><p class="muted">No bookings match your filters.</p></div>
<?php else: ?>
  <div class="table-scroll">
    <table class="data-table">
      <thead>
        <tr>
          <th><a href="<?= e($sortLink('booking_code')) ?>">Code</a></th>
          <th><a href="<?= e($sortLink('user_name')) ?>">Customer</a></th>
          <th><a href="<?= e($sortLink('movie_title')) ?>">Movie / Screen</a></th>
          <th><a href="<?= e($sortLink('show_time')) ?>">Showtime</a></th>
          <th>Seats</th>
          <th><a href="<?= e($sortLink('total_amount')) ?>">Amount</a></th>
          <th>Status</th>
          <th><a href="<?= e($sortLink('created_at')) ?>">Booked</a></th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result['rows'] as $b): ?>
          <?php
            $isConf = $b['status'] === 'confirmed';
            $isFuture = strtotime($b['show_time']) > time();
          ?>
          <tr>
            <td data-label="Code" class="mono"><strong><?= e($b['booking_code']) ?></strong></td>
            <td data-label="Customer"><?= e($b['user_name']) ?><br><small class="muted"><?= e($b['user_email']) ?></small></td>
            <td data-label="Movie / Screen"><?= e($b['movie_title']) ?><br><small class="muted"><?= e($b['screen_name']) ?></small></td>
            <td data-label="Showtime" class="mono"><?= e(date('j M, g:i A', strtotime($b['show_time']))) ?></td>
            <td data-label="Seats" class="mono"><?= e($b['seats_list'] ?: '—') ?></td>
            <td data-label="Amount" class="mono"><?= e(money($b['total_amount'])) ?></td>
            <td data-label="Status">
              <span class="badge <?= $isConf ? 'badge-ok' : 'badge-danger' ?>"><?= e(ucfirst($b['status'])) ?></span>
            </td>
            <td data-label="Booked" class="mono"><?= e(date('j M Y, g:i A', strtotime($b['created_at']))) ?></td>
            <td data-label="Actions">
              <div class="actions-row">
                <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/bookings.php?view=' . (int)$b['id'])) ?>">Details</a>
                <?php if ($isConf && $isFuture): ?>
                  <form method="post" action="<?= e(url('admin/bookings.php')) ?>"
                        data-confirm="Cancel booking <?= e($b['booking_code']) ?> for <?= e($b['user_name']) ?>? Seats (<?= e($b['seats_list']) ?>) will be released.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($result['total_pages'] > 1): ?>
    <nav class="pagination" aria-label="Bookings pages">
      <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
        <?php $pq = $_GET; $pq['page'] = $p; ?>
        <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
           href="<?= e(url('admin/bookings.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
