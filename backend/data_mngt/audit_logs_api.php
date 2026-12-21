<?php
session_start();
require_once __DIR__ . '/../../includes/config.php';

header('Content-Type: application/json; charset=utf-8');

/* ── Admin only ──────────────────────────────────────────── */
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Admin access only.']);
    exit;
}

$db     = getDB();
$action = $_REQUEST['action'] ?? 'list';

/* ── Verify the logged-in admin's own password before delete ── */
function verifyAdminPassword(PDO $db, string $password): bool {
    if ($password === '') return false;
    $stmt = $db->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['user_id'] ?? 0]);
    $hash = $stmt->fetchColumn();
    return $hash && password_verify($password, $hash);
}

$validActions = ['INSERT', 'UPDATE', 'DELETE', 'LOGIN', 'LOGOUT', 'EXPORT'];
const UNKNOWN_DEVICE_LABEL = 'Unknown Device';

try {

switch ($action) {

    /* ── DEVICES (grouped counts for the device picker) ────── */
    case 'devices':
        $stmt = $db->query("
            SELECT
                COALESCE(NULLIF(device_name, ''), '" . UNKNOWN_DEVICE_LABEL . "') AS device_name,
                COUNT(*) AS row_count,
                MAX(created_at) AS last_seen
            FROM audit_logs
            GROUP BY COALESCE(NULLIF(device_name, ''), '" . UNKNOWN_DEVICE_LABEL . "')
            ORDER BY row_count DESC
        ");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        break;

    /* ── LIST (optionally filtered to one device) ───────────── */
    case 'list':
        $device = trim($_REQUEST['device'] ?? '');

        $sql = "
            SELECT
                al.*,
                CONCAT_WS(' ', u.first_name, u.last_name) AS user_name,
                u.username
            FROM audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
        ";
        $params = [];

        if ($device !== '') {
            if ($device === UNKNOWN_DEVICE_LABEL) {
                $sql .= " WHERE (al.device_name IS NULL OR al.device_name = '')";
            } else {
                $sql .= " WHERE al.device_name = ?";
                $params[] = $device;
            }
        }

        $sql .= " ORDER BY al.id DESC LIMIT 1000";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        break;

    /* ── UPDATE ───────────────────────────────────────────── */
    case 'update':
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid log ID.']);
            exit;
        }

        $action_val  = strtoupper(trim($_POST['action_val'] ?? ''));
        $table_name  = trim($_POST['table_name']  ?? '');
        $record_id   = trim($_POST['record_id']   ?? '');
        $old_values  = trim($_POST['old_values']  ?? '');
        $new_values  = trim($_POST['new_values']  ?? '');
        $ip_address  = trim($_POST['ip_address']  ?? '');
        $device_name = trim($_POST['device_name'] ?? '');

        if (!in_array($action_val, $validActions, true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid action value.']);
            exit;
        }
        if ($table_name === '') {
            echo json_encode(['success' => false, 'message' => 'Table name is required.']);
            exit;
        }
        foreach (['old_values' => $old_values, 'new_values' => $new_values] as $label => $val) {
            if ($val !== '') {
                json_decode($val);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $niceLabel = ucfirst(str_replace('_', ' ', $label));
                    echo json_encode(['success' => false, 'message' => "$niceLabel must be valid JSON or left empty."]);
                    exit;
                }
            }
        }

        $recordIdVal = ($record_id === '') ? null : (int)$record_id;

        $stmt = $db->prepare("
            UPDATE audit_logs
            SET action = ?, table_name = ?, record_id = ?, old_values = ?, new_values = ?,
                ip_address = ?, device_name = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $action_val,
            $table_name,
            $recordIdVal,
            $old_values  !== '' ? $old_values  : null,
            $new_values  !== '' ? $new_values  : null,
            $ip_address,
            $device_name !== '' ? $device_name : null,
            $id
        ]);

        echo json_encode(['success' => true, 'message' => 'Audit log updated.']);
        break;

    /* ── DELETE ───────────────────────────────────────────── */
    case 'delete':
        $id       = (int)($_POST['id'] ?? 0);
        $password = $_POST['admin_password'] ?? '';

        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid log ID.']);
            exit;
        }
        if (!verifyAdminPassword($db, $password)) {
            echo json_encode(['success' => false, 'message' => 'Invalid admin password.']);
            exit;
        }

        $stmt = $db->prepare("DELETE FROM audit_logs WHERE id = ?");
        $stmt->execute([$id]);

        echo json_encode(['success' => true, 'message' => 'Audit log deleted.']);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
}

} catch (Exception $e) {
    error_log('audit_logs_api.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error.']);
}