/* Household app — page script (was inside index.php). Settings come from window.APK (views/app.php). */
(function () {
'use strict';
var CAN_EDIT = !!(window.APK && APK.canEdit);
var API = location.pathname + '?api=';
var $ = function (id) { return document.getElementById(id); };
var view = $('view');
var META = null;

/* ── Helpers ─────────────────────────────────────────────────────────── */
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]; }); }
function peso(n) { return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
function num(n) { return Number(n || 0).toLocaleString('en-PH'); }
function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
function photo(list, alt) {
    list = (list || []).slice(); if (!list.length) list.push(alt);
    return '<img src="' + esc(list[0]) + '" alt="" loading="lazy" data-next="' + esc(JSON.stringify(list.slice(1).concat([alt]))) + '" onerror="apkImg(this)">';
}
window.apkImg = function (img) {
    var n = []; try { n = JSON.parse(img.getAttribute('data-next') || '[]'); } catch (e) {}
    if (!n.length) { img.onerror = null; return; }
    img.setAttribute('data-next', JSON.stringify(n.slice(1))); img.src = n[0];
};
function loading() { return '<div class="load"><div class="spin"></div></div>'; }
// Voting status icon (from the voters' list): Y SPG ✓ green, N MFA ✕ red, U unverified ? grey
var HAS_VOTERS = !!(window.APK && APK.hasVoters);
var VOTE = { Y: ['check-circle-fill', 'vs-y', 'SPG'], N: ['x-circle-fill', 'vs-n', 'MFA'], U: ['question-circle-fill', 'vs-u', 'Unverified'] };
function vIcon(v) {
    var x = VOTE[String(v || '').toUpperCase()];
    return x ? ' <i class="bi bi-' + x[0] + ' vs ' + x[1] + '" title="' + x[2] + '" aria-label="' + x[2] + '"></i>' : '';
}
function vLabel(v) {
    var x = VOTE[String(v || '').toUpperCase()];
    if (!x && !HAS_VOTERS) return '';
    return x ? '<span class="vtag ' + x[1] + '"><i class="bi bi-' + x[0] + '"></i>' + x[2] + '</span>' : '<span class="vtag vs-u"><i class="bi bi-dash-circle"></i>Not in voters\' list</span>';
}
function emptyBox(icon, text) { return '<div class="empty"><i class="bi bi-' + icon + '"></i>' + esc(text) + '</div>'; }

var toastT;
function toast(text, bad) {
    var t = $('toast');
    t.className = 'toast on ' + (bad ? 'bad' : 'ok');
    t.querySelector('i').className = 'bi bi-' + (bad ? 'exclamation-circle-fill' : 'check-circle-fill');
    t.querySelector('span').textContent = text;
    clearTimeout(toastT); toastT = setTimeout(function () { t.classList.remove('on'); }, bad ? 4500 : 2600);
}
var routeGen = 0;   // goes up on every screen change / refresh; older replies are dropped
function get(what, params) {
    var q = API + encodeURIComponent(what), gen = routeGen;
    Object.keys(params || {}).forEach(function (k) { if (params[k] !== '' && params[k] != null) q += '&' + k + '=' + encodeURIComponent(params[k]); });
    q += '&_=' + Date.now();   // never served from a cache (WebView, hosting cache, proxy)
    return fetch(q, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Cache-Control': 'no-cache' } })
        .then(function (r) {
            if (gen !== routeGen && what !== 'meta' && what !== 'news') return new Promise(function () {});   // screen changed: ignore this old reply
            if (r.status === 401) { location.replace(location.pathname + '?expired=1'); throw new Error('signed out'); }
            return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; });
        })
        .then(function (d) {
            if (gen !== routeGen && what !== 'meta' && what !== 'news') return new Promise(function () {});   // checked again after reading the reply
            if (!d.ok) throw new Error(d.msg || 'Something went wrong.'); return d;
        });
}
function failBox(err, retry) {
    return '<div class="empty"><i class="bi bi-exclamation-triangle"></i>' + esc(err.message || 'Could not load.') +
           '<div style="margin-top:12px;"><button type="button" class="btn alt" data-retry>Try again</button></div></div>';
}
function loadMeta() {
    if (META) return Promise.resolve(META);
    return get('meta').then(function (d) { META = d; return d; });
}
function opts(list, cur, blank) {
    var h = blank !== false ? '<option value=""></option>' : '', found = false;
    (list || []).forEach(function (v) {
        var sel = String(v).toUpperCase() === String(cur || '').toUpperCase(); if (sel) found = true;
        h += '<option value="' + esc(v) + '"' + (sel ? ' selected' : '') + '>' + esc(v) + '</option>';
    });
    if (cur && !found) h += '<option value="' + esc(cur) + '" selected>' + esc(cur) + '</option>';
    return h;
}
// Forms use the official list (same as the website's form); filters use what is saved in the records
function towns(used) { return Object.keys((META && (used ? META.used : META.places)) || {}).sort(); }
function brgys(town, used) { return ((META && (used ? META.used : META.places)) || {})[used ? town : String(town || '').toUpperCase()] || []; }

/* ── Top bar / nav state ─────────────────────────────────────────────── */
var TITLES = { home: 'Household', residents: 'Residents', households: 'Households', assistance: 'Assistance' };
function setTop(title, sub, back) {
    $('topTitle').textContent = title;
    $('topSub').textContent = sub || ((window.APK && APK.userName) || '');
    $('topBack').hidden = !back; $('topLogo').hidden = !!back;
}
function setTab(tab) {
    document.querySelectorAll('#nav a[data-tab]').forEach(function (a) {
        var on = a.getAttribute('data-tab') === tab, i = a.querySelector('i');
        a.classList.toggle('on', on);
        if (i && a.getAttribute('data-tab') !== 'scan') {
            var base = i.className.replace(/-fill\b/, '');
            i.className = on ? base + '-fill' : base;          // filled icon on the selected tab
        }
    });
}
$('topBack').addEventListener('click', function () { if (history.length > 1) history.back(); else location.hash = '#home'; });
/* ── Refresh: reload this screen with fresh data (also drops the saved lists and form lists) ── */
var refreshing = false, refreshDone = null;
function refresh(quiet) {
    if (refreshing || sheetOpen || scanOpen) return;
    if (!navigator.onLine) { toast('No internet connection.', true); return; }
    refreshing = true;
    var btn = $('topRefresh'); btn.classList.add('spinning'); btn.disabled = true;
    META = null;
    Object.keys(LS).forEach(function (k) { LS[k].loaded = false; });
    scrollMem = {};
    window.scrollTo(0, 0);
    var done = refreshDone = function (ok) {
        if (!refreshing) return; refreshing = false; refreshDone = null; btn.classList.remove('spinning'); btn.disabled = false;
        if (!quiet) toast(ok ? 'Updated.' : 'Could not refresh. Please try again.', !ok);
    };
    Promise.resolve(route(true)).then(function () { done(!view.querySelector('[data-retry]')); }, function () { done(false); });
    loadMeta().catch(function () {});
    checkNews();
}
$('topRefresh').addEventListener('click', function () { refresh(false); });

/* Pull down at the top of the screen to refresh */
(function () {
    var y0 = null, pull = 0, ind = document.createElement('div');
    ind.className = 'ptr'; ind.innerHTML = '<i class="bi bi-arrow-down"></i>';
    document.body.appendChild(ind);
    document.addEventListener('touchstart', function (e) {
        y0 = (window.scrollY <= 0 && !sheetOpen && !scanOpen && !refreshing && e.touches.length === 1) ? e.touches[0].clientY : null; pull = 0;
    }, { passive: true });
    document.addEventListener('touchmove', function (e) {
        if (y0 === null) return;
        pull = Math.max(0, Math.min(120, (e.touches[0].clientY - y0) * 0.5));
        if (window.scrollY > 0) { pull = 0; y0 = null; }
        ind.style.transform = 'translate(-50%,' + (pull - 48) + 'px) rotate(' + (pull * 3) + 'deg)';
        ind.classList.toggle('ready', pull > 64);
        ind.style.opacity = pull > 8 ? 1 : 0;
    }, { passive: true });
    document.addEventListener('touchend', function () {
        if (y0 !== null && pull > 64) refresh(false);
        y0 = null; pull = 0;
        ind.style.transform = ''; ind.style.opacity = 0; ind.classList.remove('ready');
    });
})();

/* ── "New" badges on the tabs ──────────────────────────────────────────
   Remembers (on this phone) the newest record you have seen per tab; the server counts what came after. */
var NEWS_KEYS = ['residents', 'households', 'assistance'], newsMax = null, newsT = null;
function seenGet() { try { return JSON.parse(localStorage.getItem('hhSeen') || '{}') || {}; } catch (e) { return {}; } }
function seenSet(o) { try { localStorage.setItem('hhSeen', JSON.stringify(o)); } catch (e) {} }
function badge(tab, n) {
    var a = document.querySelector('#nav a[data-tab="' + tab + '"]'); if (!a) return;
    var b = a.querySelector('.nb');
    if (n > 0) {
        if (!b) { b = document.createElement('span'); b.className = 'nb'; a.appendChild(b); }
        b.textContent = n > 99 ? '99+' : n;
        a.classList.add('has-new'); a.setAttribute('aria-label', a.textContent.replace(/\d+\+?$/, '') + ' (' + n + ' new)');
    } else {
        if (b) b.remove();
        a.classList.remove('has-new'); a.removeAttribute('aria-label');
    }
}
function markSeen(tab) {
    if (NEWS_KEYS.indexOf(tab) === -1) return;
    badge(tab, 0);
    if (!newsMax) return;
    var s = seenGet(); s[tab] = newsMax[tab]; seenSet(s);
}
function checkNews() {
    if (!navigator.onLine || document.visibilityState === 'hidden') return Promise.resolve();
    var s = seenGet(), q = {};
    NEWS_KEYS.forEach(function (k) { q[k] = s[k] == null ? -1 : s[k]; });
    return get('news', q).then(function (d) {
        newsMax = d.max;
        var cur = (location.hash || '#home').slice(1).split('/')[0], changed = false;
        NEWS_KEYS.forEach(function (k) {
            if (s[k] == null || k === cur) { s[k] = d.max[k]; changed = true; badge(k, 0); }   // first time, or you are on that tab
            else badge(k, d.new[k]);
        });
        if (changed) seenSet(s);
    }).catch(function () {});
}
// What you add yourself is not "new" for you
function absorbOwn(keys) {
    get('news', {}).then(function (d) {
        newsMax = d.max; var s = seenGet();
        keys.forEach(function (k) { if (s[k] != null) s[k] = Math.max(s[k], d.max[k]); badge(k, 0); });
        seenSet(s);
    }).catch(function () {});
}
function newsLoop() { clearTimeout(newsT); newsT = setTimeout(function () { checkNews().then(newsLoop); }, 60000); }
// Tapping the tab you are already on reloads it (and clears its badge)
document.querySelectorAll('#nav a[data-tab]').forEach(function (a) {
    a.addEventListener('click', function (e) {
        var tab = a.getAttribute('data-tab');
        if (tab !== 'scan' && location.hash.slice(1).split('/')[0] === tab && a.classList.contains('has-new')) {
            e.preventDefault(); markSeen(tab); LS[tab] && (LS[tab].loaded = false); route(true);
        }
    });
});
document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') checkNews().then(newsLoop); });
document.addEventListener('visibilitychange', function () {
    if ($('fc').hidden) return;
    if (document.hidden) fcStop(); else if (!$('fcLive').hidden) fcStart();
});

/* Back in the app after a while (e.g. 5 minutes in another app): refresh quietly */
var hiddenAt = 0;
document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') hiddenAt = Date.now();
    else if (hiddenAt && Date.now() - hiddenAt > 5 * 60 * 1000) refresh(true);
});
$('topOut').addEventListener('click', function () {
    openSheet('<i class="bi bi-box-arrow-right"></i>Sign out', '<p style="font-size:.9rem;line-height:1.5;">Sign out of the app on this phone?</p>',
        '<button type="button" class="btn ghost" data-close>Cancel</button><a class="btn" href="' + location.pathname + '?logout=1"><i class="bi bi-box-arrow-right"></i>Sign out</a>');
});

