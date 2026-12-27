<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) session_start();

ob_start();   // ← ADD THIS

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';
$db  = getDB();
$pdo = $db;

$pdo->exec("SET time_zone = '+08:00'");

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'encoder'], true)) {
    header('Location: login.php'); exit;
}

// ── Date range filter ─────────────────────────────────────────────────────
$dateFrom = $_GET['date_from'] ?? date('Y-m-01');
$dateTo   = $_GET['date_to']   ?? date('Y-m-d');
$period   = $_GET['period']    ?? 'month'; // today, week, month, custom

if ($period === 'today') {
    $dateFrom = date('Y-m-d');
    $dateTo   = date('Y-m-d');
} elseif ($period === 'week') {
    $dateFrom = date('Y-m-d', strtotime('monday this week'));
    $dateTo   = date('Y-m-d');
} elseif ($period === 'month') {
    $dateFrom = date('Y-m-01');
    $dateTo   = date('Y-m-d');
}

// ── Users (one row per user; id comes from users table) ───────────────────
$userCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
$imgSel   = in_array('profile_image', $userCols, true) ? 'u.profile_image' : 'NULL';

$sessions = $pdo->query("
    SELECT u.id AS session_id, u.id AS user_id,
           CONCAT(u.first_name, ' ', u.last_name) AS device_name,
           u.first_name, u.last_name, u.username, u.role,
           $imgSel AS profile_image
    FROM users u
    ORDER BY u.last_name, u.first_name
")->fetchAll(PDO::FETCH_ASSOC);

// ── Audit stats per user ──
$auditStats = [];
$auditRows = $pdo->prepare("
    SELECT user_id,
        SUM(CASE WHEN DATE(created_at) BETWEEN ? AND ? AND action='INSERT' THEN 1 ELSE 0 END) AS period_inserts,
        SUM(CASE WHEN DATE(created_at) BETWEEN ? AND ? AND action='UPDATE' THEN 1 ELSE 0 END) AS period_updates,
        SUM(CASE WHEN DATE(created_at) BETWEEN ? AND ? AND action='DELETE' THEN 1 ELSE 0 END) AS period_deletes
    FROM audit_logs
    GROUP BY user_id
");
$auditRows->execute([$dateFrom,$dateTo,$dateFrom,$dateTo,$dateFrom,$dateTo]);
foreach ($auditRows->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $auditStats[$row['user_id']] = $row;
}

// ── Last login / last activity per user ──
$loginStats = [];
$llRows = $pdo->query("
    SELECT user_id,
           MAX(CASE WHEN action='LOGIN' THEN created_at END) AS last_login,
           MAX(created_at) AS last_activity
    FROM audit_logs GROUP BY user_id
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($llRows as $r) $loginStats[$r['user_id']] = $r;

// "Online" = any audit activity in the last 15 minutes
foreach ($sessions as &$s) {
    $la = $loginStats[$s['user_id']]['last_activity'] ?? null;
    $s['is_active'] = ($la && strtotime($la) >= time() - 900) ? 1 : 0;
}
unset($s);
$lifetimeTotals = [];

// ── Work logs schema + migrations (must run BEFORE any query on the table) ──
$pdo->exec("
    CREATE TABLE IF NOT EXISTS staff_work_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        date_start DATE NOT NULL,
        date_end DATE NOT NULL,
        task TEXT NOT NULL,
        status ENUM('done','in_progress','blocked') DEFAULT 'in_progress',
        timeline_color VARCHAR(7) NOT NULL DEFAULT '#fde047',
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
    )
");

$wlCount = (int) $pdo->query("SELECT COUNT(*) FROM staff_work_logs")->fetchColumn();
if ($wlCount === 0) $pdo->exec("ALTER TABLE staff_work_logs AUTO_INCREMENT = 1");

$wlCols = $pdo->query("SHOW COLUMNS FROM staff_work_logs")->fetchAll(PDO::FETCH_COLUMN);
if (in_array('session_id', $wlCols, true)) {
    if (!in_array('user_id', $wlCols, true)) {
        $pdo->exec("ALTER TABLE staff_work_logs ADD COLUMN user_id INT NULL");
    }
    $pdo->exec("UPDATE staff_work_logs SET user_id = created_by WHERE user_id IS NULL");
    $pdo->exec("ALTER TABLE staff_work_logs MODIFY user_id INT NOT NULL");
    $pdo->exec("ALTER TABLE staff_work_logs DROP COLUMN session_id");
}

$wlCols = $pdo->query("SHOW COLUMNS FROM staff_work_logs")->fetchAll(PDO::FETCH_COLUMN);
if (in_array('log_date', $wlCols, true) && !in_array('date_start', $wlCols, true)) {
    $pdo->exec("ALTER TABLE staff_work_logs ADD COLUMN date_start DATE NULL");
    $pdo->exec("ALTER TABLE staff_work_logs ADD COLUMN date_end DATE NULL");
    $pdo->exec("UPDATE staff_work_logs SET date_start = log_date, date_end = log_date WHERE date_start IS NULL");
    $pdo->exec("ALTER TABLE staff_work_logs MODIFY date_start DATE NOT NULL");
    $pdo->exec("ALTER TABLE staff_work_logs MODIFY date_end DATE NOT NULL");
    $pdo->exec("ALTER TABLE staff_work_logs DROP COLUMN log_date");
}

$wlCols = $pdo->query("SHOW COLUMNS FROM staff_work_logs")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('timeline_color', $wlCols, true)) {
    $pdo->exec("ALTER TABLE staff_work_logs ADD COLUMN timeline_color VARCHAR(7) NULL AFTER status");
    $palette = ['#fde047','#93c5fd','#86efac','#f9a8d4','#fdba74','#c4b5fd','#67e8f9','#fca5a5'];
    $rows = $pdo->query("SELECT id FROM staff_work_logs WHERE timeline_color IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    $upd = $pdo->prepare("UPDATE staff_work_logs SET timeline_color = ? WHERE id = ?");
    foreach ($rows as $rid) $upd->execute([$palette[array_rand($palette)], $rid]);
    $pdo->exec("ALTER TABLE staff_work_logs MODIFY timeline_color VARCHAR(7) NOT NULL DEFAULT '#fde047'");
}

// ── Work log data (grouped by users.id) ──
$workLogsByUser = [];
$wlAll = $pdo->prepare("
    SELECT w.*, u.first_name, u.last_name
    FROM staff_work_logs w
    JOIN users u ON u.id = w.user_id
    WHERE w.date_start <= ? AND w.date_end >= ?
    ORDER BY w.date_start DESC, w.id DESC
");
$wlAll->execute([$dateTo, $dateFrom]);
foreach ($wlAll->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $workLogsByUser[(int)$row['user_id']][] = $row;
}

// ── Auth helper ──
$currentUserId = (int)($_SESSION['user_id'] ?? 0);

function canAlterUserLogs(PDO $pdo, int $ownerUserId, string $deviceKey, int $currentUserId): bool {
    if ($currentUserId > 0 && $currentUserId === $ownerUserId) return true;
    $input = strtoupper(str_replace('-', '', trim($deviceKey)));
    if ($input === '') return false;
    try {
        $stmt = $pdo->prepare("SELECT device_key FROM users WHERE id = ? AND device_key IS NOT NULL");
        $stmt->execute([$ownerUserId]);
        $k = $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false; // no device_key column on users
    }
    return $k !== false && strtoupper(str_replace('-', '', (string)$k)) === $input;
}

function computeTimeline(string $dateStart, string $dateEnd, string $status): array {
    $start = new DateTime($dateStart);
    $end   = new DateTime($dateEnd);
    $today = new DateTime();

    if ($today < $start) {
        $elapsedPct = 0;
    } elseif ($today >= $end) {
        $elapsedPct = 100;
    } else {
        $totalDays   = max(1, $start->diff($end)->days);
        $elapsedDays = $start->diff($today)->days;
        $elapsedPct  = (int) round(($elapsedDays / $totalDays) * 100);
    }

    $isFinished = $status === 'done';
    if ($isFinished) {
        $content = 'Finished';
        $style   = 'background-color:#16a34a;';
    } elseif ($elapsedPct >= 100) {
        $content = 'Overdue';
        $style   = 'background-color:#dc2626;';
    } else {
        $content = $elapsedPct . '%';
        $style   = sprintf(
            'background: linear-gradient(to right, #eab308 0%%, #eab308 %d%%, #f1f5f9 %d%%);',
            $elapsedPct,
            $elapsedPct
        );
    }

    return [$elapsedPct, $content, $style];
}

function sessionInitials(string $deviceName): string {
    $deviceName = trim($deviceName);
    if ($deviceName === '') return '??';

    // "Main Office PC" -> "MO", "Encoder-1" -> "E1", "Tablet" -> "TA"
    $words = preg_split('/[\s\-_]+/', $deviceName, -1, PREG_SPLIT_NO_EMPTY);

    if (count($words) >= 2) {
        return strtoupper(substr($words[0], 0, 1) . substr($words[1], 0, 1));
    }
    return strtoupper(substr($deviceName, 0, 2));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['wl_action'])) {
    if (ob_get_level()) { ob_end_clean(); }   // ← ADD THIS: wipe any HTML header.php already printed
    header('Content-Type: application/json');

    // Turn any PHP warning/notice inside this AJAX branch into a catchable
    // exception, so a bug here always returns valid JSON with the real
    // error message instead of a raw PHP error dump that breaks r.json().
    set_error_handler(function ($severity, $message, $file, $line) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {

    $action = $_POST['wl_action'];

    if ($action === 'add') {
        $userId    = intval($_POST['user_id']);
        $dateStart = $_POST['date_start'] ?? date('Y-m-d');
        $dateEnd   = $_POST['date_end'] ?? $dateStart;
        $task      = trim($_POST['task'] ?? '');
        $deviceKey = trim($_POST['device_key'] ?? '');

        if ($dateEnd < $dateStart) { $tmp = $dateStart; $dateStart = $dateEnd; $dateEnd = $tmp; }

        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid user.']); exit;
        }

        if (!canAlterUserLogs($pdo, $userId, $deviceKey, $currentUserId)) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid device key.']); exit;
        }

        if ($task === '') {
            echo json_encode(['ok' => false, 'msg' => 'Task is required.']); exit;
        }

        $colorPalette = ['#fde047','#93c5fd','#86efac','#f9a8d4','#fdba74','#c4b5fd','#67e8f9','#fca5a5'];
        $pdo->prepare("
            INSERT INTO staff_work_logs
            (user_id, date_start, date_end, task, status, timeline_color, created_by)
            VALUES (?,?,?,?,'in_progress',?,?)
        ")->execute([$userId, $dateStart, $dateEnd, $task, $colorPalette[array_rand($colorPalette)], $currentUserId]);

        $newId = (int)$pdo->lastInsertId();

        $rangeLabel = (date('Y-m-d', strtotime($dateStart)) === date('Y-m-d', strtotime($dateEnd)))
            ? date('M j', strtotime($dateStart))
            : date('M j', strtotime($dateStart)) . ' – ' . date('M j', strtotime($dateEnd));

        [$elapsedPct, $tlContent, $tlStyle] = computeTimeline($dateStart, $dateEnd, 'in_progress');

        echo json_encode([
            'ok' => true,
            'log' => [
                'id' => $newId, 'user_id' => $userId, 'task' => $task, 'status' => 'in_progress',
                'date_start' => $dateStart, 'date_end' => $dateEnd, 'range_label' => $rangeLabel,
                'elapsed_pct' => $elapsedPct, 'tl_content' => $tlContent, 'tl_style' => $tlStyle,
            ]
        ]);
        exit;
    }

    if ($action === 'set_status') {
        $id        = intval($_POST['id']);
        $status    = $_POST['status'] ?? '';
        $deviceKey = trim($_POST['device_key'] ?? '');

        if (!in_array($status, ['done', 'in_progress', 'blocked'], true)) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid status.']); exit;
        }

        $stmt = $pdo->prepare("SELECT user_id FROM staff_work_logs WHERE id = ?");
        $stmt->execute([$id]);
        $ownerId = $stmt->fetchColumn();
        if ($ownerId === false) {
            echo json_encode(['ok' => false, 'msg' => 'Log not found.']); exit;
        }
        if (!canAlterUserLogs($pdo, (int)$ownerId, $deviceKey, $currentUserId)) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid device key.']); exit;
        }

        $pdo->prepare("UPDATE staff_work_logs SET status=?, updated_at=NOW() WHERE id=?")->execute([$status, $id]);
        echo json_encode(['ok' => true, 'status' => $status]);
        exit;
    }

    if ($action === 'delete') {
        $id        = intval($_POST['id']);
        $deviceKey = trim($_POST['device_key'] ?? '');

        $stmt = $pdo->prepare("SELECT user_id FROM staff_work_logs WHERE id = ?");
        $stmt->execute([$id]);
        $ownerId = $stmt->fetchColumn();
        if ($ownerId === false) {
            echo json_encode(['ok' => false, 'msg' => 'Log not found.']); exit;
        }
        if (!canAlterUserLogs($pdo, (int)$ownerId, $deviceKey, $currentUserId)) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid device key.']); exit;
        }

        $pdo->prepare("DELETE FROM staff_work_logs WHERE id = ?")->execute([$id]);

        $remaining = (int) $pdo->query("SELECT COUNT(*) FROM staff_work_logs")->fetchColumn();
        if ($remaining === 0) $pdo->exec("ALTER TABLE staff_work_logs AUTO_INCREMENT = 1");
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'edit') {
        $id        = intval($_POST['id']);
        $task      = trim($_POST['task'] ?? '');
        $dateStart = $_POST['date_start'] ?? date('Y-m-d');
        $dateEnd   = $_POST['date_end'] ?? $dateStart;
        $deviceKey = trim($_POST['device_key'] ?? '');

        if ($dateEnd < $dateStart) { $tmp = $dateStart; $dateStart = $dateEnd; $dateEnd = $tmp; }
        if ($task === '') {
            echo json_encode(['ok' => false, 'msg' => 'Task is required.']); exit;
        }

        $stmt = $pdo->prepare("SELECT user_id, status FROM staff_work_logs WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'Log not found.']); exit;
        }
        if (!canAlterUserLogs($pdo, (int)$row['user_id'], $deviceKey, $currentUserId)) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid device key.']); exit;
        }

        $pdo->prepare("UPDATE staff_work_logs SET task=?, date_start=?, date_end=?, updated_at=NOW() WHERE id=?")
            ->execute([$task, $dateStart, $dateEnd, $id]);

        $rangeLabel = (date('Y-m-d', strtotime($dateStart)) === date('Y-m-d', strtotime($dateEnd)))
            ? date('M j', strtotime($dateStart))
            : date('M j', strtotime($dateStart)) . ' – ' . date('M j', strtotime($dateEnd));

        [$elapsedPct, $tlContent, $tlStyle] = computeTimeline($dateStart, $dateEnd, $row['status']);

        echo json_encode([
            'ok' => true,
            'log' => [
                'id' => $id, 'task' => $task, 'date_start' => $dateStart, 'date_end' => $dateEnd,
                'range_label' => $rangeLabel, 'elapsed_pct' => $elapsedPct,
                'tl_content' => $tlContent, 'tl_style' => $tlStyle,
            ]
        ]);
        exit;
    }

    if ($action === 'get_logs') {
        $sessionId = intval($_POST['session_id']);
        $metric    = $_POST['metric'] ?? '';

        $metricMap = ['inserts' => 'INSERT', 'updates' => 'UPDATE', 'deletes' => 'DELETE'];
        if (!isset($metricMap[$metric])) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid metric.']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id AS user_id FROM users WHERE id = ?");
        $stmt->execute([$sessionId]);
        $sess = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sess) {
            echo json_encode(['ok' => false, 'msg' => 'User not found.']);
            exit;
        }

        $selectCols = 'action, table_name, record_id, res_id, id_type, old_values, new_values, ip_address, created_at';

        if (!function_exists('glPickId')) {
            function glPickId($col, array $data, string $key): string {
                $v = trim((string)($col ?? ''));
                return $v !== '' ? $v : trim((string)($data[$key] ?? ''));
            }
        }

        $logs = $pdo->prepare("
            SELECT $selectCols
            FROM audit_logs
            WHERE user_id = ? AND action = ?
            AND DATE(created_at) BETWEEN ? AND ?
            ORDER BY created_at DESC
            LIMIT 5000
        ");
        $logs->execute([$sess['user_id'], $metricMap[$metric], $dateFrom, $dateTo]);
        $logRows = $logs->fetchAll(PDO::FETCH_ASSOC);

        if ($metric !== 'updates') {
            // 1. Gather all potential person IDs first to fetch their data in a batch query
            $personIdsToFetch = [];
            $preParsedRows = [];

            foreach ($logRows as $r) {
                $payloadJson = !empty($r['new_values']) ? $r['new_values'] : ($r['old_values'] ?? '');
                $data = !empty($payloadJson) ? json_decode($payloadJson, true) : null;
                $data = is_array($data) ? $data : [];

                $detectedPersonId = null;

                // Direct link via table name or payload data fields
                if ($r['table_name'] === 'persons' && !empty($r['record_id'])) {
                    $detectedPersonId = (int)$r['record_id'];
                } elseif ($r['table_name'] === 'received_benefits' && !empty($data['person_id'])) {
                    $detectedPersonId = (int)$data['person_id'];
                } elseif (!empty($data['person_id'])) {
                    $detectedPersonId = (int)$data['person_id'];
                }

                if ($detectedPersonId) {
                    $personIdsToFetch[] = $detectedPersonId;
                }

                // Keep track of the row and its extracted payload array for step 3
                $preParsedRows[] = [
                    'raw' => $r,
                    'data' => $data,
                    'detected_person_id' => $detectedPersonId
                ];
            }

            // 2. Fetch person profiles (Names & Addresses) from the database if IDs were found
            $dbPersonProfiles = [];
            if (!empty($personIdsToFetch)) {
                $personIdsToFetch = array_values(array_unique($personIdsToFetch));
                $placeholders = implode(',', array_fill(0, count($personIdsToFetch), '?'));
                $pStmt = $pdo->prepare("SELECT id, first_name, last_name, middle_name, purok, barangay, city_municipality, province FROM persons WHERE id IN ($placeholders)");
                $pStmt->execute($personIdsToFetch);
                
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    // Format Name
                    $name = strtoupper($p['last_name'] ?? '') . ', ' . strtoupper($p['first_name'] ?? '');
                    if (!empty($p['middle_name'])) {
                        $name .= ' ' . strtoupper($p['middle_name']);
                    }

                    // Format Address
                    $addrParts = [];
                    if (!empty($p['purok']))             $addrParts[] = strtoupper($p['purok']);
                    if (!empty($p['barangay']))          $addrParts[] = strtoupper($p['barangay']);
                    if (!empty($p['city_municipality'])) $addrParts[] = strtoupper($p['city_municipality']);
                    if (!empty($p['province']))          $addrParts[] = strtoupper($p['province']);
                    $address = !empty($addrParts) ? implode(', ', $addrParts) : '';

                    $dbPersonProfiles[(int)$p['id']] = [
                        'name'    => $name,
                        'address' => $address
                    ];
                }
            }

            // 3. Map logs into final structured JSON-ready array
            $rows = array_map(function ($item) use ($dbPersonProfiles) {
                $r = $item['raw'];
                $data = $item['data'];
                $pid = $item['detected_person_id'];

                // Upload-history rows aren't person records — show
                // filename / row count / date instead of trying to
                // resolve a person name.
                if ($r['table_name'] === 'import_upload_history') {
                    $uploadData = !empty($r['new_values']) ? json_decode($r['new_values'], true) : [];
                    return [
                        'action'      => $r['action'],
                        'record_id'   => $r['record_id'],
                        'table_name'  => $r['table_name'],
                        'person_name' => $uploadData['filename'] ?? 'Unknown file',
                        'assistance'  => '—',                                   // ← no longer holds the row count
                        'cash'        => '—',
                        'file_rows'   => (int)($uploadData['total_rows'] ?? 0), // ← NEW
                        'id_type'     => '—',
                        'res_id'      => '—',
                        'address'     => '—',
                        'ip_address'  => $r['ip_address'],
                        'created_at'  => date('M j, Y · H:i', strtotime($r['created_at'])),
                    ];
                }

                $personName = '';
                $addressStr = '';
                $assistanceStr = '';
                $cashStr = '';

                // Try database match for Name & Address first
                if ($pid && isset($dbPersonProfiles[$pid])) {
                    $personName = $dbPersonProfiles[$pid]['name'];
                    $addressStr = $dbPersonProfiles[$pid]['address'];
                } 
                
                // Fallback for Name: Try reading inline name fields from JSON payload if database record missing
                if (empty($personName) && !empty($data)) {
                    $ln = $data['last_name'] ?? ''; 
                    $fn = $data['first_name'] ?? '';
                    if ($ln || $fn) {
                        $personName = strtoupper($ln) . ', ' . strtoupper($fn);
                        if ($mn = $data['middle_name'] ?? '') {
                            $personName .= ' ' . strtoupper($mn);
                        }
                    }
                }

                // Fallback for Address: Try parsing payload address fields if database variant is empty
                if (empty($addressStr) && !empty($data)) {
                    $addrParts = [];
                    if (!empty($data['street']))             $addrParts[] = strtoupper($data['street']);
                    if (!empty($data['purok']))              $addrParts[] = strtoupper($data['purok']);
                    if (!empty($data['barangay']))           $addrParts[] = strtoupper($data['barangay']);
                    if (!empty($data['city_municipality']))  $addrParts[] = strtoupper($data['city_municipality']);
                    if (!empty($data['province']))           $addrParts[] = strtoupper($data['province']);
                    
                    if (!empty($addrParts)) {
                        $addressStr = implode(', ', $addrParts);
                    }
                }

                // Extrapolate Assistance & Cash fields from payload
                if (!empty($data)) {
                    // Assistance extraction
                    if (!empty($data['program_name'])) {
                        $assistanceStr = $data['program_name'];
                        if (!empty($data['benefit_type'])) {
                            $assistanceStr .= ' (' . $data['benefit_type'] . ')';
                        }
                    }

                    // Cash extraction
                    if (isset($data['amount']) && $data['amount'] !== '') {
                        $cashStr = '₱' . number_format((float)$data['amount'], 2);
                    } elseif (isset($data['cash']) && $data['cash'] !== '') {
                        $cashStr = '₱' . number_format((float)$data['cash'], 2);
                    }
                }

                return [
                    'action'      => $r['action'],
                    'record_id'   => $r['record_id'],
                    'table_name'  => $r['table_name'],
                    'person_name' => $personName ?: '—',
                    'assistance'  => $assistanceStr ?: '—',
                    'cash'        => $cashStr ?: '—',
                    'file_rows'   => '—', 
                    'id_type' => glPickId($r['id_type'] ?? null, $data, 'id_type') ?: '—',
                    'res_id'  => glPickId($r['res_id']  ?? null, $data, 'res_id')  ?: '—',
                    'address'     => $addressStr ?: '—',
                    'ip_address'  => $r['ip_address'],
                    'created_at'  => date('M j, Y · H:i', strtotime($r['created_at'])),
                ];
            }, $preParsedRows);

            echo json_encode(['ok' => true, 'metric' => $metric, 'rows' => $rows]);
            exit;
        }

        function glGetDecodeJson(?string $j): ?array {
            if (!$j) return null;
            $d = json_decode($j, true);
            return is_array($d) ? $d : null;
        }
        function glGetPersonFromJson(?array $v): ?string {
            if (!$v) return null;
            $ln = $v['last_name'] ?? ''; $fn = $v['first_name'] ?? '';
            if (!$ln && !$fn) return null;
            $name = strtoupper($ln) . ', ' . strtoupper($fn);
            if ($mn = $v['middle_name'] ?? '') $name .= ' ' . strtoupper($mn);
            return $name;
        }

        $SKIP_KEYS = ['id', 'created_at', 'barangay', 'city_municipality', 'province', 'address', 'street', 'zip', 'zipcode', 'region'];

        $personDirectIds = [];
        $benefitIds      = [];
        foreach ($logRows as $r) {
            if (!$r['record_id']) continue;
            if ($r['table_name'] === 'persons') $personDirectIds[] = (int)$r['record_id'];
            if ($r['table_name'] === 'received_benefits') $benefitIds[] = (int)$r['record_id'];
        }

        $benefitToPerson = [];
        if ($benefitIds) {
            $ph = implode(',', array_fill(0, count($benefitIds), '?'));
            $bStmt = $pdo->prepare("SELECT id, person_id FROM received_benefits WHERE id IN ($ph)");
            $bStmt->execute($benefitIds);
            foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $benefitToPerson[$b['id']] = $b['person_id'];
                $personDirectIds[] = (int)$b['person_id'];
            }
        }

        $personDetails = []; 
        $personNames     = [];
        $personAddresses = [];
        if ($personDirectIds) {
            $personDirectIds = array_values(array_unique($personDirectIds));
            $ph = implode(',', array_fill(0, count($personDirectIds), '?'));
            $histStmt = $pdo->prepare("
                SELECT record_id, old_values, new_values
                FROM audit_logs
                WHERE table_name = 'persons' AND record_id IN ($ph)
                ORDER BY created_at DESC
            ");
            $histStmt->execute($personDirectIds);
            foreach ($histStmt->fetchAll(PDO::FETCH_ASSOC) as $h) {
                $pid = (int)$h['record_id'];

                if (!isset($personNames[$pid])) {
                    $name = glGetPersonFromJson(glGetDecodeJson($h['new_values']))
                        ?? glGetPersonFromJson(glGetDecodeJson($h['old_values']));
                    if ($name) $personNames[$pid] = $name;
                }

                if (!isset($personAddresses[$pid])) {
                    $addrSource = array_merge(
                        glGetDecodeJson($h['old_values']) ?? [],
                        glGetDecodeJson($h['new_values']) ?? []
                    );
                    $addrParts = [];
                    if (!empty($addrSource['street']))            $addrParts[] = $addrSource['street'];
                    if (!empty($addrSource['barangay']))          $addrParts[] = $addrSource['barangay'];
                    if (!empty($addrSource['city_municipality'])) $addrParts[] = $addrSource['city_municipality'];
                    if (!empty($addrSource['province']))          $addrParts[] = $addrSource['province'];
                    if ($addrParts) $personAddresses[$pid] = implode(', ', $addrParts);
                }
            }
        }

            $personCurrentAddr = [];
            $personCurrentName = [];
            if ($personDirectIds) {
                $ph = implode(',', array_fill(0, count($personDirectIds), '?'));
                $curStmt = $pdo->prepare("SELECT id, first_name, last_name, middle_name, purok, barangay, city_municipality, province FROM persons WHERE id IN ($ph)");
                $curStmt->execute($personDirectIds);
                foreach ($curStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $parts = [];
                    if (!empty($p['purok']))             $parts[] = $p['purok'];
                    if (!empty($p['barangay']))          $parts[] = $p['barangay'];
                    if (!empty($p['city_municipality'])) $parts[] = $p['city_municipality'];
                    if (!empty($p['province']))          $parts[] = $p['province'];
                    if ($parts) $personCurrentAddr[(int)$p['id']] = implode(', ', $parts);

                    if (!empty($p['last_name']) || !empty($p['first_name'])) {
                        $name = strtoupper($p['last_name']) . ', ' . strtoupper($p['first_name']);
                        if (!empty($p['middle_name'])) $name .= ' ' . strtoupper($p['middle_name']);
                        $personCurrentName[(int)$p['id']] = $name;
                    }
                }
            }

            $rows = array_map(function ($r) use ($personNames, $personAddresses, $personCurrentAddr, $personCurrentName, $benefitToPerson, $SKIP_KEYS) {
            $old = glGetDecodeJson($r['old_values']);
            $new = glGetDecodeJson($r['new_values']);

            $pid = null;
            if ($r['table_name'] === 'persons' && $r['record_id']) {
                $pid = (int)$r['record_id'];
            } elseif ($r['table_name'] === 'received_benefits' && $r['record_id']) {
                $pid = $benefitToPerson[$r['record_id']] ?? null;
            }

            $personName = ($pid && isset($personCurrentName[$pid])) ? $personCurrentName[$pid] : null;
            if (!$personName) {
                $personName = ($pid && isset($personNames[$pid])) ? $personNames[$pid] : null;
            }
            if (!$personName) {
                $personName = glGetPersonFromJson($old) ?? glGetPersonFromJson($new) ?? '—';
            }

            $addrSource = array_merge($old ?? [], $new ?? []);
            $addrParts = [];
            if (!empty($addrSource['purok']))             $addrParts[] = $addrSource['purok'];
            if (!empty($addrSource['barangay']))          $addrParts[] = $addrSource['barangay'];
            if (!empty($addrSource['city_municipality'])) $addrParts[] = $addrSource['city_municipality'];
            if (!empty($addrSource['province']))          $addrParts[] = $addrSource['province'];

            $addressStr = ($pid && isset($personCurrentAddr[$pid]))
                ? $personCurrentAddr[$pid]
                : ($addrParts
                    ? implode(', ', $addrParts)
                    : (($pid && isset($personAddresses[$pid])) ? $personAddresses[$pid] : ''));

            $beforeParts = [];
            $afterParts  = [];
            $keys = array_unique(array_merge(array_keys($old ?? []), array_keys($new ?? [])));
            foreach ($keys as $k) {
                if (in_array($k, $SKIP_KEYS, true)) continue;
                $ov = $old[$k] ?? null;
                $nv = $new[$k] ?? null;
                if ((string)$ov === (string)$nv) continue;
                $beforeParts[] = $k . ': ' . ($ov === null || $ov === '' ? '' : $ov);
                $afterParts[]  = $k . ': ' . ($nv === null || $nv === '' ? '' : $nv);
            }

            $idSrc = array_merge($old ?? [], $new ?? []);

            return [
                'person_name' => $personName,
                'address'     => $addressStr ?: '—',
                'id_type'     => glPickId($r['id_type'] ?? null, $idSrc, 'id_type') ?: '—',
                'res_id'      => glPickId($r['res_id']  ?? null, $idSrc, 'res_id')  ?: '—',
                'created_at'  => date('M j, Y · H:i', strtotime($r['created_at'])),
                'before'      => $beforeParts ? implode(', ', $beforeParts) : '',
                'after'       => $afterParts ? implode(', ', $afterParts) : '',
            ];
        }, $logRows);

        echo json_encode(['ok' => true, 'metric' => $metric, 'rows' => $rows]);
        exit;
    }

    } catch (Throwable $e) {
        restore_error_handler();
        echo json_encode(['ok' => false, 'msg' => 'Server error: ' . $e->getMessage()]);
        exit;
    }
}

