<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=assistance  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Assistance records ───────────────────────────────────────── */
$args = []; $where = ['1=1'];
if (($pg = trim((string)($_GET['program'] ?? ''))) !== '') { $where[] = 'rb.program_name = ?'; $args[] = $pg; }
if (($f = trim((string)($_GET['from'] ?? ''))) !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) { $where[] = 'rb.date_received >= ?'; $args[] = $f; }
if (($t = trim((string)($_GET['to'] ?? ''))) !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) { $where[] = 'rb.date_received <= ?'; $args[] = $t; }
if (($tw = trim((string)($_GET['town'] ?? ''))) !== '') { $where[] = 'p.city_municipality = ?'; $args[] = $tw; }
if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $a2 = []; $where[] = apk_nameWhere($q, $a2); $args = array_merge($args, $a2); }
$w = implode(' AND ', $where);
$tot = $db->prepare("SELECT COUNT(*), COALESCE(SUM(rb.amount),0), COUNT(DISTINCT rb.person_id) FROM received_benefits rb JOIN persons p ON p.id = rb.person_id WHERE $w");
$tot->execute($args);
[$c, $s, $people] = $tot->fetch(PDO::FETCH_NUM);
$st = $db->prepare("SELECT rb.id, rb.person_id, rb.program_name, rb.benefit_type, rb.description, rb.amount, rb.date_received,
                           p.last_name, p.first_name, p.middle_name, p.name_ext, p.sex, p.profile_image, p.barangay, p.city_municipality
                    FROM received_benefits rb JOIN persons p ON p.id = rb.person_id
                    WHERE $w ORDER BY rb.date_received DESC, rb.id DESC LIMIT $lim OFFSET $off");
$st->execute($args);
$rows = [];
foreach (apk_pics($st->fetchAll()) as $r) {
    [$ph, $alt] = apk_photo($r);
    $rows[] = ['pid' => (int)$r['person_id'], 'name' => apk_name($r), 'program' => $r['program_name'], 'type' => $r['benefit_type'], 'desc' => $r['description'],
               'amount' => (float)$r['amount'], 'date' => apk_date($r['date_received']), 'addr' => trim($r['barangay'] . ', ' . $r['city_municipality'], ' ,'),
               'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
apk_json(['ok' => true, 'count' => (int)$c, 'sum' => (float)$s, 'people' => (int)$people, 'rows' => $rows, 'more' => count($rows) === $lim]);
