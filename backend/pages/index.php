<?php
$t0 = microtime(true);   // ← timer starts here

// Gzip the HTML/JSON payload (skipped if the server already compresses).
if (!ini_get('zlib.output_compression') && extension_loaded('zlib')) {
    ob_start('ob_gzhandler');
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/config.php';

$db = getDB();
$t1 = microtime(true);   // ← after header/auth/config/db

require_once __DIR__ . '/../../includes/voter_match.php';
$t2 = microtime(true);   // ← after voter cache

// ── Filter values from GET ────────────────────────────────────────────
$filterMunicipality = trim($_GET['municipality'] ?? '');
$filterBarangay     = trim($_GET['barangay']     ?? '');
$filterProgram      = trim($_GET['program']      ?? '');
$filterSex          = trim($_GET['sex']          ?? '');
$filterStatus       = trim($_GET['status']       ?? '');

// ── Location JSON ─────────────────────────────────────────────────────
$jsonPath     = __DIR__ . '/../../ph_municipal_brgy_2019v2.json';
$locationJson = json_decode(file_get_contents($jsonPath), true) ?? [];

$municipalities = array_keys($locationJson);
sort($municipalities);

$barangays = [];
if ($filterMunicipality && isset($locationJson[$filterMunicipality])) {
    $barangays = $locationJson[$filterMunicipality];
}

// ── Programs ──────────────────────────────────────────────────────────
$programs = $db->query("
    SELECT program_name
    FROM programs
    WHERE program_name IS NOT NULL AND TRIM(program_name) != ''
    ORDER BY program_name
")->fetchAll(PDO::FETCH_COLUMN);

// ── Build main query ──────────────────────────────────────────────────
$where  = ['1=1'];
$params = [];

if ($filterMunicipality) { $where[] = 'h.city_municipality = ?'; $params[] = $filterMunicipality; }
if ($filterBarangay)     { $where[] = 'h.barangay = ?';          $params[] = $filterBarangay; }
if ($filterSex)          { $where[] = 'p.sex = ?';               $params[] = $filterSex; }
if ($filterStatus)       { $where[] = 'p.status = ?';            $params[] = $filterStatus; }
if ($filterProgram) {
    $where[]  = 'p.id IN (SELECT person_id FROM received_benefits WHERE program_name = ?)';
    $params[] = $filterProgram;
}

$whereSQL = implode(' AND ', $where);

// No correlated GROUP_CONCAT subquery any more: benefits are loaded once,
// below, in a single pass (it used to run once per resident).
$stmt = $db->prepare("
    SELECT
        p.id, p.household_id,
        p.city_municipality AS p_city,
        p.barangay          AS p_barangay,
        p.purok, p.last_name, p.first_name, p.middle_name, p.name_ext,
        p.sex, p.civil_status, p.birthday, p.age,
        p.educational_attainment, p.occupation, p.religion, p.status,
        p.cellphone_no, p.course,
        p.remarks           AS p_remarks,
        p.relationship,
        h.province          AS hh_province,
        h.city_municipality AS hh_city,
        h.barangay          AS hh_barangay
    FROM persons p
    LEFT JOIN households h ON h.id = p.household_id
    WHERE $whereSQL
    ORDER BY p.household_id,
        CASE WHEN UPPER(p.relationship) = 'HOUSEHOLD HEAD' THEN 0 ELSE 1 END,
        p.last_name, p.first_name
");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Benefits: ONE query (no giant IN (...) list), kept only for our rows ──
$rowIds   = array_flip(array_column($rows, 'id'));
$benefits = [];                      // [person_id => [ ['p'=>program,'f'=>m/d/Y,'i'=>Y-m-d], ... ]]
$dateCache = [];
foreach ($db->query("
    SELECT person_id, program_name, date_received
    FROM received_benefits
    ORDER BY date_received ASC, id ASC
") as $b) {
    $pid = $b['person_id'];
    if (!isset($rowIds[$pid])) continue;
    $raw = trim((string)($b['date_received'] ?? ''));
    if (!isset($dateCache[$raw])) {
        $ok = ($raw !== '' && $raw !== '0000-00-00');
        $ts = $ok ? strtotime($raw) : false;
        $dateCache[$raw] = $ts ? [date('m/d/Y', $ts), date('Y-m-d', $ts)] : ['', ''];
    }
    $benefits[$pid][] = ['p' => trim((string)($b['program_name'] ?? '')),
                         'f' => $dateCache[$raw][0], 'i' => $dateCache[$raw][1]];
}
unset($rowIds, $dateCache);

// ── Small helpers ─────────────────────────────────────────────────────
$clean    = fn($s): string => trim(preg_replace('/\s+/', ' ', (string)$s));
$fullName = fn(array $r): string => $clean(
    $r['last_name'] . ', ' . $r['first_name'] . ' ' . ($r['middle_name'] ?? '')
    . (!empty($r['name_ext']) ? ' ' . $r['name_ext'] : '')
);

// ── Household heads (leaders) ─────────────────────────────────────────
$leaders = [];
foreach ($rows as $r) {
    if (strtoupper($r['relationship'] ?? '') === 'HOUSEHOLD HEAD') {
        $leaders[$r['household_id']] = $fullName($r);
    }
}

// ── SINGLE PASS: voter status, counts, distributions, modal/report data ──
$totalPersons = count($rows);
$totalMale = $totalFemale = $totalDeceased = $totalBeneficiaries = 0;
$totalSpg = $totalMfa = $totalUndecided = $totalOther = 0;
$hhSet       = [];
$programDist = [];
$occupationDist = [];      // occupation => count (blank/N/A tracked separately)
$totalNoOccupation = 0;
$ageGroups   = ['0-17' => 0, '18-34' => 0, '35-59' => 0, '60+' => 0];

// Household charts
$hhSize     = [];          // household_id => member count
$hhPerBrgy  = [];          // barangay => household count
$hhPerPurok = [];          // purok    => household count
$relDist    = [];          // relationship (excl. head) => count

$reportRows = $assistData = $deceasedData = [];

foreach ($rows as $r) {
    $pid  = $r['id'];
    $sexU = strtoupper($r['sex'] ?? '');

    // voting status: 'Y' (SPG) | 'N' (MFA) | 'U' (Undecided) | ''
    $brgyKey = $normalize($r['hh_barangay'] ?? '') ?: $normalize($r['p_barangay'] ?? '');
    $munKey  = $normalize($r['hh_city']     ?? '') ?: $normalize($r['p_city']     ?? '');
    $m       = $findVoter($r, $brgyKey, $munKey);
    $vs      = ($m !== null && in_array($m['status'], ['Y', 'N', 'U'], true)) ? $m['status'] : '';

    if     ($vs === 'Y') $totalSpg++;
    elseif ($vs === 'N') $totalMfa++;
    elseif ($vs === 'U') $totalUndecided++;
    else                 $totalOther++;

    if     ($sexU === 'MALE')   $totalMale++;
    elseif ($sexU === 'FEMALE') $totalFemale++;
    $isDeceased = strtoupper($r['status'] ?? '') === 'DECEASED';
    if ($isDeceased) $totalDeceased++;

    // household-level stats (first person seen per household is the head: query orders heads first)
    $hid = (string)($r['household_id'] ?? '');
    if (!isset($hhSet[$hid])) {
        $hhSet[$hid] = true;
        $hb = strtoupper($clean($r['hh_barangay'] ?? '') ?: $clean($r['p_barangay'] ?? ''));
        $hp = strtoupper($clean($r['purok'] ?? ''));
        $hb = $hb !== '' ? $hb : 'UNSPECIFIED';
        $hp = $hp !== '' ? $hp : 'NO PUROK';
        $hhPerBrgy[$hb]  = ($hhPerBrgy[$hb]  ?? 0) + 1;
        $hhPerPurok[$hp] = ($hhPerPurok[$hp] ?? 0) + 1;
    }
    $hhSize[$hid] = ($hhSize[$hid] ?? 0) + 1;

    $relU = strtoupper($clean($r['relationship'] ?? ''));
    if ($relU !== 'HOUSEHOLD HEAD') {
        $relU = $relU !== '' ? $relU : 'UNSPECIFIED';
        $relDist[$relU] = ($relDist[$relU] ?? 0) + 1;
    }

    // occupation (free text → normalized so "farmer" / "FARMER " group together)
    $occ = strtoupper($clean($r['occupation'] ?? ''));
    if ($occ === '' || in_array($occ, ['N/A', 'NA', 'NONE', 'NO', '-', '--', 'NIL'], true)) {
        $totalNoOccupation++;
    } else {
        $occupationDist[$occ] = ($occupationDist[$occ] ?? 0) + 1;
    }

    $age = (int)($r['age'] ?? 0);
    if     ($age < 18) $ageGroups['0-17']++;
    elseif ($age < 35) $ageGroups['18-34']++;
    elseif ($age < 60) $ageGroups['35-59']++;
    else               $ageGroups['60+']++;

    // programs / dates for this person
    $progNames = $dates = $isoDates = [];
    foreach ($benefits[$pid] ?? [] as $bf) {
        if ($bf['p'] !== '') { $progNames[] = $bf['p']; $programDist[$bf['p']] = ($programDist[$bf['p']] ?? 0) + 1; }
        if ($bf['f'] !== '') $dates[]    = $bf['f'];
        if ($bf['i'] !== '') $isoDates[] = $bf['i'];
    }
    $hasProg = !empty($progNames);
    if ($hasProg) $totalBeneficiaries++;

    $name    = $fullName($r);
    $address = $clean(($r['hh_barangay'] ?? '') . ', ' . ($r['hh_city'] ?? ''));
    $isHead  = strtoupper($r['relationship'] ?? '') === 'HOUSEHOLD HEAD';
    $leader  = $leaders[$r['household_id']] ?? '';
    $bday    = (!empty($r['birthday']) && $r['birthday'] !== '0000-00-00') ? date('m/d/Y', strtotime($r['birthday'])) : '';

    // ── Report row: c[] = columns 1..20 of the report, in order ──
    $reportRows[] = [
        'c' => [
            ($leader && !$isHead) ? $leader . ' / ' . $name : $name,
            $clean($r['purok'] ?? ''), $clean($r['hh_barangay'] ?? ''), $clean($r['hh_city'] ?? ''), $clean($r['hh_province'] ?? ''),
            $clean($r['sex'] ?? ''), $bday, (string)($r['age'] ?? ''), $clean($r['civil_status'] ?? ''),
            $clean($r['relationship'] ?? ''), $clean($r['educational_attainment'] ?? ''), $clean($r['occupation'] ?? ''),
            $clean($r['religion'] ?? ''), $clean($r['cellphone_no'] ?? ''), $clean($r['course'] ?? ''),
            $clean($r['status'] ?? ''), $clean($r['p_remarks'] ?? ''),
            $vs === 'Y' ? 'SPG' : '', implode(', ', $progNames), implode(', ', $dates),
        ],
        'h' => (string)($r['household_id'] ?? ''),
        'd' => $isoDates,
        's' => $vs === 'Y' ? 1 : 0,
        'a' => $hasProg ? 1 : 0,
        'x' => $sexU,
        'n' => strtoupper($name),
    ];

    if ($hasProg) {
        $assistData[] = [$name, $address, $r['sex'] ?? '', (string)($r['age'] ?? ''), $progNames, $dates,
                         $r['hh_city'] ?? '', $r['hh_barangay'] ?? ''];
    }
    if ($isDeceased) {
        $deceasedData[] = [$name, $address, $r['sex'] ?? '', (string)($r['age'] ?? ''),
                           $r['civil_status'] ?? '', $leaders[$r['household_id']] ?? '—'];
    }
}
unset($rows, $benefits, $leaders);

$totalHouseholds = count($hhSet);
arsort($programDist);

// Top 10 occupations for the chart (title-cased for display)
arsort($occupationDist);
$occupationTop = [];
foreach (array_slice($occupationDist, 0, 10, true) as $k => $v) {
    $occupationTop[ucwords(strtolower($k))] = $v;
}
$occupationOtherCount = array_sum($occupationDist) - array_sum($occupationTop);

// ── Household chart data ──────────────────────────────────────────────
// 1. Household size buckets
$hhSizeBuckets = ['1-2' => 0, '3-4' => 0, '5-6' => 0, '7+' => 0];
foreach ($hhSize as $n) {
    if     ($n <= 2) $hhSizeBuckets['1-2']++;
    elseif ($n <= 4) $hhSizeBuckets['3-4']++;
    elseif ($n <= 6) $hhSizeBuckets['5-6']++;
    else             $hhSizeBuckets['7+']++;
}
unset($hhSize);

// 2. Households per barangay (top 10 by count)
arsort($hhPerBrgy);
$hhBrgyTop = [];
foreach (array_slice($hhPerBrgy, 0, 10, true) as $k => $v) {
    $hhBrgyTop[ucwords(strtolower($k))] = $v;
}

// 3. Households per purok (top 12 by count, then natural order P1, P2, P10…)
arsort($hhPerPurok);
$hhPurokTop = array_slice($hhPerPurok, 0, 12, true);
uksort($hhPurokTop, 'strnatcasecmp');
$hhPurokLabels = [];
foreach ($hhPurokTop as $k => $v) {
    $hhPurokLabels[ucwords(strtolower($k))] = $v;
}

// 4. Relationship to household head (top 5 + Others)
arsort($relDist);
$relTop = [];
foreach (array_slice($relDist, 0, 5, true) as $k => $v) {
    $relTop[ucwords(strtolower($k))] = $v;
}
$relOthers = array_sum($relDist) - array_sum($relTop);
if ($relOthers > 0) $relTop['Others'] = $relOthers;
$relTotal = array_sum($relTop);
$relColors = ['#2e7de0', '#f4733a', '#12b886', '#f0a500', '#ee82b8', '#8b5cf6'];

// JSON blobs (embedded in <script type="application/json"> — not parsed until used)
$jf = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
$reportJson   = json_encode($reportRows,   $jf);   // consumed by includes/report_modal.php
$assistJson   = json_encode($assistData,   $jf);
$deceasedJson = json_encode($deceasedData, $jf);
unset($reportRows, $assistData, $deceasedData);

// ── Report label ──────────────────────────────────────────────────────
$labelParts = [];
if ($filterMunicipality) $labelParts[] = $filterMunicipality;
if ($filterBarangay)     $labelParts[] = 'Brgy. ' . $filterBarangay;
if ($filterProgram)      $labelParts[] = $filterProgram;
if ($filterSex)          $labelParts[] = $filterSex;
if ($filterStatus)       $labelParts[] = $filterStatus;
$reportTitle = $labelParts ? implode(' · ', $labelParts) : 'All Residents';

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household</title>
<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
/* ===== Tokens ===== */
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
    --value-bg:#e8f0fe;   /* light blue behind stat numbers (use #eceef1 for gray) */
    --display:'Open Sans','Segoe UI',-apple-system,Arial,sans-serif;
    --font:'Open Sans','Segoe UI',-apple-system,Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }

/* Same 1180px wrap as the header, so the page lines up with the nav */
.page-body { width:100%; max-width:1180px; margin:0 auto; padding:28px 24px 64px; }

/* ── Stat cards (vertical, same layout as the Upload page cards) ── */
.stats-row { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:16px; margin-bottom:28px; }

.stat-card { display:flex; flex-direction:column; align-items:flex-start; text-align:left; height:auto; background:#fff; border:1px solid var(--line); border-radius:0; box-shadow:none; padding:24px; transition:border-color .15s; min-width:0; }
.stat-card.clickable-card { cursor:pointer; }
.stat-card:hover { border-color:var(--blue); }
.stat-card.clickable-card:active { background:var(--panel); }

.stat-icon { width:auto; height:auto; display:block; border:0; margin-bottom:14px; font-size:2rem; line-height:1; color:var(--blue); }
.stat-icon i { line-height:1; }

.stat-card > div:last-child { padding:0; min-width:0; width:100%; }
.stat-label { font-size:.75rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); margin-bottom:6px; line-height:1.3; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.stat-value { display:inline-block; background:var(--value-bg); padding:3px 12px; border-radius:2px; font-size:1.15rem; font-weight:600; line-height:1.3; color:var(--ink); font-variant-numeric:tabular-nums; }
.stat-sub { font-size:.85rem; color:var(--muted); margin-top:6px; line-height:1.4; }

/* ── Charts ── */
.charts-row { display:grid; grid-template-columns:220px minmax(0,1fr) minmax(0,1fr); gap:14px; margin-bottom:14px; }
.chart-card { background:#fff; border:1px solid var(--line); border-radius:0; padding:16px 18px; min-width:0; transition:border-color .15s; }
.chart-card:hover { border-color:var(--blue); }
.chart-card canvas { max-width:100%; }
.chart-card-title { font-size:.85rem; font-weight:600; color:var(--ink); text-transform:uppercase; letter-spacing:.03em; margin-bottom:12px; display:flex; align-items:center; gap:6px; }
.chart-card-title i { color:var(--blue); }

.charts-row-2 { display:flex; flex-wrap:wrap; gap:14px; margin-bottom:14px; }
.charts-row-2 .chart-card { max-width:100%; }

/* Household charts: 2×2 grid */
.charts-row-3 { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:14px; margin-bottom:14px; }

/* ── Badges ── */
.prog-badge { display:inline-block; background:#fcffd7; color:#524d0d; border:1px solid #c0c025; border-radius:2px; font-size:.78rem; padding:2px 8px; margin:1px 2px; white-space:nowrap; }
.legend-chip { display:inline-flex; align-items:center; gap:5px; font-size:.75rem; color:var(--muted); }
.legend-dot  { width:9px; height:9px; border-radius:50%; }

/* ── Filter modal: flat inputs ── */
#filterModal .modal-content { border:1px solid var(--line); border-radius:0; box-shadow:none; }
#filterModal .modal-header { border-bottom:1px solid var(--line); }
#filterModal .modal-footer { border-top:1px solid var(--line); }
#filterModal .form-control,
#filterModal .form-select { border:1px solid var(--line); border-radius:2px; box-shadow:none; font-size:.85rem; }
#filterModal .form-control:hover,
#filterModal .form-select:hover:not(:disabled),
#filterModal .form-control:focus,
#filterModal .form-select:focus { border-color:var(--blue); box-shadow:none; }

/* ── Assistance & Deceased modals: same light border as the filter fields ── */
#assistanceModal .form-control,
#assistanceModal .form-select,
#assistanceModal .dt-container .dt-input,
#deceasedModal .form-control,
#deceasedModal .form-select,
#deceasedModal .dt-container .dt-input {
    border:1px solid var(--line) !important;
    border-radius:2px;
    box-shadow:none !important;
    font-size:.85rem;
}

#assistanceModal .form-control:hover,
#assistanceModal .form-control:focus,
#assistanceModal .form-select:hover:not(:disabled),
#assistanceModal .form-select:focus,
#assistanceModal .dt-container .dt-input:hover,
#assistanceModal .dt-container .dt-input:focus,
#deceasedModal .form-control:hover,
#deceasedModal .form-control:focus,
#deceasedModal .form-select:hover:not(:disabled),
#deceasedModal .form-select:focus,
#deceasedModal .dt-container .dt-input:hover,
#deceasedModal .dt-container .dt-input:focus {
    border-color:var(--blue) !important;
    outline:none;
}

/* ===== Responsive ===== */
@media (max-width:1100px) {
    .stats-row { grid-template-columns:repeat(3, minmax(0,1fr)); }
}
@media (max-width:991px) {
    .stats-row { grid-template-columns:repeat(2, minmax(0,1fr)); }
    .charts-row { grid-template-columns:minmax(0,1fr) minmax(0,1fr); }
}
@media (max-width:767px) {
    .page-body { padding:20px 16px 48px; }
    .charts-row { grid-template-columns:minmax(0,1fr); }
    .charts-row-3 { grid-template-columns:minmax(0,1fr); }
    .charts-row-2 .chart-card { width:100% !important; }
}
@media (max-width:575px) {
    .page-body { padding:16px 12px 40px; }
    .stats-row { grid-template-columns:1fr; gap:10px; margin-bottom:20px; }
    .stat-card { padding:18px; }
    .stat-icon { font-size:1.6rem; margin-bottom:10px; }
    .stat-label { font-size:.72rem; }
    .chart-card { padding:14px; }
}
</style>

</head>
<body>
<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<div id="antigravity-root" style="position:absolute;inset:0;width:100%;height:100%;z-index:0;pointer-events:none;"></div>

<?php
    $hasFilter = $filterMunicipality || $filterBarangay || $filterProgram || $filterSex || $filterStatus;
    if ($hasFilter && $totalPersons === 0):
?>
<script>
document.addEventListener("DOMContentLoaded", function () {
    Swal.fire({
        icon: 'warning',
        title: 'No Results Found',
        html: `No residents matched your selected filters:<br><br>
            <?php
                $fp = [];
                if ($filterMunicipality) $fp[] = '<b>Municipality:</b> ' . htmlspecialchars($filterMunicipality);
                if ($filterBarangay)     $fp[] = '<b>Barangay:</b> '     . htmlspecialchars($filterBarangay);
                if ($filterProgram)      $fp[] = '<b>Program:</b> '      . htmlspecialchars($filterProgram);
                if ($filterSex)          $fp[] = '<b>Sex:</b> '          . htmlspecialchars($filterSex);
                if ($filterStatus)       $fp[] = '<b>Status:</b> '       . htmlspecialchars($filterStatus);
                echo implode('<br>', $fp);
            ?>`,
        confirmButtonText: 'OK',
        confirmButtonColor: '#2631fd',
        footer: 'Try adjusting your filters and generate again.'
    });
});
</script>
<?php endif; ?>
<div class="page-body">

    <div class="stats-row">
        <div class="stat-card clickable-card" onclick="window.location.href='residents.php'">
            <div class="stat-icon"><i class="bi bi-people"></i></div>
            <div>
                <div class="stat-label">Total Resident</div>
                <div class="stat-value"><?= number_format($totalPersons) ?></div>
                <div class="stat-sub">persons registered</div>
            </div>
        </div>
        <div class="stat-card clickable-card" onclick="window.location.href='households.php'">
            <div class="stat-icon"><i class="bi bi-house-door"></i></div>
            <div>
                <div class="stat-label">Total Household</div>
                <div class="stat-value"><?= number_format($totalHouseholds) ?></div>
                <div class="stat-sub">family units</div>
            </div>
        </div>
        <div class="stat-card clickable-card" data-bs-toggle="modal" data-bs-target="#assistanceModal">
            <div class="stat-icon"><i class="bi bi-box-seam"></i></div>
            <div>
                <div class="stat-label">Received Assistance</div>
                <div class="stat-value"><?= number_format($totalBeneficiaries) ?></div>
                <div class="stat-sub">with programs</div>
            </div>
        </div>
        <div class="stat-card clickable-card" data-bs-toggle="modal" data-bs-target="#deceasedModal">
            <div class="stat-icon"><i class="bi bi-person-x"></i></div>
            <div>
                <div class="stat-label">Deceased</div>
                <div class="stat-value"><?= number_format($totalDeceased) ?></div>
                <div class="stat-sub"><?= $totalPersons ? round($totalDeceased / $totalPersons * 100) : 0 ?>% of total</div>
            </div>
        </div>
    </div>

    <!-- ── PAGE-LEVEL FILTER BAR ──────────────────────────────────────── -->
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <span class="fw-semibold"><?= htmlspecialchars($reportTitle) ?></span>
            <span class="text-muted ms-2" style="font-size:.85rem;"><?= number_format($totalPersons) ?> resident(s)</span>
        </div>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <button class="btn btn-outline-secondary d-flex align-items-center gap-2"
                data-bs-toggle="modal" data-bs-target="#filterModal">
                <i class="bi bi-funnel-fill"></i> Filter
                <?php if ($hasFilter): ?>
                    <span class="badge bg-primary"><?= count(array_filter([$filterMunicipality,$filterBarangay,$filterProgram,$filterSex,$filterStatus])) ?></span>
                <?php endif; ?>
            </button>
        </div>
    </div>

    <!-- ── PAGE FILTER MODAL ─────────────────────────────────────────── -->
    <div class="modal fade" id="filterModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">
                        <i class="bi bi-funnel-fill me-2"></i>Filter — Cards &amp; Charts
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" style="max-height:70vh;overflow-y:auto;">
                    <p class="text-muted" style="font-size:.8rem;">
                        <i class="bi bi-info-circle me-1"></i>
                        These filters update the stat cards and charts on page reload.
                        The Generate Report window has its own independent filters.
                    </p>
                    <form id="filterForm" method="GET">
                        <div class="mb-3">
                            <label class="form-label fw-semibold"><i class="bi bi-geo-alt-fill me-1"></i>Municipality</label>
                            <select name="municipality" id="filterMuni" class="form-select">
                                <option value="">— All —</option>
                                <?php foreach ($municipalities as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>" <?= $filterMunicipality===$m?'selected':'' ?>>
                                        <?= htmlspecialchars($m) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold"><i class="bi bi-map-fill me-1"></i>Barangay</label>
                            <select name="barangay" id="filterBrgy" class="form-select" <?= empty($filterMunicipality)?'disabled':'' ?>>
                                <option value="">— All —</option>
                                <?php foreach ($barangays as $b): ?>
                                    <option value="<?= htmlspecialchars($b) ?>" <?= $filterBarangay===$b?'selected':'' ?>>
                                        <?= htmlspecialchars($b) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold"><i class="bi bi-gift-fill me-1"></i>Program</label>
                            <select name="program" class="form-select">
                                <option value="">— All —</option>
                                <?php foreach ($programs as $pg): ?>
                                    <option value="<?= htmlspecialchars($pg) ?>" <?= $filterProgram===$pg?'selected':'' ?>>
                                        <?= htmlspecialchars($pg) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label fw-semibold">Sex</label>
                                <select name="sex" class="form-select">
                                    <option value="">— All —</option>
                                    <option value="MALE"   <?= $filterSex==='MALE'  ?'selected':'' ?>>Male</option>
                                    <option value="FEMALE" <?= $filterSex==='FEMALE'?'selected':'' ?>>Female</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-semibold">Status</label>
                                <select name="status" class="form-select">
                                    <option value="">— All —</option>
                                    <option value="ACTIVE"   <?= $filterStatus==='ACTIVE'  ?'selected':'' ?>>Active</option>
                                    <option value="DECEASED" <?= $filterStatus==='DECEASED'?'selected':'' ?>>Deceased</option>
                                </select>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer gap-2">
                    <button type="button" id="resetBtn" class="btn btn-outline-secondary me-auto">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" form="filterForm" class="btn btn-primary d-flex align-items-center gap-2">
                        <i class="bi bi-search"></i> Generate
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ── CHARTS ROW ─────────────────────────────────────────────────── -->
    <div class="charts-row">
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-pie-chart-fill"></i> Gender</div>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <span class="legend-chip"><span class="legend-dot" style="background:#0284c7;"></span>Male <strong class="ms-1"><?= number_format($totalMale) ?></strong></span>
                <span class="legend-chip"><span class="legend-dot" style="background:#db2777;"></span>Female <strong class="ms-1"><?= number_format($totalFemale) ?></strong></span>
            </div>
            <div style="position:relative;height:160px;"><canvas id="sexChart"></canvas></div>
        </div>
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-bar-chart-fill"></i> Assistance Received</div>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <?php
                $chartColors = ['#52b788','#4a90d9','#f4a261','#e76f51','#a78bfa','#f59e0b','#06b6d4','#ec4899','#84cc16','#8b5cf6'];
                $ci = 0;
                foreach ($programDist as $pgName => $pgCount):
                    $color = $chartColors[$ci % count($chartColors)]; $ci++;
                ?>
                    <span class="legend-chip">
                        <span class="legend-dot" style="background:<?= $color ?>;"></span>
                        <?= htmlspecialchars($pgName) ?> <strong class="ms-1"><?= number_format($pgCount) ?></strong>
                    </span>
                <?php endforeach; ?>
            </div>
            <div style="position:relative;height:<?= max(160,count($programDist)*36+20) ?>px;"><canvas id="progChart"></canvas></div>
        </div>
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-person-lines-fill"></i> Age Groups</div>
            <div style="position:relative;height:160px;"><canvas id="ageChart"></canvas></div>
        </div>
    </div>

    <!-- ── VOTING STATUS ROW ──────────────────────────────────────────── -->
    <div class="charts-row-2">
        <div class="chart-card" style="width:340px;">
            <div class="chart-card-title"><i class="bi bi-patch-check-fill"></i> Voting Status</div>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <span class="legend-chip"><span class="legend-dot" style="background:#15803d;"></span>SPG <strong class="ms-1"><?= number_format($totalSpg) ?></strong></span>
                <span class="legend-chip"><span class="legend-dot" style="background:#b91c1c;"></span>MFA <strong class="ms-1"><?= number_format($totalMfa) ?></strong></span>
                <span class="legend-chip"><span class="legend-dot" style="background:#ffc107;"></span>Undecided <strong class="ms-1"><?= number_format($totalUndecided) ?></strong></span>
                <span class="legend-chip"><span class="legend-dot" style="background:#6c757d;"></span>Other <strong class="ms-1"><?= number_format($totalOther) ?></strong></span>
            </div>
            <div style="position:relative;height:160px;"><canvas id="votingStatusChart"></canvas></div>
        </div>
        <div class="chart-card" style="flex:1;min-width:300px;">
            <div class="chart-card-title"><i class="bi bi-briefcase-fill"></i> Top Occupations</div>
            <div class="text-muted mb-2" style="font-size:.75rem;">
                No occupation recorded: <strong><?= number_format($totalNoOccupation) ?></strong>
                <?php if ($occupationOtherCount > 0): ?>
                    &middot; Other occupations: <strong><?= number_format($occupationOtherCount) ?></strong>
                <?php endif; ?>
            </div>
            <div style="position:relative;height:<?= max(160, count($occupationTop) * 30 + 20) ?>px;"><canvas id="occupationChart"></canvas></div>
        </div>
    </div>

    <!-- ── HOUSEHOLD CHARTS (2×2) ─────────────────────────────────────── -->
    <div class="charts-row-3">
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-house-door-fill"></i> Household Size Distribution</div>
            <div style="position:relative;height:220px;"><canvas id="hhSizeChart"></canvas></div>
        </div>
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-geo-alt-fill"></i> Households per Barangay</div>
            <?php if (count($hhPerBrgy) > 10): ?>
                <div class="text-muted mb-2" style="font-size:.75rem;">Top 10 of <strong><?= number_format(count($hhPerBrgy)) ?></strong> barangays</div>
            <?php endif; ?>
            <div style="position:relative;height:<?= max(220, count($hhBrgyTop) * 30 + 30) ?>px;"><canvas id="hhBrgyChart"></canvas></div>
        </div>
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-signpost-split-fill"></i> Households per Purok</div>
            <?php if (count($hhPerPurok) > 12): ?>
                <div class="text-muted mb-2" style="font-size:.75rem;">Top 12 of <strong><?= number_format(count($hhPerPurok)) ?></strong> puroks</div>
            <?php endif; ?>
            <div style="position:relative;height:220px;"><canvas id="hhPurokChart"></canvas></div>
        </div>
        <div class="chart-card">
            <div class="chart-card-title"><i class="bi bi-diagram-3-fill"></i> Relationship to Household Head</div>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <?php $ri = 0; foreach ($relTop as $rl => $rc): $rcol = $relColors[$ri % count($relColors)]; $ri++; ?>
                    <span class="legend-chip">
                        <span class="legend-dot" style="background:<?= $rcol ?>;"></span>
                        <?= htmlspecialchars($rl) ?> <strong class="ms-1"><?= $relTotal ? round($rc / $relTotal * 100) : 0 ?>%</strong>
                    </span>
                <?php endforeach; ?>
            </div>
            <div style="position:relative;height:200px;"><canvas id="relChart"></canvas></div>
        </div>
    </div>

    <!-- ── ASSISTANCE MODAL (rows filled from JSON on first open) ────── -->
    <div class="modal fade" id="assistanceModal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold">Residents with Received Assistance</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
                <div class="modal-body" style="max-height:70vh;overflow-y:auto;">
                    <div class="row g-2 mb-3">
                        <div class="col-md-3"><input type="text" id="assistSearch" class="form-control" placeholder="Search resident..."></div>
                        <div class="col-md-3">
                            <select id="assistMunicipalityFilter" class="form-select">
                                <option value="">All Municipalities</option>
                                <?php foreach ($municipalities as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select id="assistBarangayFilter" class="form-select" disabled>
                                <option value="">All Barangays</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select id="assistProgramFilter" class="form-select">
                                <option value="">All Programs</option>
                                <?php foreach ($programs as $pg): ?>
                                    <option value="<?= htmlspecialchars($pg) ?>"><?= htmlspecialchars($pg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="assistTable" class="table table-bordered table-hover align-middle w-100">
                            <thead>
                                <tr>
                                    <th class="text-center">#</th>
                                    <th>Name</th>
                                    <th class="text-center">Address</th>
                                    <th class="text-center">Sex</th>
                                    <th class="text-center">Age</th>
                                    <th class="text-center">Programs</th>
                                    <th class="text-center">Date Received</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── DECEASED MODAL ─────────────────────────────────────────────── -->
    <div class="modal fade" id="deceasedModal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
            <div class="modal-header bg-danger-subtle">
                <h5 class="modal-title fw-bold">Deceased Residents</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
                <div class="modal-body" style="max-height:70vh;overflow-y:auto;">
                    <div class="row g-2 mb-3">
                        <div class="col-md-4"><input type="text" id="deceasedSearch" class="form-control" placeholder="Search resident..."></div>
                        <div class="col-md-4">
                            <select id="deceasedMunicipalityFilter" class="form-select">
                                <option value="">All Municipalities</option>
                                <?php foreach ($municipalities as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select id="deceasedBarangayFilter" class="form-select" disabled>
                                <option value="">All Barangays</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="deceasedTable" class="table table-bordered table-hover align-middle w-100">
                            <thead>
                                <tr>
                                    <th class="text-center">#</th><th>Name</th>
                                    <th class="text-center">Address</th><th class="text-center">Sex</th>
                                    <th class="text-center">Age</th><th class="text-center">Civil Status</th>
                                    <th class="text-center">Family Head</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div><!-- /.page-body -->

<!-- Data blobs: stored as inert JSON, parsed only when the matching modal is first opened.
     (The report data blob now lives inside includes/report_modal.php.) -->
<script type="application/json" id="assistData"><?= $assistJson ?></script>
<script type="application/json" id="deceasedData"><?= $deceasedJson ?></script>

<!-- ── JS LIBRARIES ───────────────────────────────────────────────────── -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
var sharedLocationData = <?= json_encode($locationJson) ?>;

const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const readJson = id => JSON.parse(document.getElementById(id).textContent || '[]');

function populateModalBrgy(mun, $brgyEl) {
    $brgyEl.empty().append('<option value="">All Barangays</option>');
    if (mun && sharedLocationData[mun]) {
        sharedLocationData[mun].forEach(function(b){ $brgyEl.append($('<option>', { value: b, text: b })); });
        $brgyEl.prop('disabled', false);
    } else {
        $brgyEl.prop('disabled', true);
    }
}

function populateMainBrgy(muni, preserve) {
    var brgyEl = document.getElementById('filterBrgy');
    if (!brgyEl) return;
    var saved  = preserve ? brgyEl.value : '';
    brgyEl.innerHTML = '<option value="">— All —</option>';
    (sharedLocationData[muni]||[]).forEach(function(b){
        var o=document.createElement('option'); o.value=b; o.textContent=b;
        if(b===saved) o.selected=true;
        brgyEl.appendChild(o);
    });
    brgyEl.disabled = false;
}

var filterMuniEl = document.getElementById('filterMuni');
if (filterMuniEl) {
    filterMuniEl.addEventListener('change', function(){
        var brgyEl = document.getElementById('filterBrgy');
        if (!this.value) { brgyEl.innerHTML='<option value="">— All —</option>'; brgyEl.disabled=true; return; }
        populateMainBrgy(this.value, false);
    });
}

var resetBtn = document.getElementById('resetBtn');
if (resetBtn) resetBtn.addEventListener('click', function(){ window.location.href = window.location.pathname; });

function makeAddressFilter(tableId, muniSel, brgySel) {
    $.fn.dataTable.ext.search.push(function(settings, data){
        if (settings.nTable.id !== tableId) return true;
        var muni = $(muniSel).val().toLowerCase();
        var brgy = $(brgySel).val().toLowerCase();
        var addr = (data[2]||'').toLowerCase();
        if (muni && addr.indexOf(muni)===-1) return false;
        if (brgy && addr.indexOf(brgy)===-1) return false;
        return true;
    });
}

/* ── Modal tables: built from JSON the first time the modal opens ──
   (render() returns plain text for search/sort and HTML only for display) */
const T = (t, v, html) => t === 'display' ? (html ?? esc(v)) : v;
const progBadges = a => a.map(p => '<span class="prog-badge">' + esc(p) + '</span>').join('');
const dateStack  = a => a.length
    ? a.map(d => '<span style="font-size:.72rem;display:block;white-space:nowrap;">' + esc(d) + '</span>').join('')
    : '<span class="text-muted" style="font-size:.72rem;">—</span>';

function lazyModal(modalId, build) {
    let done = false;
    document.getElementById(modalId).addEventListener('shown.bs.modal', function () {
        if (!done) { done = true; build(); }
    });
}

const dtBase = (data, columns, empty) => ({
    data, columns, deferRender: true, pageLength: 10,
    lengthMenu: [10, 25, 50, 100, { label: 'All', value: -1 }], ordering: true,
    language: { search: 'Search:', emptyTable: empty, zeroRecords: 'No matching records.', lengthMenu: 'Show _MENU_ entries' }
});
const numCol = { data: null, className: 'text-center', render: (d, t, r, m) => m.row + 1 };

lazyModal('assistanceModal', function () {
    const dt = new DataTable('#assistTable', dtBase(readJson('assistData'), [
        numCol,
        { data: null, render: (d,t,r) => T(t, r[0]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[1]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[2]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[3]) },
        { data: null, className: 'text-center', render: (d,t,r) => t === 'display' ? progBadges(r[4]) : r[4].join(' ') },
        { data: null, className: 'text-center', render: (d,t,r) => t === 'display' ? dateStack(r[5]) : r[5].join(' ') }
    ], 'No residents found.'));
    $('#assistSearch').on('keyup', function(){ dt.search(this.value).draw(); });
    $('#assistProgramFilter').on('change', function(){ dt.column(5).search(this.value).draw(); });
    $('#assistMunicipalityFilter').on('change', function(){ populateModalBrgy($(this).val(), $('#assistBarangayFilter')); dt.draw(); });
    $('#assistBarangayFilter').on('change', function(){ dt.draw(); });
    makeAddressFilter('assistTable', '#assistMunicipalityFilter', '#assistBarangayFilter');
});

lazyModal('deceasedModal', function () {
    const dt = new DataTable('#deceasedTable', dtBase(readJson('deceasedData'), [
        numCol,
        { data: null, render: (d,t,r) => T(t, r[0]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[1]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[2]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[3]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[4]) },
        { data: null, className: 'text-center', render: (d,t,r) => T(t, r[5]) }
    ], 'No deceased found.'));
    $('#deceasedSearch').on('keyup', function(){ dt.search(this.value).draw(); });
    $('#deceasedMunicipalityFilter').on('change', function(){ populateModalBrgy($(this).val(), $('#deceasedBarangayFilter')); dt.draw(); });
    $('#deceasedBarangayFilter').on('change', function(){ dt.draw(); });
    makeAddressFilter('deceasedTable', '#deceasedMunicipalityFilter', '#deceasedBarangayFilter');
});

/* ── Charts ── */
new Chart(document.getElementById('sexChart'),{
    type:'doughnut',
    data:{ labels:['Male','Female'], datasets:[{ data:[<?= $totalMale ?>,<?= $totalFemale ?>], backgroundColor:['#0284c7','#db2777'], borderWidth:2, borderColor:'#fff', hoverOffset:6 }] },
    options:{ responsive:true, maintainAspectRatio:false, cutout:'65%', plugins:{ legend:{display:false}, tooltip:{ callbacks:{ label:function(ctx){ var t=<?= $totalPersons ?>, p=t?Math.round(ctx.raw/t*100):0; return ctx.label+': '+ctx.raw.toLocaleString()+' ('+p+'%)'; } } } } }
});

<?php $pgLabels=json_encode(array_keys($programDist)); $pgValues=json_encode(array_values($programDist)); ?>
new Chart(document.getElementById('progChart'),{
    type:'bar',
    data:{ labels:<?= $pgLabels ?>, datasets:[{ label:'Enrolled', data:<?= $pgValues ?>, backgroundColor:['#52b788','#4a90d9','#f4a261','#e76f51','#a78bfa','#f59e0b','#06b6d4','#ec4899','#84cc16','#8b5cf6'].slice(0,<?= count($programDist) ?>), borderRadius:0, borderSkipped:false }] },
    options:{ indexAxis:'y', responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false}}, scales:{ x:{beginAtZero:true,grid:{color:'rgba(0,0,0,.05)'},ticks:{font:{size:10},color:'#888'}}, y:{grid:{display:false},ticks:{font:{size:10},color:'#555'}} } }
});

<?php $ageLabels=json_encode(array_keys($ageGroups)); $ageValues=json_encode(array_values($ageGroups)); ?>
new Chart(document.getElementById('ageChart'),{
    type:'bar',
    data:{ labels:<?= $ageLabels ?>, datasets:[{ label:'Residents', data:<?= $ageValues ?>, backgroundColor:['#93c5fd','#6ee7b7','#fcd34d','#f9a8d4'], borderRadius:0, borderSkipped:false }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false}}, scales:{ x:{grid:{display:false},ticks:{font:{size:10},color:'#555'}}, y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.05)'},ticks:{font:{size:10},color:'#888'}} } }
});

new Chart(document.getElementById('votingStatusChart'),{
    type:'doughnut',
    data:{
        labels:['SPG','MFA','Undecided','Other'],
        datasets:[{
            data:[<?= $totalSpg ?>,<?= $totalMfa ?>,<?= $totalUndecided ?>,<?= $totalOther ?>],
            backgroundColor:['#15803d','#b91c1c','#ffc107','#6c757d'],
            borderWidth:2, borderColor:'#fff', hoverOffset:6
        }]
    },
    options:{
        responsive:true, maintainAspectRatio:false, cutout:'65%',
        plugins:{
            legend:{display:false},
            tooltip:{ callbacks:{ label:function(ctx){ var t=<?= $totalSpg + $totalMfa + $totalUndecided + $totalOther ?>, p=t?Math.round(ctx.raw/t*100):0; return ctx.label+': '+ctx.raw.toLocaleString()+' ('+p+'%)'; } } }
        }
    }
});

<?php $occLabels = json_encode(array_keys($occupationTop), $jf); $occValues = json_encode(array_values($occupationTop)); ?>
new Chart(document.getElementById('occupationChart'),{
    type:'bar',
    data:{ labels:<?= $occLabels ?>, datasets:[{ label:'Residents', data:<?= $occValues ?>, backgroundColor:'#4a90d9', borderRadius:0, borderSkipped:false }] },
    options:{
        indexAxis:'y', responsive:true, maintainAspectRatio:false,
        plugins:{ legend:{display:false} },
        scales:{
            x:{ beginAtZero:true, grid:{color:'rgba(0,0,0,.05)'}, ticks:{font:{size:10},color:'#888'} },
            y:{ grid:{display:false}, ticks:{font:{size:10},color:'#555'} }
        }
    }
});

/* ── Household charts ── */
<?php
$hsLabels = json_encode(array_keys($hhSizeBuckets), $jf);
$hsValues = json_encode(array_values($hhSizeBuckets));
$hbLabels = json_encode(array_keys($hhBrgyTop), $jf);
$hbValues = json_encode(array_values($hhBrgyTop));
$hpLabels = json_encode(array_keys($hhPurokLabels), $jf);
$hpValues = json_encode(array_values($hhPurokLabels));
$rlLabels = json_encode(array_keys($relTop), $jf);
$rlValues = json_encode(array_values($relTop));
?>
const hhBarScales = (horizontal) => ({
    [horizontal ? 'x' : 'y']: { beginAtZero:true, grid:{color:'rgba(0,0,0,.05)'}, ticks:{font:{size:10},color:'#888', precision:0} },
    [horizontal ? 'y' : 'x']: { grid:{display:false}, ticks:{font:{size:10},color:'#555'} }
});

const barColors = ['#2e7de0', '#f4733a', '#12b886', '#f0a500', '#ee82b8', '#8b5cf6',
                   '#06b6d4', '#e5484d', '#84cc16', '#64748b', '#d946ef', '#0f766e'];

new Chart(document.getElementById('hhSizeChart'),{
    type:'bar',
    data:{ labels:<?= $hsLabels ?>, datasets:[{ label:'Households', data:<?= $hsValues ?>, backgroundColor:barColors, borderRadius:2, borderSkipped:false, maxBarThickness:32 }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false}}, scales:hhBarScales(false) }
});

new Chart(document.getElementById('hhBrgyChart'),{
    type:'bar',
    data:{ labels:<?= $hbLabels ?>, datasets:[{ label:'Households', data:<?= $hbValues ?>, backgroundColor:'#2e7de0', borderRadius:2, borderSkipped:false, maxBarThickness:22 }] },
    options:{ indexAxis:'y', responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false}}, scales:hhBarScales(true) }
});

new Chart(document.getElementById('hhPurokChart'),{
    type:'bar',
    data:{ labels:<?= $hpLabels ?>, datasets:[{ label:'Households', data:<?= $hpValues ?>, backgroundColor:'#2e7de0', borderRadius:2, borderSkipped:false, maxBarThickness:32 }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false}}, scales:hhBarScales(false) }
});

new Chart(document.getElementById('relChart'),{
    type:'doughnut',
    data:{
        labels:<?= $rlLabels ?>,
        datasets:[{
            data:<?= $rlValues ?>,
            backgroundColor:<?= json_encode(array_slice($relColors, 0, max(1, count($relTop)))) ?>,
            borderWidth:2, borderColor:'#fff', hoverOffset:6
        }]
    },
    options:{
        responsive:true, maintainAspectRatio:false, cutout:'60%',
        plugins:{
            legend:{display:false},
            tooltip:{ callbacks:{ label:function(ctx){ var t=<?= (int)$relTotal ?>, p=t?Math.round(ctx.raw/t*100):0; return ctx.label+': '+ctx.raw.toLocaleString()+' ('+p+'%)'; } } }
        }
    }
});

(function () {
    var timer;
    function resizeCharts() {
        Object.values(Chart.instances).forEach(function (c) { c.resize(); });
    }
    window.addEventListener('resize', function () {
        clearTimeout(timer);
        timer = setTimeout(resizeCharts, 100);
    });
    var pageBody = document.querySelector('.page-body');
    if (pageBody && window.ResizeObserver) {
        new ResizeObserver(function () {
            clearTimeout(timer);
            timer = setTimeout(resizeCharts, 50);
        }).observe(pageBody);
    }
})();
</script>

<!-- Generate Report modal (HTML + CSS + JS). Opened from the "Generate Report" item in the nav bar. -->
<?php include __DIR__ . '/../../includes/report_modal.php'; ?>

</body>
</html>