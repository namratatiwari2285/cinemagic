<?php
/**
 * Shared footer, toast region, confirm modal, and conditional scripts.
 * Optional variables before include:
 *   $isAdmin (bool)
 *   $extraScripts (array of relative asset paths)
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
    <div class="container footer-inner">
      <div class="footer-brand">
        <a class="brand" href="<?= e(url('index.php')) ?>">
          <span class="brand-mark" aria-hidden="true"></span>
          <span>CINEPASS</span>
        </a>
        <p class="muted">The ticket is the interface. Book seats in seconds.</p>
      </div>
      <nav class="footer-links" aria-label="Footer links">
        <a href="<?= e(url('index.php')) ?>">Now Showing</a>
        <a href="<?= e(url('index.php?tab=coming')) ?>">Coming Soon</a>
        <?php if ($footerUser): ?>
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
  </footer>
<?php endif; ?>

  <div id="toast-region" class="toast-region" aria-live="polite" aria-atomic="true"></div>

  <dialog id="confirm-dialog" class="confirm-dialog" aria-labelledby="confirm-dialog-title">
    <div class="confirm-dialog-box">
      <h2 id="confirm-dialog-title">Confirm Action</h2>
      <p id="confirm-dialog-message" class="muted">Are you sure?</p>
      <div class="confirm-dialog-actions">
        <button type="button" class="btn btn-ghost" id="confirm-dialog-cancel">Cancel</button>
        <button type="button" class="btn btn-danger" id="confirm-dialog-ok">Confirm</button>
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

  <?php foreach ($extraScripts as $src): ?>
    <script src="<?= e(url($src)) ?>" defer></script>
  <?php endforeach; ?>
</body>
</html>
