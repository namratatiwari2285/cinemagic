<?php
/**
 * Movie details and showtimes grouped by cinema day (after-midnight grouped under previous day).
 */

require_once __DIR__ . '/includes/auth.php';

$movieId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$movieId || $movieId <= 0) {
    render_error_page(404, 'Movie Not Found', 'The requested movie could not be found.');
}

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM movies WHERE id = ? AND is_active = 1 LIMIT 1');
$stmt->execute([$movieId]);
$movie = $stmt->fetch();

if (!$movie) {
    render_error_page(404, 'Movie Not Found', 'This movie is unavailable or no longer active.');
}

// Single grouped query for all future active shows + booked seat counts
$showsStmt = $pdo->prepare('
    SELECT s.id, s.show_time, s.price,
           sc.name AS screen_name,
           (sc.total_rows * sc.seats_per_row) AS capacity,
           COUNT(bs.id) AS booked_count
    FROM shows s
    INNER JOIN screens sc ON sc.id = s.screen_id
    LEFT JOIN booking_seats bs ON bs.show_id = s.id AND bs.active = 1
    WHERE s.movie_id = ?
      AND s.is_active = 1
      AND s.show_time > NOW()
    GROUP BY s.id, s.show_time, s.price, sc.name, sc.total_rows, sc.seats_per_row
    ORDER BY s.show_time ASC
');
$showsStmt->execute([$movieId]);
$shows = $showsStmt->fetchAll();

// Group shows by cinema day (00:00-04:59 grouped under previous calendar day)
$groupedShows = [];
$nowTs = time();
$cutoffSec = BOOKING_CUTOFF_MINUTES * 60;

foreach ($shows as $show) {
    $dayKey = cinema_day($show['show_time']);
    $showTs = strtotime($show['show_time']);
    $capacity = max(1, (int)$show['capacity']);
    $booked = (int)$show['booked_count'];
    $seatsLeft = max(0, $capacity - $booked);
    $freePct = ($seatsLeft / $capacity) * 100;

    $isSoldOut = $seatsLeft <= 0;
    $isClosed = ($showTs - $nowTs) <= $cutoffSec;

    if ($freePct > 50) {
        $level = 'ok';
    } elseif ($freePct >= 20) {
        $level = 'warn';
    } else {
        $level = 'danger';
    }

    $show['seats_left'] = $seatsLeft;
    $show['free_pct'] = $freePct;
    $show['level'] = $level;
    $show['is_sold_out'] = $isSoldOut;
    $show['is_closed'] = $isClosed;
    $groupedShows[$dayKey][] = $show;
}

$pageTitle = $movie['title'] . ' - Showtimes - CinePass';
$bookingStep = 2;
require __DIR__ . '/includes/header.php';
$fallbackPoster = url('assets/img/poster-fallback.svg');
?>

<div class="page-head">
  <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php')) ?>">&larr; Back to Movies</a>
</div>

<section class="movie-layout">
  <div class="movie-poster-box">
    <img src="<?= e(poster_src($movie['poster_url'])) ?>"
         alt="<?= e($movie['title']) ?> poster"
         onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
  </div>

  <div>
    <h1><?= e($movie['title']) ?></h1>
    <div class="chip-row" style="margin-bottom: 0.9rem;">
      <?php if (!empty($movie['language'])): ?>
        <span class="badge"><?= e($movie['language']) ?></span>
      <?php endif; ?>
      <?php if (!empty($movie['genre'])): ?>
        <span class="badge"><?= e($movie['genre']) ?></span>
      <?php endif; ?>
      <span class="badge"><?= (int)$movie['duration_min'] ?> min</span>
      <?php if (!empty($movie['rating'])): ?>
        <span class="badge badge-gold"><?= e($movie['rating']) ?></span>
      <?php endif; ?>
      <?php if (!empty($movie['release_date'])): ?>
        <span class="muted">Released <?= e(date('j M Y', strtotime($movie['release_date']))) ?></span>
      <?php endif; ?>
    </div>

    <?php if (!empty($movie['description'])): ?>
      <p><?= e($movie['description']) ?></p>
    <?php endif; ?>

    <h2 style="margin-top: 1.5rem;">Showtimes</h2>

    <?php if (empty($groupedShows)): ?>
      <div class="empty-state">
        <p class="muted">No shows scheduled. Check back soon.</p>
      </div>
    <?php else: ?>
      <?php foreach ($groupedShows as $dayKey => $dayShows): ?>
        <div class="show-day-group">
          <h3 class="show-day-heading"><?= e(format_cinema_day_heading($dayKey)) ?></h3>
          <div class="show-pills">
            <?php foreach ($dayShows as $s): ?>
              <?php
                $timeLabel = format_show_time_label($s['show_time']);
                $disabled = $s['is_sold_out'] || $s['is_closed'];
              ?>
              <?php if ($disabled): ?>
                <div class="show-pill is-disabled <?= $s['is_sold_out'] ? 'is-soldout' : '' ?>" aria-disabled="true">
                  <span class="show-pill-time"><?= e($timeLabel) ?></span>
                  <span class="show-pill-screen"><?= e($s['screen_name']) ?></span>
                  <span class="show-pill-price"><?= e(money($s['price'])) ?></span>
                  <?php if ($s['is_sold_out']): ?>
                    <span class="badge badge-danger">Sold out</span>
                  <?php else: ?>
                    <span class="badge badge-warn">Booking closed</span>
                  <?php endif; ?>
                </div>
              <?php else: ?>
                <a class="show-pill" href="<?= e(url('seats.php?show=' . (int)$s['id'])) ?>">
                  <span class="show-pill-time"><?= e($timeLabel) ?></span>
                  <span class="show-pill-screen"><?= e($s['screen_name']) ?></span>
                  <span class="show-pill-price"><?= e(money($s['price'])) ?></span>
                  <div class="seats-bar" aria-hidden="true">
                    <div class="seats-bar-fill level-<?= e($s['level']) ?>" style="width: <?= max(6, (int)round($s['free_pct'])) ?>%;"></div>
                  </div>
                  <span class="muted" style="font-size: 0.76rem;"><?= (int)$s['seats_left'] ?> seats left</span>
                </a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
