<?php
// records.php — public gallery of all community records.

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Finds assets/lip/img-N.* so the file extension doesn't matter (.jpg/.png/.webp)
$imgFor = function ($n) {
    $f = glob(__DIR__ . "/assets/lip/img-$n.*");
    return $f ? 'assets/lip/' . basename($f[0]) : '';
};

// 1) Highlights (same as index.php): [title, description, facebook link]
//    Order matches assets/lip/img-1 ... img-6. Click a card -> opens the Facebook post.
$highlights = [
  ['Conversion of Eastern Samar Provincial Hospital (ESPH) to tertiary hospital',
   'Matagumpay na naaprubahan ng Committee on Health sa Kongreso ang ating panukalang batas na naglalayong gawing isang tertiary hospital ang Eastern Samar Provincial Hospital (ESPH) at tatawaging Eastern Samar Training and Regional Medical Center.',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid0J43eqvgDL5EK9ogJC79jgJn9N6taxkkDUMwuiMAvKPtXZaoBwBAZAGMYFACGSzdel'],
  ['Scholarship Grant sa ilalim ng SMART grant program ng CHED',
   'Nais kong batiin at pasalamatan si Shyla Karylie Cabrera sa kanyang obra na ibinigay sa akin, isang 3rd-year Political Science student sa Eastern Samar State University.',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid034DMHj7DUnqgTotkrMx1fLyaC5DWZgJy58388rzkeNziDgDojv1wcugjJfP7wPM2Fl'],
  ['Maslog, Eastern Samar Medical Outreach',
   'Katuwang and 1Life, DOH, at ang LGU Maslog, sa ika-9 na araw, dumayo tayo sa bayan ng Maslog, 352 po na ating mga kababayan doon ang nabigyan ng libreng serbisyo medical.',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid0mzPyWugMYorVyvzsYSUFjKPJzPMbb6Es7MC9VfNDjMAepM9CCiBzBtiue929ngUxl'],
  ['Balangkayan, Eastern Samar construction of seawall',
   'Pinangunahan natin ang ginawang Groundbreaking Ceremony sa bayan ng Balangkayan, Eastern Samar para sa construction of seawall na may habang 356.317 meters at nagkakahalaga ng ₱50-Million.',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid0Z3goZ1Gfn4HqyVqsscyF1P4aWdGPQrf9Mq12KhzctjczxLPhEDvD7yYkL6YoiUvHl'],
  ['Pagbibigay Pugay sa mga Atletang Estehanon',
   'Binigyang pugay natin ang ating mga kampeon sa EVRAA 2024, ang team ng Kidlat Este Football (Secondary Boys) at Futsal (Secondary Girls) na parehong nagmula sa Taft National Highschool. Nag host tayo ng lunch sa kanila at binigyan ng Certificate of Appreciation bilang pagkilala sa kanilang pagpupunyagi. Saludo ako sa inyong lahat!',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid02JaJAQqqd4P99v5GM8K7uCaqMqAtVt24r7C44iQrMQbCYochkL4VQ66Ny4EYYorBnl'],
  ['Tulong Pinansyal 1300+ na mga Benepisyaryo sa Bayan ng Oras',
   'Katuwang ang Department of Social Welfare and Development (DSWD), matagumpay po nating naipamahagi ang tulong pinansyal para sa mahigit 1300 na mga benepisyaryo sa bayan ng Oras, Eastern Samar. Ang bawat isa ay nakatanggap ng ₱3,000 halaga ng ayuda na pinondohan ng ating tanggapan.',
   'https://www.facebook.com/NonoyLibanan/posts/pfbid0fGqxVEBMty2DERz42ouTCG5NC2XtDs18yTKq6juCbMs4h3961mbGK1DYUcZcE7SKl'],
];

// Highlights only
$items = [];
foreach ($highlights as $i => $h) { $items[] = ['news', [$imgFor($i + 1), $h[0], $h[1], $h[2]]]; }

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
a.rec.news { display:flex; flex-direction:column; color:inherit; text-decoration:none; transition:border-color .15s; }
.rec.news img { height:220px; min-height:220px; }
.rec.news strong { display:block; margin-top:10px; font-size:.9rem; line-height:1.3; }
.rec.news p { margin-top:6px; font-size:.78rem; color:var(--muted); display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.rec.news .more { display:block; margin-top:auto; padding-top:8px; padding-right:12px; text-align:right; font-size:1.1rem; color:var(--blue); transition:transform .15s; }
.rec.news:hover .more { transform:translateX(4px); }
.rec.news:hover { border-color:var(--blue); }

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
            <?php $n = $item[1]; ?>
            <a class="rec news" href="<?= $e($n[3]) ?>" target="_blank" rel="noopener">
                <img src="<?= $e($n[0]) ?>" alt="<?= $e($n[1]) ?>" loading="lazy">
                <strong><?= $e($n[1]) ?></strong>
                <p><?= $e($n[2]) ?></p>
                <span class="more"><i class="bi bi-arrow-right"></i></span>
            </a>
        <?php endforeach; ?>
    </div>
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