function calcScore(array $audit): int {
    return ($audit['period_inserts'] ?? 0)
         + ($audit['period_updates'] ?? 0)
         + ($audit['period_deletes'] ?? 0);
}

// ── Export all records to Excel ────────────────────────────────────────────
// ── Export all records to Excel ────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    if (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="staff_performance_' . date('Y-m-d_His') . '.xls"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF";

    $EXPORT_FIELD_LABELS = [
        'province'               => 'Province',
        'city_municipality'      => 'Municipality',
        'barangay'                => 'Barangay',
        'purok'                   => 'Purok',
        'last_name'               => 'Last Name',
        'first_name'              => 'First Name',
        'middle_name'             => 'Middle Name',
        'name_ext'                => 'Suffix',
        'sex'                     => 'Sex',
        'civil_status'            => 'Civil Status',
        'birthday'                => 'Birthday',
        'age'                     => 'Age',
        'educational_attainment'  => 'Educational Attainment',
        'occupation'              => 'Occupation',
        'cellphone_no'            => 'Cellphone No.',
        'course'                  => 'Course',
        'religion'                => 'Religion',
        'status'                  => 'Status',
        'remarks'                 => 'Remarks',
        'relationship'            => 'Relationship',
        'res_id'  => 'ID Number',
        'id_type' => 'ID Type',
    ];
    $EXPORT_SKIP_KEYS = ['household_id', 'id', 'created_at', 'updated_at'];

    function formatAuditValuesForExport(?string $json, array $labels, array $skipKeys): string {
        if (!$json) return '';
        $data = json_decode($json, true);
        if (!is_array($data)) return '';

        $lines = [];
        foreach ($data as $key => $value) {
            if (in_array($key, $skipKeys, true)) continue;
            if ($value === null || $value === '') continue;
            if ($key === 'age' && (int)$value === 0) continue;

            $label = $labels[$key] ?? ucwords(str_replace('_', ' ', $key));
            $lines[] = $label . ': ' . $value;
        }

        return implode("\n", $lines);
    }

    // Export-specific date range (falls back to the page's active filter dates)
    $exportDateFrom = $_GET['exp_date_from'] ?? $dateFrom;
    $exportDateTo   = $_GET['exp_date_to']   ?? $dateTo;

    // Target: 'all' or a specific session_id
    $exportTarget = $_GET['target'] ?? 'all';

    $where    = "WHERE DATE(al.created_at) BETWEEN ? AND ?";
    $bindings = [$exportDateFrom, $exportDateTo];
    $targetLabel = 'All Staff / Devices';

    if ($exportTarget !== 'all') {
        $targetStmt = $pdo->prepare("SELECT id AS user_id, first_name, last_name FROM users WHERE id = ?");
        $targetStmt->execute([$exportTarget]);
        $targetSession = $targetStmt->fetch(PDO::FETCH_ASSOC);

        if ($targetSession) {
            $where .= " AND al.user_id = ?";
            $bindings[] = $targetSession['user_id'];
            $targetLabel = $targetSession['first_name'] . ' ' . $targetSession['last_name'];
        }
    }

    $exportStmt = $pdo->prepare("
        SELECT al.action, al.device_name, al.ip_address, al.created_at,
               al.res_id, al.id_type, al.old_values, al.new_values
        FROM audit_logs al
        $where
        ORDER BY al.created_at DESC
    ");
    $exportStmt->execute($bindings);
    $exportRows = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    echo '<table border="1">';
    echo '<tr><td colspan="9"><strong>Target:</strong> ' . htmlspecialchars($targetLabel) . '</td></tr>';
    echo '<tr><td colspan="9"><strong>Period:</strong> ' . htmlspecialchars($exportDateFrom) . ' to ' . htmlspecialchars($exportDateTo) . '</td></tr>';
    echo '<tr><td colspan="9"></td></tr>';
    echo '<tr>'
        . '<th>Device Name</th><th>Action</th><th>ID Type</th><th>ID Number</th>'
        . '<th>Old Values</th><th>New Values</th>'
        . '<th>IP Address</th><th>Date</th><th>Time</th>'
        . '</tr>';

    foreach ($exportRows as $r) {
        $date = date('M j, Y', strtotime($r['created_at']));
        $time = date('H:i', strtotime($r['created_at']));

        $oldCell = nl2br(htmlspecialchars(formatAuditValuesForExport($r['old_values'], $EXPORT_FIELD_LABELS, $EXPORT_SKIP_KEYS)));
        $newCell = nl2br(htmlspecialchars(formatAuditValuesForExport($r['new_values'], $EXPORT_FIELD_LABELS, $EXPORT_SKIP_KEYS)));

        // Dedicated columns first; fall back to JSON for rows logged before the migration
        $snap    = json_decode($r['new_values'] ?: ($r['old_values'] ?: '{}'), true);
        $snap    = is_array($snap) ? $snap : [];
        $xIdType = trim((string)($r['id_type'] ?? '')) ?: trim((string)($snap['id_type'] ?? ''));
        $xResId  = trim((string)($r['res_id']  ?? '')) ?: trim((string)($snap['res_id']  ?? ''));

        echo '<tr>'
            . '<td>' . htmlspecialchars($r['device_name'] ?? '') . '</td>'
            . '<td>' . htmlspecialchars($r['action']) . '</td>'
            . '<td>' . htmlspecialchars($xIdType !== '' ? $xIdType : '—') . '</td>'
            . '<td style="mso-number-format:\'\\@\';">' . htmlspecialchars($xResId !== '' ? $xResId : '—') . '</td>'
            . '<td>' . $oldCell . '</td>'
            . '<td>' . $newCell . '</td>'
            . '<td>' . htmlspecialchars($r['ip_address'] ?? '—') . '</td>'
            . '<td>' . htmlspecialchars($date) . '</td>'
            . '<td>' . htmlspecialchars($time) . '</td>'
            . '</tr>';
    }

    echo '<tr><td colspan="8" style="text-align:right;font-weight:bold;">Total Records</td>'
        . '<td style="font-weight:bold;">' . count($exportRows) . '</td></tr>';

    echo '</table>';
    exit;
}
date_default_timezone_set('Asia/Manila');
$currentDeviceKey = $_SESSION['device_key'] ?? null;

