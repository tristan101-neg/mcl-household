<?php
require_once __DIR__ . '/../../includes/config.php';

$personId      = isset($_GET['id'])           ? (int) $_GET['id']           : null;
$householdId   = isset($_GET['household_id']) ? (int) $_GET['household_id'] : null;

if (!$personId && !$householdId) {
    echo "<div class='p-3'>Invalid request.</div>";
    exit;
}

try {
    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try { $db->query('SELECT 1'); } catch (PDOException $e) { $db = getDB(); }
} catch (PDOException $e) {
    echo "<div class='p-3 text-danger'>Database connection error: " . htmlspecialchars($e->getMessage()) . "</div>";
    exit;
}

if (!$personId && $householdId) {
    try {
        $r = $db->prepare("
            SELECT id FROM persons
            WHERE household_id = ?
            ORDER BY (relationship = 'Family Head') DESC, age DESC
            LIMIT 1
        ");
        $r->execute([$householdId]);
        $personId = $r->fetchColumn();
    } catch (PDOException $e) {
        echo "<div class='p-3 text-danger'>Lookup error: " . htmlspecialchars($e->getMessage()) . "</div>";
        exit;
    }
    if (!$personId) {
        echo "<div class='p-3'>No members found for this household.</div>";
        exit;
    }
}

try {
    $stmt = $db->prepare("
        SELECT
            p.*,
            p.name_ext,
            COALESCE(NULLIF(TRIM(h.barangay),         ''), NULLIF(TRIM(p.barangay),         '')) AS resolved_barangay,
            COALESCE(NULLIF(TRIM(h.city_municipality),''), NULLIF(TRIM(p.city_municipality),'')) AS resolved_city_mun,
            COALESCE(NULLIF(TRIM(h.province),         ''), NULLIF(TRIM(p.province),         '')) AS resolved_province
        FROM persons p
        LEFT JOIN households h ON h.id = p.household_id
        WHERE p.id = ?
        LIMIT 1
    ");
    $stmt->execute([$personId]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    echo "<div class='p-3 text-danger'>Query error: " . htmlspecialchars($e->getMessage()) . "</div>";
    exit;
}

if (!$person) {
    echo "<div class='p-3'>Person not found.</div>";
    exit;
}

$barangay = $person['resolved_barangay'] ?? '';
$city_mun = $person['resolved_city_mun'] ?? '';
$province = $person['resolved_province'] ?? '';

$members = [];
if (!empty($person['household_id'])) {
    try {
        $m = $db->prepare("
            SELECT
                p.id, p.last_name, p.first_name, p.middle_name, p.name_ext,
                p.relationship, p.sex, p.age, p.birthday, p.cellphone_no, p.course
            FROM persons p
            WHERE p.household_id = ?
            ORDER BY p.age DESC
        ");
        $m->execute([$person['household_id']]);
        $members = $m->fetchAll(PDO::FETCH_ASSOC);

        foreach ($members as &$mem) {
            try {
                $bStmt = $db->prepare("
                    SELECT program_name
                    FROM received_benefits
                    WHERE person_id = ?
                    ORDER BY date_received DESC
                ");
                $bStmt->execute([$mem['id']]);
                $mem['programs_received'] = $bStmt->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException $e) {
                $mem['programs_received'] = [];
            }
        }
        unset($mem);
    } catch (PDOException $e) {
        $members = [];
    }
}

$benefits = [];
try {
    $rb = $db->prepare("SELECT * FROM received_benefits WHERE person_id = ? ORDER BY date_received DESC");
    $rb->execute([$personId]);
    $benefits = $rb->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $benefits = [];
}

/* ── VOTER MAP ─────────────────────────────────────────────────────────
   voterMap[ "LASTNAME|FIRSTMIDDLEBLOB" ] = [ entry, entry, ... ]
   Name + extension (JR/SR/II/III/IV). The address is checked later, and only when a name has
   more than one voter.
   Voter DB credentials come from includes/config.php:
   VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS                          */
$normalize = fn(string $s): string =>
    preg_replace('/\s+/', ' ', strtoupper(trim($s)));

/** Extension words. (V is NOT included: it is a common middle initial.) */
$isSuffix = fn(string $w): bool =>
    (bool) preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $w);

/** Extension without dots/spaces, upper-case (JR., Jr → JR). */
$normExt = fn(string $s): string =>
    preg_replace('/[^A-Z0-9]/', '', strtoupper($s));

$makeBlob = fn(string $fn, string $mn): string =>
    preg_replace('/\s+/', '', $normalize($fn) . $normalize($mn));

/**
 * Name parts of a person for matching: [blob, ext, first, middle].
 * ext comes from name_ext; if that is empty, a JR/SR/II/III/IV typed at
 * the end of the first or middle name is used instead.
 * A person with an extension (JR) is a DIFFERENT person from one without.
 */
$personParts = function (array $p) use ($normalize, $normExt, $isSuffix, $makeBlob): array {
    $ext   = $normExt($p['name_ext'] ?? '');
    $strip = function (string $s) use ($normalize, $normExt, $isSuffix, &$ext): string {
        $t = array_values(array_filter(explode(' ', $normalize($s))));
        if ($t && $isSuffix(end($t))) {
            $x = $normExt(array_pop($t));
            if ($ext === '') $ext = $x;
        }
        return implode(' ', $t);
    };
    $mn = $strip($p['middle_name'] ?? '');
    $fn = $strip($p['first_name']  ?? '');
    return [$makeBlob($fn, $mn), $ext, $fn, $mn];
};

$voterMap = [];
if (defined('VOTER_DB_DSN')) {
    try {
        $voterDb = new PDO(
            VOTER_DB_DSN,
            VOTER_DB_USER,
            VOTER_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        // Only fetch voters whose last name appears on this page
        $lastNames = [];
        foreach (array_merge([$person], $members) as $r) {
            $ln = $normalize($r['last_name'] ?? '');
            if ($ln !== '') $lastNames[$ln] = true;
        }
        $lastNames = array_keys($lastNames);

        if (!empty($lastNames)) {
            $orConds = [];
            $vparams = [];
            foreach ($lastNames as $i => $ln) {
                $orConds[] = "fullname LIKE :ln{$i}";
                $vparams[":ln{$i}"] = $ln . ',%';
            }

            // No status filter here: a voter with a blank status must still
            // count when deciding whether a name is unique or duplicated.
            $vstmt = $voterDb->prepare("
                SELECT fullname, barangay, municipality, id_picture, voting_status
                FROM   citizens_master_list
                WHERE  (" . implode(' OR ', $orConds) . ")
            ");
            $vstmt->execute($vparams);
            $voters = $vstmt->fetchAll();

            foreach ($voters as $v) {
                $raw = $normalize($v['fullname'] ?? '');
                if ($raw === '') continue;

                if (strpos($raw, ',') !== false) {
                    [$last, $rest] = array_map('trim', explode(',', $raw, 2));
                } else {
                    $toks = array_values(array_filter(explode(' ', $raw)));
                    $last = array_pop($toks) ?? '';
                    $rest = implode(' ', $toks);
                }

                $rest   = str_replace(',', ' ', $rest);
                $tokens = array_values(array_filter(explode(' ', $rest)));
                $ext    = '';
                while (count($tokens) > 1 && $isSuffix(end($tokens))) {
                    $x = $normExt(array_pop($tokens));
                    if ($ext === '') $ext = $x;
                }

                $blobA = $makeBlob($tokens[0] ?? '', implode(' ', array_slice($tokens, 1)));
                $blobB = null;
                if (count($tokens) >= 2) {
                    $blobB = $makeBlob(
                        $tokens[0] . ' ' . $tokens[1],
                        implode(' ', array_slice($tokens, 2))
                    );
                }

                $entry = [
                    'status'  => $v['voting_status'] ?? null,
                    'picture' => $v['id_picture'] ?? '',
                    'brgy'    => $normalize($v['barangay']     ?? ''),
                    'mun'     => $normalize($v['municipality'] ?? ''),
                ];

                $lastKey = $normalize($last);

                $voterMap[$lastKey . '|' . $blobA . '|' . $ext][] = $entry;
                if ($blobB !== null && $blobB !== $blobA) {
                    $voterMap[$lastKey . '|' . $blobB . '|' . $ext][] = $entry;
                }
            }
        }
    } catch (Exception $e) {
        error_log('Voter DB error: ' . $e->getMessage());
        $voterMap = [];
    }
}

/* ── isVoter helper ─────────────────────────────────────────────────────
   1) Name found once          → use that voter's value (no address check).
   2) Name found two or more   → check address (barangay + municipality).
      - exactly one match            → use it.
      - several with the same status → use it.
      - otherwise                    → no status (never guess).          */
function isVoter(array $r, array $voterMap, callable $normalize, callable $personParts,
                 string $brgy = '', string $city = ''): array
{
    [$blob, $ext] = $personParts($r);
    $lastKey = $normalize($r['last_name'] ?? '');
    $brgyKey = $normalize($brgy ?: ($r['resolved_barangay']  ?? $r['barangay']          ?? ''));
    $munKey  = $normalize($city ?: ($r['resolved_city_mun']  ?? $r['city_municipality'] ?? ''));

    $candidates = $voterMap[$lastKey . '|' . $blob . '|' . $ext] ?? [];
    $entry      = null;

    if (count($candidates) === 1) {
        $entry = $candidates[0];
    } elseif (count($candidates) > 1) {
        $sameAddr = array_values(array_filter($candidates, fn($c) =>
            $c['brgy'] === $brgyKey && $c['mun'] === $munKey
        ));

        if (count($sameAddr) === 1) {
            $entry = $sameAddr[0];
        } elseif (count($sameAddr) > 1
                  && count(array_unique(array_column($sameAddr, 'status'))) === 1) {
            $entry = $sameAddr[0];
        }
    }

    $status = $entry['status'] ?? null;
    if (!in_array($status, ['Y', 'U', 'N'], true)) $status = null;

    return [
        'is_voter' => $status === 'Y',
        'status'   => $status,               // 'Y', 'U', 'N', or null (no match)
        'picture'  => $entry['picture'] ?? '',
    ];
}

/* ── Voter status ───────────────────────────────────────────────────── */
$personVoterData = isVoter($person, $voterMap, $normalize, $personParts, $barangay, $city_mun);
$personIsVoter   = $personVoterData['is_voter'];
$personVoterPic  = $personVoterData['picture'];

$memberVoterStatus = [];
foreach ($members as $mem) {
    $memberVoterStatus[$mem['id']] = isVoter($mem, $voterMap, $normalize, $personParts, $barangay, $city_mun);
}

/* ── Benefit badge ──────────────────────────────────────────────────── */
function benefitBadge(string $type): string {
    return match($type) {
        'Cash'        => 'bg-success text-white',
        'Goods'       => 'bg-primary text-white',
        'Food'        => 'bg-warning text-dark',
        'Medical'     => 'bg-danger text-white',
        'Educational' => 'bg-info text-dark',
        default       => 'bg-secondary text-white',
    };
}

/* ── Age from birthday ─────────────────────────────────────────────── */
function calculateAge(?string $birthday): string {
    if (empty($birthday)) return '';
    try {
        $bday  = new DateTime($birthday);
        $today = new DateTime('today');
        if ($bday > $today) return ''; // future date guard
        return (string) $today->diff($bday)->y;
    } catch (Exception $e) {
        return '';
    }
}

/* ── Initials + gender ──────────────────────────────────────────────── */
$headerInitials = strtoupper(
    substr($person['first_name'] ?? '', 0, 1) .
    substr($person['last_name']  ?? '', 0, 1)
);
$isFemale = strtolower($person['sex'] ?? '') === 'female';
?>

<style>
/* Everything is scoped to the modal so it can't leak into the page behind it.
   Same type scale as the list pages: Inter, .85rem body text, 1.15rem titles,
   muted labels, and the same breakpoints (991 / 767 / 575). */
#viewContent {
    font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
    color:#1e1e1e;
    -webkit-font-smoothing:antialiased;
}
#viewContent .modal-title { font-size:1.15rem; font-weight:600; line-height:1.3; }

/* Light border around the modal (not while the loader is showing) */
#viewModal .modal-content:has(#viewModalBody) { border:1px solid #dcdcde; }

/* Header with the flat close button: fills the right corner, red on hover (same as the Settings password and Edit modals) */
#viewContent .vm-head { padding:0 0 0 1rem; min-height:52px; align-items:stretch; }
#viewContent .vm-head .modal-title { align-self:center; padding:10px 12px 10px 0; }
.vm-close {
    flex:none; width:52px; min-height:51px; margin:0 0 0 auto; padding:0;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; line-height:1; color:#1e1e1e;
    background:transparent; border:0; cursor:pointer;
    border-top-right-radius:var(--bs-modal-inner-border-radius, 0);
    transition:background .12s, color .12s;
}
.vm-close:hover, .vm-close:focus-visible { background:#f11616; color:#fff; outline:none; }

#viewModalBody { font-size:.85rem; line-height:1.5; }
#viewModalBody h6 { font-size:.95rem; font-weight:600; margin-bottom:.5rem; }
#viewModalBody table { font-size:.85rem; line-height:1.5; }
#viewModalBody th { font-weight:600; letter-spacing:0; }
#viewModalBody td { text-align:center; font-weight:400; }
#viewModalBody tr.table-warning td { border-bottom:none !important; }

/* ── PERSONAL INFO TABLE ──
   One row per field, in this order: Birthday … Remarks (14 fields).
   Desktop (>=992px): two columns, filled top-to-bottom (fields 1-7 left, 8-14 right).
   Tablet and below (<=991px): one column in the same order. */
#viewModalBody .personal-info-left {
    display:block; margin-bottom:0; width:100%;
    border:1px solid #dcdcde;
    --bs-table-border-color:#dcdcde; --bs-border-color:#dcdcde;
}
#viewModalBody .personal-info-left > tbody { border-top:0 !important; }   /* Bootstrap's dark line above tbody */
#viewModalBody .personal-info-left tr { border:0 !important; }            /* Bootstrap adds top/bottom borders on tr = double lines */
#viewModalBody .personal-info-left th,
#viewModalBody .personal-info-left td {
    border:0 !important; border-bottom:1px solid #dcdcde !important;
    padding-left:.7rem !important;
}
#viewModalBody .personal-info-left th {
    white-space:nowrap; padding-right:10px; text-align:left;
    font-size:.82rem; font-weight:500; color:#6b6a66;
    border-right:1px solid #dcdcde !important;   /* line after the label */
}
/* Keep values on one line (script swaps long ones for a View button) */
#viewModalBody .personal-info-left td {
    min-width:0; max-width:none;
    overflow:hidden; text-overflow:ellipsis;
    white-space:nowrap; text-align:left; font-weight:500;
}

/* ── DESKTOP: two columns, top-to-bottom ── */
@media (min-width:992px) {
    #viewModalBody .personal-info-left { height:100%; }
    #viewModalBody .personal-info-left > tbody {
        display:grid; height:100%;
        grid-template-columns:max-content minmax(0,1fr) max-content minmax(0,1fr);
        grid-template-rows:repeat(7, minmax(2.1rem, 1fr));
    }
    #viewModalBody .personal-info-left tr { display:contents; }
    #viewModalBody .personal-info-left th,
    #viewModalBody .personal-info-left td { display:flex; align-items:center; }

    /* fields 1-7 → left pair, 8-14 → right pair */
    #viewModalBody .personal-info-left tr:nth-child(-n+7)  > th { grid-column:1; }
    #viewModalBody .personal-info-left tr:nth-child(-n+7)  > td { grid-column:2; }
    #viewModalBody .personal-info-left tr:nth-child(n+8)   > th { grid-column:3; border-left:1px solid #dcdcde !important; }
    #viewModalBody .personal-info-left tr:nth-child(n+8)   > td { grid-column:4; }

    #viewModalBody .personal-info-left tr:nth-child(1)  > * { grid-row:1; }
    #viewModalBody .personal-info-left tr:nth-child(2)  > * { grid-row:2; }
    #viewModalBody .personal-info-left tr:nth-child(3)  > * { grid-row:3; }
    #viewModalBody .personal-info-left tr:nth-child(4)  > * { grid-row:4; }
    #viewModalBody .personal-info-left tr:nth-child(5)  > * { grid-row:5; }
    #viewModalBody .personal-info-left tr:nth-child(6)  > * { grid-row:6; }
    #viewModalBody .personal-info-left tr:nth-child(7)  > * { grid-row:7; }
    #viewModalBody .personal-info-left tr:nth-child(8)  > * { grid-row:1; }
    #viewModalBody .personal-info-left tr:nth-child(9)  > * { grid-row:2; }
    #viewModalBody .personal-info-left tr:nth-child(10) > * { grid-row:3; }
    #viewModalBody .personal-info-left tr:nth-child(11) > * { grid-row:4; }
    #viewModalBody .personal-info-left tr:nth-child(12) > * { grid-row:5; }
    #viewModalBody .personal-info-left tr:nth-child(13) > * { grid-row:6; }
    #viewModalBody .personal-info-left tr:nth-child(14) > * { grid-row:7; }

    /* no bottom line on the last row of each column (table has its own border) */
    #viewModalBody .personal-info-left tr:nth-child(7)  > *,
    #viewModalBody .personal-info-left tr:nth-child(14) > * { border-bottom:0 !important; }
}

/* ── PHOTO + INFO ROW ── */
#viewModalBody .photo-info-row { display:flex; align-items:stretch; }
/* Double border: outer = thin, same color as the table (no right side: the table's left border is used);
   inner = .photo-frame. Gap between them = padding. */
#viewModalBody .photo-col {
    flex:0 0 22%; width:22%;
    min-height:260px;           /* photo height on desktop: raise/lower this. It also stretches to match the table. */
    border:1px solid #dcdcde; border-right:0;
    padding:6px; box-sizing:border-box;
    background:#fff;
}
@media (min-width:768px) {
    #viewModalBody .personal-info-left { height:100%; }
}

