<?php
/* Assistance types: add / rename / delete.
   Loaded into #programListModal by the navbar (loadModalContent), so when it
   is requested with AJAX it returns ONLY the fragment — no <html>, no second
   copy of header.php, jQuery or SweetAlert (those already live on the page;
   loading jQuery again would wipe DataTables on the page underneath). */

if (session_status() === PHP_SESSION_NONE) session_start();

$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

if ($isAjax) {
    require_once __DIR__ . '/../../includes/config.php';
} else {
    require_once __DIR__ . '/../../includes/header.php';
    require_once __DIR__ . '/../../includes/config.php';
}

$canEdit = in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true);
if (!$canEdit) {
    http_response_code(403);
    echo '<div class="p-4 text-center text-muted">You do not have access to manage assistance types.</div>';
    exit;
}

$types = [];
$loadError = '';
try {
    $types = getDB()->query("SELECT id, type_name FROM assistance_types ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('assistance_type.php: ' . $e->getMessage());
    $loadError = 'Could not load the assistance types.';
}
$count = count($types);

if (!$isAjax): ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Assistance Type</title>
<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
</head>
<body>
<main style="max-width:720px;margin:32px auto;padding:0 24px;">
<?php endif; ?>

<style>
/* ===== Assistance types — same flat look as the Household page ===== */
#asttRoot {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --panel:#f6f7f7;
    --green:#198754; --red:#f11616; --yellow:#ffc107;
    font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
    font-size:.92rem; color:var(--ink); -webkit-font-smoothing:antialiased;
}
#asttRoot *, #asttRoot *::before, #asttRoot *::after { box-sizing:border-box; }
#asttRoot .asst-head { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; margin-bottom:14px; }
#asttRoot h3 { font-size:1.15rem; font-weight:600; margin:0 0 4px; line-height:1.3; display:flex; align-items:center; gap:8px; }
#asttRoot .asst-count { font-size:.75rem; font-weight:600; color:var(--muted); border:1px solid var(--line); padding:1px 8px; border-radius:999px; line-height:1.5; }
#asttRoot p { font-size:.85rem; color:var(--muted); margin:0; }

/* Buttons (same as .s-btn on the pages) */
#asttRoot .s-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; font:600 .85rem var(--font, 'Inter', sans-serif); padding:10px 18px; border:1px solid var(--blue); background:var(--blue); color:#fff; cursor:pointer; border-radius:2px; white-space:nowrap; transition:background .15s, border-color .15s; }
#asttRoot .s-btn:hover { background:#1a23c9; border-color:#1a23c9; }

/* Search field (same as .f-g input) */
#asttRoot .asst-search { position:relative; margin-bottom:12px; }
#asttRoot .asst-search i { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--muted); font-size:.85rem; pointer-events:none; }
#asttRoot .asst-search input { width:100%; height:42px; padding:8px 12px 8px 34px; border:1px solid var(--line); border-radius:2px; font-size:.85rem; font-family:inherit; color:var(--ink); background:#fff; outline:none; transition:border-color .15s; }
#asttRoot .asst-search input:hover, #asttRoot .asst-search input:focus { border-color:var(--blue); }

