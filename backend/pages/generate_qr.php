<?php
session_start();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/voter_match.php';

/* ── Permission ─────────────────────────────────────────── */
$canEdit = in_array($_SESSION['role'] ?? '', ['encoder', 'admin']);

$db = getDB();

try {
    $cols = "id, res_id, id_type, last_name, first_name, middle_name, name_ext,
             sex, profile_image, barangay, city_municipality, birthday";
    try {
        // voter_status drives the SPG / MFA / Undecided icon next to each name
        $rows = $db->query("SELECT $cols, voter_status FROM persons ORDER BY id")->fetchAll();
    } catch (Throwable $e) {
        // Column missing: list still loads, just without the status icons
        error_log('QR page voter_status: ' . $e->getMessage());
        $rows = $db->query("SELECT $cols FROM persons ORDER BY id")->fetchAll();
    }
} catch (Throwable $e) {
    echo '<div style="background:#fff3f3;border:2px solid red;padding:20px;margin:20px;font-family:monospace;white-space:pre-wrap;">';
    echo '<strong>QR PAGE ERROR:</strong>' . "\n\n" . htmlspecialchars($e->getMessage());
    echo '</div>';
    exit;
}

/* ── Build person name ───────────────────────────────────── */
function buildPersonName(array $p): string
{
    $last   = trim($p['last_name']   ?? '');
    $first  = trim($p['first_name']  ?? '');
    $middle = trim($p['middle_name'] ?? '');
    $ext    = trim($p['name_ext']    ?? '');

    $firstPart = trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([$first, $middle, $ext]))));
    $name      = $firstPart ? "$last, $firstPart" : $last;
    $name      = trim(preg_replace('/\s+/', ' ', $name), ", ");

    return $name !== '' ? $name : '—';
}

/* ── Age from a birthday stored as YYYY-MM-DD or MM/DD/YYYY (optionally with time). null if unknown. ── */
function ageFromBirthday($b): ?int
{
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

/* ── Voting status → Y (SPG) / N (MFA) / U (Undecided) / '' ── */
function voterCode($v): string
{
    $v = strtoupper(trim((string)$v));
    if (in_array($v, ['Y', 'SPG', 'YES', '1'], true))       return 'Y';
    if (in_array($v, ['N', 'MFA', 'NO', '0'], true))        return 'N';
    if (in_array($v, ['U', 'UNDECIDED', 'UND'], true))      return 'U';
    return '';
}

/* ── Compact data for the list (rendered lazily in JS) ──── */
$tableData = [];
foreach ($rows as $p) {
    $mun  = trim($p['city_municipality'] ?? '');
    $brgy = trim($p['barangay'] ?? '');

    $src = [];

    // 1) voter photo (same lookup as the household page)
    $matched = $findVoter($p, $normalize($brgy), $normalize($mun));
    if ($matched && !empty($matched['pic'])) {
        $src[] = '../residents/img_proxy.php?f=' . urlencode($matched['pic']) . '&w=120&h=120';
    }

    // 2) uploaded photo
    if (!empty($p['profile_image'])) $src[] = '/assets/res-img/' . urlencode($p['profile_image']);

    $tableData[] = [
        'id'       => (int)$p['id'],
        'name'     => buildPersonName($p),
        'initials' => strtoupper(substr($p['first_name'] ?? '', 0, 1) . substr($p['last_name'] ?? '', 0, 1)),
        'gender'   => (($p['sex'] ?? '') === 'FEMALE') ? 'female' : 'male',
        'src'      => $src,
        'addr'     => implode(', ', array_filter([$brgy, $mun])) ?: '—',
        'mun'      => $mun,
        'brgy'     => $brgy,
        'type'     => trim($p['id_type'] ?? ''),
        'res'      => trim($p['res_id'] ?? ''),
        'age'      => ageFromBirthday($p['birthday'] ?? ''),
        'vs'       => voterCode($p['voter_status'] ?? ($matched['voter_status'] ?? ($matched['status'] ?? ''))),
    ];
}
$tableJson = json_encode(
    $tableData,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
);
unset($rows, $tableData);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Household Eastern Samar</title>
<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

<style>
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
    --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }

