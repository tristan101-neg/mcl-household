<?php
session_start();

/* ── People with received assistance (JSON list of person ids), for the Assistance graph ──
   Answered before header.php loads, so this request stays light. Encoder and admin only. */
if (isset($_GET['assisted'])) {
    $allowed = in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true);
    session_write_close();
    require_once __DIR__ . '/../../includes/config.php';
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    if (!$allowed) { http_response_code(403); exit('{"error":"Forbidden"}'); }
    try {
        $ids = getDB()->query('SELECT DISTINCT person_id FROM received_benefits WHERE person_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        echo json_encode(array_map('intval', $ids));
    } catch (Throwable $e) {
        error_log('Assisted list error: ' . $e->getMessage());
        http_response_code(500);
        echo '{"error":"Could not load"}';
    }
    exit;
}

require_once __DIR__ .  '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';

// ── Restrict edit actions to encoder and admin only ───────────────────────
$canEdit = in_array($_SESSION['role'] ?? '', ['encoder', 'admin']);
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household</title>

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
    --display:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }

/* Layout: 1180px wrap, filter bar on top, then 3 columns: list | selected resident | overview */
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }
.cols { display:grid; grid-template-columns:minmax(0,1fr) 300px 200px; gap:28px 32px; padding:32px 0 64px; align-items:start; }
#tableView { grid-column:1; grid-row:2; }
.side { grid-column:2; grid-row:2; }
.side.side-ov { grid-column:3; }
.side-filter { grid-column:1 / -1; grid-row:1; }


