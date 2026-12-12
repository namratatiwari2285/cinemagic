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
  <link rel="stylesheet" href="<?= e(url('assets/style.css?v=7')) ?>">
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
        <a href="<?= e(url('admin/index.php')) ?>" class="<?= $activeNav === 'dashboard' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg>
          <span>Dashboard</span>
        </a>
        <a href="<?= e(url('admin/movies.php')) ?>" class="<?= $activeNav === 'movies' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="2.18"/><line x1="7" y1="2" x2="7" y2="22"/><line x1="17" y1="2" x2="17" y2="22"/><line x1="2" y1="12" x2="22" y2="12"/><line x1="2" y1="7" x2="7" y2="7"/><line x1="2" y1="17" x2="7" y2="17"/><line x1="17" y1="17" x2="22" y2="17"/><line x1="17" y1="7" x2="22" y2="7"/></svg>
          <span>Movies</span>
        </a>
        <a href="<?= e(url('admin/shows.php')) ?>" class="<?= $activeNav === 'shows' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          <span>Shows</span>
        </a>
        <a href="<?= e(url('admin/screens.php')) ?>" class="<?= $activeNav === 'screens' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
          <span>Screens</span>
        </a>
        <a href="<?= e(url('admin/bookings.php')) ?>" class="<?= $activeNav === 'bookings' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>
          <span>Bookings</span>
        </a>
        <a href="<?= e(url('admin/checkin.php')) ?>" class="<?= $activeNav === 'checkin' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><path d="m9 12 2 2 4-4"/></svg>
          <span>Gate Check-In</span>
        </a>
        <a href="<?= e(url('admin/coupons.php')) ?>" class="<?= $activeNav === 'coupons' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82Z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
          <span>Coupons</span>
        </a>
        <a href="<?= e(url('admin/users.php')) ?>" class="<?= $activeNav === 'users' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
          <span>Users</span>
        </a>
        <a href="<?= e(url('admin/reports.php')) ?>" class="<?= $activeNav === 'reports' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
          <span>Reports</span>
        </a>
        <a href="<?= e(url('admin/audit.php')) ?>" class="<?= $activeNav === 'audit' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/></svg>
          <span>Audit Log</span>
        </a>
        <a href="<?= e(url('admin/dbms.php')) ?>" class="<?= $activeNav === 'dbms' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
          <span>Run Query</span>
        </a>
        <a href="<?= e(url('admin/exhibition.php')) ?>" class="<?= $activeNav === 'exhibition' ? 'active' : '' ?>">
          <svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
          <span>Exhibition Mode</span>
        </a>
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