/* 3 columns: list | selected info | QR codes (filter bar spans the top) */
.wrap { max-width:1360px; margin:0 auto; padding:0 24px; }
.cols { display:grid; grid-template-columns:minmax(0,1fr) 320px 240px; gap:28px 32px; padding:32px 0 64px; align-items:start; }
#tableView   { grid-column:1; grid-row:2; }
.side-info   { grid-column:2; grid-row:2; }
.side-qr     { grid-column:3; grid-row:2; }
.side-filter { grid-column:1 / -1; grid-row:1; }

/* Wide screens: wrapper is ignored, so both asides remain separate grid columns */
.side-stack { display:contents; }

.side, .side-filter {
    align-self:start; text-align:left;
    max-height:calc(100vh - 32px);
    overflow-y:auto;
    scrollbar-width:none;
}
.side { position:sticky; top:16px; }
.side::-webkit-scrollbar, .side-filter::-webkit-scrollbar { display:none; }

/* ===== Resident grid (image + name cards) ===== */
#qrTable { width:100% !important; border:0 !important; --col-age:72px; }

/* Header row: AGE label above its column */
#qrTable > thead, #qrTable > thead > tr, #qrTable > thead > tr > th { display:block; padding:0 !important; border:0 !important; background:transparent !important; box-shadow:none !important; }
.list-head { display:flex; justify-content:flex-end; align-items:flex-end; padding:0 1px 6px 0; }
.list-head span { flex:none; text-align:center; font-size:.72rem; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; line-height:1.25; padding:0 6px; }
.list-head .lh-age { width:var(--col-age); }
#qrTable > tbody { display:grid; grid-template-columns:minmax(0, 1fr); gap:8px; }
#qrTable > tbody > tr { display:block; }
#qrTable > tbody > tr:has(td.dt-empty) { grid-column:1 / -1; }
#qrTable > tbody > tr > td { display:block; padding:0 !important; border:0 !important; box-shadow:none !important; background:transparent !important; text-align:left !important; font-size:.92rem !important; font-weight:normal !important; }
#qrTable > tbody > tr > td.dt-empty { padding:32px 0 !important; text-align:center !important; color:var(--muted); }

.res-item { display:flex; align-items:center; gap:0; height:64px; padding:0; margin:0; background:#fff; border:1px solid var(--line); cursor:pointer; overflow:hidden; transition:border-color .15s, background .15s; }
.res-item:hover { border-color:var(--blue); }
.res-item:focus-visible { outline:2px solid var(--ink); outline-offset:2px; }
.res-item.selected { border-color:var(--blue); background:#f6f7ff; }

.photo-box { width:64px; height:64px; min-width:64px; flex:none; margin-right:12px; border:0; border-right:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:flex; align-items:center; justify-content:center; background:#fff; }
.photo-box img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

.res-name { flex:1 1 auto; min-width:0; align-self:center; padding:4px 12px 4px 0; max-height:100%; overflow:hidden; font-size:.82rem; font-weight:600; line-height:1.35; display:flex; align-items:center; flex-wrap:wrap; gap:4px; }
.res-name .name-text { overflow-wrap:anywhere; min-width:0; }
.res-name i { font-size:.95rem; }

/* Age cell (after the name) */
.res-cell { flex:none; align-self:stretch; display:flex; align-items:center; justify-content:center; border-left:1px solid var(--line); font-size:.85rem; font-weight:600; font-variant-numeric:tabular-nums; }
.res-age { width:var(--col-age); }
.res-cell.zero { color:var(--muted); font-weight:500; }

/* ===== Info + QR columns and filters ===== */
.side h3, .side-filter h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; line-height:1.3; overflow-wrap:anywhere; }
.side-filter { position:static; max-height:none; overflow:visible; }
.side-filter h3 { margin-bottom:4px; }
.side-filter p { font-size:.85rem; margin-bottom:14px; }
.filter-row { display:grid; grid-template-columns:2fr 1fr 1fr auto; gap:14px; align-items:end; }
.filter-row .f-g { margin-bottom:0; }
.filter-row .s-btn.full { width:auto; height:42px; padding:0 22px; }

/* Selected resident: white panel with the normal border */
#infoBox { background:#fff; border:1px solid var(--line); border-radius:2px; padding:20px; }
#infoBox .meta { margin-bottom:18px; }
#infoBox .meta td { border-bottom-color:var(--line); }
#infoBox .meta tr:last-child td { border-bottom:0; }

/* QR panel (last column): codes stacked in one column */
#qrBox { background:#fff; border:1px solid var(--line); border-radius:2px; padding:20px; }
#qrContent { display:grid; grid-template-columns:1fr; gap:20px; }
.qr-item { text-align:center; min-width:0; }
.qr-label { font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); margin-bottom:8px; }
.qr-item img { display:block; width:100%; max-width:160px; height:auto; margin:0 auto; padding:6px; border:1px solid var(--line); box-sizing:border-box; }
.qr-value { font-size:.75rem; color:var(--muted); margin-top:8px; overflow-wrap:anywhere; }
.qr-empty { grid-column:1 / -1; font-size:.82rem; color:var(--muted); padding:30px 0; }
/* Divider between the two QR codes, reaching both edges of the panel */
#qrContent > .qr-item + .qr-item {
    margin:0 -20px;              /* cancels the #qrBox padding */
    padding:20px 20px 0;
    border-top:1px solid var(--line);
}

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

