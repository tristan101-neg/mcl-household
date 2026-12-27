<?php
session_start();
$canEdit = in_array($_SESSION['role'] ?? '', ['encoder', 'admin']);   // edit actions: encoder and admin only
session_write_close();   // release the session lock so parallel requests don't queue up

require_once __DIR__ . '/../../includes/config.php';
$db = getDB();

/* ── Received-assistance counts per person (JSON, used by the info panel) ──
   Answered BEFORE header.php loads, so this request stays light.
   Called on page load and again after the Received modal closes.           */
if (isset($_GET['counts'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    $counts = [];
    if ($canEdit) {
        try {
            $counts = $db->query("
                SELECT person_id, COUNT(*) AS c
                FROM received_benefits
                GROUP BY person_id
            ")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            error_log('Benefit counts error: ' . $e->getMessage());
        }
    }
    echo $counts ? json_encode($counts) : '{}';
    exit;
}

require_once __DIR__ . '/../../includes/header.php';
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
<link href="https://fonts.googleapis.com/css2?family=Anton&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

<style>
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
    --display:'Anton','Arial Narrow',Impact,sans-serif;
    --serif:Georgia,serif;
    --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }

/* 1180px wrap: filter bar on top, then 3 columns: list | selected info | overview */
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }
.title-block { padding:44px 0 28px; }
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
#hhTable { width:100% !important; border:0 !important; --col-age:72px; --col-recv:120px; }

/* Header row: AGE / RECEIVED ASSISTANCE labels above their columns */
#hhTable > thead, #hhTable > thead > tr, #hhTable > thead > tr > th { display:block; padding:0 !important; border:0 !important; background:transparent !important; box-shadow:none !important; }
.list-head { display:flex; justify-content:flex-end; align-items:flex-end; padding:0 1px 6px 0; }
.list-head span { flex:none; text-align:center; font-size:.72rem; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; line-height:1.25; padding:0 6px; }
.list-head .lh-age  { width:var(--col-age); }
.list-head .lh-recv { width:var(--col-recv); }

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

/* Age / Received assistance cells (after the name) */
.res-cell { flex:none; align-self:stretch; display:flex; align-items:center; justify-content:center; border-left:1px solid var(--line); font-size:.85rem; font-weight:600; font-variant-numeric:tabular-nums; }
.res-age  { width:var(--col-age); }
.res-recv { width:var(--col-recv); }
.res-cell.zero { color:var(--muted); font-weight:500; }

.remarks-tooltip .tooltip-inner { background-color:#ea0000; color:#fff; font-size:.8rem; font-weight:500; padding:8px 12px; border-radius:2px; max-width:260px; text-align:left; }
.remarks-tooltip .tooltip-arrow::before { border-top-color:#ea0000 !important; }
.remarks-icon:hover { color:#0071ea79 !important; }

/* Wide screens: wrapper is ignored, so both asides remain separate grid columns */
.side-stack { display:contents; }

/* ===== Side columns (selected info + overview + filters) ===== */
.side { position:sticky; top:16px; }
.side, .side-filter {
    align-self:start; text-align:left;
    max-height:calc(100vh - 32px);
    overflow-y:auto;
    scrollbar-width:none;          /* hide the scrollbar (Firefox) */
}
.side::-webkit-scrollbar, .side-filter::-webkit-scrollbar { display:none; }  /* hide it (Chrome/Edge/Safari) */
.side h3, .side-filter h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; line-height:1.3; overflow-wrap:anywhere; }
.side .box, .side-filter .box { margin-bottom:0; }
.side-filter { position:static; max-height:none; overflow:visible; }
.side-filter h3 { margin-bottom:4px; }
.side-filter p { margin-bottom:14px; }
.filter-row { display:grid; grid-template-columns:2fr 1fr 1fr auto; gap:14px; align-items:end; }
.filter-row .f-g { margin-bottom:0; }
.filter-row .s-btn.full { width:auto; height:42px; padding:0 22px; }
.side p, .side-filter p { font-size:.85rem; margin-bottom:14px; }

/* Selected resident: white card with the photo, name and address; the rows sit
   below it on the panel color, which follows the voting status. */
#infoBox { background:#fff; border:0; border-radius:2px; padding:6px; margin-bottom:0; }
.info-card { background:#fff; color:var(--ink); border-radius:2px; padding:14px; }

/* Whole panel is a dark-to-light gradient of the voting status color, with white text:
   SPG = green, MFA = red, Undecided = amber, no status = gray */
#infoBox { transition:background .15s; }
#infoBox.vs-spg { background:linear-gradient(135deg, #0a3622, #0f5132, #146c43, #198754); }
#infoBox.vs-mfa { background:linear-gradient(135deg, #58151c, #842029, #b02a37, #dc3545); }
#infoBox.vs-und { background:linear-gradient(135deg, #4a2303, #7a3a05, #9a4a06, #b45309); }
#infoBox.vs-none { background:linear-gradient(135deg, #212529, #343a40, #495057, #6c757d); }
#infoBox:is(.vs-spg, .vs-mfa, .vs-und, .vs-none) { color:#fff; }

/* Plain fields (not the login-style floating labels) */
.f-g { margin-bottom:14px; text-align:left; }
.f-g label { display:block; font-size:.82rem; color:var(--muted); margin-bottom:4px; }
.f-g input, .f-g select { width:100%; height:42px; padding:8px 12px; border:1px solid var(--line); border-radius:2px; font:.85rem var(--font); color:var(--ink); background:#fff; outline:none; transition:border-color .15s; }
.f-g input:hover, .f-g input:focus, .f-g select:hover:not(:disabled), .f-g select:focus { border-color:var(--blue); }
.f-g select { appearance:none; -webkit-appearance:none; padding-right:36px; cursor:pointer; text-overflow:ellipsis;
    background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' fill='none' stroke='%231e1e1e' stroke-width='1.6'/%3E%3C/svg%3E") no-repeat right 12px center; }
.f-g select:disabled { background-color:var(--panel); cursor:not-allowed; color:var(--muted); }

/* Buttons: landing .btn / .btn.alt look */
.s-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; font:600 .85rem var(--font); padding:10px 22px; border:1px solid var(--blue); background:#fff; color:var(--blue); cursor:pointer; border-radius:2px; transition:background .15s, color .15s, border-color .15s; }
.s-btn:hover:not(:disabled) { background:var(--blue); color:#fff; border-color:var(--blue); }
.s-btn:disabled { opacity:.35; cursor:default; }
.s-btn.full { width:100%; }

/* Info tables (same table style as landing .meta) */
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:14px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); vertical-align:top; text-align:left; }
.meta td:first-child { color:var(--muted); white-space:nowrap; padding-right:14px; width:1%; }
.meta td:last-child  { text-align:right; overflow-wrap:anywhere; }

/* Photo above the name */
.info-photo { width:96px; height:96px; margin-bottom:14px; border:1px solid var(--line); box-sizing:border-box; overflow:hidden; display:none; align-items:center; justify-content:center; background:#fff; }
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
.act-item.viewBtn i      { color:var(--blue); }
.act-item.editPhotoBtn i { color:#d39e00; }
.act-item.receivedBtn i  { color:#198754; }
.act-item.qrBtn i        { color:var(--navy); }

/* DataTables controls: flat */
.dt-container .form-select, .dt-container .form-control { border-radius:0; }
.dt-container .dt-paging { margin-top:8px; }

/* Edit modal: normal (light) border color, same as the page fields */
#editPhotoModal .form-control,
#editPhotoModal .form-select { border:1px solid var(--line); box-shadow:none; transition:border-color .15s; }
#editPhotoModal .form-control:hover,
#editPhotoModal .form-control:focus,
#editPhotoModal .form-select:hover,
#editPhotoModal .form-select:focus { border-color:var(--blue); box-shadow:none; }
#editPhotoModal .form-control::file-selector-button { border-right:1px solid var(--line); }
#editPhotoModal .modal-header,
#editPhotoModal .modal-footer { border-color:var(--line); }
#editPhotoModal .modal-content { border:1px solid var(--line); }

/* Edit modal: photo on the left, fields on the right (phone: stacked) */
#editPhotoModal .edit-cols { display:grid; grid-template-columns:200px minmax(0,1fr); gap:16px; }
#editPhotoModal .modal-body { padding:16px; }
#editPhotoModal .edit-fields-col { display:grid; gap:16px; align-content:start; min-width:0; margin:-16px 0; padding:16px 0 16px 16px; border-left:1px solid var(--line); }   /* line between the columns, 16px on each side */
#editPhotoModal .edit-fields-col > div { margin:0 !important; }
#editPhotoModal .edit-photo-col { min-width:0; }
#editPhotoPreview { display:block; width:100%; aspect-ratio:1 / 1; object-fit:cover; margin-bottom:16px; border:1px solid var(--line); }
#editPhotoModal .edit-photo-col .form-control { font-size:.82rem; }
@media (min-width:576px) { #editPhotoModal .modal-dialog { max-width:min(700px, calc(100vw - 32px)); } }
@media (max-width:575px) {
    #editPhotoModal .edit-cols { grid-template-columns:minmax(0,1fr); }
    #editPhotoModal .edit-fields-col { margin:0 -16px -16px; padding:16px; border-left:0; border-top:1px solid var(--line); }
    #editPhotoPreview { width:120px; margin-left:auto; margin-right:auto; }
}

/* Edit modal: X flush in the corner, red on hover (same as the Settings password modal) */
#editPhotoModal .modal-header { position:relative; height:52px; flex:none; padding:0 68px 0 16px; }
#editPhotoModal .edit-close-x { position:absolute; top:0; right:0; width:52px; height:51px; display:flex; align-items:center; justify-content:center; margin:0; padding:0; border:0; border-radius:0; background:transparent; color:var(--ink); font-size:1rem; line-height:1; cursor:pointer; outline:none; transition:background .12s, color .12s; }
#editPhotoModal .edit-close-x:hover,
#editPhotoModal .edit-close-x:focus-visible { background:var(--red); color:#fff; }

/* Edit modal: Cancel is white with the light border, dark border on hover */
#editPhotoModal #cancelEditPhotoBtn { background:#fff; color:var(--ink); border:1px solid var(--line); transition:border-color .12s; }
#editPhotoModal #cancelEditPhotoBtn:hover,
#editPhotoModal #cancelEditPhotoBtn:focus-visible { border-color:var(--ink); }

/* Action buttons: filled normally, darker fill on hover. View = blue, Edit = yellow, Add / Received = green */
.s-btn.viewBtn      { background:var(--blue); border-color:var(--blue); color:#fff; }
.s-btn.addBtn,
.s-btn.receivedBtn  { background:#198754;     border-color:#198754;     color:#fff; }
.s-btn.editPhotoBtn { background:#ffc107;     border-color:#ffc107;     color:#1e1e1e; }

.s-btn.viewBtn:hover:not(:disabled)      { background:#1a23c9; border-color:#1a23c9; color:#fff; }
.s-btn.addBtn:hover:not(:disabled),
.s-btn.receivedBtn:hover:not(:disabled)  { background:#146c43; border-color:#146c43; color:#fff; }
.s-btn.editPhotoBtn:hover:not(:disabled) { background:#d39e00; border-color:#d39e00; color:#1e1e1e; }

/* Edit modal: Save button — outline normally, filled on hover */
#editPhotoModal #saveEditPhotoBtn {
    background: transparent;
    color: var(--blue);
    border: 1px solid var(--blue);
    transition: background .15s, color .15s, border-color .15s;
}
#editPhotoModal #saveEditPhotoBtn:hover:not(:disabled),
#editPhotoModal #saveEditPhotoBtn:focus-visible {
    background: var(--blue);
    color: #fff;
    border-color: var(--blue);
}
#editPhotoModal #saveEditPhotoBtn:disabled {
    opacity: .35;
}

/* While the MCL loader is showing, the modal box is see-through (logo sits on the dark backdrop) */
#viewModal .modal-content:has(.mcl-loader),
#receivedModal .modal-content:has(.mcl-loader) { background:transparent !important; border:0 !important; box-shadow:none !important; }
#viewModal .mcl-loader .mcl-svg,
#receivedModal .mcl-loader .mcl-svg { width:190px; }

/* QR / Form button (navy) */
.s-btn.qrBtn { background:var(--navy); border-color:var(--navy); color:#fff; }
.s-btn.qrBtn:hover:not(:disabled) { background:#060e33; border-color:#060e33; color:#fff; }

/* ===== Flat popups: chooser, QR codes, ID form (same look as the QR page) ===== */
.idform-popup { border:1px solid var(--line) !important; border-radius:0 !important; box-shadow:none !important; padding:0 !important; width:360px !important; max-width:calc(100vw - 32px) !important; position:relative !important; font-family:var(--font) !important; }
.idform-popup.qr-popup { width:460px !important; }
.idform-popup .swal2-title { display:none !important; }
.idform-popup .swal2-html-container { margin:0 !important; padding:0 !important; }
.idform-popup .swal2-actions { display:none !important; }
.idform-popup .swal2-validation-message { margin:8px 16px 0 16px; font-size:.8rem; }
.idform-heading { display:flex; align-items:center; width:100%; height:52px; text-align:left !important; font-weight:700; font-size:1.05rem; letter-spacing:.02em; text-transform:uppercase; padding:0 64px 0 16px; border-bottom:1px solid var(--line); box-sizing:border-box; overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
/* Same flat close button as the other windows: fills the corner, red on hover */
.idform-close-x { position:absolute; top:0; right:0; width:52px; height:51px; line-height:1; border-radius:0; outline:none; display:flex; align-items:center; justify-content:center; font-size:1rem; cursor:pointer; color:var(--ink); background:transparent; border:none; padding:0; margin:0; z-index:10; transition:background .12s, color .12s; }
.idform-close-x:hover, .idform-close-x:focus-visible { background:var(--red); color:#fff; }
.idform-body { padding:12px 16px 16px; text-align:left !important; }
.idform-field-label { display:block; width:100%; text-align:left !important; font-size:.82rem; color:var(--muted); margin:10px 0 4px; }
.idform-field-input { display:block; width:100% !important; height:42px; margin:0 !important; padding:8px 12px; border:1px solid var(--line) !important; border-radius:2px !important; box-shadow:none !important; text-align:left !important; font:.85rem var(--font); box-sizing:border-box; transition:border-color .15s; }
.idform-field-input:hover, .idform-field-input:focus { outline:none; border-color:var(--blue) !important; }
.idform-save-wrap { display:flex; justify-content:flex-end !important; width:100%; margin-top:18px; }
.idform-save-btn { background:var(--blue); color:#fff; border:1px solid var(--blue); border-radius:2px; padding:10px 28px; font:600 .85rem var(--font); letter-spacing:.03em; text-transform:uppercase; cursor:pointer; transition:background .15s, border-color .15s; }
.idform-save-btn:hover { background:var(--ink); border-color:var(--ink); }

/* Chooser list */
.pick-list { display:flex; flex-direction:column; text-align:left; }
.pick-item { display:flex; align-items:center; gap:14px; width:100%; padding:14px 16px; border:0; border-bottom:1px solid var(--line); background:#fff; text-align:left; font:600 .9rem var(--font); color:var(--ink); cursor:pointer; transition:background .12s, color .12s; }
.pick-item:last-child { border-bottom:0; }
.pick-item:hover, .pick-item:focus-visible { background:#f6f7ff; color:var(--blue); outline:none; }
.pick-item .lead-ic { font-size:1.3rem; color:var(--blue); flex:none; }
.pick-item small { display:block; font-weight:400; color:var(--muted); font-size:.78rem; line-height:1.3; }

/* QR codes popup */
.qr-pop-grid { display:grid; grid-template-columns:1fr 1fr; }
.qr-pop-item { padding:16px; text-align:center; min-width:0; }
.qr-pop-item + .qr-pop-item { border-left:1px solid var(--line); }
.qr-label { font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); margin-bottom:8px; }
.qr-pop-item img { display:block; width:100%; max-width:170px; height:auto; margin:0 auto; padding:6px; border:1px solid var(--line); box-sizing:border-box; }
.qr-value { font-size:.75rem; color:var(--muted); margin-top:8px; overflow-wrap:anywhere; }
.qr-empty { font-size:.82rem; color:var(--muted); padding:40px 0; }
@media (max-width:420px) {
    .qr-pop-grid { grid-template-columns:1fr; }
    .qr-pop-item + .qr-pop-item { border-left:0; border-top:1px solid var(--line); }
}

/* ===== Responsive ===== */
/* Narrower side columns (still sticky) */
@media (max-width:1100px) {
    .cols { grid-template-columns:minmax(0,1fr) 290px 180px; gap:28px 20px; }
}
/* Tablet: list on the left, info + overview stacked and sticky on the right */
@media (max-width:991px) {
    .cols { grid-template-columns:minmax(0,1fr) 300px; gap:28px 20px; }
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
    .side-stack > .side { position:static; flex:none; align-self:stretch; width:100%; max-height:none; overflow:visible; }   /* both panels use the full column width */

    /* Slightly more compact so both fit on screen */
    .side-stack .meta td { padding-top:6px; padding-bottom:6px; }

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
    #hhTable { --col-age:48px; --col-recv:84px; }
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
                <div class="list-head">
                    <span class="lh-age">Age</span>
                    <?php if ($canEdit): ?><span class="lh-recv">Received Assistance</span><?php endif; ?>
                </div>
            </th></tr></thead>
            <tbody></tbody>
        </table>
    </div>

    <div class="side-stack">

    <!-- ===== MIDDLE: selected resident ===== -->
    <aside class="side">

      <!-- Info for the selected row (defaults to the first row) -->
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
                    <button type="button" class="act-btn act-item editPhotoBtn" disabled><i class="bi bi-pen"></i>Edit</button>
                    <button type="button" class="act-btn act-item receivedBtn" disabled><i class="bi bi-box-seam"></i>Received</button>
                    <?php endif; ?>
                    <button type="button" class="act-btn act-item qrBtn" disabled><i class="bi bi-qr-code"></i><?= $canEdit ? 'QR / ID Form' : 'QR Codes' ?></button>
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
            <tr><td>Total Residents</td><td id="statResidents">…</td></tr>
            <tr><td><i class="bi bi-gender-male me-1" style="color:#0284c7;"></i>Male</td><td id="statMale">…</td></tr>
            <tr><td><i class="bi bi-gender-female me-1" style="color:#db2777;"></i>Female</td><td id="statFemale">…</td></tr>
            <tr><td><i class="bi bi-check-circle-fill text-success me-1"></i>SPG</td><td id="statSpg">…</td></tr>
            <tr><td><i class="bi bi-x-circle-fill text-danger me-1"></i>MFA</td><td id="statMfa">…</td></tr>
            <tr><td><i class="bi bi-question-circle-fill text-warning me-1"></i>Undecided</td><td id="statUndecided">…</td></tr>
            <tr><td>Other</td><td id="statOther">…</td></tr>
            <?php if ($canEdit): ?>
            <tr title="Residents who received assistance at least once"><td><i class="bi bi-box-seam-fill me-1" style="color:var(--blue);"></i>Assistance</td><td id="statAssist">…</td></tr>
            <?php endif; ?>
        </tbody></table>
        <p id="statNote" class="small text-muted mb-0"></p>
      </div>

    </aside>

    </div><!-- /.side-stack -->

    <!-- ===== TOP: filters ===== -->
    <aside class="side-filter">
      <div class="box">
        <h3>Find a Resident</h3>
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

<!-- EDIT PHOTO / BIRTHDAY / ID MODAL -->
<div class="modal fade" id="editPhotoModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title fw-bold">Edit</h6>
        <button type="button" class="edit-close-x" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
      </div>
      <div class="modal-body">
        <form id="editPhotoForm" enctype="multipart/form-data">
          <input type="hidden" name="id" id="editPersonId">

          <div class="edit-cols">
            <!-- LEFT: photo -->
            <div class="edit-photo-col">
              <img id="editPhotoPreview" src="" alt="Photo preview">
              <input type="file" name="profile_image" id="editPhotoFile"
                     class="form-control rounded-0" accept="image/jpeg,image/png,image/webp">
              <div class="form-text">JPG, PNG or WEBP. Max 5MB.</div>
              <button type="button" class="btn btn-outline-danger btn-sm rounded-0 w-100 mt-2" id="deletePhotoBtn" style="display:none;">
                <i class="bi bi-trash3 me-1"></i> Delete Photo
              </button>
            </div>

            <!-- RIGHT: details -->
            <div class="edit-fields-col">
              <div class="mb-2">
                <label class="form-label fw-semibold small">Birthday</label>
                <input type="date" name="birthday" id="editBirthday"
                       class="form-control rounded-0" required>
              </div>

              <div class="mb-2">
                <label class="form-label fw-semibold small">ID Type</label>
                <input type="text" name="id_type" id="editIdType"
                       class="form-control rounded-0 text-uppercase"
                       list="idTypeList" maxlength="100" autocomplete="off"
                       placeholder="e.g. VOTER'S ID">
                <datalist id="idTypeList">
                  <option value="VOTER'S ID">
                  <option value="NATIONAL ID (PHILSYS)">
                  <option value="DRIVER'S LICENSE">
                  <option value="PASSPORT">
                  <option value="SENIOR CITIZEN ID">
                  <option value="PWD ID">
                  <option value="UMID">
                  <option value="PRC ID">
                  <option value="POSTAL ID">
                  <option value="BARANGAY ID">
                </datalist>
              </div>

              <div class="mb-2">
                <label class="form-label fw-semibold small">ID Number</label>
                <input type="text" name="res_id" id="editResId"
                       class="form-control rounded-0 text-uppercase"
                       maxlength="50" autocomplete="off"
                       placeholder="Enter ID number">
              </div>

              <div class="mb-2">
                <label class="form-label fw-semibold small">Remarks</label>
                <textarea name="remarks" id="editRemarks"
                          class="form-control rounded-0" rows="3"
                          style="max-height:190px; overflow-y:auto;"
                          placeholder="Optional remarks..."></textarea>
              </div>
            </div>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn rounded-0" id="cancelEditPhotoBtn" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary rounded-0" id="saveEditPhotoBtn">
          <i class="bi bi-check-lg me-1"></i> Save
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
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="/assets/js/sp-alert.js"></script>   <!-- success / error alert images (/assets/alerts/*.svg) -->
<script>
/* Fallback: if sp-alert.js isn't on the server, use SweetAlert's built-in icons */
window.SpAlert = window.SpAlert || (function () {
    function fire(icon, title, text, image, extra) {
        return Swal.fire(Object.assign({ icon: icon, title: title || '', text: text || '' }, extra || {}));
    }
    return {
        success: (t, x, i, e) => fire('success', t, x, i, e),
        error:   (t, x, i, e) => fire('error',   t, x, i, e),
        warning: (t, x, i, e) => fire('warning', t, x, i, e)
    };
})();
</script>

<script>
const canEdit   = <?= json_encode($canEdit) ?>;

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

    /* Parse MM/DD/YYYY or YYYY-MM-DD (optionally with time) → {year, month, day} or null */
    function parseDob(dobStr) {
        if (!dobStr || dobStr === '0000-00-00') return null;
        dobStr = String(dobStr);

        let year, month, day;

        if (dobStr.includes('/')) {
            // MM/DD/YYYY
            const parts = dobStr.split(' ')[0].split('/');
            if (parts.length !== 3) return null;
            month = parseInt(parts[0], 10);
            day   = parseInt(parts[1], 10);
            year  = parseInt(parts[2], 10);
        } else if (dobStr.includes('-')) {
            // YYYY-MM-DD (optionally with time)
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
        return { year, month, day };
    }

    function calculateAge(dobStr) {
        const d = parseDob(dobStr);
        if (!d) return null;

        const dob   = new Date(d.year, d.month - 1, d.day);
        const today = new Date();

        let age = today.getFullYear() - dob.getFullYear();
        const m = today.getMonth() - dob.getMonth();

        if (m < 0 || (m === 0 && today.getDate() < dob.getDate())) {
            age--;
        }

        return age >= 0 ? age : null;
    }

    const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

    /* Birthdate as "Jan 5, 1990" ('' when missing / invalid) */
    function formatBirthdate(dobStr) {
        const d = parseDob(dobStr);
        if (!d || d.month < 1 || d.month > 12) return '';
        return MONTHS[d.month - 1] + ' ' + d.day + ', ' + d.year;
    }

    /* ── Google-style search ─────────────────────────────
       - Words in any order, ALL must match   : juan cruz
       - "Exact phrase"                       : "dela cruz"
       - -word / -"phrase" excludes           : cruz -mary
       - Case and accent insensitive
       The server is queried with the most selective positive term;
       every other term is applied client-side on the returned rows. */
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
        // Most selective term goes to the server (longest wins)
        const serverQ = include.slice().sort((a, b) => b.length - a.length)[0] || '';
        return { include, exclude, serverQ };
    }

    function buildHaystack(p) {
        const first  = (p.first_name  ?? '').trim();
        const middle = (p.middle_name ?? '').trim();
        const last   = (p.last_name   ?? '').trim();
        const ext    = (p.name_ext    ?? '').trim();
        return normalizeText([
            first, middle, last, ext,
            last + ' ' + first,
            p.family_head, p.relationship,
            p.barangay, p.city_municipality,
            p.occupation, p.remarks,
            p.household_id, p.household_no, p.household_code, p.id
        ].filter(v => v !== null && v !== undefined && v !== '').join(' '));
    }

    function applySearchFilter(rows, parsed) {
        if (!parsed.include.length && !parsed.exclude.length) return rows;
        return rows.filter(function (p) {
            const hay = buildHaystack(p);
            return parsed.include.every(t => hay.includes(t))
                && !parsed.exclude.some(t => hay.includes(t));
        });
    }

    /* Set when a person is edited, so a replaced photo shows at once instead of the
       browser's saved copy of the old one (even if the file name stays the same) */
    const photoStamp = {};
    const photoVer   = p => photoStamp[p.id] ? '?v=' + photoStamp[p.id] : '';

    /* ── Avatar fallback chain: uploaded photo (res-img) → voter photo → placeholder ── */
    function getAvatarSources(p) {
        const sources = [];
        if (p.profile_image) sources.push('/assets/res-img/' + encodeURIComponent(p.profile_image) + photoVer(p));
        // 128px is plenty for the 64px list box (and 2x screens)
        if (p.voter_picture) sources.push('../residents/img_proxy.php?f=' + encodeURIComponent(p.voter_picture) + '&w=128&h=128');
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

    function buildPhotoImg(p, ini, icon) {
        icon = icon || 36;
        const sources = getAvatarSources(p);
        const gender  = p.sex === 'FEMALE' ? 'female' : 'male';
        if (!sources.length) {
            return `<img src="/assets/icon/${gender}.png"
                            style="width:${icon}px;height:${icon}px;object-fit:contain;opacity:.75;"
                            onerror="this.outerHTML='<span style=\\'font-size:.85rem;font-weight:700;color:#1f2d3d;\\'>${ini}</span>';">`;
        }
        return `<img src="${sources[0]}" loading="lazy" decoding="async"
                        data-sources='${JSON.stringify(sources).replace(/'/g, "&#39;")}'
                        data-gender="${gender}"
                        data-icon="${icon}"
                        data-mode="table"
                        onerror="avatarError(this,0)">`;
    }

    function buildTablePhotoCell(p, ini) {
        return `<div class="photo-box">${buildPhotoImg(p, ini, 36)}</div>`;
    }

    /* ── Selection: info panel shows the first row, else the selected one ── */
    let currentData = [];
    let selectedId  = null;
    let isLoading   = true;   // true while waiting for the server with nothing to show yet
    let serverTotal = 0;   // total matches on the server when the list is capped (0 = not capped)

    /* Received-assistance count per person (id → count), loaded from ?counts=1 */
    let benefitCounts = {};
    let countsState   = '…';   // shown in the Overview until the counts arrive ('' = loaded, '—' = could not load)

    function loadBenefitCounts() {
        if (!canEdit) return;
        $.ajax({ url: '?counts=1', dataType: 'json', cache: false })
            .done(function (c) {
                benefitCounts = c || {};
                countsState = '';
                paintCounts();
                refreshInfo();
                if (!isLoading) updateAssistance(currentData);
            })
            .fail(function () {
                if (countsState === '') return;   // keep the counts already loaded
                countsState = '—';
                if (!isLoading) updateAssistance(currentData);
            });
    }

    /* Fill the "Received assistance" column of the rendered rows */
    function paintCounts() {
        if (!canEdit) return;
        $('#hhTable .res-recv').each(function () {
            const n = parseInt(benefitCounts[$(this).data('id')] || 0, 10);
            $(this).text(n).toggleClass('zero', n === 0);
        });
    }

    function refreshInfo() {
        renderInfo(currentData.find(x => String(x.id) === String(selectedId)) || null);
    }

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

    /* Overview: listed residents who received assistance at least once */
    function updateAssistance(rows) {
        $('#statAssist').text(countsState || (rows || []).filter(p => parseInt(benefitCounts[p.id] || 0, 10) > 0).length.toLocaleString('en-US'));
    }

    /* ── Overview: total residents, gender, voting status and assistance of the listed residents ── */
    function updateOverview(rows) {
        let y = 0, n = 0, u = 0, o = 0, male = 0, female = 0;
        (rows || []).forEach(function (p) {
            const sex = String(p.sex ?? '').trim().toUpperCase();
            if (sex === 'MALE') male++;
            else if (sex === 'FEMALE') female++;
            if (p.voter_status === 'Y') y++;
            else if (p.voter_status === 'N') n++;
            else if (p.voter_status === 'U') u++;
            else o++;
        });
        const fmt = v => v.toLocaleString('en-US');
        $('#statResidents').text(fmt((rows || []).length));
        $('#statMale').text(fmt(male));
        $('#statFemale').text(fmt(female));
        updateAssistance(rows);
        $('#statSpg').text(fmt(y));
        $('#statMfa').text(fmt(n));
        $('#statUndecided').text(fmt(u));
        $('#statOther').text(fmt(o));
        $('#statNote').text(serverTotal > 0
            ? 'Showing the first 200 of ' + fmt(serverTotal) + ' matches. Choose a barangay or search to narrow it.'
            : '');
    }

    function renderInfo(p) {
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
            $('#infoName').text(isLoading ? '' : 'No resident selected');
            $('#infoMeta, #infoSub').empty();
            $acts.prop('disabled', true).removeData('id').removeAttr('data-id');
            return;
        }
        // Another resident is shown now (e.g. after a delete): close the menu, so it can't act on the wrong person
        if (String($('#actDots').data('id') ?? '') !== String(p.id)) toggleActions(false);
        $acts.prop('disabled', false).data('id', p.id).attr('data-id', p.id);

        const isHead  = (p.relationship ?? '').toUpperCase() === 'HOUSEHOLD HEAD';
        const age     = (p.age > 0) ? p.age : (calculateAge(p.birthday) ?? '');
        const bdayTxt = formatBirthdate(p.birthday);
        const remarks = (p.remarks ?? '').trim();

        // Birthdate, then a comma and the age (e.g. "Jan 5, 1990, 34")
        const bdayHtml = [bdayTxt, age !== '' ? String(age) : '']
            .filter(Boolean).map(esc).join(' : ') || '—';

        const rows = [
            ['Birthdate', bdayHtml],
            ['Voting Status', voterHtml(p)]
        ];
        if (canEdit) rows.push(['Received assistance', esc(benefitCounts[p.id] || 0)]);
        if (!isHead && p.family_head) rows.splice(0, 0, ['Family head', esc(p.family_head)]);
        if (remarks) rows.push(['Remarks', esc(remarks)]);

        $('#infoPhoto').html(buildPhotoImg(p, getInitials(p), 56)).css('display', 'flex');
        $('#infoName').text(buildName(p));
        $('#infoSub').text(formatAddress(p));
        $('#infoMeta').html(rows.map(r => `<tr><td>${r[0]}</td><td>${r[1]}</td></tr>`).join(''));
    }

    function selectResident(id, fromUser) {
        selectedId = id;
        highlightSelected();
        refreshInfo();
        // Only mobile needs to scroll up: on wider screens the panel is sticky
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

    /* ── Remarks tooltips: ONE delegated tooltip for the whole table ── */
    new bootstrap.Tooltip(document.body, { selector: '#hhTable [data-bs-toggle="tooltip"]' });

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
        language: { emptyTable: '' /* becomes 'No residents found.' when the data has arrived */ },
        drawCallback: function (settings) {
            highlightSelected();
            paintCounts();   // rows render lazily (deferRender), so fill counts on every draw

            // No results: hide "entries per page", "Showing 0 to 0..." and pagination.
            // Only the "No residents found." text stays.
            const empty = settings.fnRecordsDisplay() === 0;
            $(settings.nTableWrapper)
                .find('.dt-length, .dt-info, .dt-paging')
                .css('display', empty ? 'none' : '');
            $('#hhTable .list-head').css('visibility', empty ? 'hidden' : '');
        }
    });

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
                $brgy.val(locationData[mun][0]);   // first barangay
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
        fillBarangays($(this).val(), false);   // manual change: barangay stays "All" (use true to auto-pick first)
        triggerSearch();
    });

    $('#barangayFilter').on('change', triggerSearch);

    // Typing: the list updates at once from what is already loaded,
    // and the server is asked only after a short pause (see runSearch)
    $('#liveSearch').on('input', function () { runSearch(true); });

    /* ── Build list rows (all rows added in ONE batch) ── */
    function rebuildTable(data, keepPage) {
        const wasVisible = $('#hhTable .res-item.selected').length > 0;
        const oldPage    = table.page();
        table.clear();

        // Keep the current selection if it is still listed, otherwise fall back to the first row
        if (!data || !data.some(p => String(p.id) === String(selectedId))) {
            selectedId = (data && data.length) ? data[0].id : null;
        }

        const badges = {
            Y: '<i class="bi bi-check-circle-fill text-success ms-1" title="SPG"></i>',
            N: '<i class="bi bi-x-circle-fill text-danger ms-1" title="MFA"></i>',
            U: '<i class="bi bi-question-circle-fill text-warning ms-1" title="UNDECIDED"></i>'
        };

        // Photo priority: uploaded profile_image (res-img) → voter DB picture →
        // gender placeholder icon → initials as final fallback.
        const rows = (data || []).map(function (p) {
            const age = (p.age > 0) ? p.age : calculateAge(p.birthday);
            const ageCell  = `<div class="res-cell res-age${age === null || age === '' ? ' zero' : ''}">${age === null || age === '' ? '—' : esc(age)}</div>`;
            const recvCell = canEdit
                ? `<div class="res-cell res-recv" data-id="${esc(p.id)}">${esc(benefitCounts[p.id] || 0)}</div>`
                : '';
            return [
                `<div class="res-item" data-id="${p.id}" tabindex="0" role="button">
                    ${buildTablePhotoCell(p, getInitials(p))}
                    <div class="res-name">
                        <span class="name-text">${esc(buildName(p))}</span>${badges[p.voter_status] || ''}${buildRemarksBadge(p)}
                    </div>
                    ${ageCell}${recvCell}
                </div>`
            ];
        });

        table.rows.add(rows);
        table.draw();

        // Keep the page you are on. If the selected row was visible, follow it
        // (an edited name can move it to another page).
        if (keepPage) {
            const at   = wasVisible ? data.findIndex(p => String(p.id) === String(selectedId)) : -1;
            const want = at >= 0 ? Math.floor(at / table.page.len()) : oldPage;
            const page = Math.min(want, table.page.info().pages - 1);
            if (page > 0) table.page(page).draw('page');
        }

        updateOverview(data);
        refreshInfo();
    }

    /* ── Search / fetch ──────────────────────────────────
       Fast path, so the list reacts while you type:
       1. Every server reply is cached (same words + same place = no request).
       2. If the last full (not capped) reply already holds every possible
          match — you only typed more letters — the list is filtered right
          away from it, and the server is asked in the background to confirm.
       3. Only when neither applies does the list wait for the server
          (150 ms after the last key instead of 300 ms).                     */
    let _searchXhr      = null;
    let _searchDebounce = null;
    let _searchSeq      = 0;
    const searchCache   = new Map();   // key → { rows, total }
    let lastBase        = null;        // last uncapped reply: { q, mun, brgy, rows }

    const searchKey = (q, mun, brgy) => q + '\u0001' + mun + '\u0001' + brgy;

    function clearSearchCache() {
        searchCache.clear();
        lastBase = null;
    }

    // Same people AND same details (so an edit is never skipped)
    function sameRows(a, b) {
        return a.length === b.length && JSON.stringify(a) === JSON.stringify(b);
    }

    /* ── Loading icon while the data is on its way ── */
    let _loadingTimer = null;

    function setEmptyText(text) { table.settings()[0].oLanguage.sEmptyTable = text; }

    // Clear the page and show one message in the list (stat = text for the Overview numbers)
    function showMessage(text, stat) {
        setEmptyText(text);
        currentData = [];
        selectedId  = null;
        table.clear().draw();
        renderInfo(null);
        $('#statResidents, #statMale, #statFemale, #statSpg, #statMfa, #statUndecided, #statOther, #statAssist').text(stat);
        $('#statNote').text('');
    }

    // Later searches wait a moment first, so quick answers don't flash the loading icon
    function startLoading() {
        clearTimeout(_loadingTimer);
        _loadingTimer = setTimeout(function () {
            isLoading = true;
            $('#pageCols').addClass('is-loading');
            showMessage('', '…');
        }, 200);
    }

    function stopLoading() {
        clearTimeout(_loadingTimer);
        isLoading = false;
        $('#pageCols').removeClass('is-loading');
        setEmptyText('No residents found.');
    }

    /* Show rows; resetSel = new search (panel jumps to the first row).
       A background confirmation that changes nothing doesn't redraw. */
    function applyResult(raw, total, parsed, resetSel) {
        stopLoading();
        serverTotal = total;
        const rows = applySearchFilter(raw, parsed);
        if (!resetSel && sameRows(rows, currentData)) { updateOverview(currentData); return; }
        currentData = rows;
        if (resetSel) selectedId = null;
        rebuildTable(currentData, !resetSel);
    }

    /* Same name rule as search_api.php, so the instant list equals the server's:
       start of any word in the last / first name, start of the middle name,
       or the exact household id. */
    function serverMatches(p, q) {
        if (!q) return true;
        const last = normalizeText(p.last_name), first = normalizeText(p.first_name);
        return (' ' + last).includes(' ' + q)
            || (' ' + first).includes(' ' + q)
            || normalizeText(p.middle_name).startsWith(q)
            || (/^\d+$/.test(q) && String(p.household_id) === String(parseInt(q, 10)));
    }

    /* Instant answer from memory: 'exact' (cached reply), 'subset' (filtered
       from a broader reply), or null (must wait for the server). */
    function showFromMemory(ctx) {
        const hit = searchCache.get(ctx.key);
        if (hit) { applyResult(hit.rows, hit.total, ctx.parsed, true); return 'exact'; }

        if (lastBase && lastBase.mun === ctx.mun && lastBase.brgy === ctx.brgy &&
            ctx.parsed.serverQ.includes(lastBase.q)) {
            applyResult(lastBase.rows.filter(p => serverMatches(p, ctx.parsed.serverQ)), 0, ctx.parsed, true);
            return 'subset';
        }
        return null;
    }

    function fetchSearch(ctx, shownAlready) {
        if (_searchXhr && _searchXhr.readyState !== 4) _searchXhr.abort();
        const seq = ++_searchSeq;
        if (!shownAlready) startLoading();

        _searchXhr = $.ajax({
            url: '../residents/search_api.php',
            type: 'GET',
            dataType: 'json',
            cache: false,
            data: { q: ctx.parsed.serverQ, municipality: ctx.mun, barangay: ctx.brgy, all: 1 },   // all=1: every match, no 200 limit
            success: function (data, status, xhr) {
                // X-Total-Count is sent only when the list was capped (not with all=1)
                const total = parseInt(xhr.getResponseHeader('X-Total-Count') || '0', 10) || 0;
                const raw   = Array.isArray(data) ? data : [];

                if (searchCache.size > 60) searchCache.delete(searchCache.keys().next().value);
                searchCache.set(ctx.key, { rows: raw, total: total });
                // Keep the full list of this place once loaded, so every search is instant
                const haveFull = lastBase && lastBase.q === '' && lastBase.mun === ctx.mun && lastBase.brgy === ctx.brgy;
                if (total === 0 && !(haveFull && ctx.parsed.serverQ)) lastBase = { q: ctx.parsed.serverQ, mun: ctx.mun, brgy: ctx.brgy, rows: raw };

                if (seq !== _searchSeq) return;   // a newer search is already showing
                applyResult(raw, total, ctx.parsed, !shownAlready);
            },
            error: function (xhr, status) {
                if (status === 'abort') return; // expected, not a real error
                console.error('AJAX ERROR:', xhr.responseText);
                if (shownAlready) return;       // the list on screen is still usable
                stopLoading();
                showMessage(xhr.status === 401
                    ? 'Your session has ended. Please log in again.'
                    : 'Could not load the residents. Please refresh the page.', '—');
            }
        });
    }

    function runSearch(fromTyping) {
        clearTimeout(_searchDebounce);
        const parsed = parseSearchQuery($('#liveSearch').val());
        const mun    = $('#municipalityFilter').val() || '';
        const brgy   = $('#barangayFilter').val() || '';
        const ctx    = { parsed, mun, brgy, key: searchKey(parsed.serverQ, mun, brgy) };

        const shown = showFromMemory(ctx);
        if (shown === 'exact') {
            if (_searchXhr && _searchXhr.readyState !== 4) _searchXhr.abort();
            ++_searchSeq;                  // drop any reply still on its way
            return;
        }
        if (fromTyping) {
            _searchDebounce = setTimeout(() => fetchSearch(ctx, !!shown), shown ? 300 : 150);
        } else {
            fetchSearch(ctx, !!shown);
        }
    }

    /* Show edits without refreshing the page: forget the saved replies (they hold
       the old details) and fetch the current list again in the background.
       Page, search, filters and selection are kept. */
    function refreshAfterEdit() {
        clearTimeout(_searchDebounce);
        clearSearchCache();
        const parsed = parseSearchQuery($('#liveSearch').val());
        const mun    = $('#municipalityFilter').val() || '';
        const brgy   = $('#barangayFilter').val() || '';
        fetchSearch({ parsed, mun, brgy, key: searchKey(parsed.serverQ, mun, brgy) }, currentData.length > 0);
    }

    // Filters, Reset and the first load ask right away
    function triggerSearch() { runSearch(false); }

    /* ── Modal helpers ───────────────────────────────── */
    $(document).on('hidden.bs.modal', '.modal', function () {
        $('.modal-backdrop').remove();
        $('body').removeClass('modal-open').css({ overflow: '', 'padding-right': '' });
    });

    // After the Received modal closes, refresh the "Received assistance" count
    $(document).on('hidden.bs.modal', '#receivedModal', loadBenefitCounts);

    // The View window may have changed something: fetch again quietly
    $(document).on('hidden.bs.modal', '#viewModal', refreshAfterEdit);

    /* MCL loader markup: the logo with the bar running around it.
       MCL_LOADER_SVG comes from navbar.php; falls back to a plain spinner. */
    window.mclLoaderHtml = function () {
        const svg = (typeof MCL_LOADER_SVG !== 'undefined')
            ? MCL_LOADER_SVG
            : '<div class="spinner-border text-light"></div>';
        return '<div class="d-flex justify-content-center align-items-center mcl-loader" style="height:260px;background:transparent;">' + svg + '</div>';
    };

    window.openInModal = function (url, modalId, contentId) {
        const $content = $(contentId);
        $content.html(mclLoaderHtml());   // MCL logo with the loading bar (from navbar.php)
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
        openModal('viewModal', '#viewContent', '../residents/view_res.php?id=' + $(this).data('id'));
    });

    $(document).on('click', '.receivedBtn', function () {
        openModal('receivedModal', '#receivedContent', '../assistance/received.php?id=' + $(this).data('id'));
    });

    /* ── Delete with Admin Password ──────────────────── */
    $(document).on('click', '.deleteBtn', function () {
        const id      = $(this).data('id');
        const name    = $(this).data('name')    || '—';
        const address = $(this).data('address') || '—';
        const age     = $(this).data('age');

        const infoLine = [age ? 'Age: ' + age : '', address]
            .filter(Boolean).join(' &nbsp;·&nbsp; ');

        Swal.fire({
            title: 'Admin Verification',
            html: `
                <div class="text-start">
                    <p class="mb-1 text-muted small">You are about to delete:</p>
                    <p class="fw-bold fs-6 mb-1">${esc(name)}</p>
                    <p class="text-muted small mb-3">${infoLine}</p>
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
                    data: { id: id, admin_password: password }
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

            // Remove from cached data and rebuild the list
            clearSearchCache();   // saved search replies still hold the deleted person
            currentData = currentData.filter(p => p.id != id);
            rebuildTable(currentData, true);

            SpAlert.success('Deleted!', res.message || 'Resident deleted successfully.', 'circle');
        });
    });

    /* Edit window preview: uploaded photo (res-img) → voter photo → gender placeholder.
       A photo that fails to load moves on to the next one. */
    function showEditPreview(p) {
        const queue = getAvatarSources(p);
        queue.push('/assets/icon/' + (p.sex === 'FEMALE' ? 'female' : 'male') + '.png');
        const $preview = $('#editPhotoPreview').off('error').on('error', function () {
            if (queue.length) $(this).attr('src', queue.shift());
            else $(this).off('error');
        });
        $preview.attr('src', queue.shift());
    }

    /* ── Edit Photo / Birthday / ID Type / ID Number / Remarks ── */
    $(document).on('click', '.editPhotoBtn', function () {
        const id = $(this).data('id');
        const p  = currentData.find(x => x.id == id);
        if (!p) return;

        $('#editPersonId').val(id);

        // Birthday → YYYY-MM-DD for <input type="date">; blank if missing or invalid
        let bday = '';
        if (p.birthday && p.birthday !== '0000-00-00') {
            const datePart = String(p.birthday).split(' ')[0].split('T')[0];
            if (datePart.includes('-')) {
                bday = datePart;
            } else if (datePart.includes('/')) {
                const [m, d, y] = datePart.split('/');
                bday = `${y}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
            }
        }

        $('#editBirthday').val(bday);
        $('#editIdType').val((p.id_type ?? '').toString().trim());
        $('#editResId').val(((p.res_id || p.id_number) ?? '').toString().trim());
        $('#editRemarks').val((p.remarks ?? '').toString().trim());

        // Always load the latest remarks straight from the database
        $.getJSON('../residents/get_remarks.php', { id: id }, function (res) {
            if (res && res.success) $('#editRemarks').val(res.remarks || '');
        });

        showEditPreview(p);
        $('#editPhotoFile').val('');
        // Delete button only appears when an uploaded photo exists
        $('#deletePhotoBtn').toggle(!!(p.profile_image || '').toString().trim());

        bootstrap.Modal.getOrCreateInstance(document.getElementById('editPhotoModal')).show();
    });

    // Live preview of newly selected file
    $(document).on('change', '#editPhotoFile', function () {
        const file = this.files[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = e => $('#editPhotoPreview').attr('src', e.target.result);
        reader.readAsDataURL(file);
    });

    $('#saveEditPhotoBtn').on('click', function () {
        if (!$('#editBirthday').val()) {
            SpAlert.error('Birthday is required', 'Please pick a birthday before saving.', 'failed');
            return;
        }
        const $btn = $(this).prop('disabled', true);
        const formData = new FormData(document.getElementById('editPhotoForm'));

        $.ajax({
            url: '../residents/update_photo_birthday.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json'
        }).done(function (res) {
            if (!res.success) {
                SpAlert.error('Update failed', res.message || 'Please try again.', 'failed');
                return;
            }

            // Update cached row data + re-render (selection is kept)
            const idx = currentData.findIndex(x => x.id == res.data.id);
            if (idx !== -1) {
                currentData[idx].birthday      = res.data.birthday;
                currentData[idx].profile_image = res.data.profile_image;
                currentData[idx].age           = res.data.age;
                currentData[idx].remarks       = res.data.remarks;
                currentData[idx].id_type       = res.data.id_type;
                currentData[idx].res_id        = res.data.res_id;
                if ('id_number' in currentData[idx]) currentData[idx].id_number = res.data.res_id;
            }
            photoStamp[res.data.id] = Date.now();   // show a replaced photo at once
            rebuildTable(currentData, true);
            refreshAfterEdit();

            const modalEl = document.getElementById('editPhotoModal');
            $(modalEl).one('hidden.bs.modal', function () {
                SpAlert.success('Updated!', 'The record was saved successfully.', 'saved');
            });
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        }).fail(function (xhr, status) {
            // Real reason from the server when there is one
            const msg = (xhr.responseJSON && xhr.responseJSON.message)
                || (xhr.status === 0 ? 'Could not reach the server. Check your connection.' : '')
                || ('Server returned an unexpected response (HTTP ' + xhr.status + ').');
            console.error('Update failed:', status, xhr.status, xhr.responseText);
            SpAlert.error(xhr.status === 0 ? 'Network error' : 'Update failed', msg, xhr.status === 0 ? 'network' : 'failed');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    /* ── Delete uploaded photo ───────────────────────── */
    $('#deletePhotoBtn').on('click', function () {
        const id = $('#editPersonId').val();
        const p  = currentData.find(x => x.id == id);
        if (!id || !p) return;

        SpAlert.warning('Delete this photo?', 'The uploaded photo will be permanently removed.', 'photo', {
            showCancelButton: true,
            confirmButtonText: 'Delete',
            reverseButtons: true
        }).then(function (result) {
            if (!result.isConfirmed) return;

            const $btn = $('#deletePhotoBtn').prop('disabled', true);

            $.ajax({
                url: '../residents/delete_photo.php',
                type: 'POST',
                dataType: 'json',
                data: { person_id: id }
            }).done(function (res) {
                if (!res.ok) {
                    SpAlert.error('Could not delete', res.msg || 'Please try again.', 'failed');
                    return;
                }

                // Update cached data + re-render list
                p.profile_image = '';
                rebuildTable(currentData, true);
                refreshAfterEdit();

                // Update preview: voter photo if there is one, otherwise placeholder
                showEditPreview(p);
                $('#editPhotoFile').val('');
                $btn.hide();

                SpAlert.success('Photo deleted', '', 'square', { timer: 1300, showConfirmButton: false });
            }).fail(function (xhr) {
                SpAlert.error('Request failed',
                    (xhr.responseJSON && xhr.responseJSON.msg) || 'Network error. Please try again.', 'network');
            }).always(function () {
                $btn.prop('disabled', false);
            });
        });
    });

    /* ── QR / ID Form ────────────────────────────────────
       Button → list to pick from: QR Codes or ID Form (encoder/admin).
       Viewers have no form, so they go straight to the QR codes.       */
    const qrCache   = {};
    const qrScratch = document.createElement('div');
    function qrDataUrl(text, size) {
        size = size || 240;
        const key = String(text);
        if (qrCache[key]) return qrCache[key];
        if (typeof QRCode === 'undefined') return null;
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

    const idNumberOf = p => String((p.res_id || p.id_number) ?? '').trim();
    const idTypeOf   = p => String(p.id_type ?? '').trim();

    function popupHead(title) {
        return '<div class="idform-heading">' + esc(title) + '</div>' +
               '<button type="button" class="idform-close-x" aria-label="Close"><i class="bi bi-x-lg"></i></button>';
    }
    function bindClose() {
        const x = document.querySelector('.idform-close-x');
        if (x) x.addEventListener('click', () => Swal.close());
        // SweetAlert focuses the first button (the X) on open; keep the focus on the popup
        // itself, so the X doesn't look selected
        const popup = Swal.getPopup();
        if (popup) popup.focus();
    }

    // Step 1: pick QR Codes or ID Form
    function showQrChooser(p) {
        const has = idNumberOf(p) !== '' || idTypeOf(p) !== '';
        Swal.fire({
            customClass: { popup: 'idform-popup' },
            title: '',
            html: popupHead(buildName(p)) +
                '<div class="pick-list">' +
                    '<button type="button" class="pick-item" data-pick="qr">' +
                        '<i class="bi bi-qr-code lead-ic"></i>' +
                        '<span>QR Codes<small>ID QR and Person QR</small></span>' +
                    '</button>' +
                    '<button type="button" class="pick-item" data-pick="form">' +
                        '<i class="bi bi-person-vcard lead-ic"></i>' +
                        '<span>' + (has ? 'Edit ID' : 'Add ID') + '<small>ID type and ID number</small></span>' +
                    '</button>' +
                '</div>',
            showConfirmButton: false,
            showCancelButton: false,
            didOpen: function () {
                bindClose();
                document.querySelectorAll('.pick-item').forEach(function (b) {
                    b.addEventListener('click', function () {
                        if (b.dataset.pick === 'qr') showQrCodes(p);
                        else showIdForm(p);
                    });
                });
            }
        });
    }

    // QR Codes: ID QR (if there is an ID number) + Person QR
    function showQrCodes(p) {
        const res   = idNumberOf(p);
        const type  = idTypeOf(p) || 'ID';
        const idUrl = res ? qrDataUrl(res) : null;
        const pUrl  = qrDataUrl(p.id);
        const fail  = '<div class="qr-empty">Failed to generate the QR code.</div>';

        const html =
            '<div class="qr-pop-grid">' +
                '<div class="qr-pop-item">' +
                    '<div class="qr-label">' + esc(res ? type + ' QR' : 'ID QR') + '</div>' +
                    (res ? (idUrl ? '<img src="' + idUrl + '" alt="ID QR">' : fail) +
                           '<div class="qr-value">' + esc(res) + '</div>'
                         : '<div class="qr-empty">No ID number yet.</div>') +
                '</div>' +
                '<div class="qr-pop-item">' +
                    '<div class="qr-label">Person QR</div>' +
                    (pUrl ? '<img src="' + pUrl + '" alt="Person QR">' : fail) +
                    '<div class="qr-value">' + esc(p.id) + '</div>' +
                '</div>' +
            '</div>';

        Swal.fire({
            customClass: { popup: 'idform-popup qr-popup' },
            title: '',
            html: popupHead(buildName(p)) + html,
            showConfirmButton: false,
            showCancelButton: false,
            didOpen: bindClose
        });
    }

    // ID Form: same Add / Edit ID form as the QR page
    function showIdForm(p) {
        if (!canEdit) return;
        const currentVal  = idNumberOf(p);
        const currentType = idTypeOf(p);
        const isEdit      = (currentVal !== '' || currentType !== '');

        Swal.fire({
            customClass: { popup: 'idform-popup' },
            title: '',
            html: popupHead(isEdit ? 'Edit ID' : 'Add ID') +
                '<div class="idform-body">' +
                    '<label class="idform-field-label">ID Type</label>' +
                    '<input id="swalIdType" class="idform-field-input" placeholder="e.g. National ID, Voter\'s ID, PhilHealth" value="' + esc(currentType) + '">' +
                    '<label class="idform-field-label">ID Number</label>' +
                    '<input id="swalIdValue" class="idform-field-input" placeholder="Enter ID number" value="' + esc(currentVal) + '">' +
                    '<div class="idform-save-wrap">' +
                        '<button type="button" id="idformSave" class="idform-save-btn">Save</button>' +
                    '</div>' +
                '</div>',
            showConfirmButton: false,
            showCancelButton: false,
            focusConfirm: false,
            didOpen: function () {
                bindClose();
                const saveButton = document.getElementById('idformSave');
                if (!saveButton) return;

                saveButton.addEventListener('click', function () {
                    const idType  = document.getElementById('swalIdType').value.trim();
                    const idValue = document.getElementById('swalIdValue').value.trim();

                    if (!isEdit) {
                        if (!idType)  { Swal.showValidationMessage('ID Type cannot be empty.'); return; }
                        if (!idValue) { Swal.showValidationMessage('ID Number cannot be empty.'); return; }
                    }

                    saveButton.disabled = true;
                    $.ajax({
                        url: '/backend/residents/id_save.php',
                        type: 'POST',
                        dataType: 'json',
                        data: { id: p.id, res_id: idValue, id_type: idType }
                    }).done(function (res) {
                        if (!res || !res.success) {
                            Swal.showValidationMessage((res && res.message) || 'Failed to save the ID.');
                            return;
                        }
                        // Update the row's data, then re-render (selection is kept)
                        p.id_type = idType;
                        p.res_id  = idValue;
                        if ('id_number' in p) p.id_number = idValue;
                        rebuildTable(currentData, true);
                        refreshAfterEdit();
                        Swal.close();
                    }).fail(function () {
                        Swal.showValidationMessage('Network error while saving the ID.');
                    }).always(function () {
                        saveButton.disabled = false;
                    });
                });
            }
        });
    }

    $(document).on('click', '.qrBtn', function () {
        const id = $(this).data('id');
        const p  = currentData.find(x => String(x.id) === String(id));
        if (!p) return;
        if (canEdit) showQrChooser(p);
        else showQrCodes(p);
    });

    /* ── Reset (back to Municipality = All, Barangay = All, empty search) ── */
    function resetFilters() {
        $('#liveSearch').val('');
        setDefaultLocation();
        triggerSearch();
    }

    $('#resetBtn').on('click', resetFilters);

    /* ── Init ────────────────────────────────────────── */
    triggerSearch();       // first load (doesn't wait for the municipality file)
    loadBenefitCounts();
});

function buildRemarksBadge(p) {
    const remarks = (p.remarks ?? '').trim();
    if (!remarks) return '';
    const safeRemarks = remarks.replace(/"/g, '&quot;');
    return `<i class="bi bi-chat-square-text-fill text-secondary ms-1 remarks-icon"
                data-bs-toggle="tooltip"
                data-bs-placement="top"
                data-bs-custom-class="remarks-tooltip"
                title="${safeRemarks}"
                style="cursor:help;"></i>`;
}
</script>
</body>
</html>