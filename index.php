<?php
/**
 * Public home page: Now Showing / Coming Soon film strip carousel with language & genre filters.
 */

require_once __DIR__ . '/includes/auth.php';

$tab = ($_GET['tab'] ?? 'now') === 'coming' ? 'coming' : 'now';
$lang = trim((string)($_GET['lang'] ?? ''));
$genre = trim((string)($_GET['genre'] ?? ''));

$pdo = db();

// Base condition for each tab
if ($tab === 'coming') {
    $baseWhere = 'm.is_active = 1 AND m.release_date IS NOT NULL AND m.release_date > CURDATE()';
    $baseParams = [];
} else {
    $baseWhere = 'm.is_active = 1 AND EXISTS (
        SELECT 1 FROM shows s
        WHERE s.movie_id = m.id
          AND s.is_active = 1
          AND s.show_time > DATE_ADD(NOW(), INTERVAL ? MINUTE)
    )';
    $baseParams = [BOOKING_CUTOFF_MINUTES];
}

// Available filter chip values for this tab
$langStmt = $pdo->prepare("SELECT DISTINCT m.language FROM movies m WHERE $baseWhere AND m.language IS NOT NULL AND m.language <> '' ORDER BY m.language ASC");
$langStmt->execute($baseParams);
$languages = $langStmt->fetchAll(PDO::FETCH_COLUMN);

$genreStmt = $pdo->prepare("SELECT DISTINCT m.genre FROM movies m WHERE $baseWhere AND m.genre IS NOT NULL AND m.genre <> '' ORDER BY m.genre ASC");
$genreStmt->execute($baseParams);
$genres = $genreStmt->fetchAll(PDO::FETCH_COLUMN);

// Apply active language/genre filters
$where = $baseWhere;
$params = $baseParams;
if ($lang !== '') {
    $where .= ' AND m.language = ?';
    $params[] = $lang;
}
if ($genre !== '') {
    $where .= ' AND m.genre = ?';
    $params[] = $genre;
}

$sql = "SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url, m.release_date
        FROM movies m
        WHERE $where
        ORDER BY m.release_date DESC, m.id ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movies = $stmt->fetchAll();

$pageTitle = $tab === 'coming' ? 'Coming Soon - CinePass' : 'Now Showing - CinePass';
$activeNav = $tab;
require __DIR__ . '/includes/header.php';

$fallbackPoster = url('assets/img/poster-fallback.svg');
$buildFilterUrl = static function (string $newTab, string $newLang, string $newGenre): string {
    $q = ['tab' => $newTab];
    if ($newLang !== '') {
        $q['lang'] = $newLang;
    }
    if ($newGenre !== '') {
        $q['genre'] = $newGenre;
    }
    return url('index.php?' . http_build_query($q));
};
?>

<section class="home-controls" aria-label="Movie filters">
  <div class="page-head">
    <div>
      <h1><?= $tab === 'coming' ? 'Coming Soon' : 'Now Showing' ?></h1>
      <p class="muted">Pick a film, choose your showtime, and lock in your seats.</p>
    </div>

    <div class="tab-bar" role="tablist" aria-label="Release status">
      <a role="tab" aria-selected="<?= $tab === 'now' ? 'true' : 'false' ?>"
         class="tab-link <?= $tab === 'now' ? 'active' : '' ?>"
         href="<?= e($buildFilterUrl('now', '', '')) ?>">Now Showing</a>
      <a role="tab" aria-selected="<?= $tab === 'coming' ? 'true' : 'false' ?>"
         class="tab-link <?= $tab === 'coming' ? 'active' : '' ?>"
         href="<?= e($buildFilterUrl('coming', '', '')) ?>">Coming Soon</a>
    </div>
  </div>

  <?php if (!empty($languages) || !empty($genres)): ?>
    <div class="filter-pills">
      <?php if (!empty($languages)): ?>
        <div class="chip-row" aria-label="Filter by language">
          <span class="muted">Language:</span>
          <a class="chip <?= $lang === '' ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, '', $genre)) ?>">All</a>
          <?php foreach ($languages as $l): ?>
            <a class="chip <?= $lang === $l ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, $l, $genre)) ?>"><?= e($l) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($genres)): ?>
        <div class="chip-row" aria-label="Filter by genre">
          <span class="muted">Genre:</span>
          <a class="chip <?= $genre === '' ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, $lang, '')) ?>">All</a>
          <?php foreach ($genres as $g): ?>
            <a class="chip <?= $genre === $g ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, $lang, $g)) ?>"><?= e($g) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<?php if (empty($movies)): ?>
  <section class="empty-state">
    <h2>No movies playing right now.</h2>
    <p class="muted">Try clearing your filters or check back soon for upcoming shows.</p>
    <?php if ($lang !== '' || $genre !== ''): ?>
      <a class="btn btn-primary" href="<?= e($buildFilterUrl($tab, '', '')) ?>">Clear Filters</a>
    <?php endif; ?>
  </section>
