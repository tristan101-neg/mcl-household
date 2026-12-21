<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f11616">
<meta name="mobile-web-app-capable" content="yes">
<title>MCL Cares — QR Scanner</title>
<link rel="icon" type="image/png" href="<?= HH_URL ?>/assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $asset('assets/mcl.css') ?>">
</head>
<body>
<header class="sc-top">
    <img src="<?= HH_URL ?>/assets/logo/mcl-cares-lg.png" alt="MCL Cares">
    <div>
        <div class="t">MCL Cares</div>
        <div class="u"><?= htmlspecialchars($userName) ?></div>
    </div>
    <span class="sp"></span>
    <button type="button" class="sc-ic" id="scTorch" title="Flashlight" hidden><i class="bi bi-lightning-charge"></i></button>
    <button type="button" class="sc-ic" id="scHistoryBtn" title="Recent scans" aria-label="Recent scans"><i class="bi bi-clock-history"></i></button>
    <button type="button" class="sc-ic" id="dbRefresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
</header>

<!-- Bottom navigation -->
<nav class="bnav" id="bnav" aria-label="Main">
    <button type="button" id="dbBtn" data-tab="dash"><i class="bi bi-house-door"></i>Home</button>
    <button type="button" id="dbSearch"><i class="bi bi-search"></i>Search</button>
    <button type="button" id="dbScan" class="scan" data-tab="scan" aria-label="Scan QR"><i class="bi bi-qr-code-scan"></i>Scan</button>
    <button type="button" id="dbEdit"<?= in_array($_SESSION['role'] ?? '', MCL_EDIT_ROLES, true) ? '' : ' style="visibility:hidden" tabindex="-1" aria-hidden="true"' ?>><i class="bi bi-pencil-square"></i>Edit</button>
    <button type="button" id="scOut"><i class="bi bi-box-arrow-right"></i>Sign out</button>
</nav>

<div class="sc-recent" id="scRecent"></div>

<!-- Dashboard -->
<main class="db" id="dbView">
    <div class="db-in">
        <div class="db-tools" id="dbTools">
            <div class="chips" id="dbChips"></div>
            <button type="button" class="fbtn" id="dbFbtn" aria-label="Filter" title="Filter"><i class="bi bi-sliders"></i></button>
        </div>
        <div id="dbMain"><div class="db-load"><div class="sc-spin"></div>Loading…</div></div>
    </div>
</main>

<main class="sc-cam" id="scCam" hidden>
    <div id="reader"></div>
    <div class="sc-aim"><i></i><i></i><i></i><i></i><b></b></div>
    <div class="sc-hint" id="scHint">Point the camera at an MCL Cares QR code</div>

    <div class="sc-tools">
        <button type="button" class="sc-tool" id="scSwitch"><i class="bi bi-arrow-repeat"></i>Switch camera</button>
        <label class="sc-tool" for="scFile"><i class="bi bi-image"></i>From photo</label>
        <button type="button" class="sc-tool" id="scManualBtn"><i class="bi bi-keyboard"></i>Type code</button>
    </div>
    <input type="file" id="scFile" accept="image/*" hidden>

    <div class="sc-msg" id="scMsg" hidden></div>
</main>

<div class="sc-dim" id="scDim"></div>

<?php require __DIR__ . '/dialogs.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="<?= $asset('assets/mcl.js') ?>"></script>
</body>
</html>
