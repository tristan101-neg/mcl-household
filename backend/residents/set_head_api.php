<?php
// backend/residents/set_head_api.php
session_start();
require_once __DIR__ . '/../../includes/config.php';

header('Content-Type: application/json');

function out(bool $ok, string $msg, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'Invalid request.', 405);
if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'])) out(false, 'Not allowed.', 403);

$householdId = (int) ($_POST['household_id'] ?? 0);
$newHeadId   = (int) ($_POST['new_head_id'] ?? 0);
$oldRel      = trim($_POST['old_head_relationship'] ?? '');

if (!$householdId || !$newHeadId) out(false, 'Missing data.', 422);

try {
    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // New head must belong to this household
    $chk = $db->prepare("SELECT id FROM persons WHERE id = ? AND household_id = ?");
    $chk->execute([$newHeadId, $householdId]);
    if (!$chk->fetchColumn()) out(false, 'Member not in this household.', 422);

    // Current head(s) other than the new one
    $cur = $db->prepare("
        SELECT id FROM persons
        WHERE household_id = ? AND id <> ?
          AND LOWER(TRIM(relationship)) IN ('household head','family head')
    ");
    $cur->execute([$householdId, $newHeadId]);
    $oldHeads = $cur->fetchAll(PDO::FETCH_COLUMN);

    if ($oldHeads && $oldRel === '') out(false, 'Select the current head\'s new relationship.', 422);
    if (in_array(strtolower($oldRel), ['household head', 'family head'], true)) out(false, 'Invalid relationship.', 422);

    $db->beginTransaction();

    if ($oldHeads) {
        $up = $db->prepare("UPDATE persons SET relationship = ? WHERE id = ?");
        foreach ($oldHeads as $oid) $up->execute([$oldRel, $oid]);
    }

    $db->prepare("UPDATE persons SET relationship = 'Household Head' WHERE id = ?")
       ->execute([$newHeadId]);

    $db->commit();
    out(true, 'Household head updated.');
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('set_head_api: ' . $e->getMessage());
    out(false, 'Database error.', 500);
}