<?php else: ?>
  <section class="filmstrip-wrap" aria-label="Movie film strip">
    <button type="button" class="carousel-btn carousel-prev" id="strip-prev" aria-label="Previous movies">&#8592;</button>
    <div class="filmstrip" id="movie-filmstrip" tabindex="0" aria-label="Movies carousel. Use left and right arrow keys to scroll.">
      <?php foreach ($movies as $idx => $m): ?>
        <article class="film-card <?= $idx === 0 ? 'is-centered' : '' ?>">
          <div class="film-poster">
            <img src="<?= e(poster_src($m['poster_url'])) ?>"
                 alt="<?= e($m['title']) ?> poster"
                 loading="lazy"
                 onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
          </div>
          <div class="film-body">
            <h2 class="film-title" title="<?= e($m['title']) ?>"><?= e($m['title']) ?></h2>
            <div class="film-meta">
              <?= e($m['language'] ?: 'Feature') ?>
              &bull; <?= (int)$m['duration_min'] ?> min
              <?php if (!empty($m['rating'])): ?>
                &bull; <?= e($m['rating']) ?>
              <?php endif; ?>
            </div>
            <?php if (!empty($m['genre'])): ?>
              <div><span class="badge"><?= e($m['genre']) ?></span></div>
            <?php endif; ?>
            <div class="film-actions">
              <a class="btn btn-primary" href="<?= e(url('movie.php?id=' . (int)$m['id'])) ?>">Book</a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <button type="button" class="carousel-btn carousel-next" id="strip-next" aria-label="Next movies">&#8594;</button>
  </section>
<?php endif; ?>

<script>
  (function () {
    var strip = document.getElementById('movie-filmstrip');
    if (!strip) return;
    var cards = Array.prototype.slice.call(strip.querySelectorAll('.film-card'));
    var prevBtn = document.getElementById('strip-prev');
    var nextBtn = document.getElementById('strip-next');

    function highlightCentered() {
      if (!cards.length) return;
      var stripRect = strip.getBoundingClientRect();
      var center = stripRect.left + stripRect.width / 2;
      var best = null;
      var bestDist = Infinity;
      cards.forEach(function (card) {
        var r = card.getBoundingClientRect();
        var cardCenter = r.left + r.width / 2;
        var dist = Math.abs(cardCenter - center);
        if (dist < bestDist) {
          bestDist = dist;
          best = card;
        }
      });
      cards.forEach(function (c) {
        c.classList.toggle('is-centered', c === best);
      });
    }

    function scrollByCard(dir) {
      var step = cards[0] ? cards[0].getBoundingClientRect().width + 16 : 260;
      strip.scrollBy({ left: dir * step, behavior: 'smooth' });
    }

    strip.addEventListener('scroll', highlightCentered, { passive: true });
    strip.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowRight') {
        ev.preventDefault();
        scrollByCard(1);
      } else if (ev.key === 'ArrowLeft') {
        ev.preventDefault();
        scrollByCard(-1);
      }
    });
    if (prevBtn) prevBtn.addEventListener('click', function () { scrollByCard(-1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { scrollByCard(1); });
    highlightCentered();
  })();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
