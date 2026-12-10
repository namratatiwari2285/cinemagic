<?php
/**
 * Admin Reports:
 *   Part A: 8 ready-made report cards with date range, "Include cancelled" toggle, CSV & Print.
 *   Part B: Whitelist-driven Report Builder with dynamic rule rows (+ JS-off 3-row fallback).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$presetCatalog = [
    'sales_period'   => ['title' => '1. Sales by Period', 'desc' => 'Bookings, tickets, and revenue by day/week/month.'],
    'movie_revenue'  => ['title' => '2. Movie-wise Revenue', 'desc' => 'Tickets, revenue, and average occupancy per movie.'],
    'show_occupancy' => ['title' => '3. Show Occupancy', 'desc' => 'Sold vs capacity; highlights shows under 20%.'],
    'busiest_slots'  => ['title' => '4. Busiest Time Slots', 'desc' => 'Top-performing weekdays and show hours.'],
    'top_customers'  => ['title' => '5. Top Customers', 'desc' => 'Ranked by total spend and confirmed bookings.'],
    'cancellations'  => ['title' => '6. Cancellations', 'desc' => 'Who cancelled, when, and total refund value.'],
    'screen_util'    => ['title' => '7. Screen Utilisation', 'desc' => 'Hall seat utilisation percentage and revenue.'],
    'inactive_users' => ['title' => '8. Inactive Users', 'desc' => 'Users with no confirmed booking in the last N days.'],
];

$activePreset = isset($_GET['report']) ? (string)$_GET['report'] : '';
$rFrom = trim((string)($_GET['r_from'] ?? ''));
$rTo = trim((string)($_GET['r_to'] ?? ''));
$includeCancelled = isset($_GET['include_cancelled']) && $_GET['include_cancelled'] === '1';
$period = (string)($_GET['period'] ?? 'day');
$inactiveDays = max(1, min(3650, (int)($_GET['days'] ?? 30)));

$presetResult = null;
$presetError = '';
if ($activePreset !== '') {
    try {
        $def = qb_preset_report_query($activePreset, [
            'r_from'            => $rFrom,
            'r_to'              => $rTo,
            'include_cancelled' => $includeCancelled,
            'period'            => $period,
            'days'              => $inactiveDays,
        ]);
        $st = $pdo->prepare($def['sql']);
        $st->execute($def['params']);
        $presetResult = [
            'def'  => $def,
            'rows' => $st->fetchAll(),
        ];
    } catch (QueryBuilderException $ex) {
        http_response_code(400);
        $presetError = $ex->getMessage();
    }
}

// Part B: Custom Report Builder
$datasets = qb_datasets();
$builderDatasetKeys = ['users', 'bookings', 'shows', 'movies'];
$datasetKey = (string)($_GET['dataset'] ?? 'users');
if (!in_array($datasetKey, $builderDatasetKeys, true)) {
    http_response_code(400);
    render_error_page(400, 'Invalid Dataset', 'Invalid rule: unknown dataset.', true);
}
$dsDef = $datasets[$datasetKey];
$ops = qb_operators();

$rulesInput = [];
$builderError = '';
$builderResult = null;
$sortKey = (string)($_GET['sort'] ?? $dsDef['default_sort']);
$sortDir = (string)($_GET['dir'] ?? $dsDef['default_dir']);
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));
$runBuilder = isset($_GET['run_builder']) && $_GET['run_builder'] === '1';

try {
    $rulesInput = qb_rules_from_request($_GET);
    if ($runBuilder) {
        $builderResult = qb_execute($pdo, $datasetKey, $rulesInput, $sortKey, $sortDir, $perPage, $page);
    }
} catch (QueryBuilderException $ex) {
    http_response_code(400);
    $builderError = $ex->getMessage();
}

// Provide at least 3 static rule rows when no rules sent (JS-off fallback)
$displayRules = $rulesInput;
while (count($displayRules) < 3) {
    $firstField = array_key_first($dsDef['fields']);
    $displayRules[] = ['field' => $firstField, 'op' => 'contains', 'val' => '', 'val2' => ''];
}

$builderExportUrl = url('admin/export.php?' . http_build_query([
    'dataset'  => $datasetKey,
    'rules'    => $rulesInput,
    'sort'     => $builderResult['sort'] ?? $sortKey,
    'dir'      => $builderResult['dir'] ?? $sortDir,
]));

$presetExportUrl = $activePreset !== '' ? url('admin/export.php?' . http_build_query([
    'report'            => $activePreset,
    'r_from'            => $rFrom,
    'r_to'              => $rTo,
    'include_cancelled' => $includeCancelled ? '1' : '0',
    'period'            => $period,
    'days'              => $inactiveDays,
])) : '';

$pageTitle = 'Reports & Report Builder - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'reports';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head no-print">
  <div>
    <h1>Reports</h1>
    <p class="muted">Ready-made operational reports and custom whitelist-powered Report Builder.</p>
  </div>
</div>

<!-- PART A: READY-MADE REPORTS -->
<section aria-label="Ready-made reports">
  <h2 class="no-print">Ready-Made Reports</h2>
  <form method="get" action="<?= e(url('admin/reports.php')) ?>" class="filter-bar no-print">
    <input type="hidden" name="report" value="<?= e($activePreset ?: 'sales_period') ?>">
    <div class="filter-fields">
      <div class="field">
        <label for="r-from">Date From</label>
        <input type="date" id="r-from" name="r_from" value="<?= e($rFrom) ?>">
      </div>
      <div class="field">
        <label for="r-to">Date To</label>
        <input type="date" id="r-to" name="r_to" value="<?= e($rTo) ?>">
      </div>
      <div class="field">
        <label for="r-period">Sales Grouping</label>
        <select id="r-period" name="period">
          <option value="day" <?= $period === 'day' ? 'selected' : '' ?>>Day</option>
          <option value="week" <?= $period === 'week' ? 'selected' : '' ?>>Week</option>
          <option value="month" <?= $period === 'month' ? 'selected' : '' ?>>Month</option>
        </select>
      </div>
      <div class="field">
        <label for="r-days">Inactive Days (Report #8)</label>
        <input type="number" id="r-days" name="days" value="<?= (int)$inactiveDays ?>" min="1" max="3650">
      </div>
      <div class="field">
        <label for="r-canc">Include Cancelled</label>
        <select id="r-canc" name="include_cancelled">
          <option value="0" <?= !$includeCancelled ? 'selected' : '' ?>>No (Confirmed revenue only)</option>
          <option value="1" <?= $includeCancelled ? 'selected' : '' ?>>Yes (Include cancelled)</option>
        </select>
      </div>
    </div>
    <div class="filter-actions">
      <button type="submit" class="btn btn-primary btn-sm">Apply Options</button>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/reports.php')) ?>">Reset</a>
    </div>
  </form>

  <div class="reports-cards-grid no-print">
    <?php foreach ($presetCatalog as $rKey => $info): ?>
      <?php
        $cardUrl = url('admin/reports.php?' . http_build_query([
            'report'            => $rKey,
            'r_from'            => $rFrom,
            'r_to'              => $rTo,
            'include_cancelled' => $includeCancelled ? '1' : '0',
            'period'            => $period,
            'days'              => $inactiveDays,
        ]));
      ?>
      <article class="card" style="<?= $activePreset === $rKey ? 'border-color:var(--accent);' : '' ?>">
        <h3 style="margin-bottom:0.35rem;"><?= e($info['title']) ?></h3>
        <p class="muted" style="font-size:0.86rem; margin-top:0;"><?= e($info['desc']) ?></p>
        <a class="btn btn-sm <?= $activePreset === $rKey ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e($cardUrl) ?>">Run Report</a>
      </article>
    <?php endforeach; ?>
  </div>

  <?php if ($presetError !== ''): ?>
    <div class="flash flash-danger" role="alert"><?= e($presetError) ?></div>
  <?php endif; ?>

  <?php if ($presetResult !== null): ?>
    <section class="card" style="margin-bottom: 1.5rem;">
      <div class="page-head" style="margin-bottom: 0.75rem;">
        <div>
          <h2 style="margin:0;"><?= e($presetResult['def']['title']) ?></h2>
          <p class="muted" style="margin:0;"><?= count($presetResult['rows']) ?> row(s)</p>
        </div>
        <div class="actions-row no-print">
          <a class="btn btn-ghost btn-sm" href="<?= e($presetExportUrl) ?>">Export CSV</a>
          <button type="button" class="btn btn-ghost btn-sm" data-print>Print</button>
        </div>
      </div>

      <?php if (empty($presetResult['rows'])): ?>
        <div class="empty-state"><p class="muted">No data found for this report and date range.</p></div>
      <?php else: ?>
        <div class="table-scroll">
          <table class="data-table">
            <thead>
              <tr>
                <?php foreach ($presetResult['def']['columns'] as $colLabel): ?>
                  <th><?= e($colLabel) ?></th>
                <?php endforeach; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($presetResult['rows'] as $row): ?>
                <?php $lowOcc = ($activePreset === 'show_occupancy' && isset($row['occupancy_pct']) && (float)$row['occupancy_pct'] < 20); ?>
                <tr>
                  <?php foreach ($presetResult['def']['columns'] as $colKey => $colLabel): ?>
                    <?php
                      $val = $row[$colKey] ?? '';
                      $isMoney = in_array($colKey, $presetResult['def']['money_cols'], true);
                      $display = $isMoney ? money((float)$val) : (string)($val === null || $val === '' ? '—' : $val);
                    ?>
                    <td data-label="<?= e($colLabel) ?>" class="<?= $isMoney ? 'mono' : '' ?>">
                      <?php if ($colKey === 'occupancy_pct' && $lowOcc): ?>
                        <span class="badge badge-danger"><?= e($display) ?>% (Low)</span>
                      <?php elseif ($colKey === 'occupancy_pct' || $colKey === 'util_pct' || $colKey === 'avg_occ'): ?>
                        <span class="mono"><?= e($display) ?>%</span>
                      <?php else: ?>
                        <?= e($display) ?>
                      <?php endif; ?>
                    </td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</section>

<!-- PART B: CUSTOM REPORT BUILDER -->
<section class="card" aria-label="Custom Report Builder">
  <div class="page-head" style="margin-bottom: 0.75rem;">
    <div>
      <h2 style="margin:0;">Custom Report Builder</h2>
      <p class="muted" style="margin:0;">Combine multiple AND rules across whitelisted fields safely.</p>
    </div>
  </div>

  <?php if ($builderError !== ''): ?>
    <div class="flash flash-danger" role="alert"><?= e($builderError) ?></div>
  <?php endif; ?>
  <?php if ($builderResult): ?>
    <?php foreach ($builderResult['notices'] as $notice): ?>
      <div class="flash flash-warn" role="status"><?= e($notice) ?></div>
    <?php endforeach; ?>
  <?php endif; ?>

  <form method="get" action="<?= e(url('admin/reports.php')) ?>" id="report-builder-form" class="no-print">
    <input type="hidden" name="run_builder" value="1">
    <div class="filter-fields" style="margin-bottom: 0.9rem;">
      <div class="field">
        <label for="rb-dataset">Data Set</label>
        <select id="rb-dataset" name="dataset">
          <?php foreach ($builderDatasetKeys as $dk): ?>
            <option value="<?= e($dk) ?>" <?= $datasetKey === $dk ? 'selected' : '' ?>><?= e($datasets[$dk]['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="rb-sort">Sort By</label>
        <select id="rb-sort" name="sort">
          <?php foreach ($dsDef['fields'] as $fk => $fDef): ?>
            <option value="<?= e($fk) ?>" <?= $sortKey === $fk ? 'selected' : '' ?>><?= e($fDef['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="rb-dir">Direction</label>
        <select id="rb-dir" name="dir">
          <option value="DESC" <?= strtoupper($sortDir) === 'DESC' ? 'selected' : '' ?>>Descending</option>
          <option value="ASC" <?= strtoupper($sortDir) === 'ASC' ? 'selected' : '' ?>>Ascending</option>
        </select>
      </div>
      <div class="field">
        <label for="rb-pp">Rows Per Page</label>
        <select id="rb-pp" name="per_page">
          <?php foreach ([10, 25, 50, 100] as $pp): ?>
            <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div id="rules-container">
      <?php foreach ($displayRules as $idx => $rule): ?>
        <div class="rule-row">
          <select class="rb-field" name="rules[<?= (int)$idx ?>][field]" data-name="field" aria-label="Rule field">
            <?php foreach ($dsDef['fields'] as $fk => $fDef): ?>
              <option value="<?= e($fk) ?>" data-type="<?= e($fDef['type']) ?>" <?= ($rule['field'] ?? '') === $fk ? 'selected' : '' ?>>
                <?= e($fDef['label']) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <select class="rb-op" name="rules[<?= (int)$idx ?>][op]" data-name="op" aria-label="Rule operator">
            <?php foreach ($ops as $ok => $oDef): ?>
              <option value="<?= e($ok) ?>" data-types="<?= e(implode(',', $oDef['types'])) ?>" <?= ($rule['op'] ?? '') === $ok ? 'selected' : '' ?>>
                <?= e($oDef['label']) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <input type="text" class="rb-val1" name="rules[<?= (int)$idx ?>][val]" data-name="val"
                 value="<?= e($rule['val'] ?? '') ?>" placeholder="Value (empty = ignored)" aria-label="Rule value">

          <input type="text" class="rb-val2" name="rules[<?= (int)$idx ?>][val2]" data-name="val2"
                 value="<?= e($rule['val2'] ?? '') ?>" placeholder="And (for between)" aria-label="Rule upper value">

          <button type="button" class="btn btn-ghost btn-sm rb-remove-rule" aria-label="Remove rule">&times;</button>
        </div>
      <?php endforeach; ?>
    </div>

    <template id="rule-row-template">
      <div class="rule-row">
        <select class="rb-field" data-name="field" aria-label="Rule field">
          <?php foreach ($dsDef['fields'] as $fk => $fDef): ?>
            <option value="<?= e($fk) ?>" data-type="<?= e($fDef['type']) ?>"><?= e($fDef['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <select class="rb-op" data-name="op" aria-label="Rule operator">
          <?php foreach ($ops as $ok => $oDef): ?>
            <option value="<?= e($ok) ?>" data-types="<?= e(implode(',', $oDef['types'])) ?>"><?= e($oDef['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" class="rb-val1" data-name="val" value="" placeholder="Value (empty = ignored)" aria-label="Rule value">
        <input type="text" class="rb-val2" data-name="val2" value="" placeholder="And (for between)" aria-label="Rule upper value">
        <button type="button" class="btn btn-ghost btn-sm rb-remove-rule" aria-label="Remove rule">&times;</button>
      </div>
    </template>

    <div class="filter-actions" style="margin-top: 0.75rem;">
      <button type="button" class="btn btn-ghost btn-sm" id="add-rule-btn">+ Add rule</button>
      <button type="submit" class="btn btn-primary btn-sm">Run Builder</button>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/reports.php?dataset=' . rawurlencode($datasetKey))) ?>">Clear</a>
      <?php if ($builderResult !== null): ?>
        <a class="btn btn-ghost btn-sm" href="<?= e($builderExportUrl) ?>">Export CSV</a>
        <button type="button" class="btn btn-ghost btn-sm" data-print>Print</button>
      <?php endif; ?>
    </div>
  </form>

  <?php if ($builderResult !== null): ?>
    <div style="margin-top: 1.25rem;">
      <p class="muted"><?= (int)$builderResult['total'] ?> matching row(s) in <?= e($dsDef['label']) ?></p>
      <?php if (empty($builderResult['rows'])): ?>
        <div class="empty-state"><p class="muted">Zero results matched your rules.</p></div>
      <?php else: ?>
        <?php $cols = $dsDef['export_columns']; ?>
        <div class="table-scroll">
          <table class="data-table">
            <thead>
              <tr>
                <?php foreach ($cols as $cLabel): ?>
                  <th><?= e($cLabel) ?></th>
                <?php endforeach; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($builderResult['rows'] as $row): ?>
                <tr>
                  <?php foreach ($cols as $cKey => $cLabel): ?>
                    <?php
                      $val = $row[$cKey] ?? '';
                      $display = in_array($cKey, ['total_spent', 'total_amount', 'revenue', 'price'], true)
                          ? money((float)$val)
                          : (string)($val === null || $val === '' ? '—' : $val);
                    ?>
                    <td data-label="<?= e($cLabel) ?>"><?= e($display) ?></td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <?php if ($builderResult['total_pages'] > 1): ?>
          <nav class="pagination no-print" aria-label="Report builder pages">
            <?php for ($p = 1; $p <= $builderResult['total_pages']; $p++): ?>
              <?php $pq = $_GET; $pq['page'] = $p; ?>
              <a class="chip <?= $p === $builderResult['page'] ? 'active' : '' ?>"
                 href="<?= e(url('admin/reports.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
            <?php endfor; ?>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
