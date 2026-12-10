<?php
/**
 * Admin Movies management: filter, sort, paginate, export CSV, add/edit, activate/deactivate.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$fieldErrors = [];
$form = [
    'id'           => 0,
    'title'        => '',
    'genre'        => '',
    'language'     => '',
    'duration_min' => '120',
    'rating'       => 'UA',
    'description'  => '',
    'poster_url'   => '',
    'trailer_url'  => '',
    'release_date' => '',
];

// Handle POST actions: save (add/edit) or toggle active
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'toggle') {
        $mid = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($mid && $mid > 0) {
            $mStmt = $pdo->prepare('SELECT id, title, is_active FROM movies WHERE id = ? LIMIT 1');
            $mStmt->execute([$mid]);
            $mv = $mStmt->fetch();
            if ($mv) {
                $newState = (int)$mv['is_active'] === 1 ? 0 : 1;
                $upd = $pdo->prepare('UPDATE movies SET is_active = ? WHERE id = ?');
                $upd->execute([$newState, $mid]);
                audit($newState === 1 ? 'movie_activate' : 'movie_deactivate', ($newState === 1 ? 'Activated' : 'Deactivated') . ' movie #' . $mid . ' (' . $mv['title'] . ')');
                flash('Movie "' . $mv['title'] . '" ' . ($newState === 1 ? 'activated' : 'deactivated') . '.', 'ok');
            }
        }
        redirect(url('admin/movies.php'));
    }

    if ($action === 'save') {
        $editId = (int)($_POST['id'] ?? 0);
        $form['id'] = $editId;
        $form['title'] = trim((string)($_POST['title'] ?? ''));
        $form['genre'] = trim((string)($_POST['genre'] ?? ''));
        $form['language'] = trim((string)($_POST['language'] ?? ''));
        $form['duration_min'] = trim((string)($_POST['duration_min'] ?? ''));
        $form['rating'] = trim((string)($_POST['rating'] ?? ''));
        $form['description'] = trim((string)($_POST['description'] ?? ''));
        $form['poster_url'] = trim((string)($_POST['poster_url'] ?? ''));
        $form['trailer_url'] = trim((string)($_POST['trailer_url'] ?? ''));
        $form['release_date'] = trim((string)($_POST['release_date'] ?? ''));

        // Optional direct poster image upload
        if (!empty($_FILES['poster_file']) && ($_FILES['poster_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upErr = (int)$_FILES['poster_file']['error'];
            if ($upErr !== UPLOAD_ERR_OK) {
                $fieldErrors['poster_file'] = 'File upload failed. Please try again.';
            } elseif ((int)$_FILES['poster_file']['size'] > 4 * 1024 * 1024) {
                $fieldErrors['poster_file'] = 'Poster image must be 4 MB or smaller.';
            } else {
                $tmpPath = $_FILES['poster_file']['tmp_name'];
                $imgInfo = @getimagesize($tmpPath);
                $allowedMimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                if (!$imgInfo || !isset($allowedMimes[$imgInfo['mime']])) {
                    $fieldErrors['poster_file'] = 'Only JPG, PNG, or WebP images are allowed.';
                } else {
                    $ext = $allowedMimes[$imgInfo['mime']];
                    $postersDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'posters';
                    if (!is_dir($postersDir)) {
                        @mkdir($postersDir, 0755, true);
                    }
                    $newName = 'poster_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    if (move_uploaded_file($tmpPath, $postersDir . DIRECTORY_SEPARATOR . $newName)) {
                        $form['poster_url'] = 'assets/img/posters/' . $newName;
                    } else {
                        $fieldErrors['poster_file'] = 'Could not save uploaded poster image.';
                    }
                }
            }
        }

        $tLen = mb_strlen($form['title'], 'UTF-8');
        if ($tLen < 1 || $tLen > 150) {
            $fieldErrors['title'] = 'Title is required (1–150 characters).';
        }
        if ($form['duration_min'] === '' || !ctype_digit($form['duration_min']) || (int)$form['duration_min'] < 30 || (int)$form['duration_min'] > 300) {
            $fieldErrors['duration_min'] = 'Duration must be a whole number between 30 and 300 minutes.';
        }
        if (mb_strlen($form['genre'], 'UTF-8') > 60) {
            $fieldErrors['genre'] = 'Genre must be at most 60 characters.';
        }
        if (mb_strlen($form['language'], 'UTF-8') > 30) {
            $fieldErrors['language'] = 'Language must be at most 30 characters.';
        }
        if (mb_strlen($form['rating'], 'UTF-8') > 10) {
            $fieldErrors['rating'] = 'Rating must be at most 10 characters.';
        }
        if ($form['poster_url'] !== '') {
            $isLocalAsset = (bool)preg_match('#^assets/img/[a-zA-Z0-9._/-]+$#', $form['poster_url']) && !str_contains($form['poster_url'], '..');
            if (!$isLocalAsset) {
                if (strlen($form['poster_url']) > 255 || !filter_var($form['poster_url'], FILTER_VALIDATE_URL)) {
                    $fieldErrors['poster_url'] = 'Poster URL must be a valid http:// or https:// URL.';
                } else {
                    $scheme = strtolower((string)parse_url($form['poster_url'], PHP_URL_SCHEME));
                    if (!in_array($scheme, ['http', 'https'], true)) {
                        $fieldErrors['poster_url'] = 'Poster URL must start with http:// or https://.';
                    }
                }
            }
        }
        if ($form['release_date'] !== '' && !qb_valid_date($form['release_date'])) {
            $fieldErrors['release_date'] = 'Release date must be YYYY-MM-DD.';
        }

        if (empty($fieldErrors)) {
            $dur = (int)$form['duration_min'];
            $relDate = $form['release_date'] !== '' ? $form['release_date'] : null;
            $trailerVal = $form['trailer_url'] !== '' ? $form['trailer_url'] : null;
            if ($editId > 0) {
                $upd = $pdo->prepare('
                    UPDATE movies
                    SET title = ?, genre = ?, language = ?, duration_min = ?, rating = ?, description = ?, poster_url = ?, trailer_url = ?, release_date = ?
                    WHERE id = ?
                ');
                $upd->execute([
                    $form['title'], $form['genre'], $form['language'], $dur,
                    $form['rating'], $form['description'], $form['poster_url'], $trailerVal, $relDate, $editId
                ]);
                audit('movie_update', 'Updated movie #' . $editId . ' (' . $form['title'] . ')');
                flash('Movie updated.', 'ok');
            } else {
                $ins = $pdo->prepare('
                    INSERT INTO movies (title, genre, language, duration_min, rating, description, poster_url, trailer_url, release_date, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ');
                $ins->execute([
                    $form['title'], $form['genre'], $form['language'], $dur,
                    $form['rating'], $form['description'], $form['poster_url'], $trailerVal, $relDate
                ]);
                $newId = (int)$pdo->lastInsertId();
                audit('movie_create', 'Created movie #' . $newId . ' (' . $form['title'] . ')');
                flash('Movie added.', 'ok');
            }
            redirect(url('admin/movies.php'));
        }
    }
}

// Load edit movie on GET
$editParam = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
if ($editParam && $editParam > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $eStmt = $pdo->prepare('SELECT * FROM movies WHERE id = ? LIMIT 1');
    $eStmt->execute([$editParam]);
    $row = $eStmt->fetch();
    if ($row) {
        $form = [
            'id'           => (int)$row['id'],
            'title'        => $row['title'],
            'genre'        => (string)$row['genre'],
            'language'     => (string)$row['language'],
            'duration_min' => (string)$row['duration_min'],
            'rating'       => (string)$row['rating'],
            'description'  => (string)$row['description'],
            'poster_url'   => (string)$row['poster_url'],
            'release_date' => (string)($row['release_date'] ?? ''),
        ];
    }
}

// Filter bar params -> Query Builder rules
$qField = (string)($_GET['q_field'] ?? 'title');
if (!in_array($qField, ['title', 'genre', 'language'], true)) {
    $qField = 'title';
}
$qOp = (string)($_GET['q_op'] ?? 'contains');
if (!in_array($qOp, ['starts', 'contains', 'ends', 'eq', 'ne'], true)) {
    $qOp = 'contains';
}
$qVal = trim((string)($_GET['q_val'] ?? ''));
$fStatus = (string)($_GET['status'] ?? '');
$fFrom = trim((string)($_GET['from'] ?? ''));
$fTo = trim((string)($_GET['to'] ?? ''));

$rules = [];
if ($qVal !== '') {
    $rules[] = ['field' => $qField, 'op' => $qOp, 'val' => $qVal];
}
if ($fStatus === '0' || $fStatus === '1') {
    $rules[] = ['field' => 'is_active', 'op' => 'eq', 'val' => $fStatus];
}
if ($fFrom !== '' || $fTo !== '') {
    $rules[] = ['field' => 'release_date', 'op' => 'between', 'val' => $fFrom, 'val2' => $fTo];
}

$sort = (string)($_GET['sort'] ?? 'id');
$dir = (string)($_GET['dir'] ?? 'DESC');
$perPage = (int)($_GET['per_page'] ?? 25);
$page = max(1, (int)($_GET['page'] ?? 1));

$qbError = '';
$result = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'sort' => 'id', 'dir' => 'DESC', 'notices' => []];
try {
    $result = qb_execute($pdo, 'movies', $rules, $sort, $dir, $perPage, $page);
} catch (QueryBuilderException $ex) {
    $qbError = $ex->getMessage();
}

// Future confirmed bookings count per movie (for deactivate warning)
$futureCounts = [];
$fcRows = $pdo->query("
    SELECT s.movie_id, COUNT(b.id) AS cnt
    FROM bookings b
    INNER JOIN shows s ON s.id = b.show_id
    WHERE b.status = 'confirmed' AND s.show_time > NOW()
    GROUP BY s.movie_id
")->fetchAll();
foreach ($fcRows as $r) {
    $futureCounts[(int)$r['movie_id']] = (int)$r['cnt'];
}

$exportUrl = url('admin/export.php?' . http_build_query([
    'dataset' => 'movies',
    'rules'   => $rules,
    'sort'    => $result['sort'],
    'dir'     => $result['dir'],
]));

$sortLink = static function (string $col) use ($result): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir'] = ($result['sort'] === $col && $result['dir'] === 'ASC') ? 'DESC' : 'ASC';
    $q['page'] = 1;
    return url('admin/movies.php?' . http_build_query($q));
};

$pageTitle = 'Movies - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'movies';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
$fallbackPoster = url('assets/img/poster-fallback.svg');
?>

<div class="page-head">
  <div>
    <h1>Movies</h1>
    <p class="muted"><?= (int)$result['total'] ?> movie<?= (int)$result['total'] === 1 ? '' : 's' ?> matched</p>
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
    <form method="get" action="<?= e(url('admin/movies.php')) ?>" class="filter-bar">
      <div class="filter-fields">
        <div class="field">
          <label for="q_field">Field</label>
          <select id="q_field" name="q_field">
            <option value="title" <?= $qField === 'title' ? 'selected' : '' ?>>Title</option>
            <option value="genre" <?= $qField === 'genre' ? 'selected' : '' ?>>Genre</option>
            <option value="language" <?= $qField === 'language' ? 'selected' : '' ?>>Language</option>
          </select>
        </div>
        <div class="field">
          <label for="q_op">Match</label>
          <select id="q_op" name="q_op">
            <option value="contains" <?= $qOp === 'contains' ? 'selected' : '' ?>>contains</option>
            <option value="starts" <?= $qOp === 'starts' ? 'selected' : '' ?>>starts with</option>
            <option value="ends" <?= $qOp === 'ends' ? 'selected' : '' ?>>ends with</option>
            <option value="eq" <?= $qOp === 'eq' ? 'selected' : '' ?>>equals</option>
            <option value="ne" <?= $qOp === 'ne' ? 'selected' : '' ?>>not equal</option>
          </select>
        </div>
        <div class="field">
          <label for="q_val">Value</label>
          <input type="text" id="q_val" name="q_val" value="<?= e($qVal) ?>" placeholder="Search...">
        </div>
        <div class="field">
          <label for="f_status">Status</label>
          <select id="f_status" name="status">
            <option value="">Any</option>
            <option value="1" <?= $fStatus === '1' ? 'selected' : '' ?>>Active</option>
            <option value="0" <?= $fStatus === '0' ? 'selected' : '' ?>>Inactive</option>
          </select>
        </div>
        <div class="field">
          <label for="f_from">Release From</label>
          <input type="date" id="f_from" name="from" value="<?= e($fFrom) ?>">
        </div>
        <div class="field">
          <label for="f_to">Release To</label>
          <input type="date" id="f_to" name="to" value="<?= e($fTo) ?>">
        </div>
        <div class="field">
          <label for="f_pp">Rows</label>
          <select id="f_pp" name="per_page">
            <?php foreach ([10, 25, 50, 100] as $pp): ?>
              <option value="<?= $pp ?>" <?= $result['per_page'] === $pp ? 'selected' : '' ?>><?= $pp ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="filter-actions">
        <button type="submit" class="btn btn-primary btn-sm">Search</button>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/movies.php')) ?>">Clear filters</a>
        <a class="btn btn-ghost btn-sm" href="<?= e($exportUrl) ?>">Export CSV</a>
      </div>
    </form>

    <?php if (empty($result['rows'])): ?>
      <div class="empty-state">
        <p class="muted">No movies match your filters.</p>
      </div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr>
              <th>Poster</th>
              <th><a href="<?= e($sortLink('title')) ?>">Title</a></th>
              <th><a href="<?= e($sortLink('language')) ?>">Lang / Genre</a></th>
              <th><a href="<?= e($sortLink('duration_min')) ?>">Dur</a></th>
              <th><a href="<?= e($sortLink('release_date')) ?>">Release</a></th>
              <th><a href="<?= e($sortLink('tickets_sold')) ?>">Tickets</a></th>
              <th><a href="<?= e($sortLink('revenue')) ?>">Revenue</a></th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($result['rows'] as $m): ?>
              <?php
                $mid = (int)$m['id'];
                $isAct = (int)$m['is_active'] === 1;
                $fCnt = $futureCounts[$mid] ?? 0;
                $confirmMsg = $isAct
                    ? "Deactivate '{$m['title']}'? {$fCnt} future confirmed booking(s) exist; it will be hidden from new sales while existing tickets stay valid."
                    : "Activate '{$m['title']}' for public listing?";
              ?>
              <tr>
                <td data-label="Poster">
                  <img class="thumb-poster" src="<?= e(poster_src($m['poster_url'])) ?>" alt="<?= e($m['title']) ?>"
                       onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
                </td>
                <td data-label="Title"><strong><?= e($m['title']) ?></strong></td>
                <td data-label="Lang / Genre"><?= e($m['language']) ?><?= $m['genre'] ? ' · ' . e($m['genre']) : '' ?></td>
                <td data-label="Duration" class="mono"><?= (int)$m['duration_min'] ?>m</td>
                <td data-label="Release" class="mono"><?= e($m['release_date'] ?: '—') ?></td>
                <td data-label="Tickets" class="mono"><?= (int)$m['tickets_sold'] ?></td>
                <td data-label="Revenue" class="mono"><?= e(money($m['revenue'])) ?></td>
                <td data-label="Status">
                  <span class="badge <?= $isAct ? 'badge-ok' : 'badge-danger' ?>"><?= $isAct ? 'Active' : 'Inactive' ?></span>
                </td>
                <td data-label="Actions">
                  <div class="actions-row">
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/movies.php?edit=' . $mid)) ?>">Edit</a>
                    <form method="post" action="<?= e(url('admin/movies.php')) ?>" data-confirm="<?= e($confirmMsg) ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="toggle">
                      <input type="hidden" name="id" value="<?= $mid ?>">
                      <button type="submit" class="btn btn-sm <?= $isAct ? 'btn-danger' : 'btn-primary' ?>">
                        <?= $isAct ? 'Deactivate' : 'Activate' ?>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($result['total_pages'] > 1): ?>
        <nav class="pagination" aria-label="Movies pages">
          <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
            <?php $pq = $_GET; $pq['page'] = $p; ?>
            <a class="chip <?= $p === $result['page'] ? 'active' : '' ?>"
               href="<?= e(url('admin/movies.php?' . http_build_query($pq))) ?>"><?= $p ?></a>
          <?php endfor; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <aside class="card">
    <h2><?= $form['id'] > 0 ? 'Edit Movie #' . (int)$form['id'] : 'Add New Movie' ?></h2>
    <form method="post" action="<?= e(url('admin/movies.php')) ?>" enctype="multipart/form-data" class="form-grid" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <div class="field <?= !empty($fieldErrors['title']) ? 'has-error' : '' ?>">
        <label for="m-title">Title *</label>
        <input type="text" id="m-title" name="title" value="<?= e($form['title']) ?>" required maxlength="150">
        <div class="field-error"><?= e($fieldErrors['title'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['language']) ? 'has-error' : '' ?>">
        <label for="m-lang">Language</label>
        <input type="text" id="m-lang" name="language" value="<?= e($form['language']) ?>" maxlength="30" placeholder="English / Hindi">
        <div class="field-error"><?= e($fieldErrors['language'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['genre']) ? 'has-error' : '' ?>">
        <label for="m-genre">Genre</label>
        <input type="text" id="m-genre" name="genre" value="<?= e($form['genre']) ?>" maxlength="60" placeholder="Sci-Fi / Drama">
        <div class="field-error"><?= e($fieldErrors['genre'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['duration_min']) ? 'has-error' : '' ?>">
        <label for="m-dur">Duration (30&ndash;300 min) *</label>
        <input type="number" id="m-dur" name="duration_min" value="<?= e($form['duration_min']) ?>" min="30" max="300" required>
        <div class="field-error"><?= e($fieldErrors['duration_min'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['rating']) ? 'has-error' : '' ?>">
        <label for="m-rating">Rating</label>
        <input type="text" id="m-rating" name="rating" value="<?= e($form['rating']) ?>" maxlength="10" placeholder="U / UA / A">
        <div class="field-error"><?= e($fieldErrors['rating'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['release_date']) ? 'has-error' : '' ?>">
        <label for="m-rel">Release Date</label>
        <input type="date" id="m-rel" name="release_date" value="<?= e($form['release_date']) ?>">
        <div class="field-error"><?= e($fieldErrors['release_date'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['poster_file']) ? 'has-error' : '' ?>">
        <label for="m-poster-file">Upload Poster Image (JPG / PNG / WebP, max 4MB)</label>
        <input type="file" id="m-poster-file" name="poster_file" accept="image/jpeg,image/png,image/webp">
        <div class="field-error"><?= e($fieldErrors['poster_file'] ?? '') ?></div>
      </div>

      <div class="field <?= !empty($fieldErrors['poster_url']) ? 'has-error' : '' ?>">
        <label for="m-poster">Or Poster URL / Local Path</label>
        <input type="text" id="m-poster" name="poster_url" value="<?= e($form['poster_url']) ?>" maxlength="255" placeholder="https://... or assets/img/posters/...">
        <div class="field-error"><?= e($fieldErrors['poster_url'] ?? '') ?></div>
      </div>

      <div class="field">
        <label for="m-trailer">YouTube Trailer URL (optional)</label>
        <input type="url" id="m-trailer" name="trailer_url" value="<?= e($form['trailer_url'] ?? '') ?>" maxlength="255" placeholder="https://www.youtube.com/watch?v=...">
      </div>

      <div class="field">
        <label for="m-desc">Description</label>
        <textarea id="m-desc" name="description"><?= e($form['description']) ?></textarea>
      </div>

      <div class="actions-row">
        <button type="submit" class="btn btn-primary"><?= $form['id'] > 0 ? 'Save Changes' : 'Add Movie' ?></button>
        <?php if ($form['id'] > 0): ?>
          <a class="btn btn-ghost" href="<?= e(url('admin/movies.php')) ?>">Cancel Edit</a>
        <?php endif; ?>
      </div>
    </form>
  </aside>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
