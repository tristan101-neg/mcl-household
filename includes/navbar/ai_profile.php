<?php
// Printable household record, invoice / profile style (A4). Open it, then Print > Save as PDF.
// Place next to ai_check.php (modules/includes/navbar/). Data stays on your server.
session_start();
require_once __DIR__ . '/../config.php';

if (!in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

$hid = (int)($_GET['household_id'] ?? 0);
if ($hid <= 0) { http_response_code(400); exit('Invalid household'); }

$db = getDB();
$st = $db->prepare('SELECT * FROM households WHERE id = ?');
$st->execute([$hid]);
$hh = $st->fetch();
if (!$hh) { http_response_code(404); exit('Household not found'); }

$st = $db->prepare("SELECT * FROM persons WHERE household_id = ? ORDER BY (TRIM(relationship) = 'Household Head') DESC, id ASC");
$st->execute([$hid]);
$members = $st->fetchAll();

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function label(string $k): string { return ucwords(str_replace('_', ' ', $k)); }
function fullName(array $m): string {
    return trim(preg_replace('/\s+/', ' ', ($m['last_name'] ?? '') . ', ' . ($m['first_name'] ?? '') . ' ' . ($m['middle_name'] ?? '') . ' ' . ($m['name_ext'] ?? '')));
}
/* ── Photo: voter-list picture → uploaded photo → male/female icon (same order as the Household page) ── */
function norm(string $s): string { return preg_replace('/\s+/', ' ', strtoupper(trim($s))); }
function isSuffixW(string $w): bool { return (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $w); }
function normExt(string $s): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper($s)); }
function blobOf(string $fn, string $mn): string { return preg_replace('/\s+/', '', norm($fn) . norm($mn)); }
function personParts(array $p): array {
    $ext = normExt($p['name_ext'] ?? '');
    $strip = function (string $s) use (&$ext): string {
        $t = array_values(array_filter(explode(' ', norm($s))));
        if ($t && isSuffixW(end($t))) { $x = normExt(array_pop($t)); if ($ext === '') $ext = $x; }
        return implode(' ', $t);
    };
    $mn = $strip($p['middle_name'] ?? '');
    $fn = $strip($p['first_name'] ?? '');
    return [blobOf($fn, $mn), $ext];
}

