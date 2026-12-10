<?php
/**
 * Shared footer, trailer modal, toast region, confirm modal, and conditional scripts.
 */

$isAdminPage = !empty($isAdmin);
$footerUser = current_user();
$extraScripts = $extraScripts ?? [];
?>
<?php if ($isAdminPage): ?>
    </main>
  </div>
<?php else: ?>
    </div>
  </main>

  <footer class="site-footer">
    <div class="container">
      <div class="footer-inner">
        <div class="footer-brand">
          <a class="brand" href="<?= e(url('index.php')) ?>">
            <?= cinemagic_icon_svg(32) ?>
            <span>Cine<span class="brand-dot">Magic</span></span>
          </a>
          <p class="footer-tagline">EVERY FRAME. PURE MAGIC.</p>
          <p class="muted" style="margin: 0; font-size: 0.88rem;">Immersive cinema discovery, tiered auditorium seating, snacks &amp; instant QR passes.</p>
        </div>
        <nav class="footer-links" aria-label="Footer links">
          <a href="<?= e(url('index.php')) ?>">Now Showing</a>
          <a href="<?= e(url('index.php?tab=coming')) ?>">Coming Soon</a>
          <?php if ($footerUser): ?>
            <a href="<?= e(url('watchlist.php')) ?>">Watchlist</a>
            <a href="<?= e(url('my-tickets.php')) ?>">My Tickets</a>
            <?php if ($footerUser['role'] === 'admin'): ?>
              <a href="<?= e(url('admin/index.php')) ?>">Admin Panel</a>
            <?php endif; ?>
          <?php else: ?>
            <a href="<?= e(url('login.php')) ?>">Sign In</a>
            <a href="<?= e(url('register.php')) ?>">Create Account</a>
          <?php endif; ?>
        </nav>
      </div>
      <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> CineMagic. All rights reserved.</span>
        <span class="mono">CRAFTED FOR CINEMA LOVERS</span>
      </div>
    </div>
  </footer>

  <!-- Floating CineBot AI Assistant -->
  <button type="button" class="cinebot-fab no-print" id="cinebot-toggle" aria-label="Open CineBot AI Assistant" aria-expanded="false">
    <span aria-hidden="true">&#10024;</span> CineBot AI
  </button>

  <aside class="cinebot-drawer no-print" id="cinebot-drawer" aria-label="CineBot AI Chat" aria-hidden="true">
    <div class="cinebot-head">
      <div>
        <strong style="font-family:var(--font-display);">&#10024; CineBot AI</strong>
        <div class="muted" style="font-size:0.72rem;">Powered by Gemini + Live MariaDB</div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="cinebot-close" style="min-height:32px; padding:0.2rem 0.65rem;">&times;</button>
    </div>
    <div class="cinebot-messages" id="cinebot-messages">
      <div class="cinebot-msg is-bot">
        Hi! I'm <strong>CineBot</strong> &#127916; Ask me in English or Hinglish for movie recommendations, showtimes, cheapest tickets, snacks, or promo codes!
      </div>
    </div>
    <div class="cinebot-quick" id="cinebot-quick">
      <button type="button" class="chip" data-cinebot-q="Best rated movie?">Best rated?</button>
      <button type="button" class="chip" data-cinebot-q="Active promo codes">Promo codes</button>
      <button type="button" class="chip" data-cinebot-q="Cheapest showtime today">Cheapest show</button>
      <button type="button" class="chip" data-cinebot-q="Recommend a Hindi movie">Hindi movies</button>
    </div>
    <form class="cinebot-form" id="cinebot-form">
      <input type="text" id="cinebot-input" placeholder="Ask CineBot anything..." maxlength="260" autocomplete="off" required>
      <button type="submit" class="btn btn-primary btn-sm" style="min-height:38px;">Send</button>
    </form>
  </aside>
<?php endif; ?>

  <div id="toast-region" class="toast-region" aria-live="polite" aria-atomic="true"></div>

  <!-- YouTube Trailer Lightbox Modal -->
  <dialog id="trailer-modal" class="trailer-dialog" aria-labelledby="trailer-modal-title">
    <div class="trailer-dialog-box">
      <div class="trailer-dialog-head">
        <h2 id="trailer-modal-title" style="margin: 0; font-size: 1.2rem;">Official Trailer</h2>
        <button type="button" class="btn btn-ghost btn-sm" id="trailer-modal-close" aria-label="Close trailer">&times; Close</button>
      </div>
      <div class="trailer-frame-wrap">
        <iframe id="trailer-iframe" src="" title="Movie trailer" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>
      </div>
    </div>
  </dialog>

  <dialog id="confirm-dialog" class="confirm-dialog" aria-labelledby="confirm-dialog-title">
    <div class="confirm-dialog-box">
      <h2 id="confirm-dialog-title">Confirm Action</h2>
      <p id="confirm-dialog-message" class="muted">Are you sure?</p>
      <div class="confirm-dialog-actions">
        <button type="button" class="btn btn-ghost btn-sm" id="confirm-dialog-cancel">Cancel</button>
        <button type="button" class="btn btn-danger btn-sm" id="confirm-dialog-ok">Confirm</button>
      </div>
    </div>
  </dialog>

  <script>
    // Mobile nav toggle (public + admin)
    (function () {
      var pubBtn = document.getElementById('public-menu-toggle');
      var pubNav = document.getElementById('public-nav');
      if (pubBtn && pubNav) {
        pubBtn.addEventListener('click', function () {
          var open = pubNav.classList.toggle('is-open');
          pubBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
      }
      var admBtn = document.getElementById('admin-menu-toggle');
      var admSide = document.getElementById('admin-sidebar');
      if (admBtn && admSide) {
        admBtn.addEventListener('click', function () {
          var open = admSide.classList.toggle('is-open');
          admBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
      }
    })();

    // Shared toast helper
    window.cineToast = function (message, type) {
      var region = document.getElementById('toast-region');
      if (!region) return;
      var item = document.createElement('div');
      item.className = 'toast toast-' + (type || 'info');
      item.textContent = message;
      region.appendChild(item);
      setTimeout(function () {
        item.classList.add('is-leaving');
        setTimeout(function () {
          if (item.parentNode) item.parentNode.removeChild(item);
        }, 250);
      }, 3600);
    };
  </script>

  <script src="<?= e(url('assets/reelora.js?v=6')) ?>" defer></script>
  <?php foreach ($extraScripts as $src): ?>
    <script src="<?= e(url($src)) ?>" defer></script>
  <?php endforeach; ?>
</body>
</html>