/* Photo frame: fills whatever height the row has (image never pushes the height) */
#viewModalBody .photo-col > .photo-frame {
    background:#fff; position:relative;
    border:1px solid #3b3535; box-sizing:border-box;   /* inner border */
}
#viewModalBody .photo-col > .photo-frame > div {
    position:absolute; inset:0;
}
#viewModalBody .photo-col > .photo-frame.has-img > img {
    position:absolute; inset:0;
    width:100% !important; height:100% !important;
    object-fit:cover !important;     /* fills the box, no gaps */
    object-position:center top;      /* keeps the head, crops only the bottom */
}

/* ── FAMILY / ASSISTANCE TABLES: scroll sideways instead of overflowing ── */
#viewModalBody .table-responsive .table,
#viewModalBody .table-responsive .table > :not(caption) > *,
#viewModalBody .table-responsive .table > :not(caption) > * > * { border-color:#dcdcde; }
#viewModalBody .table-responsive th { white-space:nowrap; font-size:.82rem; }
#viewModalBody .count-badge { font-size:.75rem; }

/* ── TABLET (768px–991px) ── */
@media (max-width:991px) {
    #viewModalBody, #viewModalBody table { font-size:.82rem; }
    #viewContent .modal-title { font-size:1.05rem; }

    /* Modal width: 90% of the screen (overrides Bootstrap's fixed max-width) */
    #viewModal .modal-dialog {
        width:90% !important; max-width:90% !important;
        margin-left:auto !important; margin-right:auto !important;
    }

    /* Personal info: one column (each label | value pair gets its own row) */
    #viewModalBody .personal-info-left,
    #viewModalBody .personal-info-left tbody { display:block; width:100%; }
    #viewModalBody .personal-info-left { height:auto; border:1px solid #dcdcde; }
    #viewModalBody .personal-info-left tr {
        display:grid; grid-template-columns:14rem minmax(0,1fr);
        border:0 !important;     /* Bootstrap's table-bordered adds top/bottom borders on tr = double lines */
    }
    #viewModalBody .personal-info-left th,
    #viewModalBody .personal-info-left td {
        width:auto; border:0 !important; border-bottom:1px solid #dcdcde !important;
        padding-top:.3rem; padding-bottom:.3rem;
    }
    #viewModalBody .personal-info-left td { max-width:none; min-width:0; }
    #viewModalBody .personal-info-left th { border-right:1px solid #dcdcde !important; }
    #viewModalBody .personal-info-left tr:last-child > :nth-last-child(-n+2) { border-bottom:0 !important; }
}

