<?php
/**
 * CineMagic Home Page:
 * Automatic Cinematic Hero Slider (with Watch Trailer), Live Search Support,
 * Now Showing / Coming Soon Carousel with Star Ratings & Watchlist,
 * Real Redeemable Promo Codes, Upcoming Releases, Popular Genres & Why CineMagic.
 */

require_once __DIR__ . '/includes/auth.php';

$tab = ($_GET['tab'] ?? 'now') === 'coming' ? 'coming' : 'now';
$lang = trim((string)($_GET['lang'] ?? ''));
$genre = trim((string)($_GET['genre'] ?? ''));
$searchQ = trim((string)($_GET['q'] ?? ''));

$pdo = db();
$user = current_user();

// User's saved watchlist map
$watchlistMap = [];
if ($user) {
    $wlStmt = $pdo->prepare('SELECT movie_id FROM watchlist WHERE user_id = ?');
    $wlStmt->execute([(int)$user['id']]);
    foreach ($wlStmt->fetchAll(PDO::FETCH_COLUMN) as $mid) {
        $watchlistMap[(int)$mid] = true;
    }
}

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

// Apply active language/genre/search filters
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
if ($searchQ !== '') {
    $where = 'm.is_active = 1 AND (m.title LIKE ? OR m.genre LIKE ? OR m.language LIKE ?)';
    $like = '%' . $searchQ . '%';
    $params = [$like, $like, $like];
}

$sql = "SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.description, m.poster_url, m.trailer_url, m.release_date,
               ROUND(AVG(r.rating), 1) AS avg_rating, COUNT(r.id) AS review_count
        FROM movies m
        LEFT JOIN reviews r ON r.movie_id = m.id
        WHERE $where
        GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.description, m.poster_url, m.trailer_url, m.release_date
        ORDER BY m.release_date DESC, m.id ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movies = $stmt->fetchAll();

