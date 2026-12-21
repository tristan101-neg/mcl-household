<?php
session_start();

// Gzip the HTML/JSON payload (skipped if the server already compresses).
if (!ini_get('zlib.output_compression') && extension_loaded('zlib')) {
    ob_start('ob_gzhandler');
}

require_once __DIR__ .  '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';

// Role check — only admin and encoder can see "Received Assistance"
$canSeeProgram = in_array($_SESSION['role'] ?? '', ['admin', 'encoder']);

$db = getDB();

/* Shared voter matching (helpers, cached voter map, $findVoter).
 * Same include is used by dashboard.php so both pages share one cache. */
require_once __DIR__ . '/../../includes/voter_match.php';

/* ══════════════════════════════════════════════════════════════════════
 *  1) LOAD LOCAL DATA FIRST (fast, always fresh)
 * ══════════════════════════════════════════════════════════════════════ */
$households = $db->query("
    SELECT h.id, h.barangay, h.city_municipality,
           COALESCE(pc.members_count, 0)         AS members_count,
           COALESCE(bc.program_members_count, 0) AS program_members_count
    FROM households h
    LEFT JOIN (
        SELECT household_id, COUNT(*) AS members_count
        FROM persons
        GROUP BY household_id
    ) pc ON pc.household_id = h.id
    LEFT JOIN (
        SELECT p.household_id, COUNT(DISTINCT rb.person_id) AS program_members_count
        FROM received_benefits rb
        JOIN persons p ON p.id = rb.person_id
        GROUP BY p.household_id
    ) bc ON bc.household_id = h.id
    ORDER BY h.id DESC
")->fetchAll();

$hById = [];
foreach ($households as $h) $hById[(int)$h['id']] = $h;

$persons = $db->query("
    SELECT id, household_id, last_name, first_name, middle_name, name_ext,
           sex, profile_image, relationship, barangay, city_municipality, birthday
    FROM persons
    ORDER BY id ASC
")->fetchAll();

/* Age from a birthday stored as YYYY-MM-DD or MM/DD/YYYY (optionally with time). null if unknown. */
function ageFromBirthday($b): ?int {
    $b = trim((string)$b);
    if ($b === '' || strncmp($b, '0000-00-00', 10) === 0) return null;
    $d = preg_split('/[ T]/', $b)[0];
    if (strpos($d, '/') !== false) {
        $p = explode('/', $d);
        if (count($p) !== 3) return null;
        [$m, $dd, $y] = array_map('intval', $p);
    } else {
        $p = explode('-', $d);
        if (count($p) !== 3) return null;
        [$y, $m, $dd] = array_map('intval', $p);
    }
    if (!checkdate($m, $dd, $y)) return null;
    $age = (new DateTime(sprintf('%04d-%02d-%02d', $y, $m, $dd)))->diff(new DateTime('today'))->y;
    return ($age >= 0 && $age < 150) ? $age : null;
}

/* ══════════════════════════════════════════════════════════════════════
 *  3) SINGLE PASS OVER PERSONS
 *     voter stats per household, head capture (+ head's voter photo,
 *     reused instead of a second lookup), first-member fallback.
 * ══════════════════════════════════════════════════════════════════════ */
$totalHouseholds = count($households);
$totalMembers    = array_sum(array_column($households, 'members_count'));
$avgSize         = $totalHouseholds ? round($totalMembers / $totalHouseholds, 2) : 0;

$totalSpg = $totalMfa = $totalUndecided = $totalOther = 0;

$householdVoterStats = [];
$headByHousehold     = [];
$headPicByHousehold  = [];
$headVsByHousehold   = [];   // head's own voting status: Y / N / U / ''
$firstByHousehold    = [];

foreach ($persons as $m) {
    $hid = (int)$m['household_id'];
    if (!isset($hById[$hid])) continue;

    if (!isset($householdVoterStats[$hid])) {
        $householdVoterStats[$hid] = ['Y' => 0, 'N' => 0, 'U' => 0, 'O' => 0];
    }
    if (!isset($firstByHousehold[$hid])) {
        $firstByHousehold[$hid] = (int)$m['id'];
    }

    $h       = $hById[$hid];
    $brgyKey = $normalize($h['barangay'] ?? '')          ?: $normalize($m['barangay'] ?? '');
    $munKey  = $normalize($h['city_municipality'] ?? '') ?: $normalize($m['city_municipality'] ?? '');

    $matched = $findVoter($m, $brgyKey, $munKey);

    if (!isset($headByHousehold[$hid])
        && strcasecmp(trim((string)($m['relationship'] ?? '')), 'Household Head') === 0) {
        $headByHousehold[$hid]    = $m;
        $headPicByHousehold[$hid] = ($matched && !empty($matched['pic'])) ? $matched['pic'] : '';
        $headVsByHousehold[$hid]  = ($matched && in_array($matched['status'] ?? '', ['Y', 'N', 'U'], true))
            ? $matched['status'] : '';
    }

    $key = ($matched !== null && in_array($matched['status'], ['Y', 'N', 'U'], true))
        ? $matched['status'] : 'O';
    $householdVoterStats[$hid][$key]++;
}
unset($persons);

foreach ($householdVoterStats as $s) {
    $totalSpg       += $s['Y'];
    $totalMfa       += $s['N'];
    $totalUndecided += $s['U'];
    $totalOther     += $s['O'];
}

/* ══════════════════════════════════════════════════════════════════════
 *  4) BUILD COMPACT ROW DATA (rendered client-side, only for visible rows)
 * ══════════════════════════════════════════════════════════════════════ */
$rows = [];
foreach ($households as $h) {
    $hid  = (int)$h['id'];
    $head = $headByHousehold[$hid] ?? null;
    $vs   = $householdVoterStats[$hid] ?? ['Y' => 0, 'N' => 0, 'U' => 0, 'O' => 0];

    $viewId  = $head['id'] ?? ($firstByHousehold[$hid] ?? 0);
    $female  = $head && ($head['sex'] ?? '') === 'FEMALE';
    $sources = [];

    if ($head) {
        $pic = $headPicByHousehold[$hid] ?? '';
        if ($pic) $sources[] = '../residents/img_proxy.php?f=' . urlencode($pic) . '&w=120&h=120';
        if (!empty($head['profile_image'])) $sources[] = '/assets/res-img/' . urlencode($head['profile_image']);
    }

    $rows[] = [
        'id'       => $hid,
        'head'     => $head ? trim(preg_replace('/\s+/', ' ',
                        ($head['last_name'] ?? '') . ', ' . ($head['first_name'] ?? '') . ' ' .
                        ($head['middle_name'] ?? '') . ' ' . ($head['name_ext'] ?? ''))) : '',
        'initials' => $head ? strtoupper(substr($head['first_name'] ?? '', 0, 1) . substr($head['last_name'] ?? '', 0, 1)) : '',
        'gender'   => $female ? 'female' : 'male',
        'bg'       => $female ? '#db2777' : '#2563eb',
        'src'      => $sources,
        'addr'     => ($h['barangay'] ?? '') . ', ' . ($h['city_municipality'] ?? ''),
        'members'  => (int)$h['members_count'],
        'age'      => $head ? ageFromBirthday($head['birthday'] ?? '') : null,
        'prog'     => (int)$h['program_members_count'],
        'view'     => (int)$viewId,
        'vs'       => $headVsByHousehold[$hid] ?? '',   // head's voting status (icon + panel border)
        'y' => (int)$vs['Y'], 'n' => (int)$vs['N'], 'u' => (int)$vs['U'], 'o' => (int)$vs['O'],
    ];
}
$rowsJson = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
                             | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
unset($rows, $headByHousehold, $householdVoterStats, $headPicByHousehold, $headVsByHousehold, $firstByHousehold);

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household</title>

<link rel="icon" type="image" href="/assets/logo/mcl-cares-lg.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=EB+Garamond:wght@400;500&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<style>
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
    --display:'Anton','Arial Narrow',Impact,sans-serif;
    --serif:'EB Garamond',Georgia,serif;
    --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }

/* 1180px wrap: filter bar on top, then 3 columns: list | selected info | overview */
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }
.cols { display:grid; grid-template-columns:minmax(0,1fr) 300px 200px; gap:28px 32px; padding:32px 0 64px; align-items:start; }
#tableView { grid-column:1; grid-row:2; }
.side { grid-column:2; grid-row:2; }
.side.side-ov { grid-column:3; }
.side-filter { grid-column:1 / -1; grid-row:1; }