/** person id => voter picture file name (only people that match one voter record) */
function voterPictures(array $members, array $hh): array {
    if (!defined('VOTER_DB_DSN') || !$members) return [];
    $lastNames = [];
    foreach ($members as $m) { $ln = norm($m['last_name'] ?? ''); if ($ln !== '') $lastNames[$ln] = true; }
    $lastNames = array_keys($lastNames);
    if (!$lastNames) return [];
    try {
        $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        try {
            $ph = implode(',', array_fill(0, count($lastNames), '?'));
            $q = $vdb->prepare("SELECT fullname, barangay, municipality, id_picture FROM citizens_master_list WHERE last_name_key IN ($ph)");
            $q->execute($lastNames);
        } catch (PDOException $e) {
            $conds = []; $args = [];
            foreach ($lastNames as $ln) { $conds[] = 'fullname LIKE ?'; $args[] = $ln . ',%'; }
            $q = $vdb->prepare('SELECT fullname, barangay, municipality, id_picture FROM citizens_master_list WHERE (' . implode(' OR ', $conds) . ')');
            $q->execute($args);
        }
        $map = [];
        foreach ($q->fetchAll() as $v) {
            $raw = norm($v['fullname'] ?? '');
            if ($raw === '') continue;
            if (strpos($raw, ',') !== false) { [$last, $rest] = array_map('trim', explode(',', $raw, 2)); }
            else { $tk = array_values(array_filter(explode(' ', $raw))); $last = array_pop($tk) ?? ''; $rest = implode(' ', $tk); }
            $tokens = array_values(array_filter(explode(' ', str_replace(',', ' ', $rest))));
            $ext = '';
            while (count($tokens) > 1 && isSuffixW(end($tokens))) { $x = normExt(array_pop($tokens)); if ($ext === '') $ext = $x; }
            $blobA = blobOf($tokens[0] ?? '', implode(' ', array_slice($tokens, 1)));
            $entry = ['pic' => $v['id_picture'] ?? '', 'brgy' => norm($v['barangay'] ?? ''), 'mun' => norm($v['municipality'] ?? '')];
            $lk = norm($last);
            $map[$lk . '|' . $blobA . '|' . $ext][] = $entry;
            if (count($tokens) >= 2) {
                $blobB = blobOf($tokens[0] . ' ' . $tokens[1], implode(' ', array_slice($tokens, 2)));
                if ($blobB !== $blobA) $map[$lk . '|' . $blobB . '|' . $ext][] = $entry;
            }
        }
    } catch (Throwable $e) {
        error_log('ai_profile voter lookup: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($members as $m) {
        [$blob, $ext] = personParts($m);
        $cands = $map[norm($m['last_name'] ?? '') . '|' . $blob . '|' . $ext] ?? [];
        $brgy = norm($hh['barangay'] ?? ($m['barangay'] ?? ''));
        $mun  = norm($hh['city_municipality'] ?? ($m['city_municipality'] ?? ''));
        $hit = null;
        if (count($cands) === 1) $hit = $cands[0];
        elseif (count($cands) > 1) {
            $same = array_values(array_filter($cands, fn($c) => $c['brgy'] === $brgy && $c['mun'] === $mun));
            if ($same) $hit = $same[0];
        }
        if ($hit && $hit['pic'] !== '') $out[(int)$m['id']] = $hit['pic'];
    }
    return $out;
}

function photoSources(array $m, array $voterPics): array {
    $src = [];
    $vp = $voterPics[(int)($m['id'] ?? 0)] ?? '';
    if ($vp !== '') $src[] = '/backend/residents/img_proxy.php?f=' . urlencode($vp) . '&w=120&h=120';
    $f = trim((string)($m['profile_image'] ?? ''));
    if ($f !== '') $src[] = '/assets/res-img/' . rawurlencode(basename($f));
    $src[] = '/assets/icon/' . (strtoupper((string)($m['sex'] ?? '')) === 'FEMALE' ? 'female' : 'male') . '.png';
    return $src;
}
function photoImg(array $m, array $voterPics, string $cls): string {
    $src = photoSources($m, $voterPics);
    return '<img class="' . h($cls) . '" src="' . h($src[0]) . '" alt="" data-sources="' . h(json_encode($src)) . '" onerror="nextSrc(this)">';
}

/* Received assistance for these people. Program names are looked up automatically when
   received_benefits has an "xxx_id" column that points to a table with a name/title column. */
function loadBenefits(PDO $db, array $ids): array {
    $empty = ['cols' => [], 'rows' => []];
    if (!$ids) return $empty;
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT * FROM received_benefits WHERE person_id IN ($ph)");
        $st->execute($ids);
        $rows = $st->fetchAll();
        if (!$rows) return $empty;

        $tables = [];
        foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $tables[strtolower($t)] = $t;
        }
        $hideB = ['id', 'person_id', 'created_at', 'updated_at', 'created_by', 'updated_by'];
        $lookups = [];
        foreach (array_keys($rows[0]) as $col) {
            if (in_array($col, $hideB, true) || !preg_match('/^(.+)_id$/', $col, $mm)) continue;
            $base = strtolower($mm[1]);
            foreach ([$base, $base . 's', $base . 'es', preg_replace('/y$/', 'ies', $base)] as $c) {
                if (!isset($tables[$c])) continue;
                $cst = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
                $cst->execute([$tables[$c]]);
                $have = array_map('strtolower', $cst->fetchAll(PDO::FETCH_COLUMN));
                $nameCol = null;
                foreach (['name', 'title', 'label', 'program_name', 'assistance_name', 'type_name', 'description'] as $nc) {
                    if (in_array($nc, $have, true)) { $nameCol = $nc; break; }
                }
                if (!$nameCol) continue;
                $vals = array_values(array_unique(array_filter(array_column($rows, $col), fn($v) => $v !== null && $v !== '')));
                $map = [];
                if ($vals) {
                    $p2 = implode(',', array_fill(0, count($vals), '?'));
                    $q = $db->prepare("SELECT id, `$nameCol` AS n FROM `{$tables[$c]}` WHERE id IN ($p2)");
                    $q->execute($vals);
                    foreach ($q->fetchAll() as $r) $map[$r['id']] = $r['n'];
                }
                $lookups[$col] = [ucwords(str_replace('_', ' ', $mm[1])), $map];
                break;
            }
        }

        $cols = []; $out = [];
        foreach ($rows as $r) {
            $f = [];
            foreach ($r as $k => $v) {
                if (in_array($k, $hideB, true) || $v === null || $v === '') continue;
                if (isset($lookups[$k])) { $f[$lookups[$k][0]] = $lookups[$k][1][$v] ?? $v; }
                elseif (substr($k, -3) === '_id') { continue; }
                else { $f[ucwords(str_replace('_', ' ', $k))] = $v; }
            }
            foreach ($f as $lab => $_) if (!in_array($lab, $cols, true)) $cols[] = $lab;
            $out[] = ['pid' => (int)$r['person_id'], 'f' => $f];
        }
        return ['cols' => $cols, 'rows' => $out];
    } catch (Throwable $e) {
        error_log('ai_profile benefits: ' . $e->getMessage());
        return $empty;
    }
}

