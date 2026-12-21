/* Household app — sign-in page script */
(function () {
    var $ = function (id) { return document.getElementById(id); };
    var HOME = (window.APK && APK.home) || '/household_apk/';
    var KEY = 'apkUser';

    // Remembered username
    try { var u = localStorage.getItem(KEY); if (u) $('username').value = u; } catch (e) {}
    setTimeout(function () { ($('username').value ? $('password') : $('username')).focus(); }, 300);

    // Show / hide password
    $('eye').addEventListener('click', function () {
        var p = $('password'), show = p.type === 'password';
        p.type = show ? 'text' : 'password';
        this.innerHTML = '<i class="bi bi-eye' + (show ? '-slash' : '') + '"></i>';
        this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
    $('username').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('password').focus(); } });

    function setErr(id, msg) { var g = $(id); g.classList.add('err'); g.querySelector('.msg').textContent = msg; }
    function clearErr() { ['fgUser', 'fgPass'].forEach(function (id) { var g = $(id); g.classList.remove('err'); g.querySelector('.msg').textContent = ''; }); }
    function note(text, bad) { $('note').hidden = !text; $('note').classList.toggle('bad', !!bad); $('noteText').textContent = text || ''; }
    ['username', 'password'].forEach(function (id) { $(id).addEventListener('input', clearErr); });

    var btn = $('btnLogin');
    function idle() { btn.disabled = false; btn.classList.remove('ok'); btn.innerHTML = '<i class="bi bi-box-arrow-in-right"></i> Sign in'; }

    $('apkLogin').addEventListener('submit', function (e) {
        e.preventDefault();
        clearErr(); note('');
        var u = $('username').value.trim(), p = $('password').value;
        var bad = false;
        if (!u) { setErr('fgUser', 'Please enter your username'); bad = true; }
        if (!p.trim()) { setErr('fgPass', 'Please enter your password'); bad = true; }
        if (bad) return;
        if (!navigator.onLine) { note('No internet connection. Connect, then try again.', true); return; }

        btn.disabled = true;
        btn.innerHTML = '<span class="spin" role="status" aria-label="Signing in"></span>';
        $('username').blur(); $('password').blur();

        var fd = new FormData();
        fd.append('username', u);
        fd.append('password', p);
        fetch('/login_process.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                var d;
                try { d = JSON.parse(t.slice(t.indexOf('{'))); } catch (x) { throw x; }
                if (d.success) {
                    try { if ($('remember').checked) localStorage.setItem(KEY, u); else localStorage.removeItem(KEY); } catch (x) {}
                    btn.classList.add('ok');
                    btn.innerHTML = '<i class="bi bi-check-lg"></i> Signed in';
                    if (navigator.vibrate) navigator.vibrate(40);
                    setTimeout(function () { location.replace(HOME); }, 500);
                    return;
                }
                idle();
                if (d.fieldErrors) {
                    if (d.fieldErrors.username && d.fieldErrors.password && d.fieldErrors.username === d.fieldErrors.password) {
                        setErr('fgPass', d.fieldErrors.password); $('fgUser').classList.add('err');
                    } else {
                        if (d.fieldErrors.username) setErr('fgUser', d.fieldErrors.username);
                        if (d.fieldErrors.password) setErr('fgPass', d.fieldErrors.password);
                    }
                    $('password').value = ''; $('password').focus();
                } else {
                    note(d.error || 'Something went wrong. Please try again.', true);
                }
            })
            .catch(function () { idle(); note('Could not reach the server. Check your connection and try again.', true); });
    });

    // No connection bar
    function net() { $('offline').classList.toggle('on', !navigator.onLine); }
    window.addEventListener('online', net); window.addEventListener('offline', net); net();

    // Coming back to the app after it was in the background: if already signed in elsewhere, go on
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && navigator.onLine) {
            fetch(location.pathname + '?check=' + Date.now(), { credentials: 'same-origin', redirect: 'manual' })
                .then(function (r) { if (r.type === 'opaqueredirect') location.replace(HOME); })
                .catch(function () {});
        }
    });
})();
