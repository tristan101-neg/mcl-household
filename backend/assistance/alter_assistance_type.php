<?php
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../includes/config.php';
$db = getDB();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true)) {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized.']);
    exit;
}

$action = $_POST['action'] ?? '';

try {
    if ($action === 'add') {
        $typeName = trim($_POST['type_name'] ?? '');
        if ($typeName === '') {
            echo json_encode(['status' => 'error', 'message' => 'Type name is required.']);
            exit;
        }

        $stmt = $db->prepare("INSERT INTO assistance_types (type_name) VALUES (?)");
        $stmt->execute([$typeName]);

        echo json_encode(['status' => 'success', 'id' => (int)$db->lastInsertId()]);
        exit;
    }

    if ($action === 'edit') {
        $id       = intval($_POST['id'] ?? 0);
        $typeName = trim($_POST['type_name'] ?? '');

        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']);
            exit;
        }
        if ($typeName === '') {
            echo json_encode(['status' => 'error', 'message' => 'Type name is required.']);
            exit;
        }

        $stmt = $db->prepare("UPDATE assistance_types SET type_name = ? WHERE id = ?");
        $stmt->execute([$typeName, $id]);

        echo json_encode(['status' => 'success']);
        exit;
    }

    if ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']);
            exit;
        }

        $stmt = $db->prepare("DELETE FROM assistance_types WHERE id = ?");
        $stmt->execute([$id]);

        echo json_encode(['status' => 'success']);
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Unknown action.']);
} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}