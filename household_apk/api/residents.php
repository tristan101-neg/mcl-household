<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=residents  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Residents ────────────────────────────────────────────────── */
$args = [];
$where = [apk_nameWhere((string)($_GET['q'] ?? ''), $args)];
if (($t = trim((string)($_GET['town'] ?? ''))) !== '') { $where[] = 'p.city_municipality = ?'; $args[] = $t; }
if (($b = trim((string)($_GET['brgy'] ?? ''))) !== '') { $where[] = 'p.barangay = ?'; $args[] = $b; }
if (($_GET['aid'] ?? '') === '1') $where[] = 'EXISTS (SELECT 1 FROM received_benefits rb WHERE rb.person_id = p.id)';
$w = implode(' AND ', $where);
$cnt = $db->prepare("SELECT COUNT(*) FROM persons p WHERE $w");
$cnt->execute($args);
$st = $db->prepare("SELECT p.id, p.last_name, p.first_name, p.middle_name, p.name_ext, p.sex, p.birthday, p.age, p.relationship,
                           p.barangay, p.city_municipality, p.profile_image, p.status
                    FROM persons p WHERE $w ORDER BY p.last_name, p.first_name LIMIT $lim OFFSET $off");
$st->execute($args);
$rows = [];
foreach (apk_pics($st->fetchAll()) as $r) {
    [$ph, $alt] = apk_photo($r);
    $rows[] = ['id' => (int)$r['id'], 'name' => apk_name($r), 'age' => apk_age($r['birthday'], $r['age']), 'rel' => $r['relationship'],
               'head' => apk_isHead($r['relationship']), 'addr' => trim($r['barangay'] . ', ' . $r['city_municipality'], ' ,'),
               'dead' => strtoupper((string)$r['status']) === 'DECEASED', 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
apk_json(['ok' => true, 'total' => (int)$cnt->fetchColumn(), 'rows' => $rows, 'more' => count($rows) === $lim]);