/* ── MOBILE: stack photo above the table (<768px) ── */
@media (max-width:767px) {
    #viewModalBody .photo-info-row { flex-direction:column; }

    #viewModalBody .photo-col {
        width:100% !important; flex:0 0 auto; min-height:0; margin-bottom:8px;
        border-right:1px solid #dcdcde;   /* photo sits above the table here, so close the frame */
    }
    #viewModalBody .photo-col > .photo-frame {
        flex:0 0 auto; width:100%;
        height:300px;             /* change this to make the photo taller or shorter */
    }
}

/* ── PHONE (<576px): label above value, values wrap ── */
@media (max-width:575px) {
    #viewModalBody { padding:.85rem; }
    #viewModalBody, #viewModalBody table { font-size:.8rem; }
    #viewContent .vm-head { padding-left:.85rem; }
    #viewContent .modal-title { font-size:.95rem; }
    #viewModalBody .photo-col > .photo-frame { height:240px; }
    #viewModalBody .count-badge { font-size:.7rem; padding-left:.6rem !important; padding-right:.6rem !important; }

    #viewModalBody .personal-info-left,
    #viewModalBody .personal-info-left tbody,
    #viewModalBody .personal-info-left tr,
    #viewModalBody .personal-info-left th,
    #viewModalBody .personal-info-left td { display:block; width:100%; height:auto; }
    #viewModalBody .personal-info-left tr { border-bottom:0; padding:0; }
    #viewModalBody .personal-info-left th,
    #viewModalBody .personal-info-left td { border:0 !important; padding:0 .7rem !important; }
    #viewModalBody .personal-info-left th { font-size:.7rem; color:#6b6a66; white-space:normal; padding-top:6px !important; }
    #viewModalBody .personal-info-left td {
        max-width:none; overflow:visible; white-space:normal;
        word-break:break-word; min-height:1.4em;
        border-bottom:1px solid #dcdcde !important; padding-bottom:6px !important;
    }
}
</style>

