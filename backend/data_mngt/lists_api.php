<?php
// backend/data_mngt/lists_api.php — JSON API for the "Lists" tab in account_management.php
ob_start();
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/lists.php';

function out(array $d, int $code = 200): void {
    ob_clean(); http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($d); exit;
}

// ── Guards: admin + POST + CSRF ──────────────────────────────────────────────
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') out(['ok' => false, 'msg' => 'Access denied.'], 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'msg' => 'POST only.'], 405);
if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) out(['ok' => false, 'msg' => 'Invalid CSRF token.'], 403);

$db = getDB();
ensureListTable($db);

function fetchList(PDO $db, string $key): array {
    $st = $db->prepare("SELECT id, value FROM list_options WHERE list_key = ? ORDER BY sort_order, id");
    $st->execute([$key]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function normValue(string $key, string $v): string {
    $v = trim(preg_replace('/\s+/u', ' ', $v));
    return LIST_META[$key]['upper'] ? mb_strtoupper($v, 'UTF-8') : $v;
}

$action = $_POST['action'] ?? '';
$key    = $_POST['list'] ?? '';
if (!isset(LIST_META[$key])) out(['ok' => false, 'msg' => 'Unknown list.']);

try {
    if ($action === 'add') {
        $v = normValue($key, $_POST['value'] ?? '');
        if ($v === '') out(['ok' => false, 'msg' => 'Value is empty.']);
        $max = $db->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM list_options WHERE list_key = ?");
        $max->execute([$key]);
        $db->prepare("INSERT INTO list_options (list_key, value, sort_order) VALUES (?,?,?)")
           ->execute([$key, $v, (int)$max->fetchColumn()]);

    } elseif ($action === 'rename' || $action === 'delete') {
        $id  = (int)($_POST['id'] ?? 0);
        $old = $db->prepare("SELECT value FROM list_options WHERE id = ? AND list_key = ?");
        $old->execute([$id, $key]);
        $oldVal = $old->fetchColumn();
        if ($oldVal === false) out(['ok' => false, 'msg' => 'Item not found.']);
        if (in_array($oldVal, LIST_PROTECTED[$key] ?? [], true)) out(['ok' => false, 'msg' => 'This value is required by the system and cannot be changed.']);

        if ($action === 'rename') {
            $v = normValue($key, $_POST['value'] ?? '');
            if ($v === '') out(['ok' => false, 'msg' => 'Value is empty.']);
            $db->prepare("UPDATE list_options SET value = ? WHERE id = ? AND list_key = ?")->execute([$v, $id, $key]);
        } else {
            $db->prepare("DELETE FROM list_options WHERE id = ? AND list_key = ?")->execute([$id, $key]);
        }

    } elseif ($action === 'reorder') {
        $ids = array_filter(array_map('intval', explode(',', $_POST['ids'] ?? '')));
        $up  = $db->prepare("UPDATE list_options SET sort_order = ? WHERE id = ? AND list_key = ?");
        foreach (array_values($ids) as $i => $id) $up->execute([$i + 1, $id, $key]);

    } elseif ($action === 'import_existing') {
        $col = LIST_META[$key]['import'] ?? null;
        if (!$col) out(['ok' => false, 'msg' => 'Import not available for this list.']);
        $rows = $db->query("SELECT DISTINCT TRIM(`$col`) FROM persons WHERE `$col` IS NOT NULL AND TRIM(`$col`) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        $max = $db->prepare("SELECT COALESCE(MAX(sort_order),0) FROM list_options WHERE list_key = ?");
        $max->execute([$key]);
        $n   = (int)$max->fetchColumn();
        $ins = $db->prepare("INSERT IGNORE INTO list_options (list_key, value, sort_order) VALUES (?,?,?)");
        foreach ($rows as $r) {
            $v = normValue($key, $r);
            if ($v !== '') $ins->execute([$key, $v, ++$n]);
        }

    } else {
        out(['ok' => false, 'msg' => 'Unknown action.']);
    }
    out(['ok' => true, 'items' => fetchList($db, $key)]);

} catch (PDOException $e) {
    $dup = ($e->errorInfo[1] ?? 0) == 1062;
    error_log('lists_api: ' . $e->getMessage());
    out(['ok' => false, 'msg' => $dup ? 'That value already exists.' : 'Database error.']);
}