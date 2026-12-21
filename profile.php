<?php
// profile.php — Profile of Cong. Marcelino "Nonoy" Libanan

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$facts = [
    ['Position',  'House Minority Leader'],
    ['Partylist', '4Ps'],
    ['Born',      'September 20, 1963'],
    ['Hometown',  'Taft, Eastern Samar'],
    ['Office',    'Borongan City'],
    ['Spouse',    'Elda Ellado Libanan'],
];

$stats = [
    ['Authored',    166, 100],
    ['Projects',    120, 72],
    ['Co-authored', 60,  36],
    ['Laws',        20,  12],
    ['Accomplish.', 19,  11],
    ['Awards',      11,  7],
];

$values = [
    ['bi-shield-check', 'Integrity Champion'],
    ['bi-bank',         'Governance Advocate'],
    ['bi-award',        'Public Service Exemplar'],
    ['bi-hammer',       'Justice Defender'],
    ['bi-journal-text', 'Legislative Leader'],
    ['bi-people',       'Community Empowerment Advocate'],
];

$education = [
    ['Primary',   'Taft Elementary School, Taft, Eastern Samar — consistent Honor Student.'],
    ['Secondary', 'Seminario de Jesus Nazareno, Borongan, Eastern Samar — graduated as gold medalist.'],
    ['College',   'B.S. Medical Technology and Bachelor of Laws, Divine Word University, Tacloban City — Leyte-Samar Diocesan Scholar and 100% academic scholar.'],
    ['Bar',       'Passed the Philippine Bar in 1988.'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household</title>
<link rel="icon" type="image/png" href="assets/logo/mcl-cares-lg.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=EB+Garamond:wght@400;500&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
:root { --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
        --display:'Anton','Arial Narrow',Impact,sans-serif; --serif:'EB Garamond',Georgia,serif; --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; }
html { scroll-behavior:smooth; scroll-padding-top:70px; }
body { background:#fff; color:var(--ink); font-family:var(--font); font-size:.92rem; line-height:1.6; -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }
h2.sec { font-size:1.35rem; font-weight:600; margin:0 0 16px; line-height:1.2; }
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
.btn.sm { padding:8px 16px; }

/* Title */
.title-block { padding:44px 0 28px; }
.crumb { font-size:.82rem; margin-bottom:10px; }
.title-block h1 { font-family:var(--serif); font-weight:400; font-size:2.6rem; line-height:1.1; }
.title-block p { margin-top:10px; color:var(--muted); }

/* Two-column body */
.cols { display:grid; grid-template-columns:1fr 340px; gap:56px; padding-bottom:64px; }
.block { margin-bottom:40px; }
.about-text { color:#3d3c39; margin-bottom:14px; line-height:1.75; }
.about-text strong { color:var(--ink); font-weight:600; }

.box-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:12px; }
.box-grid div { display:flex; align-items:center; gap:10px; padding:14px 16px; border:1px solid var(--line); background:#fff; font-size:.85rem; font-weight:500; line-height:1.3; }
.box-grid div i { color:var(--blue); font-size:1.2rem; flex:none; }

.edu { list-style:none; border-top:1px solid var(--line); }
.edu li { display:grid; grid-template-columns:110px 1fr; gap:16px; padding:14px 0; border-bottom:1px solid var(--line); font-size:.88rem; }
.edu li strong { font-weight:600; }
.edu li span { color:#3d3c39; }

/* Sidebar */
.side .box { margin-bottom:36px; }
.side h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; }
.portrait { border:1px solid var(--line); padding:10px; margin-bottom:36px; }
.portrait img { display:block; width:100%; height:auto; max-height:420px; object-fit:cover; object-position:center top; }
.portrait figcaption { margin-top:8px; font-size:.78rem; color:var(--muted); }
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:10px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); }
.meta td:last-child { text-align:right; }
.bars .row { display:grid; grid-template-columns:86px 1fr 34px; gap:10px; align-items:center; font-size:.78rem; padding:4px 0; }
.bars .row i { display:block; height:16px; background:var(--panel); }
.bars .row i b { display:block; height:100%; background:#e26f56; }
.bars .row span { color:var(--blue); }
.bars .row span:last-child { text-align:right; }

/* Footer */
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
.topbar .btn:hover { background:#1a23c9; border-color:#1a23c9; color:#fff; }

@media (max-width:991px) { .subbar, .nav-l { display:none; } .cols { grid-template-columns:1fr; gap:36px; } .side { order:-1; } }
@media (max-width:575px) { .title-block h1 { font-size:2rem; } .edu li { grid-template-columns:1fr; gap:2px; } }
@media (max-width:767px) {
    .page-footer { padding: 40px 20px 0; }
    .footer-top { flex-direction: column; gap: 36px; padding-bottom: 36px; }
    .footer-map-bg { width: 280px; height: 280px; right: -60px; opacity: .1; }
    .footer-bottom { margin: 0 -20px; padding: 20px; flex-direction: column; text-align: center; }
}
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
            <a href="index.php#trackRecord">Track Record</a>
            <a href="index.php#services">Services</a>
            <a href="index.php#contact">Contact</a>
            <a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4Ps</a>
        </div>
    </div>
</header>

<main class="wrap">
    <div class="title-block">
        <h1>Cong. Marcelino "Nonoy" Libanan</h1>
        <p>House Minority Leader &amp; 4Ps Partylist Representative</p>
    </div>

    <div class="cols">
        <!-- ===== LEFT COLUMN ===== -->
        <div>
            <div class="block" id="about">
                <h2 class="sec">About</h2>
                <p class="about-text"><strong>Honorable Marcelino C. Libanan</strong>, House Minority Leader and 4Ps Partylist Representative, is a stalwart defender of good governance. His national prominence was cemented during his tenure as Commissioner of the Bureau of Immigration from 2007 to 2010. During this period, he bravely confronted and reformed the syndicates that dominated the Bureau, leading to the agency ranking <strong>No. 3 among 100 government agencies</strong> in Integrity Development Action Compliance in 2008, as recognized by the Presidential Anti-Graft Commission's Anti-Corruption Campaign.</p>
                <p class="about-text">Commissioner Marcelino Chicano Libanan, or <strong>"Nonoy"</strong> as he is fondly called, was born on September 20, 1963 to Atty. Camilo C. Libanan and Pacita C. Libanan. He is married to Elda Ellado Libanan, a teacher by profession, and are blessed with five children: Eloisa Salvacion, Sol Angelie, Stella Maris, Marian June, and Brad.</p>
            </div>

            <div class="block" id="education">
                <h2 class="sec">Education</h2>
                <ul class="edu">
                    <?php foreach ($education as $row): ?>
                    <li><strong><?= $e($row[0]) ?></strong><span><?= $e($row[1]) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <div class="block" id="honors">
                <h2 class="sec">Honors &amp; Awards</h2>
                <p class="about-text">Various honors and awards were bestowed upon the Commissioner throughout his life in public service — including the <strong>Emeritus Congressional Hall of Fame of 2005 Awardee</strong> and <strong>Most Outstanding Congressman</strong> for four consecutive years from 2001 to 2004, among many others.</p>
            </div>

            <div class="block" id="values">
                <h2 class="sec">Core Values</h2>
                <div class="box-grid">
                    <?php foreach ($values as $v): ?>
                    <div><i class="bi <?= $e($v[0]) ?>"></i><?= $e($v[1]) ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- ===== SIDEBAR ===== -->
        <aside class="side">
            <figure class="portrait">
                <img src="assets/img/cong_noy.png" alt="Cong. Marcelino Nonoy Libanan">
                <figcaption>Cong. Marcelino "Nonoy" Libanan</figcaption>
            </figure>

            <div class="box">
                <h3>Quick Facts</h3>
                <table class="meta">
                    <?php foreach ($facts as $f): ?>
                    <tr><td><?= $e($f[0]) ?></td><td><?= $e($f[1]) ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>

            <div class="box" id="trackRecord">
                <h3>Legislative Track Record</h3>
                <div class="bars">
                    <?php foreach ($stats as $s): ?>
                    <div class="row"><span><?= $e($s[0]) ?></span><i><b style="width:<?= (int)$s[2] ?>%"></b></i><span><?= $e($s[1]) ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="box">
                <h3>Follow</h3>
                <p><a href="https://www.facebook.com/NonoyLibanan" target="_blank" rel="noopener">Facebook</a><br>
                   <a href="https://www.youtube.com/@4pspartylist889" target="_blank" rel="noopener">YouTube</a><br>
                   <a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4Ps Partylist</a></p>
            </div>
        </aside>
    </div>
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