<!-- MODAL HEADER -->
<div class="modal-header vm-head text-dark" style="background-color: #ffffff; border-bottom: 1px solid #dcdcde;">
<?php $personVoterStatus = $personVoterData['status'] ?? null; ?>

    <h5 class="modal-title" style="word-break:break-word;min-width:0;">
        <?= htmlspecialchars(
            $person['last_name']           . ', ' .
            $person['first_name']          . ' '  .
            ($person['middle_name'] ?? '') . ' '  .
            ($person['name_ext']    ?? '')
        ) ?>

        <?php if ($personVoterStatus === 'Y'): ?>
            <span style="
                display:inline-flex;align-items:center;gap:4px;
                background:rgba(16,185,129,.15);
                border:1px solid rgba(16,185,129,.6);
                border-radius:20px;padding:2px 10px;
                font-size:.7rem;font-weight:700;letter-spacing:.5px;
                color:#065f46;vertical-align:middle;margin-left:8px;">
                <i class="bi bi-patch-check-fill"></i> SPG
            </span>
        <?php elseif ($personVoterStatus === 'U'): ?>
            <span style="
                display:inline-flex;align-items:center;gap:4px;
                background:rgba(255,193,7,.2);
                border:1px solid rgba(255,193,7,.7);
                border-radius:20px;padding:2px 10px;
                font-size:.7rem;font-weight:700;letter-spacing:.5px;
                color:#92400e;vertical-align:middle;margin-left:8px;">
                <i class="bi bi-question-circle-fill"></i> UNDECIDED
            </span>
        <?php elseif ($personVoterStatus === 'N'): ?>
            <span style="
                display:inline-flex;align-items:center;gap:4px;
                background:rgba(220,53,69,.12);
                border:1px solid rgba(220,53,69,.6);
                border-radius:20px;padding:2px 10px;
                font-size:.7rem;font-weight:700;letter-spacing:.5px;
                color:#842029;vertical-align:middle;margin-left:8px;">
                <i class="bi bi-x-circle-fill"></i> MFA
            </span>
        <?php endif; ?>
    </h5>
    <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
