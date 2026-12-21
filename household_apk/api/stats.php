<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=stats  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
$one = fn($sql) => (float)$db->query($sql)->fetchColumn();
$month = date('Y-m-01');
$st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(amount),0) FROM received_benefits WHERE date_received >= ?");
$st->execute([$month]);
[$mCount, $mSum] = $st->fetch(PDO::FETCH_NUM);
$recent = [];
foreach (apk_pics($db->query("
    SELECT rb.id, rb.person_id, rb.program_name, rb.benefit_type, rb.amount, rb.date_received,
           p.last_name, p.first_name, p.middle_name, p.name_ext, p.sex, p.profile_image, p.barangay, p.city_municipality
    FROM received_benefits rb JOIN persons p ON p.id = rb.person_id
    ORDER BY rb.date_received DESC, rb.id DESC LIMIT 8")->fetchAll()) as $r) {
    [$ph, $alt] = apk_photo($r);
    $recent[] = ['id' => (int)$r['person_id'], 'name' => apk_name($r), 'program' => $r['program_name'], 'type' => $r['benefit_type'],
                 'amount' => (float)$r['amount'], 'date' => apk_date($r['date_received']), 'brgy' => $r['barangay'], 'photos' => $ph, 'alt' => $alt, 'vote' => $r['vote'] ?? ''];
}
// Towns: residents and how many of them were assisted
$towns = $db->query("SELECT p.city_municipality AS t, COUNT(*) AS c, COUNT(a.person_id) AS aid
                     FROM persons p LEFT JOIN (SELECT DISTINCT person_id FROM received_benefits) a ON a.person_id = p.id
                     WHERE p.city_municipality <> '' GROUP BY p.city_municipality ORDER BY c DESC LIMIT 8")->fetchAll();
// Assistance per month, last 6 months (records + people)
$from6 = date('Y-m-01', strtotime('-5 months', strtotime(date('Y-m-01'))));
$st = $db->prepare("SELECT SUBSTR(date_received, 1, 7) AS m, COUNT(*) AS c, COUNT(DISTINCT person_id) AS p FROM received_benefits
                    WHERE date_received >= ? GROUP BY SUBSTR(date_received, 1, 7)");
$st->execute([$from6]);
$byM = [];
foreach ($st->fetchAll() as $r) $byM[$r['m']] = $r;
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $k = date('Y-m', strtotime("-$i months", strtotime(date('Y-m-01'))));
    $months[] = ['m' => date('M', strtotime($k . '-01')), 'c' => (int)($byM[$k]['c'] ?? 0), 'p' => (int)($byM[$k]['p'] ?? 0), 'now' => $i === 0];
}
// Programs
$programs = $db->query("SELECT program_name AS n, COUNT(*) AS c, COUNT(DISTINCT person_id) AS p FROM received_benefits
                        WHERE program_name <> '' GROUP BY program_name ORDER BY c DESC LIMIT 6")->fetchAll();
// Who the residents are
$sex = $db->query("SELECT SUM(UPPER(sex) = 'MALE') AS m, SUM(UPPER(sex) = 'FEMALE') AS f FROM persons")->fetch();
$ages = $db->query("SELECT SUM(age > 0 AND age < 18) AS kids, SUM(age >= 18 AND age < 60) AS adults, SUM(age >= 60) AS seniors,
                           SUM(age IS NULL OR age <= 0) AS unknown FROM persons")->fetch();
$deceased = (int)$one("SELECT COUNT(*) FROM persons WHERE UPPER(status) = 'DECEASED'");
$lastM = date('Y-m-01', strtotime('-1 month', strtotime(date('Y-m-01'))));
$st = $db->prepare("SELECT COUNT(*) FROM received_benefits WHERE date_received >= ? AND date_received < ?");
$st->execute([$lastM, $month]);
$lastCount = (int)$st->fetchColumn();
apk_json(['ok' => true,
    'months' => $months, 'programs' => $programs, 'deceased' => $deceased, 'lastMonthCount' => $lastCount,
    'sex' => ['m' => (int)($sex['m'] ?? 0), 'f' => (int)($sex['f'] ?? 0)],
    'ages' => ['kids' => (int)($ages['kids'] ?? 0), 'adults' => (int)($ages['adults'] ?? 0), 'seniors' => (int)($ages['seniors'] ?? 0), 'unknown' => (int)($ages['unknown'] ?? 0)],
    'residents'  => (int)$one("SELECT COUNT(*) FROM persons"),
    'households' => (int)$one("SELECT COUNT(*) FROM households"),
    'assisted'   => (int)$one("SELECT COUNT(DISTINCT rb.person_id) FROM received_benefits rb JOIN persons p ON p.id = rb.person_id"),
    'given'      => (int)$one("SELECT COUNT(*) FROM received_benefits"),
    'total'      => (float)$one("SELECT COALESCE(SUM(amount),0) FROM received_benefits"),
    'monthCount' => (int)$mCount, 'monthTotal' => (float)$mSum, 'monthLabel' => date('F Y'),
    'recent' => $recent, 'towns' => $towns]);
