<?php
// services.php — Social Services page. Open with services.php?s=medicine (see slugs below).

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Poster images: assets/services/img-1.webp ... img-6.webp, in sidebar order.
$posterNo = ['medicine' => 1, 'hospital-bill' => 2, 'laboratory' => 3, 'funeral' => 4, 'dialysis' => 5, 'indigent' => 6];
$posterFor = function ($slug) use ($posterNo) {
    if (!isset($posterNo[$slug])) { return ''; }
    $f = glob(__DIR__ . '/assets/services/img-' . $posterNo[$slug] . '.*');
    return $f ? 'assets/services/' . basename($f[0]) : '';
};

// slug => [menu label, page title, description paragraphs[], requirements intro, requirements[[title, note]]]
// Edit the text below, or add a new service by adding another slug.
$services = [
  'medicine' => [
    'Medical Assistance', 'Medical Assistance',
    [
      'Medical Assistance is a crucial program designed to provide financial aid to individuals and families who face challenges in affording essential medications. The cost of prescription drugs can be prohibitively high, especially for those dealing with chronic illnesses, sudden health issues, or conditions requiring ongoing treatment. This assistance program aims to alleviate the financial burden by covering a portion or, in some cases, the entirety of medication costs, ensuring that individuals can access the drugs they need to maintain their health and manage their conditions effectively without the added worry of financial strain.',
      'Our mission is to ensure that everyone has access to vital medications regardless of their economic circumstances. By offering this assistance, we are dedicated to improving the health and well-being of our community members. Applicants are required to submit specific documentation and complete an application form to be eligible for the program. Through our user-friendly online application system and efficient appointment scheduling, we strive to make the process as smooth and accessible as possible, reducing waiting times and providing timely support to those in need.',
    ],
    'To apply for medical assistance for Medicine, applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',  '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract', '1 Original, 2 xerox;'],
      ['Doctor Prescription (Reseta)',       '1 original, 3 xerox; pirmado han doctor nga pinirma han Medical Certificate ngan kumpleto it iya ngaran ngan license number; dapat mayda mga preso kada medisina.'],
      ['Government-issued ID',               '1 original, 3 xerox kun ano it pirma ha ID pareho daman nga pirma ha mga dokumento'],
      ['Authorization Letter',               '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'hospital-bill' => [
    'Medical Assistance (Hospital Bill)', 'Medical Assistance (Hospital Bill)',
    [
      'Medical Assistance (Hospital Bill) is a vital support program aimed at providing financial relief to individuals and families who are struggling to meet the high costs of hospital care. Hospital expenses can be overwhelming, especially during times of medical emergencies, surgeries, or extended hospital stays. This assistance program is designed to ease the financial burden by covering a portion or, in some cases, the entirety of hospital bills, ensuring that those in need can receive necessary medical treatment without the added stress of financial strain.',
      'Our goal is to ensure that everyone has access to essential healthcare services regardless of their financial situation. By offering this assistance, we are committed to supporting the health and well-being of our community members. Applicants are required to provide specific documents and fill out an application form to qualify for this program. Through our streamlined online application and appointment system, we aim to make the process as efficient and accessible as possible, minimizing wait times and ensuring timely support for those who need it most.',
    ],
    'To apply for medical assistance for hospital bills, applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',        '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract',  '1 Original, 2 xerox;'],
      ['Statement of Account or Unpaid Hospital Bill', '1 original, 2 xerox; kinahanglan updated it hospital bill.'],
      ['Government-issued ID',                     '1 original, 3 xerox kun ano it pirma ha ID pareho daman nga pirma ha mga dokumento'],
      ['Authorization Letter',                     '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'laboratory' => [
    'Medical Assistance (Laboratory)', 'Medical Assistance (Laboratory)',
    [
      'Medical Assistance (Laboratory) offers financial support for individuals who require laboratory tests and diagnostic services but are unable to afford the associated costs. This program aims to cover expenses related to a wide range of laboratory tests, ensuring that individuals can receive accurate diagnoses and appropriate medical treatment without the burden of financial stress.',
      'Our objective is to facilitate access to crucial diagnostic services for everyone, regardless of their financial situation. Applicants are required to provide specific documents and fill out an application form to qualify for this assistance. The online application system is designed to streamline the process, making it easier for applicants to receive the necessary support promptly and efficiently, reducing the need for long waits and repeated office visits.',
    ],
    'To apply for Medical Assistance (Laboratory), applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',       '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract', '1 Original, 2 xerox;'],
      ['Laboratory Request',                      '1 original, 3 xerox; nakasurat it ngaran hit doctor, iya pirma ngan license number.'],
      ['Charge Slip or Quotation',                '1 original, 2 xerox; tikang han hospital/clinic kun diin magpapalaboratory'],
      ['Authorization Letter',                    '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'funeral' => [
    'Funeral / Burial Assistance', 'Funeral / Burial Assistance',
    [
      'Medical Assistance (Laboratory) offers financial support for individuals who require laboratory tests and diagnostic services but are unable to afford the associated costs. This program aims to cover expenses related to a wide range of laboratory tests, ensuring that individuals can receive accurate diagnoses and appropriate medical treatment without the burden of financial stress.',
      'Our objective is to facilitate access to crucial diagnostic services for everyone, regardless of their financial situation. Applicants are required to provide specific documents and fill out an application form to qualify for this assistance. The online application system is designed to streamline the process, making it easier for applicants to receive the necessary support promptly and efficiently, reducing the need for long waits and repeated office visits.',
    ],
    'To apply for Medical Assistance (Laboratory), applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',       '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract', '1 Original, 2 xerox;'],
      ['Laboratory Request',                      '1 original, 3 xerox; nakasurat it ngaran hit doctor, iya pirma ngan license number.'],
      ['Charge Slip or Quotation',                '1 original, 2 xerox; tikang han hospital/clinic kun diin magpapalaboratory'],
      ['Authorization Letter',                    '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'dialysis' => [
    'Medical Assistance (Dialysis, Chemotherapy & Physical Therapy)', 'Medical Assistance (Dialysis, Chemotherapy & Physical Therapy)',
    [
      'Medical Assistance (Dialysis, Chemotherapy & Physical Therapy) provides essential financial support to individuals who require therapeutic treatments but are unable to afford the associated costs. This program aims to cover expenses related to various forms of therapy, including physical, occupational, Dialysis, and Chemotherapy. By alleviating the financial burden, we ensure that everyone has access to the therapeutic care they need to improve their health and quality of life.',
      'Our program is dedicated to promoting overall well-being by ensuring access to necessary therapeutic services. Applicants are required to provide specific documents and fill out an application form to qualify for this assistance. We offer a streamlined online application process to facilitate easy access to support, reducing the need for long waits and multiple office visits, and ensuring that those in need receive timely and effective assistance.',
    ],
    'To apply for Medical Assistance (Dialysis, Chemotherapy & Physical Therapy), applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',       '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract', '1 Original, 2 xerox;'],
      ['Treatment Protocol or Cost Estimate',     '1 original, 3 xerox; tikang ha hospital/clinic kun diin magpapatambal; pirmado hit doctor or authorized official han hospital o clinic.'],
      ['Government-issued ID',                    '1 original, 3 xerox kun ano it pirma ha ID pareho daman nga pirma ha mga dokumento'],
      ['Authorization Letter',                    '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'indigent' => [
    'Medical Assistance To Indigent & Financial Incapacitated Patients', 'Medical Assistance To Indigent & Financial Incapacitated Patients',
    [
      'Medical Assistance is a crucial program designed to provide financial aid to individuals and families who face challenges in affording essential medications. The cost of prescription drugs can be prohibitively high, especially for those dealing with chronic illnesses, sudden health issues, or conditions requiring ongoing treatment. This assistance program aims to alleviate the financial burden by covering a portion or, in some cases, the entirety of medication costs, ensuring that individuals can access the drugs they need to maintain their health and manage their conditions effectively without the added worry of financial strain.',
      'Our mission is to ensure that everyone has access to vital medications regardless of their economic circumstances. By offering this assistance, we are dedicated to improving the health and well-being of our community members. Applicants are required to submit specific documentation and complete an application form to be eligible for the program. Through our user-friendly online application system and efficient appointment scheduling, we strive to make the process as smooth and accessible as possible, reducing waiting times and providing timely support to those in need.',
    ],
    'To apply for medical assistance for Medicine, applicants need to provide specific documents to ensure a smooth and efficient processing. Please prepare the following:',
    [
      ['Barangay Certificate of Indigency',  '1 Original, 2 xerox, naka-ngaran han Authorized Representative nga magpro-proseso.'],
      ['Medical Certificate or Medical Abstract', '1 Original, 2 xerox;'],
      ['Doctor Prescription (Reseta)',       '1 original, 3 xerox; pirmado han doctor nga pinirma han Medical Certificate ngan kumpleto it iya ngaran ngan license number; dapat mayda mga preso kada medisina.'],
      ['Government-issued ID',               '1 original, 3 xerox kun ano it pirma ha ID pareho daman nga pirma ha mga dokumento'],
      ['Authorization Letter',               '2 original, 1 xerox; pirmado hit beneficiary (an pasiente).'],
    ],
  ],
  'student' => ['Student Assistance (TUPAD)', 'Student Assistance (TUPAD)',
    ['Assistance for students under the TUPAD program.'], '', []],
  'cash' => ['Cash Assistance (AICS/AKAP)', 'Cash Assistance (AICS/AKAP)',
    ['Cash assistance for individuals in crisis situations under the AICS and AKAP programs.'], '', []],
];

