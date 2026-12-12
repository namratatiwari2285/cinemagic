<?php
/**
 * Admin Coupon / Promo Code Manager:
 * Create new promo codes with optional Maximum Users Allowed limit,
 * view live used_count / max_users usage, and activate/deactivate existing codes.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_coupon') {
        $code = strtoupper(preg_replace('/[^A-Z0-9_-]/i', '', trim((string)($_POST['code'] ?? ''))));
        $type = ($_POST['discount_type'] ?? 'percent') === 'flat' ? 'flat' : 'percent';
        $val = (float)($_POST['discount_value'] ?? 0);
        $minAmt = max(0.0, (float)($_POST['min_amount'] ?? 0));
        $maxDiscRaw = trim((string)($_POST['max_discount'] ?? ''));
        $maxDisc = $maxDiscRaw !== '' ? max(0.0, (float)$maxDiscRaw) : null;
        $maxUsersRaw = trim((string)($_POST['max_users'] ?? ''));
        $maxUsers = null;
        $maxUsersInvalid = false;
        if ($maxUsersRaw !== '') {
            $parsedMax = filter_var($maxUsersRaw, FILTER_VALIDATE_INT);
            if ($parsedMax === false || $parsedMax < 1) {
                $maxUsersInvalid = true;
            } else {
                $maxUsers = (int)$parsedMax;
            }
        }
        $expRaw = trim((string)($_POST['expires_at'] ?? ''));
        $expiresAt = ($expRaw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expRaw)) ? $expRaw : null;

        if (strlen($code) < 3 || strlen($code) > 30) {
            flash('Promo code must be 3–30 alphanumeric characters.', 'danger');
        } elseif ($val <= 0 || ($type === 'percent' && $val > 90)) {
            flash('Enter a valid discount value (1–90% for percent, or > 0 for flat).', 'danger');
        } elseif ($maxUsersInvalid) {
            flash('Maximum Users Allowed must be a whole number of at least 1 (or leave blank for unlimited).', 'danger');
        } else {
            try {
                $ins = $pdo->prepare('
                    INSERT INTO coupons (code, discount_type, discount_value, min_amount, max_discount, max_users, used_count, expires_at, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 0, ?, 1)
                ');
                $ins->execute([$code, $type, $val, $minAmt, $maxDisc, $maxUsers, $expiresAt]);
                $limitNote = $maxUsers !== null ? " (max {$maxUsers} users)" : ' (unlimited)';
                audit('coupon_create', 'Created promo code ' . $code . $limitNote, (int)$admin['id']);
                flash('Promo code ' . $code . ' created!', 'ok');
            } catch (PDOException $ex) {
                if ($ex->getCode() === '23000') {
                    flash('A promo code with that name already exists.', 'danger');
                } else {
                    flash('Could not create promo code.', 'danger');
                }
            }
        }
        redirect(url('admin/coupons.php'), 303);
    }

    if ($action === 'toggle_coupon') {
        $cid = filter_var($_POST['coupon_id'] ?? null, FILTER_VALIDATE_INT);
        if ($cid && $cid > 0) {
            $upd = $pdo->prepare('UPDATE coupons SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?');
            $upd->execute([$cid]);
            audit('coupon_toggle', 'Toggled coupon #' . $cid, (int)$admin['id']);
            flash('Promo code status updated.', 'ok');
        }
        redirect(url('admin/coupons.php'), 303);
    }
}

$coupons = $pdo->query('SELECT * FROM coupons ORDER BY id DESC')->fetchAll();

$pageTitle = 'Coupons - Admin - CineMagic';
$isAdmin = true;
$activeNav = 'coupons';
$extraScripts = ['assets/admin.js'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
  <div>
    <div class="section-eyebrow">Promotions</div>
    <h1>Promo Codes &amp; Coupons</h1>
    <p class="muted" style="margin: 0;">Create and manage live redeemable checkout promo codes with per-coupon user limits.</p>
  </div>
</div>

<div class="admin-two-col">
  <section class="card">
    <h2>Active &amp; Past Coupons</h2>
    <?php if (empty($coupons)): ?>
      <p class="muted">No promo codes yet.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Discount</th>
              <th>Min Order</th>
              <th>Usage</th>
              <th>Expires</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($coupons as $c): ?>
              <?php
                $used = (int)($c['used_count'] ?? 0);
                $maxU = $c['max_users'] !== null ? (int)$c['max_users'] : null;
                $isExhausted = $maxU !== null && $used >= $maxU;
              ?>
              <tr>
                <td data-label="Code"><span class="mono badge badge-gold"><?= e($c['code']) ?></span></td>
                <td data-label="Discount">
                  <?php if ($c['discount_type'] === 'percent'): ?>
                    <?= (int)$c['discount_value'] ?>% <?= $c['max_discount'] ? '(max ' . e(money($c['max_discount'])) . ')' : '' ?>
                  <?php else: ?>
                    <?= e(money($c['discount_value'])) ?> flat
                  <?php endif; ?>
                </td>
                <td data-label="Min Order" class="mono"><?= e(money($c['min_amount'])) ?></td>
                <td data-label="Usage" class="mono">
                  <?php if ($maxU !== null): ?>
                    <span class="badge <?= $isExhausted ? 'badge-danger' : 'badge-ok' ?>">
                      <?= $used ?>/<?= $maxU ?> Used
                    </span>
                  <?php else: ?>
                    <span class="badge"><?= $used ?> / &infin;</span>
                  <?php endif; ?>
                </td>
                <td data-label="Expires"><?= $c['expires_at'] ? e(date('j M Y', strtotime($c['expires_at']))) : 'No expiry' ?></td>
                <td data-label="Status">
                  <?php if ($isExhausted): ?>
                    <span class="badge badge-danger">Limit Reached</span>
                  <?php elseif ((int)$c['is_active'] === 1): ?>
                    <span class="badge badge-ok">Active</span>
                  <?php else: ?>
                    <span class="badge badge-danger">Inactive</span>
                  <?php endif; ?>
                </td>
                <td data-label="Action">
                  <form method="post" action="<?= e(url('admin/coupons.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle_coupon">
                    <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                    <button type="submit" class="btn btn-ghost btn-sm">
                      <?= (int)$c['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Create Promo Code</h2>
    <form method="post" action="<?= e(url('admin/coupons.php')) ?>" class="form-grid">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_coupon">

      <div class="field">
        <label for="cp-code">Code (e.g. DIWALI25)</label>
        <input type="text" id="cp-code" name="code" required maxlength="30" placeholder="MAGIC25" style="text-transform: uppercase;">
      </div>

      <div class="field">
        <label for="cp-type">Discount Type</label>
        <select id="cp-type" name="discount_type">
          <option value="percent">Percentage (%)</option>
          <option value="flat">Flat Amount (₹)</option>
        </select>
      </div>

      <div class="field">
        <label for="cp-val">Discount Value</label>
        <input type="number" id="cp-val" name="discount_value" required min="1" step="0.01" placeholder="20">
      </div>

      <div class="field">
        <label for="cp-min">Minimum Order (₹)</label>
        <input type="number" id="cp-min" name="min_amount" min="0" step="0.01" value="300">
      </div>

      <div class="field">
        <label for="cp-max">Max Discount Cap (₹, optional for %)</label>
        <input type="number" id="cp-max" name="max_discount" min="0" step="0.01" placeholder="200">
      </div>

      <div class="field">
        <label for="cp-max-users">Maximum Users Allowed (optional, blank = unlimited)</label>
        <input type="number" id="cp-max-users" name="max_users" min="1" step="1" placeholder="e.g. 10">
      </div>

      <div class="field">
        <label for="cp-exp">Expiry Date (optional)</label>
        <input type="date" id="cp-exp" name="expires_at">
      </div>

      <button type="submit" class="btn btn-primary">Create Promo Code</button>
    </form>
  </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
