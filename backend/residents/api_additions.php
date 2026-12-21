<?php

require_once __DIR__ . '/../../includes/config.php';
$action = $_GET['action'] ?? $_POST['action'] ?? '';
header('Content-Type: application/json');
/**
 * ════════════════════════════════════════════════════════════════════════
 *  ADD THESE TWO ACTION BLOCKS INTO YOUR EXISTING api.php
 *  Place them alongside your other `if ($action === '...') { }` blocks.
 * ════════════════════════════════════════════════════════════════════════
 */

// ── Assuming you already have something like this at the top: ────────────
// require_once __DIR__ . '/config.php';
// $action = $_GET['action'] ?? $_POST['action'] ?? '';
// header('Content-Type: application/json');

// ════════════════════════════════════════════════════════════════════════
// ACTION: check_household_heads
// Returns all Family Heads in a household so the UI can warn about dupes.
// GET  api.php?action=check_household_heads&household_id=123
// ════════════════════════════════════════════════════════════════════════
if ($action === 'check_household_heads') {
    $householdId = intval($_GET['household_id'] ?? 0);
    if (!$householdId) {
        echo json_encode(['ok' => false, 'msg' => 'Missing household_id']);
        exit;
    }
    $db   = getDB();
    $stmt = $db->prepare("
        SELECT id, first_name, last_name, middle_name, name_ext, relationship
        FROM persons
        WHERE household_id = ? AND relationship = 'Family Head'
        ORDER BY id ASC
    ");
    $stmt->execute([$householdId]);
    $heads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'heads' => $heads, 'count' => count($heads)]);
    exit;
}

// ════════════════════════════════════════════════════════════════════════
// ACTION: split_household
// Manually trigger a household split — moves a specific member into their
// own new household. Useful for admin-level corrections.
//
// POST api.php
//   action        = split_household
//   person_id     = ID of the person to move out
//   household_id  = their current household
//   new_province  = address for the new household
//   new_city      = city/municipality
//   new_barangay  = barangay
// ════════════════════════════════════════════════════════════════════════
if ($action === 'split_household') {
    $personId    = intval($_POST['person_id']    ?? 0);
    $householdId = intval($_POST['household_id'] ?? 0);
    $province    = strtoupper(trim($_POST['new_province']  ?? ''));
    $city        = strtoupper(trim($_POST['new_city']      ?? ''));
    $barangay    = strtoupper(trim($_POST['new_barangay']  ?? ''));

    if (!$personId || !$householdId) {
        echo json_encode(['ok' => false, 'msg' => 'Missing person_id or household_id.']);
        exit;
    }

    $db = getDB();
    try {
        $db->beginTransaction();

        // Verify person exists in the given household
        $pStmt = $db->prepare("SELECT * FROM persons WHERE id = ? AND household_id = ?");
        $pStmt->execute([$personId, $householdId]);
        $person = $pStmt->fetch();
        if (!$person) {
            throw new Exception('Person not found in the specified household.');
        }

        // Use their existing address if no new address provided
        if (!$province) $province = $person['province'];
        if (!$city)     $city     = $person['city_municipality'];
        if (!$barangay) $barangay = $person['barangay'];

        // Create new household for the split-off person
        $db->prepare("
            INSERT INTO households (province, city_municipality, barangay)
            VALUES (?, ?, ?)
        ")->execute([$province, $city, $barangay]);
        $newHHId = (int)$db->lastInsertId();

        // Move person to new household; if they're not already a Family Head, promote them
        $newRelationship = ($person['relationship'] === 'Family Head') ? 'Family Head' : $person['relationship'];
        $db->prepare("
            UPDATE persons
            SET household_id = ?, province = ?, city_municipality = ?, barangay = ?
            WHERE id = ?
        ")->execute([$newHHId, $province, $city, $barangay, $personId]);

        $db->commit();

        $fullName = trim($person['first_name'] . ' ' . $person['last_name']);
        echo json_encode([
            'ok'         => true,
            'msg'        => htmlspecialchars($fullName) . ' has been moved to a new household (#' . $newHHId . ').',
            'new_hh_id'  => $newHHId,
            'old_hh_id'  => $householdId,
            'person_id'  => $personId,
        ]);

    } catch (Throwable $e) {
        $db->rollBack();
        echo json_encode(['ok' => false, 'msg' => 'Error: ' . $e->getMessage()]);
    }
    exit;
}

// ════════════════════════════════════════════════════════════════════════
// ACTION: scan_duplicate_heads
// Scans ALL households for duplicate Family Heads and returns a report.
// Useful for a background admin check or a cron job.
//
// GET  api.php?action=scan_duplicate_heads
// ════════════════════════════════════════════════════════════════════════
if ($action === 'scan_duplicate_heads') {
    $db = getDB();
    $stmt = $db->query("
        SELECT
            household_id,
            COUNT(*) AS head_count,
            GROUP_CONCAT(CONCAT(first_name, ' ', last_name) ORDER BY id SEPARATOR ' | ') AS head_names
        FROM persons
        WHERE relationship = 'Family Head'
        GROUP BY household_id
        HAVING COUNT(*) > 1
        ORDER BY household_id ASC
    ");
    $duplicates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode([
        'ok'         => true,
        'count'      => count($duplicates),
        'duplicates' => $duplicates,
    ]);
    exit;
}