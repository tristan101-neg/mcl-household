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
$linkedHousehold    = null;
$linkedHead         = null;
$householdIdFromUrl = intval($_GET['household_id'] ?? 0);

if ($householdIdFromUrl && !$editing) {
    $db = getDB();

    $hhStmt = $db->prepare("SELECT * FROM households WHERE id = ?");
    $hhStmt->execute([$householdIdFromUrl]);
    $linkedHousehold = $hhStmt->fetch() ?: null;

    $hdStmt = $db->prepare("
        SELECT * FROM persons
        WHERE household_id = ? AND relationship = 'Household Head'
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
    $hasHead      = in_array('Household Head', $existingRels);
    $memberCount  = count($existingRels);
}

if ($editing && !empty($person['household_id'])) {
    $db = getDB();
    $relStmt = $db->prepare("SELECT relationship FROM persons WHERE household_id = ? AND id != ?");
    $relStmt->execute([$person['household_id'], $editId]);
    $existingRels = array_column($relStmt->fetchAll(), 'relationship');
    $hasSpouse    = in_array('Spouse', $existingRels);
    $hasHead      = in_array('Household Head', $existingRels);
    $memberCount  = count($existingRels) + 1;
}

$householdHasHead = $hasHead;

$isPersonHouseholdHead = ($editing && ($person['relationship'] ?? '') === 'Household Head');
$isPersonSpouse     = ($editing && ($person['relationship'] ?? '') === 'Spouse');

// ── Handle POST ───────────────────────────────────────────────────────────────
$success          = false;
$errors           = [];
$newHHId          = null;
$splitHappened    = false;
$dupHeadSeparated = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $relationship = $_POST['relationship'] ?? 'Household Head';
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

    if ($relationship === 'Household Head') {
        if (!$province) $errors[] = 'Province is required for a Household Head.';
        if (!$city)     $errors[] = 'City/Municipality is required for a Household Head.';
        if (!$barangay) $errors[] = 'Barangay is required for a Household Head.';
    } elseif ($relationship === 'Other') {
        $householdId = intval($_POST['household_id'] ?? 0) ?: null;
    } else {
        $householdId = intval($_POST['household_id'] ?? 0);
        if (!$householdId) $errors[] = 'Please search and select a Household Head.';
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

            $oldPersonValues = null;
            if ($editing) {
                $snapStmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
                $snapStmt->execute([$editId]);
                $oldPersonValues = $snapStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $oldBenefits = [];
            if ($editing && isset($_POST['program_name'])) {
                $obStmt = $db->prepare("SELECT * FROM received_benefits WHERE person_id = ? ORDER BY id ASC");
                $obStmt->execute([$editId]);
                $oldBenefits = $obStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            $originalRelationship = $person['relationship'] ?? '';
            $originalHouseholdId  = intval($person['household_id'] ?? 0);
            $isSpousePromotion    = $editing
                                && $originalRelationship === 'Spouse'
                                && $relationship         === 'Household Head';

            if ($isSpousePromotion) {
                $origHeadStmt = $db->prepare("
                    SELECT id FROM persons
                    WHERE household_id = ? AND relationship = 'Household Head' AND id != ?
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

            if ($relationship === 'Household Head' && !$isSpousePromotion) {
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
                'sex'                    => strtoupper($sex),
                'civil_status'           => strtoupper(trim($_POST['civil_status'] ?? '')),
                'birthday'               => $birthday,
                'age'                    => $age,
                'educational_attainment' => strtoupper(trim($_POST['educational_attainment'] ?? '')),
                'occupation'             => strtoupper(trim($_POST['occupation']    ?? '')),
                'cellphone_no'           => strtoupper(trim($_POST['cellphone_no']  ?? '')),
                'course'                 => strtoupper(trim($_POST['course']        ?? '')),
                'religion'               => strtoupper(trim($_POST['religion']      ?? '')),
                'status'                 => strtoupper(trim($_POST['status']        ?? '')),
                'remarks'                => strtoupper(trim($_POST['remarks'] ?? '')),
                'relationship'           => $relationship,
            ];

            // ══ Duplicate check: same full name + same address ══════════════════
            $dupPersonStmt = $db->prepare("
                SELECT id FROM persons
                WHERE last_name = ?
                  AND first_name = ?
                  AND middle_name = ?
                  AND province = ?
                  AND city_municipality = ?
                  AND barangay = ?
                  AND purok = ?
                  AND id != ?
                LIMIT 1
            ");
            $dupPersonStmt->execute([
                $fields['last_name'],
                $fields['first_name'],
                $fields['middle_name'],
                $fields['province'],
                $fields['city_municipality'],
                $fields['barangay'],
                $fields['purok'],
                $editing ? $editId : 0,
            ]);
            if ($dupPersonStmt->fetch()) {
                throw new Exception('A person with the same full name and address already exists.');
            }

            if ($editing) {
                $sets = implode(', ', array_map(fn($k) => "`$k` = :$k", array_keys($fields)));
                $db->prepare("UPDATE persons SET $sets WHERE id = :_id")
                ->execute(array_merge($fields, [':_id' => $editId]));
                $personId = $editId;
                $newHHId  = $householdId;

                $audit->logUpdate('persons', $personId, $oldPersonValues ?? [], $fields);

            } else {
                $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($fields)));
                $phs  = implode(', ', array_map(fn($k) => ":$k",  array_keys($fields)));
                $db->prepare("INSERT INTO persons ($cols) VALUES ($phs)")->execute($fields);
                $personId = (int)$db->lastInsertId();
                $newHHId  = $householdId;

                $audit->logInsert('persons', $personId, $fields);
            }

            // ══ FEATURE 1: Detect & fix duplicate Household Heads ═══════════════
            if ($relationship === 'Household Head' && !$isSpousePromotion && $householdId) {
                $dupStmt = $db->prepare("
                    SELECT id, first_name, last_name, province, city_municipality, barangay
                    FROM persons
                    WHERE household_id = ? AND relationship = 'Household Head' AND id != ?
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

                $programs    = (array)($_POST['program_name']    ?? []);
                $types       = (array)($_POST['benefit_type']    ?? []);
                $amounts     = (array)($_POST['amount']          ?? []);
                $dates       = (array)($_POST['date_received']   ?? []);
                $descs       = (array)($_POST['description']     ?? []);
                $remks       = (array)($_POST['benefit_remarks'] ?? []);
                $newBenefits = [];

                for ($i = 0; $i < count($programs); $i++) {
                    $prog   = trim($programs[$i]    ?? '');
                    $type   = trim($types[$i]       ?? '');
                    $desc   = trim($descs[$i]       ?? '');
                    $amount = trim($amounts[$i]     ?? '');
                    $date   = trim($dates[$i]       ?? '') ?: null;
                    $remk   = trim($remks[$i]       ?? '');

                    if ($prog === '' && $type === '' && $amount === '' && !$date) continue;

                    if ($prog === '') {
                        throw new Exception('Assistance Name is required for row ' . ($i + 1) . '.');
                    }
                    if ($type === '') {
                        throw new Exception('Benefit Type is required for assistance "' . $prog . '".');
                    }
                    if ($amount === '') {
                        throw new Exception('Amount is required for assistance "' . $prog . '".');
                    }
                    if (!$date) {
                        throw new Exception('Date Received is required for assistance "' . $prog . '".');
                    }

                    $bStmt->execute([$personId, $prog, $type, $desc, $amount, $date, $remk]);

                    $newBenefits[] = [
                        'program_name'  => $prog,
                        'benefit_type'  => $type,
                        'description'   => $desc,
                        'amount'        => $amount,
                        'date_received' => $date,
                        'remarks'       => $remk,
                    ];
                }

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

            $addressCascaded = ($isPersonHouseholdHead && $editing && !$isSpousePromotion);

            if ($editing) {
                $stmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
                $stmt->execute([$editId]);
                $person = $stmt->fetch();
            }

        } catch (Throwable $ex) {
            $db->rollBack();
            $errors[] = '' . $ex->getMessage();
        }
    }
}

// ── Display values ────────────────────────────────────────────────────────────
$defaultRelationship = $householdIdFromUrl ? ($hasSpouse ? 'Son' : 'Spouse') : 'Household Head';
$curRelationship     = $_POST['relationship'] ?? ($person['relationship'] ?? $defaultRelationship);
$pageTitle           = $editing ? 'Edit Person' : 'Add New Person';
$pageIcon            = $editing ? 'pencil' : 'plus';

$curProvince = strtoupper($_POST['province'] ?? ($person['province'] ?? ($linkedHousehold['province'] ?? 'EASTERN SAMAR')));
if (!$curProvince) $curProvince = 'EASTERN SAMAR';

$curCity     = strtoupper($_POST['city_municipality'] ?? ($person['city_municipality'] ?? ($linkedHousehold['city_municipality'] ?? '')));
$curBarangay = strtoupper($_POST['barangay']          ?? ($person['barangay']          ?? ($linkedHousehold['barangay']          ?? '')));

// ── Fetch programs list ───────────────────────────────────────────────────────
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

// ── Fetch assistance types list ────────────────────────────────────────────
$assistanceTypesList = [];
$typesLoadError      = '';

try {
    $db  = getDB();
    $raw = $db->query("SELECT * FROM assistance_types ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($raw as $row) {
        $labelCol = null;
        foreach (['name', 'type_name', 'title', 'label'] as $try) {
            if (array_key_exists($try, $row) && trim($row[$try]) !== '') {
                $labelCol = $try;
                break;
            }
        }
        if (!$labelCol) continue;

        $assistanceTypesList[] = trim($row[$labelCol]);
    }

    sort($assistanceTypesList, SORT_STRING | SORT_FLAG_CASE);

} catch (Throwable $e) {
    $typesLoadError = $e->getMessage();
    $assistanceTypesList = ['Cash','Goods','Food','Medical','Educational','Other'];
}

// ── Toast data ────────────────────────────────────────────────────────────────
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
        $splitMsg = 'Spouse promoted to Household Head. A new household has been created for them. The original household and its remaining members are unchanged.';
    }
    if ($dupHeadSeparated) {
        $dupMsg = 'A duplicate Household Head (<strong>' . htmlspecialchars($dupHeadName ?? '') . '</strong>) was detected and automatically moved to a new separate household.';
    }
} elseif (!empty($errors)) {
    $toastType = 'error';
    $toastMsg  = implode(' | ', $errors);
}

// ── JSON early-return for AJAX POST ──────────────────────────────────────────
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
            'personId' => (int)($personId ?? 0),
        ]
        : ['ok' => false, 'msg' => $toastMsg]
    );
    exit;
}

