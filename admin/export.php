<?php
/**
 * Streaming CSV download endpoint (admin only).
 * Reuses query_builder.php whitelists and preset report definitions, writes UTF-8 BOM,
 * streams rows via fputcsv without loading everything into memory, and neutralises formula injection.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/query_builder.php';

$admin = require_admin();
$pdo = db();

$src = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
}

$reportKey = trim((string)($src['report'] ?? ''));
$datasetKey = trim((string)($src['dataset'] ?? ''));

try {
    if ($reportKey !== '') {
        $def = qb_preset_report_query($reportKey, [
            'r_from'            => $src['r_from'] ?? '',
            'r_to'              => $src['r_to'] ?? '',
            'include_cancelled' => ($src['include_cancelled'] ?? '0') === '1',
            'period'            => $src['period'] ?? 'day',
            'days'              => $src['days'] ?? 30,
        ]);
        $sql = $def['sql'];
        $params = $def['params'];
        $columns = $def['columns'];
        $filePrefix = 'report_' . preg_replace('/[^a-z0-9_]/i', '_', $reportKey);
    } elseif ($datasetKey !== '') {
        $datasets = qb_datasets();
        if (!isset($datasets[$datasetKey])) {
            throw new QueryBuilderException('Invalid rule: unknown dataset.');
        }
        $rules = qb_rules_from_request($src);
        $sort = (string)($src['sort'] ?? '');
        $dir = (string)($src['dir'] ?? 'DESC');
        $built = qb_build($datasetKey, $rules, $sort, $dir, 100, 1);

        $sql = $built['data_sql'];
        $params = $built['params'];
        $columns = $datasets[$datasetKey]['export_columns'];
        $filePrefix = preg_replace('/[^a-z0-9_]/i', '_', $datasetKey);
    } else {
        throw new QueryBuilderException('Missing dataset or report parameter.');
    }
} catch (QueryBuilderException $ex) {
    render_error_page(400, 'Invalid Export Request', $ex->getMessage(), true);
}

audit('csv_export', 'Exported CSV: ' . $filePrefix);

$filename = $filePrefix . '_' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'wb');
// UTF-8 BOM for Excel compatibility (e.g., Devanagari names and ₹ symbol)
fwrite($out, "\xEF\xBB\xBF");

$sanitizeCell = static function (mixed $val): string {
    $str = (string)($val ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
};

fputcsv($out, array_map($sanitizeCell, array_values($columns)));

// Unbuffered streaming fetch to avoid memory exhaustion on large exports
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$colKeys = array_keys($columns);
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $line = [];
    foreach ($colKeys as $k) {
        $line[] = $sanitizeCell($row[$k] ?? '');
    }
    fputcsv($out, $line);
}

fclose($out);
exit;
