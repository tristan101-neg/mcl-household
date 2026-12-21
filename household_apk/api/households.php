<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=households  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Households ───────────────────────────────────────────────── */
$args = [];
$where = ['1=1'];
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $a2 = [];
    $nw = apk_nameWhere($q, $a2, 'pm');
    $where[] = "EXISTS (SELECT 1 FROM persons pm WHERE pm.household_id = h.id AND $nw)";
    $args = array_merge($args, $a2);
}
if (($t = trim((string)($_GET['town'] ?? ''))) !== '') { $where[] = 'h.city_municipality = ?'; $args[] = $t; }
if (($b = trim((string)($_GET['brgy'] ?? ''))) !== '') { $where[] = 'h.barangay = ?'; $args[] = $b; }
$w = implode(' AND ', $where);
$cnt = $db->prepare("SELECT COUNT(*) FROM households h WHERE $w");
$cnt->execute($args);
$st = $db->prepare("
    SELECT h.id, h.barangay, h.city_municipality,
           (SELECT COUNT(*) FROM persons x WHERE x.household_id = h.id) AS members,
           (SELECT COUNT(DISTINCT rb.person_id) FROM received_benefits rb JOIN persons y ON y.id = rb.person_id WHERE y.household_id = h.id) AS assisted,
           hd.id AS head_id, hd.last_name, hd.first_name, hd.middle_name, hd.name_ext, hd.sex, hd.profile_image
    FROM households h
    LEFT JOIN persons hd ON hd.id = (SELECT z.id FROM persons z WHERE z.household_id = h.id AND LOWER(z.relationship) IN ('household head','family head') ORDER BY z.id LIMIT 1)
    WHERE $w ORDER BY h.id DESC LIMIT $lim OFFSET $off");
$st->execute($args);
$rows = [];
foreach (apk_pics($st->fetchAll()) as $r) {
    [$ph, $alt] = apk_photo($r);
    $rows[] = ['id' => (int)$r['id'], 'head' => $r['head_id'] ? apk_name($r) : 'No household head yet', 'members' => (int)$r['members'],
               'assisted' => (int)$r['assisted'], 'addr' => trim($r['barangay'] . ', ' . $r['city_municipality'], ' ,'), 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
apk_json(['ok' => true, 'total' => (int)$cnt->fetchColumn(), 'rows' => $rows, 'more' => count($rows) === $lim]);
