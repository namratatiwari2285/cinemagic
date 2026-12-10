<?php
/**
 * Shared HTML <head>, live cinematic background, CineMagic brand icon,
 * live movie search bar, navigation (public + admin variants), and flash container.
 */

$user = current_user();
$isAdminPage = !empty($isAdmin);
$pageTitle = $pageTitle ?? ($isAdminPage ? 'Admin - CineMagic' : 'CineMagic — Every Frame. Pure Magic.');
$activeNav = $activeNav ?? '';
$bodyClass = $bodyClass ?? ($isAdminPage ? 'is-admin' : 'is-public');
$mainClass = $mainClass ?? '';
$csrfTokenValue = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= e($pageTitle) ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/favicon.svg')) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= e(url('assets/style.css?v=6')) ?>">
</head>
<body class="<?= e($bodyClass) ?>"
      data-csrf="<?= e($csrfTokenValue) ?>"
      data-search-url="<?= e(url('api/search.php')) ?>"
      data-watchlist-url="<?= e(url('api/watchlist.php')) ?>"
      data-cinebot-url="<?= e(url('api/cinebot.php')) ?>"
      data-recommend-url="<?= e(url('api/recommend.php')) ?>"
      data-login-url="<?= e(url('login.php')) ?>">
  <a class="skip-link" href="#main-content">Skip to content</a>

  <!-- Live Cinematic Animated Background -->
  <div class="cinematic-bg" aria-hidden="true">
    <div class="cinematic-wave wave-1"></div>
    <div class="cinematic-wave wave-2"></div>
    <div class="cinematic-wave wave-3"></div>
    <div class="cinematic-sheen"></div>
    <canvas id="reelora-particles" class="cinematic-particles"></canvas>
    <div class="cinematic-grain"></div>
  </div>

<?php if ($isAdminPage): ?>
  <header class="admin-topbar">
    <button type="button" class="btn btn-ghost btn-sm nav-toggle" id="admin-menu-toggle" aria-expanded="false" aria-controls="admin-sidebar" aria-label="Toggle admin menu">
      <span aria-hidden="true">&#9776;</span> Menu
    </button>
    <a class="brand" href="<?= e(url('admin/index.php')) ?>">
      <?= cinemagic_icon_svg(30) ?>
      <span>Cine<span class="brand-dot">Magic</span> <small>ADMIN</small></span>
    </a>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php')) ?>">Public Site</a>
  </header>

  <div class="admin-shell">
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation">
      <div class="sidebar-brand">
        <a class="brand" href="<?= e(url('admin/index.php')) ?>">
          <?= cinemagic_icon_svg(32) ?>
          <span>Cine<span class="brand-dot">Magic</span> <small>ADMIN</small></span>
        </a>
      </div>

      <nav class="sidebar-nav">
        <a href="<?= e(url('admin/index.php')) ?>" class="<?= $activeNav === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
        <a href="<?= e(url('admin/movies.php')) ?>" class="<?= $activeNav === 'movies' ? 'active' : '' ?>">Movies</a>
        <a href="<?= e(url('admin/shows.php')) ?>" class="<?= $activeNav === 'shows' ? 'active' : '' ?>">Shows</a>
        <a href="<?= e(url('admin/screens.php')) ?>" class="<?= $activeNav === 'screens' ? 'active' : '' ?>">Screens</a>
        <a href="<?= e(url('admin/bookings.php')) ?>" class="<?= $activeNav === 'bookings' ? 'active' : '' ?>">Bookings</a>
        <a href="<?= e(url('admin/checkin.php')) ?>" class="<?= $activeNav === 'checkin' ? 'active' : '' ?>">Gate Check-In</a>
        <a href="<?= e(url('admin/coupons.php')) ?>" class="<?= $activeNav === 'coupons' ? 'active' : '' ?>">Coupons</a>
        <a href="<?= e(url('admin/users.php')) ?>" class="<?= $activeNav === 'users' ? 'active' : '' ?>">Users</a>
        <a href="<?= e(url('admin/reports.php')) ?>" class="<?= $activeNav === 'reports' ? 'active' : '' ?>">Reports</a>
        <a href="<?= e(url('admin/audit.php')) ?>" class="<?= $activeNav === 'audit' ? 'active' : '' ?>">Audit Log</a>
        <a href="<?= e(url('admin/dbms.php')) ?>" class="<?= $activeNav === 'dbms' ? 'active' : '' ?>">Run Query</a>
        <a href="<?= e(url('admin/exhibition.php')) ?>" class="<?= $activeNav === 'exhibition' ? 'active' : '' ?>">Exhibition Mode &#9733;</a>
      </nav>

      <div class="sidebar-footer">
        <div class="sidebar-user">
          <div class="muted" style="font-size: 0.78rem;">Signed in as</div>
          <strong><?= e($user['name'] ?? '') ?></strong>
        </div>
        <div class="sidebar-actions">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('index.php')) ?>">Public Site</a>
          <form method="post" action="<?= e(url('logout.php')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-danger btn-sm">Logout</button>
          </form>
        </div>
      </div>
    </aside>

    <main id="main-content" class="admin-main" tabindex="-1">
      <?= show_flash() ?>
