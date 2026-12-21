<?php
session_start();
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

header('Content-Type: application/json');

$canEdit = in_array($_SESSION['role'] ?? '', ['encoder', 'admin']);
if (!$canEdit) {
    echo json_encode(['success' => false, 'message' => 'Not authorized.']);
    exit;
}

$id     = isset($_POST['id']) ? (int)$_POST['id'] : 0;
$resId  = trim($_POST['res_id'] ?? '');
$idType = trim($_POST['id_type'] ?? '');

// Empty values are allowed (they clear the ID when editing).
if (!$id) {
    echo json_encode(['success' => false, 'message' => 'Missing or invalid parameters.']);
    exit;
}

$db = getDB();

/* ── Logged-in user, confirmed against the users table ── */
$uStmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
$uStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
$logUserId = (int)$uStmt->fetchColumn();
if (!$logUserId) {
    echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
    exit;
}
$audit = new AuditLogger($db, $logUserId);

/* ── Person must exist (also fetch OLD values for the log) ── */
$stmt = $db->prepare("SELECT id, res_id, id_type FROM persons WHERE id = ?");
$stmt->execute([$id]);
$oldRow = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$oldRow) {
    echo json_encode(['success' => false, 'message' => 'Person not found.']);
    exit;
}

/* ── Update ── */
$stmt = $db->prepare("UPDATE persons SET res_id = ?, id_type = ? WHERE id = ?");
$stmt->execute([$resId, $idType, $id]);

/* ── AUDIT LOG: pick the accurate action ── */
$oldRes  = trim((string)($oldRow['res_id']  ?? ''));
$oldType = trim((string)($oldRow['id_type'] ?? ''));

$hadId = ($oldRes !== '' || $oldType !== '');   // had an ID before
$hasId = ($resId  !== '' || $idType  !== '');   // has an ID now

try {
    $action     = null;   // INSERT | UPDATE | DELETE
    $logResId   = null;   // value stored in audit_logs.res_id
    $logIdType  = null;   // value stored in audit_logs.id_type

    if (!$hadId && $hasId) {
        // New data added where nothing existed -> INSERT
        $audit->logInsert('persons', $id, [
            'res_id'  => $resId,
            'id_type' => $idType,
        ]);
        $action    = 'INSERT';
        $logResId  = $resId;
        $logIdType = $idType;

    } elseif ($hadId && !$hasId) {
        // ID fully cleared -> DELETE (log the ID that was removed)
        $audit->logDelete('persons', $id, [
            'res_id'  => $oldRes,
            'id_type' => $oldType,
        ]);
        $action    = 'DELETE';
        $logResId  = $oldRes;
        $logIdType = $oldType;

    } elseif ($hadId && $hasId) {
        // Existing ID changed -> UPDATE (only the fields that changed)
        $newVals = ['res_id' => $resId, 'id_type' => $idType];
        $oldLog  = [];
        $newLog  = [];
        foreach ($newVals as $field => $value) {
            $before = trim((string)($oldRow[$field] ?? ''));
            if ($before !== (string)$value) {
                $oldLog[$field] = $before;
                $newLog[$field] = $value;
            }
        }
        if ($newLog) {
            $audit->logUpdate('persons', $id, $oldLog, $newLog);
            $action    = 'UPDATE';
            $logResId  = $resId;     // current values after the change
            $logIdType = $idType;
        }
    }
    // Both empty before and after: nothing to log.

    /* ── Stamp res_id / id_type onto the audit row just written ── */
    if ($action !== null) {
        $aStmt = $db->prepare("
            UPDATE audit_logs
            SET res_id = ?, id_type = ?
            WHERE user_id = ?
              AND action = ?
              AND table_name = 'persons'
              AND record_id = ?
            ORDER BY id DESC
            LIMIT 1
        ");
        $aStmt->execute([
            $logResId  !== '' ? $logResId  : null,
            $logIdType !== '' ? $logIdType : null,
            $logUserId,
            $action,
            $id,
        ]);
    }
} catch (Throwable $e) {
    error_log('Audit log failed: ' . $e->getMessage());
}

echo json_encode(['success' => true, 'res_id' => $resId, 'id_type' => $idType]);