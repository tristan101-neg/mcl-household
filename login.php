<?php
// login.php — Eastern Samar Household landing page (index.php sends visitors here)

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
require_once __DIR__ . '/includes/site_content.php';
$pdo = null;
$stats = ['Households' => 0, 'Residents' => 0, 'Assistance Received' => 0];
try {
    require_once __DIR__ . '/includes/config.php';
    $pdo = getDB();
    $stats['Households']          = (int)$pdo->query("SELECT COUNT(*) FROM households")->fetchColumn();
    $stats['Residents']           = (int)$pdo->query("SELECT COUNT(*) FROM persons")->fetchColumn();
    $stats['Assistance Received'] = (int)$pdo->query("SELECT COUNT(*) FROM received_benefits")->fetchColumn();
} catch (Throwable $ex) {
    // error_log($ex->getMessage());  // uncomment to see the reason in your hosting error log
}
$maxStat = max(1, ...array_values($stats));

// "In the community" posts: the first 6 visible ones from Website Content (backend/pages/website_content.php).
// All visible posts are on records.php. No database → the built-in posts in includes/site_content.php.
$highlights = siteHighlights($pdo, true, 6);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#f11616">
<title>Eastern Samar Household</title>
<link rel="icon" type="image" href="/assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=EB+Garamond:wght@400;500&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
:root { --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --dark:#1e1e1e; --navy:#0c1a55; --panel:#f6f7f7;
        --display:'Anton','Arial Narrow',Impact,sans-serif; --serif:'EB Garamond',Georgia,serif; --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; }
html { scroll-padding-top:120px; }
body { background:#fff; color:var(--ink); font-family:var(--font); font-size:.92rem; line-height:1.6; -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }
h2.sec { font-size:1.35rem; font-weight:600; margin:0 0 16px; line-height:1.2; }
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }

/* Dark nav + sub-bar */
.topbar { background: #f11616; color:#fff; position:sticky; top:0; z-index:100; }
.topbar .wrap, .subbar .wrap { display:flex; align-items:center; gap:24px; }
.topbar .wrap { height:56px; }
.nav-brand { display:inline-flex; align-items:center; gap:10px; font-family:var(--display); font-size:1.5rem; text-transform:uppercase; color:#fff; text-decoration:none; white-space:nowrap; }
.nav-brand img { height:36px; width:auto; display:block; filter: drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff); }
.topbar a.nl, .subbar a { color:#fff; text-decoration:none; font-size:.85rem; }
.topbar a.nl:hover, .subbar a:hover { text-decoration:underline; }
.nav-sp { flex:1; }
.btn { display:inline-flex; align-items:center; justify-content:center; font:600 .85rem var(--font); padding:10px 22px; border:1px solid var(--blue); background:var(--blue); color:#fff; cursor:pointer; text-decoration:none; border-radius:2px; transition:background .15s,color .15s; }
.btn:hover { background:var(--ink); border-color:var(--ink); color:#fff; }
.btn.alt { background:#fff; color:var(--blue); }
.btn.alt:hover { background:var(--blue); color:#fff; border-color:var(--blue); }
.btn.sm { padding:8px 16px; }
.subbar { background:#2c3338; border-top:1px solid #3c434a; }
.subbar .wrap { height:48px; }
.topbar .btn:hover { background:#1a23c9; border-color:#1a23c9; color:#fff; }

/* Title block */
.title-block { padding:44px 0 28px; }
.title-block h1 { font-family:var(--serif); font-weight:400; font-size:2.6rem; line-height:1.1; }
.author { display:inline-flex; align-items:center; gap:10px; margin-top:14px; font-size:.85rem; }
.author .av { width:40px; height:40px; border-radius:50%; border:1px solid var(--blue); overflow:hidden; flex:none; }
.author .av img { display:block; width:100%; height:100%; object-fit:cover; object-position:center top; }

/* Two-column body */
.cols { display:grid; grid-template-columns:1fr 340px; gap:56px; padding-bottom:64px; }
.preview { border:1px solid var(--line); margin-bottom:36px; background:#fff; }
.preview-hero { position:relative; min-height:360px; background:linear-gradient(120deg,#0c1a55 55%,#2631fd); color:#fff; overflow:hidden; display:flex; align-items:center; }
.preview-hero .copy { position:relative; z-index:2; padding:40px; max-width:58%; }
.preview-hero h2 { font-family:var(--display); font-weight:400; font-size:clamp(2rem,5vw,3.6rem); text-transform:uppercase; line-height:.98; margin-bottom:12px; }
.preview-hero p { font-size:.88rem; opacity:.85; margin-bottom:18px; }
.preview-hero img { position:absolute; right:4%; bottom:0; height:92%; width:auto; }
.preview-feats { display:grid; grid-template-columns:repeat(3,1fr); gap:16px; padding:24px 16px; text-align:center; }
.preview-feats i { font-size:1.4rem; color:var(--blue); }
.preview-feats strong { display:block; margin-top:6px; font-size:.85rem; }
.preview-feats span { font-size:.75rem; color:var(--muted); }
.lead { font-size:.95rem; margin-bottom:36px; }
.block { margin-bottom:40px; }
.link-list { line-height:1.9; font-size:.82rem; color:var(--muted); }

/* Photo grid (Patterns-style) */
.pat-grid { display:grid; grid-template-columns:repeat(2,1fr); gap:14px; }
.pat { border:1px solid var(--line); padding:10px; background:#fff; }
.pat img { display:block; width:100%; height:300px; object-fit:cover; object-position:center top; filter:grayscale(.6); transition:filter .3s; }
.pat:hover img { filter:none; }
.pat figcaption { margin-top:8px; font-size:.75rem; color:var(--muted); }

/* Community highlight cards (clickable -> Facebook post) */
.pat.news { display:flex; flex-direction:column; color:inherit; text-decoration:none; transition:border-color .15s; }
.pat.news img { height:220px; background:#f1f1f1; }
.pat.news strong { display:block; margin-top:10px; font-size:.9rem; line-height:1.3; }
.pat.news p { margin-top:6px; font-size:.78rem; color:var(--muted); display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.pat.news .more { display:block; margin-top:auto; padding-top:8px; padding-right:12px; text-align:right; font-size:1.1rem; color:var(--blue); transition:transform .15s; }
.pat.news:hover .more { transform:translateX(4px); }
a.pat.news:hover { border-color:var(--blue); }

.map-box { border:1px solid var(--line); overflow:hidden; }

/* Sidebar */
.side h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; }
.side .box { margin-bottom:36px; }
.side p { font-size:.85rem; margin-bottom:14px; }
.btn-row { display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:18px; }
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:10px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); }
.meta td:last-child { text-align:right; }
.bars .row { display:grid; grid-template-columns:120px 1fr 56px; gap:10px; align-items:center; font-size:.78rem; padding:4px 0; }
.bars .row i { display:block; height:16px; background:var(--panel); }
.bars .row i b { display:block; height:100%; background:#e26f56; }
.bars .row span { color:var(--blue); }
.bars .row span:last-child { text-align:right; }
.crow { display:flex; gap:10px; font-size:.85rem; margin-bottom:12px; }
.crow i { color:var(--red); }
.side ul { list-style:none; font-size:.85rem; line-height:2; }

/* Prev/next bar + footer */
.pn { border-top:1px solid var(--line); }
.pn .wrap { display:flex; justify-content:space-between; padding-top:18px; padding-bottom:18px; font-size:.85rem; }
.pn a { text-decoration:none; }
.page-footer { background: var(--navy); position: relative; overflow: hidden; padding: 56px 36px 0; }
.footer-map-bg { position: absolute; top: 50%; right: -40px; transform: translateY(-50%); width: 420px; height: 420px; opacity: .14; z-index: 0; pointer-events: none; filter: grayscale(1) brightness(2); }
.footer-top { position: relative; z-index: 1; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 48px; max-width: 1300px; margin: 0 auto; padding-bottom: 48px; }
.footer-brand { max-width: 360px; }
.footer-brand img { height: 48px; margin-bottom: 20px; display: block; }
.footer-brand p { font-size: .85rem; color: rgba(255,255,255,.72); line-height: 1.7; margin-bottom: 20px; }
.footer-socials { display: flex; gap: 10px; }
.footer-socials a { width: 36px; height: 36px; background: rgba(255,255,255,.1); display: flex; align-items: center; justify-content: center; color: #fff; font-size: 1rem; text-decoration: none; transition: background .15s, color .15s; }
.footer-socials a:hover { background: var(--blue); color: #fff; }
.footer-contact h6 { font-family: var(--display); font-weight: 400; font-size: 1.5rem; letter-spacing: .02em; text-transform: uppercase; color: #fff; margin-bottom: 18px; }
.footer-contact p { font-size: .85rem; color: rgba(255,255,255,.8); line-height: 1.7; margin-bottom: 16px; }
.footer-contact p strong { color: #fff; }
.footer-contact a { color: rgba(255,255,255,.8); text-decoration: none; }
.footer-contact a:hover { color: var(--blue); }
.footer-bottom { position: relative; z-index: 1; border-top: 1px solid rgba(255,255,255,.2); margin: 0 -36px; padding: 20px 36px; display: flex; justify-content: space-between; gap: 16px; font-size: .62rem; font-weight: 700; letter-spacing:.1em; text-transform:uppercase; color:rgba(255,255,255,.75); }

.box-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:12px; }
.box-grid a { display:flex; align-items:center; gap:10px; padding:14px 16px; border:1px solid var(--line); background:#fff; color:var(--ink); text-decoration:none; font-size:.85rem; font-weight:500; line-height:1.3; transition:border-color .15s,color .15s; }
.box-grid a i { color:var(--blue); font-size:1.2rem; flex:none; }
.box-grid a:hover { border-color:var(--blue); color:var(--blue); }
.box-grid.static div { display:flex; align-items:center; gap:10px; padding:14px 16px; border:1px solid var(--line); background:#fff; color:var(--ink); font-size:.85rem; font-weight:500; line-height:1.3; cursor:default; }
.box-grid.static div i { color:var(--blue); font-size:1.2rem; flex:none; }

@media (max-width:991px) {
  .cols { grid-template-columns:1fr; gap:36px; }
  .subbar, .nav-l { display:none; }
  .preview-hero .copy { max-width:100%; padding:28px 20px 220px; }
  .preview-hero img { right:50%; transform:translateX(50%); height:200px; }
  .pat img { height:220px; }
}
@media (max-width:575px) { .title-block h1 { font-size:2rem; } .preview-feats { grid-template-columns:1fr; } .pat-grid { grid-template-columns:1fr; } }

@media (max-width: 767px) {
    .page-footer { padding: 40px 20px 0; }
    .footer-top { flex-direction: column; gap: 36px; padding-bottom: 36px; }
    .footer-map-bg { width: 280px; height: 280px; right: -60px; opacity: .1; }
    .footer-bottom { margin: 0 -20px; padding: 20px; flex-direction: column; text-align: center; }
}

/* ===== Login modal: same flat look as the registry dialogs
   (dim background, white card, title bar with a 1px line, labels above fields, footer buttons) ===== */
.modal-overlay { position:fixed; inset:0; z-index:1000; display:flex; align-items:center; justify-content:center; padding:16px; background:#00000066; opacity:0; pointer-events:none; transition:opacity .25s ease; }
.modal-overlay.open { opacity:1; pointer-events:all; }
.modal-box { width:400px; max-width:100%; max-height:calc(100vh - 32px); overflow-y:auto; background:#fff; border:1px solid var(--line); box-shadow:0 20px 50px rgba(30,30,30,.2); position:relative; transform:translateY(12px); transition:transform .25s ease; text-align:left; isolation:isolate; }
.modal-overlay.open .modal-box { transform:translateY(0); }
.lg-head { height:52px; padding:0 0 0 20px; display:flex; align-items:center; justify-content:space-between; gap:10px; border-bottom:1px solid var(--line); }
.lg-head-title { display:flex; align-items:center; gap:10px; min-width:0; }
.lg-head-title img { height:28px; width:auto; display:block; }
.modal-title { font-family:var(--font); font-weight:700; font-size:1rem; letter-spacing:.03em; text-transform:uppercase; line-height:1; color:var(--ink); margin:0; }
/* Flat close button: fills the right corner, red on hover (same as the View and Edit modals) */
.lg-x { flex:none; align-self:stretch; width:52px; margin:0; padding:0; display:flex; align-items:center; justify-content:center; border:0; border-radius:0; background:transparent; color:var(--ink); font-size:1rem; line-height:1; cursor:pointer; transition:background .12s,color .12s; }
.lg-x:hover, .lg-x:focus-visible { background:var(--red); color:#fff; outline:none; }
.modal-form-inner { padding:18px 20px 20px; }
.lg-sub { font-size:.85rem; color:var(--muted); margin:0 0 16px; }
.field-g { margin-bottom:14px; text-align:left; }
.field-w { position:relative; display:flex; flex-direction:column; gap:6px; }
.field-w label { order:-1; font-size:.72rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:var(--muted); line-height:1.2; }
.field-w:focus-within label { color:var(--blue); }
.field-w input { width:100%; height:40px; padding:0 12px; border:1px solid var(--line); border-radius:0; font:.9rem var(--font); color:var(--ink); background:#fff; outline:none; transition:border-color .15s; }
.field-w input:hover { border-color:#b8b8bc; }
.field-w input:focus { border-color:var(--blue); box-shadow:none; }
.tog-pass { position:absolute; right:0; bottom:0; width:40px; height:40px; background:none; border:none; cursor:pointer; color:var(--muted); display:flex; align-items:center; justify-content:center; }
.tog-pass:hover { color:var(--blue); }
#panePassword .field-w input#password { padding-right:44px; }
.field-g.has-error .field-w input, .field-g.has-error .field-w input:focus { border-color:var(--red); }
.field-g.has-error .field-w label { color:var(--red); }
.field-g .field-error-text { display:none; margin:8px 0 0; font-size:.8rem; color:var(--red); line-height:1.3; }
.field-g.has-error .field-error-text:not(:empty) { display:flex; align-items:center; gap:6px; }
.field-g.has-error .field-error-text:not(:empty)::before { content:'!'; flex-shrink:0; width:16px; height:16px; border-radius:50%; background:var(--red); color:#fff; font-size:.7rem; font-weight:700; display:inline-flex; align-items:center; justify-content:center; }
.modal-btn-row { display:flex; justify-content:flex-end; gap:8px; margin:0; padding:14px 20px; border-top:1px solid var(--line); }
.btn-close-modal, .btn-submit { height:40px; min-width:96px; padding:0 20px; border-radius:2px; font:600 .85rem var(--font); cursor:pointer; transition:background .12s,border-color .12s,color .12s; }
.btn-close-modal { background:#fff; color:var(--ink); border:1px solid var(--line); }
.btn-close-modal:hover { border-color:var(--ink); background:#fff; }
.btn-submit { background:var(--blue); border:1px solid var(--blue); color:#fff; }
.btn-submit:hover { background:#1a23c9; border-color:#1a23c9; }
.btn-submit:disabled { opacity:1; cursor:default; }
.btn-submit.is-loading, .btn-submit.is-loading:disabled { background:var(--blue); border:1px solid var(--blue); display:inline-flex; align-items:center; justify-content:center; }
.login-spinner { display:block; width:18px; height:18px; border:2px solid rgba(255,255,255,.35); border-top-color:#fff; border-radius:50%; animation:loginSpin .7s linear infinite; }
@keyframes loginSpin { to { transform:rotate(360deg); } }
@media (max-width:575px) { .btn-close-modal, .btn-submit { flex:1; } }

/* ===== Alerts: same layout as the login box (title bar, message, footer button) ===== */
.swal2-container.lg-alert-wrap { padding:16px; background:#00000066 !important; }
.swal2-popup.lg-alert { width:400px; max-width:100%; padding:0; display:flex; flex-direction:column; align-items:stretch; background:#fff; color:var(--ink); border:1px solid var(--line); border-radius:0; box-shadow:0 20px 50px rgba(30,30,30,.2); font-family:var(--font); overflow:hidden; }
.lg-alert .swal2-title.lg-alert-title { height:52px; margin:0; padding:0 56px 0 20px; display:flex !important; align-items:center; justify-content:flex-start; border-bottom:1px solid var(--line); font:700 1rem/1 var(--font); letter-spacing:.03em; text-transform:uppercase; text-align:left; color:var(--ink); }
.lg-alert .swal2-close.lg-alert-x { position:absolute; top:0; right:0; width:52px; height:51px; margin:0; padding:0; display:flex; align-items:center; justify-content:center; border:0; border-radius:0; background:transparent; color:var(--ink); font:1rem/1 var(--font); box-shadow:none; transition:background .12s,color .12s; z-index:2; }
.lg-alert .swal2-close.lg-alert-x:hover, .lg-alert .swal2-close.lg-alert-x:focus-visible { background:var(--red); color:#fff; box-shadow:none; }
.lg-alert .swal2-html-container.lg-alert-body { margin:0; padding:20px; font:.9rem/1.5 var(--font); text-align:left; color:var(--ink); }
.lg-alert-msg { display:flex; align-items:flex-start; gap:10px; }
.lg-alert-msg i { flex:none; width:20px; height:20px; margin-top:1px; border-radius:50%; background:var(--red); color:#fff; font:700 .8rem/1 var(--font); display:inline-flex; align-items:center; justify-content:center; }
.lg-alert .swal2-actions.lg-alert-btns { width:100%; margin:0; padding:14px 20px; justify-content:flex-end; border-top:1px solid var(--line); }
.lg-alert .lg-alert-ok:focus-visible { outline:2px solid var(--ink); outline-offset:2px; }
@media (max-width:575px) {   /* phones: slides in at the bottom, like the login sheet */
  .swal2-container.lg-alert-wrap { padding:0; grid-template-rows:auto; align-items:end; }
  .swal2-popup.lg-alert { width:100%; align-self:end; border:0; border-top:1px solid var(--line); box-shadow:0 -12px 40px rgba(30,30,30,.25); }
  .lg-alert .swal2-actions.lg-alert-btns { padding:12px 16px calc(12px + env(safe-area-inset-bottom,0px)); }
  .lg-alert .swal2-title.lg-alert-title { padding-left:16px; }
  .lg-alert .swal2-html-container.lg-alert-body { padding:18px 16px; }
}

/* Page to open after login: tiles with icon + name, one picked (blue) */
.lg-pages { margin-top:14px; }
.lg-pages-label { display:block; font-size:.72rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:var(--muted); margin-bottom:6px; }
.lg-pages-grid { display:grid; grid-template-columns:repeat(2,1fr); border:1px solid var(--line); }
.lg-page { position:relative; display:flex; align-items:center; justify-content:center; gap:6px; height:44px; padding:0 6px; font-size:.8rem; white-space:nowrap; font-weight:500; color:var(--ink); cursor:pointer; border-right:1px solid var(--line); border-bottom:1px solid var(--line); background:#fff; transition:background .12s, color .12s; user-select:none; }
.lg-page { border-bottom:0; }
.lg-page:last-child { border-right:0; }
@media (max-width:359px) {   /* very small phones: one tile per row */
  .lg-pages-grid { grid-template-columns:1fr; }
  .lg-page { border-right:0; border-bottom:1px solid var(--line); }
  .lg-page:last-child { border-bottom:0; }
}
.lg-page input { position:absolute; opacity:0; pointer-events:none; }
.lg-page i { color:var(--blue); font-size:1rem; width:18px; text-align:center; flex:none; }
.lg-page:hover { background:#f6f7ff; }
.lg-page:has(input:checked) { background:var(--blue); color:#fff; }
.lg-page:has(input:checked) i { color:#fff; }
.lg-page:has(input:focus-visible) { outline:2px solid var(--blue); outline-offset:-2px; }

.bars .row span:first-child { color:var(--ink); text-transform:uppercase; font-weight:600; letter-spacing:.03em; }

/* ===== Phones: page header + login as a bottom sheet ===== */
@media (max-width:575px) {
  .wrap { padding:0 16px; }
  .topbar .wrap { height:56px; gap:12px; padding-top:env(safe-area-inset-top,0px); }
  .nav-brand { font-size:1.25rem; gap:8px; }
  .nav-brand img { height:30px; }
  .topbar .btn.sm { padding:0 14px; height:38px; font-size:.82rem; }
  .title-block { padding:28px 0 20px; }
  .cols { gap:28px; padding-bottom:40px; }
  .preview-hero .copy { padding:24px 18px 210px; }
  .lead { margin-bottom:28px; }
  .box-grid { grid-template-columns:1fr 1fr; gap:8px; }
  .box-grid a, .box-grid.static div { padding:12px; font-size:.8rem; }
  .map-box iframe { height:280px; }

  /* Login sheet slides up from the bottom, full width */
  .modal-overlay { align-items:flex-end; padding:0; }
  .modal-box { width:100%; max-width:100%; border:0; border-top:1px solid var(--line); box-shadow:0 -12px 40px rgba(30,30,30,.25);
               max-height:calc(var(--vvh, 100dvh) - 12px); transform:translateY(100%); display:flex; flex-direction:column; overflow:hidden; }
  .modal-overlay.open .modal-box { transform:translateY(0); }
  .modal-box::before { content:''; position:absolute; top:6px; left:50%; width:40px; height:4px; margin-left:-20px; border-radius:2px; background:#d0d0d4; }
  .lg-head { flex:none; height:58px; padding:0 0 0 16px; }
  .lg-head-title { padding-top:6px; }
  .lg-x { width:58px; font-size:1.1rem; }
  #panePassword, #loginForm { display:flex; flex-direction:column; min-height:0; flex:1; }
  .modal-form-inner { flex:1; min-height:0; overflow-y:auto; -webkit-overflow-scrolling:touch; padding:16px 16px 18px; }
  /* 16px text: phones don't zoom in when a field is tapped */
  .field-w input { height:48px; font-size:16px; padding:0 14px; }
  .tog-pass { width:48px; height:48px; }
  #panePassword .field-w input#password { padding-right:52px; }
  .lg-page { height:50px; font-size:.86rem; }
  .modal-btn-row { flex:none; padding:12px 16px calc(12px + env(safe-area-inset-bottom,0px)); }
  .btn-close-modal, .btn-submit { height:48px; font-size:.9rem; }
}
/* Phones turned sideways (short screen): use the whole height */
@media (max-height:480px) and (orientation:landscape) {
  .modal-overlay { align-items:stretch; padding:0; }
  .modal-box { width:100%; max-width:520px; margin:0 auto; max-height:none; height:var(--vvh, 100dvh); display:flex; flex-direction:column; overflow:hidden; }
  #panePassword, #loginForm { display:flex; flex-direction:column; min-height:0; flex:1; }
  .modal-form-inner { flex:1; min-height:0; overflow-y:auto; padding:12px 16px; }
  .lg-head { flex:none; height:48px; }
  .modal-btn-row { flex:none; padding:8px 16px; }
  .field-w input { font-size:16px; }
}
</style>
</head>
<body>

<!-- ===== Top nav + sub-bar ===== -->
<header class="topbar">
    <div class="wrap">
        <a href="#top" class="nav-brand">
            <img src="assets/logo/mcl-cares-lg.png" alt="MCL logo">
            MCL Cares
        </a>
        <span class="nav-sp"></span>
        <button class="btn sm" data-open-login>Get Started</button>
    </div>
    <div class="subbar">
        <div class="wrap">
            <a href="#top">Home</a>
            <span class="nav-sp"></span>
            <a href="records.php">Track Record</a>
            <a href="services.php">Services</a>
            <a href="contact.php">Contact</a>
            <a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4Ps</a>
        </div>
    </div>
</header>

<main class="wrap" id="top">
    <div class="title-block">
        <h1>Eastern Samar Household</h1>
        <div class="author"><span class="av"><img src="assets/img/cong_noy.png" alt="Cong. Marcelino C. Libanan"></span>
            <a href="profile.php">Cong. Marcelino C. Libanan</a></div>
    </div>

    <div class="cols">
        <!-- ===== LEFT COLUMN ===== -->
        <div>
            <div class="preview">
                <div class="preview-hero">
                    <div class="copy">
                        <h2>Leading with integrity and passion</h2>
                        <p>House Minority Leader &amp; 4Ps Partylist Representative.</p>
                    </div>
                    <img src="assets/img/cong_noy.png" alt="Cong. Nonoy Libanan">
                </div>
                <div class="preview-feats">
                    <div><i class="bi bi-file-earmark-text"></i><strong>166 Bills Authored</strong><span>Principal-authored legislation.</span></div>
                    <div><i class="bi bi-bank"></i><strong>20 Laws Enacted</strong><span>Signed into law.</span></div>
                    <div><i class="bi bi-buildings"></i><strong>120 Projects</strong><span>Delivered across Eastern Samar.</span></div>
                </div>
            </div>

            <p class="lead">Eastern Samar Household is the official page of Cong. Marcelino "Nonoy" Libanan, with social services for the people of Eastern Samar and secure staff access to the household registry.</p>

            <div class="block" id="values">
                <h2 class="sec">Core Values</h2>
                <div class="box-grid static">
                    <div><i class="bi bi-shield-check"></i>Integrity Champion</div>
                    <div><i class="bi bi-bank"></i>Governance Advocate</div>
                    <div><i class="bi bi-award"></i>Public Service Exemplar</div>
                    <div><i class="bi bi-hammer"></i>Justice Defender</div>
                    <div><i class="bi bi-journal-text"></i>Legislative Leader</div>
                    <div><i class="bi bi-people"></i>Community Empowerment Advocate</div>
                </div>
            </div>

            <!-- ===== In the community (click a card -> opens its Facebook post) ===== -->
            <?php if ($highlights): ?>
            <div class="block" id="gallery">
                <h2 class="sec">Leading with integrity and passion</h2>
                <div class="pat-grid">
                    <?php foreach ($highlights as $h): $link = trim((string)$h['link_url']); $img = ltrim((string)$h['image_path'], '/'); ?>
                    <?php if ($link !== ''): ?><a class="pat news" href="<?= $e($link) ?>" target="_blank" rel="noopener"><?php else: ?><div class="pat news"><?php endif; ?>
                        <?php if ($img !== ''): ?><img src="<?= $e($img) ?>" alt="<?= $e($h['title']) ?>" loading="lazy"><?php endif; ?>
                        <strong><?= $e($h['title']) ?></strong>
                        <p><?= $e($h['description']) ?></p>
                        <?php if ($link !== ''): ?><span class="more"><i class="bi bi-arrow-right"></i></span></a><?php else: ?></div><?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <a href="records.php" class="btn alt" style="margin-top:18px;">View all records</a>
            </div>
            <?php endif; ?>

            <div class="block" id="services">
                <h2 class="sec">Social Services Offered</h2>
                <div class="box-grid">
                    <a href="services.php?s=medicine"><i class="bi bi-capsule"></i>Medicine Assistance</a>
                    <a href="services.php?s=hospital-bill"><i class="bi bi-hospital"></i>Hospital Bill Assistance</a>
                    <a href="services.php?s=laboratory"><i class="bi bi-clipboard2-pulse"></i>Laboratory Assistance</a>
                    <a href="services.php?s=funeral"><i class="bi bi-flower1"></i>Funeral / Burial Assistance</a>
                    <a href="services.php?s=dialysis"><i class="bi bi-heart-pulse"></i>Chemo, Dialysis &amp; PT Assistance</a>
                    <a href="services.php?s=indigent"><i class="bi bi-people"></i>Assistance to Indigent Patients</a>
                </div>
            </div>

            <div class="block" id="office">
                <h2 class="sec">Office Location</h2>
                <div class="map-box">
                    <iframe src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d4417.123!2d125.438633!3d11.615653!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x3308e4575e7de243%3A0x73671d688f1d2221!2sBaybay%20Blvd%2C%20City%20of%20Borongan%2C%20Eastern%20Samar!5e0!3m2!1sen!2sph!4v1700000000000!5m2!1sen!2sph" width="100%" height="380" style="display:block;border:0;" allowfullscreen="" loading="lazy"></iframe>
                </div>
            </div>
        </div>

        <!-- ===== SIDEBAR ===== -->
        <aside class="side">
            <div class="box">
                <h3>Household Registry</h3>
                <p>Authorized staff can sign in to manage household and resident records.</p>
            </div>

            <div class="box" id="trackRecord">
                <h3>Households &amp; Assistance</h3>
                <table class="meta">
                    <?php foreach ($stats as $label => $n): ?>
                    <tr><td><?= $e($label) ?></td><td><?= number_format($n) ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>

            <div class="box" id="contact">
                <h3>Contact</h3>
                <div class="crow"><i class="bi bi-geo-alt-fill"></i><div><strong>Main Office</strong><br>Baybay 5 Boulevard, Borongan City, Eastern Samar</div></div>
                <div class="crow"><i class="bi bi-telephone-fill"></i><div><strong>Phone</strong><br>+63</div></div>
                <div class="crow"><i class="bi bi-envelope-fill"></i><div><strong>Email</strong><br><a href="mailto:info@mclcares.com">info@mclcares.com</a></div></div>
            </div>

            <div class="box">
                <h3>Follow</h3>
                <ul>
                    <li><a href="https://www.facebook.com/NonoyLibanan" target="_blank" rel="noopener">Facebook</a></li>
                    <li><a href="https://www.youtube.com/@4pspartylist889" target="_blank" rel="noopener">YouTube</a></li>
                    <li><a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4ps.mclcares.com</a></li>
                </ul>
            </div>
        </aside>
    </div>
</main>

<div class="pn">
    <div class="wrap"><a href="#top">&uarr; Back to top</a><a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4ps.mclcares.com</a></div>
</div>

<!-- ===== Footer ===== -->
<footer class="page-footer">
    <div class="footer-map-bg" aria-hidden="true">
        <img src="assets/img/phil-map.svg" alt="" style="width:100%;height:100%;object-fit:contain;">
    </div>

    <div class="footer-top">
        <div class="footer-brand">
            <img src="assets/logo/mcl-cares-lg.png" alt="MCL">
            <p>Stay informed and engaged by following our social media for updates and insights on policies that impact you. Join the conversation and be part of the movement driving positive change in our community!</p>
            <div class="footer-socials">
                <a href="https://www.facebook.com/NonoyLibanan" target="_blank" rel="noopener" aria-label="Facebook"><i class="bi bi-facebook"></i></a>
                <a href="https://www.youtube.com/@4pspartylist889" target="_blank" rel="noopener" aria-label="YouTube"><i class="bi bi-youtube"></i></a>
            </div>
        </div>

        <div class="footer-contact">
            <h6>Contact us</h6>
            <p>Baybay 5 Boulevard,<br>Borongan City, Eastern Samar<br>Philippines</p>
            <p><strong>Phone:</strong> +63</p>
            <p><strong>Email:</strong> <a href="mailto:info@mclcares.com">info@mclcares.com</a></p>
        </div>
    </div>

    <div class="footer-bottom">
        <span>© Copyright MCL. All Rights Reserved</span>
        <span>Borongan City — Eastern Samar</span>
    </div>
</footer>

<!-- ===== Login modal ===== -->
<div class="modal-overlay" id="modalOverlay">
    <div class="modal-box" id="modalBox" role="dialog" aria-modal="true" aria-labelledby="loginTitle">
        <div class="lg-head">
            <div class="lg-head-title">
                <img src="assets/logo/mcl-cares-lg.png" alt="MCL Logo">
                <h2 class="modal-title" id="loginTitle">Login</h2>
            </div>
            <button type="button" class="lg-x btn-close-modal-x" aria-label="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div id="panePassword">
            <form method="POST" action="login_process.php" id="loginForm" novalidate>
                <div class="modal-form-inner">
                    <p class="lg-sub">Sign in to manage household and resident records.</p>
                    <div class="field-g" id="fieldUsername">
                        <div class="field-w">
                            <label for="username">Username</label>
                            <input type="text" id="username" name="username" value="" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="next" required>
                        </div>
                        <p class="field-error-text"></p>
                    </div>
                    <div class="field-g" id="fieldPassword" style="margin-bottom:0;">
                        <div class="field-w">
                            <label for="password">Password</label>
                            <input type="password" id="password" name="password" autocomplete="current-password" enterkeyhint="go" required>
                            <button type="button" class="tog-pass" id="togPass" tabindex="-1" aria-label="Show password"><i class="bi bi-eye" id="togIcon"></i></button>
                        </div>
                        <p class="field-error-text"></p>
                    </div>

                    <!-- Choose the page to open after signing in (phones only; the script below shows it) -->
                    <div class="lg-pages" id="lgPages" hidden role="radiogroup" aria-labelledby="lgPagesLabel">
                        <span class="lg-pages-label" id="lgPagesLabel">Open after login</span>
                        <div class="lg-pages-grid">
                            <label class="lg-page"><input type="radio" name="go_page" value="household" checked><i class="bi bi-house-door"></i>Household</label>
                            <label class="lg-page"><input type="radio" name="go_page" value="mcl"><i class="bi bi-person-vcard"></i>MCL</label>
                        </div>
                    </div>
                </div>
                <div class="modal-btn-row">
                    <button type="button" class="btn-close-modal">Close</button>
                    <button type="submit" class="btn-submit" id="loginBtn">Login</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openModal() {
    document.getElementById('modalOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
    // Laptops: put the cursor in Username. Phones: wait for a tap, so the keyboard doesn't cover the sheet.
    if (!(window.matchMedia && window.matchMedia('(max-width:575px)').matches)) {
        setTimeout(function(){ var i = document.getElementById('username'); if (i) i.focus(); }, 360);
    }
}
function closeModal() {
    document.getElementById('modalOverlay').classList.remove('open');
    document.body.style.overflow = '';
}

/* Phones: keep the login sheet inside the visible area when the keyboard opens */
(function () {
    var vv = window.visualViewport, root = document.documentElement;
    function fit() { root.style.setProperty('--vvh', (vv ? vv.height : window.innerHeight) + 'px'); }
    fit();
    (vv || window).addEventListener('resize', fit);
    window.addEventListener('orientationchange', function () { setTimeout(fit, 300); });
    document.getElementById('modalBox').addEventListener('focusin', function (e) {
        if (!/^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)) return;
        setTimeout(function () { e.target.scrollIntoView({ block: 'center', behavior: 'smooth' }); }, 300);
    });
})();
document.querySelectorAll('[data-open-login]').forEach(function(b){ b.addEventListener('click', openModal); });
document.querySelectorAll('.btn-close-modal, .btn-close-modal-x').forEach(function(b){ b.addEventListener('click', closeModal); });
document.getElementById('modalOverlay').addEventListener('click', function(e){ if (e.target === this) closeModal(); });
document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && !(window.Swal && Swal.isVisible())) closeModal(); });

function setFieldError(id, msg) { var w = document.getElementById(id); if (!w) return; w.classList.add('has-error'); w.querySelector('.field-error-text').textContent = msg; }
function clearFieldError(id) { var w = document.getElementById(id); if (!w) return; w.classList.remove('has-error'); w.querySelector('.field-error-text').textContent = ''; }
function clearAllFieldErrors() { ['fieldUsername', 'fieldPassword'].forEach(clearFieldError); }

document.getElementById('username').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); document.getElementById('password').focus(); }
});
['username', 'password'].forEach(function(id){
    document.getElementById(id).addEventListener('input', function(){
        clearFieldError('field' + id.charAt(0).toUpperCase() + id.slice(1));
    });
});

var fieldErrors = [];
var serverFieldMap = { username:'fieldUsername', password:'fieldPassword', deviceName:'fieldDeviceName', address:'fieldAddress' };
if (fieldErrors && Object.keys(fieldErrors).length > 0) {
    document.addEventListener('DOMContentLoaded', function(){
        openModal();
        Object.keys(fieldErrors).forEach(function(k){ var w = serverFieldMap[k]; if (w) setFieldError(w, fieldErrors[k]); });
    });
}

/* ── Page to open after login ─────────────────────────────────────────
   Only these pages can be chosen (no free-typed links). The choice is
   remembered on this device for next time. */
// Phone only (tablets and iPads count as a computer here).
// A phone: iPhone / Android phone in the browser name, or a touch screen whose short side is under 600px.
function isPhone() {
    var ua = navigator.userAgent;
    var shortSide = Math.min(screen.width, screen.height);
    var touch = (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) || navigator.maxTouchPoints > 1;
    if (/iPad|Tablet|Silk|Kindle|PlayBook/i.test(ua)) return false;                 // tablets
    if (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1) return false;          // iPad (iPadOS shows as a Mac)
    if (/Android/i.test(ua) && !/Mobile/i.test(ua)) return false;                     // Android tablets have no "Mobile"
    if (/iPhone|iPod|Android.*Mobile|Windows Phone|IEMobile|Opera Mini|BlackBerry/i.test(ua)) return true;
    return touch && shortSide < 600;
}
var IS_MOBILE = isPhone();

var LOGIN_PAGES = {
    // Household: phones → the mobile app page; tablets, iPads, laptops, desktops → the registry dashboard
    household: IS_MOBILE ? '/household_apk/' : '/backend/pages/index.php',
    mcl:       '/mcl_scanner/index.php'    // MCL Cares scanner (MCL data)
};
var GO_KEY = 'loginGoPage';
(function () {
    if (!IS_MOBILE) return;   // computers and tablets: no choice shown, always Household
    document.getElementById('lgPages').hidden = false;
    var saved = null;
    try { saved = localStorage.getItem(GO_KEY); } catch (e) {}
    if (saved && LOGIN_PAGES[saved]) {
        var r = document.querySelector('input[name="go_page"][value="' + saved + '"]');
        if (r) r.checked = true;
    }
    document.querySelectorAll('input[name="go_page"]').forEach(function (r) {
        r.addEventListener('change', function () { try { localStorage.setItem(GO_KEY, this.value); } catch (e) {} });
    });
})();
function chosenPage(fallback) {
    if (!IS_MOBILE) return LOGIN_PAGES.household;
    var r = document.querySelector('input[name="go_page"]:checked');
    return (r && LOGIN_PAGES[r.value]) || fallback || LOGIN_PAGES.household;
}

document.getElementById('togPass').addEventListener('click', function(){
    var inp = document.getElementById('password'), ico = document.getElementById('togIcon');
    if (inp.type === 'password') { inp.type = 'text'; ico.className = 'bi bi-eye-slash'; }
    else { inp.type = 'password'; ico.className = 'bi bi-eye'; }
});

/* Error alert with the same look as the login box */
function showAlert(title, message) {
    var box = document.createElement('div'), icon = document.createElement('i'), text = document.createElement('span');
    box.className = 'lg-alert-msg';
    icon.textContent = '!'; icon.setAttribute('aria-hidden', 'true');
    text.textContent = message;
    box.appendChild(icon); box.appendChild(text);
    return Swal.fire({
        title: title, html: box, showCloseButton: true, closeButtonHtml: '<i class="bi bi-x-lg"></i>', confirmButtonText: 'OK',
        buttonsStyling: false, heightAuto: false, scrollbarPadding: false,
        position: window.matchMedia('(max-width:575px)').matches ? 'bottom' : 'center',
        customClass: { container:'lg-alert-wrap', popup:'lg-alert', title:'lg-alert-title', closeButton:'lg-alert-x',
                       htmlContainer:'lg-alert-body', actions:'lg-alert-btns', confirmButton:'btn-submit lg-alert-ok' }
    });
}

document.getElementById('loginForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var form = this, btn = document.getElementById('loginBtn');
    var u = document.getElementById('username').value.trim();
    var p = document.getElementById('password').value.trim();
    clearAllFieldErrors();
    var hasError = false;
    if (!u) { setFieldError('fieldUsername', 'Please enter your username'); hasError = true; }
    if (!p) { setFieldError('fieldPassword', 'Please enter your password'); hasError = true; }
    if (hasError) return;

    function resetBtn() { btn.disabled = false; btn.classList.remove('is-loading'); btn.textContent = 'Login'; }
    btn.disabled = true; btn.classList.add('is-loading');
    btn.innerHTML = '<span class="login-spinner" role="status" aria-label="Loading"></span>';

    fetch('login_process.php', { method:'POST', headers:{ 'X-Requested-With':'XMLHttpRequest' }, body:new FormData(form), credentials:'same-origin' })
    .then(function (r) { return r.text(); })
    .then(function (text) {
        var data;
        try { data = JSON.parse(text.slice(text.indexOf('{'))); }
        catch (err) { console.log('LOGIN RESPONSE (not JSON):', text); throw err; }

        if (data.success) {
            // Go to the page picked in the login box (falls back to the server's choice)
            var target = chosenPage(LOGIN_PAGES.household);
            setTimeout(function () { window.location.href = target; }, 1500);
            return;
        }
        resetBtn();
        if (data.fieldErrors) {
            Object.keys(data.fieldErrors).forEach(function (k) { var w = serverFieldMap[k]; if (w) setFieldError(w, data.fieldErrors[k]); });
            document.getElementById('password').value = '';
            document.getElementById('password').focus();
        } else if (data.error) {
            showAlert('Login failed', data.error);
        }
    })
    .catch(function () {
        resetBtn();
        showAlert('Connection problem', 'Could not reach the server. Please try again.');
    });
});
</script>

<script>
(function(){
    history.pushState(null,'',location.href);
    window.addEventListener('popstate',function(){history.pushState(null,'',location.href);});
    window.addEventListener('keydown',function(e){
        if(e.altKey&&(e.key==='ArrowLeft'||e.key==='ArrowRight')){e.preventDefault();history.pushState(null,'',location.href);}
        if(e.key==='Backspace'){
            var t=document.activeElement,tag=t.tagName.toLowerCase(),type=(t.type||'').toLowerCase();
            var typing=tag==='textarea'||(tag==='input'&&['checkbox','radio','submit','button','file','image'].indexOf(type)===-1)||t.isContentEditable;
            if(!typing){e.preventDefault();history.pushState(null,'',location.href);}
        }
    });
    window.addEventListener('mousedown',function(e){if(e.button===3||e.button===4){e.preventDefault();history.pushState(null,'',location.href);}});
})();

if (new URLSearchParams(location.search).get('login') === '1') {
    openModal();
    history.replaceState(null, '', location.pathname);
}

(function () {
    function jumpToHash() {
        if (!location.hash) return;
        var el = document.querySelector(location.hash);
        if (el) el.scrollIntoView({ behavior: 'instant', block: 'start' });
    }
    jumpToHash();
    window.addEventListener('load', function () {
        jumpToHash();
        document.documentElement.style.scrollBehavior = 'smooth';
    });
})();
</script>
</body>
</html>