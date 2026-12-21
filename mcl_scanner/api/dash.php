<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ── Dashboard: ?dash=1[&town=<municipality>] ──────────────────────────
   Totals for the whole MCL Cares list, or one town (then grouped by barangay). */
if (isset($_GET['dash'])) {
    session_write_close();
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-LiteSpeed-Cache-Control: no-cache');
    try {
        $db = mclDB();
        $cols = mcl_cols($db, MCL_TABLE);
        $T = mcl_q(MCL_TABLE);
        $c = fn(array $cands) => mcl_pick($cols, $cands);
        $mun = $c(['municipality', 'city_municipality', 'city', 'town']);
        $brg = $c(['barangay', 'brgy']);
        $vs  = $c(['voting_status']);
        $mem = $c(['is_mcl_care_member']);
        $spo = $c(['is_special_ops_leader']);
        $tcv = $c(['temp_cv']);
        $bl  = $c(['brgy_leader_membership']);
        $pic = $c(['id_picture', 'picture', 'photo', 'image']);
        $pre = $c(['precinct_num', 'precinct_no', 'precinct', 'precinct_number']);
        $bd  = $c(['birthdate', 'birthday', 'date_of_birth', 'dob', 'birth_date']);
        $town = trim((string)($_GET['town'] ?? ''));
        $bry  = $town !== '' ? trim((string)($_GET['brgy'] ?? '')) : '';
        $w = []; $args = [];
        if ($town !== '' && $mun) { $w[] = mcl_q($mun) . ' = ?'; $args[] = $town; }
        if ($bry !== '' && $brg)  { $w[] = mcl_q($brg) . ' = ?'; $args[] = $bry; }
        $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';

        // Counts that every part of the dashboard uses (same SQL in MySQL and SQLite)
        $yes  = fn($col) => 'SUM(CASE WHEN ' . mcl_q($col) . " IN ('1','Y','y','YES','Yes','yes') THEN 1 ELSE 0 END)";
        $vote = fn($v) => 'SUM(CASE WHEN UPPER(' . mcl_q($vs) . ") = '$v' THEN 1 ELSE 0 END)";
        $sums = function () use ($mem, $vs, $yes, $vote) {
            $s = ['COUNT(*) AS c'];
            if ($mem) $s[] = $yes($mem) . ' AS mem';
            if ($vs)  { $s[] = $vote('Y') . ' AS y'; $s[] = $vote('N') . ' AS n'; $s[] = $vote('U') . ' AS u'; }
            return $s;
        };
        $sel = $sums();
        if ($spo) $sel[] = $yes($spo) . ' AS spo';
        // temp_cv: counted when it holds a value (not empty, 0 or No)
        if ($tcv) $sel[] = 'SUM(CASE WHEN ' . mcl_q($tcv) . ' IS NOT NULL AND TRIM(' . mcl_q($tcv) . ") NOT IN ('', '0', 'N', 'NO', 'No', 'no') THEN 1 ELSE 0 END) AS tcv";
        if ($bl)  $sel[] = 'SUM(CASE WHEN ' . mcl_q($bl) . " IS NOT NULL AND " . mcl_q($bl) . " NOT IN ('', '0', 'N', 'NO', 'No', 'no') THEN 1 ELSE 0 END) AS bl";
        if ($pic) $sel[] = 'SUM(CASE WHEN ' . mcl_q($pic) . " IS NOT NULL AND " . mcl_q($pic) . " <> '' THEN 1 ELSE 0 END) AS pics";
        if ($pre) $sel[] = 'COUNT(DISTINCT ' . mcl_q($pre) . ') AS prec';
        if ($bd) {   // age groups from the birthdate (cut-off dates worked out here)
            $q = mcl_q($bd);
            $d31 = date('Y-m-d', strtotime('-31 years')); $d60 = date('Y-m-d', strtotime('-60 years'));
            $ok = "$q IS NOT NULL AND $q > '1900-01-01'";
            $sel[] = "SUM(CASE WHEN $ok AND $q > '$d31' THEN 1 ELSE 0 END) AS a1";
            $sel[] = "SUM(CASE WHEN $ok AND $q <= '$d31' AND $q > '$d60' THEN 1 ELSE 0 END) AS a2";
            $sel[] = "SUM(CASE WHEN $ok AND $q <= '$d60' THEN 1 ELSE 0 END) AS a3";
        }
        $st = $db->prepare('SELECT ' . implode(', ', $sel) . " FROM $T" . $where);
        $st->execute($args);
        $t = array_map(fn($v) => (int)$v, $st->fetch() ?: []);
        $num = fn($k) => $t[$k] ?? null;

        // By town (whole list), by barangay (one town) or by precinct (one barangay)
        $groups = [];
        $groupBy = $bry !== '' ? 'precinct' : ($town !== '' ? 'barangay' : 'town');
        $gcol = $bry !== '' ? $pre : ($town !== '' ? $brg : $mun);
        if ($gcol) {
            $st = $db->prepare('SELECT ' . mcl_q($gcol) . ' AS g, ' . implode(', ', $sums()) . " FROM $T" . $where .
                               ($where ? ' AND ' : ' WHERE ') . mcl_q($gcol) . " IS NOT NULL AND " . mcl_q($gcol) . " <> ''" .
                               ' GROUP BY ' . mcl_q($gcol) . ' ORDER BY c DESC LIMIT 80');
            $st->execute($args);
            foreach ($st->fetchAll() as $r) {
                $groups[] = ['g' => (string)$r['g'], 'c' => (int)$r['c'], 'mem' => isset($r['mem']) ? (int)$r['mem'] : null,
                             'y' => isset($r['y']) ? (int)$r['y'] : null, 'n' => isset($r['n']) ? (int)$r['n'] : null];
            }
        }
        // Towns → barangays for the filter
        $places = [];
        if ($mun) {
            $sql = 'SELECT DISTINCT ' . mcl_q($mun) . ' AS t' . ($brg ? ', ' . mcl_q($brg) . ' AS b' : '') . " FROM $T WHERE " . mcl_q($mun) . " IS NOT NULL AND " . mcl_q($mun) . " <> '' ORDER BY t" . ($brg ? ', b' : '');
            foreach ($db->query($sql) as $r) {
                if (!isset($places[$r['t']])) $places[$r['t']] = [];
                if ($brg && trim((string)$r['b']) !== '') $places[$r['t']][] = (string)$r['b'];
            }
        }

        echo mcl_json(['ok' => true, 'town' => $town, 'brgy' => $bry, 'places' => (object)$places, 'groupBy' => $groupBy,
            'total' => $num('c') ?? 0, 'members' => $num('mem'), 'y' => $num('y'), 'n' => $num('n'), 'u' => $num('u'),
            'spo' => $num('spo'), 'tcv' => $num('tcv'), 'bl' => $num('bl'), 'pics' => $num('pics'), 'precincts' => $num('prec'),
            'ages' => $bd ? ['a1' => $num('a1'), 'a2' => $num('a2'), 'a3' => $num('a3')] : null,
            'groups' => $groups]);
    } catch (Throwable $e) {
        error_log('mcl dash: ' . $e->getMessage());
        echo mcl_json(['ok' => false, 'msg' => 'Could not load the dashboard. Please try again.']);
    }
    exit;
}
