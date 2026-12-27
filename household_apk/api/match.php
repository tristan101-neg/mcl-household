<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=match  — POST last, first, middle, birthday (from a scanned ID) → residents with the same or a close name, best first.
   Read only. Small spelling differences, missing second names and a changed surname (same birthday) are still found. */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') apk_json(['ok' => false, 'msg' => 'Unknown request.'], 405);
$norm = function ($s): string {
    $s = strtr(mb_strtoupper(trim((string)$s)), ['Ñ' => 'N', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', '-' => ' ']);
    $s = preg_replace('/[^A-Z0-9 ]/', '', $s);
    return trim(preg_replace(['/\b(JR|SR|II|III|IV)$/', '/\s+/'], ['', ' '], $s));
};
$field = fn($k) => mb_substr(is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '', 0, 80);
$last = $norm($field('last')); $first = $norm($field('first')); $mid = $norm($field('middle'));
$bday = preg_match('/^\d{4}-\d{2}-\d{2}$/', $field('birthday')) ? $field('birthday') : '';
if ($last === '' || $first === '') apk_json(['ok' => false, 'msg' => 'No name was found on the ID.']);

// 0 to 1: how alike two names are (spaces do not matter: DELACRUZ = DELA CRUZ)
$alike = function (string $a, string $b): float {
    $x = str_replace(' ', '', $a); $y = str_replace(' ', '', $b);
    if ($x === '' || $y === '') return 0;
    if ($x === $y) return 1;
    $s = 1 - levenshtein($x, $y) / max(strlen($x), strlen($y));
    // MARIA and MARIA CLARA: one has all the words of the other
    $wa = explode(' ', $a); $wb = explode(' ', $b);
    if ($wa[0] === $wb[0] && strlen($wa[0]) > 2 && (!array_diff($wa, $wb) || !array_diff($wb, $wa))) $s = max($s, 0.88);
    sort($wa); sort($wb);
    if ($wa === $wb) $s = max($s, 0.95);                                         // same words in another order
    return $s;
};

// Likely residents first (sound, start of the name, birthday), then compared one by one
$fw = explode(' ', $first)[0];
$sql = "SELECT id, last_name, first_name, middle_name, name_ext, sex, birthday, age, relationship, barangay, city_municipality, profile_image, status FROM persons
        WHERE SOUNDEX(last_name) = SOUNDEX(?) OR last_name LIKE ? OR first_name LIKE ? OR last_name LIKE ?";
$args = [$last, substr($last, 0, 3) . '%', $fw . '%', substr($first, 0, 5) . '%'];
if ($bday !== '') { $sql .= ' OR birthday = ?'; $args[] = $bday; }
$st = $db->prepare($sql);
$st->execute($args);
$hits = [];
while ($r = $st->fetch()) {
    $rl = $norm($r['last_name']); $rf = $norm($r['first_name']); $rm = $norm($r['middle_name']);
    $l = $alike($last, $rl); $f = $alike($first, $rf);
    if ($f < 0.8) $f = max($f, $alike($first, trim("$rf $rm")) * 0.95);          // second name saved as the middle name
    $sameB  = $bday !== '' && apk_ymd($r['birthday']) === $bday;
    $otherB = $bday !== '' && !$sameB && apk_ymd($r['birthday']) !== '';
    $m = ($mid === '' || $rm === '') ? null : ((strlen($rm) === 1 || strlen($mid) === 1) ? ($rm[0] === $mid[0] ? 1.0 : 0.0) : $alike($mid, $rm));
    $swap = min($alike($last, $rf), $alike($first, $rl));                        // last and first name saved the other way around
    $name = max(($l + $f) / 2, $swap * 0.95);
    $close = ($l >= 0.7 && $f >= 0.7) || ($l >= 0.6 && $f >= 0.88) || ($l >= 0.88 && $f >= 0.6) || $swap >= 0.85 || ($sameB && $f >= 0.8);   // same birthday + first name: surname may have changed
    if (!$close) continue;
    $exact = $l == 1.0 && $f == 1.0 && ($m === null || $m >= 0.8);
    $hits[] = ['score' => $name + ($m === null ? 0 : ($m - 0.5) * 0.2) + ($sameB ? 0.3 : 0) - ($otherB ? 0.1 : 0), 'exact' => $exact, 'sameB' => $sameB, 'row' => $r];
}
usort($hits, fn($a, $b) => [$b['exact'], $b['score']] <=> [$a['exact'], $a['score']]);
$hits = array_slice($hits, 0, 15);
$rows = [];
foreach (apk_pics(array_column($hits, 'row')) as $i => $r) {
    [$ph, $alt] = apk_photo($r);
    $rows[] = ['id' => (int)$r['id'], 'name' => apk_name($r), 'age' => apk_age($r['birthday'], $r['age']), 'addr' => trim($r['barangay'] . ', ' . $r['city_municipality'], ' ,'),
               'exact' => $hits[$i]['exact'], 'sameB' => $hits[$i]['sameB'], 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
apk_json(['ok' => true, 'rows' => $rows]);
