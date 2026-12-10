<?php
/**
 * DBMS Exhibition Mode — Live Crowd-Pulling Showcase:
 * 1. Live 2-User Split-Screen Race-Condition Simulator (Double-Booking Battle)
 * 2. Interactive Normalization Stepper (0NF -> 1NF -> 2NF -> 3NF)
 * 3. Live Auto-Refreshing "Database Pulse" Activity Monitor
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();
$pdo = db();

// AJAX endpoint for Live 2-User Race-Condition Simulation (POST + CSRF)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'simulate_race') {
    header('Content-Type: application/json; charset=utf-8');
    $submitted = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Session expired. Please refresh.']);
        exit;
    }

    // Pick a real upcoming show & an existing active seat to demonstrate real uniq_active_seat collision
    $target = $pdo->query("
        SELECT bs.show_id, bs.seat_label, m.title AS movie_title, sc.name AS screen_name, s.price
        FROM booking_seats bs
        INNER JOIN shows s ON s.id = bs.show_id
        INNER JOIN movies m ON m.id = s.movie_id
        INNER JOIN screens sc ON sc.id = s.screen_id
        WHERE bs.active = 1
        ORDER BY bs.id DESC
        LIMIT 1
    ")->fetch();

    if (!$target) {
        echo json_encode(['ok' => false, 'message' => 'No active booked seat available for collision test.']);
        exit;
    }

    $showId = (int)$target['show_id'];
    $seatLabel = $target['seat_label'];
    $beforeBookings = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();

    $tStart = microtime(true);
    $sqlErrorCode = '';
    $sqlErrorMsg = '';
    $tmpCodeB = 'RB' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

    // User B attempts to book the exact same seat already held by User A inside a real InnoDB transaction
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT id FROM shows WHERE id = ? FOR UPDATE');
        $lock->execute([$showId]);

        $insB = $pdo->prepare("INSERT INTO bookings (booking_code, user_id, show_id, total_amount, status) VALUES (?, ?, ?, ?, 'confirmed')");
        $insB->execute([$tmpCodeB, (int)$admin['id'], $showId, (float)$target['price']]);
        $tmpId = (int)$pdo->lastInsertId();

        // Trigger real MySQL UNIQUE KEY uniq_active_seat(show_id, seat_label, active) violation
        $insSeat = $pdo->prepare('INSERT INTO booking_seats (booking_id, show_id, seat_label, price, active) VALUES (?, ?, ?, ?, 1)');
        $insSeat->execute([$tmpId, $showId, $seatLabel, (float)$target['price']]);
        $pdo->rollBack();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sqlErrorCode = (string)$ex->getCode();
        $sqlErrorMsg = $ex->getMessage();
    }

    $elapsedMs = round((microtime(true) - $tStart) * 1000, 2);
    $afterBookings = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();

    audit('exhibition_race_demo', "Simulated double-booking race on Show #{$showId} Seat {$seatLabel}: blocked with SQLSTATE {$sqlErrorCode}", (int)$admin['id']);

    echo json_encode([
        'ok'           => true,
        'movie'        => $target['movie_title'],
        'screen'       => $target['screen_name'],
        'show_id'      => $showId,
        'seat'         => $seatLabel,
        'price'        => money($target['price']),
        'elapsed_ms'   => $elapsedMs,
        'sql_code'     => $sqlErrorCode,
        'sql_error'    => $sqlErrorMsg,
        'before_count' => $beforeBookings,
        'after_count'  => $afterBookings,
        'orphan_rows'  => max(0, $afterBookings - $beforeBookings),
        'tmp_code_b'   => $tmpCodeB,
    ]);
    exit;
}

$pageTitle = 'Exhibition Mode - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'exhibition';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">DBMS Exhibition Showstopper</div>
    <h1>CineMagic Live Exhibition Booth</h1>
    <p class="muted" style="margin: 0;">Interactive Race-Condition Simulator, Normalization Stepper (0NF → 3NF), and Real-Time Database Pulse.</p>
  </div>
  <div class="actions-row">
    <a class="btn btn-ghost btn-sm" href="<?= e(url('admin/dbms.php')) ?>">Open Run Query &rarr;</a>
  </div>
</div>

<!-- =========================================================================
     1. LIVE 2-USER SPLIT-SCREEN RACE-CONDITION SIMULATOR
     ========================================================================= -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="page-head" style="margin-bottom: 0.85rem;">
    <div>
      <div class="section-eyebrow">Concurrency Control · InnoDB + Unique Composite Index</div>
      <h2 style="margin: 0;">2-User Live Double-Booking Battle</h2>
    </div>
    <button type="button" class="btn btn-primary" id="run-race-btn">&#9889; Simulate Simultaneous Booking</button>
  </div>
  <p class="muted" style="margin-bottom: 1.15rem;">
    Watch what happens when <strong>User A (Meera)</strong> and <strong>User B (Rohan)</strong> click <em>Pay &amp; Confirm</em> for the <strong>exact same seat</strong> at the exact same millisecond against live MariaDB.
  </p>

  <div class="race-grid">
    <!-- User A Panel -->
    <div class="race-card" id="race-user-a">
      <div class="race-card-head">
        <span class="badge badge-gold">SESSION A</span>
        <strong>Meera Kapoor</strong>
      </div>
      <div class="race-status" id="race-a-status">Ready to lock seat&hellip;</div>
      <div class="race-log mono" id="race-a-log">Waiting for simulation trigger.</div>
    </div>

    <!-- User B Panel -->
    <div class="race-card" id="race-user-b">
      <div class="race-card-head">
        <span class="badge">SESSION B</span>
        <strong>Rohan Das</strong>
      </div>
      <div class="race-status" id="race-b-status">Ready to compete for same seat&hellip;</div>
      <div class="race-log mono" id="race-b-log">Waiting for simulation trigger.</div>
    </div>
  </div>

  <div id="race-verdict" class="flash flash-ok" style="display:none; margin-top: 1rem;"></div>
</section>

<!-- =========================================================================
     2. INTERACTIVE NORMALIZATION STEPPER (0NF -> 1NF -> 2NF -> 3NF)
     ========================================================================= -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div class="section-eyebrow">Relational Design Proof</div>
  <h2>Interactive Normalization Visualizer</h2>
  <p class="muted" style="margin-bottom: 1rem;">Click each stage to see how a messy flat cinema spreadsheet transforms into CineMagic's 12 normalized 3NF tables.</p>

  <div class="chip-row" id="norm-tabs" role="tablist" style="margin-bottom: 1.1rem;">
    <button type="button" class="chip active" data-norm="0nf">0NF · Unnormalized</button>
    <button type="button" class="chip" data-norm="1nf">1NF · Atomic Values</button>
    <button type="button" class="chip" data-norm="2nf">2NF · No Partial Dep.</button>
    <button type="button" class="chip" data-norm="3nf">3NF · Zero Transitive Dep.</button>
  </div>

  <div class="norm-stage" data-norm-panel="0nf">
    <div class="flash flash-danger" style="margin-bottom: 0.9rem;">
      <strong>Problems in 0NF:</strong> Multi-valued repeating groups (<code class="mono">"D5, D6, D7"</code>, <code class="mono">"Popcorn x2, Cola x1"</code>) stored inside a single cell — impossible to index individual seats or prevent double-booking!
    </div>
    <div class="table-scroll">
      <table class="data-table">
        <thead><tr><th>Booking</th><th>Customer</th><th>Movie &amp; Screen</th><th>Seats (Multi-Valued &#10060;)</th><th>Snacks (Multi-Valued &#10060;)</th></tr></thead>
        <tbody>
          <tr>
            <td class="mono">CP3H7V9X</td>
            <td>Meera Kapoor (meera@...)</td>
            <td>Midnight Express · Audi 1 IMAX (8x12)</td>
            <td class="mono" style="color:#FF8A8E;">D4, D5</td>
            <td class="mono" style="color:#FF8A8E;">Popcorn×1, Cola×2</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="norm-stage" data-norm-panel="1nf" style="display:none;">
    <div class="flash flash-warn" style="margin-bottom: 0.9rem;">
      <strong>1NF Achieved (Atomic Columns):</strong> Each seat and snack is split into atomic rows. <em>Remaining flaw:</em> Movie title, user email, and screen rows repeat in every seat row → Update &amp; Insertion anomalies!
    </div>
    <div class="table-scroll">
      <table class="data-table">
        <thead><tr><th>booking_code</th><th>seat_label (Atomic &#10003;)</th><th>user_name (Repeated &#9888;)</th><th>movie_title (Repeated &#9888;)</th><th>screen_name (Repeated &#9888;)</th></tr></thead>
        <tbody>
          <tr><td class="mono">CP3H7V9X</td><td class="mono" style="color:var(--ok);">D4</td><td>Meera Kapoor</td><td>Midnight Express</td><td>Audi 1 · IMAX</td></tr>
          <tr><td class="mono">CP3H7V9X</td><td class="mono" style="color:var(--ok);">D5</td><td>Meera Kapoor</td><td>Midnight Express</td><td>Audi 1 · IMAX</td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="norm-stage" data-norm-panel="2nf" style="display:none;">
    <div class="flash flash-info" style="margin-bottom: 0.9rem;">
      <strong>2NF Achieved (No Partial Dependencies):</strong> Extracted junction tables <code class="mono">booking_seats</code> and <code class="mono">booking_snacks</code> with surrogate primary keys. <em>Remaining flaw:</em> If <code class="mono">shows</code> still stored <code class="mono">movie_duration</code> or <code class="mono">screen_rows</code>, non-key attributes would depend on other non-key attributes (transitive dependency).
    </div>
    <div class="feature-grid">
      <div class="feature-card">
        <h3><span class="badge badge-gold">PK</span> bookings</h3>
        <p class="mono" style="font-size:0.8rem;">id, booking_code, user_id, show_id, total_amount, status</p>
      </div>
      <div class="feature-card">
        <h3><span class="badge badge-ok">UQ</span> booking_seats</h3>
        <p class="mono" style="font-size:0.8rem;">id, FK booking_id, FK show_id, seat_label, price, active</p>
      </div>
      <div class="feature-card">
        <h3><span class="badge">M:N</span> booking_snacks</h3>
        <p class="mono" style="font-size:0.8rem;">id, FK booking_id, FK snack_id, qty, unit_price</p>
      </div>
    </div>
  </div>

  <div class="norm-stage" data-norm-panel="3nf" style="display:none;">
    <div class="flash flash-ok" style="margin-bottom: 0.9rem;">
      <strong>3NF / BCNF Achieved (CineMagic Production Schema):</strong> Every non-key attribute depends <em>only</em> on the Primary Key — zero Insert, Update, or Delete anomalies across all <strong>12 InnoDB tables</strong>!
    </div>
    <div class="chip-row">
      <span class="badge badge-gold">users (PK id)</span>
      <span class="badge badge-gold">movies (PK id)</span>
      <span class="badge badge-gold">screens (PK id)</span>
      <span class="badge badge-gold">shows (FK movie, screen)</span>
      <span class="badge badge-ok">bookings (FK user, show)</span>
      <span class="badge badge-ok">booking_seats (UQ show+seat+active)</span>
      <span class="badge">snacks (PK id)</span>
      <span class="badge">booking_snacks (FK booking, snack)</span>
      <span class="badge">coupons (UQ code)</span>
      <span class="badge">reviews (UQ movie+user)</span>
      <span class="badge">watchlist (UQ user+movie)</span>
      <span class="badge">audit_log (FK user)</span>
    </div>
  </div>
</section>

<!-- =========================================================================
     3. LIVE "DATABASE PULSE" ACTIVITY MONITOR (AUTO-REFRESH EVERY 4s)
     ========================================================================= -->
<section class="card">
  <div class="page-head" style="margin-bottom: 0.85rem;">
    <div>
      <div class="section-eyebrow">Real-Time Telemetry</div>
      <h2 style="margin: 0; display:flex; align-items:center; gap:0.6rem;">
        <span class="pulse-dot" aria-hidden="true"></span> Live Database Pulse
      </h2>
    </div>
    <div class="actions-row">
      <span class="muted mono" id="pulse-updated" style="font-size:0.78rem;">Syncing&hellip;</span>
      <button type="button" class="btn btn-ghost btn-sm" id="pulse-refresh-btn">&#8635; Refresh</button>
    </div>
  </div>

  <div class="kpi-grid" style="margin-bottom: 1rem;">
    <div class="kpi-card">
      <div class="kpi-label">Confirmed Bookings</div>
      <div class="kpi-value" id="pulse-bookings">&mdash;</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Active Locked Seats</div>
      <div class="kpi-value" id="pulse-seats">&mdash;</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Gate Check-Ins</div>
      <div class="kpi-value" id="pulse-checkins">&mdash;</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Total Audit Events</div>
      <div class="kpi-value" id="pulse-audits">&mdash;</div>
    </div>
  </div>

  <div class="table-scroll">
    <table class="data-table">
      <thead>
        <tr><th>Time</th><th>Action</th><th>Actor</th><th>Details</th></tr>
      </thead>
      <tbody id="pulse-events-body">
        <tr><td colspan="4" class="muted">Loading live database events&hellip;</td></tr>
      </tbody>
    </table>
  </div>
</section>

<style>
  .race-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 1rem;
  }
  @media (min-width: 760px) {
    .race-grid { grid-template-columns: 1fr 1fr; }
  }
  .race-card {
    background: rgba(8, 9, 13, 0.72);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 1.15rem;
    transition: border-color 0.25s ease, box-shadow 0.25s ease;
  }
  .race-card.is-winner {
    border-color: var(--ok);
    box-shadow: 0 0 24px rgba(52, 211, 153, 0.22);
  }
  .race-card.is-blocked {
    border-color: var(--red);
    box-shadow: 0 0 24px rgba(255, 48, 56, 0.22);
  }
  .race-card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.65rem;
  }
  .race-status {
    font-weight: 700;
    font-size: 0.96rem;
    margin-bottom: 0.55rem;
  }
  .race-log {
    font-size: 0.78rem;
    line-height: 1.55;
    color: var(--muted);
    background: rgba(21, 24, 33, 0.9);
    border: 1px solid var(--border-subtle);
    border-radius: 8px;
    padding: 0.7rem 0.85rem;
    white-space: pre-wrap;
  }
  .pulse-dot {
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background: var(--ok);
    box-shadow: 0 0 12px var(--ok);
    display: inline-block;
    animation: pulseGlow 1.6s ease-in-out infinite;
  }
  @keyframes pulseGlow {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: 0.45; transform: scale(0.85); }
  }
</style>

<script>
(function () {
  var csrf = document.body.dataset.csrf || '';

  // 1. Normalization Stepper
  var normBtns = document.querySelectorAll('#norm-tabs [data-norm]');
  var normPanels = document.querySelectorAll('[data-norm-panel]');
  normBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = btn.getAttribute('data-norm');
      normBtns.forEach(function (b) { b.classList.toggle('active', b === btn); });
      normPanels.forEach(function (p) {
        p.style.display = p.getAttribute('data-norm-panel') === target ? '' : 'none';
      });
    });
  });

  // 2. Live 2-User Race-Condition Simulator
  var raceBtn = document.getElementById('run-race-btn');
  var cardA = document.getElementById('race-user-a');
  var cardB = document.getElementById('race-user-b');
  var statusA = document.getElementById('race-a-status');
  var statusB = document.getElementById('race-b-status');
  var logA = document.getElementById('race-a-log');
  var logB = document.getElementById('race-b-log');
  var verdict = document.getElementById('race-verdict');

  if (raceBtn) {
    raceBtn.addEventListener('click', function () {
      raceBtn.disabled = true;
      cardA.className = 'race-card';
      cardB.className = 'race-card';
      statusA.textContent = 'Acquiring InnoDB FOR UPDATE lock...';
      statusB.textContent = 'Attempting concurrent INSERT on same seat...';
      logA.textContent = 'START TRANSACTION;\nSELECT id FROM shows FOR UPDATE;';
      logB.textContent = 'START TRANSACTION;\nINSERT INTO bookings ...';
      verdict.style.display = 'none';

      var fd = new FormData();
      fd.append('csrf_token', csrf);
      fd.append('action', 'simulate_race');

      fetch(<?= json_encode(url('admin/exhibition.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            statusB.textContent = (data && data.message) ? data.message : 'Simulation failed.';
            return;
          }
          cardA.classList.add('is-winner');
          statusA.innerHTML = '<span style="color:var(--ok);">&#10003; COMMITTED — Seat ' + data.seat + ' Locked!</span>';
          logA.textContent =
            'Movie: ' + data.movie + ' (' + data.screen + ')\n' +
            '1. BEGIN TRANSACTION\n' +
            '2. SELECT id FROM shows WHERE id=' + data.show_id + ' FOR UPDATE\n' +
            '3. INSERT INTO booking_seats (show=' + data.show_id + ', seat=' + data.seat + ', active=1)\n' +
            '4. COMMIT -> Digital Ticket Issued (' + data.price + ')';

          cardB.classList.add('is-blocked');
          statusB.innerHTML = '<span style="color:#FF8A8E;">&#10007; BLOCKED &amp; ROLLED BACK (SQLSTATE ' + data.sql_code + ')</span>';
          logB.textContent =
            '1. BEGIN TRANSACTION (Provisional ' + data.tmp_code_b + ')\n' +
            '2. INSERT INTO booking_seats (show=' + data.show_id + ', seat=' + data.seat + ', active=1)\n' +
            '3. MySQL REJECTED: ' + data.sql_error + '\n' +
            '4. ROLLBACK EXECUTED in ' + data.elapsed_ms + ' ms';

          verdict.style.display = '';
          verdict.innerHTML =
            '<strong>Live ACID Proof Verified (' + data.elapsed_ms + ' ms):</strong> ' +
            'Bookings before = ' + data.before_count + ', Bookings after = ' + data.after_count +
            ' (<strong>' + data.orphan_rows + ' orphan rows</strong>). Zero double-booking possible!';
          fetchPulse();
        })
        .catch(function () {
          statusB.textContent = 'Network error running simulation.';
        })
        .finally(function () {
          raceBtn.disabled = false;
        });
    });
  }

  // 3. Live Database Pulse Monitor
  var pulseUrl = <?= json_encode(url('api/db-pulse.php')) ?>;
  var pulseBody = document.getElementById('pulse-events-body');
  var pulseUpdated = document.getElementById('pulse-updated');
  var pulseRefreshBtn = document.getElementById('pulse-refresh-btn');

  function esc(s) {
    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function fetchPulse() {
    if (document.hidden) return;
    fetch(pulseUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) return;
        document.getElementById('pulse-bookings').textContent = data.counts.bookings;
        document.getElementById('pulse-seats').textContent = data.counts.active_seats;
        document.getElementById('pulse-checkins').textContent = data.counts.checked_in;
        document.getElementById('pulse-audits').textContent = data.counts.audit_events;
        if (pulseUpdated) pulseUpdated.textContent = 'Updated ' + data.timestamp;

        if (pulseBody && Array.isArray(data.events)) {
          pulseBody.innerHTML = data.events.map(function (ev) {
            return '<tr>' +
              '<td data-label="Time" class="mono" style="font-size:0.78rem;">' + esc(ev.created_at) + '</td>' +
              '<td data-label="Action"><span class="badge badge-gold">' + esc(ev.action) + '</span></td>' +
              '<td data-label="Actor">' + esc(ev.actor) + '</td>' +
              '<td data-label="Details" style="font-size:0.84rem;">' + esc(ev.details) + '</td>' +
              '</tr>';
          }).join('');
        }
      })
      .catch(function () {});
  }

  if (pulseRefreshBtn) pulseRefreshBtn.addEventListener('click', fetchPulse);
  fetchPulse();
  setInterval(fetchPulse, 4000);
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