/* Info table */
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:14px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); vertical-align:top; text-align:left; }
.meta td:first-child { color:var(--muted); white-space:nowrap; padding-right:14px; width:1%; }
.meta td:last-child  { text-align:right; overflow-wrap:anywhere; }

/* Photo above the name in the info panel */
.info-photo { width:96px; height:96px; margin-bottom:14px; border:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:none; align-items:center; justify-content:center; background:#fff; }
.info-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

.act-row { display:flex; gap:10px; }
.act-row .s-btn { flex:1 1 0; padding:10px 0; }

/* Action button: filled, darker on hover. Add ID = green, Edit ID = yellow */
.s-btn.addIdBtn.add  { background:#198754; border-color:#198754; color:#fff; }
.s-btn.addIdBtn.edit { background:#ffc107; border-color:#ffc107; color:#1e1e1e; }
.s-btn.addIdBtn.add:hover:not(:disabled)  { background:#146c43; border-color:#146c43; color:#fff; }
.s-btn.addIdBtn.edit:hover:not(:disabled) { background:#d39e00; border-color:#d39e00; color:#1e1e1e; }

/* DataTables controls: flat */
.dt-container .form-select, .dt-container .form-control { border-radius:0; border-color:var(--line); font-size:.85rem; }
.dt-container .dt-paging { margin-top:8px; }
.dt-container .dt-info { font-size:.82rem; color:var(--muted); }
.page-link { border-radius:0 !important; color:var(--blue); }
.page-item.active .page-link { background-color:var(--blue); border-color:var(--blue); color:#fff; }

/* ===== ID form popup (flat, square) ===== */
.idform-popup { border:none; border-radius:0 !important; box-shadow:none !important; padding:0 !important; width:360px !important; max-width:calc(100vw - 32px) !important; position:relative !important; font-family:var(--font) !important; }
.idform-popup .swal2-title { display:none !important; }
.idform-popup .swal2-html-container { margin:0 !important; padding:0 !important; }
.idform-popup .swal2-actions { display:none !important; }
.idform-popup .swal2-validation-message { margin:8px 16px 0 16px; font-size:.8rem; }
.idform-heading { display:flex; align-items:center; width:100%; height:48px; text-align:left !important; font-weight:700; font-size:1.05rem; letter-spacing:.02em; text-transform:uppercase; padding:0 48px 0 16px; border-bottom:1px solid var(--line); box-sizing:border-box; }
.idform-close-x { position:absolute; top:0; right:0; width:48px; height:47px; display:flex; align-items:center; justify-content:center; font-size:1rem; cursor:pointer; color:var(--ink); background:transparent; border:none; padding:0; margin:0; z-index:10; transition:background .12s, color .12s; }
.idform-close-x:hover { background:var(--red); color:#fff; }
.idform-body { padding:12px 16px 16px; text-align:left !important; }
.idform-field-label { display:block; width:100%; text-align:left !important; font-size:.82rem; color:var(--muted); margin:10px 0 4px; }
.idform-field-input { display:block; width:100% !important; height:42px; margin:0 !important; padding:8px 12px; border:1px solid var(--line) !important; border-radius:2px !important; box-shadow:none !important; text-align:left !important; font:.85rem var(--font); box-sizing:border-box; transition:border-color .15s; }
.idform-field-input:hover, .idform-field-input:focus { outline:none; border-color:var(--blue) !important; }
.idform-save-wrap { display:flex; justify-content:flex-end !important; width:100%; margin-top:18px; }
.idform-save-btn { background:var(--blue); color:#fff; border:1px solid var(--blue); border-radius:2px; padding:10px 28px; font:600 .85rem var(--font); letter-spacing:.03em; text-transform:uppercase; cursor:pointer; transition:background .15s, border-color .15s; }
.idform-save-btn:hover { background:var(--ink); border-color:var(--ink); }

/* ===== Responsive ===== */
/* Tablet: list on the left, info + QR codes stacked and sticky on the right */
@media (max-width:1100px) {
    .cols { grid-template-columns:minmax(0,1fr) 300px; gap:28px 24px; }
    .side-filter { grid-column:1 / -1; grid-row:1; }
    #tableView   { grid-column:1; grid-row:2; }
    .side-stack {
        display:flex; flex-direction:column; gap:16px;
        grid-column:2; grid-row:2; align-self:start;
        position:sticky; top:16px;
        max-height:calc(100vh - 32px); overflow-y:auto;
        scrollbar-width:none;
    }
    .side-stack::-webkit-scrollbar { display:none; }
    .side-stack > .side { position:static; flex:none; align-self:stretch; max-height:none; overflow:visible; }

    /* More compact so both fit on screen; the two QR codes sit side by side */
    .side-stack #infoBox, .side-stack #qrBox { padding:16px; }
    .side-stack .info-photo { width:72px; height:72px; margin-bottom:10px; }
    .side-stack .meta td { padding:6px 0; }
    .side-stack #infoBox .meta { margin-bottom:12px; }
    .side-stack #qrContent { grid-template-columns:1fr 1fr; gap:12px; }
    .side-stack .qr-empty { padding:16px 0; }

    .side-stack #qrContent { gap:0; margin:0 -16px -16px; border-top:1px solid var(--line); }
    .side-stack #qrContent > .qr-item { padding:12px; }
    .side-stack #qrContent > .qr-item + .qr-item {
        margin:0;
        border-top:0;
        border-left:1px solid var(--line);
    }

    .filter-row { grid-template-columns:1fr 1fr; }
}
/* Mobile: filter, info, QR codes, then the list (not sticky) */
@media (max-width:767px) {
    .cols { grid-template-columns:1fr; gap:28px; }
    .side-stack { display:contents; }
    .side-filter, .side-info, .side-qr, #tableView { grid-column:1; grid-row:auto; }
    .side, .side-stack > .side { position:static; max-height:none; overflow:visible; }
    .side-filter { order:-3; }
    .side-info   { order:-2; }
    .side-qr     { order:-1; }
}
@media (max-width:575px) {
    #qrTable { --col-age:48px; }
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

    <!-- ===== LEFT: resident grid (image + name) ===== -->
    <div id="tableView">
        <table id="qrTable" class="table w-100">
            <thead><tr><th>
                <div class="list-head"><span class="lh-age">Age</span></div>
            </th></tr></thead>
            <tbody></tbody>
        </table>
    </div>

    <div class="side-stack">

    <!-- ===== MIDDLE: selected resident info ===== -->
    <aside class="side side-info">
      <div class="box" id="infoBox">
        <div class="info-photo" id="infoPhoto"></div>
        <h3 id="infoName">No resident selected</h3>
        <table class="meta"><tbody id="infoMeta"></tbody></table>
        <?php if ($canEdit): ?>
        <div class="act-row" id="actRow">
            <button type="button" class="s-btn addIdBtn add" id="idBtn" disabled><i class="bi bi-person-vcard"></i> <span id="idBtnText">Add ID</span></button>
        </div>
        <?php endif; ?>
      </div>
    </aside>

    <!-- ===== LAST: QR codes ===== -->
    <aside class="side side-qr">
      <div class="box" id="qrBox">
        <h3>QR Codes</h3>
        <div id="qrContent"><div class="qr-empty text-center">No resident selected</div></div>
      </div>
    </aside>

    </div><!-- /.side-stack -->

    <!-- ===== TOP: filters ===== -->
    <aside class="side-filter">
      <div class="box">
        <h3>Generate QR</h3>
        <p>Search by name and filter by municipality or barangay.</p>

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

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>

<script>
const DATA     = <?= $tableJson ?>;
const CAN_EDIT = <?= json_encode($canEdit) ?>;

const ROW_BY_ID = {};
DATA.forEach(d => { ROW_BY_ID[d.id] = d; });

const esc = s => String(s ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

const norm = s => String(s || '')
    .toLowerCase()
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[,]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();

// Precomputed search text per row (name + address + ID type + ID number)
const hayOf = d => norm(d.name + ' ' + d.addr + ' ' + (d.type || 'ID') + ' ' + d.res);
DATA.forEach(d => { d.hay = hayOf(d); });

/* ── Avatar fallback chain: uploaded photo → gender icon → initials ── */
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

/* Voting-status icon after the name (same as the residents page) */
const VOTER_BADGES = {
    Y: '<i class="bi bi-check-circle-fill text-success ms-1" title="SPG"></i>',
    N: '<i class="bi bi-x-circle-fill text-danger ms-1" title="MFA"></i>',
    U: '<i class="bi bi-question-circle-fill text-warning ms-1" title="UNDECIDED"></i>'
};

function itemHtml(r) {
    return '<div class="res-item" data-id="' + r.id + '" tabindex="0" role="button">' +
               '<div class="photo-box">' + photoImg(r, 36) + '</div>' +
               '<div class="res-name"><span class="name-text">' + esc(r.name) + '</span>' + (VOTER_BADGES[r.vs] || '') + '</div>' +
               '<div class="res-cell res-age' + (r.age === null ? ' zero' : '') + '">' + (r.age === null ? '—' : esc(r.age)) + '</div>' +
           '</div>';
}

/* ── QR generation: synchronous + cached ──
   qrcodejs draws its <canvas> immediately, so the data URL can be read
   right away (no timer). One reusable detached element, cleared each time. */
const qrCache = {};
const qrScratch = document.createElement('div');
function qrDataUrl(text, size) {
    size = size || 240;
    const key = String(text);
    if (qrCache[key]) return qrCache[key];
    try {
        qrScratch.innerHTML = '';
        new QRCode(qrScratch, { text: key, width: size, height: size, correctLevel: QRCode.CorrectLevel.M });
        const canvas = qrScratch.querySelector('canvas');
        const url = canvas ? canvas.toDataURL('image/png') : null;
        if (url) qrCache[key] = url;
        return url;
    } catch (e) {
        console.error('QR error:', e);
        return null;
    }
}

/* ── Google-style search ── */
// supports: word word | "exact phrase" | -exclude | a OR b
function parseQuery(q) {
    const clauses = [];
    const re = /(-)?"([^"]*)"|(\S+)/g;
    let m, pendingOr = false;

    while ((m = re.exec(q)) !== null) {
        let term;
        if (m[2] !== undefined) {
            term = { text: norm(m[2]), neg: !!m[1] };
        } else {
            const raw = m[3];
            if (raw === 'OR' && clauses.length) { pendingOr = true; continue; }
            if (raw.length > 1 && raw[0] === '-') term = { text: norm(raw.slice(1)), neg: true };
            else                                  term = { text: norm(raw), neg: false };
        }
        if (!term.text) continue;

        if (pendingOr && !term.neg) clauses[clauses.length - 1].push(term);
        else clauses.push([term]);
        pendingOr = false;
    }
    return clauses;
}

let searchClauses = [];
let selectedId    = null;
let qrToken       = 0;

$(document).ready(function () {

    function highlightSelected() {
        $('#qrTable .res-item').each(function () {
            $(this).toggleClass('selected', selectedId !== null && String($(this).data('id')) === String(selectedId));
        });
    }

    /* ── QR panel: ID QR + Person QR (last column) ── */
    function renderQr(r) {
        const token = ++qrToken;
        const $qr   = $('#qrContent');

        if (!r) {
            $qr.html('<div class="qr-empty text-center">No resident selected</div>');
            return;
        }

        // Cached codes show instantly; new ones are drawn on the next frame
        // so the name/photo/details appear without waiting for the QR.
        const ready = (!r.res || qrCache[r.res]) && qrCache[String(r.id)];
        if (ready) paintQr(r);
        else requestAnimationFrame(() => { if (token === qrToken) paintQr(r); });
    }

    function paintQr(r) {
        const $qr       = $('#qrContent');
        const idUrl     = r.res ? qrDataUrl(r.res) : null;
        const personUrl = qrDataUrl(r.id);

        let html = '';
        if (r.res) {
            html += '<div class="qr-item">' +
                        '<div class="qr-label">' + esc((r.type || 'ID') + ' QR') + '</div>' +
                        (idUrl ? '<img src="' + idUrl + '" alt="ID QR">' : '<div class="qr-empty">Failed to generate the QR code.</div>') +
                        '<div class="qr-value">' + esc(r.res) + '</div>' +
                    '</div>';
        } else {
            html += '<div class="qr-item">' +
                        '<div class="qr-label">ID QR</div>' +
                        '<div class="qr-empty">No ID number yet.</div>' +
                    '</div>';
        }
        html += '<div class="qr-item">' +
                    '<div class="qr-label">Person QR</div>' +
                    (personUrl ? '<img src="' + personUrl + '" alt="Person QR">' : '<div class="qr-empty">Failed to generate the QR code.</div>') +
                    '<div class="qr-value">' + esc(r.id) + '</div>' +
                '</div>';

        $qr.html(html);
    }

    let renderedKey = null;   // id + data of what the panel currently shows

    function renderInfo(r, force) {
        const key = r ? r.id + '|' + r.res + '|' + r.type : '';
        if (!force && key === renderedKey) return;
        renderedKey = key;

        const $btn = $('#idBtn');
        if (!r) {
            $('#infoPhoto').empty().css('display', 'none');
            $('#infoName').text('No resident selected');
            $('#infoMeta').empty();
            $btn.prop('disabled', true);
            renderQr(null);
            return;
        }

        const rows = [
            ['Address',   esc(r.addr)],
            ['Age',       r.age === null ? '—' : esc(r.age)],
            ['ID Type',   esc(r.type || '—')],
            ['ID Number', r.res ? esc(r.res) : '<span class="text-muted">Not set</span>']
        ];

        $('#infoPhoto').html(photoImg(r, 56).replace('loading="lazy"', 'loading="eager" fetchpriority="high"')).css('display', 'flex');
        $('#infoName').text(r.name);
        $('#infoMeta').html(rows.map(x => '<tr><td>' + x[0] + '</td><td>' + x[1] + '</td></tr>').join(''));

        if (CAN_EDIT) {
            const has = r.res !== '' || r.type !== '';
            $btn.prop('disabled', false)
                .toggleClass('edit', has).toggleClass('add', !has);
            $('#idBtnText').text(has ? 'Edit ID' : 'Add ID');
        }
        renderQr(r);
    }

    /* ── DataTable (one column: image + name, shown as a grid) ── */
    const qrTable = $('#qrTable').DataTable({
        data: DATA,
        deferRender: true,
        ordering: false,
        order: [],
        pageLength: 24,
        lengthMenu: [12, 24, 48, 96],
        autoWidth: false,
        layout: { topEnd: null },
        language: { emptyTable: 'No residents found.', zeroRecords: 'No residents found.' },
        columns: [
            { data: null, orderable: false,
              render: (d, t, r) => t === 'display' ? (r._html || (r._html = itemHtml(r))) : '' }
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
            $('#qrTable .list-head').css('visibility', rows.length ? '' : 'hidden');
        }
    });

    /* ── One custom filter: reads from the data, never from the DOM ── */
    $.fn.dataTable.ext.search.push(function (settings, data, dataIndex, rowData) {
        if (settings.nTable.id !== 'qrTable' || !rowData) return true;

        const selectedMun  = $('#municipalityFilter').val();
        const selectedBrgy = $('#barangayFilter').val();
        if (selectedMun  && rowData.mun  !== selectedMun)  return false;
        if (selectedBrgy && rowData.brgy !== selectedBrgy) return false;

        if (!searchClauses.length) return true;

        return searchClauses.every(alts =>
            alts.some(t => t.neg ? !rowData.hay.includes(t.text) : rowData.hay.includes(t.text))
        );
    });

    // Any filter change: info panel goes back to the first row
    function applyFilters() {
        selectedId = null;
        qrTable.draw();
    }

    /* ── Selection ── */
    function selectResident(id, fromUser) {
        selectedId = id;
        highlightSelected();
        renderInfo(ROW_BY_ID[id] || null);
        if (fromUser && window.matchMedia('(max-width: 767px)').matches) {
            document.getElementById('infoBox').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    $(document).on('click', '#qrTable tbody tr', function () {
        const id = $(this).find('.res-item').data('id');
        if (id === undefined) return;
        selectResident(id, true);
    });

    $(document).on('keydown', '.res-item', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            selectResident($(this).data('id'), true);
        }
    });

    /* ── Search ── */
    let _searchDebounce = null;
    $('#liveSearch').on('input', function () {
        clearTimeout(_searchDebounce);
        const val = $(this).val();
        _searchDebounce = setTimeout(() => {
            searchClauses = parseQuery(val);
            applyFilters();
        }, 250);
    });

    /* ── Municipality / barangay filter ── */
    let locationData = {};
    $.getJSON('../../ph_municipal_brgy_2019v2.json', function (data) {
        locationData = data;
        Object.keys(data).sort().forEach(mun => $('#municipalityFilter').append($('<option>', { value: mun, text: mun })));
    });

    $('#municipalityFilter').on('change', function () {
        const mun = $(this).val();
        const $brgy = $('#barangayFilter').empty().append('<option value="">— All —</option>');
        if (mun && locationData[mun]) {
            locationData[mun].forEach(brgy => $brgy.append($('<option>', { value: brgy, text: brgy })));
            $brgy.prop('disabled', false);
        } else {
            $brgy.prop('disabled', true);
        }
        applyFilters();
    });

    $('#barangayFilter').on('change', applyFilters);

    $('#resetBtn').on('click', function () {
        $('#liveSearch').val('');
        searchClauses = [];
        $('#municipalityFilter').val('');
        $('#barangayFilter').empty().append('<option value="">— All —</option>').prop('disabled', true);
        applyFilters();
    });

    /* ── Add / edit ID (acts on the selected resident) ── */
    $(document).on('click', '#idBtn', function () {
        const d = ROW_BY_ID[selectedId];
        if (!d) return;

        const id          = d.id;
        const currentVal  = d.res  || '';
        const currentType = d.type || '';
        const isEdit      = (currentVal !== '' || currentType !== '');

        Swal.fire({
            customClass: { popup: 'idform-popup' },
            title: '',
            html:
                '<div class="idform-heading">' + (isEdit ? 'Edit ID' : 'Add ID') + '</div>' +
                '<button type="button" class="idform-close-x" aria-label="Close"><i class="bi bi-x-lg"></i></button>' +
                '<div class="idform-body">' +
                    '<label class="idform-field-label">ID Type</label>' +
                    '<input id="swalIdType" class="idform-field-input" placeholder="e.g. National ID, Voter\'s ID, PhilHealth" value="' + esc(currentType) + '">' +
                    '<label class="idform-field-label">ID Number</label>' +
                    '<input id="swalIdValue" class="idform-field-input" placeholder="Enter ID number" value="' + esc(currentVal) + '">' +
                    '<div class="idform-save-wrap">' +
                        '<button type="button" id="idformSave" class="idform-save-btn">Save</button>' +
                    '</div>' +
                '</div>',
            showCancelButton: false,
            showConfirmButton: false,
            focusConfirm: false,
            didOpen: function () {
                const closeButton = document.querySelector('.idform-close-x');
                if (closeButton) closeButton.addEventListener('click', () => Swal.close());

                const saveButton = document.getElementById('idformSave');
                if (!saveButton) return;

                saveButton.addEventListener('click', function () {
                    const idType  = document.getElementById('swalIdType').value.trim();
                    const idValue = document.getElementById('swalIdValue').value.trim();

                    if (!isEdit) {
                        if (!idType)  { Swal.showValidationMessage('ID Type cannot be empty.'); return; }
                        if (!idValue) { Swal.showValidationMessage('ID Number cannot be empty.'); return; }
                    }

                    $.ajax({
                        url: '/backend/residents/id_save.php',
                        type: 'POST',
                        dataType: 'json',
                        data: { id: id, res_id: idValue, id_type: idType },
                        success: function (res) {
                            if (!res.success) {
                                Swal.showValidationMessage(res.message || 'Failed to save the ID.');
                                return;
                            }

                            // Update the row's data, then re-render (selection is kept)
                            d.type = idType;
                            d.res  = idValue;
                            d.hay  = hayOf(d);
                            d._html = null;
                            qrTable.row((idx, data) => data.id === id).invalidate();
                            qrTable.draw(false);

                            Swal.close();
                        },
                        error: function () {
                            Swal.showValidationMessage('Network error while saving the ID.');
                        }
                    });
                });
            }
        });
    });
});
</script>

</body>
</html>