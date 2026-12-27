<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* The app (signed in). Needs $canEdit, $userName and $asset from index.php. */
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
<link rel="stylesheet" href="<?= $asset('assets/app.css') ?>">
</head>
<body>

<header class="top">
    <button type="button" class="back" id="topBack" hidden aria-label="Back"><i class="bi bi-arrow-left"></i></button>
    <img class="logo" id="topLogo" src="/assets/logo/mcl-cares-lg.png" alt="MCL Cares">
    <div class="tt">
        <div class="t" id="topTitle">Household</div>
        <div class="u" id="topSub"><?= htmlspecialchars($userName) ?></div>
    </div>
    <button type="button" class="ic" id="topRefresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
    <button type="button" class="ic" id="topOut" title="Sign out"><i class="bi bi-box-arrow-right"></i></button>
</header>
<div class="offline" id="offline" hidden><i class="bi bi-wifi-off"></i> No internet connection</div>

<nav class="nav" id="nav">
    <a href="#home" data-tab="home"><i class="bi bi-house-door"></i>Home</a>
    <a href="#residents" data-tab="residents"><i class="bi bi-people"></i>Residents</a>
    <a href="/household_scanner/index.php" class="scan" data-tab="scan"><i class="bi bi-qr-code-scan"></i></a>
    <a href="#households" data-tab="households"><i class="bi bi-houses"></i>Households</a>
    <a href="#assistance" data-tab="assistance"><i class="bi bi-gift"></i>Assistance</a>
</nav>

<main class="main"><div class="wrap" id="view"></div></main>
<button type="button" class="fab" id="fab" hidden aria-label="Add"><i class="bi bi-plus-lg"></i></button>

<div class="dim" id="dim"></div>
<section class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="shTitle">
    <div class="sh-h"><div class="t" id="shTitle"></div><button type="button" class="sh-x" id="shX" aria-label="Close">&times;</button></div>
    <div class="sh-b" id="shBody"></div>
    <div class="sh-f" id="shFoot"></div>
</section>
<!-- Face camera -->
<div class="fc" id="fc" hidden role="dialog" aria-modal="true" aria-labelledby="fcT">
    <div class="fc-h">
        <div class="t" id="fcT"><i class="bi bi-person-bounding-box"></i> Face photo</div>
        <button type="button" class="ic" id="fcFlip" title="Switch camera" aria-label="Switch camera"><i class="bi bi-arrow-repeat"></i></button>
        <button type="button" class="ic" id="fcX" title="Close" aria-label="Close"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="fc-b" id="fcB">
        <video id="fcVid" playsinline muted autoplay></video>
        <div class="fc-oval" id="fcOval"></div>
        <canvas class="fc-out" id="fcCan" hidden aria-label="Photo: draw to erase or restore the background"></canvas>
        <div class="fc-ring" id="fcRing"></div>
        <div class="fc-zoom" id="fcZoom" hidden>
            <button type="button" id="fcZoomOut" aria-label="Zoom out" title="Zoom out"><i class="bi bi-zoom-out"></i></button>
            <button type="button" id="fcZoomV" aria-label="Fit to screen" title="Fit to screen">100%</button>
            <button type="button" id="fcZoomIn" aria-label="Zoom in" title="Zoom in"><i class="bi bi-zoom-in"></i></button>
        </div>
        <div class="fc-msg" id="fcMsg" hidden></div>
    </div>
    <div class="fc-f" id="fcLive">
        <div class="fc-hint">Put the face inside the oval · good light · no cap or sunglasses</div>
        <button type="button" class="fc-shot" id="fcShot" aria-label="Take photo"></button>
    </div>
    <div class="fc-f" id="fcRev" hidden>
        <div class="fc-note" id="fcNote" hidden></div>
        <div class="fc-hint2">Draw: <b>Erase</b> paints white, <b>Restore</b> brings it back. Pinch or <i class="bi bi-zoom-in"></i> to zoom · two fingers or <b>Move</b> to pan.</div>
        <div class="fc-tools">
            <button type="button" class="fc-tb on" data-tool="erase"><i class="bi bi-eraser-fill"></i>Erase</button>
            <button type="button" class="fc-tb" data-tool="restore"><i class="bi bi-brush-fill"></i>Restore</button>
            <button type="button" class="fc-tb" data-tool="move"><i class="bi bi-arrows-move"></i>Move</button>
            <label class="fc-size" title="Brush size"><i class="bi bi-circle-fill"></i><input type="range" id="fcSize" min="8" max="140" value="44" aria-label="Brush size"><i class="bi bi-circle-fill"></i></label>
        </div>
        <div class="fc-tools">
            <button type="button" class="fc-tb" id="fcUndo" disabled><i class="bi bi-arrow-counterclockwise"></i>Undo</button>
            <button type="button" class="fc-tb" id="fcRedo" disabled><i class="bi bi-arrow-clockwise"></i>Redo</button>
            <button type="button" class="fc-tb" id="fcAutoBtn" disabled><i class="bi bi-magic"></i>Auto</button>
            <button type="button" class="fc-tb" id="fcOrigBtn"><i class="bi bi-image"></i>Original</button>
        </div>
        <div class="fc-row">
            <button type="button" class="btn dark" id="fcRetake"><i class="bi bi-camera"></i> Retake</button>
            <button type="button" class="btn" id="fcUse"><i class="bi bi-check-lg"></i> Use photo</button>
        </div>
    </div>
</div>

<div class="toast" id="toast" role="status"><i class="bi"></i><span></span></div>
<script>window.APK = <?= json_encode(['canEdit' => $canEdit, 'hasVoters' => defined('VOTER_DB_DSN'), 'userName' => $userName, 'home' => APK_HOME, 'mapKey' => $canEdit ? (string)($_SESSION['map_token'] ?? '') : ''], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= $asset('assets/app.js') ?>"></script>
</body>
</html>
