<?php
/**
 * Authentication, authorization, CSRF protection, and session idle timeout helpers.
 */

require_once __DIR__ . '/db.php';

/**
 * Returns the currently logged-in user row (fresh from DB), or null if guest / expired / blocked.
 */
function current_user(): ?array
{
    static $checked = false;
    static $cachedUser = null;

    if ($checked) {
        return $cachedUser;
    }
    $checked = true;

    if (empty($_SESSION['user_id'])) {
        return null;
    }

    // Idle timeout enforcement
    $now = time();
    $lastActivity = (int)($_SESSION['last_activity'] ?? $now);
    if (($now - $lastActivity) > (SESSION_IDLE_MINUTES * 60)) {
        destroy_user_session();
        $_SESSION['idle_expired'] = true;
        return null;
    }
    $_SESSION['last_activity'] = $now;

    $stmt = db()->prepare(
        'SELECT id, name, email, role, is_blocked, created_at FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || (int)$user['is_blocked'] === 1) {
        $wasBlocked = $user && (int)$user['is_blocked'] === 1;
        destroy_user_session();
        if ($wasBlocked) {
            flash('Your account is blocked. Contact support.', 'danger');
        }
        return null;
    }

    $cachedUser = $user;
    return $cachedUser;
}

/**
 * Destroys authenticated user keys cleanly while keeping a fresh session for flash messages.
 */
function destroy_user_session(): void
{
    unset($_SESSION['user_id'], $_SESSION['last_activity'], $_SESSION['csrf_token']);
}

/**
 * Sends no-store headers on authenticated pages so Back after logout shows no stale data.
 */
function send_no_store_headers(): void
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

/**
 * Ensures the user is logged in; preserves intended URL for redirect back after login.
 */
function require_login(): array
{
    send_no_store_headers();
    $user = current_user();
    if ($user) {
        return $user;
    }

    if (!empty($_SESSION['idle_expired'])) {
        unset($_SESSION['idle_expired']);
        flash('Your session timed out after ' . SESSION_IDLE_MINUTES . ' minutes of inactivity. Please sign in again.', 'warn');
    } else {
        flash('Please sign in to continue.', 'info');
    }

    $reqUri = $_SERVER['REQUEST_URI'] ?? '';
    $base = app_base();
    $rel = $reqUri;
    if ($base !== '' && str_starts_with($rel, $base)) {
        $rel = substr($rel, strlen($base));
    }
    $rel = ltrim($rel, '/');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        $rel = 'index.php';
    }
    $next = safe_next_url($rel, 'index.php');
    redirect(url('login.php?next=' . rawurlencode($next)));
}

/**
 * Ensures the current user is an authenticated admin.
 * Guests are sent to login; logged-in non-admins receive HTTP 403.
 */
function require_admin(): array
{
    send_no_store_headers();
    $user = current_user();
    if (!$user) {
        require_login();
    }
    if ($user['role'] !== 'admin') {
        render_error_page(403, 'Access Denied', 'You do not have permission to view this admin area.');
    }
    return $user;
}

/**
 * Returns (and lazily generates) the per-session CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Returns a hidden CSRF HTML input field.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verifies the submitted CSRF token on POST requests. Aborts with 400/403 on mismatch.
 */
function csrf_check(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($expected) || $submitted === '' || !hash_equals($expected, $submitted)) {
        render_error_page(403, 'Invalid Request Token', 'Your security token expired or was invalid. Please go back, refresh the page, and try again.');
    }
}