</div>

<!-- MODAL BODY -->
<div class="modal-body" id="viewModalBody" style="opacity:0;transition:opacity 0.3s ease;max-height:70vh;overflow-y:auto;background-color:#ffffff;">

    <!-- PERSONAL INFO -->
    <h6 class="fw-bold mb-2">PERSONAL INFO</h6>

    <div class="photo-info-row" style="gap:0;margin-bottom:1rem;">

        <!-- LEFT: photo -->
        <div class="photo-col" style="display:flex;flex-direction:column;">
            <?php
            if (!defined('VOTER_PIC_DIR')) {
                define('VOTER_PIC_DIR', '/home/u562908097/domains/mclcares.com/public_html/sub_domain_office/assets/img/id-picture/');
            }

            // 1) MCL (voter) picture — only if the file really exists
            $voterPicFile = '';
            if (!empty($personVoterPic)) {
                $candidate = basename($personVoterPic);
                if (preg_match('/\.(jpe?g|png|gif|webp)$/i', $candidate)
                    && file_exists(VOTER_PIC_DIR . $candidate)) {
                    $voterPicFile = $candidate;
                }
            }

            // 2) RES-IMG (own profile image)
            $ownProfileImg = trim($person['profile_image'] ?? '');
            $hasVoterImage = $voterPicFile !== '';
            $hasOwnImage   = !$hasVoterImage && $ownProfileImg !== '';
            $hasImage      = $hasVoterImage || $hasOwnImage;

            $photoSrc = $hasVoterImage
                ? '../residents/img_proxy.php?f=' . urlencode($voterPicFile)
                : ($hasOwnImage
                    ? '/assets/res-img/' . urlencode($ownProfileImg)
                    : '');

            // 3) Fallback: male / female icon
            $placeholderImage = $isFemale
                ? '../../assets/icon/female.png'
                : '../../assets/icon/male.png';

            ?>

            <!-- Photo -->
            <div class="photo-frame<?= $hasImage ? ' has-img' : '' ?>" style="
                flex:1 1 0;
                overflow:hidden;
                position:relative;
            ">
            <?php if ($hasImage): ?>
                <img
                    src="<?= htmlspecialchars($photoSrc) ?>"
                    alt="<?= htmlspecialchars($headerInitials) ?>"
                    style="width:100%;height:100%;object-fit:cover;"
                    onerror="
                        this.style.display='none';
                        this.parentElement.classList.remove('has-img');
                        this.nextElementSibling.style.display='flex';
                    "
                >
                <div style="display:none;align-items:center;justify-content:center;">
                    <img src="<?= $placeholderImage ?>" alt="No Image" style="width:100%;height:100%;object-fit:cover;">
                </div>
            <?php else: ?>
                <div style="display:flex;align-items:center;justify-content:center;">
                    <img src="<?= $placeholderImage ?>" alt="No Image" style="width:100%;height:100%;object-fit:cover;">
                </div>
            <?php endif; ?>
            </div>
        </div>

        <!-- RIGHT: info table (two columns on desktop, one on tablet and below) -->
        <div style="flex:1;min-width:0;display:flex;">
            <table class="table table-bordered table-sm align-middle mb-0 personal-info-left">
                <tr><th>BIRTHDAY</th><td><?= !empty($person['birthday']) ? date('m/d/Y', strtotime($person['birthday'])) : '' ?></td></tr>
                <tr><th>AGE</th><td><?= htmlspecialchars(calculateAge($person['birthday'] ?? null)) ?></td></tr>
                <tr><th>CIVIL STATUS</th><td><?= htmlspecialchars($person['civil_status'] ?? '') ?></td></tr>
                <tr><th>GENDER</th><td><?= htmlspecialchars($person['sex'] ?? '') ?></td></tr>
                <tr><th>EDUCATIONAL ATTAINMENT</th><td><?= htmlspecialchars($person['educational_attainment'] ?? '') ?></td></tr>
                <tr><th>COURSE / STRAND</th><td><?= htmlspecialchars($person['course'] ?? '') ?></td></tr>
                <tr><th>CELLPHONE NO.</th><td><?= htmlspecialchars($person['cellphone_no'] ?? '') ?></td></tr>
                <tr><th>OCCUPATION</th><td><?= htmlspecialchars($person['occupation'] ?? '') ?></td></tr>
                <tr><th>MUNICIPALITY</th><td><?= htmlspecialchars($city_mun) ?></td></tr>
                <tr><th>BARANGAY</th><td><?= htmlspecialchars($barangay) ?></td></tr>
                <tr><th>PUROK / STREET</th><td><?= htmlspecialchars($person['purok'] ?? '') ?></td></tr>
                <tr><th>MASTERLIST NO.</th><td><?= htmlspecialchars($person['masterlist_number'] ?? '') ?></td></tr>
                <tr><th>PRECINCT NO.</th><td><?= htmlspecialchars($person['precinct_number'] ?? '') ?></td></tr>
                <tr><th>REMARKS</th><td><?= htmlspecialchars($person['remarks'] ?? '') ?></td></tr>
            </table>
        </div>

    </div>

    <!-- RECEIVED BENEFITS -->
    <h6 class="fw-bold mb-2">RECEIVED ASSISTANCE</h6>
    <?php if ($benefits): ?>
        <div class="table-responsive">
        <table class="table table-bordered table-sm mb-3">
            <thead class="table-primary">
                <tr>
                    <th class="text-center">PROGRAM NAME</th>
                    <th class="text-center">ASSISTANCE TYPE</th>
                    <th class="text-center">AMOUNT</th>
                    <th class="text-center">DATE RECEIVED</th>
                    <th class="text-center">REMARKS</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($benefits as $b): ?>
                    <tr>
                        <td class="text-center"><?= htmlspecialchars($b['program_name']) ?></td>
                        <td class="text-center" style="padding:0;vertical-align:middle;">
                            <?= htmlspecialchars(ucwords(strtolower($b['benefit_type']))) ?>
                        </td>
                        <td class="text-center">
                            <?= $b['amount'] !== null ? '₱ ' . number_format($b['amount'], 2) : '-' ?>
                        </td>
                        <td class="text-center">
                            <?= !empty($b['date_received']) ? date('m/d/Y', strtotime($b['date_received'])) : '-' ?>
                        </td>
                        <td class="text-center" style="vertical-align:middle;">
                            <?php $rm = trim($b['remarks'] ?? ''); ?>
                            <?php if ($rm !== ''): ?>
                              <button type="button"
                                      class="btn btn-sm btn-outline-primary view-remarks-btn py-0"
                                      style="white-space:nowrap;"
                                      data-program="<?= htmlspecialchars($b['program_name'] ?? '') ?>"
                                      data-remarks="<?= htmlspecialchars($rm) ?>">
                                  <i class="bi bi-chat-left-text"></i> View
                              </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php else: ?>
        <p class="text-muted small mb-3">No benefits recorded for this person.</p>
    <?php endif; ?>

    <!-- FAMILY MEMBERS -->
    <?php if ($members): ?>

        <?php
        $spgCount = 0;
        $mfaCount = 0;
        foreach ($members as $mem) {
            $st = $memberVoterStatus[$mem['id']]['status'] ?? null;
            if ($st === 'Y') $spgCount++;
            elseif ($st === 'N') $mfaCount++;
        }
        ?>
        <div class="d-flex align-items-center flex-wrap gap-1 mb-2">
            <h6 class="fw-bold mb-0">FAMILY MEMBERS:</h6>
            <span class="fw-bold text-dark" style="font-size:.95rem;line-height:1.5;">
                <?= count($members) ?>
            </span>

            <div class="d-flex align-items-center gap-1 ms-auto">
                <?php if ($spgCount > 0): ?>
                <span class="badge count-badge bg-success px-3 py-1 rounded-0">
                    <i class="bi bi-patch-check-fill me-1"></i><?= $spgCount ?> SPG
                </span>
                <?php endif; ?>
                <?php if ($mfaCount > 0): ?>
                <span class="badge count-badge px-3 py-1 rounded-0" style="background: #e63443;color:#fff;">
                    <i class="bi bi-x-circle-fill me-1"></i><?= $mfaCount ?> MFA
                </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered table-sm mb-0">
                <thead class="table-primary">
                    <tr>
                        <th>NAME</th>
                        <th class="text-center">RELATIONSHIP</th>
                        <th class="text-center">GENDER</th>
                        <th class="text-center">AGE</th>
                        <th class="text-center">VOTING STATUS</th>
                        <th class="text-center">RECEIVED ASSISTANCE</th>
                        <th class="text-center" style="width:48px;">VIEW</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($members as $mem): ?>
                        <?php $isCurrent = ($mem['id'] == $person['id']); ?>
                        <tr class="<?= $isCurrent ? 'table-warning' : '' ?>">

                            <td class="text-start">
                                <?= htmlspecialchars(trim(
                                    $mem['last_name']           . ', ' .
                                    $mem['first_name']          . ' '  .
                                    ($mem['middle_name'] ?? '') . ' '  .
                                    ($mem['name_ext']   ?? '')
                                )) ?>
                            </td>

                            <td class="text-center"><?= htmlspecialchars($mem['relationship']) ?></td>
                            <td class="text-center"><?= htmlspecialchars($mem['sex']) ?></td>
                            <td class="text-center"><?= htmlspecialchars(calculateAge($mem['birthday'] ?? null)) ?></td>

                            <td class="text-center">
                                <?php $vs = $memberVoterStatus[$mem['id']]['status'] ?? null; ?>
                                <?php if ($vs === 'Y'): ?>
                                    <span style="display:inline-flex;align-items:center;justify-content:center;
                                                width:1.15rem;height:1.15rem;border-radius:50%;
                                                background:#198754;color:#fff;font-size:.7rem;font-weight:700;line-height:1;"
                                        title="Registered Voter">
                                        <i class="bi bi-check-lg"></i>
                                    </span>
                                <?php elseif ($vs === 'U'): ?>
                                    <span style="display:inline-flex;align-items:center;justify-content:center;
                                                width:1.15rem;height:1.15rem;border-radius:50%;
                                                background:#ffc107;color:#fff;font-size:.7rem;font-weight:700;line-height:1;"
                                        title="Undecided">
                                        ?
                                    </span>
                                <?php elseif ($vs === 'N'): ?>
                                    <span style="display:inline-flex;align-items:center;justify-content:center;
                                                width:1.15rem;height:1.15rem;border-radius:50%;
                                                background:#dc3545;color:#fff;font-size:.7rem;font-weight:700;line-height:1;"
                                        title="MFA">
                                        <i class="bi bi-x-lg"></i>
                                    </span>
                                <?php else: ?>
                                  <i class="bi bi-x-circle text-secondary"
                                    style="font-size:1.15rem;line-height:1;opacity:.4;" title="Not a Voter"></i>
                                <?php endif; ?>
                            </td>

                            <td class="text-center">
                                <?php if (!empty($mem['programs_received'])): ?>
                                    <?php foreach ($mem['programs_received'] as $prog): ?>
                                        <span class="badge bg-warning me-1 mb-1 text-dark" style="border-radius:12px;">
                                            <?= htmlspecialchars(trim($prog)) ?>
                                        </span>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span class="text-muted"></span>
                                <?php endif; ?>
                            </td>

                            <td class="text-center">
                                <input type="radio"
                                       name="member_select"
                                       class="form-check-input member-radio"
                                       style="width:1.1rem;height:1.1rem;cursor:pointer;"
                                       data-id="<?= $mem['id'] ?>"
                                       <?= $isCurrent ? 'checked' : '' ?>>
                            </td>

                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

    <?php endif; ?>

