<?php
session_start();
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

header('Content-Type: application/json');

/* ── ONLY ADMIN CAN DELETE ───────────────────────── */
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Only admin can delete households.'
    ]);
    exit;
}

/* ── CHECK LOGIN ─────────────────────────────────── */
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Session expired. Please login again.'
    ]);
    exit;
}

/* ── VALIDATE INPUT ──────────────────────────────── */
$householdId = isset($_POST['household_id']) ? (int) $_POST['household_id'] : 0;

$adminPassword = trim($_POST['admin_password'] ?? '');

if ($householdId <= 0) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid household ID.'
    ]);
    exit;
}

if ($adminPassword === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Admin password is required.'
    ]);
    exit;
}

$db = null;

try {

    $db = getDB();

    /* ── GET CURRENT ADMIN (from users table) ────── */
    $adminStmt = $db->prepare("
        SELECT id, username, password
        FROM users
        WHERE id = ?
        LIMIT 1
    ");
    $adminStmt->execute([(int) $_SESSION['user_id']]);
    $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Admin account not found.'
        ]);
        exit;
    }

    /* ── VERIFY PASSWORD (CASE-SENSITIVE) ────────── */
    if (!password_verify($adminPassword, $admin['password'])) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Incorrect admin password.'
        ]);
        exit;
    }

    // Audit logs use the verified users.id as user_id.
    $audit = new AuditLogger($db, (int) $admin['id']);

    /* ── CHECK HOUSEHOLD EXISTS ──────────────────── */
    $hhStmt = $db->prepare("SELECT * FROM households WHERE id = ? LIMIT 1");
    $hhStmt->execute([$householdId]);
    $household = $hhStmt->fetch(PDO::FETCH_ASSOC);

    if (!$household) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Household not found.'
        ]);
        exit;
    }

    /* ── GET ALL MEMBERS (for snapshot + audit) ──── */
    $membersStmt = $db->prepare("SELECT * FROM persons WHERE household_id = ?");
    $membersStmt->execute([$householdId]);
    $members = $membersStmt->fetchAll(PDO::FETCH_ASSOC);

    $db->beginTransaction();

    /* ── DELETE ALL PERSONS IN HOUSEHOLD ─────────── */
    $delPerson = $db->prepare("DELETE FROM persons WHERE id = ?");
    foreach ($members as $member) {
        $delPerson->execute([$member['id']]);
        $audit->logDelete('persons', $member['id'], $member);
    }

    /* ── DELETE THE HOUSEHOLD ────────────────────── */
    $db->prepare("DELETE FROM households WHERE id = ?")->execute([$householdId]);

    $audit->logDelete('households', $householdId, $household);

    $db->commit();

    echo json_encode([
        'success'       => true,
        'message'       => 'Household and all its members were deleted successfully.',
        'deleted_count' => count($members)
    ]);

} catch (Exception $e) {

    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server error: ' . $e->getMessage()
    ]);
}