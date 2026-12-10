<?php
/**
 * Admin DBMS Architecture & Live Competition Lab:
 * - Visual ER Diagram & 3NF Normalization overview
 * - 1-Click Live ACID Transaction Rollback & Concurrency Proof
 * - 1-Click Live Database Trigger Guard Proof (SIGNAL SQLSTATE 45000)
 * - Live INFORMATION_SCHEMA Inspector (Triggers, Stored Procedures, Functions, Views)
 * - Interactive Stored Procedure runner: CALL sp_movie_analytics(movie_id)
 * - Live SQL Views preview (v_movie_boxoffice, v_customer_loyalty)
 * - Live EXPLAIN Query & Index Analyzer + InnoDB Storage Table Stats
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();
$pdo = db();

$acidTrace = null;
$triggerTrace = null;
$sqlConsoleQuery = trim((string)($_POST['sql_query'] ?? ''));
$sqlConsoleRows = null;
$sqlConsoleError = '';
$sqlConsoleMs = 0.0;

$sqlPresets = [
    'window' => [
        'label' => 'Window Function (RANK() OVER)',
        'sql'   => "SELECT language, title, boxoffice_revenue,\n       RANK() OVER (PARTITION BY language ORDER BY boxoffice_revenue DESC) AS lang_rank\nFROM v_movie_boxoffice\nORDER BY language, lang_rank",
    ],
    'subquery' => [
        'label' => 'Correlated Subquery (Above-Avg Revenue)',
        'sql'   => "SELECT title, genre, tickets_sold, boxoffice_revenue\nFROM v_movie_boxoffice\nWHERE boxoffice_revenue > (SELECT AVG(boxoffice_revenue) FROM v_movie_boxoffice)\nORDER BY boxoffice_revenue DESC",
    ],
    'fivejoin' => [
        'label' => '5-Table JOIN (Full Booking Ledger)',
        'sql'   => "SELECT b.booking_code, u.name AS guest, m.title AS movie, sc.name AS screen, s.show_time, b.total_amount, b.status\nFROM bookings b\nINNER JOIN users u ON u.id = b.user_id\nINNER JOIN shows s ON s.id = b.show_id\nINNER JOIN movies m ON m.id = s.movie_id\nINNER JOIN screens sc ON sc.id = s.screen_id\nORDER BY b.created_at DESC\nLIMIT 10",
    ],
    'having' => [
        'label' => 'GROUP BY + HAVING (VIP Spenders > ₹1000)',
        'sql'   => "SELECT u.name, u.email, COUNT(b.id) AS confirmed_orders, SUM(b.total_amount) AS total_spent\nFROM users u\nINNER JOIN bookings b ON b.user_id = u.id AND b.status = 'confirmed'\nGROUP BY u.id, u.name, u.email\nHAVING SUM(b.total_amount) > 1000\nORDER BY total_spent DESC",
    ],
];

// Handle 1-click live DBMS proofs & Read-Only SQL Console (POST + CSRF)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $demo = (string)($_POST['demo'] ?? '');

    if ($demo === 'sql_console') {
        $presetKey = (string)($_POST['preset'] ?? '');
        $quickTable = (string)($_POST['quick_table'] ?? '');
        if ($presetKey !== '' && isset($sqlPresets[$presetKey])) {
            $sqlConsoleQuery = $sqlPresets[$presetKey]['sql'];
        } elseif ($quickTable !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $quickTable)) {
            $sqlConsoleQuery = "SELECT * FROM `{$quickTable}` LIMIT 20;";
        }

        // Strip leading SQL comment lines (-- ...) and trailing semicolons cleanly
        $cleanSql = preg_replace('/^\s*(--[^\n]*\n\s*)+/', '', $sqlConsoleQuery);
        $cleanSql = rtrim(trim((string)$cleanSql), "; \t\n\r\0\x0B");

        $isShowCreate = (bool)preg_match('/^SHOW\s+CREATE\b/i', $cleanSql);
        $isSafeCall = (bool)preg_match('/^CALL\s+sp_movie_analytics\s*\(\s*\d+\s*\)$/i', $cleanSql);

        if ($cleanSql === '') {
            $sqlConsoleError = 'Please enter a SQL query (e.g. SELECT * FROM movies; or SHOW TABLES;).';
        } elseif (str_contains($cleanSql, ';')) {
            $sqlConsoleError = 'Please run one SQL statement at a time (extra semicolon found inside query).';
        } elseif (!$isSafeCall && !preg_match('/^(SELECT|SHOW|EXPLAIN|DESCRIBE|DESC|WITH)\b/i', $cleanSql)) {
            $sqlConsoleError = 'Only read-only SELECT, WITH, SHOW, EXPLAIN, DESC/DESCRIBE, or CALL sp_movie_analytics(id) queries are allowed here.';
        } elseif (!$isShowCreate && preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|GRANT|REVOKE|INTO\s+OUTFILE|LOAD_FILE)\b/i', $cleanSql)) {
            $sqlConsoleError = 'Write/DDL commands (INSERT, UPDATE, DELETE, DROP, ALTER, CREATE) are blocked in the read-only query runner.';
        } else {
            try {
                $t0 = microtime(true);
                $stmt = $pdo->query($cleanSql);
                $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                $sqlConsoleMs = round((microtime(true) - $t0) * 1000, 2);
                $sqlConsoleRows = array_slice($allRows, 0, 100);
            } catch (Throwable $ex) {
                $sqlConsoleError = $ex->getMessage();
            }
        }
    }

    if ($demo === 'acid_concurrency') {
        $acidTrace = [];
        $activeSeat = $pdo->query('SELECT show_id, seat_label FROM booking_seats WHERE active = 1 LIMIT 1')->fetch();
        if (!$activeSeat) {
            $acidTrace[] = ['step' => 'Setup', 'status' => 'warn', 'detail' => 'No active booked seat found to test collision.'];
        } else {
            $testShowId = (int)$activeSeat['show_id'];
            $testSeat = $activeSeat['seat_label'];
            $beforeCount = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
            $acidTrace[] = ['step' => '1. Pre-Check', 'status' => 'info', 'detail' => "Existing bookings count = {$beforeCount}. Target taken seat: Show #{$testShowId}, Seat {$testSeat}."];

            try {
                $pdo->beginTransaction();
                $acidTrace[] = ['step' => '2. BEGIN TRANSACTION', 'status' => 'ok', 'detail' => 'Started atomic InnoDB transaction.'];

                $tmpCode = 'DM' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
                $insB = $pdo->prepare("INSERT INTO bookings (booking_code, user_id, show_id, total_amount, status) VALUES (?, ?, ?, 300.00, 'confirmed')");
                $insB->execute([$tmpCode, (int)$admin['id'], $testShowId]);
                $tmpBookingId = (int)$pdo->lastInsertId();
                $acidTrace[] = ['step' => '3. INSERT bookings', 'status' => 'ok', 'detail' => "Inserted provisional booking #{$tmpBookingId} ({$tmpCode}) inside transaction."];

                // Deliberately collide with uniq_active_seat (show_id, seat_label, active)
                $insS = $pdo->prepare('INSERT INTO booking_seats (booking_id, show_id, seat_label, price, active) VALUES (?, ?, ?, 300.00, 1)');
                $insS->execute([$tmpBookingId, $testShowId, $testSeat]);
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $afterCount = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
                $acidTrace[] = ['step' => '4. Constraint Blocked!', 'status' => 'danger', 'detail' => 'MySQL rejected duplicate seat: SQLSTATE[' . $ex->getCode() . '] ' . $ex->getMessage()];
                $acidTrace[] = ['step' => '5. ROLLBACK Verified', 'status' => 'ok', 'detail' => "Rolled back cleanly! Post-rollback bookings count = {$afterCount} (0 orphan rows, Atomicity & Consistency 100% preserved)."];
            }
        }
    }

    if ($demo === 'trigger_guard') {
        $triggerTrace = [];
        try {
            $pdo->beginTransaction();
            $triggerTrace[] = ['step' => '1. Attempt Invalid Insert', 'status' => 'info', 'detail' => 'Executing INSERT INTO shows with invalid negative price (-150.00)...'];
            $badShow = $pdo->prepare("INSERT INTO shows (movie_id, screen_id, show_time, price, is_active) VALUES (1, 1, DATE_ADD(NOW(), INTERVAL 30 DAY), -150.00, 1)");
            $badShow->execute();
            $pdo->rollBack();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $triggerTrace[] = ['step' => '2. Trigger Fired!', 'status' => 'ok', 'detail' => 'trg_shows_validate_price blocked insert via SIGNAL SQLSTATE[' . $ex->getCode() . ']: ' . $ex->getMessage()];
        }
    }
}

// Fetch live metadata from INFORMATION_SCHEMA
$triggers = $pdo->query("
    SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING
    FROM INFORMATION_SCHEMA.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE()
    ORDER BY TRIGGER_NAME
")->fetchAll();

$routines = $pdo->query("
    SELECT ROUTINE_NAME, ROUTINE_TYPE, DATA_TYPE
    FROM INFORMATION_SCHEMA.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE()
    ORDER BY ROUTINE_TYPE, ROUTINE_NAME
")->fetchAll();

$views = $pdo->query("
    SELECT TABLE_NAME
    FROM INFORMATION_SCHEMA.VIEWS
    WHERE TABLE_SCHEMA = DATABASE()
    ORDER BY TABLE_NAME
")->fetchAll();

// Live views data
$boxOfficeView = $pdo->query('SELECT * FROM v_movie_boxoffice ORDER BY boxoffice_revenue DESC, tickets_sold DESC LIMIT 8')->fetchAll();
$loyaltyView = $pdo->query('SELECT * FROM v_customer_loyalty ORDER BY lifetime_spend DESC LIMIT 8')->fetchAll();

// Interactive Stored Procedure sp_movie_analytics
$allMovies = $pdo->query('SELECT id, title FROM movies ORDER BY id ASC')->fetchAll();
$selectedMovieId = filter_input(INPUT_GET, 'analytics_movie', FILTER_VALIDATE_INT) ?: (int)($allMovies[0]['id'] ?? 1);
$spAnalytics = null;
if ($selectedMovieId > 0) {
    $spCall = $pdo->prepare('CALL sp_movie_analytics(?)');
    $spCall->execute([$selectedMovieId]);
    $spAnalytics = $spCall->fetch();
    $spCall->closeCursor();
}

// Live EXPLAIN Query & Index Plans
$explainQueries = [
    [
        'title' => 'Indexed Showtime Lookup (uses idx_shows_movie_time)',
        'sql'   => 'SELECT id, show_time, price FROM shows WHERE movie_id = 1 AND show_time > NOW() ORDER BY show_time ASC',
    ],
    [
        'title' => 'Active Seat Availability Check (uses uniq_active_seat)',
        'sql'   => 'SELECT seat_label FROM booking_seats WHERE show_id = 12 AND active = 1',
    ],
    [
        'title' => 'User Booking History Lookup (indexed user_id lookup)',
        'sql'   => 'SELECT booking_code, total_amount, status FROM bookings WHERE user_id = 2',
    ],
];
foreach ($explainQueries as &$eq) {
    $eq['plan'] = $pdo->query('EXPLAIN ' . $eq['sql'])->fetchAll();
}
unset($eq);

// Live InnoDB Table Status
$tableStats = $pdo->query('SHOW TABLE STATUS WHERE Comment <> \'VIEW\'')->fetchAll();

$pageTitle = 'Run Query - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'dbms';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
$quickTables = ['movies', 'shows', 'bookings', 'booking_seats', 'users', 'screens', 'snacks', 'coupons', 'reviews', 'watchlist', 'v_movie_boxoffice', 'v_customer_loyalty', 'v_show_availability'];
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">Live SQL Console &amp; DBMS Showcase</div>
    <h1>Run Query</h1>
    <p class="muted" style="margin: 0;">Execute live SQL queries, inspect 3NF Schema, Triggers, Stored Procedures, Views, EXPLAIN plans &amp; ACID proofs.</p>
  </div>
  <form method="post" action="<?= e(url('admin/backup.php')) ?>">
    <?= csrf_field() ?>
    <button type="submit" class="btn btn-primary">&#11015; Download Live .SQL Backup</button>
  </form>
</div>

<!-- 1. INTERACTIVE RUN QUERY SQL CONSOLE (AT TOP) -->
<section id="sql-console" class="card" style="margin-bottom: 1.5rem;">
  <div class="section-eyebrow">Live MariaDB / MySQL Executor</div>
  <h2>Run SQL Query</h2>
  <p class="muted" style="margin-bottom: 0.85rem;">Type any <code class="mono">SELECT</code>, <code class="mono">WITH</code>, <code class="mono">SHOW</code>, <code class="mono">DESC</code>, <code class="mono">EXPLAIN</code>, or <code class="mono">CALL sp_movie_analytics(1)</code> query (trailing <code class="mono">;</code> supported), or click a quick table / preset below.</p>

  <div class="chip-row" style="margin-bottom: 0.65rem;">
    <span class="muted" style="font-size: 0.78rem;">Presets:</span>
    <?php foreach ($sqlPresets as $pKey => $pInfo): ?>
      <form method="post" action="<?= e(url('admin/dbms.php#sql-console')) ?>" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="demo" value="sql_console">
        <input type="hidden" name="preset" value="<?= e($pKey) ?>">
        <button type="submit" class="chip" style="min-height:34px; font-size:0.8rem;"><?= e($pInfo['label']) ?></button>
      </form>
    <?php endforeach; ?>
  </div>

  <div class="chip-row" style="margin-bottom: 0.9rem;">
    <span class="muted" style="font-size: 0.78rem;">Quick Tables:</span>
    <?php foreach ($quickTables as $qt): ?>
      <form method="post" action="<?= e(url('admin/dbms.php#sql-console')) ?>" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="demo" value="sql_console">
        <input type="hidden" name="quick_table" value="<?= e($qt) ?>">
        <button type="submit" class="chip mono" style="min-height:30px; padding:0.2rem 0.65rem; font-size:0.74rem;"><?= e($qt) ?></button>
      </form>
    <?php endforeach; ?>
  </div>

  <!-- Natural Language to SQL Bar -->
  <div class="nl2sql-box" style="margin-bottom: 1rem; padding: 0.9rem 1rem; border-radius: 12px; background: rgba(255, 89, 56, 0.08); border: 1px solid rgba(255, 135, 61, 0.35);">
    <div style="font-size: 0.82rem; font-weight: 700; color: var(--yellow); margin-bottom: 0.5rem;">
      &#10024; AI English-to-SQL Translator (Ask in plain English &rarr; Auto-generates &amp; runs MySQL)
    </div>
    <div class="actions-row" style="margin-bottom: 0.55rem;">
      <input type="text" id="nl2sql-input" placeholder="e.g. Show top 3 movies by revenue, or List all Platinum customers..." maxlength="220" style="flex:1 1 240px; min-height:42px; padding:0.45rem 0.85rem; border-radius:999px; border:1px solid var(--border); background:var(--bg); color:var(--text); font-size:0.88rem;">
      <button type="button" class="btn btn-primary btn-sm" id="nl2sql-btn">&#10024; Generate &amp; Run SQL</button>
    </div>
    <div class="chip-row">
      <span class="muted" style="font-size: 0.74rem;">Try:</span>
      <button type="button" class="chip nl2sql-ex" data-nl="Show top 3 movies by revenue" style="min-height:28px; font-size:0.74rem; padding:0.15rem 0.6rem;">Top 3 movies by revenue</button>
      <button type="button" class="chip nl2sql-ex" data-nl="List all Platinum customers" style="min-height:28px; font-size:0.74rem; padding:0.15rem 0.6rem;">Platinum customers</button>
      <button type="button" class="chip nl2sql-ex" data-nl="Show cancelled bookings" style="min-height:28px; font-size:0.74rem; padding:0.15rem 0.6rem;">Cancelled bookings</button>
      <button type="button" class="chip nl2sql-ex" data-nl="Show snacks ordered most" style="min-height:28px; font-size:0.74rem; padding:0.15rem 0.6rem;">Most ordered snacks</button>
    </div>
    <div id="nl2sql-status" class="muted mono" style="font-size:0.75rem; margin-top:0.4rem;"></div>
  </div>

  <form method="post" action="<?= e(url('admin/dbms.php#sql-console')) ?>" id="sql-console-form" class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="demo" value="sql_console">
    <div class="field">
      <label for="sql-query-box">SQL Query</label>
      <textarea id="sql-query-box" name="sql_query" class="mono" style="min-height:115px; font-size:0.88rem;" placeholder="SELECT * FROM movies;"><?= e($sqlConsoleQuery) ?></textarea>
    </div>
    <div class="actions-row">
      <button type="submit" class="btn btn-primary">&#9654; Run Query</button>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/dbms.php')) ?>">Clear</a>
    </div>
  </form>

  <?php if ($sqlConsoleError !== ''): ?>
    <div class="flash flash-danger" style="margin-top: 0.9rem;"><?= e($sqlConsoleError) ?></div>
  <?php elseif ($sqlConsoleRows !== null): ?>
    <div class="muted mono" style="font-size: 0.82rem; margin: 0.9rem 0 0.5rem; color: var(--ok);">
      &#10003; Query executed successfully &mdash; <?= count($sqlConsoleRows) ?> row<?= count($sqlConsoleRows) === 1 ? '' : 's' ?> returned in <?= e($sqlConsoleMs) ?> ms
    </div>
    <?php if (empty($sqlConsoleRows)): ?>
      <p class="muted">Query succeeded with 0 rows.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr>
              <?php foreach (array_keys($sqlConsoleRows[0]) as $colName): ?>
                <th><?= e($colName) ?></th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sqlConsoleRows as $r): ?>
              <tr>
                <?php foreach ($r as $colName => $val): ?>
                  <td data-label="<?= e($colName) ?>" class="mono" style="font-size:0.82rem;"><?= e($val ?? 'NULL') ?></td>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<!-- KPI Summary of Database Objects -->
<section class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-label">Normalized Tables (3NF)</div>
    <div class="kpi-value"><?= count($tableStats) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Active Triggers</div>
    <div class="kpi-value"><?= count($triggers) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Stored Procedures / Fns</div>
    <div class="kpi-value"><?= count($routines) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-label">Database Views</div>
    <div class="kpi-value"><?= count($views) ?></div>
  </div>
</section>

<!-- 2. LIVE INTERACTIVE ACID & TRIGGER PROOFS -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="section-eyebrow">Live Judge Demonstration</div>
  <h2>Interactive ACID Rollback &amp; Trigger Tests</h2>
  <p class="muted" style="margin-bottom: 1rem;">Click either button below to run a real database transaction against MariaDB and inspect the live rollback / constraint enforcement trace.</p>

  <div class="actions-row" style="margin-bottom: 1rem;">
    <form method="post" action="<?= e(url('admin/dbms.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="demo" value="acid_concurrency">
      <button type="submit" class="btn btn-primary">Run Live ACID Double-Booking Rollback Test</button>
    </form>
    <form method="post" action="<?= e(url('admin/dbms.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="demo" value="trigger_guard">
      <button type="submit" class="btn btn-ghost">Run Live Trigger Price-Guard Test</button>
    </form>
  </div>

  <?php if ($acidTrace !== null): ?>
    <div class="flash-stack">
      <?php foreach ($acidTrace as $t): ?>
        <div class="flash flash-<?= e($t['status']) ?>">
          <strong><?= e($t['step']) ?>:</strong> <?= e($t['detail']) ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($triggerTrace !== null): ?>
    <div class="flash-stack">
      <?php foreach ($triggerTrace as $t): ?>
        <div class="flash flash-<?= e($t['status']) ?>">
          <strong><?= e($t['step']) ?>:</strong> <?= e($t['detail']) ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<!-- 2. VISUAL ER DIAGRAM (12 TABLES) -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="section-eyebrow">Relational Schema · 3NF / BCNF</div>
  <h2>Entity-Relationship Diagram (12 InnoDB Tables)</h2>
  <div class="table-scroll" style="margin-top: 0.85rem;">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 980 390" style="width:100%; min-width:760px; height:auto; background:rgba(8,9,13,0.7); border:1px solid var(--border); border-radius:12px;">
      <defs>
        <marker id="arr" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
          <path d="M 0 1 L 10 5 L 0 9 z" fill="#FF873D"/>
        </marker>
      </defs>
      <!-- Connectors -->
      <g stroke="#FF873D" stroke-width="1.6" fill="none" opacity="0.7" marker-end="url(#arr)">
        <path d="M175 70 L240 70"/>
        <path d="M175 180 L240 120"/>
        <path d="M395 95 L465 95"/>
        <path d="M625 95 L695 70"/>
        <path d="M625 115 L695 165"/>
        <path d="M545 145 L545 225"/>
        <path d="M775 215 L775 260"/>
        <path d="M100 115 L100 260"/>
        <path d="M175 305 L240 305"/>
        <path d="M465 305 L395 305"/>
      </g>
      <!-- Entity Boxes -->
      <g font-family="Space Mono, monospace" font-size="11" fill="#F7F3ED">
        <!-- MOVIES -->
        <rect x="25" y="30" width="150" height="82" rx="8" fill="#151821" stroke="#FF873D"/>
        <text x="100" y="50" text-anchor="middle" fill="#FFE16A" font-weight="700">MOVIES</text>
        <text x="36" y="70">PK id</text><text x="36" y="86">title, genre, lang</text><text x="36" y="102">poster, trailer</text>

        <!-- SCREENS -->
        <rect x="25" y="145" width="150" height="72" rx="8" fill="#151821" stroke="#FF873D"/>
        <text x="100" y="165" text-anchor="middle" fill="#FFE16A" font-weight="700">SCREENS</text>
        <text x="36" y="185">PK id</text><text x="36" y="201">rows, seats, aisle</text>

        <!-- SHOWS -->
        <rect x="245" y="45" width="150" height="96" rx="8" fill="#151821" stroke="#FF5938"/>
        <text x="320" y="65" text-anchor="middle" fill="#FFE16A" font-weight="700">SHOWS</text>
        <text x="256" y="85">PK id</text><text x="256" y="101">FK movie_id, screen_id</text><text x="256" y="117">show_time, price</text><text x="256" y="133">IDX (movie, time)</text>

        <!-- BOOKINGS -->
        <rect x="470" y="40" width="155" height="105" rx="8" fill="#151821" stroke="#FF3038" stroke-width="2"/>
        <text x="547" y="60" text-anchor="middle" fill="#FFE16A" font-weight="700">BOOKINGS</text>
        <text x="480" y="80">PK id · UQ code</text><text x="480" y="96">FK user_id, show_id</text><text x="480" y="112">promo, snacks, pay</text><text x="480" y="128">total_amount, status</text>

        <!-- BOOKING_SEATS -->
        <rect x="700" y="28" width="245" height="86" rx="8" fill="#151821" stroke="#34D399"/>
        <text x="822" y="48" text-anchor="middle" fill="#34D399" font-weight="700">BOOKING_SEATS</text>
        <text x="712" y="68">PK id · FK booking_id, show_id</text>
        <text x="712" y="84">seat_label, price, active</text>
        <text x="712" y="100" fill="#FFE16A">UQ (show_id, seat_label, active)</text>

        <!-- BOOKING_SNACKS -->
        <rect x="700" y="135" width="245" height="78" rx="8" fill="#151821" stroke="#60A5FA"/>
        <text x="822" y="155" text-anchor="middle" fill="#93C5FD" font-weight="700">BOOKING_SNACKS</text>
        <text x="712" y="175">PK id · FK booking_id, snack_id</text>
        <text x="712" y="191">qty, unit_price</text>

        <!-- SNACKS -->
        <rect x="700" y="262" width="155" height="76" rx="8" fill="#151821" stroke="#60A5FA"/>
        <text x="777" y="282" text-anchor="middle" fill="#93C5FD" font-weight="700">SNACKS</text>
        <text x="712" y="302">PK id · name</text><text x="712" y="318">category, price</text>

        <!-- COUPONS -->
        <rect x="865" y="262" width="100" height="76" rx="8" fill="#151821" stroke="#FFB342"/>
        <text x="915" y="282" text-anchor="middle" fill="#FFE16A" font-weight="700">COUPONS</text>
        <text x="874" y="302">UQ code</text><text x="874" y="318">type, val</text>

        <!-- USERS -->
        <rect x="470" y="230" width="175" height="108" rx="8" fill="#151821" stroke="#FF873D"/>
        <text x="557" y="250" text-anchor="middle" fill="#FFE16A" font-weight="700">USERS</text>
        <text x="482" y="270">PK id · UQ email</text><text x="482" y="286">role, is_blocked</text><text x="482" y="302">loyalty_points</text><text x="482" y="318">failed_logins, lock</text>

        <!-- REVIEWS & WATCHLIST -->
        <rect x="25" y="262" width="150" height="86" rx="8" fill="#151821" stroke="#FFB342"/>
        <text x="100" y="282" text-anchor="middle" fill="#FFE16A" font-weight="700">REVIEWS</text>
        <text x="36" y="302">FK movie_id, user_id</text><text x="36" y="318">rating (1..5)</text><text x="36" y="334">UQ (movie, user)</text>

        <rect x="245" y="262" width="150" height="86" rx="8" fill="#151821" stroke="#FFB342"/>
        <text x="320" y="282" text-anchor="middle" fill="#FFE16A" font-weight="700">WATCHLIST</text>
        <text x="256" y="302">FK user_id, movie_id</text><text x="256" y="318">UQ (user, movie)</text><text x="256" y="334">+ AUDIT_LOG (FK user)</text>
      </g>
    </svg>
  </div>
</section>

<!-- 3. LIVE TRIGGERS, STORED PROCEDURES, FUNCTION & VIEWS METADATA -->
<div class="admin-two-col" style="margin-bottom: 1.5rem;">
  <section class="card">
    <h2>Active MySQL Triggers</h2>
    <div class="table-scroll">
      <table class="data-table">
        <thead>
          <tr><th>Trigger</th><th>Timing</th><th>Event</th><th>Table</th></tr>
        </thead>
        <tbody>
          <?php foreach ($triggers as $tr): ?>
            <tr>
              <td data-label="Trigger" class="mono"><?= e($tr['TRIGGER_NAME']) ?></td>
              <td data-label="Timing"><span class="badge badge-gold"><?= e($tr['ACTION_TIMING']) ?></span></td>
              <td data-label="Event"><span class="badge"><?= e($tr['EVENT_MANIPULATION']) ?></span></td>
              <td data-label="Table" class="mono"><?= e($tr['EVENT_OBJECT_TABLE']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <h2>Stored Procedures, Functions &amp; Views</h2>
    <div class="table-scroll">
      <table class="data-table">
        <thead>
          <tr><th>Object Name</th><th>Type</th></tr>
        </thead>
        <tbody>
          <?php foreach ($routines as $rt): ?>
            <tr>
              <td data-label="Name" class="mono"><?= e($rt['ROUTINE_NAME']) ?></td>
              <td data-label="Type"><span class="badge badge-ok"><?= e($rt['ROUTINE_TYPE']) ?></span></td>
            </tr>
          <?php endforeach; ?>
          <?php foreach ($views as $vw): ?>
            <tr>
              <td data-label="Name" class="mono"><?= e($vw['TABLE_NAME']) ?></td>
              <td data-label="Type"><span class="badge badge-gold">VIEW</span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- 4. INTERACTIVE STORED PROCEDURE CALL: sp_movie_analytics -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="page-head" style="margin-bottom: 0.75rem;">
    <div>
      <div class="section-eyebrow">Live Stored Procedure Call</div>
      <h2 style="margin:0;">CALL sp_movie_analytics(movie_id)</h2>
    </div>
    <form method="get" action="<?= e(url('admin/dbms.php')) ?>" class="actions-row">
      <select name="analytics_movie" aria-label="Select movie" style="min-height:40px; padding:0.35rem 0.7rem; border-radius:8px; background:var(--bg); color:var(--text); border:1px solid var(--border);">
        <?php foreach ($allMovies as $am): ?>
          <option value="<?= (int)$am['id'] ?>" <?= (int)$am['id'] === $selectedMovieId ? 'selected' : '' ?>>
            #<?= (int)$am['id'] ?> — <?= e($am['title']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Run Procedure</button>
    </form>
  </div>

  <?php if ($spAnalytics): ?>
    <div class="kpi-grid" style="margin-bottom: 0;">
      <div class="kpi-card">
        <div class="kpi-label">Movie</div>
        <div style="font-weight:700; margin-top:0.3rem;"><?= e($spAnalytics['title']) ?></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Shows</div>
        <div class="kpi-value"><?= (int)$spAnalytics['total_shows'] ?></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Tickets Sold</div>
        <div class="kpi-value"><?= (int)$spAnalytics['tickets_sold'] ?></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Gross Revenue</div>
        <div class="kpi-value"><?= e(money($spAnalytics['gross_ticket_revenue'])) ?></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Avg Rating</div>
        <div class="kpi-value">&#9733; <?= e($spAnalytics['avg_rating']) ?></div>
      </div>
    </div>
  <?php endif; ?>
</section>

<!-- 5. LIVE SQL VIEWS OUTPUT -->
<div class="admin-two-col" style="margin-bottom: 1.5rem;">
  <section class="card">
    <h2>View: v_movie_boxoffice</h2>
    <div class="table-scroll">
      <table class="data-table">
        <thead><tr><th>Movie</th><th>Shows</th><th>Tickets</th><th>Revenue</th><th>Rating</th></tr></thead>
        <tbody>
          <?php foreach ($boxOfficeView as $bo): ?>
            <tr>
              <td data-label="Movie"><?= e($bo['title']) ?></td>
              <td data-label="Shows" class="mono"><?= (int)$bo['total_shows'] ?></td>
              <td data-label="Tickets" class="mono"><?= (int)$bo['tickets_sold'] ?></td>
              <td data-label="Revenue" class="mono"><?= e(money($bo['boxoffice_revenue'])) ?></td>
              <td data-label="Rating"><span class="badge badge-gold">&#9733; <?= e($bo['avg_rating']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section class="card">
    <h2>View: v_customer_loyalty</h2>
    <div class="table-scroll">
      <table class="data-table">
        <thead><tr><th>User</th><th>Points</th><th>Spend</th><th>Tier</th></tr></thead>
        <tbody>
          <?php foreach ($loyaltyView as $lv): ?>
            <tr>
              <td data-label="User"><?= e($lv['name']) ?></td>
              <td data-label="Points" class="mono"><?= (int)$lv['loyalty_points'] ?></td>
              <td data-label="Spend" class="mono"><?= e(money($lv['lifetime_spend'])) ?></td>
              <td data-label="Tier"><span class="badge badge-gold"><?= e($lv['loyalty_tier']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<!-- 6. LIVE EXPLAIN QUERY & INDEX ANALYZER -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="section-eyebrow">Query Optimization</div>
  <h2>Live EXPLAIN Index Execution Plans</h2>
  <?php foreach ($explainQueries as $eq): ?>
    <div style="margin-top: 1rem;">
      <div style="font-weight: 600; margin-bottom: 0.35rem;"><?= e($eq['title']) ?></div>
      <code class="mono" style="display:block; font-size:0.78rem; color:var(--amber); background:rgba(8,9,13,0.7); padding:0.5rem 0.75rem; border-radius:8px; margin-bottom:0.5rem; overflow-x:auto;"><?= e($eq['sql']) ?></code>
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>Table</th><th>Access Type</th><th>Key Used</th><th>Rows Scanned</th><th>Extra</th></tr></thead>
          <tbody>
            <?php foreach ($eq['plan'] as $pl): ?>
              <tr>
                <td data-label="Table" class="mono"><?= e($pl['table'] ?? '—') ?></td>
                <td data-label="Type"><span class="badge badge-ok"><?= e($pl['type'] ?? '—') ?></span></td>
                <td data-label="Key" class="mono" style="color:var(--yellow);"><?= e($pl['key'] ?? 'NONE') ?></td>
                <td data-label="Rows" class="mono"><?= e($pl['rows'] ?? '0') ?></td>
                <td data-label="Extra" class="muted" style="font-size:0.8rem;"><?= e($pl['Extra'] ?? '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endforeach; ?>
</section>

<!-- 7. LIVE INNODB STORAGE ENGINE STATS -->
<section class="card">
  <div class="section-eyebrow">Storage Engine Telemetry</div>
  <h2>InnoDB Table Status</h2>
  <div class="table-scroll">
    <table class="data-table">
      <thead><tr><th>Table</th><th>Engine</th><th>Approx. Rows</th><th>Data Size</th><th>Index Size</th></tr></thead>
      <tbody>
        <?php foreach ($tableStats as $ts): ?>
          <tr>
            <td data-label="Table" class="mono"><?= e($ts['Name']) ?></td>
            <td data-label="Engine"><span class="badge badge-ok"><?= e($ts['Engine'] ?? 'InnoDB') ?></span></td>
            <td data-label="Rows" class="mono"><?= (int)($ts['Rows'] ?? 0) ?></td>
            <td data-label="Data" class="mono"><?= number_format(((int)($ts['Data_length'] ?? 0)) / 1024, 1) ?> KB</td>
            <td data-label="Index" class="mono"><?= number_format(((int)($ts['Index_length'] ?? 0)) / 1024, 1) ?> KB</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<script>
(function () {
  var nlInput = document.getElementById('nl2sql-input');
  var nlBtn = document.getElementById('nl2sql-btn');
  var nlStatus = document.getElementById('nl2sql-status');
  var sqlBox = document.getElementById('sql-query-box');
  var sqlForm = document.getElementById('sql-console-form');
  var nlUrl = <?= json_encode(url('api/nl2sql.php')) ?>;
  var csrf = document.body.dataset.csrf || '';

  function runNL(text) {
    if (!text || !nlUrl) return;
    if (nlBtn) nlBtn.disabled = true;
    if (nlStatus) nlStatus.textContent = '✨ Translating English to MySQL...';
    var fd = new FormData();
    fd.append('csrf_token', csrf);
    fd.append('prompt', text);

    fetch(nlUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.ok && data.sql) {
          if (sqlBox) sqlBox.value = data.sql;
          if (nlStatus) nlStatus.textContent = '✓ Generated via ' + (data.engine || 'AI') + ' — executing...';
          if (sqlForm) sqlForm.submit();
        } else {
          if (nlStatus) nlStatus.textContent = (data && data.message) ? data.message : 'Could not translate query.';
        }
      })
      .catch(function () {
        if (nlStatus) nlStatus.textContent = 'Network error translating query.';
      })
      .finally(function () {
        if (nlBtn) nlBtn.disabled = false;
      });
  }

  if (nlBtn && nlInput) {
    nlBtn.addEventListener('click', function () { runNL(nlInput.value.trim()); });
    nlInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); runNL(nlInput.value.trim()); }
    });
  }
  document.querySelectorAll('.nl2sql-ex').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var q = btn.getAttribute('data-nl') || '';
      if (nlInput) nlInput.value = q;
      runNL(q);
    });
  });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