/* Wide screens: wrapper is ignored, so both asides remain separate grid columns */
.side-stack { display:contents; }

.side { position:sticky; top:16px; }
.side, .side-filter {
    align-self:start; text-align:left;
    max-height:calc(100vh - 32px);
    overflow-y:auto;
    scrollbar-width:none;          /* hide the scrollbar (Firefox) */
}
.side::-webkit-scrollbar, .side-filter::-webkit-scrollbar { display:none; }  /* hide it (Chrome/Edge/Safari) */

/* ===== Household grid (image + head name cards) ===== */
#hhTable { width:100% !important; border:0 !important; --col-age:72px; --col-mem:90px; }

/* Header row: AGE / MEMBERS labels above their columns */
#hhTable > thead, #hhTable > thead > tr, #hhTable > thead > tr > th { display:block; padding:0 !important; border:0 !important; background:transparent !important; box-shadow:none !important; }
.list-head { display:flex; justify-content:flex-end; align-items:flex-end; padding:0 1px 6px 0; }
.list-head span { flex:none; text-align:center; font-size:.72rem; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; line-height:1.25; padding:0 6px; }
.list-head .lh-age { width:var(--col-age); }
.list-head .lh-mem { width:var(--col-mem); }

/* tbody becomes a 1-column grid; each <tr> is one card */
#hhTable > tbody { display:grid; grid-template-columns:minmax(0, 1fr); gap:8px; }
#hhTable > tbody > tr { display:block; }
#hhTable > tbody > tr:has(td.dt-empty) { grid-column:1 / -1; }

