<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ── Name search: ?find=<words> ──────────────────────────────────────── */
if (isset($_GET['find'])) {
    session_write_close();
    @set_time_limit(60);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $q = trim(preg_replace('/\s+/', ' ', str_replace(',', ' ', (string)$_GET['find'])));
    $words = array_slice(array_values(array_filter(explode(' ', $q), 'strlen')), 0, 5);
    if (mb_strlen($q) < 2 || !$words) { echo mcl_json(['ok' => true, 'rows' => []]); exit; }
    try {
        $db = mclDB();
        $cols = mcl_cols($db, MCL_TABLE);
        $nameCols = array_values(array_filter(array_map(fn($c) => $cols[$c] ?? null,
            ['fullname', 'full_name', 'name', 'last_name', 'lastname', 'first_name', 'firstname', 'middle_name', 'middlename'])));
        if (!$nameCols) throw new RuntimeException('No name column in ' . MCL_TABLE);
        $where = []; $args = [];
        foreach ($words as $w) {
            $like = '%' . addcslashes($w, '%_\\') . '%';
            $where[] = '(' . implode(' OR ', array_map(fn($c) => mcl_q($c) . ' LIKE ?', $nameCols)) . ')';
            foreach ($nameCols as $_) $args[] = $like;
        }
        $order = mcl_q($nameCols[0]);
        $st = $db->prepare('SELECT * FROM ' . mcl_q(MCL_TABLE) . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . ' LIMIT 30');
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $p = mcl_person($r, $cols);
            $rows[] = [
                'id' => $p['id'], 'name' => $p['name'], 'age' => $p['age'], 'rel' => ['Y' => 'SPG', 'N' => 'MFA', 'U' => 'Undecided'][$p['vote']] ?? '',
                'addr' => implode(', ', array_filter([trim((string)($r[mcl_pick($cols, ['barangay', 'brgy']) ?? ''] ?? '')),
                                                      trim((string)($r[mcl_pick($cols, ['municipality', 'city_municipality', 'city', 'town']) ?? ''] ?? ''))])),
                'photos' => array_map(fn($u) => str_replace('&w=240', '&w=96', $u), $p['photos']), 'photoAlt' => $p['photoAlt'],
            ];
        }
        echo mcl_json(['ok' => true, 'rows' => $rows]);
    } catch (Throwable $e) {
        error_log('mcl find: ' . $e->getMessage());
        echo mcl_json(['ok' => false, 'rows' => [], 'msg' => 'Search failed. Please try again.']);
    }
    exit;
}
