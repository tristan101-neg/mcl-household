<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=household  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare("SELECT * FROM households WHERE id = ?");
$st->execute([$id]);
$h = $st->fetch();
if (!$h) apk_json(['ok' => false, 'msg' => 'This household was not found.'], 404);
$m = $db->prepare("SELECT p.id, p.last_name, p.first_name, p.middle_name, p.name_ext, p.sex, p.birthday, p.age, p.relationship, p.profile_image, p.purok,
                          (SELECT COUNT(*) FROM received_benefits rb WHERE rb.person_id = p.id) AS aid
                   FROM persons p WHERE p.household_id = ?
                   ORDER BY (LOWER(p.relationship) IN ('household head','family head')) DESC, p.last_name, p.first_name");
$m->execute([$id]);
$members = []; $purok = ''; $head = '';
foreach (apk_pics($m->fetchAll(), ['barangay' => $h['barangay'] ?? '', 'city_municipality' => $h['city_municipality'] ?? '']) as $r) {
    [$ph, $alt] = apk_photo($r);
    if (apk_isHead($r['relationship']) && $head === '') { $head = apk_name($r); $purok = (string)$r['purok']; }
    $members[] = ['id' => (int)$r['id'], 'name' => apk_name($r), 'age' => apk_age($r['birthday'], $r['age']), 'rel' => $r['relationship'],
                  'head' => apk_isHead($r['relationship']), 'aid' => (int)$r['aid'], 'sex' => (string)$r['sex'], 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
$s = $db->prepare("SELECT COUNT(*), COALESCE(SUM(rb.amount),0) FROM received_benefits rb JOIN persons p ON p.id = rb.person_id WHERE p.household_id = ?");
$s->execute([$id]);
[$given, $sum] = $s->fetch(PDO::FETCH_NUM);
// House on the map? (encoder and admin; no table yet = no houses)
$loc = null;
if (in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true)) {
    $loc = ['on' => false, 'photo' => 0];
    try {
        $q = $db->prepare("SELECT photo, UNIX_TIMESTAMP(updated_at) AS ver FROM household_map WHERE household_id = ?");
        $q->execute([$id]);
        if ($r = $q->fetch()) $loc = ['on' => true, 'photo' => (string)$r['photo'] !== '' ? (int)$r['ver'] : 0];
    } catch (Throwable $e) {}
}
apk_json(['ok' => true, 'household' => [
    'loc' => $loc,
    'id' => (int)$h['id'], 'head' => $head, 'hasHead' => $head !== '',
    'address' => implode(', ', array_filter([$purok, $h['barangay'] ?? '', $h['city_municipality'] ?? '', $h['province'] ?? ''])),
    'province' => $h['province'] ?? '', 'town' => $h['city_municipality'] ?? '', 'brgy' => $h['barangay'] ?? '',
    'given' => (int)$given, 'total' => (float)$sum,
], 'members' => $members]);