// Sidebar menu order (slugs not listed here still work by URL, but are hidden from the menu)
$menuKeys = ['medicine', 'hospital-bill', 'laboratory', 'funeral', 'dialysis', 'indigent'];

$slug = $_GET['s'] ?? 'medicine';
if (!isset($services[$slug])) { $slug = 'medicine'; }
[$menu, $title, $paras, $reqIntro, $reqs] = $services[$slug];
$poster = $posterFor($slug);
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
:root { --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --svc:#0071dc; --dark:#1e1e1e; --navy:#0c1a55; --panel:#f3f3f3;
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
.btn.sm { padding:8px 16px; }

/* Heading */
.head { text-align:left; padding:48px 0 36px; }
.head small { display:block; font-size:.68rem; font-weight:600; letter-spacing:.14em; text-transform:uppercase; color:var(--svc); margin-bottom:6px; }
.head h1 { font-size:1.9rem; font-weight:700; color:var(--navy); line-height:1.25; }

/* Layout */
.layout { display:grid; grid-template-columns:225px 1fr; gap:36px; padding-bottom:64px; }
.side h2 { font-size:1.15rem; font-weight:700; color:var(--navy); border-left:3px solid var(--svc); padding-left:12px; margin-bottom:22px; line-height:1.2; }
.menu { list-style:none; display:grid; gap:6px; margin-bottom:34px; }
.menu a { display:block; padding:14px 16px; background:var(--panel); color:var(--ink); text-decoration:none; font-size:.82rem; line-height:1.7; transition:background .15s,color .15s; }
.menu a:hover { background:#e6e6e6; }
.menu a.on { background:var(--svc); color:#fff; }
.bubble { border:1px solid var(--svc); padding:16px; text-align:center; color:var(--muted); font-size:.9rem; line-height:1.6; position:relative; }
.bubble::after { content:""; position:absolute; left:50%; bottom:-9px; width:16px; height:16px; background:#fff; border-right:1px solid var(--svc); border-bottom:1px solid var(--svc); transform:translateX(-50%) rotate(45deg); }
.rep { text-align:center; margin-top:28px; font-size:.78rem; color:var(--muted); line-height:1.6; }
.rep img { display:block; width:64px; height:64px; object-fit:cover; object-position:center top; margin:0 auto 6px; }
.rep strong { display:block; color:var(--svc); font-size:.82rem; }

.main h2.t { font-size:1.7rem; font-weight:700; color:var(--navy); line-height:1.2; margin-bottom:18px; }
.main p.d { font-size:.84rem; color:#3d3c39; line-height:1.65; margin-bottom:14px; }
.poster { display:block; width:100%; height:auto; margin:28px 0 36px; border:1px solid var(--line); }

.main h3 { font-size:1.4rem; font-weight:700; color:var(--navy); margin-bottom:16px; line-height:1.2; }
.req-intro { font-size:.82rem; color:#3d3c39; margin-bottom:14px; }
.req { list-style:none; }
.req li { margin-bottom:12px; }
.req strong { display:flex; gap:10px; align-items:baseline; font-size:.82rem; color:var(--navy); }
.req strong i { color:var(--svc); font-size:.7rem; }
.req em { display:block; margin-top:2px; font-size:.78rem; color:var(--muted); }
.none { font-size:.82rem; color:var(--muted); }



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

@media (max-width:991px) { .subbar, .nav-l { display:none; } .layout { grid-template-columns:1fr; } .head h1 { font-size:1.5rem; } }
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
            <a href="records.php">Track Record</a>
            <a href="services.php">Services</a>
            <a href="index.php#contact">Contact</a>
            <a href="https://4ps.mclcares.com/" target="_blank" rel="noopener">4Ps</a>
        </div>
    </div>
</header>

<main class="wrap">
    <div class="head">
        <small>Services</small>
        <h1>Delivering Effective, Transparent Services for All</h1>
    </div>

    <div class="layout">
        <!-- ===== Sidebar ===== -->
        <aside class="side">
            <h2>SERVICES</h2>
            <ul class="menu">
                <?php foreach ($menuKeys as $k): ?>
                <li><a href="?s=<?= $e($k) ?>" class="<?= $k === $slug ? 'on' : '' ?>"><?= $e($services[$k][0]) ?></a></li>
                <?php endforeach; ?>
            </ul>

            <div class="bubble">Padayon nga Pag-serbisyo para han Pag-uswag ha ngatanan nga Pilipino!</div>
            <div class="rep">
                <img src="assets/img/cong.png" alt="Cong. Marcelino Nonoy Libanan">
                <strong>Cong. Marcelino Nonoy Libanan</strong>
                House Minority Leader and 4Ps Partylist Representative
            </div>
        </aside>

        <!-- ===== Content ===== -->
        <section class="main">
            <h2 class="t"><?= $e($title) ?></h2>
            <?php foreach ($paras as $p): ?>
                <p class="d"><?= $e($p) ?></p>
            <?php endforeach; ?>

            <?php if ($poster): ?>
                <img class="poster" src="<?= $e($poster) ?>" alt="<?= $e($title) ?> requirements">
            <?php endif; ?>

        <div>
            <h3>Requirements:</h3>
            <?php if ($reqs): ?>
                <p class="req-intro"><?= $e($reqIntro) ?></p>
                <ul class="req">
                    <?php foreach ($reqs as $r): ?>
                    <li><strong><i class="bi bi-chevron-right"></i><?= $e($r[0]) ?></strong><em><?= $e($r[1]) ?></em></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="none">Requirements for this service will be posted soon. Please contact our main office for details.</p>
            <?php endif; ?>
        </div>
        </section>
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