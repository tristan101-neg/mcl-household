<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../includes/config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$ids   = array_filter(array_map('intval', $input['ids'] ?? []));

if (empty($ids)) {
    echo json_encode(['success' => false, 'message' => 'No IDs provided']); exit;
}

try {
    $db  = getDB();
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("DELETE FROM audit_logs WHERE id IN ($ph)");
    $stmt->execute(array_values($ids));
    $deleted = $stmt->rowCount();

    // Check remaining row count
    $count = (int) $db->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn();
    if ($count === 0) {
        // Reset auto-increment to 1 when table is empty
        $db->exec("ALTER TABLE audit_logs AUTO_INCREMENT = 1");
    }

    echo json_encode(['success' => true, 'deleted' => $deleted]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}