// Hero Featured Now Showing (top 4)
$featuredStmt = $pdo->prepare("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.description, m.poster_url, m.trailer_url, m.release_date,
           ROUND(AVG(r.rating), 1) AS avg_rating
    FROM movies m
    LEFT JOIN reviews r ON r.movie_id = m.id
    WHERE m.is_active = 1 AND EXISTS (
        SELECT 1 FROM shows s
        WHERE s.movie_id = m.id
          AND s.is_active = 1
          AND s.show_time > DATE_ADD(NOW(), INTERVAL ? MINUTE)
    )
    GROUP BY m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.description, m.poster_url, m.trailer_url, m.release_date
    ORDER BY m.release_date DESC, m.id ASC
    LIMIT 4
");
$featuredStmt->execute([BOOKING_CUTOFF_MINUTES]);
$featuredNow = $featuredStmt->fetchAll();

$upcomingMovies = $pdo->query("
    SELECT m.id, m.title, m.genre, m.language, m.duration_min, m.rating, m.description, m.poster_url, m.trailer_url, m.release_date
    FROM movies m
    WHERE m.is_active = 1 AND m.release_date IS NOT NULL AND m.release_date > CURDATE()
    ORDER BY m.release_date ASC, m.id ASC
    LIMIT 8
")->fetchAll();

$activeCoupons = $pdo->query("
    SELECT code, discount_type, discount_value, min_amount, max_discount, expires_at
    FROM coupons
    WHERE is_active = 1
      AND (expires_at IS NULL OR expires_at >= CURDATE())
      AND (max_users IS NULL OR used_count < max_users)
    ORDER BY id ASC
    LIMIT 4
")->fetchAll();

$screensList = $pdo->query("SELECT id, name, total_rows, seats_per_row FROM screens ORDER BY id ASC")->fetchAll();

$popularGenres = $pdo->query("
    SELECT m.genre, COUNT(*) AS movie_count
    FROM movies m
    WHERE m.is_active = 1 AND m.genre IS NOT NULL AND m.genre <> ''
    GROUP BY m.genre
    ORDER BY movie_count DESC, m.genre ASC
")->fetchAll();

// Build Hero Slides from real database movies
$heroSlides = [];
foreach ($featuredNow as $idx => $fm) {
    $embed = youtube_embed_url($fm['trailer_url'] ?? null);
    $heroSlides[] = [
        'kicker'      => $idx === 0 ? 'Featured Premiere' : ($idx === 1 ? 'Trending Now' : 'Now Playing in IMAX & Gold'),
        'title'       => $fm['title'],
        'description' => !empty($fm['description']) ? $fm['description'] : 'Experience cinema the way it was meant to be seen — reserve your preferred seats in seconds.',
        'meta'        => array_filter([
            $fm['avg_rating'] !== null ? ('★ ' . $fm['avg_rating'] . ' / 5') : null,
            $fm['genre'] ?: null,
            $fm['language'] ?: null,
            ((int)$fm['duration_min']) . ' min',
            $fm['rating'] ?: null,
        ]),
        'poster_url'  => $fm['poster_url'],
        'trailer'     => $embed,
        'cta_label'   => 'Book Tickets',
        'cta_href'    => url('movie.php?id=' . (int)$fm['id']),
        'sec_label'   => 'Explore All',
        'sec_href'    => '#discover-movies',
        'art_class'   => 'art-alt-' . ($idx % 3),
    ];
}
if (!empty($upcomingMovies)) {
    $up = $upcomingMovies[0];
    $relLabel = !empty($up['release_date']) ? ('Arriving ' . date('j M Y', strtotime($up['release_date']))) : 'Upcoming Release';
    $heroSlides[] = [
        'kicker'      => 'Upcoming Release · ' . $relLabel,
        'title'       => $up['title'],
        'description' => !empty($up['description']) ? $up['description'] : 'Get ready for one of the most anticipated releases arriving soon at CineMagic.',
        'meta'        => array_filter([
            $up['genre'] ?: null,
            $up['language'] ?: null,
            ((int)$up['duration_min']) . ' min',
            $up['rating'] ?: null,
        ]),
        'poster_url'  => $up['poster_url'],
        'trailer'     => youtube_embed_url($up['trailer_url'] ?? null),
        'cta_label'   => 'View Details',
        'cta_href'    => url('movie.php?id=' . (int)$up['id']),
        'sec_label'   => 'Coming Soon',
        'sec_href'    => url('index.php?tab=coming'),
        'art_class'   => 'art-alt-1',
    ];
}

$pageTitle = $tab === 'coming' ? 'Coming Soon - CineMagic' : 'CineMagic — Every Frame. Pure Magic.';
$activeNav = $tab;
$mainClass = 'is-home-main';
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

<!-- =========================================================================
     A. AUTOMATIC CINEMATIC HERO SLIDER
     ========================================================================= -->
<?php if ($searchQ === '' && !empty($heroSlides)): ?>
<section class="hero-section" aria-label="Featured cinema highlights">
  <div class="hero-slider" data-hero-slider tabindex="0" aria-roledescription="carousel" aria-label="Featured Movies Slider">
    <div class="hero-slides">
      <?php foreach ($heroSlides as $sIdx => $slide): ?>
        <?php
          $rawPoster = trim((string)($slide['poster_url'] ?? ''));
          $hasCustomPoster = $rawPoster !== '' && (preg_match('#^https?://#i', $rawPoster) || preg_match('#^assets/img/[a-zA-Z0-9._/-]+$#', $rawPoster));
        ?>
        <article class="hero-slide <?= $sIdx === 0 ? 'is-active' : '' ?>" aria-hidden="<?= $sIdx === 0 ? 'false' : 'true' ?>">
          <div class="hero-bg">
            <?php if ($hasCustomPoster): ?>
              <img class="hero-bg-img" src="<?= e(poster_src($rawPoster)) ?>" alt="" loading="<?= $sIdx === 0 ? 'eager' : 'lazy' ?>">
            <?php else: ?>
              <div class="hero-bg-art <?= e($slide['art_class']) ?>"></div>
            <?php endif; ?>
            <div class="hero-overlay"></div>
          </div>

          <div class="hero-inner">
            <div class="hero-copy">
              <div class="hero-kicker"><?= e($slide['kicker']) ?></div>
              <h1 class="hero-title"><?= e($slide['title']) ?></h1>
              <p class="hero-desc"><?= e($slide['description']) ?></p>

              <?php if (!empty($slide['meta'])): ?>
                <div class="hero-meta">
                  <?php foreach ($slide['meta'] as $tag): ?>
                    <span class="badge"><?= e($tag) ?></span>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <div class="actions-row">
                <a class="btn btn-primary btn-lg" href="<?= e($slide['cta_href']) ?>"><?= e($slide['cta_label']) ?> &rarr;</a>
                <?php if (!empty($slide['trailer'])): ?>
                  <button type="button"
                          class="btn btn-ghost btn-lg"
                          data-trailer-open
                          data-trailer-url="<?= e($slide['trailer']) ?>"
                          data-trailer-title="<?= e($slide['title']) ?> — Official Trailer">
                    &#9654; Watch Trailer
                  </button>
                <?php else: ?>
                  <a class="btn btn-ghost btn-lg" href="<?= e($slide['sec_href']) ?>"><?= e($slide['sec_label']) ?></a>
                <?php endif; ?>
              </div>
            </div>

            <div class="hero-poster-preview" aria-hidden="true">
              <img src="<?= e(poster_src($slide['poster_url'])) ?>"
                   alt=""
                   loading="<?= $sIdx === 0 ? 'eager' : 'lazy' ?>"
                   onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>

    <?php if (count($heroSlides) > 1): ?>
      <div class="hero-controls">
        <div class="hero-meta-bar">
          <span class="hero-counter" data-hero-counter>01 / <?= str_pad((string)count($heroSlides), 2, '0', STR_PAD_LEFT) ?></span>
          <div class="hero-dots" role="tablist" aria-label="Choose slide">
            <?php foreach ($heroSlides as $sIdx => $slide): ?>
              <button type="button"
                      class="hero-dot <?= $sIdx === 0 ? 'is-active' : '' ?>"
                      role="tab"
                      aria-selected="<?= $sIdx === 0 ? 'true' : 'false' ?>"
                      aria-label="Go to slide <?= $sIdx + 1 ?>: <?= e($slide['title']) ?>"></button>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="hero-thumbs" aria-label="Quick slide selector">
          <?php foreach ($heroSlides as $sIdx => $slide): ?>
            <button type="button"
                    class="hero-thumb <?= $sIdx === 0 ? 'is-active' : '' ?>"
                    data-hero-thumb="<?= $sIdx ?>"
                    aria-label="Jump to <?= e($slide['title']) ?>">
              <img src="<?= e(poster_src($slide['poster_url'])) ?>" alt="" decoding="async">
              <span><?= e($slide['title']) ?></span>
            </button>
          <?php endforeach; ?>
        </div>

        <div class="hero-arrows">
          <button type="button" class="hero-nav-btn hero-pause-btn" data-hero-toggle aria-label="Pause slideshow" title="Pause / Play slideshow">&#10074;&#10074;</button>
          <button type="button" class="hero-nav-btn hero-prev" aria-label="Previous slide">&#8592;</button>
          <button type="button" class="hero-nav-btn hero-next" aria-label="Next slide">&#8594;</button>
        </div>
      </div>
      <div class="hero-progress" aria-hidden="true">
        <div class="hero-progress-bar"></div>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<!-- =========================================================================
     B. MOVIE DISCOVERY & PREMIUM CAROUSEL
     ========================================================================= -->
<section id="discover-movies" class="home-controls reveal" aria-label="Movie filters">
  <div class="page-head" style="margin-bottom: 0.4rem;">
    <div>
      <div class="section-eyebrow"><?= $searchQ !== '' ? 'Search Results' : 'Box Office Lineup' ?></div>
      <h2>
        <?php if ($searchQ !== ''): ?>
          Results for &ldquo;<?= e($searchQ) ?>&rdquo;
        <?php else: ?>
          <?= $tab === 'coming' ? 'Coming Soon' : 'Now Showing' ?>
        <?php endif; ?>
      </h2>
      <p class="muted" style="margin: 0;">Pick a film, choose your tier &amp; snacks, and lock in your seats.</p>
    </div>

    <?php if ($searchQ !== ''): ?>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php')) ?>">&times; Clear Search</a>
    <?php else: ?>
      <div class="tab-bar" role="tablist" aria-label="Release status">
        <a role="tab" aria-selected="<?= $tab === 'now' ? 'true' : 'false' ?>"
           class="tab-link <?= $tab === 'now' ? 'active' : '' ?>"
           href="<?= e($buildFilterUrl('now', '', '')) ?>">Now Showing</a>
        <a role="tab" aria-selected="<?= $tab === 'coming' ? 'true' : 'false' ?>"
           class="tab-link <?= $tab === 'coming' ? 'active' : '' ?>"
           href="<?= e($buildFilterUrl('coming', '', '')) ?>">Coming Soon</a>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($searchQ === '' && (!empty($languages) || !empty($genres))): ?>
    <div class="filter-pills">
      <?php if (!empty($languages)): ?>
        <div class="chip-row" aria-label="Filter by language">
          <span class="muted" style="font-size: 0.84rem;">Language:</span>
          <a class="chip <?= $lang === '' ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, '', $genre)) ?>">All</a>
          <?php foreach ($languages as $l): ?>
            <a class="chip <?= $lang === $l ? 'active' : '' ?>" href="<?= e($buildFilterUrl($tab, $l, $genre)) ?>"><?= e($l) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($genres)): ?>
        <div class="chip-row" aria-label="Filter by genre">
          <span class="muted" style="font-size: 0.84rem;">Genre:</span>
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
  <section class="empty-state reveal">
    <h2>No matching movies found.</h2>
    <p class="muted">Try clearing your search or filters to browse all active screenings.</p>
    <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Show All Movies</a>
  </section>
<?php else: ?>
  <section class="filmstrip-wrap reveal" data-carousel aria-label="Movie carousel">
    <button type="button" class="carousel-btn carousel-prev" data-carousel-prev aria-label="Previous movies">&#8592;</button>
    <div class="filmstrip" id="movie-filmstrip" data-carousel-track tabindex="0" aria-label="Movies carousel. Use left and right arrow keys to scroll.">
      <?php foreach ($movies as $m): ?>
        <?php $isSaved = !empty($watchlistMap[(int)$m['id']]); ?>
        <article class="film-card">
          <div class="film-poster">
            <div class="film-poster-badges">
              <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                <?php if ($m['avg_rating'] !== null): ?>
                  <span class="badge badge-gold">&#9733; <?= e($m['avg_rating']) ?></span>
                <?php elseif (!empty($m['rating'])): ?>
                  <span class="badge badge-gold"><?= e($m['rating']) ?></span>
                <?php endif; ?>
                <?php if (!empty($m['language'])): ?>
                  <span class="badge"><?= e($m['language']) ?></span>
                <?php endif; ?>
              </div>
              <button type="button"
                      class="watchlist-btn <?= $isSaved ? 'is-saved' : '' ?>"
                      data-watchlist-toggle
                      data-movie-id="<?= (int)$m['id'] ?>"
                      aria-label="<?= $isSaved ? 'Remove from watchlist' : 'Save to watchlist' ?>"
                      title="<?= $isSaved ? 'Saved in Watchlist' : 'Save to Watchlist' ?>">&#10084;</button>
            </div>
            <img src="<?= e(poster_src($m['poster_url'])) ?>"
                 alt="<?= e($m['title']) ?> poster"
                 loading="lazy"
                 onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
          </div>
          <div class="film-body">
            <h3 class="film-title" title="<?= e($m['title']) ?>"><?= e($m['title']) ?></h3>
            <div class="film-meta">
              <?= (int)$m['duration_min'] ?> min
              <?php if (!empty($m['rating'])): ?>
                &bull; <?= e($m['rating']) ?>
              <?php endif; ?>
            </div>
            <?php if (!empty($m['genre'])): ?>
              <div><span class="badge"><?= e($m['genre']) ?></span></div>
            <?php endif; ?>
            <div class="film-actions">
              <a class="btn btn-primary btn-sm" href="<?= e(url('movie.php?id=' . (int)$m['id'])) ?>">
                <?= $tab === 'coming' ? 'View Details' : 'Book Now' ?>
              </a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <button type="button" class="carousel-btn carousel-next" data-carousel-next aria-label="Next movies">&#8594;</button>
  </section>
<?php endif; ?>

<!-- =========================================================================
     B2. AI MOOD MATCHER & PERSONALIZED RECOMMENDATIONS
     ========================================================================= -->
<?php if ($searchQ === ''): ?>
<section class="section-block reveal" id="ai-mood-section" aria-label="AI Mood Movie Recommender">
  <div class="page-head" style="margin-bottom: 0.85rem;">
    <div>
      <div class="section-eyebrow">&#10024; Powered by CineMagic AI Engine</div>
      <h2 style="margin-bottom: 0.2rem;">AI Mood &amp; Personal Matcher</h2>
      <p class="muted" style="margin: 0;">Pick your mood or use your viewing history — our AI scores every film in real time.</p>
    </div>
  </div>

  <div class="chip-row" id="ai-mood-pills" style="margin-bottom: 1.1rem;">
    <button type="button" class="chip active" data-ai-mood="foryou">&#10024; For You</button>
    <button type="button" class="chip" data-ai-mood="adrenaline">&#9889; Adrenaline Rush</button>
    <button type="button" class="chip" data-ai-mood="scifi">&#128640; Mind-Bending Sci-Fi</button>
    <button type="button" class="chip" data-ai-mood="family">&#128171; Feel-Good &amp; Family</button>
    <button type="button" class="chip" data-ai-mood="mystery">&#127769; Midnight Mystery</button>
    <button type="button" class="chip" data-ai-mood="romance">&#128155; Romantic Evening</button>
  </div>

  <div class="ai-reco-grid" id="ai-reco-grid">
    <div class="muted" style="font-size: 0.9rem;">Loading AI recommendations&hellip;</div>
  </div>
</section>
<?php endif; ?>

<!-- =========================================================================
     C. REAL REDEEMABLE PROMO CODES & SPECIAL OFFERS
     ========================================================================= -->
<?php if (!empty($activeCoupons)): ?>
<section class="section-block reveal" aria-label="Special offers and promo codes">
  <div class="section-eyebrow">Live Box-Office Deals</div>
  <h2>Active Promo Codes</h2>
  <p class="muted" style="margin: 0 0 1rem;">Copy any code below and apply it at seat checkout for instant savings.</p>

  <div class="coupon-grid">
    <?php foreach ($activeCoupons as $cp): ?>
      <?php
        $dealText = $cp['discount_type'] === 'percent'
            ? ((int)$cp['discount_value'] . '% OFF' . ($cp['max_discount'] ? ' (up to ' . money($cp['max_discount']) . ')' : ''))
            : (money($cp['discount_value']) . ' FLAT OFF');
      ?>
      <article class="promo-banner coupon-card">
        <div>
          <span class="badge badge-gold" style="margin-bottom: 0.65rem;">Redeemable at Checkout</span>
          <h3 style="margin-bottom: 0.35rem;"><?= e($dealText) ?></h3>
          <p class="muted" style="margin: 0; font-size: 0.88rem;">
            Min. order <?= e(money($cp['min_amount'])) ?>
            <?php if (!empty($cp['expires_at'])): ?>
              &bull; Valid till <?= e(date('j M Y', strtotime($cp['expires_at']))) ?>
            <?php endif; ?>
          </p>
        </div>
        <div class="coupon-footer">
          <span class="coupon-code-pill mono"><?= e($cp['code']) ?></span>
          <button type="button" class="btn btn-primary btn-sm" data-copy-code="<?= e($cp['code']) ?>">Copy Code</button>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- =========================================================================
     D. UPCOMING RELEASES
     ========================================================================= -->
<?php if ($tab === 'now' && $searchQ === '' && !empty($upcomingMovies)): ?>
  <section class="section-block reveal" aria-label="Upcoming releases">
    <div class="page-head" style="margin-bottom: 0.75rem;">
      <div>
        <div class="section-eyebrow">Arriving Soon</div>
        <h2>Upcoming Releases</h2>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php?tab=coming')) ?>">View All Upcoming &rarr;</a>
    </div>

    <div class="filmstrip-wrap" data-carousel>
      <button type="button" class="carousel-btn carousel-prev" data-carousel-prev aria-label="Previous upcoming movies">&#8592;</button>
      <div class="filmstrip" data-carousel-track tabindex="0" aria-label="Upcoming movies carousel">
        <?php foreach ($upcomingMovies as $um): ?>
          <?php $isSavedUp = !empty($watchlistMap[(int)$um['id']]); ?>
          <article class="film-card">
            <div class="film-poster">
              <div class="film-poster-badges">
                <span class="badge badge-warn">Coming Soon</span>
                <button type="button"
                        class="watchlist-btn <?= $isSavedUp ? 'is-saved' : '' ?>"
                        data-watchlist-toggle
                        data-movie-id="<?= (int)$um['id'] ?>"
                        aria-label="Save to watchlist">&#10084;</button>
              </div>
              <img src="<?= e(poster_src($um['poster_url'])) ?>"
                   alt="<?= e($um['title']) ?> poster"
                   loading="lazy"
                   onerror="this.onerror=null;this.src='<?= e($fallbackPoster) ?>';">
            </div>
            <div class="film-body">
              <h3 class="film-title" title="<?= e($um['title']) ?>"><?= e($um['title']) ?></h3>
              <div class="film-meta">
                <?= e($um['language'] ?: 'Feature') ?> &bull; <?= (int)$um['duration_min'] ?> min
              </div>
              <?php if (!empty($um['release_date'])): ?>
                <div class="mono" style="font-size: 0.78rem; color: var(--amber);">
                  Releases <?= e(date('j M Y', strtotime($um['release_date']))) ?>
                </div>
              <?php endif; ?>
              <div class="film-actions">
                <a class="btn btn-ghost btn-sm" href="<?= e(url('movie.php?id=' . (int)$um['id'])) ?>">View Details</a>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <button type="button" class="carousel-btn carousel-next" data-carousel-next aria-label="Next upcoming movies">&#8594;</button>
    </div>
  </section>
<?php endif; ?>

<!-- =========================================================================
     E. POPULAR GENRES
     ========================================================================= -->
<?php if (!empty($popularGenres)): ?>
  <section class="section-block reveal" aria-label="Browse by genre">
    <div class="section-eyebrow">Discover By Mood</div>
    <h2>Popular Genres</h2>
    <div class="genre-grid" style="margin-top: 1rem;">
      <?php foreach ($popularGenres as $pg): ?>
        <a class="genre-tile" href="<?= e($buildFilterUrl('now', '', (string)$pg['genre'])) ?>">
          <span class="genre-tile-name"><?= e($pg['genre']) ?></span>
          <span class="genre-tile-cta"><?= (int)$pg['movie_count'] ?> film<?= (int)$pg['movie_count'] === 1 ? '' : 's' ?> &rarr;</span>
        </a>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<!-- =========================================================================
     F. WHY CHOOSE CINEMAGIC?
     ========================================================================= -->
<section class="section-block reveal" aria-label="Why choose CineMagic">
  <div class="section-eyebrow">Every Frame. Pure Magic.</div>
  <h2>Why Choose Cine<span class="text-gradient">Magic</span></h2>

  <div class="feature-grid" style="margin-top: 1rem;">
    <div class="feature-card">
      <div class="feature-icon" aria-hidden="true">&#9733;</div>
      <h3>Classic, Prime &amp; Recliner Tiers</h3>
      <p>Choose your exact comfort tier on our live perspective seat map with automatic 12-second availability sync.</p>
    </div>
    <div class="feature-card">
      <div class="feature-icon" aria-hidden="true">&#127871;</div>
      <h3>Pre-Order Snacks &amp; Combos</h3>
      <p>Add butter popcorn, caramel tubs, nachos, or couple combos right during seat selection with zero counter queues.</p>
    </div>
    <div class="feature-card">
      <div class="feature-icon" aria-hidden="true">&#127903;</div>
      <h3>Promo Codes &amp; Instant QR</h3>
      <p>Apply real promo codes at checkout, pay via UPI or Card, and receive a printable QR digital pass instantly.</p>
    </div>
    <div class="feature-card">
      <div class="feature-icon" aria-hidden="true">&#128274;</div>
      <h3>Flexible Self-Cancellation</h3>
      <p>Plans changed? Cancel eligible bookings directly from My Tickets up to 2 hours before showtime.</p>
    </div>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