// Ring percentages measure each device against a realistic "fully busy"
// daily rate for that action, scaled to the number of days in the
// selected period. This is self-contained per device — unlike comparing
// against the busiest device, it doesn't force whoever's on top to
// always show a full ring regardless of the actual count.
$periodDays = (int) ((strtotime($dateTo) - strtotime($dateFrom)) / 86400) + 1;

$DAILY_INSERT_RATE = 15; // ~15 new records/day = a fully busy encoder
$DAILY_UPDATE_RATE = 10;
$DAILY_DELETE_RATE = 5;

$insertTarget = max(1, $DAILY_INSERT_RATE * $periodDays);
$updateTarget = max(1, $DAILY_UPDATE_RATE * $periodDays);
$deleteTarget = max(1, $DAILY_DELETE_RATE * $periodDays);


$exportParams = $_GET;
$exportParams['export'] = 'excel';
$exportUrl = '?' . http_build_query($exportParams);

/* ── Per-staff summary rows (rendered client-side) + overview totals ── */
$staffRows = [];
foreach ($sessions as $s) {
    $uid   = (int)$s['user_id'];
    $a     = $auditStats[$uid] ?? [];
    $login = $loginStats[$uid] ?? [];
    $wl    = $workLogsByUser[$uid] ?? [];
    $wlDone = 0;
    foreach ($wl as $l) if ($l['status'] === 'done') $wlDone++;

    $staffRows[] = [
        'id'         => $uid,
        'name'       => trim((string)$s['device_name']),
        'username'   => (string)($s['username'] ?? ''),
        'role'       => (string)($s['role'] ?? ''),
        'initials'   => sessionInitials((string)$s['device_name']),
        'img'        => $s['profile_image'] ? '/assets/account-img/' . ltrim($s['profile_image'], '/') : '',
        'online'     => (int)$s['is_active'],
        'last_login' => !empty($login['last_login']) ? date('M j, Y · H:i', strtotime($login['last_login'])) : 'Never',
        'ins'        => (int)($a['period_inserts'] ?? 0),
        'upd'        => (int)($a['period_updates'] ?? 0),
        'del'        => (int)($a['period_deletes'] ?? 0),
        'wl'         => count($wl),
        'wl_done'    => $wlDone,
    ];
}
$staffJson = json_encode($staffRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
                                   | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);