/* ── Sheet (forms, filters, confirm) ─────────────────────────────────── */
var sheetOpen = false, sheetOnClose = null, afterClose = null;
function openSheet(title, body, foot, full, onClose) {
    $('shTitle').innerHTML = title; $('shBody').innerHTML = body; $('shFoot').innerHTML = foot || '';
    $('shFoot').hidden = !foot;
    $('sheet').classList.toggle('full', !!full);
    $('sheet').classList.add('on'); $('dim').classList.add('on');
    $('shBody').scrollTop = 0;
    sheetOnClose = onClose || null;
    if (!sheetOpen) { sheetOpen = true; history.pushState({ sheet: 1 }, ''); }   // phone back button closes it
    document.body.style.overflow = 'hidden';
}
// then(): runs after the sheet's history entry is gone (so a following navigation isn't undone)
function closeSheet(fromPop, then) {
    if (!sheetOpen) { if (then) then(); return; }
    var extraBack = 0;
    if (pickOpen) { var pk = document.querySelector('#sheet .pick'); if (pk) pk.remove(); pickOpen = false; extraBack = 1; }
    sheetOpen = false;
    $('sheet').classList.remove('on'); $('dim').classList.remove('on');
    document.body.style.overflow = '';
    if (sheetOnClose) { var f = sheetOnClose; sheetOnClose = null; f(); }
    if (fromPop) { if (then) then(); }
    else { afterClose = then || null; history.go(-1 - extraBack); }
}
$('shX').addEventListener('click', function () { closeSheet(); });
$('dim').addEventListener('click', function () { closeSheet(); });
$('sheet').addEventListener('click', function (e) { if (e.target.closest('[data-close]')) closeSheet(); });
window.addEventListener('popstate', function () {
    if (ignorePop) { ignorePop = false; return; }      // our own history.back() after closing the head picker / face camera
    if (!$('fc').hidden) { closeFace(true); return; }   // phone back button closes the face camera
    if (scanOpen) { closeScanner(true); return; }      // phone back button closes the scanner
    if (pickOpen) { var pk = document.querySelector('#sheet .pick'); if (pk && pk._close) pk._close(true); return; }
    if (sheetOpen) closeSheet(true);
    else if (afterClose) { var f = afterClose; afterClose = null; f(); }
});

/* ── Router ──────────────────────────────────────────────────────────── */
var scrollMem = {};
var lastKey = '';
function route(force) {
    routeGen++;
    if (refreshing && !force && refreshDone) refreshDone(true);   // moved to another screen while refreshing
    var h = (location.hash || '#home').slice(1);
    var parts = h.split('/');
    var key = parts[0] || 'home';
    if (lastKey) scrollMem[lastKey] = window.scrollY;
    var full = h;
    $('fab').hidden = true;
    if (key === 'person' && parts[1]) { setTab('residents'); return showPerson(+parts[1], full); }
    if (key === 'household' && parts[1]) { setTab('households'); return showHousehold(+parts[1], full); }
    if (!TITLES[key]) key = 'home';
    setTab(key); setTop(TITLES[key], '', false);
    markSeen(key);
    lastKey = key;
    return ({ home: showHome, residents: showResidents, households: showHouseholds, assistance: showAssistance })[key](force);
}
window.addEventListener('hashchange', function () { if (!sheetOpen && !scanOpen) route(); });

/* ── HOME ─────────────────────────────────────────────────────────────── */
function showHome() {
    view.innerHTML = loading();
    return get('stats').then(function (d) {
        var pct = function (a, b) { return b ? a / b * 100 : 0; };
        var fmtPct = function (v) { return v > 0 && v < 0.1 ? '&lt;0.1%' : v > 0 && v < 10 ? v.toFixed(1) + '%' : Math.round(v) + '%'; };
        var cover = pct(d.assisted, d.residents);
        var hr = new Date().getHours();
        var hello = hr < 12 ? 'Good morning' : hr < 18 ? 'Good afternoon' : 'Good evening';
        var first = (((window.APK && APK.userName) || '') || '').split(' ')[0];
        var trend = d.monthCount - d.lastMonthCount;
        var mMax = Math.max(1, Math.max.apply(null, d.months.map(function (m) { return m.c; })));
        var pMax = Math.max(1, (d.programs[0] || {}).c || 1);
        var tMax = Math.max(1, (d.towns[0] || {}).c || 1);
        var sexT = d.sex.m + d.sex.f, ageT = d.ages.kids + d.ages.adults + d.ages.seniors;

        var h = '';
        // Greeting + coverage
        h += '<div class="hero"><div class="hi">' + hello + (first ? ', ' + esc(first) : '') + '</div>' +
             '<div class="dt">' + new Date().toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) + '</div>' +
             '<div class="cov"><div class="cv"><b>' + fmtPct(cover) + '</b> of residents have received assistance</div>' +
             '<div class="meter"><u style="width:' + Math.min(100, cover).toFixed(1) + '%;min-width:' + (d.assisted ? '3px' : '0') + '"></u></div>' +
             '<div class="cs">' + num(d.assisted) + ' of ' + num(d.residents) + ' residents</div></div></div>';
        // Counts
        h += '<div class="stats">' +
             stat('people', 'Residents', num(d.residents), d.households ? (d.residents / d.households).toFixed(1) + ' per household' : '') +
             stat('houses', 'Households', num(d.households), '') +
             stat('person-check', 'Assisted', num(d.assisted), 'people') +
             stat('gift', 'Given', num(d.given), d.monthCount + ' this month' + (trend ? ' (' + (trend > 0 ? '▲' : '▼') + Math.abs(trend) + ')' : '')) +
             '</div>';
        h += '<div class="dash">';
        // Assistance per month
        h += '<div class="panel"><div class="ph-h"><i class="bi bi-bar-chart-fill"></i>Assistance per month<span>last 6 months</span></div>' +
             '<div class="cols6">' + d.months.map(function (m) {
                 return '<div class="c6' + (m.now ? ' now' : '') + '"><em>' + (m.c ? num(m.c) : '') + '</em><i><u style="height:' + Math.max(m.c ? 4 : 0, m.c / mMax * 100).toFixed(1) + '%"></u></i><small>' + esc(m.m) + '</small></div>';
             }).join('') + '</div></div>';
        // Programs
        h += '<div class="panel"><div class="ph-h"><i class="bi bi-gift-fill"></i>Top programs<span>records</span></div>' +
             (d.programs.length ? '<div class="hb">' + d.programs.map(function (p) {
                 return '<a class="hrow" href="#assistance" data-program="' + esc(p.n) + '"><b>' + esc(p.n) + '</b><i><u style="width:' + (p.c / pMax * 100).toFixed(1) + '%"></u></i><span>' + num(p.c) + '</span></a>';
             }).join('') + '</div>' : emptyBox('gift', 'No assistance recorded yet.')) + '</div>';
        // Who the residents are
        h += '<div class="panel"><div class="ph-h"><i class="bi bi-person-lines-fill"></i>Residents<span>' + num(d.residents) + '</span></div>' +
             '<div class="split"><div class="sl"><span>Male</span><b>' + num(d.sex.m) + '</b></div><div class="sl r"><span>Female</span><b>' + num(d.sex.f) + '</b></div></div>' +
             '<div class="stack"><u class="m" style="width:' + pct(d.sex.m, sexT).toFixed(1) + '%"></u><u class="f" style="width:' + pct(d.sex.f, sexT).toFixed(1) + '%"></u></div>' +
             '<div class="ages">' +
               ageBox('Children', '0–17', d.ages.kids, ageT) + ageBox('Adults', '18–59', d.ages.adults, ageT) + ageBox('Seniors', '60+', d.ages.seniors, ageT) +
             '</div>' +
             (d.deceased ? '<div class="foot-n"><i class="bi bi-info-circle"></i>' + num(d.deceased) + ' marked deceased</div>' : '') + '</div>';
        // By town
        h += '<div class="panel"><div class="ph-h"><i class="bi bi-geo-alt-fill"></i>By town<span>residents · assisted</span></div>' +
             (d.towns.length ? '<div class="towns">' + d.towns.map(function (t) {
                 var ap = pct(+t.aid, +t.c);
                 return '<a class="tw" href="#residents" data-town="' + esc(t.t) + '"><div class="tt"><b>' + esc(t.t) + '</b><span>' + num(t.c) + ' · <em>' + fmtPct(ap) + '</em></span></div>' +
                        '<div class="tb"><u style="width:' + (t.c / tMax * 100).toFixed(1) + '%"><s style="width:' + ap.toFixed(1) + '%"></s></u></div></a>';
             }).join('') + '</div><div class="legend"><span><i class="lg1"></i>Residents</span><span><i class="lg2"></i>Assisted</span></div>' : emptyBox('geo-alt', 'No residents yet.')) + '</div>';
        h += '</div>';
        // Latest assistance
        h += '<div class="sec">Latest assistance<span class="r"><a href="#assistance">See all</a></span></div>' +
            (d.recent.length ? '<div class="list grid home">' + d.recent.map(function (r) {
                return '<a class="li" href="#person/' + r.id + '"><span class="ph">' + photo(r.photos, r.alt) + '</span><span class="tx"><div class="n">' + esc(r.name) + vIcon(r.vote) + '</div>' +
                       '<div class="d">' + esc(r.program) + (r.type ? ' · ' + esc(r.type) : '') + '</div></span><span class="m"><b class="peso">' + peso(r.amount) + '</b>' + esc(r.date) + '</span></a>';
            }).join('') + '</div>' : emptyBox('gift', 'No assistance recorded yet.'));
        view.innerHTML = h;
        // Tap a program / town → open its filtered list
        view.querySelectorAll('[data-program]').forEach(function (a) { a.onclick = function () { var s = LS.assistance; s.program = a.dataset.program; s.loaded = false; }; });
        view.querySelectorAll('[data-town]').forEach(function (a) { a.onclick = function () { var s = LS.residents; s.town = a.dataset.town; s.brgy = ''; s.loaded = false; }; });
        restoreScroll('home');
    }).catch(function (e) { view.innerHTML = failBox(e); });
}
function ageBox(label, range, n, total) {
    var p = total ? n / total * 100 : 0;
    return '<div class="ab"><small>' + label + ' <span>' + range + '</span></small><b>' + num(n) + '</b><i><u style="width:' + p.toFixed(1) + '%"></u></i></div>';
}
function stat(icon, k, v, s) { return '<div class="stat"><div class="k"><i class="bi bi-' + icon + '"></i>' + k + '</div><div class="v">' + v + '</div>' + (s ? '<div class="s">' + esc(s) + '</div>' : '') + '</div>'; }
function restoreScroll(key) { window.scrollTo(0, scrollMem[key] || 0); }

