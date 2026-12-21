<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=lookup  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── QR scan: res_id → persons.id → MCL Cares record with the same name + address ── */
$code = apk_qrValue((string)($_GET['code'] ?? ''));
if ($code === '' || strlen($code) > 120) apk_json(['ok' => false, 'msg' => 'This QR code is empty or not readable.']);
$p = null;
try { $st = $db->prepare('SELECT id FROM persons WHERE TRIM(res_id) = ? LIMIT 1'); $st->execute([$code]); $p = $st->fetch() ?: null; } catch (Throwable $e) {}
if (!$p && ctype_digit($code)) { $st = $db->prepare('SELECT id FROM persons WHERE id = ? LIMIT 1'); $st->execute([(int)$code]); $p = $st->fetch() ?: null; }
if ($p) apk_json(['ok' => true, 'id' => (int)$p['id'], 'viaMcl' => false, 'code' => $code]);
$mcl = null;
try { [$p, $mcl] = apk_mclMatch($db, $code); } catch (Throwable $e) { error_log('household_apk mcl: ' . $e->getMessage()); }
if ($p) apk_json(['ok' => true, 'id' => (int)$p['id'], 'viaMcl' => true, 'code' => $code]);
if ($mcl) apk_json(['ok' => false, 'code' => $code, 'mcl' => $mcl,
    'msg' => 'Found in MCL Cares: ' . $mcl['name'] . ($mcl['address'] ? ' (' . $mcl['address'] . ')' : '') . ' — but no resident in the household list has the same name and address.']);
apk_json(['ok' => false, 'code' => $code, 'msg' => 'No resident matches this QR code.']);
