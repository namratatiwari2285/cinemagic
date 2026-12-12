<?php
/**
 * Admin Dashboard: KPI cards, 7-day revenue bar chart, occupancy bars,
 * top 5 movies (30 days), nearly sold-out shows, and latest 10 bookings.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();
$pdo = db();

// KPI 1-3: Today's confirmed revenue, tickets sold, bookings count
$kpiToday = $pdo->query("
    SELECT
      COALESCE(SUM(CASE WHEN b.status = 'confirmed' THEN b.total_amount ELSE 0 END), 0) AS revenue_today,
      COUNT(CASE WHEN b.status = 'confirmed' THEN 1 END) AS bookings_today
    FROM bookings b
    WHERE DATE(b.created_at) = CURDATE()
")->fetch();

$ticketsToday = (int)$pdo->query("
    SELECT COUNT(bs.id)
    FROM booking_seats bs
    INNER JOIN bookings b ON b.id = bs.booking_id
    WHERE b.status = 'confirmed' AND DATE(b.created_at) = CURDATE()
")->fetchColumn();

$upcoming24h = (int)$pdo->query("
    SELECT COUNT(*)
    FROM shows
    WHERE is_active = 1
      AND show_time >= NOW()
      AND show_time <= DATE_ADD(NOW(), INTERVAL 24 HOUR)
")->fetchColumn();

$activeUsers = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE is_blocked = 0
")->fetchColumn();

// 7-day revenue bar chart (confirmed bookings only)
$revRows = $pdo->query("
    SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount), 0) AS rev
    FROM bookings
    WHERE status = 'confirmed'
      AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(created_at)
")->fetchAll();
$revMap = [];
foreach ($revRows as $r) {
    $revMap[$r['d']] = (float)$r['rev'];
}
$chartDays = [];
$maxRev = 1.0;
for ($i = 6; $i >= 0; $i--) {
    $ymd = date('Y-m-d', strtotime("-$i days"));
    $val = $revMap[$ymd] ?? 0.0;
    if ($val > $maxRev) {
        $maxRev = $val;
    }
    $chartDays[] = [
        'label' => date('D', strtotime($ymd)),
        'ymd'   => $ymd,
        'rev'   => $val,
    ];
}

// Upcoming shows occupancy (next 8 active shows)
$occShows = $pdo->query("
    SELECT s.id, s.show_time, m.title AS movie_title, sc.name AS screen_name,
           (sc.total_rows * sc.seats_per_row) AS capacity,
           COUNT(bs.id) AS sold
    FROM shows s
    INNER JOIN movies m ON m.id = s.movie_id
    INNER JOIN screens sc ON sc.id = s.screen_id
    LEFT JOIN booking_seats bs ON bs.show_id = s.id AND bs.active = 1
    WHERE s.is_active = 1 AND s.show_time >= NOW()
    GROUP BY s.id, s.show_time, m.title, sc.name, sc.total_rows, sc.seats_per_row
    ORDER BY s.show_time ASC
    LIMIT 8
")->fetchAll();

// Shows nearly sold out (>90% occupancy)
$nearlySoldOut = $pdo->query("
    SELECT s.id, s.show_time, m.title AS movie_title, sc.name AS screen_name,
           (sc.total_rows * sc.seats_per_row) AS capacity,
           COUNT(bs.id) AS sold,
           ROUND((COUNT(bs.id) * 100.0) / GREATEST(sc.total_rows * sc.seats_per_row, 1), 1) AS occ_pct
    FROM shows s
    INNER JOIN movies m ON m.id = s.movie_id
    INNER JOIN screens sc ON sc.id = s.screen_id
    LEFT JOIN booking_seats bs ON bs.show_id = s.id AND bs.active = 1
    WHERE s.is_active = 1 AND s.show_time >= NOW()
    GROUP BY s.id, s.show_time, m.title, sc.name, sc.total_rows, sc.seats_per_row
    HAVING occ_pct > 90
    ORDER BY occ_pct DESC, s.show_time ASC
")->fetchAll();

// Top 5 movies by revenue (last 30 days, confirmed only)
$topMovies = $pdo->query("
    SELECT m.id, m.title, COUNT(bs.id) AS tickets_sold, COALESCE(SUM(bs.price), 0) AS revenue
    FROM movies m
    INNER JOIN shows s ON s.movie_id = m.id
    INNER JOIN bookings b ON b.show_id = s.id AND b.status = 'confirmed' AND b.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    INNER JOIN booking_seats bs ON bs.booking_id = b.id AND bs.active = 1
    GROUP BY m.id, m.title
    ORDER BY revenue DESC
    LIMIT 5
")->fetchAll();

// Latest 10 bookings
$latestBookings = $pdo->query("
    SELECT b.id, b.booking_code, b.total_amount, b.status, b.created_at,
           u.name AS user_name, m.title AS movie_title, s.show_time
    FROM bookings b
    INNER JOIN users u ON u.id = b.user_id
    INNER JOIN shows s ON s.id = b.show_id
    INNER JOIN movies m ON m.id = s.movie_id
    ORDER BY b.created_at DESC, b.id DESC
    LIMIT 10
")->fetchAll();

$pageTitle = 'Admin Dashboard - CineMagic';
$isAdmin = true;
$activeNav = 'dashboard';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <h1>Dashboard</h1>
    <p class="muted">Live box-office overview (confirmed bookings only for revenue).</p>
  </div>
  <div class="actions-row">
    <a class="btn btn-primary" href="<?= e(url('admin/shows.php')) ?>">+ Schedule Show</a>
    <a class="btn btn-ghost" href="<?= e(url('admin/reports.php')) ?>">Open Reports</a>
  </div>
</div>

<section class="kpi-grid" aria-label="Key metrics">
  <div class="kpi-card">
    <div class="kpi-card-top">
      <div class="kpi-label">Today's Revenue</div>
      <span class="kpi-ico kpi-ico-blue" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
      </span>
    </div>
    <div class="kpi-value"><?= e(money($kpiToday['revenue_today'] ?? 0)) ?></div>
    <div class="kpi-sub">Confirmed box-office today</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-card-top">
      <div class="kpi-label">Tickets Sold Today</div>
      <span class="kpi-ico kpi-ico-purple" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/></svg>
      </span>
    </div>
    <div class="kpi-value"><?= $ticketsToday ?></div>
    <div class="kpi-sub">Seats reserved today</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-card-top">
      <div class="kpi-label">Bookings Today</div>
      <span class="kpi-ico kpi-ico-cyan" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/></svg>
      </span>
    </div>
    <div class="kpi-value"><?= (int)($kpiToday['bookings_today'] ?? 0) ?></div>
    <div class="kpi-sub">Completed orders</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-card-top">
      <div class="kpi-label">Shows Next 24h</div>
      <span class="kpi-ico kpi-ico-blue" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
      </span>
    </div>
    <div class="kpi-value"><?= $upcoming24h ?></div>
    <div class="kpi-sub">Scheduled screenings</div>
  </div>
  <div class="kpi-card">
    <div class="kpi-card-top">
      <div class="kpi-label">Active Users</div>
      <span class="kpi-ico kpi-ico-purple" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
      </span>
    </div>
    <div class="kpi-value"><?= $activeUsers ?></div>
    <div class="kpi-sub">Verified accounts</div>
  </div>
</section>

<!-- AI Demand & Dynamic Pricing Advisor (Responsive Card Grid) -->
<?php
  $sum7d = 0.0;
  foreach ($chartDays as $cd) { $sum7d += (float)$cd['rev']; }
  $avgDaily = $sum7d / 7.0;
  $last3Avg = (count($chartDays) >= 3) ? (($chartDays[4]['rev'] + $chartDays[5]['rev'] + $chartDays[6]['rev']) / 3.0) : $avgDaily;
  $growthFactor = $avgDaily > 0 ? max(0.85, min(1.35, $last3Avg / $avgDaily)) : 1.05;
  $forecast7d = round(max($sum7d, $avgDaily * 7 * $growthFactor), 2);
  $aiSuggestions = [];
  foreach (array_slice($occShows, 0, 6) as $os) {
      $cap = max(1, (int)$os['capacity']);
      $pct = round(((int)$os['sold'] / $cap) * 100, 1);
      if ($pct >= 85) {
          $aiSuggestions[] = [
              'movie'  => $os['movie_title'],
              'screen' => $os['screen_name'],
              'time'   => format_show_datetime($os['show_time']),
              'pct'    => $pct,
              'badge'  => 'badge-danger',
              'tag'    => 'Surge +15% / Add Show',
              'promo'  => null,
              'text'   => 'High demand — consider surge pricing or scheduling an additional screening.',
          ];
      } elseif ($pct >= 40) {
          $aiSuggestions[] = [
              'movie'  => $os['movie_title'],
              'screen' => $os['screen_name'],
              'time'   => format_show_datetime($os['show_time']),
              'pct'    => $pct,
              'badge'  => 'badge-ok',
              'tag'    => 'Optimal Pricing',
              'promo'  => null,
              'text'   => 'Healthy booking pace — current ticket pricing is performing well.',
          ];
      } else {
          $aiSuggestions[] = [
              'movie'  => $os['movie_title'],
              'screen' => $os['screen_name'],
              'time'   => format_show_datetime($os['show_time']),
              'pct'    => $pct,
              'badge'  => 'badge-warn',
              'tag'    => 'Flash Promo',
              'promo'  => 'MAGIC20',
              'text'   => 'Low occupancy — promote code MAGIC20 to boost seat fill before showtime.',
          ];
      }
  }
?>
<section class="card ai-advisor-section" style="margin-bottom: 1.5rem;">
  <div class="page-head" style="margin-bottom: 1rem;">
    <div>
      <div class="section-eyebrow">CineMagic AI Revenue Intelligence</div>
      <h2 style="margin: 0;">AI Demand &amp; Dynamic Pricing Advisor</h2>
    </div>
    <div class="forecast-pill">
      <span class="forecast-lbl">Next 7-Day Forecast</span>
      <strong class="mono"><?= e(money($forecast7d)) ?></strong>
    </div>
  </div>

  <?php if (empty($aiSuggestions)): ?>
    <p class="muted" style="margin: 0;">No upcoming shows to analyze right now.</p>
  <?php else: ?>
    <div class="ai-advisor-grid">
      <?php foreach ($aiSuggestions as $sg): ?>
        <article class="ai-advisor-card">
          <div class="ai-advisor-head">
            <div class="ai-advisor-ico" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v4"/><path d="m16.2 7.8 2.9-2.9"/><path d="M18 12h4"/><path d="m16.2 16.2 2.9 2.9"/><path d="M12 18v4"/><path d="m4.9 19.1 2.9-2.9"/><path d="M2 12h4"/><path d="m4.9 4.9 2.9 2.9"/></svg>
            </div>
            <span class="badge <?= e($sg['badge']) ?>"><?= e($sg['tag']) ?></span>
          </div>

          <h3 class="ai-advisor-movie"><?= e($sg['movie']) ?></h3>
          <div class="ai-advisor-meta">
            <span><?= e($sg['screen']) ?></span> &bull; <span><?= e($sg['time']) ?></span>
          </div>

          <div class="ai-advisor-occ">
            <div class="ai-advisor-occ-row">
              <span class="muted">Occupancy</span>
              <strong class="mono"><?= e($sg['pct']) ?>%</strong>
            </div>
            <div class="seats-bar" aria-hidden="true">
              <div class="seats-bar-fill <?= $sg['pct'] >= 85 ? 'level-danger' : ($sg['pct'] >= 40 ? 'level-ok' : 'level-warn') ?>" style="width: <?= max(5, min(100, (int)round($sg['pct']))) ?>%;"></div>
            </div>
          </div>

          <p class="ai-advisor-text"><?= e($sg['text']) ?></p>

          <?php if (!empty($sg['promo'])): ?>
            <div class="ai-advisor-foot">
              <span class="muted" style="font-size:0.75rem;">Suggested Promo</span>
              <span class="mono badge badge-gold"><?= e($sg['promo']) ?></span>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<div class="admin-two-col" style="margin-bottom: 1.25rem;">
  <section class="card">
    <h2>7-Day Revenue</h2>
    <div class="bar-chart" role="img" aria-label="Confirmed revenue for the last 7 days">
      <?php foreach ($chartDays as $day): ?>
        <?php $pct = $day['rev'] > 0 ? max(5, (int)round(($day['rev'] / $maxRev) * 100)) : 3; ?>
        <div class="bar-col" title="<?= e($day['ymd'] . ': ' . money($day['rev'])) ?>">
          <span class="bar-val"><?= $day['rev'] > 0 ? e(number_format($day['rev'], 0)) : '0' ?></span>
          <div class="bar-fill" style="height: <?= $pct ?>%;"></div>
          <span class="bar-lbl"><?= e($day['label']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <h2>Top 5 Movies (30 Days)</h2>
    <?php if (empty($topMovies)): ?>
      <p class="muted">No confirmed bookings in the last 30 days.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr><th>Movie</th><th>Tickets</th><th>Revenue</th></tr>
          </thead>
          <tbody>
            <?php foreach ($topMovies as $tm): ?>
              <tr>
                <td data-label="Movie"><?= e($tm['title']) ?></td>
                <td data-label="Tickets" class="mono"><?= (int)$tm['tickets_sold'] ?></td>
                <td data-label="Revenue" class="mono"><?= e(money($tm['revenue'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<div class="admin-two-col" style="margin-bottom: 1.25rem;">
  <section class="card">
    <h2>Upcoming Show Occupancy</h2>
    <?php if (empty($occShows)): ?>
      <p class="muted">No upcoming active shows.</p>
    <?php else: ?>
      <div class="form-grid" style="gap: 0.75rem;">
        <?php foreach ($occShows as $os): ?>
          <?php
            $cap = max(1, (int)$os['capacity']);
            $sold = (int)$os['sold'];
            $pct = round(($sold / $cap) * 100, 1);
            $lvl = $pct >= 90 ? 'danger' : ($pct >= 50 ? 'ok' : 'warn');
          ?>
          <div>
            <div style="display:flex; justify-content:space-between; gap:0.5rem; font-size:0.88rem;">
              <span><strong><?= e($os['movie_title']) ?></strong> &bull; <?= e($os['screen_name']) ?></span>
              <span class="mono"><?= $sold ?>/<?= $cap ?> (<?= $pct ?>%)</span>
            </div>
            <div class="muted" style="font-size:0.78rem; margin-bottom:0.25rem;"><?= e(format_show_datetime($os['show_time'])) ?></div>
            <div class="seats-bar"><div class="seats-bar-fill level-<?= $lvl ?>" style="width: <?= min(100, max(2, (int)round($pct))) ?>%;"></div></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Nearly Sold Out (&gt;90%)</h2>
    <?php if (empty($nearlySoldOut)): ?>
      <p class="muted">No upcoming shows are above 90% capacity right now.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr><th>Movie</th><th>Showtime</th><th>Occupancy</th></tr>
          </thead>
          <tbody>
            <?php foreach ($nearlySoldOut as $ns): ?>
              <tr>
                <td data-label="Movie"><?= e($ns['movie_title']) ?> (<?= e($ns['screen_name']) ?>)</td>
                <td data-label="Showtime"><?= e(format_show_datetime($ns['show_time'])) ?></td>
                <td data-label="Occupancy"><span class="badge badge-danger"><?= e($ns['occ_pct']) ?>% (<?= (int)$ns['sold'] ?>/<?= (int)$ns['capacity'] ?>)</span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<section class="card">
  <div class="page-head" style="margin-bottom: 0.75rem;">
    <h2 style="margin:0;">Latest 10 Bookings</h2>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/bookings.php')) ?>">View All Bookings</a>
  </div>
  <?php if (empty($latestBookings)): ?>
    <p class="muted">No bookings found.</p>
  <?php else: ?>
    <div class="table-scroll">
      <table class="data-table">
        <thead>
          <tr><th>Code</th><th>Customer</th><th>Movie</th><th>Showtime</th><th>Amount</th><th>Status</th><th>Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($latestBookings as $lb): ?>
            <tr>
              <td data-label="Code" class="mono"><?= e($lb['booking_code']) ?></td>
              <td data-label="Customer"><?= e($lb['user_name']) ?></td>
              <td data-label="Movie"><?= e($lb['movie_title']) ?></td>
              <td data-label="Showtime"><?= e(format_show_datetime($lb['show_time'])) ?></td>
              <td data-label="Amount" class="mono"><?= e(money($lb['total_amount'])) ?></td>
              <td data-label="Status">
                <span class="badge <?= $lb['status'] === 'confirmed' ? 'badge-ok' : 'badge-danger' ?>"><?= e(ucfirst($lb['status'])) ?></span>
              </td>
              <td data-label="Action">
                <a class="btn btn-ghost btn-sm" href="<?= e(url('ticket.php?code=' . rawurlencode($lb['booking_code']))) ?>">Ticket</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
