<?php
ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

error_log('SESSION user_id = ' . ($_SESSION['user_id'] ?? 'NULL'));

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

// ── Editing? ──────────────────────────────────────────────────────────────────
$editId  = intval($_GET['edit'] ?? 0);
$editing = false;
$person  = [];

if ($editId) {
    $db   = getDB();
    $stmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
    $stmt->execute([$editId]);
    $person = $stmt->fetch();
    if ($person) $editing = true;
}

// ── Pre-linked household ──────────────────────────────────────────────────────
// ── Pre-linked household ──────────────────────────────────────────────────────
$linkedHousehold    = null;
$linkedHead         = null;
$householdIdFromUrl = intval($_GET['household_id'] ?? 0);

// ── Fetch the household address from URL param ────────────────────────────────
if ($householdIdFromUrl && !$editing) {
    $db = getDB();

    // Get household address
    $hhStmt = $db->prepare("SELECT * FROM households WHERE id = ?");
    $hhStmt->execute([$householdIdFromUrl]);
    $linkedHousehold = $hhStmt->fetch() ?: null;

    // Get the family head of that household
    $hdStmt = $db->prepare("
        SELECT * FROM persons
        WHERE household_id = ? AND relationship = 'Family Head'
        LIMIT 1
    ");
    $hdStmt->execute([$householdIdFromUrl]);
    $linkedHead = $hdStmt->fetch() ?: null;
}

// ── Existing relationships ────────────────────────────────────────────────────
$existingRels = [];
$hasSpouse    = false;
$hasHead      = false;
$memberCount  = 0;

if ($householdIdFromUrl && !$editing) {
    $db = getDB();
    $relStmt = $db->prepare("SELECT relationship FROM persons WHERE household_id = ?");
    $relStmt->execute([$householdIdFromUrl]);
    $existingRels = array_column($relStmt->fetchAll(), 'relationship');
    $hasSpouse    = in_array('Spouse', $existingRels);
    $hasHead      = in_array('Family Head', $existingRels);
    $memberCount  = count($existingRels);
}

// In edit mode, load existing rels from the person's household
if ($editing && !empty($person['household_id'])) {
    $db = getDB();
    $relStmt = $db->prepare("SELECT relationship FROM persons WHERE household_id = ? AND id != ?");
    $relStmt->execute([$person['household_id'], $editId]);
    $existingRels = array_column($relStmt->fetchAll(), 'relationship');
    $hasSpouse    = in_array('Spouse', $existingRels);
    $hasHead      = in_array('Family Head', $existingRels);
    $memberCount  = count($existingRels) + 1;
}

$householdHasHead = $hasHead;

// ── Determine if the person being edited is a Family Head ─────────────────────
$isPersonFamilyHead = ($editing && ($person['relationship'] ?? '') === 'Family Head');

// ── Determine if the person being edited is a Spouse ─────────────────────────
$isPersonSpouse = ($editing && ($person['relationship'] ?? '') === 'Spouse');

// ── Handle POST ───────────────────────────────────────────────────────────────
$success          = false;
$errors           = [];
$newHHId          = null;
$splitHappened    = false;
$dupHeadSeparated = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $relationship = $_POST['relationship'] ?? 'Family Head';
    $lastName     = strtoupper(trim($_POST['last_name']  ?? ''));
    $firstName    = strtoupper(trim($_POST['first_name'] ?? ''));
    $sex          = $_POST['sex'] ?? '';

    if (!$lastName)  $errors[] = 'Last name is required.';
    if (!$firstName) $errors[] = 'First name is required.';
    if (!$sex)       $errors[] = 'Sex is required.';

    $province = strtoupper(trim($_POST['province']          ?? ''));
    $city     = strtoupper(trim($_POST['city_municipality'] ?? ''));
    $barangay = strtoupper(trim($_POST['barangay']          ?? ''));
    $purok    = strtoupper(trim($_POST['purok']             ?? ''));

    $householdId = null;

    if ($relationship === 'Family Head') {
        if (!$province) $errors[] = 'Province is required for a Family Head.';
        if (!$city)     $errors[] = 'City/Municipality is required for a Family Head.';
        if (!$barangay) $errors[] = 'Barangay is required for a Family Head.';
    } elseif ($relationship === 'Other') {
        $householdId = intval($_POST['household_id'] ?? 0) ?: null;
    } else {
        $householdId = intval($_POST['household_id'] ?? 0);
        if (!$householdId) $errors[] = 'Please search and select a Family Head.';
    }

    $birthday = $_POST['birthday'] ?: null;
    $age      = intval($_POST['age'] ?? 0);
    if ($birthday && !$age) {
        $diff = (new DateTime($birthday))->diff(new DateTime());
        $age  = $diff->y;
    }

    if (empty($errors)) {
        $db    = getDB();
        $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);

        try {
            $db->beginTransaction();

            // ── Capture old values BEFORE any changes ─────────────────────────
            $oldPersonValues = null;
            if ($editing) {
                $snapStmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
                $snapStmt->execute([$editId]);
                $oldPersonValues = $snapStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            // ── Capture old benefits BEFORE delete+reinsert ───────────────────
            $oldBenefits = [];
            if ($editing && isset($_POST['program_name'])) {
                $obStmt = $db->prepare("SELECT * FROM received_benefits WHERE person_id = ? ORDER BY id ASC");
                $obStmt->execute([$editId]);
                $oldBenefits = $obStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            // ══ FEATURE 2 CHECK: Spouse being promoted to Family Head ════════
            $originalRelationship = $person['relationship'] ?? '';
            $originalHouseholdId  = intval($person['household_id'] ?? 0);
            $isSpousePromotion    = $editing
                                && $originalRelationship === 'Spouse'
                                && $relationship         === 'Family Head';

            if ($isSpousePromotion) {
                $origHeadStmt = $db->prepare("
                    SELECT id FROM persons
                    WHERE household_id = ? AND relationship = 'Family Head' AND id != ?
                    LIMIT 1
                ");
                $origHeadStmt->execute([$originalHouseholdId, $editId]);
                $origHead = $origHeadStmt->fetch();

                if ($origHead) {
                    $db->prepare("
                        INSERT INTO households (province, city_municipality, barangay)
                        VALUES (?, ?, ?)
                    ")->execute([$province, $city, $barangay]);
                    $newSplitHHId = (int)$db->lastInsertId();

                    $householdId   = $newSplitHHId;
                    $splitHappened = true;
                }
            }

            if ($relationship === 'Family Head' && !$isSpousePromotion) {
                if ($editing && $person['household_id']) {
                    $db->prepare("UPDATE households SET province=?, city_municipality=?, barangay=? WHERE id=?")
                    ->execute([$province, $city, $barangay, $person['household_id']]);
                    $householdId = $person['household_id'];

                    $db->prepare("
                        UPDATE persons
                        SET province = ?, city_municipality = ?, barangay = ?
                        WHERE household_id = ? AND id != ?
                    ")->execute([$province, $city, $barangay, $householdId, $editId]);

                } else {
                    $db->prepare("INSERT INTO households (province, city_municipality, barangay) VALUES (?,?,?)")
                    ->execute([$province, $city, $barangay]);
                    $householdId = (int)$db->lastInsertId();
                }
            } else {
                if ($householdId && (!$province || !$city || !$barangay)) {
                    $hStmt = $db->prepare("SELECT * FROM households WHERE id = ?");
                    $hStmt->execute([$householdId]);
                    $hh = $hStmt->fetch();
                    if ($hh) {
                        if (!$province) $province = $hh['province'];
                        if (!$city)     $city     = $hh['city_municipality'];
                        if (!$barangay) $barangay = $hh['barangay'];
                    }
                }
            }

            $fields = [
                'household_id'           => $householdId,
                'province'               => $province,
                'city_municipality'      => $city,
                'barangay'               => $barangay,
                'purok'                  => $purok,
                'last_name'              => $lastName,
                'first_name'             => $firstName,
                'middle_name'            => strtoupper(trim($_POST['middle_name'] ?? '')),
                'name_ext'               => strtoupper(trim($_POST['name_ext']    ?? '')),
                'sex'                    => $sex,
                'civil_status'           => strtoupper(trim($_POST['civil_status'] ?? '')),
                'birthday'               => $birthday,
                'age'                    => $age,
                'educational_attainment' => strtoupper(trim($_POST['educational_attainment'] ?? '')),
                'occupation'             => strtoupper(trim($_POST['occupation']    ?? '')),
                'cellphone_no'           => trim($_POST['cellphone_no']             ?? ''),
                'course'                 => strtoupper(trim($_POST['course']        ?? '')),
                'religion'               => strtoupper(trim($_POST['religion']      ?? '')),
                'status'                 => strtoupper(trim($_POST['status']        ?? '')),
                'remarks'                => trim($_POST['remarks'] ?? ''),
                'relationship'           => $relationship,
            ];

            if ($editing) {
                $sets = implode(', ', array_map(fn($k) => "`$k` = :$k", array_keys($fields)));
                $db->prepare("UPDATE persons SET $sets WHERE id = :_id")
                ->execute(array_merge($fields, [':_id' => $editId]));
                $personId = $editId;
                $newHHId  = $householdId;

                // ── Log the person UPDATE ─────────────────────────────────────
                $audit->logUpdate('persons', $personId, $oldPersonValues ?? [], $fields);

            } else {
                $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($fields)));
                $phs  = implode(', ', array_map(fn($k) => ":$k",  array_keys($fields)));
                $db->prepare("INSERT INTO persons ($cols) VALUES ($phs)")->execute($fields);
                $personId = (int)$db->lastInsertId();
                $newHHId  = $householdId;

                // ── Log the person INSERT ─────────────────────────────────────
                $audit->logInsert('persons', $personId, $fields);
            }

            // ══ FEATURE 1: Detect & fix duplicate Family Heads ═══════════════
            if ($relationship === 'Family Head' && !$isSpousePromotion && $householdId) {
                $dupStmt = $db->prepare("
                    SELECT id, first_name, last_name, province, city_municipality, barangay
                    FROM persons
                    WHERE household_id = ? AND relationship = 'Family Head' AND id != ?
                    LIMIT 1
                ");
                $dupStmt->execute([$householdId, $personId]);
                $dupHead = $dupStmt->fetch();

                if ($dupHead) {
                    $db->prepare("
                        INSERT INTO households (province, city_municipality, barangay)
                        VALUES (?, ?, ?)
                    ")->execute([
                        $dupHead['province'],
                        $dupHead['city_municipality'],
                        $dupHead['barangay'],
                    ]);
                    $dupNewHHId = (int)$db->lastInsertId();

                    $db->prepare("
                        UPDATE persons SET household_id = ? WHERE id = ?
                    ")->execute([$dupNewHHId, $dupHead['id']]);

                    // ── Log the duplicate head being moved ────────────────────
                    $audit->logUpdate('persons', (int)$dupHead['id'],
                        ['household_id' => $householdId],
                        ['household_id' => $dupNewHHId]
                    );

                    $dupHeadSeparated = true;
                    $dupHeadName = strtoupper($dupHead['first_name'] . ' ' . $dupHead['last_name']);
                }
            }

            // ══ Benefits ══════════════════════════════════════════════════════
            if (isset($_POST['program_name'])) {
                $db->prepare("DELETE FROM received_benefits WHERE person_id = ?")->execute([$personId]);

                $bStmt = $db->prepare("
                    INSERT INTO received_benefits
                        (person_id, program_name, benefit_type, description, amount, date_received, remarks)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                $programs    = $_POST['program_name'];
                $types       = $_POST['benefit_type'];
                $amounts     = $_POST['amount'];
                $dates       = $_POST['date_received'];
                $descs       = $_POST['description']     ?? [];
                $remks       = $_POST['benefit_remarks'] ?? [];
                $newBenefits = [];

                for ($i = 0; $i < count($programs); $i++) {
                    $prog = trim($programs[$i] ?? '');
                    if ($prog === '') continue;
                    $bStmt->execute([
                        $personId, $prog,
                        trim($types[$i]   ?? ''),
                        trim($descs[$i]   ?? ''),
                        trim($amounts[$i] ?? '') ?: null,
                        trim($dates[$i]   ?? '') ?: null,
                        trim($remks[$i]   ?? ''),
                    ]);
                    $newBenefits[] = [
                        'program_name' => $prog,
                        'benefit_type' => trim($types[$i]   ?? ''),
                        'description'  => trim($descs[$i]   ?? ''),
                        'amount'       => trim($amounts[$i] ?? '') ?: null,
                        'date_received'=> trim($dates[$i]   ?? '') ?: null,
                        'remarks'      => trim($remks[$i]   ?? ''),
                    ];
                }

                // ── Log benefits change ───────────────────────────────────────
                // Only log if something actually changed
                $oldBenefitsSummary = array_map(fn($b) => [
                    'program_name'  => $b['program_name'],
                    'benefit_type'  => $b['benefit_type'],
                    'amount'        => $b['amount'],
                    'date_received' => $b['date_received'],
                ], $oldBenefits);

                $newBenefitsSummary = array_map(fn($b) => [
                    'program_name'  => $b['program_name'],
                    'benefit_type'  => $b['benefit_type'],
                    'amount'        => $b['amount'],
                    'date_received' => $b['date_received'],
                ], $newBenefits);

                if ($oldBenefitsSummary !== $newBenefitsSummary) {
                    if ($editing) {
                        $audit->logUpdate(
                            'received_benefits',
                            $personId,
                            ['benefits' => json_encode($oldBenefitsSummary)],
                            ['benefits' => json_encode($newBenefitsSummary)]
                        );
                    } else {
                        $audit->logInsert(
                            'received_benefits',
                            $personId,
                            ['benefits' => json_encode($newBenefitsSummary)]
                        );
                    }
                }
            }

            $db->commit();
            $success = true;

            $addressCascaded = ($isPersonFamilyHead && $editing && !$isSpousePromotion);

            if ($editing) {
                $stmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
                $stmt->execute([$editId]);
                $person = $stmt->fetch();
            }

        } catch (Throwable $ex) {
            $db->rollBack();
            $errors[] = 'Database error: ' . $ex->getMessage();
        }
    }
}

// ── Display values ────────────────────────────────────────────────────────────
$defaultRelationship = $householdIdFromUrl ? ($hasSpouse ? 'Son' : 'Spouse') : 'Family Head';
$curRelationship     = $_POST['relationship'] ?? ($person['relationship'] ?? $defaultRelationship);
$pageTitle           = $editing ? 'Edit Person' : 'Add New Person';
$pageIcon            = $editing ? 'gear' : 'plus';

$curProvince = strtoupper($_POST['province'] ?? ($person['province'] ?? ($linkedHousehold['province'] ?? 'EASTERN SAMAR')));
if (!$curProvince) $curProvince = 'EASTERN SAMAR';

$curCity     = strtoupper($_POST['city_municipality'] ?? ($person['city_municipality'] ?? ($linkedHousehold['city_municipality'] ?? '')));
$curBarangay = strtoupper($_POST['barangay']          ?? ($person['barangay']          ?? ($linkedHousehold['barangay']          ?? '')));

// ── Fetch programs list for benefits dropdown ─────────────────────────────────
$programsList      = [];
$programsLoadError = '';

try {
    $db  = getDB();
    $raw = $db->query("SELECT * FROM programs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($raw as $row) {
        $labelCol = null;
        foreach (['name', 'program_name', 'title', 'label', 'description'] as $try) {
            if (array_key_exists($try, $row) && trim($row[$try]) !== '') {
                $labelCol = $try;
                break;
            }
        }
        if (!$labelCol) continue;

        $programsList[] = [
            'id'    => $row['id'] ?? null,
            'label' => trim($row[$labelCol]),
        ];
    }

    usort($programsList, fn($a, $b) => strcasecmp($a['label'], $b['label']));

} catch (Throwable $e) {
    $programsLoadError = $e->getMessage();
}

// ── Serialize toast data for JS ───────────────────────────────────────────────
$toastType    = '';
$toastMsg     = '';
$toastNewHHId = (int)($newHHId ?? 0);
$toastEditing = $editing;
$cascadeMsg   = '';
$splitMsg     = '';
$dupMsg       = '';

if ($success) {
    $toastType = 'success';
    $toastMsg  = $editing ? 'Record updated successfully!' : 'Record saved successfully!';
    if (!empty($addressCascaded)) {
        $cascadeMsg = 'Address updated and synced to all household members.';
    }
    if ($splitHappened) {
        $splitMsg = 'Spouse promoted to Family Head. A new household has been created for them. The original household and its remaining members are unchanged.';
    }
    if ($dupHeadSeparated) {
        $dupMsg = 'A duplicate Family Head (<strong>' . htmlspecialchars($dupHeadName ?? '') . '</strong>) was detected and automatically moved to a new separate household.';
    }
} elseif (!empty($errors)) {
    $toastType = 'error';
    $toastMsg  = implode(' | ', $errors);
}

// ── JSON early-return for AJAX POST ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAjax) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode($success
        ? [
            'ok'       => true,
            'msg'      => $toastMsg,
            'cascade'  => !empty($addressCascaded),
            'split'    => $splitHappened,
            'splitMsg' => $splitMsg,
            'dup'      => $dupHeadSeparated,
            'dupMsg'   => $dupMsg,
            'hhid'     => (int)($newHHId ?? 0),
        ]
        : ['ok' => false, 'msg' => $toastMsg]
    );
    exit;
}

// ── Is non-head in edit mode? Lock address ────────────────────────────────────
$isNonHeadEdit = $editing && ($person['relationship'] ?? '') !== 'Family Head' && $hasHead;
$isNonHeadAdd  = !$editing && $householdIdFromUrl && $linkedHousehold && $hasHead;

// ── Build linked head display name ───────────────────────────────────────────
$linkedHeadName    = '';
$linkedHeadAddress = '';
if ($linkedHead) {
    $ext = $linkedHead['name_ext'] ? ' ' . $linkedHead['name_ext'] : '';
    $linkedHeadName = $linkedHead['last_name'] . ', ' . $linkedHead['first_name']
                    . ($linkedHead['middle_name'] ? ' ' . $linkedHead['middle_name'] : '') . $ext;
    $linkedHeadAddress = implode(', ', array_filter([
        $linkedHead['barangay'], $linkedHead['city_municipality']
    ]));
}
?>
<?php if ($toastNewHHId): ?>
<script>var __hhId = <?= $toastNewHHId ?>;</script>
<?php endif; ?>

<!-- SweetAlert2 CDN -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
.ap-header {
    background-color: #2366ca;
    color: #fff;
    padding: clamp(8px, 1.2vw, 14px) clamp(12px, 1.5vw, 20px);
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-radius: 4px 4px 0 0;
}
.ap-header h5 { margin: 0; font-size: clamp(.8rem, 1vw, 1rem); font-weight: 700; letter-spacing: .02em; }
.ap-header .fw-semibold { font-size: clamp(.8rem, 1.1vw, 1.05rem); }
.ap-header .fs-5 { font-size: clamp(.85rem, 1.1vw, 1.1rem) !important; }
.ap-header .fs-4 { font-size: clamp(1rem, 1.4vw, 1.35rem) !important; }

.ap-body {
    padding: 0;
    background: #fff;
    overflow-y: auto;
    max-height: calc(85vh - 110px);
}
.ap-footer {
    padding: clamp(8px, 1vw, 12px) clamp(12px, 1.5vw, 20px);
    background: #f8f9fa;
    border-top: 1px solid #dee2e6;
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    border-radius: 0 0 4px 4px;
    font-size: clamp(.72rem, .85vw, .85rem);
}

.ap-panels { display: flex; border-bottom: 1px solid #dee2e6; }
.ap-left   { width: 46%; border-right: 1px solid #dee2e6; }
.ap-right  { width: 54%; }

.ap-section-title {
    font-size: clamp(.7rem, .9vw, 1rem);
    font-weight: 700;
    letter-spacing: .07em;
    text-transform: uppercase;
    color: #000;
    padding: clamp(6px, .8vw, 10px) clamp(10px, 1.2vw, 16px) clamp(4px, .6vw, 6px);
    background: #e3efff;
    margin: 0;
}

.ap-field {
    display: flex;
    align-items: center;
    border-bottom: 1px solid #e5e5e5;
    min-height: clamp(32px, 4vw, 38px);
}
.ap-field:last-child { border-bottom: none; }
.ap-label {
    width: 38%;
    min-width: clamp(90px, 10vw, 120px);
    padding: clamp(4px, .6vw, 6px) clamp(6px, .8vw, 10px) clamp(4px, .6vw, 6px) clamp(8px, 1vw, 16px);
    font-size: clamp(.68rem, .85vw, 1rem);
    font-weight: 600;
    color: #2d3748;
    flex-shrink: 0;
}
.ap-input {
    flex: 1;
    padding: clamp(2px, .4vw, 4px) clamp(8px, 1vw, 12px) clamp(2px, .4vw, 4px) 0;
}
.ap-input .form-control,
.ap-input .form-select {
    font-size: clamp(.68rem, .85vw, 1rem);
    border-radius: 4px;
    border-color: #ced4da;
    padding: clamp(3px, .5vw, 5px) clamp(6px, .8vw, 10px);
    height: auto;
}
.ap-input .form-control:focus,
.ap-input .form-select:focus {
    border-color: #2d6a4f;
    box-shadow: 0 0 0 .18rem rgba(45,106,79,.2);
}
.req { color: #e53e3e; margin-left: 2px; }

.ap-benefits { padding: clamp(0px, .5vw, 0px) clamp(10px, 1.5vw, 16px) clamp(10px, 1.2vw, 14px); }
.ap-benefits-title {
    font-size: clamp(.62rem, .75vw, .72rem);
    font-weight: 700;
    letter-spacing: .07em;
    text-transform: uppercase;
    color: #1a3c2e;
    padding: clamp(6px, .8vw, 10px) 0 clamp(4px, .5vw, 6px);
    margin-bottom: clamp(6px, .8vw, 10px);
}
.benefit-row {
    display: grid;
    grid-template-columns: 1fr .6fr .5fr .7fr;
    gap: clamp(4px, .6vw, 8px);
    align-items: end;
    margin-bottom: clamp(5px, .7vw, 8px);
}
.benefit-row label {
    font-size: clamp(.62rem, .75vw, 1rem);
    font-weight: 600;
    color: #2d3748;
    margin-bottom: 2px;
    display: block;
}
.benefit-row .form-control,
.benefit-row .form-select {
    font-size: clamp(.62rem, .75vw, 1rem);
    padding: clamp(3px, .4vw, 5px) clamp(5px, .7vw, 8px);
    height: auto;
}

#head-search-input-wrap { position: relative; }
#head-results {
    position: absolute; left: 0; right: 0; top: 100%;
    z-index: 1060;
    max-height: 260px; overflow-y: auto;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-top: none;
    box-shadow: 0 8px 24px rgba(0,0,0,.12);
    border-radius: 0 0 8px 8px;
    display: none;
}
#headPickerTable th {
    border-bottom: none !important;
}
.hs-result-row {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: clamp(6px, .8vw, 9px) clamp(8px, 1vw, 12px);
    border-bottom: 1px solid #f3f4f6;
    cursor: pointer;
    transition: background .12s;
}
.hs-result-row:last-child { border-bottom: none; }
.hs-result-row:hover { background: #f0fdf4; }
.hs-avatar {
    width: clamp(28px, 3vw, 34px); height: clamp(28px, 3vw, 34px);
    border-radius: 50%; flex-shrink: 0;
    background: #dbeafe; color: #1d4ed8;
    font-size: clamp(.65rem, .8vw, .75rem); font-weight: 700;
    display: flex; align-items: center; justify-content: center;
}
.hs-name { font-size: clamp(.72rem, .88vw, .85rem); font-weight: 600; color: #111827; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hs-addr { font-size: clamp(.65rem, .78vw, .76rem); color: #6b7280; margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.hs-confirm-btn {
    flex-shrink: 0;
    padding: clamp(3px, .4vw, 4px) clamp(8px, 1vw, 12px);
    font-size: clamp(.65rem, .78vw, .78rem); font-weight: 600;
    background: #16a34a; color: #fff;
    border: none; border-radius: 5px;
    cursor: pointer; white-space: nowrap;
    transition: background .12s;
}
.hs-confirm-btn:hover { background: #15803d; }
.hs-status-msg { padding: clamp(6px, .8vw, 10px) clamp(10px, 1.2vw, 14px); font-size: clamp(.7rem, .85vw, .82rem); color: #6b7280; }

#confirmed-head-card {
    display: none;
    align-items: center;
    gap: clamp(6px, .8vw, 10px);
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 7px;
    padding: clamp(5px, .7vw, 8px) clamp(8px, 1vw, 12px);
    margin-top: 4px;
}
#confirmed-head-card .ch-avatar {
    width: clamp(28px, 3vw, 36px); height: clamp(28px, 3vw, 36px);
    border-radius: 50%; flex-shrink: 0;
    background: #dcfce7; color: #16a34a;
    font-size: clamp(.65rem, .8vw, .8rem); font-weight: 700;
    display: flex; align-items: center; justify-content: center;
}
#confirmed-head-card .ch-info { flex: 1; min-width: 0; }
#confirmed-head-card .ch-name { font-size: clamp(.72rem, .88vw, .85rem); font-weight: 700; color: #14532d; white-space: normal; overflow-wrap: break-word; word-break: break-word; }
#confirmed-head-card .ch-meta { font-size: clamp(.62rem, .75vw, .74rem); color: #166534; margin-top: 1px; white-space: normal; overflow-wrap: break-word; word-break: break-word; }
#confirmed-head-card .ch-clear {
    flex-shrink: 0;
    background: none; border: 1px solid #86efac; border-radius: 4px;
    color: #16a34a; font-size: clamp(.62rem, .75vw, .74rem); font-weight: 600;
    padding: clamp(2px, .3vw, 3px) clamp(5px, .7vw, 8px); cursor: pointer; transition: all .12s;
}
#confirmed-head-card .ch-clear:hover { background: #dcfce7; border-color: #4ade80; }

.loc-note {
    font-size: clamp(.62rem, .75vw, .75rem);
    background: #e8f4fd;
    border-left: 3px solid #3498db;
    padding: clamp(3px, .4vw, 4px) clamp(7px, .9vw, 10px);
    margin: 4px 0 6px;
    color: #1a5276;
    display: none;
}

.addr-locked-banner {
    display: flex;
    align-items: center;
    gap: 8px;
    background: #fff8e1;
    border-left: 4px solid #f59e0b;
    padding: clamp(5px, .7vw, 7px) clamp(10px, 1.2vw, 14px);
    font-size: clamp(.65rem, .8vw, .82rem);
    color: #7c4f00;
    font-weight: 600;
    margin: 0;
}
.addr-locked-banner i { color: #f59e0b; font-size: clamp(.85rem, 1vw, 1rem); }
.addr-field-locked .form-control,
.addr-field-locked .form-select {
    background-color: #f1f5f9 !important;
    color: #64748b !important;
    cursor: not-allowed !important;
    pointer-events: none;
    border-color: #cbd5e1 !important;
}
.addr-field-locked { position: relative; }
.addr-field-locked::after { content: ''; position: absolute; inset: 0; cursor: not-allowed; z-index: 5; }

.addr-js-locked {
    background-color: #f1f5f9 !important;
    color: #64748b !important;
    cursor: not-allowed !important;
    pointer-events: none !important;
    border-color: #cbd5e1 !important;
}
.addr-wrap-locked { position: relative; cursor: not-allowed; }
.addr-wrap-locked::after { content: ''; position: absolute; inset: 0; cursor: not-allowed; z-index: 5; }

.spouse-promote-badge {
    display: none;
    align-items: center;
    gap: 8px;
    background: #fffbeb;
    border-left: 4px solid #f59e0b;
    border-radius: 0 6px 6px 0;
    padding: clamp(5px, .7vw, 8px) clamp(10px, 1.2vw, 14px);
    font-size: clamp(.65rem, .8vw, .82rem);
    color: #78350f;
    font-weight: 600;
    margin: 6px 12px 4px 0;
}
.spouse-promote-badge i { color: #d97706; font-size: clamp(.85rem, 1vw, 1rem); }

.btn { font-size: clamp(.65rem, .82vw, .9rem) !important; }
.btn-sm { padding: clamp(3px, .4vw, 5px) clamp(7px, .9vw, 11px) !important; }
</style>

<!-- ══ HEADER ══════════════════════════════════════════════════════════════ -->
<div class="ap-header px-3 d-flex align-items-center justify-content-between">
    <div class="d-flex align-items-center gap-2">
        <i class="bi bi-person-<?= $pageIcon ?>-fill fs-4"></i>
        <span class="fw-semibold fs-5"><?= $pageTitle ?></span>
        <?php if ($isNonHeadEdit): ?>
        <span class="badge bg-warning text-dark ms-2 rounded-0" style="font-size:1rem; font-weight:700;">
            <i class="bi bi-shield-lock-fill me-1"></i><?= htmlspecialchars($person['relationship']) ?>
        </span>
        <?php endif; ?>
    </div>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<!-- ══ BODY ════════════════════════════════════════════════════════════════ -->
<div class="ap-body">

    <form method="POST"
        action="add.php<?= $editing ? '?edit='.$editId : ($householdIdFromUrl ? '?household_id='.$householdIdFromUrl : '') ?>"
        id="mainForm" novalidate>

        <input type="hidden" name="province"         id="hProvince" value="<?= htmlspecialchars($curProvince ?: 'EASTERN SAMAR') ?>">
        <input type="hidden" name="city_municipality" id="hCity"    value="<?= htmlspecialchars($curCity) ?>">
        <input type="hidden" name="barangay"          id="hBarangay" value="<?= htmlspecialchars($curBarangay) ?>">

        <div class="ap-panels">

            <!-- ── LEFT: PERSONAL INFO ──────────────────────────────────── -->
            <div class="ap-left">
                <p class="ap-section-title">Personal Info</p>

                <?php
                $ln    = htmlspecialchars($_POST['last_name']   ?? ($person['last_name']   ?? ''));
                $fn    = htmlspecialchars($_POST['first_name']  ?? ($person['first_name']  ?? ''));
                $mn    = htmlspecialchars($_POST['middle_name'] ?? ($person['middle_name'] ?? ''));
                $occ   = htmlspecialchars($_POST['occupation']   ?? ($person['occupation']   ?? ''));
                $phone = htmlspecialchars($_POST['cellphone_no'] ?? ($person['cellphone_no'] ?? ''));
                $course= htmlspecialchars($_POST['course']       ?? ($person['course']       ?? ''));
                $rem   = htmlspecialchars($_POST['remarks']     ?? ($person['remarks']     ?? ''));
                $bd    = htmlspecialchars($_POST['birthday']    ?? ($person['birthday']    ?? ''));
                $ag    = htmlspecialchars($_POST['age']         ?? ($person['age']         ?? ''));
                $curExt  = strtoupper($_POST['name_ext']     ?? ($person['name_ext']    ?? ''));
                $curSex  = $_POST['sex']          ?? ($person['sex']          ?? '');
                $curCS   = strtoupper($_POST['civil_status'] ?? ($person['civil_status'] ?? ''));
                $curStat = strtoupper($_POST['status'] ?? ($person['status'] ?? 'ALIVE'));
                ?>

                <div class="ap-field">
                    <span class="ap-label">Last Name <span class="req">*</span></span>
                    <div class="ap-input">
                        <input type="text" name="last_name" class="form-control form-control-sm text-uppercase"
                            value="<?= $ln ?>" placeholder="e.g. ABING" required>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">First Name <span class="req">*</span></span>
                    <div class="ap-input">
                        <input type="text" name="first_name" class="form-control form-control-sm text-uppercase"
                            value="<?= $fn ?>" placeholder="e.g. MAGDALENA" required>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Middle Name</span>
                    <div class="ap-input">
                        <input type="text" name="middle_name" class="form-control form-control-sm text-uppercase"
                            value="<?= $mn ?>" placeholder="e.g. DELA CRUZ">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Ext. (Jr./Sr.)</span>
                    <div class="ap-input">
                        <select name="name_ext" class="form-select form-select-sm">
                            <option value="">—</option>
                            <?php foreach (['JR.','SR.','II','III','IV','V'] as $ex): ?>
                            <option value="<?= $ex ?>" <?= $curExt === $ex ? 'selected' : '' ?>><?= $ex ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Cellphone No.</span>
                    <div class="ap-input">
                        <input type="tel" name="cellphone_no" class="form-control form-control-sm"
                            value="<?= $phone ?>" placeholder="e.g. 09171234567" maxlength="20">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Gender <span class="req">*</span></span>
                    <div class="ap-input">
                        <select name="sex" class="form-select form-select-sm" required>
                            <option value="">— Select —</option>
                            <?php foreach (['MALE','FEMALE'] as $s): ?>
                            <option value="<?= $s ?>" <?= $curSex === $s ? 'selected' : '' ?>><?= $s ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Marital Status</span>
                    <div class="ap-input">
                        <select name="civil_status" class="form-select form-select-sm">
                            <option value="">— Select —</option>
                            <?php foreach (['SINGLE','MARRIED','WIDOWED','SEPARATED','LIVE-IN'] as $cs): ?>
                            <option value="<?= $cs ?>" <?= $curCS === $cs ? 'selected' : '' ?>><?= $cs ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Birthday</span>
                    <div class="ap-input">
                        <input type="date" name="birthday" id="birthday"
                            class="form-control form-control-sm" value="<?= $bd ?>">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Age</span>
                    <div class="ap-input">
                        <input type="number" name="age" id="age"
                            class="form-control form-control-sm" min="0" max="150"
                            value="<?= $ag ?>" placeholder="Auto-calculate">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Occupation</span>
                    <div class="ap-input">
                        <input type="text" name="occupation" class="form-control form-control-sm text-uppercase"
                            value="<?= $occ ?>" placeholder="e.g. FISHERMAN">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Living Status</span>
                    <div class="ap-input">
                        <select name="status" class="form-select form-select-sm">
                            <option value="">— Select —</option>
                            <?php foreach (['ALIVE','DECEASED'] as $st): ?>
                            <option value="<?= $st ?>" <?= $curStat === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Remarks</span>
                    <div class="ap-input">
                        <input type="text" name="remarks" class="form-control form-control-sm"
                            value="<?= $rem ?>" placeholder="Optional notes">
                    </div>
                </div>

            </div><!-- /LEFT -->

            <!-- ── RIGHT: LOCATION + ADDITIONAL ────────────────────────── -->
            <div class="ap-right">

                <p class="ap-section-title">Location &amp; Household</p>

                <?php if ($isNonHeadEdit || $isNonHeadAdd): ?>
                <div class="addr-locked-banner" id="addrLockedBanner">
                    <i class="bi bi-lock-fill"></i>
                    <span>Address is managed by the <strong>Family Head</strong>. Only the Family Head can change the household address.</span>
                </div>
                <?php else: ?>
                <div class="addr-locked-banner" id="addrLockedBanner" style="display:none;">
                    <i class="bi bi-lock-fill"></i>
                    <span>Address is inherited from the selected <strong>Family Head</strong>.</span>
                </div>
                <?php endif; ?>

                <div class="spouse-promote-badge" id="spousePromoteBanner">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span>
                        Changing to <strong>Family Head</strong> will <strong>create a new household</strong> for this person.
                        The original household and all remaining members stay unchanged.
                    </span>
                </div>

                <!-- Relationship -->
                <div class="ap-field">
                    <span class="ap-label">Relationship <span class="req">*</span></span>
                    <div class="ap-input">
                        <select name="relationship" id="relationship" class="form-select form-select-sm" required>
                            <?php
                            $hasHead     = in_array('Family Head', $existingRels);
                            $memberCount = count($existingRels);
                            $rels = [
                                'Family Head','Spouse','Son','Daughter','Father','Mother',
                                'Father-in-Law','Mother-in-Law','Son-in-Law','Daughter-in-Law',
                                'Brother','Sister','Grandfather','Grandmother','Grandchild',
                                'Nephew','Niece','Uncle','Aunt','Cousin','Boarder','House Helper',
                            ];
                            foreach ($rels as $r):
                                if ($householdIdFromUrl && !$editing && $r === 'Family Head' && $hasHead) continue;
                                if ($hasSpouse && $r === 'Spouse' && ($person['relationship'] ?? '') !== 'Spouse') continue;
                            ?>
                            <option value="<?= $r ?>" <?= $curRelationship === $r ? 'selected' : '' ?>><?= $r ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Family Head Search -->
                <div id="head-search-section" class="ap-field" style="display:flex; align-items:flex-start;">
                    <span class="ap-label" style="padding-top:6px;">Family Head <span class="req">*</span></span>
                    <div class="ap-input" style="padding-right: 12px;">

                        <input type="hidden" name="household_id" id="household_id"
                            value="<?= htmlspecialchars($_POST['household_id'] ?? ($person['household_id'] ?? $householdIdFromUrl)) ?>">

                        <?php if (!$linkedHead): ?>
                        <button type="button" id="openHeadPickerBtn" class="btn btn-outline-primary btn-sm mb-2">
                            <i class="bi bi-people-fill me-1"></i>Browse &amp; Select Family Head
                        </button>
                        <?php endif; ?>

                        <div id="confirmed-head-card" <?php if ($linkedHead): ?>style="display:flex;"<?php endif; ?>>
                            <div class="ch-avatar" id="confirmed-avatar">
                                <?php if ($linkedHead):
                                    echo strtoupper(
                                        substr($linkedHead['first_name'],0,1) .
                                        substr($linkedHead['last_name'],0,1)
                                    );
                                endif; ?>
                            </div>
                            <div class="ch-info">
                                <div class="ch-name" id="confirmed-name"><?= htmlspecialchars($linkedHeadName) ?></div>
                                <div class="ch-meta">
                                    <i class="bi bi-geo-alt-fill me-1" style="font-size:.7rem;"></i>
                                    <span id="confirmed-address"><?= htmlspecialchars($linkedHeadAddress) ?></span>
                                    &nbsp;·&nbsp;
                                    <span id="confirmed-hhid">HH ID: #<?= $householdIdFromUrl ?: '' ?></span>
                                    &nbsp;·&nbsp;
                                    <span id="confirmed-age"><?= $linkedHead ? 'Age ' . $linkedHead['age'] : '' ?></span>
                                </div>
                            </div>
                            <?php if (!$linkedHead): ?>
                            <button type="button" class="ch-clear" id="clear-head-btn">
                                <i class="bi bi-x-lg me-1"></i>Change
                            </button>
                            <?php endif; ?>
                        </div>

                    </div>
                </div>

                <!-- Province -->
                <div class="ap-field">
                    <span class="ap-label">Province <span class="req" id="req-province">*</span></span>
                    <div class="ap-input <?= ($isNonHeadEdit || $isNonHeadAdd) ? 'addr-field-locked' : '' ?>" id="wrapProvince">
                        <input type="text" id="provinceInput"
                            class="form-control form-control-sm text-uppercase"
                            value="<?= htmlspecialchars($curProvince ?: 'EASTERN SAMAR') ?>"
                            placeholder="EASTERN SAMAR"
                            autocomplete="off" readonly
                            style="background-color:#f1f5f9; color:#374151; cursor:default;"
                            title="Province is fixed to Eastern Samar">
                    </div>
                </div>

                <!-- City / Municipality -->
                <div class="ap-field">
                    <span class="ap-label">City / Municipality <span class="req" id="req-city">*</span></span>
                    <div class="ap-input <?= ($isNonHeadEdit || $isNonHeadAdd) ? 'addr-field-locked' : '' ?>" id="wrapCity">
                        <select id="ddCity" class="form-select form-select-sm"
                                <?= ($isNonHeadEdit || $isNonHeadAdd) ? 'disabled aria-disabled="true"' : '' ?>>
                            <option value="">— Loading… —</option>
                        </select>
                    </div>
                </div>

                <!-- Barangay -->
                <div class="ap-field">
                    <span class="ap-label">Barangay <span class="req" id="req-brgy">*</span></span>
                    <div class="ap-input <?= ($isNonHeadEdit || $isNonHeadAdd) ? 'addr-field-locked' : '' ?>" id="wrapBarangay">
                        <div class="loc-note" id="locNote">
                            <i class="bi bi-info-circle me-1"></i>Address from family head's household.
                        </div>
                        <select id="ddBarangay" class="form-select form-select-sm"
                                <?= ($isNonHeadEdit || $isNonHeadAdd) ? 'disabled aria-disabled="true"' : '' ?>>
                            <option value="">— Select Municipality first —</option>
                        </select>
                    </div>
                </div>

                <!-- Purok / Street -->
                <div class="ap-field">
                    <span class="ap-label">Street</span>
                    <div class="ap-input">
                        <input type="text" name="purok" class="form-control form-control-sm text-uppercase"
                            value="<?= htmlspecialchars($_POST['purok'] ?? ($person['purok'] ?? '')) ?>"
                            placeholder="e.g. PUROK 3">
                    </div>
                </div>

                <p class="ap-section-title" style="margin-top:4px;">Additional Info</p>

                <?php
                $curEd  = strtoupper($_POST['educational_attainment'] ?? ($person['educational_attainment'] ?? ''));
                $curRel = strtoupper($_POST['religion']               ?? ($person['religion']               ?? ''));
                $edLevels = [
                    'NO FORMAL EDUCATION','ELEMENTARY LEVEL','ELEMENTARY GRADUATE',
                    'HIGH SCHOOL LEVEL','HIGH SCHOOL GRADUATE',
                    'SENIOR HIGH SCHOOL LEVEL','SENIOR HIGH SCHOOL GRADUATE',
                    'COLLEGE LEVEL','COLLEGE GRADUATE','VOCATIONAL / TECHNICAL','POST GRADUATE',
                ];
                $religions = [
                    'ROMAN CATHOLIC','IGLESIA NI CRISTO','BORN AGAIN CHRISTIAN',
                    'SEVENTH-DAY ADVENTIST','ISLAM',"JEHOVAH'S WITNESS",
                    'BAPTIST','PENTECOSTAL','AGLIPAYAN',
                    'UNITED CHURCH OF CHRIST','PROTESTANT','OTHER',
                ];
                ?>

                <div class="ap-field">
                    <span class="ap-label">Course / Strand</span>
                    <div class="ap-input">
                        <input type="text" name="course" class="form-control form-control-sm text-uppercase"
                            value="<?= $course ?>" placeholder="e.g. BS NURSING">
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Educational Attainment</span>
                    <div class="ap-input">
                        <select name="educational_attainment" class="form-select form-select-sm">
                            <option value="">— Select —</option>
                            <?php foreach ($edLevels as $ed): ?>
                            <option value="<?= $ed ?>" <?= $curEd === $ed ? 'selected' : '' ?>><?= $ed ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="ap-field">
                    <span class="ap-label">Religion</span>
                    <div class="ap-input">
                        <select name="religion" class="form-select form-select-sm">
                            <option value="">— Select —</option>
                            <?php foreach ($religions as $rel): ?>
                            <option value="<?= $rel ?>" <?= $curRel === $rel ? 'selected' : '' ?>><?= $rel ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

            </div><!-- /RIGHT -->
        </div><!-- /ap-panels -->

        <!-- ══ RECEIVED BENEFITS ════════════════════════════════════════════ -->
        <div class="ap-benefits">

            <div class="ap-benefits-title d-flex align-items-center gap-2 fs-6 fw-semibold">
                <i class="bi bi-gift-fill fs-6"></i>
                <span>Received Benefits</span>
            </div>

            <div id="benefits-wrapper">
                <?php
                $existingBenefits = [];
                $db = getDB();
                if ($editing) {
                    $bq = $db->prepare("SELECT * FROM received_benefits WHERE person_id = ? ORDER BY id ASC");
                    $bq->execute([$editId]);
                    $existingBenefits = $bq->fetchAll();
                }
                if (!$existingBenefits) {
                    $existingBenefits[] = ['program_name'=>'','benefit_type'=>'','description'=>'','amount'=>'','date_received'=>'','remarks'=>''];
                }
                foreach ($existingBenefits as $b):
                    $savedProg   = trim($b['program_name'] ?? '');
                    $foundInList = false;
                ?>
                <div class="benefit-row benefit-item">
                    <div>
                        <label>Program Name <span class="req">*</span></label>
                        <select name="program_name[]" class="form-select form-select-sm" required>
                            <option value="">— Select Program —</option>
                            <?php foreach ($programsList as $prog):
                                $match = strcasecmp($savedProg, $prog['label']) === 0;
                                if ($match) $foundInList = true;
                            ?>
                            <option value="<?= htmlspecialchars($prog['label']) ?>" <?= $match ? 'selected' : '' ?>>
                                <?= htmlspecialchars($prog['label']) ?>
                            </option>
                            <?php endforeach; ?>
                            <?php if ($savedProg !== '' && !$foundInList): ?>
                            <option value="<?= htmlspecialchars($savedProg) ?>" selected>
                                <?= htmlspecialchars($savedProg) ?> ⚠ (not in list)
                            </option>
                            <?php endif; ?>
                        </select>
                        <?php if ($programsLoadError): ?>
                        <small class="text-danger d-block mt-1">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Could not load programs: <?= htmlspecialchars($programsLoadError) ?>
                        </small>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label>Benefit Type <span class="req">*</span></label>
                        <select name="benefit_type[]" class="form-select form-select-sm" required>
                            <option value="">— Select —</option>
                            <?php foreach (['Cash','Goods','Food','Medical','Educational','Other'] as $t): ?>
                            <option value="<?= $t ?>" <?= ($b['benefit_type'] ?? '') === $t ? 'selected' : '' ?>><?= $t ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Amount <span class="req">*</span></label>
                        <input type="number" step="0.01" name="amount[]"
                            class="form-control form-control-sm" required
                            value="<?= htmlspecialchars($b['amount']) ?>">
                    </div>
                    <div>
                        <label>Date Received <span class="req">*</span></label>
                        <input type="date" name="date_received[]"
                            class="form-control form-control-sm" required
                            value="<?= htmlspecialchars($b['date_received']) ?>">
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="d-flex gap-2 mt-2">
                <button type="button" class="btn btn-outline-success btn-sm" id="addBenefitBtn">
                    <i class="bi bi-plus-circle me-1"></i>Add Row
                </button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="removeBenefitBtn">
                    <i class="bi bi-dash-circle me-1"></i>Remove Last
                </button>
            </div>
        </div>

    </form>
</div><!-- /ap-body -->

<!-- ══ FAMILY HEAD PICKER MODAL ══════════════════════════════════════════ -->
<div class="modal fade" id="headPickerModal" tabindex="-1" aria-hidden="true" style="z-index:1090;">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title mb-0 fw-bold">
                    <i class="bi bi-people-fill me-2"></i>Select Family Head
                </h6>
                <button type="button" class="btn-close btn-close-dark" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="p-2 border-bottom bg-light">
                    <input type="text" id="headPickerSearch" class="form-control form-control-sm"
                        placeholder="Type last name or first name to search…"
                        autocomplete="off" spellcheck="false">
                </div>
                <div id="headPickerTableWrap" style="max-height:400px; overflow-y:auto;">
                    <div id="headPickerPrompt" class="text-center text-muted py-5 small">
                        <i class="bi bi-search fs-3 d-block mb-2 text-secondary"></i>
                        Type a name above to search for family heads.
                    </div>
                    <table class="table table-sm table-hover mb-0" id="headPickerTable" style="display:none;">
                        <thead class="table-primary" style="position:sticky;top:0;z-index:1;">
                            <tr>
                                <th style="width:48px;">Image</th>
                                <th>Full Name</th>
                                <th>Address</th>
                                <th class="text-center" style="width:60px;">Age</th>
                                <th class="text-center" style="width:90px;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="headPickerTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ══ FOOTER ══════════════════════════════════════════════════════════════ -->
<div class="ap-footer">
    <?php if ($isPersonFamilyHead && $editing): ?>
    <span class="text-muted small me-auto align-self-center">
        <i class="bi bi-arrow-repeat me-1 text-primary"></i>
        Updating address will sync to all household members.
    </span>
    <?php endif; ?>
    <?php if ($isPersonSpouse && $editing): ?>
    <span class="text-muted small me-auto align-self-center" id="spouseFooterNote">
        <i class="bi bi-person-heart me-1 text-info"></i>
        Changing relationship to <strong>Family Head</strong> will create a new household.
    </span>
    <?php endif; ?>
    <button type="button" id="submitBtn" class="btn btn-success px-4 fw-semibold">
        <i class="bi bi-save me-1"></i><?= $editing ? 'Update Record' : 'Save Record' ?>
    </button>
</div>

<!-- ══ SCRIPTS ══════════════════════════════════════════════════════════════ -->
<script>
(function () {
'use strict';

function showToast(type, message, opts) {
    opts = opts || {};
    var TITLES = { success: 'Success', error: 'Error', warning: 'Warning', info: 'Info' };
    Swal.fire({
        icon:              type,
        title:             opts.title || TITLES[type] || '',
        html:              message,
        timer:             opts.duration != null ? opts.duration : 4500,
        timerProgressBar:  true,
        showConfirmButton: false,
        showCloseButton:   true
    });
}

<?php if ($toastType): ?>
(function waitForSwal() {
    if (typeof Swal !== 'undefined') {
        <?php if ($success): ?>
        showToast('success', <?= json_encode($toastMsg) ?>, { duration: 5000 });
        <?php if (!empty($cascadeMsg)): ?>
        setTimeout(function(){ showToast('info', <?= json_encode($cascadeMsg) ?>, { duration: 6000, title: 'Address Synced' }); }, 600);
        <?php endif; ?>
        <?php if ($splitHappened): ?>
        setTimeout(function(){ showToast('info', <?= json_encode($splitMsg) ?>, { duration: 7000, title: 'Household Split' }); }, 900);
        <?php endif; ?>
        <?php if ($dupHeadSeparated): ?>
        setTimeout(function(){ showToast('warning', <?= json_encode($dupMsg) ?>, { duration: 7000, title: 'Duplicate Head Separated' }); }, 1200);
        <?php endif; ?>
        <?php else: ?>
        showToast('error', <?= json_encode($toastMsg) ?>, { duration: 6000 });
        <?php endif; ?>
    } else { setTimeout(waitForSwal, 50); }
})();
<?php endif; ?>

function loadContent(url) {
    var t = document.getElementById('viewContent');
    if (!t) { window.location.href = url; return; }
    t.innerHTML = '<div class="d-flex justify-content-center align-items-center py-5"><div class="spinner-border text-success"></div></div>';
    var x = new XMLHttpRequest();
    x.open('GET', url);
    x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    x.onload  = function(){ t.innerHTML = x.responseText; };
    x.onerror = function(){ showToast('error', 'Network error — please try again.'); };
    x.send();
}
window.loadContent = loadContent;

var IS_NON_HEAD_EDIT   = <?= $isNonHeadEdit ? 'true' : 'false' ?>;
var IS_NON_HEAD_ADD    = <?= $isNonHeadAdd  ? 'true' : 'false' ?>;
var HOUSEHOLD_HAS_HEAD = <?= $householdHasHead ? 'true' : 'false' ?>;
var ADDR_ALWAYS_LOCKED = (IS_NON_HEAD_EDIT || IS_NON_HEAD_ADD) && HOUSEHOLD_HAS_HEAD;
var addrAlertShown     = false;

function showAddrLockedAlert(fromFHSwitch) {
    if (addrAlertShown) return;
    addrAlertShown = true;
    var msg = fromFHSwitch
        ? 'Select a <strong>Family Head</strong> first — address will be filled automatically.'
        : 'Only the <strong>Family Head</strong> can change the household address.';
    showToast('warning', msg, { duration: 6000, title: 'Address is locked' });
    setTimeout(function(){ addrAlertShown = false; }, 7000);
}

if (ADDR_ALWAYS_LOCKED) {
    ['wrapProvince','wrapCity','wrapBarangay'].forEach(function(id){
        var wrap = document.getElementById(id);
        if (!wrap) return;
        wrap.addEventListener('click',      function(){ showAddrLockedAlert(false); }, true);
        wrap.addEventListener('mousedown',  function(){ showAddrLockedAlert(false); }, true);
        wrap.addEventListener('touchstart', function(){ showAddrLockedAlert(false); }, { capture:true, passive:true });
    });
    var pLocked = document.getElementById('provinceInput');
    if (pLocked) {
        pLocked.addEventListener('focus',   function(e){ e.preventDefault(); this.blur(); showAddrLockedAlert(false); });
        pLocked.addEventListener('keydown', function(e){ e.preventDefault(); showAddrLockedAlert(false); });
        pLocked.addEventListener('paste',   function(e){ e.preventDefault(); showAddrLockedAlert(false); });
    }
}

var relSel        = document.getElementById('relationship');
var headSection   = document.getElementById('head-search-section');
var provinceInput = document.getElementById('provinceInput');
var ddCity        = document.getElementById('ddCity');
var ddBarangay    = document.getElementById('ddBarangay');
var hProvince     = document.getElementById('hProvince');
var hCity         = document.getElementById('hCity');
var hBarangay     = document.getElementById('hBarangay');
var reqStars      = document.querySelectorAll('#req-province,#req-city,#req-brgy');
var addrBanner    = document.getElementById('addrLockedBanner');
var wrapProvince  = document.getElementById('wrapProvince');
var wrapCity      = document.getElementById('wrapCity');
var wrapBarangay  = document.getElementById('wrapBarangay');
var locNote       = document.getElementById('locNote');

var savedCity = <?= json_encode($curCity) ?>;
var savedBrgy = <?= json_encode($curBarangay) ?>;
var locData   = {};
var headLocked = false;

function syncHidden() {
    if (ADDR_ALWAYS_LOCKED) return;
    var prov = provinceInput.value.trim().toUpperCase() || 'EASTERN SAMAR';
    hProvince.value = prov;
    hCity.value     = ddCity.options[ddCity.selectedIndex] ? ddCity.options[ddCity.selectedIndex].value.toUpperCase() : '';
    hBarangay.value = ddBarangay.options[ddBarangay.selectedIndex] ? ddBarangay.options[ddBarangay.selectedIndex].value.toUpperCase() : '';
}

function setAddrFieldsLocked(lock) {
    if (ADDR_ALWAYS_LOCKED) return;
    provinceInput.readOnly = lock;
    provinceInput.classList.toggle('addr-js-locked', lock);
    ddCity.disabled = lock;
    ddCity.classList.toggle('addr-js-locked', lock);
    ddBarangay.disabled = lock || !ddCity.value;
    ddBarangay.classList.toggle('addr-js-locked', lock);
    [wrapProvince,wrapCity,wrapBarangay].forEach(function(w){ if(w) w.classList.toggle('addr-wrap-locked',lock); });
    if (addrBanner) addrBanner.style.display = lock ? 'flex' : 'none';

    if (lock) {
        [wrapProvince,wrapCity,wrapBarangay].forEach(function(wrap){
            if (!wrap || wrap._dynLockListener) return;
            wrap._dynLockListener = function(){ showAddrLockedAlert(true); };
            wrap.addEventListener('click',    wrap._dynLockListener, true);
            wrap.addEventListener('mousedown',wrap._dynLockListener, true);
        });
        if (!provinceInput._dynFocusTrap) {
            provinceInput._dynFocusTrap = function(e){ e.preventDefault(); provinceInput.blur(); showAddrLockedAlert(true); };
            provinceInput.addEventListener('focus',   provinceInput._dynFocusTrap);
            provinceInput.addEventListener('keydown', provinceInput._dynFocusTrap);
            provinceInput.addEventListener('paste',   provinceInput._dynFocusTrap);
        }
    } else {
        [wrapProvince,wrapCity,wrapBarangay].forEach(function(wrap){
            if (!wrap || !wrap._dynLockListener) return;
            wrap.removeEventListener('click',    wrap._dynLockListener, true);
            wrap.removeEventListener('mousedown',wrap._dynLockListener, true);
            wrap._dynLockListener = null;
        });
        if (provinceInput._dynFocusTrap) {
            provinceInput.removeEventListener('focus',   provinceInput._dynFocusTrap);
            provinceInput.removeEventListener('keydown', provinceInput._dynFocusTrap);
            provinceInput.removeEventListener('paste',   provinceInput._dynFocusTrap);
            provinceInput._dynFocusTrap = null;
        }
    }
}

function fillBarangays(city, preSelect) {
    ddBarangay.innerHTML = '<option value="">— Select Barangay —</option>';
    hBarangay.value = '';
    var list = locData[city] || [];
    list.forEach(function(b){
        var o = document.createElement('option');
        o.value = b; o.textContent = b;
        if (b.toUpperCase() === (preSelect || '').toUpperCase()) {
            o.selected = true;
            hBarangay.value = b.toUpperCase();
        }
        ddBarangay.appendChild(o);
    });
    if (!ADDR_ALWAYS_LOCKED) {
        var isFH = relSel.value === 'Family Head';
        ddBarangay.disabled = !isFH || list.length === 0 || headLocked;
        ddBarangay.classList.toggle('addr-js-locked', !isFH);
    }
}

fetch('/../../ph_municipal_brgy_2019v2.json')
    .then(function(r){ return r.json(); })
    .then(function(data){
        locData = data;
        ddCity.innerHTML = '<option value="">— Select Municipality —</option>';
        var matchedCity = '';
        Object.keys(data).sort().forEach(function(mun){
            var o = document.createElement('option');
            o.value = mun; o.textContent = mun;
            if (mun.toUpperCase() === savedCity.toUpperCase()) { o.selected = true; matchedCity = mun; }
            ddCity.appendChild(o);
        });
        hCity.value = matchedCity ? matchedCity.toUpperCase() : '';
        fillBarangays(matchedCity || ddCity.value, savedBrgy);

        // After filling, re-apply disabled state for locked non-head edits
        if (ADDR_ALWAYS_LOCKED) {
            ddCity.disabled = true;
            ddBarangay.disabled = true;
        }
        if (provinceInput && !provinceInput.value.trim()) {
            provinceInput.value = 'EASTERN SAMAR';
            if (hProvince) hProvince.value = 'EASTERN SAMAR';
        }
        applyLock();
        setTimeout(function(){ initialSnapshot = captureSnapshot(); }, 200);
    })
    .catch(function(){
        if (!ADDR_ALWAYS_LOCKED) ddCity.innerHTML = '<option value="">— Could not load data —</option>';
        setTimeout(function(){ initialSnapshot = captureSnapshot(); }, 200);
    });

if (!ADDR_ALWAYS_LOCKED) {
    ddCity.addEventListener('change', function(){
        if (relSel.value !== 'Family Head') return;
        hCity.value = this.value.toUpperCase();
        fillBarangays(this.value, '');
    });
    ddBarangay.addEventListener('change', function(){
        hBarangay.value = this.value.toUpperCase();
    });
    provinceInput.addEventListener('input', function(){
        hProvince.value = this.value.trim().toUpperCase();
    });
}

function applyLock() {
    var isFH    = relSel.value === 'Family Head';
    var isOther = relSel.value === 'Other';
    var needsHead = !isFH && !isOther;
    if (!ADDR_ALWAYS_LOCKED) {
        headSection.style.display = needsHead ? 'flex' : 'none';
    }
    reqStars.forEach(function(s){ s.style.display = (isFH && !ADDR_ALWAYS_LOCKED) ? '' : 'none'; });
    locNote.style.display = (needsHead && headLocked) ? 'block' : 'none';
    if (!ADDR_ALWAYS_LOCKED) {
        if (isFH || isOther) { headLocked = false; setAddrFieldsLocked(false); }
        else                 { setAddrFieldsLocked(true); }
    }
}

relSel.addEventListener('change', function(){ addrAlertShown = false; applyLock(); });
applyLock();

document.getElementById('birthday').addEventListener('change', function(){
    var ageEl = document.getElementById('age');
    if (this.value) {
        var birth = new Date(this.value), today = new Date();
        var years = today.getFullYear() - birth.getFullYear();
        var m = today.getMonth() - birth.getMonth();
        if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) years--;
        ageEl.value = years >= 0 ? years : '';
    } else { ageEl.value = ''; }
});

/* ── Relationship → auto-set Gender ────────────────────────────────────── */
/* ── Relationship ↔ Gender sync (bidirectional) ─────────────────────────── */
(function () {
    var FEMALE_RELS = ['Spouse', 'Daughter', 'Mother', 'Mother-in-Law', 'Daughter-in-Law',
                       'Sister', 'Grandmother', 'Niece', 'Aunt', 'House Helper'];
    var MALE_RELS   = ['Son', 'Father', 'Father-in-Law', 'Son-in-Law',
                       'Brother', 'Grandfather', 'Nephew', 'Uncle', 'Boarder'];

    var relSel2 = document.getElementById('relationship');
    var sexSel  = document.querySelector('[name="sex"]');

    if (!relSel2 || !sexSel) return;

    var ALL_RELS = [
        'Family Head','Spouse','Son','Daughter','Father','Mother',
        'Father-in-Law','Mother-in-Law','Son-in-Law','Daughter-in-Law',
        'Brother','Sister','Grandfather','Grandmother','Grandchild',
        'Nephew','Niece','Uncle','Aunt','Cousin','Boarder','House Helper'
    ];

    /* Relationship → fix gender */
    relSel2.addEventListener('change', function () {
        var rel = this.value;
        if (FEMALE_RELS.indexOf(rel) !== -1) {
            sexSel.value = 'FEMALE';
        } else if (MALE_RELS.indexOf(rel) !== -1) {
            sexSel.value = 'MALE';
        }
        /* Family Head, Cousin, Grandchild — leave gender as-is */
    });

    /* Gender → filter relationship options to only matching ones */
    sexSel.addEventListener('change', function () {
        var sex     = this.value;
        var current = relSel2.value;

        /* Remove all options except the placeholder */
        while (relSel2.options.length > 0) relSel2.remove(0);

        ALL_RELS.forEach(function (rel) {
            /* Skip Family Head if household already has one (PHP-injected flag) */
            if (rel === 'Family Head' && typeof HOUSEHOLD_HAS_HEAD !== 'undefined' && HOUSEHOLD_HAS_HEAD) return;
            /* Skip Spouse if household already has one */
            if (rel === 'Spouse' && typeof hasSpouse !== 'undefined' && hasSpouse) return;

            var isFemaleRel  = FEMALE_RELS.indexOf(rel) !== -1;
            var isMaleRel    = MALE_RELS.indexOf(rel)   !== -1;
            var isAmbiguous  = !isFemaleRel && !isMaleRel; /* Family Head, Cousin, Grandchild */

            if (sex === 'FEMALE' && isMaleRel)   return; /* hide male-only options */
            if (sex === 'MALE'   && isFemaleRel) return; /* hide female-only options */
            /* ambiguous options always shown regardless of gender */

            var o = document.createElement('option');
            o.value       = rel;
            o.textContent = rel;
            if (rel === current) o.selected = true;
            relSel2.appendChild(o);
        });

        /* If previously selected relationship is now hidden, reset it */
        if (relSel2.value !== current) relSel2.value = '';

        /* Re-run address lock logic since relationship options changed */
        applyLock();
    });
})();

/* Spouse → Family Head promotion warning */
(function(){
    var IS_EDITING    = <?= $editing ? 'true' : 'false' ?>;
    var ORIG_REL      = <?= json_encode($person['relationship'] ?? '') ?>;
    var promoteBanner = document.getElementById('spousePromoteBanner');
    var spouseBadge   = document.getElementById('spouseBadge');
    var footerNote    = document.getElementById('spouseFooterNote');

    if (!IS_EDITING || ORIG_REL !== 'Spouse' || !relSel) return;

    relSel.addEventListener('change', function() {
        var isPromoting = (this.value === 'Family Head');
        if (promoteBanner) promoteBanner.style.display = isPromoting ? 'flex' : 'none';
        if (spouseBadge)   spouseBadge.style.display   = isPromoting ? 'none' : '';
        if (isPromoting) {
            if (addrBanner) addrBanner.style.display = 'none';
            setAddrFieldsLocked(false);
            if (ddCity)     { ddCity.disabled     = false; ddCity.classList.remove('addr-js-locked'); }
            if (ddBarangay) { ddBarangay.disabled  = false; ddBarangay.classList.remove('addr-js-locked'); }
        }
        if (!isPromoting && ORIG_REL === 'Spouse') setAddrFieldsLocked(true);
    });
})();

/* Family Head Picker Modal */
(function(){
    var openBtn       = document.getElementById('openHeadPickerBtn');
    var modalEl       = document.getElementById('headPickerModal');
    var searchInp     = document.getElementById('headPickerSearch');
    var tableEl       = document.getElementById('headPickerTable');
    var tbodyEl       = document.getElementById('headPickerTbody');
    var promptEl      = document.getElementById('headPickerPrompt');
    var hhIdEl        = document.getElementById('household_id');
    var confirmedCard = document.getElementById('confirmed-head-card');
    var confirmedAv   = document.getElementById('confirmed-avatar');
    var confirmedName = document.getElementById('confirmed-name');
    var confirmedAddr = document.getElementById('confirmed-address');
    var confirmedHhId = document.getElementById('confirmed-hhid');
    var clearBtn      = document.getElementById('clear-head-btn');
    var PRE_LINKED    = <?= $householdIdFromUrl ? 'true' : 'false' ?>;

    <?php if ($editing && ($person['relationship'] ?? '') !== 'Family Head' && !empty($person['household_id'])): ?>
    fetch('api.php?action=household_preview&id=<?= $person['household_id'] ?>')
        .then(function(r){ return r.json(); })
        .then(function(data){
            var head = data.find(function(m){ return m.relationship === 'Family Head'; });
            if (!confirmedName) return;
            if (head) {
                var ext      = head.name_ext ? ' ' + head.name_ext : '';
                var fullName = head.last_name + ', ' + head.first_name + (head.middle_name ? ' ' + head.middle_name : '') + ext;
                var address  = [head.barangay, head.city_municipality].filter(Boolean).join(', ');
                var initials = (head.first_name.charAt(0) + (head.last_name.charAt(0)||'')).toUpperCase();
                if (confirmedAv)   confirmedAv.textContent   = initials;
                if (confirmedName) confirmedName.textContent = fullName;
                if (confirmedAddr) confirmedAddr.textContent = address;
                if (confirmedHhId) confirmedHhId.textContent = 'HH ID: #<?= $person['household_id'] ?>';
            } else {
                if (confirmedAv)   confirmedAv.textContent   = '?';
                if (confirmedName) confirmedName.textContent = '(No Family Head assigned)';
                if (confirmedAddr) confirmedAddr.textContent = '';
                if (confirmedHhId) confirmedHhId.textContent = 'HH ID: #<?= $person['household_id'] ?>';
            }
            if (confirmedCard) confirmedCard.style.display = 'flex';
            if (openBtn)       openBtn.style.display       = 'none';
            var section = document.getElementById('head-search-section');
            if (section) section.style.display = 'flex';
        }).catch(function(){
            var section = document.getElementById('head-search-section');
            if (section) section.style.display = 'flex';
        });
    <?php endif; ?>

    if (!openBtn || !modalEl || PRE_LINKED) return;

    var pickerModal = new bootstrap.Modal(modalEl);
    var debounce;

    openBtn.addEventListener('click', function(){
        pickerModal.show();
        setTimeout(function(){ if (searchInp) searchInp.focus(); }, 300);
        resetTable();
    });

    searchInp.addEventListener('input', function(){
        clearTimeout(debounce);
        var q = this.value.trim();
        if (!q) { resetTable(); return; }
        debounce = setTimeout(function(){ doPickerSearch(q); }, 280);
    });

    function resetTable() {
        if (tableEl)  tableEl.style.display = 'none';
        if (tbodyEl)  tbodyEl.innerHTML = '';
        if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-search fs-3 d-block mb-2 text-secondary"></i>Type a name above to search for family heads.'; }
    }

    function doPickerSearch(q) {
        if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<div class="spinner-border spinner-border-sm text-primary me-2"></div>Searching…'; }
        if (tableEl) tableEl.style.display = 'none';
        fetch('api.php?action=search_heads&q=' + encodeURIComponent(q))
            .then(function(r){ return r.json(); })
            .then(function(data){ renderPickerTable(data); })
            .catch(function(){ if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-exclamation-circle text-danger me-1"></i>Search failed. Try again.'; } });
    }

    function renderPickerTable(data) {
        tbodyEl.innerHTML = '';
        if (!data.length) {
            if (tableEl) tableEl.style.display = 'none';
            if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-person-x fs-3 d-block mb-2 text-secondary"></i>No family heads found.'; }
            return;
        }
        data.forEach(function(p){
            var ext      = p.name_ext ? ' ' + p.name_ext : '';
            var fullName = p.last_name + ', ' + p.first_name + (p.middle_name ? ' ' + p.middle_name : '') + ext;
            var address  = [p.barangay, p.city_municipality].filter(Boolean).join(', ') || '—';
            var initials = ((p.first_name||'?')[0] + (p.last_name||'?')[0]).toUpperCase();
            var isFemale = (p.sex || '').toUpperCase() === 'FEMALE';
            var bgColor  = isFemale ? '#db2777' : '#2563eb';

            var avatarHtml = p.voter_picture
                ? '<div style="width:38px;height:38px;border-radius:50%;overflow:hidden;flex-shrink:0;border:1px solid #ddd;background:' + bgColor + ';display:flex;align-items:center;justify-content:center;">'
                    + '<img src="../nav/img_proxy.php?f=' + encodeURIComponent(p.voter_picture) + '" style="width:100%;height:100%;object-fit:cover;" '
                    + 'onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'flex\';">'
                    + '<span style="display:none;width:100%;height:100%;align-items:center;justify-content:center;font-size:.7rem;font-weight:700;color:#fff;">' + initials + '</span>'
                    + '</div>'
                : '<div style="width:38px;height:38px;border-radius:50%;flex-shrink:0;background:' + bgColor + ';color:#fff;display:flex;align-items:center;justify-content:center;font-size:.7rem;font-weight:700;">' + initials + '</div>';

                var tr = document.createElement('tr');
                tr.innerHTML =
                    '<td class="text-center" style="padding:4px;">'
                    +   avatarHtml
                    + '</td>'
                    + '<td style="text-align:left;">'
                    +   '<span class="fw-semibold">' + esc(fullName) + '</span>'
                    + '</td>'
                    + '<td>' + esc(address) + '</td>'
                    + '<td class="text-center">' + esc(p.age || '') + '</td>'
                    + '<td class="text-center"><button type="button" class="btn btn-success btn-sm px-3 py-1">Select</button></td>';
                tr.querySelector('button').addEventListener('click', function(){ confirmHead(p, fullName); });
                tbodyEl.appendChild(tr);
        });
        if (promptEl) promptEl.style.display = 'none';
        if (tableEl)  tableEl.style.display  = '';
    }

    function confirmHead(p, fullName) {
        var initials = ((p.first_name||'?')[0] + (p.last_name||'?')[0]).toUpperCase();
        var address  = [p.barangay, p.city_municipality, p.province].filter(Boolean).join(', ');
        var isFemale = (p.sex || '').toUpperCase() === 'FEMALE';
        var bgColor  = isFemale ? '#db2777' : '#2563eb';

        // Build avatar for confirmed card
        var avatarHtml = p.voter_picture
            ? '<img src="../nav/img_proxy.php?f=' + encodeURIComponent(p.voter_picture) + '" '
                + 'style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;" '
                + 'onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'flex\';">'
                + '<span style="display:none;width:100%;height:100%;align-items:center;justify-content:center;font-size:.7rem;font-weight:700;color:#fff;">' + initials + '</span>'
            : '<span style="color:#fff;font-size:.7rem;font-weight:700;">' + initials + '</span>';

        if (confirmedAv) {
            confirmedAv.style.background = p.voter_picture ? 'transparent' : bgColor;
            confirmedAv.style.overflow   = 'hidden';
            confirmedAv.style.padding    = '0';
            confirmedAv.innerHTML        = avatarHtml;
        }

        if (hhIdEl)        hhIdEl.value               = p.household_id;
        if (confirmedName) confirmedName.textContent   = fullName;
        if (confirmedAddr) confirmedAddr.textContent   = address;
        if (confirmedHhId) confirmedHhId.textContent   = 'HH ID: #' + p.household_id + (p.age ? ' · Age ' + p.age : '');
        if (confirmedCard) confirmedCard.style.display = 'flex';
        if (openBtn)       openBtn.style.display       = 'none';

        var provInp = document.getElementById('provinceInput');
        var city    = (p.city_municipality || '').toUpperCase();
        var brgy    = (p.barangay || '').toUpperCase();
        if (provInp) { provInp.value = (p.province || 'EASTERN SAMAR').toUpperCase(); if (hProvince) hProvince.value = provInp.value; }
        if (ddCity) {
            for (var i = 0; i < ddCity.options.length; i++) { if (ddCity.options[i].value.toUpperCase() === city) { ddCity.selectedIndex = i; break; } }
            if (hCity) hCity.value = city;
            fillBarangays(ddCity.value, brgy);
        }
        if (hBarangay) hBarangay.value = brgy;
        headLocked = true;
        if (locNote) locNote.style.display = 'block';
        pickerModal.hide();
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', function(){
            if (hhIdEl)        hhIdEl.value               = '';
            if (confirmedCard) confirmedCard.style.display = 'none';
            if (confirmedAv)   confirmedAv.textContent     = '';
            if (confirmedName) confirmedName.textContent   = '';
            if (confirmedAddr) confirmedAddr.textContent   = '';
            if (confirmedHhId) confirmedHhId.textContent   = '';
            if (openBtn)       openBtn.style.display       = '';
            headLocked = false;
            if (locNote) locNote.style.display = 'none';
        });
    }

    function esc(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
})();

/* Benefits add / remove rows */
var programOptions = (function(){
    var list = <?= json_encode(array_column($programsList, 'label')) ?>;
    if (!list.length) return '<option value="">— No programs found —</option>';
    var opts = '<option value="">— Select Program —</option>';
    list.forEach(function(n){ var safe = n.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;'); opts += '<option value="' + safe + '">' + safe + '</option>'; });
    return opts;
})();

var benefitTpl =
    '<div class="benefit-row benefit-item">' +
    '<div><label>Program Name <span class="req">*</span></label>' +
    '<select name="program_name[]" class="form-select form-select-sm" required>' + programOptions + '</select></div>' +
    '<div><label>Benefit Type <span class="req">*</span></label>' +
    '<select name="benefit_type[]" class="form-select form-select-sm" required>' +
    '<option value="">— Select —</option><option>Cash</option><option>Goods</option><option>Food</option>' +
    '<option>Medical</option><option>Educational</option><option>Other</option></select></div>' +
    '<div><label>Amount <span class="req">*</span></label>' +
    '<input type="number" step="0.01" name="amount[]" class="form-control form-control-sm" required></div>' +
    '<div><label>Date Received <span class="req">*</span></label>' +
    '<input type="date" name="date_received[]" class="form-control form-control-sm" required></div>' +
    '</div>';

var addBenefitBtn    = document.getElementById('addBenefitBtn');
var removeBenefitBtn = document.getElementById('removeBenefitBtn');
if (addBenefitBtn)    addBenefitBtn.addEventListener('click',    function(){ document.getElementById('benefits-wrapper').insertAdjacentHTML('beforeend', benefitTpl); });
if (removeBenefitBtn) removeBenefitBtn.addEventListener('click', function(){ var items = document.querySelectorAll('.benefit-item'); if (items.length > 1) items[items.length - 1].remove(); });

/* Change detection */
var isEditMode      = <?= $editing ? 'true' : 'false' ?>;
var initialSnapshot = '';

var FIELD_LABELS = {
    last_name:'Last Name', first_name:'First Name', middle_name:'Middle Name',
    name_ext:'Name Ext', sex:'Sex', civil_status:'Civil Status',
    birthday:'Birthday', age:'Age', occupation:'Occupation',
    cellphone_no:'Cellphone No.', course:'Course / Strand',
    status:'Status', remarks:'Remarks', relationship:'Relationship',
    educational_attainment:'Educational Attainment', religion:'Religion',
    purok:'Purok', __province:'Province', __city:'City/Municipality',
    __barangay:'Barangay', __benefits:'Received Benefits'
};

function captureBenefits() {
    var rows = document.querySelectorAll('#benefits-wrapper .benefit-item');
    var parts = [];
    rows.forEach(function(row){
        var prog   = (row.querySelector('[name="program_name[]"]')  || {value:''}).value.trim();
        var type   = (row.querySelector('[name="benefit_type[]"]')  || {value:''}).value.trim();
        var amount = (row.querySelector('[name="amount[]"]')        || {value:''}).value.trim();
        var date   = (row.querySelector('[name="date_received[]"]') || {value:''}).value.trim();
        parts.push(prog+'|'+type+'|'+amount+'|'+date);
    });
    return parts.join(';;');
}

function captureSnapshot() {
    syncHidden();
    var data = new URLSearchParams(new FormData(document.getElementById('mainForm')));
    data.set('__province', hProvince.value.trim().toUpperCase());
    data.set('__city',     hCity.value.trim().toUpperCase());
    data.set('__barangay', hBarangay.value.trim().toUpperCase());
    data.set('__benefits', captureBenefits());
    return data.toString();
}

function getChangedFields() {
    var oldP = new URLSearchParams(initialSnapshot);
    var newP = new URLSearchParams(captureSnapshot());
    var changed = [];
    Object.keys(FIELD_LABELS).forEach(function(key){
        if (ADDR_ALWAYS_LOCKED && ['__province','__city','__barangay'].indexOf(key) !== -1) return;
        var oldVal = oldP.getAll(key).map(function(v){ return v.trim(); }).sort().join('||');
        var newVal = newP.getAll(key).map(function(v){ return v.trim(); }).sort().join('||');
        if (oldVal !== newVal) changed.push(FIELD_LABELS[key]);
    });
    return changed;
}

setTimeout(function(){ if (!initialSnapshot) initialSnapshot = captureSnapshot(); }, 600);

/* AJAX Form Submit */
var mainForm     = document.getElementById('mainForm');
var submitBtn    = document.getElementById('submitBtn');
var isSubmitting = false;
var btnLabel     = <?= json_encode('<i class="bi bi-save me-1"></i>' . ($editing ? 'Update Record' : 'Save Record')) ?>;

var IS_EDITING_JS = <?= $editing ? 'true' : 'false' ?>;
var ORIG_REL_JS   = <?= json_encode($person['relationship'] ?? '') ?>;

function resetBtn() {
    isSubmitting = false;
    if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = btnLabel; }
}

function doSubmit() {
    syncHidden();

    if (isEditMode && initialSnapshot) {
        var changedFields = getChangedFields();
        if (!changedFields.length) {
            showToast('warning', 'No changes detected — the record is already up to date.', { duration: 4500, title: 'Nothing to save' });
            return;
        }
        <?php if ($isPersonFamilyHead && $editing): ?>
        var addrChanged = changedFields.some(function(f){ return ['Province','City/Municipality','Barangay'].indexOf(f) !== -1; });
        if (addrChanged) showToast('info', 'Address changes will be applied to <strong>all household members</strong> automatically.', { duration: 4000, title: 'Address Cascade' });
        <?php endif; ?>
        if (changedFields.length <= 4) showToast('info', 'Saving changes to: <strong>' + changedFields.join(', ') + '</strong>.', { duration: 3000, title: 'Changes detected' });
    }

    if (!isEditMode) {
        var ln = (document.querySelector('[name="last_name"]')  || {value:''}).value.trim();
        var fn = (document.querySelector('[name="first_name"]') || {value:''}).value.trim();
        var sx = (document.querySelector('[name="sex"]')        || {value:''}).value.trim();
        if (!ln || !fn || !sx) {
            showToast('error', 'Please fill in <strong>Last Name</strong>, <strong>First Name</strong>, and <strong>Sex</strong> before saving.', { duration: 5500, title: 'Required fields missing' });
            return;
        }
    }

    isSubmitting = true;
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

    var action   = mainForm.getAttribute('action') || 'add.php';
    var formData = new URLSearchParams(new FormData(mainForm)).toString();

    var xhr = new XMLHttpRequest();
    xhr.open('POST', action);
    xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With','XMLHttpRequest');

    xhr.onload = function(){
        resetBtn();
        if (xhr.status < 200 || xhr.status >= 300) { showToast('error', 'Server error (' + xhr.status + '). Please try again.'); return; }
        var json;
        try { json = JSON.parse(xhr.responseText); }
        catch(e) { showToast('error', 'Unexpected server response. Check console.', { duration: 6000 }); console.error('Non-JSON response:', xhr.responseText.substring(0, 500)); return; }

        if (json.ok) {
            setTimeout(function(){ initialSnapshot = captureSnapshot(); }, 150);
            showToast('success', json.msg, { duration: 5000 });
            if (json.split && json.splitMsg)  setTimeout(function(){ showToast('info',    json.splitMsg, { duration: 7000, title: 'Household Split' }); }, 700);
            if (json.dup   && json.dupMsg)    setTimeout(function(){ showToast('warning', json.dupMsg,   { duration: 7000, title: 'Duplicate Head Separated' }); }, 1200);
            <?php if ($isPersonFamilyHead && $editing): ?>
            if (json.cascade) setTimeout(function(){ showToast('info', 'Address synced to all household members.', { duration: 5500, title: 'Address Updated' }); }, 700);
            <?php endif; ?>
        } else {
            showToast('error', json.msg || 'Validation failed. Please check your inputs.', { duration: 6000 });
        }
    };
    xhr.onerror = function(){ showToast('error', 'Network error — please try again.'); resetBtn(); };
    xhr.send(formData);
}

if (submitBtn) {
    submitBtn.addEventListener('click', function(){
        if (isSubmitting) return;

        var isSpousePromotion = IS_EDITING_JS && ORIG_REL_JS === 'Spouse' && relSel.value === 'Family Head';

        if (isSpousePromotion) {
            Swal.fire({
                icon: 'warning',
                title: 'Promote Spouse to Family Head?',
                html:
                    'This will create a <strong>new household</strong> for this person.<br><br>' +
                    'The <strong>original household</strong> and all its remaining members ' +
                    '(family head, sons, daughters) will stay <strong>unchanged</strong>.<br><br>' +
                    '<em>This action takes effect when you confirm below and click Save.</em>',
                showCancelButton:   true,
                confirmButtonText:  '<i class="bi bi-house-add me-1"></i> Yes, Promote & Create New Household',
                cancelButtonText:   'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor:  '#6c757d',
                reverseButtons:     true,
            }).then(function(result){
                if (result.isConfirmed) {
                    doSubmit();
                } else {
                    relSel.value = ORIG_REL_JS;
                    var banner = document.getElementById('spousePromoteBanner');
                    if (banner) banner.style.display = 'none';
                    var badge = document.getElementById('spouseBadge');
                    if (badge) badge.style.display = '';
                    setAddrFieldsLocked(true);
                }
            });
            return;
        }

        doSubmit();
    });
}

})();
</script>

<!-- Replace your @media style block with this script at the bottom of add.php -->
<script>
(function () {
    var STYLE_ID  = 'ap-scoped-media';
    var WRAPPER_ID = 'ap-modal-wrapper';

    // Add a wrapper ID to the modal content root
    var rootEl = document.currentScript
        ? document.currentScript.closest('.modal-content, .ap-header, [id="viewContent"]')
        : null;

    // Fallback: mark the viewContent div
    var viewContent = document.getElementById('viewContent');
    if (viewContent && !viewContent.id.includes('ap-modal-wrapper')) {
        viewContent.setAttribute('data-ap-modal', 'true');
    }

    function applyScope() {
        var w        = window.innerWidth;
        var existing = document.getElementById(STYLE_ID);

        if (w >= 1000 && w <= 1625) {
            if (existing) return;

            var base = '[data-ap-modal="true"]';
            var selectors = [
                base + ' .ap-header *',
                base + ' .ap-body .ap-label',
                base + ' .ap-body .ap-input .form-control',
                base + ' .ap-body .ap-input .form-select',
                base + ' .ap-body .benefit-row label',
                base + ' .ap-body .benefit-row .form-control',
                base + ' .ap-body .benefit-row .form-select',
                base + ' .ap-body .ap-section-title',
                base + ' .ap-body .ap-benefits-title',
                base + ' .ap-body .addr-locked-banner',
                base + ' .ap-body .spouse-promote-badge',
                base + ' .ap-footer *',
                base + ' .ap-footer .btn'
            ];

            var style = document.createElement('style');
            style.id  = STYLE_ID;
            style.textContent = selectors.join(', ') + ' { font-size: 1rem !important; }';
            document.head.appendChild(style);
        } else {
            if (existing) existing.remove();
        }
    }

    applyScope();
    window.addEventListener('resize', applyScope);

    var modalEl = document.getElementById('viewModal');
    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function () {
            var s = document.getElementById(STYLE_ID);
            if (s) s.remove();
            // Clean up the marker
            var vc = document.getElementById('viewContent');
            if (vc) vc.removeAttribute('data-ap-modal');
        });
    }
})();
</script>