/* While the data loads: one loader icon in the center; list, profile and overview stay hidden */
.page-loader { display:none; grid-column:1 / -1; min-height:45vh; align-items:center; justify-content:center; }
.page-loader svg { width:44px; height:44px; color:#000; animation:page-spin 1.6s linear infinite; }
@keyframes page-spin { to { transform:rotate(360deg); } }
.cols.is-loading .page-loader { display:flex; }
.cols.is-loading #tableView, .cols.is-loading .side-stack { display:none; }

/* ===== Resident grid (image + name cards) ===== */
#hhTable { width:100% !important; border:0 !important; --col-age:64px; --col-mem:80px; }

/* Header row: AGE label above its column */
#hhTable > thead, #hhTable > thead > tr, #hhTable > thead > tr > th { display:block; padding:0 !important; border:0 !important; background:transparent !important; box-shadow:none !important; }
.list-head { display:flex; justify-content:flex-end; align-items:flex-end; padding:0 1px 6px 0; }
.list-head span { flex:none; text-align:center; font-size:.72rem; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; line-height:1.25; padding:0 6px; }
.list-head .lh-age { width:var(--col-age); }
.list-head .lh-mem { width:var(--col-mem); }

/* tbody becomes the grid; each <tr> is one card */
#hhTable > tbody { display:grid; grid-template-columns:minmax(0, 1fr); gap:8px; }
#hhTable > tbody > tr { display:block; }
#hhTable > tbody > tr:has(td.dt-empty) { grid-column:1 / -1; }

#hhTable > tbody > tr > td { display:block; padding:0 !important; border:0 !important; box-shadow:none !important; background:transparent !important; text-align:left !important; font-size:.92rem !important; font-weight:normal !important; }
#hhTable > tbody > tr > td.dt-empty { padding:32px 0 !important; text-align:center !important; color:var(--muted); }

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
.res-mem { width:var(--col-mem); }
.res-cell.zero { color:var(--muted); font-weight:500; }

.remarks-tooltip .tooltip-inner { background-color:#ea0000; color:#fff; font-size:.8rem; font-weight:500; padding:8px 12px; border-radius:2px; max-width:260px; text-align:left; }
.remarks-tooltip .tooltip-arrow::before { border-top-color:#ea0000 !important; }
.remarks-icon:hover { color:#0071ea79 !important; }

/* ===== Right side ===== */
.side { position:sticky; top:16px; }
.side, .side-filter {
    align-self:start; text-align:left;
    max-height:calc(100vh - 32px);
    overflow-y:auto;
    scrollbar-width:none;
}
.side::-webkit-scrollbar, .side-filter::-webkit-scrollbar { display:none; }
.side h3, .side-filter h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; line-height:1.3; overflow-wrap:anywhere; }
.side .box, .side-filter .box { margin-bottom:0; }
.side-filter { position:static; max-height:none; overflow:visible; }
.side-filter h3 { margin-bottom:4px; }
.side-filter p { margin-bottom:14px; }
.filter-row { display:grid; grid-template-columns:2fr 1fr 1fr auto; gap:14px; align-items:end; }
.filter-row .f-g { margin-bottom:0; }
.filter-row .s-btn.full { width:auto; height:42px; padding:0 22px; }
.side p, .side-filter p { font-size:.85rem; margin-bottom:14px; }

/* Profile + Overview side by side, line graph below both. The block stays in view while the list
   scrolls (--stick is set by the script, so a tall block sticks at its bottom instead of being cut off). */
.side-stack { grid-column:2 / -1; grid-row:2; display:grid; grid-template-columns:300px 200px; gap:20px 32px; align-items:start; position:sticky; top:var(--stick, 16px); }
.side-stack > .side { position:static; grid-column:auto; grid-row:auto; max-height:none; overflow:visible; }
.side-stack > .side.side-graph { grid-column:1 / -1; }
.graph-card { border:1px solid var(--line); border-radius:2px; padding:12px 14px; background:#fff; }
.graph-tabs { display:grid; grid-template-columns:repeat(auto-fit, minmax(66px, 1fr)); gap:6px; margin-bottom:12px; }
.graph-tab { height:28px; padding:0 4px; border:1px solid var(--line); border-radius:2px; background:#fff; color:var(--ink); font:500 .75rem var(--font); white-space:nowrap; cursor:pointer; transition:border-color .15s, background .15s, color .15s; }
.graph-tab:hover, .graph-tab:focus-visible { border-color:var(--blue); color:var(--blue); outline:none; }
.graph-tab.active { background:var(--blue); border-color:var(--blue); color:#fff; }
.graph-head { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:2px 14px; margin-bottom:6px; }
.side .graph-head h3 { margin:0; font-size:.92rem; }
.graph-legend { display:flex; flex-wrap:wrap; gap:2px 12px; font-size:.75rem; color:var(--muted); }
.graph-legend i { display:inline-block; width:14px; height:3px; margin-right:5px; vertical-align:middle; }
.graph-legend i.dot { width:9px; height:9px; border-radius:50%; }
.graph-legend b { color:var(--ink); }
.graph-box { position:relative; height:170px; }
.graph-box canvas { position:absolute; inset:0; }
.graph-rows { padding:4px 0; max-height:258px; overflow-y:auto; scrollbar-width:thin; }
.graph-rows[hidden] { display:none; }
.graph-row { display:grid; grid-template-columns:74px minmax(0,1fr) minmax(40px,auto); gap:12px; align-items:center; height:32px; font-size:.82rem; }
.graph-row span { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.graph-row small { margin-left:5px; font-size:.72rem; color:var(--muted); }
.graph-row .bar { height:12px; }
.graph-row b { font-weight:600; text-align:right; font-variant-numeric:tabular-nums; }
/* One row per member: the name column is as wide as the longest name, the bars share what is left */
.graph-rows.people:not([hidden]) { display:grid; grid-template-columns:fit-content(58%) minmax(0,1fr) auto; gap:9px 12px; align-items:center; padding:6px 0; }
.graph-rows.people .graph-row { display:contents; }
.graph-rows.people .graph-row span { white-space:normal; overflow-wrap:anywhere; font-size:.76rem; line-height:1.35; }
.graph-rows.people .graph-row b { min-width:20px; font-size:.82rem; }
.graph-note { margin-top:4px; font-size:.72rem; color:var(--muted); }
.graph-note:empty { display:none; }

/* Selected resident: white card with the photo, name and address; the rows sit
   below it on the panel color, which follows the voting status. */
#infoBox { background:#fff; border:0; border-radius:2px; padding:6px; }
.info-card { background:#fff; color:var(--ink); border-radius:2px; padding:14px; }

/* Whole panel is a dark-to-light gradient of the voting status color, with white text:
   SPG = green, MFA = red, Undecided = amber, no status = gray */
#infoBox { transition:background .15s; }
#infoBox.vs-spg { background:linear-gradient(135deg, #0a3622, #0f5132, #146c43, #198754); }
#infoBox.vs-mfa { background:linear-gradient(135deg, #58151c, #842029, #b02a37, #dc3545); }
#infoBox.vs-und { background:linear-gradient(135deg, #4a2303, #7a3a05, #9a4a06, #b45309); }
#infoBox.vs-none { background:linear-gradient(135deg, #212529, #343a40, #495057, #6c757d); }
#infoBox:is(.vs-spg, .vs-mfa, .vs-und, .vs-none) { color:#fff; }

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

/* Selected resident info */
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:14px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); vertical-align:top; text-align:left; }
.meta td:first-child { color:var(--muted); white-space:nowrap; padding-right:14px; width:1%; }
.meta td:last-child  { text-align:right; overflow-wrap:anywhere; }

.info-photo { width:96px; height:96px; margin-bottom:14px; border:1px solid #3b3535; box-sizing:border-box; overflow:hidden; display:none; align-items:center; justify-content:center; background:#fff; }
.info-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

#infoBox #infoName { margin:0; }
.info-sub { margin-top:4px; font-size:.8rem; line-height:1.4; color:var(--muted); overflow-wrap:anywhere; }
.info-sub:empty { display:none; }

/* Rows below the card: white text, lines reach both edges of the panel */
#infoBox .meta { width:calc(100% + 12px); margin:4px -6px -6px; }
#infoBox .meta, #infoBox .meta tbody { display:block; }
#infoBox .meta tr { display:flex; }
#infoBox .meta td { color:#fff; border-bottom-color:rgba(255,255,255,.35); }
#infoBox .meta tr:last-child td { border-bottom:0; }
#infoBox .meta td:first-child { flex:none; width:auto; padding-left:20px; padding-right:12px; }
#infoBox .meta td:last-child { flex:1 1 0; min-width:0; padding-right:20px; }
#infoBox .meta:has(tbody:empty) { display:none; }

/* Photo on the left, three-dot menu in the right corner */
.info-top { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; }
.act-menu { position:relative; margin-left:auto; flex:none; }
.act-dots { width:36px; height:36px; display:flex; align-items:center; justify-content:center; border:1px solid transparent; border-radius:2px; background:transparent; color:var(--ink); font-size:1.1rem; line-height:1; cursor:pointer; transition:border-color .15s, color .15s; }
.act-dots:hover:not(:disabled), .act-dots[aria-expanded="true"] { border-color:var(--blue); color:var(--blue); }   /* border only on hover or while the menu is open */
.act-dots:disabled { opacity:.35; cursor:default; }
/* Double border: two lines in the same color with a small gap between them */
/* Opens beside the three dots: right side, or left when there is no room (placeActions() sets the position) */
.side:has(#actDots[aria-expanded="true"]) { z-index:5; }   /* above the Overview column */
.act-list { position:fixed; top:0; left:0; z-index:20; min-width:182px; padding:5px; background:#fff; border:1px solid #3b3535; outline:1px solid #3b3535; outline-offset:-6px; border-radius:2px; box-shadow:0 8px 24px rgba(30,30,30,.15); }
.act-list[hidden] { display:none; }
/* Arrow pointing at the three dots, same white and border as the menu */
.act-list::before { content:""; position:absolute; top:calc(var(--arrow-y, 18px) - 7px); left:-6px; width:12px; height:12px; box-sizing:border-box; background:#fff; border:solid #3b3535; border-width:1px 0 0 1px; transform:rotate(-45deg); clip-path:polygon(0 0, 100% 0, 0 100%); pointer-events:none; }
.act-list.on-left::before { left:auto; right:-6px; transform:rotate(135deg); }
.act-item { display:flex; align-items:center; gap:12px; width:100%; padding:10px 14px; border:0; border-bottom:1px solid var(--line); background:#fff; color:var(--ink); font:500 .85rem var(--font); text-align:left; white-space:nowrap; cursor:pointer; transition:background .12s; }
.act-item:last-child { border-bottom:0; }
.act-item:hover, .act-item:focus-visible { background:#f6f7ff; outline:none; }
.act-item.active { background:#f6f7ff; box-shadow:inset 0 0 0 1px var(--blue); }   /* blue border on the picked action */
.act-item i { font-size:1.05rem; line-height:1; flex:none; }
.act-item.viewBtn i            { color:var(--blue); }
.act-item.addMemberBtn i       { color:#198754; }

/* DataTables controls: flat */
.dt-container .form-select, .dt-container .form-control { border-radius:0; }
.dt-container .dt-paging { margin-top:8px; }

/* ===== Choose member to edit (same look as the Household Members window) ===== */
/* Choose-member window: same look as Household Members (members_table.php) */
#pickMemberModal .modal-content { border-radius:0; }
#pickMemberModal .modal-header, #pickMemberModal .modal-body, #pickMemberModal .modal-footer { background:#fff; }
#pickMemberModal .modal-title { font-size:1.25rem; font-weight:500; }
#pickMemberModal .table-responsive { max-height:55vh; overflow-y:auto; }
#pickMemberModal thead th { position:sticky; top:0; z-index:1; }
#pmBody tr[data-id] { cursor:pointer; }
#pmBody .pm-check { width:1.2rem; height:1.2rem; cursor:pointer; margin:0; }
.pm-you { font-size:.7rem; font-weight:700; color:var(--blue); margin-left:6px; letter-spacing:.03em; }

/* While the MCL loader is showing, the modal box is see-through (logo sits on the dark backdrop) */
#viewModal .modal-content:has(.mcl-loader),
#receivedModal .modal-content:has(.mcl-loader),
#membersModal .modal-content:has(.mcl-loader) { background:transparent !important; border:0 !important; box-shadow:none !important; }
#viewModal .mcl-loader .mcl-svg,
#receivedModal .mcl-loader .mcl-svg,
#membersModal .mcl-loader .mcl-svg { width:190px; }
#receivedModal .mcl-loader .mcl-track,
#membersModal .mcl-loader .mcl-track { stroke:#fff; stroke-opacity:.35; }

/* ===== Responsive ===== */
/* Narrower side column (still sticky) */
@media (max-width:1100px) {
    .cols { grid-template-columns:minmax(0,1fr) 290px 180px; gap:28px 20px; }
    .side-stack { grid-template-columns:290px 180px; column-gap:20px; }
}
/* Tablet: list on the left, info + overview stacked and sticky on the right */
@media (max-width:991px) {
    .cols { grid-template-columns:minmax(0,1fr) 300px; gap:28px 20px; }
    .side-filter { grid-column:1 / -1; grid-row:1; }
    #tableView { grid-column:1; grid-row:2; }
    .side-stack {
        display:flex; flex-direction:column; gap:20px;
        grid-column:2; grid-row:2; align-self:start;
    }
    .side-stack > .side { position:static; flex:none; align-self:stretch; width:100%; max-height:none; overflow:visible; }
    .filter-row { grid-template-columns:1fr 1fr; }

    /* Slightly more compact so both fit on screen */
    #infoBox .info-photo { width:72px; height:72px; margin-bottom:10px; }
    .side-stack .meta td { padding:6px 0; }

    /* Narrow graph: the full name sits above its bar */
    .graph-rows.people:not([hidden]) { grid-template-columns:minmax(0,1fr) auto; gap:3px 12px; max-height:380px; }
    .graph-rows.people .graph-row span { grid-column:1 / -1; }
    .graph-rows.people .graph-row:not(:first-child) span { margin-top:7px; }
}
@media (min-width:768px) and (max-width:991px) {
    .graph-tabs:has(:nth-child(4)) { grid-template-columns:repeat(2, 1fr); }   /* narrow column: 2 rows of 2 */
}
/* Mobile: filter, profile, overview, then the list (not sticky) */
@media (max-width:767px) {
    .cols { grid-template-columns:1fr; gap:28px; }
    .side-stack { display:contents; }
    #tableView, .side, .side.side-ov, .side-filter { grid-column:1; grid-row:auto; }
    .side, .side-stack > .side { position:static; max-height:none; overflow:visible; }
    .side-filter { order:-2; }
    .side { order:-1; }
}
@media (max-width:575px) {
    #hhTable { --col-age:44px; --col-mem:60px; }
    .list-head span { font-size:.66rem; padding:0 4px; }
    .filter-row { grid-template-columns:1fr; }
    .filter-row .s-btn.full { width:100%; }
}
</style>

</head>
<body>

<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<main class="wrap">
  <div class="cols is-loading" id="pageCols">

    <!-- ===== Loader icon (hidden once the data arrives) ===== -->
    <div class="page-loader" role="status" aria-label="Loading">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 2v4M16.2 7.8l2.9-2.9M18 12h4M16.2 16.2l2.9 2.9M12 18v4M4.9 19.1l2.9-2.9M2 12h4M4.9 4.9l2.9 2.9"/>
        </svg>
    </div>

    <!-- ===== LEFT: resident grid (image + name) ===== -->
    <div id="tableView">
        <table id="hhTable" class="table w-100">
            <thead><tr><th>
                <div class="list-head"><span class="lh-age">Age</span><span class="lh-mem">Members</span></div>
            </th></tr></thead>
            <tbody></tbody>
        </table>
    </div>

    <div class="side-stack">

    <!-- ===== MIDDLE: selected resident ===== -->
    <aside class="side">
      <div class="box" id="infoBox">
        <div class="info-card">
        <div class="info-top">
            <div class="info-photo" id="infoPhoto"></div>
            <!-- Three-dot menu: the actions show only after it is clicked -->
            <div class="act-menu" id="actRow">
                <button type="button" class="act-btn act-dots" id="actDots" aria-label="Actions" aria-expanded="false" aria-controls="actList" disabled><i class="bi bi-three-dots-vertical"></i></button>
                <div class="act-list" id="actList" hidden>
                    <button type="button" class="act-btn act-item viewBtn" disabled><i class="bi bi-eye"></i>View</button>
                    <?php if ($canEdit): ?>
                    <button type="button" class="act-btn act-item addMemberBtn" disabled><i class="bi bi-person-plus"></i>Add</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <h3 id="infoName"></h3>
        <div class="info-sub" id="infoSub"></div>
        </div>
        <table class="meta"><tbody id="infoMeta"></tbody></table>
      </div>
    </aside>

    <!-- ===== RIGHT: overview (follows the listed residents) ===== -->
    <aside class="side side-ov">
      <div class="box">
        <h3>Overview</h3>
        <table class="meta"><tbody>
            <tr><td>Residents</td><td id="statResidents">…</td></tr>
            <tr><td>Households</td><td id="statHouseholds">…</td></tr>
            <tr><td><i class="bi bi-check-circle-fill text-success me-1"></i>SPG</td><td id="statSpg">…</td></tr>
            <tr><td><i class="bi bi-x-circle-fill text-danger me-1"></i>MFA</td><td id="statMfa">…</td></tr>
            <tr><td><i class="bi bi-question-circle-fill text-warning me-1"></i>Undecided</td><td id="statUndecided">…</td></tr>
            <tr><td>Other</td><td id="statOther">…</td></tr>
        </tbody></table>
      </div>
    </aside>

    <!-- ===== Graphs (one at a time, chosen with the tabs). Age, Voting, Assistance: the selected household. Occupation: the listed heads ===== -->
    <aside class="side side-graph">
      <div class="graph-card">
        <div class="graph-tabs" id="graphTabs" role="group" aria-label="Choose a graph">
            <button type="button" class="graph-tab active" data-graph="age" aria-pressed="true">Age</button>
            <button type="button" class="graph-tab" data-graph="voting" aria-pressed="false">Voting</button>
            <button type="button" class="graph-tab" data-graph="occupation" aria-pressed="false">Occupation</button>
            <?php if ($canEdit): ?><button type="button" class="graph-tab" data-graph="assistance" aria-pressed="false">Assistance</button><?php endif; ?>
        </div>
        <div class="graph-head">
            <h3 id="graphTitle"></h3>
            <div class="graph-legend" id="graphLegend"></div>
        </div>
        <div class="graph-box"><canvas id="headGraph" role="img"></canvas></div>
        <div class="graph-rows" id="graphRows" hidden></div>
        <div class="graph-note" id="graphNote"></div>
      </div>
    </aside>

    </div><!-- /.side-stack -->

    <!-- ===== TOP: filters ===== -->
    <section class="side-filter">
      <div class="box">
        <h3>Find a Household</h3>
        <p>Search by name and filter by municipality or barangay.</p>

        <div class="filter-row">
        <div class="f-g">
            <label for="liveSearch">Fullname</label>
            <input type="text" id="liveSearch" autocomplete="off"
                title='All words must match, in any order. Use "quotes" for an exact phrase, -word to exclude, and OR for alternatives.'>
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
    </section>

  </div>
</main>

<!-- VIEW MODAL -->
<div class="modal fade" id="viewModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div id="viewContent" style="max-height:90vh; overflow-y:auto;"></div>
        </div>
    </div>
</div>

<!-- RECEIVED MODAL -->
<div class="modal fade" id="receivedModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-body p-0" id="receivedContent" style="max-height:90vh; overflow-y:auto;"></div>
        </div>
    </div>
</div>

<!-- MEMBERS MODAL -->
<div class="modal fade" id="membersModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div id="membersContent" style="max-height:90vh; overflow-y:auto;"></div>
        </div>
    </div>
</div>

<!-- CHOOSE MEMBER TO EDIT -->
<div class="modal fade" id="pickMemberModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content rounded-0">
            <div class="modal-header">
                <h5 class="modal-title">Household Members</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-2">Tick one member to edit.</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead class="table-primary">
                            <tr>
                                <th class="text-center" style="width:70px;">SELECT</th>
                                <th>NAME</th>
                                <th class="text-center">RELATIONSHIP</th>
                                <th class="text-center">GENDER</th>
                                <th class="text-center">AGE</th>
                            </tr>
                        </thead>
                        <tbody id="pmBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Close</button>
                <button type="button" id="pmEditBtn" class="btn btn-primary rounded-0" disabled>
                    <i class="bi bi-check2-circle me-1"></i> Edit Member
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

<script>
const canEdit   = <?= json_encode($canEdit) ?>;
const canDelete = <?= json_encode($isAdmin) ?>;

$(document).ready(function () {

    /* ── Helpers ─────────────────────────────────────── */
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function formatAddress(p) {
        const brgy = (p.barangay          ?? '').trim();
        const mun  = (p.city_municipality ?? '').trim();
        const parts = [brgy, mun].filter(Boolean);
        return parts.length ? parts.join(', ') : '—';
    }

    function buildName(p) {
        const last   = (p.last_name   ?? '').trim();
        const first  = (p.first_name  ?? '').trim();
        const middle = (p.middle_name ?? '').trim();
        const ext    = (p.name_ext    ?? '').trim();
        const firstPart = [first, middle, ext].filter(Boolean).join(' ').replace(/\s+/g,' ').trim();
        let name = firstPart ? `${last}, ${firstPart}` : last;
        return name.replace(/^,\s*/,'').replace(/,\s*$/,'').replace(/\s+/g,' ').trim() || '—';
    }

    function getInitials(p) {
        return ((p.first_name||'?')[0] + (p.last_name||'?')[0]).toUpperCase();
    }

    function isHeadOf(p) {
        return (p.relationship ?? '').trim().toLowerCase() === 'household head';
    }

    function calculateAge(dobStr) {
        if (!dobStr) return null;

        let year, month, day;

        if (dobStr.includes('/')) {
            const parts = dobStr.split('/');
            if (parts.length !== 3) return null;
            month = parseInt(parts[0], 10);
            day   = parseInt(parts[1], 10);
            year  = parseInt(parts[2], 10);
        } else if (dobStr.includes('-')) {
            const datePart = dobStr.split(' ')[0].split('T')[0];
            const parts = datePart.split('-');
            if (parts.length !== 3) return null;
            year  = parseInt(parts[0], 10);
            month = parseInt(parts[1], 10);
            day   = parseInt(parts[2], 10);
        } else {
            return null;
        }

        if (!month || !day || !year) return null;

        const dob   = new Date(year, month - 1, day);
        const today = new Date();

        let age = today.getFullYear() - dob.getFullYear();
        const m = today.getMonth() - dob.getMonth();
        if (m < 0 || (m === 0 && today.getDate() < dob.getDate())) age--;

        return age >= 0 ? age : null;
    }

    /* Birthday as "Jan 5, 1990" ('' when missing or invalid). Reads YYYY-MM-DD and MM/DD/YYYY */
    const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

    function formatBirthday(dobStr) {
        const date = String(dobStr ?? '').trim().split(/[ T]/)[0];
        let m, y, mo, d;
        if ((m = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(date)))        [, y, mo, d] = m;
        else if ((m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(date))) [, mo, d, y] = m;
        else return '';
        const name = MONTHS[Number(mo) - 1];
        return name && Number(d) && Number(y) ? `${name} ${Number(d)}, ${y}` : '';
    }

    function ageOf(p) {
        if (p.age > 0) return p.age;
        const a = calculateAge(p.birthday);
        return a === null ? '' : a;
    }

    /* ── Google-style search ── */
    const norm = s => String(s || '')
        .toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/,+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    // supports: word word | "exact phrase" | -exclude | a OR b
    function parseQuery(q) {
        const clauses = [];
        const re = /(-)?"([^"]*)"|(\S+)/g;
        let m, pendingOr = false;

        while ((m = re.exec(q)) !== null) {
            let term;
            if (m[2] !== undefined) {
                term = { raw: m[2].trim(), text: norm(m[2]), neg: !!m[1] };
            } else {
                const w = m[3];
                if (w === 'OR' && clauses.length) { pendingOr = true; continue; }
                if (w.length > 1 && w[0] === '-') term = { raw: w.slice(1), text: norm(w.slice(1)), neg: true };
                else                              term = { raw: w,          text: norm(w),          neg: false };
            }
            if (!term.text) continue;

            if (pendingOr && !term.neg) clauses[clauses.length - 1].push(term);
            else clauses.push([term]);
            pendingOr = false;
        }
        return clauses;
    }

    // One plain required word to send to the server so it returns fewer rows.
    // With OR we send nothing, because any alternative may match.
    function serverTerm(clauses) {
        const c = clauses.find(alts => alts.length === 1 && !alts[0].neg);
        return c ? c[0].raw : '';
    }

    function matchesQuery(p, clauses) {
        if (!clauses.length) return true;
        const hay = p._hay || (p._hay = norm([   // built once per person
            buildName(p), formatAddress(p), p.relationship, p.occupation,
            p.family_head, p.household_id
        ].join(' ')));
        return clauses.every(alts =>
            alts.some(t => t.neg ? !hay.includes(t.text) : hay.includes(t.text))
        );
    }

    /* Ascending order by name (A → Z, accent and case insensitive) */
    function sortByNameAsc(rows) {
        // Names are built once and compared with one collator, so long lists stay fast
        const cmp = new Intl.Collator('en', { sensitivity: 'base' }).compare;
        return rows.map(p => [buildName(p), p])
            .sort((a, b) => cmp(a[0], b[0]))
            .map(x => x[1]);
    }

    /* Set when a person is edited, so a replaced photo shows at once instead of the
       browser's saved copy of the old one (even if the file name stays the same) */
    const photoStamp = {};
    const photoVer   = p => photoStamp[p.id] ? '?v=' + photoStamp[p.id] : '';

    /* ── Avatar fallback chain: uploaded photo (res-img) → voter photo → placeholder ── */
    // size: 128 for the 64px list box (and 2x screens), 240 for the info panel
    function getAvatarSources(p, size) {
        size = size || 128;
        const sources = [];
        if (p.profile_image) sources.push('/assets/res-img/' + encodeURIComponent(p.profile_image) + photoVer(p));
        if (p.voter_picture) sources.push('../residents/img_proxy.php?f=' + encodeURIComponent(p.voter_picture) + '&w=' + size + '&h=' + size);
        return sources;
    }

    window.avatarError = function (img, idx) {
        const sources = JSON.parse(img.dataset.sources || '[]');
        const next = idx + 1;
        if (next < sources.length) {
            img.src = sources[next];
            img.setAttribute('onerror', 'avatarError(this,' + next + ')');
            return;
        }
        img.onerror = null;
        img.src = '/assets/icon/' + img.dataset.gender + '.png';
        img.style.objectFit = 'contain';
        img.style.opacity = '.75';
        const sz = (parseInt(img.dataset.icon || '36', 10)) + 'px';
        img.style.width = sz;
        img.style.height = sz;
    };

    function buildPhotoImg(p, ini, icon, size, eager) {
        icon = icon || 36;
        const sources = getAvatarSources(p, size);
        const load    = eager ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"';
        const gender  = p.sex === 'FEMALE' ? 'female' : 'male';
        if (!sources.length) {
            return `<img src="/assets/icon/${gender}.png"
                            style="width:${icon}px;height:${icon}px;object-fit:contain;opacity:.75;"
                            onerror="this.outerHTML='<span style=\\'font-size:.85rem;font-weight:700;color:#1f2d3d;\\'>${ini}</span>';">`;
        }
        return `<img src="${sources[0]}" ${load} decoding="async"
                        data-sources='${JSON.stringify(sources).replace(/'/g, "&#39;")}'
                        data-gender="${gender}"
                        data-icon="${icon}"
                        data-mode="table"
                        onerror="avatarError(this,0)">`;
    }

    function buildTablePhotoCell(p, ini) {
        return `<div class="photo-box">${buildPhotoImg(p, ini, 36)}</div>`;
    }

    function buildRemarksBadge(p) {
        const remarks = (p.remarks ?? '').trim();
        if (!remarks) return '';
        return `<i class="bi bi-chat-square-text-fill text-secondary ms-1 remarks-icon"
                    data-bs-toggle="tooltip"
                    data-bs-placement="top"
                    data-bs-custom-class="remarks-tooltip"
                    title="${esc(remarks)}"
                    style="cursor:help;"></i>`;
    }

    /* ── Selection: info panel shows the first row, else the selected one ── */
    let currentData = [];     // household heads shown in the list
    let allMatches  = [];     // every matching resident (heads + members), for the Overview
    let selectedId  = null;
    let byId        = new Map();

    function indexData() { byId = new Map(currentData.map(p => [String(p.id), p])); }
    const findById = id => byId.get(String(id)) || null;

    function highlightSelected() {
        $('#hhTable .res-item').each(function () {
            $(this).toggleClass('selected', selectedId !== null && String($(this).data('id')) === String(selectedId));
        });
    }

    function voterHtml(p) {
        if (p.voter_status === 'Y') return '<i class="bi bi-check-circle-fill me-1"></i>SPG';
        if (p.voter_status === 'N') return '<i class="bi bi-x-circle-fill me-1"></i>MFA';
        if (p.voter_status === 'U') return '<i class="bi bi-question-circle-fill me-1"></i>Undecided';
        return '—';
    }

    /* Members per household (household_id → count), counted from the full list */
    let memberCounts = {};
    let memberRows   = new Map();   // household_id → its members

    function membersOf(p) {
        const n = parseInt(memberCounts[p.household_id], 10);
        return isNaN(n) ? null : n;
    }

    function countMembers(rows) {
        memberCounts = {};
        memberRows   = new Map();
        rows.forEach(function (p) {
            if (!p.household_id) return;
            const k = String(p.household_id);
            memberCounts[k] = (memberCounts[k] || 0) + 1;
            if (!memberRows.has(k)) memberRows.set(k, []);
            memberRows.get(k).push(p);
        });
    }

    // Fill the Members column of the rendered rows (rows render lazily, so also on every draw)
    function paintMembers() {
        $('#hhTable .res-mem').each(function () {
            const p = findById($(this).data('id'));
            const n = p ? membersOf(p) : null;
            $(this).text(n === null ? '—' : n).toggleClass('zero', !n);
        });
    }

    /* ── Overview: counts of the listed residents ── */
    function updateOverview(rows) {
        let y = 0, n = 0, u = 0, o = 0;
        const hh = new Set();
        (rows || []).forEach(function (p) {
            if (p.household_id) hh.add(String(p.household_id));
            if (p.voter_status === 'Y') y++;
            else if (p.voter_status === 'N') n++;
            else if (p.voter_status === 'U') u++;
            else o++;
        });
        const fmt = v => v.toLocaleString('en-US');
        $('#statResidents').text(fmt((rows || []).length));
        $('#statHouseholds').text(fmt(hh.size));
        $('#statSpg').text(fmt(y));
        $('#statMfa').text(fmt(n));
        $('#statUndecided').text(fmt(u));
        $('#statOther').text(fmt(o));
    }

    /* ── Graphs ──
       Age, Voting, Assistance : members of the selected household (change when another row is clicked)
       Occupation              : the listed household heads (follows the search and filters) */
    let graphHeads  = [];        // heads now in the list
    let graphNow    = 'age';     // graph on screen
    let graphChart  = null;
    let assisted    = null;      // ids of people with received assistance (null = not loaded yet)
    let assistState = '';        // '' | 'loading' | 'failed'

    const num       = v => v.toLocaleString('en-US');
    const pct       = (v, t) => (t ? Math.round(v / t * 100) : 0) + '%';
    const titleCase = t => String(t).toLowerCase().replace(/(^|[\s\-(\/.])\S/g, c => c.toUpperCase());

    // [['FARMER', 20], ...] most first
    function countBy(list, keyOf) {
        const m = new Map();
        list.forEach(function (p) { const k = keyOf(p); if (k) m.set(k, (m.get(k) || 0) + 1); });
        return [...m.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]));
    }
    const upper = v => String(v || '').trim().replace(/\s+/g, ' ').toUpperCase();

    const OWN = ['age', 'voting', 'assistance'];      // graphs of the selected household

    // Members of the selected household: head first, then oldest to youngest
    function ownMembers() {
        const p = findById(selectedId);
        if (!p) return [];
        const age = m => parseInt(ageOf(m), 10) || 0;
        return ((p.household_id && memberRows.get(String(p.household_id))) || [p]).slice()
            .sort((a, b) => (isHeadOf(b) - isHeadOf(a)) || (age(b) - age(a)));
    }

    /* Each one returns { title, type, labels, sets:[{label,data,color}], note, legend }, flat bars
       { title, rows:[{label, sub, value, text, color, tip}] } or { title, message } */
    const GRAPHS = {
        age: function () {
            const list = ownMembers(), M = '#0284c7', F = '#db2777', X = '#6c757d';
            const sexOf = p => upper(p.sex), colorOf = p => sexOf(p) === 'MALE' ? M : sexOf(p) === 'FEMALE' ? F : X;
            const legend = [['Male', M, 'MALE'], ['Female', F, 'FEMALE']].filter(x => list.some(p => sexOf(p) === x[2]));
            if (list.some(p => !['MALE', 'FEMALE'].includes(sexOf(p)))) legend.push(['No gender', X]);
            return { title: 'Total Members: ' + num(list.length), people: true, key: legend,
                rows: list.map(function (p) {
                    const a = parseInt(calculateAge(String(p.birthday || '')) ?? p.age, 10), known = a > 0 || (a === 0 && !!p.birthday);
                    const rel = isHeadOf(p) ? 'Head' : titleCase(p.relationship || '');
                    return { label: buildName(p), sub: rel, value: known ? a : 0, text: known ? String(a) : '—', color: colorOf(p),
                             tip: buildName(p) + (rel ? ' (' + rel + ')' : '') + (known ? ', ' + a + ' years old' : ', no age') };
                }) };
        },
        voting: function () {
            const n = { Y: 0, N: 0, U: 0, O: 0 }, list = ownMembers();
            list.forEach(p => { n[['Y', 'N', 'U'].includes(p.voter_status) ? p.voter_status : 'O']++; });
            return { title: 'Voting Status in This Household', rows: [['SPG', n.Y, '#15803d'], ['MFA', n.N, '#b91c1c'], ['Undecided', n.U, '#ffc107'], ['Other', n.O, '#6c757d']]
                .map(x => ({ label: x[0], value: x[1], text: num(x[1]), color: x[2], tip: x[0] + ': ' + num(x[1]) + ' (' + pct(x[1], list.length) + ')' })) };
        },
        occupation: function (heads) {
            const blank = ['N/A', 'NA', 'NONE', 'NO', '-', '--', 'NIL'];
            const all   = countBy(heads, p => { const o = upper(p.occupation); return blank.includes(o) ? '' : o; });
            const none  = heads.length - all.reduce((t, a) => t + a[1], 0);
            if (!all.length) return { title: 'Top Occupations of Heads', message: 'No occupation is recorded for these household heads.' };
            const top = all.slice(0, 8);
            return { title: 'Top Occupations of Heads', type: 'hbar', labels: top.map(a => titleCase(a[0])),
                sets: [{ label: 'Household heads', data: top.map(a => a[1]), color: '#12b886' }],
                note: [all.length > 8 ? 'Top 8 of ' + num(all.length) + ' occupations' : '', none ? num(none) + ' without an occupation' : ''].filter(Boolean).join(', ') };
        },
        assistance: function () {
            const title = 'Members With and Without Assistance', list = ownMembers();
            if (assisted === null) {
                if (assistState === 'failed') return { title, message: 'Could not load the assistance records. Click the tab to try again.' };
                loadAssisted();
                return { title, message: 'Loading…' };
            }
            const yes = list.filter(p => assisted.has(String(p.id))).length;
            return { title, type: 'doughnut', labels: ['With assistance', 'None yet'], legend: 'count',
                sets: [{ data: [yes, list.length - yes], color: ['#198754', '#adb5bd'] }] };
        }
    };

    function loadAssisted() {
        if (assistState === 'loading') return;
        assistState = 'loading';
        $.ajax({ url: window.location.pathname + '?assisted=1', dataType: 'json', cache: false })
            .done(function (ids) { assisted = new Set((ids || []).map(String)); assistState = ''; })
            .fail(function () { assistState = 'failed'; })
            .always(function () { if (graphNow === 'assistance') drawGraph(); });
    }

    function drawGraph() {
        if (typeof Chart === 'undefined') { $('.side-graph').hide(); return; }
        if (graphChart) { graphChart.destroy(); graphChart = null; }

        const none = OWN.includes(graphNow) ? !findById(selectedId) : !graphHeads.length;
        const g = none ? { title: $('#graphTabs .active').text(), message: 'No household heads in the list.' } : GRAPHS[graphNow](graphHeads);
        $('#graphTitle').text(g.title);
        $('#graphNote').text(g.message || g.note || '');
        $('#graphLegend').empty();
        const flatRows = !g.message && !!g.rows;      // flat bars with the number at the right (no axes)
        $('.graph-box').toggle(!g.message && !flatRows);
        $('#graphRows').prop('hidden', !flatRows).toggleClass('people', !!g.people).empty().scrollTop(0);
        if (g.message) return;
        if (flatRows) {
            const max = Math.max(...g.rows.map(x => x.value), 1);
            $('#graphLegend').html((g.key || []).map(k => `<span><i class="dot" style="background:${k[1]}"></i>${esc(k[0])}</span>`).join(''));
            $('#graphRows').html(g.rows.map(x =>
                `<div class="graph-row" title="${esc(x.tip)}"><span>${esc(x.label)}${x.sub ? `<small>${esc(x.sub)}</small>` : ''}</span>` +
                `<div><div class="bar" style="width:${x.value / max * 100}%;min-width:${x.value ? 2 : 0}px;background:${x.color}"></div></div><b>${esc(x.text)}</b></div>`).join(''));
            return;
        }

        const round = g.type === 'doughnut', flat = g.type === 'hbar';
        const total = g.legend === 'count' ? g.sets[0].data.reduce((a, b) => a + b, 0) : 0;
        if (g.legend === 'line') $('#graphLegend').html(g.sets.map(d => `<span><i style="background:${d.color}"></i>${esc(d.label)}</span>`).join(''));
        if (g.legend === 'count') $('#graphLegend').html(g.labels.map((l, i) =>
            `<span><i class="dot" style="background:${g.sets[0].color[i]}"></i>${esc(l)} <b>${num(g.sets[0].data[i])}</b> (${pct(g.sets[0].data[i], total)})</span>`).join(''));

        const text = { font: { size: 10 }, color: '#6b6a66' };
        const countAxis = { beginAtZero: true, grid: { color: 'rgba(0,0,0,.06)' }, ticks: Object.assign({ precision: 0, maxTicksLimit: 5 }, text) };
        const nameAxis  = { grid: { display: false }, ticks: Object.assign({ autoSkip: false, maxRotation: 0 }, text,
            flat ? { callback: function (v) { const l = this.getLabelForValue(v); return l.length > 22 ? l.slice(0, 21) + '…' : l; } } : {}) };
        const canvas = document.getElementById('headGraph');
        canvas.setAttribute('aria-label', g.title + ': ' + g.sets.map(d => (d.label ? d.label + ' ' : '') + g.labels.map((l, i) => l + ' ' + d.data[i]).join(', ')).join('; '));

        graphChart = new Chart(canvas, {
            type: flat ? 'bar' : g.type,
            data: { labels: g.labels, datasets: g.sets.map(d => Object.assign({ label: d.label, data: d.data, backgroundColor: d.color },
                round ? { borderColor: '#fff', borderWidth: 2 }
                : g.type === 'line' ? { borderColor: d.color, borderWidth: 2, pointRadius: 3, pointHoverRadius: 5, cubicInterpolationMode: 'monotone' }
                : { borderRadius: 2, maxBarThickness: flat ? 16 : 44 })) },
            options: Object.assign({
                responsive: true, maintainAspectRatio: false, animation: { duration: 300 }, indexAxis: flat ? 'y' : 'x',
                plugins: { legend: { display: false }, tooltip: { callbacks: g.legend === 'count'
                    ? { label: c => c.label + ': ' + num(c.raw) + ' (' + pct(c.raw, total) + ')' }
                    : { title: t => (g.tip || '') + t[0].label } } }
            }, round ? { cutout: '62%' } : {
                interaction: { mode: 'index', intersect: false, axis: flat ? 'y' : 'x' },
                scales: flat ? { x: countAxis, y: nameAxis } : { x: nameAxis, y: countAxis }
            })
        });
    }

    function showGraph(name) {
        if (!GRAPHS[name] || !$('#graphTabs [data-graph="' + name + '"]').length) name = 'age';
        graphNow = name;
        if (name === 'assistance' && assistState === 'failed') assistState = '';   // try again
        $('#graphTabs .graph-tab').each(function () {
            const on = this.dataset.graph === name;
            $(this).toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        drawGraph();
    }

    function updateHeadGraph(heads) { graphHeads = heads || []; drawGraph(); }

    $('#graphTabs').on('click', '.graph-tab', function () {
        showGraph(this.dataset.graph);
        try { localStorage.setItem('hhGraph', graphNow); } catch (e) {}   // open the same graph next time
    });
    (function () {
        let saved = null;
        try { saved = localStorage.getItem('hhGraph'); } catch (e) {}
        if (saved) showGraph(saved);
    })();

    /* Keep the whole side block reachable while the list scrolls, also on short screens */
    (function () {
        const stack = document.querySelector('.side-stack');
        const area  = stack.closest('.main-content');
        const fit = () => stack.style.setProperty('--stick',
            Math.min(16, (area ? area.clientHeight : window.innerHeight) - stack.offsetHeight - 16) + 'px');
        if (window.ResizeObserver) new ResizeObserver(fit).observe(stack);
        window.addEventListener('resize', fit);
        fit();
    })();

    let renderedRef = undefined;   // the row object the panel currently shows

    function renderInfo(p, force) {
        if (!force && p === renderedRef) return;
        renderedRef = p;

        const $acts = $('#actRow .act-btn');

        // Panel background by voting status (no status = gray, no resident = white)
        $('#infoBox')
            .toggleClass('vs-spg', !!p && p.voter_status === 'Y')
            .toggleClass('vs-mfa', !!p && p.voter_status === 'N')
            .toggleClass('vs-und', !!p && p.voter_status === 'U')
            .toggleClass('vs-none', !!p && !['Y', 'N', 'U'].includes(p.voter_status));

        if (!p) {
            toggleActions(false);
            $('#infoPhoto').empty().css('display', 'none');
            $('#infoName').text('No resident selected');
            $('#infoMeta, #infoSub').empty();
            $acts.prop('disabled', true).removeData('id').removeAttr('data-id');
            $('#actRow .deleteHouseholdBtn').hide();
            return;
        }
        // Another resident is shown now (e.g. after a delete): close the menu, so it can't act on the wrong person
        if (String($('#actDots').data('id') ?? '') !== String(p.id)) toggleActions(false);
        $acts.prop('disabled', false).data('id', p.id).attr('data-id', p.id);

        const isHead = isHeadOf(p);
        // The "delete entire household" button only makes sense on the Household Head
        $('#actRow .deleteHouseholdBtn').toggle(isHead);

        const occ     = (p.occupation && p.occupation.trim()) ? p.occupation.trim() : '';
        const remarks = (p.remarks ?? '').trim();

        const rows = [
            ['Members',      esc(membersOf(p) ?? '—')],   // people in this household
            ['Birthday',     esc(formatBirthday(p.birthday) || '—')],
            ['Occupation',   esc(occ || '—')],
            ['Voting Status', voterHtml(p)]
        ];
        if (!isHead && p.family_head) rows.splice(1, 0, ['Family head', esc(p.family_head)]);
        if (remarks) rows.push(['Remarks', esc(remarks)]);

        $('#infoPhoto').html(buildPhotoImg(p, getInitials(p), 56, 240, true)).css('display', 'flex');
        $('#infoName').text(buildName(p));
        $('#infoSub').text(formatAddress(p));
        $('#infoMeta').html(rows.map(r => `<tr><td>${r[0]}</td><td>${r[1]}</td></tr>`).join(''));
    }

    function selectResident(id, fromUser) {
        selectedId = id;
        highlightSelected();
        renderInfo(findById(id));
        if (OWN.includes(graphNow)) drawGraph();   // these graphs show the selected household
        if (fromUser && window.matchMedia('(max-width: 767px)').matches) {
            document.getElementById('infoBox').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    $(document).on('click', '#hhTable tbody tr', function () {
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

    /* ── DataTable (one column: image + name, shown as a grid) ── */
    let table = $('#hhTable').DataTable({
        order: [],
        ordering: false,
        pageLength: 24,
        lengthMenu: [12, 24, 48, 96],
        searching: false,
        destroy: true,
        autoWidth: false,
        deferRender: true,
        language: { emptyTable: '' },
        drawCallback: function (settings) {
            highlightSelected();
            paintMembers();

            // No results: hide "entries per page", "Showing 0 to 0..." and pagination.
            const empty = settings.fnRecordsDisplay() === 0;
            $(settings.nTableWrapper)
                .find('.dt-length, .dt-info, .dt-paging')
                .css('display', empty ? 'none' : '');

            $('#hhTable .list-head').css('visibility', empty ? 'hidden' : '');
        }
    });

    /* Remarks tooltips: ONE delegated tooltip for the whole table */
    new bootstrap.Tooltip(document.body, { selector: '#hhTable [data-bs-toggle="tooltip"]' });

    /* ── Location JSON (default: Municipality = All, Barangay = All) ── */
    let locationData = {};

    function fillBarangays(mun, selectFirst) {
        const $brgy = $('#barangayFilter');
        $brgy.empty().append('<option value="">— All —</option>');

        if (mun && locationData[mun]) {
            locationData[mun].forEach(function (brgy) {
                $brgy.append($('<option>', { value: brgy, text: brgy }));
            });
            $brgy.prop('disabled', false);
            if (selectFirst && locationData[mun].length) {
                $brgy.val(locationData[mun][0]);
            }
        } else {
            $brgy.prop('disabled', true);
        }
    }

    function setDefaultLocation() {
        $('#municipalityFilter').val('');          // Municipality: All
        fillBarangays('', false);                  // Barangay: All (disabled until a municipality is chosen)
    }

    $.getJSON('../../ph_municipal_brgy_2019v2.json')
        .done(function (data) {
            locationData = data;
            const muns = Object.keys(data).sort();
            muns.forEach(function (mun) {
                $('#municipalityFilter').append($('<option>', { value: mun, text: mun }));
            });
            setDefaultLocation();
        });

    $('#municipalityFilter').on('change', function () {
        fillBarangays($(this).val(), false);   // barangay stays "All" after changing the municipality
        triggerSearch();
    });

    $('#barangayFilter').on('change', function () { triggerSearch(); });

    let _searchDebounce = null;
    $('#liveSearch').on('input', function () {
        clearTimeout(_searchDebounce);
        _searchDebounce = setTimeout(triggerSearch, 120);
    });

    /* ── Build list rows ─────────────────────────────── */
    function rebuildTable(data, keepPage) {
        const wasVisible = $('#hhTable .res-item.selected').length > 0;
        const oldPage    = table.page();
        table.clear();

        // Keep the current selection if it is still listed, otherwise fall back to the first row
        if (!data || !data.some(p => String(p.id) === String(selectedId))) {
            selectedId = (data && data.length) ? data[0].id : null;
        }

        indexData();

        const rowsHtml = (data || []).map(function (p) {
            const nameLabel = buildName(p);
            const ini       = getInitials(p);

            let voterBadge = '';
            if (p.voter_status === 'Y') {
                voterBadge = `<i class="bi bi-check-circle-fill text-success ms-1" title="SPG"></i>`;
            } else if (p.voter_status === 'N') {
                voterBadge = `<i class="bi bi-x-circle-fill text-danger ms-1" title="MFA"></i>`;
            } else if (p.voter_status === 'U') {
                voterBadge = `<i class="bi bi-question-circle-fill text-warning ms-1" title="UNDECIDED"></i>`;
            }

            const remarksBadge = buildRemarksBadge(p);
            const photoCell    = buildTablePhotoCell(p, ini);

            const age          = ageOf(p);

            return [
                `<div class="res-item" data-id="${p.id}" tabindex="0" role="button">
                    ${photoCell}
                    <div class="res-name">
                        <span class="name-text">${esc(nameLabel)}</span>${voterBadge}${remarksBadge}
                    </div>
                    <div class="res-cell res-age${age === '' ? ' zero' : ''}">${age === '' ? '—' : esc(age)}</div>
                    <div class="res-cell res-mem" data-id="${p.id}">—</div>
                </div>`
            ];
        });

        table.rows.add(rowsHtml);
        table.draw();

        // Keep the page you are on. If the selected row was visible, follow it
        // (an edited name can move it to another page).
        if (keepPage) {
            const at   = wasVisible ? data.findIndex(p => String(p.id) === String(selectedId)) : -1;
            const want = at >= 0 ? Math.floor(at / table.page.len()) : oldPage;
            const page = Math.min(want, table.page.info().pages - 1);
            if (page > 0) table.page(page).draw('page');
        }

        updateOverview(allMatches);
        updateHeadGraph(data);
        renderInfo(findById(selectedId), true);
    }

    /* ── Search / fetch ────────────────────────────────
       The full list is fetched once and kept in memory. Searching and
       filtering then happen right here, without asking the server again.
       It is fetched again (in the background) after a window closes. */
    let allResidents = null;   // every resident, A → Z (null = not loaded yet)
    let _listXhr     = null;
    let _lastReply   = '';     // to skip redrawing when nothing changed

    function loadResidents(keepSelection) {
        if (_listXhr && _listXhr.readyState !== 4) _listXhr.abort();
        _listXhr = $.ajax({
            url: '../residents/search_api.php',
            type: 'GET',
            dataType: 'json',
            cache: false,
            data: { all: 1 },   // every resident, no 200 limit
            success: function (data, status, xhr) {
                if (keepSelection === true && xhr.responseText === _lastReply) return;   // nothing changed
                _lastReply = xhr.responseText;
                table.settings()[0].oLanguage.sEmptyTable = 'No household heads found.';
                allResidents = sortByNameAsc(Array.isArray(data) ? data : []);
                countMembers(allResidents);
                $('#pageCols').removeClass('is-loading');
                triggerSearch(keepSelection);
            },
            error: function (xhr, status) {
                if (status === 'abort') return;
                console.error('AJAX ERROR:', xhr.responseText);
                if (allResidents !== null) return;   // the list on screen is still usable
                $('#pageCols').removeClass('is-loading');
                $('#hhTable td.dt-empty').text(xhr.status === 401
                    ? 'Your session has ended. Please log in again.'
                    : 'Could not load the list. Please refresh the page.');
                $('#infoName').text('No resident selected');
                $('#statResidents, #statHouseholds, #statSpg, #statMfa, #statUndecided, #statOther').text('—');
            }
        });
    }

    /* Same name rule as search_api.php: start of any word in the last / first
       name, start of the middle name, or the exact household id. */
    function nameMatches(p, q) {
        if (!q) return true;
        if (!p._n) p._n = [' ' + norm(p.last_name), ' ' + norm(p.first_name), norm(p.middle_name)];
        return p._n[0].includes(' ' + q) || p._n[1].includes(' ' + q) || p._n[2].startsWith(q)
            || (/^\d+$/.test(q) && String(p.household_id) === String(parseInt(q, 10)));
    }

    function triggerSearch(keepSelection) {
        if (allResidents === null) return;   // still loading: runs by itself when the list arrives
        const clauses = parseQuery($('#liveSearch').val());
        const q       = norm(serverTerm(clauses));
        const mun     = norm($('#municipalityFilter').val());
        const brgy    = norm($('#barangayFilter').val());

        const rows = allResidents.filter(p =>
            (!mun  || norm(p.city_municipality) === mun) &&
            (!brgy || norm(p.barangay) === brgy) &&
            nameMatches(p, q) && matchesQuery(p, clauses));
        // The Overview counts every match; the list shows only the household heads, A → Z
        allMatches  = rows;
        currentData = rows.filter(isHeadOf);
        if (keepSelection !== true) selectedId = null;   // new search → first row
        rebuildTable(currentData, keepSelection === true);
    }

    // Fetch again after the head is changed in the members modal (keep the selection)
    $(document).on('household:updated', function () { loadResidents(true); });

    /* ── Modal helpers ───────────────────────────────── */
    $(document).on('hidden.bs.modal', '.modal', function () {
        $('.modal-backdrop').remove();
        $('body').removeClass('modal-open').css({ overflow: '', 'padding-right': '' });
    });

    /* MCL loader markup: the logo with the bar running around it (same as the navbar).
       MCL_LOADER_SVG comes from navbar.php; falls back to a plain spinner. */
    window.mclLoaderHtml = function () {
        const svg = (typeof MCL_LOADER_SVG !== 'undefined')
            ? MCL_LOADER_SVG
            : '<div class="spinner-border text-light"></div>';
        return '<div class="d-flex justify-content-center align-items-center mcl-loader" style="height:260px;background:transparent;">' + svg + '</div>';
    };

    let editedId = null;   // person whose edit form was opened last

    window.openInModal = function (url, modalId, contentId) {
        const ed = /[?&]edit=(\d+)/.exec(url);
        if (ed) editedId = ed[1];
        const $content = $(contentId);
        $content.html(mclLoaderHtml());   // MCL logo with the loading bar
        let instance = bootstrap.Modal.getOrCreateInstance(document.getElementById(modalId));
        instance.show();
        $.ajax({
            url: url,
            type: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            success: function (html) { $content.html(html); },
            error: function () {
                $content.html('<div class="alert alert-danger m-3"><i class="bi bi-wifi-off"></i> Network error.</div>');
            }
        });
    };

    window.loadContent = function (url) {
        window.openInModal(url, 'viewModal', '#viewContent');
    };

    function openModal(modalId, contentId, url) {
        window.openInModal(url, modalId, contentId);
    }

    /* ── Three-dot menu ──────────────────────────────── */
    function toggleActions(open) {
        $('#actList').prop('hidden', !open);
        $('#actDots').attr('aria-expanded', open ? 'true' : 'false');
        if (open) placeActions();
        else $('#actList .act-item').removeClass('active');
    }
    // Mark the picked action
    $('#actList').on('click', '.act-item', function () {
        $('#actList .act-item').removeClass('active');
        $(this).addClass('active');
    });
    // Put the menu beside the dots: right side first, left side when it would not fit
    function placeActions() {
        const list = document.getElementById('actList');
        const dots = document.getElementById('actDots').getBoundingClientRect();
        const gap = 10, edge = 8, w = list.offsetWidth, h = list.offsetHeight;
        const onLeft = dots.right + gap + w + edge > window.innerWidth;
        const left = onLeft ? dots.left - gap - w : dots.right + gap;
        const top  = Math.max(edge, Math.min(dots.top, window.innerHeight - h - edge));
        list.classList.toggle('on-left', onLeft);
        list.style.left = Math.max(edge, left) + 'px';
        list.style.top  = top + 'px';
        list.style.setProperty('--arrow-y', (dots.top + dots.height / 2 - top) + 'px');
    }
    // Page scrolled or resized: the menu follows the dots, and closes once they are out of view
    function followActions() {
        if ($('#actList').prop('hidden')) return;
        const btn  = document.getElementById('actDots');
        const dots = btn.getBoundingClientRect();
        const area = btn.closest('.main-content');
        const topEdge = area ? area.getBoundingClientRect().top : 0;
        if (dots.top < topEdge || dots.bottom > window.innerHeight) toggleActions(false);
        else placeActions();
    }
    window.addEventListener('scroll', followActions, true);
    window.addEventListener('resize', followActions);

    // True for anything done inside a window or alert that was opened from the menu
    function inPopup(target) {
        return !document.contains(target) || !!$(target).closest('.modal, .swal2-container').length
            || $('body').is('.modal-open, .swal2-shown');
    }
    $('#actDots').on('click', function () { toggleActions($('#actList').prop('hidden')); });
    // Stays open after picking an action and while its window is open.
    // Closes when clicking elsewhere on the page, the dots again, or pressing Esc.
    $(document).on('click', function (e) {
        if (!$(e.target).closest('#actRow').length && !inPopup(e.target)) toggleActions(false);
    });
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && !$('#actList').prop('hidden') && !inPopup(e.target)) { toggleActions(false); $('#actDots').trigger('focus'); }
    });

    /* ── Button handlers (panel buttons act on the selected resident) ── */
    $(document).on('click', '.viewBtn', function () {
        openModal('viewModal', '#viewContent', '../residents/view.php?id=' + $(this).data('id'));
    });

    /* ── Edit: choose which household member to edit ───── */
    let pmPickedId = null;

    function openEditForm(id) {
        openModal('viewModal', '#viewContent', '../residents/add.php?edit=' + encodeURIComponent(id));
    }

    function pmRender(members, preselectId) {
        const $body = $('#pmBody');
        if (!members.length) {
            $body.html('<tr><td colspan="5" class="text-center text-muted py-4">No members found.</td></tr>');
            pmSelect(null);
            return;
        }
        // Household Head first, then by name
        members = members.slice().sort((a, b) =>
            (isHeadOf(b) - isHeadOf(a)) ||
            buildName(a).localeCompare(buildName(b), 'en', { sensitivity: 'base' }));

        $body.html(members.map(function (m) {
            const age = ageOf(m);
            const rel = ((m.relationship || '').toString().trim() || '').toUpperCase();
            const sex = ((m.sex || '').toString().trim()).toUpperCase();
            return `<tr data-id="${esc(m.id)}">
                        <td class="text-center"><input type="checkbox" class="form-check-input pm-check" aria-label="Select ${esc(buildName(m))}"></td>
                        <td class="text-start">${esc(buildName(m))}${String(m.id) === String(preselectId) ? '<span class="pm-you">CURRENT</span>' : ''}</td>
                        <td class="text-center">${esc(rel)}</td>
                        <td class="text-center">${esc(sex)}</td>
                        <td class="text-center">${age === '' ? '' : esc(age)}</td>
                    </tr>`;
        }).join(''));
        pmSelect(preselectId);
    }

    // One member at a time (the boxes act like radio buttons)
    function pmSelect(id) {
        pmPickedId = id !== null && $('#pmBody tr[data-id="' + id + '"]').length ? String(id) : null;
        $('#pmBody tr[data-id]').each(function () {
            const on = String($(this).data('id')) === pmPickedId;
            $(this).toggleClass('table-warning', on).find('.pm-check').prop('checked', on);
        });
        $('#pmEditBtn').prop('disabled', pmPickedId === null);
    }

    $(document).on('click', '#pmBody tr[data-id]', function (e) {
        const id = String($(this).data('id'));
        // Clicking the ticked box again clears it; anything else on the row picks it
        if ($(e.target).hasClass('pm-check') && !e.target.checked) { pmSelect(null); return; }
        pmSelect(id);
    });

    $(document).on('dblclick', '#pmBody tr[data-id]', function () {
        pmSelect(String($(this).data('id')));
        $('#pmEditBtn').trigger('click');
    });

    $('#pmEditBtn').on('click', function () {
        if (pmPickedId === null) return;
        const id = pmPickedId;
        const el = document.getElementById('pickMemberModal');
        // Open the edit form only after this window has fully closed
        $(el).one('hidden.bs.modal', function () { openEditForm(id); });
        bootstrap.Modal.getOrCreateInstance(el).hide();
    });

    $(document).on('click', '.editBtn', function () {
        const p = findById($(this).data('id'));
        if (!p) return;

        // No household: nothing to choose from, edit this person directly
        if (!p.household_id) { openEditForm(p.id); return; }

        const $btn = $(this).prop('disabled', true);
        const fromList = currentData.filter(x => String(x.household_id) === String(p.household_id));

        $.ajax({
            url: '../residents/household_members.php',
            type: 'GET',
            dataType: 'json',
            data: { household_id: p.household_id, exclude: 0 }
        }).done(function (members) {
            members = Array.isArray(members) ? members : [];
            // Fill in age / gender / relationship from the list when the endpoint leaves them out
            members = members.map(m => Object.assign({}, findById(m.id) || {}, m));
            if (!members.some(m => String(m.id) === String(p.id))) members.unshift(p);
            showPicker(members);
        }).fail(function () {
            // Fall back to the members already loaded on the page
            showPicker(fromList.length ? fromList : [p]);
        }).always(function () {
            $btn.prop('disabled', false);
        });

        function showPicker(members) {
            // Only one person in the household: go straight to the form
            if (members.length <= 1) { openEditForm(p.id); return; }
            pmRender(members, p.id);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('pickMemberModal')).show();
        }
    });

    // Add (three-dot menu): new member in the selected resident's household
    $(document).on('click', '.addMemberBtn', function () {
        const p = findById($(this).data('id'));
        if (!p) return;
        openModal('viewModal', '#viewContent', '../residents/add.php'
            + (p.household_id ? '?household_id=' + encodeURIComponent(p.household_id) : ''));
    });

    $(document).on('click', '.recordsBtn', function () {
        openModal('receivedModal', '#receivedContent', '../assistance/received_records.php?id=' + $(this).data('id'));
    });

    $(document).on('click', '.membersBtn', function () {
        const p = findById($(this).data('id'));
        if (!p) return;
        openModal('membersModal', '#membersContent',
            '../residents/members_table.php?household_id=' + p.household_id);
    });

    /* ── Delete with Admin Password (with Household Head replacement) ── */
    $(document).on('click', '.deleteBtn', function () {
        const p = findById($(this).data('id'));
        if (!p) return;

        const id          = p.id;
        const name        = buildName(p);
        const address     = formatAddress(p);
        const age         = (p.age > 0) ? p.age : (calculateAge(p.birthday) ?? '');
        const householdId = p.household_id;

        if (isHeadOf(p)) {
            pickReplacementHead(householdId, id, name, address, age);
        } else {
            confirmDeletePerson(id, name, address, age, null);
        }
    });

    function pickReplacementHead(householdId, headId, headName, address, age) {
        $.ajax({
            url: '../residents/household_members.php',
            type: 'GET',
            dataType: 'json',
            data: { household_id: householdId, exclude: headId },
            success: function (members) {
                if (!members || !members.length) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'No Other Members',
                        html: `<strong>${esc(headName)}</strong> is the only remaining member of this household.<br>Deleting them will leave the household with no Household Head.`,
                        showCancelButton: true,
                        confirmButtonText: 'Delete Anyway',
                        confirmButtonColor: '#dc3545',
                        cancelButtonText: 'Cancel'
                    }).then(function (result) {
                        if (result.isConfirmed) {
                            confirmDeletePerson(headId, headName, address, age, null);
                        }
                    });
                    return;
                }

                const optionsHtml = members.map(function (m) {
                    const mid = (m.middle_name ? ' ' + m.middle_name : '');
                    const ext = (m.name_ext ? ' ' + m.name_ext : '');
                    const label = `${m.last_name}, ${m.first_name}${mid}${ext} — ${m.relationship || '—'}`;
                    return `<option value="${m.id}">${esc(label)}</option>`;
                }).join('');

                Swal.fire({
                    title: 'Choose New Household Head',
                    html: `
                        <div class="text-start">
                            <p class="mb-2 text-muted small">
                                <strong>${esc(headName)}</strong> is the current Household Head.
                                Select who will replace them before deleting.
                            </p>
                            <select id="newHeadSelect" class="form-select rounded-0">
                                <option value="">— Select Replacement —</option>
                                ${optionsHtml}
                            </select>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Continue',
                    confirmButtonColor: '#2631fd',
                    cancelButtonText: 'Cancel',
                    focusConfirm: false,
                    preConfirm: () => {
                        const val = document.getElementById('newHeadSelect').value;
                        if (!val) {
                            Swal.showValidationMessage('Please select a replacement head.');
                            return false;
                        }
                        return val;
                    }
                }).then(function (result) {
                    if (!result.isConfirmed) return;
                    confirmDeletePerson(headId, headName, address, age, result.value);
                });
            },
            error: function () {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Could not load household members.' });
            }
        });
    }

    function confirmDeletePerson(id, name, address, age, newHeadId) {
        const infoLine = [age ? 'Age: ' + esc(age) : '', esc(address)]
            .filter(Boolean).join(' &nbsp;·&nbsp; ');

        Swal.fire({
            title: 'Admin Verification',
            html: `
                <div class="text-start">
                    <p class="mb-1 text-muted small">You are about to delete:</p>
                    <p class="fw-bold fs-6 mb-1">${esc(name)}</p>
                    <p class="text-muted small mb-3">${infoLine}</p>
                    ${newHeadId ? '<div class="alert alert-info small py-2"><i class="bi bi-arrow-repeat me-1"></i> A new Household Head will be assigned upon deletion.</div>' : ''}
                    <div class="alert alert-warning small py-2">
                        <i class="bi bi-shield-lock-fill me-1"></i>
                        Enter admin password to continue.
                    </div>
                    <div class="mt-3">
                        <input type="password" id="adminPassword"
                            class="form-control rounded-0"
                            placeholder="Enter admin password"
                            autocomplete="off"
                            style="width:100%; margin:0;">
                    </div>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: '<i class="bi bi-trash3 me-1"></i> Delete',
            cancelButtonText: '<i class="bi bi-x-lg me-1"></i> Cancel',
            focusConfirm: false,
            customClass: {
                popup: 'rounded-0',
                confirmButton: 'btn btn-danger px-4',
                cancelButton: 'btn btn-secondary px-4 ms-2'
            },
            buttonsStyling: false,
            showLoaderOnConfirm: true,
            didOpen: () => {
                $('.swal2-html-container').css({ 'text-align': 'left', 'margin': '0' });
                $('#adminPassword').focus();
            },
            preConfirm: () => {
                const password = $('#adminPassword').val().trim();
                if (!password) {
                    Swal.showValidationMessage('Admin password is required.');
                    return false;
                }
                return $.ajax({
                    url: '../residents/delete_api.php',
                    type: 'POST',
                    dataType: 'json',
                    data: {
                        id: id,
                        admin_password: password,
                        new_head_id: newHeadId || ''
                    }
                }).then(res => {
                    if (!res.success) {
                        Swal.showValidationMessage(res.message || 'Invalid admin password.');
                        return false;
                    }
                    return res;
                }).catch(xhr => {
                    Swal.showValidationMessage(
                        xhr.responseJSON?.message || 'Network error. Please try again.'
                    );
                });
            },
            allowOutsideClick: () => !Swal.isLoading()
        }).then((result) => {
            if (!result.isConfirmed) return;
            const res = result.value || {};
            if (!res.success) return;

            currentData = currentData.filter(p => p.id != id);
            allResidents = (allResidents || []).filter(p => p.id != id);
            countMembers(allResidents);
            allMatches  = allMatches.filter(p => p.id != id);
            if (newHeadId) {
                // The head changed, so reload to get the correct relationships
                loadResidents(true);
            } else {
                rebuildTable(currentData, true);
            }

            Swal.fire({
                icon: 'success',
                title: 'Deleted!',
                text: res.message || 'Resident deleted successfully.',
                confirmButtonColor: '#198754'
            });
        });
    }

    /* ── Delete Entire Household with Admin Password ─────────── */
    $(document).on('click', '.deleteHouseholdBtn', function () {
        const p = findById($(this).data('id'));
        if (!p) return;

        const householdId = p.household_id;
        const headName    = buildName(p);
        const address     = formatAddress(p);

        Swal.fire({
            title: 'Delete Entire Household?',
            html: `
                <div class="text-start">
                    <p class="mb-1 text-muted small">You are about to permanently delete
                    <strong>ALL members</strong> of this household:</p>
                    <p class="fw-bold fs-6 mb-1">${esc(headName)}'s Household</p>
                    <p class="text-muted small mb-3">${esc(address)}</p>
                    <div class="alert alert-danger small py-2">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        This deletes every resident under this household and cannot be undone.
                    </div>
                    <div class="mt-3">
                        <input type="password" id="adminPasswordHH"
                            class="form-control rounded-0"
                            placeholder="Enter admin password"
                            autocomplete="off"
                            style="width:100%; margin:0;">
                    </div>
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: '<i class="bi bi-house-x me-1"></i> Delete Household',
            cancelButtonText: '<i class="bi bi-x-lg me-1"></i> Cancel',
            focusConfirm: false,
            customClass: {
                popup: 'rounded-0',
                confirmButton: 'btn btn-danger px-4',
                cancelButton: 'btn btn-secondary px-4 ms-2'
            },
            buttonsStyling: false,
            showLoaderOnConfirm: true,
            didOpen: () => {
                $('.swal2-html-container').css({ 'text-align': 'left', 'margin': '0' });
                $('#adminPasswordHH').focus();
            },
            preConfirm: () => {
                const password = $('#adminPasswordHH').val().trim();
                if (!password) {
                    Swal.showValidationMessage('Admin password is required.');
                    return false;
                }
                return $.ajax({
                    url: '../residents/delete_household_api.php',
                    type: 'POST',
                    dataType: 'json',
                    data: { household_id: householdId, admin_password: password }
                }).then(res => {
                    if (!res.success) {
                        Swal.showValidationMessage(res.message || 'Invalid admin password.');
                        return false;
                    }
                    return res;
                }).catch(xhr => {
                    Swal.showValidationMessage(
                        xhr.responseJSON?.message || 'Network error. Please try again.'
                    );
                });
            },
            allowOutsideClick: () => !Swal.isLoading()
        }).then((result) => {
            if (!result.isConfirmed) return;
            const res = result.value || {};
            if (!res.success) return;

            // Remove every resident of this household from the cached list
            currentData = currentData.filter(x => x.household_id != householdId);
            allResidents = (allResidents || []).filter(x => x.household_id != householdId);
            countMembers(allResidents);
            allMatches  = allMatches.filter(x => x.household_id != householdId);
            rebuildTable(currentData, true);

            Swal.fire({
                icon: 'success',
                title: 'Household Deleted!',
                text: res.message || `${res.deleted_count ?? ''} resident(s) removed.`,
                confirmButtonColor: '#198754'
            });
        });
    });

    /* ── Reset (back to Municipality = All, Barangay = All, empty search) ── */
    function resetFilters() {
        $('#liveSearch').val('');
        setDefaultLocation();
        triggerSearch();
    }

    $('#resetBtn').on('click', resetFilters);

    /* ── Show edits without refreshing the page ──────────
       The list, info panel and Overview are fetched again in the background
       right after something is saved, and when a window closes. */
    function refreshAfterEdit() {
        if (editedId !== null) {
            photoStamp[editedId] = Date.now();   // the photo may have been replaced
            editedId = null;
            _lastReply = '';                     // always redraw after an edit
        }
        loadResidents(true);
    }

    let _saveTimer = null;
    $(document).ajaxSuccess(function (e, xhr, opt) {
        if (String(opt.type).toUpperCase() !== 'POST' || !/residents\//.test(opt.url)) return;
        clearTimeout(_saveTimer);
        _saveTimer = setTimeout(function () { loadResidents(true); }, 300);
    });

    $(document).on('hidden.bs.modal', '#viewModal, #membersModal', refreshAfterEdit);

    loadResidents();   // first load (doesn't wait for the municipality file)
});
</script>

</body>
</html>