// ── Is non-head? ──────────────────────────────────────────────────────────────
$isNonHeadEdit = $editing && ($person['relationship'] ?? '') !== 'Household Head' && $hasHead;
$isNonHeadAdd  = !$editing && $householdIdFromUrl && $linkedHousehold && $hasHead;

// ── Linked head display ───────────────────────────────────────────────────────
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

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.10.0/css/bootstrap-datepicker3.min.css">

<style>
/* ══ Clean, audit-log-style layout: label above field, boxed inputs ══ */
.ap-header {
    background-color: #fff;
    color: #111827;
    padding: clamp(10px, 1.4vw, 16px) clamp(16px, 1.8vw, 22px);
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-radius: 12px 12px 0 0;
    border-bottom: 1px solid #e5e7eb;
}
.ap-header i.bi { color: #2563eb; }
.ap-header h5 { margin: 0; font-size: clamp(.8rem, 1vw, 1rem); font-weight: 700; letter-spacing: .02em; }
.ap-header .fw-semibold { font-size: clamp(.85rem, 1.15vw, 1.05rem); color: #111827; }
.ap-header .fs-5 { font-size: clamp(.9rem, 1.15vw, 1.1rem) !important; }
.ap-header .fs-4 { font-size: clamp(1rem, 1.4vw, 1.35rem) !important; }

.ap-body {
    padding: 0;
    background: #fff;
    overflow-y: auto;
    max-height: calc(85vh - 110px);
}
.ap-footer {
    padding: clamp(10px, 1.1vw, 14px) clamp(16px, 1.6vw, 20px);
    background: #fff;
    border-top: 1px solid #e5e7eb;
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    border-radius: 0 0 12px 12px;
    font-size: clamp(.72rem, .85vw, .85rem);
}
.ap-btn-cancel {
    background: #fff;
    border: 1px solid #d1d5db;
    color: #374151;
}
.ap-btn-cancel:hover { background: #f3f4f6; color: #111827; }
.ap-btn-save {
    background: #2563eb;
    border: 1px solid #2563eb;
    color: #fff;
}
.ap-btn-save:hover { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }

.ap-panels { display: flex; flex-direction: column; border-bottom: 1px solid #eef0f2; }
.ap-left,
.ap-right {
    width: 100%;
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 18px;
    border-right: none;
    border-bottom: 1px solid #eef0f2;
    padding-bottom: clamp(4px, .6vw, 8px);
}
.ap-right { border-bottom: none; }

@media (max-width: 700px) {
    .ap-left, .ap-right { grid-template-columns: 1fr; }
}

/* Fields that should span the full width of the grid */
.ap-right > .ap-section-title,
.ap-right > .addr-locked-banner,
.ap-right > .spouse-promote-badge,
#relationship-field,
#head-search-section {
    grid-column: 1 / -1;
}

.ap-section-title {
    font-size: clamp(.66rem, .8vw, .76rem);
    font-weight: 700;
    letter-spacing: .07em;
    text-transform: uppercase;
    color: #6b7280;
    padding: clamp(14px, 1.4vw, 18px) clamp(16px, 1.6vw, 20px) clamp(6px, .8vw, 8px);
    background: transparent;
    margin: 0;
}
.ap-left > .ap-section-title { grid-column: 1 / -1; }

.ap-field {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    padding: clamp(6px, .8vw, 9px) clamp(16px, 1.6vw, 20px);
}
.ap-label {
    width: auto;
    min-width: 0;
    padding: 0 0 clamp(4px, .5vw, 6px) 0;
    font-size: clamp(.7rem, .85vw, .82rem);
    font-weight: 500;
    color: #4b5563;
    flex-shrink: 0;
    border-right: none;
}
.ap-input {
    flex: 1;
    padding: 0;
}
.ap-input .form-control,
.ap-input .form-select {
    font-size: clamp(.75rem, .9vw, .95rem);
    border-radius: 8px;
    border: 1px solid #d1d5db;
    padding: clamp(6px, .8vw, 9px) clamp(10px, 1.1vw, 13px);
    height: auto;
    background: #fff;
}
.ap-input .form-control:focus,
.ap-input .form-select:focus {
    border-color: #93c5fd;
    box-shadow: 0 0 0 3px rgba(37,99,235,.12);
    outline: none;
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
    border-radius: 8px;
}
.benefit-row .form-control:focus,
.benefit-row .form-select:focus {
    border-color: #93c5fd;
    box-shadow: 0 0 0 3px rgba(37,99,235,.12);
    outline: none;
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
#headPickerTable th { border-bottom: none !important; }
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
    border-radius: 8px;
    padding: clamp(5px, .7vw, 8px) clamp(8px, 1vw, 12px);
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
    background: none; border: 1px solid #86efac; border-radius: 6px;
    color: #16a34a; font-size: clamp(.62rem, .75vw, .74rem); font-weight: 600;
    padding: clamp(2px, .3vw, 3px) clamp(5px, .7vw, 8px); cursor: pointer; transition: all .12s;
} 
#confirmed-head-card .ch-clear:hover { background: #dcfce7; border-color: #4ade80; }

.loc-note {
    font-size: clamp(.62rem, .75vw, .75rem);
    background: #e8f4fd;
    border-left: 3px solid #3498db;
    border-radius: 4px;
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
    border-radius: 6px;
    padding: clamp(5px, .7vw, 7px) clamp(10px, 1.2vw, 14px);
    font-size: clamp(.65rem, .8vw, .82rem);
    color: #7c4f00;
    font-weight: 600;
    margin: 8px clamp(16px, 1.6vw, 20px) 0;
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
    margin: 6px clamp(16px, 1.6vw, 20px) 4px 0;
}
.spouse-promote-badge i { color: #d97706; font-size: clamp(.85rem, 1vw, 1rem); }

.btn { font-size: clamp(.65rem, .82vw, .9rem) !important; }
.btn-sm { padding: clamp(3px, .4vw, 5px) clamp(7px, .9vw, 11px) !important; }
#openHeadPickerBtn {
    border-color: transparent;
    border-radius: 8px;
}
#openHeadPickerBtn:hover {
    background-color: #3762f0 !important;
    color: #fff !important;
}
#openHeadPickerBtn:focus,
#openHeadPickerBtn:focus-visible,
#openHeadPickerBtn:active {
    box-shadow: none !important;
    outline: none !important;
}
</style>

<!-- ══ HEADER ══════════════════════════════════════════════════════════════ -->
<div class="ap-header px-3 d-flex align-items-center justify-content-between">
    <div class="d-flex align-items-center gap-2">
        <i class="bi bi-person-<?= $pageIcon ?>-fill fs-4"></i>
        <span class="fw-semibold fs-5"><?= $pageTitle ?></span>
        <?php if ($isNonHeadEdit): ?>
        <span class="ms-2" style="font-size:.8rem; font-weight:700; background:#eef2ff; border:1px solid #c7d2fe; border-radius:25px; color:#3730a3; padding:.30em .65em; display:inline-block;">
            <?= htmlspecialchars($person['relationship']) ?>
        </span>
        <?php endif; ?>
    </div>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<!-- ══ BODY ════════════════════════════════════════════════════════════════ -->
<div class="ap-body">

    <form method="POST"
        action="/backend/residents/res_add.php<?= $editing ? '?edit='.$editId : ($householdIdFromUrl ? '?household_id='.$householdIdFromUrl : '') ?>"
        id="mainForm" novalidate>

        <input type="hidden" name="province"          id="hProvince" value="<?= htmlspecialchars($curProvince ?: 'EASTERN SAMAR') ?>">
        <input type="hidden" name="city_municipality" id="hCity"     value="<?= htmlspecialchars($curCity) ?>">
        <input type="hidden" name="barangay"          id="hBarangay" value="<?= htmlspecialchars($curBarangay) ?>">

        <?php
        $curProfileImg = $person['profile_image'] ?? '';
        $profileImgSrc = $curProfileImg ? '/assets/res-img/' . htmlspecialchars($curProfileImg) : '';
        ?>
        <div class="ap-field" style="flex-direction:row;align-items:center;border-bottom:1px solid #eef0f2;padding:10px 20px;gap:10px;">
            <div id="profileImgPreview" style="width:44px;height:44px;border-radius:50%;background:#e2e8f0;border:1px solid #cbd5e1;display:flex;align-items:center;justify-content:center;overflow:hidden;flex-shrink:0;">
                <?php if ($profileImgSrc): ?>
                <img src="<?= $profileImgSrc ?>" style="width:100%;height:100%;object-fit:cover;" id="profileImgPreviewImg">
                <?php else: ?>
                <i class="bi bi-person-fill text-secondary" id="profileImgPreviewIcon"></i>
                <?php endif; ?>
            </div>
            <input type="hidden" name="profile_image" id="profileImageHidden" value="<?= htmlspecialchars($curProfileImg) ?>">
            <input type="file" id="profileImageFile" accept="image/*" class="d-none">
            <button type="button" id="uploadPhotoBtn" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-camera-fill me-1"></i>Upload Photo
            </button>
            <button type="button" id="removePhotoBtn" class="btn btn-outline-danger btn-sm" style="<?= $curProfileImg ? '' : 'display:none;' ?>">
                <i class="bi bi-trash3-fill me-1"></i>Remove
            </button>
            <span id="photoUploadStatus" class="small text-muted"></span>
        </div>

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
                        <input type="text" id="birthdayDisplay" class="form-control form-control-sm"
                            placeholder="mm/dd/yyyy" autocomplete="off" readonly
                            style="cursor:pointer;background:#fff;">
                        <input type="hidden" name="birthday" id="birthday" value="<?= $bd ?>">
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
                    <span class="ap-label">Cellphone No.</span>
                    <div class="ap-input">
                        <input type="tel" name="cellphone_no" class="form-control form-control-sm"
                            value="<?= $phone ?>" placeholder="e.g. 09171234567" maxlength="20">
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
                    <span>Address is managed by the <strong>Household Head</strong>. Only the Household Head can change the household address.</span>
                </div>
                <?php else: ?>
                <div class="addr-locked-banner" id="addrLockedBanner" style="display:none;">
                    <i class="bi bi-lock-fill"></i>
                    <span>Address is inherited from the selected <strong>Household Head</strong>.</span>
                </div>
                <?php endif; ?>

                <div class="spouse-promote-badge" id="spousePromoteBanner">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span>
                        Changing to <strong>Household Head</strong> will <strong>create a new household</strong> for this person.
                        The original household and all remaining members stay unchanged.
                    </span>
                </div>

                <!-- Relationship -->
                <div class="ap-field" id="relationship-field">
                    <span class="ap-label">Relationship <span class="req">*</span></span>
                    <div class="ap-input">
                        <select name="relationship" id="relationship" class="form-select form-select-sm" required>
                            <?php
                            $rels = [
                                'Household Head','Spouse','Son','Daughter','Father','Mother',
                                'Father-in-Law','Mother-in-Law','Son-in-Law','Daughter-in-Law',
                                'Brother','Sister','Grandfather','Grandmother','Grandchild',
                                'Nephew','Niece','Uncle','Aunt','Cousin','Boarder','House Helper','Other',
                            ];
                            foreach ($rels as $r):
                                if ($householdIdFromUrl && !$editing && $r === 'Household Head' && $hasHead) continue;
                                if ($hasSpouse && $r === 'Spouse' && ($person['relationship'] ?? '') !== 'Spouse') continue;
                            ?>
                            <option value="<?= $r ?>" <?= $curRelationship === $r ? 'selected' : '' ?>><?= $r ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Household Head Search -->
                <div id="head-search-section" class="ap-field">
                    <span class="ap-label">Household Head <span class="req">*</span></span>
                    <div class="ap-input" style="padding-right: 0;">

                        <input type="hidden" name="household_id" id="household_id"
                            value="<?= htmlspecialchars($_POST['household_id'] ?? ($person['household_id'] ?? $householdIdFromUrl)) ?>">

                        <?php if (!$linkedHead): ?>
                        <button type="button" id="openHeadPickerBtn" class="btn btn-outline-primary btn-sm w-100">
                            <i class="bi bi-people-fill me-1"></i>Browse &amp; Select Household Head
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
                            <i class="bi bi-info-circle me-1"></i>Address from household head's household.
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

                <p class="ap-section-title">Additional Info</p>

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
                <span>Received Assistance</span>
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
                        <label>Assistance Name <span class="req">*</span></label>
                        <select name="program_name[]" class="form-select form-select-sm" required>
                            <option value="">— Select Assistance —</option>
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
                            <?php foreach ($assistanceTypesList as $t): ?>
                            <option value="<?= htmlspecialchars($t) ?>" <?= ($b['benefit_type'] ?? '') === $t ? 'selected' : '' ?>><?= htmlspecialchars($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Amount <span class="req">*</span></label>
                        <input type="number" step="0.01" name="amount[]"
                            class="form-control form-control-sm"
                            value="<?= htmlspecialchars($b['amount']) ?>" required>
                    </div>
                    <div>
                        <label>Date Received <span class="req">*</span></label>
                        <input type="date" name="date_received[]"
                            class="form-control form-control-sm"
                            value="<?= htmlspecialchars($b['date_received']) ?>" required>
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
    <div class="modal-dialog" style="max-width:700px; margin-top: 80px;">
        <div class="modal-content" style="border-radius:16px; border:none; box-shadow:0 8px 32px rgba(0,0,0,.18);">
            <!-- Search Bar -->
            <div style="display:flex; align-items:center; padding:12px 16px; gap:10px; border-bottom:1px solid #f0f0f0;">
                <i class="bi bi-search" style="font-size:1.1rem; color:#6b7280; flex-shrink:0;"></i>
                <input type="text" id="headPickerSearch"
                    style="flex:1; border:none; outline:none; font-size:.95rem; color:#111827; background:transparent;"
                    placeholder="Type a name to search persons..."
                    autocomplete="off" spellcheck="false">
                <button type="button" data-bs-dismiss="modal"
                    style="background:none; border:1px solid #d1d5db; border-radius:6px; width:28px; height:28px; display:flex; align-items:center; justify-content:center; cursor:pointer; color:#6b7280; flex-shrink:0;">
                    <i class="bi bi-x" style="font-size:1rem;"></i>
                </button>
            </div>
            <!-- Results -->
            <div id="headPickerTableWrap" style="max-height:360px; overflow-y:auto; background:#f9fafb; border-radius:0 0 16px 16px;">
                <div id="headPickerPrompt" style="text-align:center; color:#6b7280; padding:40px 20px; font-size:.88rem;">
                    Start typing to search persons...
                </div>
                <table class="table table-sm table-hover mb-0" id="headPickerTable" style="display:none; background:#fff;">
                    <thead class="table-primary" style="position:sticky;top:0;z-index:1;">
                        <tr class="align-middle">
                            <th class="text-center" style="width:48px;">Photo</th>
                            <th class="text-center">Name</th>
                            <th class="text-center">Address</th>
                            <th class="text-center" style="width:60px;">Age</th>
                            <th class="text-center" style="width:70px;">Select</th>
                        </tr>
                    </thead>
                    <tbody id="headPickerTbody"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- ══ FOOTER ══════════════════════════════════════════════════════════════ -->
<div class="ap-footer">
    <?php if ($isPersonHouseholdHead && $editing): ?>
    <span class="text-muted small me-auto align-self-center">
        <i class="bi bi-arrow-repeat me-1 text-primary"></i>
        Updating address will sync to all household members.
    </span>
    <?php endif; ?>
    <?php if ($isPersonSpouse && $editing): ?>
    <span class="text-muted small me-auto align-self-center" id="spouseFooterNote">
        <i class="bi bi-person-heart me-1 text-info"></i>
        Changing relationship to <strong>Household Head</strong> will create a new household.
    </span>
    <?php endif; ?>
    <button type="button" class="btn ap-btn-cancel px-4 fw-semibold" data-bs-dismiss="modal">Cancel</button>
    <button type="button" id="submitBtn" class="btn ap-btn-save px-4 fw-semibold">
        <?= $editing ? 'Update Record' : 'Save Record' ?>
    </button>
</div>

<!-- ══ SCRIPTS ══════════════════════════════════════════════════════════════ -->
 <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.10.0/js/bootstrap-datepicker.min.js"></script>
<script>
(function () {
'use strict';

function showToast(type, message, opts) {
    opts = opts || {};
    var TITLES = { success: 'Success', error: 'Error', warning: 'Warning', info: 'Info' };
    Swal.fire({
        icon:  type,
        title: opts.title || TITLES[type] || '',
        html:  message,
        width: 420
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
        ? 'Select a <strong>Household Head</strong> first — address will be filled automatically.'
        : 'Only the <strong>Household Head</strong> can change the household address.';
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
        var isFH = relSel.value === 'Household Head';
        ddBarangay.disabled = !isFH || list.length === 0 || headLocked;
        ddBarangay.classList.toggle('addr-js-locked', !isFH);
    }
}

fetch('/ph_municipal_brgy_2019v2.json')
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
        if (relSel.value !== 'Household Head') return;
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
    var isFH    = relSel.value === 'Household Head';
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

/* ── Relationship ↔ Gender sync ─────────────────────────────────────────── */
(function () {
    var FEMALE_RELS = ['Spouse', 'Daughter', 'Mother', 'Mother-in-Law', 'Daughter-in-Law',
                       'Sister', 'Grandmother', 'Niece', 'Aunt', 'House Helper'];
    var MALE_RELS   = ['Son', 'Father', 'Father-in-Law', 'Son-in-Law',
                       'Brother', 'Grandfather', 'Nephew', 'Uncle', 'Boarder'];

    var relSel2 = document.getElementById('relationship');
    var sexSel  = document.querySelector('[name="sex"]');
    if (!relSel2 || !sexSel) return;

    var ALL_RELS = [
        'Household Head','Spouse','Son','Daughter','Father','Mother',
        'Father-in-Law','Mother-in-Law','Son-in-Law','Daughter-in-Law',
        'Brother','Sister','Grandfather','Grandmother','Grandchild',
        'Nephew','Niece','Uncle','Aunt','Cousin','Boarder','House Helper','Other'
    ];

    relSel2.addEventListener('change', function () {
        var rel = this.value;
        if (FEMALE_RELS.indexOf(rel) !== -1)      { sexSel.value = 'FEMALE'; }
        else if (MALE_RELS.indexOf(rel) !== -1)   { sexSel.value = 'MALE'; }
    });

    sexSel.addEventListener('change', function () {
        var sex     = this.value;
        var current = relSel2.value;
        while (relSel2.options.length > 0) relSel2.remove(0);
        ALL_RELS.forEach(function (rel) {
            if (rel === 'Household Head' && typeof HOUSEHOLD_HAS_HEAD !== 'undefined' && HOUSEHOLD_HAS_HEAD) return;
            if (rel === 'Spouse'      && typeof hasSpouse          !== 'undefined' && hasSpouse)          return;
            var isFemaleRel = FEMALE_RELS.indexOf(rel) !== -1;
            var isMaleRel   = MALE_RELS.indexOf(rel)   !== -1;
            if (sex === 'FEMALE' && isMaleRel)   return;
            if (sex === 'MALE'   && isFemaleRel) return;
            var o = document.createElement('option');
            o.value = rel; o.textContent = rel;
            if (rel === current) o.selected = true;
            relSel2.appendChild(o);
        });
        if (relSel2.value !== current) relSel2.value = '';
        applyLock();
    });
})();

/* ── Spouse → Family Head promotion warning ─────────────────────────────── */
(function(){
    var IS_EDITING    = <?= $editing ? 'true' : 'false' ?>;
    var ORIG_REL      = <?= json_encode($person['relationship'] ?? '') ?>;
    var promoteBanner = document.getElementById('spousePromoteBanner');
    var footerNote    = document.getElementById('spouseFooterNote');
    if (!IS_EDITING || ORIG_REL !== 'Spouse' || !relSel) return;
    relSel.addEventListener('change', function() {
        var isPromoting = (this.value === 'Household Head');
        if (promoteBanner) promoteBanner.style.display = isPromoting ? 'flex' : 'none';
        if (isPromoting) {
            if (addrBanner) addrBanner.style.display = 'none';
            setAddrFieldsLocked(false);
            if (ddCity)     { ddCity.disabled     = false; ddCity.classList.remove('addr-js-locked'); }
            if (ddBarangay) { ddBarangay.disabled  = false; ddBarangay.classList.remove('addr-js-locked'); }
        }
        if (!isPromoting && ORIG_REL === 'Spouse') setAddrFieldsLocked(true);
    });
})();

/* ── Family Head Picker Modal ───────────────────────────────────────────── */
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

    <?php if ($editing && ($person['relationship'] ?? '') !== 'Household Head' && !empty($person['household_id'])): ?>
    fetch('/backend/residents/api.php?action=household_preview&id=<?= $person['household_id'] ?>')
        .then(function(r){ return r.json(); })
        .then(function(data){
            var head = data.find(function(m){ return m.relationship === 'Household Head'; });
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
                if (confirmedName) confirmedName.textContent = '(No Household Head assigned)';
                if (confirmedAddr) confirmedAddr.textContent = '';
                if (confirmedHhId) confirmedHhId.textContent = 'HH ID: #<?= $person['household_id'] ?>';
            }
            if (confirmedCard) confirmedCard.style.display = 'flex';
            if (openBtn)       openBtn.style.display       = 'none';
        }).catch(function(){});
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
        if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-search fs-3 d-block mb-2 text-secondary"></i>Type a name above to search for household heads.'; }
    }

    function doPickerSearch(q) {
        if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<div class="spinner-border spinner-border-sm text-primary me-2"></div>Searching…'; }
        if (tableEl) tableEl.style.display = 'none';
        fetch('/backend/residents/api.php?action=search_heads&q=' + encodeURIComponent(q))
            .then(function(r){ return r.json(); })
            .then(function(data){ renderPickerTable(data); })
            .catch(function(){ if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-exclamation-circle text-danger me-1"></i>Search failed. Try again.'; } });
    }

    function renderPickerTable(data) {
        tbodyEl.innerHTML = '';
        if (!data.length) {
            if (tableEl) tableEl.style.display = 'none';
            if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-person-x fs-3 d-block mb-2 text-secondary"></i>No household heads found.'; }
            return;
        }
        data.forEach(function(p){
            var ext      = p.name_ext ? ' ' + p.name_ext : '';
            var fullName = p.last_name + ', ' + p.first_name + (p.middle_name ? ' ' + p.middle_name : '') + ext;
            var address  = [p.barangay, p.city_municipality].filter(Boolean).join(', ') || '—';
            var isFemale = (p.sex || '').toUpperCase() === 'FEMALE';
            var placeholderIcon = isFemale ? '/assets/icon/female.png' : '/assets/icon/male.png';
            var uploadPic = (p.profile_image && p.profile_image !== '') ? '/assets/res-img/' + encodeURIComponent(p.profile_image) : '';
            var firstSrc  = p.voter_picture
                ? '/backend/residents/img_proxy.php?f=' + encodeURIComponent(p.voter_picture)
                : (uploadPic || placeholderIcon);

            var avatarHtml = '<div style="width:38px;height:38px;border-radius:50%;overflow:hidden;flex-shrink:0;border:1px solid #ddd;display:flex;align-items:center;justify-content:center;">'
                + '<img src="' + firstSrc + '" style="width:100%;height:100%;object-fit:cover;" '
                + 'data-fallback="' + esc(uploadPic) + '" data-placeholder="' + esc(placeholderIcon) + '" '
                + 'onerror="handleAvatarError(this)">'
                + '</div>';

            var tr = document.createElement('tr');
            tr.className = 'align-middle';
            tr.innerHTML =
                '<td class="text-center" style="padding:4px;">' + avatarHtml + '</td>'
                + '<td class="text-center"><span class="fw-semibold">' + esc(fullName) + '</span></td>'
                + '<td class="text-center">' + esc(address) + '</td>'
                + '<td class="text-center">' + esc(p.age || '') + '</td>'
                + '<td class="text-center"><input type="checkbox" class="form-check-input head-pick-checkbox" style="width:1.1rem;height:1.1rem;cursor:pointer;"></td>';
            tr.querySelector('.head-pick-checkbox').addEventListener('change', function(){
                if (this.checked) confirmHead(p, fullName);
            });
            tbodyEl.appendChild(tr);
        });
        if (promptEl) promptEl.style.display = 'none';
        if (tableEl)  tableEl.style.display  = '';
    }

    function confirmHead(p, fullName) {
        var address  = [p.barangay, p.city_municipality, p.province].filter(Boolean).join(', ');
        var isFemale = (p.sex || '').toUpperCase() === 'FEMALE';
        var placeholderIcon = isFemale ? '/assets/icon/female.png' : '/assets/icon/male.png';
        var uploadPic = (p.profile_image && p.profile_image !== '') ? '/assets/res-img/' + encodeURIComponent(p.profile_image) : '';
        var firstSrc  = p.voter_picture
            ? '/backend/residents/img_proxy.php?f=' + encodeURIComponent(p.voter_picture)
            : (uploadPic || placeholderIcon);

        var avatarHtml = '<img src="' + firstSrc + '" '
            + 'style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;" '
            + 'data-fallback="' + esc(uploadPic) + '" data-placeholder="' + esc(placeholderIcon) + '" '
            + 'onerror="handleAvatarError(this)">';

        if (confirmedAv) {
            confirmedAv.style.background = 'transparent';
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
            for (var i = 0; i < ddCity.options.length; i++) {
                if (ddCity.options[i].value.toUpperCase() === city) { ddCity.selectedIndex = i; break; }
            }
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

/* ── Benefits add / remove rows ─────────────────────────────────────────── */
var programOptions = (function(){
    var list = <?= json_encode(array_column($programsList, 'label')) ?>;
    if (!list.length) return '<option value="">— No programs found —</option>';
    var opts = '<option value="">— Select Program —</option>';
    list.forEach(function(n){
        var safe = n.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
        opts += '<option value="' + safe + '">' + safe + '</option>';
    });
    return opts;
})();

var typeOptions = (function(){
    var list = <?= json_encode($assistanceTypesList) ?>;
    var opts = '<option value="">— Select —</option>';
    list.forEach(function(n){
        var safe = n.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
        opts += '<option value="' + safe + '">' + safe + '</option>';
    });
    return opts;
})();

var benefitTpl =
    '<div class="benefit-row benefit-item">' +
    '<div><label>Program Name <span class="req">*</span></label>' +
    '<select name="program_name[]" class="form-select form-select-sm" required>' + programOptions + '</select></div>' +
    '<div><label>Benefit Type <span class="req">*</span></label>' +
    '<select name="benefit_type[]" class="form-select form-select-sm" required>' + typeOptions + '</select></div>' +
    '<div><label>Amount <span class="req">*</span></label>' +
    '<input type="number" step="0.01" name="amount[]" class="form-control form-control-sm" required></div>' +
    '<div><label>Date Received <span class="req">*</span></label>' +
    '<input type="date" name="date_received[]" class="form-control form-control-sm" required></div>' +
    '</div>';

var addBenefitBtn    = document.getElementById('addBenefitBtn');
var removeBenefitBtn = document.getElementById('removeBenefitBtn');
if (addBenefitBtn)    addBenefitBtn.addEventListener('click',    function(){ document.getElementById('benefits-wrapper').insertAdjacentHTML('beforeend', benefitTpl); });
if (removeBenefitBtn) removeBenefitBtn.addEventListener('click', function(){ var items = document.querySelectorAll('.benefit-item'); if (items.length > 1) items[items.length - 1].remove(); });

/* ── Change detection ───────────────────────────────────────────────────── */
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
    var rows  = document.querySelectorAll('#benefits-wrapper .benefit-item');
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

/* ── AJAX Form Submit ───────────────────────────────────────────────────── */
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
<?php if ($isPersonHouseholdHead && $editing): ?>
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

    var formData = new URLSearchParams(new FormData(mainForm)).toString();
    var action   = mainForm.getAttribute('action') || '/backend/residents/res_add.php';

    var xhr = new XMLHttpRequest();
    xhr.open('POST', action);
    xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With','XMLHttpRequest');

    xhr.onload = function(){
        resetBtn();
        if (xhr.status < 200 || xhr.status >= 300) {
            showToast('error', 'Server error (' + xhr.status + '). Please try again.');
            return;
        }
        var json;
        try { json = JSON.parse(xhr.responseText); }
        catch(e) {
            showToast('error', 'Unexpected server response. Check console.', { duration: 6000 });
            console.error('Non-JSON response:', xhr.responseText.substring(0, 500));
            return;
        }

        if (json.ok) {
            setTimeout(function(){ initialSnapshot = captureSnapshot(); }, 150);
            showToast('success', json.msg, { duration: 5000 });
            if (json.split && json.splitMsg) setTimeout(function(){ showToast('info',    json.splitMsg, { duration: 7000, title: 'Household Split' }); }, 700);
            if (json.dup   && json.dupMsg)   setTimeout(function(){ showToast('warning', json.dupMsg,   { duration: 7000, title: 'Duplicate Head Separated' }); }, 1200);
            <?php if ($isPersonHouseholdHead && $editing): ?>
            if (json.cascade) setTimeout(function(){ showToast('info', 'Address synced to all household members.', { duration: 5500, title: 'Address Updated' }); }, 700);
            <?php endif; ?>
            if (!isEditMode && json.personId && window.uploadPendingProfilePhotoIfAny) {
                window.uploadPendingProfilePhotoIfAny(json.personId);
            }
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

        var isSpousePromotion = IS_EDITING_JS && ORIG_REL_JS === 'Spouse' && relSel.value === 'Household Head';

        if (isSpousePromotion) {
            Swal.fire({
                icon: 'warning',
                title: 'Promote Spouse to Household Head?',
                html: '...',
                width: 'auto',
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
                    setAddrFieldsLocked(true);
                }
            });
            return;
        }

        doSubmit();
    });
}

/* ── Profile photo upload (supports staging before the record is saved) ── */
(function(){
    var fileInput   = document.getElementById('profileImageFile');
    var uploadBtn   = document.getElementById('uploadPhotoBtn');
    var hiddenInput = document.getElementById('profileImageHidden');
    var statusEl    = document.getElementById('photoUploadStatus');
    var previewWrap = document.getElementById('profileImgPreview');
    var removeBtn   = document.getElementById('removePhotoBtn');
    var PERSON_ID   = <?= $editing ? (int)$editId : 0 ?>;
    var pendingFile = null;

    if (!uploadBtn || !fileInput) return;

    function doActualUpload(personId, file, onDone) {
        statusEl.textContent = 'Uploading…';
        uploadBtn.disabled = true;

        var fd = new FormData();
        fd.append('person_id', personId);
        fd.append('profile_image', file);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', '/backend/residents/upload_profile_image.php');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onload = function(){
            uploadBtn.disabled = false;
            statusEl.textContent = '';
            var json;
            try { json = JSON.parse(xhr.responseText); }
            catch(e) { showToast('error', 'Unexpected server response.', { duration: 5000 }); if (onDone) onDone(false); return; }

            if (!json.ok) {
                showToast('error', json.msg || 'Upload failed.', { duration: 5000 });
                if (onDone) onDone(false);
                return;
            }

            PERSON_ID = personId;
            hiddenInput.value = json.filename;
            previewWrap.innerHTML = '<img src="' + json.url + '?t=' + Date.now() + '" style="width:100%;height:100%;object-fit:cover;">';
            if (removeBtn) removeBtn.style.display = '';
            showToast('success', 'Photo updated.', { duration: 3000, title: 'Uploaded' });
            if (onDone) onDone(true);
        };
        xhr.onerror = function(){
            uploadBtn.disabled = false;
            statusEl.textContent = '';
            showToast('error', 'Network error — please try again.', { duration: 5000 });
            if (onDone) onDone(false);
        };
        xhr.send(fd);
    }

    uploadBtn.addEventListener('click', function(){
        fileInput.click();
    });

    fileInput.addEventListener('change', function(){
        if (!this.files.length) return;
        var file = this.files[0];

        if (!file.type.startsWith('image/')) {
            showToast('error', 'Please select an image file.', { duration: 4000 });
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            showToast('error', 'Image must be under 5MB.', { duration: 4000 });
            return;
        }

        if (PERSON_ID) {
            doActualUpload(PERSON_ID, file);
        } else {
            pendingFile = file;
            var reader = new FileReader();
            reader.onload = function(e){
                previewWrap.innerHTML = '<img src="' + e.target.result + '" style="width:100%;height:100%;object-fit:cover;">';
            };
            reader.readAsDataURL(file);
            statusEl.textContent = 'Selected — will upload once you save.';
            if (removeBtn) removeBtn.style.display = 'none';
        }
    });

    window.uploadPendingProfilePhotoIfAny = function(newPersonId){
        if (!pendingFile) return;
        var f = pendingFile;
        pendingFile = null;
        doActualUpload(newPersonId, f);
    };

    if (removeBtn) {
        removeBtn.addEventListener('click', function(){
            if (!PERSON_ID) {
                pendingFile = null;
                fileInput.value = '';
                previewWrap.innerHTML = '<i class="bi bi-person-fill text-secondary" id="profileImgPreviewIcon"></i>';
                statusEl.textContent = '';
                removeBtn.style.display = 'none';
                return;
            }

            Swal.fire({
                icon: 'warning',
                title: 'Remove this photo?',
                text: 'This deletes the photo from the record and the server permanently.',
                showCancelButton: true,
                confirmButtonText: 'Remove',
                confirmButtonColor: '#dc3545',
                cancelButtonText: 'Cancel'
            }).then(function(result){
                if (!result.isConfirmed) return;

                statusEl.textContent = 'Removing…';
                removeBtn.disabled = true;
                uploadBtn.disabled = true;

                var fd = new FormData();
                fd.append('person_id', PERSON_ID);

                var xhr = new XMLHttpRequest();
                xhr.open('POST', '/backend/residents/delete_profile_image.php');
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.onload = function(){
                    removeBtn.disabled = false;
                    uploadBtn.disabled = false;
                    statusEl.textContent = '';
                    var json;
                    try { json = JSON.parse(xhr.responseText); }
                    catch(e) { showToast('error', 'Unexpected server response.', { duration: 5000 }); return; }

                    if (!json.ok) {
                        showToast('error', json.msg || 'Remove failed.', { duration: 5000 });
                        return;
                    }

                    hiddenInput.value = '';
                    previewWrap.innerHTML = '<i class="bi bi-person-fill text-secondary" id="profileImgPreviewIcon"></i>';
                    removeBtn.style.display = 'none';
                    showToast('success', 'Photo removed.', { duration: 3000, title: 'Removed' });
                };
                xhr.onerror = function(){
                    removeBtn.disabled = false;
                    uploadBtn.disabled = false;
                    statusEl.textContent = '';
                    showToast('error', 'Network error — please try again.', { duration: 5000 });
                };
                xhr.send(fd);
            });
        });
    }
})();

})();
</script>

<script>
(function () {
    var STYLE_ID = 'ap-scoped-media';
    var viewContent = document.getElementById('viewContent');
    if (viewContent && !viewContent.hasAttribute('data-ap-modal')) {
        viewContent.setAttribute('data-ap-modal', 'true');
    }

    function applyScope() {
        var w        = window.innerWidth;
        var existing = document.getElementById(STYLE_ID);
        if (w >= 1000 && w <= 1625) {
            if (existing) return;
            var base = '[data-ap-modal="true"]';
            var selectors = [
                base + ' .ap-header *', base + ' .ap-body .ap-label',
                base + ' .ap-body .ap-input .form-control', base + ' .ap-body .ap-input .form-select',
                base + ' .ap-body .benefit-row label', base + ' .ap-body .benefit-row .form-control',
                base + ' .ap-body .benefit-row .form-select', base + ' .ap-body .ap-section-title',
                base + ' .ap-body .ap-benefits-title', base + ' .ap-body .addr-locked-banner',
                base + ' .ap-body .spouse-promote-badge', base + ' .ap-footer *', base + ' .ap-footer .btn'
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
            var vc = document.getElementById('viewContent');
            if (vc) vc.removeAttribute('data-ap-modal');
        });
    }
})();
</script>

<script>
    (function(){
    function initBdayPicker(){
        var bdHidden  = document.getElementById('birthday');
        var bdDisplay = document.getElementById('birthdayDisplay');
        if (!bdHidden || !bdDisplay) return;

        $(bdDisplay).datepicker({
            format: 'mm/dd/yyyy',
            autoclose: true,
            todayHighlight: true,
            endDate: '0d'
        });

        if (bdHidden.value) {
            var iso = bdHidden.value.substring(0, 10).split('-');
            if (iso.length === 3) {
                $(bdDisplay).datepicker('setDate', new Date(iso[0], iso[1] - 1, iso[2]));
            }
        }

        $(bdDisplay).on('changeDate', function(e){
            var d = e.date;
            if (!d) return;
            var yyyy = d.getFullYear();
            var mm   = String(d.getMonth() + 1).padStart(2, '0');
            var dd   = String(d.getDate()).padStart(2, '0');
            bdHidden.value = yyyy + '-' + mm + '-' + dd;
            bdHidden.dispatchEvent(new Event('change'));
        });
    }

    if (window.jQuery && $.fn.datepicker) {
        initBdayPicker();
        return;
    }

    if (!document.getElementById('bs-datepicker-css')) {
        var link = document.createElement('link');
        link.id  = 'bs-datepicker-css';
        link.rel = 'stylesheet';
        link.href = 'https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.10.0/css/bootstrap-datepicker3.min.css';
        document.head.appendChild(link);
    }

    if (!document.getElementById('bs-datepicker-js')) {
        var script = document.createElement('script');
        script.id  = 'bs-datepicker-js';
        script.src = 'https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.10.0/js/bootstrap-datepicker.min.js';
        script.onload = initBdayPicker;
        document.body.appendChild(script);
    } else {
        var tries = 0;
        (function waitForDP(){
            if ($.fn.datepicker) { initBdayPicker(); return; }
            if (tries++ > 50) return;
            setTimeout(waitForDP, 100);
        })();
    }
})();
</script>

<script>
function validateBenefits() {
    var rows = document.querySelectorAll('#benefits-wrapper .benefit-item');
    for (var i = 0; i < rows.length; i++) {
        var prog = (rows[i].querySelector('[name="program_name[]"]')   || {value:''}).value.trim();
        var type = (rows[i].querySelector('[name="benefit_type[]"]')   || {value:''}).value.trim();
        var amt  = (rows[i].querySelector('[name="amount[]"]')         || {value:''}).value.trim();
        var date = (rows[i].querySelector('[name="date_received[]"]')  || {value:''}).value.trim();

        var allEmpty = !prog && !type && !amt && !date;
        if (allEmpty) continue;

        if (!prog || !type || !amt || !date) {
            showToast('error',
                'Row ' + (i + 1) + ' in <strong>Received Assistance</strong> is incomplete — fill in Assistance Name, Benefit Type, Amount, and Date Received, or leave the entire row blank.',
                { duration: 6000, title: 'Missing assistance fields' });
            return false;
        }
    }
    return true;
}
</script>