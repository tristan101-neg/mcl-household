<?php
session_start();
require_once __DIR__ . '/../../includes/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['message' => 'Session expired.']);
    exit;
}

$householdId = isset($_GET['household_id']) ? (int) $_GET['household_id'] : 0;
$excludeId   = isset($_GET['exclude']) ? (int) $_GET['exclude'] : 0;

if ($householdId <= 0) {
    echo json_encode([]);
    exit;
}

try {
    $db = getDB();

    $stmt = $db->prepare("
        SELECT id, first_name, last_name, middle_name, name_ext, relationship
        FROM persons
        WHERE household_id = ? AND id != ?
        ORDER BY
            CASE relationship WHEN 'Spouse' THEN 0 ELSE 1 END,
            last_name, first_name
    ");
    $stmt->execute([$householdId, $excludeId]);
    $members = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($members);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['message' => 'Server error: ' . $e->getMessage()]);
}