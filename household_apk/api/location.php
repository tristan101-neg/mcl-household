<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=location&id=  — one household and its place on the map. Encoder and admin only.
   Saving goes to /backend/pages/map_editor.php (same rules, photo folder and audit log as the website) */
if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true)) apk_json(['ok' => false, 'msg' => 'Your account cannot edit house locations.'], 403);
$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare('SELECT id, barangay, city_municipality FROM households WHERE id = ?');
$st->execute([$id]);
$h = $st->fetch();
if (!$h) apk_json(['ok' => false, 'msg' => 'This household was not found.'], 404);
$st = $db->prepare("SELECT last_name, first_name, middle_name, name_ext, purok, relationship, (SELECT COUNT(*) FROM persons x WHERE x.household_id = p.household_id) AS n
                    FROM persons p WHERE household_id = ? ORDER BY (LOWER(relationship) IN ('household head','family head')) DESC, id LIMIT 1");
$st->execute([$id]);
$p = $st->fetch() ?: null;
$head = $p && apk_isHead($p['relationship']);
$m = null;
try {
    $st = $db->prepare('SELECT lat, lng, photo, UNIX_TIMESTAMP(updated_at) AS ver FROM household_map WHERE household_id = ?');
    $st->execute([$id]);
    $m = $st->fetch() ?: null;
} catch (Throwable $e) {}   // the table is made on the first save
apk_json(['ok' => true, 'house' => [
    'id' => $id, 'head' => $head ? apk_name($p) : 'No household head yet', 'members' => $p ? (int)$p['n'] : 0,
    'brgy' => (string)$h['barangay'], 'town' => (string)$h['city_municipality'],
    'addr' => implode(', ', array_filter([$head ? (string)$p['purok'] : '', $h['barangay'], $h['city_municipality']])),
    'lat' => $m ? (float)$m['lat'] : null, 'lng' => $m ? (float)$m['lng'] : null, 'photo' => $m && (string)$m['photo'] !== '' ? (int)$m['ver'] : 0,
]]);
