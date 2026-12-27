<?php

    require_once __DIR__ . '/config.php';
    $db  = getDB();
    $pdo = $db;

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $username   = $_SESSION['username']        ?? 'Guest';
    $role       = $_SESSION['role']            ?? 'viewer';
    $firstName  = trim($_SESSION['first_name'] ?? '');
    $lastName   = trim($_SESSION['last_name']  ?? '');

    $userImage   = $_SESSION['profile_image'] ?? '';
    $cleanImage  = !empty($userImage) ? ltrim($userImage, '/') : '';
    $imgSrc = '/assets/account-img/' . $cleanImage;

    $displayName = trim($firstName . ' ' . $lastName);
    if ($displayName === '') $displayName = $username;  

    if ($firstName !== '' && $lastName !== '') {
        $initials = strtoupper($firstName[0] . $lastName[0]);
    } else {
        $initials = strtoupper(substr($displayName, 0, 2));
    }

    $roleLabel = match ($role) {
        'admin'   => 'Administrator',
        'encoder' => 'Encoder',
        'viewer'  => 'Viewer',
        default   => ucfirst($role),
    };

    $pdo->exec("SET time_zone = '+08:00'");
    $cutoff = date('Y-m-d H:i:s', strtotime('-30 minutes'));
    $onlineUsers = [];

  // Name and image come from the users table
  $profileStmt = $pdo->prepare("
      SELECT first_name, last_name, username, profile_image
      FROM users
      WHERE id = ?
      LIMIT 1
  ");
  $profileStmt->execute([$_SESSION['user_id'] ?? 0]);
  $profileRow = $profileStmt->fetch(PDO::FETCH_ASSOC) ?: [];

  $myDeviceName = trim(($profileRow['first_name'] ?? '') . ' ' . ($profileRow['last_name'] ?? ''));
  if ($myDeviceName === '') $myDeviceName = $profileRow['username'] ?? $displayName;
  $myImage = $profileRow['profile_image'] ?? '';
  // Main session = this row's device_key literally ends in "-01" (same
  // convention as login_process.php / key_login.php). Anything else is a
  // clone, and only a main-session admin gets to see roles in the online
  // users list.
    $isCloneSession = false;

    $deviceInitials = mb_strtoupper(implode('', array_map(
        fn($p) => mb_substr($p, 0, 1),
        array_slice(array_values(array_filter(preg_split('/[\s·]+/u', $myDeviceName))), 0, 2)
    ))) ?: '??';

    $cleanImage = !empty($myImage) ? ltrim($myImage, '/') : '';
    $imgSrc     = $cleanImage ? '/assets/account-img/' . $cleanImage : '';

    // ── Refresh this session's own last_seen immediately on page load ──
    // Without this, a reload's server-rendered online count (below) can
    // undercount yourself if you'd been idle since the last keep_alive.php
    // ping (every 20s) — the count query runs before that next ping ever
    // fires, so your own row can briefly fall outside the 30-min cutoff
    // or just look stale. Doing it here means the very FIRST paint of the
    // page (server-rendered, no JS fetch delay) already shows the correct
    // up-to-date online count instead of waiting on the client-side fetch.

    $onlineUsers = [];

    $pageLabels = [
        'index.php'              => 'Dashboard',
        'residents.php'          => 'Residents',
        'households.php'         => 'Household',
        'mapping.php'            => 'Mapping',
        'map_editor.php'         => 'Map Editor',
        'import_csv.php'         => 'Upload File',
        'staff_performance.php'  => 'Staff Performance',
        'data_management.php'    => 'Data Management',
        'edit_res.php'           => 'Edit Records',
        'report.php'             => 'Generate Report',
        'website_content.php'    => 'Website Content',
    ];
    // Loader: the MCL CARES logo with a loading bar running around its outline.
    // The path is the logo's outer edge, traced from /assets/logo/mcl-cares-lg.png (2048x1638).
    $mclLoaderSvg = '<svg class="mcl-svg" viewBox="-5 159 2076 1314" role="img" aria-label="Loading"><path class="mcl-track" d="M2040 695 L2030 671 L2010 654 L1980 648 L1960 650 L1939 657 L1934 654 L1935 601 L1932 573 L1921 527 L1908 494 L1894 468 L1869 434 L1840 405 L1811 383 L1763 359 L1703 344 L1653 341 L1582 349 L1576 345 L1539 293 L1504 257 L1478 236 L1449 218 L1410 201 L1369 191 L1307 189 L1284 192 L1240 204 L1200 223 L1161 251 L1128 284 L1101 320 L1086 348 L1066 404 L1056 456 L1053 463 L1047 466 L999 459 L952 459 L901 466 L859 478 L833 489 L806 504 L767 533 L760 531 L750 513 L715 479 L703 472 L684 468 L482 470 L466 477 L456 486 L432 536 L427 534 L416 512 L383 480 L358 469 L160 468 L131 477 L116 493 L109 515 L30 1019 L25 1070 L32 1090 L50 1110 L75 1132 L95 1139 L219 1140 L239 1136 L259 1121 L266 1119 L286 1134 L302 1139 L416 1140 L436 1136 L457 1120 L465 1119 L492 1137 L539 1141 L542 1147 L527 1170 L515 1199 L506 1243 L507 1289 L518 1333 L541 1375 L567 1403 L605 1427 L642 1438 L670 1442 L710 1441 L748 1433 L774 1423 L808 1439 L844 1441 L866 1435 L880 1427 L896 1411 L912 1385 L926 1382 L936 1389 L950 1412 L970 1430 L988 1438 L1009 1442 L1028 1441 L1051 1435 L1084 1442 L1117 1438 L1144 1424 L1168 1399 L1174 1401 L1194 1423 L1207 1432 L1244 1442 L1273 1439 L1292 1432 L1329 1438 L1482 1438 L1504 1434 L1526 1424 L1595 1441 L1635 1442 L1658 1439 L1695 1429 L1719 1417 L1751 1389 L1765 1369 L1778 1331 L1780 1298 L1773 1265 L1761 1241 L1769 1204 L1764 1159 L1898 1033 L1918 1010 L1936 983 L1967 918 L2036 730 L2040 714Z"/><image href="/assets/logo/mcl-cares-lg.png" x="0" y="0" width="2048" height="1638"/><path class="mcl-snake" pathLength="1000" d="M2040 695 L2030 671 L2010 654 L1980 648 L1960 650 L1939 657 L1934 654 L1935 601 L1932 573 L1921 527 L1908 494 L1894 468 L1869 434 L1840 405 L1811 383 L1763 359 L1703 344 L1653 341 L1582 349 L1576 345 L1539 293 L1504 257 L1478 236 L1449 218 L1410 201 L1369 191 L1307 189 L1284 192 L1240 204 L1200 223 L1161 251 L1128 284 L1101 320 L1086 348 L1066 404 L1056 456 L1053 463 L1047 466 L999 459 L952 459 L901 466 L859 478 L833 489 L806 504 L767 533 L760 531 L750 513 L715 479 L703 472 L684 468 L482 470 L466 477 L456 486 L432 536 L427 534 L416 512 L383 480 L358 469 L160 468 L131 477 L116 493 L109 515 L30 1019 L25 1070 L32 1090 L50 1110 L75 1132 L95 1139 L219 1140 L239 1136 L259 1121 L266 1119 L286 1134 L302 1139 L416 1140 L436 1136 L457 1120 L465 1119 L492 1137 L539 1141 L542 1147 L527 1170 L515 1199 L506 1243 L507 1289 L518 1333 L541 1375 L567 1403 L605 1427 L642 1438 L670 1442 L710 1441 L748 1433 L774 1423 L808 1439 L844 1441 L866 1435 L880 1427 L896 1411 L912 1385 L926 1382 L936 1389 L950 1412 L970 1430 L988 1438 L1009 1442 L1028 1441 L1051 1435 L1084 1442 L1117 1438 L1144 1424 L1168 1399 L1174 1401 L1194 1423 L1207 1432 L1244 1442 L1273 1439 L1292 1432 L1329 1438 L1482 1438 L1504 1434 L1526 1424 L1595 1441 L1635 1442 L1658 1439 L1695 1429 L1719 1417 L1751 1389 L1765 1369 L1778 1331 L1780 1298 L1773 1265 L1761 1241 L1769 1204 L1764 1159 L1898 1033 L1918 1010 L1936 983 L1967 918 L2036 730 L2040 714Z"/></svg>';

    $page = basename($_SERVER['PHP_SELF']);
    $pageTitle = $pageLabels[$page] ?? 'Eastern Samar Household';
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/buttons/3.0.2/css/buttons.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

<style>
/* ===== Design tokens ===== */
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7; --dark:#2c3338; --dark-line:#3c434a; --err:#ff5a4f;
    --display:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --serif:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --font:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --bs-primary:#2631fd; --bs-primary-rgb:38,49,253; --bs-link-color:#2631fd; --bs-link-hover-color:#1e1e1e;
    --bs-body-font-family:'Inter',-apple-system,'Segoe UI',Arial,sans-serif;
    --bs-body-color:#1e1e1e; --bs-border-color:#dcdcde;
    --bs-border-radius:2px; --bs-border-radius-sm:2px; --bs-border-radius-lg:2px; --bs-border-radius-xl:2px; --bs-border-radius-xxl:2px;
}
* { box-sizing: border-box; }

html, body { height: 100%; margin: 0; padding: 0; font-family: var(--font); font-size: .92rem; -webkit-font-smoothing: antialiased; }

/* Inter everywhere (modals, tables, forms, DataTables, SweetAlert) */
button, input, select, textarea, table,
.modal-content, .dropdown-menu, .list-group-item, .badge,
.dt-container, .dt-container input, .dt-container select,
.swal2-html-container, .swal2-input {
    font-family: var(--font);
}

/* No monospace anywhere */
code, kbd, pre, samp, .font-monospace, .notif-ip {
    font-family: var(--font) !important;
}

