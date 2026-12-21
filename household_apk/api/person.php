<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=person  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare("SELECT * FROM persons WHERE id = ? LIMIT 1");
$st->execute([$id]);
$p = $st->fetch();
if (!$p) apk_json(['ok' => false, 'msg' => 'This resident was not found. It may have been deleted.'], 404);
$p = apk_pics([$p])[0];
[$ph, $alt] = apk_photo($p);
$members = [];
if (!empty($p['household_id'])) {
    $m = $db->prepare("SELECT id, last_name, first_name, middle_name, name_ext, sex, birthday, age, relationship, profile_image
                       FROM persons WHERE household_id = ?
                       ORDER BY (LOWER(relationship) IN ('household head','family head')) DESC, last_name, first_name");
    $m->execute([$p['household_id']]);
    $mrows = apk_pics($m->fetchAll(), ['barangay' => $p['barangay'] ?? '', 'city_municipality' => $p['city_municipality'] ?? '']);
    foreach ($mrows as $r) {
        if ((int)$r['id'] === (int)$p['id']) { $r['voter_picture'] = $p['voter_picture'] ?? ''; $r['vote'] = $p['vote'] ?? ''; }
        [$mph, $malt] = apk_photo($r);
        $members[] = ['id' => (int)$r['id'], 'name' => apk_name($r), 'age' => apk_age($r['birthday'], $r['age']), 'rel' => $r['relationship'],
                      'head' => apk_isHead($r['relationship']), 'photos' => $mph, 'alt' => $malt, 'vote' => $r['vote'] ?? ''];
    }
}
$b = $db->prepare("SELECT id, program_name, benefit_type, description, amount, date_received, remarks FROM received_benefits WHERE person_id = ? ORDER BY date_received DESC, id DESC");
$b->execute([$id]);
$aid = array_map(fn($r) => ['program' => $r['program_name'], 'type' => $r['benefit_type'], 'desc' => $r['description'],
                            'amount' => (float)$r['amount'], 'date' => apk_date($r['date_received']), 'remarks' => $r['remarks']], $b->fetchAll());
$raw = [];   // values for the edit form
foreach (['household_id','province','city_municipality','barangay','purok','last_name','first_name','middle_name','name_ext','sex','civil_status',
          'educational_attainment','occupation','cellphone_no','course','religion','status','remarks','relationship','age'] as $k) $raw[$k] = (string)($p[$k] ?? '');
$raw['birthday'] = apk_ymd($p['birthday'] ?? '');
$raw['profile_image'] = !empty($p['profile_image']) ? '/assets/res-img/' . rawurlencode(basename((string)$p['profile_image'])) : '';
apk_json(['ok' => true, 'person' => [
    'id' => (int)$p['id'], 'name' => apk_name($p), 'age' => apk_age($p['birthday'] ?? '', $p['age'] ?? ''),
    'birthday' => apk_date(apk_ymd($p['birthday'] ?? '')), 'sex' => $p['sex'] ?? '', 'civil' => $p['civil_status'] ?? '',
    'rel' => $p['relationship'] ?? '', 'head' => apk_isHead($p['relationship'] ?? ''), 'status' => $p['status'] ?? '',
    'phone' => $p['cellphone_no'] ?? '', 'educ' => $p['educational_attainment'] ?? '', 'occupation' => $p['occupation'] ?? '',
    'course' => $p['course'] ?? '', 'religion' => $p['religion'] ?? '', 'remarks' => $p['remarks'] ?? '',
    'idType' => $p['id_type'] ?? '', 'res' => $p['res_id'] ?? '',
    'address' => implode(', ', array_filter([trim((string)($p['purok'] ?? '')), trim((string)($p['barangay'] ?? '')), trim((string)($p['city_municipality'] ?? '')), trim((string)($p['province'] ?? ''))])),
    'hh' => (int)($p['household_id'] ?? 0), 'photos' => $ph, 'alt' => $alt, 'vote' => $p['vote'] ?? '', 'raw' => $raw,
], 'members' => $members, 'assistance' => $aid]);
