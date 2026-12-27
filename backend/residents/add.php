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
require_once __DIR__ . '/../../includes/lists.php';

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

// ── When editing a non-head member, load their household's head ──────────────
if ($editing
    && !empty($person['household_id'])
    && strcasecmp($person['relationship'] ?? '', 'Household Head') !== 0) {

    $db = getDB();
    $hdStmt = $db->prepare("
        SELECT * FROM persons
        WHERE household_id = ? AND relationship = 'Household Head' AND id != ?
        LIMIT 1
    ");
    $hdStmt->execute([$person['household_id'], $editId]);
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
    $upperRels    = array_map('strtoupper', $existingRels);
    $hasSpouse    = in_array('SPOUSE', $upperRels, true);
    $hasHead      = in_array('HOUSEHOLD HEAD', $upperRels, true);
    $memberCount  = count($existingRels);
}

if ($editing && !empty($person['household_id'])) {
    $db = getDB();
    $relStmt = $db->prepare("SELECT relationship FROM persons WHERE household_id = ? AND id != ?");
    $relStmt->execute([$person['household_id'], $editId]);
    $existingRels = array_column($relStmt->fetchAll(), 'relationship');
    $upperRels    = array_map('strtoupper', $existingRels);
    $hasSpouse    = in_array('SPOUSE', $upperRels, true);
    $hasHead      = in_array('HOUSEHOLD HEAD', $upperRels, true);
    $memberCount  = count($existingRels) + 1;
}

$householdHasHead = $hasHead;

$isPersonHouseholdHead = ($editing && strcasecmp($person['relationship'] ?? '', 'Household Head') === 0);
$isPersonSpouse        = ($editing && strcasecmp($person['relationship'] ?? '', 'Spouse') === 0);

// ── Handle POST ───────────────────────────────────────────────────────────────
$success          = false;
$errors           = [];
$newHHId          = null;
$splitHappened    = false;
$dupHeadSeparated = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // FIX: trim, and validate that a relationship was actually chosen.
    // (A missing field still defaults to 'Household Head'; an explicitly
    // blank one is rejected below.)
    $relationship = trim($_POST['relationship'] ?? 'Household Head');
    foreach (['Household Head', 'Spouse', 'Other'] as $canon) {
        if (strcasecmp($relationship, $canon) === 0) { $relationship = $canon; break; }
    }
    $lastName     = strtoupper(trim($_POST['last_name']  ?? ''));
    $firstName    = strtoupper(trim($_POST['first_name'] ?? ''));
    $sex          = $_POST['sex'] ?? '';

    if (!$lastName)           $errors[] = 'Last name is required.';
    if (!$firstName)          $errors[] = 'First name is required.';
    if (!$sex)                $errors[] = 'Sex is required.';

    $province = strtoupper(trim($_POST['province']          ?? ''));
    $city     = strtoupper(trim($_POST['city_municipality'] ?? ''));
    $barangay = strtoupper(trim($_POST['barangay']          ?? ''));
    $purok    = strtoupper(trim($_POST['purok']             ?? ''));

    $householdId = null;

    if ($relationship === 'Household Head') {
        // Safety net: if a household_id was already submitted (e.g. picked
        // via the search modal) but relationship is still "Household Head",
        // this is almost certainly the client forgetting to update the
        // dropdown — not an intentional new household. Reject it rather
        // than silently spinning up a duplicate household.
        if (!empty($_POST['household_id']) && intval($_POST['household_id']) > 0
            && empty($_GET['edit'])
            && !($householdIdFromUrl && !$hasHead)) {
            $errors[] = 'A household was selected via search, but Relationship is still "Household Head". Please choose the correct relationship (e.g. Son, Spouse) for this person.';
        }
        if (!$province) $errors[] = 'Province is required for a Household Head.';
        if (!$city)     $errors[] = 'City/Municipality is required for a Household Head.';
        if (!$barangay) $errors[] = 'Barangay is required for a Household Head.';
    } elseif ($relationship === 'Other' || $relationship === '') {
        $householdId = intval($_POST['household_id'] ?? 0) ?: null;
    } else {
        $householdId = intval($_POST['household_id'] ?? 0);
        if (!$householdId) $errors[] = 'Please search and select a Household Head.';
    }

    $birthday = !empty($_POST['birthday'])
    ? $_POST['birthday']
    : null;
    $age      = intval($_POST['age'] ?? 0);
    if ($birthday && !$age) {
        $diff = (new DateTime($birthday))->diff(new DateTime());
        $age  = $diff->y;
    }

    if (empty($errors)) {
        $db = getDB();

        // Audit logs use the id of the acting account from the users table.
        $uStmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $logUserId = $uStmt->fetchColumn();
        $audit = new AuditLogger($db, $logUserId ? (int)$logUserId : null);

        try {
            $db->beginTransaction();

            $oldPersonValues = null;
            if ($editing) {
                $snapStmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
                $snapStmt->execute([$editId]);
                $oldPersonValues = $snapStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $originalRelationship = $person['relationship'] ?? '';
            $originalHouseholdId  = intval($person['household_id'] ?? 0);
            $isSpousePromotion    = $editing
                                && strcasecmp($originalRelationship, 'Spouse') === 0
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

            // ══ FEATURE: Block duplicate Spouse in the same household ═══════════════
            if ($relationship === 'Spouse' && $householdId) {
                $dupSpouseStmt = $db->prepare("
                    SELECT id FROM persons
                    WHERE household_id = ? AND relationship = 'Spouse' AND id != ?
                    LIMIT 1
                ");
                $dupSpouseStmt->execute([$householdId, $personId]);
                if ($dupSpouseStmt->fetch()) {
                    throw new Exception('This household already has a Spouse assigned.');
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

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            error_log('Add/Edit Person Error: ' . $ex->getMessage());

            $errors[] = $ex->getMessage();
        }
    }
}

// ── Display values ────────────────────────────────────────────────────────────
$defaultRelationship = $householdIdFromUrl ? ($hasSpouse ? 'Son' : 'Spouse') : 'Household Head';
$curRelationship     = $_POST['relationship'] ?? ($person['relationship'] ?? $defaultRelationship);
$pageTitle           = $editing ? 'Edit Person' : 'Add New Person';
$pageIcon            = $editing ? 'gear' : 'plus';

$curProvince = strtoupper($_POST['province'] ?? ($person['province'] ?? ($linkedHousehold['province'] ?? 'EASTERN SAMAR')));
if (!$curProvince) $curProvince = 'EASTERN SAMAR';

$curCity     = strtoupper($_POST['city_municipality'] ?? ($person['city_municipality'] ?? ($linkedHousehold['city_municipality'] ?? '')));
$curBarangay = strtoupper($_POST['barangay']          ?? ($person['barangay']          ?? ($linkedHousehold['barangay']          ?? '')));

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
$isNonHeadEdit = $editing && strcasecmp($person['relationship'] ?? '', 'Household Head') !== 0 && $hasHead;
$isNonHeadAdd  = !$editing && $householdIdFromUrl && $linkedHousehold && $hasHead;

// ── Voter picture for the linked head (same matching as api.php) ─────────────
if ($linkedHead && empty($linkedHead['voter_picture'])) {
    try {
        $norm   = fn($s) => preg_replace('/\s+/', ' ', strtoupper(trim((string)$s)));
        $isSuf  = fn($w) => (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV|V)$/i', $w);
        $blobOf = fn($f, $m) => preg_replace('/\s+/', '', $norm($f) . $norm($m));

        $voterDb = new PDO(
            VOTER_DB_DSN,
            VOTER_DB_USER,
            VOTER_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );

        $headLast = $norm($linkedHead['last_name']);
        $headBlob = $blobOf($linkedHead['first_name'], $linkedHead['middle_name']);
        $headBrgy = $norm($linkedHead['barangay']);
        $headMun  = $norm($linkedHead['city_municipality']);

        $vs = $voterDb->prepare("
            SELECT fullname, barangay, municipality, id_picture
            FROM citizens_master_list
            WHERE voting_status = 'Y' AND fullname LIKE ?
        ");
        $vs->execute(['%' . $linkedHead['last_name'] . '%']);

        foreach ($vs->fetchAll(PDO::FETCH_ASSOC) as $v) {
            if ($norm($v['barangay']) !== $headBrgy || $norm($v['municipality']) !== $headMun) continue;

            $raw = $norm($v['fullname']);
            if ($raw === '') continue;
            if (strpos($raw, ',') !== false) {
                [$last, $rest] = array_map('trim', explode(',', $raw, 2));
            } else {
                $toks = array_values(array_filter(explode(' ', $raw)));
                $last = array_pop($toks) ?? '';
                $rest = implode(' ', $toks);
            }
            if ($norm($last) !== $headLast) continue;

            $tokens = array_values(array_filter(explode(' ', $rest)));
            while (count($tokens) > 1 && $isSuf(end($tokens))) array_pop($tokens);

            $blobA = $blobOf($tokens[0] ?? '', implode(' ', array_slice($tokens, 1)));
            $blobB = count($tokens) >= 2
                ? $blobOf($tokens[0] . ' ' . $tokens[1], implode(' ', array_slice($tokens, 2)))
                : null;

            if ($headBlob === $blobA || ($blobB !== null && $headBlob === $blobB)) {
                $linkedHead['voter_picture'] = $v['id_picture'] ?? '';
                break;
            }
        }
    } catch (Throwable $e) {
        error_log('Linked head voter lookup failed: ' . $e->getMessage());
    }
}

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

// ── Editable lists (managed in Account Management → Lists) ───────────────────
$occupationList = getListOptions('occupation');
$courseList     = getListOptions('course');
?>
<?php if ($toastNewHHId): ?>
<script>var __hhId = <?= $toastNewHHId ?>;</script>
<?php endif; ?>

<style>
/* ===== Add / Edit person: form sheet =====
   Side menu on the left, one section shown at a time. Scoped to this form only. */
.ap-header, .ap-body, .ap-footer, #headPickerModal, #remarksModal, .cb-menu {
    --ink:#212529; --muted:#6c757d; --line:#dee2e6;
    --head-bg:#cfe2ff; --head-ink:#000; --head-line:#a6b5cc;
    --blue:#2631fd; --blue-dark:#1a23c9; --focus:#2631fd;
    --red:#dc3545; --warn-bg:#fff3cd; --warn-line:#ffe69c; --warn-ink:#664d03;
    --locked:#e9ecef; --hover:#f8f9fa;
    font-family:'Inter',-apple-system,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;
    font-size:1rem; color:var(--ink);
}

/* Header: white, 1px #dee2e6 line, h5 title (1.25rem / 500) */
.ap-header { background:#fff; padding:0 0 0 1rem; min-height:52px; display:flex; align-items:stretch; justify-content:space-between; border-bottom:1px solid #dcdcde; }

/* Light border around the modals (same as view.php) */
.modal-content:has(.ap-body), #headPickerModal .modal-content, #remarksModal .modal-content { border:1px solid #dcdcde; }

/* Flat close button: fills the right corner, red on hover (same as view.php) */
.vm-close {
    flex:none; width:52px; min-height:51px; margin:0 0 0 auto; padding:0;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; line-height:1; color:#1e1e1e;
    background:transparent; border:0; cursor:pointer;
    border-top-right-radius:var(--bs-modal-inner-border-radius, 0);
    transition:background .12s, color .12s;
}
.vm-close:hover, .vm-close:focus-visible { background:#f11616; color:#fff; outline:none; }
#headPickerModal .modal-header, #remarksModal .modal-header { padding:0 0 0 1rem; min-height:52px; align-items:stretch; border-bottom:1px solid #dcdcde; }
#headPickerModal .modal-title, #remarksModal .modal-title { align-self:center; padding:10px 12px 10px 0; }
#headPickerModal .vm-close, #remarksModal .vm-close { border-top-right-radius:0; }
.ap-header .modal-title { margin:0; font-size:1.15rem; font-weight:600; line-height:1.5; color:var(--ink); }
.ap-header .rel-badge { font-size:.75rem; font-weight:700; line-height:1; color:var(--head-ink); background:var(--head-bg); border:1px solid var(--head-line); border-radius:0; padding:.35em .6em; text-transform:uppercase; }

.ap-body { background:#fff; overflow-y:auto; max-height:calc(85vh - 130px); padding:0; container:apbody / inline-size; }
.ap-footer { background:#fff; padding:.75rem; display:flex; flex-wrap:wrap; align-items:center; justify-content:flex-end; border-top:1px solid var(--line); }
.ap-footer .foot-notes { margin-right:auto; display:flex; flex-direction:column; gap:2px; }
.ap-footer .foot-note { font-size:.82rem; color:var(--muted); }
.ap-footer .foot-note i { color:var(--blue); }
.ap-footer .btn { font-size:.9rem; font-weight:600; padding:.55rem 1.3rem; }
.ap-footer .btn-primary, #headPickerModal .btn-primary, #remarksModal .btn-primary {
    --bs-btn-bg:var(--blue); --bs-btn-border-color:var(--blue);
    --bs-btn-hover-bg:var(--blue-dark); --bs-btn-hover-border-color:var(--blue-dark);
    --bs-btn-active-bg:var(--blue-dark); --bs-btn-active-border-color:var(--blue-dark);
    --bs-btn-disabled-bg:var(--blue); --bs-btn-disabled-border-color:var(--blue);
}

.req { color:var(--red); margin-left:2px; }
#mainForm *:focus { box-shadow:none !important; outline:none !important; }

/* Banners */
.addr-locked-banner { display:flex; align-items:center; gap:8px; margin:0 0 .5rem; padding:.5rem .75rem; border:1px solid var(--line); background:var(--hover); font-size:.875rem; color:var(--muted); }
.spouse-promote-badge { display:none; align-items:center; gap:8px; margin:1rem 1rem 0; padding:.5rem .75rem; background:var(--warn-bg); border:1px solid var(--warn-line); color:var(--warn-ink); font-size:.875rem; }
.spouse-promote-badge i { color:#997404; }

/* Locked address fields: Bootstrap disabled grey */
.addr-field-locked .form-control, .addr-field-locked .form-select { background-color:var(--locked) !important; }
.addr-field-locked .form-control, .addr-field-locked .form-select { color:var(--muted) !important; cursor:not-allowed !important; pointer-events:none; }
.addr-field-locked, .addr-wrap-locked { position:relative; }
.addr-field-locked::after, .addr-wrap-locked::after { content:''; position:absolute; inset:0; cursor:not-allowed; z-index:5; }
.addr-js-locked { background-color:var(--locked) !important; color:var(--muted) !important; cursor:not-allowed !important; pointer-events:none !important; }

/* ── Side menu + sections ── */
.ap-layout { display:grid; grid-template-columns:250px minmax(0,1fr); --cell:40px; --cell-line:#cfd3da; }
.ap-menu { display:flex; flex-direction:column; gap:1rem; padding:1rem; background:#fff; border-right:1px solid var(--line); }

/* Section button: white with grey border, blue outline on hover, solid blue when active */
.ap-bar { display:block; width:100%; margin:0; padding:.65rem .85rem; background:#fff; color:var(--ink); border:1px solid var(--cell-line); border-radius:0; font-size:.95rem; font-weight:600; line-height:1.4; text-align:left; cursor:pointer; transition:border-color .15s, background-color .15s, color .15s; }
.ap-bar small { display:block; font-size:.8rem; font-weight:400; color:var(--muted); }
.ap-bar:hover { border-color:var(--blue); color:var(--blue); }
.ap-bar.active { background:var(--blue); border-color:var(--blue); color:#fff; }
.ap-bar.active small { color:#fff; }
#mainForm .ap-bar:focus-visible { outline:2px solid var(--blue) !important; outline-offset:2px; }

/* All sections share one grid cell, so the window keeps its height when switching */
.ap-sheet { display:grid; min-width:0; padding:1rem 1.5rem 1.5rem; background:#fff; }
.ap-pane { grid-area:1 / 1; min-width:0; visibility:hidden; container-type:inline-size; }
.ap-pane.active { visibility:visible; }
.ap-cells { display:grid; grid-template-columns:repeat(12,minmax(0,1fr)); gap:14px; }
.ap-f { position:relative; min-width:0; }
.ap-label { display:block; margin:0 0 4px; font-size:.82rem; line-height:1.4; color:var(--muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

.ap-f .form-control, .ap-f .form-select {
    width:100%; height:var(--cell); margin:0; padding:0 12px;
    font-size:.9rem; font-weight:500; line-height:1.5; color:var(--ink);
    border:1px solid var(--cell-line); border-radius:0; background-color:#fff; box-shadow:none;
    transition:border-color .15s;
}
.ap-f .form-select { padding-right:2rem; background-position:right .75rem center; text-overflow:ellipsis; }
.ap-f .form-select:disabled { color:var(--muted); background-color:var(--locked); }
.ap-f .form-control:hover, .ap-f .form-select:hover:not(:disabled) { border-color:#8a9097; }
.ap-f .form-control:focus, .ap-f .form-select:focus { border-color:var(--focus); }
.ap-f .form-control::placeholder { color:#6c757d; font-weight:400; opacity:1; text-transform:none; }

/* Field widths, out of 12 */
.ap-ln, .ap-fn, .ap-rg, .ap-ed, .ap-cs, .ap-oc, .ap-cp { grid-column:span 6; }
.ap-mn, .ap-hh { grid-column:span 8; }
.ap-ex, .ap-sx, .ap-ms, .ap-ls, .ap-bd, .ap-rl, .ap-ct, .ap-br, .ap-st { grid-column:span 4; }
.ap-ag { grid-column:span 2; }
.ap-rm { grid-column:span 12; }

/* Household head: picker button + picked head card */
#openHeadPickerBtn { width:100%; height:var(--cell); margin:0; padding:0 12px; border:1px solid var(--cell-line); border-radius:0; background:#fff; color:var(--blue); font-size:.9rem; font-weight:600; text-align:left; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; transition:border-color .15s; }
#openHeadPickerBtn:hover, #openHeadPickerBtn:focus-visible { border-color:var(--blue); }
#confirmed-head-card { display:none; align-items:center; gap:10px; min-height:var(--cell); padding:4px 6px; border:1px solid var(--cell-line); background:#fff; }
#confirmed-head-card .ch-avatar { width:28px; height:28px; flex:none; border:1px solid var(--line); display:flex; align-items:center; justify-content:center; background:#fff; }
#confirmed-head-card .ch-info { flex:1; min-width:0; display:flex; align-items:baseline; gap:10px; line-height:1.3; }
#confirmed-head-card .ch-name { flex:0 1 auto; min-width:0; font-size:.9rem; font-weight:600; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
#confirmed-head-card .ch-meta { flex:0 1 auto; min-width:0; font-size:.8rem; color:var(--muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
/* Change button: blue border, solid blue on hover */
#confirmed-head-card .ch-clear { flex:none; height:28px; padding:0 14px; border:1px solid var(--blue); border-radius:2px; background:#fff; color:var(--blue); font-size:.82rem; font-weight:600; line-height:1; text-decoration:none; cursor:pointer; transition:background .15s, color .15s; }
#confirmed-head-card .ch-clear:hover, #confirmed-head-card .ch-clear:focus-visible { background:var(--blue); color:#fff; text-decoration:none; }

/* Remarks field (button that opens the editor) */
#remarksBtn { height:auto; min-height:86px; display:flex; align-items:flex-start; text-align:left; white-space:pre-wrap; overflow-wrap:anywhere; vertical-align:top; padding-top:9px; padding-bottom:9px; cursor:pointer; }
#remarksBtn[data-value=""]::before { content:"Optional remarks…"; color:#8a9097; font-weight:400; text-transform:none; }

/* Combobox (Occupation / Course) */
.cb-wrap { position:relative; }
.cb-wrap .form-control { padding-right:40px !important; }
.cb-toggle { position:absolute; right:0; top:0; height:100%; width:40px; padding:0; border:0; background:transparent; color:#343a40; font-size:.8rem; -webkit-text-stroke:.6px; cursor:pointer; display:flex; align-items:center; justify-content:center; transition:color .15s, background .15s; }
.cb-toggle:hover { color:var(--blue); }
.cb-menu { position:fixed; z-index:2000; display:none; background:#fff; border:1px solid var(--line); box-shadow:0 .5rem 1rem rgba(0,0,0,.15); overflow-y:auto; }
.cb-item { padding:.45rem .75rem; font-size:.9rem; color:var(--ink); cursor:pointer; border-bottom:1px solid var(--line); }
.cb-item:last-child { border-bottom:none; }
.cb-item:hover { background:var(--locked); }
.cb-empty { padding:.5rem; font-size:.875rem; color:var(--muted); }

/* Remarks modal: plain Bootstrap, square */
#remarksModal .modal-content { background:#fff; border-radius:0; }
#remarksModal .modal-header, #remarksModal .modal-body, #remarksModal .modal-footer { background:#fff; }
#remarksModal .modal-title { font-size:1.25rem; font-weight:500; }
#remarksTextarea { border:1px solid var(--line); border-radius:0; font-size:1rem; resize:vertical; box-shadow:none; }
#remarksTextarea:focus { border-color:var(--focus); box-shadow:none; }

/* Household head picker: same look as Household Members (members_table.php) */
#headPickerModal .modal-content { border-radius:0; }
#headPickerModal .modal-header, #headPickerModal .modal-body, #headPickerModal .modal-footer { background:#fff; }
#headPickerModal .modal-title { font-size:1.25rem; font-weight:500; }
#headPickerModal .hp-search .input-group-text { background:#fff; color:var(--muted); }
#headPickerModal .hp-search .form-control:focus { border-color:var(--focus); box-shadow:none; }
#headPickerTableWrap { max-height:380px; overflow-y:auto; }
#headPickerPrompt { text-align:center; color:var(--muted); padding:44px 20px; font-size:.875rem; border:1px solid var(--line); }
#headPickerTable thead th { position:sticky; top:0; z-index:1; }
#headPickerTbody tr { cursor:pointer; }
#headPickerTbody .head-pick-checkbox { width:1.2rem; height:1.2rem; margin:0; cursor:pointer; }
#headPickerTbody td.hp-photo-cell { padding:0; }
.hp-photo { width:100%; height:48px; margin:0; border:0; overflow:hidden; display:flex; align-items:center; justify-content:center; background:#fff; }
.hp-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }

/* ── TABLET AND BELOW (<=991px): wider window ── */
@media (max-width:991px) {
    #viewModal .modal-dialog { width:90% !important; max-width:90% !important; margin-left:auto !important; margin-right:auto !important; }
}

/* Narrow window: the menu moves to the top */
@container apbody (max-width:719px) {
    .ap-layout { grid-template-columns:minmax(0,1fr); }
    .ap-menu { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:.75rem; padding:.75rem; border-right:0; border-bottom:1px solid var(--line); }
    .ap-bar { padding:.5rem; font-size:.85rem; line-height:1.3; text-align:center; }
    .ap-bar small { display:none; }
    .ap-sheet { padding:1rem .75rem; }
    .ap-pane { display:none; }
    .ap-pane.active { display:block; }
}
/* Fields follow the width of their section */
@container (max-width:519px) {
    .ap-ln, .ap-fn, .ap-rl, .ap-hh, .ap-st, .ap-ed, .ap-cs, .ap-rg { grid-column:span 12; }
    .ap-sx, .ap-ms, .ap-ls, .ap-ct, .ap-br, .ap-oc, .ap-cp { grid-column:span 6; }
    .ap-ls { grid-column:span 12; }
    .ap-bd { grid-column:span 8; }
    .ap-ag { grid-column:span 4; }
    #confirmed-head-card .ch-info { flex-direction:column; align-items:stretch; gap:0; }
}

/* Touch screens: 16px text stops iPhone / iPad from zooming in when a field is tapped */
@media (pointer:coarse) {
    .ap-f .form-control, .ap-f .form-select { font-size:1rem; }
}

/* ── PHONE (<576px) ── */
@media (max-width:575px) {
    .ap-header { padding-left:.75rem; }
    .ap-footer .foot-notes { width:100%; }
    .ap-footer .btn { flex:1 1 auto; padding-left:.75rem; padding-right:.75rem; white-space:nowrap; }
}
</style>

<!-- ══ HEADER ══════════════════════════════════════════════════════════════ -->
<div class="modal-header ap-header">
    <div class="d-flex align-items-center gap-2">
        <h5 class="modal-title"><?= $pageTitle ?></h5>
        <?php if ($isNonHeadEdit && trim((string)($person['relationship'] ?? '')) !== ''): ?>
        <span class="ms-1 rel-badge">
            <?= htmlspecialchars(trim((string)($person['relationship'] ?? '')) ?: 'No Relationship') ?>
        </span>
        <?php endif; ?>
    </div>
    <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
</div>

<!-- ══ BODY ════════════════════════════════════════════════════════════════ -->
<div class="modal-body ap-body">

    <form method="POST"
        action="/backend/residents/add.php<?= $editing ? '?edit='.$editId : ($householdIdFromUrl ? '?household_id='.$householdIdFromUrl : '') ?>"
        id="mainForm" novalidate>

        <input type="hidden" name="province"          id="hProvince" value="<?= htmlspecialchars($curProvince ?: 'EASTERN SAMAR') ?>">
        <input type="hidden" name="city_municipality" id="hCity"     value="<?= htmlspecialchars($curCity) ?>">
        <input type="hidden" name="barangay"          id="hBarangay" value="<?= htmlspecialchars($curBarangay) ?>">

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
        $curExt  = strtoupper(trim($_POST['name_ext']     ?? ($person['name_ext']    ?? '')));
        $curSex  = strtoupper(trim($_POST['sex']          ?? ($person['sex']          ?? '')));
        $curCS   = strtoupper($_POST['civil_status'] ?? ($person['civil_status'] ?? ''));
        $curStat = strtoupper($_POST['status'] ?? ($person['status'] ?? 'ALIVE'));

        $extOptions = ['JR.','SR.','II','III','IV','V'];
        if ($curExt !== '' && !in_array($curExt, $extOptions, true)) $extOptions[] = $curExt;
        $sexOptions = ['MALE','FEMALE'];
        if ($curSex !== '' && !in_array($curSex, $sexOptions, true)) $sexOptions[] = $curSex;
        $statOptions = ['ALIVE','DECEASED'];
        if ($curStat !== '' && !in_array($curStat, $statOptions, true)) $statOptions[] = $curStat;

        $curEd  = strtoupper($_POST['educational_attainment'] ?? ($person['educational_attainment'] ?? ''));
        $curRel = strtoupper(trim($_POST['religion']          ?? ($person['religion']               ?? '')));
        $edLevels = withCurrent(getListOptions('educational_attainment'), $curEd);
        $religions = [
            'ROMAN CATHOLIC','IGLESIA NI CRISTO','BORN AGAIN CHRISTIAN',
            'SEVENTH-DAY ADVENTIST','ISLAM',"JEHOVAH'S WITNESS",
            'BAPTIST','PENTECOSTAL','AGLIPAYAN',
            'UNITED CHURCH OF CHRIST','PROTESTANT','OTHER',
        ];
        if ($curRel !== '' && !in_array($curRel, $religions, true)) $religions[] = $curRel;

        $locked = ($isNonHeadEdit || $isNonHeadAdd);
        ?>

        <div class="spouse-promote-badge" id="spousePromoteBanner">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span>
                Changing to <strong>Household Head</strong> will <strong>create a new household</strong> for this person.
                The original household and all remaining members stay unchanged.
            </span>
        </div>

        <!-- Side menu + one section at a time -->
        <div class="ap-layout">
        <nav class="ap-menu" aria-label="Form sections">
            <button type="button" class="ap-bar active" data-pane="panePersonalInfo" aria-current="true">Personal info<small>Name, gender, birthday</small></button>
            <button type="button" class="ap-bar" data-pane="paneHousehold">Household and address<small>Head, city, barangay</small></button>
            <button type="button" class="ap-bar" data-pane="paneAdditional">Additional info<small>Education, work, remarks</small></button>
        </nav>
        <div class="ap-sheet">

            <section class="ap-pane active" id="panePersonalInfo" aria-label="Personal info">
            <div class="ap-cells">
                <div class="ap-f ap-ln">
                    <label class="ap-label" for="ap_ln">Last name <span class="req">*</span></label>
                    <input id="ap_ln" type="text" name="last_name" class="form-control form-control-sm text-uppercase" value="<?= $ln ?>" required>
                </div>
                <div class="ap-f ap-fn">
                    <label class="ap-label" for="ap_fn">First name <span class="req">*</span></label>
                    <input id="ap_fn" type="text" name="first_name" class="form-control form-control-sm text-uppercase" value="<?= $fn ?>" required>
                </div>
                <div class="ap-f ap-mn">
                    <label class="ap-label" for="ap_mn">Middle name</label>
                    <input id="ap_mn" type="text" name="middle_name" class="form-control form-control-sm text-uppercase" value="<?= $mn ?>">
                </div>
                <div class="ap-f ap-ex">
                    <label class="ap-label" for="ap_ex">Ext.</label>
                    <select id="ap_ex" name="name_ext" class="form-select form-select-sm">
                        <option value=""></option>
                        <?php foreach ($extOptions as $ex): ?>
                        <option value="<?= htmlspecialchars($ex) ?>" <?= $curExt === $ex ? 'selected' : '' ?>><?= htmlspecialchars($ex) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-sx">
                    <label class="ap-label" for="ap_sx">Gender <span class="req">*</span></label>
                    <select id="ap_sx" name="sex" class="form-select form-select-sm" required>
                        <?php foreach ($sexOptions as $s): ?>
                        <option value="<?= htmlspecialchars($s) ?>" <?= $curSex === $s ? 'selected' : '' ?>><?= htmlspecialchars($s) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-ms">
                    <label class="ap-label" for="ap_ms">Marital status</label>
                    <select id="ap_ms" name="civil_status" class="form-select form-select-sm">
                        <?php foreach (withCurrent(getListOptions('civil_status'), $curCS) as $cs): ?>
                        <option value="<?= htmlspecialchars($cs) ?>" <?= $curCS === $cs ? 'selected' : '' ?>><?= htmlspecialchars($cs) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-ls">
                    <label class="ap-label" for="ap_ls">Living status</label>
                    <select id="ap_ls" name="status" class="form-select form-select-sm">
                        <?php foreach ($statOptions as $st): ?>
                        <option value="<?= htmlspecialchars($st) ?>" <?= $curStat === $st ? 'selected' : '' ?>><?= htmlspecialchars($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-bd">
                    <label class="ap-label" for="birthday">Birthday</label>
                    <input type="date" name="birthday" id="birthday" class="form-control form-control-sm" value="<?= $bd ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div class="ap-f ap-ag">
                    <label class="ap-label" for="age">Age</label>
                    <input type="number" name="age" id="age" class="form-control form-control-sm" min="0" max="150" value="<?= $ag ?>">
                </div>
                <div class="ap-f ap-rg">
                    <label class="ap-label" for="ap_rg">Religion</label>
                    <select id="ap_rg" name="religion" class="form-select form-select-sm">
                        <option value=""></option>
                        <?php foreach ($religions as $rel): ?>
                        <option value="<?= htmlspecialchars($rel) ?>" <?= $curRel === $rel ? 'selected' : '' ?>><?= htmlspecialchars($rel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            </section>
            <section class="ap-pane" id="paneHousehold" aria-label="Household and address">
            <div class="ap-cells">
                <div class="ap-f ap-rl">
                    <label class="ap-label" for="relationship">Relationship</label>
                    <select name="relationship" id="relationship" class="form-select form-select-sm">
                        <option value="" <?= $curRelationship === '' ? 'selected' : '' ?>></option>
                        <?php
                        $rels = withCurrent(getListOptions('relationship'), $person['relationship'] ?? '');
                        foreach ($rels as $r):
                            if ($householdIdFromUrl && !$editing && strcasecmp($r, 'Household Head') === 0 && $hasHead) continue;
                            if ($hasSpouse && strcasecmp($r, 'Spouse') === 0 && strcasecmp($person['relationship'] ?? '', 'Spouse') !== 0) continue;
                        ?>
                        <option value="<?= htmlspecialchars($r) ?>" <?= strcasecmp($curRelationship, $r) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($r) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-hh">
                    <span class="ap-label">Household head <span class="req">*</span></span>
                    <input type="hidden" name="household_id" id="household_id"
                        value="<?= htmlspecialchars($_POST['household_id'] ?? ($person['household_id'] ?? $householdIdFromUrl)) ?>">

                    <button type="button" id="openHeadPickerBtn"
                            <?= $linkedHead ? 'style="display:none;"' : '' ?>>
                        <i class="bi bi-people-fill me-1"></i>Browse &amp; Select Household Head
                    </button>

                    <div id="confirmed-head-card" <?php if ($linkedHead): ?>style="display:flex;"<?php endif; ?>>
                        <div class="ch-avatar" id="confirmed-avatar" style="<?= $linkedHead ? 'overflow:hidden;padding:0;background:#fff;' : '' ?>">
                            <?php if ($linkedHead):
                                $lhIsFemale    = strtoupper($linkedHead['sex'] ?? '') === 'FEMALE';
                                $lhPlaceholder = $lhIsFemale ? '/assets/icon/female.png' : '/assets/icon/male.png';
                                $lhUpload      = !empty($linkedHead['profile_image'])
                                    ? '/assets/res-img/' . rawurlencode($linkedHead['profile_image']) : '';
                                $lhFallback    = $lhUpload ?: $lhPlaceholder;
                                $lhImg         = !empty($linkedHead['voter_picture'])
                                    ? '/backend/residents/img_proxy.php?f=' . rawurlencode($linkedHead['voter_picture'])
                                    : $lhFallback;
                            ?>
                                <img src="<?= htmlspecialchars($lhImg) ?>"
                                    style="width:100%;height:100%;object-fit:cover;object-position:center top;border-radius:0;display:block;"
                                    onerror="this.onerror=null;this.src='<?= htmlspecialchars($lhFallback) ?>';">
                            <?php endif; ?>
                        </div>
                        <div class="ch-info">
                            <div class="ch-name" id="confirmed-name"><?= htmlspecialchars($linkedHeadName) ?></div>
                            <div class="ch-meta">
                                <i class="bi bi-geo-alt-fill me-1" style="font-size:.7rem;"></i>
                                <span id="confirmed-address"><?= htmlspecialchars($linkedHeadAddress) ?></span>
                            </div>
                        </div>
                        <?php if (!$linkedHead || $editing): ?>
                        <button type="button" class="ch-clear" id="clear-head-btn">Change</button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ap-f ap-ct <?= $locked ? 'addr-field-locked' : '' ?>" id="wrapCity">
                    <label class="ap-label" for="ddCity">City / Municipality <span class="req" id="req-city">*</span></label>
                    <select id="ddCity" class="form-select form-select-sm" <?= $locked ? 'disabled aria-disabled="true"' : '' ?>>
                        <option value=""></option>
                    </select>
                </div>
                <div class="ap-f ap-br <?= $locked ? 'addr-field-locked' : '' ?>" id="wrapBarangay">
                    <label class="ap-label" for="ddBarangay">Barangay <span class="req" id="req-brgy">*</span></label>
                    <select id="ddBarangay" class="form-select form-select-sm" <?= $locked ? 'disabled aria-disabled="true"' : '' ?>>
                        <option value=""></option>
                    </select>
                </div>
                <div class="ap-f ap-st">
                    <label class="ap-label" for="ap_st">Street</label>
                    <input id="ap_st" type="text" name="purok" class="form-control form-control-sm text-uppercase"
                        value="<?= htmlspecialchars($_POST['purok'] ?? ($person['purok'] ?? '')) ?>" placeholder="e.g. PUROK 3">
                </div>
            </div>

            </section>
            <section class="ap-pane" id="paneAdditional" aria-label="Additional info">
            <div class="ap-cells">
                <div class="ap-f ap-ed">
                    <label class="ap-label" for="ap_ed">Educational attainment</label>
                    <select id="ap_ed" name="educational_attainment" class="form-select form-select-sm">
                        <option value=""></option>
                        <?php foreach ($edLevels as $ed): ?>
                        <option value="<?= htmlspecialchars($ed) ?>" <?= $curEd === $ed ? 'selected' : '' ?>><?= htmlspecialchars($ed) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="ap-f ap-cs">
                    <label class="ap-label" for="ap_cs">Course / Strand</label>
                    <div class="cb-wrap" data-list="<?= htmlspecialchars(json_encode(array_values($courseList)), ENT_QUOTES) ?>">
                        <input id="ap_cs" type="text" name="course" autocomplete="off" class="form-control form-control-sm text-uppercase" value="<?= $course ?>">
                        <button type="button" class="cb-toggle" tabindex="-1" title="Show list"><i class="bi bi-chevron-down"></i></button>
                    </div>
                </div>
                <div class="ap-f ap-oc">
                    <label class="ap-label" for="ap_oc">Occupation</label>
                    <div class="cb-wrap" data-list="<?= htmlspecialchars(json_encode(array_values($occupationList)), ENT_QUOTES) ?>">
                        <input id="ap_oc" type="text" name="occupation" autocomplete="off" class="form-control form-control-sm text-uppercase" value="<?= $occ ?>">
                        <button type="button" class="cb-toggle" tabindex="-1" title="Show list"><i class="bi bi-chevron-down"></i></button>
                    </div>
                </div>
                <div class="ap-f ap-cp">
                    <label class="ap-label" for="ap_cp">Cellphone no.</label>
                    <input id="ap_cp" type="tel" name="cellphone_no" class="form-control form-control-sm" value="<?= $phone ?>" maxlength="20">
                </div>
                <div class="ap-f ap-rm">
                    <span class="ap-label">Remarks</span>
                    <input type="hidden" name="remarks" id="remarksInput" value="<?= $rem ?>">
                    <button type="button" id="remarksBtn" class="form-control form-control-sm" data-value="<?= $rem ?>"><?= $rem ?></button>
                </div>
            </div>
            </section>

        </div>
        </div>
    </form>
</div>

<!-- ══ FAMILY HEAD PICKER MODAL ══════════════════════════════════════════ -->
<div class="modal fade" id="headPickerModal" tabindex="-1" aria-hidden="true" style="z-index:1090;">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content rounded-0">

            <div class="modal-header">
                <h5 class="modal-title">Select Household Head</h5>
                <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>

            <div class="modal-body">
                <p class="text-muted small mb-2">Search a name, then tick one person to set as the Household Head.</p>

                <div class="input-group input-group-sm mb-2 hp-search">
                    <span class="input-group-text rounded-0"><i class="bi bi-search"></i></span>
                    <input type="text" id="headPickerSearch" class="form-control rounded-0"
                        placeholder="Type a name to search household heads..."
                        autocomplete="off" spellcheck="false">
                </div>

                <div class="table-responsive" id="headPickerTableWrap">
                    <div id="headPickerPrompt">
                        <i class="bi bi-search fs-3 d-block mb-2 text-secondary"></i>
                        Start typing to search persons...
                    </div>
                    <table class="table table-bordered table-sm align-middle mb-0" id="headPickerTable" style="display:none;">
                        <thead class="table-primary">
                            <tr>
                                <th class="text-center" style="width:70px;">SELECT</th>
                                <th class="text-center" style="width:64px;">PHOTO</th>
                                <th>NAME</th>
                                <th class="text-center">ADDRESS</th>
                                <th class="text-center" style="width:70px;">AGE</th>
                            </tr>
                        </thead>
                        <tbody id="headPickerTbody"></tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Close</button>
                <button type="button" id="headPickerOkBtn" class="btn btn-primary rounded-0" disabled>
                    <i class="bi bi-check2-circle me-1"></i> Select Head
                </button>
            </div>

        </div>
    </div>
</div>

<!-- ══ REMARKS MODAL ═══════════════════════════════════════════════════════ -->
<div class="modal fade" id="remarksModal" tabindex="-1" aria-hidden="true" style="z-index:1090;">
    <div class="modal-dialog modal-dialog-centered" style="max-width:480px;">
        <div class="modal-content rounded-0">
            <div class="modal-header">
                <h5 class="modal-title">Remarks</h5>
                <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-2">Type the remarks, then click Save.</p>
                <textarea id="remarksTextarea" class="form-control rounded-0" rows="5" placeholder="Enter remarks..."></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary rounded-0" id="remarksSaveBtn"><i class="bi bi-check2-circle me-1"></i> Save</button>
            </div>
        </div>
    </div>
</div>

<!-- ══ FOOTER ══════════════════════════════════════════════════════════════ -->
<div class="modal-footer ap-footer">
    <div class="foot-notes">
    <span class="foot-note">Fields marked <span class="req">*</span> are required.</span>
    <?php if ($isPersonHouseholdHead && $editing): ?>
    <span class="foot-note">
        <i class="bi bi-arrow-repeat"></i>
        Updating address will sync to all household members.
    </span>
    <?php endif; ?>

    <?php if ($isPersonSpouse && $editing): ?>
    <span class="foot-note" id="spouseFooterNote">
        <i class="bi bi-person-heart"></i>
        Changing relationship to <strong>Household Head</strong> will create a new household.
    </span>
    <?php endif; ?>

    </div>

    <button type="button" class="btn btn-outline-secondary rounded-0" data-bs-dismiss="modal">Cancel</button>
    <button type="submit" id="submitBtn" form="mainForm"
            class="btn btn-primary rounded-0">
        <i class="bi bi-save me-1"></i>
        <?= $editing ? 'Update Record' : 'Save Record' ?>
    </button>
</div>

<!-- ══ Side menu: switch between sections ══ -->
<script>
(function () {
    'use strict';

    var body  = document.querySelector('.ap-body');
    var bars  = document.querySelectorAll('.ap-menu .ap-bar');
    var panes = document.querySelectorAll('.ap-sheet .ap-pane');

    function show(id) {
        bars.forEach(function (b) {
            var on = b.getAttribute('data-pane') === id;
            b.classList.toggle('active', on);
            if (on) b.setAttribute('aria-current', 'true');
            else    b.removeAttribute('aria-current');
        });
        panes.forEach(function (p) { p.classList.toggle('active', p.id === id); });
        if (body) body.scrollTop = 0;
    }

    bars.forEach(function (b) {
        b.addEventListener('click', function () { show(b.getAttribute('data-pane')); });
    });

    // Used by the required-field check when saving
    window.__apShowSectionOf = function (el) {
        var pane = el.closest('.ap-pane');
        if (pane) show(pane.id);
    };
})();
</script>

<!-- ══ SCRIPTS: location dropdowns, address lock, household head picker ══ -->
<script>
(function () {
'use strict';

var relSel        = document.getElementById('relationship');
var headSection   = document.getElementById('head-search-section');
var ddCity        = document.getElementById('ddCity');
var ddBarangay    = document.getElementById('ddBarangay');
var hProvince     = document.getElementById('hProvince');
var hCity         = document.getElementById('hCity');
var hBarangay     = document.getElementById('hBarangay');
var reqStars      = document.querySelectorAll('#req-city,#req-brgy');
var addrBanner    = document.getElementById('addrLockedBanner');
var wrapCity      = document.getElementById('wrapCity');
var wrapBarangay  = document.getElementById('wrapBarangay');

if (!relSel || !ddCity || !ddBarangay) return;

// Make Relationship values case-consistent so === checks work
['Household Head', 'Spouse', 'Other'].forEach(function (canon) {
    Array.prototype.forEach.call(relSel.options, function (o) {
        if (o.value.trim().toUpperCase() === canon.toUpperCase()) {
            o.value = canon;
        }
    });
});

var IS_NON_HEAD_EDIT   = <?= $isNonHeadEdit ? 'true' : 'false' ?>;
var IS_NON_HEAD_ADD    = <?= $isNonHeadAdd  ? 'true' : 'false' ?>;
var HOUSEHOLD_HAS_HEAD = <?= $householdHasHead ? 'true' : 'false' ?>;
var ADDR_ALWAYS_LOCKED = (IS_NON_HEAD_EDIT || IS_NON_HEAD_ADD) && HOUSEHOLD_HAS_HEAD;

var savedCity  = <?= json_encode($curCity) ?>;
var savedBrgy  = <?= json_encode($curBarangay) ?>;
var locData    = {};
var headLocked = false;

var IS_EDITING   = <?= $editing ? 'true' : 'false' ?>;
var addrInherited = false;   // true once an address was copied from a picked head

function clearAddress() {
    ddCity.value = '';
    if (hCity) hCity.value = '';
    fillBarangays('', '');
    addrInherited = false;
}

function fillBarangays(city, preSelect) {
    ddBarangay.innerHTML = '<option value=""></option>';
    if (hBarangay) hBarangay.value = '';
    var list  = locData[city] || [];
    var found = false;
    list.forEach(function (b) {
        var o = document.createElement('option');
        o.value = b; o.textContent = b;
        if (b.toUpperCase() === (preSelect || '').toUpperCase()) {
            o.selected = true;
            found = true;
            if (hBarangay) hBarangay.value = b.toUpperCase();
        }
        ddBarangay.appendChild(o);
    });
    // KEEP THE ORIGINAL VALUE: a saved barangay that is not in the JSON list
    // (different spelling, etc.) stays selected instead of being wiped.
    if (preSelect && !found) {
        var keep = document.createElement('option');
        keep.value = preSelect; keep.textContent = preSelect;
        keep.selected = true;
        ddBarangay.appendChild(keep);
        if (hBarangay) hBarangay.value = preSelect.toUpperCase();
    }
    if (!ADDR_ALWAYS_LOCKED) {
        var isFH = relSel.value === 'Household Head';
        ddBarangay.disabled = !isFH || ddBarangay.options.length <= 1 || headLocked;
    }
}

function setAddrFieldsLocked(lock) {
    if (ADDR_ALWAYS_LOCKED) return;
    ddCity.disabled = lock;
    ddBarangay.disabled = lock || !ddCity.value;
    [wrapCity, wrapBarangay].forEach(function (w) {
        if (w) w.classList.toggle('addr-field-locked', lock);
    });
    if (addrBanner) addrBanner.style.display = lock ? 'flex' : 'none';
}

function applyLock() {
    var isFH      = relSel.value === 'Household Head';
    var isOther   = relSel.value === 'Other';
    var needsHead = !isFH && !isOther;

    if (!ADDR_ALWAYS_LOCKED && headSection) {
        headSection.style.display = needsHead ? '' : 'none';
    }
    reqStars.forEach(function (s) { s.style.display = (isFH && !ADDR_ALWAYS_LOCKED) ? '' : 'none'; });

    if (ADDR_ALWAYS_LOCKED) return;

    if (isFH || isOther) {
        // New record becoming a Household Head: drop any address inherited
        // from a previously picked head so a fresh one can be entered.
        if (isFH && !IS_EDITING && addrInherited) clearAddress();

        headLocked = false;
        setAddrFieldsLocked(false);
        ddCity.disabled     = false;
        ddBarangay.disabled = ddBarangay.options.length <= 1;
    } else {
        setAddrFieldsLocked(true);
    }
}

fetch('/ph_municipal_brgy_2019v2.json')
    .then(function (r) { return r.json(); })
    .then(function (data) {
        locData = data;
        ddCity.innerHTML = '<option value=""></option>';
        var matchedCity = '';
        Object.keys(data).sort().forEach(function (mun) {
            var o = document.createElement('option');
            o.value = mun; o.textContent = mun;
            if (mun.toUpperCase() === savedCity.toUpperCase()) { o.selected = true; matchedCity = mun; }
            ddCity.appendChild(o);
        });
        // KEEP THE ORIGINAL VALUE: a saved city that is not in the JSON list
        // stays selected instead of becoming blank.
        if (savedCity && !matchedCity) {
            var keepCity = document.createElement('option');
            keepCity.value = savedCity; keepCity.textContent = savedCity;
            keepCity.selected = true;
            ddCity.appendChild(keepCity);
            matchedCity = savedCity;
        }
        if (hCity) hCity.value = matchedCity ? matchedCity.toUpperCase() : '';
        fillBarangays(matchedCity || ddCity.value, savedBrgy);
        if (ADDR_ALWAYS_LOCKED) {
            ddCity.disabled = true;
            ddBarangay.disabled = true;
        }
        if (hProvince && !hProvince.value.trim()) {
            hProvince.value = 'EASTERN SAMAR';
        }
        applyLock();
    })
    .catch(function () {
        if (!ADDR_ALWAYS_LOCKED) ddCity.innerHTML = '<option value="">— Could not load data —</option>';
        applyLock();
    });

if (!ADDR_ALWAYS_LOCKED) {
    ddCity.addEventListener('change', function () {
        if (relSel.value !== 'Household Head') return;
        if (hCity) hCity.value = this.value.toUpperCase();
        fillBarangays(this.value, '');
    });
    ddBarangay.addEventListener('change', function () {
        if (hBarangay) hBarangay.value = this.value.toUpperCase();
    });
}

relSel.addEventListener('change', applyLock);
applyLock();

/* ── Spouse → Household Head promotion warning ───────────────────────── */
(function () {
    var IS_EDITING    = <?= $editing ? 'true' : 'false' ?>;
    var ORIG_REL      = <?= json_encode($person['relationship'] ?? '') ?>;
    var promoteBanner = document.getElementById('spousePromoteBanner');
    if (!IS_EDITING || String(ORIG_REL).toLowerCase() !== 'spouse') return;
    relSel.addEventListener('change', function () {
        var isPromoting = (this.value === 'Household Head');
        if (promoteBanner) promoteBanner.style.display = isPromoting ? 'flex' : 'none';
        if (isPromoting) {
            setAddrFieldsLocked(false);
            ddCity.disabled = false;
            ddBarangay.disabled = false;
        } else {
            setAddrFieldsLocked(true);
        }
    });
})();

/* ── Household Head Picker Modal ─────────────────────────────────────── */
(function () {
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
    var clearBtn      = document.getElementById('clear-head-btn');
    var PRE_LINKED    = <?= ($householdIdFromUrl && !$editing) ? 'true' : 'false' ?>;
    var IS_EDIT_HEAD  = <?= $editing ? 'true' : 'false' ?>;

    if (!openBtn || !modalEl || PRE_LINKED || typeof bootstrap === 'undefined') return;

    var pickerModal = new bootstrap.Modal(modalEl);
    var okBtn       = document.getElementById('headPickerOkBtn');
    var debounce;
    var picked      = null;   // { p, fullName } of the ticked row

    // One person at a time: ticked row turns yellow, Select Head turns on
    function pickRow(tr, p, fullName) {
        picked = tr ? { p: p, fullName: fullName } : null;
        Array.prototype.forEach.call(tbodyEl.querySelectorAll('tr'), function (row) {
            var on = row === tr;
            row.classList.toggle('table-warning', on);
            var cb = row.querySelector('.head-pick-checkbox');
            if (cb) cb.checked = on;
        });
        if (okBtn) okBtn.disabled = !picked;
    }

    if (okBtn) {
        okBtn.addEventListener('click', function () {
            if (picked) confirmHead(picked.p, picked.fullName);
        });
    }

    function esc(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function openPicker() {
        // Put the cursor in the search box once the window is fully open
        modalEl.addEventListener('shown.bs.modal', function () { if (searchInp) searchInp.focus(); }, { once: true });
        pickerModal.show();
        resetTable();
    }

    openBtn.addEventListener('click', openPicker);

    if (searchInp) {
        searchInp.addEventListener('input', function () {
            clearTimeout(debounce);
            var q = this.value.trim();
            if (!q) { resetTable(); return; }
            // Already searched this exact text: show it at once, no request
            var hit = searchCache[q.toLowerCase()];
            if (hit) { cancelSearch(); renderPickerTable(hit); return; }
            debounce = setTimeout(function () { doPickerSearch(q); }, 150);
        });
        // Enter searches right away
        searchInp.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            clearTimeout(debounce);
            var q = this.value.trim();
            if (q) doPickerSearch(q);
        });
    }

    function resetTable() {
        cancelSearch();
        picked = null;
        if (okBtn) okBtn.disabled = true;
        if (searchInp) searchInp.value = '';
        if (tableEl)  tableEl.style.display = 'none';
        if (tbodyEl)  tbodyEl.innerHTML = '';
        if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-search fs-3 d-block mb-2 text-secondary"></i>Type a name above to search for household heads.'; }
    }

    /* Search speed: results are cached per text, an older request is
       cancelled as soon as a newer one starts, and the current results
       stay on screen (dimmed) while the next ones load. */
    var searchCache = {};
    var searchCtrl  = null;
    var searchSeq   = 0;

    function cancelSearch() {
        searchSeq++;
        if (searchCtrl) { try { searchCtrl.abort(); } catch (e) {} searchCtrl = null; }
        if (tbodyEl) tbodyEl.style.opacity = '';
    }

    function doPickerSearch(q) {
        var key = q.toLowerCase();
        if (searchCache[key]) { cancelSearch(); renderPickerTable(searchCache[key]); return; }

        cancelSearch();
        var seq = searchSeq;
        searchCtrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;

        var tableShown = tableEl && tableEl.style.display !== 'none';
        if (tableShown) {
            tbodyEl.style.opacity = '.5';
        } else if (promptEl) {
            promptEl.style.display = 'block';
            promptEl.innerHTML = '<div class="spinner-border spinner-border-sm text-primary me-2"></div>Searching…';
        }

        fetch('/backend/residents/api.php?action=search_heads&q=' + encodeURIComponent(q),
              searchCtrl ? { signal: searchCtrl.signal } : {})
            .then(function (r) { return r.json(); })
            .then(function (data) {
                data = Array.isArray(data) ? data : [];
                searchCache[key] = data;
                if (seq !== searchSeq) return;          // a newer search took over
                searchCtrl = null;
                tbodyEl.style.opacity = '';
                renderPickerTable(data);
            })
            .catch(function (err) {
                if (seq !== searchSeq || (err && err.name === 'AbortError')) return;
                searchCtrl = null;
                tbodyEl.style.opacity = '';
                if (tableEl) tableEl.style.display = 'none';
                if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-exclamation-circle text-danger me-1"></i>Search failed. Try again.'; }
            });
    }

    function renderPickerTable(data) {
        tbodyEl.innerHTML = '';
        var frag = document.createDocumentFragment();
        picked = null;
        if (okBtn) okBtn.disabled = true;
        if (!data.length) {
            if (tableEl) tableEl.style.display = 'none';
            if (promptEl) { promptEl.style.display = 'block'; promptEl.innerHTML = '<i class="bi bi-person-x fs-3 d-block mb-2 text-secondary"></i>No household heads found.'; }
            return;
        }
        data.forEach(function (p) {
            var ext      = p.name_ext ? ' ' + p.name_ext : '';
            var fullName = p.last_name + ', ' + p.first_name + (p.middle_name ? ' ' + p.middle_name : '') + ext;
            var address  = [p.barangay, p.city_municipality].filter(Boolean).join(', ') || '—';
            var isFemale = (p.sex || '').toUpperCase() === 'FEMALE';
            var placeholderIcon = isFemale ? '/assets/icon/female.png' : '/assets/icon/male.png';
            var uploadPic = (p.profile_image && p.profile_image !== '') ? '/assets/res-img/' + encodeURIComponent(p.profile_image) : '';
            var firstSrc  = p.voter_picture
                ? '/backend/residents/img_proxy.php?f=' + encodeURIComponent(p.voter_picture)
                : (uploadPic || placeholderIcon);
            var fallback  = uploadPic || placeholderIcon;

            var avatarHtml = '<div class="hp-photo">'
                + '<img src="' + esc(firstSrc) + '" loading="lazy" '
                + 'onerror="this.onerror=null;this.src=\'' + esc(fallback) + '\';">'
                + '</div>';

            var tr = document.createElement('tr');
            tr.innerHTML =
                '<td class="text-center"><input type="checkbox" class="form-check-input head-pick-checkbox" aria-label="Select ' + esc(fullName) + '"></td>'
                + '<td class="text-center hp-photo-cell">' + avatarHtml + '</td>'
                + '<td class="text-start">' + esc(fullName) + '</td>'
                + '<td class="text-center">' + esc(address) + '</td>'
                + '<td class="text-center">' + esc(p.age || '') + '</td>';
            // Click the row (or its box) to tick it; clicking a ticked box clears it
            tr.addEventListener('click', function (ev) {
                var isBox = ev.target.classList.contains('head-pick-checkbox');
                if (isBox && !ev.target.checked) { pickRow(null); return; }
                pickRow(tr, p, fullName);
            });
            // Double-click picks and confirms in one go
            tr.addEventListener('dblclick', function () {
                pickRow(tr, p, fullName);
                confirmHead(p, fullName);
            });
            frag.appendChild(tr);
        });
        tbodyEl.appendChild(frag);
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
        var fallback  = uploadPic || placeholderIcon;

        if (confirmedAv) {
            confirmedAv.style.overflow   = 'hidden';
            confirmedAv.style.padding    = '0';
            confirmedAv.style.background = 'transparent';
            confirmedAv.innerHTML = '<img src="' + esc(firstSrc) + '" '
                + 'style="width:100%;height:100%;object-fit:cover;object-position:center top;border-radius:0;display:block;" '
                + 'onerror="this.onerror=null;this.src=\'' + esc(fallback) + '\';">';
        }

        if (hhIdEl)        hhIdEl.value              = p.household_id;
        if (confirmedName) confirmedName.textContent  = fullName;
        if (confirmedAddr) confirmedAddr.textContent   = address;
        if (confirmedCard) confirmedCard.style.display = 'flex';
        if (openBtn)       openBtn.style.display       = 'none';

        var city = (p.city_municipality || '').toUpperCase();
        var brgy = (p.barangay || '').toUpperCase();
        if (hProvince) hProvince.value = (p.province || 'EASTERN SAMAR').toUpperCase();
        var cityFound = false;
        for (var i = 0; i < ddCity.options.length; i++) {
            if (ddCity.options[i].value.toUpperCase() === city) { ddCity.selectedIndex = i; cityFound = true; break; }
        }
        if (!cityFound && city) {
            var keepCity = document.createElement('option');
            keepCity.value = city; keepCity.textContent = city; keepCity.selected = true;
            ddCity.appendChild(keepCity);
        }
        if (hCity) hCity.value = city;
        fillBarangays(ddCity.value, brgy);
        if (hBarangay) hBarangay.value = brgy;

        // This person can no longer be the Household Head themselves —
        // remove that option and force an explicit relationship choice
        // (falls back to the "— Select —" placeholder; validated on submit).
        var headOpt = relSel.querySelector('option[value="Household Head"]');
        if (headOpt) headOpt.remove();
        if (relSel.value === 'Household Head' || relSel.selectedIndex < 0) relSel.value = '';
        applyLock();

        headLocked = true;
        addrInherited = true;
        window.__headSex = (p.sex || '').toUpperCase();
        if (window.applyGenderFromRelationship) window.applyGenderFromRelationship();
        pickerModal.hide();

    }
    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            // Editing: open the picker directly and keep the current head
            // until a new one is chosen.
            if (IS_EDIT_HEAD) {
                openPicker();
                return;
            }
            if (hhIdEl)        hhIdEl.value               = '';
            if (confirmedCard) confirmedCard.style.display = 'none';
            if (confirmedAv)   confirmedAv.innerHTML        = '';
            if (confirmedName) confirmedName.textContent    = '';
            if (confirmedAddr) confirmedAddr.textContent    = '';
            if (openBtn)       openBtn.style.display        = '';
            headLocked = false;

            if (!relSel.querySelector('option[value="Household Head"]')) {
                var opt = document.createElement('option');
                opt.value = 'Household Head';
                opt.textContent = 'Household Head';
                relSel.insertBefore(opt, relSel.options[1] || null);
            }
            clearAddress();
            applyLock();

            // Go straight to the picker, no second click needed
            openPicker();
        });
    }
})();

/* ── Remarks button → modal editor ───────────────────────────────────── */
(function () {
    var remarksBtn      = document.getElementById('remarksBtn');
    var remarksModalEl  = document.getElementById('remarksModal');
    var remarksTextarea = document.getElementById('remarksTextarea');
    var remarksSaveBtn  = document.getElementById('remarksSaveBtn');
    var remarksHidden   = document.getElementById('remarksInput');

    if (!remarksBtn || !remarksModalEl || typeof bootstrap === 'undefined') return;

    var remarksModal = new bootstrap.Modal(remarksModalEl);

    function renderRemarksBtn(val) {
        remarksBtn.setAttribute('data-value', val);
        if (remarksHidden) remarksHidden.value = val;
        remarksBtn.textContent = '';
        if (val.trim() !== '') {
            remarksBtn.textContent = val;
        } else {
            var span = document.createElement('span');
            span.className = 'text-muted';
            span.textContent = '';
            remarksBtn.appendChild(span);
        }
    }

    remarksBtn.addEventListener('click', function () {
        remarksTextarea.value = remarksBtn.getAttribute('data-value') || '';
        remarksModal.show();
        setTimeout(function () { remarksTextarea.focus(); }, 300);
    });

    remarksSaveBtn.addEventListener('click', function () {
        renderRemarksBtn(remarksTextarea.value);
        remarksModal.hide();
    });
})();

})();
</script>

<script>
(function () {
    'use strict';

    var mainForm = document.getElementById('mainForm');
    var submitBtn = document.getElementById('submitBtn');
    var relSel = document.getElementById('relationship');

    if (!mainForm || !submitBtn || !relSel) {
        console.error('Required elements were not found.', {
            mainForm: mainForm,
            submitBtn: submitBtn,
            relSel: relSel
        });
        return;
    }

    var isSubmitting = false;

    var isEditMode = <?= $editing ? 'true' : 'false' ?>;

    var IS_EDITING_JS = <?= $editing ? 'true' : 'false' ?>;
    var ORIG_REL_JS = <?= json_encode($person['relationship'] ?? '') ?>;

    var initialSnapshot = null;

    // Province is a hidden field kept in sync by the location script above,
    // so only city / barangay need syncing here.
    // Only overwrite the hidden value when the dropdown actually has one,
    // so an untouched original value is never blanked.
    function syncHidden() {
        var city = document.getElementById('ddCity');
        var barangay = document.getElementById('ddBarangay');

        var hCity = document.getElementById('hCity');
        var hBarangay = document.getElementById('hBarangay');

        if (city && hCity && !city.disabled && city.value.trim() !== '') {
            hCity.value = city.value.trim();
        }

        if (barangay && hBarangay && !barangay.disabled && barangay.value.trim() !== '') {
            hBarangay.value = barangay.value.trim();
        }
    }

    /* Alert images, embedded here so they work without any files on the server.
       Info has no image → SweetAlert's built-in icon. */
    var ALERT_SVG = {"warning-square": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fff8e1\" stroke=\"#ffc107\" stroke-width=\"3\"/></g><path class=\"d\" style=\"--l:30\" d=\"M60 40 V66\" stroke=\"#1e1e1e\" stroke-width=\"7\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"56.5\" y=\"78\" width=\"7\" height=\"7\" fill=\"#1e1e1e\"/></svg>", "error-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#f11616\"/></g><path class=\"d\" style=\"--l:50\" d=\"M43 43 L77 77\" stroke=\"#fff\" stroke-width=\"7\"/><path class=\"d\" style=\"--l:50;animation-delay:.45s\" d=\"M77 43 L43 77\" stroke=\"#fff\" stroke-width=\"7\"/></svg>", "success-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:80\" d=\"M38 61 L53 76 L83 45\" stroke=\"#fff\" stroke-width=\"7\"/></svg>"};
    var DEFAULT_IMG = {
        success: 'success-circle',
        error:   'error-circle',
        warning: 'warning-square'
    };

    // A unique comment each time makes the browser treat it as a new image,
    // so the draw-in animation plays on every popup.
    function svgUrl(name) {
        return 'data:image/svg+xml;charset=utf-8,' +
            encodeURIComponent('<!--' + Date.now() + '-->' + ALERT_SVG[name]);
    }

    function alertLook(type, image) {
        var img = image || DEFAULT_IMG[type];
        if (!img || !ALERT_SVG[img]) return { icon: type };
        return { imageUrl: svgUrl(img), imageWidth: 96, imageHeight: 96, imageAlt: type };
    }
    window.__apAlertLook = alertLook;   // used by the spouse-promotion confirm below

    function showToast(type, message, options) {
        options = options || {};

        if (typeof Swal === 'undefined') {
            alert(
                (options.title ? options.title + '\n\n' : '') +
                message.replace(/<[^>]*>/g, '')
            );
            return;
        }

        Swal.fire(Object.assign({
            title: options.title || '',
            html: message,
            showConfirmButton: false,
            timer: options.timer || 3000,
            confirmButtonColor: '#198754',
            customClass: { popup: 'rounded-0' }
        }, alertLook(type, options.image)));
    }

    function captureSnapshot() {
        var data = {};

        var elements = mainForm.querySelectorAll(
            'input[name], select[name], textarea[name]'
        );

        elements.forEach(function (el) {
            data[el.name] = el.value;
        });

        return data;
    }

    function getChangedFields() {
        var current = captureSnapshot();
        var changed = [];

        var fieldLabels = {
            last_name: 'Last Name',
            first_name: 'First Name',
            middle_name: 'Middle Name',
            name_ext: 'Extension',
            cellphone_no: 'Cellphone No.',
            sex: 'Gender',
            civil_status: 'Marital Status',
            birthday: 'Birthday',
            age: 'Age',
            occupation: 'Occupation',
            status: 'Living Status',
            remarks: 'Remarks',
            relationship: 'Relationship',
            province: 'Province',
            city_municipality: 'City/Municipality',
            barangay: 'Barangay',
            purok: 'Street',
            course: 'Course / Strand',
            educational_attainment: 'Educational Attainment',
            religion: 'Religion',
            household_id: 'Household Head'
        };

        Object.keys(current).forEach(function (field) {

            var oldValue = initialSnapshot
                ? (initialSnapshot[field] ?? '')
                : '';

            var newValue = current[field] ?? '';

            if (oldValue !== newValue) {
                changed.push(
                    fieldLabels[field] || field
                );
            }
        });

        return changed;
    }

    var btnLabel = <?= json_encode(
        '<i class="bi bi-save me-1"></i>' .
        ($editing ? 'Update Record' : 'Save Record')
    ) ?>;

    function resetBtn() {
        isSubmitting = false;

        submitBtn.disabled = false;
        submitBtn.innerHTML = btnLabel;
    }

    function startSubmitting() {
        isSubmitting = true;

        submitBtn.disabled = true;

        submitBtn.innerHTML =
            '<span class="spinner-border spinner-border-sm me-1"></span>' +
            (isEditMode ? 'Updating…' : 'Saving…');
    }

    function doSubmit() {

        console.log('doSubmit() STARTED');

        if (isSubmitting) {
            console.log('Already submitting.');
            return;
        }

        /* ── Sync hidden address fields ─────────────────────────────── */
        try {
            syncHidden();
        } catch (err) {
            console.error('syncHidden() failed:', err);

            showToast(
                'error',
                'Unable to prepare the form. Please refresh the page and try again.',
                { title: 'Form Error', image: 'error-circle' }
            );

            resetBtn();
            return;
        }

        /* ── Required fields ───────────────────────────────────────── */
        var lastName   = mainForm.querySelector('[name="last_name"]');
        var firstName  = mainForm.querySelector('[name="first_name"]');
        var sex        = mainForm.querySelector('[name="sex"]');
        var relField   = document.getElementById('relationship');
        var cityField  = document.getElementById('ddCity');
        var brgyField  = document.getElementById('ddBarangay');
        var hhIdField  = document.getElementById('household_id');
        var hCityField = document.getElementById('hCity');
        var hBrgyField = document.getElementById('hBarangay');

        var relValue   = relField ? relField.value : '';
        var isHeadRel  = relValue === 'Household Head';
        var isOtherRel = relValue === 'Other';

        var missingFields = [];
        var firstMissingEl = null;

        if (!lastName || !lastName.value.trim()) {
            missingFields.push('Last Name');
            if (!firstMissingEl) firstMissingEl = lastName;
        }

        if (!firstName || !firstName.value.trim()) {
            missingFields.push('First Name');
            if (!firstMissingEl) firstMissingEl = firstName;
        }

        if (!sex || !sex.value.trim()) {
            missingFields.push('Gender');
            if (!firstMissingEl) firstMissingEl = sex;
        }

        // FIX: a blank Relationship (e.g. after picking a head in the
        // search modal and skipping the dropdown) must not slip through.

        var isBlankRel = !relValue;

        if (isHeadRel) {
            // Accept either the dropdown or the preserved hidden original value.
            if ((!cityField || !cityField.value.trim()) && (!hCityField || !hCityField.value.trim())) {
                missingFields.push('City / Municipality');
                if (!firstMissingEl) firstMissingEl = cityField;
            }
            if ((!brgyField || !brgyField.value.trim()) && (!hBrgyField || !hBrgyField.value.trim())) {
                missingFields.push('Barangay');
                if (!firstMissingEl) firstMissingEl = brgyField;
            }
        } else if (!isOtherRel && !isBlankRel) {
            if (!hhIdField || !parseInt(hhIdField.value, 10)) {
                missingFields.push('Household Head');
                if (!firstMissingEl) firstMissingEl = hhIdField;
            }
        }

        if (missingFields.length) {
            var listHtml = '<ul style="text-align:left;margin:0;padding-left:20px;">'
                + missingFields.map(function (f) {
                    return '<li>' + f + '</li>';
                }).join('')
                + '</ul>';

            showToast(
                'error',
                listHtml,
                { title: 'Please complete the required field' + (missingFields.length > 1 ? 's' : ''), image: 'error-circle' }
            );

            // Open the section that holds the first missing field
            if (firstMissingEl && window.__apShowSectionOf) window.__apShowSectionOf(firstMissingEl);

            if (firstMissingEl && typeof firstMissingEl.focus === 'function') {
                firstMissingEl.focus();
            }

            return;
        }

        /* ── Edit mode: detect changes ─────────────────────────────── */
        if (isEditMode && initialSnapshot) {

            var changedFields = [];

            try {
                changedFields = getChangedFields();
            } catch (err) {
                console.error('getChangedFields() failed:', err);

                // Don't block saving if change detection itself fails.
                changedFields = ['Record'];
            }

            if (!changedFields.length) {

                showToast(
                    'warning',
                    'No changes detected — the record is already up to date.',
                    {
                        title: 'Nothing to Save',
                        image: 'warning-square'
                    }
                );

                return;
            }

            console.log('Changed fields:', changedFields);

            <?php if ($isPersonHouseholdHead && $editing): ?>

            var addrChanged = changedFields.some(function (field) {
                return [
                    'Province',
                    'City/Municipality',
                    'Barangay'
                ].indexOf(field) !== -1;
            });

            if (addrChanged) {
                showToast(
                    'info',
                    'Address changes will be applied to <strong>all household members</strong>.',
                    {
                        title: 'Address Cascade'
                    }
                );
            }

            <?php endif; ?>

            if (changedFields.length <= 4) {

                showToast(
                    'info',
                    'Saving changes to: <strong>' +
                    changedFields.join(', ') +
                    '</strong>.',
                    {
                        title: 'Changes Detected'
                    }
                );
            }
        }

        /* ── Start loading state ───────────────────────────────────── */
        startSubmitting();

        var formData;

        try {
            formData = new URLSearchParams(
                new FormData(mainForm)
            ).toString();
        } catch (err) {

            console.error('FormData error:', err);

            showToast(
                'error',
                'Unable to read the form data.',
                {
                    title: 'Form Error'
                }
            );

            resetBtn();
            return;
        }

        var action =
            mainForm.getAttribute('action') ||
            '/backend/residents/add.php';

        console.log('POST URL:', action);
        console.log('POST DATA:', formData);

        /* ── AJAX request ──────────────────────────────────────────── */
        var xhr = new XMLHttpRequest();

        xhr.open('POST', action, true);

        xhr.setRequestHeader(
            'Content-Type',
            'application/x-www-form-urlencoded; charset=UTF-8'
        );

        xhr.setRequestHeader(
            'X-Requested-With',
            'XMLHttpRequest'
        );

        xhr.onload = function () {

            resetBtn();

            console.log('Server status:', xhr.status);
            console.log('Server response:', xhr.responseText);

            if (xhr.status < 200 || xhr.status >= 300) {

                showToast(
                    'error',
                    'Server error (' + xhr.status + ').<br>Please try again.',
                    {
                        title: 'Save Failed',
                        image: 'error-circle'
                    }
                );

                return;
            }

            var json;

            try {
                json = JSON.parse(xhr.responseText);
            } catch (e) {

                console.error(
                    'Invalid JSON response:',
                    xhr.responseText
                );

                showToast(
                    'error',
                    'The server returned an unexpected response.<br>' +
                    'Please check the browser console.',
                    {
                        title: 'Server Response Error',
                        image: 'error-circle'
                    }
                );

                return;
            }

            console.log('Parsed response:', json);

            /* ── SUCCESS ───────────────────────────────────────────── */
            if (json.ok) {

                showToast(
                    'success',
                    json.msg ||
                    (isEditMode
                        ? 'Record updated successfully!'
                        : 'Record saved successfully!'),
                    {
                        title: 'Success',
                        image: 'success-circle'
                    }
                );

                /* Update snapshot after successful save */
                setTimeout(function () {

                    try {
                        initialSnapshot = captureSnapshot();
                    } catch (err) {
                        console.error(
                            'Snapshot update failed:',
                            err
                        );
                    }

                }, 150);

                /* Household split */
                if (json.split && json.splitMsg) {

                    setTimeout(function () {

                        showToast(
                            'info',
                            json.splitMsg,
                            {
                                title: 'Household Split'
                            }
                        );

                    }, 700);
                }

                /* Duplicate household head */
                if (json.dup && json.dupMsg) {

                    setTimeout(function () {

                        showToast(
                            'warning',
                            json.dupMsg,
                            {
                                title: 'Duplicate Head Separated',
                                image: 'warning-square'
                            }
                        );

                    }, 1200);
                }

                /* Address cascade */
                <?php if ($isPersonHouseholdHead && $editing): ?>

                if (json.cascade) {

                    setTimeout(function () {

                        showToast(
                            'info',
                            'Address synced to all household members.',
                            {
                                title: 'Address Updated'
                            }
                        );

                    }, 700);
                }

                <?php endif; ?>

            }

            /* ── ERROR FROM PHP ───────────────────────────────────── */
            else {

                showToast(
                    'error',
                    json.msg ||
                    'Validation failed. Please check your inputs.',
                    {
                        title: 'Unable to Save',
                        image: 'error-circle',
                        timer: 5000
                    }
                );
            }
        };

        xhr.onerror = function () {

            console.error('AJAX request failed.');

            resetBtn();

            showToast(
                'error',
                'Network error — please try again.',
                {
                    title: 'Connection Error',
                    image: 'error-circle'
                }
            );
        };

        xhr.ontimeout = function () {

            resetBtn();

            showToast(
                'error',
                'The request took too long. Please try again.',
                {
                    title: 'Request Timeout',
                    image: 'error-circle'
                }
            );
        };

        xhr.timeout = 30000;

        xhr.send(formData);
    }

    /* ================================================================
       FORM SUBMIT
       ================================================================ */

    // Take the snapshot after the location script has finished filling
    // the dropdowns, so "unchanged" really means unchanged.
    initialSnapshot = captureSnapshot();
    setTimeout(function () {
        if (!isSubmitting) {
            try { initialSnapshot = captureSnapshot(); } catch (e) {}
        }
    }, 600);

    mainForm.addEventListener('submit', function (e) {

        e.preventDefault();
        e.stopPropagation();

        console.log(
            isEditMode
                ? 'UPDATE FORM SUBMITTED'
                : 'SAVE FORM SUBMITTED'
        );

        if (isSubmitting) {
            console.log('Submission already in progress.');
            return;
        }

        /* ── Spouse → Household Head confirmation ─────────────────── */
        var currentRel = relSel
            ? relSel.value
            : '';

        var isSpousePromotion =
            IS_EDITING_JS &&
            String(ORIG_REL_JS).toLowerCase() === 'spouse' &&
            currentRel === 'Household Head';

        if (isSpousePromotion &&
            typeof Swal !== 'undefined') {

            Swal.fire(Object.assign({

                title: 'Promote Spouse to Household Head?',

                html:
                    'This will create a <strong>new household</strong> ' +
                    'for this person.',

                showCancelButton: true,

                confirmButtonText:
                    'Yes, Promote & Create New Household',

                cancelButtonText: 'Cancel',

                confirmButtonColor: '#198754',

                cancelButtonColor: '#6c757d',

                reverseButtons: true

            }, window.__apAlertLook ? window.__apAlertLook('warning', 'warning-square') : { icon: 'warning' }))
            .then(function (result) {

                if (result.isConfirmed) {
                    doSubmit();
                }

            });

            return;
        }

        /* ── Normal save/update ───────────────────────────────────── */
        doSubmit();
    });

})();
</script>

<script>
(function () {
    'use strict';

    var birthdayInput = document.getElementById('birthday');
    var ageInput       = document.getElementById('age');

    if (!birthdayInput || !ageInput) return;

    function calcAge(birthdayStr) {
        var bd = new Date(birthdayStr + 'T00:00:00');
        if (isNaN(bd.getTime())) return null;

        var today = new Date();
        var age = today.getFullYear() - bd.getFullYear();
        var m = today.getMonth() - bd.getMonth();

        if (m < 0 || (m === 0 && today.getDate() < bd.getDate())) {
            age--;
        }

        return age >= 0 ? age : null;
    }

    birthdayInput.addEventListener('change', function () {
        if (!this.value) return;

        var age = calcAge(this.value);
        if (age !== null) {
            ageInput.value = age;
            // Let the has-value highlighter (and anything else listening) know.
            ageInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
})();
</script>

<!-- ══ Combobox: click ▾ to VIEW the Occupation / Course list, or just type ══ -->
<script>
(function () {
    'use strict';

    // One shared floating menu (lives on <body> so the scrolling form never clips it).
    var menu = document.getElementById('cbMenu');
    if (!menu) {
        menu = document.createElement('div');
        menu.id = 'cbMenu';
        menu.className = 'cb-menu';
        document.body.appendChild(menu);

        // Bound once only.
        document.addEventListener('mousedown', function (e) {
            if (!menu._active) return;
            if (menu.contains(e.target)) return;
            if (e.target.closest && e.target.closest('.cb-wrap')) return;
            closeMenu();
        });
        window.addEventListener('resize', closeMenu);
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && menu._active) closeMenu();
        });
    }

    function closeMenu() {
        menu.style.display = 'none';
        menu._active = null;
    }

    function place(wrap) {
        var r     = wrap.getBoundingClientRect();
        var below = window.innerHeight - r.bottom;
        var flip  = below < 180 && r.top > below;

        menu.style.width = r.width + 'px';
        menu.style.left  = r.left + 'px';
        if (flip) {
            menu.style.top    = '';
            menu.style.bottom = (window.innerHeight - r.top) + 'px';
            menu.style.maxHeight = Math.max(120, Math.min(260, r.top - 12)) + 'px';
        } else {
            menu.style.bottom = '';
            menu.style.top    = r.bottom + 'px';
            menu.style.maxHeight = Math.max(120, Math.min(260, below - 12)) + 'px';
        }
    }

    function render(active, filter) {
        var q = (filter || '').trim().toLowerCase();
        var items = active.list.filter(function (v) {
            return !q || v.toLowerCase().indexOf(q) !== -1;
        });

        menu.innerHTML = '';
        if (!active.list.length) {
            var e1 = document.createElement('div');
            e1.className = 'cb-empty';
            e1.textContent = 'List is empty. Add values in Account Management → Lists.';
            menu.appendChild(e1);
            return;
        }
        if (!items.length) {
            var e2 = document.createElement('div');
            e2.className = 'cb-empty';
            e2.textContent = 'No match — keep typing to use your own value.';
            menu.appendChild(e2);
            return;
        }

        items.forEach(function (v) {
            var d = document.createElement('div');
            d.className = 'cb-item';
            d.textContent = v;
            d.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
            d.addEventListener('click', function () {
                active.input.value = v;
                active.input.dispatchEvent(new Event('input',  { bubbles: true }));
                active.input.dispatchEvent(new Event('change', { bubbles: true }));
                closeMenu();
                active.input.focus();
            });
            menu.appendChild(d);
        });
    }

    function openMenu(wrap, showAll) {
        var input = wrap.querySelector('input');
        var list  = [];
        try { list = JSON.parse(wrap.getAttribute('data-list') || '[]'); } catch (e) { list = []; }

        var active = { wrap: wrap, input: input, list: list };
        menu._active = active;
        render(active, showAll ? '' : input.value);
        menu.style.display = 'block';
        place(wrap);
    }

    document.querySelectorAll('.cb-wrap').forEach(function (wrap) {
        var input  = wrap.querySelector('input');
        var toggle = wrap.querySelector('.cb-toggle');
        if (!input || !toggle) return;

        toggle.addEventListener('click', function () {
            if (menu._active && menu._active.wrap === wrap) { closeMenu(); return; }
            openMenu(wrap, true);
            input.focus();
        });

        input.addEventListener('input', function () {
            var list = [];
            try { list = JSON.parse(wrap.getAttribute('data-list') || '[]'); } catch (e) {}
            if (!list.length) return;
            openMenu(wrap, false);
        });
    });

    // Close when the form body scrolls (menu is position:fixed).
    var body = document.querySelector('.ap-body');
    if (body) body.addEventListener('scroll', closeMenu);
})();
</script>

<script>
(function () {
    var hh   = document.getElementById('household_id');
    var av   = document.getElementById('confirmed-avatar');
    var card = document.getElementById('confirmed-head-card');
    if (!hh || !av || !card || !hh.value || card.style.display !== 'flex') return;

    fetch('/backend/residents/api.php?action=household_preview&id=' + encodeURIComponent(hh.value))
        .then(function (r) { return r.json(); })
        .then(function (rows) {
            var head = (rows || []).find(function (r) { return r.relationship === 'Household Head'; });
            var img  = av.querySelector('img');
            if (!head || !head.voter_picture || !img) return;
            img.src = '/backend/residents/img_proxy.php?f=' + encodeURIComponent(head.voter_picture);
        })
        .catch(function () {});
})();
</script>

<!-- ══ Auto-set GENDER from RELATIONSHIP ══ -->
<script>
(function () {
    'use strict';

    var relSel = document.getElementById('relationship');
    var sexSel = document.querySelector('select[name="sex"]');
    if (!relSel || !sexSel) return;

    var IS_EDITING = <?= $editing ? 'true' : 'false' ?>;
    // Sex of the head already linked on page load (blank if none)
    window.__headSex = <?= json_encode(strtoupper($linkedHead['sex'] ?? '')) ?>;

    var MALE   = ['SON','FATHER','FATHERINLAW','SONINLAW','BROTHER','GRANDFATHER','NEPHEW','UNCLE'];
    var FEMALE = ['DAUGHTER','MOTHER','MOTHERINLAW','DAUGHTERINLAW','SISTER','GRANDMOTHER','NIECE','AUNT'];

    function setSex(target) {
        for (var i = 0; i < sexSel.options.length; i++) {
            if (sexSel.options[i].value.toUpperCase() === target) {
                sexSel.selectedIndex = i;
                sexSel.dispatchEvent(new Event('change', { bubbles: true }));
                return;
            }
        }
    }

    function applyGender() {
        var key = relSel.value.toUpperCase().replace(/[^A-Z]/g, '');
        if (!key) return;

        if (key === 'SPOUSE') {
            // Opposite of the household head
            if (window.__headSex === 'MALE')   setSex('FEMALE');
            if (window.__headSex === 'FEMALE') setSex('MALE');
            return;
        }
        if (MALE.indexOf(key)   !== -1) setSex('MALE');
        if (FEMALE.indexOf(key) !== -1) setSex('FEMALE');
    }

    relSel.addEventListener('change', applyGender);
    window.applyGenderFromRelationship = applyGender;

    // Run once on open for NEW records only (never overwrite a saved record)
    if (!IS_EDITING) applyGender();
})();
</script>