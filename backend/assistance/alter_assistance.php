<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

header('Content-Type: application/json');

// ── Guard ─────────────────────────────────────────────────────────────────────
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$db    = getDB();
$audit = new AuditLogger($db, $_SESSION['user_id']);
$action = trim($_POST['action'] ?? '');

try {
    switch ($action) {

        // ── ADD ───────────────────────────────────────────────────────────────
        case 'add':
            $name = trim($_POST['program_name'] ?? '');

            if ($name === '') {
                echo json_encode(['status' => 'error', 'message' => 'Assistance name cannot be empty.']);
                exit;
            }

            // Check duplicate
            $chk = $db->prepare("SELECT id FROM programs WHERE LOWER(program_name) = LOWER(?) LIMIT 1");
            $chk->execute([$name]);
            if ($chk->fetch()) {
                echo json_encode(['status' => 'error', 'message' => 'Assistance "' . $name . '" already exists.']);
                exit;
            }

            $stmt = $db->prepare("INSERT INTO programs (program_name) VALUES (?)");
            $stmt->execute([$name]);
            $newId = (int)$db->lastInsertId();

            $audit->logInsert('programs', $newId, [
                'program_name' => $name,
            ]);

            echo json_encode(['status' => 'success', 'id' => $newId]);
            break;

        // ── EDIT ──────────────────────────────────────────────────────────────
        case 'edit':
            $id      = (int)($_POST['id'] ?? 0);
            $newName = trim($_POST['program_name'] ?? '');

            if (!$id) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']);
                exit;
            }
            if ($newName === '') {
                echo json_encode(['status' => 'error', 'message' => 'Assistance name cannot be empty.']);
                exit;
            }

            // Fetch current value for audit diff
            $oldStmt = $db->prepare("SELECT program_name FROM programs WHERE id = ? LIMIT 1");
            $oldStmt->execute([$id]);
            $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);

            if (!$oldRow) {
                echo json_encode(['status' => 'error', 'message' => 'Record not found.']);
                exit;
            }

            // Check duplicate (excluding self)
            $chk = $db->prepare("SELECT id FROM programs WHERE LOWER(program_name) = LOWER(?) AND id != ? LIMIT 1");
            $chk->execute([$newName, $id]);
            if ($chk->fetch()) {
                echo json_encode(['status' => 'error', 'message' => 'Assistance "' . $newName . '" already exists.']);
                exit;
            }

            $stmt = $db->prepare("UPDATE programs SET program_name = ? WHERE id = ?");
            $stmt->execute([$newName, $id]);

            $audit->logUpdate('programs', $id,
                ['program_name' => $oldRow['program_name']],
                ['program_name' => $newName]
            );

            echo json_encode(['status' => 'success']);
            break;

        // ── DELETE ────────────────────────────────────────────────────────────
        case 'delete':
            $id = (int)($_POST['id'] ?? 0);

            if (!$id) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']);
                exit;
            }

            // Fetch before delete for audit trail
            $oldStmt = $db->prepare("SELECT program_name FROM programs WHERE id = ? LIMIT 1");
            $oldStmt->execute([$id]);
            $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);

            if (!$oldRow) {
                echo json_encode(['status' => 'error', 'message' => 'Record not found.']);
                exit;
            }

            $stmt = $db->prepare("DELETE FROM programs WHERE id = ?");
            $stmt->execute([$id]);

            $audit->logDelete('programs', $id, [
                'program_name' => $oldRow['program_name'],
            ]);

            echo json_encode(['status' => 'success']);
            break;

        // ── UNKNOWN ───────────────────────────────────────────────────────────
        default:
            echo json_encode(['status' => 'error', 'message' => 'Unknown action.']);
            break;
    }

} catch (PDOException $e) {
    echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
}