/* ── Lists with search, filter and "load more" ───────────────────────── */
var LS = {
    residents:  { q: '', town: '', brgy: '', aid: '', rows: [], offset: 0, more: false, total: 0, loaded: false },
    households: { q: '', town: '', brgy: '', rows: [], offset: 0, more: false, total: 0, loaded: false },
    assistance: { q: '', program: '', from: '', to: '', town: '', rows: [], offset: 0, more: false, loaded: false, sum: null }
};
function toolsBar(key, ph) {
    var s = LS[key];
    var filtered = key === 'assistance' ? (s.program || s.from || s.to || s.town) : (s.town || s.brgy);
    return '<div class="tools"><div class="search"><div class="box"><i class="bi bi-search"></i>' +
        '<input type="search" id="q" placeholder="' + esc(ph) + '" value="' + esc(s.q) + '" enterkeyhint="search" autocomplete="off">' +
        '<button type="button" class="x" id="qx"' + (s.q ? '' : ' hidden') + ' aria-label="Clear"><i class="bi bi-x-circle-fill"></i></button></div>' +
        '<button type="button" class="fbtn' + (filtered ? ' on' : '') + '" id="fbtn" aria-label="Filter"><i class="bi bi-sliders"></i></button></div>' +
        '<div class="chips" id="chips"></div></div>';
}
function chipsFor(key) {
    var s = LS[key], c = [];
    if (key === 'residents') c.push('<button type="button" class="chip' + (s.aid ? ' on' : '') + '" data-chip="aid"><i class="bi bi-gift"></i>With assistance</button>');
    if (s.program) c.push('<button type="button" class="chip on" data-clear="program">' + esc(s.program) + '<i class="bi bi-x"></i></button>');
    if (s.town) c.push('<button type="button" class="chip on" data-clear="town">' + esc(s.town) + '<i class="bi bi-x"></i></button>');
    if (s.brgy) c.push('<button type="button" class="chip on" data-clear="brgy">' + esc(s.brgy) + '<i class="bi bi-x"></i></button>');
    if (s.from || s.to) c.push('<button type="button" class="chip on" data-clear="dates">' + esc((s.from || '…') + ' → ' + (s.to || '…')) + '<i class="bi bi-x"></i></button>');
    $('chips').innerHTML = c.join(''); $('chips').hidden = !c.length;
}
function wireTools(key, reload) {
    var s = LS[key], t = null;
    $('q').addEventListener('input', function () {
        var v = this.value; $('qx').hidden = !v;
        clearTimeout(t); t = setTimeout(function () { s.q = v.trim(); reload(true); }, 350);
    });
    $('q').addEventListener('keydown', function (e) { if (e.key === 'Enter') { this.blur(); } });
    $('qx').addEventListener('click', function () { $('q').value = ''; this.hidden = true; s.q = ''; reload(true); });
    $('fbtn').addEventListener('click', function () { filterSheet(key, reload); });
    $('chips').addEventListener('click', function (e) {
        var b = e.target.closest('[data-chip],[data-clear]'); if (!b) return;
        if (b.dataset.chip === 'aid') s.aid = s.aid ? '' : '1';
        var c = b.dataset.clear;
        if (c === 'town') { s.town = ''; s.brgy = ''; }
        else if (c === 'dates') { s.from = ''; s.to = ''; }
        else if (c) s[c] = '';
        reload(true);
    });
    chipsFor(key);
}
function filterSheet(key, reload) {
    loadMeta().then(function () {
        var s = LS[key], body = '';
        if (key === 'assistance') {
            body += '<div class="fg"><label>Program</label><select id="fProgram">' + opts(META.programs, s.program) + '</select></div>' +
                    '<div class="fg2"><div class="fg"><label>From</label><input type="date" id="fFrom" value="' + esc(s.from) + '"></div>' +
                    '<div class="fg"><label>To</label><input type="date" id="fTo" value="' + esc(s.to) + '"></div></div>';
        }
        body += '<div class="fg"><label>Town / municipality</label><select id="fTown">' + opts(towns(true), s.town) + '</select></div>';
        if (key !== 'assistance') body += '<div class="fg"><label>Barangay</label><select id="fBrgy">' + opts(brgys(s.town, true), s.brgy) + '</select></div>';
        openSheet('<i class="bi bi-sliders"></i>Filter', body,
            '<button type="button" class="btn ghost" id="fReset">Reset</button><button type="button" class="btn" id="fApply">Show results</button>');
        if ($('fBrgy')) $('fTown').addEventListener('change', function () { $('fBrgy').innerHTML = opts(brgys(this.value, true), ''); });
        $('fReset').addEventListener('click', function () {
            s.town = ''; s.brgy = ''; s.program = ''; s.from = ''; s.to = ''; closeSheet(false, function () { reload(true); });
        });
        $('fApply').addEventListener('click', function () {
            s.town = $('fTown').value; if ($('fBrgy')) s.brgy = $('fBrgy').value;
            if ($('fProgram')) { s.program = $('fProgram').value; s.from = $('fFrom').value; s.to = $('fTo').value; }
            closeSheet(false, function () { reload(true); });
        });
    }).catch(function (e) { toast(e.message, true); });
}
function infinite(btnId, fn) {
    var b = $(btnId); if (!b) return;
    b.addEventListener('click', fn);
    if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (en) { if (en[0].isIntersecting && !b.disabled) fn(); }, { rootMargin: '300px' });
        io.observe(b);
    }
}

/* ── RESIDENTS ───────────────────────────────────────────────────────── */
function personLi(r) {
    var tags = (r.head ? '<span class="tag yel">Head</span>' : '') + (r.dead ? '<span class="tag red">Deceased</span>' : '');
    return '<a class="li' + (r.head ? ' head' : '') + '" href="#person/' + r.id + '"><span class="ph">' + photo(r.photos, r.alt) + '</span>' +
           '<span class="tx"><div class="n">' + esc(r.name) + vIcon(r.vote) + '</div><div class="d">' + (r.age ? esc(r.age) + ' yrs · ' : '') + esc(r.addr || '—') + '</div></span>' +
           '<span class="m">' + tags + '</span><i class="bi bi-chevron-right go"></i></a>';
}
function showResidents(force) {
    var s = LS.residents;
    view.innerHTML = toolsBar('residents', 'Search name or ID no.') + '<div id="lc"></div><div id="lm"></div>';
    wireTools('residents', load);
    if (CAN_EDIT) { $('fab').hidden = false; $('fab').onclick = function () { personForm({ mode: 'new' }); }; }
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) { paint(); restoreScroll('residents'); return Promise.resolve(); }
    return load(true);

    function load(reset) {
        if (reset) { s.offset = 0; s.rows = []; $('lc').innerHTML = loading(); $('lm').innerHTML = ''; chipsFor('residents'); $('fbtn').classList.toggle('on', !!(s.town || s.brgy)); }
        return get('residents', { q: s.q, town: s.town, brgy: s.brgy, aid: s.aid, offset: s.offset }).then(function (d) {
            s.rows = s.rows.concat(d.rows); s.more = d.more; s.total = d.total; s.offset += d.rows.length; s.loaded = true; s.at = Date.now();
            paint();
        }).catch(function (e) { $('lc').innerHTML = failBox(e); $('lc').querySelector('[data-retry]').onclick = function () { load(true); }; });
    }
    function paint() {
        $('lc').innerHTML = s.rows.length
            ? '<div class="count">' + num(s.total) + ' resident' + (s.total === 1 ? '' : 's') + '</div><div class="list grid">' + s.rows.map(personLi).join('') + '</div>'
            : emptyBox('person', s.q ? 'No resident matches "' + s.q + '".' : 'No residents found.');
        $('lm').innerHTML = s.more ? '<button type="button" class="more" id="lmore">Load more</button>' : '';
        infinite('lmore', function () { $('lmore').disabled = true; $('lmore').textContent = 'Loading…'; load(false); });
    }
}

/* ── RESIDENT PROFILE ────────────────────────────────────────────────── */
var curPerson = null;
function showPerson(id, key) {
    setTop('Resident', '', true);
    view.innerHTML = loading();
    window.scrollTo(0, 0);
    return get('person', { id: id }).then(function (d) {
        var p = d.person; curPerson = d;
        setTop(p.head ? 'Household head' : 'Resident', p.name, true);
        var tags = '';
        if (p.rel) tags += '<span class="tag ' + (p.head ? 'yel' : 'blue') + '">' + esc(p.rel) + '</span>';
        if (p.status) tags += '<span class="tag' + (/deceased/i.test(p.status) ? ' red' : '') + '">' + esc(p.status) + '</span>';
        if (d.assistance.length) tags += '<span class="tag green"><i class="bi bi-gift-fill"></i>' + d.assistance.length + ' assistance</span>';
        var row = function (k, v) { return v ? '<div class="row"><dt>' + k + '</dt><dd>' + esc(v) + '</dd></div>' : ''; };
        var total = d.assistance.reduce(function (a, b) { return a + (b.amount || 0); }, 0);
        view.innerHTML =
            '<div class="who"><span class="ph">' + photo(p.photos, p.alt) + '</span><div style="min-width:0;"><h2>' + esc(p.name) + '</h2>' + vLabel(p.vote) +
            '<div class="sub">' + (p.res ? esc(p.idType || 'ID') + ': ' + esc(p.res) : 'Resident no. ' + p.id) + '</div><div class="tags">' + tags + '</div></div></div>' +
            '<div class="btns">' +
              (CAN_EDIT ? '<button type="button" class="btn green" id="bAid"><i class="bi bi-gift"></i>Give assistance</button>' +
                          '<button type="button" class="btn alt" id="bEdit"><i class="bi bi-pencil"></i>Edit</button>' : '') +
              (p.hh ? '<a class="btn ghost" href="#household/' + p.hh + '"><i class="bi bi-houses"></i>Household</a>' : '') +
              (CAN_EDIT && p.hh ? '<button type="button" class="btn ghost" id="bAddM"><i class="bi bi-person-plus"></i>Add member</button>' : '') +
            '</div>' +
            '<div class="cols"><div>' +
              '<div class="sec">Details</div><dl class="rows">' +
                row('Sex', p.sex) + row('Age', p.age ? p.age + ' years old' : '') + row('Birthday', p.birthday) + row('Civil status', p.civil) +
                row('Cellphone', p.phone) + row('Education', p.educ) + row('Occupation', p.occupation) + row('Course', p.course) +
                row('Religion', p.religion) + row('Address', p.address) + row('Remarks', p.remarks) +
              '</dl></div><div>' +
              '<div class="sec">Assistance received' + (d.assistance.length ? '<span class="r peso">' + peso(total) + '</span>' : '') + '</div>' +
              (d.assistance.length ? '<div class="rows">' + d.assistance.map(aidRow).join('') + '</div>' : '<div class="card">' + emptyBox('gift', 'No assistance recorded yet.') + '</div>') +
              (d.members.length ? '<div class="sec">Household · ' + d.members.length + ' member' + (d.members.length === 1 ? '' : 's') + '</div><div class="list">' +
                d.members.map(function (m) {
                    var me = m.id === p.id;
                    return '<a class="li' + (m.head ? ' head' : '') + '" href="#person/' + m.id + '"' + (me ? ' style="background:#eef0ff;"' : '') + '><span class="ph">' + photo(m.photos, m.alt) + '</span>' +
                           '<span class="tx"><div class="n">' + esc(m.name) + vIcon(m.vote) + (me ? ' <span class="tag blue">Viewing</span>' : '') + '</div><div class="d">' + esc(m.rel || '') + (m.age ? ' · ' + esc(m.age) + ' yrs' : '') + '</div></span>' +
                           '<i class="bi bi-chevron-right go"></i></a>';
                }).join('') + '</div>' : '') +
            '</div></div>';
        if ($('bAid')) $('bAid').onclick = function () { aidForm(p); };
        if ($('bEdit')) $('bEdit').onclick = function () { personForm({ mode: 'edit', person: p }); };
        if ($('bAddM')) $('bAddM').onclick = function () { personForm({ mode: 'member', hh: p.hh, hhHasHead: d.members.some(function (m) { return m.head; }) }); };
    }).catch(function (e) { view.innerHTML = failBox(e); var r = view.querySelector('[data-retry]'); if (r) r.onclick = function () { showPerson(id); }; });
}
function aidRow(a) {
    return '<div class="aid"><b>' + esc(a.program) + '</b><span class="amt peso">' + (a.amount ? peso(a.amount) : '') + '</span>' +
           '<small>' + esc([a.type, a.desc].filter(Boolean).join(' · ')) + (a.date ? ' — ' + esc(a.date) : '') + (a.remarks ? '<br>' + esc(a.remarks) : '') + '</small></div>';
}

