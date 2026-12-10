<?php
/**
 * Admin Audit Log viewer: read-only paginated, filterable log of admin & auth actions.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$qField = (string)($_GET['q_field'] ?? 'action');
if (!in_array($qField, ['action', 'user_name', 'details', 'ip'], true)) {
    $qField = 'action';
}
$qOp = (string)($_GET['q_op'] ?? 'contains');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'contains';
}
$qVal = trim((string)($_GET['q_val'] ?? ''));
$fAction = trim((string)($_GET['action_exact'] ?? ''));
$dFrom = trim((string)($_GET['from'] ?? ''));
$dTo = trim((string)($_GET['to'] ?? ''));

$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => $qField, 'op' => $qOp, 'val' => $qVal];
}
if ($fAction !== '') {
    $rules[] = ['field' => 'action', 'op' => 'eq', 'val' => $fAction];
}
if ($dFrom !== '' || $dTo !== '') {
    $rules[] = ['field' => 'created_at', 'op' => 'between', 'val' => $dFrom, 'val2' => $dTo];
}

$sort = (string)($_GET['sort'] ?? 'created_at');
$dir = (string)($_GET['dir'] ?? 'DESC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'created_at', 'dir' => 'DESC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'audit', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

$distinctActions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action ASC')->fetchAll(PDO::FETCH_COLUMN);

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'audit',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/audit.php?' . http_build_query($q));
};

$pageTitle = 'Audit Log - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'audit';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Audit Log</h1>
    <p class="muted"><?= (int)$result['total'] ?> event<?= (int)$result['total'] === 1 ? '' : 's' ?> recorded</p>
  </div>
</div>

<?php if ($qbError !== ''): ?>
  <div class="flash flash-danger" role="alert"><?= e($qbError) ?></div>
<?php endif; ?>
<?php foreach ($result['notices'] as $notice): ?>
  <div class="flash flash-warn" role="status"><?= e($notice) ?></div>
<?php endforeach; ?>

<form method="get" action="<?= e(url('admin/audit.php')) ?>" class="filter-bar">
  <div class="filter-fields">
    <div class="field">
      <label for="a-qfield">Field</label>
      <select id="a-qfield" name="q_field">
        <option value="action" <?= $qField === 'action' ? 'selected' : '' ?>>Action</option>
        <option value="user_name" <?= $qField === 'user_name' ? 'selected' : '' ?>>User</option>
        <option value="details" <?= $qField === 'details' ? 'selected' : '' ?>>Details</option>
        <option value="ip" <?= $qField === 'ip' ? 'selected' : '' ?>>IP</option>
      </select>
    </div>
    <div class="field">
      <label for="a-qop">Match</label>
      <select id="a-qop" name="q_op">
        <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
        <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
        <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
        <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
        <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
      </select>
    </div>
    <div class="field">
      <label for="a-qval">Search</label>
      <input type="text" id="a-qval" name="q_val" value="<?= e($qVal) ?>" placeholder="Search logs...">
    </div>
    <div class="field">
      <label for="a-exact">Action Type</label>
      <select id="a-exact" name="action_exact">
        <option value="">All actions</option>
        <?php foreach ($distinctActions as $act): ?>
          <option value="<?= e($act) ?>" <?= $fAction === $act ? 'selected' : '' ?>><?= e($act) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="a-from">From Date</label>
      <input type="date" id="a-from" name="from" value="<?= e($dFrom) ?>">
    </div>
    <div class="field">
      <label for="a-to">To Date</label>
      <input type="date" id="a-to" name="to" value="<?= e($dTo) ?>">
    </div>
    <div class="field">
      <label for="a-pp">Rows</label>
      <select id="a-pp" name="per_page">
        <?php foreach ([10, 25, 50, 100] as $pp): ?>
          <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="filter-actions">
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/audit.php')) ?>">Clear filters</a>
    <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
  </div>
</form>

<?php if (empty($result['rows'])): ?>
  <div class="empty-state"><p class="muted">No audit events match your filters.</p></div>
<?php else: ?>
  <div class="table-scroll">
    <table class="data-table">
      <thead>
        <tr>
          <th><a href="<?= e($sortLink('created_at')) ?>">Timestamp</a></th>
          <th><a href="<?= e($sortLink('user_name')) ?>">User</a></th>
          <th><a href="<?= e($sortLink('action')) ?>">Action</a></th>
          <th>Details</th>
          <th><a href="<?= e($sortLink('ip')) ?>">IP</a></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result['rows'] as $row): ?>
          <tr>
            <td data-label="Timestamp" class="mono"><?= e(date('j M Y, g:i:s A', strtotime($row['created_at']))) ?></td>
            <td data-label="User"><?= e($row['user_name'] ?: 'Guest / System') ?></td>
            <td data-label="Action"><span class="badge badge-gold"><?= e($row['action']) ?></span></td>
            <td data-label="Details"><?= e($row['details']) ?></td>
            <td data-label="IP" class="mono"><?= e($row['ip']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($result['total_pages'] > 1): ?>
    <nav class="pagination" aria-label="Audit pages">
      <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
        <?php $pq = $_GET; $pq['page'] = $p; ?>
        <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
           href="<?= e(url('admin/audit.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