/* List: one card per assistance (same as the household rows) */
#asttRoot .asst-list { display:grid; grid-template-columns:minmax(0,1fr); gap:8px; max-height:50vh; overflow-y:auto; padding-right:2px; }
#asttRoot .asst-item { display:flex; align-items:stretch; height:48px; background:#fff; border:1px solid var(--line); transition:border-color .15s, background .15s; }
#asttRoot .asst-item:hover { border-color:var(--blue); }
#asttRoot .asst-item.dirty { border-color:var(--yellow); background:#fffdf3; }
#asttRoot .asst-item.is-new { border-color:var(--green); border-style:dashed; }
#asttRoot .asst-num { flex:none; width:48px; display:flex; align-items:center; justify-content:center; border-right:1px solid var(--line); color:var(--muted); font-size:.78rem; font-weight:600; font-variant-numeric:tabular-nums; }
#asttRoot .asst-input { flex:1 1 auto; min-width:0; border:0; outline:none; background:transparent; padding:0 14px; font-size:.85rem; font-weight:600; font-family:inherit; color:var(--ink); }
#asttRoot .asst-input::placeholder { color:#a8a7a3; font-weight:500; }
#asttRoot .asst-btn { flex:none; width:48px; border:0; border-left:1px solid var(--line); background:transparent; display:flex; align-items:center; justify-content:center; font-size:1.05rem; cursor:pointer; transition:background .15s, color .15s; }
#asttRoot .asst-btn:disabled { opacity:.3; cursor:default; }
#asttRoot .asst-btn.save    { color:var(--green); }
#asttRoot .asst-btn.delete  { color:var(--red); }
#asttRoot .asst-btn.discard { color:var(--muted); }
#asttRoot .asst-btn.save:hover:not(:disabled)   { background:var(--green); color:#fff; }
#asttRoot .asst-btn.delete:hover:not(:disabled) { background:var(--red);   color:#fff; }
#asttRoot .asst-btn.discard:hover:not(:disabled){ background:var(--muted); color:#fff; }
#asttRoot .asst-empty { padding:32px 0; text-align:center; color:var(--muted); border:1px dashed var(--line); }
#asttRoot .asst-empty i { display:block; font-size:1.6rem; opacity:.35; margin-bottom:4px; }
#asttRoot .asst-hint { margin-top:10px; font-size:.75rem; color:var(--muted); }

@media (max-width:575px) {
    #asttRoot .asst-head { flex-direction:column; }
    #asttRoot .asst-head .s-btn { width:100%; }
}
</style>

<div id="asttRoot">
    <div class="asst-head">
        <div>
            <h3>Assistance Type <span class="asst-count" id="asttCount"><?= $count ?></span></h3>
            <p>Add, rename or remove assistance types.</p>
        </div>
        <button type="button" class="s-btn" data-act="add"><i class="bi bi-plus-lg"></i> Add Type</button>
    </div>

    <div class="asst-search">
        <i class="bi bi-search"></i>
        <input type="text" id="asttSearch" placeholder="Search types…" autocomplete="off">
    </div>

    <div class="asst-list" id="asttList">
        <?php if ($loadError): ?>
            <div class="asst-empty"><i class="bi bi-exclamation-circle"></i><?= htmlspecialchars($loadError) ?></div>
        <?php endif; ?>
        <?php foreach ($types as $row): $id = (int)$row['id']; $name = (string)$row['type_name']; ?>
        <div class="asst-item" data-id="<?= $id ?>">
            <span class="asst-num"></span>
            <input type="text" class="asst-input" maxlength="150"
                   value="<?= htmlspecialchars($name) ?>"
                   data-original="<?= htmlspecialchars($name) ?>"
                   placeholder="Enter type name…" aria-label="Type name">
            <button type="button" class="asst-btn save" data-act="save" title="Save changes" disabled><i class="bi bi-check-lg"></i></button>
            <button type="button" class="asst-btn delete" data-act="delete" title="Delete"><i class="bi bi-trash3"></i></button>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="asst-hint">Edit a name, then press <b>Enter</b> or the <i class="bi bi-check-lg"></i> button to save. <b>Esc</b> undoes the change.</div>
</div>