$hide   = ['id', 'created_at', 'household_id', 'profile_image', 'last_name', 'first_name', 'middle_name', 'name_ext', 'relationship'];
$hhHide = ['id', 'created_at'];

/* Columns shown as table columns (only if the table has them) */
$wanted = ['sex' => 'Sex', 'age' => 'Age', 'birthday' => 'Birthday', 'civil_status' => 'Civil Status', 'status' => 'Status'];
$cols = [];
if ($members) { foreach ($wanted as $k => $lab) { if (array_key_exists($k, $members[0])) $cols[$k] = $lab; } }

/* Address fields that repeat the household's are not repeated per person */
$addrKeys = ['province', 'city_municipality', 'barangay'];
$sameAddr = function (string $k, array $m) use ($hh): bool {
    return in_array($k, ['province', 'city_municipality', 'barangay'], true)
        && strcasecmp(trim((string)($m[$k] ?? '')), trim((string)($hh[$k] ?? ''))) === 0;
};

$head = null;
foreach ($members as $m) {
    if (strcasecmp(trim((string)($m['relationship'] ?? '')), 'Household Head') === 0) { $head = $m; break; }
}
$voterPics = voterPictures($members, $hh);
$ben = loadBenefits($db, array_map(fn($m) => (int)$m['id'], $members));
$assisted = count(array_unique(array_column($ben['rows'], 'pid')));
$nameById = [];
foreach ($members as $m) $nameById[(int)$m['id']] = fullName($m);
$male = $female = 0;
foreach ($members as $m) { strtoupper((string)($m['sex'] ?? '')) === 'FEMALE' ? $female++ : $male++; }

