<?php

define('APP_ENTRY', true);

require __DIR__ . '/config.php';



$method   = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$resource = $_GET['resource'] ?? '';
$action   = $_GET['action'] ?? '';
$input    = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

function out($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function nullableDate($v)
{
    $v = trim((string)($v ?? ''));
    return $v === '' ? null : $v;
}

// ---------------------------------------------------------------
// Receipt photo upload helpers (used by the expenses add/edit actions).
// The frontend sends the picked file as a base64 data URL in JSON
// (everything else in this API is already JSON-only, so this avoids
// needing a separate multipart/form-data endpoint).
// ---------------------------------------------------------------

// Checks whether a column exists on a table, so receipt storage degrades
// gracefully (like the users.failed_attempts columns in auth.php) if the
// `receipt_path` migration hasn't been run yet, instead of fataling.
function columnExists($pdo, $table, $column)
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1"
        );
        $stmt->execute([$table, $column]);
        $cache[$key] = (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

// Checks whether a table exists, so audit logging degrades gracefully (like
// receipt_path above) if the activity_log migration hasn't been run yet.
function tableExists($pdo, $table)
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1"
        );
        $stmt->execute([$table]);
        $cache[$table] = (bool)$stmt->fetchColumn();
    } catch (PDOException $e) {
        $cache[$table] = false;
    }
    return $cache[$table];
}

// Best-effort audit trail. Records who did what to which record, so a
// delete (or an edit that changes an amount) is answerable later instead of
// just vanishing. No-ops silently if the activity_log table hasn't been
// created yet -- run this migration to enable it:
//
//   CREATE TABLE activity_log (
//     id INT AUTO_INCREMENT PRIMARY KEY,
//     username VARCHAR(190) NULL,
//     action VARCHAR(20) NOT NULL,
//     resource VARCHAR(20) NOT NULL,
//     record_id INT NULL,
//     details TEXT NULL,
//     created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
//   );
//
// Never throws -- a logging failure must not take down the actual request.
function logActivity($pdo, $action, $resource, $recordId, $details = null)
{
    if (!tableExists($pdo, 'activity_log')) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO activity_log (username, action, resource, record_id, details) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $_SESSION['user'] ?? null,
            $action,
            $resource,
            $recordId,
            $details !== null ? json_encode($details) : null
        ]);
    } catch (Throwable $e) {
        error_log('Activity log write failed: ' . $e->getMessage());
    }
}

// Decodes a "data:<mime>;base64,<...>" string and writes it to
// /uploads/receipts (one level above /api). Returns the path relative to
// the site root (e.g. "uploads/receipts/receipt_....jpg") for storing in
// the DB and using directly as an <img src> / link href on the frontend.
function saveReceiptUpload($dataUrl)
{
    if (!is_string($dataUrl) || !preg_match('/^data:([\w\-\.\+\/]+);base64,(.+)$/s', $dataUrl, $m)) {
        throw new Exception('That does not look like a valid image or PDF file.');
    }

    $claimedMime = strtolower($m[1]);
    $allowedExt = [
        'image/jpeg'      => 'jpg',
        'image/jpg'       => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'image/gif'       => 'gif',
        'image/heic'      => 'heic',
        'application/pdf' => 'pdf',
    ];
    if (!isset($allowedExt[$claimedMime])) {
        throw new Exception('Unsupported file type. Please attach a JPG, PNG, WEBP, GIF, HEIC, or PDF.');
    }

    $binary = base64_decode($m[2], true);
    if ($binary === false || $binary === '') {
        throw new Exception('Could not read the uploaded file.');
    }

    $maxBytes = 8 * 1024 * 1024; // 8MB
    if (strlen($binary) > $maxBytes) {
        throw new Exception('That file is too large — please attach something under 8MB.');
    }

    // Don't just trust the client-declared MIME type in the data URL header --
    // it's attacker-controlled. Sniff the actual decoded bytes and, for raster
    // images, confirm they're genuinely parseable images too. HEIC containers
    // are frequently mis-sniffed as a generic type by libmagic, so that one
    // claimed type skips the sniff check rather than being hard-blocked.
    $mimeAliases = ['image/jpg' => 'image/jpeg'];
    $normalizeMime = function ($m) use ($mimeAliases) {
        $m = strtolower((string)$m);
        return $mimeAliases[$m] ?? $m;
    };

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $sniffedMime = finfo_buffer($finfo, $binary);
            finfo_close($finfo);
            if ($sniffedMime && $normalizeMime($claimedMime) !== 'image/heic'
                && $normalizeMime($sniffedMime) !== $normalizeMime($claimedMime)) {
                throw new Exception('The file content does not match its declared type. Please re-attach the file.');
            }
        }
    }

    if (in_array($claimedMime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'], true)) {
        if (@getimagesizefromstring($binary) === false) {
            throw new Exception('That does not look like a valid image file.');
        }
    }

    $dir = __DIR__ . '/../uploads/receipts';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new Exception('Could not create the uploads folder on the server. Check folder permissions.');
    }

    $filename = 'receipt_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $allowedExt[$claimedMime];
    $fullPath = $dir . '/' . $filename;

    if (file_put_contents($fullPath, $binary) === false) {
        throw new Exception('Could not save the file to disk. Check that the uploads folder is writable.');
    }

    return 'uploads/receipts/' . $filename;
}

