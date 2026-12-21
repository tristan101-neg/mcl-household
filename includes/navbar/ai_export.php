<?php
// Streams a CSV of persons for a municipality / barangay. Used by the AI assistant's download link.
// Place next to ai_check.php (modules/includes/navbar/). Data stays on your server: it is never sent to the AI.
session_start();
require_once __DIR__ . '/../config.php';

if (!in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

function like_escape(string $s): string {
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s) . '%';
}

$mun  = trim((string)($_GET['mun']  ?? ''));
$brgy = trim((string)($_GET['brgy'] ?? ''));
if ($mun === '' && $brgy === '') {
    http_response_code(400);
    exit('Municipality or barangay required');
}

$where = []; $args = [];
if ($mun  !== '') { $where[] = 'city_municipality LIKE ?'; $args[] = like_escape($mun); }
if ($brgy !== '') { $where[] = 'barangay LIKE ?';          $args[] = like_escape($brgy); }

$db = getDB();
$st = $db->prepare('SELECT * FROM persons WHERE ' . implode(' AND ', $where) . ' ORDER BY last_name, first_name LIMIT 50000');
$st->execute($args);

$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim(($brgy ?: 'all') . '_' . ($mun ?: 'all')));
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="persons_' . $name . '_' . date('Ymd') . '.csv"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM so Excel shows Ñ etc. correctly

$skip = ['profile_image'];
$headerDone = false; $keys = [];
while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
    if (!$headerDone) {
        $keys = array_values(array_diff(array_keys($row), $skip));
        fputcsv($out, $keys);
        $headerDone = true;
    }
    $line = [];
    foreach ($keys as $k) {
        $v = (string)($row[$k] ?? '');
        if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v;   // block spreadsheet formula injection
        $line[] = $v;
    }
    fputcsv($out, $line);
}
if (!$headerDone) fputcsv($out, ['No records found']);
fclose($out);