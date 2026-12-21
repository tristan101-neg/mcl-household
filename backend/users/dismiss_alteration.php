<?php

// Persist a per-user dismissal of a single audit_log alert row, so it
// stays hidden for this user even after reload/re-login.

date_default_timezone_set('Asia/Manila');
session_start();
require_once __DIR__ . '/../../includes/config.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");

    $auditLogId = (int) ($_POST['id'] ?? 0);
    if ($auditLogId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Missing id']);
        exit;
    }

    // Confirm the logged-in account exists in the users table
    $uStmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $uStmt->execute([(int) $_SESSION['user_id']]);
    $myId = (int) $uStmt->fetchColumn();

    if (!$myId) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Not logged in']);
        exit;
    }

    // Only insert if this user hasn't already dismissed this alert
    $stmt = $db->prepare("
        INSERT INTO audit_log_dismissals (audit_log_id, user_id, dismissed_at)
        SELECT ?, ?, NOW() FROM DUAL
        WHERE NOT EXISTS (
            SELECT 1 FROM audit_log_dismissals
            WHERE audit_log_id = ? AND user_id = ?
        )
    ");
    $stmt->execute([$auditLogId, $myId, $auditLogId, $myId]);

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error']);
}