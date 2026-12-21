<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=heads  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Household heads (for "Select household head") ────────────── */
$args = [];
$nw = apk_nameWhere((string)($_GET['q'] ?? ''), $args);
$st = $db->prepare("SELECT p.id, p.household_id, p.last_name, p.first_name, p.middle_name, p.name_ext, p.sex, p.birthday, p.age, p.profile_image,
                           p.purok, p.barangay, p.city_municipality, p.province,
                           (SELECT COUNT(*) FROM persons x WHERE x.household_id = p.household_id) AS members
                    FROM persons p
                    WHERE LOWER(p.relationship) IN ('household head','family head') AND p.household_id IS NOT NULL AND p.household_id <> 0 AND $nw
                    ORDER BY p.last_name, p.first_name LIMIT 30");
$st->execute($args);
$rows = [];
foreach (apk_pics($st->fetchAll()) as $r) {
    [$ph, $alt] = apk_photo($r);
    $rows[] = ['household_id' => (int)$r['household_id'], 'name' => apk_name($r), 'age' => apk_age($r['birthday'], $r['age']), 'sex' => (string)$r['sex'],
               'addr' => implode(', ', array_filter([trim((string)$r['purok']), trim((string)$r['barangay']), trim((string)$r['city_municipality'])])),
               'province' => (string)$r['province'], 'town' => (string)$r['city_municipality'], 'brgy' => (string)$r['barangay'],
               'members' => (int)$r['members'], 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
apk_json(['ok' => true, 'rows' => $rows]);
