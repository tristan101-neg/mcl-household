<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=locations  — households on the map (on=1) or not yet (on=0). Encoder and admin only: it shows where people live.
   Runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true)) apk_json(['ok' => false, 'msg' => 'Your account cannot edit house locations.'], 403);
try { $db->query('SELECT 1 FROM household_map LIMIT 1'); $has = true; } catch (Throwable $e) { $has = false; }   // the table is made on the first save

$args = []; $where = ['1=1'];
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $a2 = [];
    $nw = apk_nameWhere($q, $a2, 'pm');
    $or = "h.id IN (SELECT pm.household_id FROM persons pm WHERE $nw)";
    if (ctype_digit($q)) { $or .= ' OR h.id = ?'; $a2[] = (int)$q; }
    $where[] = "($or)";
    $args = array_merge($args, $a2);
}
if (($t = trim((string)($_GET['town'] ?? ''))) !== '') { $where[] = 'h.city_municipality = ?'; $args[] = $t; }
if (($b = trim((string)($_GET['brgy'] ?? ''))) !== '') { $where[] = 'h.barangay = ?'; $args[] = $b; }
$w    = implode(' AND ', $where);
$join = $has ? 'LEFT JOIN household_map hm ON hm.household_id = h.id' : '';
$isOn = $has ? 'hm.household_id IS NOT NULL' : '0';
$cnt = $db->prepare("SELECT COUNT(*), COALESCE(SUM($isOn), 0) FROM households h $join WHERE $w");
$cnt->execute($args);
[$all, $on] = array_map('intval', $cnt->fetch(PDO::FETCH_NUM));

$want  = ($_GET['on'] ?? '0') === '1';
$order = $want && $has ? 'hm.updated_at DESC, h.id DESC' : 'h.city_municipality, h.barangay, hd.last_name, hd.first_name, h.id';
$st = $db->prepare("
    SELECT h.id, h.barangay, h.city_municipality, " . ($has ? "hm.photo AS house, UNIX_TIMESTAMP(hm.updated_at) AS ver" : "NULL AS house, 0 AS ver") . ",
           COALESCE(c.n, 0) AS members,
           hd.id AS head_id, hd.last_name, hd.first_name, hd.middle_name, hd.name_ext
    FROM households h $join
    LEFT JOIN (SELECT household_id, COUNT(*) AS n, MIN(CASE WHEN LOWER(relationship) IN ('household head','family head') THEN id END) AS head
               FROM persons GROUP BY household_id) c ON c.household_id = h.id
    LEFT JOIN persons hd ON hd.id = c.head
    WHERE $w AND " . ($want ? $isOn : "NOT ($isOn)") . " ORDER BY $order LIMIT $lim OFFSET $off");
$st->execute($args);
$rows = [];
foreach ($st->fetchAll() as $r) {
    $rows[] = ['id' => (int)$r['id'], 'head' => $r['head_id'] ? apk_name($r) : 'No household head yet', 'members' => (int)$r['members'],
               'addr' => trim($r['barangay'] . ', ' . $r['city_municipality'], ' ,'), 'photo' => (string)$r['house'] !== '' ? (int)$r['ver'] : 0];
}
apk_json(['ok' => true, 'rows' => $rows, 'more' => count($rows) === $lim, 'on' => $on, 'off' => $all - $on]);