/* ── HOUSEHOLDS ──────────────────────────────────────────────────────── */
function showHouseholds(force) {
    var s = LS.households;
    view.innerHTML = toolsBar('households', 'Search a member\'s name') + '<div id="lc"></div><div id="lm"></div>';
    wireTools('households', load);
    if (CAN_EDIT) { $('fab').hidden = false; $('fab').onclick = function () { personForm({ mode: 'head' }); }; }
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) { paint(); restoreScroll('households'); return Promise.resolve(); }
    return load(true);

    function load(reset) {
        if (reset) { s.offset = 0; s.rows = []; $('lc').innerHTML = loading(); $('lm').innerHTML = ''; chipsFor('households'); $('fbtn').classList.toggle('on', !!(s.town || s.brgy)); }
        return get('households', { q: s.q, town: s.town, brgy: s.brgy, offset: s.offset }).then(function (d) {
            s.rows = s.rows.concat(d.rows); s.more = d.more; s.total = d.total; s.offset += d.rows.length; s.loaded = true; s.at = Date.now(); paint();
        }).catch(function (e) { $('lc').innerHTML = failBox(e); $('lc').querySelector('[data-retry]').onclick = function () { load(true); }; });
    }
    function paint() {
        $('lc').innerHTML = s.rows.length
            ? '<div class="count">' + num(s.total) + ' household' + (s.total === 1 ? '' : 's') + '</div><div class="list grid">' + s.rows.map(function (h) {
                return '<a class="li" href="#household/' + h.id + '"><span class="ph">' + photo(h.photos, h.alt) + '</span><span class="tx"><div class="n">' + esc(h.head) + vIcon(h.vote) + '</div>' +
                       '<div class="d">' + esc(h.addr || '—') + '</div></span><span class="m"><b>' + h.members + '</b>member' + (h.members === 1 ? '' : 's') +
                       (h.assisted ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' + h.assisted + '</span>' : '') + '</span></a>';
            }).join('') + '</div>'
            : emptyBox('houses', 'No households found.');
        $('lm').innerHTML = s.more ? '<button type="button" class="more" id="lmore">Load more</button>' : '';
        infinite('lmore', function () { $('lmore').disabled = true; $('lmore').textContent = 'Loading…'; load(false); });
    }
}
function showHousehold(id) {
    setTop('Household', '', true);
    view.innerHTML = loading();
    window.scrollTo(0, 0);
    return get('household', { id: id }).then(function (d) {
        var h = d.household;
        setTop('Household no. ' + h.id, h.head || 'No household head', true);
        view.innerHTML =
            '<div class="who"><span class="ph" style="display:flex;align-items:center;justify-content:center;font-size:2.4rem;color:var(--blue);"><i class="bi bi-houses"></i></span>' +
            '<div style="min-width:0;"><h2>' + esc(h.head || 'No household head yet') + '</h2><div class="sub">' + esc(h.address || '—') + '</div>' +
            '<div class="tags"><span class="tag blue">' + d.members.length + ' member' + (d.members.length === 1 ? '' : 's') + '</span>' +
            (h.given ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' + h.given + ' · ' + peso(h.total) + '</span>' : '') + '</div></div></div>' +
            (CAN_EDIT ? '<div class="btns"><button type="button" class="btn" id="bAddM"><i class="bi bi-person-plus"></i>Add member</button></div>' : '') +
            '<div class="sec">Members</div>' +
            (d.members.length ? '<div class="list grid">' + d.members.map(function (m) {
                return '<a class="li' + (m.head ? ' head' : '') + '" href="#person/' + m.id + '"><span class="ph">' + photo(m.photos, m.alt) + '</span>' +
                       '<span class="tx"><div class="n">' + esc(m.name) + vIcon(m.vote) + '</div><div class="d">' + esc(m.rel || '') + (m.age ? ' · ' + esc(m.age) + ' yrs' : '') + '</div></span>' +
                       '<span class="m">' + (m.aid ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' + m.aid + '</span>' : '') + '</span><i class="bi bi-chevron-right go"></i></a>';
            }).join('') + '</div>' : emptyBox('person', 'No members in this household.'));
        if ($('bAddM')) $('bAddM').onclick = function () { personForm({ mode: 'member', hh: h.id, hhHasHead: h.hasHead }); };
    }).catch(function (e) { view.innerHTML = failBox(e); var r = view.querySelector('[data-retry]'); if (r) r.onclick = function () { showHousehold(id); }; });
}

/* ── ASSISTANCE ──────────────────────────────────────────────────────── */
function showAssistance(force) {
    var s = LS.assistance;
    view.innerHTML = toolsBar('assistance', 'Search a name') + '<div id="sum"></div><div id="lc"></div><div id="lm"></div>';
    wireTools('assistance', load);
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) { paint(); restoreScroll('assistance'); return Promise.resolve(); }
    return load(true);

    function load(reset) {
        if (reset) { s.offset = 0; s.rows = []; $('lc').innerHTML = loading(); $('lm').innerHTML = ''; chipsFor('assistance'); $('fbtn').classList.toggle('on', !!(s.program || s.from || s.to || s.town)); }
        return get('assistance', { q: s.q, program: s.program, from: s.from, to: s.to, town: s.town, offset: s.offset }).then(function (d) {
            s.rows = s.rows.concat(d.rows); s.more = d.more; s.offset += d.rows.length; s.loaded = true; s.at = Date.now(); s.sum = d; paint();
        }).catch(function (e) { $('lc').innerHTML = failBox(e); $('lc').querySelector('[data-retry]').onclick = function () { load(true); }; });
    }
    function paint() {
        var d = s.sum || { count: 0, people: 0, sum: 0 };
        $('sum').innerHTML = '<div class="sum"><div><small>Records</small><b>' + num(d.count) + '</b></div><div><small>People</small><b>' + num(d.people) + '</b></div><div><small>Total</small><b class="peso">' + peso(d.sum) + '</b></div></div>';
        $('lc').innerHTML = s.rows.length
            ? '<div class="list grid" style="margin-top:12px;">' + s.rows.map(function (r) {
                return '<a class="li" href="#person/' + r.pid + '"><span class="ph">' + photo(r.photos, r.alt) + '</span><span class="tx"><div class="n">' + esc(r.name) + vIcon(r.vote) + '</div>' +
                       '<div class="d">' + esc(r.program) + (r.type ? ' · ' + esc(r.type) : '') + '</div><div class="d">' + esc(r.addr) + '</div></span>' +
                       '<span class="m"><b class="peso">' + (r.amount ? peso(r.amount) : '') + '</b>' + esc(r.date) + '</span></a>';
            }).join('') + '</div>'
            : emptyBox('gift', 'No assistance records found.');
        $('lm').innerHTML = s.more ? '<button type="button" class="more" id="lmore">Load more</button>' : '';
        infinite('lmore', function () { $('lmore').disabled = true; $('lmore').textContent = 'Loading…'; load(false); });
    }
}

/* ── FORMS ───────────────────────────────────────────────────────────── */
// Phone photos are big: shrink to max 1280 px JPG before upload (falls back to the original file)
function shrinkPhoto(file) {
    return new Promise(function (resolve) {
        var url = URL.createObjectURL(file), img = new Image();
        img.onload = function () {
            var k = Math.min(1, 1280 / Math.max(img.naturalWidth, img.naturalHeight));
            var c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(img.naturalWidth * k)); c.height = Math.max(1, Math.round(img.naturalHeight * k));
            var g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
            URL.revokeObjectURL(url);
            if (c.toBlob) c.toBlob(function (b) { resolve(b || file); }, 'image/jpeg', 0.85); else resolve(file);
        };
        img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
        img.src = url;
    });
}
function submitBtn(label, icon) { return '<button type="button" class="btn ghost" data-close>Cancel</button><button type="button" class="btn" id="fSave"><i class="bi bi-' + icon + '"></i>' + label + '</button>'; }
function busy(on, label, icon) {
    var b = $('fSave'); if (!b) return;
    b.disabled = on;
    b.innerHTML = on ? '<span class="spin"></span>' : '<i class="bi bi-' + icon + '"></i>' + label;
}
function formErr(msg) {
    var e = $('fErr'); e.hidden = !msg; e.querySelector('span').innerHTML = msg || '';
    if (msg) $('shBody').scrollTop = 0;
}
function post(url, data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, data[k] == null ? '' : data[k]); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.text(); })
        .then(function (t) {
            var i = t.indexOf('{');
            try { return JSON.parse(i >= 0 ? t.slice(i) : t); } catch (e) { throw new Error('The server sent an unexpected reply. Please try again.'); }
        });
}

/* Add / edit a resident  →  /backend/residents/add.php
   Same rules as the website form (add.php):
   - Household Head: needs town + barangay; editing a head's address updates the whole household
   - Any other relationship: pick the Household Head (search); the address comes from that household
   - a household can have only one Household Head and one Spouse
   - Gender follows the relationship (Son → Male, Daughter → Female, Spouse → opposite of the head)
   - Spouse changed to Household Head → asks first, a new household is made for them
   - editing with nothing changed → "No changes" */
var MALE_RELS   = ['SON','FATHER','FATHERINLAW','SONINLAW','BROTHER','GRANDFATHER','NEPHEW','UNCLE','GRANDSON'];
var FEMALE_RELS = ['DAUGHTER','MOTHER','MOTHERINLAW','DAUGHTERINLAW','SISTER','GRANDMOTHER','NIECE','AUNT','GRANDDAUGHTER'];
function relKey(v) { return String(v || '').toUpperCase().replace(/[^A-Z]/g, ''); }
function isHeadRel(v) { return relKey(v) === 'HOUSEHOLDHEAD'; }

// Household facts used by the form: head, address, which relationships are taken
function hhFacts(hhId, skipId) {
    if (!hhId) return Promise.resolve(null);
    return get('household', { id: hhId }).then(function (d) {
        var others = d.members.filter(function (m) { return m.id !== skipId; });
        var head = others.filter(function (m) { return m.head; })[0] || null;
        return {
            id: d.household.id, address: d.household.address, town: d.household.town, brgy: d.household.brgy, province: d.household.province,
            head: head, headSex: head ? (head.sex || '') : '',
            hasHead: !!head, hasSpouse: others.some(function (m) { return relKey(m.rel) === 'SPOUSE'; })
        };
    });
}

/* Household Head picker (full screen inside the form) */
var pickOpen = false, ignorePop = false;
function headPicker(onPick) {
    var box = document.createElement('div');
    box.className = 'pick';
    box.innerHTML = '<div class="sh-h"><div class="t"><i class="bi bi-people-fill"></i>Select household head</div><button type="button" class="sh-x" data-pick-x aria-label="Close">&times;</button></div>' +
        '<div class="pick-s"><div class="search"><div class="box"><i class="bi bi-search"></i><input type="search" id="pq" placeholder="Type a name to search household heads" enterkeyhint="search" autocomplete="off">' +
        '<button type="button" class="x" id="pqx" hidden aria-label="Clear"><i class="bi bi-x-circle-fill"></i></button></div></div></div>' +
        '<div class="pick-l" id="pl">' + emptyBox('search', 'Type a name above to search household heads.') + '</div>';
    $('sheet').appendChild(box);
    pickOpen = true; history.pushState({ pick: 1 }, '');
    var t = null, seq = 0;
    function close(fromPop) { if (!pickOpen) return; pickOpen = false; box.remove(); if (!fromPop) { ignorePop = true; history.back(); } }
    box._close = close;
    box.querySelector('[data-pick-x]').onclick = function () { close(); };
    $('pqx').onclick = function () { $('pq').value = ''; this.hidden = true; ++seq; clearTimeout(t); $('pl').innerHTML = emptyBox('search', 'Type a name above to search household heads.'); $('pq').focus(); };
    $('pq').addEventListener('keydown', function (e) { if (e.key === 'Enter') this.blur(); });
    $('pq').addEventListener('input', function () {
        $('pqx').hidden = !this.value;
        var q = this.value.trim(); clearTimeout(t);
        if (!q) { $('pl').innerHTML = emptyBox('search', 'Type a name above to search household heads.'); return; }
        t = setTimeout(function () {
            var my = ++seq; $('pl').innerHTML = loading();
            get('heads', { q: q }).then(function (d) {
                if (my !== seq) return;
                $('pl').innerHTML = d.rows.length ? '<div class="list">' + d.rows.map(function (h, i) {
                    return '<button type="button" class="li" data-i="' + i + '"><span class="ph">' + photo(h.photos, h.alt) + '</span><span class="tx"><div class="n">' + esc(h.name) + vIcon(h.vote) + '</div>' +
                           '<div class="d">' + esc(h.addr || '—') + (h.age ? ' · ' + esc(h.age) + ' yrs' : '') + '</div><div class="d">' + h.members + ' member' + (h.members === 1 ? '' : 's') + '</div></span><i class="bi bi-chevron-right go"></i></button>';
                }).join('') + '</div>' : emptyBox('person-x', 'No household heads found.');
                $('pl').querySelectorAll('[data-i]').forEach(function (b) { b.onclick = function () { var h = d.rows[+b.dataset.i]; close(); onPick(h); }; });
            }).catch(function (e) { if (my === seq) $('pl').innerHTML = failBox(e); });
        }, 250);
    });
    return box;
}