$addrLine = implode(', ', array_filter([trim((string)($hh['barangay'] ?? '')), trim((string)($hh['city_municipality'] ?? '')), trim((string)($hh['province'] ?? ''))]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Household <?= (int)$hid ?> - <?= h($head ? fullName($head) : 'Record') ?></title>
<style>
@page { size: A4 portrait; margin: 14mm; }
* { box-sizing: border-box; }
body { font-family: Arial, Helvetica, sans-serif; font-size: 13px; line-height: 1.4; color: #1e1e1e; margin: 0; padding: 20px; background: #fff; }
.bar { max-width: 780px; margin: 0 auto 16px; text-align: right; }
.bar button { font: 600 14px Arial; padding: 10px 22px; border: 1px solid #2631fd; background: #2631fd; color: #fff; cursor: pointer; }
.sheet { max-width: 780px; margin: 0 auto; }

/* Header */
.top { display: flex; justify-content: space-between; align-items: flex-end; padding-bottom: 12px; border-bottom: 1px solid #ccc; }
.top h1 { font-size: 28px; margin: 0; letter-spacing: .02em; line-height: 1.1; }
.top .org { color: #555; font-size: 13px; margin-top: 4px; }
.top .date { color: #555; font-size: 12px; }

/* Head + counts */
.hero { display: flex; gap: 20px; align-items: center; padding: 18px 0; border-bottom: 1px solid #ccc; }
.hero .ph { width: 110px; height: 110px; }
.hero .lab { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #555; }
.hero .nm { font-size: 22px; font-weight: 700; line-height: 1.2; margin: 2px 0 8px; }
.hero .addr { font-size: 14px; }
.stats { margin-left: auto; display: flex; gap: 10px; }
.stat { border: 1px solid #bbb; padding: 8px 14px; text-align: center; min-width: 74px; }
.stat b { display: block; font-size: 22px; line-height: 1.1; }
.stat span { font-size: 11px; color: #555; text-transform: uppercase; }

.ph { object-fit: cover; object-position: center top; border: 1px solid #999; background: #f6f7f7; flex: none; }

/* Tables: blue header */
h2.sec { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; margin: 20px 0 6px; color: #555; }
table.mem { width: 100%; border-collapse: collapse; }
table.mem th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #fff; background: #2631fd; padding: 8px 10px; }
table.mem td { padding: 10px; border-bottom: 1px solid #ccc; vertical-align: middle; font-size: 13px; }
table.mem tr.row { break-inside: avoid; }
table.mem tr.is-head td { background: #f1f3ff; }
.cell-name { display: flex; align-items: center; gap: 12px; }
.cell-name .ph { width: 56px; height: 56px; }
.cell-name .nm { font-size: 15px; font-weight: 700; line-height: 1.25; }
.cell-name .rl { color: #555; font-size: 12px; margin-top: 2px; }
.extra { font-size: 12px; color: #444; margin-top: 4px; }
.extra b { color: #777; font-weight: 600; }

.foot { margin-top: 22px; color: #666; font-size: 11px; border-top: 1px solid #ccc; padding-top: 8px; display: flex; justify-content: space-between; }
@media print { .bar { display: none; } body { padding: 0; } table.mem th, tr.is-head td, </style>
</head>
<body>
<div class="bar"><button onclick="window.print()">Print / Save as PDF</button></div>
<div class="sheet">

    <div class="top">
        <div>
            <h1>HOUSEHOLD RECORD</h1>
            <div class="org">Eastern Samar Household</div>
        </div>
        <div class="date">Printed <?= h(date('M j, Y')) ?></div>
    </div>

    <div class="hero">
        <?php if ($head): ?>
            <?= photoImg($head, $voterPics, 'ph') ?>
            <div>
                <div class="lab">Head of household</div>
                <div class="nm"><?= h(fullName($head)) ?></div>
                <div class="addr"><?= h($addrLine) ?></div>
            </div>
        <?php else: ?>
            <div>
                <div class="lab">Head of household</div>
                <div class="nm" style="color:#777;">None recorded</div>
                <div class="addr"><?= h($addrLine) ?></div>
            </div>
        <?php endif; ?>
        <div class="stats">
            <div class="stat"><b><?= count($members) ?></b><span>Members</span></div>
            <div class="stat"><b><?= $male ?></b><span>Male</span></div>
            <div class="stat"><b><?= $female ?></b><span>Female</span></div>
            <div class="stat"><b><?= $assisted ?></b><span>Assisted</span></div>
        </div>
    </div>

    <h2 class="sec">Household members</h2>
    <table class="mem">
        <thead>
            <tr>
                <th>Member</th>
                <?php foreach ($cols as $lab): ?><th><?= h($lab) ?></th><?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($members as $m):
            $isHead = strcasecmp(trim((string)($m['relationship'] ?? '')), 'Household Head') === 0;
            $extras = [];
            foreach ($m as $k => $v) {
                if (in_array($k, $hide, true) || isset($cols[$k]) || $v === null || $v === '' || $sameAddr($k, $m)) continue;
                $extras[] = '<b>' . h(label($k)) . ':</b> ' . h($v);
            } ?>
            <tr class="row<?= $isHead ? ' is-head' : '' ?>">
                <td>
                    <div class="cell-name">
                        <?= photoImg($m, $voterPics, 'ph') ?>
                        <div>
                            <div class="nm"><?= h(fullName($m)) ?></div>
                            <div class="rl"><?= h($m['relationship'] ?? '') ?></div>
                            <?php if ($extras): ?><div class="extra"><?= implode(' &middot; ', $extras) ?></div><?php endif; ?>
                        </div>
                    </div>
                </td>
                <?php foreach ($cols as $k => $lab): ?><td><?= h($m[$k] ?? '') ?></td><?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="sec">Received assistance</h2>
    <?php if (!$ben['rows']): ?>
        <div style="padding:12px 10px;border:1px solid #ccc;color:#555;">No assistance recorded for this household.</div>
    <?php else: ?>
    <table class="mem">
        <thead>
            <tr>
                <th>Member</th>
                <?php foreach ($ben['cols'] as $lab): ?><th><?= h($lab) ?></th><?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($ben['rows'] as $b): ?>
            <tr class="row">
                <td><b><?= h($nameById[$b['pid']] ?? ('Person #' . $b['pid'])) ?></b></td>
                <?php foreach ($ben['cols'] as $lab): ?><td><?= h($b['f'][$lab] ?? '') ?></td><?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <div class="foot">
        <span>Eastern Samar Household &middot; Confidential</span>
        <span>Printed <?= h(date('M j, Y g:i A')) ?></span>
    </div>
</div>
<script>
function nextSrc(img) {
    var list = [];
    try { list = JSON.parse(img.getAttribute('data-sources') || '[]'); } catch (e) {}
    var i = parseInt(img.getAttribute('data-i') || '0', 10) + 1;
    if (i < list.length) { img.setAttribute('data-i', i); img.src = list[i]; }
    else { img.onerror = null; }
}
</script>
</body>
</html>