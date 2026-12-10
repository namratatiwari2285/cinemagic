<?php
/**
 * 1-Click Live SQL Database Backup Export (Admin only, POST + CSRF).
 * Streams a complete timestamped .sql backup directly from MariaDB/MySQL via PDO.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    render_error_page(405, 'Method Not Allowed', 'Use the Download SQL Backup button in Admin → DBMS Lab.', true);
}

csrf_check();

$pdo = db();
$filename = 'cinemagic_backup_' . date('Y-m-d_H-i-s') . '.sql';

audit('db_backup_export', 'Downloaded full SQL backup: ' . $filename, (int)$admin['id']);

header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'w');
fwrite($out, "-- CineMagic Live Database Backup\n");
fwrite($out, "-- Generated at: " . date('Y-m-d H:i:s') . " (Asia/Kolkata)\n");
fwrite($out, "-- Exported by Admin: " . $admin['email'] . "\n\n");
fwrite($out, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

$tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
foreach ($tables as $tRow) {
    $table = $tRow[0];
    $safeTable = '`' . str_replace('`', '``', $table) . '`';

    $createRow = $pdo->query("SHOW CREATE TABLE {$safeTable}")->fetch(PDO::FETCH_NUM);
    fwrite($out, "-- Table: {$table}\n");
    fwrite($out, "DROP TABLE IF EXISTS {$safeTable};\n");
    fwrite($out, $createRow[1] . ";\n\n");

    $rows = $pdo->query("SELECT * FROM {$safeTable}")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($rows)) {
        $cols = array_map(static fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($rows[0]));
        $colSql = implode(', ', $cols);
        foreach ($rows as $r) {
            $vals = [];
            foreach ($r as $v) {
                $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
            }
            fwrite($out, "INSERT INTO {$safeTable} ({$colSql}) VALUES (" . implode(', ', $vals) . ");\n");
        }
        fwrite($out, "\n");
    }
}

$views = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM);
foreach ($views as $vRow) {
    $view = $vRow[0];
    $safeView = '`' . str_replace('`', '``', $view) . '`';
    $createV = $pdo->query("SHOW CREATE VIEW {$safeView}")->fetch(PDO::FETCH_NUM);
    fwrite($out, "-- View: {$view}\n");
    fwrite($out, "DROP VIEW IF EXISTS {$safeView};\n");
    fwrite($out, $createV[1] . ";\n\n");
}

fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
fclose($out);
exit;