.layout { display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
.main   { flex: 1; min-width: 0; display: flex; flex-direction: column; overflow: hidden; transition: margin-left 0.25s ease; }
.main-content { flex: 1; overflow-y: auto; overflow-x: hidden; transition: margin-left .2s ease; margin-top: 1rem;}

/* ===== Bootstrap flattening (square, 1px lines, no shadows) ===== */
.btn { font-family: var(--font); font-weight: 600; border-radius: 2px; box-shadow: none !important; }
.btn-primary { --bs-btn-bg:#2631fd; --bs-btn-border-color:#2631fd; --bs-btn-hover-bg:#1e1e1e; --bs-btn-hover-border-color:#1e1e1e; --bs-btn-active-bg:#1e1e1e; --bs-btn-active-border-color:#1e1e1e; --bs-btn-disabled-bg:#2631fd; --bs-btn-disabled-border-color:#2631fd; }
.btn-outline-primary { --bs-btn-color:#2631fd; --bs-btn-border-color:#2631fd; --bs-btn-hover-bg:#2631fd; --bs-btn-hover-border-color:#2631fd; --bs-btn-active-bg:#2631fd; --bs-btn-active-border-color:#2631fd; --bs-btn-disabled-color:#2631fd; --bs-btn-disabled-border-color:#2631fd; }
.btn-danger { --bs-btn-bg:#f11616; --bs-btn-border-color:#f11616; --bs-btn-hover-bg:#1e1e1e; --bs-btn-hover-border-color:#1e1e1e; --bs-btn-active-bg:#1e1e1e; --bs-btn-active-border-color:#1e1e1e; }
.form-control, .form-select { border-radius: 0; border-color: rgba(17,17,17,.55); }
.form-control:focus, .form-select:focus { border-color: var(--ink); box-shadow: 0 0 0 1px var(--ink); }
.form-check-input:checked { background-color: var(--blue); border-color: var(--blue); }
.form-check-input:focus { border-color: var(--ink); box-shadow: 0 0 0 1px var(--ink); }
.card, .dropdown-menu, .list-group-item, .alert, .badge:not(.rounded-pill) { border-radius: 0; }
.card { border-color: var(--line); box-shadow: none; }
.page-link { border-radius: 0 !important; color: var(--blue); }
.page-item.active .page-link { background-color: var(--blue); border-color: var(--blue); }
.table > :not(caption) > * > * { box-shadow: none; }

/* ===== Wrap + header ===== */
.wrap { width: 100%; max-width: 1180px; margin: 0 auto; padding: 0 24px; }
.app-header { flex-shrink: 0; position: relative; z-index: 200; }
.topbar .wrap, .subbar .wrap { display: flex; align-items: center; gap: 24px; height: 100%; }
.nav-brand { display: inline-flex; align-items: center; gap: 10px; color: #fff; text-decoration: none; white-space: nowrap; }
.nav-brand:hover { color: #fff; }
.nav-brand img { height: 36px; width: auto; display: block; filter: drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff); }

/* Dark sub-bar holds the nav list */
.subbar { background:var(--dark); height:48px; border-top:0; display:flex; }
.subbar .wrap { gap:0; align-items:stretch; height:100%; overflow-x:auto; overflow-y:hidden; scrollbar-width:none; }
.subbar .wrap::-webkit-scrollbar { display:none; }
.subbar .nav-item { display:flex; align-items:center; align-self:stretch; height:auto; margin:0; padding:0 14px; color: #aeb6c2; font-family:var(--font); font-size:.85rem; font-weight:500; line-height:1; text-decoration:none; white-space:nowrap; cursor:pointer; flex-shrink:0; transition:background .12s,color .12s; }
.subbar .nav-item:hover { background:rgba(255,255,255,.08); text-decoration:none; color:#fff; }
.subbar .nav-item.active { background:var(--blue); text-decoration:none; color:#fff; }

/* ===== Top bar ===== */
.topbar { height: 56px; background: var(--red); color: #fff; flex-shrink: 0; position: relative; }
.page-title { font-family: var(--display); font-size: 1.25rem; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; color: #fff; margin: 0; line-height: 1; white-space: nowrap; }
.topbar-right { display: flex; align-items: center; gap: 6px; margin-left: auto; border: 1px solid transparent; border-radius: 18px; padding: 2px; transition: border-color .15s ease; }
.topbar-right > .tb-icon,
.topbar-right > .avatar-btn { flex: 0 0 32px; width: 32px; height: 32px; }
.topbar-right:hover { border-color: rgba(255,255,255,.5); }
.topbar-right > * { display: inline-flex; align-items: center; justify-content: center; vertical-align: middle; line-height: 1; }

.tb-icon i,
.avatar-btn i { line-height: 1; vertical-align: middle; }
.al-online-count { width: auto; min-width: 32px; padding: 0 10px; line-height: 1; }

.tb-icon { width: 32px; height: 32px; color: #fff; border: 1px solid transparent; background: none; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 17px; cursor: pointer; transition: background .12s, color .12s, border-color .12s; position: relative; text-decoration: none; }
.tb-icon:hover { background: rgba(255,255,255,.2); color: #fff; }
.tb-icon.danger:hover { background: #fff; color: var(--red); }
.tb-icon.active { background: rgba(255,255,255,.25); color: #fff; border-radius: 50%; }

/* AI button on hover: purple background, a light running around the border, twinkling stars */
#aiBtn { isolation: isolate; }
#aiBtn::before, #aiBtn::after { content: ''; position: absolute; border-radius: 50%; opacity: 0; transition: opacity .25s ease; pointer-events: none; }
#aiBtn::before { inset: -2px; z-index: -2; background: conic-gradient(#6f42c1 0 25%, #fff 45%, #7ee7ff 55%, #6f42c1 75%); }
#aiBtn::after  { inset: 1px; z-index: -1; background: #6f42c1; }
#aiBtn:hover, #aiBtn:focus-visible { background: transparent; outline: none; }
#aiBtn:hover::before, #aiBtn:hover::after,
#aiBtn:focus-visible::before, #aiBtn:focus-visible::after { opacity: 1; }
#aiBtn:hover::before, #aiBtn:focus-visible::before { animation: aiSpin 1.4s linear infinite; }
#aiBtn:hover i, #aiBtn:focus-visible i { animation: aiTwinkle 1.4s ease-in-out infinite; }
@keyframes aiSpin { to { transform: rotate(360deg); } }
@keyframes aiTwinkle { 0%, 100% { transform: scale(1) rotate(0); } 50% { transform: scale(1.18) rotate(12deg); } }
@media (prefers-reduced-motion: reduce) { #aiBtn::before, #aiBtn i { animation: none !important; } }

.al-online-count { display: inline-flex; align-items: center; gap: 5px; height: 32px; width: 32px; border: 1px solid var(--line); padding: 0 12px; background: #fff; color: var(--ink); border-radius: 999px; font-size: 1rem; font-weight: 700; cursor: pointer; transition: background .12s, color .12s, border-color .12s; white-space: nowrap; position: relative; }
.al-online-count::before { content: ""; width: 10px; height: 10px; position: absolute; top: 0; right: 0; border-radius: 50%; background: #00ca72; }
.al-online-count:hover { background: #00ca72; color: #fff; border-color: #00ca72; }
.al-online-count:hover::before { background: #fff; }

.avatar-btn { width: 32px; height: 32px; border-radius: 50%; background: transparent; color: #fff; display: flex; align-items: center; justify-content: center; font-family: var(--font); font-size: 11px; font-weight: 700; cursor: pointer; border: 1px solid transparent; overflow: hidden; transition: opacity .15s; flex-shrink: 0; padding: 0; line-height: 1; }
.avatar-btn:hover { background: rgba(255,255,255,.2); }
.avatar-btn img { width: 32px; height: 32px; object-fit: cover; border-radius: 50%; display: block; flex-shrink: 0; }

.tb-divider { width: 1px; height: 20px; background: rgba(255,255,255,.4); margin: 0 2px; }

/* Dropdown modals sit under the icons, aligned to the wrap's right edge */
#profileDialog, #onlineUsersDialog, #notifDialog, #aiDialog { top: 56px !important; right: max(10px, calc((100vw - 1180px) / 2 + 24px)) !important; }

/* ===== AI assistant modal ===== */
#aiModal { background-color: #00000066 !important; }
#aiModal ~ .modal-backdrop { display: none !important; }
/* Size: phone = full width, tablet / iPad = 90%, laptop and up = 60% (700-960px). Height follows the screen. */
#aiDialog { position: fixed; margin: 0; width: calc(100vw - 20px); max-width: none; }
@media (min-width: 600px)  { #aiDialog { width: 90vw; right: 5vw !important; } }
@media (min-width: 1200px) { #aiDialog { width: clamp(700px, 60vw, 960px); right: max(10px, calc((100vw - 1180px) / 2 + 24px)) !important; } }
.ai-body { height: min(680px, calc(100vh - 190px)); height: min(680px, calc(100dvh - 190px)); overflow-y: auto; padding: 12px; background: #fff; display: flex; flex-direction: column; gap: 8px; }
.ai-msg { max-width: 88%; padding: 8px 10px; font-size: .82rem; line-height: 1.45; white-space: pre-wrap; overflow-wrap: anywhere; text-align: left; }
.ai-msg.me  { align-self: flex-end; background: #6f42c1; color: #fff; }
.ai-msg.bot { align-self: flex-start; background: var(--panel); border: 1px solid var(--line); color: var(--ink); }
.ai-msg.err { align-self: flex-start; background: #fff1f2; border: 1px solid #f5c2c7; color: #9f1239; }
.ai-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.ai-chip { border: 1px solid var(--line); background: #fff; color: var(--ink); font: 500 .74rem var(--font); padding: 4px 10px; cursor: pointer; transition: background .12s, border-color .12s; }
.ai-chip:hover { background: var(--panel); border-color: #6f42c1; }
.ai-dl { align-self: flex-start; display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border: 1px solid #6f42c1; color: #6f42c1; background: #fff; font: 600 .78rem var(--font); text-decoration: none; }
.ai-dl:hover { background: #6f42c1; color: #fff; }

/* Tables inside AI answers (built from "| a | b |" lines) */
.ai-msg.has-table { white-space: normal; max-width: 100%; align-self: stretch; }
.ai-msg .ai-text { white-space: pre-wrap; }
.ai-table-wrap { overflow-x: auto; margin: 6px 0; max-width: 100%; }
.ai-table { width: 100%; border-collapse: collapse; font-size: .78rem; background: #fff; }
.ai-table th, .ai-table td { border: 1px solid var(--line); padding: 4px 8px; text-align: left; vertical-align: top; overflow-wrap: normal; }
.ai-table th { white-space: nowrap; background: #f1ecfa; color: #59339d; font-weight: 600; }
.ai-table td.num { white-space: nowrap; text-align: right; font-variant-numeric: tabular-nums; }
.ai-table tbody tr:nth-child(even) td { background: #fafafa; }
.ai-form { margin: 0; display: flex; gap: 6px; padding: 10px; border-top: 1px solid var(--line); background: #fff; }
.ai-form input { flex: 1; min-width: 0; height: 38px; padding: 0 10px; border: 1px solid var(--line); border-radius: 0; font: .85rem var(--font); color: var(--ink); outline: none; }
.ai-form input:focus { border-color: #6f42c1; }
.ai-form button { height: 38px; padding: 0 14px; border: 1px solid #6f42c1; background: #6f42c1; color: #fff; font: 600 .85rem var(--font); cursor: pointer; border-radius: 0; transition: background .12s; }
.ai-form button:hover:not(:disabled) { background: #59339d; border-color: #59339d; }
.ai-form button:disabled { opacity: .5; cursor: default; }

/* ===== SweetAlert / modal stacking ===== */
.swal2-container { z-index: 999999 !important; pointer-events: auto !important; }
.swal2-popup     { z-index: 1000000 !important; pointer-events: auto !important; }
.swal2-input, .swal2-input:focus { pointer-events: auto !important; user-select: text !important; position: relative; }

.swal2-container.swal2-backdrop-show { z-index: 100001 !important; }
.swal2-popup input { pointer-events: auto !important; z-index: 100002 !important; position: relative; }

body.modal-open { overflow: hidden !important; padding-right: 0 !important; }
.modal { background-color: #00000066; }
.modal-backdrop.show { opacity: .2 !important; background-color: transparent; }
.modal-content { border-radius: 0; box-shadow: none; }

#profileModal { background-color: #00000066 !important; }
#profileModal ~ .modal-backdrop { display: none !important; }

#onlineUsersModal { background-color: #00000066 !important; }
#onlineUsersModal ~ .modal-backdrop { display: none !important; }

.modal-arrow { position: absolute; top: -8px; width: 0; height: 0; border-left: 8px solid transparent; border-right: 8px solid transparent; pointer-events: none; }

/* ===== MCL loader: the logo, with a loading bar crawling around its outline like a snake ===== */
/* Loader size = logo image size (2048x1638 artwork, drawn at 190px wide, ~120px tall) */
.mcl-svg { width:190px; height:120px; max-width:70vw; display:block; overflow:visible; }
.mcl-track { fill:none; stroke:#0a4fd0; stroke-opacity:.12; stroke-width:30; stroke-linejoin:round; }
.mcl-snake { fill:none; stroke:#0a4fd0; stroke-width:34; stroke-linejoin:round; stroke-linecap:round; stroke-dasharray:420 580; animation:mclSnake 2s linear infinite; }
@keyframes mclSnake { from { stroke-dashoffset:1000; } to { stroke-dashoffset:0; } }
@media (prefers-reduced-motion: reduce) { .mcl-snake { animation-duration:4s; } }

/* Full-screen loader used when changing pages */
#mclPageLoader { position:fixed; inset:0; z-index:2000000; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#00000066; opacity:1; visibility:visible; transition:opacity .25s ease, visibility 0s linear 0s; }
#mclPageLoader.mcl-hide { opacity:0; visibility:hidden; pointer-events:none; transition:opacity .25s ease, visibility 0s linear .25s; }

/* Smaller loader inside modals */
.mcl-loader .mcl-svg { width:190px; height:120px; }
#mclPageLoader .mcl-track, .mcl-loader .mcl-track { stroke:#fff; stroke-opacity:.35; }

#viewModal .modal-content:has(.mcl-loader),
#viewModal .modal-content:has(.three-body) { background: transparent !important; border: none !important; box-shadow: none !important; }

.modal-header .modal-title { font-family: var(--display); font-weight: 700; font-size: 1.05rem; letter-spacing: .02em; text-transform: uppercase; }

.ou-row { display:flex;align-items:center;gap:12px;padding:10px 16px;border-bottom:1px solid var(--line);transition:background .1s }
.ou-row:last-child { border-bottom:none }
.ou-row:hover { background:var(--panel) }
.ou-avatar { position:relative;width:36px;height:36px;border-radius:50%;flex-shrink:0;background:transparent;border:1px solid var(--ink);color:var(--ink);font-size:.78rem;font-weight:700;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:0; }
.ou-avatar .ou-dot { position:absolute;bottom:1px;right:1px;width:9px;height:9px;border-radius:50%;background:#00ca72;border:2px solid #fff }
.ou-name { font-size:.88rem;font-weight:600;color:var(--ink) }
.ou-meta { font-size:.74rem;color:var(--muted);margin-top:1px;display:flex;align-items:center;gap:8px }
.ou-role { font-size:.60rem;font-weight:700;border-radius:2px;padding:1px 5px }
.ou-role-admin   { background:#fde8ea;color:#c93048 }
.ou-role-encoder { background:#e4e6ff;color:var(--blue) }
.ou-role-viewer  { background:var(--panel);color:var(--muted) }
.ou-you { font-size:.68rem;color:var(--muted);font-weight:600 }

/* ===== Logout confirm ===== */
.swal-logout-popup   { border-radius:0 !important;font-family:var(--font) !important;padding:10px !important;box-shadow:none !important }
.swal-logout-title   { font-family:var(--display) !important;font-size:1.3rem !important;font-weight:700 !important;text-transform:uppercase !important;color:var(--ink) !important }
.swal-logout-text    { font-size:.84rem !important;color:var(--muted) !important;line-height:1.55 !important;text-align:left !important; }
.swal-logout-icon    { border-color:#f5c2c7 !important;color:var(--red) !important }

/* Logout button: red, darker red on hover (specific enough to beat .swal2-styled.swal2-confirm) */
.swal2-styled.swal-logout-confirm,
.swal2-styled.swal2-confirm.swal-logout-confirm {
    font-family: var(--display) !important; font-size: .85rem !important; font-weight: 600 !important;
    letter-spacing: .03em !important; text-transform: uppercase !important;
    padding: 9px 22px !important; border-radius: 0 !important; box-shadow: none !important;
    background: var(--red) !important; border: 1px solid var(--red) !important; color: #fff !important;
}
.swal2-styled.swal-logout-confirm:hover,
.swal2-styled.swal2-confirm.swal-logout-confirm:hover {
    background: #c40f0f !important; border-color: #c40f0f !important; color: #fff !important;
}

/* Stay button: outlined, gray on hover */
.swal2-styled.swal-logout-cancel,
.swal2-styled.swal2-cancel.swal-logout-cancel {
    font-family: var(--display) !important; font-size: .85rem !important; font-weight: 600 !important;
    letter-spacing: .03em !important; text-transform: uppercase !important;
    padding: 9px 22px !important; border-radius: 0 !important; box-shadow: none !important;
    background: transparent !important; color: var(--ink) !important; border: 1px solid var(--ink) !important;
}
.swal2-styled.swal-logout-cancel:hover,
.swal2-styled.swal2-cancel.swal-logout-cancel:hover {
    background: #dcdcde !important; border-color: #9a9a9d !important; color: var(--ink) !important;
}
.swal2-styled.swal-logout-confirm:focus,
.swal2-styled.swal-logout-cancel:focus { box-shadow: none !important; }

.three-body{--uib-size:35px;--uib-speed:0.8s;--uib-color:#ffffff;position:relative;display:inline-block;height:var(--uib-size);width:var(--uib-size);animation:spin78236 calc(var(--uib-speed)*2.5) infinite linear}
.three-body__dot{position:absolute;height:100%;width:30%}
.three-body__dot:after{content:'';position:absolute;height:0%;width:100%;padding-bottom:100%;background-color:var(--uib-color);border-radius:50%}
.three-body__dot:nth-child(1){bottom:5%;left:0;transform:rotate(60deg);transform-origin:50% 85%}
.three-body__dot:nth-child(1)::after{bottom:0;left:0;animation:wobble1 var(--uib-speed) infinite ease-in-out;animation-delay:calc(var(--uib-speed)*-0.3)}
.three-body__dot:nth-child(2){bottom:5%;right:0;transform:rotate(-60deg);transform-origin:50% 85%}
.three-body__dot:nth-child(2)::after{bottom:0;left:0;animation:wobble1 var(--uib-speed) infinite calc(var(--uib-speed)*-0.15) ease-in-out}
.three-body__dot:nth-child(3){bottom:-5%;left:0;transform:translateX(116.666%)}
.three-body__dot:nth-child(3)::after{top:0;left:0;animation:wobble2 var(--uib-speed) infinite ease-in-out}
@keyframes spin78236{0%{transform:rotate(0deg)}100%{transform:rotate(360deg)}}
@keyframes wobble1{0%,100%{transform:translateY(0%) scale(1);opacity:1}50%{transform:translateY(-66%) scale(0.65);opacity:0.8}}
@keyframes wobble2{0%,100%{transform:translateY(0%) scale(1);opacity:1}50%{transform:translateY(66%) scale(0.65);opacity:0.8}}

.notif-item { text-align: left; }
.notif-ip { text-align:left;max-width:100%;white-space:normal;overflow-wrap:anywhere;word-break:break-all;font-family:var(--font);font-size:0.85rem;font-variant-numeric:tabular-nums; }

.no-shadow-popup { box-shadow: none !important; }

#msgReceiverList .dropdown-item { white-space: normal; word-break: break-word; font-size: .82rem; line-height: 1.3; }
#msgReceiverBtn { white-space: normal; text-align: left; line-height: 1.3; }
.swal2-icon-no-border { border: none !important; box-shadow: none !important; margin: 0 auto !important; display: flex !important; justify-content: center !important; align-items: center !important; }
.sp-no-padding{ margin:0 !important; padding:0 !important; }

.swal2-popup { border-radius: 0 !important; font-family: var(--font) !important; }
.swal2-title { font-family: var(--display) !important; font-weight: 700 !important; text-transform: uppercase; color: var(--ink) !important; }
.swal2-styled { border-radius: 0 !important; box-shadow: none !important; }
.swal2-styled.swal2-confirm { background: var(--blue) !important; }
.swal2-styled.swal2-confirm:hover { background: var(--ink) !important; }

.sp-fit-alert .swal2-html-container{ margin:0 !important; padding:0 !important; }
.alter-row { display: flex; align-items: stretch; gap: 10px; padding: 0 14px; border-top: 1px solid var(--line); cursor: pointer; transition: background .1s, border-color .1s; }
.alter-row:hover { background: var(--panel); }
.alter-icon { width: 52px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 1.4rem; border-right: 1px solid var(--line); transition: border-color .1s; }
.alter-content { flex: 1; min-width: 0; padding: 10px 0; }
.alter-remove-btn { color: #9ca3af; transition: color .15s; align-self: center; }
.alter-remove-btn:hover { color: var(--red) !important; }

#viewModal .modal-content { overflow: hidden; display: flex; flex-direction: column; }
#viewModal #viewContent { display: flex; flex-direction: column; overflow: visible; }
#viewModal #viewContent > .modal-header { flex-shrink: 0; }
#viewModal .modal-scroll-body { max-height: 50vh; overflow-y: auto; }

/* ACCOUNT MANAGEMENT MODAL TABLE — scoped, page-proof */
.am-modal-table { width: 100% !important; border-collapse: collapse !important; text-align: left !important; }
.am-modal-table th { background: var(--panel) !important; font-weight: 600 !important; font-size: .85rem !important; padding: 6px 10px !important; width: 38% !important; white-space: nowrap !important; border: 1px solid var(--line) !important; vertical-align: middle !important; }
.am-modal-table td { padding: 0 !important; margin: 0 !important; border: 1px solid var(--line) !important; vertical-align: middle !important; }
.am-modal-table .form-control { font-size: .85rem !important; padding: 6px 10px !important; height: auto !important; margin: 0 !important; border: none !important; border-radius: 0 !important; box-shadow: none !important; }
.am-modal-table .form-control:focus { border: none !important; box-shadow: none !important; outline: none !important; }
.am-modal-table tr.am-modal-danger-row th { background: #fff1f2 !important; color: #9f1239 !important; }
.am-modal-table tr.am-modal-danger-row td { background: #fff8f8 !important; }

/* ── ACCOUNT MANAGEMENT PASSWORD DIALOG ── */
.page-dimmed { position: relative; pointer-events: none; user-select: none; }
.page-dimmed::after { content: ''; position: fixed; inset: 0; background: #00000066 !important; z-index: 100000; }

/* Password dialog: same flat look as the Household page modals
   (white title bar with a 1px line, label above the field, buttons in a footer) */
.swal2-popup.am-pill-popup { width: 400px !important; max-width: calc(100vw - 32px) !important; padding: 0 !important; border: 1px solid var(--line) !important; border-radius: 0 !important; background: #fff !important; box-shadow: 0 20px 50px rgba(30,30,30,.2) !important; font-family: var(--font) !important; display: flex !important; flex-direction: column; align-items: stretch !important; overflow: hidden; }
.am-pill-popup .swal2-validation-message { display: none !important; }
.am-pill-title { order: 0; font-family: var(--display) !important; font-size: 1rem !important; font-weight: 700 !important; letter-spacing: .03em !important; text-transform: uppercase !important; line-height: 1 !important; color: var(--ink) !important; text-align: left !important; margin: 0 !important; padding: 0 56px 0 20px !important; height: 52px !important; display: flex !important; align-items: center; width: 100% !important; border-bottom: 1px solid var(--line) !important; }
.am-pill-popup .swal2-html-container { order: 1; margin: 0 !important; padding: 18px 20px 20px !important; width: 100% !important; text-align: left !important; overflow: visible !important; }
.am-pill-sub { font-size: .85rem; color: var(--muted); text-align: left; margin: 0 0 16px; }

/* X button: flush in the corner of the title bar, red on hover (same as the Household popups) */
.swal2-popup .am-pill-close { position: absolute !important; top: 0 !important; right: 0 !important; width: 52px !important; height: 51px !important; margin: 0 !important; padding: 0 !important; display: flex !important; align-items: center; justify-content: center; font-size: 1rem !important; line-height: 1 !important; color: var(--ink) !important; background: transparent !important; border: 0 !important; border-radius: 0 !important; box-shadow: none !important; outline: none !important; z-index: 10; transition: background .12s, color .12s; }
.swal2-popup .am-pill-close:hover,
.swal2-popup .am-pill-close:focus-visible { background: var(--red) !important; color: #fff !important; }

/* Label above the field, field with a 1px line (blue on focus) */
.am-field { display: flex; flex-direction: column; gap: 6px; }
.am-field label { order: -1; font-size: .72rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
.am-field input { width: 100%; height: 40px; padding: 0 12px; font: .9rem var(--font); color: var(--ink); background: #fff; border: 1px solid var(--line); border-radius: 0; outline: none; transition: border-color .15s; }
.am-field input.am-masked { -webkit-text-security: disc; }   /* dots, without being a password field the browser fills in */
.am-field input:hover { border-color: #b8b8bc; }
.am-field input:focus { border-color: var(--blue); box-shadow: none; }
.am-field:focus-within label { color: var(--blue); }

/* Error state */
.am-field input.am-input-error,
.am-field input.am-input-error:focus { border-color: var(--red); color: var(--ink); box-shadow: none; }
.am-field:has(input.am-input-error) label { color: var(--red); }
.am-error-label { display: none; margin: 8px 0 0; font-size: .8rem; color: var(--red); line-height: 1.3; text-align: left; }
.am-error-label.show { display: flex; align-items: center; gap: 6px; }
.am-error-label.show::before { content: '!'; flex-shrink: 0; width: 16px; height: 16px; border-radius: 50%; background: var(--red); color: #fff; font-size: .7rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; }

/* Show password */
.am-show { display: flex; align-items: center; gap: 10px; margin-top: 14px; font-size: .85rem; color: var(--ink); cursor: pointer; user-select: none; }
.am-show input { width: 16px; height: 16px; accent-color: var(--blue); cursor: pointer; }

/* Footer: Cancel (white, 1px line) + Next (blue) */
.am-pill-actions { order: 2; width: 100% !important; margin: 0 !important; padding: 14px 20px !important; gap: 8px; justify-content: flex-end !important; border-top: 1px solid var(--line); background: #fff; }
.swal2-styled.swal2-confirm.am-pill-confirm,
.swal2-styled.swal2-cancel.am-pill-cancel { height: 40px !important; padding: 0 20px !important; margin: 0 !important; border-radius: 2px !important; font-family: var(--font) !important; font-size: .85rem !important; font-weight: 600 !important; letter-spacing: 0; text-transform: none; box-shadow: none !important; outline: none !important; transition: background .12s, border-color .12s; }
.swal2-styled.swal2-confirm.am-pill-confirm { background: var(--blue) !important; background-image: none !important; color: #fff !important; border: 1px solid var(--blue) !important; }
.swal2-styled.swal2-confirm.am-pill-confirm:hover,
.swal2-styled.swal2-confirm.am-pill-confirm:focus-visible { background: #1a23c9 !important; border-color: #1a23c9 !important; }
.swal2-styled.swal2-cancel.am-pill-cancel { background: #fff !important; color: var(--ink) !important; border: 1px solid var(--line) !important; }
.swal2-styled.swal2-cancel.am-pill-cancel:hover,
.swal2-styled.swal2-cancel.am-pill-cancel:focus-visible { border-color: var(--ink) !important; background: #fff !important; }

/* Notification badge */
#notifBadge { width: 20px; height: 20px; min-width: 20px; padding: 0; border-radius: 999px; font-family: var(--font); }
#notifBadge.multi { width: auto; padding: 0 6px; }

#notifClearAll { background: transparent; border: 1px solid rgba(255,255,255,.7); border-radius: 0; padding: 2px 12px; font-size: .78rem; line-height: 1.4; transition: background .12s, color .12s; }
#notifClearAll:hover { background: #fff; color: var(--red) !important; }
#notifClearAll:disabled { opacity: .6; pointer-events: none; }

@media (max-width: 575px) { .wrap { padding: 0 12px; } .page-title { display: none; } }
</style>

<!-- Page-change loader: shown while a page loads and when leaving to another page -->
<div id="mclPageLoader" aria-live="polite" aria-busy="true">
    <?= $mclLoaderSvg ?>
</div>

<div class="layout">

    <header class="app-header">
        <div class="topbar">
            <div class="wrap">
                <a href="/backend/pages/index.php" class="nav-brand">
                    <img src="/assets/logo/mcl-cares-lg.png" alt="MCL Cares">
                    <h1 class="page-title">EASTERN SAMAR HOUSEHOLD</h1>
                </a>

                <div class="topbar-right">

                    <?php if (in_array($role, ['admin', 'encoder'])): ?>
                    <button class="tb-icon" id="aiBtn" title="AI Assistant">
                        <i class="bi bi-stars"></i>
                    </button>

                    <button class="tb-icon" id="notifBtn" title="Notifications">
                        <i class="bi bi-bell"></i>
                        <span id="notifBadge" style="
                            display:none;
                            position:absolute;
                            top:-3px; right:-4px;
                            box-sizing:border-box;
                            background:#fff;
                            color:#f11616;
                            border-radius:999px;
                            font-family:'Inter', -apple-system, 'Segoe UI', sans-serif;
                            font-size:10px;
                            font-weight:700;
                            line-height:1;
                            letter-spacing:0;
                            text-align:center;
                            border:2px solid #f11616;
                            align-items:center;
                            justify-content:center;
                            pointer-events:none;
                        "></span>
                    </button>
                    <?php endif; ?>

                    <?php if ($role === 'admin'): ?>
                    <a href="/backend/pages/data_management.php"
                      id="dataMgmtLink"
                      class="tb-icon <?= $page === 'data_management.php' ? 'active' : '' ?>"
                      title="Settings">
                        <i class="bi bi-gear"></i>
                    </a>
                    <?php endif; ?>

                    <button class="avatar-btn"
                            onclick="openProfileModal(this)"
                            title="<?= htmlspecialchars($myDeviceName) ?><?= $isCloneSession ? '' : ' — ' . htmlspecialchars($roleLabel) ?>">
                        <?php if (!empty($cleanImage)): ?>
                            <img src="<?= htmlspecialchars($imgSrc) ?>"
                                alt="<?= htmlspecialchars($myDeviceName) ?>"
                                onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                            <span style="display:none;width:100%;height:100%;align-items:center;justify-content:center;"><?= htmlspecialchars($deviceInitials) ?></span>
                        <?php else: ?>
                            <span style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;"><?= htmlspecialchars($deviceInitials) ?></span>
                        <?php endif; ?>
                    </button>

                    <a href="#" class="tb-icon danger" id="logoutBtn" title="Logout">
                        <i class="bi bi-power"></i>
                    </a>

                </div>
            </div>
        </div>

        <nav class="subbar">
            <div class="wrap">

                <a href="/backend/pages/index.php" class="nav-item <?= $page === 'index.php' ? 'active' : '' ?>">Dashboard</a>
                <a href="/backend/pages/residents.php" class="nav-item <?= $page === 'residents.php' ? 'active' : '' ?>">Residents</a>
                <a href="/backend/pages/households.php" class="nav-item <?= $page === 'households.php' ? 'active' : '' ?>">Household</a>
                <a href="/backend/pages/mapping.php" class="nav-item <?= $page === 'mapping.php' ? 'active' : '' ?>">Mapping</a>

                <?php if (in_array($role, ['admin', 'encoder'])): ?>
                <a href="/backend/pages/map_editor.php" class="nav-item <?= $page === 'map_editor.php' ? 'active' : '' ?>">Map Editor</a>
                <a href="/backend/pages/staff_performance.php" class="nav-item <?= $page === 'staff_performance.php' ? 'active' : '' ?>">Staff Performance</a>
                <a href="/backend/pages/import_csv.php" class="nav-item <?= $page === 'import_csv.php' ? 'active' : '' ?>">Upload</a>
                <a href="/backend/pages/edit_res.php" id="editResLink" class="nav-item <?= $page === 'edit_res.php' ? 'active' : '' ?>">Manage Household</a>
                <?php endif; ?>

                <a href="/backend/pages/report.php" class="nav-item <?= $page === 'report.php' ? 'active' : '' ?>">Generate Report</a>

                <?php if ($role === 'admin'): ?>
                <a href="/backend/pages/website_content.php" class="nav-item <?= $page === 'website_content.php' ? 'active' : '' ?>">Website</a>
                <?php endif; ?>

            </div>
        </nav>
    </header>

    <div class="main">

    <main class="main">
        <div class="main-content">

    <div class="modal fade" id="viewModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content"><div id="viewContent"></div></div>
        </div>
    </div>

<div class="modal fade" id="profileModal" tabindex="-1" data-bs-backdrop="false">
    <div class="modal-dialog" id="profileDialog" style="position:fixed;top:56px;right:10px;margin:0;max-width:250px;width:240px;">
        <div class="modal-arrow" id="profileArrow" style="border-bottom:8px solid #2631fd;"></div>
        <div class="modal-content border-0" style="border-radius:0;overflow:hidden;">
            <div class="modal-header py-2 px-3 d-flex justify-content-between align-items-center" style="background:#2631fd;border:none;">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-person-circle text-white fs-5"></i>
                    <h6 class="modal-title text-white mb-0">My Profile</h6>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0" id="profileContent" style="max-height:480px;overflow-y:auto;">
                <div class="text-center text-muted py-5">
                    <div class="spinner-border spinner-border-sm text-primary"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="onlineUsersModal" tabindex="-1" data-bs-backdrop="false">
    <div class="modal-dialog" id="onlineUsersDialog" style="position:fixed;top:56px;right:10px;margin:0;max-width:260px;width:260px;">
        <div class="modal-arrow" id="onlineUsersArrow" style="border-bottom:8px solid #2631fd;"></div>
        <div class="modal-content border-0" style="border-radius:0;overflow:hidden;">
            <div class="modal-header py-2 px-3" style="background:#2631fd;border:none;">
                <div class="d-flex align-items-center gap-2">
                    <span style="width:9px;height:9px;border-radius:50%;background:#00ca72;display:inline-block;flex-shrink:0;"></span>
                    <h6 class="modal-title text-white mb-0">Active Users</h6>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" id="onlineUsersBody" style="max-height:280px;overflow-y:auto;">
                <div class="text-center text-muted py-5">
                    <div class="spinner-border spinner-border-sm text-primary"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="notifModal" tabindex="-1" data-bs-backdrop="false">
    <div class="modal-dialog" id="notifDialog" style="position:fixed;top:56px;right:10px;margin:0;max-width:320px;width:320px;">
        <div class="modal-arrow" id="notifArrow" style="border-bottom:8px solid #f11616;"></div>
        <div class="modal-content border-0" style="border-radius:0;overflow:hidden;">
            <div class="modal-header py-2 px-3" style="background:#f11616;border:none;border-bottom:1px solid rgba(0,0,0,.1);">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-shield-exclamation text-white fs-5"></i>
                    <h6 class="modal-title text-white mb-0">Alerts</h6>
                    <span id="notifModalCount" class="badge text-white fw-bold rounded-pill" style="font-size:1rem;"></span>
                </div>

                <div class="d-flex align-items-center gap-2 ms-auto">
                    <button type="button" id="notifClearAll" class="btn btn-sm text-white fw-semibold" style="display:none;">
                        Clear all
                    </button>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" style="margin:0;"></button>
                </div>
            </div>
            <div class="modal-body p-0" style="max-height:320px;overflow-y:auto;">
                <div id="alterBody"></div>
            </div>
        </div>
    </div>
</div>

<?php if (in_array($role, ['admin', 'encoder'])): ?>
<div class="modal fade" id="aiModal" tabindex="-1" data-bs-backdrop="false">
    <div class="modal-dialog" id="aiDialog">
        <div class="modal-arrow" id="aiArrow" style="border-bottom:8px solid #6f42c1;"></div>
        <div class="modal-content border-0" style="border-radius:0;overflow:hidden;">
            <div class="modal-header py-2 px-3 d-flex justify-content-between align-items-center" style="background:#6f42c1;border:none;">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-stars text-white fs-5"></i>
                    <h6 class="modal-title text-white mb-0">AI Assistant</h6>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" id="aiClear" class="btn btn-sm text-white py-0 px-2" style="border:1px solid rgba(255,255,255,.6);font-size:.74rem;">Clear</button>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close" style="margin:0;"></button>
                </div>
            </div>
            <div class="ai-body" id="aiBody"></div>
            <form class="ai-form" id="aiForm" autocomplete="off">
                <input type="text" id="aiInput" maxlength="500" placeholder="Ask about households...">
                <button type="submit" id="aiSend" title="Send"><i class="bi bi-send-fill"></i></button>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/3.0.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/3.0.2/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/3.0.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/3.0.2/js/buttons.print.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>

<?php if ($role === 'admin'): ?>
<script>
function requireAdminPasswordThenGo(targetUrl) {
    var layoutEl = document.querySelector('.layout');

    // Browsers fill saved passwords into type="password" even with autocomplete="off".
    // A text field masked with CSS dots is left empty; old browsers keep type="password".
    var canMask = !!(window.CSS && CSS.supports && CSS.supports('-webkit-text-security', 'disc'));

    Swal.fire({
        title: 'Enter your password',
        width: 400,
        html: `
            <div class="am-pill-sub">Confirm it\u2019s you to open Settings</div>
            <div class="am-field">
                <label for="am_swal_password">Password</label>
                <input type="${canMask ? 'text' : 'password'}" id="am_swal_password" class="am-masked"
                    autocomplete="${canMask ? 'off' : 'new-password'}" autocapitalize="off" autocorrect="off" spellcheck="false"
                    data-lpignore="true" data-1p-ignore data-bwignore>
            </div>
            <div id="am_swal_error" class="am-error-label" role="alert"></div>
            <label class="am-show"><input type="checkbox" id="am_swal_show"> Show password</label>
        `,
        showCancelButton: true,
        showCloseButton: true,
        closeButtonHtml: '<i class="bi bi-x-lg"></i>',
        confirmButtonText: 'Next',
        cancelButtonText: 'Cancel',
        reverseButtons: true,
        heightAuto: false,
        backdrop: false,
        allowOutsideClick: false,
        focusConfirm: false,
        customClass: {
            popup: 'am-pill-popup',
            title: 'am-pill-title',
            closeButton: 'am-pill-close',
            confirmButton: 'am-pill-confirm',
            cancelButton: 'am-pill-cancel',
            actions: 'am-pill-actions'
        },
        willOpen: function () {
            if (layoutEl) layoutEl.classList.add('page-dimmed');
        },
        didClose: function () {
            if (layoutEl) layoutEl.classList.remove('page-dimmed');
        },
        didOpen: function () {
            var inp     = document.getElementById('am_swal_password');
            var err     = document.getElementById('am_swal_error');
            var showBox = document.getElementById('am_swal_show');
            inp.focus();

            function clearError() {
                inp.classList.remove('am-input-error');
                err.classList.remove('show');
                err.textContent = '';
            }

            inp.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') Swal.clickConfirm();
            });
            inp.addEventListener('click', clearError);
            inp.addEventListener('input', clearError);

            showBox.addEventListener('change', function () {
                if (canMask) inp.classList.toggle('am-masked', !this.checked);
                else inp.type = this.checked ? 'text' : 'password';
                inp.focus();
            });
        },
        preConfirm: function () {
            var inp = document.getElementById('am_swal_password');
            var err = document.getElementById('am_swal_error');
            var password = inp.value;

            function showError(msg) {
                inp.value = '';                       // clear the wrong password
                inp.classList.add('am-input-error');
                err.textContent = msg;
                err.classList.add('show');
                inp.focus();
                return false;                         // keeps the dialog open
            }

            inp.classList.remove('am-input-error');
            err.classList.remove('show');

            if (!password) {
                return showError('Enter a password');
            }

            return fetch('/backend/users/verify_admin_password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'password=' + encodeURIComponent(password)
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    return showError('Wrong password. Try again.');
                }
                return true;
            })
            .catch(function () {
                return showError('Could not verify. Check your connection and try again.');
            });
        }
    }).then(function (result) {
        if (result.isConfirmed) {
            window.location.href = targetUrl;
        }
    });
}

<?php if ($page !== 'data_management.php'): ?>
document.getElementById('dataMgmtLink').addEventListener('click', function (e) {
    e.preventDefault();
    requireAdminPasswordThenGo(this.getAttribute('href'));
});
<?php endif; ?>
</script>
<?php endif; ?>

<script>
    window.handleAvatarError = function(img){
        var fallback = img.getAttribute('data-fallback');
        if (fallback && img.dataset.stage !== 'fallback') {
            img.dataset.stage = 'fallback';
            img.src = fallback;
            return;
        }
        img.onerror = null;
        img.src = img.getAttribute('data-placeholder');
        img.style.objectFit = 'contain';
        img.style.width = '70%';
        img.style.height = '70%';
        img.style.margin = 'auto';
        img.style.display = 'block';
    };
</script>

<script>
    var MCL_LOADER_SVG = <?= json_encode($mclLoaderSvg) ?>;

    /* ── Page-change loader ──────────────────────────────────────────────
       Covers the page while it loads, and comes back as soon as you leave
       for another page (menu links, logo, Settings, logout, redirects). */
    (function () {
        var el = document.getElementById('mclPageLoader');
        if (!el) return;
        var safety = null;

        function hide() {
            clearTimeout(safety);
            el.classList.add('mcl-hide');
            el.setAttribute('aria-busy', 'false');
        }
        function show() {
            el.classList.remove('mcl-hide');
            el.setAttribute('aria-busy', 'true');
            // If nothing navigates (e.g. a link that only downloads a file),
            // don't leave the loader on screen.
            clearTimeout(safety);
            safety = setTimeout(hide, 10000);
        }
        window.mclShowLoader = show;
        window.mclHideLoader = hide;

        // Initial load: hide once the page is ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () { setTimeout(hide, 120); });
        } else {
            setTimeout(hide, 120);
        }
        safety = setTimeout(hide, 10000);

        // Clicking a link to another page
        document.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            var a = e.target.closest ? e.target.closest('a[href]') : null;
            if (!a || a.hasAttribute('download')) return;
            var t = (a.getAttribute('target') || '').toLowerCase();
            if (t && t !== '_self') return;
            var href = a.getAttribute('href') || '';
            if (!href || href.charAt(0) === '#' || /^(javascript|mailto|tel|blob|data):/i.test(href)) return;
            var url;
            try { url = new URL(a.href, location.href); } catch (err) { return; }
            if (url.origin !== location.origin) return;
            if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
            show();
        });

        // Any other way of leaving (window.location, form posts, logout)
        window.addEventListener('beforeunload', show);

        // Coming back with the browser's Back button
        window.addEventListener('pageshow', function (e) { if (e.persisted) hide(); });
    })();

    function cleanupModal(id){ var m=document.getElementById(id); if(!m)return; var i=bootstrap.Modal.getInstance(m); if(i)i.dispose(); }

    function loadModalContent(modalId,contentId,url){
        cleanupModal(modalId);
        var modalEl=document.getElementById(modalId);
        $(contentId).html('<div class="d-flex justify-content-center align-items-center mcl-loader" style="height:260px;background:transparent;">' + MCL_LOADER_SVG + '</div>');
        new bootstrap.Modal(modalEl,{backdrop:'static',keyboard:false}).show();
        $.ajax({url,type:'GET',headers:{'X-Requested-With':'XMLHttpRequest'},
            success:r=>$(contentId).html(r),
            error:()=>$(contentId).html('<div class="p-5 text-center text-danger"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Failed to load.</div>')
        });
    }

</script>

<script>
    document.getElementById('logoutBtn').addEventListener('click',function(e){
        e.preventDefault();
        Swal.fire({
            icon:'question', title:'Leaving so soon?',
            html:'You are about to log out of <strong>Eastern Samar Household</strong>.<br><span style="font-size:.82rem;color:#9ca3af;"></span>',
            showCancelButton:true,
            confirmButtonText:'Yes, log me out',
            cancelButtonText:'<i class="bi bi-arrow-left me-1"></i> Stay',
            confirmButtonColor:'#f11616', cancelButtonColor:'#ffffff',
            reverseButtons:true, focusCancel:true, width:'360px',
            customClass:{popup:'swal-logout-popup',title:'swal-logout-title',htmlContainer:'swal-logout-text',confirmButton:'swal-logout-confirm',cancelButton:'swal-logout-cancel',icon:'swal-logout-icon'}
        }).then(function(r){
            if(r.isConfirmed){
                fetch('/logout.php?clear_only=1',{method:'POST',keepalive:true}).finally(()=>{window.location.href='/logout.php';});
            }
        });
    });
</script>


<script>
function pointArrow(arrowEl, dialogEl, iconEl){
    var iconRect   = iconEl.getBoundingClientRect();
    var dialogRect = dialogEl.getBoundingClientRect();
    var left = (iconRect.left + iconRect.width / 2) - dialogRect.left - 8;
    left = Math.max(10, Math.min(left, dialogRect.width - 26));
    arrowEl.style.left = left + 'px';
}
</script>

<script>
function openProfileModal(iconEl){
    loadModalContent('profileModal','#profileContent','/backend/users/account.php');
    var modalEl = document.getElementById('profileModal');
    modalEl.addEventListener('shown.bs.modal', function once(){
        pointArrow(document.getElementById('profileArrow'), document.getElementById('profileDialog'), iconEl);
        modalEl.removeEventListener('shown.bs.modal', once);
    });
}
</script>

<?php if (in_array($role, ['admin', 'encoder'])): ?>
<script>
(function () {
    var AI_URL = '/includes/navbar/ai_check.php';
    var btn   = document.getElementById('aiBtn');
    var modal = document.getElementById('aiModal');
    var body  = document.getElementById('aiBody');
    var form  = document.getElementById('aiForm');
    var input = document.getElementById('aiInput');
    var send  = document.getElementById('aiSend');
    if (!btn || !modal) return;

    var busy = false;
    var CHIPS = ['Households with no head', 'Same head in many households', 'Households per barangay'];

    function add(text, cls) {
        var d = document.createElement('div');
        d.className = 'ai-msg ' + cls;
        d.textContent = text;
        body.appendChild(d);
        body.scrollTop = body.scrollHeight;
        return d;
    }

    /* ── Answer text → text + real tables ──────────────────────────────
       Lines like "| Barangay | Households |" followed by "|---|---|" become
       a table; everything else stays plain text. Built with DOM nodes
       (textContent only), so nothing in the answer can inject HTML.      */
    function splitRow(line) {
        var s = line.trim();
        if (s.charAt(0) === '|') s = s.slice(1);
        if (s.charAt(s.length - 1) === '|') s = s.slice(0, -1);
        return s.split('|').map(function (c) { return c.trim().replace(/\*\*/g, ''); });
    }
    function isSepRow(line) {
        return /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/.test(line) && line.indexOf('-') !== -1;
    }
    function isTableLine(line) { return /^\s*\|/.test(line); }
    function isNumber(v) { return /^-?[\d,]+(\.\d+)?%?$/.test(v); }

    function buildTable(lines) {
        var head = splitRow(lines[0]);
        var rows = lines.slice(2).map(splitRow);
        var wrap  = document.createElement('div');  wrap.className = 'ai-table-wrap';
        var table = document.createElement('table'); table.className = 'ai-table';
        var thead = table.createTHead().insertRow();
        head.forEach(function (h) {
            var th = document.createElement('th'); th.textContent = h; thead.appendChild(th);
        });
        var tbody = table.createTBody();
        rows.forEach(function (r) {
            var tr = tbody.insertRow();
            for (var i = 0; i < head.length; i++) {
                var td = tr.insertCell(), v = r[i] || '';
                td.textContent = v;
                if (head[0] !== 'Field' && isNumber(v)) td.className = 'num';   // Field / Details: always left
            }
        });
        wrap.appendChild(table);
        return wrap;
    }

    /* The AI often answers with a list instead of a table:
         - Carayacay: 196 households, 774 members
         - Barangay 2: 183 households, 799 members
       Two or more such lines in a row (same kinds of counts) are turned into
       a "| Barangay | Households | Members |" table before rendering.       */
    var LIST_RE = /^\s*(?:[-*•]|\d+[.)])\s+(.+?)\s*[:—–-]\s+(.+?)\.?\s*$/;

    function listItem(line) {
        var m = LIST_RE.exec(line);
        if (!m) return null;
        var parts = m[2].split(/\s*,\s*|\s+and\s+/);
        var keys = [], vals = [];
        for (var i = 0; i < parts.length; i++) {
            var p = /^(-?[\d,]+(?:\.\d+)?%?)\s+(.+)$/.exec(parts[i].trim());   // "196 households"
            if (!p) return null;
            vals.push(p[1]);
            keys.push(p[2].toLowerCase());
        }
        return { label: m[1].replace(/\*\*/g, '').trim(), keys: keys, vals: vals };
    }

    /* "- 4847: ABELLA, GRACE N. (Female). No relationship is recorded."  ->  one row of people */
    function personItem(line) {
        var m = /^\s*(?:[-*•]|\d+[.)])\s+(?:person\s+)?#?(\d+)\s*[:—–-]\s+(.+?)\s*\((male|female)\)\s*[.,;:—–-]*\s*(.*)$/i.exec(line.replace(/\*\*/g, ''));
        return m ? { id: m[1], name: m[2], sex: titleCase(m[3].toLowerCase()), rest: m[4].trim() } : null;
    }

    /* "- Sex: Male" or "- Household 1808, Barangay Concepcion"  ->  one Field / Details row */
    function fieldItem(line) {
        var t = line.replace(/\*\*/g, '');
        var m = /^\s*[-*•]\s+([A-Za-z][^:|]{0,39}?)\s*:\s+(.+?)\s*$/.exec(t)
             || /^\s*[-*•]\s+(Household)\s+(#?\d+.*?)\s*$/i.exec(t);
        return m ? { key: m[1], val: m[2] } : null;
    }

    /* Every following line that the same reader understands */
    function takeRun(lines, start, read) {
        var items = [];
        for (var j = start; j < lines.length; j++) {
            var it = read(lines[j]);
            if (!it) break;
            items.push(it);
        }
        return items;
    }

    function tableLines(head, rows) {
        var row = function (c) { return '| ' + c.map(function (v) { return String(v).replace(/\|/g, '/'); }).join(' | ') + ' |'; };
        return [row(head), '|' + new Array(head.length + 1).join('---|')].concat(rows.map(row));
    }

    function peopleTable(items) {
        var none  = /^no relationship (?:is )?recorded\.?$/i;
        var isRel = /^relationship(?: to head)?\s*:\s*([^.;]+)\.?$/i;
        var onlyRel = items.every(function (x) { return !x.rest || none.test(x.rest) || isRel.test(x.rest); });
        return tableLines(['ID', 'Name', 'Sex', onlyRel ? 'Relationship' : 'Details'], items.map(function (x) {
            var m = isRel.exec(x.rest);
            var last = none.test(x.rest) ? 'Not recorded' : (onlyRel && m ? m[1] : x.rest);
            return [x.id, x.name, x.sex, last || '—'];
        }));
    }

    function titleCase(s) { return s.replace(/\b\w/g, function (c) { return c.toUpperCase(); }); }

    function firstColumnName(context) {
        var t = context.toLowerCase();
        if (/barangay|brgy/.test(t))     return 'Barangay';
        if (/municipal|town|city/.test(t)) return 'Municipality';
        if (/household/.test(t))         return 'Household';
        if (/program|assistance/.test(t)) return 'Program';
        return 'Name';
    }

    function listsToTables(text) {
        var lines = String(text || '').split(/\r?\n/), out = [], i = 0;
        while (i < lines.length) {
            var first = listItem(lines[i]);
            if (first) {
                var items = [first], j = i + 1;
                while (j < lines.length) {
                    var it = listItem(lines[j]);
                    if (!it || it.keys.join('|') !== first.keys.join('|')) break;
                    items.push(it); j++;
                }
                if (items.length >= 2) {
                    var context = out.slice(-3).join(' ');
                    out.push('| ' + [firstColumnName(context)].concat(first.keys.map(titleCase)).join(' | ') + ' |');
                    out.push('|' + new Array(first.keys.length + 2).join('---|'));
                    items.forEach(function (x) { out.push('| ' + [x.label].concat(x.vals).join(' | ') + ' |'); });
                    i = j;
                    continue;
                }
            }
            var people = takeRun(lines, i, personItem);
            if (people.length) {
                out = out.concat(peopleTable(people));
                i += people.length;
                continue;
            }
            var fields = takeRun(lines, i, fieldItem);
            if (fields.length >= 2) {
                out = out.concat(tableLines(['Field', 'Details'], fields.map(function (x) { return [x.key, x.val]; })));
                i += fields.length;
                continue;
            }
            out.push(lines[i]); i++;
        }
        return out.join('\n');
    }

    /* Plain text, with **words** shown in bold */
    function addText(el, text) {
        String(text || '').split(/\*\*(.+?)\*\*/).forEach(function (part, i) {
            if (!part) return;
            if (i % 2) { var b = document.createElement('strong'); b.textContent = part; el.appendChild(b); }
            else el.appendChild(document.createTextNode(part));
        });
    }

    function renderAnswer(el, text) {
        text = listsToTables(text);
        var lines = String(text || '').split(/\r?\n/);
        var hasTable = lines.some(function (l, i) { return isTableLine(l) && lines[i + 1] && isSepRow(lines[i + 1]); });
        el.textContent = '';
        if (!hasTable) { addText(el, text); return; }

        el.classList.add('has-table');
        var buf = [];
        function flushText() {
            var t = buf.join('\n').replace(/^\n+|\n+$/g, '');
            buf = [];
            if (!t) return;
            var d = document.createElement('div'); d.className = 'ai-text'; addText(d, t);
            el.appendChild(d);
        }
        for (var i = 0; i < lines.length; i++) {
            if (isTableLine(lines[i]) && lines[i + 1] && isSepRow(lines[i + 1])) {
                flushText();
                var block = [lines[i], lines[i + 1]];
                i += 2;
                while (i < lines.length && isTableLine(lines[i])) { block.push(lines[i]); i++; }
                i--;
                el.appendChild(buildTable(block));
            } else {
                buf.push(lines[i]);
            }
        }
        flushText();
    }

    function welcome() {
        body.innerHTML = '';
        add('Ask me about the household records. I can check heads, duplicates, members and counts per barangay.', 'bot');
        var wrap = document.createElement('div');
        wrap.className = 'ai-chips';
        CHIPS.concat(typeof selectedId !== 'undefined' ? ['Check this household'] : []).forEach(function (t) {
            var c = document.createElement('button');
            c.type = 'button'; c.className = 'ai-chip'; c.textContent = t;
            c.addEventListener('click', function () { ask(t); });
            wrap.appendChild(c);
        });
        body.appendChild(wrap);
    }

    function ask(q) {
        q = (q || '').trim();
        if (!q || busy) return;
        busy = true; send.disabled = true; input.value = '';
        var chips = body.querySelector('.ai-chips'); if (chips) chips.remove();
        add(q, 'me');
        var wait = add('Thinking…', 'bot');

        var params = new URLSearchParams();
        params.append('question', q);
        // On the Household page, "this household" means the selected one
        if (typeof selectedId !== 'undefined' && selectedId !== null) params.append('household_id', selectedId);

        fetch(AI_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        })
        .then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, status: r.status, d: d }; });
        })
        .then(function (x) {
            if (x.ok && x.d.answer) {
                renderAnswer(wait, x.d.answer);
                (x.d.downloads || []).forEach(function (dl) {
                    var a = document.createElement('a');
                    a.className = 'ai-dl';
                    a.href = dl.url;
                    if (dl.blank) { a.target = '_blank'; a.rel = 'noopener'; }
                    a.innerHTML = '<i class="bi bi-' + (dl.blank ? 'printer' : 'download') + '"></i> ';
                    a.appendChild(document.createTextNode(dl.label));
                    body.appendChild(a);
                });
            }
            else { wait.className = 'ai-msg err'; wait.textContent = x.d.error || ('Request failed (HTTP ' + x.status + ').'); }
        })
        .catch(function () {
            wait.className = 'ai-msg err'; wait.textContent = 'Could not reach the server.';
        })
        .finally(function () {
            busy = false; send.disabled = false; input.focus();
            body.scrollTop += wait.getBoundingClientRect().top - body.getBoundingClientRect().top - 12;   // long answers: start at the top
        });
    }

    form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });
    document.getElementById('aiClear').addEventListener('click', function () { if (!busy) welcome(); });

    // Turning the tablet or resizing the window: keep the arrow under the AI icon
    window.addEventListener('resize', function () {
        if (modal.classList.contains('show')) pointArrow(document.getElementById('aiArrow'), document.getElementById('aiDialog'), btn);
    });

    btn.addEventListener('click', function () {
        var iconEl = this;
        if (!body.children.length) welcome();
        bootstrap.Modal.getOrCreateInstance(modal, { backdrop: false, keyboard: true }).show();
        modal.addEventListener('shown.bs.modal', function once() {
            pointArrow(document.getElementById('aiArrow'), document.getElementById('aiDialog'), iconEl);
            input.focus();
            modal.removeEventListener('shown.bs.modal', once);
        });
    });
})();
</script>
<?php endif; ?>

<script>
(function(){
    var _alterCache = [];

    function ft(d){
        if(!d) return '—';
        var t  = new Date(d.replace(' ','T')),
            h  = t.getHours(), mi = t.getMinutes(), s = t.getSeconds(),
            ap = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        return h + ':' + String(mi).padStart(2,'0') + ':' + String(s).padStart(2,'0') + ' ' + ap;
    }

    function fd(d){
        if(!d) return '—';
        var t = new Date(d.replace(' ','T'));
        return t.toLocaleDateString('en-PH', { month:'short', day:'numeric', year:'numeric' });
    }

   function escMsg(s){
       var d = document.createElement('div');
       d.appendChild(document.createTextNode(s == null ? '' : String(s)));
       return d.innerHTML;
   }

    function updateBadges(){
        var notifBadge = document.getElementById('notifBadge');
        var notifCount = document.getElementById('notifModalCount');
        var total = _alterCache.length;
        if (notifBadge){
            if (total){
                var label = total > 9 ? '9+' : String(total);
                notifBadge.textContent   = label;
                notifBadge.classList.toggle('multi', label.length > 1);
                notifBadge.style.display = 'flex';
            } else {
                notifBadge.style.display = 'none';
            }
        }
        if (notifCount) notifCount.textContent = total ? total : '';
        var clearBtn = document.getElementById('notifClearAll');
        if (clearBtn) clearBtn.style.display = total ? '' : 'none';
    }

    function prettyField(field){
        return field.replace(/_/g, ' ').replace(/\b\w/g, function(c){ return c.toUpperCase(); });
    }

    function prettyValue(v){
        if (v === null || v === undefined || v === '') return '(empty)';
        return v;
    }

    function buildDetailTable(a){
        if (!a.detail || !a.detail.length) {
            return '<div style="padding:16px;font-size:.8rem;color:#94a3b8;">No field-level detail available for this entry.</div>';
        }

        var rowsHtml = a.detail.map(function(d){
            var label = prettyField(d.field);
            var valueHtml;

            if (a.action === 'INSERT') {
                valueHtml = '<span style="color:#16a34a;font-weight:600;">' + escMsg(prettyValue(d.new)) + '</span>';
            } else if (a.action === 'DELETE') {
                valueHtml = '<span style="color:#dc2626;text-decoration:line-through;">' + escMsg(prettyValue(d.old)) + '</span>';
            } else if (d.changed) {
                valueHtml = '<span style="color:#9ca3af;text-decoration:line-through;">' + escMsg(prettyValue(d.old)) + '</span>'
                    + '<span style="color:#9ca3af;margin:0 4px;">→</span>'
                    + '<span style="color:#16a34a;font-weight:700;">' + escMsg(prettyValue(d.new)) + '</span>';
            } else {
                valueHtml = '<span style="color:#9ca3af;">' + escMsg(prettyValue(d.old)) + '</span>';
            }

            return '<div style="display:flex;flex-direction:column;gap:2px;padding:8px 12px;text-align:left;">'
                + '<span style="font-size:.66rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#9ca3af;">' + escMsg(label) + '</span>'
                + '<span style="font-size:.8rem;">' + valueHtml + '</span>'
                + '</div>';
        }).join('');

        return '<div style="display:flex;flex-direction:column;max-height:380px;overflow-y:auto;padding:8px 16px 16px;">'
            + rowsHtml
            + '</div>';
    }

    function openAlterationModal(a){
        var actionLabel = { INSERT: 'Insert', UPDATE: 'Update', DELETE: 'Delete' }[a.action] || a.action;
        var actionColor = { INSERT: '#16a34a', UPDATE: '#ca8a04', DELETE: '#dc2626' }[a.action] || '#676f7e';
        var tableLabel  = (a.table_name || '').replace(/s$/, '') || 'record';

        var typeLabel = a.table_name === 'received_benefits' ? 'Assistance'
              : a.table_name === 'persons'           ? 'Person'
              : a.table_name === 'household_map'     ? 'House on the map'
              : a.table_name === 'map_shapes'        ? 'Map border'
              : tableLabel;

        var headerHtml = '<div style="border-bottom:1px solid #dcdcde;">'
            + '<div style="display:flex;align-items:center;gap:6px;justify-content:center;padding:14px 16px 14px;font-size:.78rem;color:#6b6a66;">'
            + '<span><i class="bi bi-display"></i> ' + escMsg(a.device_name || 'Unnamed device') + '</span>'
            + '<span>&middot;</span>'
            + '<span style="font-weight:700;color:' + actionColor + ';">' + actionLabel.toUpperCase() + '</span>'
            + '<span>' + escMsg(typeLabel) + '</span>'
            + '<span>&middot;</span>'
            + '<span>' + fd(a.created_at) + ' &middot; ' + ft(a.created_at) + '</span>'
            + '</div></div>';

        Swal.fire({
            title: 'Data Change Detail',
            html: headerHtml + buildDetailTable(a),
            width: '520px',
            heightAuto: false,
            showConfirmButton: false,
            padding: '1.25em 0 0',
            customClass: { popup: 'sp-fit-alert', htmlContainer: 'sp-no-padding' }
        });
    }

    function renderAlterations(rows) {
        var alterBody = document.getElementById('alterBody');
        if (!alterBody) return;

        _alterCache = rows;

        if (!rows.length) {
            alterBody.innerHTML = '<div class="text-center text-muted py-4"><small>No recent data changes.</small></div>';
            updateBadges();
            return;
        }

        var html = '<div style="padding:8px 14px 4px;font-size:.7rem;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.05em;">Recent data changes</div>';
        rows.forEach(function(a){
            var device      = a.device_name || 'Unnamed device';
            var actionColor = { INSERT: '#16a34a', UPDATE: '#ca8a04', DELETE: '#dc2626' }[a.action] || '#676f7e';
            var actionIcon  = { INSERT: 'plus-circle', UPDATE: 'pencil-square', DELETE: 'trash3' }[a.action] || 'pencil-square';

            html += '<div class="alter-row" data-id="' + a.id + '">'
                + '<div class="alter-icon" style="color:' + actionColor + '; padding-right: 10px;">'
                + '<i class="bi bi-' + actionIcon + '"></i></div>'
                + '<div class="alter-content">'
                + '<div style="display:flex;align-items:center;gap:6px;">'
                + '<i class="bi bi-display" style="font-size:.7rem;color:#676f7e;"></i>'
                + '<span style="font-size:.8rem;font-weight:700;color:#1e1e1e;">' + escMsg(device) + (Number(a.is_mine) ? ' (You)' : '') + '</span>'
                + '</div>'
                + '<div style="font-size:.7rem;color:#94a3b8;margin-top:3px;">'
                + '<i class="bi bi-clock" style="font-size:.62rem;"></i> ' + fd(a.created_at) + ' &middot; ' + ft(a.created_at) + '</div>'
                + '</div>'
                + '<button class="alter-remove-btn" data-id="' + a.id + '" title="Dismiss" style="background:none;border:none;padding:4px;cursor:pointer;flex-shrink:0;line-height:1;">'
                +   '<i class="bi bi-x-lg" style="font-size:.75rem;"></i>'
                + '</button>'
                + '</div>';
        });

        alterBody.innerHTML = html;

        alterBody.querySelectorAll('.alter-row').forEach(function(row){
            row.addEventListener('click', function(){
                var id = this.dataset.id;
                var item = _alterCache.find(function(x){ return String(x.id) === String(id); });
                if (item) openAlterationModal(item);
            });
        });

        alterBody.querySelectorAll('.alter-remove-btn').forEach(function(btn){
            btn.addEventListener('click', function(e){
                e.stopPropagation();
                var id  = this.dataset.id;
                var row = this.closest('.alter-row');

                _alterCache = _alterCache.filter(function(x){ return String(x.id) !== String(id); });
                _syncSeq++;           // invalidate any in-flight sync
                updateBadges();

                fetch('/backend/users/dismiss_alteration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'id=' + encodeURIComponent(id)
                }).catch(function(){});

                if (row){
                    row.style.transition = 'opacity .2s, max-height .2s';
                    row.style.overflow   = 'hidden';
                    row.style.opacity    = '0';
                    row.style.maxHeight  = row.offsetHeight + 'px';
                    setTimeout(function(){
                        row.style.maxHeight = '0';
                        row.style.padding   = '0';
                        setTimeout(function(){
                            row.remove();
                            if (!_alterCache.length) renderAlterations([]);   // show "No recent data changes."
                        }, 200);
                    }, 10);
                }
            });
        });

        updateBadges();
    }

    var _clearing = false;
    var _syncSeq  = 0;

    function syncAlterations(){
        if (_clearing) return;
        var seq = ++_syncSeq;
        fetch('/backend/users/check_alterations.php')
            .then(function(r){ return r.json(); })
            .then(function(data){
                if (_clearing || seq !== _syncSeq) return;  // stale response, drop it
                if (!Array.isArray(data)) return;           // session expired / error object
                renderAlterations(data);
            })
            .catch(function(e){ console.error('syncAlterations error:', e); });
    }

    var notifBtn = document.getElementById('notifBtn');
    if (notifBtn) {
        syncAlterations();
        setInterval(syncAlterations, 15000);

        notifBtn.addEventListener('click', function(){
            syncAlterations();
            var iconEl = this;
            var el = document.getElementById('notifModal');
            bootstrap.Modal.getOrCreateInstance(el, {backdrop: false, keyboard: false}).show();
            el.addEventListener('shown.bs.modal', function once(){
                pointArrow(document.getElementById('notifArrow'), document.getElementById('notifDialog'), iconEl);
                el.removeEventListener('shown.bs.modal', once);
            });
        });
    }

    var clearAllBtn = document.getElementById('notifClearAll');
    if (clearAllBtn) {
        clearAllBtn.addEventListener('click', function () {
            var ids = _alterCache.map(function (x) { return x.id; });
            if (!ids.length) return;

            clearAllBtn.disabled = true;
            _clearing = true;
            _syncSeq++;               // invalidate any sync request already in flight
            renderAlterations([]);    // empties the list and the badge right away

            Promise.all(ids.map(function (id) {
                return fetch('/backend/users/dismiss_alteration.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'id=' + encodeURIComponent(id)
                }).then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                }).catch(function (e) {
                    console.error('dismiss failed for id', id, e);
                });
            })).then(function () {
                _clearing = false;    // release only after all requests finish
                clearAllBtn.disabled = false;
                syncAlterations();    // picks up anything beyond the 30 shown, or anything that failed
            });
        });
    }
})();
</script>

<script>
(function () {
    var IDLE_MS = 60 * 60 * 1000;   // 1 hour
    var KEY = 'lastActivity';
    var lastWrite = 0;

    function mark() {
        var now = Date.now();
        if (now - lastWrite < 5000) return;   // throttle writes
        lastWrite = now;
        try { localStorage.setItem(KEY, String(now)); } catch (e) {}
    }
    ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, mark, { passive: true });
    });
    mark();

    setInterval(function () {
        var last = parseInt(localStorage.getItem(KEY) || '0', 10);
        if (last && Date.now() - last > IDLE_MS) {
            fetch('/logout.php?clear_only=1', { method: 'POST', keepalive: true })
                .finally(function () { window.location.href = '/logout.php?timeout=1'; });
        }
    }, 30000);
})();
</script>

<script>
(function () {
    var btn = document.getElementById('reportNavBtn');
    if (!btn) return;

    function openReport() {
        var el = document.getElementById('residentReportModal');
        if (el) {
            bootstrap.Modal.getOrCreateInstance(el).show();
        } else {
            // Not on the dashboard: go there and open the modal
            window.location.href = '/backend/pages/index.php?report=1';
        }
    }

    btn.addEventListener('click', openReport);

    // Arrived from another page with ?report=1: open the modal, then clean the URL
    if (new URLSearchParams(window.location.search).get('report') === '1') {
        document.addEventListener('DOMContentLoaded', function () {
            if (document.getElementById('residentReportModal')) {
                openReport();
                history.replaceState(null, '', window.location.pathname);
            }
        });
    }
})();
</script>

<?php
/**
 * includes/report_modal.php
 * Generate Report modal: HTML + CSS + JS in one file.
 *
 * Usage (in the page, AFTER the jQuery / Bootstrap / SweetAlert <script> tags,
 * just before </body>):
 *
 *     <?php include __DIR__ . '/../../includes/report_modal.php'; ?>
 *
 * Variables the page must define before including this file:
 *   $reportJson     JSON string of the report rows (built in the single pass)
 *   $municipalities array of municipality names
 *   $programs       array of program names
 *
 * Optional (used if present): window.sharedLocationData in the page JS
 *   (municipality => [barangays]). If missing, the Barangay filter stays empty.
 */
if (!isset($reportJson, $municipalities, $programs)) {
    echo '<!-- report_modal.php: $reportJson, $municipalities and $programs must be defined first -->';
    return;
}
?>

<style>
/* ── Generate Report modal ── */
.report-panel-left { width:210px; min-width:200px; border-right:1px solid var(--line, #dcdcde); padding:14px 12px; background:var(--panel, #f6f7f7); overflow-y:auto; flex-shrink:0; }
.report-panel-right { flex:1; padding:14px 16px; overflow-y:auto; background:#fff; }
.panel-section-title { font-size:.82rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:var(--muted, #6b6a66); margin-bottom:8px; display:flex; align-items:center; gap:5px; }
#fontSizeBadge { font-size:.95rem; padding:3px 10px; border-radius:2px; color:#fff; font-weight:700; transition:background .3s; min-width:52px; text-align:center; }
#fontSizeNote { font-size:.87rem; transition:color .3s; }
.hr-full-bleed { margin-left:-16px; margin-right:-16px; }

/* Bigger, readable text inside the modal */
#residentReportModal .form-label { font-size:.9rem !important; }
#residentReportModal .form-select-sm,
#residentReportModal .form-control-sm { font-size:.9rem !important; }
#residentReportModal .form-check-label { font-size:.95rem !important; }
#residentReportModal #columnCheckboxes .form-check-label { font-size:.9rem !important; }

/* Normal input borders (light gray, rounded, soft focus) */
#residentReportModal .form-control,
#residentReportModal .form-select {
    border: 1px solid #ced4da;
    border-radius: .375rem;
}
#residentReportModal .form-control:focus,
#residentReportModal .form-select:focus {
    border-color: #86b7fe;
    box-shadow: 0 0 0 .2rem rgba(38,49,253,.15);
}

@media (max-width:991px) {
    #residentReportModal .modal-dialog { max-width:calc(100% - 1rem) !important; margin:.5rem auto; }
}
@media (max-width:767px) {
    #residentReportModal .modal-body { flex-direction:column !important; overflow-y:auto !important; }
    .report-panel-left { width:100%; min-width:0; border-right:none; border-bottom:1px solid var(--line, #dcdcde); max-height:190px; }
    .report-panel-right { overflow-y:visible; }
    #residentReportModal .report-panel-right > div[style*="grid-template-columns"] { grid-template-columns:1fr !important; }
    #residentReportModal .modal-footer { flex-wrap:wrap; }
    #residentReportModal .modal-footer .me-auto { margin-right:0 !important; }
}
</style>

<!-- ══════════════════════════════════════════════════════════════════
     RESIDENT REPORT MODAL
═══════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="residentReportModal" tabindex="-1" style="z-index:1055;">
    <div class="modal-dialog modal-dialog-centered" style="max-width:900px; width:auto;">
        <div class="modal-content" style="min-height:520px; display:flex; flex-direction:column;">

            <div class="modal-header py-2 flex-shrink-0" style="background:#2631fd; border:none;">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="bi bi-file-earmark-bar-graph"></i> Generate Report
                    <span class="badge bg-white text-primary ms-1" style="font-size:.75rem; border-radius:2px;">
                        <span id="reportVisibleCount">0</span> shown
                    </span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-0 d-flex flex-grow-1" style="overflow:hidden; min-height:400px;">

                <!-- LEFT PANEL: Column checkboxes -->
                <div class="report-panel-left">
                    <div class="panel-section-title"><i class="bi bi-layout-three-columns"></i> Columns</div>
                    <div class="d-flex gap-1 mb-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="colSelectAll" style="font-size:.8rem;">All</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="colSelectNone" style="font-size:.8rem;">None</button>
                    </div>
                    <div id="columnCheckboxes" style="display:flex; flex-direction:column; gap:3px;"></div>
                </div>

                <!-- RIGHT PANEL: Meters + filters -->
                <div class="report-panel-right">

                    <div class="mt-2" style="display:grid;grid-template-columns:130px 1fr;gap:6px 10px;align-items:center;font-size:.9rem;color:#6c757d;">

                        <span style="white-space:nowrap;">Column usage:</span>
                        <div class="d-flex align-items-center gap-2">
                            <div style="flex:1;height:6px;background:#e9ecef;overflow:hidden;">
                                <div id="colMeterFill" style="height:100%;width:0%;transition:width .3s,background .3s;"></div>
                            </div>
                            <span id="colMeterPct" style="min-width:32px;text-align:right;font-weight:600;">0%</span>
                            <span id="colMeterText" style="white-space:nowrap;"></span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-fonts me-1"></i>Est. font size:</span>
                        <div class="d-flex align-items-center gap-2">
                            <span id="fontSizeBadge" style="background:#198754;">10 pt</span>
                            <span id="fontSizeNote"></span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-phone-landscape me-1"></i>Orientation:</span>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <div class="form-check form-check-inline mb-0">
                                <input class="form-check-input" type="radio" name="reportOrientation" id="orientLandscape" value="L" checked>
                                <label class="form-check-label" for="orientLandscape">Landscape</label>
                            </div>
                            <div class="form-check form-check-inline mb-0">
                                <input class="form-check-input" type="radio" name="reportOrientation" id="orientPortrait" value="P">
                                <label class="form-check-label" for="orientPortrait">Portrait</label>
                            </div>
                            <span id="orientWarn" style="font-size:.85rem;color:#fd7e14;display:none;">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Columns may be clipped in portrait
                            </span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-sliders me-1"></i>Font size override:</span>
                        <div class="d-flex align-items-center gap-2">
                            <select id="fontSizeOverride" class="form-select form-select-sm" style="max-width:110px;">
                                <option value="">Auto</option>
                                <?php foreach ([3,4,5,6,7,8,9,10,11,12,13,14,16] as $fs): ?>
                                    <option value="<?= $fs ?>"><?= $fs ?> pt</option>
                                <?php endforeach; ?>
                            </select>
                            <span style="font-size:.85rem;color:#9ca3af;">Leave Auto to let the PDF pick the best size</span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-card-heading me-1"></i>Report Title:</span>
                        <div>
                            <input type="text" id="reportTitleInput" class="form-control form-control-sm mb-2"
                                value="ALL RESIDENTS" placeholder="ALL RESIDENTS" style="max-width:280px;">
                        </div>
                    </div>

                    <div id="colWarningBanner" class="mt-2" style="display:none;">
                        <div id="colWarningInner" class="d-flex align-items-start gap-2 p-2 rounded" style="font-size:.9rem;">
                            <i id="colWarningIcon" class="bi" style="font-size:1rem;flex-shrink:0;margin-top:1px;"></i>
                            <div>
                                <div id="colWarningTitle" class="fw-semibold mb-1"></div>
                                <div id="colWarningSub" style="opacity:.85;"></div>
                            </div>
                        </div>
                    </div>

                    <hr class="hr-full-bleed">

                    <div class="panel-section-title"><i class="bi bi-funnel-fill"></i> Filters</div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Municipality</label>
                            <select id="reportMuniFilter" class="form-select form-select-sm">
                                <option value="">All Municipalities</option>
                                <?php foreach ($municipalities as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Barangay</label>
                            <select id="reportBrgyFilter" class="form-select form-select-sm" disabled>
                                <option value="">All Barangays</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Program</label>
                            <select id="reportAssistFilter" class="form-select form-select-sm">
                                <option value="">All Programs</option>
                                <?php foreach ($programs as $pg): ?>
                                    <option value="<?= htmlspecialchars($pg) ?>"><?= htmlspecialchars($pg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Sex</label>
                            <select id="reportSexFilter" class="form-select form-select-sm">
                                <option value="">All</option>
                                <option value="MALE">Male</option>
                                <option value="FEMALE">Female</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Date From</label>
                            <input type="date" id="reportDateFrom" class="form-control form-control-sm">
                        </div>
                        <div class="col-6 mb-2">
                            <label class="form-label fw-semibold mb-1">Date To</label>
                            <input type="date" id="reportDateTo" class="form-control form-control-sm">
                        </div>
                    </div>

                    <hr class="hr-full-bleed">

                    <div class="d-flex flex-column gap-2">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportSpgFilter">
                            <label class="form-check-label fw-semibold" for="reportSpgFilter">
                                <i class="bi bi-person-check-fill text-success me-1"></i> SPG Voters Only
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportAssistOnlyFilter">
                            <label class="form-check-label fw-semibold" for="reportAssistOnlyFilter">
                                <i class="bi bi-gift-fill text-warning me-1"></i> With Assistance Only
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportHouseholdFilter">
                            <label class="form-check-label fw-semibold" for="reportHouseholdFilter">
                                <i class="bi bi-house-fill text-primary me-1"></i> Group by Household
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportHighlightHeadFilter">
                            <label class="form-check-label fw-semibold" for="reportHighlightHeadFilter">
                                <i class="bi bi-highlighter text-warning me-1"></i> Highlight Family Head
                            </label>
                        </div>
                    </div>
                </div><!-- /.report-panel-right -->

            </div><!-- /.modal-body -->

            <div class="modal-footer py-2 flex-shrink-0 gap-2" style="border-top:1px solid #dee2e6;">
                <button type="button" class="btn btn-sm btn-outline-danger me-auto d-flex align-items-center gap-1" id="reportResetBtn">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset Filters
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary d-flex align-items-center gap-1" id="reportClearDates">
                    <i class="bi bi-x-circle"></i> Clear Dates
                </button>
                <button type="button" id="reportPrintBtn" class="btn btn-sm btn-outline-primary d-flex align-items-center gap-1">
                    <i class="bi bi-printer-fill"></i> Print PDF
                </button>
                <button type="button" id="reportExcelBtn" class="btn btn-sm btn-outline-success d-flex align-items-center gap-1">
                    <i class="bi bi-file-earmark-excel"></i> Export CSV
                </button>
            </div>

        </div>
    </div>
</div><!-- /#residentReportModal -->

<!-- Report data: inert JSON, parsed only when the modal is first opened -->
<script type="application/json" id="reportData"><?= $reportJson ?></script>

<script>
(function () {
    'use strict';

    // Local helpers (kept inside this closure so they never clash with the page's own)
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const readJson = id => JSON.parse(document.getElementById(id).textContent || '[]');

    const locationData  = window.sharedLocationData || {};
    let pdfCritical     = false;   // set by the font probe
    const isPortraitNow = () => document.querySelector('input[name="reportOrientation"]:checked')?.value === 'P';
    const maxSafeCols   = () => Math.floor(((isPortraitNow() ? 210 : 297) - 12) / 8);
    const warnThreshold = () => Math.ceil(maxSafeCols() * 0.80);

    const HEADERS = ['#','Full Name','Purok','Barangay','Municipality','Province','Sex','Birthday','Age',
                     'Civil Status','Relationship','Education','Occupation','Religion','Cellphone','Course',
                     'Status','Remarks','SPG','Assistance','Date Received'];

    const COLUMNS = [
        { idx:0,  label:'#',                      locked:true  },
        { idx:1,  label:'Full Name',              locked:true  },
        { idx:2,  label:'Purok',                  locked:false },
        { idx:3,  label:'Barangay',               locked:false },
        { idx:4,  label:'Municipality',           locked:false },
        { idx:5,  label:'Province',               locked:false },
        { idx:6,  label:'Sex',                    locked:false },
        { idx:7,  label:'Birthday',               locked:false },
        { idx:8,  label:'Age',                    locked:false },
        { idx:9,  label:'Civil Status',           locked:false },
        { idx:10, label:'Relationship',           locked:false },
        { idx:11, label:'Educational Attainment', locked:false },
        { idx:12, label:'Occupation',             locked:false },
        { idx:13, label:'Religion',               locked:false },
        { idx:14, label:'Cellphone No',           locked:false },
        { idx:15, label:'Course',                 locked:false },
        { idx:16, label:'Status',                 locked:false },
        { idx:17, label:'Remarks',                locked:false },
        { idx:18, label:'SPG',                    locked:false },
        { idx:19, label:'Assistance',             locked:false },
        { idx:20, label:'Date Received',          locked:false },
    ];

    /* Row = { c:[col1..col20], h, d, s, a, x, n } */
    let REPORT = null;
    let reportView = [];
    const cellVal = (row, ci) => ci === 0 ? String(row._i ?? '') : (row.c[ci - 1] ?? '');

    let visibleCols = new Set(COLUMNS.map(c => c.idx));
    const colCheckboxesEl = document.getElementById('columnCheckboxes');

    function buildColumnCheckboxes() {
        colCheckboxesEl.innerHTML = '';
        COLUMNS.forEach(col => {
            const wrapper = document.createElement('div');
            wrapper.className = 'form-check mb-0';
            wrapper.innerHTML = `
                <input class="form-check-input col-check" type="checkbox"
                    id="col_check_${col.idx}" value="${col.idx}"
                    ${visibleCols.has(col.idx) ? 'checked' : ''}
                    ${col.locked ? 'disabled' : ''}>
                <label class="form-check-label" for="col_check_${col.idx}"
                    style="cursor:${col.locked ? 'default' : 'pointer'};color:${col.locked ? '#aaa' : '#333'};">
                    ${col.label}
                </label>`;
            colCheckboxesEl.appendChild(wrapper);
        });
    }

    function syncVisibleColsFromCheckboxes() {
        visibleCols = new Set();
        colCheckboxesEl.querySelectorAll('.col-check').forEach(cb => {
            if (cb.checked) visibleCols.add(parseInt(cb.value));
        });
        COLUMNS.filter(c => c.locked).forEach(c => visibleCols.add(c.idx));
    }

    document.getElementById('colSelectAll').addEventListener('click', function () {
        colCheckboxesEl.querySelectorAll('.col-check:not([disabled])').forEach(cb => cb.checked = true);
        syncVisibleColsFromCheckboxes();
        onColumnChange();
    });
    document.getElementById('colSelectNone').addEventListener('click', function () {
        colCheckboxesEl.querySelectorAll('.col-check:not([disabled])').forEach(cb => cb.checked = false);
        syncVisibleColsFromCheckboxes();
        onColumnChange();
    });
    colCheckboxesEl.addEventListener('change', function (e) {
        if (e.target.classList.contains('col-check')) {
            syncVisibleColsFromCheckboxes();
            onColumnChange();
        }
    });

    document.getElementById('residentReportModal').addEventListener('shown.bs.modal', function () {
        if (REPORT === null) REPORT = readJson('reportData');
        buildColumnCheckboxes();
        filterReportTable();
        onColumnChange();
    });

    const colMeterFill     = document.getElementById('colMeterFill');
    const colMeterPct      = document.getElementById('colMeterPct');
    const colMeterText     = document.getElementById('colMeterText');
    const colWarningBanner = document.getElementById('colWarningBanner');
    const colWarningInner  = document.getElementById('colWarningInner');
    const colWarningIcon   = document.getElementById('colWarningIcon');
    const colWarningTitle  = document.getElementById('colWarningTitle');
    const colWarningSub    = document.getElementById('colWarningSub');
    const fontSizeBadge    = document.getElementById('fontSizeBadge');
    const fontSizeNote     = document.getElementById('fontSizeNote');
    const fontOverrideEl   = document.getElementById('fontSizeOverride');

    document.querySelectorAll('input[name="reportOrientation"]').forEach(el => {
        el.addEventListener('change', function () {
            updateColumnMeter();
            const orientWarn = document.getElementById('orientWarn');
            if (this.value === 'P') {
                orientWarn.style.display = colWarningBanner.style.display !== 'none' ? '' : 'none';
            } else {
                orientWarn.style.display = 'none';
            }
            scheduleFontProbe();
        });
    });

    let fontProbeTimer = null;

    function onColumnChange() {
        updateColumnMeter();
        scheduleFontProbe();
    }

    function updateColumnMeter() {
        const maxCols = maxSafeCols();
        const warnAt  = warnThreshold();
        const checked = document.querySelectorAll('#columnCheckboxes .col-check:checked').length;
        const pct     = Math.min(100, Math.round((checked / maxCols) * 100));

        colMeterPct.textContent  = pct + '%';
        colMeterText.textContent = checked + ' / ' + maxCols + ' safe';

        const overflow = checked > maxCols || pdfCritical;
        const caution  = !overflow && checked >= warnAt;

        colMeterFill.style.width      = pct + '%';
        colMeterFill.style.background = overflow ? '#dc3545' : caution ? '#fd7e14' : '#198754';

        if (overflow) {
            colWarningBanner.style.display = '';
            colWarningInner.style.cssText  = 'background:#fee2e2;border:1px solid #dc3545;color:#7f1d1d;font-size:.9rem;display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:2px;';
            colWarningIcon.className       = 'bi bi-exclamation-triangle-fill';
            if (checked > maxCols) {
                colWarningTitle.textContent = `Too many columns (${checked}) — font will be forced smaller`;
                colWarningSub.textContent   = `Safe maximum for A4 ${isPortraitNow() ? 'Portrait' : 'Landscape'} is ${maxCols} columns. Remove columns or use a wider paper size.`;
            } else {
                colWarningTitle.textContent = `Text is too small to read with ${checked} columns`;
                colWarningSub.textContent   = 'Remove wide columns (Remarks, Occupation, Education) or switch to Landscape.';
            }
        } else if (caution) {
            colWarningBanner.style.display = '';
            colWarningInner.style.cssText  = 'background:#fff3cd;border:1px solid #fd7e14;color:#6b3700;font-size:.9rem;display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:2px;';
            colWarningIcon.className       = 'bi bi-exclamation-circle-fill';
            colWarningTitle.textContent    = `Approaching column limit (${checked} of ${maxCols} safe)`;
            colWarningSub.textContent      = 'Readability may decrease. Consider removing low-priority columns.';
        } else {
            colWarningBanner.style.display = 'none';
        }
    }

    function applyManualFont() {
        const fs = parseFloat(fontOverrideEl.value);
        pdfCritical = false;
        updateColumnMeter();
        fontSizeBadge.textContent      = fs + ' pt (manual)';
        fontSizeBadge.style.background = fs < 6 ? '#dc3545' : fs < 7 ? '#fd7e14' : '#198754';
        fontSizeNote.style.color       = fs < 6 ? '#dc3545' : fs < 7 ? '#fd7e14' : '#6c757d';
        fontSizeNote.textContent       = fs < 6 ? 'Manual size — may be too small to read' : 'Manual size — the PDF will use this';
    }

    function scheduleFontProbe() {
        if (fontOverrideEl.value) { clearTimeout(fontProbeTimer); applyManualFont(); return; }
        clearTimeout(fontProbeTimer);
        fontSizeBadge.textContent      = '…';
        fontSizeBadge.style.background = '#6c757d';
        fontSizeNote.textContent       = '';

        fontProbeTimer = setTimeout(function () {
            const colIdxs = getVisibleColIdxs();
            const headers = colIdxs.map(ci => HEADERS[ci] || '').filter(Boolean);

            if (headers.length === 0) { fontSizeBadge.textContent = '—'; return; }

            const rowsData = reportView.slice(0, 80).map(row => colIdxs.map(ci => cellVal(row, ci)));

            const body = new URLSearchParams();
            body.append('probe',       '1');
            body.append('headers',     JSON.stringify(headers));
            body.append('rows',        JSON.stringify(rowsData));
            body.append('orientation', document.querySelector('input[name="reportOrientation"]:checked')?.value || 'L');

            fetch('/backend/reports/print_report.php', { method: 'POST', body })
                .then(r => r.json())
                .then(data => {
                    const fs = parseFloat(data.font_size);
                    fontSizeBadge.textContent = fs + ' pt';
                    pdfCritical = !!data.critical;
                    updateColumnMeter();

                    if (data.critical) {
                        const over = data.num_cols - Math.floor(data.avail / 8);
                        fontSizeBadge.style.background = '#dc3545';
                        fontSizeNote.style.color       = '#dc3545';
                        fontSizeNote.textContent       = over > 0
                            ? '\u26a0 Too small to read — remove ' + over + ' column(s)'
                            : '\u26a0 Too small to read — remove wide columns (Remarks, Occupation, Education) or fewer columns';
                    } else if (data.warning) {
                        fontSizeBadge.style.background = '#fd7e14';
                        fontSizeNote.style.color       = '#fd7e14';
                        fontSizeNote.textContent       = 'Small but printable — consider fewer columns';
                    } else {
                        fontSizeBadge.style.background = '#198754';
                        fontSizeNote.style.color       = '#6c757d';
                        fontSizeNote.textContent       = 'Good \u2014 fits comfortably on ' + data.paper;
                    }
                })
                .catch(() => {
                    fontSizeBadge.textContent      = '? pt';
                    fontSizeBadge.style.background = '#6c757d';
                    fontSizeNote.textContent       = 'Could not estimate font size';
                    fontSizeNote.style.color       = '#6c757d';
                });
        }, 350);
    }

    fontOverrideEl.addEventListener('change', scheduleFontProbe);

    // ── Filters ──────────────────────────────────────────────────────────
    const reportMuniFilter   = document.getElementById('reportMuniFilter');
    const reportBrgyFilter   = document.getElementById('reportBrgyFilter');
    const reportAssistFilter = document.getElementById('reportAssistFilter');
    const reportDateFrom     = document.getElementById('reportDateFrom');
    const reportDateTo       = document.getElementById('reportDateTo');
    const reportSpgFilter    = document.getElementById('reportSpgFilter');
    const reportAssistOnly   = document.getElementById('reportAssistOnlyFilter');
    const reportVisibleCount = document.getElementById('reportVisibleCount');

    reportMuniFilter.addEventListener('change', function () {
        reportBrgyFilter.innerHTML = '<option value="">All Barangays</option>';
        if (this.value && locationData[this.value]) {
            locationData[this.value].forEach(b => {
                const o = document.createElement('option'); o.value = b; o.textContent = b; reportBrgyFilter.appendChild(o);
            });
            reportBrgyFilter.disabled = false;
        } else {
            reportBrgyFilter.disabled = true;
        }
        filterReportTable();
    });

    [reportBrgyFilter, reportAssistFilter, reportDateFrom, reportDateTo,
     reportSpgFilter, reportAssistOnly,
     document.getElementById('reportSexFilter'),
     document.getElementById('reportHouseholdFilter')
    ].forEach(el => { if (el) el.addEventListener('change', filterReportTable); });

    document.getElementById('reportClearDates').addEventListener('click', function () {
        reportDateFrom.value = ''; reportDateTo.value = ''; filterReportTable();
    });

    document.getElementById('reportResetBtn').addEventListener('click', function () {
        reportMuniFilter.value = '';
        reportBrgyFilter.innerHTML = '<option value="">All Barangays</option>';
        reportBrgyFilter.disabled  = true;
        reportBrgyFilter.value     = '';
        reportAssistFilter.value   = '';
        reportDateFrom.value       = '';
        reportDateTo.value         = '';
        reportSpgFilter.checked    = false;
        reportAssistOnly.checked   = false;
        document.getElementById('reportHouseholdFilter').checked     = false;
        document.getElementById('reportHighlightHeadFilter').checked = false;
        document.getElementById('reportSexFilter').value             = '';
        filterReportTable();
    });

    /* Filters the in-memory array (no DOM work), sorts it, numbers it. */
    function filterReportTable() {
        if (REPORT === null) return;

        const filterMuni          = reportMuniFilter.value.trim();
        const filterBrgy          = reportBrgyFilter.value.trim();
        const filterAssist        = reportAssistFilter.value.toLowerCase().trim();
        const dateFrom            = reportDateFrom.value;
        const dateTo              = reportDateTo.value;
        const filterSpg           = reportSpgFilter.checked;
        const filterAssistOnlyVal = reportAssistOnly.checked;
        const filterHousehold     = document.getElementById('reportHouseholdFilter').checked;
        const filterSex           = (document.getElementById('reportSexFilter')?.value || '').trim();

        const matched = REPORT.filter(r => {
            if (filterMuni && r.c[3] !== filterMuni) return false;   // Municipality
            if (filterBrgy && r.c[2] !== filterBrgy) return false;   // Barangay
            if (filterAssist && !r.c[18].toLowerCase().includes(filterAssist)) return false;
            if (filterSpg && r.s !== 1) return false;
            if (filterSex && r.x !== filterSex) return false;
            if (filterAssistOnlyVal && r.a !== 1) return false;
            if (dateFrom || dateTo) {
                if (!r.d.length) return false;
                const ok = r.d.some(d => !(dateFrom && d < dateFrom) && !(dateTo && d > dateTo));
                if (!ok) return false;
            }
            return true;
        });

        let view;
        if (filterHousehold) {
            const groups = new Map();
            let orphan = 0;
            matched.forEach(r => {
                const key = r.h !== '' ? r.h : ('__orphan_' + (orphan++));
                const isHead = (r.c[9] || '').trim().toUpperCase() === 'HOUSEHOLD HEAD';
                if (!groups.has(key)) groups.set(key, { head: null, members: [] });
                if (isHead) groups.get(key).head = r; else groups.get(key).members.push(r);
            });
            const sorted = [...groups.values()].sort((a, b) =>
                ((a.head || a.members[0])?.n || '').localeCompare((b.head || b.members[0])?.n || ''));
            view = [];
            sorted.forEach(g => { if (g.head) view.push(g.head); g.members.forEach(m => view.push(m)); });
        } else {
            view = matched.slice().sort((a, b) => (a.n || '').localeCompare(b.n || ''));
        }

        view.forEach((r, i) => { r._i = i + 1; });
        reportView = view;
        if (reportVisibleCount) reportVisibleCount.textContent = view.length.toLocaleString();
        scheduleFontProbe();
    }

    function getVisibleColIdxs() {
        return [...visibleCols].sort((a, b) => a - b);
    }

    function requireAddress(action) {
        const muniVal = reportMuniFilter.value.trim();
        const brgyVal = reportBrgyFilter.value.trim();
        if (muniVal && brgyVal) return true;
        Swal.fire({
            icon: 'warning',
            title: 'Address Required',
            html: !muniVal && !brgyVal
                ? 'Please select a <b>Municipality</b> and <b>Barangay</b> before ' + action + '.'
                : !muniVal
                    ? 'Please select a <b>Municipality</b> before ' + action + '.'
                    : 'Please select a <b>Barangay</b> before ' + action + '.',
            confirmButtonColor: '#2631fd',
            confirmButtonText: 'OK'
        });
        return false;
    }

    const openPdf = blob => {
        const url = URL.createObjectURL(blob);
        window.open(url, '_blank');
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    };

    // ── Print PDF ────────────────────────────────────────────────────────
    document.getElementById('reportPrintBtn').addEventListener('click', function () {
        if (!requireAddress('printing')) return;

        const colIdxs  = getVisibleColIdxs();
        const headers  = colIdxs.map(ci => HEADERS[ci] || '');
        const rowsData = reportView.map(row => colIdxs.map(ci => cellVal(row, ci)));

        // Address columns are always appended to the PDF if not already chosen
        const ADDRESS_IDXS  = [3, 4, 5].filter(ci => !colIdxs.includes(ci));
        const mergedHeaders = [...headers, ...ADDRESS_IDXS.map(ci => HEADERS[ci])];
        const mergedRows    = reportView.map((row, i) => [...rowsData[i], ...ADDRESS_IDXS.map(ci => cellVal(row, ci))]);

        const body = new URLSearchParams();
        const fontOverride = fontOverrideEl.value;
        if (fontOverride) body.append('font_size_override', fontOverride);
        body.append('rows',            JSON.stringify(mergedRows));
        body.append('headers',         JSON.stringify(mergedHeaders));
        body.append('title',           document.getElementById('reportTitleInput').value.trim() || 'ALL RESIDENTS');
        body.append('orientation',     document.querySelector('input[name="reportOrientation"]:checked')?.value || 'L');
        body.append('highlight_heads', document.getElementById('reportHighlightHeadFilter').checked ? '1' : '0');
        body.append('group_household', document.getElementById('reportHouseholdFilter').checked ? '1' : '0');

        fetch('/backend/reports/print_report.php', { method: 'POST', body })
            .then(res => {
                const ct = res.headers.get('Content-Type') || '';
                if (ct.includes('application/json')) {
                    return res.json().then(data => {
                        if (!data.error) return;
                        const tableRows = data.cols.map(c =>
                            `<tr>
                                <td style="text-align:left;padding:3px 8px;">${esc(c.header)}</td>
                                <td style="padding:3px 8px;font-size:.8rem;">${esc(c.worst)}</td>
                                <td style="padding:3px 8px;">${c.has} mm</td>
                                <td style="padding:3px 8px;color:#dc2626;">${c.needed} mm</td>
                            </tr>`
                        ).join('');

                        Swal.fire({
                            icon: 'warning',
                            title: '\u26a0 Some Columns May Be Clipped',
                            width: 680,
                            html: `
                                <p style="margin-bottom:10px;font-size:.88rem;">
                                    <b>${data.cols.length}</b> column(s) may overflow at
                                    <b>${data.font_used}pt</b> on <b>${data.paper}</b>
                                    (${data.available} mm available).
                                    You can still print — text in these columns may wrap tightly.
                                </p>
                                <table style="width:100%;border-collapse:collapse;font-size:.82rem;text-align:center;">
                                    <thead>
                                        <tr style="background:#fff3cd;">
                                            <th style="padding:4px 8px;text-align:left;">Column</th>
                                            <th style="padding:4px 8px;">Longest Value</th>
                                            <th style="padding:4px 8px;">Has (mm)</th>
                                            <th style="padding:4px 8px;">Needs (mm)</th>
                                        </tr>
                                    </thead>
                                    <tbody>${tableRows}</tbody>
                                </table>`,
                            showCancelButton: true,
                            confirmButtonColor: '#2631fd',
                            confirmButtonText: '<i class="bi bi-printer-fill me-1"></i> Print Anyway',
                            cancelButtonText: 'Cancel',
                        }).then(result => {
                            if (!result.isConfirmed) return;
                            const forceBody = new URLSearchParams(body);
                            forceBody.set('force', '1');
                            fetch('/backend/reports/print_report.php', { method: 'POST', body: forceBody })
                                .then(r => r.blob())
                                .then(openPdf)
                                .catch(() => Swal.fire('Error', 'Could not connect to the print server.', 'error'));
                        });
                    });
                }
                return res.blob().then(openPdf);
            })
            .catch(() => Swal.fire('Error', 'Could not connect to the print server.', 'error'));
    });

    // ── Export CSV ───────────────────────────────────────────────────────
    document.getElementById('reportExcelBtn').addEventListener('click', function () {
        if (!requireAddress('exporting')) return;

        const colIdxs = getVisibleColIdxs();
        const csvRows = [colIdxs.map(ci => HEADERS[ci] || '').join(',')];
        reportView.forEach(row => {
            csvRows.push(colIdxs.map(ci => {
                let t = cellVal(row, ci);
                if (t.includes(',') || t.includes('"') || t.includes('\n')) t = '"' + t.replace(/"/g, '""') + '"';
                return t;
            }).join(','));
        });
        const blob = new Blob([csvRows.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const url  = URL.createObjectURL(blob);
        const a    = document.createElement('a');
        a.href = url; a.download = 'report_export.csv'; a.click();
        URL.revokeObjectURL(url);
    });
})();
</script>