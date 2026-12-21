/* MCL Cares scanner — page script (was inside index.php) */
(function () {
    'use strict';

    var $ = function (id) { return document.getElementById(id); };
    var cam = $('scCam'), msg = $('scMsg'), sheet = $('scSheet'), dim = $('scDim'), busy = $('scBusy');
    var scanner = null, cameras = [], camIndex = 0, running = false, paused = false, torchOn = false, lastCode = '', lastAt = 0;

    // <img> that tries each photo in turn, then the placeholder
    function photoImg(list, alt, lazy) {
        list = (list || []).slice();
        if (!list.length) list.push(alt);
        return '<img src="' + esc(list[0]) + '" alt=""' + (lazy ? ' loading="lazy"' : '') +
            ' data-next="' + esc(JSON.stringify(list.slice(1).concat([alt]))) + '" onerror="scImgNext(this)">';
    }
    window.scImgNext = function (img) {
        var next = [];
        try { next = JSON.parse(img.getAttribute('data-next') || '[]'); } catch (e) {}
        if (!next.length) { img.onerror = null; return; }
        img.setAttribute('data-next', JSON.stringify(next.slice(1)));
        img.src = next[0];
    };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]; }); }
    function peso(n) { return '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }

    function showMsg(icon, text, buttons) {
        msg.innerHTML = '<i class="bi bi-' + icon + '"></i><p>' + text + '</p>' + (buttons || '');
        msg.hidden = false;
    }
    msg.addEventListener('click', function (e) {
        if (e.target.closest('[data-msg-close]')) { msg.hidden = true; resume(); }
    });

    var noLib = typeof Html5Qrcode === 'undefined';
    var mode = 'dash', inited = false;   // 'dash' = dashboard, 'scan' = camera

    /* ── Camera ─────────────────────────────────────────────────────────── */
    var CONFIG = {
        fps: 12,
        // No scan box: the whole camera picture is read, so the code doesn't have to sit exactly in the frame
        disableFlip: false
    };

    function pickBackCamera() {
        var i = cameras.findIndex(function (c) { return /back|rear|environment/i.test(c.label); });
        return i >= 0 ? i : cameras.length - 1;   // last one is usually the back camera on phones
    }

    function start() {
        if (mode !== 'scan' || noLib) return Promise.resolve();
        msg.hidden = true;
        if (!scanner) scanner = new Html5Qrcode('reader', { verbose: false });
        var source = cameras.length ? { deviceId: { exact: cameras[camIndex].id } } : { facingMode: 'environment' };
        return scanner.start(source, CONFIG, onScan, function () {})
            .then(function () { running = true; paused = false; cam.classList.remove('paused'); setupTorch(); })
            .catch(function (err) {
                running = false;
                var text = String(err || '');
                if (/NotAllowed|Permission/i.test(text)) {
                    showMsg('camera-video-off', 'Camera access is blocked. Allow the camera for this app in your phone settings, then tap <b>Try again</b>. You can still scan from a photo or type the code.',
                        '<button class="sc-btn" id="scRetry"><i class="bi bi-arrow-clockwise"></i> Try again</button>');
                } else if (/NotFound|no camera|Requested device not found/i.test(text)) {
                    showMsg('camera', 'No camera was found on this device. Scan from a photo or type the code instead.', '');
                } else if (location.protocol !== 'https:' && location.hostname !== 'localhost') {
                    showMsg('shield-lock', 'The camera only works over a secure (https) connection.', '');
                } else {
                    showMsg('exclamation-circle', 'The camera could not start. Close other apps using the camera, then tap <b>Try again</b>.',
                        '<button class="sc-btn" id="scRetry"><i class="bi bi-arrow-clockwise"></i> Try again</button>');
                }
                var r = $('scRetry'); if (r) r.onclick = init;
            });
    }

    function stop() {
        if (scanner && running) return scanner.stop().then(function () { running = false; }).catch(function () { running = false; });
        return Promise.resolve();
    }

    function pause() {
        paused = true;
        cam.classList.add('paused');
        if (scanner && running) { try { scanner.pause(true); } catch (e) {} }
    }
    function resume() {
        if (mode !== 'scan') { paused = false; return; }
        paused = false;
        cam.classList.remove('paused');
        if (scanner && running) { try { scanner.resume(); } catch (e) { start(); } }
        else start();
    }

    function init() {
        if (noLib) {
            showMsg('wifi-off', 'The scanner could not load. Check your internet connection, then try again.',
                '<button class="sc-btn" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Reload</button>');
            return;
        }
        showMsg('camera', 'Starting the camera…', '');
        Html5Qrcode.getCameras().then(function (list) {
            cameras = list || [];
            camIndex = pickBackCamera();
            $('scSwitch').style.display = cameras.length > 1 ? '' : 'none';
            start();
        }).catch(function () { cameras = []; start(); });
    }

    $('scSwitch').addEventListener('click', function () {
        if (cameras.length < 2) return;
        camIndex = (camIndex + 1) % cameras.length;
        stop().then(start);
    });

    // Flashlight (only on phones whose camera supports it)
    function setupTorch() {
        var btn = $('scTorch');
        btn.hidden = true; torchOn = false; btn.classList.remove('on');
        try {
            var caps = scanner.getRunningTrackCameraCapabilities();
            if (caps && caps.torchFeature && caps.torchFeature().isSupported()) btn.hidden = false;
        } catch (e) {}
    }
    $('scTorch').addEventListener('click', function () {
        try {
            var t = scanner.getRunningTrackCameraCapabilities().torchFeature();
            torchOn = !torchOn;
            t.apply(torchOn).then(function () { $('scTorch').classList.toggle('on', torchOn); });
        } catch (e) {}
    });

    /* ── Scan → look up ─────────────────────────────────────────────────── */
    function onScan(text) {
        if (paused) return;
        var now = Date.now();
        if (text === lastCode && now - lastAt < 2500) return;   // same code held in front of the camera
        lastCode = text; lastAt = now;
        if (navigator.vibrate) navigator.vibrate(60);
        pause();
        lookup(text);
    }

    /* ── Switching between household members ─────────────────────────────
       The scanned person stays marked; use the chips or arrows at the top of the sheet (or swipe) to switch. */
    var scannedId = null, viewId = null, members = [];

    function loadMember(id, asScanned) {
        if (!id || (!asScanned && String(id) === String(viewId))) return;
        busy.classList.add('on');
        fetch('?lookup=&pid=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; }); })
            .then(function (res) {
                busy.classList.remove('on');
                if (res.ok) { showPerson(res, !asScanned); if (asScanned) remember(res); }
                else showNotFound(res.msg || 'This member could not be loaded.', '');
            })
            .catch(function () { busy.classList.remove('on'); showNotFound('Could not reach the server. Check your connection and try again.', ''); });
    }
    function stepMember(d) {
        if (members.length < 2) return;
        var i = members.findIndex(function (m) { return String(m.id) === String(viewId); });
        var j = i + d;
        if (j < 0 || j >= members.length) return;
        loadMember(members[j].id);
    }
    $('scPrev').addEventListener('click', function () { stepMember(-1); });
    $('scNextMem').addEventListener('click', function () { stepMember(1); });
    $('scSwitchBar').addEventListener('click', function (e) { var c = e.target.closest('.sc-chip'); if (c) loadMember(c.getAttribute('data-id')); });
    $('scSheetBody').addEventListener('click', function (e) {
        if (e.target.closest('.sc-back')) loadMember(scannedId);
    });
    // Swipe left / right on the details to go to the next / previous member
    (function () {
        var x0 = null, y0 = null, body = $('scSheetBody');
        body.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
        body.addEventListener('touchend', function (e) {
            if (x0 === null) return;
            var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
            x0 = null;
            if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) stepMember(dx < 0 ? 1 : -1);
        }, { passive: true });
    })();

    function renderSwitcher() {
        var bar = $('scSwitchBar'), nav = $('scNav');
        if (members.length < 2) { bar.hidden = true; nav.hidden = true; return; }
        bar.innerHTML = members.map(function (m) {
            var first = (m.name.split(',')[1] || m.name).trim().split(' ')[0] || m.name;
            return '<button type="button" class="sc-chip' + (m.head ? ' head' : '') + (String(m.id) === String(viewId) ? ' on' : '') + '" data-id="' + m.id + '" title="' + esc(m.name) + '">' +
                (String(m.id) === String(scannedId) ? '<i class="dot" title="Scanned"></i>' : '') +
                '<span>' + esc(first) + '</span></button>';
        }).join('');
        bar.hidden = false;
        var on = bar.querySelector('.sc-chip.on');
        if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest', inline: 'center' });
        var i = members.findIndex(function (m) { return String(m.id) === String(viewId); });
        $('scPrev').disabled = i <= 0;
        $('scNextMem').disabled = i < 0 || i >= members.length - 1;
        nav.hidden = false;
    }


    function lookup(code) {
        busy.classList.add('on');
        fetch('?lookup=' + encodeURIComponent(code), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; }); })
            .then(function (res) {
                busy.classList.remove('on');
                if (res.ok) { showPerson(res); remember(res); }
                else showNotFound(res.msg || 'No MCL Cares record matches this code.', res.code || code);
            })
            .catch(function () {
                busy.classList.remove('on');
                showNotFound('Could not reach the server. Check your connection and try again.', code);
            });
    }

    /* ── Result sheet ───────────────────────────────────────────────────── */
    function openSheet() {
        $('scNext').innerHTML = manual.classList.contains('open') ? '<i class="bi bi-arrow-left"></i> Back to search'
            : mode === 'scan' ? '<i class="bi bi-qr-code-scan"></i> Scan next' : '<i class="bi bi-x-lg"></i> Close';
        sheet.classList.add('open'); dim.classList.add('open');
    }
    function closeSheet() {
        sheet.classList.remove('open'); dim.classList.remove('open');
        if (!manual.classList.contains('open')) resume();   // back on the search page: camera stays off
    }

    function row(label, value) {
        return value ? '<div class="sc-row"><dt>' + label + '</dt><dd>' + esc(value) + '</dd></div>' : '';
    }

    /* ── Full-screen photo ──────────────────────────────────────────────── */
    var viewer = $('scView'), viewImg = $('scViewImg'), curPhoto = null, skipPop = false;
    function bigUrl(u) { return String(u).replace(/([?&]w=)\d+/, '$11400'); }
    function openViewer() {
        if (!curPhoto || !curPhoto.photos.length) return;
        var list = curPhoto.photos.map(bigUrl).concat(curPhoto.photos);   // large first, then the small one
        $('scViewT').textContent = curPhoto.name;
        viewer.classList.remove('zoom'); $('scViewZoom').innerHTML = '<i class="bi bi-zoom-in"></i>';
        $('scViewLd').hidden = false; viewImg.style.visibility = 'hidden';
        viewImg.onload = function () { $('scViewLd').hidden = true; viewImg.style.visibility = ''; };
        viewImg.onerror = function () {
            list.shift();
            if (list.length) viewImg.src = list[0];
            else { $('scViewLd').hidden = true; closeViewer(); }
        };
        viewImg.src = list[0];
        viewer.classList.add('open');
        history.pushState({ scView: 1 }, '');
    }
    function closeViewer(fromBack) {
        if (!viewer.classList.contains('open')) return;
        viewer.classList.remove('open', 'zoom');
        viewImg.removeAttribute('src');
        if (!fromBack) { skipPop = true; history.back(); }
    }
    function toggleZoom(e) {
        var on = viewer.classList.toggle('zoom');
        $('scViewZoom').innerHTML = '<i class="bi bi-zoom-' + (on ? 'out' : 'in') + '"></i>';
        if (on) {   // keep the tapped spot in view
            var b = $('scViewB');
            requestAnimationFrame(function () {
                var fx = e && e.clientX != null ? e.clientX / window.innerWidth : .5, fy = e && e.clientY != null ? e.clientY / window.innerHeight : .5;
                b.scrollLeft = (b.scrollWidth - b.clientWidth) * fx;
                b.scrollTop = (b.scrollHeight - b.clientHeight) * fy;
            });
        }
    }
    $('scViewX').addEventListener('click', function () { closeViewer(); });
    $('scViewZoom').addEventListener('click', function () { toggleZoom(); });
    viewImg.addEventListener('dblclick', toggleZoom);
    (function () {   // double-tap on phones
        var last = 0;
        viewImg.addEventListener('touchend', function (e) {
            var now = Date.now();
            if (now - last < 300) { e.preventDefault(); toggleZoom(e.changedTouches[0]); last = 0; } else last = now;
        });
    })();
    $('scViewB').addEventListener('click', function (e) { if (e.target === this && !viewer.classList.contains('zoom')) closeViewer(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeViewer(); });
    $('scSheetBody').addEventListener('click', function (e) { if (e.target.closest('.sc-photo')) openViewer(); });

    var currentRemarks = '';
    function openRemarks() {
        $('scRemarksT').innerHTML = '<i class="bi bi-chat-left-text"></i> Remarks' + (curRes ? '<span class="rm-who">· ' + esc(curRes.person.name) + '</span>' : '');
        $('scRemarksBody').textContent = currentRemarks;
        $('scRemarks').classList.add('open');
    }
    function closeRemarks() { $('scRemarks').classList.remove('open'); }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-remarks]')) openRemarks();
        else if (e.target.closest('[data-close-remarks]') || e.target === $('scRemarks')) closeRemarks();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeRemarks(); });

    function showPerson(res, switched) {
        curRes = res;
        $('scEditBtn').hidden = !res.edit;
        $('scQrBtn').hidden = false;
        var p = res.person, hh = res.household, aid = res.assistance || [], hasAid = res.assistance !== null && res.assistance !== undefined;
        curPhoto = { name: p.name, photos: p.photos || [] };
        if (!switched) scannedId = p.id;
        viewId = p.id;
        members = (hh && hh.members) ? hh.members : [];
        var isScanned = String(p.id) === String(scannedId);
        $('scSheetTitle').innerHTML = isScanned
            ? '<i class="bi bi-check-circle-fill ok"></i> Record found'
            : '<i class="bi bi-people-fill" style="color:var(--blue);"></i> Household member';

        // Voting status icon beside the name: Y ✓ green, N ✕ red, U ? grey
        var VS = { Y: ['check-circle-fill', 'vs-y'], N: ['x-circle-fill', 'vs-n'], U: ['question-circle-fill', 'vs-u'] }[p.vote];
        var vsIcon = VS ? '<i class="bi bi-' + VS[0] + ' vs ' + VS[1] + '" title="' + esc(p.status) + '" aria-label="' + esc(p.status) + '"></i>' : '';

        var html = (!isScanned ? '<button type="button" class="sc-back"><i class="bi bi-arrow-left"></i> Back to scanned person</button>' : '') +
            '<div class="sc-who">' +
            '<div class="sc-photo' + (p.photos && p.photos.length ? '' : ' noimg') + '" ' + (p.photos && p.photos.length ? 'role="button" tabindex="0" aria-label="View photo full screen"' : '') + '>' + photoImg(p.photos, p.photoAlt) + (p.photos && p.photos.length ? '<i class="bi bi-arrows-fullscreen zm"></i>' : '') + '</div>' +
            '<div style="min-width:0;"><h2>' + esc(p.name) + vsIcon + '</h2>' +
            '<div class="sc-tags">' +
              (p.member === true ? '<span class="sc-tag mem">MCL Member</span>' : p.member === false ? '<span class="sc-tag non">Non member</span>' : '') +
              (p.vote === 'Y' ? '<span class="sc-tag vy">SPG</span>' : p.vote === 'N' ? '<span class="sc-tag vn">MFA</span>' : p.vote === 'U' ? '<span class="sc-tag">Undecided</span>' : '') +
            '</div></div></div>';

        // Remarks: long text (or more than one line) → button that opens the pop-up, on every screen size
        var rm = p.remarks || '', rmCell = '';
        if (rm) {
            var limit = window.innerWidth <= 600 ? 40 : 80;
            rmCell = (rm.length > limit || /\n/.test(rm))
                ? '<button type="button" class="sc-rm-btn" data-remarks><i class="bi bi-chat-left-text"></i> View remarks</button>'
                : esc(rm);
        }
        // Citizen Details (same rows as the MCL tagging page; empty ones show N/A)
        html += '<div class="sc-sec">Citizen details</div><dl class="sc-rows">' +
            (p.details || []).map(function (d) {
                var na = d[1] === 'N/A';
                return '<div class="sc-row"><dt>' + esc(d[0]) + '</dt><dd' + (na ? ' class="na"' : '') + '>' + esc(d[1]) + '</dd></div>';
            }).join('') +
            '<div class="sc-row"><dt>Remarks</dt><dd class="rm' + (rm ? '' : ' na') + '">' + (rm ? rmCell : 'N/A') + '</dd></div>' + '</dl>';
        currentRemarks = rm;

        if (hasAid) html += '<div class="sc-sec">Assistance received</div>';
        if (!hasAid) {
            // no assistance table in the MCL database
        } else if (aid.length) {
            html += aid.map(function (a) {
                return '<div class="sc-aid"><b>' + esc(a.program) + '</b><span>' + (a.amount != null ? peso(a.amount) : '') + '</span>' +
                       '<small>' + (a.date ? 'Received ' + esc(a.date) : 'Date not recorded') + '</small></div>';
            }).join('');
        } else {
            html += '<div class="sc-none">No assistance recorded yet.</div>';
        }

        if (hh && hh.members && hh.members.length) {
            html += '<div class="sc-sec">Household · ' + hh.members.length + ' member' + (hh.members.length === 1 ? '' : 's') + '</div>';
            html += '<table class="sc-mtbl"><thead><tr><th>Name</th><th class="c">Age</th><th>Relationship</th></tr></thead><tbody>' +
                hh.members.map(function (m) {
                    var scanned = String(m.id) === String(scannedId), viewing = String(m.id) === String(viewId);
                    return '<tr class="' + (m.head ? 'head' : '') + (viewing ? ' view' : '') + '">' +
                        '<td>' + esc(m.name) + (scanned ? '<span class="tag">scanned</span>' : '') + (viewing && !scanned ? '<span class="tag">viewing</span>' : '') + '</td>' +
                        '<td class="c">' + (m.age !== '' && m.age != null ? esc(m.age) : '—') + '</td>' +
                        '<td class="r">' + esc(m.rel) + '</td></tr>';
                }).join('') + '</tbody></table>';
        }

        $('scSheetBody').innerHTML = html;
        $('scSheetBody').scrollTop = 0;
        renderSwitcher();
        openSheet();
    }

    function showNotFound(text, code) {
        curRes = null;
        $('scEditBtn').hidden = true; $('scQrBtn').hidden = true;
        $('scSwitchBar').hidden = true; $('scNav').hidden = true;
        $('scSheetTitle').innerHTML = '<i class="bi bi-x-circle-fill bad"></i> Not found';
        $('scSheetBody').innerHTML = '<div class="sc-bad"><i class="bi bi-qr-code"></i><p>' + esc(text) + '</p>' +
            (code ? '<code>' + esc(code) + '</code>' : '') + '</div>';
        if (navigator.vibrate) navigator.vibrate([80, 60, 80]);
        openSheet();
    }

    $('scNext').addEventListener('click', closeSheet);

    /* ── Edit birthday / remarks (encoder / admin) ──────────────────────── */
    var curRes = null;
    function todayYmd() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function edErr(text, info) { var e = $('scEditErr'); e.hidden = !text; e.classList.toggle('info', !!info); e.textContent = text || ''; }
    function edAge() {
        var v = $('edBd').value, out = '';
        if (v) {
            var b = new Date(v + 'T00:00:00'), n = new Date(), a = n.getFullYear() - b.getFullYear();
            if (n.getMonth() < b.getMonth() || (n.getMonth() === b.getMonth() && n.getDate() < b.getDate())) a--;
            out = a >= 0 ? 'Age: ' + a : '';
        }
        $('edAge').textContent = out;
    }
    function edCount() { $('edCnt').textContent = $('edRm').value.length + ' / 2000'; }
    function edBusy(on) {
        var b = $('edSave'); b.disabled = on;
        b.innerHTML = on ? '<span class="sc-spin"></span>' : '<i class="bi bi-check-lg"></i> Save';
    }
    /* Photo: chosen here, shrunk on the phone (max 1280 px JPG), sent with Save */
    var edPhoto = null, edPhotoUrl = '';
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
    function edClearPhoto() { if (edPhotoUrl) URL.revokeObjectURL(edPhotoUrl); edPhoto = null; edPhotoUrl = ''; }
    function edPaintPhoto() {
        if (!curRes) return;
        var p = curRes.person, has = !!(p.photos && p.photos.length);
        $('edPh').innerHTML = edPhotoUrl ? '<img src="' + edPhotoUrl + '" alt="">' : photoImg(p.photos, p.photoAlt);
        $('edPhX').hidden = !edPhoto;
        $('edPhNew').hidden = !edPhoto;
        $('edPhL').textContent = (edPhoto || has) ? 'Choose other photo' : 'Choose photo';
    }
    $('edFile').addEventListener('change', function () {
        var f = this.files && this.files[0];
        this.value = '';
        if (!f) return;
        if (!/^image\//.test(f.type)) { edErr('Please choose a photo (JPG, PNG or WEBP).'); return; }
        if (f.size > 10 * 1024 * 1024) { edErr('The photo is too large (max 10 MB).'); return; }
        edErr('');
        shrinkPhoto(f).then(function (blob) {
            edClearPhoto();
            edPhoto = blob; edPhotoUrl = URL.createObjectURL(blob);
            edPaintPhoto();
        });
    });
    $('edPhX').addEventListener('click', function () { edClearPhoto(); edPaintPhoto(); });

    function openEdit() {
        if (!curRes || !curRes.edit) return;
        var p = curRes.person, e = curRes.edit;
        $('scEditWho').textContent = p.name;
        edClearPhoto();
        $('edPhG').hidden = !e.photo;
        if (e.photo) edPaintPhoto();
        $('edBdG').hidden = !e.birthday; $('edRmG').hidden = !e.remarks;
        $('edBd').value = p.bdYmd || ''; $('edBd').max = todayYmd();
        $('edRm').value = p.remarks || '';
        edAge(); edCount(); edErr(''); edBusy(false);
        $('scEdit').classList.add('open');
    }
    function closeEdit() { $('scEdit').classList.remove('open'); edClearPhoto(); $('edPw2').value = ''; $('edPw2').classList.remove('bad'); }
    $('edPw2').addEventListener('input', function () { this.classList.remove('bad'); edErr(''); });
    $('scEditBtn').addEventListener('click', openEdit);
    $('edBd').addEventListener('change', function () { edAge(); edErr(''); });
    $('edRm').addEventListener('input', function () { edCount(); edErr(''); });
    document.querySelectorAll('[data-close-edit]').forEach(function (b) { b.addEventListener('click', closeEdit); });
    $('scEdit').addEventListener('click', function (e) { if (e.target === this) closeEdit(); });

    // Shows the record on screen again with the saved values
    function reloadView() {
        if (!viewId) return Promise.resolve();
        return fetch('?lookup=&pid=' + encodeURIComponent(viewId) + '&_=' + Date.now(), { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (res) { if (res.ok) { var y = $('scSheetBody').scrollTop; showPerson(res, String(res.person.id) !== String(scannedId)); $('scSheetBody').scrollTop = y; } })
            .catch(function () {});
    }

    $('scEditForm').addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!curRes || !curRes.edit) return;
        var p = curRes.person, e = curRes.edit, fd = new FormData(), changed = false;
        fd.append('pid', p.id);
        if (e.birthday) {
            var b = $('edBd').value;
            if (b && b > todayYmd()) { edErr('The birthday cannot be in the future.'); return; }
            if (b && b !== (p.bdYmd || '')) { fd.append('birthday', b); changed = true; }
        }
        if (e.remarks) {
            var r = $('edRm').value.trim();
            if (r !== String(p.remarks || '').trim()) { fd.append('remarks', r); changed = true; }
        }
        if (e.photo && edPhoto) { fd.append('image', edPhoto, 'photo.jpg'); changed = true; }
        if (!changed) { edErr('No changes — the record is already up to date.', true); return; }
        var pw2 = $('edPw2').value;
        if (!pw2) { edErr('Type the admin password to save.'); $('edPw2').classList.add('bad'); $('edPw2').focus(); return; }
        fd.append('pw', pw2);
        edBusy(true);
        fetch('?save=1', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) {
                if (r.status === 401) { location.replace('/?login=1'); throw new Error('signed out'); }
                return r.json().catch(function () { return { ok: false, msg: 'The server sent an unexpected reply.' }; });
            })
            .then(function (res) {
                if (!res.ok) {
                    edBusy(false); edErr(res.msg || 'Could not save. Please try again.');
                    if (res.pw) { $('edPw2').value = ''; $('edPw2').classList.add('bad'); $('edPw2').focus(); }
                    return;
                }
                closeEdit();
                return reloadView().then(function () { flash('Saved.'); });
            })
            .catch(function (err) { edBusy(false); if (!err || err.message !== 'signed out') edErr('Could not reach the server. Check your connection and try again.'); });
    });

    // Small "Saved." note at the top of the sheet
    function flash(text) {
        var t = $('scSheetTitle'), old = t.innerHTML;
        t.innerHTML = '<i class="bi bi-check-circle-fill ok"></i> ' + esc(text);
        setTimeout(function () { if (t.innerHTML.indexOf(esc(text)) !== -1) t.innerHTML = old; }, 1800);
    }

    /* ── QR codes of the shown record ───────────────────────────────────── */
    var qrCache = {};
    function qrUrl(text) {
        text = String(text);
        if (qrCache[text]) return qrCache[text];
        if (typeof QRCode === 'undefined') return null;
        try {
            var holder = document.createElement('div');
            new QRCode(holder, { text: text, width: 260, height: 260, correctLevel: QRCode.CorrectLevel.M });
            var c = holder.querySelector('canvas'), u = c ? c.toDataURL('image/png') : null;
            if (u) qrCache[text] = u;
            return u;
        } catch (e) { return null; }
    }
    function openQr() {
        if (!curRes) return;
        var p = curRes.person, items = [];
        items.push(['Record QR', p.id]);   // only the record QR (the code QR was removed)
        var html = '<div class="qr-name">' + esc(p.name) + '</div><div class="qr-grid">' + items.map(function (it) {
            var u = qrUrl(it[1]);
            return '<div class="qr-it"><div class="qr-lb">' + esc(it[0]) + '</div>' +
                (u ? '<img src="' + u + '" alt="' + esc(it[0]) + '">' : '<div class="qr-none">The QR code could not be made. Check your connection.</div>') +
                '<div class="qr-val">' + esc(it[1]) + '</div></div>';
        }).join('') + '</div>';
        $('scQrBody').innerHTML = html;
        $('scQr').classList.add('open');
    }
    function closeQr() { $('scQr').classList.remove('open'); }
    $('scQrBtn').addEventListener('click', openQr);
    document.querySelectorAll('[data-close-qr]').forEach(function (b) { b.addEventListener('click', closeQr); });
    $('scQr').addEventListener('click', function (e) { if (e.target === this) closeQr(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeQr(); closeEdit(); } });
    $('scSheetX').addEventListener('click', closeSheet);
    dim.addEventListener('click', function () { if (sheet.classList.contains('open')) closeSheet(); });

    /* ── Scan from a photo ──────────────────────────────────────────────── */
    $('scFile').addEventListener('change', function () {
        var f = this.files && this.files[0];
        this.value = '';
        if (!f) return;
        pause();
        // A hidden holder is required by the library for file scans
        var holder = document.getElementById('scFileHolder');
        if (!holder) { holder = document.createElement('div'); holder.id = 'scFileHolder'; holder.style.display = 'none'; document.body.appendChild(holder); }
        if (noLib) { showNotFound('The scanner could not load. Check your internet connection.', ''); return; }
        var fileScanner = new Html5Qrcode('scFileHolder', { verbose: false });
        busy.classList.add('on');
        fileScanner.scanFile(f, false)
            .then(function (text) { busy.classList.remove('on'); lookup(text); })
            .catch(function () { busy.classList.remove('on'); showNotFound('No QR code was found in that photo. Try a clearer, closer picture.', ''); });
    });

    /* ── Type the code ──────────────────────────────────────────────────── */
    var manual = $('scManual');
    // Search opens as a full page (not a pop-up); the bottom navigation stays, with Search marked
    function openManual() {
        if (typeof edPageOpen === 'function' && edPageOpen()) closeEdPage(false);
        pause();
        if (!manual.classList.contains('open')) $('scFound').innerHTML = '';
        manual.classList.add('open');
        $('dbSearch').classList.add('on');
        setNav();   // Home / Scan no longer marked
        setTimeout(function () { $('scManualInput').focus(); }, 50);
    }
    function closeManual(resumeCam) {
        manual.classList.remove('open');
        $('dbSearch').classList.remove('on');
        setNav();
        if (!sheet.classList.contains('open')) dim.classList.remove('open');
        if (resumeCam) resume();
    }
    // Home / Scan / Recent / Sign out in the bottom bar leave the search page
    $('bnav').addEventListener('click', function (e) {
        var b = e.target.closest('button');
        if (!b) return;
        if (b.id !== 'dbSearch' && manual.classList.contains('open')) closeManual(mode === 'scan' && b.id === 'dbScan');
        if (b.id !== 'dbEdit' && edPageOpen()) closeEdPage(mode === 'scan' && b.id === 'dbScan');
    }, true);
    $('scManualBtn').addEventListener('click', function () { openManual(); });
    document.querySelectorAll('[data-close-manual]').forEach(function (b) { b.addEventListener('click', function () { closeManual(true); }); });
    // Letters only → name search; anything with digits → ID / resident no.
    function isName(v) { return /[a-zñ]/i.test(v) && !/\d/.test(v); }
    var findTimer = null, findCtl = null;
    function findName(v) {
        var box = $('scFound');
        if (findCtl) findCtl.abort();
        if (v.length < 2) { box.innerHTML = ''; return; }
        findCtl = window.AbortController ? new AbortController() : null;
        box.innerHTML = '<div class="msg">Searching…</div>';
        fetch('?find=' + encodeURIComponent(v) + '&_=' + Date.now(), { credentials: 'same-origin', cache: 'no-store', signal: findCtl ? findCtl.signal : undefined, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(readJson)
            .then(function (res) {
                var rows = res.rows || [];
                if (!rows.length) { box.innerHTML = '<div class="msg">' + (res.ok === false ? esc(res.msg) : 'No MCL Cares record with that name.') + '</div>'; return; }
                box.innerHTML = rows.map(function (r) {
                    return '<button type="button" data-id="' + r.id + '">' +
                        '<span class="ph">' + photoImg(r.photos, r.photoAlt, true) + '</span>' +
                        '<span class="tx"><b>' + esc(r.name) + '</b><small>' +
                        [r.age !== '' ? r.age + ' yrs' : '', r.rel, r.addr].filter(Boolean).map(esc).join(' · ') + '</small></span></button>';
                }).join('') + (rows.length >= 30 ? '<div class="msg">Showing first 30 — type more of the name.</div>' : '');
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                box.innerHTML = '<div class="msg">' + esc(err && err.bad ? err.message : 'Could not reach the server. Check your connection.') +
                    ' <button type="button" class="sc-rm-btn" id="scFindAgain" style="margin-top:8px;"><i class="bi bi-arrow-clockwise"></i> Try again</button></div>';
                $('scFindAgain').onclick = function () { findName($('scManualInput').value.trim()); };
            });
    }
    // Reads a JSON reply. A reply that is not JSON (PHP error page, time-out page) is reported as such,
    // not as "could not reach the server".
    function readJson(r) {
        if (r.status === 401) { location.replace('/?login=1'); throw Object.assign(new Error('signed out'), { bad: true }); }
        return r.text().then(function (t) {
            var i = t.indexOf('{');
            try { return JSON.parse(i > 0 ? t.slice(i) : t); }
            catch (e) {
                console.error('MCL scanner: reply was not JSON (HTTP ' + r.status + '):', t.slice(0, 500));
                var err = new Error(r.status >= 500 || r.status === 0
                    ? 'The server had a problem with this search (HTTP ' + r.status + '). Please try again.'
                    : 'The server sent an unexpected reply (HTTP ' + r.status + ').');
                err.bad = true;
                throw err;
            }
        });
    }
    $('scManualInput').addEventListener('input', function () {
        var v = this.value.trim();
        clearTimeout(findTimer);
        if (!isName(v)) { $('scFound').innerHTML = ''; if (findCtl) findCtl.abort(); return; }
        findTimer = setTimeout(function () { findName(v); }, 250);
    });
    $('scFound').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-id]');
        if (!b) return;
        // The search page stays open underneath (same words, same list, same scroll);
        // closing the profile brings you straight back to it
        $('scManualInput').blur();
        $('scFound').querySelectorAll('button.seen').forEach(function (x) { x.classList.remove('seen'); });
        b.classList.add('seen');
        loadMember(b.getAttribute('data-id'), true);
    });
    $('scManualForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var v = $('scManualInput').value.trim();
        if (!v) { $('scManualInput').focus(); return; }
        if (isName(v)) {
            var hits = $('scFound').querySelectorAll('button[data-id]');
            if (hits.length === 1) { hits[0].click(); return; }
            clearTimeout(findTimer); findName(v);   // show the list to pick from
            return;
        }
        $('scManualInput').blur();   // search page and the typed code stay
        lookup(v);
    });

    /* ── Recent scans (kept on this phone only) ─────────────────────────── */
    var KEY = 'mclHhRecent';
    function getRecent() { try { return JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) { return []; } }
    function remember(res) {
        var list = getRecent().filter(function (x) { return x.code !== res.code; });
        list.unshift({ code: res.code, name: res.person.name, at: Date.now() });
        try { localStorage.setItem(KEY, JSON.stringify(list.slice(0, 15))); } catch (e) {}
    }
    var recent = $('scRecent');
    function renderRecent() {
        var list = getRecent();
        recent.innerHTML = '<div class="h">Recent scans' + (list.length ? '<button type="button" id="scClear">Clear</button>' : '') + '</div>' +
            (list.length ? list.map(function (x) {
                return '<button type="button" class="it" data-code="' + esc(x.code) + '"><b>' + esc(x.name) + '</b><small>' +
                    new Date(x.at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) + '</small></button>';
            }).join('') : '<div class="empty">No scans yet on this phone.</div>');
        var c = $('scClear');
        if (c) c.onclick = function () { try { localStorage.removeItem(KEY); } catch (e) {} renderRecent(); };
    }
    $('scHistoryBtn').addEventListener('click', function (e) {
        e.stopPropagation();
        if (recent.classList.toggle('open')) renderRecent();
        $('scHistoryBtn').classList.toggle('on', recent.classList.contains('open'));
    });
    recent.addEventListener('click', function (e) {
        var it = e.target.closest('.it');
        if (!it) return;
        recent.classList.remove('open');
        pause();
        lookup(it.getAttribute('data-code'));
    });
    document.addEventListener('click', function (e) { if (!e.target.closest('.sc-recent')) { recent.classList.remove('open'); $('scHistoryBtn').classList.remove('on'); } });

    /* ── App lifecycle: free the camera when the app goes to the background ── */
    document.addEventListener('visibilitychange', function () {
        if (!$('fc').hidden) { if (document.hidden) fcStop(); else if (!$('fcLive').hidden) fcStart(); return; }
        if (document.hidden) stop();
        else if (mode === 'scan' && !sheet.classList.contains('open') && !manual.classList.contains('open')) start();
        else if (mode === 'dash' && Date.now() - dashAt > 5 * 60 * 1000) loadDash(true);
    });
    // Android back button inside the app: close the open panel first
    history.pushState({ sc: 1 }, '');
    window.addEventListener('popstate', function (e) {
        if (skipPop) { skipPop = false; return; }   // the viewer's own history step
        if (viewer.classList.contains('open')) { closeViewer(true); return; }
        if (!$('fc').hidden) { closeFace(); history.pushState({ sc: 1 }, ''); return; }
        if ($('scQr').classList.contains('open')) { closeQr(); history.pushState({ sc: 1 }, ''); return; }
        if ($('scEdit').classList.contains('open')) { closeEdit(); history.pushState({ sc: 1 }, ''); return; }
        if (filterEl && filterEl.classList.contains('open')) { closeFilter(true); return; }
        if (sheet.classList.contains('open')) { closeSheet(); history.pushState({ sc: 1 }, ''); }
        else if ($('edConfirm').classList.contains('open')) { closeEdConfirm(); history.pushState({ sc: 1 }, ''); }
        else if (edPageOpen() && !$('edForm').hidden) { edBackToList(); history.pushState({ sc: 1 }, ''); }
        else if (edPageOpen()) { closeEdPage(true); history.pushState({ sc: 1 }, ''); }
        else if (manual.classList.contains('open')) { closeManual(true); history.pushState({ sc: 1 }, ''); }
        else if (mode === 'scan') { goDash(); history.pushState({ sc: 1 }, ''); }   // Back on the camera → dashboard
    });

    /* ══ Dashboard ═════════════════════════════════════════════════════════ */
    var dbView = $('dbView'), dashTown = '', dashBrgy = '', dashAt = 0, dashCtl = null;
    // Highlights Home or Scan in the bottom navigation
    function setNav() {
        document.querySelectorAll('#bnav [data-tab]').forEach(function (b) {
            var on = !manual.classList.contains('open') && !edPage.classList.contains('open') && b.getAttribute('data-tab') === mode, i = b.querySelector('i');
            b.classList.toggle('on', on);
            if (b.getAttribute('data-tab') !== 'scan') {
                var base = i.className.replace(/-fill\b/, '');
                i.className = on ? base + '-fill' : base;
            }
        });
    }
    function goScan() {
        if (mode === 'scan') return;
        mode = 'scan'; setNav();
        dbView.hidden = true; cam.hidden = false;
        $('dbRefresh').hidden = true;
        if (!inited) { inited = true; init(); } else start();
    }
    function goDash() {
        if (mode === 'dash') return;
        mode = 'dash'; setNav();
        stop();
        cam.hidden = true; dbView.hidden = false;
        $('dbRefresh').hidden = false; $('scTorch').hidden = true;
        if (Date.now() - dashAt > 2 * 60 * 1000) loadDash(true);
    }
    $('dbScan').addEventListener('click', goScan);
    $('dbBtn').addEventListener('click', function () { if (mode === 'dash') { dbView.scrollTo ? dbView.scrollTo({ top: 0, behavior: 'smooth' }) : (dbView.scrollTop = 0); } else goDash(); });
    $('dbRefresh').addEventListener('click', function () { loadDash(false); });

    var nf = function (n) { return Number(n || 0).toLocaleString('en-PH'); };
    var pc = function (a, b) { return b ? a / b * 100 : 0; };
    var pf = function (v) { return v > 0 && v < 0.1 ? '&lt;0.1%' : v > 0 && v < 10 ? v.toFixed(1) + '%' : Math.round(v) + '%'; };

    function loadDash(quiet) {
        var btn = $('dbRefresh');
        btn.querySelector('i').style.animation = 'scSpin .7s linear infinite';
        if (!quiet || !dashAt) $('dbMain').innerHTML = '<div class="db-load"><div class="sc-spin"></div>Loading…</div>';
        if (dashCtl) dashCtl.abort();
        dashCtl = window.AbortController ? new AbortController() : null;
        var url = '?dash=1&_=' + Date.now() + (dashTown ? '&town=' + encodeURIComponent(dashTown) : '') + (dashBrgy ? '&brgy=' + encodeURIComponent(dashBrgy) : '');
        return fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: dashCtl ? dashCtl.signal : undefined, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) {
                if (r.status === 401) { location.replace('/?login=1'); throw new Error('signed out'); }
                return r.json();
            })
            .then(function (d) {
                btn.querySelector('i').style.animation = '';
                if (!d.ok) throw new Error(d.msg || 'Could not load the dashboard.');
                dashAt = Date.now();
                renderDash(d);
            })
            .catch(function (e) {
                if (e && e.name === 'AbortError') return;
                btn.querySelector('i').style.animation = '';
                $('dbMain').innerHTML = '<div class="db-empty"><i class="bi bi-exclamation-triangle" style="font-size:1.8rem;display:block;margin-bottom:6px;"></i>' +
                    esc(e.message || 'Could not load the dashboard.') + '<br><button type="button" class="sc-btn" id="dbRetry"><i class="bi bi-arrow-clockwise"></i> Try again</button></div>';
                $('dbRetry').onclick = function () { loadDash(false); };
            });
    }

    function renderDash(d) {
        PLACES = d.places || {};
        paintChips();

        var T = d.total, hasMem = d.members !== null && d.members !== undefined;
        // Greeting / members % card removed (Home starts with the filter bar)

        if (!T) { $('dbMain').innerHTML = '<div class="db-empty">No records' + (dashTown ? ' for ' + esc(dashBrgy || dashTown) : '') + ' yet.</div>'; return; }

        function st(cls, icon, label, value, sub) {
            return '<div class="db-st ' + cls + '"><small><i class="bi bi-' + icon + '"></i>' + label + '</small><b>' + value + '</b>' + (sub ? '<span>' + sub + '</span>' : '') + '</div>';
        }
        var h = '';
        h += '<div class="db-stats">' +
            (d.y != null ? st('c g', 'check-circle-fill', 'SPG', nf(d.y), pf(pc(d.y, T))) : '') +
            (d.n != null ? st('c r', 'x-circle-fill', 'MFA', nf(d.n), pf(pc(d.n, T))) : '') +
            (d.bl != null ? st('c bl', 'person-badge-fill', 'Barangay leaders', nf(d.bl), '') : '') +
            (d.u != null ? st('c u', 'question-circle-fill', 'Undecided', nf(d.u), pf(pc(d.u, T))) : '') +
            (d.pics != null ? st('c pic', 'person-bounding-box', 'With ID photo', nf(d.pics), pf(pc(d.pics, T))) : '') +
            '</div>';

        h += '<div class="db-grid">';
        // Voting status
        if (d.y != null) {
            var other = Math.max(0, T - d.y - d.n - d.u);
            h += '<div class="db-p"><div class="db-ph"><i class="bi bi-bar-chart-fill"></i>Voting status<span>' + nf(T) + ' people</span></div><div class="db-pb">' +
                '<div class="db-stack"><u class="y" style="width:' + pc(d.y, T).toFixed(2) + '%"></u><u class="n" style="width:' + pc(d.n, T).toFixed(2) + '%"></u><u class="u" style="width:' + pc(d.u, T).toFixed(2) + '%"></u></div>' +
                '<div class="db-leg">' +
                  '<div><small><i style="background:var(--green)"></i>SPG</small><b>' + nf(d.y) + '</b><span>' + pf(pc(d.y, T)) + '</span></div>' +
                  '<div><small><i style="background:var(--red)"></i>MFA</small><b>' + nf(d.n) + '</b><span>' + pf(pc(d.n, T)) + '</span></div>' +
                  '<div><small><i style="background:#b8bcc6"></i>Undecided</small><b>' + nf(d.u) + '</b><span>' + pf(pc(d.u, T)) + '</span></div>' +
                '</div>' + (other ? '<div class="db-note">' + nf(other) + ' with no voting status.</div>' : '') + '</div></div>';
        }
        // Age groups
        if (d.ages) {
            var aT = d.ages.a1 + d.ages.a2 + d.ages.a3, ab = function (l, r, n) {
                return '<div class="db-ab"><small>' + l + '<span>' + r + '</span></small><b>' + nf(n) + '</b><i><u style="width:' + pc(n, aT).toFixed(1) + '%"></u></i></div>';
            };
            h += '<div class="db-p"><div class="db-ph"><i class="bi bi-person-lines-fill"></i>Age groups<span>from birthdate</span></div><div class="db-pb">' +
                '<div class="db-ages">' + ab('Young', '30 & below', d.ages.a1) + ab('Adults', '31–59', d.ages.a2) + ab('Seniors', '60+', d.ages.a3) + '</div>' +
                (T - aT > 0 ? '<div class="db-note">' + nf(T - aT) + ' without a birthdate.</div>' : '') + '</div></div>';
        }
        // By town / barangay
        var G = d.groups || [];
        if (G.length) {
            var gMax = Math.max.apply(null, G.map(function (g) { return g.c; }).concat([1]));
            var by = d.groupBy, word = { town: 'town', barangay: 'barangay', precinct: 'precinct' }[by];
            var hint = by === 'town' ? 'tap a town for its barangays' : by === 'barangay' ? 'tap a barangay for its precincts' : G.length + ' precinct' + (G.length === 1 ? '' : 's');
            h += '<div class="db-p wide"><div class="db-ph"><i class="bi bi-geo-alt-fill"></i>By ' + word + '<span>' + hint + '</span></div><div class="db-pb">' +
                G.map(function (g) {
                    var mp = g.mem != null ? pc(g.mem, g.c) : null;
                    var tap = by === 'town' ? ' data-town="' + esc(g.g) + '"' : by === 'barangay' ? ' data-brgy="' + esc(g.g) + '"' : '';
                    var head = '<button type="button" class="db-tw"' + tap + '><div class="tt"><b>' + (by === 'precinct' ? 'Precinct ' : '') + esc(g.g) + '</b><span>' + nf(g.c) + '</span></div>';
                    if (g.y == null) {
                        // No voting data: plain bar as before
                        return head + '<div class="tb"><u style="width:' + pc(g.c, gMax).toFixed(1) + '%">' + (mp != null ? '<s style="width:' + mp.toFixed(1) + '%"></s>' : '') + '</u></div></button>';
                    }
                    // Two-colour bar: SPG (green) from the left, MFA (red) from the right,
                    // Undecided (grey) between them when there are any
                    var y = +g.y || 0, n = +g.n || 0, u = +g.u || 0, c = g.c || 1;
                    var bar = '<div style="display:flex;height:10px;margin:6px 0;background:#eef0f4;overflow:hidden;">' +
                        '<i style="display:block;width:' + pc(y, c).toFixed(2) + '%;background:var(--green);"></i>' +
                        '<i style="display:block;flex:1;"></i>' +
                        (u > 0 ? '<i style="display:block;width:' + pc(u, c).toFixed(2) + '%;background:#b8bcc6;"></i>' : '') +
                        '<i style="display:block;width:' + pc(n, c).toFixed(2) + '%;background:var(--red);"></i>' +
                        '</div>';
                    var lab = '<div class="vv" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">' +
                        '<span class="g">SPG ' + nf(y) + '</span>' +
                        (u > 0 ? '<span style="color:#6b7280;">Undecided ' + nf(u) + '</span>' : '') +
                        '<span class="r">MFA ' + nf(n) + '</span></div>';
                    return head + bar + lab + '</button>';
                }).join('') +
                '</div></div>';
        }
        h += '</div>';
        $('dbMain').innerHTML = h;
        $('dbMain').querySelectorAll('[data-town]').forEach(function (b) { b.onclick = function () { setPlace(b.getAttribute('data-town'), ''); }; });
        $('dbMain').querySelectorAll('[data-brgy]').forEach(function (b) { b.onclick = function () { setPlace(dashTown, b.getAttribute('data-brgy')); }; });
    }
    function setPlace(t, b) { dashTown = t || ''; dashBrgy = dashTown ? (b || '') : ''; dbView.scrollTop = 0; loadDash(false); }

    /* Filter: chips + filter button + sheet (same as the Household app) */
    var PLACES = {};
    function paintChips() {
        var c = [];
        if (dashTown) c.push('<button type="button" class="chip on" data-clear="town">' + esc(dashTown) + '<i class="bi bi-x"></i></button>');
        if (dashBrgy) c.push('<button type="button" class="chip on" data-clear="brgy">' + esc(dashBrgy) + '<i class="bi bi-x"></i></button>');
        if (!c.length) c.push('<span class="chip all"><i class="bi bi-geo-alt"></i>All towns</span>');
        $('dbChips').innerHTML = c.join('');
        $('dbFbtn').classList.toggle('on', !!dashTown);
    }
    $('dbChips').addEventListener('click', function (e) {
        var b = e.target.closest('[data-clear]'); if (!b) return;
        if (b.dataset.clear === 'town') setPlace('', ''); else setPlace(dashTown, '');
    });
    function opt(list, cur, blank) {
        return '<option value="">' + blank + '</option>' + (list || []).map(function (v) {
            return '<option value="' + esc(v) + '"' + (v === cur ? ' selected' : '') + '>' + esc(v) + '</option>';
        }).join('');
    }
    function fillBrgy(town, cur) {
        var el = $('fBrgy');
        el.innerHTML = opt(town ? PLACES[town] : [], cur, town ? 'All barangays' : 'Choose a town first');
        el.disabled = !town;
    }
    var filterEl = $('dbFilter');
    function openFilter() {
        $('fTown').innerHTML = opt(Object.keys(PLACES).sort(), dashTown, 'All towns');
        fillBrgy(dashTown, dashBrgy);
        filterEl.classList.add('open'); dim.classList.add('open');
        history.pushState({ dbf: 1 }, '');
    }
    function closeFilter(fromBack) {
        if (!filterEl.classList.contains('open')) return;
        filterEl.classList.remove('open');
        if (!sheet.classList.contains('open')) dim.classList.remove('open');
        if (!fromBack) { skipPop = true; history.back(); }
    }
    $('dbFbtn').addEventListener('click', openFilter);
    $('fTown').addEventListener('change', function () { fillBrgy(this.value, ''); });
    document.querySelectorAll('[data-close-filter]').forEach(function (b) { b.addEventListener('click', function () { closeFilter(); }); });
    dim.addEventListener('click', function () { closeFilter(); });
    $('fReset').addEventListener('click', function () { closeFilter(); setPlace('', ''); });
    $('fApply').addEventListener('click', function () { var t = $('fTown').value, b = $('fBrgy').value; closeFilter(); setPlace(t, b); });

    function setEdPhoto(blob) {
        edClearPhoto();
        edPhoto = blob; edPhotoUrl = URL.createObjectURL(blob);
        edPaintPhoto();
    }
    // Edit pop-up: "Face camera" fills the photo of the record that is open
    $('edFace').addEventListener('click', function () { openFace(function (blob) { setEdPhoto(blob); edErr(''); }); });

    /* ── Face camera ── */
    var fcStream = null, fcFacing = 'user', fcOnUse = null, fcOrig = null, fcBusy = false;
    function fcMsg(icon, text, spin) {
        var m = $('fcMsg');
        if (!text) { m.hidden = true; return; }
        m.innerHTML = (spin ? '<div class="sc-spin"></div>' : '<i class="bi bi-' + icon + '"></i>') + '<div>' + text + '</div>';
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
        if (mode === 'scan') stop();                      // the QR scanner and this camera can't run together
        $('fc').hidden = false;
        fcLiveView();
        loadSegmenter().catch(function () {});            // start downloading the background remover now
    }
    function closeFace() {
        fcStop();
        $('fc').hidden = true;
        endDraw();
        fcOrig = fcAuto = fcMask = null; fcUndo = []; fcRedo = []; fcOnUse = null;
        if (mode === 'scan' && !sheet.classList.contains('open') && !manual.classList.contains('open')) start();
    }
    function fcLiveView() {
        endDraw();
        $('fcCan').hidden = true;
        $('fcZoom').hidden = true; $('fcB').classList.remove('rev');
        $('fcVid').hidden = false; $('fcOval').hidden = false;
        $('fcLive').hidden = false; $('fcRev').hidden = true;
        fcStart();
    }
    $('fcX').addEventListener('click', closeFace);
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

    /* ══ Edit info page ═══════════════════════════════════════════════════
       Bottom-bar Edit → find a person → every field of the record → Update asks first. */
    var edPage = $('edPage'), edPid = null, edFields = [], edPerson = null, edCanPhoto = false;
    var epPhoto = null, epPhotoUrl = '', edFindT = null, edFindCtl = null, edChanges = [];
    function edPageOpen() { return edPage.classList.contains('open'); }
    function openEdPage() {
        if (manual.classList.contains('open')) closeManual(false);
        pause();
        edPage.classList.add('open');
        $('dbEdit').classList.add('on');
        setNav();
        if ($('edForm').hidden) setTimeout(function () { $('edQ').focus(); }, 50);
    }
    function closeEdPage(resumeCam) {
        edPage.classList.remove('open');
        $('dbEdit').classList.remove('on');
        closeEdConfirm();
        setNav();
        if (resumeCam) resume();
    }
    $('dbEdit').addEventListener('click', function () { if (!edPageOpen()) openEdPage(); });

    // ── Step 1: find the person (same search as the Search page) ──
    function edListMsg(t) { $('edList').innerHTML = '<div class="msg">' + esc(t) + '</div>'; }
    function edFind(v) {
        var box = $('edList');
        if (edFindCtl) edFindCtl.abort();
        if (v.length < 2) { box.innerHTML = ''; return; }
        edFindCtl = window.AbortController ? new AbortController() : null;
        edListMsg('Searching…');
        fetch('?find=' + encodeURIComponent(v) + '&_=' + Date.now(), { credentials: 'same-origin', cache: 'no-store', signal: edFindCtl ? edFindCtl.signal : undefined, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(readJson)
            .then(function (res) {
                var rows = res.rows || [];
                if (!rows.length) { edListMsg(res.ok === false ? res.msg : 'No MCL Cares record with that name.'); return; }
                box.innerHTML = rows.map(function (r) {
                    return '<button type="button" data-id="' + esc(r.id) + '"' + (String(r.id) === String(edPid) ? ' class="seen"' : '') + '>' +
                        '<span class="ph">' + photoImg(r.photos, r.photoAlt, true) + '</span>' +
                        '<span class="tx"><b>' + esc(r.name) + '</b><small>' +
                        [r.age !== '' ? r.age + ' yrs' : '', r.rel, r.addr].filter(Boolean).map(esc).join(' · ') + '</small></span></button>';
                }).join('') + (rows.length >= 30 ? '<div class="msg">Showing first 30 — type more of the name.</div>' : '');
            })
            .catch(function (err) { if (err && err.name === 'AbortError') return; edListMsg(err && err.bad ? err.message : 'Could not reach the server.'); });
    }
    $('edQ').addEventListener('input', function () {
        var v = this.value.trim();
        clearTimeout(edFindT);
        if (!isName(v)) { if (edFindCtl) edFindCtl.abort(); if (!v) $('edList').innerHTML = ''; return; }
        edFindT = setTimeout(function () { edFind(v); }, 250);
    });
    $('edFindForm').addEventListener('submit', function (e) {
        e.preventDefault();
        var v = $('edQ').value.trim();
        if (!v) { $('edQ').focus(); return; }
        $('edQ').blur();
        if (isName(v)) {
            var hits = $('edList').querySelectorAll('button[data-id]');
            if (hits.length === 1) { hits[0].click(); return; }
            clearTimeout(edFindT); edFind(v); return;
        }
        // A code: find the record, then open it
        busy.classList.add('on');
        fetch('?lookup=' + encodeURIComponent(v), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(readJson)
            .then(function (res) {
                busy.classList.remove('on');
                if (!res.ok) { edListMsg(res.msg || 'No MCL Cares record matches this code.'); return; }
                edLoad(res.person.id);
            })
            .catch(function (err) { busy.classList.remove('on'); edListMsg(err && err.bad ? err.message : 'Could not reach the server.'); });
    });
    $('edList').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-id]');
        if (!b) return;
        $('edList').querySelectorAll('button.seen').forEach(function (x) { x.classList.remove('seen'); });
        b.classList.add('seen');
        edLoad(b.getAttribute('data-id'));
    });

    // ── Step 2: the form ──
    function edLoad(id, note) {
        busy.classList.add('on');
        return fetch('?fields=1&pid=' + encodeURIComponent(id) + '&_=' + Date.now(), { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(readJson)
            .then(function (d) {
                busy.classList.remove('on');
                if (!d.ok) { if ($('edForm').hidden) edListMsg(d.msg || 'This record could not be opened.'); else edNote(d.msg || 'This record could not be loaded.'); return; }
                edPid = String(d.person.id); edPerson = d.person; edFields = d.fields || []; edCanPhoto = !!d.photo;
                epClear();
                edRender();
                $('edFind').hidden = true; $('edForm').hidden = false;
                $('edBody').scrollTop = 0;
                if (note) edNote(note, true);
            })
            .catch(function (err) {
                busy.classList.remove('on');
                var m = err && err.bad ? err.message : 'Could not reach the server.';
                if ($('edForm').hidden) edListMsg(m); else edNote(m);
            });
    }
    function edNote(t, ok) {
        var n = $('edNote'); if (!n) return;
        n.hidden = !t; n.classList.toggle('info', !!ok); n.textContent = t || '';
        if (t) $('edBody').scrollTop = 0;
    }
    function edFieldHtml(f, i) {
        var id = 'ef' + i, v = f.value == null ? '' : String(f.value), ctl;
        if (f.kind === 'select' || f.kind === 'flag') {
            var opts = (f.opts || []).slice();
            if (!opts.some(function (o) { return String(o[0]) === v; })) opts.push([v, v === '' ? '—' : v]);
            ctl = '<select id="' + id + '">' + opts.map(function (o) {
                return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === v ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
            }).join('') + '</select>';
        } else if (f.kind === 'long') {
            ctl = '<textarea id="' + id + '" rows="3"' + (f.max ? ' maxlength="' + f.max + '"' : '') + '>' + esc(v) + '</textarea>';
        } else if (f.kind === 'date') {
            ctl = '<input type="date" id="' + id + '" value="' + esc(v) + '" max="' + todayYmd() + '">';
        } else if (f.kind === 'int' || f.kind === 'num') {
            ctl = '<input type="number" id="' + id + '" inputmode="' + (f.kind === 'int' ? 'numeric' : 'decimal') + '" step="' + (f.kind === 'int' ? '1' : 'any') + '" value="' + esc(v) + '">';
        } else {
            ctl = '<input type="text" id="' + id + '" value="' + esc(v) + '"' + (f.max ? ' maxlength="' + f.max + '"' : '') + ' autocomplete="off">';
        }
        return '<div class="fg' + (f.kind === 'long' ? ' wide' : '') + '" data-i="' + i + '"><label for="' + id + '">' + esc(f.label) + '</label>' + ctl + '</div>';
    }
    function edRender() {
        var p = edPerson;
        var h = '<div class="ed-err" id="edNote" hidden></div>' +
            '<div class="ed-who" style="margin-bottom:10px;">' + esc(p.name) + '</div>';
        if (edCanPhoto) {
            h += '<div class="ed-phg">' +
                '<div class="ed-lb">Photo <span class="ed-new" id="epNew" hidden>new</span>' +
                    '<button type="button" class="ed-undo" id="epX" hidden><i class="bi bi-arrow-counterclockwise"></i> Keep old photo</button></div>' +
                '<small class="ed-help">Face camera adds a white background · or choose a JPG, PNG or WEBP (max 10 MB)</small>' +
                '<div class="ed-ph"><span class="ph" id="epPh"></span><div class="ed-pb">' +
                    '<button type="button" class="sc-btn" id="epFace"><i class="bi bi-person-bounding-box"></i> Face camera</button>' +
                    '<label class="sc-btn ghost" for="epFile"><i class="bi bi-image"></i> <span id="epL">Choose photo</span></label>' +
                '</div></div><input type="file" id="epFile" accept="image/*" hidden></div>';
        }
        h += '<div class="ed-sec">Details</div><div class="ed-grid">' + edFields.map(edFieldHtml).join('') + '</div>';
        $('edBody').innerHTML = h;
        if (edCanPhoto) {
            epPaint();
            $('epFace').onclick = function () { openFace(function (blob) { epSet(blob); }); };
            $('epFile').onchange = function () {
                var f = this.files && this.files[0]; this.value = '';
                if (!f) return;
                if (!/^image\//.test(f.type)) { edNote('Please choose a photo (JPG, PNG or WEBP).'); return; }
                if (f.size > 10 * 1024 * 1024) { edNote('The photo is too large (max 10 MB).'); return; }
                shrinkPhoto(f).then(epSet);
            };
            $('epX').onclick = function () { epClear(); epPaint(); };
        }
    }
    function epClear() { if (epPhotoUrl) URL.revokeObjectURL(epPhotoUrl); epPhoto = null; epPhotoUrl = ''; }
    function epSet(blob) { epClear(); epPhoto = blob; epPhotoUrl = URL.createObjectURL(blob); epPaint(); edNote(''); }
    function epPaint() {
        if (!$('epPh')) return;
        $('epPh').innerHTML = epPhotoUrl ? '<img src="' + epPhotoUrl + '" alt="">' : photoImg(edPerson.photos, edPerson.photoAlt);
        $('epNew').hidden = !epPhoto; $('epX').hidden = !epPhoto;
        $('epL').textContent = (epPhoto || (edPerson.photos && edPerson.photos.length)) ? 'Choose other photo' : 'Choose photo';
    }
    // Changed fields get a yellow border while you edit
    $('edBody').addEventListener('input', function (e) { edMark(e.target); });
    $('edBody').addEventListener('change', function (e) { edMark(e.target); });
    function edMark(el) {
        var g = el && el.closest && el.closest('.fg[data-i]'); if (!g) return;
        var f = edFields[+g.dataset.i];
        g.classList.toggle('chg', String(el.value).trim() !== String(f.value == null ? '' : f.value).trim());
    }
    function edShown(f, v) {   // value as the person sees it (option text for lists)
        if (v === '') return '(empty)';
        if (f.opts) { for (var k = 0; k < f.opts.length; k++) if (String(f.opts[k][0]) === v) return f.opts[k][1]; }
        return v;
    }
    function edCollect() {
        return edFields.map(function (f, i) {
            var el = $('ef' + i); if (!el) return null;
            var nv = String(el.value).trim(), ov = String(f.value == null ? '' : f.value).trim();
            return nv !== ov ? { f: f, nv: nv, ov: ov } : null;
        }).filter(Boolean);
    }
    function edDirty() { return !!epPhoto || edCollect().length > 0; }
    function edBackToList() {
        if (edDirty() && !window.confirm('Leave without saving your changes?')) return;
        epClear();
        $('edForm').hidden = true; $('edFind').hidden = false;
    }
    $('edBack').addEventListener('click', edBackToList);

    // ── Update: list the changes and ask first ──
    function closeEdConfirm() { $('edConfirm').classList.remove('open'); if ($('edPw')) $('edPw').value = ''; }
    function edPwError(m) {
        var b = $('edConfirmYes');
        b.disabled = false; b.innerHTML = '<i class="bi bi-check-lg"></i> Yes, update';
        $('edPwErr').textContent = m; $('edPwErr').hidden = false;
        $('edPw').classList.add('bad'); $('edPw').value = ''; $('edPw').focus();
    }
    $('edPw').addEventListener('input', function () { this.classList.remove('bad'); $('edPwErr').hidden = true; });
    $('edPw').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('edConfirmYes').click(); } });
    document.querySelectorAll('[data-close-edconfirm]').forEach(function (b) { b.addEventListener('click', closeEdConfirm); });
    $('edConfirm').addEventListener('click', function (e) { if (e.target === this) closeEdConfirm(); });
    $('edUpdate').addEventListener('click', function () {
        edNote('');
        edChanges = edCollect();
        // quick checks before asking
        for (var k = 0; k < edChanges.length; k++) {
            var c = edChanges[k];
            if (c.f.kind === 'date' && c.nv && c.nv > todayYmd()) { edNote(c.f.label + ': the date cannot be in the future.'); return; }
        }
        if (!edChanges.length && !epPhoto) { edNote('No changes — the record is already up to date.', true); return; }
        $('edConfirmBody').innerHTML = '<div style="margin-bottom:8px;"><b>' + esc(edPerson.name) + '</b> — ' +
            (edChanges.length + (epPhoto ? 1 : 0)) + ' change' + (edChanges.length + (epPhoto ? 1 : 0) === 1 ? '' : 's') + ':</div><ul class="ed-chg">' +
            edChanges.map(function (c) {
                return '<li><b>' + esc(c.f.label) + '</b><s>' + esc(edShown(c.f, c.ov)) + '</s> → <em>' + esc(edShown(c.f, c.nv)) + '</em></li>';
            }).join('') + (epPhoto ? '<li><b>Photo</b><em>New photo</em></li>' : '') + '</ul>';
        $('edConfirmYes').disabled = false;
        $('edConfirmYes').innerHTML = '<i class="bi bi-check-lg"></i> Yes, update';
        $('edPw').value = ''; $('edPw').classList.remove('bad'); $('edPwErr').hidden = true;
        $('edConfirm').classList.add('open');
        setTimeout(function () { $('edPw').focus(); }, 60);
    });
    function postForm(url, fd) {
        return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(readJson);
    }
    $('edConfirmYes').addEventListener('click', function () {
        var btn = this, pid = edPid, pw = $('edPw').value;
        if (btn.disabled) return;
        if (!pw) { edPwError('Type the admin password first.'); return; }
        btn.disabled = true; btn.innerHTML = '<span class="sc-spin"></span>';
        var payload = {}; edChanges.forEach(function (c) { payload[c.f.col] = c.nv; });
        var saved = [], pwFail = false;
        // The password is always checked first (also when only the photo changed)
        var fd0 = new FormData(); fd0.append('pid', pid); fd0.append('f', JSON.stringify(payload)); fd0.append('pw', pw);
        fetch('?saveall=1', { method: 'POST', body: fd0, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (resp) { return resp.json().catch(function () { throw Object.assign(new Error('The server sent an unexpected reply.'), { bad: true }); }); })
            .then(function (r) {
                if (r.pw) { pwFail = true; throw Object.assign(new Error(r.msg || 'Wrong admin password.'), { bad: true }); }
                if (!r.ok) throw Object.assign(new Error(r.msg || 'Could not save.'), { bad: true });
                saved = saved.concat(r.changed || []);
            })
        .then(function () {
            if (!epPhoto) return;
            var fd = new FormData(); fd.append('pid', pid); fd.append('image', epPhoto, 'photo.jpg'); fd.append('pw', pw);
            return postForm('?save=1', fd).then(function (r) {
                if (!r.ok) throw Object.assign(new Error('Details saved, but the photo was not: ' + (r.msg || 'please try again.')), { bad: true });
                saved.push('Photo');
            });
        }).then(function () {
            closeEdConfirm();
            edLoad(pid, saved.length ? 'Saved: ' + saved.join(', ') + '.' : 'No changes.');
            var q = $('edQ').value.trim(); if (isName(q)) edFind(q);   // list shows the new name / photo
        }).catch(function (err) {
            if (pwFail) { edPwError(err.message); return; }
            closeEdConfirm();
            edNote(err && err.bad ? err.message : 'Could not reach the server. Please try again.');
            if (saved.length) edLoad(pid, 'Saved: ' + saved.join(', ') + '. ' + (err && err.message ? err.message : ''));
        });
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeEdConfirm(); });

    // Sign out (top bar) → confirm first
    $('scOut').addEventListener('click', function (e) { e.stopPropagation(); $('scOutDlg').classList.add('open'); });
    document.querySelectorAll('[data-close-out]').forEach(function (b) { b.addEventListener('click', function () { $('scOutDlg').classList.remove('open'); }); });
    $('scOutDlg').addEventListener('click', function (e) { if (e.target === this) this.classList.remove('open'); });

    // Search (top bar) → the search / type-code pop-up
    $('dbSearch').addEventListener('click', function (e) { e.stopPropagation(); openManual(); });

    // Opens on the dashboard; #scan opens the camera straight away
    if (location.hash === '#scan') goScan(); else { setNav(); loadDash(false); }
})();