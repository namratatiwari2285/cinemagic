<?php
/**
 * Admin Users management: search/filter, booking history, block/unblock, promote/demote, unlock.
 * Protects against self-block/demote and removing the last active admin. Never exposes password_hash.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $uid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

    if ($uid && $uid > 0) {
        $uStmt = $pdo->prepare('SELECT id, name, email, role, is_blocked FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$uid]);
        $target = $uStmt->fetch();

        if (!$target) {
            flash('User not found.', 'danger');
            redirect(url('admin/users.php'));
        }

        if ($action === 'toggle_block') {
            if ((int)$target['id'] === (int)$admin['id']) {
                flash('You cannot block yourself.', 'danger');
            } else {
                $newBlocked = (int)$target['is_blocked'] === 1 ? 0 : 1;
                if ($newBlocked === 1 && $target['role'] === 'admin') {
                    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_blocked = 0 AND id <> ?");
                    $cntStmt->execute([$uid]);
                    if ((int)$cntStmt->fetchColumn() < 1) {
                        flash('At least one active admin is required.', 'danger');
                        redirect(url('admin/users.php'));
                    }
                }
                $pdo->prepare('UPDATE users SET is_blocked = ? WHERE id = ?')->execute([$newBlocked, $uid]);
                audit($newBlocked === 1 ? 'user_block' : 'user_unblock', ($newBlocked === 1 ? 'Blocked' : 'Unblocked') . ' user #' . $uid . ' (' . $target['email'] . ')');
                flash('User ' . $target['name'] . ' ' . ($newBlocked === 1 ? 'blocked' : 'unblocked') . '.', 'ok');
            }
        } elseif ($action === 'toggle_role') {
            if ((int)$target['id'] === (int)$admin['id']) {
                flash('You cannot demote yourself.', 'danger');
            } else {
                $newRole = $target['role'] === 'admin' ? 'user' : 'admin';
                if ($newRole === 'user') {
                    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_blocked = 0 AND id <> ?");
                    $cntStmt->execute([$uid]);
                    if ((int)$cntStmt->fetchColumn() < 1) {
                        flash('At least one admin is required.', 'danger');
                        redirect(url('admin/users.php'));
                    }
                }
                $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$newRole, $uid]);
                audit('user_role', "Changed role for user #$uid ({$target['email']}) to $newRole");
                flash('Updated role for ' . $target['name'] . ' to ' . $newRole . '.', 'ok');
            }
        } elseif ($action === 'unlock') {
            $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$uid]);
            audit('user_unlock', "Cleared login lock for user #$uid ({$target['email']})");
            flash('Login lock cleared for ' . $target['name'] . '.', 'ok');
        }
    }
    redirect(url('admin/users.php'));
}

// Optional user history drawer
$historyUser = null;
$historyRows = [];
$histId = filter_input(INPUT_GET, 'history', FILTER_VALIDATE_INT);
if ($histId && $histId > 0) {
    $hu = $pdo->prepare('SELECT id, name, email, role, created_at FROM users WHERE id = ? LIMIT 1');
    $hu->execute([$histId]);
    $historyUser = $hu->fetch();
    if ($historyUser) {
        $hb = $pdo->prepare("
            SELECT b.booking_code, b.total_amount, b.status, b.created_at,
                   s.show_time, m.title AS movie_title, sc.name AS screen_name,
                   GROUP_CONCAT(bs.seat_label ORDER BY bs.seat_label SEPARATOR ', ') AS seats_list
            FROM bookings b
            INNER JOIN shows s ON s.id = b.show_id
            INNER JOIN movies m ON m.id = s.movie_id
            INNER JOIN screens sc ON sc.id = s.screen_id
            LEFT JOIN booking_seats bs ON bs.booking_id = b.id
            WHERE b.user_id = ?
            GROUP BY b.id, b.booking_code, b.total_amount, b.status, b.created_at, s.show_time, m.title, sc.name
            ORDER BY b.created_at DESC
        ");
        $hb->execute([$histId]);
        $historyRows = $hb->fetchAll();
    }
}

// Filters
$qField = (string)($_GET['q_field'] ?? 'name');
if (!in_array($qField, ['name', 'email'], true)) {
    $qField = 'name';
}
$qOp = (string)($_GET['q_op'] ?? 'starts');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'starts';
}
$qVal = trim((string)($_GET['q_val'] ?? ''));
$fRole = (string)($_GET['role'] ?? '');
$fStatus = (string)($_GET['status'] ?? '');
$jFrom = trim((string)($_GET['j_from'] ?? ''));
$jTo = trim((string)($_GET['j_to'] ?? ''));
$bkOp = (string)($_GET['bk_op'] ?? 'gte');
$bkVal = trim((string)($_GET['bk_val'] ?? ''));
$spOp = (string)($_GET['sp_op'] ?? 'gte');
$spVal = trim((string)($_GET['sp_val'] ?? ''));

$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => $qField, 'op' => $qOp, 'val' => $qVal];
}
if (in_array($fRole, ['user', 'admin'], true)) {
    $rules[] = ['field' => 'role', 'op' => 'eq', 'val' => $fRole];
}
if (in_array($fStatus, ['active', 'blocked', 'locked'], true)) {
    $rules[] = ['field' => 'status', 'op' => 'eq', 'val' => $fStatus];
}
if ($jFrom !== '' || $jTo !== '') {
    $rules[] = ['field' => 'created_at', 'op' => 'between', 'val' => $jFrom, 'val2' => $jTo];
}
if ($bkVal !== '' && in_array($bkOp, ['eq', 'ne', 'gt', 'lt', 'gte', 'lte'], true)) {
    $rules[] = ['field' => 'bookings_count', 'op' => $bkOp, 'val' => $bkVal];
}
if ($spVal !== '' && in_array($spOp, ['eq', 'ne', 'gt', 'lt', 'gte', 'lte'], true)) {
    $rules[] = ['field' => 'total_spent', 'op' => $spOp, 'val' => $spVal];
}

$sort = (string)($_GET['sort'] ?? 'created_at');
$dir = (string)($_GET['dir'] ?? 'DESC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'created_at', 'dir' => 'DESC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'users', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'users',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/users.php?' . http_build_query($q));
};

$pageTitle = 'Users - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'users';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Users</h1>
    <p class="muted"><?= (int)$result['total'] ?> user<?= (int)$result['total'] === 1 ? '' : 's' ?> matched</p>
  </div>
</div>

<?php if ($qbError !== ''): ?>
  <div class="flash flash-danger" role="alert"><?= e($qbError) ?></div>
<?php endif; ?>
<?php foreach ($result['notices'] as $notice): ?>
  <div class="flash flash-warn" role="status"><?= e($notice) ?></div>
<?php endforeach; ?>

<?php if ($historyUser): ?>
  <section class="card" style="margin-bottom: 1.25rem; border-color: var(--accent);">
    <div class="page-head" style="margin-bottom: 0.75rem;">
      <div>
        <h2 style="margin:0;">Booking History: <?= e($historyUser['name']) ?></h2>
        <p class="muted" style="margin:0;"><?= e($historyUser['email']) ?></p>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/users.php')) ?>">Close History</a>
    </div>
    <?php if (empty($historyRows)): ?>
      <p class="muted">This user has no bookings.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr><th>Code</th><th>Movie</th><th>Showtime</th><th>Seats</th><th>Amount</th><th>Status</th><th>Ticket</th></tr>
          </thead>
          <tbody>
            <?php foreach ($historyRows as $hr): ?>
              <tr>
                <td data-label="Code" class="mono"><?= e($hr['booking_code']) ?></td>
                <td data-label="Movie"><?= e($hr['movie_title']) ?> (<?= e($hr['screen_name']) ?>)</td>
                <td data-label="Showtime" class="mono"><?= e(date('j M Y, g:i A', strtotime($hr['show_time']))) ?></td>
                <td data-label="Seats" class="mono"><?= e($hr['seats_list'] ?: '—') ?></td>
                <td data-label="Amount" class="mono"><?= e(money($hr['total_amount'])) ?></td>
                <td data-label="Status"><span class="badge <?= $hr['status'] === 'confirmed' ? 'badge-ok' : 'badge-danger' ?>"><?= e(ucfirst($hr['status'])) ?></span></td>
                <td data-label="Ticket"><a class="btn btn-ghost btn-sm" href="<?= e(url('ticket.php?code=' . rawurlencode($hr['booking_code']))) ?>">View</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<form method="get" action="<?= e(url('admin/users.php')) ?>" class="filter-bar">
  <div class="filter-fields">
    <div class="field">
      <label for="u-qfield">Field</label>
      <select id="u-qfield" name="q_field">
        <option value="name" <?= $qField === 'name' ? 'selected' : '' ?>>Name</option>
        <option value="email" <?= $qField === 'email' ? 'selected' : '' ?>>Email</option>
      </select>
    </div>
    <div class="field">
      <label for="u-qop">Match</label>
      <select id="u-qop" name="q_op">
        <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
        <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
        <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
        <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
        <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
      </select>
    </div>
    <div class="field">
      <label for="u-qval">Value</label>
      <input type="text" id="u-qval" name="q_val" value="<?= e($qVal) ?>" placeholder="e.g. M or मयंक">
    </div>
    <div class="field">
      <label for="u-role">Role</label>
      <select id="u-role" name="role">
        <option value="">Any</option>
        <option value="user" <?= $fRole === 'user' ? 'selected' : '' ?>>User</option>
        <option value="admin" <?= $fRole === 'admin' ? 'selected' : '' ?>>Admin</option>
      </select>
    </div>
    <div class="field">
      <label for="u-status">Status</label>
      <select id="u-status" name="status">
        <option value="">Any</option>
        <option value="active" <?= $fStatus === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="blocked" <?= $fStatus === 'blocked' ? 'selected' : '' ?>>Blocked</option>
        <option value="locked" <?= $fStatus === 'locked' ? 'selected' : '' ?>>Locked</option>
      </select>
    </div>
    <div class="field">
      <label for="u-jfrom">Joined From</label>
      <input type="date" id="u-jfrom" name="j_from" value="<?= e($jFrom) ?>">
    </div>
    <div class="field">
      <label for="u-jto">Joined To</label>
      <input type="date" id="u-jto" name="j_to" value="<?= e($jTo) ?>">
    </div>
    <div class="field">
      <label for="u-bkval">Bookings (<?= e($bkOp) ?>)</label>
      <div style="display:flex; gap:0.35rem;">
        <select name="bk_op" aria-label="Bookings comparison" style="width:auto;">
          <option value="gte" <?= $bkOp === 'gte' ? 'selected' : '' ?>>&ge;</option>
          <option value="gt" <?= $bkOp === 'gt' ? 'selected' : '' ?>>&gt;</option>
          <option value="eq" <?= $bkOp === 'eq' ? 'selected' : '' ?>>=</option>
          <option value="lt" <?= $bkOp === 'lt' ? 'selected' : '' ?>>&lt;</option>
          <option value="lte" <?= $bkOp === 'lte' ? 'selected' : '' ?>>&le;</option>
        </select>
        <input type="number" id="u-bkval" name="bk_val" value="<?= e($bkVal) ?>" placeholder="Count">
      </div>
    </div>
    <div class="field">
      <label for="u-spval">Total Spent (₹)</label>
      <div style="display:flex; gap:0.35rem;">
        <select name="sp_op" aria-label="Total spent comparison" style="width:auto;">
          <option value="gte" <?= $spOp === 'gte' ? 'selected' : '' ?>>&ge;</option>
          <option value="gt" <?= $spOp === 'gt' ? 'selected' : '' ?>>&gt;</option>
          <option value="eq" <?= $spOp === 'eq' ? 'selected' : '' ?>>=</option>
          <option value="lt" <?= $spOp === 'lt' ? 'selected' : '' ?>>&lt;</option>
          <option value="lte" <?= $spOp === 'lte' ? 'selected' : '' ?>>&le;</option>
        </select>
        <input type="number" id="u-spval" name="sp_val" step="any" value="<?= e($spVal) ?>" placeholder="Amount">
      </div>
    </div>
    <div class="field">
      <label for="u-pp">Rows</label>
      <select id="u-pp" name="per_page">
        <?php foreach ([10, 25, 50, 100] as $pp): ?>
          <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/users.php')) ?>">Clear filters</a>
    <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
  </div>
</form>

<?php if (empty($result['rows'])): ?>
  <div class="empty-state"><p class="muted">No users match your filters.</p></div>
<?php else: ?>
  <div class="table-scroll">
    <table class="data-table">
      <thead>
        <tr>
          <th><a href="<?= e($sortLink('name')) ?>">Name</a></th>
          <th><a href="<?= e($sortLink('email')) ?>">Email</a></th>
          <th><a href="<?= e($sortLink('role')) ?>">Role</a></th>
          <th>Status</th>
          <th><a href="<?= e($sortLink('bookings_count')) ?>">Bookings</a></th>
          <th><a href="<?= e($sortLink('total_spent')) ?>">Total Spent</a></th>
          <th><a href="<?= e($sortLink('created_at')) ?>">Joined</a></th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result['rows'] as $u): ?>
          <?php
            $uid = (int)$u['id'];
            $isSelf = ($uid === (int)$admin['id']);
            $st = $u['account_status'];
            $badgeCls = $st === 'active' ? 'badge-ok' : ($st === 'locked' ? 'badge-warn' : 'badge-danger');
          ?>
          <tr>
            <td data-label="Name"><strong><?= e($u['name']) ?></strong><?= $isSelf ? ' <span class="badge badge-gold">You</span>' : '' ?></td>
            <td data-label="Email"><?= e($u['email']) ?></td>
            <td data-label="Role"><span class="badge <?= $u['role'] === 'admin' ? 'badge-gold' : '' ?>"><?= e(ucfirst($u['role'])) ?></span></td>
            <td data-label="Status"><span class="badge <?= $badgeCls ?>"><?= e(ucfirst($st)) ?></span></td>
            <td data-label="Bookings" class="mono"><?= (int)$u['bookings_count'] ?></td>
            <td data-label="Total Spent" class="mono"><?= e(money($u['total_spent'])) ?></td>
            <td data-label="Joined" class="mono"><?= e(date('j M Y', strtotime($u['created_at']))) ?></td>
            <td data-label="Actions">
              <div class="actions-row">
                <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/users.php?history=' . $uid)) ?>">History</a>
                <?php if ($st === 'locked' || (int)$u['failed_logins'] > 0): ?>
                  <form method="post" action="<?= e(url('admin/users.php')) ?>" data-confirm="Clear login lockout for <?= e($u['name']) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unlock">
                    <input type="hidden" name="id" value="<?= $uid ?>">
                    <button type="submit" class="btn btn-ghost btn-sm">Unlock</button>
                  </form>
                <?php endif; ?>
                <?php if (!$isSelf): ?>
                  <form method="post" action="<?= e(url('admin/users.php')) ?>"
                        data-confirm="<?= (int)$u['is_blocked'] === 1 ? 'Unblock ' : 'Block ' ?><?= e($u['name']) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_block">
                    <input type="hidden" name="id" value="<?= $uid ?>">
                    <button type="submit" class="btn btn-sm <?= (int)$u['is_blocked'] === 1 ? 'btn-primary' : 'btn-danger' ?>">
                      <?= (int)$u['is_blocked'] === 1 ? 'Unblock' : 'Block' ?>
                    </button>
                  </form>
                  <form method="post" action="<?= e(url('admin/users.php')) ?>"
                        data-confirm="<?= $u['role'] === 'admin' ? 'Demote ' . e($u['name']) . ' to regular user?' : 'Promote ' . e($u['name']) . ' to admin?' ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_role">
                    <input type="hidden" name="id" value="<?= $uid ?>">
                    <button type="submit" class="btn btn-ghost btn-sm">
                      <?= $u['role'] === 'admin' ? 'Demote' : 'Make Admin' ?>
                    </button>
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
    <nav class="pagination" aria-label="Users pages">
      <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
        <?php $pq = $_GET; $pq['page'] = $p; ?>
        <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
           href="<?= e(url('admin/users.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