function personForm(o) {
    var mode = o.mode;                        // 'new' | 'head' | 'member' | 'edit'
    var r = (o.person && o.person.raw) || {};
    var hhId = mode === 'member' ? o.hh : (mode === 'edit' ? +r.household_id || 0 : 0);
    Promise.all([loadMeta(), hhFacts(hhId, mode === 'edit' ? o.person.id : 0)]).then(function (res) {
        var hh = res[1];                      // household facts (null for a new household / new person)
        var L = META.lists || {};
        var origRel = r.relationship || '';
        var title = { 'new': 'Add resident', head: 'New household', member: 'Add member', edit: 'Edit resident' }[mode];
        var defRel = mode === 'head' ? 'Household Head' : mode === 'member' ? (hh && !hh.hasHead ? 'Household Head' : (hh && hh.hasSpouse ? '' : 'Spouse')) : mode === 'new' ? 'Household Head' : origRel;
        function relOptions(cur) {
            return (L.relationship || []).filter(function (v) {
                if (isHeadRel(v) && hh && hh.hasHead && mode !== 'edit') return false;                       // only one head
                if (relKey(v) === 'SPOUSE' && hh && hh.hasSpouse && relKey(origRel) !== 'SPOUSE') return false; // only one spouse
                return true;
            });
        }
        var town = r.city_municipality || '', brgy = r.barangay || '';

        var b = '<div class="ferr" id="fErr" hidden><i class="bi bi-exclamation-circle-fill"></i><span></span></div>' +
            '<div class="fwarn" id="fPromote" hidden><i class="bi bi-exclamation-triangle-fill"></i><span>Changing to <b>Household Head</b> will <b>create a new household</b> for this person. The original household and its other members stay unchanged.</span></div>' +
            '<div class="fsec">Photo</div>' +
            '<div class="fphoto-h"><small>Face camera adds a white background · or choose a JPG, PNG or WEBP (max 10 MB)</small>' +
              '<button type="button" class="ph-undo" id="fPhX" hidden></button></div>' +
            '<div class="fphoto"><span class="ph" id="fPh"></span><div class="fpb">' +
              '<button type="button" class="btn" id="fFace"><i class="bi bi-person-bounding-box"></i>Face camera</button>' +
              '<label class="btn alt"><i class="bi bi-image"></i><span id="fPhL">Choose photo</span><input type="file" id="f_photo" accept="image/*" hidden></label>' +
            '</div></div>' +
            '<div class="fsec">Personal info</div>' +
            '<div class="fg"><label>Last name <span class="req">*</span></label><input id="f_last_name" value="' + esc(r.last_name) + '" autocapitalize="characters" autocomplete="off" enterkeyhint="next"></div>' +
            '<div class="fg"><label>First name <span class="req">*</span></label><input id="f_first_name" value="' + esc(r.first_name) + '" autocapitalize="characters" autocomplete="off" enterkeyhint="next"></div>' +
            '<div class="fg2"><div class="fg"><label>Middle name</label><input id="f_middle_name" value="' + esc(r.middle_name) + '" autocapitalize="characters" autocomplete="off"></div>' +
            '<div class="fg"><label>Ext.</label><select id="f_name_ext">' + opts(['JR.', 'SR.', 'II', 'III', 'IV', 'V'], r.name_ext) + '</select></div></div>' +
            '<div class="fg"><label>Cellphone no.</label><input type="tel" id="f_cellphone_no" inputmode="tel" value="' + esc(r.cellphone_no) + '" maxlength="20" placeholder="09XX XXX XXXX" autocomplete="off"></div>' +
            '<div class="fg2"><div class="fg"><label>Gender <span class="req">*</span></label><select id="f_sex">' + opts(['MALE', 'FEMALE'], r.sex || 'MALE', false) + '</select></div>' +
            '<div class="fg"><label>Marital status</label><select id="f_civil_status">' + opts(L.civil_status, r.civil_status || 'SINGLE', false) + '</select></div></div>' +
            '<div class="fg2"><div class="fg"><label>Birthday</label><input type="date" id="f_birthday" value="' + esc(r.birthday) + '" max="' + today() + '"></div>' +
            '<div class="fg"><label>Age</label><input type="number" id="f_age" inputmode="numeric" min="0" max="150" value="' + esc(r.age && r.age !== '0' ? r.age : '') + '"></div></div>' +
            '<div class="fg"><label>Occupation</label><input id="f_occupation" list="dlOcc" value="' + esc(r.occupation) + '" autocapitalize="characters" autocomplete="off"></div>' +
            '<div class="fg"><label>Living status</label><select id="f_status">' + opts(['ALIVE', 'DECEASED'], r.status || 'ALIVE', false) + '</select></div>' +
            '<div class="fg"><label>Remarks</label><textarea id="f_remarks" rows="3">' + esc(r.remarks) + '</textarea></div>' +

            '<div class="fsec">Location &amp; household</div>' +
            '<div class="fg"><label>Relationship <span class="req">*</span></label>' +
              (mode === 'head' ? '<input id="f_relationship" value="Household Head" readonly>' : '<select id="f_relationship">' + opts(relOptions(), defRel) + '</select>') + '</div>' +
            // Household Head picker / picked head
            '<div class="fg" id="headBox" hidden><label>Household head <span class="req">*</span></label>' +
              '<button type="button" class="pickbtn" id="pickBtn"><i class="bi bi-people-fill"></i>Browse &amp; select household head</button>' +
              '<div class="headcard" id="headCard" hidden><span class="ph" id="hcPh"></span><span class="tx"><b id="hcName"></b><small id="hcAddr"></small></span>' +
              '<button type="button" class="btn alt" id="hcChange"' + (mode === 'member' ? ' hidden' : '') + '><i class="bi bi-arrow-repeat"></i>Change</button></div></div>' +
            // Address
            '<div class="fnote" id="addrLocked" hidden><i class="bi bi-lock-fill"></i><span>The address comes from the household head.</span></div>' +
            '<div class="fg"><label>Province <span class="req" data-areq>*</span></label><input id="f_province" value="' + esc(r.province || 'EASTERN SAMAR') + '" autocapitalize="characters"></div>' +
            '<div class="fg2"><div class="fg"><label>City / municipality <span class="req" data-areq>*</span></label><select id="f_city_municipality">' + opts(towns(), town) + '</select></div>' +
            '<div class="fg"><label>Barangay <span class="req" data-areq>*</span></label><select id="f_barangay">' + opts(brgys(town), brgy) + '</select></div></div>' +
            '<div class="fg"><label>Street</label><input id="f_purok" value="' + esc(r.purok) + '" placeholder="e.g. PUROK 3" autocapitalize="characters" autocomplete="off"></div>' +

            '<div class="fsec">Additional info</div>' +
            '<div class="fg"><label>Course / strand</label><input id="f_course" list="dlCourse" value="' + esc(r.course) + '" autocapitalize="characters" autocomplete="off"></div>' +
            '<div class="fg"><label>Educational attainment</label><select id="f_educational_attainment">' + opts(L.educational_attainment, r.educational_attainment) + '</select></div>' +
            '<div class="fg"><label>Religion</label><select id="f_religion">' + opts(META.religions, r.religion) + '</select></div>' +
            (mode === 'edit' && isHeadRel(origRel) ? '<div class="fnote"><i class="bi bi-arrow-repeat"></i><span>Changing the address also updates all members of this household.</span></div>' : '') +
            '<datalist id="dlCourse">' + (L.course || []).map(function (v) { return '<option value="' + esc(v) + '">'; }).join('') + '</datalist>' +
            '<datalist id="dlOcc">' + (L.occupation || []).map(function (v) { return '<option value="' + esc(v) + '">'; }).join('') + '</datalist>';

        var label = mode === 'edit' ? 'Update record' : 'Save record', icon = 'save';
        openSheet('<i class="bi bi-' + (mode === 'edit' ? 'pencil' : 'person-plus') + '"></i>' + title, b, submitBtn(label, icon), true);

        /* Photo: chosen here, uploaded after the record is saved (→ /assets/res-img/) */
        var curPhoto = r.profile_image || '';             // photo already uploaded for this resident
        var photoFile = null, photoRemove = false, photoUrl = '';
        var altPic = '/assets/icon/' + ((r.sex || '').toUpperCase() === 'FEMALE' ? 'female' : 'male') + '.png';
        function paintPhoto() {
            var src = photoUrl || (!photoRemove && curPhoto) || '';
            $('fPh').innerHTML = '<img src="' + esc(src || altPic) + '" alt="" onerror="this.onerror=null;this.src=\'' + altPic + '\'">';
            $('fPhX').hidden = !(photoFile || (curPhoto && !photoRemove));
            $('fPhX').classList.toggle('danger', !photoFile);
            $('fPhX').innerHTML = photoFile ? '<i class="bi bi-arrow-counterclockwise"></i>Keep old photo' : '<i class="bi bi-trash3"></i>Remove photo';
            $('fPhL').textContent = src ? 'Choose other photo' : 'Choose photo';
        }
        $('f_photo').addEventListener('change', function () {
            var f = this.files && this.files[0]; this.value = '';
            if (!f) return;
            if (!/^image\//.test(f.type)) { toast('Please choose a photo.', true); return; }
            if (f.size > 10 * 1024 * 1024) { toast('The photo is too large (max 10 MB).', true); return; }
            shrinkPhoto(f).then(function (blob) {
                if (photoUrl) URL.revokeObjectURL(photoUrl);
                photoFile = blob; photoRemove = false; photoUrl = URL.createObjectURL(blob); paintPhoto();
            });
        });
        $('fPhX').addEventListener('click', function () {
            if (photoFile) { photoFile = null; if (photoUrl) URL.revokeObjectURL(photoUrl); photoUrl = ''; }
            else photoRemove = true;
            paintPhoto();
        });
        // Face camera → white background, touch-up, then back here as the new photo
        $('fFace').addEventListener('click', function () {
            openFace(function (blob) {
                if (photoUrl) URL.revokeObjectURL(photoUrl);
                photoFile = blob; photoRemove = false; photoUrl = URL.createObjectURL(blob); paintPhoto();
            });
        });
        paintPhoto();
        function photoChanged() { return !!photoFile || (photoRemove && !!curPhoto); }
        function sendPhoto(pid) {
            if (!pid || !photoChanged()) return Promise.resolve('');
            var fd = new FormData(); fd.append('id', pid);
            if (photoFile) fd.append('image', photoFile, 'photo.jpg'); else fd.append('remove', '1');
            return fetch(API + 'photo', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (x) { return x.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; }); })
                .then(function (d) { if (!d.ok) throw new Error(d.msg || 'Could not save the photo.'); return d.msg || ''; });
        }

        var relEl = $('f_relationship');
        var picked = null;                    // { household_id, name, addr, sex, province, town, brgy, photos, alt }
        if (hh && hh.head && !isHeadRel(origRel)) picked = { household_id: hh.id, name: hh.head.name, addr: hh.address, sex: hh.headSex,
            province: hh.province, town: hh.town, brgy: hh.brgy, photos: hh.head.photos, alt: hh.head.alt };
        else if (hh && !isHeadRel(origRel)) picked = { household_id: hh.id, name: 'Household no. ' + hh.id, addr: hh.address, sex: '', province: hh.province, town: hh.town, brgy: hh.brgy, photos: [], alt: '/assets/icon/male.png' };

        function setAddr(p, t, br, lock) {
            $('f_province').value = p || 'EASTERN SAMAR';
            $('f_city_municipality').innerHTML = opts(towns(), t);
            $('f_barangay').innerHTML = opts(brgys(t), br);
            ['f_province', 'f_city_municipality', 'f_barangay'].forEach(function (id) { $(id).disabled = lock; });
            $('addrLocked').hidden = !lock;
            document.querySelectorAll('[data-areq]').forEach(function (s) { s.hidden = lock; });
        }
        function showPicked() {
            $('pickBtn').hidden = !!picked; $('headCard').hidden = !picked;
            if (picked) { $('hcPh').innerHTML = photo(picked.photos, picked.alt); $('hcName').textContent = picked.name; $('hcAddr').textContent = picked.addr || ''; }
        }
        // Show the right parts for the chosen relationship
        var firstRun = true;
        function applyRel() {
            var rel = relEl.value, head = isHeadRel(rel);
            var promoting = mode === 'edit' && relKey(origRel) === 'SPOUSE' && head;
            $('fPromote').hidden = !promoting;
            var sv = $('fSave');
            if (sv && sv.dataset.sure && !promoting) { delete sv.dataset.sure; sv.classList.remove('green'); sv.innerHTML = '<i class="bi bi-' + icon + '"></i>' + label; }
            $('headBox').hidden = head || mode === 'head';
            if (head || mode === 'head') {
                // own address (a new household, or this head's household)
                if (!firstRun || promoting) setAddr($('f_province').value, $('f_city_municipality').value || r.city_municipality, $('f_barangay').value || r.barangay, false);
                else setAddr(r.province, r.city_municipality, r.barangay, false);
            } else if (picked) {
                setAddr(picked.province, picked.town, picked.brgy, true);
            } else {
                setAddr('EASTERN SAMAR', '', '', true);
            }
            showPicked();
            firstRun = false;
        }
        // Gender from relationship (new records, or when the relationship is changed)
        function applyGender() {
            var k = relKey(relEl.value), sex = '';
            if (k === 'SPOUSE') { var hs = (picked && picked.sex || '').toUpperCase(); sex = hs === 'MALE' ? 'FEMALE' : hs === 'FEMALE' ? 'MALE' : ''; }
            else if (MALE_RELS.indexOf(k) !== -1) sex = 'MALE';
            else if (FEMALE_RELS.indexOf(k) !== -1) sex = 'FEMALE';
            if (sex) $('f_sex').value = sex;
        }
        if (relEl.tagName === 'SELECT') relEl.addEventListener('change', function () { applyRel(); applyGender(); });
        $('f_city_municipality').addEventListener('change', function () { $('f_barangay').innerHTML = opts(brgys(this.value), ''); });
        $('f_birthday').addEventListener('change', function () {
            if (!this.value) return;
            var bd = new Date(this.value + 'T00:00:00'), n = new Date(), a = n.getFullYear() - bd.getFullYear();
            if (n.getMonth() < bd.getMonth() || (n.getMonth() === bd.getMonth() && n.getDate() < bd.getDate())) a--;
            $('f_age').value = a >= 0 ? a : '';
        });
        function openPicker() {
            headPicker(function (h) {
                picked = h;
                // the picked head's household: hide relationships already taken
                hhFacts(h.household_id, mode === 'edit' ? o.person.id : 0).then(function (f) {
                    hh = f;
                    var cur = relEl.value;
                    relEl.innerHTML = opts(relOptions().filter(function (v) { return !isHeadRel(v); }), isHeadRel(cur) || (relKey(cur) === 'SPOUSE' && f && f.hasSpouse) ? '' : cur);
                    applyRel(); applyGender();
                }).catch(function () { applyRel(); });
            });
        }
        $('pickBtn').onclick = openPicker;
        $('hcChange').onclick = openPicker;
        applyRel();
        if (mode !== 'edit') applyGender();

        // Snapshot for "nothing changed"
        var FIELDS = ['last_name', 'first_name', 'middle_name', 'name_ext', 'relationship', 'sex', 'civil_status', 'birthday', 'age', 'cellphone_no',
                      'religion', 'status', 'educational_attainment', 'course', 'occupation', 'remarks', 'province', 'city_municipality', 'barangay', 'purok'];
        function snap() { var s = {}; FIELDS.forEach(function (k) { var el = $('f_' + k); s[k] = el ? String(el.value || '').trim() : ''; }); s.hh = picked ? String(picked.household_id) : ''; return s; }
        var before = snap();

        function save(data) {
            var url = '/backend/residents/add.php' + (mode === 'edit' ? '?edit=' + o.person.id : (mode === 'member' ? '?household_id=' + o.hh : ''));
            busy(true);
            post(url, data).then(function (res) {
                busy(false, label, icon);
                if (!res.ok) { formErr(esc(res.msg || 'Could not save. Please try again.').replace(/ \| /g, '<br>')); return; }
                var extra = [res.cascade ? 'Address synced to all household members.' : '', res.splitMsg, res.dupMsg].filter(Boolean)
                    .map(function (m) { return m.replace(/<[^>]+>/g, ''); }).join(' ');
                LS.residents.loaded = false; LS.households.loaded = false;
                absorbOwn(['residents', 'households']);
                var pid = res.personId || (o.person && o.person.id);
                busy(true);
                sendPhoto(pid).then(function () {
                    toast((res.msg || 'Saved.') + (extra ? ' ' + extra : ''));
                }, function (e) {
                    toast('Record saved, but the photo was not: ' + e.message, true);
                }).then(function () {
                    busy(false, label, icon);
                    done(pid);
                });
            }).catch(function (e) { busy(false, label, icon); formErr(esc(e.message)); });
        }
        function done(pid) {
            closeSheet(false, function () {
                var target = '#person/' + pid;
                if (!pid || location.hash === target) route(true); else location.hash = target;
            });
        }
        // Only the photo changed (edit): upload it without saving the form again
        function savePhotoOnly() {
            busy(true);
            sendPhoto(o.person.id).then(function (m) { busy(false, label, icon); toast(m || 'Photo saved.'); LS.residents.loaded = false; LS.households.loaded = false; done(o.person.id); },
                                       function (e) { busy(false, label, icon); formErr(esc(e.message)); });
        }

        $('fSave').addEventListener('click', function () {
            formErr('');
            var now = snap();
            var rel = now.relationship, head = isHeadRel(rel) || mode === 'head';
            var miss = [];
            if (!now.last_name) miss.push('Last name');
            if (!now.first_name) miss.push('First name');
            if (!now.sex) miss.push('Gender');
            if (!rel) miss.push('Relationship');
            if (head && !now.city_municipality) miss.push('City / municipality');
            if (head && !now.barangay) miss.push('Barangay');
            if (rel && !head && relKey(rel) !== 'OTHER' && !picked) miss.push('Household head');
            if (miss.length) { formErr('<b>Please complete the required field' + (miss.length > 1 ? 's' : '') + ':</b><br>' + miss.map(esc).join(', ')); return; }

            if (mode === 'edit' && JSON.stringify(now) === JSON.stringify(before)) {
                if (photoChanged()) { savePhotoOnly(); return; }
                toast('No changes — the record is already up to date.'); return;
            }

            var data = {};
            FIELDS.forEach(function (k) { data[k] = now[k]; });
            if (mode === 'head') data.relationship = 'Household Head';
            if (head) {
                data.household_id = mode === 'edit' ? (r.household_id || '') : '';
            } else {
                data.household_id = picked ? picked.household_id : '';
                // address comes from the household (the server fills it in)
                data.province = ''; data.city_municipality = ''; data.barangay = '';
            }
            // Spouse → Household Head: ask first (second tap confirms)
            if (mode === 'edit' && relKey(origRel) === 'SPOUSE' && isHeadRel(rel) && !this.dataset.sure) {
                this.dataset.sure = '1';
                this.classList.add('green');
                this.innerHTML = '<i class="bi bi-check2-circle"></i>Yes, promote &amp; create new household';
                $('fPromote').hidden = false; $('shBody').scrollTop = 0;
                return;
            }
            save(data);
        });
    }).catch(function (e) { toast(e.message, true); });
}