// Best-effort cleanup of an old receipt file when it's replaced or removed.
// basename() guards against a stored path ever being used to escape the
// receipts folder.
function deleteReceiptFile($relativePath)
{
    if (!$relativePath) return;
    $full = __DIR__ . '/../uploads/receipts/' . basename($relativePath);
    if (is_file($full)) {
        @unlink($full);
    }
}

function paginate($pdo, $dataSql, $countSql, $params = [], $page = 1, $limit = 25)
{
    $page = max(1, (int)$page);
    $limit = min(250, max(1, (int)$limit));
    $offset = ($page - 1) * $limit;

    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalRecords = (int)$countStmt->fetchColumn();

    $pagedSql = $dataSql . " LIMIT " . (int)$limit . " OFFSET " . (int)$offset;
    $dataStmt = $pdo->prepare($pagedSql);
    $dataStmt->execute($params);
    $data = $dataStmt->fetchAll();

    return [
        'data'        => $data,
        'total'       => $totalRecords,
        'page'        => $page,
        'limit'       => $limit,
        'total_pages' => ceil($totalRecords / $limit)
    ];
}

function saveBillingTaxes($pdo, $billingId, $taxes)
{
    $pdo->prepare("DELETE FROM billing_taxes WHERE billing_id = ?")->execute([$billingId]);
    if (!is_array($taxes)) {
        return;
    }
    $stmt = $pdo->prepare("INSERT INTO billing_taxes (billing_id, tax_name, tax_pct) VALUES (?, ?, ?)");
    foreach ($taxes as $t) {
        $name = trim($t['name'] ?? '');
        $pct = (float)($t['pct'] ?? 0);
        if ($name === '' && $pct == 0.0) {
            continue;
        }
        $stmt->execute([$billingId, $name, $pct]);
    }
}

// Links exactly the given expense (item) ids to this billing, and unlinks
// anything currently on this billing that's no longer in the list — so the
// client picking which items a billing covers (from the Billing form, or via
// the "create billing for selected items" shortcut on the Expense page)
// always leaves the billing's linked-items set matching what was submitted.
// Only items belonging to $projectId can be linked, as a safety check.
function syncBillingItems($pdo, $billingId, $projectId, $itemIds)
{
    if (!is_array($itemIds)) {
        $itemIds = [];
    }
    $itemIds = array_values(array_unique(array_map('intval', $itemIds)));

    if ($itemIds) {
        $in = implode(',', array_fill(0, count($itemIds), '?'));
        $unlink = $pdo->prepare("UPDATE expenses SET billing_id = NULL WHERE billing_id = ? AND id NOT IN ($in)");
        $unlink->execute(array_merge([$billingId], $itemIds));

        $link = $pdo->prepare("UPDATE expenses SET billing_id = ? WHERE id IN ($in) AND project_id = ?");
        $link->execute(array_merge([$billingId], $itemIds, [$projectId]));
    } else {
        $pdo->prepare("UPDATE expenses SET billing_id = NULL WHERE billing_id = ?")->execute([$billingId]);
    }
}

