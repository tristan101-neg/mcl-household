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
        'message' => 'Only admin can delete residents.'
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
$id = isset($_POST['id']) ? (int) $_POST['id'] : 0;

$adminPassword = trim($_POST['admin_password'] ?? '');

$newHeadId = isset($_POST['new_head_id']) && $_POST['new_head_id'] !== ''
    ? (int) $_POST['new_head_id']
    : null;

if ($id <= 0) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid person ID.'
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

    /* ── CHECK PERSON EXISTS ─────────────────────── */
    $stmt = $db->prepare("
        SELECT *
        FROM persons
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$person) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Person not found.'
        ]);
        exit;
    }

    $isHead  = ($person['relationship'] ?? '') === 'Household Head';
    $newHead = null;

    /* ── IF DELETING A HOUSEHOLD HEAD, VALIDATE REPLACEMENT ──────── */
    if ($isHead) {
        $countStmt = $db->prepare("
            SELECT COUNT(*) FROM persons WHERE household_id = ? AND id != ?
        ");
        $countStmt->execute([$person['household_id'], $id]);
        $otherMembers = (int) $countStmt->fetchColumn();

        if ($otherMembers > 0 && !$newHeadId) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'This person is the Household Head. Please select a replacement before deleting.'
            ]);
            exit;
        }

        if ($newHeadId) {
            $newHeadStmt = $db->prepare("
                SELECT id, relationship FROM persons
                WHERE id = ? AND household_id = ?
                LIMIT 1
            ");
            $newHeadStmt->execute([$newHeadId, $person['household_id']]);
            $newHead = $newHeadStmt->fetch(PDO::FETCH_ASSOC);

            if (!$newHead) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'message' => 'Selected replacement is not a member of this household.'
                ]);
                exit;
            }
        }
    }

    $db->beginTransaction();

    /* ── PROMOTE REPLACEMENT (IF ANY) BEFORE DELETING ────────────── */
    if ($isHead && $newHeadId && $newHead) {
        $oldNewHeadValues = ['relationship' => $newHead['relationship']];

        $db->prepare("
            UPDATE persons SET relationship = 'Household Head' WHERE id = ?
        ")->execute([$newHeadId]);

        $audit->logUpdate('persons', $newHeadId,
            $oldNewHeadValues,
            ['relationship' => 'Household Head']
        );
    }

    /* ── DELETE PERSON ───────────────────────────── */
    $db->prepare("DELETE FROM persons WHERE id = ?")->execute([$id]);

    $audit->logDelete('persons', $id, $person);

    /* ── CHECK REMAINING HOUSEHOLD MEMBERS ───────── */
    $countStmt = $db->prepare("SELECT COUNT(*) FROM persons WHERE household_id = ?");
    $countStmt->execute([$person['household_id']]);
    $remaining = (int) $countStmt->fetchColumn();

    /* ── DELETE EMPTY HOUSEHOLD ──────────────────── */
    if ($remaining === 0) {
        $hhStmt = $db->prepare("SELECT * FROM households WHERE id = ? LIMIT 1");
        $hhStmt->execute([$person['household_id']]);
        $household = $hhStmt->fetch(PDO::FETCH_ASSOC);

        $db->prepare("DELETE FROM households WHERE id = ?")->execute([$person['household_id']]);

        if ($household) {
            $audit->logDelete('households', $person['household_id'], $household);
        }
    }

    $db->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Resident deleted successfully.',
        'empty_household' => ($remaining === 0)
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