$periodLabel = date('M j, Y', strtotime($dateFrom)) . ' — ' . date('M j, Y', strtotime($dateTo));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Staff Performance</title>

<link rel="icon" type="image/png" href="/assets/logo/mcl-cares-lg.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anton&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>
:root {
    --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --red:#f11616; --navy:#0c1a55; --panel:#f6f7f7;
    --green:#16a34a; --yellow:#ca8a04; --danger:#dc2626;
    --display:'Anton','Arial Narrow',Impact,sans-serif;
    --font:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif;
}
body { font-family:var(--font); font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
a { color:var(--blue); }

/* 1180px wrap: filter bar on top, then 3 columns: list | selected info | overview */
.wrap { max-width:1180px; margin:0 auto; padding:0 24px; }
.cols { display:grid; grid-template-columns:minmax(0,1fr) 300px 200px; gap:28px 32px; padding:32px 0 64px; align-items:start; }
#listView { grid-column:1; grid-row:2; }
.side { grid-column:2; grid-row:2; }
.side.side-ov { grid-column:3; }
.side-filter { grid-column:1 / -1; grid-row:1; }

/* Wide screens: wrapper is ignored, so both asides remain separate grid columns */
.side-stack { display:contents; }

.side { position:sticky; top:16px; }
.side, .side-filter { align-self:start; text-align:left; max-height:calc(100vh - 32px); overflow-y:auto; scrollbar-width:none; }
.side::-webkit-scrollbar, .side-filter::-webkit-scrollbar { display:none; }
.side h3, .side-filter h3 { font-size:1.15rem; font-weight:600; margin:0 0 12px; line-height:1.3; overflow-wrap:anywhere; }
.side-filter { position:static; max-height:none; overflow:visible; }
.side-filter h3 { margin-bottom:4px; }
.side p, .side-filter p { font-size:.85rem; margin-bottom:14px; }
.filter-row { display:grid; grid-template-columns:2fr 1fr auto auto; gap:14px; align-items:end; }
.filter-row .f-g { margin-bottom:0; }
.filter-row .s-btn { height:42px; padding:0 22px; }

/* ===== Staff list (image + name cards) ===== */
#staffList { --col:72px; }
.list-head { display:flex; justify-content:flex-end; align-items:flex-end; padding:0 1px 6px 0; }
.list-head span { flex:none; width:var(--col); text-align:center; font-size:.72rem; font-weight:600; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; line-height:1.25; padding:0 4px; }
.list-body { display:grid; grid-template-columns:minmax(0,1fr); gap:8px; }
.list-empty { padding:32px 0; text-align:center; color:var(--muted); }

.res-item { display:flex; align-items:center; gap:0; height:64px; padding:0; margin:0; background:#fff; border:1px solid var(--line); cursor:pointer; overflow:hidden; transition:border-color .15s, background .15s; }
.res-item:hover { border-color:var(--blue); }
.res-item:focus-visible { outline:2px solid var(--ink); outline-offset:2px; }
.res-item.selected { border-color:var(--blue); background:#f6f7ff; }

.photo-box { width:64px; height:64px; min-width:64px; flex:none; margin-right:12px; border-right:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:flex; align-items:center; justify-content:center; background:#fff; }
.photo-box img, .info-photo img { width:100%; height:100%; object-fit:cover; object-position:center top; display:block; }
.ini { font-size:.9rem; font-weight:700; color:#1f2d3d; }

.res-name { flex:1 1 auto; min-width:0; align-self:center; padding:4px 12px 4px 0; max-height:100%; overflow:hidden; font-size:.82rem; font-weight:600; line-height:1.35; display:flex; align-items:center; gap:6px; }
.res-name .name-text { overflow-wrap:anywhere; min-width:0; }
.dot { width:8px; height:8px; border-radius:50%; flex:none; display:inline-block; }
.dot.on  { background:var(--green); }
.dot.off { background:#cbd5e1; }

.res-cell { flex:none; width:var(--col); align-self:stretch; display:flex; align-items:center; justify-content:center; border-left:1px solid var(--line); font-size:.85rem; font-weight:600; font-variant-numeric:tabular-nums; }
.res-cell.c-ins { color:var(--green); }
.res-cell.c-upd { color:var(--yellow); }
.res-cell.c-del { color:var(--danger); }
.res-cell.zero  { color:var(--muted); font-weight:500; }

/* ===== Selected staff panel ===== */
#infoBox { background:#fff; border:1px solid var(--line); border-radius:2px; padding:20px; }
#infoBox .meta { margin-bottom:16px; }
#infoBox .meta tr:last-child td { border-bottom:0; }
.info-photo { width:96px; height:96px; margin-bottom:14px; border:1px solid #ccc; box-sizing:border-box; overflow:hidden; display:none; align-items:center; justify-content:center; background:#fff; }
.info-photo .ini { font-size:1.6rem; }

/* Ring + metric cells */
.ring-row { display:none; align-items:center; gap:14px; margin-bottom:16px; }
.ring-wrap { position:relative; width:84px; height:84px; flex:none; }
.ring-wrap canvas { width:84px !important; height:84px !important; pointer-events:none; cursor:default; }
.ring-label { position:absolute; inset:0; display:flex; flex-direction:column; align-items:center; justify-content:center; font-size:1.05rem; font-weight:700; line-height:1; pointer-events:none; }
.ring-label span { font-size:.58rem; color:var(--muted); margin-top:2px; font-weight:600; text-transform:uppercase; letter-spacing:.04em; }
.metric-grid { flex:1; display:grid; grid-template-columns:repeat(3,1fr); border:1px solid var(--line); }
.metric-grid .m-item { text-align:center; padding:6px 2px; border-left:1px solid var(--line); }
.metric-grid .m-item:first-child { border-left:0; }
.metric-grid .m-num { display:block; font-size:1rem; font-weight:700; line-height:1.2; }
.metric-grid .m-lbl { display:block; font-size:.62rem; font-weight:600; text-transform:uppercase; letter-spacing:.03em; color:var(--muted); }
.metric-grid [data-metric="inserts"] .m-num { color:var(--green); }
.metric-grid [data-metric="updates"] .m-num { color:var(--yellow); }
.metric-grid [data-metric="deletes"] .m-num { color:var(--danger); }

/* Plain fields */
.f-g { margin-bottom:14px; text-align:left; }
.f-g label { display:block; font-size:.82rem; color:var(--muted); margin-bottom:4px; }
.f-g input, .f-g select, .f-g textarea { width:100%; padding:8px 12px; border:1px solid var(--line); border-radius:2px; font:.85rem var(--font); color:var(--ink); background:#fff; outline:none; transition:border-color .15s; }
.f-g input, .f-g select { height:42px; }
.f-g textarea { resize:vertical; min-height:80px; }
.f-g input:hover, .f-g input:focus, .f-g textarea:hover, .f-g textarea:focus, .f-g select:hover, .f-g select:focus { border-color:var(--blue); }
.f-g input.err, .f-g textarea.err { border-color:var(--danger); }
.f-g select { appearance:none; -webkit-appearance:none; padding-right:36px; cursor:pointer;
    background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' fill='none' stroke='%231e1e1e' stroke-width='1.6'/%3E%3C/svg%3E") no-repeat right 12px center; }
.f-pair { display:grid; grid-template-columns:1fr 1fr; gap:14px; }

/* Buttons */
.s-btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; font:600 .85rem var(--font); padding:10px 22px; border:1px solid var(--blue); background:#fff; color:var(--blue); cursor:pointer; border-radius:2px; transition:background .15s, color .15s, border-color .15s; text-decoration:none; }
.s-btn:hover:not(:disabled) { background:var(--blue); color:#fff; border-color:var(--blue); }
.s-btn:disabled { opacity:.35; cursor:default; }
.s-btn.sm { padding:6px 14px; font-size:.8rem; }

/* Filled action buttons (same colors as the other pages) */
.s-btn.viewBtn  { background:var(--blue); border-color:var(--blue); color:#fff; }
.s-btn.viewBtn:hover:not(:disabled)  { background:#1a23c9; border-color:#1a23c9; }
.s-btn.addBtn   { background:#198754; border-color:#198754; color:#fff; }
.s-btn.addBtn:hover:not(:disabled)   { background:#146c43; border-color:#146c43; }
.s-btn.editBtn  { background:#ffc107; border-color:#ffc107; color:#1e1e1e; }
.s-btn.editBtn:hover:not(:disabled)  { background:#d39e00; border-color:#d39e00; color:#1e1e1e; }
.s-btn.delBtn   { background:var(--danger); border-color:var(--danger); color:#fff; }
.s-btn.delBtn:hover:not(:disabled)   { background:#b91c1c; border-color:#b91c1c; }

.act-row { display:flex; gap:10px; }
.act-row .s-btn { flex:1 1 0; padding:10px 0; font-size:1.1rem; }

/* Info tables */
.meta { width:100%; border-collapse:collapse; font-size:.82rem; margin-bottom:14px; }
.meta td { padding:9px 0; border-bottom:1px solid var(--line); vertical-align:top; text-align:left; }
.meta td:first-child { color:var(--muted); white-space:nowrap; padding-right:14px; width:1%; }
.meta td:last-child  { text-align:right; overflow-wrap:anywhere; }

/* ===== Modals: flat, light borders ===== */
.modal-content { border:1px solid var(--line); border-radius:0; }
.modal-header, .modal-footer { border-color:var(--line); }
.modal-title { font-size:1rem; font-weight:600; }
.modal-sub { font-size:.8rem; color:var(--muted); font-weight:400; }

/* Border and close button: same as the Household page */
:is(#logsModal, #wlModal, #exportModal, #customModal) .modal-content { border:1px solid #dcdcde; border-radius:0; }
:is(#logsModal, #wlModal, #exportModal, #customModal) .modal-header { padding:0 0 0 1rem !important; min-height:52px; align-items:stretch !important; border-bottom:1px solid #dcdcde; }
:is(#logsModal, #wlModal, #exportModal, #customModal) .modal-header > :not(.btn-close) { align-self:center; margin-top:10px; margin-bottom:10px; }
:is(#logsModal, #wlModal, #exportModal, #customModal) .modal-header .btn-close {
    flex:none; box-sizing:border-box; width:52px; height:auto; min-height:51px; margin:0 0 0 auto !important; padding:0 !important;
    background:transparent url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%231e1e1e'%3E%3Cpath d='M2.146 2.854a.5.5 0 1 1 .708-.708L8 7.293l5.146-5.147a.5.5 0 0 1 .708.708L8.707 8l5.147 5.146a.5.5 0 0 1-.708.708L8 8.707l-5.146 5.147a.5.5 0 0 1-.708-.708L7.293 8z'/%3E%3C/svg%3E") center / 1rem no-repeat;
    border:0; border-radius:0; border-top-right-radius:var(--bs-modal-inner-border-radius, 0); box-shadow:none; opacity:1;
    transition:background-color .12s;
}
:is(#logsModal, #wlModal, #exportModal, #customModal) .modal-header .btn-close:is(:hover, :focus-visible) {
    background-color:#f11616; background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%23fff'%3E%3Cpath d='M2.146 2.854a.5.5 0 1 1 .708-.708L8 7.293l5.146-5.147a.5.5 0 0 1 .708.708L8.707 8l5.147 5.146a.5.5 0 0 1-.708.708L8 8.707l-5.146 5.147a.5.5 0 0 1-.708-.708L7.293 8z'/%3E%3C/svg%3E"); filter:none; outline:none;
}
#wlModal .modal-header .btn-close { margin-left:0 !important; }      /* the Add button stays beside it */
.logs-empty { padding:32px 0; text-align:center; color:var(--muted); border:1px solid var(--line); }
#logsBody table { font-size:.82rem; }
#logsBody thead th { font-size:.78rem; font-weight:700; background:var(--panel); white-space:nowrap; }
#logsBody td { vertical-align:middle; overflow-wrap:anywhere; }
#logsBody td.before { color:var(--danger); }
#logsBody td.after  { color:var(--green); }
#logsBody .dt-container .form-control { border-radius:0; }

/* ===== Work logs table (in the work logs modal) ===== */
.wl-form { display:none; border:1px solid var(--line); background:var(--panel); padding:16px; margin-bottom:16px; }
.wl-form.open { display:block; }
.wl-form-title { font-size:.85rem; font-weight:600; margin-bottom:12px; }
.wl-form-actions { display:flex; justify-content:flex-end; gap:8px; }

.wl-scroll { max-height:60vh; overflow:auto; }
.sp-wl-table { width:100%; border-collapse:collapse; font-size:.85rem; }
.sp-wl-table thead th { text-align:left; font-size:.78rem; font-weight:700; padding:8px 10px; border:1px solid var(--line); background:var(--panel); position:sticky; top:0; z-index:1; }
.sp-wl-table tbody td { padding:4px 10px; vertical-align:middle; border:1px solid var(--line); line-height:1.2; }
.sp-wl-table td:not(:first-child) { text-align:center; white-space:nowrap; }
.sp-wl-table th.wl-col-add, .sp-wl-table th.wl-col-status, .sp-wl-table th.wl-col-edit, .sp-wl-table th.wl-col-del { width:64px; text-align:center; }
.sp-wl-table th.wl-col-date  { width:200px; text-align:center; }
.sp-wl-table th.wl-col-range { width:130px; text-align:center; }
.sp-wl-table td.wl-task-cell { line-height:1.4; min-width:180px; white-space:normal; overflow-wrap:anywhere; }
.sp-wl-table td.wl-date-cell { padding:0; }
.sp-wl-table td.wl-range-cell { color:var(--muted); font-size:.82rem; white-space:normal; }
.sp-wl-timeline-solid { display:flex; align-items:center; justify-content:center; width:100%; padding:6px 0; font-size:.8rem; font-weight:700; color:#111827; line-height:1.2; }
.sp-wl-status-icon { display:inline-flex; font-size:16px; font-weight:700; }
.sp-wl-status-icon.wl-done        { color:var(--green); }
.sp-wl-status-icon.wl-in_progress { color:var(--yellow); }
.sp-wl-finish-btn { width:24px; height:24px; border-radius:50%; border:1px solid var(--line); background:#fff; color:#9ca3af; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; padding:0; transition:all .12s; }
.sp-wl-finish-btn:hover { border-color:var(--green); color:var(--green); }
.sp-wl-finish-btn.is-done { background:var(--green); border-color:var(--green); color:#fff; }
.sp-wl-edit, .sp-wl-del { background:none; border:none; color:#9ca3af; cursor:pointer; font-size:14px; padding:0; transition:color .12s; }
.sp-wl-edit:hover { color:var(--blue); }
.sp-wl-del:hover  { color:var(--danger); }
.sp-wl-empty { color:var(--muted); text-align:center !important; padding:24px 0 !important; }

/* Alerts: shrink to fit content */
.sp-fit-alert.swal2-popup { width:fit-content !important; min-width:360px; max-width:90vw; padding:1.25em 2em; }
.sp-fit-alert .swal2-title { font-size:1.1em; }

/* ===== Responsive (same breakpoints as the residents / households pages) ===== */
@media (max-width:1100px) {
    .cols { grid-template-columns:minmax(0,1fr) 260px 180px; gap:28px 24px; }
}
@media (max-width:991px) {
    .cols { grid-template-columns:minmax(0,1fr) 280px; gap:28px 24px; }
    .side-filter { grid-column:1 / -1; grid-row:1; }
    #listView { grid-column:1; grid-row:2; }
    .side-stack {
        display:flex; flex-direction:column; gap:20px;
        grid-column:2; grid-row:2; align-self:start;
        position:sticky; top:16px;
        max-height:calc(100vh - 32px); overflow-y:auto; scrollbar-width:none;
    }
    .side-stack::-webkit-scrollbar { display:none; }
    .side-stack > .side { position:static; flex:none; align-self:stretch; max-height:none; overflow:visible; }
    .side-stack #infoBox { padding:16px; }
    .side-stack .info-photo { width:72px; height:72px; margin-bottom:10px; }
    .side-stack .meta td { padding:6px 0; }
    .filter-row { grid-template-columns:1fr 1fr; }
}
@media (max-width:767px) {
    .cols { grid-template-columns:1fr; gap:28px; }
    .side-stack { display:contents; }
    #listView, .side, .side.side-ov, .side-filter { grid-column:1; grid-row:auto; }
    .side, .side-stack > .side { position:static; max-height:none; overflow:visible; }
    .side-filter { order:-2; }
    .side { order:-1; }
}
@media (max-width:575px) {
    #staffList { --col:52px; }
    .list-head span { font-size:.66rem; }
    .filter-row { grid-template-columns:1fr; }
    .filter-row .s-btn { width:100%; }
    .f-pair { grid-template-columns:1fr; }
}
</style>
</head>
<body>

<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<main class="wrap">
  <div class="cols">

    <!-- ===== LEFT: staff list (image + name + period counts) ===== -->
    <div id="listView">
      <div id="staffList">
        <div class="list-head">
            <span>Inserts</span><span>Updates</span><span>Deletes</span>
        </div>
        <div class="list-body" id="staffListBody"></div>
      </div>
    </div>

    <div class="side-stack">

    <!-- ===== MIDDLE: selected staff ===== -->
    <aside class="side">
      <div class="box" id="infoBox">
        <div class="info-photo" id="infoPhoto"></div>
        <h3 id="infoName">No staff selected</h3>
        <table class="meta"><tbody id="infoMeta"></tbody></table>

        <div class="ring-row" id="ringRow">
            <div class="ring-wrap">
                <canvas id="ringCanvas"></canvas>
                <div class="ring-label"><b id="ringTotal">0</b></div>
            </div>
            <div class="metric-grid" id="metricGrid">
                <div class="m-item" data-metric="inserts"><span class="m-num" id="mIns">0</span><span class="m-lbl">Ins</span></div>
                <div class="m-item" data-metric="updates"><span class="m-num" id="mUpd">0</span><span class="m-lbl">Upd</span></div>
                <div class="m-item" data-metric="deletes"><span class="m-num" id="mDel">0</span><span class="m-lbl">Del</span></div>
            </div>
        </div>

        <div class="act-row" id="actRow">
            <button type="button" class="s-btn act-btn addBtn"  data-open="inserts"  title="Inserts"   aria-label="Inserts"   disabled><i class="bi bi-plus-circle"></i></button>
            <button type="button" class="s-btn act-btn editBtn" data-open="updates"  title="Updates"   aria-label="Updates"   disabled><i class="bi bi-pen"></i></button>
            <button type="button" class="s-btn act-btn delBtn"  data-open="deletes"  title="Deletes"   aria-label="Deletes"   disabled><i class="bi bi-trash3"></i></button>
            <button type="button" class="s-btn act-btn viewBtn" data-open="worklogs" title="Work Logs" aria-label="Work Logs" disabled><i class="bi bi-journal-text"></i></button>
        </div>
      </div>
    </aside>

    <!-- ===== RIGHT: overview (follows the listed staff) ===== -->
    <aside class="side side-ov">
      <div class="box">
        <h3>Overview</h3>
        <table class="meta"><tbody>
            <tr><td>Staff</td><td id="statStaff">0</td></tr>
            <tr><td><i class="bi bi-plus-circle-fill text-success me-1"></i>Inserts</td><td id="statIns">0</td></tr>
            <tr><td><i class="bi bi-pencil-fill text-warning me-1"></i>Updates</td><td id="statUpd">0</td></tr>
            <tr><td><i class="bi bi-trash3-fill text-danger me-1"></i>Deletes</td><td id="statDel">0</td></tr>
            <tr><td>Work logs</td><td id="statWl">0</td></tr>
        </tbody></table>
        <p class="small text-muted mb-0"><?= htmlspecialchars($periodLabel) ?></p>
      </div>
    </aside>

    </div><!-- /.side-stack -->

    <!-- ===== TOP: filters ===== -->
    <aside class="side-filter">
      <div class="box">
        <h3>Staff Performance</h3>
        <p>Search by name and choose a period. Period: <strong><?= htmlspecialchars($periodLabel) ?></strong></p>

        <div class="filter-row">
            <div class="f-g">
                <label for="staffSearch">Name</label>
                <input type="text" id="staffSearch" autocomplete="off">
            </div>

            <div class="f-g">
                <label for="periodSelect">Period</label>
                <select id="periodSelect" data-current="<?= htmlspecialchars($period) ?>">
                    <?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'custom' => 'Custom…'] as $k => $v): ?>
                    <option value="<?= $k ?>" <?= $period === $k ? 'selected' : '' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <a href="<?= htmlspecialchars(strtok($_SERVER['REQUEST_URI'], '?')) ?>" class="s-btn"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
            <button type="button" id="openExport" class="s-btn addBtn"><i class="bi bi-file-earmark-excel"></i> Export</button>
        </div>
      </div>
    </aside>

  </div>
</main>

<!-- Work log tables, one per staff (moved into the Work Logs modal when opened) -->
<div id="spWlTemplates" style="display:none;">
<?php foreach ($sessions as $s):
    $uid = (int)$s['user_id'];
    $sessionLogs = $workLogsByUser[$uid] ?? [];
?>
    <table class="sp-wl-table" data-wl-user="<?= $uid ?>">
        <thead>
            <tr>
                <th>Task</th>
                <th class="wl-col-add"></th>
                <th class="wl-col-status">Status</th>
                <th class="wl-col-date">Timeline</th>
                <th class="wl-col-range">Range</th>
                <th class="wl-col-edit">Edit</th>
                <th class="wl-col-del">Delete</th>
            </tr>
        </thead>
        <tbody class="sp-wl-tbody" data-user-id="<?= $uid ?>">
            <?php if (!$sessionLogs): ?>
            <tr class="sp-wl-empty-row"><td colspan="7" class="sp-wl-empty">No work logs for this period.</td></tr>
            <?php endif; ?>
            <?php foreach ($sessionLogs as $l):
                $isFinished  = $l['status'] === 'done';
                $statusClass = $isFinished ? 'wl-done' : 'wl-in_progress';
                $statusIcon  = $isFinished ? '✓' : '⏳';
                $rangeLabel  = (date('Y-m-d', strtotime($l['date_start'])) === date('Y-m-d', strtotime($l['date_end'])))
                    ? date('M j', strtotime($l['date_start']))
                    : date('M j', strtotime($l['date_start'])) . ' – ' . date('M j', strtotime($l['date_end']));
                [$elapsedPct, $tlContent, $tlStyle] = computeTimeline($l['date_start'], $l['date_end'], $l['status']);
            ?>
            <tr class="sp-wl-row" data-id="<?= $l['id'] ?>" data-owner-user="<?= (int)$l['user_id'] ?>">
                <td class="wl-task-cell"><?= htmlspecialchars($l['task']) ?></td>
                <td>
                    <button type="button" class="sp-wl-finish-btn <?= $isFinished ? 'is-done' : '' ?>"
                        data-id="<?= $l['id'] ?>" data-current-status="<?= $l['status'] ?>"
                        title="<?= $isFinished ? 'Finished' : 'Mark as finished' ?>"><i class="bi bi-check-lg"></i></button>
                </td>
                <td><span class="sp-wl-status-icon <?= $statusClass ?>"><?= $statusIcon ?></span></td>
                <td class="wl-date-cell">
                    <div class="sp-wl-timeline-solid"
                        data-elapsed-pct="<?= $elapsedPct ?>"
                        data-start="<?= htmlspecialchars($l['date_start']) ?>"
                        data-end="<?= htmlspecialchars($l['date_end']) ?>"
                        style="<?= $tlStyle ?>"><?= $tlContent ?></div>
                </td>
                <td class="wl-range-cell"><?= htmlspecialchars($rangeLabel) ?></td>
                <td><button type="button" class="sp-wl-edit"
                        data-id="<?= $l['id'] ?>"
                        data-task="<?= htmlspecialchars($l['task'], ENT_QUOTES) ?>"
                        data-date-start="<?= htmlspecialchars($l['date_start']) ?>"
                        data-date-end="<?= htmlspecialchars($l['date_end']) ?>"
                        data-owner-user="<?= (int)$l['user_id'] ?>"
                        title="Edit"><i class="bi bi-pencil"></i></button></td>
                <td><button type="button" class="sp-wl-del" data-id="<?= $l['id'] ?>" title="Delete"><i class="bi bi-x-lg"></i></button></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endforeach; ?>
</div>

<!-- ACTIVITY LOGS MODAL (Inserts / Updates / Deletes) -->
<div class="modal fade" id="logsModal" tabindex="-1" data-bs-focus="false">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <div class="me-auto">
          <h6 class="modal-title mb-0" id="logsTitle">Activity Logs</h6>
          <div class="modal-sub"><?= htmlspecialchars($periodLabel) ?></div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" id="logsBody"></div>
    </div>
  </div>
</div>

<!-- WORK LOGS MODAL (table + inline add / edit form) -->
<div class="modal fade" id="wlModal" tabindex="-1" data-bs-focus="false">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <div class="me-auto">
          <h6 class="modal-title mb-0" id="wlTitle">Work Logs</h6>
          <div class="modal-sub"><?= htmlspecialchars($periodLabel) ?></div>
        </div>
        <button type="button" class="s-btn addBtn sm me-2" id="wlAddBtn"><i class="bi bi-plus-lg"></i> Add</button>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="wl-form" id="wlForm">
          <div class="wl-form-title" id="wlFormTitle">Add Work Log</div>
          <input type="hidden" id="wlUserId">
          <input type="hidden" id="wlLogId">
          <div class="f-pair">
            <div class="f-g">
              <label for="wlDateStart">Start Date</label>
              <input type="date" id="wlDateStart" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="f-g">
              <label for="wlDateEnd">End Date</label>
              <input type="date" id="wlDateEnd" value="<?= date('Y-m-d') ?>">
            </div>
          </div>
          <div class="f-g">
            <label for="wlTask">Task / Work Done</label>
            <textarea id="wlTask" rows="3" placeholder="e.g. Encoded 20 household records in Barangay Maydolong..."></textarea>
          </div>
          <div class="wl-form-actions">
            <button type="button" class="s-btn sm" id="wlCancelBtn">Cancel</button>
            <button type="button" class="s-btn viewBtn sm" id="wlSaveBtn"><i class="bi bi-check-lg"></i> Save</button>
          </div>
        </div>
        <div class="wl-scroll" id="wlTableHolder"></div>
      </div>
    </div>
  </div>
</div>

<!-- EXPORT MODAL -->
<div class="modal fade" id="exportModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title"><i class="bi bi-file-earmark-excel me-1"></i> Export to Excel</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="f-g">
          <label for="exportTarget">Target</label>
          <select id="exportTarget">
            <option value="all">All Staff / Devices</option>
            <?php foreach ($sessions as $s): ?>
            <option value="<?= $s['session_id'] ?>"><?= htmlspecialchars($s['device_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="f-pair">
          <div class="f-g mb-0">
            <label for="exportDateFrom">From</label>
            <input type="date" id="exportDateFrom" value="<?= htmlspecialchars($dateFrom) ?>">
          </div>
          <div class="f-g mb-0">
            <label for="exportDateTo">To</label>
            <input type="date" id="exportDateTo" value="<?= htmlspecialchars($dateTo) ?>">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="s-btn sm" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="s-btn addBtn sm" id="exportConfirm"><i class="bi bi-download"></i> Export</button>
      </div>
    </div>
  </div>
</div>

<!-- CUSTOM RANGE MODAL -->
<div class="modal fade" id="customModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title"><i class="bi bi-calendar-range me-1"></i> Custom Date Range</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="f-pair">
          <div class="f-g mb-0">
            <label for="customDateFrom">From</label>
            <input type="date" id="customDateFrom" value="<?= htmlspecialchars($dateFrom) ?>">
          </div>
          <div class="f-g mb-0">
            <label for="customDateTo">To</label>
            <input type="date" id="customDateTo" value="<?= htmlspecialchars($dateTo) ?>">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="s-btn sm" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="s-btn viewBtn sm" id="customApply"><i class="bi bi-funnel"></i> Apply</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
(function () {
'use strict';

var STAFF = <?= $staffJson ?>;
var CURRENT_USER_ID = <?= json_encode($currentUserId) ?>;

var STAFF_BY_ID = {};
STAFF.forEach(function (s) { STAFF_BY_ID[s.id] = s; });

var selectedId = null;
var ringChart  = null;

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}
var fmt = function (v) { return Number(v || 0).toLocaleString('en-US'); };
var fitAlert = { width: 'auto', customClass: { popup: 'sp-fit-alert' } };
function alertErr(title, text) { Swal.fire(Object.assign({ icon: 'error', title: title, text: text }, fitAlert)); }

function modal(id) { return bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }

/* ── Avatar: account photo → initials ── */
window.staffImgError = function (img) {
    var span = document.createElement('span');
    span.className = 'ini';
    span.textContent = img.dataset.ini || '?';
    img.replaceWith(span);
};
function avatarHtml(s) {
    if (s.img) {
        return '<img src="' + esc(s.img) + '" alt="" loading="lazy" data-ini="' + esc(s.initials) + '" onerror="staffImgError(this)">';
    }
    return '<span class="ini">' + esc(s.initials) + '</span>';
}

/* ── Staff list ───────────────────────────────────── */
var listBody = document.getElementById('staffListBody');

function cell(cls, n) {
    return '<div class="res-cell ' + cls + (n ? '' : ' zero') + '">' + fmt(n) + '</div>';
}
function itemHtml(s) {
    return '<div class="res-item" data-id="' + s.id + '" tabindex="0" role="button">' +
               '<div class="photo-box">' + avatarHtml(s) + '</div>' +
               '<div class="res-name"><span class="dot ' + (s.online ? 'on' : 'off') + '" title="' + (s.online ? 'Online' : 'Offline') + '"></span>' +
                   '<span class="name-text">' + esc(s.name) + '</span></div>' +
               cell('c-ins', s.ins) + cell('c-upd', s.upd) + cell('c-del', s.del) +
           '</div>';
}

function normalizeText(s) {
    return String(s == null ? '' : s).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
}

var visible = STAFF.slice();

function renderList() {
    var words = normalizeText(document.getElementById('staffSearch').value).split(' ').filter(Boolean);
    visible = STAFF.filter(function (s) {
        var hay = normalizeText(s.name + ' ' + s.username + ' ' + s.role);
        return words.every(function (w) { return hay.indexOf(w) !== -1; });
    });

    listBody.innerHTML = visible.length
        ? visible.map(itemHtml).join('')
        : '<div class="list-empty">No staff found.</div>';
    document.querySelector('#staffList .list-head').style.visibility = visible.length ? '' : 'hidden';

    // Keep the selection if still listed, otherwise fall back to the first row
    if (!visible.some(function (s) { return s.id === selectedId; })) {
        selectedId = visible.length ? visible[0].id : null;
    }
    highlightSelected();
    renderInfo();
    updateOverview();
}

function highlightSelected() {
    listBody.querySelectorAll('.res-item').forEach(function (el) {
        el.classList.toggle('selected', selectedId !== null && String(el.dataset.id) === String(selectedId));
    });
}

function selectStaff(id, fromUser) {
    selectedId = Number(id);
    highlightSelected();
    renderInfo();
    if (fromUser && window.matchMedia('(max-width: 767px)').matches) {
        document.getElementById('infoBox').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

listBody.addEventListener('click', function (e) {
    var item = e.target.closest('.res-item');
    if (item) selectStaff(item.dataset.id, true);
});
listBody.addEventListener('keydown', function (e) {
    var item = e.target.closest('.res-item');
    if (item && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); selectStaff(item.dataset.id, true); }
});

var searchTimer;
document.getElementById('staffSearch').addEventListener('input', function () {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(renderList, 200);
});

/* ── Overview: follows the listed staff ── */
function updateOverview() {
    var t = { online: 0, ins: 0, upd: 0, del: 0, wl: 0 };
    visible.forEach(function (s) {
        t.online += s.online ? 1 : 0; t.ins += s.ins; t.upd += s.upd; t.del += s.del; t.wl += s.wl;
    });
    $('#statStaff').text(fmt(visible.length));
    $('#statIns').text(fmt(t.ins));
    $('#statUpd').text(fmt(t.upd));
    $('#statDel').text(fmt(t.del));
    $('#statWl').text(fmt(t.wl));
}

/* ── Selected staff panel ── */
function renderInfo() {
    var s = selectedId !== null ? STAFF_BY_ID[selectedId] : null;
    var $acts = $('#actRow .act-btn');

    if (!s) {
        $('#infoPhoto').empty().css('display', 'none');
        $('#infoName').text('No staff selected');
        $('#infoMeta').empty();
        $('#ringRow').css('display', 'none');
        $acts.prop('disabled', true);
        return;
    }
    $acts.prop('disabled', false);

    var rows = [
        ['Status', '<span class="dot ' + (s.online ? 'on' : 'off') + ' me-1"></span>' + (s.online ? 'Online' : 'Offline')],
        ['Work logs', esc(s.wl) + (s.wl ? ' <span class="text-muted">(' + esc(s.wl_done) + ' done)</span>' : '')]
    ];

    $('#infoPhoto').html(avatarHtml(s)).css('display', 'flex');
    $('#infoName').text(s.name || '—');
    $('#infoMeta').html(rows.map(function (r) { return '<tr><td>' + r[0] + '</td><td>' + r[1] + '</td></tr>'; }).join(''));

    $('#ringRow').css('display', 'flex');
    $('#mIns').text(fmt(s.ins));
    $('#mUpd').text(fmt(s.upd));
    $('#mDel').text(fmt(s.del));
    $('#ringTotal').text(fmt(s.ins + s.upd + s.del));
    drawRing(s);
}

/* Three concentric rings: each one's share of this staff's period activity */
function drawRing(s) {
    var total = s.ins + s.upd + s.del;
    var pct = function (n) { return total ? Math.round(n / total * 100) : 0; };
    var ins = pct(s.ins), upd = pct(s.upd), del = pct(s.del);
    var GAP = 0.18, RING = 1;

    if (ringChart) ringChart.destroy();
    ringChart = new Chart(document.getElementById('ringCanvas'), {
        type: 'doughnut',
        data: {
            datasets: [
                { data: [ins, 100 - ins], backgroundColor: ['#16a34a', '#d1e7dd'], borderWidth: 0, weight: RING },
                { data: [100], backgroundColor: ['transparent'], borderWidth: 0, weight: GAP },
                { data: [upd, 100 - upd], backgroundColor: ['#ca8a04', '#fff3cd'], borderWidth: 0, weight: RING },
                { data: [100], backgroundColor: ['transparent'], borderWidth: 0, weight: GAP },
                { data: [del, 100 - del], backgroundColor: ['#dc2626', '#f8d7da'], borderWidth: 0, weight: RING }
            ]
        },
        options: {
            cutout: '40%',
            plugins: { legend: { display: false }, tooltip: { enabled: false } },
            animation: { duration: 500 },
            events: []          // display only: no hover / click
        }
    });
}

/* ── Panel buttons / metric cells → modals ── */
$('#actRow').on('click', '.act-btn', function () {
    if (selectedId === null) return;
    var what = $(this).data('open');
    if (what === 'worklogs') openWorkLogs(selectedId);
    else openLogs(selectedId, what);
});

/* ══════════════════════════════════════════════════════════════
   ACTIVITY LOGS MODAL
   ══════════════════════════════════════════════════════════════ */
var logsBody  = document.getElementById('logsBody');
var logsXhr   = null;
var logsState = { id: null, metric: null };

function openLogs(id, metric) {
    logsState.id = id;
    var s = STAFF_BY_ID[id];
    $('#logsTitle').text(({ inserts: 'Inserts', updates: 'Updates', deletes: 'Deletes' }[metric] || 'Activity Logs') + ' — ' + (s ? s.name : ''));
    modal('logsModal').show();
    loadLogs(metric);
}

function destroyLogsTable() {
    var $t = $(logsBody).find('table.sp-log-dt');
    if ($t.length && $.fn.dataTable.isDataTable($t)) $t.DataTable().destroy();
}

function loadLogs(metric) {
    logsState.metric = metric;

    destroyLogsTable();
    logsBody.innerHTML = '<div class="logs-empty">Loading…</div>';
    if (logsXhr) logsXhr.abort();

    var reqFor = logsState.id + ':' + metric;
    logsXhr = new AbortController();
    fetch('', {
        method: 'POST',
        signal: logsXhr.signal,
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'wl_action=get_logs&session_id=' + encodeURIComponent(logsState.id) + '&metric=' + encodeURIComponent(metric)
    })
    .then(function (r) { return r.json(); })
    .then(function (d) {
        if (reqFor !== logsState.id + ':' + logsState.metric) return;   // a newer request took over
        if (!d.ok) {
            logsBody.innerHTML = '<div class="logs-empty">' + esc(d.msg || 'Failed to load logs.') + '</div>';
            return;
        }
        renderLogs(metric, d.rows);
    })
    .catch(function (err) {
        if (err.name === 'AbortError') return;
        console.error('Get logs failed:', err);
        logsBody.innerHTML = '<div class="logs-empty">Server error. Please try again.</div>';
    });
}

function renderLogs(metric, rows) {
    var label = { inserts: 'inserts', updates: 'updates', deletes: 'deletes' }[metric] || 'logs';
    if (!rows.length) {
        logsBody.innerHTML = '<div class="logs-empty">No ' + label + ' recorded for this period.</div>';
        return;
    }

    var html;
    if (metric === 'updates') {
        html = '<table class="table table-bordered table-sm sp-log-dt w-100"><thead><tr>'
            + '<th>Person name</th><th>Address</th><th>ID Type</th><th>ID Number</th><th>When</th><th>Before</th><th>After</th>'
            + '</tr></thead><tbody>'
            + rows.map(function (r) {
                return '<tr>'
                    + '<td>' + esc(r.person_name) + '</td>'
                    + '<td>' + esc(r.address || '') + '</td>'
                    + '<td>' + esc(r.id_type || '—') + '</td>'
                    + '<td>' + esc(r.res_id || '—') + '</td>'
                    + '<td class="text-nowrap">' + esc(r.created_at) + '</td>'
                    + '<td class="before">' + esc(r.before) + '</td>'
                    + '<td class="after">' + esc(r.after) + '</td>'
                    + '</tr>';
            }).join('')
            + '</tbody></table>';
    } else {
        html = '<table class="table table-bordered table-sm sp-log-dt w-100"><thead><tr>'
            + '<th>Person name</th><th>Assistance</th><th>Cash</th><th>Rows</th><th>ID Type</th><th>ID Number</th><th>Address</th><th>Date</th><th>Time</th>'
            + '</tr></thead><tbody>'
            + rows.map(function (r) {
                var parts = String(r.created_at).split(' · ');
                return '<tr>'
                    + '<td>' + (r.record_id != null ? esc(r.person_name) : '') + '</td>'
                    + '<td>' + esc(r.assistance || '—') + '</td>'
                    + '<td>' + esc(r.cash || '—') + '</td>'
                    + '<td>' + esc(r.file_rows != null ? r.file_rows : '—') + '</td>'
                    + '<td>' + esc(r.id_type || '—') + '</td>'
                    + '<td>' + esc(r.res_id || '—') + '</td>'
                    + '<td>' + esc(r.address || '') + '</td>'
                    + '<td class="text-nowrap">' + esc(parts[0] || '') + '</td>'
                    + '<td class="text-nowrap">' + esc(parts[1] || '') + '</td>'
                    + '</tr>';
            }).join('')
            + '</tbody>'
            + '<tfoot><tr><td colspan="8" class="text-end fw-bold">Total</td><td class="fw-bold">' + rows.length + '</td></tr></tfoot>'
            + '</table>';
    }

    logsBody.innerHTML = html;
    $(logsBody).find('table.sp-log-dt').DataTable({
        pageLength: 10,
        lengthChange: false,
        order: [],
        autoWidth: false,
        language: { search: '', searchPlaceholder: 'Filter...' }
    });
}

$('#logsModal').on('hidden.bs.modal', function () {
    if (logsXhr) logsXhr.abort();
    destroyLogsTable();
    logsBody.innerHTML = '';
});

/* ══════════════════════════════════════════════════════════════
   WORK LOGS MODAL
   Each staff's table lives in #spWlTemplates; it is moved (not cloned)
   into the modal while open, so row updates always hit the same node.
   ══════════════════════════════════════════════════════════════ */
var wlTemplates    = document.getElementById('spWlTemplates');
var wlHolder       = document.getElementById('wlTableHolder');
var wlForm         = document.getElementById('wlForm');
var wlFormTitle    = document.getElementById('wlFormTitle');
var userIdInput    = document.getElementById('wlUserId');
var logIdInput     = document.getElementById('wlLogId');
var dateStartInput = document.getElementById('wlDateStart');
var dateEndInput   = document.getElementById('wlDateEnd');
var taskInput      = document.getElementById('wlTask');
var saveBtn        = document.getElementById('wlSaveBtn');
var wlOpenFor      = null;

function todayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

function openWorkLogs(id) {
    wlOpenFor = id;
    var s = STAFF_BY_ID[id];
    $('#wlTitle').text('Work Logs — ' + (s ? s.name : ''));

    while (wlHolder.firstChild) wlTemplates.appendChild(wlHolder.firstChild);
    var tbl = wlTemplates.querySelector('table[data-wl-user="' + id + '"]');
    if (tbl) wlHolder.appendChild(tbl);

    closeWlForm();
    modal('wlModal').show();
}

$('#wlModal').on('hidden.bs.modal', function () {
    while (wlHolder.firstChild) wlTemplates.appendChild(wlHolder.firstChild);
    closeWlForm();
    wlOpenFor = null;
});

function clearErr() { [taskInput, dateStartInput, dateEndInput].forEach(function (el) { el.classList.remove('err'); }); }

function openWlForm(mode, data) {
    clearErr();
    if (mode === 'add') {
        logIdInput.value     = '';
        userIdInput.value    = wlOpenFor;
        taskInput.value      = '';
        dateStartInput.value = todayStr();
        dateEndInput.value   = todayStr();
        wlFormTitle.textContent = 'Add Work Log';
    } else {
        logIdInput.value     = data.id;
        userIdInput.value    = data.ownerUser;
        taskInput.value      = data.task;
        dateStartInput.value = data.dateStart;
        dateEndInput.value   = data.dateEnd;
        wlFormTitle.textContent = 'Edit Work Log';
    }
    wlForm.classList.add('open');
    setTimeout(function () { taskInput.focus(); }, 50);
}
function closeWlForm() { wlForm.classList.remove('open'); clearErr(); }

document.getElementById('wlAddBtn').addEventListener('click', function () { openWlForm('add'); });
document.getElementById('wlCancelBtn').addEventListener('click', closeWlForm);

document.addEventListener('click', function (e) {
    var btn = e.target.closest('.sp-wl-edit');
    if (btn) openWlForm('edit', btn.dataset);
});

/* ── Device key: skip the prompt for your own logs ── */
function withDeviceKey(ownerUserId, onConfirm) {
    if (CURRENT_USER_ID && String(ownerUserId) === String(CURRENT_USER_ID)) { onConfirm(''); return; }
    Swal.fire({
        title: 'Device Verification',
        text: 'Enter the device key to continue.',
        input: 'text',
        inputPlaceholder: 'XX-XX',
        inputAttributes: {
            autocapitalize: 'characters', autocorrect: 'off', spellcheck: 'false',
            style: 'letter-spacing:0.2em; font-family:monospace; font-size:1.2em; text-align:center;'
        },
        showCancelButton: true,
        confirmButtonText: 'Verify',
        confirmButtonColor: '#2631fd',
        didOpen: function () {
            Swal.getInput().addEventListener('input', function () {
                var raw = this.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase().substring(0, 4);
                this.value = raw.length > 2 ? raw.substring(0, 2) + '-' + raw.substring(2) : raw;
            });
        },
        inputValidator: function (v) {
            if (!v) return 'Device key is required.';
            if (v.replace(/-/g, '').length < 4) return 'Please enter a complete 4-character key (e.g. 2C-33).';
        }
    }).then(function (r) { if (r.isConfirmed) onConfirm(r.value); });
}

function post(body) {
    return fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    }).then(function (r) { return r.json(); });
}
function qs(obj) {
    return Object.keys(obj).map(function (k) { return k + '=' + encodeURIComponent(obj[k]); }).join('&');
}
function rowsById(id) { return document.querySelectorAll('.sp-wl-row[data-id="' + id + '"]'); }

/* Keep list / panel / overview counts in sync after work-log changes */
function bumpWl(userId, dTotal, dDone) {
    var s = STAFF_BY_ID[userId];
    if (!s) return;
    s.wl = Math.max(0, s.wl + dTotal);
    s.wl_done = Math.max(0, s.wl_done + dDone);
    if (String(selectedId) === String(userId)) renderInfo();
    updateOverview();
}

/* ── Live timeline ── */
function computeElapsedPctLive(startStr, endStr) {
    var start = new Date(startStr + 'T00:00:00');
    var end   = new Date(endStr + 'T23:59:59');
    var now   = new Date();
    if (now <= start) return 0;
    if (now >= end) return 100;
    return Math.max(0, Math.min(100, (now - start) / (end - start) * 100));
}
function tickTimeline(div) {
    var start = div.dataset.start, end = div.dataset.end;
    if (!start || !end) return;
    var row = div.closest('.sp-wl-row');
    var fb  = row ? row.querySelector('.sp-wl-finish-btn') : null;
    if (fb && fb.dataset.currentStatus === 'done') {
        div.style.background = '#16a34a';
        div.textContent = 'Finished';
        return;
    }
    var pct = computeElapsedPctLive(start, end);
    div.dataset.elapsedPct = pct;
    if (pct >= 100) {
        div.style.background = '#dc2626';
        div.textContent = 'Overdue';
    } else {
        var r = Math.floor(pct);
        div.style.background = 'linear-gradient(to right, #eab308 0%, #eab308 ' + r + '%, #f1f5f9 ' + r + '%)';
        div.textContent = r + '%';
    }
}
function tickAllTimelines() { document.querySelectorAll('.sp-wl-timeline-solid').forEach(tickTimeline); }
tickAllTimelines();
setInterval(function () {
    // Only the open modal's rows are visible; hidden ones refresh on open
    wlHolder.querySelectorAll('.sp-wl-timeline-solid').forEach(tickTimeline);
}, 1000);
$('#wlModal').on('show.bs.modal', tickAllTimelines);

/* ── Row builders ── */
function buildRowHtml(log) {
    return '<td class="wl-task-cell">' + esc(log.task) + '</td>' +
        '<td><button type="button" class="sp-wl-finish-btn" data-id="' + log.id + '" data-current-status="in_progress" title="Mark as finished"><i class="bi bi-check-lg"></i></button></td>' +
        '<td><span class="sp-wl-status-icon wl-in_progress">⏳</span></td>' +
        '<td class="wl-date-cell"><div class="sp-wl-timeline-solid" data-elapsed-pct="' + log.elapsed_pct + '" data-start="' + esc(log.date_start) + '" data-end="' + esc(log.date_end) + '" style="' + esc(log.tl_style) + '">' + esc(log.tl_content) + '</div></td>' +
        '<td class="wl-range-cell">' + esc(log.range_label) + '</td>' +
        '<td><button type="button" class="sp-wl-edit" data-id="' + log.id + '" data-task="' + esc(log.task) + '" data-date-start="' + esc(log.date_start) + '" data-date-end="' + esc(log.date_end) + '" data-owner-user="' + log.user_id + '" title="Edit"><i class="bi bi-pencil"></i></button></td>' +
        '<td><button type="button" class="sp-wl-del" data-id="' + log.id + '" title="Delete"><i class="bi bi-x-lg"></i></button></td>';
}

function insertWorkLogRow(log) {
    document.querySelectorAll('.sp-wl-tbody[data-user-id="' + log.user_id + '"]').forEach(function (tbody) {
        var empty = tbody.querySelector('.sp-wl-empty-row');
        if (empty) empty.remove();
        var tr = document.createElement('tr');
        tr.className = 'sp-wl-row';
        tr.dataset.id = log.id;
        tr.dataset.ownerUser = log.user_id;
        tr.innerHTML = buildRowHtml(log);
        tbody.insertBefore(tr, tbody.firstChild);
        tickTimeline(tr.querySelector('.sp-wl-timeline-solid'));
    });
}

function updateWorkLogRow(log) {
    rowsById(log.id).forEach(function (row) {
        row.querySelector('.wl-task-cell').textContent  = log.task;
        row.querySelector('.wl-range-cell').textContent = log.range_label;
        var eb = row.querySelector('.sp-wl-edit');
        if (eb) { eb.dataset.task = log.task; eb.dataset.dateStart = log.date_start; eb.dataset.dateEnd = log.date_end; }
        var tl = row.querySelector('.sp-wl-timeline-solid');
        if (tl) {
            tl.dataset.start = log.date_start;
            tl.dataset.end   = log.date_end;
            tl.style.cssText = log.tl_style;
            tl.textContent   = log.tl_content;
            tickTimeline(tl);
        }
    });
}

/* ── Save (add / edit) ── */
saveBtn.addEventListener('click', function () {
    var task = taskInput.value.trim();
    var bad  = false;
    clearErr();
    if (!task)                  { taskInput.classList.add('err'); bad = true; }
    if (!dateStartInput.value)  { dateStartInput.classList.add('err'); bad = true; }
    if (!dateEndInput.value)    { dateEndInput.classList.add('err'); bad = true; }
    if (dateStartInput.value && dateEndInput.value && dateEndInput.value < dateStartInput.value) {
        dateStartInput.classList.add('err'); dateEndInput.classList.add('err'); bad = true;
    }
    if (bad) return;

    var editingId = logIdInput.value;
    var isEdit    = !!editingId;
    var ownerId   = userIdInput.value;
    if (isEdit) {
        var existing = document.querySelector('.sp-wl-row[data-id="' + editingId + '"]');
        if (existing) ownerId = existing.dataset.ownerUser;
    }

    withDeviceKey(ownerId, function (deviceKey) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';

        var body = isEdit
            ? qs({ wl_action: 'edit', id: editingId, date_start: dateStartInput.value, date_end: dateEndInput.value, task: task, device_key: deviceKey })
            : qs({ wl_action: 'add', user_id: ownerId, date_start: dateStartInput.value, date_end: dateEndInput.value, task: task, device_key: deviceKey });

        post(body).then(function (d) {
            if (!d.ok) { alertErr('Verification Failed', d.msg || 'Invalid device key.'); return; }
            if (isEdit) {
                updateWorkLogRow(d.log);
                closeWlForm();
                Swal.fire(Object.assign({ icon: 'success', title: 'Updated!', timer: 900, showConfirmButton: false }, fitAlert));
            } else {
                insertWorkLogRow(d.log);
                bumpWl(d.log.user_id, 1, 0);
                // Keep the form open with the same dates; clear only the task for the next entry
                taskInput.value = '';
                taskInput.focus();
                Swal.fire(Object.assign({ icon: 'success', title: 'Saved!', timer: 900, showConfirmButton: false }, fitAlert));
            }
        }).catch(function (err) {
            console.error('Save work log failed:', err);
            alertErr(isEdit ? 'Update Failed' : 'Save Failed', 'Server returned an unexpected response.');
        }).finally(function () {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i class="bi bi-check-lg"></i> Save';
        });
    });
});

/* ── Finish toggle ── */
document.addEventListener('click', function (e) {
    var btn = e.target.closest('.sp-wl-finish-btn');
    if (!btn) return;
    var logId     = btn.dataset.id;
    var wasDone   = btn.dataset.currentStatus === 'done';
    var newStatus = wasDone ? 'in_progress' : 'done';
    var ownerId   = btn.closest('.sp-wl-row').dataset.ownerUser;

    withDeviceKey(ownerId, function (deviceKey) {
        post(qs({ wl_action: 'set_status', id: logId, status: newStatus, device_key: deviceKey }))
        .then(function (d) {
            if (!d.ok) { alertErr('Verification Failed', d.msg || 'Invalid device key.'); return; }
            var done = d.status === 'done';
            rowsById(logId).forEach(function (row) {
                var b = row.querySelector('.sp-wl-finish-btn');
                b.dataset.currentStatus = d.status;
                b.classList.toggle('is-done', done);
                b.title = done ? 'Finished' : 'Mark as finished';
                var icon = row.querySelector('.sp-wl-status-icon');
                if (icon) {
                    icon.className = 'sp-wl-status-icon ' + (done ? 'wl-done' : 'wl-in_progress');
                    icon.textContent = done ? '✓' : '⏳';
                }
                var tl = row.querySelector('.sp-wl-timeline-solid');
                if (tl) tickTimeline(tl);
            });
            if (done !== wasDone) bumpWl(ownerId, 0, done ? 1 : -1);
        })
        .catch(function (err) {
            console.error('Status update failed:', err);
            alertErr('Update Failed', 'Server returned an unexpected response.');
        });
    });
});

/* ── Delete ── */
document.addEventListener('click', function (e) {
    var delBtn = e.target.closest('.sp-wl-del');
    if (!delBtn) return;
    var logId   = delBtn.dataset.id;
    var row     = delBtn.closest('.sp-wl-row');
    var ownerId = row.dataset.ownerUser;
    var fb      = row.querySelector('.sp-wl-finish-btn');
    var wasDone = !!fb && fb.dataset.currentStatus === 'done';

    Swal.fire(Object.assign({
        icon: 'warning',
        title: 'Delete this log?',
        text: 'This cannot be undone.',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#dc2626'
    }, fitAlert)).then(function (result) {
        if (!result.isConfirmed) return;
        withDeviceKey(ownerId, function (deviceKey) {
            post(qs({ wl_action: 'delete', id: logId, device_key: deviceKey }))
            .then(function (d) {
                if (!d.ok) { alertErr('Verification Failed', d.msg || 'Invalid device key.'); return; }
                rowsById(logId).forEach(function (r) {
                    var tbody = r.closest('.sp-wl-tbody');
                    r.remove();
                    if (tbody && !tbody.querySelector('.sp-wl-row')) {
                        var tr = document.createElement('tr');
                        tr.className = 'sp-wl-empty-row';
                        tr.innerHTML = '<td colspan="7" class="sp-wl-empty">No work logs for this period.</td>';
                        tbody.appendChild(tr);
                    }
                });
                if (String(logIdInput.value) === String(logId)) closeWlForm();
                bumpWl(ownerId, -1, wasDone ? -1 : 0);
            })
            .catch(function (err) {
                console.error('Delete work log failed:', err);
                alertErr('Delete Failed', 'Server returned an unexpected response.');
            });
        });
    });
});

/* ══════════════════════════════════════════════════════════════
   FILTERS: period select, custom range, export
   ══════════════════════════════════════════════════════════════ */
var periodSel = document.getElementById('periodSelect');
var customApplied = false;

periodSel.addEventListener('change', function () {
    if (this.value === 'custom') {
        customApplied = false;
        modal('customModal').show();
        return;
    }
    window.location.href = '?' + new URLSearchParams({ period: this.value }).toString();
});

// Closing the custom modal without applying puts the select back
$('#customModal').on('hidden.bs.modal', function () {
    if (!customApplied) periodSel.value = periodSel.dataset.current || 'month';
});

document.getElementById('customApply').addEventListener('click', function () {
    var from = document.getElementById('customDateFrom').value;
    var to   = document.getElementById('customDateTo').value;
    if (!from || !to) { alertErr('Missing Dates', 'Please select both From and To dates.'); return; }
    if (to < from)    { alertErr('Invalid Range', 'The To date must be after the From date.'); return; }
    customApplied = true;
    window.location.href = '?' + new URLSearchParams({ period: 'custom', date_from: from, date_to: to }).toString();
});

document.getElementById('openExport').addEventListener('click', function () {
    var sel = document.getElementById('exportTarget');
    sel.value = (selectedId !== null && sel.querySelector('option[value="' + selectedId + '"]')) ? String(selectedId) : 'all';
    modal('exportModal').show();
});

document.getElementById('exportConfirm').addEventListener('click', function () {
    var from = document.getElementById('exportDateFrom').value;
    var to   = document.getElementById('exportDateTo').value;
    if (!from || !to) { alertErr('Missing Dates', 'Please select both From and To dates.'); return; }
    if (to < from)    { alertErr('Invalid Range', 'The To date must be after the From date.'); return; }
    window.location.href = '?' + new URLSearchParams({
        export: 'excel',
        target: document.getElementById('exportTarget').value,
        exp_date_from: from,
        exp_date_to: to
    }).toString();
    modal('exportModal').hide();
});

/* ── Init ── */
renderList();

})();
</script>
</body>
</html>