function getContractAmount($pdo, $projectId)
{
    $stmt = $pdo->prepare("SELECT contract_amount FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (float)$v;
}

function totalBilledForProject($pdo, $projectId, $excludeBillingId = null)
{
    $sql = "SELECT COALESCE(SUM(net), 0) FROM billings WHERE project_id = ?";
    $params = [$projectId];
    if ($excludeBillingId) {
        $sql .= " AND id != ?";
        $params[] = $excludeBillingId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

function totalExpensesForProject($pdo, $projectId, $excludeExpenseId = null)
{
    $sql = "SELECT COALESCE(SUM(qty * unit_cost), 0) FROM expenses WHERE project_id = ?";
    $params = [$projectId];
    if ($excludeExpenseId) {
        $sql .= " AND id != ?";
        $params[] = $excludeExpenseId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

if ($resource !== 'auth' && empty($_SESSION['user'])) {
    out(['error' => 'Not signed in.'], 401);
}

if (in_array($action, ['add', 'edit', 'delete', 'set', 'login', 'logout'], true) && $method !== 'POST') {
    out(['error' => 'This action requires a POST request.'], 405);
}

try {
    switch ($resource) {

        case 'projects':
            if ($action === 'list') {
                if (isset($_GET['all']) && $_GET['all'] == '1') {
                    out($pdo->query("SELECT * FROM projects ORDER BY id DESC")->fetchAll());
                }
                $page = $_GET['page'] ?? 1;
                $limit = $_GET['limit'] ?? 25;
                out(paginate($pdo, "SELECT * FROM projects ORDER BY id DESC", "SELECT COUNT(*) FROM projects", [], $page, $limit));
            }

            if ($action === 'add') {
                $stmt = $pdo->prepare(
                    "INSERT INTO projects (project_code, title, location, contractor, contract_amount, target_margin_pct) VALUES (?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    trim($input['project_code'] ?? ''),
                    trim($input['title'] ?? ''),
                    trim($input['location'] ?? ''),
                    trim($input['contractor'] ?? ''),
                    (float)($input['contract_amount'] ?? 0),
                    (float)($input['target_margin_pct'] ?? 20)
                ]);
                $id = $pdo->lastInsertId();
                $row = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
                $row->execute([$id]);
                $projectRow = $row->fetch();
                logActivity($pdo, 'add', 'project', $id, ['title' => $projectRow['title'] ?? null]);
                out($projectRow);
            }

            if ($action === 'edit') {
                $id = (int)($input['id'] ?? 0);
                $stmt = $pdo->prepare(
                    "UPDATE projects SET project_code = ?, title = ?, location = ?, contractor = ?, contract_amount = ?, target_margin_pct = ? WHERE id = ?"
                );
                $stmt->execute([
                    trim($input['project_code'] ?? ''),
                    trim($input['title'] ?? ''),
                    trim($input['location'] ?? ''),
                    trim($input['contractor'] ?? ''),
                    (float)($input['contract_amount'] ?? 0),
                    (float)($input['target_margin_pct'] ?? 20),
                    $id
                ]);
                $row = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
                $row->execute([$id]);
                $projectRow = $row->fetch();
                logActivity($pdo, 'edit', 'project', $id, ['title' => $projectRow['title'] ?? null]);
                out($projectRow);
            }

            if ($action === 'delete') {
                $id = (int)($input['id'] ?? 0);
                $existingStmt = $pdo->prepare("SELECT title FROM projects WHERE id = ?");
                $existingStmt->execute([$id]);
                $existingTitle = $existingStmt->fetchColumn();
                $stmt = $pdo->prepare("DELETE FROM projects WHERE id = ?");
                $stmt->execute([$id]);
                logActivity($pdo, 'delete', 'project', $id, ['title' => $existingTitle !== false ? $existingTitle : null]);
                out(['ok' => true]);
            }
            break;

        case 'billings':
            if ($action === 'list') {
                $projectId = $_GET['project_id'] ?? null;
                if (isset($_GET['all']) && $_GET['all'] == '1') {
                    if ($projectId) {
                        $stmt = $pdo->prepare("SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id WHERE billings.project_id = ? ORDER BY billings.id DESC");
                        $stmt->execute([$projectId]);
                        out($stmt->fetchAll());
                    } else {
                        out($pdo->query("SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id ORDER BY billings.id DESC")->fetchAll());
                    }
                }
                $page = $_GET['page'] ?? 1;
                $limit = $_GET['limit'] ?? 25;
                
                if ($projectId) {
                    $dataSql = "SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id WHERE billings.project_id = ?";
                    $countSql = "SELECT COUNT(*) FROM billings WHERE project_id = ?";
                    out(paginate($pdo, $dataSql, $countSql, [$projectId], $page, $limit));
                } else {
                    $dataSql = "SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id";
                    $countSql = "SELECT COUNT(*) FROM billings";
                    out(paginate($pdo, $dataSql, $countSql, [], $page, $limit));
                }
            }

            if ($action === 'add') {
                $projectId = (int)($input['project_id'] ?? 0);
                $net = (float)($input['net'] ?? 0);
                $contractAmount = getContractAmount($pdo, $projectId);
                if ($contractAmount !== null && $contractAmount > 0) {
                    $already = totalBilledForProject($pdo, $projectId);
                    if ($already + $net > $contractAmount + 0.005) {
                        out(['error' => 'This billing would exceed the project\'s contract amount (' . number_format($contractAmount, 2) . '). Already billed: ' . number_format($already, 2) . '.'], 422);
                    }
                }

                $stmt = $pdo->prepare(
                    "INSERT INTO billings (project_id, billing_number, billing_date, accomplishment, gross, net, collection_date, scope_of_work, billing_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $projectId,
                    trim($input['billing_number'] ?? ''),
                    nullableDate($input['billing_date'] ?? null),
                    (float)($input['accomplishment'] ?? 0),
                    (float)($input['gross'] ?? ($input['net'] ?? 0)),
                    $net,
                    nullableDate($input['collection_date'] ?? null),
                    trim($input['scope_of_work'] ?? ''),
                    trim($input['billing_name'] ?? '')
                ]);
                $id = $pdo->lastInsertId();
                if (isset($input['taxes']) && is_array($input['taxes'])) {
                    saveBillingTaxes($pdo, $id, $input['taxes']);
                }
                if (isset($input['item_ids'])) {
                    syncBillingItems($pdo, $id, $projectId, $input['item_ids']);
                }
                $row = $pdo->prepare("SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id WHERE billings.id = ?");
                $row->execute([$id]);
                $billingRow = $row->fetch();
                logActivity($pdo, 'add', 'billing', $id, ['net' => $net, 'project_id' => $projectId]);
                out($billingRow);
            }

            if ($action === 'edit') {
                $id = (int)($input['id'] ?? 0);
                $net = (float)($input['net'] ?? 0);

                $existing = $pdo->prepare("SELECT project_id FROM billings WHERE id = ?");
                $existing->execute([$id]);
                $projectId = (int)$existing->fetchColumn();

                $contractAmount = getContractAmount($pdo, $projectId);
                if ($contractAmount !== null && $contractAmount > 0) {
                    $already = totalBilledForProject($pdo, $projectId, $id);
                    if ($already + $net > $contractAmount + 0.005) {
                        out(['error' => 'This billing would exceed the project\'s contract amount (' . number_format($contractAmount, 2) . '). Already billed (excluding this entry): ' . number_format($already, 2) . '.'], 422);
                    }
                }

                $stmt = $pdo->prepare(
                    "UPDATE billings SET billing_number = ?, billing_date = ?, accomplishment = ?, gross = ?, net = ?, collection_date = ?, scope_of_work = ?, billing_name = ? WHERE id = ?"
                );
                $stmt->execute([
                    trim($input['billing_number'] ?? ''),
                    nullableDate($input['billing_date'] ?? null),
                    (float)($input['accomplishment'] ?? 0),
                    (float)($input['gross'] ?? ($input['net'] ?? 0)),
                    $net,
                    nullableDate($input['collection_date'] ?? null),
                    trim($input['scope_of_work'] ?? ''),
                    trim($input['billing_name'] ?? ''),
                    $id
                ]);
                if (isset($input['taxes']) && is_array($input['taxes'])) {
                    saveBillingTaxes($pdo, $id, $input['taxes']);
                }
                if (isset($input['item_ids'])) {
                    syncBillingItems($pdo, $id, $projectId, $input['item_ids']);
                }
                $row = $pdo->prepare("SELECT billings.*, projects.title as project_title FROM billings LEFT JOIN projects ON billings.project_id = projects.id WHERE billings.id = ?");
                $row->execute([$id]);
                $billingRow = $row->fetch();
                logActivity($pdo, 'edit', 'billing', $id, ['net' => $net, 'project_id' => $projectId]);
                out($billingRow);
            }

            if ($action === 'delete') {
                $id = (int)($input['id'] ?? 0);
                $beforeStmt = $pdo->prepare("SELECT project_id, net, billing_number FROM billings WHERE id = ?");
                $beforeStmt->execute([$id]);
                $before = $beforeStmt->fetch();

                $pdo->beginTransaction();
                try {
                    // Expenses belong to the project, not the billing — a billing is
                    // just an optional link added whenever the client is ready to be
                    // billed. So deleting a billing must not delete its expenses;
                    // just unlink them (they stay under the project, still counted
                    // toward its contract-amount / margin totals).
                    $unlinkExp = $pdo->prepare("UPDATE expenses SET billing_id = NULL WHERE billing_id = ?");
                    $unlinkExp->execute([$id]);

                    $stmt = $pdo->prepare("DELETE FROM billings WHERE id = ?");
                    $stmt->execute([$id]);

                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }
                logActivity($pdo, 'delete', 'billing', $id, $before ?: null);
                out(['ok' => true]);
            }
            break;

        case 'expenses':
            if ($action === 'list') {
                if (isset($_GET['all']) && $_GET['all'] == '1') {
                    out($pdo->query("SELECT expenses.*, billings.scope_of_work FROM expenses LEFT JOIN billings ON expenses.billing_id = billings.id ORDER BY expenses.id DESC")->fetchAll());
                }
                $page = $_GET['page'] ?? 1;
                $limit = $_GET['limit'] ?? 25;
                $dataSql = "SELECT expenses.*, billings.scope_of_work FROM expenses LEFT JOIN billings ON expenses.billing_id = billings.id ORDER BY expenses.id DESC";
                $countSql = "SELECT COUNT(*) FROM expenses";
                out(paginate($pdo, $dataSql, $countSql, [], $page, $limit));
            }

            if ($action === 'add') {
                $billingId = (isset($input['billing_id']) && $input['billing_id'] !== '' && $input['billing_id'] !== null)
                    ? (int)$input['billing_id']
                    : null;

                $projectId = (int)($input['project_id'] ?? 0);
                $expenseDate = nullableDate($input['expense_date'] ?? null);
                $items = (isset($input['items']) && is_array($input['items'])) ? $input['items'] : [$input];

                $newItemsTotal = 0.0;
                foreach ($items as $item) {
                    $newItemsTotal += (float)($item['qty'] ?? 0) * (float)($item['unit_cost'] ?? 0);
                }

                $projStmt = $pdo->prepare("SELECT title, contract_amount, target_margin_pct FROM projects WHERE id = ?");
                $projStmt->execute([$projectId]);
                $project = $projStmt->fetch(PDO::FETCH_ASSOC);

                $contractAmount = $project ? (float)$project['contract_amount'] : 0;
                $targetMarginPct = $project ? (float)$project['target_margin_pct'] : 20;

                if ($contractAmount !== null && $contractAmount > 0) {
                    $already = totalExpensesForProject($pdo, $projectId);
                    if ($already + $newItemsTotal > $contractAmount + 0.005) {
                        out(['error' => 'These expenses would exceed the project\'s contract amount (' . number_format($contractAmount, 2) . '). Already spent: ' . number_format($already, 2) . '.'], 422);
                    }

                }

                // Receipt photo (optional) — sent as a base64 data URL. Saved to disk
                // before the DB transaction so we never insert a row pointing at a file
                // that failed to write.
                $hasReceiptCol = columnExists($pdo, 'expenses', 'receipt_path');
                $receiptPath = null;
                if (!empty($input['receipt'])) {
                    if (!$hasReceiptCol) {
                        out(['error' => "Can't save a receipt yet — the database is missing the 'receipt_path' column. Run: ALTER TABLE expenses ADD COLUMN receipt_path VARCHAR(255) NULL; then try again."], 422);
                    }
                    try {
                        $receiptPath = saveReceiptUpload($input['receipt']);
                    } catch (Exception $e) {
                        out(['error' => 'Could not save the receipt: ' . $e->getMessage()], 422);
                    }
                }

                if ($hasReceiptCol) {
                    $stmt = $pdo->prepare(
                        "INSERT INTO expenses (project_id, billing_id, expense_date, description, unit, qty, unit_cost, remarks, receipt_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                } else {
                    $stmt = $pdo->prepare(
                        "INSERT INTO expenses (project_id, billing_id, expense_date, description, unit, qty, unit_cost, remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                }
                $insertedIds = [];
                $pdo->beginTransaction();

                foreach ($items as $item) {
                    $desc = trim($item['description'] ?? '');
                    $unit = trim($item['unit'] ?? '');
                    $qty = (float)($item['qty'] ?? 0);
                    $unitCost = (float)($item['unit_cost'] ?? 0);
                    $remarks = trim($item['remarks'] ?? '');

                    if ($desc === '' && $unit === '' && $qty === 0.0 && $unitCost === 0.0 && $remarks === '') {
                        continue;
                    }

                    $params = [$projectId, $billingId, $expenseDate, $desc, $unit, $qty, $unitCost, $remarks];
                    if ($hasReceiptCol) $params[] = $receiptPath;
                    $stmt->execute($params);
                    $insertedIds[] = $pdo->lastInsertId();
                }
                $pdo->commit();

                if (empty($insertedIds) && $receiptPath) {
                    // Nothing got saved after all (e.g. blank item) — don't leave an
                    // orphaned receipt file on disk.
                    deleteReceiptFile($receiptPath);
                }

                if (empty($insertedIds)) {
                    out(['error' => 'No valid expense items provided.'], 400);
                }

                $inClause = implode(',', array_fill(0, count($insertedIds), '?'));
                $rowsStmt = $pdo->prepare(
                    "SELECT expenses.*, billings.scope_of_work FROM expenses LEFT JOIN billings ON expenses.billing_id = billings.id WHERE expenses.id IN ($inClause)"
                );
                $rowsStmt->execute($insertedIds);
                $rawRows = $rowsStmt->fetchAll();

                $rowsById = [];
                foreach ($rawRows as $row) { $rowsById[$row['id']] = $row; }
                $insertedRows = array_values(array_map(fn($id) => $rowsById[$id], $insertedIds));

                logActivity($pdo, 'add', 'expense', count($insertedIds) === 1 ? $insertedIds[0] : null, [
                    'ids' => $insertedIds,
                    'project_id' => $projectId,
                    'total' => $newItemsTotal
                ]);

                out(isset($input['items']) ? $insertedRows : $insertedRows[0]);
            }

            if ($action === 'edit') {
                $id = (int)($input['id'] ?? 0);
                // Billing is now assigned via the billing form's item picker / the
                // "create billing for selected items" shortcut, not from this edit
                // form — so if the client didn't send billing_id at all, leave
                // whatever's already on the row alone instead of wiping it to NULL.
                if (array_key_exists('billing_id', $input)) {
                    $billingId = ($input['billing_id'] !== '' && $input['billing_id'] !== null)
                        ? (int)$input['billing_id']
                        : null;
                } else {
                    $curBill = $pdo->prepare("SELECT billing_id FROM expenses WHERE id = ?");
                    $curBill->execute([$id]);
                    $existingBillingId = $curBill->fetchColumn();
                    $billingId = ($existingBillingId === false || $existingBillingId === null || $existingBillingId === '')
                        ? null
                        : (int)$existingBillingId;
                }

                $projectId = (int)($input['project_id'] ?? 0);
                $qty = (float)($input['qty'] ?? 0);
                $unitCost = (float)($input['unit_cost'] ?? 0);
                $thisAmount = $qty * $unitCost;

                $contractAmount = getContractAmount($pdo, $projectId);
                if ($contractAmount !== null && $contractAmount > 0) {
                    $already = totalExpensesForProject($pdo, $projectId, $id);
                    if ($already + $thisAmount > $contractAmount + 0.005) {
                        out(['error' => 'This expense would exceed the project\'s contract amount (' . number_format($contractAmount, 2) . '). Already spent (excluding this entry): ' . number_format($already, 2) . '.'], 422);
                    }
                }

                // Receipt photo: a new file replaces the old one, `remove_receipt`
                // clears it, and leaving both unset keeps whatever is already saved.
                $hasReceiptCol = columnExists($pdo, 'expenses', 'receipt_path');
                $oldReceiptPath = null;
                if ($hasReceiptCol) {
                    $curStmt = $pdo->prepare("SELECT receipt_path FROM expenses WHERE id = ?");
                    $curStmt->execute([$id]);
                    $oldReceiptPath = $curStmt->fetchColumn() ?: null;
                }

                $newReceiptPath = $oldReceiptPath;
                $receiptChanged = false;

                if (!empty($input['receipt'])) {
                    if (!$hasReceiptCol) {
                        out(['error' => "Can't save a receipt yet — the database is missing the 'receipt_path' column. Run: ALTER TABLE expenses ADD COLUMN receipt_path VARCHAR(255) NULL; then try again."], 422);
                    }
                    try {
                        $newReceiptPath = saveReceiptUpload($input['receipt']);
                        $receiptChanged = true;
                    } catch (Exception $e) {
                        out(['error' => 'Could not save the receipt: ' . $e->getMessage()], 422);
                    }
                } elseif (!empty($input['remove_receipt'])) {
                    $newReceiptPath = null;
                    $receiptChanged = true;
                }

                if ($hasReceiptCol) {
                    $stmt = $pdo->prepare(
                        "UPDATE expenses SET project_id = ?, billing_id = ?, expense_date = ?, description = ?, unit = ?, qty = ?, unit_cost = ?, remarks = ?, receipt_path = ? WHERE id = ?"
                    );
                    $stmt->execute([
                        $projectId,
                        $billingId,
                        nullableDate($input['expense_date'] ?? null),
                        trim($input['description'] ?? ''),
                        trim($input['unit'] ?? ''),
                        $qty,
                        $unitCost,
                        trim($input['remarks'] ?? ''),
                        $newReceiptPath,
                        $id
                    ]);
                    if ($receiptChanged && $oldReceiptPath && $oldReceiptPath !== $newReceiptPath) {
                        deleteReceiptFile($oldReceiptPath);
                    }
                } else {
                    $stmt = $pdo->prepare(
                        "UPDATE expenses SET project_id = ?, billing_id = ?, expense_date = ?, description = ?, unit = ?, qty = ?, unit_cost = ?, remarks = ? WHERE id = ?"
                    );
                    $stmt->execute([
                        $projectId,
                        $billingId,
                        nullableDate($input['expense_date'] ?? null),
                        trim($input['description'] ?? ''),
                        trim($input['unit'] ?? ''),
                        $qty,
                        $unitCost,
                        trim($input['remarks'] ?? ''),
                        $id
                    ]);
                }

                $row = $pdo->prepare(
                    "SELECT expenses.*, billings.scope_of_work FROM expenses LEFT JOIN billings ON expenses.billing_id = billings.id WHERE expenses.id = ?"
                );
                $row->execute([$id]);
                $expenseRow = $row->fetch();
                logActivity($pdo, 'edit', 'expense', $id, ['project_id' => $projectId, 'amount' => $thisAmount]);
                out($expenseRow);
            }

            if ($action === 'delete') {
                $id = (int)($input['id'] ?? 0);
                $hasReceiptColForDelete = columnExists($pdo, 'expenses', 'receipt_path');
                $beforeCols = $hasReceiptColForDelete
                    ? "description, qty, unit_cost, project_id, receipt_path"
                    : "description, qty, unit_cost, project_id";
                $beforeStmt = $pdo->prepare("SELECT {$beforeCols} FROM expenses WHERE id = ?");
                $beforeStmt->execute([$id]);
                $before = $beforeStmt->fetch();
                if ($before && $hasReceiptColForDelete && !empty($before['receipt_path'])) {
                    deleteReceiptFile($before['receipt_path']);
                }
                $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
                $stmt->execute([$id]);
                if ($before) {
                    logActivity($pdo, 'delete', 'expense', $id, [
                        'description' => $before['description'],
                        'amount' => (float)$before['qty'] * (float)$before['unit_cost'],
                        'project_id' => $before['project_id']
                    ]);
                }
                out(['ok' => true]);
            }
            break;

        case 'activity':
            if ($action === 'list') {
                if (!tableExists($pdo, 'activity_log')) {
                    out(['data' => [], 'total' => 0, 'page' => 1, 'limit' => 25, 'total_pages' => 0, 'migration_needed' => true]);
                }
                $page = $_GET['page'] ?? 1;
                $limit = $_GET['limit'] ?? 25;
                out(paginate($pdo, "SELECT * FROM activity_log ORDER BY id DESC", "SELECT COUNT(*) FROM activity_log", [], $page, $limit));
            }
            break;

        case 'settings':
            if ($action === 'get') {
                $row = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch();
                out($row ?: ['id' => 1, 'min_margin_pct' => 25]);
            }

            if ($action === 'set') {
                $pct = (float)($input['min_margin_pct'] ?? 25);
                $stmt = $pdo->prepare(
                    "INSERT INTO settings (id, min_margin_pct) VALUES (1, ?) ON DUPLICATE KEY UPDATE min_margin_pct = VALUES(min_margin_pct)"
                );
                $stmt->execute([$pct]);
                out(['ok' => true]);
            }
            break;
    }

    out(['error' => 'Unknown resource or action.'], 400);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log("API DB error [{$resource}/{$action}]: " . $e->getMessage());
    out(['error' => 'Database error. Check the PHP error log for details.'], 500);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log("API error [{$resource}/{$action}]: " . $e->getMessage());
    out(['error' => 'Server error. Check the PHP error log for details.'], 500);
}