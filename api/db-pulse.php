<?php
/**
 * Live Database Pulse JSON endpoint for Admin Exhibition Mode.
 * Returns real-time counts and the latest 10 audit_log events.
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
send_no_store_headers();

$user = current_user();
if (!$user || $user['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Admin access required.']);
    exit;
}

$pdo = db();

$counts = [
    'bookings'     => (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed'")->fetchColumn(),
    'active_seats' => (int)$pdo->query("SELECT COUNT(*) FROM booking_seats WHERE active = 1")->fetchColumn(),
    'checked_in'   => (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE checked_in_at IS NOT NULL")->fetchColumn(),
    'audit_events' => (int)$pdo->query("SELECT COUNT(*) FROM audit_log")->fetchColumn(),
    'reviews'      => (int)$pdo->query("SELECT COUNT(*) FROM reviews")->fetchColumn(),
];

$events = $pdo->query("
    SELECT a.id, a.action, a.details, a.ip, a.created_at, COALESCE(u.name, 'System') AS actor
    FROM audit_log a
    LEFT JOIN users u ON u.id = a.user_id
    ORDER BY a.id DESC
    LIMIT 10
")->fetchAll();

echo json_encode([
    'ok'        => true,
    'timestamp' => date('g:i:s A'),
    'counts'    => $counts,
    'events'    => $events,
]);
