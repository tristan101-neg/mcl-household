<?php
// records.php — public gallery of all community records.

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Posts come from Website Content (backend/pages/website_content.php): every visible post, in the same order.
// If the database can't be reached, the built-in posts in includes/site_content.php are shown.
require_once __DIR__ . '/includes/site_content.php';
$pdo = null;
try {
    require_once __DIR__ . '/includes/config.php';
    $pdo = getDB();
} catch (Throwable $ex) { error_log('records.php: ' . $ex->getMessage()); }
$items = siteHighlights($pdo);

$perPage = 12;
$page    = max(1, (int)($_GET['page'] ?? 1));
$total   = count($items);
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min($page, $pages);
$slice   = array_slice($items, ($page - 1) * $perPage, $perPage);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>All Records — Eastern Samar Household</title>
<link rel="icon" type="image/png" href="assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=EB+Garamond:wght@400;500&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
:root { --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --dark:#1e1e1e; --navy:#0c1a55;
        --display:'Anton','Arial Narrow',Impact,sans-serif; --serif:'EB Garamond',Georgia,serif; --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; }
html { scroll-behavior:smooth; }
body { background:#fff; color:var(--ink); font-family:var(--font); font-size:.92rem; line-height:1.6; -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }

/* Top bar + sub-bar */
.topbar { background:#f11616; color:#fff; position:sticky; top:0; z-index:100; }
.topbar .wrap, .subbar .wrap { display:flex; align-items:center; gap:24px; }
.topbar .wrap { height:56px; }
.topbar a.nl, .subbar a { color:#fff; text-decoration:none; font-size:.85rem; }
.topbar a.nl:hover, .subbar a:hover { text-decoration:underline; }
.subbar { background:#2c3338; border-top:1px solid #3c434a; }
.subbar .wrap { height:48px; }
.nav-brand { display:inline-flex; align-items:center; gap:10px; font-family:var(--display); font-size:1.5rem; text-transform:uppercase; color:#fff; text-decoration:none; white-space:nowrap; }
.nav-brand img { height:36px; width:auto; display:block; filter: drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff); }
.nav-sp { flex:1; }
.btn { display:inline-flex; align-items:center; gap:8px; font:600 .85rem var(--font); padding:10px 22px; border:1px solid var(--blue); background:var(--blue); color:#fff; text-decoration:none; border-radius:2px; transition:background .15s,color .15s; }
.btn:hover { background:var(--ink); border-color:var(--ink); color:#fff; }
.btn.alt { background:#fff; color:var(--blue); }
.btn.alt:hover { background:var(--blue); color:#fff; border-color:var(--blue); }
.btn.sm { padding:8px 16px; }

/* Title */
.title-block { padding:44px 0 28px; }
.crumb { font-size:.82rem; margin-bottom:10px; }
.title-block h1 { font-family:var(--serif); font-weight:400; font-size:2.6rem; line-height:1.1; }
.title-block p { margin-top:10px; color:var(--muted); }

/* Records grid */
.grid { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; padding-bottom:36px; }
.rec { border:1px solid var(--line); padding:10px; background:#fff; margin:0; }
.rec img { display:block; width:100%; height:300px; min-height:300px; object-fit:cover; object-position:center top; background:#f1f1f1; filter:grayscale(.6); transition:filter .3s; }
.rec:hover img { filter:none; }
.empty { padding:48px 0; color:var(--muted); }

/* Highlight cards (clickable -> Facebook post) */
.rec.news { display:flex; flex-direction:column; color:inherit; text-decoration:none; transition:border-color .15s; }
.rec.news img { height:220px; min-height:220px; }
.rec.news strong { display:block; margin-top:10px; font-size:.9rem; line-height:1.3; }
.rec.news p { margin-top:6px; font-size:.78rem; color:var(--muted); display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.rec.news .more { display:block; margin-top:auto; padding-top:8px; padding-right:12px; text-align:right; font-size:1.1rem; color:var(--blue); transition:transform .15s; }
.rec.news:hover .more { transform:translateX(4px); }
a.rec.news:hover { border-color:var(--blue); }

.pager { display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--line); padding:18px 0 56px; font-size:.85rem; }
.pager .off { visibility:hidden; }


/* Footer (same as index.php) */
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

@media (max-width:991px) { .subbar, .nav-l { display:none; } .grid { grid-template-columns:repeat(2,1fr); } .rec img { height:240px; min-height:240px; } .rec.news img { height:220px; min-height:220px; } }
@media (max-width:575px) { .grid { grid-template-columns:1fr; } .title-block h1 { font-size:2rem; } }
@media (max-width:767px) {
    .page-footer { padding: 40px 20px 0; }
    .footer-top { flex-direction: column; gap: 36px; padding-bottom: 36px; }
    .footer-map-bg { width: 280px; height: 280px; right: -60px; opacity: .1; }
    .footer-bottom { margin: 0 -20px; padding: 20px; flex-direction: column; text-align: center; }
}
.topbar .btn:hover { background:#fff; color:var(--blue); border-color:var(--blue); }
</style>
</head>
<body>

<header class="topbar">
    <div class="wrap">
        <a href="index.php" class="nav-brand">
            <img src="assets/logo/mcl-cares-lg.png" alt="MCL logo">
            MCL Cares
        </a>
        <span class="nav-sp"></span>
        <a href="index.php?login=1" class="btn sm">Get Started</a>
    </div>
    <div class="subbar">
        <div class="wrap">
            <a href="index.php">Household</a>
            <span class="nav-sp"></span>
            <a href="records.php">Track Record</a>
            <a href="services.php">Services</a>
            <a href="index.php#contact">Contact</a>
            <a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4Ps</a>
        </div>
    </div>
</header>

<main class="wrap">
    <div class="title-block">
        <h1>All records</h1>
        <p><?= $e($total) ?> record<?= $total === 1 ? '' : 's' ?> from the community.</p>
    </div>

    <?php if (!$slice): ?>
        <p class="empty">No records yet.</p>
    <?php else: ?>
    <div class="grid">
        <?php foreach ($slice as $item): ?>
            <?php $link = trim((string)$item['link_url']); $img = ltrim((string)$item['image_path'], '/'); ?>
            <?php if ($link !== ''): ?><a class="rec news" href="<?= $e($link) ?>" target="_blank" rel="noopener"><?php else: ?><div class="rec news"><?php endif; ?>
                <?php if ($img !== ''): ?><img src="<?= $e($img) ?>" alt="<?= $e($item['title']) ?>" loading="lazy"><?php endif; ?>
                <strong><?= $e($item['title']) ?></strong>
                <p><?= $e($item['description']) ?></p>
                <?php if ($link !== ''): ?><span class="more"><i class="bi bi-arrow-right"></i></span></a><?php else: ?></div><?php endif; ?>
        <?php endforeach; ?>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Pages">
        <a class="<?= $page > 1 ? '' : 'off' ?>" href="records.php?page=<?= max(1, $page - 1) ?>">&larr; Previous</a>
        <span>Page <?= $page ?> of <?= $pages ?></span>
        <a class="<?= $page < $pages ? '' : 'off' ?>" href="records.php?page=<?= min($pages, $page + 1) ?>">Next &rarr;</a>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
</main>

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

</body>
</html>