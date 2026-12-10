<?php
/**
 * Admin Shows management: schedule, edit (with booking lock), overlap check, cancel show, CSV export.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$fieldErrors = [];
$form = [
    'id'        => 0,
    'movie_id'  => '',
    'screen_id' => '',
    'show_time' => date('Y-m-d\TH:i', strtotime('+1 day 18:00')),
    'price'     => '280.00',
];
$editLocked = false;

$allMovies = $pdo->query('SELECT id, title, duration_min, is_active FROM movies ORDER BY is_active DESC, title ASC')->fetchAll();
$allScreens = $pdo->query('SELECT id, name, total_rows, seats_per_row FROM screens ORDER BY id ASC')->fetchAll();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel') {
        $sid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($sid && $sid > 0) {
            try {
                $pdo->beginTransaction();
                $sStmt = $pdo->prepare('SELECT id, is_active FROM shows WHERE id = ? FOR UPDATE');
                $sStmt->execute([$sid]);
                $sh = $sStmt->fetch();
                if ($sh && (int)$sh['is_active'] === 1) {
                    $pdo->prepare('UPDATE shows SET is_active = 0 WHERE id = ?')->execute([$sid]);
                    $cUpd = $pdo->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = ? WHERE show_id = ? AND status = 'confirmed'");
                    $cUpd->execute([(int)$admin['id'], $sid]);
                    $cancelledCount = $cUpd->rowCount();

                    $pdo->prepare('
                        UPDATE booking_seats bs
                        INNER JOIN bookings b ON b.id = bs.booking_id
                        SET bs.active = NULL
                        WHERE b.show_id = ? AND bs.active = 1
                    ')->execute([$sid]);

                    $pdo->commit();
                    audit('show_cancel', "Cancelled show #$sid ($cancelledCount booking(s) cancelled)");
                    flash("Show #$sid cancelled ($cancelledCount confirmed booking(s) refunded/freed).", 'ok');
                } else {
                    $pdo->rollBack();
                    flash('Show is already inactive or missing.', 'warn');
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[CinePass Cancel Show] ' . $ex->getMessage());
                flash('Failed to cancel show.', 'danger');
            }
        }
        redirect(url('admin/shows.php'));
    }

    if ($action === 'save') {
        $editId = (int)($_POST['id'] ?? 0);
        $form['id'] = $editId;
        $form['movie_id'] = trim((string)($_POST['movie_id'] ?? ''));
        $form['screen_id'] = trim((string)($_POST['screen_id'] ?? ''));
        $form['show_time'] = trim((string)($_POST['show_time'] ?? ''));
        $form['price'] = trim((string)($_POST['price'] ?? ''));

        $existingShow = null;
        $confirmedCount = 0;
        if ($editId > 0) {
            $exStmt = $pdo->prepare('SELECT * FROM shows WHERE id = ? LIMIT 1');
            $exStmt->execute([$editId]);
            $existingShow = $exStmt->fetch();
            if (!$existingShow) {
                flash('Show not found.', 'danger');
                redirect(url('admin/shows.php'));
            }
            $cStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE show_id = ? AND status = 'confirmed'");
            $cStmt->execute([$editId]);
            $confirmedCount = (int)$cStmt->fetchColumn();
            if ($confirmedCount > 0) {
                $editLocked = true;
                // Lock movie, screen, and show_time to existing DB values
                $form['movie_id'] = (string)$existingShow['movie_id'];
                $form['screen_id'] = (string)$existingShow['screen_id'];
                $form['show_time'] = date('Y-m-d\TH:i', strtotime($existingShow['show_time']));
            }
        }

        if (!is_numeric($form['price']) || (float)$form['price'] <= 0 || (float)$form['price'] > 5000) {
            $fieldErrors['price'] = 'Price must be greater than 0 and at most 5000.';
        }

        $movieRow = null;
        $sqlShowTime = null;

        if (!$editLocked) {
            $mid = filter_var($form['movie_id'], FILTER_VALIDATE_INT);
            if (!$mid || $mid <= 0) {
                $fieldErrors['movie_id'] = 'Select an active movie.';
            } else {
                $mStmt = $pdo->prepare('SELECT id, duration_min, is_active FROM movies WHERE id = ? LIMIT 1');
                $mStmt->execute([$mid]);
                $movieRow = $mStmt->fetch();
                if (!$movieRow || (int)$movieRow['is_active'] !== 1) {
                    $fieldErrors['movie_id'] = 'Selected movie must exist and be active.';
                }
            }

            $scId = filter_var($form['screen_id'], FILTER_VALIDATE_INT);
            if (!$scId || $scId <= 0) {
                $fieldErrors['screen_id'] = 'Select a screen.';
            } else {
                $scStmt = $pdo->prepare('SELECT id FROM screens WHERE id = ? LIMIT 1');
                $scStmt->execute([$scId]);
                if (!$scStmt->fetch()) {
                    $fieldErrors['screen_id'] = 'Selected screen does not exist.';
                }
            }

            $dt = DateTime::createFromFormat('Y-m-d\TH:i', $form['show_time'])
                ?: DateTime::createFromFormat('Y-m-d H:i:s', $form['show_time'])
                ?: DateTime::createFromFormat('Y-m-d H:i', $form['show_time']);
            if (!$dt) {
                $fieldErrors['show_time'] = 'Enter a valid date and time.';
            } else {
                $sqlShowTime = $dt->format('Y-m-d H:i:s');
                if ($dt->getTimestamp() <= time()) {
                    $fieldErrors['show_time'] = 'Showtime must be in the future.';
                }
            }

            // Overlap check on same screen including SHOW_GAP_MINUTES cleaning buffer
            if (empty($fieldErrors) && $movieRow && $sqlShowTime) {
                $newEndTs = strtotime($sqlShowTime) + (((int)$movieRow['duration_min'] + SHOW_GAP_MINUTES) * 60);
                $newEndSql = date('Y-m-d H:i:s', $newEndTs);

                $ovStmt = $pdo->prepare('
                    SELECT s.id, s.show_time, m.title, m.duration_min
                    FROM shows s
                    INNER JOIN movies m ON m.id = s.movie_id
                    WHERE s.screen_id = ?
                      AND s.is_active = 1
                      AND s.id <> ?
                      AND s.show_time < ?
                      AND DATE_ADD(s.show_time, INTERVAL (m.duration_min + ?) MINUTE) > ?
                    LIMIT 1
                ');
                $ovStmt->execute([(int)$form['screen_id'], $editId, $newEndSql, SHOW_GAP_MINUTES, $sqlShowTime]);
                $conflict = $ovStmt->fetch();
                if ($conflict) {
                    $fieldErrors['show_time'] = 'Overlaps with "' . $conflict['title'] . '" at ' . date('j M g:i A', strtotime($conflict['show_time'])) . ' (includes ' . SHOW_GAP_MINUTES . ' min cleaning gap).';
                }
            }
        }

        if (empty($fieldErrors)) {
            $priceVal = round((float)$form['price'], 2);
            if ($editId > 0) {
                if ($editLocked) {
                    $pdo->prepare('UPDATE shows SET price = ? WHERE id = ?')->execute([$priceVal, $editId]);
                    audit('show_update_price', "Updated price to $priceVal for locked show #$editId");
                    flash('Show price updated for future bookings (time & screen locked due to existing bookings).', 'ok');
                } else {
                    $pdo->prepare('UPDATE shows SET movie_id = ?, screen_id = ?, show_time = ?, price = ? WHERE id = ?')
                        ->execute([(int)$form['movie_id'], (int)$form['screen_id'], $sqlShowTime, $priceVal, $editId]);
                    audit('show_update', "Updated show #$editId");
                    flash('Show updated.', 'ok');
                }
            } else {
                $pdo->prepare('INSERT INTO shows (movie_id, screen_id, show_time, price, is_active) VALUES (?, ?, ?, ?, 1)')
                    ->execute([(int)$form['movie_id'], (int)$form['screen_id'], $sqlShowTime, $priceVal]);
                $newId = (int)$pdo->lastInsertId();
                audit('show_create', "Scheduled show #$newId at $sqlShowTime");
                flash('Show scheduled.', 'ok');
            }
            redirect(url('admin/shows.php'));
        }
    }
}

$editParam = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
if ($editParam && $editParam > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $eStmt = $pdo->prepare('SELECT * FROM shows WHERE id = ? LIMIT 1');
    $eStmt->execute([$editParam]);
    $row = $eStmt->fetch();
    if ($row) {
        $form = [
            'id'        => (int)$row['id'],
            'movie_id'  => (string)$row['movie_id'],
            'screen_id' => (string)$row['screen_id'],
            'show_time' => date('Y-m-d\TH:i', strtotime($row['show_time'])),
            'price'     => number_format((float)$row['price'], 2, '.', ''),
        ];
        $cStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE show_id = ? AND status = 'confirmed'");
        $cStmt->execute([$editParam]);
        $editLocked = (int)$cStmt->fetchColumn() > 0;
    }
}

// Filters
$fMovie = trim((string)($_GET['movie_id'] ?? ''));
$fScreen = trim((string)($_GET['screen_id'] ?? ''));
$fStatus = (string)($_GET['status'] ?? '');
$fFrom = trim((string)($_GET['from'] ?? ''));
$fTo = trim((string)($_GET['to'] ?? ''));
$qVal = trim((string)($_GET['q_val'] ?? ''));
$qOp = (string)($_GET['q_op'] ?? 'contains');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'contains';
}

$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => 'movie_title', 'op' => $qOp, 'val' => $qVal];
}
if ($fMovie !== '' && ctype_digit($fMovie)) {
    $rules[] = ['field' => 'movie_id', 'op' => 'eq', 'val' => $fMovie];
}
if ($fScreen !== '' && ctype_digit($fScreen)) {
    $rules[] = ['field' => 'screen_id', 'op' => 'eq', 'val' => $fScreen];
}
if ($fStatus === '0' || $fStatus === '1') {
    $rules[] = ['field' => 'is_active', 'op' => 'eq', 'val' => $fStatus];
}
if ($fFrom !== '' || $fTo !== '') {
    $rules[] = ['field' => 'show_time', 'op' => 'between', 'val' => $fFrom, 'val2' => $fTo];
}

$sort = (string)($_GET['sort'] ?? 'show_time');
$dir = (string)($_GET['dir'] ?? 'DESC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'show_time', 'dir' => 'DESC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'shows', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

// Confirmed bookings count per show (for cancel warning)
$bCounts = [];
foreach ($pdo->query("SELECT show_id, COUNT(*) AS cnt FROM bookings WHERE status = 'confirmed' GROUP BY show_id")->fetchAll() as $bc) {
    $bCounts[(int)$bc['show_id']] = (int)$bc['cnt'];
}

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'shows',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/shows.php?' . http_build_query($q));
};

$pageTitle = 'Shows - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'shows';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Shows</h1>
    <p class="muted"><?= (int)$result['total'] ?> show<?= (int)$result['total'] === 1 ? '' : 's' ?> matched</p>
  </div>
</div>

<?php if ($qbError !== ''): ?>
  <div class="flash flash-danger" role="alert"><?= e($qbError) ?></div>
<?php endif; ?>
<?php foreach ($result['notices'] as $notice): ?>
  <div class="flash flash-warn" role="status"><?= e($notice) ?></div>
<?php endforeach; ?>

<div class="admin-two-col">
  <section>
    <form method="get" action="<?= e(url('admin/shows.php')) ?>" class="filter-bar">
      <div class="filter-fields">
        <div class="field">
          <label for="s-qop">Movie Match</label>
          <select id="s-qop" name="q_op">
            <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
            <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
            <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
            <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
            <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
          </select>
        </div>
        <div class="field">
          <label for="s-qval">Movie Search</label>
          <input type="text" id="s-qval" name="q_val" value="<?= e($qVal) ?>" placeholder="Title...">
        </div>
        <div class="field">
          <label for="s-movie">Movie</label>
          <select id="s-movie" name="movie_id">
            <option value="">All movies</option>
            <?php foreach ($allMovies as $mv): ?>
              <option value="<?= (int)$mv['id'] ?>" <?= $fMovie === (string)$mv['id'] ? 'selected' : '' ?>>
                <?= e($mv['title']) ?><?= (int)$mv['is_active'] === 0 ? ' (Inactive)' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="s-screen">Screen</label>
          <select id="s-screen" name="screen_id">
            <option value="">All screens</option>
            <?php foreach ($allScreens as $sc): ?>
              <option value="<?= (int)$sc['id'] ?>" <?= $fScreen === (string)$sc['id'] ? 'selected' : '' ?>><?= e($sc['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="s-status">Status</label>
          <select id="s-status" name="status">
            <option value="">Any</option>
            <option value="1" <?= $fStatus === '1' ? 'selected' : '' ?>>Active</option>
            <option value="0" <?= $fStatus === '0' ? 'selected' : '' ?>>Cancelled</option>
          </select>
        </div>
        <div class="field">
          <label for="s-from">Show From</label>
          <input type="date" id="s-from" name="from" value="<?= e($fFrom) ?>">
        </div>
        <div class="field">
          <label for="s-to">Show To</label>
          <input type="date" id="s-to" name="to" value="<?= e($fTo) ?>">
        </div>
        <div class="field">
          <label for="s-pp">Rows</label>
          <select id="s-pp" name="per_page">
            <?php foreach ([10, 25, 50, 100] as $pp): ?>
              <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="filter-actions">
        <button type="submit" class="btn btn-primary btn-sm">Search</button>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/shows.php')) ?>">Clear filters</a>
        <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
      </div>
    </form>

    <?php if (empty($result['rows'])): ?>
      <div class="empty-state"><p class="muted">No shows match your filters.</p></div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr>
              <th><a href="<?= e($sortLink('movie_title')) ?>">Movie</a></th>
              <th><a href="<?= e($sortLink('screen_name')) ?>">Screen</a></th>
              <th><a href="<?= e($sortLink('show_time')) ?>">Time</a></th>
              <th><a href="<?= e($sortLink('price')) ?>">Price</a></th>
              <th><a href="<?= e($sortLink('sold_seats')) ?>">Sold / Cap</a></th>
              <th><a href="<?= e($sortLink('occupancy_pct')) ?>">Occ %</a></th>
              <th><a href="<?= e($sortLink('revenue')) ?>">Revenue</a></th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($result['rows'] as $s): ?>
              <?php
                $sid = (int)$s['id'];
                $isAct = (int)$s['is_active'] === 1;
                $confCnt = $bCounts[$sid] ?? 0;
              ?>
              <tr>
                <td data-label="Movie"><strong><?= e($s['movie_title']) ?></strong></td>
                <td data-label="Screen"><?= e($s['screen_name']) ?></td>
                <td data-label="Time" class="mono"><?= e(date('j M Y, g:i A', strtotime($s['show_time']))) ?></td>
                <td data-label="Price" class="mono"><?= e(money($s['price'])) ?></td>
                <td data-label="Sold / Cap" class="mono"><?= (int)$s['sold_seats'] ?> / <?= (int)$s['capacity'] ?></td>
                <td data-label="Occ %" class="mono"><?= e($s['occupancy_pct']) ?>%</td>
                <td data-label="Revenue" class="mono"><?= e(money($s['revenue'])) ?></td>
                <td data-label="Status">
                  <span class="badge <?= $isAct ? 'badge-ok' : 'badge-danger' ?>"><?= $isAct ? 'Active' : 'Cancelled' ?></span>
                </td>
                <td data-label="Actions">
                  <div class="actions-row">
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/shows.php?edit=' . $sid)) ?>">Edit</a>
                    <?php if ($isAct): ?>
                      <form method="post" action="<?= e(url('admin/shows.php')) ?>"
                            data-confirm="Cancel this show? <?= $confCnt ?> confirmed booking(s) will be cancelled and seats freed.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="id" value="<?= $sid ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Cancel Show</button>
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
        <nav class="pagination" aria-label="Shows pages">
          <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
            <?php $pq = $_GET; $pq['page'] = $p; ?>
            <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
               href="<?= e(url('admin/shows.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
          <?php endfor; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <aside class="card">
    <h2><?= $form['id'] > 0 ? 'Edit Show #' . (int)$form['id'] : 'Schedule New Show' ?></h2>
    <?php if ($editLocked): ?>
      <div class="flash flash-warn" role="status" style="margin-bottom: 0.75rem;">
        This show has confirmed bookings. Movie, screen, and time are locked; only price (for new bookings) can be edited.
      </div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('admin/shows.php')) ?>" class="form-grid" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <div class="field <?= !empty($fieldErrors['movie_id']) ? 'has-error' : '' ?>">
        <label for="sh-movie">Movie *</label>
        <select id="sh-movie" name="movie_id" <?= $editLocked ? 'disabled' : '' ?>>
          <option value="">Select active movie</option>
          <?php foreach ($allMovies as $mv): ?>
            <?php if ((int)$mv['is_active'] === 1 || (string)$mv['id'] === $form['movie_id']): ?>
              <option value="<?= (int)$mv['id'] ?>" <?= (string)$mv['id'] === $form['movie_id'] ? 'selected' : '' ?>>
                <?= e($mv['title']) ?> (<?= (int)$mv['duration_min'] ?>m)
              </option>
            <?php endif; ?>
          <?php endforeach; ?>
        </select>
        <div class="field-error"><?= e($fieldErrors['movie_id'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['screen_id']) ? 'has-error' : '' ?>">
        <label for="sh-screen">Screen *</label>
        <select id="sh-screen" name="screen_id" <?= $editLocked ? 'disabled' : '' ?>>
          <option value="">Select screen</option>
          <?php foreach ($allScreens as $sc): ?>
            <option value="<?= (int)$sc['id'] ?>" <?= (string)$sc['id'] === $form['screen_id'] ? 'selected' : '' ?>>
              <?= e($sc['name']) ?> (<?= (int)$sc['total_rows'] ?>x<?= (int)$sc['seats_per_row'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
        <div class="field-error"><?= e($fieldErrors['screen_id'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['show_time']) ? 'has-error' : '' ?>">
        <label for="sh-time">Showtime (<?= SHOW_GAP_MINUTES ?> min cleaning gap enforced) *</label>
        <input type="datetime-local" id="sh-time" name="show_time" value="<?= e($form['show_time']) ?>" <?= $editLocked ? 'disabled' : '' ?> required>
        <div class="field-error"><?= e($fieldErrors['show_time'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['price']) ? 'has-error' : '' ?>">
        <label for="sh-price">Ticket Price (₹ 1&ndash;5000) *</label>
        <input type="number" id="sh-price" name="price" value="<?= e($form['price']) ?>" step="0.01" min="1" max="5000" required>
        <div class="field-error"><?= e($fieldErrors['price'] ?? '') ?></div>
      </div>

      <div class="actions-row">
        <?php if (!$editLocked): ?>
          <button type="button" class="btn btn-ghost btn-sm" id="ai-suggest-slot-btn">&#10024; AI Suggest Best Slot</button>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary"><?= $form['id'] > 0 ? 'Save Changes' : 'Schedule Show' ?></button>
        <?php if ($form['id'] > 0): ?>
          <a class="btn btn-ghost" href="<?= e(url('admin/shows.php')) ?>">Cancel Edit</a>
        <?php endif; ?>
      </div>
      <div id="ai-slot-reason" class="muted" style="font-size: 0.8rem; margin-top: 0.45rem;"></div>
    </form>
  </aside>
</div>

<script>
(function () {
  var btn = document.getElementById('ai-suggest-slot-btn');
  if (!btn) return;
  var movieSel = document.getElementById('sh-movie');
  var screenSel = document.getElementById('sh-screen');
  var timeInp = document.getElementById('sh-time');
  var priceInp = document.getElementById('sh-price');
  var reasonEl = document.getElementById('ai-slot-reason');
  var suggestUrl = <?= json_encode(url('api/suggest-slot.php')) ?>;

  btn.addEventListener('click', function () {
    if (movieSel && !movieSel.value && movieSel.options.length > 1) movieSel.selectedIndex = 1;
    if (screenSel && !screenSel.value && screenSel.options.length > 1) screenSel.selectedIndex = 1;
    var mid = movieSel ? movieSel.value : '1';
    var sid = screenSel ? screenSel.value : '1';
    btn.disabled = true;
    if (reasonEl) reasonEl.textContent = '✨ Scanning schedule for conflict-free prime slot...';

    fetch(suggestUrl + '?movie_id=' + encodeURIComponent(mid) + '&screen_id=' + encodeURIComponent(sid), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.ok) {
          if (timeInp && data.datetime) timeInp.value = data.datetime;
          if (priceInp && data.price) priceInp.value = data.price;
          if (reasonEl) {
            reasonEl.style.color = 'var(--ok)';
            reasonEl.textContent = data.reason;
          }
          if (window.cineToast) window.cineToast('AI filled conflict-free slot!', 'ok');
        } else {
          if (reasonEl) reasonEl.textContent = (data && data.message) ? data.message : 'Could not suggest slot.';
        }
      })
      .catch(function () {
        if (reasonEl) reasonEl.textContent = 'Error contacting AI scheduler.';
      })
      .finally(function () { btn.disabled = false; });
  });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
