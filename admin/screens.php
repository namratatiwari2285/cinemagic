<?php
/**
 * Admin Screens (Halls) management: add/edit rows x seats x aisle,
 * blocks dimension changes when future active shows have confirmed bookings, live mini grid preview.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$fieldErrors = [];
$form = [
    'id'            => 0,
    'name'          => '',
    'total_rows'    => '8',
    'seats_per_row' => '12',
    'aisle_after'   => '6',
];
$sizeLocked = false;

$hasFutureConfirmed = static function (PDO $pdo, int $screenId): bool {
    $st = $pdo->prepare("
        SELECT COUNT(*)
        FROM bookings b
        INNER JOIN shows s ON s.id = b.show_id
        WHERE s.screen_id = ?
          AND s.is_active = 1
          AND s.show_time > NOW()
          AND b.status = 'confirmed'
    ");
    $st->execute([$screenId]);
    return (int)$st->fetchColumn() > 0;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $editId = (int)($_POST['id'] ?? 0);
    $form['id'] = $editId;
    $form['name'] = trim((string)($_POST['name'] ?? ''));
    $form['total_rows'] = trim((string)($_POST['total_rows'] ?? ''));
    $form['seats_per_row'] = trim((string)($_POST['seats_per_row'] ?? ''));
    $form['aisle_after'] = trim((string)($_POST['aisle_after'] ?? ''));

    $existing = null;
    if ($editId > 0) {
        $ex = $pdo->prepare('SELECT * FROM screens WHERE id = ? LIMIT 1');
        $ex->execute([$editId]);
        $existing = $ex->fetch();
        if (!$existing) {
            flash('Screen not found.', 'danger');
            redirect(url('admin/screens.php'));
        }
        $sizeLocked = $hasFutureConfirmed($pdo, $editId);
        if ($sizeLocked) {
            $form['total_rows'] = (string)$existing['total_rows'];
            $form['seats_per_row'] = (string)$existing['seats_per_row'];
            $form['aisle_after'] = (string)($existing['aisle_after'] ?? '');
        }
    }

    $nameLen = mb_strlen($form['name'], 'UTF-8');
    if ($nameLen < 1 || $nameLen > 40) {
        $fieldErrors['name'] = 'Screen name is required (1–40 characters).';
    }

    if (!$sizeLocked) {
        if ($form['total_rows'] === '' || !ctype_digit($form['total_rows']) || (int)$form['total_rows'] < 1 || (int)$form['total_rows'] > 26) {
            $fieldErrors['total_rows'] = 'Rows must be between 1 and 26.';
        }
        if ($form['seats_per_row'] === '' || !ctype_digit($form['seats_per_row']) || (int)$form['seats_per_row'] < 1 || (int)$form['seats_per_row'] > 30) {
            $fieldErrors['seats_per_row'] = 'Seats per row must be between 1 and 30.';
        }
        if ($form['aisle_after'] !== '') {
            $maxCols = ctype_digit($form['seats_per_row']) ? (int)$form['seats_per_row'] : 30;
            if (!ctype_digit($form['aisle_after']) || (int)$form['aisle_after'] < 1 || (int)$form['aisle_after'] >= $maxCols) {
                $fieldErrors['aisle_after'] = 'Aisle after must be between 1 and (seats per row - 1), or blank.';
            }
        }
    }

    if (empty($fieldErrors)) {
        $rowsVal = (int)$form['total_rows'];
        $colsVal = (int)$form['seats_per_row'];
        $aisleVal = $form['aisle_after'] !== '' ? (int)$form['aisle_after'] : null;

        if ($editId > 0) {
            if ($sizeLocked) {
                $pdo->prepare('UPDATE screens SET name = ? WHERE id = ?')->execute([$form['name'], $editId]);
                audit('screen_update', "Renamed locked screen #$editId to {$form['name']}");
                flash('Screen name updated (layout locked because future active shows have confirmed bookings).', 'ok');
            } else {
                $pdo->prepare('UPDATE screens SET name = ?, total_rows = ?, seats_per_row = ?, aisle_after = ? WHERE id = ?')
                    ->execute([$form['name'], $rowsVal, $colsVal, $aisleVal, $editId]);
                audit('screen_update', "Updated screen #$editId ({$form['name']}, {$rowsVal}x{$colsVal})");
                flash('Screen updated.', 'ok');
            }
        } else {
            $pdo->prepare('INSERT INTO screens (name, total_rows, seats_per_row, aisle_after) VALUES (?, ?, ?, ?)')
                ->execute([$form['name'], $rowsVal, $colsVal, $aisleVal]);
            $newId = (int)$pdo->lastInsertId();
            audit('screen_create', "Created screen #$newId ({$form['name']}, {$rowsVal}x{$colsVal})");
            flash('Screen added.', 'ok');
        }
        redirect(url('admin/screens.php'));
    }
}

$editParam = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
if ($editParam && $editParam > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $st = $pdo->prepare('SELECT * FROM screens WHERE id = ? LIMIT 1');
    $st->execute([$editParam]);
    $row = $st->fetch();
    if ($row) {
        $form = [
            'id'            => (int)$row['id'],
            'name'          => $row['name'],
            'total_rows'    => (string)$row['total_rows'],
            'seats_per_row' => (string)$row['seats_per_row'],
            'aisle_after'   => (string)($row['aisle_after'] ?? ''),
        ];
        $sizeLocked = $hasFutureConfirmed($pdo, $editParam);
    }
}

// Filter bar
$qOp = (string)($_GET['q_op'] ?? 'contains');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'contains';
}
$qVal = trim((string)($_GET['q_val'] ?? ''));
$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => 'name', 'op' => $qOp, 'val' => $qVal];
}

$sort = (string)($_GET['sort'] ?? 'id');
$dir = (string)($_GET['dir'] ?? 'ASC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'id', 'dir' => 'ASC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'screens', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'screens',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/screens.php?' . http_build_query($q));
};

$pageTitle = 'Screens - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'screens';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Screens &amp; Halls</h1>
    <p class="muted"><?= (int)$result['total'] ?> screen<?= (int)$result['total'] === 1 ? '' : 's' ?> matched</p>
  </div>
</div>

<?php if ($qbError !== ''): ?>
  <div class="flash flash-danger" role="alert"><?= e($qbError) ?></div>
<?php endif; ?>

<div class="admin-two-col">
  <section>
    <form method="get" action="<?= e(url('admin/screens.php')) ?>" class="filter-bar">
      <div class="filter-fields">
        <div class="field">
          <label for="sc-qop">Name Match</label>
          <select id="sc-qop" name="q_op">
            <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
            <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
            <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
            <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
            <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
          </select>
        </div>
        <div class="field">
          <label for="sc-qval">Screen Name</label>
          <input type="text" id="sc-qval" name="q_val" value="<?= e($qVal) ?>" placeholder="Search...">
        </div>
        <div class="field">
          <label for="sc-pp">Rows</label>
          <select id="sc-pp" name="per_page">
            <?php foreach ([10, 25, 50, 100] as $pp): ?>
              <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="filter-actions">
        <button type="submit" class="btn btn-primary btn-sm">Search</button>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/screens.php')) ?>">Clear filters</a>
        <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
      </div>
    </form>

    <?php if (empty($result['rows'])): ?>
      <div class="empty-state"><p class="muted">No screens match your filters.</p></div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr>
              <th><a href="<?= e($sortLink('name')) ?>">Screen</a></th>
              <th><a href="<?= e($sortLink('total_rows')) ?>">Layout</a></th>
              <th>Aisle After</th>
              <th><a href="<?= e($sortLink('capacity')) ?>">Capacity</a></th>
              <th>Upcoming Shows</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($result['rows'] as $sc): ?>
              <tr>
                <td data-label="Screen"><strong><?= e($sc['name']) ?></strong></td>
                <td data-label="Layout" class="mono"><?= (int)$sc['total_rows'] ?> rows &times; <?= (int)$sc['seats_per_row'] ?> seats</td>
                <td data-label="Aisle After" class="mono"><?= $sc['aisle_after'] !== null ? 'Seat ' . (int)$sc['aisle_after'] : 'None' ?></td>
                <td data-label="Capacity" class="mono"><?= (int)$sc['capacity'] ?></td>
                <td data-label="Upcoming Shows" class="mono"><?= (int)$sc['upcoming_shows'] ?></td>
                <td data-label="Actions">
                  <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/screens.php?edit=' . (int)$sc['id'])) ?>">Edit</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($result['total_pages'] > 1): ?>
        <nav class="pagination" aria-label="Screens pages">
          <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
            <?php $pq = $_GET; $pq['page'] = $p; ?>
            <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
               href="<?= e(url('admin/screens.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
          <?php endfor; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <aside class="card">
    <h2><?= $form['id'] > 0 ? 'Edit Screen #' . (int)$form['id'] : 'Add Screen' ?></h2>
    <?php if ($sizeLocked): ?>
      <div class="flash flash-warn" role="status" style="margin-bottom: 0.75rem;">
        Rows, seats per row, and aisle are locked because future active shows on this screen have confirmed bookings.
      </div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('admin/screens.php')) ?>" class="form-grid" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <div class="field <?= !empty($fieldErrors['name']) ? 'has-error' : '' ?>">
        <label for="sc-name">Screen Name *</label>
        <input type="text" id="sc-name" name="name" value="<?= e($form['name']) ?>" required maxlength="40" placeholder="Audi 4 · Dolby">
        <div class="field-error"><?= e($fieldErrors['name'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['total_rows']) ? 'has-error' : '' ?>">
        <label for="sc-rows">Total Rows (1&ndash;26) *</label>
        <input type="number" id="sc-rows" name="total_rows" value="<?= e($form['total_rows']) ?>" min="1" max="26" <?= $sizeLocked ? 'disabled' : '' ?> required>
        <div class="field-error"><?= e($fieldErrors['total_rows'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['seats_per_row']) ? 'has-error' : '' ?>">
        <label for="sc-cols">Seats per Row (1&ndash;30) *</label>
        <input type="number" id="sc-cols" name="seats_per_row" value="<?= e($form['seats_per_row']) ?>" min="1" max="30" <?= $sizeLocked ? 'disabled' : '' ?> required>
        <div class="field-error"><?= e($fieldErrors['seats_per_row'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['aisle_after']) ? 'has-error' : '' ?>">
        <label for="sc-aisle">Aisle After Seat # (optional)</label>
        <input type="number" id="sc-aisle" name="aisle_after" value="<?= e($form['aisle_after']) ?>" min="1" max="29" <?= $sizeLocked ? 'disabled' : '' ?> placeholder="Leave blank for no aisle">
        <div class="field-error"><?= e($fieldErrors['aisle_after'] ?? '') ?></div>
      </div>

      <div>
        <div class="muted" style="font-size: 0.82rem; margin-bottom: 0.4rem;">
          Live Grid Preview (<span id="preview-cap" class="mono">0</span> seats)
        </div>
        <div id="screen-mini-preview" style="overflow-x:auto; padding:0.65rem; background:var(--bg); border:1px solid var(--border); border-radius:8px;"></div>
      </div>

      <div class="actions-row">
        <button type="submit" class="btn btn-primary"><?= $form['id'] > 0 ? 'Save Screen' : 'Add Screen' ?></button>
        <?php if ($form['id'] > 0): ?>
          <a class="btn btn-ghost" href="<?= e(url('admin/screens.php')) ?>">Cancel Edit</a>
        <?php endif; ?>
      </div>
    </form>
  </aside>
</div>

<script>
  (function () {
    var rEl = document.getElementById('sc-rows');
    var cEl = document.getElementById('sc-cols');
    var aEl = document.getElementById('sc-aisle');
    var box = document.getElementById('screen-mini-preview');
    var cap = document.getElementById('preview-cap');
    if (!rEl || !cEl || !box) return;

    function renderPreview() {
      var rows = Math.max(1, Math.min(26, parseInt(rEl.value || '1', 10) || 1));
      var cols = Math.max(1, Math.min(30, parseInt(cEl.value || '1', 10) || 1));
      var aisle = parseInt(aEl ? aEl.value : '', 10) || 0;
      if (cap) cap.textContent = String(rows * cols);

      var html = '<div style="display:inline-grid; gap:3px;">';
      for (var r = 0; r < rows; r++) {
        html += '<div style="display:flex; align-items:center; gap:3px;">';
        html += '<span style="width:14px; font-size:9px; color:#9a9aa8; font-family:monospace;">' + String.fromCharCode(65 + r) + '</span>';
        for (var c = 1; c <= cols; c++) {
          html += '<span style="width:10px; height:10px; border-radius:2px; background:#2e2e3d; border:1px solid #595970; display:inline-block;"></span>';
          if (aisle > 0 && c === aisle && c < cols) {
            html += '<span style="width:8px; display:inline-block;"></span>';
          }
        }
        html += '</div>';
      }
      html += '</div>';
      box.innerHTML = html;
    }

    [rEl, cEl, aEl].forEach(function (el) {
      if (el) el.addEventListener('input', renderPreview);
    });
    renderPreview();
  })();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
