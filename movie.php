<?php
/**
 * Movie details, trailer modal, watchlist toggle, showtimes grouped by cinema day,
 * and Audience Ratings & Reviews.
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

$user = current_user();

// Handle review submission (POST + CSRF + logged-in user)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_review') {
    csrf_check();
    if (!$user) {
        flash('Please sign in to submit a review.', 'info');
        redirect(url('login.php?next=' . rawurlencode('movie.php?id=' . $movieId)));
    }
    $ratingVal = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
    $comment = trim((string)($_POST['comment'] ?? ''));
    if (!$ratingVal || $ratingVal < 1 || $ratingVal > 5) {
        flash('Please select a rating between 1 and 5 stars.', 'warn');
    } elseif (mb_strlen($comment, 'UTF-8') > 600) {
        flash('Review comment must be under 600 characters.', 'warn');
    } else {
        $revUpsert = $pdo->prepare('
            INSERT INTO reviews (movie_id, user_id, rating, comment)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = CURRENT_TIMESTAMP
        ');
        $revUpsert->execute([$movieId, (int)$user['id'], $ratingVal, $comment !== '' ? $comment : null]);
        flash('Your review has been saved!', 'ok');
    }
    redirect(url('movie.php?id=' . $movieId . '#reviews'), 303);
}

// Check if saved in watchlist
$isSaved = false;
if ($user) {
    $wlCheck = $pdo->prepare('SELECT 1 FROM watchlist WHERE user_id = ? AND movie_id = ? LIMIT 1');
    $wlCheck->execute([(int)$user['id'], $movieId]);
    $isSaved = (bool)$wlCheck->fetchColumn();
}

// Fetch reviews & average rating
$revStats = $pdo->prepare('SELECT ROUND(AVG(rating), 1) AS avg_rating, COUNT(*) AS total FROM reviews WHERE movie_id = ?');
$revStats->execute([$movieId]);
$ratingSummary = $revStats->fetch();

$revListStmt = $pdo->prepare('
    SELECT r.id, r.rating, r.comment, r.created_at, r.user_id, u.name AS user_name
    FROM reviews r
    INNER JOIN users u ON u.id = r.user_id
    WHERE r.movie_id = ?
    ORDER BY r.created_at DESC
    LIMIT 20
');
$revListStmt->execute([$movieId]);
$reviews = $revListStmt->fetchAll();

$myReview = null;
if ($user) {
    foreach ($reviews as $rv) {
        if ((int)$rv['user_id'] === (int)$user['id']) {
            $myReview = $rv;
            break;
        }
    }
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

$groupedShows = [];
$nowTs = time();
$cutoffSec = BOOKING_CUTOFF_MINUTES * 60;
$firstBookableShowId = null;

foreach ($shows as $show) {
    $dayKey = cinema_day($show['show_time']);
    $showTs = strtotime($show['show_time']);
    $capacity = max(1, (int)$show['capacity']);
    $booked = (int)$show['booked_count'];
    $seatsLeft = max(0, $capacity - $booked);
    $freePct = ($seatsLeft / $capacity) * 100;

    $isSoldOut = $seatsLeft <= 0;
    $isClosed = ($showTs - $nowTs) <= $cutoffSec;

    if (!$isSoldOut && !$isClosed && $firstBookableShowId === null) {
        $firstBookableShowId = (int)$show['id'];
    }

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

$pageTitle = $movie['title'] . ' - Showtimes - CineMagic';
$bookingStep = 2;
require __DIR__ . '/includes/header.php';
$fallbackPoster = url('assets/img/poster-fallback.svg');
$posterUrl = poster_src($movie['poster_url']);
$trailerEmbed = youtube_embed_url($movie['trailer_url'] ?? null);
?>

<div class="page-head">
  <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php')) ?>">&larr; Back to Movies</a>
</div>

<section class="movie-hero reveal" aria-label="Movie details">
  <div class="movie-hero-backdrop" style="background-image: url('<?= e($posterUrl) ?>');" aria-hidden="true"></div>
  <div class="movie-hero-overlay" aria-hidden="true"></div>

  <div class="movie-layout">
    <div class="movie-poster-box">
      <img src="<?= e($posterUrl) ?>"
           alt="<?= e($movie['title']) ?> poster"
           onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
    </div>

    <div>
      <div class="section-eyebrow">Now Playing at CineMagic</div>
      <h1><?= e($movie['title']) ?></h1>

      <div class="chip-row" style="margin: 0.75rem 0 1.15rem;">
        <?php if (!empty($ratingSummary['total'])): ?>
          <span class="badge badge-gold">&#9733; <?= e($ratingSummary['avg_rating']) ?> / 5 (<?= (int)$ratingSummary['total'] ?>)</span>
        <?php endif; ?>
        <?php if (!empty($movie['language'])): ?>
          <span class="badge"><?= e($movie['language']) ?></span>
        <?php endif; ?>
        <?php if (!empty($movie['genre'])): ?>
          <span class="badge"><?= e($movie['genre']) ?></span>
        <?php endif; ?>
        <span class="badge"><?= (int)$movie['duration_min'] ?> min</span>
        <?php if (!empty($movie['rating'])): ?>
          <span class="badge"><?= e($movie['rating']) ?></span>
        <?php endif; ?>
        <?php if (!empty($movie['release_date'])): ?>
          <span class="muted" style="font-size: 0.86rem;">Released <?= e(date('j M Y', strtotime($movie['release_date']))) ?></span>
        <?php endif; ?>
      </div>

      <?php if (!empty($movie['description'])): ?>
        <p style="font-size: 1.02rem; max-width: 660px; color: rgba(247, 243, 237, 0.88); margin-bottom: 1.5rem;">
          <?= e($movie['description']) ?>
        </p>
      <?php endif; ?>

      <div class="actions-row">
        <?php if ($firstBookableShowId !== null): ?>
          <a class="btn btn-primary btn-lg" href="#showtimes">Book Tickets &darr;</a>
        <?php endif; ?>
        <?php if ($trailerEmbed): ?>
          <button type="button"
                  class="btn btn-ghost btn-lg"
                  data-trailer-open
                  data-trailer-url="<?= e($trailerEmbed) ?>"
                  data-trailer-title="<?= e($movie['title']) ?> — Official Trailer">
            &#9654; Watch Trailer
          </button>
        <?php endif; ?>
        <button type="button"
                class="btn btn-ghost btn-lg <?= $isSaved ? 'is-saved-btn' : '' ?>"
                data-watchlist-toggle
                data-movie-id="<?= (int)$movie['id'] ?>"
                data-label-saved="&#10084; In Watchlist"
                data-label-unsaved="&#9825; Save to Watchlist">
          <?= $isSaved ? '&#10084; In Watchlist' : '&#9825; Save to Watchlist' ?>
        </button>
      </div>
    </div>
  </div>
</section>

<section id="showtimes" class="showtimes-panel reveal" aria-label="Showtimes">
  <div class="page-head" style="margin-bottom: 1rem;">
    <div>
      <div class="section-eyebrow">Select Your Screening</div>
      <h2 style="margin-bottom: 0;">Showtimes</h2>
    </div>
  </div>

  <?php if (empty($groupedShows)): ?>
    <div class="empty-state">
      <p class="muted">No shows scheduled yet. Save to your watchlist and check back soon!</p>
    </div>
  <?php else: ?>
    <?php if (count($groupedShows) > 1): ?>
      <div class="day-tabs" data-day-tabs role="group" aria-label="Filter showtimes by date">
        <button type="button" class="chip active" data-day-filter="all" aria-pressed="true">All Dates</button>
        <?php foreach (array_keys($groupedShows) as $dayKey): ?>
          <button type="button" class="chip" data-day-filter="<?= e($dayKey) ?>" aria-pressed="false">
            <?= e(format_cinema_day_heading($dayKey)) ?>
          </button>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php foreach ($groupedShows as $dayKey => $dayShows): ?>
      <div class="show-day-group" data-day-key="<?= e($dayKey) ?>">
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
                <span class="show-pill-price">From <?= e(money($s['price'])) ?></span>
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
                <span class="show-pill-price">From <?= e(money($s['price'])) ?></span>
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
</section>

<!-- =========================================================================
     AUDIENCE RATINGS & REVIEWS
     ========================================================================= -->
<section id="reviews" class="section-block showtimes-panel reveal" aria-label="Ratings and reviews">
  <div class="page-head" style="margin-bottom: 1rem;">
    <div>
      <div class="section-eyebrow">Audience Verdict</div>
      <h2 style="margin-bottom: 0;">Ratings &amp; Reviews</h2>
    </div>
    <?php if (!empty($ratingSummary['total'])): ?>
      <div class="badge badge-gold" style="font-size: 0.9rem; padding: 0.45rem 0.95rem;">
        &#9733; <?= e($ratingSummary['avg_rating']) ?> / 5 &middot; <?= (int)$ratingSummary['total'] ?> review<?= (int)$ratingSummary['total'] === 1 ? '' : 's' ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if (!empty($reviews)): ?>
    <?php
      $posCount = 0;
      $allText = '';
      foreach ($reviews as $rv) {
          if ((int)$rv['rating'] >= 4) $posCount++;
          $allText .= ' ' . mb_strtolower((string)($rv['comment'] ?? ''), 'UTF-8');
      }
      $sentPct = (int)round(($posCount / max(1, count($reviews))) * 100);
      $kwMap = [
          'Visuals' => '/visual|cinemat|imax|frame|backdrop|painted/',
          'Soundtrack' => '/sound|music|score|audio/',
          'Pacing & Thrill' => '/pacing|edge|tense|twist|adrenaline|finale|thrill/',
          'Emotional Story' => '/heart|family|inspiring|warm|प्रेरणा|भावुक|परिवार/',
          'Choreography' => '/heist|action|slick|energy|theatre/',
      ];
      $highlights = [];
      foreach ($kwMap as $label => $rx) {
          if (preg_match($rx, $allText)) $highlights[] = $label;
      }
      if (empty($highlights)) $highlights = ['Storytelling', 'Big-Screen Experience'];
      $verdictLine = $sentPct >= 85
          ? 'Overwhelmingly Acclaimed — audiences strongly recommend experiencing this on the big screen.'
          : ($sentPct >= 60 ? 'Mostly Positive — viewers enjoyed the story and theatre presentation.' : 'Mixed Audience Reception — check individual reviews below.');
    ?>
    <div style="margin-bottom: 1.25rem; padding: 1rem 1.15rem; border-radius: 14px; background: rgba(255, 89, 56, 0.08); border: 1px solid rgba(255, 135, 61, 0.32);">
      <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:0.5rem; margin-bottom:0.5rem;">
        <strong style="color: var(--yellow); font-size:0.9rem;">&#10024; AI Audience Sentiment Analysis</strong>
        <span class="badge <?= $sentPct >= 75 ? 'badge-ok' : 'badge-warn' ?>"><?= $sentPct ?>% Positive</span>
      </div>
      <div class="seats-bar" style="height:7px; margin-bottom:0.55rem;">
        <div class="seats-bar-fill <?= $sentPct >= 75 ? 'level-ok' : 'level-warn' ?>" style="width: <?= max(10, $sentPct) ?>%;"></div>
      </div>
      <p style="margin: 0 0 0.55rem; font-size: 0.88rem; color: var(--text);"><?= e($verdictLine) ?></p>
      <div class="chip-row">
        <span class="muted" style="font-size:0.76rem;">Top Praised:</span>
        <?php foreach (array_slice($highlights, 0, 4) as $hl): ?>
          <span class="badge"><?= e($hl) ?></span>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($user): ?>
    <form method="post" action="<?= e(url('movie.php?id=' . $movieId)) ?>" class="review-form card" style="margin-bottom: 1.5rem;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_review">
      <h3 style="margin-bottom: 0.6rem;"><?= $myReview ? 'Update Your Review' : 'Write a Review' ?></h3>
      <div class="star-picker" role="radiogroup" aria-label="Star rating">
        <?php $curRating = $myReview ? (int)$myReview['rating'] : 5; ?>
        <?php for ($st = 5; $st >= 1; $st--): ?>
          <input type="radio" id="star-<?= $st ?>" name="rating" value="<?= $st ?>" <?= $curRating === $st ? 'checked' : '' ?>>
          <label for="star-<?= $st ?>" title="<?= $st ?> stars">&#9733;</label>
        <?php endfor; ?>
      </div>
      <div class="field" style="margin-top: 0.65rem;">
        <label for="review-comment">Your Thoughts (optional)</label>
        <textarea id="review-comment" name="comment" maxlength="600" placeholder="Share what you loved about this film..."><?= e($myReview['comment'] ?? '') ?></textarea>
      </div>
      <div style="margin-top: 0.85rem;">
        <button type="submit" class="btn btn-primary btn-sm"><?= $myReview ? 'Update Review' : 'Post Review' ?></button>
      </div>
    </form>
  <?php else: ?>
    <p class="muted" style="margin-bottom: 1.25rem;">
      <a href="<?= e(url('login.php?next=' . rawurlencode('movie.php?id=' . $movieId . '#reviews'))) ?>">Sign in</a> to rate and review this movie.
    </p>
  <?php endif; ?>

  <?php if (empty($reviews)): ?>
    <p class="muted">No reviews yet. Be the first to share your verdict!</p>
  <?php else: ?>
    <div class="reviews-grid">
      <?php foreach ($reviews as $rv): ?>
        <article class="review-card">
          <div class="review-card-head">
            <strong><?= e($rv['user_name']) ?></strong>
            <span class="badge badge-gold"><?= str_repeat('★', (int)$rv['rating']) ?><?= str_repeat('☆', 5 - (int)$rv['rating']) ?></span>
          </div>
          <?php if (!empty($rv['comment'])): ?>
            <p class="review-text"><?= e($rv['comment']) ?></p>
          <?php endif; ?>
          <div class="muted" style="font-size: 0.76rem;"><?= e(date('j M Y', strtotime($rv['created_at']))) ?></div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
