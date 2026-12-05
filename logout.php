<?php
/**
 * Sign-out endpoint (POST only with CSRF check).
 */

require_once __DIR__ . '/includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    render_error_page(405, 'Method Not Allowed', 'Please use the Logout button to sign out.');
}

csrf_check();

$user = current_user();
if ($user) {
    audit('logout', 'Signed out', (int)$user['id']);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?? '/',
        $params['domain'] ?? '',
        (bool)($params['secure'] ?? false),
        (bool)($params['httponly'] ?? true)
    );
}
session_destroy();

session_start();
session_regenerate_id(true);
flash('You have been signed out.', 'info');
redirect(url('index.php'));
