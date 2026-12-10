<?php
/**
 * User registration page with client + server validation and automatic sign-in.
 */

require_once __DIR__ . '/includes/auth.php';

send_no_store_headers();
if (current_user()) {
    redirect(url('index.php'));
}

$next = safe_next_url($_GET['next'] ?? ($_POST['next'] ?? 'index.php'), 'index.php');
$errors = [];
$name = '';
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();

    $name = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    $nameLen = mb_strlen($name, 'UTF-8');
    if ($nameLen < 2 || $nameLen > 80) {
        $errors['name'] = 'Name must be between 2 and 80 characters.';
    }
    if ($email === '' || strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    $passLen = strlen($password);
    if ($passLen < 6 || $passLen > 72) {
        $errors['password'] = 'Password must be between 6 and 72 characters.';
    }
    if ($confirm !== $password) {
        $errors['confirm_password'] = 'Passwords do not match.';
    }

    if (empty($errors)) {
        $pdo = db();
        $check = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $check->execute([$email]);
        if ($check->fetch()) {
            $errors['email'] = 'Email already registered.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $ins = $pdo->prepare("INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'user')");
                $ins->execute([$name, $email, $hash]);
                $newId = (int)$pdo->lastInsertId();

                session_regenerate_id(true);
                $_SESSION['user_id'] = $newId;
                $_SESSION['last_activity'] = time();
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                audit('register', 'New user registered: ' . $email, $newId);
                flash('Account created! Welcome, ' . $name . '.', 'ok');
                redirect(url(ltrim($next, '/')));
            } catch (PDOException $ex) {
                if ($ex->getCode() === '23000') {
                    $errors['email'] = 'Email already registered.';
                } else {
                    error_log('[CinePass Register Error] ' . $ex->getMessage());
                    $errors['general'] = 'Could not create your account right now. Please try again.';
                }
            }
        }
    }
}

$pageTitle = 'Create Account - CineMagic';
$activeNav = 'register';
require __DIR__ . '/includes/header.php';
?>

<section class="card auth-card">
  <div class="section-eyebrow">CineMagic Membership</div>
  <h1>Create Account</h1>
  <p class="muted">Join CineMagic to book seats and view digital tickets anytime.</p>

  <?php if (!empty($errors['general'])): ?>
    <div class="flash flash-danger" role="alert" style="margin-bottom: 1rem;">
      <?= e($errors['general']) ?>
    </div>
  <?php endif; ?>

  <form method="post" action="<?= e(url('register.php')) ?>" id="register-form" novalidate class="form-grid">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">

    <div class="field <?= !empty($errors['name']) ? 'has-error' : '' ?>">
      <label for="reg-name">Full Name</label>
      <input type="text" id="reg-name" name="name" value="<?= e($name) ?>" autocomplete="name" required minlength="2" maxlength="80">
      <div class="field-error" id="err-name"><?= e($errors['name'] ?? '') ?></div>
    </div>

    <div class="field <?= !empty($errors['email']) ? 'has-error' : '' ?>">
      <label for="reg-email">Email</label>
      <input type="email" id="reg-email" name="email" value="<?= e($email) ?>" autocomplete="email" required maxlength="120">
      <div class="field-error" id="err-email"><?= e($errors['email'] ?? '') ?></div>
    </div>

    <div class="field <?= !empty($errors['password']) ? 'has-error' : '' ?>">
      <label for="reg-password">Password (6&ndash;72 chars)</label>
      <div class="password-wrap">
        <input type="password" id="reg-password" name="password" autocomplete="new-password" required minlength="6" maxlength="72">
        <button type="button" class="password-toggle-btn" data-toggle-password="reg-password" aria-label="Show password" title="Show password">&#128065;</button>
      </div>
      <div class="field-error" id="err-password"><?= e($errors['password'] ?? '') ?></div>
    </div>

    <div class="field <?= !empty($errors['confirm_password']) ? 'has-error' : '' ?>">
      <label for="reg-confirm">Confirm Password</label>
      <div class="password-wrap">
        <input type="password" id="reg-confirm" name="confirm_password" autocomplete="new-password" required minlength="6" maxlength="72">
        <button type="button" class="password-toggle-btn" data-toggle-password="reg-confirm" aria-label="Show confirm password" title="Show password">&#128065;</button>
      </div>
      <div class="field-error" id="err-confirm"><?= e($errors['confirm_password'] ?? '') ?></div>
    </div>

    <button type="submit" class="btn btn-primary">Create Account</button>
  </form>

  <p class="muted" style="margin: 1rem 0 0; font-size: 0.9rem;">
    Already have an account?
    <a href="<?= e(url('login.php' . ($next !== 'index.php' ? '?next=' . rawurlencode($next) : ''))) ?>">Sign in</a>
  </p>
</section>

<script>
  (function () {
    var form = document.getElementById('register-form');
    if (!form) return;
    form.addEventListener('submit', function (ev) {
      var nameEl = document.getElementById('reg-name');
      var emailEl = document.getElementById('reg-email');
      var passEl = document.getElementById('reg-password');
      var confEl = document.getElementById('reg-confirm');

      var errName = document.getElementById('err-name');
      var errEmail = document.getElementById('err-email');
      var errPass = document.getElementById('err-password');
      var errConf = document.getElementById('err-confirm');

      [errName, errEmail, errPass, errConf].forEach(function (el) { el.textContent = ''; });
      [nameEl, emailEl, passEl, confEl].forEach(function (el) { el.closest('.field').classList.remove('has-error'); });

      var ok = true;
      var n = nameEl.value.trim();
      if (n.length < 2 || n.length > 80) {
        errName.textContent = 'Name must be between 2 and 80 characters.';
        nameEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      var em = emailEl.value.trim();
      if (!em || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
        errEmail.textContent = 'Please enter a valid email address.';
        emailEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      if (passEl.value.length < 6 || passEl.value.length > 72) {
        errPass.textContent = 'Password must be between 6 and 72 characters.';
        passEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      if (confEl.value !== passEl.value) {
        errConf.textContent = 'Passwords do not match.';
        confEl.closest('.field').classList.add('has-error');
        ok = false;
      }
      if (!ok) ev.preventDefault();
    });
  })();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