</div><!-- /modal-body -->

<script>
    setTimeout(() => {
        const body = document.getElementById('viewModalBody');
        if (body) body.style.opacity = '1';
    }, 50);
</script>

<script>
function getModalTarget() {
    return document.getElementById('viewContent');
}

/* MCL loader: the logo with the bar running around it (MCL_LOADER_SVG comes from navbar.php).
   The .mcl-loader class makes navbar's CSS turn the modal box see-through while it shows. */
function mclLoaderHtml() {
    const svg = (typeof MCL_LOADER_SVG !== 'undefined')
        ? MCL_LOADER_SVG
        : '<div class="spinner-border text-light"></div>';
    return '<div class="d-flex justify-content-center align-items-center mcl-loader" style="height:260px;background:transparent;">' + svg + '</div>';
}

(function () {
    if (window._memberRadioHandler) {
        document.removeEventListener('change', window._memberRadioHandler);
    }
    window._memberRadioHandler = function (e) {
        const radio = e.target;
        if (!radio.matches('.member-radio') || !radio.checked) return;
        const newId  = radio.dataset.id;
        const target = getModalTarget();
        if (!target) return;
        target.innerHTML = mclLoaderHtml();   // switching members: MCL logo loader
        fetch('/backend/residents/view.php?id=' + newId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(r => r.text())
            .then(html => {
                target.innerHTML = html;
                target.querySelectorAll('script').forEach(function (oldScript) {
                    const s = document.createElement('script');
                    s.textContent = oldScript.textContent;
                    oldScript.parentNode.replaceChild(s, oldScript);
                });
            })
            .catch(() => {
                target.innerHTML = `
                    <div class="p-5 text-center text-danger">
                        <i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>
                        Failed to load record.
                    </div>`;
            });
    };
    document.addEventListener('change', window._memberRadioHandler);
})();

(function () {
    if (window._editFromViewHandler) {
        document.removeEventListener('click', window._editFromViewHandler);
    }
    window._editFromViewHandler = function (e) {
        const btn = e.target.closest('#editFromViewBtn');
        if (!btn) return;
        const personId = btn.dataset.personId;
        const target   = getModalTarget();
        if (!target) return;
        target.innerHTML = mclLoaderHtml();
        fetch('add.php?edit=' + personId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(r => r.text())
            .then(html => { target.innerHTML = html; })
            .catch(() => {
                target.innerHTML = `
                    <div class="p-5 text-center text-danger">
                        <i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>
                        Failed to load edit form.
                    </div>`;
            });
    };
    document.addEventListener('click', window._editFromViewHandler);
})();
</script>

<script>
(function () {
    if (window._remarksHandler) document.removeEventListener('click', window._remarksHandler);
    if (window._piResizeHandler) window.removeEventListener('resize', window._piResizeHandler);

    function closeOverlay() {
        const o = document.getElementById('remarksOverlay');
        if (o) o.remove();
        document.removeEventListener('keydown', escHandler);
    }
    function escHandler(e) { if (e.key === 'Escape') { e.stopPropagation(); closeOverlay(); } }

    function showOverlay(titleText, text) {
        closeOverlay();

        const overlay = document.createElement('div');
        overlay.id = 'remarksOverlay';
        overlay.style.cssText =
            'position:fixed;inset:0;z-index:2000;background:rgba(0,0,0,.5);' +
            'display:flex;align-items:center;justify-content:center;padding:16px;';

        const box = document.createElement('div');
        box.style.cssText =
            'background:#fff;border-radius:8px;width:100%;max-width:520px;' +
            'max-height:80vh;display:flex;flex-direction:column;overflow:hidden;' +
            "font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;font-size:.85rem;";

        const head = document.createElement('div');
        head.style.cssText =
            'background:#0073ea;color:#fff;padding:0 0 0 16px;display:flex;' +
            'justify-content:space-between;align-items:stretch;min-height:48px;';
        const title = document.createElement('strong');
        title.style.cssText = 'font-size:.95rem;align-self:center;padding:10px 12px 10px 0;';
        title.textContent = titleText;
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'vm-close';
        x.style.color = '#fff';
        x.setAttribute('aria-label', 'Close');
        x.innerHTML = '<i class="bi bi-x-lg"></i>';
        x.addEventListener('click', closeOverlay);
        head.append(title, x);

        const body = document.createElement('div');
        body.style.cssText = 'padding:16px;overflow-y:auto;max-height:300px;white-space:pre-wrap;word-break:break-word;';
        body.textContent = text;

        box.append(head, body);
        overlay.appendChild(box);
        overlay.addEventListener('click', ev => { if (ev.target === overlay) closeOverlay(); });
        document.body.appendChild(overlay);
        document.addEventListener('keydown', escHandler);
    }

    // Swap values that don't fit on one line for a "View" button
    function markTruncated() {
        document.querySelectorAll('.personal-info-left td').forEach(td => {
            if (td.dataset.full === undefined) td.dataset.full = td.textContent.trim();
            const full = td.dataset.full;
            if (full === '') return;

            td.textContent = full;   // restore so it can be measured fresh

            if (td.scrollWidth > td.clientWidth) {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm btn-outline-primary pi-view-btn py-0';
                b.style.whiteSpace = 'nowrap';
                b.innerHTML = '<i class="bi bi-chat-left-text"></i> View';
                td.textContent = '';
                td.appendChild(b);
            }
        });
    }
    window._piResizeHandler = markTruncated;
    window.addEventListener('resize', markTruncated);
    setTimeout(markTruncated, 100);   // after the modal fades in and fonts settle

    window._remarksHandler = function (e) {
        // Remarks button in the assistance table
        const btn = e.target.closest('.view-remarks-btn');
        if (btn) {
            showOverlay('Remarks' + (btn.dataset.program ? ' — ' + btn.dataset.program : ''),
                        btn.dataset.remarks);
            return;
        }
        // "View" button replacing a long personal info value
        const pi = e.target.closest('.pi-view-btn');
        if (pi) {
            const td    = pi.closest('td');
            const label = (td.previousElementSibling?.textContent || 'Details').replace(/:\s*$/, '');
            showOverlay(label, td.dataset.full || '');
        }
    };
    document.addEventListener('click', window._remarksHandler);
})();
</script>