<?php else: ?>
  <header class="site-header">
    <div class="container nav-bar">
      <a class="brand" href="<?= e(url('index.php')) ?>">
        <?= cinemagic_icon_svg(34) ?>
        <span>Cine<span class="brand-dot">Magic</span></span>
      </a>

      <!-- Live Movie Search Bar -->
      <div class="nav-search" role="search">
        <form action="<?= e(url('index.php')) ?>" method="get" class="nav-search-form" autocomplete="off">
          <input type="search"
                 id="live-search-input"
                 name="q"
                 value="<?= e((string)($_GET['q'] ?? '')) ?>"
                 placeholder="Search movies, genres, languages..."
                 aria-label="Search movies"
                 aria-autocomplete="list"
                 aria-controls="live-search-results">
          <button type="submit" class="nav-search-btn" aria-label="Search">&#128269;</button>
        </form>
        <div id="live-search-results" class="search-dropdown" role="listbox" aria-label="Search suggestions"></div>
      </div>

      <button type="button" class="btn btn-ghost btn-sm nav-toggle" id="public-menu-toggle" aria-expanded="false" aria-controls="public-nav" aria-label="Toggle navigation menu">
        <span aria-hidden="true">&#9776;</span>
      </button>

      <nav class="main-nav" id="public-nav" aria-label="Main navigation">
        <a href="<?= e(url('index.php')) ?>" class="<?= $activeNav === 'now' ? 'active' : '' ?>">Now Showing</a>
        <a href="<?= e(url('index.php?tab=coming')) ?>" class="<?= $activeNav === 'coming' ? 'active' : '' ?>">Coming Soon</a>
        <?php if ($user): ?>
          <a href="<?= e(url('watchlist.php')) ?>" class="<?= $activeNav === 'watchlist' ? 'active' : '' ?>">Watchlist</a>
          <a href="<?= e(url('my-tickets.php')) ?>" class="<?= $activeNav === 'tickets' ? 'active' : '' ?>">My Tickets</a>
          <?php if ($user['role'] === 'admin'): ?>
            <a href="<?= e(url('admin/index.php')) ?>" class="nav-admin-link">Admin</a>
          <?php endif; ?>
        <?php endif; ?>

        <div class="nav-account">
          <?php if ($user): ?>
            <span class="nav-user-name"><?= e($user['name']) ?></span>
            <form method="post" action="<?= e(url('logout.php')) ?>" class="inline-form">
              <?= csrf_field() ?>
              <button type="submit" class="btn btn-ghost btn-sm">Logout</button>
            </form>
          <?php else: ?>
            <a href="<?= e(url('login.php')) ?>" class="btn btn-ghost btn-sm <?= $activeNav === 'login' ? 'active' : '' ?>">Sign In</a>
            <a href="<?= e(url('register.php')) ?>" class="btn btn-primary btn-sm <?= $activeNav === 'register' ? 'active' : '' ?>">Register</a>
          <?php endif; ?>
        </div>
      </nav>
    </div>

    <?php if (!empty($bookingStep)): ?>
      <?php
        $steps = [1 => 'Movie', 2 => 'Time', 3 => 'Seats', 4 => 'Ticket'];
      ?>
      <div class="booking-progress" aria-label="Booking progress">
        <div class="container">
          <ol class="progress-steps">
            <?php foreach ($steps as $num => $label): ?>
              <?php
                $stateClass = $num < (int)$bookingStep ? 'done' : ($num === (int)$bookingStep ? 'current' : 'upcoming');
              ?>
              <li class="progress-step <?= $stateClass ?>">
                <span class="step-dot"><?= (int)$num ?></span>
                <span class="step-label"><?= e($label) ?></span>
              </li>
            <?php endforeach; ?>
          </ol>
        </div>
      </div>
    <?php endif; ?>
  </header>

  <main id="main-content" class="site-main <?= e($mainClass) ?>" tabindex="-1">
    <div class="container">
      <?= show_flash() ?>
<?php endif; ?>