/* Give assistance  →  /backend/assistance/received.php?id=<person> */
function aidForm(p) {
    loadMeta().then(function () {
        var b = '<div class="ferr" id="fErr" hidden><i class="bi bi-exclamation-circle-fill"></i><span></span></div>' +
            '<div class="fnote"><i class="bi bi-person-fill"></i><span><b>' + esc(p.name) + '</b><br>' + esc(p.address || '') + '</span></div>' +
            '<div class="fg"><label>Program <span class="req">*</span></label><select id="a_program">' + opts(META.programs, '') + '</select></div>' +
            '<div class="fg"><label>Type <span class="req">*</span></label><select id="a_type">' + opts(META.types, '') + '</select></div>' +
            '<div class="fg"><label>Description</label><input id="a_desc" autocapitalize="sentences"></div>' +
            '<div class="fg2"><div class="fg"><label>Amount (₱) <span class="req">*</span></label><input type="number" id="a_amount" inputmode="decimal" min="0" step="0.01"></div>' +
            '<div class="fg"><label>Date received <span class="req">*</span></label><input type="date" id="a_date" value="' + today() + '" max="' + today() + '"></div></div>' +
            '<div class="fg"><label>Remarks</label><textarea id="a_remarks" rows="3"></textarea></div>';
        openSheet('<i class="bi bi-gift"></i>Give assistance', b, submitBtn('Save', 'check-lg'), true);
        $('fSave').addEventListener('click', function () {
            formErr('');
            var d = { program_name: $('a_program').value, benefit_type: $('a_type').value, description: $('a_desc').value.trim(),
                      amount: $('a_amount').value.trim(), date_received: $('a_date').value, remarks: $('a_remarks').value.trim() };
            var miss = [];
            if (!d.program_name) miss.push('program');
            if (!d.benefit_type) miss.push('type');
            if (d.amount === '' || isNaN(+d.amount)) miss.push('amount');
            if (!d.date_received) miss.push('date received');
            if (miss.length) { formErr('Please fill in the ' + miss.join(', ') + '.'); return; }
            busy(true);
            post('/backend/assistance/received.php?id=' + encodeURIComponent(p.id), d).then(function (res) {
                busy(false, 'Save', 'check-lg');
                if (!res.success) { formErr(esc(res.error || 'Could not save. Please try again.')); return; }
                toast('Assistance saved for ' + p.name + '.');
                LS.assistance.loaded = false;
                absorbOwn(['assistance']);
                closeSheet(false, function () { route(true); });
            }).catch(function (e) { busy(false, 'Save', 'check-lg'); formErr(esc(e.message)); });
        });
    }).catch(function (e) { toast(e.message, true); });
}

/* ══ FACE PHOTO (same as the MCL scanner): camera → background removed → touch-up → photo ══ */
/* ── Face camera ── */
var fcStream = null, fcFacing = 'user', fcOnUse = null, fcOrig = null, fcBusy = false;
function fcMsg(icon, text, spin) {
    var m = $('fcMsg');
    if (!text) { m.hidden = true; return; }
    m.innerHTML = (spin ? '<div class="spin"></div>' : '<i class="bi bi-' + icon + '"></i>') + '<div>' + text + '</div>';
    m.hidden = false;
}
function fcStop() {
    if (fcStream) { fcStream.getTracks().forEach(function (t) { t.stop(); }); fcStream = null; }
    $('fcVid').srcObject = null;
}
function fcStart() {
    fcStop();
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        fcMsg('camera-video-off', 'This phone or browser cannot open the camera here. Use <b>Choose photo</b> in Edit instead.');
        $('fcShot').disabled = true; return Promise.resolve();
    }
    fcMsg('', 'Starting the camera…', true);
    $('fcShot').disabled = true;
    return navigator.mediaDevices.getUserMedia({ video: { facingMode: fcFacing, width: { ideal: 1280 }, height: { ideal: 1280 } }, audio: false })
        .then(function (st) {
            if ($('fc').hidden) { st.getTracks().forEach(function (t) { t.stop(); }); return; }
            fcStream = st;
            var v = $('fcVid');
            v.srcObject = st;
            v.classList.toggle('mirror', fcFacing === 'user');
            return v.play().catch(function () {}).then(function () { fcMsg(''); $('fcShot').disabled = false; });
        })
        .catch(function (err) {
            var t = String(err && err.name || err || '');
            fcMsg('camera-video-off', /NotAllowed|Permission/i.test(t)
                ? 'Camera access is blocked. Allow the camera for this app in your phone settings.'
                : 'The camera could not start. Close other apps using the camera, then try again.');
        });
}
function openFace(onUse) {
    fcOnUse = onUse;
    history.pushState({ fc: 1 }, '');                // phone back button closes the camera
    $('fc').hidden = false;
    fcLiveView();
    loadSegmenter().catch(function () {});            // start downloading the background remover now
}
function closeFace(fromPop) {
    fcStop();
    $('fc').hidden = true;
    endDraw();
    fcOrig = fcAuto = fcMask = null; fcUndo = []; fcRedo = []; fcOnUse = null;
    if (!fromPop) { ignorePop = true; history.back(); }
}
function fcLiveView() {
    endDraw();
    $('fcCan').hidden = true;
    $('fcZoom').hidden = true; $('fcB').classList.remove('rev');
    $('fcVid').hidden = false; $('fcOval').hidden = false;
    $('fcLive').hidden = false; $('fcRev').hidden = true;
    fcStart();
}
$('fcX').addEventListener('click', function () { closeFace(); });
$('fcFlip').addEventListener('click', function () {
    if (!$('fcLive').hidden) { fcFacing = fcFacing === 'user' ? 'environment' : 'user'; fcStart(); }
});
$('fcRetake').addEventListener('click', fcLiveView);

