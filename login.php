<?php
/**
 * User sign-in page with lockout protection, CSRF check, and safe `next` redirect.
 */

require_once __DIR__ . '/includes/auth.php';

send_no_store_headers();
if (current_user()) {
    redirect(url('index.php'));
}

$next = safe_next_url($_GET['next'] ?? ($_POST['next'] ?? 'index.php'), 'index.php');
$errors = [];
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $subTok = $_POST['csrf_token'] ?? '';
    $expTok = $_SESSION['csrf_token'] ?? '';
    if (!is_string($subTok) || !is_string($expTok) || $subTok === '' || !hash_equals($expTok, $subTok)) {
        flash('Sign-in form refreshed for security. Please sign in again.', 'info');
        redirect(url('login.php' . ($next !== 'index.php' ? '?next=' . rawurlencode($next) : '')), 303);
    }

    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if ($password === '') {
        $errors['password'] = 'Please enter your password.';
    }

    if (empty($errors)) {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            $errors['general'] = 'Invalid email or password.';
        } elseif ((int)$user['is_blocked'] === 1) {
            $errors['general'] = 'Your account is blocked. Contact support.';
            audit('login_blocked', 'Blocked login attempt for ' . $email, (int)$user['id']);
        } elseif (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
            $mins = max(1, (int)ceil((strtotime($user['locked_until']) - time()) / 60));
            $errors['general'] = 'Too many attempts. Try again in ' . $mins . ' minutes.';
        } elseif (!password_verify($password, $user['password_hash'])) {
            $fails = (int)$user['failed_logins'] + 1;
            if ($fails >= LOGIN_MAX_FAILS) {
                $upd = $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?');
                $upd->execute([$fails, LOCK_MINUTES, (int)$user['id']]);
                $errors['general'] = 'Too many attempts. Try again in ' . LOCK_MINUTES . ' minutes.';
                audit('login_locked', 'Account locked after ' . $fails . ' failed attempts', (int)$user['id']);
            } else {
                $upd = $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = NULL WHERE id = ?');
                $upd->execute([$fails, (int)$user['id']]);
                $errors['general'] = 'Invalid email or password.';
            }
        } else {
            // Successful login
            $upd = $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?');
            $upd->execute([(int)$user['id']]);

            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['last_activity'] = time();
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            audit('login_success', 'Signed in', (int)$user['id']);
            flash('Welcome back, ' . $user['name'] . '!', 'ok');
            redirect(url(ltrim($next, '/')));
        }
    }
}

$pageTitle = 'Sign In - CineMagic';
$activeNav = 'login';
require __DIR__ . '/includes/header.php';
?>

<section class="card auth-card">
  <div class="section-eyebrow">CineMagic Account</div>
  <h1>Sign In</h1>
  <p class="muted">Access your tickets and complete seat reservations.</p>

  <?php if (!empty($errors['general'])): ?>
    <div class="flash flash-danger" role="alert" style="margin-bottom: 1rem;">
      <?= e($errors['general']) ?>
    </div>
  <?php endif; ?>

  <form method="post" action="<?= e(url('login.php')) ?>" id="login-form" novalidate class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">

    <div class="field <?= !empty($errors['email']) ? 'has-error' : '' ?>">
      <label for="login-email">Email</label>
      <input type="email" id="login-email" name="email" value="<?= e($email) ?>" autocomplete="email" required maxlength="120">
      <div class="field-error" id="err-email"><?= e($errors['email'] ?? '') ?></div>
    </div>

    <div class="field <?= !empty($errors['password']) ? 'has-error' : '' ?>">
      <label for="login-password">Password</label>
      <div class="password-wrap">
        <input type="password" id="login-password" name="password" autocomplete="current-password" required maxlength="72">
        <button type="button" class="password-toggle-btn" data-toggle-password="login-password" aria-label="Show password" title="Show password">&#128065;</button>
      </div>
      <div class="field-error" id="err-password"><?= e($errors['password'] ?? '') ?></div>
    </div>

    <button type="submit" class="btn btn-primary">Sign In</button>
  </form>

  <p class="muted" style="margin: 1rem 0 0; font-size: 0.9rem;">
    New to CineMagic?
    <a href="<?= e(url('register.php' . ($next !== 'index.php' ? '?next=' . rawurlencode($next) : ''))) ?>">Create an account</a>
  </p>
</section>

<script>
  (function () {
    var form = document.getElementById('login-form');
    if (!form) return;
    form.addEventListener('submit', function (ev) {
      var emailEl = document.getElementById('login-email');
      var passEl = document.getElementById('login-password');
      var errEmail = document.getElementById('err-email');
      var errPass = document.getElementById('err-password');
      var ok = true;

      errEmail.textContent = '';
      errPass.textContent = '';
      emailEl.closest('.field').classList.remove('has-error');
      passEl.closest('.field').classList.remove('has-error');

      var em = emailEl.value.trim();
      if (!em || em.indexOf('@') === -1) {
        errEmail.textContent = 'Please enter a valid email address.';
        emailEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      if (!passEl.value) {
        errPass.textContent = 'Please enter your password.';
        passEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      if (!ok) ev.preventDefault();
    });
  })();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
