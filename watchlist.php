<?php
/**
 * Logged-in user's saved Watchlist / Wishlist movies.
 */
require_once __DIR__ . '/includes/auth.php';

$user = require_login();
$pdo = db();

$stmt = $pdo->prepare("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url, m.release_date,
           ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(r.id) AS review_count
    FROM watchlist w
    INNER JOIN movies m ON m.id = w.movie_id AND m.is_active = 1
    LEFT JOIN reviews r ON r.movie_id = m.id
    WHERE w.user_id = ?
    GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.poster_url, m.release_date, w.created_at
    ORDER BY w.created_at DESC
");
$stmt->execute([(int)$user['id']]);
$savedMovies = $stmt->fetchAll();

$pageTitle = 'My Watchlist - CineMagic';
$activeNav = 'watchlist';
require __DIR__ . '/includes/header.php';
$fallbackPoster = url('assets/img/poster-fallback.svg');
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">Saved For Later</div>
    <h1>My Watchlist</h1>
    <p class="muted" style="margin: 0;"><?= count($savedMovies) ?> saved film<?= count($savedMovies) === 1 ? '' : 's' ?></p>
  </div>
  <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Explore Movies</a>
</div>

<?php if (empty($savedMovies)): ?>
  <section class="empty-state">
    <h2>Your watchlist is empty</h2>
    <p class="muted">Tap the bookmark heart on any movie to save it here for quick booking later.</p>
    <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Browse Movies</a>
  </section>
<?php else: ?>
  <div class="watchlist-grid">
    <?php foreach ($savedMovies as $m): ?>
      <article class="film-card">
        <div class="film-poster">
          <div class="film-poster-badges">
            <?php if (!empty($m['avg_rating'])): ?>
              <span class="badge badge-gold">&#9733; <?= e($m['avg_rating']) ?></span>
            <?php elseif (!empty($m['rating'])): ?>
              <span class="badge badge-gold"><?= e($m['rating']) ?></span>
            <?php endif; ?>
            <button type="button"
                    class="watchlist-btn is-saved"
                    data-watchlist-toggle
                    data-movie-id="<?= (int)$m['id'] ?>"
                    aria-label="Remove <?= e($m['title']) ?> from watchlist"
                    title="Remove from watchlist">&#10084;</button>
          </div>
          <img src="<?= e(poster_src($m['poster_url'])) ?>"
               alt="<?= e($m['title']) ?> poster"
               loading="lazy"
               onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
        </div>
        <div class="film-body">
          <h3 class="film-title"><?= e($m['title']) ?></h3>
          <div class="film-meta">
            <?= e($m['language'] ?: 'Feature') ?> &bull; <?= (int)$m['duration_min'] ?> min
          </div>
          <?php if (!empty($m['genre'])): ?>
            <div><span class="badge"><?= e($m['genre']) ?></span></div>
          <?php endif; ?>
          <div class="film-actions">
            <a class="btn btn-primary btn-sm" href="<?= e(url('movie.php?id=' . (int)$m['id'])) ?>">View &amp; Book</a>
          </div>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