/* ── Review & touch-up ──────────────────────────────────────────────────
   fcMask = what to keep (alpha). Shown picture = the original where the mask is, white elsewhere.
   Erase / Restore paint on the mask; every stroke, Auto and Original can be undone. */
var fcMask = null, fcAuto = null, fcFg = null, fcTool = 'erase', fcUndo = [], fcRedo = [], fcDraw = null;
var FC_MAX_UNDO = 20;
var can = $('fcCan');
function newCanvas(w, h) { var c = document.createElement('canvas'); c.width = w; c.height = h; return c; }
function fullMask(w, h) { var m = newCanvas(w, h), x = m.getContext('2d'); x.fillStyle = '#000'; x.fillRect(0, 0, w, h); return m; }
function compose() {
    if (!fcOrig || !fcMask) return;
    var W = fcOrig.width, H = fcOrig.height;
    if (can.width !== W || can.height !== H) { can.width = W; can.height = H; }
    if (!fcFg || fcFg.width !== W || fcFg.height !== H) fcFg = newCanvas(W, H);
    var fx = fcFg.getContext('2d');
    fx.globalCompositeOperation = 'source-over'; fx.clearRect(0, 0, W, H); fx.drawImage(fcOrig, 0, 0);
    fx.globalCompositeOperation = 'destination-in'; fx.drawImage(fcMask, 0, 0);
    fx.globalCompositeOperation = 'source-over';
    var ox = can.getContext('2d');
    ox.fillStyle = '#fff'; ox.fillRect(0, 0, W, H); ox.drawImage(fcFg, 0, 0);
}
function maskSnap() { return fcMask.getContext('2d').getImageData(0, 0, fcMask.width, fcMask.height); }
function undoBtns() { $('fcUndo').disabled = fcBusy || !fcUndo.length; $('fcRedo').disabled = fcBusy || !fcRedo.length; }
function pushUndo() { fcUndo.push(maskSnap()); if (fcUndo.length > FC_MAX_UNDO) fcUndo.shift(); fcRedo = []; undoBtns(); }
function setMaskFrom(src) {
    var x = fcMask.getContext('2d');
    x.globalCompositeOperation = 'copy'; x.drawImage(src, 0, 0); x.globalCompositeOperation = 'source-over';
    compose();
}
function fcToolsOff(off) {
    document.querySelectorAll('#fcRev button, #fcRev input, #fcZoom button').forEach(function (b) { b.disabled = off; });
    if (!off) { $('fcAutoBtn').disabled = !fcAuto; undoBtns(); zoomApply(); }
}
function fcNote(text) { $('fcNote').textContent = text || ''; $('fcNote').hidden = !text; }

$('fcUndo').addEventListener('click', function () {
    if (!fcUndo.length) return;
    fcRedo.push(maskSnap());
    fcMask.getContext('2d').putImageData(fcUndo.pop(), 0, 0);
    compose(); undoBtns();
});
$('fcRedo').addEventListener('click', function () {
    if (!fcRedo.length) return;
    fcUndo.push(maskSnap());
    fcMask.getContext('2d').putImageData(fcRedo.pop(), 0, 0);
    compose(); undoBtns();
});
$('fcAutoBtn').addEventListener('click', function () { if (fcAuto) { pushUndo(); setMaskFrom(fcAuto); } });
$('fcOrigBtn').addEventListener('click', function () { if (fcOrig) { pushUndo(); setMaskFrom(fullMask(fcOrig.width, fcOrig.height)); } });
document.querySelectorAll('#fcRev [data-tool]').forEach(function (b) {
    b.addEventListener('click', function () {
        fcTool = b.getAttribute('data-tool');
        $('fcB').setAttribute('data-tool', fcTool);
        document.querySelectorAll('#fcRev [data-tool]').forEach(function (x) { x.classList.toggle('on', x === b); });
    });
});

// Brush (finger or mouse); size is relative to the photo, so it feels the same on any phone
function brushPx() { return (+$('fcSize').value) * fcOrig.width / 768 / fz; }
function toCanvas(e) {
    var r = can.getBoundingClientRect();
    return { x: (e.clientX - r.left) * can.width / r.width, y: (e.clientY - r.top) * can.height / r.height };
}
function ring(e) {
    var g = $('fcRing');
    if (!e) { g.style.display = 'none'; return; }
    var r = can.getBoundingClientRect(), b = $('fcB').getBoundingClientRect(), d = brushPx() * r.width / can.width;
    g.style.width = g.style.height = d + 'px';
    g.style.left = (e.clientX - b.left) + 'px'; g.style.top = (e.clientY - b.top) + 'px';
    g.style.display = 'block';
}
function stroke(a, b) {
    var x = fcMask.getContext('2d');
    x.save();
    x.globalCompositeOperation = fcTool === 'erase' ? 'destination-out' : 'source-over';
    x.strokeStyle = '#000'; x.lineWidth = brushPx(); x.lineCap = 'round'; x.lineJoin = 'round';
    x.beginPath(); x.moveTo(a.x, a.y); x.lineTo(b.x + 0.01, b.y); x.stroke();
    x.restore();
    compose();
}
/* ── Zoom & pan ──
   fz = zoom (1 = fit), ftx/fty = shift in screen px. Pinch with two fingers, mouse wheel,
   or the ± buttons; pan with two fingers or the Move tool. */
var fz = 1, ftx = 0, fty = 0, FZ_MIN = 1, FZ_MAX = 6;
var ptrs = {}, pinch = null, pan = null, box = $('fcB');
function zoomApply() {
    var bw = can.offsetWidth, bh = can.offsetHeight;
    var mx = fz > 1 ? Math.max(0, (bw * fz - box.clientWidth) / 2 + 40) : 0;
    var my = fz > 1 ? Math.max(0, (bh * fz - box.clientHeight) / 2 + 40) : 0;
    ftx = Math.max(-mx, Math.min(mx, ftx)); fty = Math.max(-my, Math.min(my, fty));
    can.style.transform = 'translate(' + ftx + 'px,' + fty + 'px) scale(' + fz + ')';
    $('fcZoomV').textContent = Math.round(fz * 100) + '%';
    $('fcZoomOut').disabled = fz <= FZ_MIN + 0.001;
    $('fcZoomIn').disabled = fz >= FZ_MAX - 0.001;
}
function zoomReset() { fz = 1; ftx = 0; fty = 0; zoomApply(); }
// Point relative to the middle of the photo area (where the photo is centred)
function fromMid(x, y) { var b = box.getBoundingClientRect(); return { x: x - (b.left + b.width / 2), y: y - (b.top + b.height / 2) }; }
// Zoom keeping the point f (from fromMid) still
function zoomAt(nz, f) {
    nz = Math.max(FZ_MIN, Math.min(FZ_MAX, nz));
    ftx = f.x - nz * (f.x - ftx) / fz;
    fty = f.y - nz * (f.y - fty) / fz;
    fz = nz;
    zoomApply();
}
$('fcZoomIn').addEventListener('click', function () { zoomAt(fz * 1.5, { x: 0, y: 0 }); });
$('fcZoomOut').addEventListener('click', function () { zoomAt(fz / 1.5, { x: 0, y: 0 }); });
$('fcZoomV').addEventListener('click', zoomReset);
box.addEventListener('wheel', function (e) {
    if (!reviewing()) return;
    e.preventDefault();
    zoomAt(fz * Math.exp(-e.deltaY * 0.0015), fromMid(e.clientX, e.clientY));
}, { passive: false });
window.addEventListener('resize', function () { if (reviewing()) zoomApply(); });

function reviewing() { return !!fcMask && !$('fcRev').hidden && !$('fc').hidden; }
function two() { var ids = Object.keys(ptrs); return ids.length >= 2 ? [ptrs[ids[0]], ptrs[ids[1]]] : null; }
function dist(a, b) { return Math.hypot(a.x - b.x, a.y - b.y) || 1; }
// A second finger turns the stroke that just started into a pinch: take that stroke back
function cancelStroke() {
    if (!fcDraw) return;
    if (fcUndo.length) { fcMask.getContext('2d').putImageData(fcUndo.pop(), 0, 0); compose(); undoBtns(); }
    fcDraw = null; ring(null);
}

box.addEventListener('pointerdown', function (e) {
    if (!reviewing() || fcBusy || e.target.closest('.fc-zoom')) return;
    e.preventDefault();
    try { box.setPointerCapture(e.pointerId); } catch (x) {}
    ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
    var t = two();
    if (t) {
        if (Object.keys(ptrs).length > 2) return;
        cancelStroke(); pan = null;
        pinch = { d: dist(t[0], t[1]), z: fz, tx: ftx, ty: fty, m: fromMid((t[0].x + t[1].x) / 2, (t[0].y + t[1].y) / 2) };
        return;
    }
    if (fcTool === 'move') { pan = { x: e.clientX, y: e.clientY, tx: ftx, ty: fty }; return; }
    pushUndo();
    var p = toCanvas(e);
    fcDraw = { id: e.pointerId, last: p };
    stroke(p, p); ring(e);
});
box.addEventListener('pointermove', function (e) {
    if (!ptrs[e.pointerId]) return;
    e.preventDefault();
    ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
    if (pinch) {
        var t = two(); if (!t) return;
        var m = fromMid((t[0].x + t[1].x) / 2, (t[0].y + t[1].y) / 2);
        var nz = Math.max(FZ_MIN, Math.min(FZ_MAX, pinch.z * dist(t[0], t[1]) / pinch.d));
        // the spot first under the fingers follows the fingers
        ftx = m.x - nz * (pinch.m.x - pinch.tx) / pinch.z;
        fty = m.y - nz * (pinch.m.y - pinch.ty) / pinch.z;
        fz = nz;
        zoomApply();
        return;
    }
    if (pan) { ftx = pan.tx + e.clientX - pan.x; fty = pan.ty + e.clientY - pan.y; zoomApply(); return; }
    if (fcDraw && e.pointerId === fcDraw.id) {
        var p = toCanvas(e);
        stroke(fcDraw.last, p); fcDraw.last = p; ring(e);
    }
});
function ptrEnd(e) {
    delete ptrs[e.pointerId];
    var n = Object.keys(ptrs).length;
    if (pinch && n < 2) pinch = null;
    if (pan && !n) pan = null;
    endDraw(e);
}
box.addEventListener('pointerup', ptrEnd);
box.addEventListener('pointercancel', ptrEnd);
// endDraw() with no event = full reset (used when leaving the review)
function endDraw(e) {
    if (fcDraw && (!e || e.pointerId === fcDraw.id)) fcDraw = null;
    if (!e) { ptrs = {}; pinch = null; pan = null; }
    ring(null);
}

