<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ?api=news  — runs inside apk_api() (inc/api.php): $db, $lim, $off are ready */
/* ── Home ─────────────────────────────────────────────────────── */
/* ── New records since last seen (nav badges) ──────────────────── */
$max = [
    'residents'  => (int)$db->query("SELECT COALESCE(MAX(id),0) FROM persons")->fetchColumn(),
    'households' => (int)$db->query("SELECT COALESCE(MAX(id),0) FROM households")->fetchColumn(),
    'assistance' => (int)$db->query("SELECT COALESCE(MAX(id),0) FROM received_benefits")->fetchColumn(),
];
$tbl = ['residents' => 'persons', 'households' => 'households', 'assistance' => 'received_benefits'];
$new = [];
foreach ($tbl as $k => $t) {
    $seen = (int)($_GET[$k] ?? -1);
    if ($seen < 0) { $new[$k] = 0; continue; }          // first time on this phone: nothing is "new"
    $st = $db->prepare("SELECT COUNT(*) FROM $t WHERE id > ?");
    $st->execute([$seen]);
    $new[$k] = (int)$st->fetchColumn();
}
apk_json(['ok' => true, 'max' => $max, 'new' => $new]);
