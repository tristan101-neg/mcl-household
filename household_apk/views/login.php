<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* Sign-in page. Needs $notice and $asset from index.php. */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f11616">
<meta name="mobile-web-app-capable" content="yes">
<meta name="format-detection" content="telephone=no">
<title>MCL Cares — Household</title>
<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $asset('assets/login.css') ?>">
</head>
<body>
<div class="app">
    <div class="app-top">
        <img src="/assets/logo/mcl-cares-lg.png" alt="MCL Cares">
        <h1>Eastern Samar Household</h1>
        <p>Household app</p>
    </div>

    <form class="card" id="apkLogin" novalidate autocomplete="on">
        <div class="card-h"><i class="bi bi-box-arrow-in-right"></i> Sign in</div>
        <div class="card-b">
            <div class="note<?= isset($_GET['expired']) ? ' bad' : '' ?>" id="note"<?= $notice === '' ? ' hidden' : '' ?>>
                <i class="bi bi-info-circle-fill"></i><span id="noteText"><?= htmlspecialchars($notice) ?></span>
            </div>

            <div class="fg" id="fgUser">
                <label for="username">Username</label>
                <div class="fw"><input type="text" id="username" name="username" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="next" required></div>
                <p class="msg"></p>
            </div>
            <div class="fg" id="fgPass">
                <label for="password">Password</label>
                <div class="fw">
                    <input type="password" id="password" name="password" autocomplete="current-password" enterkeyhint="go" required>
                    <button type="button" class="eye" id="eye" aria-label="Show password"><i class="bi bi-eye"></i></button>
                </div>
                <p class="msg"></p>
            </div>
            <label class="chk"><input type="checkbox" id="remember" checked> Remember my username on this phone</label>
        </div>
        <div class="card-f">
            <button type="submit" class="btn" id="btnLogin"><i class="bi bi-box-arrow-in-right"></i> Sign in</button>
        </div>
    </form>

    <div class="foot">© MCL Cares · Borongan City, Eastern Samar</div>
</div>

<div class="offline" id="offline"><i class="bi bi-wifi-off"></i> No internet connection</div>
<script>window.APK = <?= json_encode(['home' => APK_HOME]) ?>;</script>
<script src="<?= $asset('assets/login.js') ?>"></script>
</body>
</html>
