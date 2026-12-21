<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=meta  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Lists for the forms + places ─────────────────────────────── */
$lists = [];
if (is_file(APK_SITE . '/includes/lists.php')) {
    require_once APK_SITE . '/includes/lists.php';
    foreach (['relationship', 'civil_status', 'educational_attainment', 'occupation', 'course'] as $k) $lists[$k] = getListOptions($k);
}
$programs = [];
try { $programs = $db->query("SELECT program_name FROM programs ORDER BY program_name")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}
$types = [];
try {
    foreach ($db->query("SELECT * FROM assistance_types ORDER BY id") as $r) {
        foreach (['name', 'type_name', 'title', 'label'] as $c) if (!empty($r[$c])) { $types[] = trim($r[$c]); break; }
    }
    sort($types, SORT_STRING | SORT_FLAG_CASE);
} catch (Throwable $e) { $types = ['Cash', 'Goods', 'Food', 'Medical', 'Educational', 'Other']; }
$places = [];
$pf = APK_SITE . '/ph_municipal_brgy_2019v2.json';
if (is_file($pf)) $places = json_decode((string)file_get_contents($pf), true) ?: [];
// Towns / barangays as they are actually saved (for the filters)
$used = [];
foreach ($db->query("SELECT DISTINCT city_municipality AS t, barangay AS b FROM persons WHERE city_municipality <> '' ORDER BY city_municipality, barangay") as $r) {
    $used[$r['t']][] = $r['b'];
}
apk_json(['ok' => true, 'lists' => $lists, 'programs' => $programs, 'types' => $types, 'places' => $places, 'used' => $used,
          'religions' => ['ROMAN CATHOLIC','IGLESIA NI CRISTO','BORN AGAIN CHRISTIAN','SEVENTH-DAY ADVENTIST','ISLAM',"JEHOVAH'S WITNESS",'BAPTIST','PENTECOSTAL','AGLIPAYAN','UNITED CHURCH OF CHRIST','PROTESTANT','OTHER']]);