$('fcSize').addEventListener('input', function () {   // show the new size for a moment
    if (!fcOrig) return;
    var r = can.getBoundingClientRect();
    ring({ clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 });
    clearTimeout(this._t); this._t = setTimeout(function () { if (!fcDraw) ring(null); }, 700);
});

// Take the picture: portrait 3:4 from the middle of the camera picture (what the oval shows)
$('fcShot').addEventListener('click', function () {
    var v = $('fcVid');
    if (!fcStream || !v.videoWidth || fcBusy) return;
    var vw = v.videoWidth, vh = v.videoHeight;
    var ch = Math.min(vh, vw * 4 / 3), cw = ch * 3 / 4;
    var k = Math.min(1, 1024 / ch);
    var c = newCanvas(Math.round(cw * k), Math.round(ch * k));
    c.getContext('2d').drawImage(v, (vw - cw) / 2, (vh - ch) / 2, cw, ch, 0, 0, c.width, c.height);
    if (navigator.vibrate) navigator.vibrate(30);
    fcOrig = c; fcAuto = null; fcUndo = []; fcRedo = [];
    fcMask = fullMask(c.width, c.height);
    fcStop();
    $('fcVid').hidden = true; $('fcOval').hidden = true;
    $('fcLive').hidden = true; $('fcRev').hidden = false;
    can.hidden = false;
    $('fcZoom').hidden = false; $('fcB').classList.add('rev');
    $('fcB').setAttribute('data-tool', fcTool);
    fcNote('');
    compose();
    zoomReset();
    fcBusy = true; fcToolsOff(true);
    fcMsg('', 'Removing the background…', true);
    removeBg(fcOrig).then(function (m) {
        if (fcOrig !== c) return;          // retaken in the meantime
        fcAuto = m;
        setMaskFrom(m);                    // starting point, not an undo step
    }).catch(function (e) {
        console.error('Background removal:', e);
        fcNote('The background could not be removed automatically (check your internet connection). Use Erase to paint it white.');
    }).then(function () {
        fcBusy = false; fcMsg(''); fcToolsOff(false);
    });
});
$('fcUse').addEventListener('click', function () {
    var cb = fcOnUse;
    if (!fcOrig || fcBusy) return;
    compose();
    can.toBlob(function (blob) {
        if (!blob) return;
        closeFace();
        if (cb) cb(blob);
    }, 'image/jpeg', 0.9);
});

/* ── Background removal (MediaPipe selfie segmentation, runs on the phone) ──
   The person is kept, everything else becomes white. Model + engine are
   downloaded the first time (a few MB), then cached by the browser. */
var MP_VER = '0.10.14', segmenterP = null;
function loadSegmenter() {
    if (segmenterP) return segmenterP;
    var base = 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@' + MP_VER;
    segmenterP = import(base + '/vision_bundle.mjs').then(function (vision) {
        return vision.FilesetResolver.forVisionTasks(base + '/wasm').then(function (files) {
            return vision.ImageSegmenter.createFromOptions(files, {
                baseOptions: {
                    modelAssetPath: 'https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite',
                    delegate: 'CPU'
                },
                runningMode: 'IMAGE',
                outputCategoryMask: false,
                outputConfidenceMasks: true
            });
        });
    });
    segmenterP.catch(function () { segmenterP = null; });   // try again next time
    return segmenterP;
}
function removeBg(src) {
    return loadSegmenter().then(function (seg) {
        var data = null, w = 0, h = 0;
        seg.segment(src, function (r) {
            var m = r && r.confidenceMasks && r.confidenceMasks[0];
            if (!m) return;
            w = m.width; h = m.height;
            data = m.getAsFloat32Array().slice();   // copy: the mask is freed after this call
        });
        if (!data) throw new Error('No mask returned.');

        // The mask should be high on the person. If the middle is lower than the edges, it's the other way round.
        var cs = 0, cn = 0, es = 0, en = 0, x, y, i;
        for (y = 0; y < h; y++) for (x = 0; x < w; x++) {
            i = y * w + x;
            if (x > w * .38 && x < w * .62 && y > h * .3 && y < h * .6) { cs += data[i]; cn++; }
            else if (x < w * .06 || x > w * .94) { es += data[i]; en++; }
        }
        var inv = cn && en && (cs / cn) < (es / en);

        // Mask → alpha (soft edge between 30% and 70% sure)
        var mc = newCanvas(w, h);
        var mx = mc.getContext('2d'), id = mx.createImageData(w, h);
        for (i = 0; i < w * h; i++) {
            var c = inv ? 1 - data[i] : data[i], a = (c - 0.3) / 0.4;
            id.data[i * 4 + 3] = Math.round((a < 0 ? 0 : a > 1 ? 1 : a) * 255);
        }
        mx.putImageData(id, 0, 0);

        // Full-size mask, scaled up smoothly with a soft edge
        var W = src.width, H = src.height;
        var full = newCanvas(W, H), fx = full.getContext('2d');
        fx.imageSmoothingEnabled = true; fx.imageSmoothingQuality = 'high';
        if ('filter' in fx) fx.filter = 'blur(' + Math.max(1, Math.round(W / 450)) + 'px)';
        fx.drawImage(mc, 0, 0, W, H);
        if ('filter' in fx) fx.filter = 'none';
        return full;
    });
}


/* ── QR SCANNER (built in): camera → lookup → resident page ─────────────
   Finds the code in the household list (ID no. / resident no.); if it is not there,
   looks in MCL Cares and opens the household resident with the same name + address. */
var scanOpen = false, qr = null, qrRunning = false, qrBusy = false, qrLast = '', qrLastAt = 0;
function loadQrLib() {
    if (window.Html5Qrcode) return Promise.resolve();
    return new Promise(function (ok, bad) {
        var sc = document.createElement('script');
        sc.src = 'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js';
        sc.onload = function () { ok(); }; sc.onerror = function () { bad(new Error('Could not load the scanner. Check your connection.')); };
        document.head.appendChild(sc);
    });
}
function openScanner() {
    if (scanOpen || sheetOpen) return;
    scanOpen = true; history.pushState({ scan: 1 }, '');
    var box = document.createElement('div');
    box.className = 'scn'; box.id = 'scn';
    box.innerHTML = '<div class="scn-h"><div class="t"><i class="bi bi-qr-code-scan"></i> Scan QR</div>' +
        '<button type="button" class="ic" id="scnFlip" title="Switch camera" hidden><i class="bi bi-arrow-repeat"></i></button>' +
        '<button type="button" class="ic" id="scnX" title="Close"><i class="bi bi-x-lg"></i></button></div>' +
        '<div class="scn-cam"><div id="qrCam"></div><div class="scn-frame" id="scnFrame" hidden></div>' +
        '<div class="scn-msg" id="scnMsg"><div class="spin" style="margin:0 auto 10px;"></div>Starting camera…</div>' +
        '<div class="scn-busy" id="scnBusy" hidden><div class="spin"></div></div></div>' +
        '<div class="scn-p"><div id="scnRes"></div><div class="hint">Point the camera at the resident\'s QR code, or type the ID number.</div>' +
        '<form class="scn-row" id="scnForm"><input id="scnCode" placeholder="ID no. / MCL no." inputmode="text" autocomplete="off" enterkeyhint="search">' +
        '<button type="submit" class="btn"><i class="bi bi-search"></i>Find</button></form></div>';
    document.body.appendChild(box);
    document.body.style.overflow = 'hidden';
    $('scnX').onclick = function () { closeScanner(); };
    $('scnForm').onsubmit = function (e) { e.preventDefault(); var v = $('scnCode').value.trim(); if (v) { $('scnCode').blur(); scanFound(v); } };
    var cams = [], camIdx = 0;
    loadQrLib().then(function () {
        if (!scanOpen) return;
        qr = new Html5Qrcode('qrCam', { verbose: false });
        return Html5Qrcode.getCameras().then(function (l) { cams = l || []; }, function () { cams = []; }).then(function () {
            var back = cams.findIndex(function (c) { return /back|rear|environment/i.test(c.label); });
            camIdx = back >= 0 ? back : Math.max(0, cams.length - 1);
            $('scnFlip').hidden = cams.length < 2;
            return startCam();
        });
    }).catch(function (e) { camMsg('exclamation-triangle', e.message); });
    function startCam() {
        if (!scanOpen || !qr) return;
        var src = cams.length ? cams[camIdx].id : { facingMode: 'environment' };
        return qr.start(src, { fps: 12, disableFlip: false }, scanFound, function () {}).then(function () {
            qrRunning = true; $('scnMsg').hidden = true; $('scnFrame').hidden = false;
        }).catch(function () {
            camMsg('camera-video-off', 'The camera could not start. Allow camera access for this app, or type the ID number below.');
        });
    }
    $('scnFlip').onclick = function () {
        if (cams.length < 2 || !qr) return;
        camIdx = (camIdx + 1) % cams.length;
        (qrRunning ? qr.stop() : Promise.resolve()).catch(function () {}).then(function () { qrRunning = false; startCam(); });
    };
}
function camMsg(icon, text) { var m = $('scnMsg'); if (!m) return; m.hidden = false; m.innerHTML = '<i class="bi bi-' + icon + '"></i>' + esc(text); $('scnFrame').hidden = true; }
function stopCam() {
    var q = qr; qr = null;
    if (q && qrRunning) { qrRunning = false; return q.stop().catch(function () {}).then(function () { try { q.clear(); } catch (e) {} }); }
    qrRunning = false; return Promise.resolve();
}
function closeScanner(fromPop, then) {
    if (!scanOpen) { if (then) then(); return; }
    scanOpen = false; qrBusy = false;
    stopCam();
    var b = $('scn'); if (b) b.remove();
    document.body.style.overflow = '';
    if (fromPop) { if (then) then(); }
    else { afterClose = then || null; history.back(); }
}
function scanFound(text) {
    if (qrBusy || !scanOpen) return;
    var now = Date.now();
    if (text === qrLast && now - qrLastAt < 2500) return;   // same code held in front of the camera
    qrLast = text; qrLastAt = now; qrBusy = true;
    if (navigator.vibrate) navigator.vibrate(60);
    if (qr && qrRunning) { try { qr.pause(true); } catch (e) {} }
    $('scnBusy').hidden = false; $('scnRes').innerHTML = '';
    get('lookup', { code: text }).then(function (d) {
        var id = d.id, via = d.viaMcl;
        closeScanner(false, function () {
            if (via) toast('Matched from the MCL Cares record (same name and address).');
            var target = '#person/' + id;
            if (location.hash === target) route(true); else location.hash = target;
        });
    }).catch(function (e) {
        if (!scanOpen) return;
        $('scnBusy').hidden = true;
        if (navigator.vibrate) navigator.vibrate([80, 60, 80]);
        $('scnRes').innerHTML = '<div class="scn-res"><i class="bi bi-x-circle-fill"></i><div style="flex:1;min-width:0;">' + esc(e.message) +
            '<br><code>' + esc(text) + '</code></div><button type="button" class="btn alt" id="scnAgain"><i class="bi bi-arrow-repeat"></i>Scan again</button></div>';
        $('scnAgain').onclick = function () {
            $('scnRes').innerHTML = ''; qrBusy = false; qrLast = '';
            if (qr && qrRunning) { try { qr.resume(); } catch (x) {} }
        };
    });
}
// Scan tab opens the built-in scanner (the link to /household_scanner/ stays as a fallback)
document.querySelector('#nav a.scan').addEventListener('click', function (e) { e.preventDefault(); openScanner(); });

/* Home "New household" button */
document.addEventListener('click', function (e) { if (e.target.closest('[data-add-head]')) personForm({ mode: 'head' }); });

/* ── Connection ──────────────────────────────────────────────────────── */
function net() { $('offline').hidden = navigator.onLine; }
window.addEventListener('online', function () { net(); toast('Back online.'); });
window.addEventListener('offline', net); net();

/* ── Keep the session alive while the app is open ────────────────────── */
setInterval(function () { if (navigator.onLine && document.visibilityState === 'visible') fetch(API + 'ping', { credentials: 'same-origin' }).catch(function () {}); }, 10 * 60 * 1000);

route();
loadMeta().catch(function () {});
checkNews().then(newsLoop);
})();