#hhTable > tbody > tr > td { display:block; padding:0 !important; border:0 !important; box-shadow:none !important; background:transparent !important; text-align:left !important; font-size:.92rem !important; font-weight:normal !important; }
#hhTable > tbody > tr > td.dt-empty { padding:32px 0 !important; text-align:center !important; color:var(--muted); }

.res-item { display:flex; align-items:center; gap:0; height:64px; padding:0; margin:0; background:#fff; border:1px solid var(--line); cursor:pointer; overflow:hidden; transition:border-color .15s, background .15s; }
.res-item:hover { border-color:var(--blue); }
.res-item:focus-visible { outline:2px solid var(--ink); outline-offset:2px; }
.res-item.selected { border-color:var(--blue); background:#f6f7ff; }

/* Fixed square photo, flush to the card edges, right border only */
.photo-box { width:64px; height:64px; min-width:64px; flex:none; margin-right:12px; border:0; border-right:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:flex; align-items:center; justify-content:center; background:#fff; }
.photo-box img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

.res-name { flex:1 1 auto; min-width:0; align-self:center; padding:4px 12px 4px 0; max-height:100%; overflow:hidden; font-size:.82rem; font-weight:600; line-height:1.35; display:flex; align-items:center; flex-wrap:wrap; gap:4px; }
.res-name .name-text { overflow-wrap:anywhere; min-width:0; }

/* Age / Members cells (after the name) */
.res-cell { flex:none; align-self:stretch; display:flex; align-items:center; justify-content:center; border-left:1px solid var(--line); font-size:.85rem; font-weight:600; font-variant-numeric:tabular-nums; }
.res-age { width:var(--col-age); }
.res-mem { width:var(--col-mem); }
.res-cell.zero { color:var(--muted); font-weight:500; }

/* ===== Right columns (info + overview + filters) ===== */
.side h3, .side-filter h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; line-height:1.3; overflow-wrap:anywhere; }
.side .box, .side-filter .box { margin-bottom:0; }
.side-filter { position:static; max-height:none; overflow:visible; }
.side-filter h3 { margin-bottom:4px; }
.side-filter p { margin-bottom:14px; }
.filter-row { display:grid; grid-template-columns:2fr 1fr 1fr auto; gap:14px; align-items:end; }
.filter-row .f-g { margin-bottom:0; }
.filter-row .s-btn.full { width:auto; height:42px; padding:0 22px; }
.side p, .side-filter p { font-size:.85rem; margin-bottom:14px; }

/* Selected household: white panel with the normal border */
#infoBox { background:#fff; border:1px solid var(--line); border-radius:2px; padding:20px; }
#infoBox .meta { margin-bottom:18px; }
#infoBox .meta td { border-bottom-color:var(--line); }
#infoBox .meta tr:last-child td { border-bottom:0; }

/* Panel border follows the head's voting status: SPG = green, MFA = red, anything else = gray */
#infoBox { transition:border-color .15s; }
#infoBox.vs-spg { border-color:#198754; }
#infoBox.vs-mfa { border-color:var(--red); }

.res-name i { font-size:.95rem; }

/* Plain fields */
.f-g { margin-bottom:14px; text-align:left; }
.f-g label { display:block; font-size:.82rem; color:var(--muted); margin-bottom:4px; }
.f-g input, .f-g select { width:100%; height:42px; padding:8px 12px; border:1px solid var(--line); border-radius:2px; font:.85rem var(--font); color:var(--ink); background:#fff; outline:none; transition:border-color .15s; }
.f-g input:hover, .f-g input:focus, .f-g select:hover:not(:disabled), .f-g select:focus { border-color:var(--blue); }
.f-g select { appearance:none; -webkit-appearance:none; padding-right:36px; cursor:pointer; text-overflow:ellipsis;
    background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' fill='none' stroke='%231e1e1e' stroke-width='1.6'/%3E%3C/svg%3E") no-repeat right 12px center; }
.f-g select:disabled { background-color:var(--panel); cursor:not-allowed; color:var(--muted); }

/* Buttons */
.s-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; font:600 .85rem var(--font); padding:10px 22px; border:1px solid var(--blue); background:#fff; color:var(--blue); cursor:pointer; border-radius:2px; transition:background .15s, color .15s, border-color .15s; }
.s-btn:hover:not(:disabled) { background:var(--blue); color:#fff; border-color:var(--blue); }
.s-btn:disabled { opacity:.35; cursor:default; }
.s-btn.full { width:100%; }

/* Info tables */
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:14px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); vertical-align:top; text-align:left; }
.meta td:first-child { color:var(--muted); white-space:nowrap; padding-right:14px; width:1%; }
.meta td:last-child  { text-align:right; overflow-wrap:anywhere; }

/* Photo above the name in the info panel */
.info-photo { width:96px; height:96px; margin-bottom:14px; border:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:none; align-items:center; justify-content:center; background:#fff; }
.info-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

.act-row { display:flex; gap:10px; }
.act-row .s-btn { flex:1 1 0; padding:10px 0; font-size:1.1rem; }

/* DataTables controls: flat */
.dt-container .form-select, .dt-container .form-control { border-radius:0; }
.dt-container .dt-paging { margin-top:8px; }


/* Action buttons: filled normally, darker fill on hover. View = blue, Edit = yellow, Add / Received = green */
.s-btn.viewBtn      { background:var(--blue); border-color:var(--blue); color:#fff; }
.s-btn.addBtn,
.s-btn.receivedBtn  { background:#198754;     border-color:#198754;     color:#fff; }
.s-btn.editPhotoBtn { background:#ffc107;     border-color:#ffc107;     color:#1e1e1e; }

.s-btn.viewBtn:hover:not(:disabled)      { background:#1a23c9; border-color:#1a23c9; color:#fff; }
.s-btn.addBtn:hover:not(:disabled),
.s-btn.receivedBtn:hover:not(:disabled)  { background:#146c43; border-color:#146c43; color:#fff; }
.s-btn.editPhotoBtn:hover:not(:disabled) { background:#d39e00; border-color:#d39e00; color:#1e1e1e; }

/* ===== Responsive ===== */
/* Narrower side columns (still sticky) */
@media (max-width:1100px) {
    .cols { grid-template-columns:minmax(0,1fr) 260px 180px; gap:28px 24px; }
}
/* Tablet: list on the left, info + overview stacked and sticky on the right */
@media (max-width:991px) {
    .cols { grid-template-columns:minmax(0,1fr) 280px; gap:28px 24px; }
    .side-filter { grid-column:1 / -1; grid-row:1; }
    #tableView { grid-column:1; grid-row:2; }
    .side-stack {
        display:flex; flex-direction:column; gap:20px;
        grid-column:2; grid-row:2; align-self:start;
        position:sticky; top:16px;
        max-height:calc(100vh - 32px); overflow-y:auto;
        scrollbar-width:none;
    }
    .side-stack::-webkit-scrollbar { display:none; }
    .side-stack > .side { position:static; flex:none; align-self:stretch; max-height:none; overflow:visible; }

    /* Slightly more compact so both fit on screen */
    .side-stack #infoBox { padding:16px; }
    .side-stack .info-photo { width:72px; height:72px; margin-bottom:10px; }
    .side-stack .meta td { padding:6px 0; }
    .side-stack #infoBox .meta { margin-bottom:12px; }

    .filter-row { grid-template-columns:1fr 1fr; }
}
/* Mobile: filter, info, overview, then the list (not sticky) */
@media (max-width:767px) {
    .cols { grid-template-columns:1fr; gap:28px; }
    .side-stack { display:contents; }
    #tableView, .side, .side.side-ov, .side-filter { grid-column:1; grid-row:auto; }
    .side, .side-stack > .side { position:static; max-height:none; overflow:visible; }
    .side-filter { order:-2; }
    .side { order:-1; }
}
@media (max-width:575px) {
    #hhTable { --col-age:48px; --col-mem:64px; }
    .list-head span { font-size:.66rem; padding:0 4px; }
    .filter-row { grid-template-columns:1fr; }
    .filter-row .s-btn.full { width:100%; }
}
</style>
</head>
<body>

<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<main class="wrap">
  <div class="cols">

    <!-- ===== LEFT: household grid (image + head name) ===== -->
    <div id="tableView">
        <table id="hhTable" class="table w-100">
            <thead><tr><th>
                <div class="list-head">
                    <span class="lh-age">Age</span>
                    <span class="lh-mem">Members</span>
                </div>
            </th></tr></thead>
            <tbody></tbody>
        </table>
    </div>

    <div class="side-stack">

    <!-- ===== MIDDLE: selected household ===== -->
    <aside class="side">

      <!-- Info for the selected household (defaults to the first row) -->
      <div class="box" id="infoBox">
        <div class="info-photo" id="infoPhoto"></div>
        <h3 id="infoName">No household selected</h3>
        <table class="meta"><tbody id="infoMeta"></tbody></table>
        <div class="act-row" id="actRow">
            <button type="button" class="s-btn act-btn viewBtn" title="View Household" aria-label="View Household" disabled><i class="bi bi-eye"></i></button>
            <?php if ($canSeeProgram): ?>
            <button type="button" class="s-btn act-btn addBtn" title="Add Member" aria-label="Add Member" disabled><i class="bi bi-person-plus"></i></button>
            <?php endif; ?>
        </div>
      </div>

    </aside>

    <!-- ===== RIGHT: overview ===== -->
    <aside class="side side-ov">

      <!-- Totals (follow Municipality / Barangay only, not the search box) -->
      <div class="box">
        <h3>Overview</h3>
        <table class="meta"><tbody>
            <tr><td>Households</td><td id="statHouseholds"><?= number_format($totalHouseholds) ?></td></tr>
            <tr><td>Total Members</td><td id="statMembers"><?= number_format($totalMembers) ?></td></tr>
            <tr><td>Avg Size</td><td id="statAvg"><?= $avgSize ?></td></tr>
            <tr><td><i class="bi bi-check-circle-fill text-success me-1"></i>Verified SPG</td><td id="statSpg"><?= number_format($totalSpg) ?></td></tr>
            <tr><td><i class="bi bi-x-circle-fill text-danger me-1"></i>MFA</td><td id="statMfa"><?= number_format($totalMfa) ?></td></tr>
            <tr><td><i class="bi bi-question-circle-fill text-warning me-1"></i>Undecided</td><td id="statUndecided"><?= number_format($totalUndecided) ?></td></tr>
            <tr><td>Other</td><td id="statOther"><?= number_format($totalOther) ?></td></tr>
        </tbody></table>
      </div>

    </aside>

    </div><!-- /.side-stack -->

    <!-- ===== TOP: filters ===== -->
    <aside class="side-filter">
      <div class="box">
        <h3>Find a Household</h3>
        <p>Search by head of household and filter by municipality or barangay.</p>

        <div class="filter-row">
        <div class="f-g">
            <label for="liveSearch">Fullname</label>
            <input type="text" id="liveSearch" autocomplete="off"
                title='All words must match, in any order. Use "quotes" for an exact phrase and -word to exclude.'>
        </div>

        <div class="f-g">
            <label for="municipalityFilter">Municipality</label>
            <select id="municipalityFilter">
                <option value="">— All —</option>
            </select>
        </div>

        <div class="f-g">
            <label for="barangayFilter">Barangay</label>
            <select id="barangayFilter" disabled>
                <option value="">— All —</option>
            </select>
        </div>

        <button type="button" id="resetBtn" class="s-btn full"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
        </div>
      </div>
    </aside>

  </div>
</main>

<!-- ── SCRIPTS ── -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>

<script>
    const HH_ROWS = <?= $rowsJson ?>;
    const CAN_ADD = <?= $canSeeProgram ? 'true' : 'false' ?>;

    const ROW_BY_ID = {};
    HH_ROWS.forEach(r => { ROW_BY_ID[r.id] = r; });

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /* ── Avatar fallback chain: voter photo → uploaded photo → gender icon → initials ── */
    window.avatarErrorIcon = function (img) {
        img.onerror = null;
        const span = document.createElement('span');
        span.style.cssText = 'font-size:.85rem;font-weight:700;color:#1f2d3d;';
        span.textContent = img.dataset.initials || '?';
        img.replaceWith(span);
    };

    window.avatarErrorSSR = function (img, idx) {
        let sources = [];
        try { sources = JSON.parse(img.dataset.sources || '[]'); } catch (e) {}
        const next = idx + 1;
        if (next < sources.length) {
            img.src = sources[next];
            img.setAttribute('onerror', 'avatarErrorSSR(this,' + next + ')');
            return;
        }
        const gender = img.dataset.gender === 'female' ? 'female' : 'male';
        img.removeAttribute('data-sources');
        const sz = parseInt(img.dataset.icon || '36', 10);
        img.style.cssText = 'width:' + sz + 'px;height:' + sz + 'px;object-fit:contain;opacity:.75;';
        img.setAttribute('onerror', 'avatarErrorIcon(this)');
        img.src = '/assets/icon/' + gender + '.png';
    };

    /* ── Row renderers ── */
    function photoImg(r, icon) {
        icon = icon || 36;
        if (r.src.length) {
            return '<img src="' + esc(r.src[0]) + '" loading="lazy"' +
                   ' data-sources="' + esc(JSON.stringify(r.src)) + '"' +
                   ' data-gender="' + r.gender + '" data-initials="' + esc(r.initials || '?') + '"' +
                   ' data-icon="' + icon + '" onerror="avatarErrorSSR(this,0)">';
        }
        return '<img src="/assets/icon/' + r.gender + '.png" loading="lazy"' +
               ' style="width:' + icon + 'px;height:' + icon + 'px;object-fit:contain;opacity:.75;"' +
               ' data-initials="' + esc(r.initials || '?') + '" onerror="avatarErrorIcon(this)">';
    }

    function photoCell(r) {
        return '<div class="photo-box">' + photoImg(r, 36) + '</div>';
    }

    /* Head's voting-status icon after the name (same icons as the Residents page) */
    const VOTER_BADGES = {
        Y: '<i class="bi bi-check-circle-fill text-success ms-1" title="SPG"></i>',
        N: '<i class="bi bi-x-circle-fill text-danger ms-1" title="MFA"></i>',
        U: '<i class="bi bi-question-circle-fill text-warning ms-1" title="UNDECIDED"></i>'
    };

    function itemHtml(r) {
        const name = r.head
            ? '<span class="name-text">' + esc(r.head) + '</span>' + (VOTER_BADGES[r.vs] || '')
            : '<span class="name-text text-muted fst-italic">No Head</span>';
        return '<div class="res-item" data-id="' + r.id + '" tabindex="0" role="button">' +
                   photoCell(r) +
                   '<div class="res-name">' + name + '</div>' +
                   '<div class="res-cell res-age' + (r.age === null ? ' zero' : '') + '">' + (r.age === null ? '—' : esc(r.age)) + '</div>' +
                   '<div class="res-cell res-mem' + (r.members ? '' : ' zero') + '">' + esc(r.members) + '</div>' +
               '</div>';
    }

    function votingHtml(r) {
        if (!r.y && !r.n && !r.u) return '—';
        const parts = [];
        if (r.y) parts.push('<div><i class="bi bi-check-circle-fill text-success me-1"></i>' + r.y + ' SPG</div>');
        if (r.n) parts.push('<div><i class="bi bi-x-circle-fill text-danger me-1"></i>' + r.n + ' MFA</div>');
        if (r.u) parts.push('<div><i class="bi bi-question-circle-fill text-warning me-1"></i>' + r.u + ' Undecided</div>');
        return parts.join('');
    }

    /* ── Google-style search ───────────────────────────── */
    function normalizeText(s) {
        return String(s ?? '')
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[,.;]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function parseSearchQuery(raw) {
        const include = [], exclude = [];
        const re = /(-?)"([^"]+)"|(-?)(\S+)/g;
        let m;
        while ((m = re.exec(raw || '')) !== null) {
            const neg  = (m[1] === '-') || (m[3] === '-');
            const text = normalizeText(m[2] ?? m[4]);
            if (!text || text === '-') continue;
            (neg ? exclude : include).push(text);
        }
        return { include, exclude };
    }

    function buildRowHaystack(head, addr) {
        head = String(head ?? '');
        let alt = '';
        if (head.includes(',')) {
            const i = head.indexOf(',');
            alt = head.slice(i + 1) + ' ' + head.slice(0, i);
        }
        return normalizeText(head + ' ' + alt + ' ' + String(addr ?? ''));
    }

    let parsedQuery = { include: [], exclude: [] };
    let selectedId  = null;

    $(document).ready(function () {

        function highlightSelected() {
            $('#hhTable .res-item').each(function () {
                $(this).toggleClass('selected', selectedId !== null && String($(this).data('id')) === String(selectedId));
            });
        }

        function renderInfo(r) {
            const $view = $('#actRow .viewBtn');
            const $add  = $('#actRow .addBtn');

            // Border color by the head's voting status (no household / Undecided / other = gray)
            $('#infoBox')
                .toggleClass('vs-spg', !!r && r.vs === 'Y')
                .toggleClass('vs-mfa', !!r && r.vs === 'N');

            if (!r) {
                $('#infoPhoto').empty().css('display', 'none');
                $('#infoName').text('No household selected');
                $('#infoMeta').empty();
                $view.prop('disabled', true).removeAttr('data-url');
                $add.prop('disabled', true).removeAttr('data-url');
                return;
            }

            const rows = [
                ['Address', esc(r.addr)],
                ['Head age', r.age === null ? '—' : esc(r.age)],
                ['Members', esc(r.members)],
                ['Voting status', votingHtml(r)]
            ];
            if (CAN_ADD) rows.push(['Received assistance', esc(r.prog)]);

            $('#infoPhoto').html(photoImg(r, 56)).css('display', 'flex');
            $('#infoName').text(r.head || 'No Head');
            $('#infoMeta').html(rows.map(x => '<tr><td>' + x[0] + '</td><td>' + x[1] + '</td></tr>').join(''));

            $view.prop('disabled', !r.view).attr('data-url', '../residents/view.php?id=' + r.view);
            $add.prop('disabled', false).attr('data-url', '../residents/add.php?household_id=' + r.id);
        }

        /* ── DATATABLE (client-side data, one column: image + head name, shown as a grid) ── */
        const table = $('#hhTable').DataTable({
            data: HH_ROWS,
            deferRender: true,
            pageLength: 24,
            lengthMenu: [12, 24, 48, 96],
            searching: true,
            ordering: false,
            order: [],                       // keep server order (newest household first)
            autoWidth: false,
            layout: { topEnd: null },
            language: { emptyTable: 'No households found.', zeroRecords: 'No households found.' },
            columns: [
                { data: null, orderable: false,
                  render: (d, t, r) => t === 'display' ? itemHtml(r) : (r.head + ' ' + r.addr) }
            ],
            drawCallback: function (settings) {
                const rows = this.api().rows({ search: 'applied' }).data().toArray();

                // Keep the selection if still listed, otherwise fall back to the first row
                if (!rows.length) selectedId = null;
                else if (!rows.some(r => r.id === selectedId)) selectedId = rows[0].id;

                highlightSelected();
                renderInfo(selectedId !== null ? ROW_BY_ID[selectedId] : null);

                // No results: hide "entries per page", "Showing 0 to 0..." and pagination
                $(settings.nTableWrapper)
                    .find('.dt-length, .dt-info, .dt-paging')
                    .css('display', rows.length ? '' : 'none');
                $('#hhTable .list-head').css('visibility', rows.length ? '' : 'hidden');
            }
        });

        /* ── CUSTOM SEARCH (name + municipality + barangay) ── */
        $.fn.dataTable.ext.search.push(function (settings, data, dataIndex, rowData) {
            if (settings.nTable.id !== 'hhTable' || !rowData) return true;

            const munFilter  = $('#municipalityFilter').val().trim().toLowerCase();
            const brgyFilter = $('#barangayFilter').val().trim().toLowerCase();
            const addr       = String(rowData.addr || '').toLowerCase();

            if (parsedQuery.include.length || parsedQuery.exclude.length) {
                const hay = buildRowHaystack(rowData.head, rowData.addr);
                if (!parsedQuery.include.every(t => hay.includes(t))) return false;
                if (parsedQuery.exclude.some(t => hay.includes(t)))   return false;
            }
            if (munFilter  && !addr.includes(munFilter))  return false;
            if (brgyFilter && !addr.includes(brgyFilter)) return false;
            return true;
        });

        /* ── STATS: follow Municipality / Barangay only (NOT the search box) ── */
        function updateStats() {
            const mun  = $('#municipalityFilter').val().trim().toLowerCase();
            const brgy = $('#barangayFilter').val().trim().toLowerCase();
            let hh = 0, mem = 0, y = 0, n = 0, u = 0, o = 0;

            for (const r of HH_ROWS) {
                if (mun || brgy) {
                    const addr = r.addr.toLowerCase();
                    if (mun  && !addr.includes(mun))  continue;
                    if (brgy && !addr.includes(brgy)) continue;
                }
                hh++; mem += r.members; y += r.y; n += r.n; u += r.u; o += r.o;
            }

            const fmt = v => v.toLocaleString('en-US');
            $('#statHouseholds').text(fmt(hh));
            $('#statMembers').text(fmt(mem));
            $('#statAvg').text(hh ? Math.round(mem / hh * 100) / 100 : 0);
            $('#statSpg').text(fmt(y));
            $('#statMfa').text(fmt(n));
            $('#statUndecided').text(fmt(u));
            $('#statOther').text(fmt(o));
        }

        // Any filter change: info panel goes back to the first row
        function applyFilters() {
            selectedId = null;
            updateStats();
            table.draw();
        }

        /* ── Selection ── */
        function selectHousehold(id, fromUser) {
            selectedId = id;
            highlightSelected();
            renderInfo(ROW_BY_ID[id] || null);
            // Only mobile needs to scroll up: on wider screens the panel is sticky
            if (fromUser && window.matchMedia('(max-width: 767px)').matches) {
                document.getElementById('infoBox').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        $(document).on('click', '#hhTable tbody tr', function () {
            const id = $(this).find('.res-item').data('id');
            if (id === undefined) return;
            selectHousehold(id, true);
        });

        $(document).on('keydown', '.res-item', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                selectHousehold($(this).data('id'), true);
            }
        });

        /* ── LOCATION JSON ── */
        let locationData = {};
        $.getJSON('../../ph_municipal_brgy_2019v2.json', function (data) {
            locationData = data;
            const frag = document.createDocumentFragment();
            Object.keys(data).sort().forEach(function (mun) {
                const o = document.createElement('option');
                o.value = mun; o.textContent = mun;
                frag.appendChild(o);
            });
            document.getElementById('municipalityFilter').appendChild(frag);
        });

        /* ── MUNICIPALITY → BARANGAY CASCADE ── */
        $('#municipalityFilter').on('change', function () {
            const mun   = $(this).val();
            const $brgy = $('#barangayFilter');
            $brgy.empty().append('<option value="">— All —</option>');
            if (mun && locationData[mun]) {
                locationData[mun].forEach(function (brgy) {
                    $brgy.append($('<option>', { value: brgy, text: brgy }));
                });
                $brgy.prop('disabled', false);
            } else {
                $brgy.prop('disabled', true);
            }
            applyFilters();
        });

        $('#barangayFilter').on('change', applyFilters);

        /* debounce search (stats ignore the search box) */
        let searchTimer;
        $('#liveSearch').on('input', function () {
            const val = $(this).val();
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                parsedQuery = parseSearchQuery(val);
                applyFilters();
            }, 200);
        });

        /* ── RESET ── */
        $('#resetBtn').on('click', function () {
            $('#liveSearch').val('');
            parsedQuery = { include: [], exclude: [] };
            $('#municipalityFilter').val('');
            $('#barangayFilter')
                .empty()
                .append('<option value="">— All —</option>')
                .prop('disabled', true);
            applyFilters();
        });

        /* ── MODAL — delegate to navbar's loadModalContent ── */
        $(document).on('click', '.viewBtn, .addBtn', function () {
            const url = $(this).attr('data-url');
            if (!url) return;
            loadModalContent('viewModal', '#viewContent', url);
        });
    });
</script>
</body>
</html>