<?php
// backend/pages/website_content.php — Manage the public pages (login.php and records.php): admin only

if (session_status() === PHP_SESSION_NONE) session_start();

/* ── Access: signed-in admins only ── */
if (empty($_SESSION['user_id'])) { header('Location: /index.php?login=1'); exit; }
if (($_SESSION['role'] ?? '') !== 'admin') { header('Location: /backend/pages/index.php'); exit; }

if (empty($_SESSION['site_csrf'])) $_SESSION['site_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['site_csrf'];

// Your includes folder has two shared files:
//   • a login/session guard (no HTML)          → included first, before any output
//   • the layout: red top bar + menu + Bootstrap → included after <body>
// They may be named header.php / navbar.php, so tell them apart by what's inside.
$root = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/\\');
$candidates = [];
foreach ([__DIR__ . '/../../includes', $root . '/includes', __DIR__ . '/../includes'] as $dir) {
    foreach (['header.php', 'navbar.php'] as $name) {
        $f = realpath("$dir/$name");
        if ($f && is_file($f) && !in_array($f, $candidates, true)) $candidates[] = $f;
    }
}
$layoutFile = null;   // file that draws the top bar
$guardFile  = null;   // file that only checks the login
foreach ($candidates as $f) {
    $src = (string)@file_get_contents($f);
    if (strpos($src, 'app-header') !== false || strpos($src, 'class="topbar"') !== false) {
        if (!$layoutFile) $layoutFile = $f;
    } elseif (!$guardFile && basename($f) === 'header.php') {
        $guardFile = $f;
    }
}
$layoutHasLibs = $layoutFile && strpos((string)file_get_contents($layoutFile), 'bootstrap.bundle') !== false;

// If the guard pulls in the layout itself, include only the guard (in the layout's place)
$guardRendersLayout = $guardFile && $layoutFile
    && strpos((string)file_get_contents($guardFile), basename($layoutFile)) !== false;

// Otherwise run your login/session guard now (it may redirect, so before any output)
if ($guardFile && !$guardRendersLayout) require_once $guardFile;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#f11616">
<meta name="csrf" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
<title>Eastern Samar Household</title>
<link rel="icon" type="image" href="/assets/logo/mcl-cares-lg.png">
</head>
<body>
<?php if ($guardRendersLayout): require_once $guardFile; elseif ($layoutFile): require_once $layoutFile; else: ?>
<!-- Shared header not found: load the same libraries and a simple top bar so the page still works -->
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root { --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --panel:#f6f7f7; }
body { font-family:'Inter',system-ui,sans-serif; font-size:.92rem; color:var(--ink); background:#fff; }
.wc-bar { background:var(--red); color:#fff; height:56px; }
.wc-bar .wrap { height:100%; display:flex; align-items:center; gap:14px; }
.wc-bar a { color:#fff; text-decoration:none; display:inline-flex; align-items:center; gap:8px; font-weight:600; }
.wc-bar img { height:34px; filter:drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff); }
.wrap { width:100%; max-width:1180px; margin:0 auto; padding:0 24px; }
.btn { border-radius:2px; font-weight:600; }
.btn-primary { --bs-btn-bg:#2631fd; --bs-btn-border-color:#2631fd; --bs-btn-hover-bg:#1e1e1e; --bs-btn-hover-border-color:#1e1e1e; }
.modal-content { border-radius:0; }
.modal-title { font-weight:700; text-transform:uppercase; font-size:1.05rem; }
@media (max-width:575px) { .wrap { padding:0 12px; } }
</style>
<header class="wc-bar"><div class="wrap">
  <a href="/backend/pages/index.php"><img src="/assets/logo/mcl-cares-lg.png" alt="MCL Cares">EASTERN SAMAR HOUSEHOLD</a>
  <span class="flex-grow-1"></span>
  <a href="/backend/pages/index.php"><i class="bi bi-speedometer2"></i>Dashboard</a>
</div></header>
<div style="height:16px"></div>
<?php endif; ?>

<style>
/* Website Content page (the shared look comes from includes/header.php) */
#wc { padding-bottom:24px; }
h1.pg { font-size:1.6rem; font-weight:700; margin:0 0 4px; }
.sub { color:var(--muted); margin-bottom:18px; }

/* Tabs: joined bordered buttons (segmented bar), active = solid blue */
.nav-tabs { border:0 !important; box-shadow:none; gap:0; flex-wrap:nowrap; overflow-x:auto; overflow-y:hidden; scrollbar-width:none; }
.nav-tabs::-webkit-scrollbar { display:none; }
.nav-tabs .nav-item { flex:none; }
.nav-tabs .nav-item + .nav-item { margin-left:-1px; }   /* neighbours share one border line */
.nav-tabs .nav-link { position:relative; display:inline-flex; align-items:center; height:44px; padding:0 18px; margin:0; border:1px solid var(--line) !important; border-radius:0 !important; background:#fafafa !important; color:var(--ink); font-weight:600; font-size:.85rem; white-space:nowrap; box-shadow:none !important; outline:none; transition:background .15s, color .15s, border-color .15s; }
.nav-tabs .nav-link:hover { background:#fff !important; color:var(--blue); z-index:1; }
.nav-tabs .nav-link.active { background:var(--blue) !important; border-color:var(--blue) !important; color:#fff; z-index:2; }
.nav-tabs .nav-link:focus { outline:none; }
.nav-tabs .nav-link:focus-visible { outline:2px solid var(--ink); outline-offset:-2px; z-index:3; }   /* keyboard users only */
.nav-tabs .count { display:inline-block; min-width:22px; padding:0 6px; margin-left:6px; border-radius:11px; background:#e8e9ff; color:var(--blue); font-size:.72rem; line-height:20px; text-align:center; }
.nav-tabs .nav-link.active .count { background:rgba(255,255,255,.22); color:#fff; }
.tab-pane { padding-top:18px; }

.btn-ic { width:38px; height:38px; padding:0; display:inline-flex; align-items:center; justify-content:center; border:1px solid var(--line); background:#fff; color:var(--ink); border-radius:2px; }
.btn-ic:hover { border-color:var(--blue); color:var(--blue); }
.btn-ic.danger:hover { border-color:var(--red); color:var(--red); }
.btn-ic:disabled { opacity:.35; }
.bar { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:14px; flex-wrap:wrap; }
.bar p { margin:0; color:var(--muted); font-size:.85rem; }

/* Highlight cards */
.hl-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:14px; }
.hl { background:#fff; border:1px solid var(--line); padding:10px; display:flex; flex-direction:column; }
.hl.off { opacity:.55; }
.hl .ph { position:relative; height:170px; background:#eee; }
.hl .ph img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }
.hl .ph .pos { position:absolute; top:8px; left:8px; background:rgba(0,0,0,.65); color:#fff; font-size:.72rem; font-weight:700; padding:2px 8px; }
.hl .ph .hid { position:absolute; top:8px; right:8px; background:#fff; color:var(--ink); font-size:.72rem; font-weight:700; padding:2px 8px; border:1px solid var(--line); }
.hl strong { display:block; margin-top:10px; font-size:.9rem; line-height:1.3; }
.hl p { margin:6px 0 0; font-size:.78rem; color:var(--muted); display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.hl .lk { font-size:.75rem; margin-top:6px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.hl .acts { display:flex; gap:6px; margin-top:auto; padding-top:12px; }
.hl .acts .sp { flex:1; }

/* Tile lists */
.rows { background:#fff; border:1px solid var(--line); }
.row-i { display:flex; align-items:center; gap:12px; padding:10px 12px; border-bottom:1px solid var(--line); }
.row-i:last-child { border-bottom:0; }
.row-i.off { opacity:.55; }
.row-i > i { font-size:1.3rem; color:var(--blue); width:28px; text-align:center; flex:none; }
.row-i .tx { flex:1; min-width:0; }
.row-i .tx b { display:block; font-weight:600; }
.row-i .tx small { color:var(--muted); display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.row-i .acts { display:flex; gap:6px; flex:none; }
.empty { padding:28px; text-align:center; color:var(--muted); background:#fff; border:1px dashed var(--line); }

/* Settings form */
.grp { background:#fff; border:1px solid var(--line); padding:18px; margin-bottom:16px; }
.grp h2 { font-size:.78rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--muted); margin:0 0 14px; }
.form-label { font-size:.78rem; font-weight:600; color:#3a3a3a; margin-bottom:4px; }
.form-control, .form-select { border-radius:0; border-color:var(--line); font-size:.9rem; min-height:42px; }
.icon-in { position:relative; }
.icon-in i.pv { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--blue); font-size:1.1rem; }
.icon-in input { padding-left:40px; }
.hero-pv { width:120px; height:120px; object-fit:contain; background:linear-gradient(120deg,#0c1a55 55%,#2631fd); border:1px solid var(--line); }
.savebar { position:sticky; bottom:0; background:#fff; border-top:1px solid var(--line); padding:12px 24px calc(12px + env(safe-area-inset-bottom,0px)); margin:0 -24px; display:flex; justify-content:flex-end; gap:8px; z-index:5; }
.dirty-dot { display:none; color:var(--red); font-size:.8rem; font-weight:600; align-self:center; margin-right:auto; }
.dirty .dirty-dot { display:block; }

.modal-header { padding:14px 18px; }

/* Import from Facebook */
.bar .btns { display:flex; gap:8px; flex-wrap:wrap; }
.btn-fb { background:#fff; color:#1877f2; border:1px solid #1877f2; }
.btn-fb:hover, .btn-fb:focus { background:#1877f2; color:#fff; border-color:#1877f2; }
.fb-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:12px; }
.fb-card { display:flex; flex-direction:column; text-align:left; background:#fff; border:1px solid var(--line); padding:8px; cursor:pointer; font:inherit; color:inherit; transition:border-color .15s; }
.fb-card:hover:not(:disabled), .fb-card:focus-visible { border-color:var(--blue); outline:none; }
.fb-card:disabled { cursor:wait; opacity:.6; }
.fb-card .ph { position:relative; height:130px; background:#eee; }
.fb-card .ph img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }
.fb-card .done { position:absolute; top:6px; left:6px; background:#198754; color:#fff; font-size:.7rem; font-weight:700; padding:2px 8px; }
.fb-card .dt { font-size:.72rem; color:var(--muted); margin-top:8px; }
.fb-card b { font-size:.85rem; line-height:1.3; margin-top:2px; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.fb-card p { font-size:.75rem; color:var(--muted); margin:4px 0 0; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.fb-setup { background:#fff; border:1px dashed var(--line); padding:20px; font-size:.88rem; }
.fb-setup ol { margin:10px 0 0; padding-left:20px; }
.fb-setup li { margin-bottom:6px; }
.photo-pv { width:100%; height:200px; object-fit:cover; object-position:center top; background:#eee; border:1px solid var(--line); display:block; }
.hint { font-size:.75rem; color:var(--muted); margin-top:4px; }
.loading { padding:60px; text-align:center; color:var(--muted); }

@media (max-width:575px) {
  #wc { padding-top:6px; }
  .hl .ph { height:200px; }
  .form-control, .form-select { font-size:16px; min-height:46px; }
  .btn-ic { width:44px; height:44px; }
  .savebar { margin:0 -12px; padding-left:12px; padding-right:12px; }
  .savebar .btn { flex:1; height:46px; }
}
</style>

<div class="wrap" id="wc">
  <h1 class="pg">Website Content</h1>
  <p class="sub">Changes show on the <a href="/" target="_blank" rel="noopener">public page <i class="bi bi-box-arrow-up-right"></i></a> as soon as you save.</p>

  <ul class="nav nav-tabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabHl" type="button" role="tab">Community posts <span class="count" id="cntHl">0</span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabText" type="button" role="tab">Page text &amp; contact</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabValue" type="button" role="tab">Core values <span class="count" id="cntValue">0</span></button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabService" type="button" role="tab">Services <span class="count" id="cntService">0</span></button></li>
  </ul>

  <div class="tab-content">
    <!-- Community posts -->
    <div class="tab-pane fade show active" id="tabHl" role="tabpanel">
      <div class="bar">
        <p>The first 6 visible posts show on the <a href="/login.php#gallery" target="_blank" rel="noopener">home page</a>; all visible posts show on <a href="/records.php" target="_blank" rel="noopener">All records <i class="bi bi-box-arrow-up-right"></i></a>.</p>
        <div class="btns">
          <button class="btn btn-fb" id="btnFbImport" type="button"><i class="bi bi-facebook me-1"></i>Import from Facebook</button>
          <button class="btn btn-primary" id="btnAddHl" type="button"><i class="bi bi-plus-lg me-1"></i>Add post</button>
        </div>
      </div>
      <div id="hlList" class="loading">Loading…</div>
    </div>

    <!-- Page text -->
    <div class="tab-pane fade" id="tabText" role="tabpanel">
      <form id="setForm" novalidate>
        <div id="setGroups" class="loading">Loading…</div>
        <div class="savebar">
          <span class="dirty-dot"><i class="bi bi-circle-fill me-1" style="font-size:.5rem"></i>Unsaved changes</span>
          <button type="button" class="btn btn-outline-secondary" id="btnResetSet">Undo changes</button>
          <button type="submit" class="btn btn-primary" id="btnSaveSet">Save</button>
        </div>
      </form>
    </div>

    <!-- Core values -->
    <div class="tab-pane fade" id="tabValue" role="tabpanel">
      <div class="bar">
        <p>Shown as tiles under “Core Values”.</p>
        <button class="btn btn-primary" data-add-item="value"><i class="bi bi-plus-lg me-1"></i>Add value</button>
      </div>
      <div id="valueList" class="loading">Loading…</div>
    </div>

    <!-- Services -->
    <div class="tab-pane fade" id="tabService" role="tabpanel">
      <div class="bar">
        <p>Shown as clickable tiles under “Social Services Offered”.</p>
        <button class="btn btn-primary" data-add-item="service"><i class="bi bi-plus-lg me-1"></i>Add service</button>
      </div>
      <div id="serviceList" class="loading">Loading…</div>
    </div>
  </div>
</div><!-- /#wc -->

<!-- Post modal -->
<div class="modal fade" id="hlModal" tabindex="-1" aria-labelledby="hlTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
    <form class="modal-content" id="hlForm" novalidate>
      <div class="modal-header"><h2 class="modal-title" id="hlTitle">Add post</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <input type="hidden" name="id">
        <input type="hidden" name="imported_image" id="hlImported">
        <div class="mb-3">
          <img class="photo-pv mb-2" id="hlPv" alt="">
          <label class="form-label" for="hlImage">Photo</label>
          <input class="form-control" type="file" id="hlImage" name="image" accept="image/jpeg,image/png,image/webp">
          <div class="hint">JPG, PNG or WebP, up to 5 MB. Landscape photos look best.</div>
        </div>
        <div class="mb-3"><label class="form-label" for="hlT">Title</label><input class="form-control" id="hlT" name="title" maxlength="255" required></div>
        <div class="mb-3"><label class="form-label" for="hlD">Description</label><textarea class="form-control" id="hlD" name="description" rows="5" required></textarea></div>
        <div class="mb-3"><label class="form-label" for="hlL">Facebook post link</label><input class="form-control" id="hlL" name="link_url" type="url" placeholder="https://www.facebook.com/NonoyLibanan/posts/…"><div class="hint">Optional. Opens when someone taps the card.</div></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="hlA" name="is_active" value="1" checked><label class="form-check-label" for="hlA">Show on the website</label></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
    </form>
  </div>
</div>

<!-- Import from Facebook modal -->
<div class="modal fade" id="fbModal" tabindex="-1" aria-labelledby="fbTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
    <div class="modal-content">
      <div class="modal-header"><h2 class="modal-title" id="fbTitle"><i class="bi bi-facebook me-2" style="color:#1877f2"></i>Import from Facebook</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <p class="hint mt-0 mb-3">Pick a post from the Cong. Nonoy Libanan Page. Its photo, text and link fill in the Add post form; you can edit before saving.</p>
        <div id="fbList" class="loading">Loading…</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary me-auto" id="fbMore" style="display:none">Load older posts</button>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- Tile modal -->
<div class="modal fade" id="itModal" tabindex="-1" aria-labelledby="itTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
    <form class="modal-content" id="itForm" novalidate>
      <div class="modal-header"><h2 class="modal-title" id="itTitle">Add</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <input type="hidden" name="id"><input type="hidden" name="list_type">
        <div class="mb-3"><label class="form-label" for="itL">Name</label><input class="form-control" id="itL" name="label" maxlength="255" required></div>
        <div class="mb-3"><label class="form-label" for="itI">Icon</label>
          <div class="icon-in"><i class="pv bi bi-circle" id="itPv"></i><input class="form-control" id="itI" name="icon" placeholder="bi-heart-pulse" required></div>
          <div class="hint">Pick one at <a href="https://icons.getbootstrap.com/" target="_blank" rel="noopener">icons.getbootstrap.com</a> and type its name, e.g. <code>bi-capsule</code>.</div>
        </div>
        <div class="mb-3" id="itLinkWrap"><label class="form-label" for="itK">Link</label><input class="form-control" id="itK" name="link_url" placeholder="services.php?s=medicine"><div class="hint">A page on this site (services.php?s=…) or a full https:// link.</div></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="itA" name="is_active" value="1" checked><label class="form-check-label" for="itA">Show on the website</label></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
    </form>
  </div>
</div>

<?php if (!$layoutHasLibs): ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php endif; ?>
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
(function () {
  if (!window.bootstrap || !window.Swal) {
    ['hlList', 'setGroups', 'valueList', 'serviceList'].forEach(function (id) {
      var el = document.getElementById(id); el.className = 'empty';
      el.textContent = 'The page scripts did not load. Check your internet connection and reload.';
    });
    return;
  }
  var API = 'website_content_api.php';
  var CSRF = document.querySelector('meta[name="csrf"]').content;
  var state = { settings:{}, fields:{}, highlights:[], value:[], service:[] };
  var hlModal = new bootstrap.Modal('#hlModal'), itModal = new bootstrap.Modal('#itModal'), fbModal = new bootstrap.Modal('#fbModal');
  // Show an alert only after a modal has finished closing (same as the Residents page)
  function afterHide(id, fn) { document.getElementById(id).addEventListener('hidden.bs.modal', fn, { once:true }); }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function img(p) { return p ? '/' + String(p).replace(/^\/+/, '') : ''; }
  function iconOk(v) { return /^bi-[a-z0-9-]{1,50}$/.test(v); }
  /* Alerts: the same SpAlert pictures as the rest of the system (/assets/alerts/*.svg) */
  function saved(title)   { return SpAlert.success(title || 'Saved!', '', 'saved', { timer:1400, showConfirmButton:false }); }
  function removed(title) { return SpAlert.success(title || 'Deleted', '', 'square', { timer:1300, showConfirmButton:false }); }
  function err(msg) {
    var offline = /reach the server|unexpected reply|Failed to fetch|NetworkError|Load failed/i.test(msg || '');
    return offline
      ? SpAlert.error('Network error', 'Could not reach the server. Check your connection.', 'network')
      : SpAlert.error('Not saved', msg, 'failed');
  }

  function api(action, data) {
    var fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData) && data) Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    fd.append('action', action); fd.append('csrf', CSRF);
    return fetch(API, { method:'POST', body:fd, credentials:'same-origin' })
      .then(function (r) { return r.json().catch(function () { throw new Error('The server sent an unexpected reply.'); }); })
      .then(function (j) { if (!j.success) throw new Error(j.error || 'Something went wrong.'); return j; });
  }
  function busy(btn, on) {
    if (!btn) return;
    if (on) { btn.dataset.t = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>'; }
    else { btn.disabled = false; btn.innerHTML = btn.dataset.t; }
  }
  function confirmDel(what, picture) {
    return SpAlert.warning('Delete ' + what + '?', 'This can’t be undone.', picture || 'failed', {
      showCancelButton:true, confirmButtonText:'Delete', reverseButtons:true
    }).then(function (r) { return r.isConfirmed; });
  }

  /* ───────── Community posts ───────── */
  function renderHl() {
    var list = state.highlights, el = document.getElementById('hlList');
    document.getElementById('cntHl').textContent = list.length;
    el.className = '';
    if (!list.length) { el.innerHTML = '<div class="empty">No posts yet. Tap “Add post” to add the first one.</div>'; return; }
    var shown = 0;
    el.innerHTML = '<div class="hl-grid">' + list.map(function (h, i) {
      var on = +h.is_active === 1; if (on) shown++;
      var tag = on ? (shown <= 6 ? '<span class="pos">Home #' + shown + ' + Records</span>' : '<span class="pos">Records only</span>') : '';
      return '<div class="hl' + (on ? '' : ' off') + '">' +
        '<div class="ph">' + (h.image_path ? '<img src="' + esc(img(h.image_path)) + '" alt="" loading="lazy">' : '') + tag +
          (on ? '' : '<span class="hid">Hidden</span>') + '</div>' +
        '<strong>' + esc(h.title) + '</strong><p>' + esc(h.description) + '</p>' +
        (h.link_url ? '<a class="lk" href="' + esc(h.link_url) + '" target="_blank" rel="noopener"><i class="bi bi-facebook me-1"></i>' + esc(h.link_url) + '</a>' : '<span class="lk text-muted">No link</span>') +
        '<div class="acts">' +
          '<button class="btn-ic" data-hl="move" data-dir="up" data-id="' + h.id + '" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="bi bi-arrow-up"></i></button>' +
          '<button class="btn-ic" data-hl="move" data-dir="down" data-id="' + h.id + '" aria-label="Move down"' + (i === list.length - 1 ? ' disabled' : '') + '><i class="bi bi-arrow-down"></i></button>' +
          '<span class="sp"></span>' +
          '<button class="btn-ic" data-hl="toggle" data-id="' + h.id + '" aria-label="' + (on ? 'Hide' : 'Show') + '" title="' + (on ? 'Hide' : 'Show') + '"><i class="bi ' + (on ? 'bi-eye-slash' : 'bi-eye') + '"></i></button>' +
          '<button class="btn-ic" data-hl="edit" data-id="' + h.id + '" aria-label="Edit"><i class="bi bi-pencil"></i></button>' +
          '<button class="btn-ic danger" data-hl="delete" data-id="' + h.id + '" aria-label="Delete"><i class="bi bi-trash"></i></button>' +
        '</div></div>';
    }).join('') + '</div>';
  }

  function openHl(h) {
    var f = document.getElementById('hlForm'); f.reset();
    f.elements.id.value = h ? h.id : '';
    f.elements.title.value = h ? h.title : ''; f.description.value = h ? h.description : ''; f.link_url.value = h ? h.link_url : '';
    f.is_active.checked = h ? +h.is_active === 1 : true;
    document.getElementById('hlImported').value = '';
    var pv = document.getElementById('hlPv');
    pv.src = h && h.image_path ? img(h.image_path) : ''; pv.style.display = pv.src ? '' : 'none';
    document.getElementById('hlTitle').textContent = h ? 'Edit post' : 'Add post';
    hlModal.show();
  }
  document.getElementById('btnAddHl').addEventListener('click', function () { openHl(null); });
  document.getElementById('hlImage').addEventListener('change', function () {
    var pv = document.getElementById('hlPv'), f = this.files[0];
    if (f) { pv.src = URL.createObjectURL(f); pv.style.display = ''; }
  });
  document.getElementById('hlForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var f = this, btn = f.querySelector('[type=submit]');
    if (!f.elements.title.value.trim()) return err('Please enter a title.');
    if (!f.description.value.trim()) return err('Please enter a description.');
    if (!f.elements.id.value && !f.image.files.length && !document.getElementById('hlImported').value) return err('Please choose a photo for the new post.');
    if (f.image.files[0] && f.image.files[0].size > 5 * 1024 * 1024) return err('The photo must be 5 MB or smaller.');
    var fd = new FormData(f); if (!f.is_active.checked) fd.delete('is_active');
    busy(btn, true);
    api('save_highlight', fd).then(function (j) { state.highlights = j.highlights; renderHl(); afterHide('hlModal', function () { saved('Post saved'); }); hlModal.hide(); })
      .catch(function (x) { err(x.message); }).finally(function () { busy(btn, false); });
  });
  document.getElementById('hlList').addEventListener('click', function (e) {
    var b = e.target.closest('[data-hl]'); if (!b) return;
    var id = b.dataset.id, act = b.dataset.hl, h = state.highlights.find(function (x) { return String(x.id) === id; });
    if (act === 'edit') return openHl(h);
    var go = function () {
      busy(b, true);
      api(act + '_highlight', { id:id, dir:b.dataset.dir || '' })
        .then(function (j) { state.highlights = j.highlights; renderHl(); if (act === 'delete') removed('Post deleted'); })
        .catch(function (x) { busy(b, false); err(x.message); });
    };
    if (act === 'delete') confirmDel('this post', 'photo').then(function (ok) { if (ok) go(); }); else go();
  });

  /* ───────── Import from Facebook ───────── */
  var fbAfter = '', fbPosts = [];
  function fbSetupHtml(msg) {
    return '<div class="fb-setup"><b><i class="bi bi-plug me-1"></i>Connect the Facebook Page first</b>' +
      '<p class="mb-0 mt-2">' + esc(msg) + '</p>' +
      '<ol><li>Someone with a role on the <b>Cong. Nonoy Libanan</b> Page opens <code>includes/fb_config.php</code> and follows the steps written there.</li>' +
      '<li>They paste the Page ID and Page access token into that file and upload it.</li>' +
      '<li>Come back here and click <b>Import from Facebook</b> again.</li></ol></div>';
  }
  function renderFb() {
    var el = document.getElementById('fbList');
    el.className = '';
    if (!fbPosts.length) { el.innerHTML = '<div class="empty">No posts found on the Page.</div>'; return; }
    el.innerHTML = '<div class="fb-grid">' + fbPosts.map(function (p, i) {
      return '<button type="button" class="fb-card" data-fb="' + i + '">' +
        '<div class="ph">' + (p.picture ? '<img src="' + esc(p.picture) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '') +
          (p.imported ? '<span class="done">Already added</span>' : '') + '</div>' +
        '<span class="dt">' + esc(p.date) + '</span><b>' + esc(p.title) + '</b><p>' + esc(p.text) + '</p></button>';
    }).join('') + '</div>';
  }
  function loadFb(more) {
    var btn = document.getElementById('fbMore'), el = document.getElementById('fbList');
    if (!more) { fbAfter = ''; fbPosts = []; el.className = 'loading'; el.textContent = 'Loading posts from Facebook…'; btn.style.display = 'none'; }
    else busy(btn, true);
    api('fb_posts', { after: more ? fbAfter : '' }).then(function (j) {
      fbPosts = fbPosts.concat(j.posts || []); fbAfter = j.after || '';
      renderFb(); btn.style.display = fbAfter ? '' : 'none';
    }).catch(function (x) {
      if (more) { err(x.message); return; }
      el.className = '';
      el.innerHTML = /not set up/i.test(x.message) ? fbSetupHtml(x.message) : '<div class="empty">' + esc(x.message) + '</div>';
    }).finally(function () { if (more) busy(btn, false); });
  }
  document.getElementById('btnFbImport').addEventListener('click', function () { fbModal.show(); loadFb(false); });
  document.getElementById('fbMore').addEventListener('click', function () { loadFb(true); });
  document.getElementById('fbList').addEventListener('click', function (e) {
    var b = e.target.closest('[data-fb]'); if (!b) return;
    var p = fbPosts[+b.dataset.fb]; if (!p) return;
    var go = function () {
      document.querySelectorAll('#fbList .fb-card').forEach(function (c) { c.disabled = true; });
      b.querySelector('.dt').textContent = 'Getting the photo…';
      api('fb_import', { post_id: p.id }).then(function (j) {
        afterHide('fbModal', function () {
          openHl(null);
          var f = document.getElementById('hlForm'), d = j.post;
          f.elements.title.value = d.title; f.description.value = d.description; f.link_url.value = d.link_url;
          document.getElementById('hlImported').value = d.image_path || '';
          var pv = document.getElementById('hlPv');
          if (d.image_path) { pv.src = img(d.image_path); pv.style.display = ''; }
          document.getElementById('hlTitle').textContent = 'Add post from Facebook';
        });
        fbModal.hide();
      }).catch(function (x) {
        err(x.message);
        document.querySelectorAll('#fbList .fb-card').forEach(function (c) { c.disabled = false; });
        b.querySelector('.dt').textContent = p.date;
      });
    };
    if (p.imported) {
      SpAlert.warning('Already on the website', 'This Facebook post was added before. Add it again?', 'failed', {
        showCancelButton:true, confirmButtonText:'Add again', reverseButtons:true
      }).then(function (r) { if (r.isConfirmed) go(); });
    } else go();
  });

  /* ───────── Core values / Services ───────── */
  function renderItems(type) {
    var list = state[type], el = document.getElementById(type + 'List');
    document.getElementById('cnt' + type.charAt(0).toUpperCase() + type.slice(1)).textContent = list.length;
    el.className = '';
    if (!list.length) { el.innerHTML = '<div class="empty">Nothing here yet.</div>'; return; }
    el.innerHTML = '<div class="rows">' + list.map(function (it, i) {
      var on = +it.is_active === 1;
      return '<div class="row-i' + (on ? '' : ' off') + '"><i class="bi ' + esc(it.icon) + '" aria-hidden="true"></i>' +
        '<div class="tx"><b>' + esc(it.label) + (on ? '' : ' <span class="badge text-bg-light border">Hidden</span>') + '</b>' +
        (type === 'service' ? '<small>' + esc(it.link_url || 'No link') + '</small>' : '') + '</div>' +
        '<div class="acts">' +
          '<button class="btn-ic" data-it="move" data-dir="up" data-id="' + it.id + '" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="bi bi-arrow-up"></i></button>' +
          '<button class="btn-ic" data-it="move" data-dir="down" data-id="' + it.id + '" aria-label="Move down"' + (i === list.length - 1 ? ' disabled' : '') + '><i class="bi bi-arrow-down"></i></button>' +
          '<button class="btn-ic" data-it="toggle" data-id="' + it.id + '" aria-label="' + (on ? 'Hide' : 'Show') + '"><i class="bi ' + (on ? 'bi-eye-slash' : 'bi-eye') + '"></i></button>' +
          '<button class="btn-ic" data-it="edit" data-id="' + it.id + '" aria-label="Edit"><i class="bi bi-pencil"></i></button>' +
          '<button class="btn-ic danger" data-it="delete" data-id="' + it.id + '" aria-label="Delete"><i class="bi bi-trash"></i></button>' +
        '</div></div>';
    }).join('') + '</div>';
  }

  function openItem(type, it) {
    var f = document.getElementById('itForm'); f.reset();
    f.elements.id.value = it ? it.id : ''; f.list_type.value = type;
    f.label.value = it ? it.label : ''; f.icon.value = it ? it.icon : ''; f.link_url.value = it ? it.link_url : '';
    f.is_active.checked = it ? +it.is_active === 1 : true;
    document.getElementById('itLinkWrap').style.display = type === 'service' ? '' : 'none';
    document.getElementById('itTitle').textContent = (it ? 'Edit ' : 'Add ') + (type === 'service' ? 'service' : 'core value');
    previewIcon(); itModal.show();
  }
  function previewIcon() {
    var v = document.getElementById('itI').value.trim();
    document.getElementById('itPv').className = 'pv bi ' + (iconOk(v) ? v : 'bi-question-circle');
  }
  document.getElementById('itI').addEventListener('input', previewIcon);
  document.querySelectorAll('[data-add-item]').forEach(function (b) { b.addEventListener('click', function () { openItem(b.dataset.addItem, null); }); });
  document.getElementById('itForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var f = this, btn = f.querySelector('[type=submit]');
    if (!f.label.value.trim()) return err('Please enter a name.');
    if (!iconOk(f.icon.value.trim())) return err('The icon must look like bi-heart-pulse.');
    var fd = new FormData(f); if (!f.is_active.checked) fd.delete('is_active');
    busy(btn, true);
    api('save_item', fd).then(function (j) { state[j.list_type] = j.items; renderItems(j.list_type); afterHide('itModal', function () { saved(); }); itModal.hide(); })
      .catch(function (x) { err(x.message); }).finally(function () { busy(btn, false); });
  });
  ['value', 'service'].forEach(function (type) {
    document.getElementById(type + 'List').addEventListener('click', function (e) {
      var b = e.target.closest('[data-it]'); if (!b) return;
      var id = b.dataset.id, act = b.dataset.it, it = state[type].find(function (x) { return String(x.id) === id; });
      if (act === 'edit') return openItem(type, it);
      var go = function () {
        busy(b, true);
        api(act + '_item', { id:id, dir:b.dataset.dir || '' })
          .then(function (j) { state[j.list_type] = j.items; renderItems(j.list_type); if (act === 'delete') removed(); })
          .catch(function (x) { busy(b, false); err(x.message); });
      };
      if (act === 'delete') confirmDel('“' + it.label + '”').then(function (ok) { if (ok) go(); }); else go();
    });
  });

  /* ───────── Page text & contact ───────── */
  var setForm = document.getElementById('setForm');
  function renderSettings() {
    var groups = {}, el = document.getElementById('setGroups');
    Object.keys(state.fields).forEach(function (k) { var g = state.fields[k][2]; (groups[g] = groups[g] || []).push(k); });
    el.className = '';
    el.innerHTML = Object.keys(groups).map(function (g) {
      return '<section class="grp"><h2>' + esc(g) + '</h2><div class="row g-3">' + groups[g].map(function (k) {
        var label = state.fields[k][0], type = state.fields[k][1], v = state.settings[k] || '';
        var col = (type === 'textarea' || type === 'map' || type === 'image') ? 'col-12' : (type === 'icon' ? 'col-md-3' : 'col-md-6');
        var id = 'f_' + k, ctl;
        if (type === 'textarea') ctl = '<textarea class="form-control" id="' + id + '" name="' + k + '" rows="3">' + esc(v) + '</textarea>';
        else if (type === 'image') ctl = '<div class="d-flex gap-3 align-items-center flex-wrap"><img class="hero-pv" id="heroPv" src="' + esc(img(v)) + '" alt="">' +
            '<div class="flex-grow-1"><input class="form-control" type="file" id="' + id + '" name="' + k + '" accept="image/jpeg,image/png,image/webp">' +
            '<div class="hint">PNG with a transparent background looks best. Up to 5 MB.</div></div></div>';
        else if (type === 'icon') ctl = '<div class="icon-in"><i class="pv bi ' + esc(iconOk(v) ? v : 'bi-question-circle') + '"></i><input class="form-control" id="' + id + '" name="' + k + '" value="' + esc(v) + '" data-icon></div>';
        else ctl = '<input class="form-control" id="' + id + '" name="' + k + '" value="' + esc(v) + '"' + (type === 'email' ? ' type="email"' : (type === 'url' || type === 'map' ? ' type="url"' : '')) + '>';
        return '<div class="' + col + '"><label class="form-label" for="' + id + '">' + esc(label) + '</label>' + ctl + '</div>';
      }).join('') + '</div></section>';
    }).join('');
    setForm.classList.remove('dirty');
  }
  setForm.addEventListener('input', function (e) {
    setForm.classList.add('dirty');
    if (e.target.matches('[data-icon]')) {
      var v = e.target.value.trim();
      e.target.previousElementSibling.className = 'pv bi ' + (iconOk(v) ? v : 'bi-question-circle');
    }
  });
  setForm.addEventListener('change', function (e) {
    if (e.target.name === 'hero_image' && e.target.files[0]) {
      document.getElementById('heroPv').src = URL.createObjectURL(e.target.files[0]); setForm.classList.add('dirty');
    }
  });
  document.getElementById('btnResetSet').addEventListener('click', renderSettings);
  setForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = document.getElementById('btnSaveSet'), fd = new FormData(setForm);
    var hero = setForm.querySelector('[name=hero_image]');
    if (hero && !hero.files.length) fd.delete('hero_image');
    if (hero && hero.files[0] && hero.files[0].size > 5 * 1024 * 1024) return err('The photo must be 5 MB or smaller.');
    busy(btn, true);
    api('save_settings', fd).then(function (j) { state.settings = j.settings; renderSettings(); saved('Page text saved'); })
      .catch(function (x) { err(x.message); }).finally(function () { busy(btn, false); });
  });
  window.addEventListener('beforeunload', function (e) {
    if (!setForm.classList.contains('dirty')) return;
    e.preventDefault(); e.returnValue = '';
    // If they choose to stay, take the page loader (from header.php) back down
    setTimeout(function () { if (window.mclHideLoader) window.mclHideLoader(); }, 600);
  });

  /* ───────── Load ───────── */
  api('load').then(function (j) {
    state = j; renderHl(); renderItems('value'); renderItems('service'); renderSettings();
  }).catch(function (x) {
    ['hlList', 'setGroups', 'valueList', 'serviceList'].forEach(function (id) {
      var el = document.getElementById(id); el.className = 'empty'; el.textContent = x.message;
    });
  });
})();
</script>

<?php if ($layoutFile): ?>
        </div><!-- /.main-content -->
    </main>
    </div><!-- /.main -->
</div><!-- /.layout -->
<?php endif; ?>
</body>
</html>