<script>
(function () {
    'use strict';

    var root = document.getElementById('asttRoot');
    if (!root) return;

    var API   = '/backend/assistance/alter_assistance_type.php';
    var list  = document.getElementById('asttList');
    var count = document.getElementById('asttCount');
    var search= document.getElementById('asttSearch');
    var tempSeq = 0;

    /* ── Alerts with the flat images (embedded: no files needed on the server) ── */
    var SVG = {"success-saved": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 14 H76 L92 30 V106 H30 Z\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M76 14 V30 H92\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M42 44 H72 M42 56 H66\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"58\" y=\"62\" width=\"44\" height=\"44\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:40\" d=\"M68 84 L76 92 L92 75\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "success-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:80\" d=\"M38 61 L53 76 L83 45\" stroke=\"#fff\" stroke-width=\"7\"/></svg>", "error-failed": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 14 H76 L92 30 V106 H30 Z\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M76 14 V30 H92\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M42 44 H72 M42 56 H66\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"58\" y=\"62\" width=\"44\" height=\"44\" fill=\"#f11616\"/></g><path class=\"d\" style=\"--l:24\" d=\"M70 74 L90 94\" stroke=\"#fff\" stroke-width=\"5\"/><path class=\"d\" style=\"--l:24;animation-delay:.45s\" d=\"M90 74 L70 94\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "error-network": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M20 50 C42 28 78 28 100 50\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><path d=\"M33 64 C49 48 71 48 87 64\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><path d=\"M46 78 C55 70 65 70 74 78\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><rect x=\"55\" y=\"86\" width=\"10\" height=\"10\" fill=\"#1e1e1e\"/></g><path class=\"d\" style=\"--l:120\" d=\"M22 22 L98 98\" stroke=\"#f11616\" stroke-width=\"7\"/></svg>", "warning-delete": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 34 H90\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M48 34 V24 H72 V34\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M36 34 L40 104 H80 L84 34\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M52 50 V88 M68 50 V88\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"66\" y=\"66\" width=\"40\" height=\"40\" fill=\"#ffc107\"/></g><path class=\"d\" style=\"--l:30\" d=\"M86 74 V90\" stroke=\"#1e1e1e\" stroke-width=\"5\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"83.5\" y=\"96\" width=\"5\" height=\"5\" fill=\"#1e1e1e\"/></svg>", "warning-square": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fff8e1\" stroke=\"#ffc107\" stroke-width=\"3\"/></g><path class=\"d\" style=\"--l:30\" d=\"M60 40 V66\" stroke=\"#1e1e1e\" stroke-width=\"7\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"56.5\" y=\"78\" width=\"7\" height=\"7\" fill=\"#1e1e1e\"/></svg>"};
    function svgUrl(name) {
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent('<!--' + Date.now() + '-->' + SVG[name]);
    }
    function look(img, icon) {
        return SVG[img]
            ? { imageUrl: svgUrl(img), imageWidth: 96, imageHeight: 96, imageAlt: icon }
            : { icon: icon };
    }
    function pop(kind, img, title, html, extra) {
        if (typeof Swal === 'undefined') { alert(title + '\n\n' + String(html).replace(/<[^>]*>/g, '')); return Promise.resolve({}); }
        return Swal.fire(Object.assign({
            title: title,
            html: html,
            confirmButtonColor: kind === 'success' ? '#198754' : (kind === 'error' ? '#f11616' : '#2631fd'),
            cancelButtonColor: '#6c757d',
            customClass: { popup: 'rounded-0' }
        }, look(img, kind), extra || {}));
    }
    var ok   = function (title, html, img) { return pop('success', img || 'success-saved', title, html, { timer: 1600, showConfirmButton: false }); };
    var fail = function (title, html, img) { return pop('error',   img || 'error-failed',  title, html); };
    var warn = function (title, html)      { return pop('warning', 'warning-square',       title, html); };

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ── Server call: network error vs. bad reply are told apart ── */
    function post(params) {
        return fetch(API, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams(params).toString()
        }).then(function (r) {
            return r.text().then(function (t) {
                try { return JSON.parse(t); }
                catch (e) {
                    console.error('alter_assistance_type.php returned:', r.status, t);
                    var err = new Error('Server returned an unexpected response (HTTP ' + r.status + ').');
                    err.server = true;
                    throw err;
                }
            });
        });
    }
    function onError(err) {
        if (err && err.server) fail('Server Error', esc(err.message), 'error-failed');
        else fail('Network Error', 'Could not reach the server. Check your connection and try again.', 'error-network');
    }

    /* ── Helpers ── */
    var items = function () { return Array.prototype.slice.call(list.querySelectorAll('.asst-item')); };
    var norm  = function (s) { return String(s || '').trim().replace(/\s+/g, ' ').toLowerCase(); };

    function renumber() {
        var n = 0;
        items().forEach(function (it) {
            var num = it.querySelector('.asst-num');
            if (it.style.display === 'none') return;
            num.textContent = it.classList.contains('is-new') ? 'NEW' : String(++n);
        });
        var saved = items().filter(function (it) { return !it.classList.contains('is-new'); }).length;
        count.textContent = saved;

        var empty = list.querySelector('.asst-empty.auto');
        var anyShown = items().some(function (it) { return it.style.display !== 'none'; });
        if (!anyShown && !empty) {
            empty = document.createElement('div');
            empty.className = 'asst-empty auto';
            list.appendChild(empty);
        }
        if (empty) {
            if (anyShown) empty.remove();
            else empty.innerHTML = '<i class="bi bi-database-slash"></i>' + (search.value.trim() ? 'No type matches your search.' : 'No assistance types yet.');
        }
    }

    function markDirty(it) {
        var input = it.querySelector('.asst-input');
        var dirty = !it.classList.contains('is-new') && input.value.trim() !== input.getAttribute('data-original');
        it.classList.toggle('dirty', dirty);
        var save = it.querySelector('[data-act="save"]');
        if (save) save.disabled = it.classList.contains('is-new') ? !input.value.trim() : !dirty;
    }

    // Same name already in the list (case and spacing ignored)?
    function duplicateOf(it, name) {
        var key = norm(name);
        return items().find(function (o) {
            return o !== it && !o.classList.contains('is-new') &&
                   norm(o.querySelector('.asst-input').getAttribute('data-original')) === key;
        });
    }

    function setBusy(it, busy) {
        it.querySelectorAll('button, input').forEach(function (el) { el.disabled = busy; });
        if (!busy) markDirty(it);
    }

    function actionsFor(isNew) {
        return isNew
            ? '<button type="button" class="asst-btn save" data-act="save" title="Save" disabled><i class="bi bi-check-lg"></i></button>' +
              '<button type="button" class="asst-btn discard" data-act="discard" title="Discard"><i class="bi bi-x-lg"></i></button>'
            : '<button type="button" class="asst-btn save" data-act="save" title="Save changes" disabled><i class="bi bi-check-lg"></i></button>' +
              '<button type="button" class="asst-btn delete" data-act="delete" title="Delete"><i class="bi bi-trash3"></i></button>';
    }

    /* ── Add ── */
    function addRow() {
        var open = list.querySelector('.asst-item.is-new');
        if (open) { open.querySelector('.asst-input').focus(); return; }   // one new row at a time

        if (search.value) { search.value = ''; filter(); }

        var it = document.createElement('div');
        it.className = 'asst-item is-new';
        it.dataset.id = 'new' + (++tempSeq);
        it.innerHTML = '<span class="asst-num"></span>' +
            '<input type="text" class="asst-input" maxlength="150" data-original="" placeholder="Enter type name…" aria-label="Type name">' +
            actionsFor(true);
        list.insertBefore(it, list.firstChild);
        renumber();
        list.scrollTop = 0;
        it.querySelector('.asst-input').focus();
    }

    /* ── Save (new or existing) ── */
    function save(it) {
        var input = it.querySelector('.asst-input');
        var name  = input.value.trim().replace(/\s+/g, ' ');
        var isNew = it.classList.contains('is-new');

        if (!name) {
            warn('Name Required', 'Type name cannot be empty.').then(function () { input.focus(); });
            return;
        }
        if (!isNew && name === input.getAttribute('data-original')) return;   // nothing changed

        var dup = duplicateOf(it, name);
        if (dup) {
            warn('Already Exists', '"<strong>' + esc(dup.querySelector('.asst-input').getAttribute('data-original')) + '</strong>" is already in the list.')
                .then(function () { input.focus(); });
            return;
        }

        setBusy(it, true);
        post(isNew ? { action: 'add', type_name: name }
                   : { action: 'edit', id: it.dataset.id, type_name: name })
        .then(function (data) {
            if (!data || data.status !== 'success') {
                fail(isNew ? 'Could Not Add' : 'Update Failed', esc((data && data.message) || 'Please try again.'));
                return;
            }
            input.value = name;
            input.setAttribute('data-original', name);
            if (isNew) {
                it.classList.remove('is-new');
                if (data.id) it.dataset.id = String(data.id);
                it.querySelectorAll('.asst-btn').forEach(function (b) { b.remove(); });
                it.insertAdjacentHTML('beforeend', actionsFor(false));
                ok('Added!', '"<strong>' + esc(name) + '</strong>" was added.', 'success-saved');
            } else {
                ok('Updated!', '"<strong>' + esc(name) + '</strong>" was saved.', 'success-saved');
            }
        })
        .catch(onError)
        .finally(function () { setBusy(it, false); renumber(); });
    }

    /* ── Delete ── */
    function del(it) {
        var name = it.querySelector('.asst-input').getAttribute('data-original') || 'this type';
        pop('warning', 'warning-delete', 'Delete Assistance Type?',
            '"<strong>' + esc(name) + '</strong>" will be permanently removed.',
            { showCancelButton: true, confirmButtonText: 'Delete', cancelButtonText: 'Cancel',
              confirmButtonColor: '#f11616', reverseButtons: true, focusCancel: true })
        .then(function (r) {
            if (!r.isConfirmed) return;
            setBusy(it, true);
            post({ action: 'delete', id: it.dataset.id })
            .then(function (data) {
                if (!data || data.status !== 'success') {
                    setBusy(it, false);
                    fail('Delete Failed', esc((data && data.message) || 'Please try again.'));
                    return;
                }
                it.style.transition = 'opacity .2s';
                it.style.opacity = '0';
                setTimeout(function () { it.remove(); renumber(); }, 200);
                ok('Deleted!', '"<strong>' + esc(name) + '</strong>" was removed.', 'success-circle');
            })
            .catch(function (e) { setBusy(it, false); onError(e); });
        });
    }

    function discard(it) {
        it.style.transition = 'opacity .15s';
        it.style.opacity = '0';
        setTimeout(function () { it.remove(); renumber(); }, 150);
    }

    /* ── Search ── */
    function filter() {
        var q = norm(search.value);
        items().forEach(function (it) {
            var v = norm(it.querySelector('.asst-input').value);
            it.style.display = (!q || it.classList.contains('is-new') || v.indexOf(q) !== -1) ? '' : 'none';
        });
        renumber();
    }

    /* ── Events (bound to this fragment only, so reopening the modal never doubles them) ── */
    root.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn || btn.disabled) return;
        var it = btn.closest('.asst-item');
        switch (btn.dataset.act) {
            case 'add':     addRow();   break;
            case 'save':    save(it);   break;
            case 'delete':  del(it);    break;
            case 'discard': discard(it); break;
        }
    });

    list.addEventListener('input', function (e) {
        var it = e.target.closest('.asst-item');
        if (it) markDirty(it);
    });

    list.addEventListener('keydown', function (e) {
        var it = e.target.closest('.asst-item');
        if (!it || !e.target.classList.contains('asst-input')) return;
        if (e.key === 'Enter') { e.preventDefault(); save(it); }
        if (e.key === 'Escape') {
            e.preventDefault(); e.stopPropagation();          // don't close the modal
            if (it.classList.contains('is-new')) discard(it);
            else { e.target.value = e.target.getAttribute('data-original'); markDirty(it); }
        }
    });

    search.addEventListener('input', filter);

    renumber();
})();
</script>

<?php if (!$isAjax): ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</body>
</html>
<?php endif; ?>