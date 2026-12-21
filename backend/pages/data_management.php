<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ────────────────────────────────
   ORDER OF ASSISTANCE / ASSISTANCE TYPE (AJAX, admin only)
   GET  ?order_api=programs|types            → { ok, ids: [top … bottom] }
   POST ?order_api=programs|types  ids=3,1,2 → saves sort_order 1, 2, 3 …
   Answered before header.php, so the reply is clean JSON.
──────────────────────────────── */
if (isset($_GET['order_api'])) {
    require_once __DIR__ . '/../../includes/config.php';
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a); exit; };

    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') $out(['ok' => false, 'msg' => 'Admins only.'], 403);
    $table = ['programs' => 'programs', 'types' => 'assistance_types'][$_GET['order_api']] ?? null;
    if (!$table) $out(['ok' => false, 'msg' => 'Unknown list.'], 400);

    $db = getDB();
    try { $db->query("SELECT sort_order FROM `$table` LIMIT 1"); }
    catch (Throwable $e) {
        try { $db->exec("ALTER TABLE `$table` ADD COLUMN sort_order INT NOT NULL DEFAULT 0"); }
        catch (Throwable $e2) { error_log("order_api $table: " . $e2->getMessage()); $out(['ok' => false, 'msg' => 'The order cannot be saved for this list.'], 500); }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) $out(['ok' => false, 'msg' => 'Your session expired. Reload the page.'], 403);
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))))));
        if (!$ids) $out(['ok' => false, 'msg' => 'Nothing to reorder.'], 400);
        try {
            $db->beginTransaction();
            $st = $db->prepare("UPDATE `$table` SET sort_order = ? WHERE id = ?");
            foreach ($ids as $i => $id) $st->execute([$i + 1, $id]);
            $db->commit();
            $out(['ok' => true]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log("order_api $table save: " . $e->getMessage());
            $out(['ok' => false, 'msg' => 'Could not save the order. Please try again.'], 500);
        }
    }
    // 0 = not placed yet (new ones) → first, newest on top (same as the list shows them)
    $ids = $db->query("SELECT id FROM `$table` ORDER BY sort_order ASC, id DESC")->fetchAll(PDO::FETCH_COLUMN);
    $out(['ok' => true, 'ids' => array_map('intval', $ids)]);
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/lists.php';

$pdo = getDB();

/* ────────────────────────────────
   AUTH GUARD
──────────────────────────────── */
if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('
        <!DOCTYPE html>
        <html><head>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        </head><body class="d-flex align-items-center justify-content-center vh-100 bg-light">
        <div class="text-center">
            <i class="bi bi-shield-lock-fill text-danger" style="font-size:5rem;"></i>
            <h2 class="fw-bold mt-3">Access Denied</h2>
            <p class="fs-5 text-muted">This page is for Admins only.</p>
            <a href="index.php" class="btn btn-primary mt-2">Go to Dashboard</a>
        </div>
        </body></html>
    ');
}

$allowedRoles = ['viewer', 'encoder', 'admin'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }
}

function handleImageUpload(array $file): string {
    if ($file['error'] === UPLOAD_ERR_NO_FILE) return '';
    if ($file['error'] !== UPLOAD_ERR_OK) throw new Exception("Upload failed. Error code: " . $file['error']);
    if ($file['size'] > 2 * 1024 * 1024) throw new Exception("Image must be less than 2MB.");

    $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        throw new Exception("Only JPG, PNG, and WEBP allowed.");
    }

    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mimeType, $allowedMimeTypes, true)) {
        throw new Exception("Invalid file content detected.");
    }

    $uploadDir = __DIR__ . '/../../assets/account-img/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

    $newFilename = bin2hex(random_bytes(16)) . '.' . $extension;
    $destination = $uploadDir . $newFilename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new Exception("Failed to save uploaded file.");
    }

    return $newFilename;
}

/** Generates a unique XX-XX hex device key for qr_device_keys. */
function generateDeviceKey(PDO $pdo): string {
    do {
        $key = sprintf('%02X-%02X', random_int(0, 255), random_int(0, 255));
        $stmt = $pdo->prepare("SELECT id FROM qr_device_keys WHERE device_key = ?");
        $stmt->execute([$key]);
    } while ($stmt->fetch());
    return $key;
}

function timeAgo(?string $datetime): string {
    if (!$datetime) return '—';
    $diff = time() - strtotime($datetime);
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60)   . 'm ago';
    if ($diff < 86400)  return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400). 'd ago';
    return date('M j, Y', strtotime($datetime));
}

$myUserId = (int) $_SESSION['user_id'];

/** Confirms the acting admin's own current password before any data-altering action. */
$verifyAdmin = function (string $provided) use ($pdo, $myUserId): bool {
    if ($provided === '') return false;
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$myUserId]);
    $admin = $stmt->fetch();
    return $admin && password_verify($provided, $admin['password']);
};

$message      = '';
$messageType  = '';
$selectUserId = 0;   // which account the right-hand panel should show after a reload

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verifyCsrf();
    $action = $_POST['action'] ?? '';

    /* ────────────────────────────────
       USER MANAGEMENT ACTIONS
    ──────────────────────────────── */
    if ($action === 'create_user') {
        $newUsername   = trim($_POST['username']      ?? '');
        $newPassword   = $_POST['password']           ?? '';
        $firstName     = trim($_POST['first_name']    ?? '');
        $lastName      = trim($_POST['last_name']     ?? '');
        $address       = trim($_POST['address']       ?? '');
        $cellphoneNo   = trim($_POST['cellphone_no']  ?? '');
        $email         = trim($_POST['email']         ?? '');
        $newRole       = in_array($_POST['role'] ?? '', $allowedRoles, true) ? $_POST['role'] : 'viewer';
        $adminPassword = $_POST['admin_password']     ?? '';

        if ($verifyAdmin($adminPassword)) {
            try {
                $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                $checkStmt->execute([$newUsername]);
                if ($checkStmt->fetch()) throw new Exception("Username already taken.");
                if (strlen($newPassword) < 6) throw new Exception("Password must be at least 6 characters.");

                $imageFilename  = isset($_FILES['profile_image']) ? handleImageUpload($_FILES['profile_image']) : '';
                $hashedPassword = password_hash($newPassword, PASSWORD_BCRYPT);

                $insertStmt = $pdo->prepare(
                    "INSERT INTO users (username, password, first_name, last_name, profile_image, address, cellphone_no, email, role, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)"
                );
                $insertStmt->execute([
                    $newUsername, $hashedPassword, $firstName,
                    $lastName, $imageFilename ?: null, $address, $cellphoneNo, $email, $newRole,
                ]);
                $selectUserId = (int) $pdo->lastInsertId();
                $message     = "User '@" . htmlspecialchars($newUsername) . "' created successfully!";
                $messageType = "success";
            } catch (Exception $e) {
                $message     = "Error: " . $e->getMessage();
                $messageType = "danger";
            }
        } else {
            $message     = "Authorization Failed! Incorrect admin password.";
            $messageType = "danger";
        }
    }

    if ($action === 'update_user') {
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
        if (!$userId) {
            $message = "Invalid user ID."; $messageType = "danger";
        } else {
            $selectUserId  = $userId;
            $newUsername   = trim($_POST['new_username']  ?? '');
            $firstName     = trim($_POST['first_name']    ?? '');
            $lastName      = trim($_POST['last_name']     ?? '');
            $address       = trim($_POST['address']       ?? '');
            $cellphoneNo   = trim($_POST['cellphone_no']  ?? '');
            $email         = trim($_POST['email']         ?? '');
            $newRole       = in_array($_POST['role'] ?? '', $allowedRoles, true) ? $_POST['role'] : 'viewer';
            $isActive      = isset($_POST['is_active']) ? 1 : 0;
            $newPassword   = trim($_POST['new_password']  ?? '');
            $adminPassword = $_POST['admin_password']     ?? '';

            if ($verifyAdmin($adminPassword)) {
                try {
                    $targetStmt = $pdo->prepare("SELECT role, profile_image, username FROM users WHERE id = ?");
                    $targetStmt->execute([$userId]);
                    $targetUser = $targetStmt->fetch();
                    if (!$targetUser) throw new Exception("User not found.");

                    if (!empty($newUsername) && $newUsername !== $targetUser['username']) {
                        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
                        $checkStmt->execute([$newUsername, $userId]);
                        if ($checkStmt->fetch()) {
                            throw new Exception("Username '@" . htmlspecialchars($newUsername) . "' is already taken.");
                        }
                    }
                    $finalUsername = !empty($newUsername) ? $newUsername : $targetUser['username'];

                    if ($targetUser['role'] === 'admin' && ($newRole !== 'admin' || !$isActive)) {
                        $countStmt = $pdo->prepare(
                            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id != ?"
                        );
                        $countStmt->execute([$userId]);
                        if ((int)$countStmt->fetchColumn() === 0) {
                            throw new Exception("Cannot demote or disable the last active admin.");
                        }
                    }

                    $imageFilename = $targetUser['profile_image'] ?? '';
                    if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] !== UPLOAD_ERR_NO_FILE) {
                        $newFile = handleImageUpload($_FILES['profile_image']);
                        if (!empty($imageFilename) && file_exists(__DIR__ . '/../../assets/account-img/' . $imageFilename)) {
                            @unlink(__DIR__ . '/../../assets/account-img/' . $imageFilename);
                        }
                        $imageFilename = $newFile;
                    }

                    if (!empty($newPassword)) {
                        if (strlen($newPassword) < 6) throw new Exception("Password must be at least 6 characters.");

                        $pdo->prepare(
                            "UPDATE users SET username=?, first_name=?, last_name=?, profile_image=?,
                             address=?, cellphone_no=?, email=?, role=?, is_active=?, password=? WHERE id=?"
                        )->execute([
                            $finalUsername, $firstName, $lastName, $imageFilename ?: null,
                            $address, $cellphoneNo, $email, $newRole, $isActive,
                            password_hash($newPassword, PASSWORD_BCRYPT),
                            $userId,
                        ]);
                        $message = "User updated (password changed)!";
                    } else {
                        $pdo->prepare(
                            "UPDATE users SET username=?, first_name=?, last_name=?, profile_image=?,
                             address=?, cellphone_no=?, email=?, role=?, is_active=? WHERE id=?"
                        )->execute([
                            $finalUsername, $firstName, $lastName, $imageFilename ?: null,
                            $address, $cellphoneNo, $email, $newRole, $isActive, $userId,
                        ]);
                        $message = "User updated successfully!";
                    }
                    $messageType = "success";
                } catch (Exception $e) {
                    $message     = "Error: " . $e->getMessage();
                    $messageType = "danger";
                }
            } else {
                $message     = "Authorization Failed! Incorrect admin password.";
                $messageType = "danger";
            }
        }
    }

    if ($action === 'delete_user') {
        $userId        = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
        $adminPassword = $_POST['admin_password'] ?? '';

        if (!$userId) {
            $message = "Invalid user ID."; $messageType = "danger";
        } elseif (!$verifyAdmin($adminPassword)) {
            $selectUserId = $userId;
            $message      = "Authorization Failed! Incorrect admin password.";
            $messageType  = "danger";
        } else {
            try {
                if ($userId === $myUserId) {
                    throw new Exception("You cannot delete your own account.");
                }

                $targetStmt = $pdo->prepare("SELECT role, is_active, profile_image, username FROM users WHERE id = ?");
                $targetStmt->execute([$userId]);
                $targetUser = $targetStmt->fetch();
                if (!$targetUser) throw new Exception("User not found.");

                if ($targetUser['role'] === 'admin' && (int)$targetUser['is_active'] === 1) {
                    $countStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id != ?"
                    );
                    $countStmt->execute([$userId]);
                    if ((int)$countStmt->fetchColumn() === 0) {
                        throw new Exception("Cannot delete the last active admin.");
                    }
                }

                $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);

                if (!empty($targetUser['profile_image'])) {
                    $imgPath = __DIR__ . '/../../assets/account-img/' . $targetUser['profile_image'];
                    if (is_file($imgPath)) @unlink($imgPath);
                }

                $message     = "User '@" . htmlspecialchars($targetUser['username']) . "' deleted.";
                $messageType = "success";
            } catch (PDOException $e) {
                $selectUserId = $userId;
                $message      = "This account is linked to other records and can't be deleted. Disable it instead.";
                $messageType  = "danger";
            } catch (Exception $e) {
                $selectUserId = $userId;
                $message      = "Error: " . $e->getMessage();
                $messageType  = "danger";
            }
        }
    }

    /* ────────────────────────────────
       DEVICE KEY ACTIONS
       (every one requires the acting admin's own current password)
    ──────────────────────────────── */
    $dataAlteringActions = ['create_device_key', 'update_device_key', 'delete_device_key'];

    if (in_array($action, $dataAlteringActions, true)) {
        $adminPassword = $_POST['admin_password'] ?? '';

        if (!$verifyAdmin($adminPassword)) {
            $message     = "Authorization Failed! Incorrect admin password.";
            $messageType = "danger";
        } else {

            if ($action === 'create_device_key') {
                $deviceName = trim($_POST['device_name'] ?? '');
                try {
                    $newKey = generateDeviceKey($pdo);
                    $pdo->prepare("
                        INSERT INTO qr_device_keys (device_key, device_name)
                        VALUES (?, ?)
                    ")->execute([$newKey, $deviceName ?: null]);
                    $message     = "Device key '" . $newKey . "' created.";
                    $messageType = "success";
                } catch (Exception $e) {
                    $message     = "Error: " . $e->getMessage();
                    $messageType = "danger";
                }
            }

            if ($action === 'update_device_key') {
                $keyId      = filter_input(INPUT_POST, 'key_id', FILTER_VALIDATE_INT);
                $deviceName = trim($_POST['device_name'] ?? '');
                $deviceKey  = strtoupper(trim($_POST['device_key'] ?? ''));

                if (!$keyId) {
                    $message = "Invalid device key."; $messageType = "danger";
                } elseif ($deviceKey === '') {
                    $message = "Device key cannot be empty."; $messageType = "danger";
                } elseif (!preg_match('/^[0-9A-F]{2}-[0-9A-F]{2}$/', $deviceKey)) {
                    $message = "Device key must be in the format XX-XX (hex)."; $messageType = "danger";
                } else {
                    try {
                        $dupCheck = $pdo->prepare("SELECT id FROM qr_device_keys WHERE device_key = ? AND id != ?");
                        $dupCheck->execute([$deviceKey, $keyId]);
                        if ($dupCheck->fetch()) throw new Exception("That device key is already in use.");

                        $pdo->prepare("
                            UPDATE qr_device_keys
                            SET device_key = ?, device_name = ?
                            WHERE id = ?
                        ")->execute([$deviceKey, $deviceName ?: null, $keyId]);
                        $message     = "Device key updated.";
                        $messageType = "success";
                    } catch (Exception $e) {
                        $message     = "Error: " . $e->getMessage();
                        $messageType = "danger";
                    }
                }
            }

            if ($action === 'delete_device_key') {
                $keyId = filter_input(INPUT_POST, 'key_id', FILTER_VALIDATE_INT);
                if (!$keyId) {
                    $message = "Invalid device key."; $messageType = "danger";
                } else {
                    try {
                        $pdo->prepare("DELETE FROM qr_device_keys WHERE id = ?")->execute([$keyId]);
                        $message     = "Device key deleted.";
                        $messageType = "success";
                    } catch (Exception $e) {
                        $message     = "Error: " . $e->getMessage();
                        $messageType = "danger";
                    }
                }
            }
        }
    }
}

/* ────────────────────────────────
   DATA FETCH
──────────────────────────────── */
$users     = $pdo->query("SELECT id, username, first_name, last_name, profile_image, address, cellphone_no, email, role, is_active FROM users ORDER BY id ASC")->fetchAll();
$csrfToken = htmlspecialchars($_SESSION['csrf_token']);
$imgBase   = '/assets/account-img/';

$deviceKeys = $pdo->query("
    SELECT id, device_key, device_name, created_at
    FROM qr_device_keys
    ORDER BY created_at DESC
")->fetchAll();

/* ── Counts for the Assistance dropdown (null = table missing, pill hidden) ── */
$programCount = $typeCount = null;
try { $programCount = (int) $pdo->query("SELECT COUNT(*) FROM programs")->fetchColumn(); }        catch (Throwable $e) {}
try { $typeCount    = (int) $pdo->query("SELECT COUNT(*) FROM assistance_types")->fetchColumn(); } catch (Throwable $e) {}

/* ── Editable dropdown lists (Lists tab) ── */
ensureListTable($pdo);
$listAll = [];
foreach (LIST_META as $k => $m) {
    $st = $pdo->prepare("SELECT id, value FROM list_options WHERE list_key = ? ORDER BY sort_order, id");
    $st->execute([$k]);
    $listAll[$k] = $st->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household — Admin Dashboard</title>

<link rel="icon" type="image" href="/assets/logo/mcl-cares-lg.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/2.0.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
* { font-family: var(--font); }
body { background: #f6f7fb; font-size: .92rem; line-height: 1.6; color: var(--ink); -webkit-font-smoothing: antialiased; }
.swal2-container { z-index: 99999 !important; }
.swal2-actions { border-top: none; justify-content: center; }

/* ── Dashboard tabs (underline style; the line stops at the content edges) ── */
.dash-tabs { background: #fff; position: sticky; top: 0; z-index: 1020; padding-top: 18px; }
#dashTabNav { border-bottom: 1px solid #dcdcde; gap: 4px; flex-wrap: nowrap; align-items: flex-end; }
/* Each tab item is a flex box (no inline baseline gap under the button),
   pulled down 1px so the blue underline lies exactly on the grey line */
#dashTabNav > li { display: flex; margin-bottom: -1px; }
.dash-tabs .nav-link {
    display: flex; align-items: center; gap: 8px;
    border: 0; border-bottom: 1px solid transparent; margin: 0;   /* 1px = same as the grey line */
    border-radius: 0; background: transparent;
    color: #6b6a66; font-weight: 600; font-size: .9rem; padding: 12px 16px;
    white-space: nowrap; transition: color .15s, border-color .15s;
}
.dash-tabs .nav-link:hover:not(.active) { color: #1e1e1e; }
.dash-tabs .nav-link.active { color: #2631fd; border-bottom-color: #2631fd; background: transparent; }

/* Count pill next to a tab label */
/* Count: number centered in a circle (stretches into a pill only for 3+ digits) */
.tab-count { display: inline-grid; place-items: center; box-sizing: border-box; min-width: 22px; height: 22px; padding: 0 4px; border-radius: 999px; background: #e4e6ff; color: #2631fd; font-size: .7rem; font-weight: 700; line-height: 1; font-variant-numeric: tabular-nums; text-align: center; }

/* Assistance dropdown in the tab bar */
.dash-tabs .dropdown-toggle::after { margin-left: 2px; vertical-align: middle; }
.dash-tabs .dropdown { position: relative; }
.dash-dropdown { position: absolute; top: 100%; left: 0; z-index: 1030; border-radius: 0; border: 1px solid #dcdcde; box-shadow: 0 6px 18px rgba(0,0,0,.08); padding: 0 !important; margin-top: 0 !important; min-width: 220px; }
.dash-dropdown .dropdown-item { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-weight: 600; font-size: .9rem; color: #6b6a66; padding: 10px 16px; }
.dash-dropdown .dropdown-item:hover { background: #f6f7f7; color: #1e1e1e; }
.dash-dropdown .dropdown-item.active,
.dash-dropdown .dropdown-item:active { background: transparent; color: #2631fd; }

@media (max-width: 767px) {
    #dashTabNav { overflow-x: auto; scrollbar-width: none; }
    #dashTabNav::-webkit-scrollbar { display: none; }
}

/* ── Top bar (Add New User sits top-right, above the panel) ── */
.top-bar { display: flex; justify-content: flex-end; align-items: center; margin-bottom: 14px; flex-wrap: wrap; gap: 10px; }

/* ── Add buttons ── */
.btn-add-user { background: #0073ea; border: none; color: #fff; border-radius: 0; padding: 4px 18px; font-size: 1rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: background .15s; }
.btn-add-user:hover { background: #0060c0; }
.btn-add-key { background: #6b3fa0; border: none; color: #fff; border-radius: 0; padding: 4px 18px; font-size: .9rem; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: background .15s; }
.btn-add-key:hover { background: #582f87; }

/* ── Section heading ── */
.section-heading { font-size: 1rem; font-weight: 700; color: #323338; margin: 24px 0 10px; display: flex; align-items: center; justify-content: space-between; }

/* ── Table wrapper ── */
.table-wrapper { background: #fff; border: 1px solid #e0e0e0; border-radius: 0; overflow: hidden; }

/* ══ Accounts: list (left) + edit panel (right) ══ */
.acct-grid { display: grid; grid-template-columns: minmax(0, 400px) minmax(0, 1fr); gap: 20px; align-items: start; }
.acct-list { max-height: calc(100vh - 220px); overflow-y: auto; }
.acct-panel { background: #fff; border: 1px solid #e0e0e0; border-radius: 0; padding: 16px 18px; position: sticky; top: 72px; }

/* ── Users table (Name | Action) ── */
.users-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
.users-table thead th { padding: 10px 14px; font-weight: 700; color: #000; background-color: #fff; border-bottom: 1px solid #e6e9ef; text-align: left; font-size: .76rem; letter-spacing: .06em; text-transform: uppercase; white-space: nowrap; position: sticky; top: 0; z-index: 1; }
.users-table thead th:last-child { text-align: center; width: 90px; border-left: 0; }
.users-table tbody tr { border-bottom: 1px solid #f0f1f3; transition: background .1s; cursor: pointer; }
.users-table tbody tr:last-child { border-bottom: none; }
.users-table tbody tr:hover { background: #f7f8fc; }
.users-table tbody tr.selected, .users-table tbody tr.selected:hover { background: transparent; }
.users-table tbody tr.selected td { box-shadow: inset 0 1px 0 #0073ea, inset 0 -1px 0 #0073ea; }
.users-table tbody tr.selected td:first-child { box-shadow: inset 1px 0 0 #0073ea, inset 0 1px 0 #0073ea, inset 0 -1px 0 #0073ea; }
.users-table tbody tr.selected td:last-child  { box-shadow: inset -1px 0 0 #0073ea, inset 0 1px 0 #0073ea, inset 0 -1px 0 #0073ea; }
.users-table td { padding: 10px 14px; vertical-align: middle; color: #323338; }
.users-table td:last-child { text-align: center; border-left: 0; }

/* ── Avatar ── */
.user-avatar { width: 46px; height: 46px; border-radius: 50%; object-fit: cover; border: 1px solid #e2e8f0; flex-shrink: 0; }
.user-avatar-initials { width: 46px; height: 46px; border-radius: 50%; background: #dbeafe; color: #1d4ed8; font-size: 1rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; border: 2px solid #e2e8f0; flex-shrink: 0; }

/* ── Name cell ── */
.name-cell { display: flex; align-items: center; gap: 10px; min-width: 0; }
.name-text { font-weight: 600; color: #323338; line-height: 1.2; overflow-wrap: anywhere; }
.username-text { font-size: .76rem; color: #9699a6; margin-top: 1px; }

/* ── Status pill ── */
.status-pill { display: inline-flex; align-items: center; gap: 5px; font-size: .76rem; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
.status-pill.active   { background: #e6f9f1; color: #00854d; }
.status-pill.disabled { background: #fde8e8; color: #d83a52; }

/* ── Role badge ── */
.role-badge { font-size: .73rem; font-weight: 700; padding: 2px 10px; border-radius: 20px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
.role-admin   { background: #fee2e2; color: #991b1b; }
.role-encoder { background: #fef9c3; color: #854d0e; }
.role-viewer  { background: #f1f5f9; color: #475569; }

/* ── Right panel ── */
.ap-head { display: flex; align-items: center; gap: 14px; margin-bottom: 10px; }
.ap-photo { position: relative; display: block; flex: none; width: 64px; height: 64px; border-radius: 50%; cursor: pointer; margin: 0; }
.ap-photo .user-avatar, .ap-photo .user-avatar-initials { width: 64px; height: 64px; font-size: 1.3rem; }
.ap-photo-cam { position: absolute; right: -2px; bottom: -2px; width: 22px; height: 22px; border-radius: 50%; background: #0073ea; color: #fff; display: flex; align-items: center; justify-content: center; font-size: .65rem; border: 2px solid #fff; }
.ap-photo:hover .ap-photo-cam { background: #0060c0; }
.ap-name { font-size: 1.05rem; font-weight: 700; text-transform: uppercase; letter-spacing: .02em; margin: 0 0 4px; overflow-wrap: anywhere; line-height: 1.2; }
.ap-badges { display: flex; gap: 6px; flex-wrap: wrap; }

.ap-fields { width: 100%; display: block; margin-bottom: 12px; }
.ap-fields tbody { display: grid; grid-template-columns: 1fr 1fr; column-gap: 20px; row-gap: 8px; }
.ap-fields tr { display: grid; grid-template-columns: 112px minmax(0,1fr); align-items: center; border: 0; }
.ap-fields tr.full { grid-column: 1 / -1; }
.ap-fields th { padding: 4px 8px 4px 0; font-size: .74rem; font-weight: 600; color: #6b7280; text-align: left; vertical-align: middle; border: 0; }
.ap-fields td { padding: 2px 0; border: 0; vertical-align: middle; min-width: 0; }
.ap-fields .form-control, .ap-fields .form-select { font-size: .82rem; height: 30px; border: 1px solid #cfd3da; border-radius: 0; box-shadow: none; background-color: #fff; padding: 2px 8px; }
.ap-fields .form-control:hover, .ap-fields .form-select:hover { border-color: #0073ea; }
.ap-fields .form-control:focus, .ap-fields .form-select:focus { border-color: #0073ea; background-color: #fff; box-shadow: none; }
.ap-fields .input-group-text { border: 1px solid #cfd3da; border-right: 0; border-radius: 0; background: #f6f7f8; color: #6b7280; padding: 0 8px; font-size: .82rem; }
.ap-fields .input-group .form-control { border-radius: 0; }
.ap-fields tr.danger-row th { color: #9f1239; }
.ap-fields tr.danger-row .form-control { border-color: #f3a7b4; background: #fff8f8; }

.ap-actions { display: flex; gap: 10px; justify-content: flex-end; padding-top: 4px; }
.ap-actions .btn { border-radius: 0; min-width: 110px; padding: 5px 14px; font-size: .85rem; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 600; }
.ap-empty { text-align: center; padding: 40px 0; color: #9699a6; }

/* ── Device key chip ── */
.key-chip { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .82rem; font-weight: 700; background: #f1f0fb; color: #6b3fa0; border-radius: 6px; padding: 3px 10px; letter-spacing: .04em; }

/* ── SweetAlert form table ── */
.swal-form-table { width: 100%; border-collapse: collapse; text-align: left; }
.swal-form-table th { background: #f8fafc; font-weight: 600; font-size: .85rem; padding: 6px 10px; width: 38%; white-space: nowrap; border: 1px solid #e2e8f0; vertical-align: middle; }
.swal-form-table td { padding: 0; margin: 0; border: 1px solid #e2e8f0; vertical-align: middle; }
.swal-form-table .form-control,
.swal-form-table .form-select { font-size: .85rem; padding: 4px 8px; height: auto; margin: 0; border: none; border-radius: 0; box-shadow: none; }
.swal-form-table .form-control:focus,
.swal-form-table .form-select:focus { border: none; box-shadow: none; outline: none; }
.swal-form-table .input-group-text { font-size: .85rem; padding: 4px 8px; border: none; background: transparent; }
.swal-form-table .input-group { margin: 0; }
.swal-form-table tr.danger-row th { background: #fff1f2; color: #9f1239; }
.swal-form-table tr.danger-row td { background: #fff8f8; }
.swal-form-full { width: 100% !important; margin-top: 10px; }

/* ── Device keys table ── */
.keys-table { width: 100%; border-collapse: collapse; font-size: .84rem; }
.keys-table thead th { padding: 10px 14px; font-weight: 700; color: #000; background-color: #fff; border-bottom: none; text-align: left; font-size: .74rem; letter-spacing: .06em; text-transform: uppercase; white-space: nowrap; border-right: 1px solid #e6e9ef; }
.keys-table thead th:last-child { border-right: none; }
.keys-table tbody tr { border-bottom: 1px solid #f0f1f3; transition: background .1s; }
.keys-table tbody tr:last-child { border-bottom: none; }
.keys-table tbody tr:hover { background: #f7f8fc; }
.keys-table td { padding: 10px 14px; vertical-align: middle; color: #323338; border-right: 1px solid #f0f1f3; }
.keys-table td:last-child { border-right: none; }

.action-buttons { display: flex; gap: 4px; justify-content: center; flex-wrap: nowrap; }
.action-buttons .btn { padding: 6px !important; width: 34px !important; height: 34px !important; min-width: 34px !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; }
.action-buttons .btn:hover { filter: none; }
.action-buttons i { font-size: 22px !important; }
.action-btns { display: flex; gap: 4px; justify-content: center; flex-wrap: nowrap; overflow: hidden; }
.action-btns .btn { border-radius: 0 !important; padding: 6px !important; width: 34px !important; height: 34px !important; min-width: 34px !important; max-width: 34px !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; flex-shrink: 0 !important; }
.action-btns .btn:hover { filter: none; }
.action-btns i { font-size: 22px !important; }

/* ── Empty state ── */
.empty-row td { text-align: center; padding: 48px 14px; color: #9699a6; font-size: .9rem; }
.btn-outline-purple { color: #6b3fa0; border: 1px solid #6b3fa0; background: transparent; }
.btn-outline-purple:hover { background: #6b3fa0; color: #fff; }

/* ── Audit log tab ── */
#alTable thead th, #alDeviceTable thead th { background-color: #fff !important; white-space: nowrap; }
table.dataTable td, table.dataTable th { vertical-align: middle !important; text-align: center; font-size: .82rem; }
.alEditBtn:hover, .alEditBtn:focus { color: #fff !important; }
.badge-action { background: none !important; color: #1f2d3d !important; font-weight: 700; }
.flag-on  { color:#15803d; font-weight:700; }
.flag-off { color:#d1d5db; }
.json-preview { max-width: 220px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-block; font-family: monospace; font-size: .72rem; text-align: left; }

/* Audit tables scroll inside their box; entries/search stay above, paging below,
   and the header row stays visible while scrolling */
/* (DataTables 2.0.7 has no .dt-layout-table class, so target the box that directly holds the table) */
#tab-audit div:has(> table.dataTable) { max-height: 480px; overflow-y: auto; }
#tab-audit table.dataTable { margin-top: 0 !important; margin-bottom: 0 !important; }
#tab-audit table.dataTable thead th { position: sticky; top: 0; z-index: 2; background: #fff; box-shadow: inset 0 -1px 0 #dee2e6; }

#alDeviceTable td { text-align: left; }
#alDeviceTable td:nth-child(2) { text-align: center; width: 100px; }
#alDeviceTable td:last-child { text-align: center; width: 90px; }
.al-device-name { font-weight: 600; }
.al-device-rowcount { font-weight: 700; color: #2366ca; }

/* ── Lists tab ── */
.ls-row { display: flex; align-items: center; gap: 8px; padding: 8px 14px; border-bottom: 1px solid #f0f1f3; }
.ls-row:last-child { border-bottom: none; }
/* Each list scrolls inside its box instead of growing the page */
#lsItems { max-height: 420px; overflow-y: auto; }
.ls-row:hover { background: #f7f8fc; }
.ls-row .ls-val { flex: 1; font-size: .95rem; color: #323338; }
.ls-row { gap: 6px; padding: 10px 14px; }
.ls-row .btn {
    padding: 6px !important;
    width: 38px !important;
    height: 38px !important;
    min-width: 38px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    flex-shrink: 0 !important;
}
.ls-row .btn:hover { filter: none; }
.ls-row .btn i { font-size: 22px !important; }
.ls-row .ls-val { font-size: 1.05rem; }
.ls-row > i.bi-lock-fill { font-size: 20px; margin-right: 4px; }

.wrap { width:100%; max-width:1180px; margin:0 auto; padding:0 24px; }

/* Blue buttons: darker blue on hover instead of black */
.btn-primary:hover:not(:disabled),
.btn-primary:focus-visible {
    background-color:#1a23c9 !important;
    border-color:#1a23c9 !important;
    color:#fff !important;
}

/* ── Assistance / Assistance Type: move up / down ── */
#tab-assistance .asst-btn.move, #tab-assistance-type .asst-btn.move { color: #1e1e1e; }
#tab-assistance .asst-btn.move:hover:not(:disabled), #tab-assistance-type .asst-btn.move:hover:not(:disabled) { background: #f6f7f7; color: #2631fd; }
#tab-assistance .asst-item.moved, #tab-assistance-type .asst-item.moved { animation: dmMoved .6s ease-out; }
@keyframes dmMoved { 0% { background: #eef0ff; border-color: #2631fd; } 100% { background: #fff; } }
.dm-order { margin-left: 6px; font-weight: 600; }
.dm-order.ok { color: #198754; } .dm-order.bad { color: #f11616; }

@media (max-width:991px) {
    .acct-grid { grid-template-columns: 1fr; }
    .acct-list { max-height: 360px; }
    .acct-panel { position: static; }
}
@media (max-width:575px) {
    .wrap { padding:0 12px; }
    .acct-panel { padding: 16px; }
    .ap-fields tbody { grid-template-columns: 1fr; }
    .ap-actions .btn { flex: 1 1 0; min-width: 0; }
}
</style>
</head>
<body>

<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<!-- ══ Dashboard tab bar ══ -->
<div class="dash-tabs">
    <div class="wrap">
    <ul class="nav" id="dashTabNav" role="tablist">
        <li class="dash-tab-item" role="presentation">
            <button class="nav-link active" id="tab-btn-accounts" data-bs-toggle="tab" data-bs-target="#tab-accounts" type="button" role="tab">
                Accounts <span class="tab-count"><?= count($users) ?></span>
            </button>
        </li>
        <li class="dash-tab-item" role="presentation">
            <button class="nav-link" id="tab-btn-audit" data-bs-toggle="tab" data-bs-target="#tab-audit" type="button" role="tab">
                Audit Logs
            </button>
        </li>
        <li class="dash-tab-item" role="presentation">
            <button class="nav-link" id="tab-btn-lists" data-bs-toggle="tab" data-bs-target="#tab-lists" type="button" role="tab">
                Lists <span class="tab-count"><?= count(LIST_META) ?></span>
            </button>
        </li>
        <!-- Assistance dropdown: Assistance / Assistance Type -->
        <li class="dash-tab-item dropdown" role="presentation">
            <button class="nav-link dropdown-toggle" id="tab-btn-assistance-menu" type="button" aria-expanded="false" aria-haspopup="true">
                Assistance
            </button>
            <ul class="dropdown-menu dash-dropdown" aria-labelledby="tab-btn-assistance-menu">
                <li>
                    <button class="dropdown-item" id="tab-btn-assistance" data-bs-toggle="tab" data-bs-target="#tab-assistance" type="button" role="tab">
                        Assistance <?php if ($programCount !== null): ?><span class="tab-count"><?= $programCount ?></span><?php endif; ?>
                    </button>
                </li>
                <li>
                    <button class="dropdown-item" id="tab-btn-assistance-type" data-bs-toggle="tab" data-bs-target="#tab-assistance-type" type="button" role="tab">
                        Assistance Type <?php if ($typeCount !== null): ?><span class="tab-count"><?= $typeCount ?></span><?php endif; ?>
                    </button>
                </li>
            </ul>
        </li>
    </ul>
    </div>
</div>

<div class="tab-content">

<!-- ═══════════════════════════════════════════════════════
     TAB 1 — ACCOUNTS (user list + edit panel, device keys)
═══════════════════════════════════════════════════════ -->
<div class="tab-pane fade show active" id="tab-accounts" role="tabpanel">
<div class="wrap mt-4 pb-5">

    <?php if (!empty($message)):
        // Alert image chosen from what happened
        if ($messageType === 'success') {
            $flashImg = stripos($message, 'deleted') !== false ? 'success-circle'
                      : (stripos($message, "User '@") === 0 && stripos($message, 'created') !== false ? 'success-resident' : 'success-saved');
        } else {
            $flashImg = stripos($message, 'Authorization') !== false ? 'error-locked' : 'error-failed';
        }
    ?>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        Swal.fire({
            title: '<?= $messageType === "success" ? "Success" : "Error" ?>',
            text: <?= json_encode($message) ?>,
            icon: '<?= $messageType === "success" ? "success" : "error" ?>',
            spImage: '<?= $flashImg ?>',
            confirmButtonColor: '#1c3963',
            width: 350,
            customClass: { popup: 'rounded-4' }
        });
    });
    </script>
    <?php endif; ?>

    <!-- Top bar: Add New User (top right) -->
    <div class="top-bar">
        <button type="button" class="btn-add-user" id="openCreateUser">
            <i class="bi bi-person-plus-fill fs-6"></i> Add New User
        </button>
    </div>

    <div class="acct-grid">

        <!-- ══ LEFT: account list (Name | Action) ══ -->
        <div class="table-wrapper acct-list">
            <table class="users-table" id="usersTable">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                    <tr class="empty-row">
                        <td colspan="2" style="cursor:default;">
                            <i class="bi bi-people" style="font-size:2rem;display:block;margin-bottom:8px;"></i>
                            No users found.
                        </td>
                    </tr>
                    <?php endif; ?>

                    <?php foreach ($users as $u): ?>
                    <?php
                        $initials  = strtoupper(substr($u['first_name'],0,1) . substr($u['last_name'],0,1));
                        $roleClass = match($u['role']) {
                            'admin'   => 'role-admin',
                            'encoder' => 'role-encoder',
                            default   => 'role-viewer',
                        };
                    ?>
                    <tr data-id="<?= (int)$u['id'] ?>">
                        <td>
                            <div class="name-cell">
                                <?php if (!empty($u['profile_image'])): ?>
                                    <img src="<?= $imgBase . htmlspecialchars($u['profile_image']) ?>"
                                        class="user-avatar" alt="Avatar"
                                        onerror="this.style.display='none';this.nextElementSibling.style.display='inline-flex';">
                                    <div class="user-avatar-initials" style="display:none;"><?= $initials ?></div>
                                <?php else: ?>
                                    <div class="user-avatar-initials"><?= $initials ?></div>
                                <?php endif; ?>
                                <div style="min-width:0;">
                                    <div class="name-text"><?= htmlspecialchars($u['first_name'] . ' ' . $u['last_name']) ?></div>
                                    <div class="username-text">@<?= htmlspecialchars($u['username']) ?><?= !$u['is_active'] ? ' · disabled' : '' ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="action-btns">
                                <button type="button" class="btn btn-sm btn-outline-warning acct-select-btn" title="Edit">
                                    <i class="bi bi-pen"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- ══ RIGHT: selected account (edit) ══ -->
        <form method="POST" action="" enctype="multipart/form-data" id="userEditForm" class="acct-panel" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action"     id="ap_action" value="update_user">
            <input type="hidden" name="user_id"    id="ap_user_id" value="">

            <div class="ap-empty" id="apEmpty" style="display:none;">
                <i class="bi bi-person" style="font-size:2.5rem;display:block;margin-bottom:8px;"></i>
                No account selected.
            </div>

            <div id="apBody">
                <!-- Photo -->
                <div class="ap-head">
                    <label class="ap-photo" for="ap_file" title="Click to change photo">
                        <span id="ap_avatar"></span>
                        <span class="ap-photo-cam"><i class="bi bi-camera-fill"></i></span>
                    </label>
                    <input type="file" id="ap_file" name="profile_image" accept="image/jpeg,image/png,image/webp" hidden>
                    <div style="min-width:0;">
                        <h2 class="ap-name" id="ap_name">NAME</h2>
                        <div class="ap-badges" id="ap_badges"></div>
                    </div>
                </div>

                <!-- Fields -->
                <table class="ap-fields"><tbody>
                    <tr class="full">
                        <th>Username</th>
                        <td>
                            <div class="input-group">
                                <span class="input-group-text">@</span>
                                <input type="text" name="new_username" id="ap_username" class="form-control">
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>First Name</th>
                        <td><input type="text" name="first_name" id="ap_first" class="form-control"></td>
                    </tr>
                    <tr>
                        <th>Last Name</th>
                        <td><input type="text" name="last_name" id="ap_last" class="form-control"></td>
                    </tr>
                    <tr class="full">
                        <th>Address</th>
                        <td><input type="text" name="address" id="ap_address" class="form-control" placeholder="Home address"></td>
                    </tr>
                    <tr>
                        <th>Cellphone No.</th>
                        <td><input type="text" name="cellphone_no" id="ap_cellphone" class="form-control" placeholder="09XXXXXXXXX"></td>
                    </tr>
                    <tr class="full">
                        <th>Email</th>
                        <td><input type="email" name="email" id="ap_email" class="form-control" placeholder="user@example.com"></td>
                    </tr>
                    <tr>
                        <th>Role</th>
                        <td>
                            <select name="role" id="ap_role" class="form-select">
                                <option value="admin">Admin</option>
                                <option value="encoder">Encoder</option>
                                <option value="viewer">Viewer</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Status</th>
                        <td>
                            <div class="form-check form-switch mb-0 ps-0 d-flex align-items-center gap-2" style="padding-left:10px !important;">
                                <input class="form-check-input mt-0 ms-0" type="checkbox" name="is_active" value="1" id="ap_active">
                                <label class="form-check-label" for="ap_active" id="ap_active_label">Active</label>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>New Password</th>
                        <td><input type="password" name="new_password" id="ap_newpass" class="form-control" placeholder="Leave blank to keep current" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')"></td>
                    </tr>
                    <tr>
                        <th>Confirm Password</th>
                        <td><input type="password" id="ap_confirmpass" class="form-control" placeholder="Repeat new password" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')"></td>
                    </tr>
                    <tr class="danger-row full">
                        <th>Admin Password</th>
                        <td><input type="password" name="admin_password" id="ap_adminpass" class="form-control" placeholder="required to update or delete" autocomplete="current-password"></td>
                    </tr>
                </tbody></table>

                <!-- Bottom: Delete + Update -->
                <div class="ap-actions">
                    <button type="button" class="btn btn-outline-danger" id="ap_delete">
                        <i class="bi bi-trash3"></i> Delete
                    </button>
                    <button type="button" class="btn btn-outline-secondary" id="ap_cancel" style="display:none;">
                        <i class="bi bi-x-lg"></i> Cancel
                    </button>
                    <button type="button" class="btn btn-primary" id="ap_update">
                        <i class="bi bi-check-lg"></i> Update
                    </button>
                </div>
            </div>
        </form>

    </div><!-- /.acct-grid -->

    <!-- ══ DEVICE KEYS TABLE ══ -->
    <div class="section-heading">
        <span>Device Keys</span>
        <button type="button" class="btn-add-key" id="openCreateKey">
            <i class="bi bi-key-fill"></i> Add Device Key
        </button>
    </div>
    <div class="table-wrapper">
        <table class="keys-table">
        <thead>
            <tr>
                <th style="width:180px;">Device Name</th>
                <th style="width:110px;">Key</th>
                <th style="width:130px;">Created</th>
                <th style="width:110px;"></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($deviceKeys)): ?>
            <tr class="empty-row">
                <td colspan="4">
                    <i class="bi bi-key" style="font-size:2rem;display:block;margin-bottom:8px;"></i>
                    No device keys found.
                </td>
            </tr>
            <?php endif; ?>

            <?php foreach ($deviceKeys as $k): ?>
            <tr>
                <td><?= !empty($k['device_name']) ? htmlspecialchars($k['device_name']) : '<span style="color:#c1c3cd;">—</span>' ?></td>
                <td><span class="key-chip"><?= htmlspecialchars($k['device_key']) ?></span></td>
                <td style="font-size:.76rem;"><?= htmlspecialchars(timeAgo($k['created_at'])) ?></td>
                <td>
                    <div class="action-btns">
                        <button type="button" class="btn btn-sm btn-outline-warning js-edit-key" title="Edit"
                            data-id="<?= (int)$k['id'] ?>"
                            data-device-name="<?= htmlspecialchars($k['device_name'] ?? '', ENT_QUOTES) ?>"
                            data-device-key="<?= htmlspecialchars($k['device_key'], ENT_QUOTES) ?>">
                            <i class="bi bi-pen"></i>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger js-delete-key" title="Delete" data-id="<?= (int)$k['id'] ?>">
                            <i class="bi bi-trash3"></i>
                        </button>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        </table>
    </div>
</div>
</div><!-- /#tab-accounts -->

<!-- ═══════════════════════════════════════════════════════
     TAB 2 — AUDIT LOGS
═══════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="tab-audit" role="tabpanel">
<div class="wrap py-4">

    <div class="border p-3 bg-white">

        <!-- ── Device picker (default view) ── -->
        <div id="alDeviceView">
            <div class="table-responsive">
                <table id="alDeviceTable" class="table table-bordered table-hover w-100">
                    <thead>
                        <tr>
                            <th>Device</th>
                            <th>Rows</th>
                            <th style="width:90px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>

        <!-- ── Filtered log view for a single device ── -->
        <div id="alDetailView" style="display:none;">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-0" id="alBackBtn">
                    <i class="bi bi-arrow-left"></i> Back to Devices
                </button>
                <div class="d-flex align-items-center gap-2">
                    <span class="fw-semibold" id="alDetailDeviceLabel"></span>
                    <button type="button" class="btn btn-sm btn-outline-danger" id="alBulkDeleteBtn" disabled style="height:34px; display:inline-flex; align-items:center; font-size:15px;">
                        <i class="bi bi-trash3 me-1" style="font-size:22px;"></i> Delete Selected (<span id="alSelectedCount">0</span>)
                    </button>
                </div>
            </div>
            <div class="table-responsive">
                <table id="alTable" class="table table-bordered table-hover w-100">
                    <thead>
                        <tr>
                            <th style="width:36px;"><input type="checkbox" id="alSelectAll"></th>
                            <th>Action</th>
                            <th>Old Values</th>
                            <th>New Values</th>
                            <th>Device</th>
                            <th>Created</th>
                            <th style="width:90px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>

    </div>
</div>
</div><!-- /#tab-audit -->

<!-- ═══════════════════════════════════════════════════════
     TAB 3 — LISTS (dropdown values used by add.php)
═══════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="tab-lists" role="tabpanel">
<div class="wrap py-4">

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="d-flex flex-wrap gap-2" id="lsPills"></div>
    </div>

    <div class="table-wrapper">
        <div class="d-flex gap-2 p-3 border-bottom">
            <input type="text" id="lsNew" class="form-control" placeholder="Add new value…" maxlength="120">
            <button type="button" id="lsAdd" class="btn btn-primary text-nowrap"><i class="bi bi-plus-lg me-1"></i>Add</button>
            <button type="button" id="lsImport" class="btn btn-outline-secondary text-nowrap" style="display:none;">
                <i class="bi bi-download me-1"></i>Import from records
            </button>
        </div>
        <div id="lsItems"></div>
    </div>
    <p class="text-muted small mt-2" id="lsNote"></p>

</div>
</div><!-- /#tab-lists -->

<!-- ═══════════════════════════════════════════════════════
     TAB 4 — ASSISTANCE (programs)   → /backend/pages/assistance.php
     TAB 5 — ASSISTANCE TYPE         → /backend/assistance/assistance_type.php
     Both files are loaded as fragments the first time their tab opens.
═══════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="tab-assistance" role="tabpanel">
<div class="wrap py-4">
    <div class="table-wrapper p-3" id="assistanceHost"
         data-src="/backend/pages/assistance.php" data-order="programs"></div>
</div>
</div><!-- /#tab-assistance -->

<div class="tab-pane fade" id="tab-assistance-type" role="tabpanel">
<div class="wrap py-4">
    <div class="table-wrapper p-3" id="assistanceTypeHost"
         data-src="/backend/assistance/assistance_type.php" data-order="types"></div>
</div>
</div><!-- /#tab-assistance-type -->

</div><!-- /.tab-content -->

<!-- ══ Hidden device key action form ══ -->
<form method="POST" action="" id="deviceKeyActionForm" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <input type="hidden" name="action" id="dk_action">
    <input type="hidden" name="key_id" id="dk_key_id">
    <input type="hidden" name="device_key" id="dk_device_key">
    <input type="hidden" name="device_name" id="dk_device_name">
    <input type="hidden" name="admin_password" id="dk_admin_password">
</form>

<!-- ══════════════ EDIT AUDIT LOG MODAL ══════════════ -->
<div class="modal fade" id="editAuditModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title"><i class="bi bi-pencil-square"></i> Edit Audit Log #<span id="eaId"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small text-muted">Action</label>
                        <select id="eaAction" class="form-select rounded-0">
                            <option value="INSERT">INSERT</option>
                            <option value="UPDATE">UPDATE</option>
                            <option value="DELETE">DELETE</option>
                            <option value="LOGIN">LOGIN</option>
                            <option value="LOGOUT">LOGOUT</option>
                            <option value="EXPORT">EXPORT</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted">Record ID</label>
                        <input type="number" id="eaRecordId" class="form-control rounded-0">
                    </div>
                    <div class="col-12">
                        <label class="form-label small text-muted">Table Name</label>
                        <input type="text" id="eaTableName" class="form-control rounded-0" maxlength="100">
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted">IP Address</label>
                        <input type="text" id="eaIpAddress" class="form-control rounded-0" maxlength="45">
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted">Device Name</label>
                        <input type="text" id="eaDeviceName" class="form-control rounded-0" maxlength="100">
                    </div>
                    <div class="col-12">
                        <label class="form-label small text-muted">Old Values (JSON)</label>
                        <textarea id="eaOldValues" class="form-control rounded-0 font-monospace" rows="4" style="font-size:.78rem;"></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label small text-muted">New Values (JSON)</label>
                        <textarea id="eaNewValues" class="form-control rounded-0 font-monospace" rows="4" style="font-size:.78rem;"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary rounded-0" id="eaSaveBtn">
                    <i class="bi bi-check-lg"></i> Save Changes
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
<script src="https://cdn.datatables.net/2.0.7/js/dataTables.bootstrap5.min.js"></script>

<script>
/* Flat alert images for every success / error / warning popup on this page.
   Any Swal.fire({ icon: 'success' | 'error' | 'warning' }) gets the matching image;
   spImage: 'error-locked' (etc.) picks a specific one. Info / question keep their icon. */
(function () {
    if (!window.Swal || Swal.__spAlerts) return;
    var SVG = {"success-saved": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 14 H76 L92 30 V106 H30 Z\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M76 14 V30 H92\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M42 44 H72 M42 56 H66\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"58\" y=\"62\" width=\"44\" height=\"44\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:40\" d=\"M68 84 L76 92 L92 75\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "success-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:80\" d=\"M38 61 L53 76 L83 45\" stroke=\"#fff\" stroke-width=\"7\"/></svg>", "success-resident": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fff\" stroke=\"#dcdcde\" stroke-width=\"3\"/><circle cx=\"52\" cy=\"48\" r=\"14\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M28 92 C28 74 38 66 52 66 C66 66 76 74 76 92\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><rect x=\"66\" y=\"66\" width=\"40\" height=\"40\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:36\" d=\"M75 86 L82 93 L96 79\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "error-failed": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 14 H76 L92 30 V106 H30 Z\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M76 14 V30 H92\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><path d=\"M42 44 H72 M42 56 H66\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"58\" y=\"62\" width=\"44\" height=\"44\" fill=\"#f11616\"/></g><path class=\"d\" style=\"--l:24\" d=\"M70 74 L90 94\" stroke=\"#fff\" stroke-width=\"5\"/><path class=\"d\" style=\"--l:24;animation-delay:.45s\" d=\"M90 74 L70 94\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "error-network": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M20 50 C42 28 78 28 100 50\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><path d=\"M33 64 C49 48 71 48 87 64\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><path d=\"M46 78 C55 70 65 70 74 78\" stroke=\"#1e1e1e\" stroke-width=\"6\"/><rect x=\"55\" y=\"86\" width=\"10\" height=\"10\" fill=\"#1e1e1e\"/></g><path class=\"d\" style=\"--l:120\" d=\"M22 22 L98 98\" stroke=\"#f11616\" stroke-width=\"7\"/></svg>", "error-locked": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M40 52 V40 C40 28 48 20 60 20 C72 20 80 28 80 40 V52\" stroke=\"#1e1e1e\" stroke-width=\"5\"/><rect x=\"28\" y=\"52\" width=\"64\" height=\"52\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"3\"/><rect x=\"66\" y=\"66\" width=\"40\" height=\"40\" fill=\"#f11616\"/></g><path class=\"d\" style=\"--l:24\" d=\"M78 78 L94 94\" stroke=\"#fff\" stroke-width=\"5\"/><path class=\"d\" style=\"--l:24;animation-delay:.45s\" d=\"M94 78 L78 94\" stroke=\"#fff\" stroke-width=\"5\"/></svg>", "error-square": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fdecec\" stroke=\"#f11616\" stroke-width=\"3\"/></g><path class=\"d\" style=\"--l:50\" d=\"M43 43 L77 77\" stroke=\"#f11616\" stroke-width=\"7\"/><path class=\"d\" style=\"--l:50;animation-delay:.45s\" d=\"M77 43 L43 77\" stroke=\"#f11616\" stroke-width=\"7\"/></svg>", "warning-delete": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><path d=\"M30 34 H90\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M48 34 V24 H72 V34\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M36 34 L40 104 H80 L84 34\" fill=\"#fff\" stroke=\"#1e1e1e\" stroke-width=\"4\"/><path d=\"M52 50 V88 M68 50 V88\" stroke=\"#dcdcde\" stroke-width=\"4\"/><rect x=\"66\" y=\"66\" width=\"40\" height=\"40\" fill=\"#ffc107\"/></g><path class=\"d\" style=\"--l:30\" d=\"M86 74 V90\" stroke=\"#1e1e1e\" stroke-width=\"5\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"83.5\" y=\"96\" width=\"5\" height=\"5\" fill=\"#1e1e1e\"/></svg>", "warning-square": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fff8e1\" stroke=\"#ffc107\" stroke-width=\"3\"/></g><path class=\"d\" style=\"--l:30\" d=\"M60 40 V66\" stroke=\"#1e1e1e\" stroke-width=\"7\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"56.5\" y=\"78\" width=\"7\" height=\"7\" fill=\"#1e1e1e\"/></svg>"};
    var DEFAULT = { success: 'success-saved', error: 'error-failed', warning: 'warning-square' };
    function url(name) {
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent('<!--' + Date.now() + '-->' + SVG[name]);
    }
    var fire = Swal.fire.bind(Swal);
    Swal.fire = function (a, b, c) {
        var o = (a && typeof a === 'object') ? Object.assign({}, a) : { title: a, text: b, icon: c };
        var img = o.spImage || DEFAULT[o.icon];
        delete o.spImage;
        if (img && SVG[img] && !o.imageUrl) {
            delete o.icon;
            o.imageUrl = url(img); o.imageWidth = 96; o.imageHeight = 96; o.imageAlt = img;
        }
        return fire(o);
    };
    Swal.__spAlerts = true;
})();

const IMG_BASE = <?= json_encode($imgBase) ?>;
const USERS    = <?= json_encode($users, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const SELECT_ID = <?= (int)$selectUserId ?>;
const MY_ID     = <?= (int)$myUserId ?>;

function escHtml(str) {
    return String(str)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

function buildTwoColForm(leftRows, rightRows) {
    return `<table class="swal-form-table"><tbody>${leftRows}${rightRows}</tbody></table>`;
}

document.addEventListener('DOMContentLoaded', function () {

    /* ══════════════════════════════════════════════════════
       ACCOUNTS: list (left) → edit panel (right)
    ══════════════════════════════════════════════════════ */
    const $ = id => document.getElementById(id);
    let currentUser = null;
    let creating = false;

    function initials(u) {
        return ((u.first_name || '').charAt(0) + (u.last_name || '').charAt(0)).toUpperCase() || '?';
    }

    function roleBadge(role) {
        const cls = role === 'admin' ? 'role-admin' : role === 'encoder' ? 'role-encoder' : 'role-viewer';
        return `<span class="role-badge ${cls}">${escHtml(role.charAt(0).toUpperCase() + role.slice(1))}</span>`;
    }

    function statusPill(active) {
        return `<span class="status-pill ${active ? 'active' : 'disabled'}">
                    <i class="bi bi-circle-fill" style="font-size:.45rem;"></i> ${active ? 'Active' : 'Disabled'}
                </span>`;
    }

    function setAvatar(u, previewSrc) {
        const box = $('ap_avatar');
        const src = previewSrc || (u.profile_image ? IMG_BASE + encodeURIComponent(u.profile_image) : '');
        if (src) {
            box.innerHTML = `<img src="${src}" class="user-avatar" alt="Avatar">`;
            box.firstChild.onerror = function () {
                box.innerHTML = `<div class="user-avatar-initials">${escHtml(initials(u))}</div>`;
            };
        } else {
            box.innerHTML = `<div class="user-avatar-initials">${escHtml(initials(u))}</div>`;
        }
    }

    function selectUser(id, fromUser) {
        const u = USERS.find(x => String(x.id) === String(id));
        const hasUser = !!u;
        $('apBody').style.display  = hasUser ? '' : 'none';
        $('apEmpty').style.display = hasUser ? 'none' : '';
        document.querySelectorAll('#usersTable tbody tr[data-id]').forEach(tr => {
            tr.classList.toggle('selected', hasUser && String(tr.dataset.id) === String(id));
        });
        if (!hasUser) { currentUser = null; return; }
        currentUser = u;
        if (typeof setCreateMode === 'function') setCreateMode(false);

        $('ap_user_id').value   = u.id;
        $('ap_name').textContent = ((u.first_name || '') + ' ' + (u.last_name || '')).trim() || '@' + u.username;
        $('ap_badges').innerHTML = roleBadge(u.role) + statusPill(parseInt(u.is_active) === 1);

        $('ap_username').value  = u.username      ?? '';
        $('ap_first').value     = u.first_name    ?? '';
        $('ap_last').value      = u.last_name     ?? '';
        $('ap_address').value   = u.address       ?? '';
        $('ap_cellphone').value = u.cellphone_no  ?? '';
        $('ap_email').value     = u.email         ?? '';
        $('ap_role').value      = u.role          ?? 'viewer';
        $('ap_active').checked  = parseInt(u.is_active) === 1;
        $('ap_newpass').value     = '';
        $('ap_confirmpass').value = '';
        $('ap_adminpass').value   = '';
        $('ap_file').value        = '';
        setAvatar(u);

        if (fromUser && window.matchMedia('(max-width: 991px)').matches) {
            $('userEditForm').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    document.querySelectorAll('#usersTable tbody tr[data-id]').forEach(tr => {
        tr.addEventListener('click', () => selectUser(tr.dataset.id, true));
    });

    // Live preview of a newly chosen photo
    $('ap_file').addEventListener('change', function () {
        const f = this.files && this.files[0];
        if (!f || !currentUser) return;
        const reader = new FileReader();
        reader.onload = e => setAvatar(currentUser, e.target.result);
        reader.readAsDataURL(f);
    });

    // Update / Create
    $('ap_update').addEventListener('click', function () {
        if (!currentUser && !creating) return;
        const username = $('ap_username').value.trim();
        const first    = $('ap_first').value.trim();
        const newPass  = $('ap_newpass').value.trim();
        const confirm  = $('ap_confirmpass').value.trim();
        const adminPw  = $('ap_adminpass').value;

        let err = '';
        if (!username)                          err = 'Username is required.';
        else if (!first)                        err = 'First name is required.';
        else if (creating && !newPass)          err = 'Password is required.';
        else if (newPass && newPass.length < 6) err = 'Password must be at least 6 characters.';
        else if (newPass !== confirm)           err = 'Passwords do not match.';
        else if (!adminPw)                      err = 'Admin password is required.';
        if (err) { Swal.fire({ icon: 'error', spImage: /admin password/i.test(err) ? 'error-locked' : 'error-square', title: creating ? 'Cannot create' : 'Cannot update', text: err, width: 360 }); return; }

        $('ap_action').value = creating ? 'create_user' : 'update_user';
        $('userEditForm').submit();
    });

    // Delete
    $('ap_delete').addEventListener('click', function () {
        if (!currentUser) return;
        if (String(currentUser.id) === String(MY_ID)) {
            Swal.fire({ icon: 'warning', title: 'Not allowed', text: 'You cannot delete your own account.', width: 360 });
            return;
        }
        if (!$('ap_adminpass').value) {
            Swal.fire({ icon: 'error', spImage: 'error-locked', title: 'Admin password required', text: 'Enter your admin password in the panel to delete this account.', width: 380 });
            $('ap_adminpass').focus();
            return;
        }
        Swal.fire({
            icon: 'warning',
            spImage: 'warning-delete',
            title: 'Delete this account?',
            html: `<b>${escHtml(((currentUser.first_name || '') + ' ' + (currentUser.last_name || '')).trim())}</b>
                   <span class="text-muted">(@${escHtml(currentUser.username)})</span><br>This cannot be undone.`,
            showCancelButton: true,
            confirmButtonText: '<i class="bi bi-trash3 me-1"></i> Delete',
            cancelButtonText: 'Cancel',
            buttonsStyling: false,
            focusCancel: true,
            customClass: { confirmButton: 'btn btn-danger px-4', cancelButton: 'btn btn-outline-secondary px-4 ms-2' }
        }).then(r => {
            if (!r.isConfirmed) return;
            $('ap_action').value = 'delete_user';
            $('userEditForm').submit();
        });
    });

    // Initial selection: account just edited/created, otherwise the first in the list
    selectUser(USERS.some(x => String(x.id) === String(SELECT_ID)) ? SELECT_ID : (USERS[0] ? USERS[0].id : null), false);

    /* ══════════════════════════════════════════════════════
       CREATE USER (uses the same right-hand form)
    ══════════════════════════════════════════════════════ */
    function setCreateMode(on) {
        creating = on;
        $('ap_action').value        = on ? 'create_user' : 'update_user';
        $('ap_username').name       = on ? 'username' : 'new_username';
        $('ap_newpass').name        = on ? 'password' : 'new_password';
        $('ap_newpass').placeholder = on ? 'Min. 6 characters' : 'Leave blank to keep current';
        $('ap_newpass').closest('tr').querySelector('th').textContent = on ? 'Password' : 'New Password';
        $('ap_adminpass').placeholder = on ? 'required to create' : 'required to update or delete';
        $('ap_delete').style.display = on ? 'none' : '';
        $('ap_cancel').style.display = on ? '' : 'none';
        $('ap_update').innerHTML = on ? '<i class="bi bi-plus-lg"></i> Create' : '<i class="bi bi-check-lg"></i> Update';
    }

    function startCreate() {
        currentUser = null;
        setCreateMode(true);
        $('apBody').style.display  = '';
        $('apEmpty').style.display = 'none';
        document.querySelectorAll('#usersTable tbody tr[data-id]').forEach(tr => tr.classList.remove('selected'));

        $('ap_user_id').value = '';
        $('ap_name').textContent = 'NEW USER';
        $('ap_badges').innerHTML = '';
        ['ap_username','ap_first','ap_last','ap_address','ap_cellphone','ap_email','ap_newpass','ap_confirmpass','ap_adminpass','ap_file']
            .forEach(id => { $(id).value = ''; });
        $('ap_role').value = 'viewer';
        $('ap_active').checked = true;
        $('ap_avatar').innerHTML = '<div class="user-avatar-initials"><i class="bi bi-person-fill"></i></div>';
        $('userEditForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        $('ap_username').focus();
    }

    document.getElementById('openCreateUser').addEventListener('click', startCreate);
    $('ap_cancel').addEventListener('click', function () {
        selectUser(USERS[0] ? USERS[0].id : null, false);
    });

    /* ══════════════════════════════════════════════════════
       SHARED ADMIN PASSWORD FIELD
    ══════════════════════════════════════════════════════ */
    const adminPasswordField = `
        <div class="mt-3 text-start">
            <label for="swal_admin_password" style="font-size:.8rem;font-weight:600;color:#9f1239;display:block;margin-bottom:4px;">
                Confirm Admin Password
            </label>
            <input type="password" id="swal_admin_password" class="form-control"
                   placeholder="Your admin password" autocomplete="current-password">
        </div>
    `;

    /* ══════════════════════════════════════════════════════
       DEVICE KEY ACTIONS (qr_device_keys)
    ══════════════════════════════════════════════════════ */
    function submitKeyAction(action, keyId, adminPassword, extra) {
        extra = extra || {};
        document.getElementById('dk_action').value         = action;
        document.getElementById('dk_key_id').value         = keyId || '';
        document.getElementById('dk_device_key').value     = extra.device_key  ?? '';
        document.getElementById('dk_device_name').value    = extra.device_name ?? '';
        document.getElementById('dk_admin_password').value = adminPassword;
        document.getElementById('deviceKeyActionForm').submit();
    }

    document.getElementById('openCreateKey').addEventListener('click', function () {
        Swal.fire({
            title: '<i class="bi bi-key-fill me-2"></i>Add Device Key',
            width: 440,
            html: `
                <table class="swal-form-table"><tbody>
                    <tr>
                        <th>Device Name</th>
                        <td><input type="text" id="dk_swal_device_name" class="form-control" placeholder="e.g. EDMAR's Laptop (optional)"></td>
                    </tr>
                </tbody></table>
            ` + adminPasswordField,
            focusConfirm: false,
            showCancelButton: true,
            confirmButtonText: '＋ Create Key',
            cancelButtonText: 'Cancel',
            buttonsStyling: false,
            customClass: { confirmButton: 'btn btn-outline-purple px-4', cancelButton: 'btn btn-outline-secondary px-4 ms-2' },
            preConfirm: () => {
                const deviceName = document.getElementById('dk_swal_device_name').value.trim();
                const pw         = document.getElementById('swal_admin_password').value;
                if (!pw) { Swal.showValidationMessage('Admin password is required.'); return false; }
                return { deviceName, pw };
            }
        }).then(result => {
            if (!result.isConfirmed) return;
            const v = result.value;
            submitKeyAction('create_device_key', null, v.pw, { device_name: v.deviceName });
        });
    });

    document.querySelectorAll('.js-edit-key').forEach(btn => {
        btn.addEventListener('click', function () {
            const id         = this.dataset.id;
            const deviceName = this.dataset.deviceName || '';
            const deviceKey  = this.dataset.deviceKey  || '';

            Swal.fire({
                title: 'Edit Device Key',
                width: 420,
                html: `
                    <table class="swal-form-table"><tbody>
                        <tr>
                            <th>Device Key</th>
                            <td><input type="text" id="dk_swal_edit_key" class="form-control text-uppercase" value="${escHtml(deviceKey)}" placeholder="e.g. A8-2E" maxlength="5" style="font-family:ui-monospace,monospace;letter-spacing:.05em;"></td>
                        </tr>
                        <tr>
                            <th>Device Name</th>
                            <td><input type="text" id="dk_swal_edit_name" class="form-control" value="${escHtml(deviceName)}" placeholder="e.g. EDMAR's Laptop"></td>
                        </tr>
                    </tbody></table>
                ` + adminPasswordField,
                focusConfirm: false,
                showCancelButton: true,
                confirmButtonText: 'Save Changes',
                cancelButtonText: 'Cancel',
                buttonsStyling: false,
                customClass: { confirmButton: 'btn btn-outline-primary px-4', cancelButton: 'btn btn-outline-secondary px-4 ms-2' },
                preConfirm: () => {
                    const key = document.getElementById('dk_swal_edit_key').value.trim().toUpperCase();
                    const pw  = document.getElementById('swal_admin_password').value;
                    if (!/^[0-9A-F]{2}-[0-9A-F]{2}$/.test(key)) {
                        Swal.showValidationMessage('Device key must look like A8-2E.');
                        return false;
                    }
                    if (!pw) { Swal.showValidationMessage('Admin password is required.'); return false; }
                    return {
                        device_key: key,
                        device_name: document.getElementById('dk_swal_edit_name').value.trim(),
                        pw
                    };
                }
            }).then(result => {
                if (!result.isConfirmed) return;
                const v = result.value;
                submitKeyAction('update_device_key', id, v.pw, {
                    device_key: v.device_key,
                    device_name: v.device_name
                });
            });
        });
    });

    document.querySelectorAll('.js-delete-key').forEach(btn => {
        btn.addEventListener('click', function () {
            const id = this.dataset.id;
            Swal.fire({
                title: 'Delete this device key?',
                html: 'This cannot be undone. The device will no longer be able to log in with this key.' + adminPasswordField,
                icon: 'warning',
                spImage: 'warning-delete',
                showCancelButton: true,
                confirmButtonText: 'Delete',
                cancelButtonText: 'Cancel',
                buttonsStyling: false,
                customClass: { confirmButton: 'btn btn-outline-primary px-4', cancelButton: 'btn btn-outline-secondary px-4 ms-2' },
                focusConfirm: false,
                preConfirm: () => {
                    const pw = document.getElementById('swal_admin_password').value;
                    if (!pw) { Swal.showValidationMessage('Admin password is required.'); return false; }
                    return pw;
                }
            }).then(result => {
                if (result.isConfirmed) submitKeyAction('delete_device_key', id, result.value);
            });
        });
    });

});
</script>

<!-- ══════════════ AUDIT LOGS JS (jQuery + DataTables) ══════════════ -->
<script>
$(document).ready(function () {

    /* ── Helpers ─────────────────────────────────────── */
    function esc(s) {
        return (s ?? '').toString()
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function fmtDate(d) {
        if (!d) return '—';
        return d.replace('T', ' ').substring(0, 19);
    }

    /* ── Admin password confirm (shared by delete flows) ── */
    function confirmAdminDelete(itemLabel, infoLine) {
        return Swal.fire({
            title: 'Admin Verification',
            spImage: 'warning-delete',
            html: `
                <div class="text-start">
                    <p class="mb-1 text-muted small">You are about to permanently delete:</p>
                    <p class="fw-bold fs-6 mb-1">${itemLabel}</p>
                    <p class="text-muted small mb-3">${infoLine}</p>
                    <div class="alert alert-warning small py-2">
                        <i class="bi bi-shield-lock-fill me-1"></i> Enter admin password to continue.
                    </div>
                    <input type="password" id="dmAdminPassword" class="form-control rounded-0"
                           placeholder="Enter admin password" autocomplete="off">
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: '<i class="bi bi-trash3 me-1"></i> Delete',
            cancelButtonText: 'Cancel',
            focusConfirm: false,
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-0',
                confirmButton: 'btn btn-danger px-4',
                cancelButton: 'btn btn-secondary px-4 ms-2'
            },
            didOpen: () => $('#dmAdminPassword').focus(),
            preConfirm: () => {
                const pw = $('#dmAdminPassword').val().trim();
                if (!pw) { Swal.showValidationMessage('Admin password is required.'); return false; }
                return pw;
            },
            allowOutsideClick: () => !Swal.isLoading()
        });
    }

    /* ══════════════════════════════════════════════════
     *  AUDIT LOGS
     * ══════════════════════════════════════════════════ */
    let alData          = [];
    let alDeviceData    = [];
    let alCurrentDevice = null;
    let alInitialized   = false;
    let alDeviceTable, alTable;

    function initAuditTables() {
        if (alInitialized) return;
        alInitialized = true;

        alDeviceTable = $('#alDeviceTable').DataTable({
            pageLength: 25,
            order: [[1, 'desc']],
            columnDefs: [
                { targets: [1, 2], className: 'text-center' },
                { targets: 2, orderable: false }
            ]
        });

        alTable = $('#alTable').DataTable({
            pageLength: 25,
            order: [[5, 'desc']],
            columnDefs: [
                { targets: '_all', className: 'text-center' },
                { targets: 0, orderable: false }
            ]
        });

        loadAuditDevices();
    }

    /* ── Device picker ───────────────────────────────── */
    function loadAuditDevices() {
        $.getJSON('/backend/data_mngt/audit_logs_api.php', { action: 'devices' }, function (data) {
            alDeviceData = data || [];
            alDeviceTable.clear();
            alDeviceData.forEach(function (d) {
                alDeviceTable.row.add([
                    `<span class="al-device-name">${esc(d.device_name)}</span>`,
                    `<span class="al-device-rowcount">${d.row_count}</span>`,
                    `<div class="action-buttons">
                        <button class="btn btn-sm btn-outline-primary alDeviceViewBtn" data-device="${esc(d.device_name)}" title="View Logs">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>`
                ]);
            });
            alDeviceTable.draw();
        }).fail(function () {
            Swal.fire({ icon: 'error', spImage: 'error-network', title: 'Load failed', text: 'Could not load devices.' });
        });
    }

    function showDeviceView() {
        alCurrentDevice = null;
        $('#alDetailView').hide();
        $('#alDeviceView').show();
    }

    function showDetailView(device) {
        alCurrentDevice = device;
        $('#alDetailDeviceLabel').text(device);
        $('#alDeviceView').hide();
        $('#alDetailView').show();
        loadAuditLogs(device);
    }

    $(document).on('click', '.alDeviceViewBtn', function () {
        showDetailView($(this).data('device'));
    });

    $('#alBackBtn').on('click', function () {
        showDeviceView();
        loadAuditDevices();
    });

    /* ── Filtered log table for the selected device ──── */
    function loadAuditLogs(device) {
        $.getJSON('/backend/data_mngt/audit_logs_api.php', { action: 'list', device: device || '' }, function (data) {
            alData = data || [];
            alTable.clear();
            alData.forEach(function (a) {
                const badgeClass = 'badge-action badge-' + (a.action || 'UPDATE');
                alTable.row.add([
                    `<input type="checkbox" class="alRowCheck" data-id="${a.id}">`,
                    `<span class="${badgeClass}">${esc(a.action)}</span>`,
                    `<span class="json-preview" title="${esc(a.old_values)}">${esc(a.old_values) || '—'}</span>`,
                    `<span class="json-preview" title="${esc(a.new_values)}">${esc(a.new_values) || '—'}</span>`,
                    esc(a.device_name) || '—',
                    fmtDate(a.created_at),
                    `<div class="action-buttons">
                        <button class="btn btn-sm btn-outline-warning alEditBtn" data-id="${a.id}" title="Edit">
                            <i class="bi bi-pen"></i>
                        </button>
                        <button class="btn btn-sm btn-outline-danger alDeleteBtn" data-id="${a.id}" title="Delete">
                            <i class="bi bi-trash3"></i>
                        </button>
                    </div>`
                ]);
            });
            alTable.draw();
            updateBulkDeleteState();
        }).fail(function () {
            Swal.fire({ icon: 'error', spImage: 'error-network', title: 'Load failed', text: 'Could not load audit logs.' });
        });
    }

    function getSelectedAuditIds() {
        return $('#alTable .alRowCheck:checked').map(function () { return $(this).data('id'); }).get();
    }

    function updateBulkDeleteState() {
        const ids = getSelectedAuditIds();
        $('#alSelectedCount').text(ids.length);
        $('#alBulkDeleteBtn').prop('disabled', ids.length === 0);
        const total = $('#alTable .alRowCheck').length;
        $('#alSelectAll').prop('checked', total > 0 && ids.length === total);
        $('#alSelectAll').prop('indeterminate', ids.length > 0 && ids.length < total);
    }

    $('#alSelectAll').on('change', function () {
        $('#alTable .alRowCheck').prop('checked', $(this).is(':checked'));
        updateBulkDeleteState();
    });

    $(document).on('change', '.alRowCheck', function () {
        updateBulkDeleteState();
    });

    $(document).on('click', '.alEditBtn', function () {
        const id = $(this).data('id');
        const a  = alData.find(x => x.id == id);
        if (!a) return;

        $('#eaId').text(a.id);
        $('#eaAction').val(a.action);
        $('#eaRecordId').val(a.record_id ?? '');
        $('#eaTableName').val(a.table_name ?? '');
        $('#eaIpAddress').val(a.ip_address ?? '');
        $('#eaDeviceName').val(a.device_name ?? '');
        $('#eaOldValues').val(a.old_values ?? '');
        $('#eaNewValues').val(a.new_values ?? '');

        bootstrap.Modal.getOrCreateInstance(document.getElementById('editAuditModal')).show();
    });

    $('#eaSaveBtn').on('click', function () {
        const id = $('#eaId').text();
        const $btn = $(this).prop('disabled', true);

        $.post('/backend/data_mngt/audit_logs_api.php', {
            action: 'update',
            id: id,
            action_val: $('#eaAction').val(),
            table_name: $('#eaTableName').val(),
            record_id: $('#eaRecordId').val(),
            old_values: $('#eaOldValues').val(),
            new_values: $('#eaNewValues').val(),
            ip_address: $('#eaIpAddress').val(),
            device_name: $('#eaDeviceName').val()
        }, null, 'json').done(function (res) {
            $btn.prop('disabled', false);
            if (!res.success) { Swal.fire({ icon: 'error', title: 'Update failed', text: res.message }); return; }
            bootstrap.Modal.getInstance(document.getElementById('editAuditModal')).hide();
            Swal.fire({ icon: 'success', title: 'Saved', text: res.message, timer: 1400, showConfirmButton: false });
            loadAuditLogs(alCurrentDevice);
        }).fail(function () {
            $btn.prop('disabled', false);
            Swal.fire({ icon: 'error', spImage: 'error-network', title: 'Network error', text: 'Could not reach the server. Please try again.' });
        });
    });

    $(document).on('click', '.alDeleteBtn', function () {
        const id = $(this).data('id');
        const a  = alData.find(x => x.id == id);
        if (!a) return;

        const label = `Audit Log #${a.id} (${esc(a.action)})`;
        const info  = `${esc(a.table_name)} · record #${a.record_id ?? '—'} · ${fmtDate(a.created_at)}`;

        confirmAdminDelete(label, info).then((result) => {
            if (!result.isConfirmed) return;
            $.post('/backend/data_mngt/audit_logs_api.php', { action: 'delete', id: id, admin_password: result.value }, null, 'json')
                .done(function (res) {
                    if (!res.success) { Swal.fire({ icon: 'error', title: 'Delete failed', text: res.message }); return; }
                    Swal.fire({ icon: 'success', spImage: 'success-circle', title: 'Deleted', text: res.message, timer: 1400, showConfirmButton: false });
                    loadAuditLogs(alCurrentDevice);
                }).fail(function () {
                    Swal.fire({ icon: 'error', spImage: 'error-network', title: 'Network error', text: 'Could not reach the server. Please try again.' });
                });
        });
    });

    $('#alBulkDeleteBtn').on('click', function () {
        const ids = getSelectedAuditIds();
        if (!ids.length) return;
        confirmAdminDelete(
            `${ids.length} audit log ${ids.length === 1 ? 'entry' : 'entries'}`,
            'This action cannot be undone.'
        ).then((result) => {
            if (!result.isConfirmed) return;
            const pw = result.value;
            const requests = ids.map(function (id) {
                return $.post('/backend/data_mngt/audit_logs_api.php', { action: 'delete', id: id, admin_password: pw }, null, 'json');
            });
            Promise.all(requests).then(function (results) {
                const failed = results.filter(function (r) { return !r || !r.success; }).length;
                if (failed) {
                    Swal.fire({ icon: 'warning', title: 'Partially deleted', text: failed + ' entr' + (failed === 1 ? 'y' : 'ies') + ' could not be deleted.' });
                } else {
                    Swal.fire({ icon: 'success', spImage: 'success-circle', title: 'Deleted', text: ids.length + ' entr' + (ids.length === 1 ? 'y' : 'ies') + ' deleted.', timer: 1400, showConfirmButton: false });
                }
                loadAuditLogs(alCurrentDevice);
            }).catch(function () {
                Swal.fire({ icon: 'error', spImage: 'error-network', title: 'Network error', text: 'Could not reach the server. Please try again.' });
            });
        });
    });

    /* ── Init: build the DataTables only once the Audit Logs tab is first shown,
       since DataTables mis-measures column widths on a hidden tab ── */
    document.getElementById('tab-btn-audit').addEventListener('shown.bs.tab', function () {
        if (!alInitialized) {
            initAuditTables();
        } else {
            alDeviceTable.columns.adjust();
            if (alTable) alTable.columns.adjust();
        }
    });

});
</script>

<!-- ══════════════ LISTS TAB JS ══════════════ -->
<script>
(function () {
    var LISTS = <?= json_encode($listAll) ?>;
    var META  = <?= json_encode(LIST_META) ?>;
    var PROT  = <?= json_encode(LIST_PROTECTED) ?>;
    var CSRF  = <?= json_encode($_SESSION['csrf_token']) ?>;
    var API   = '/backend/data_mngt/lists_api.php';
    var cur   = Object.keys(META)[0];

    var pills = document.getElementById('lsPills');
    var items = document.getElementById('lsItems');
    var inp   = document.getElementById('lsNew');

    function api(data) {
        data.list = cur;
        data.csrf_token = CSRF;
        return fetch(API, {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: new URLSearchParams(data).toString()
        }).then(function (r) { return r.json(); })
          .catch(function () { return { ok: false, msg: 'Could not reach the server. Please try again.', network: true }; });
    }

    function handle(res) {
        if (res && res.network) {
            Swal.fire({icon: 'error', spImage: 'error-network', title: 'Network error', text: res.msg});
            return false;
        }
        if (!res.ok) {
            Swal.fire({icon: 'error', title: 'Error', text: res.msg || 'Failed.'});
            return false;
        }
        LISTS[cur] = res.items;
        render();
        return true;
    }

    function isProt(v) { return (PROT[cur] || []).indexOf(v) !== -1; }
    function escList(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function mk(cls, icon, title, fn, dis) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + cls;
        b.title = title;
        b.disabled = !!dis;
        b.innerHTML = '<i class="bi bi-' + icon + '"></i>';
        b.addEventListener('click', fn);
        return b;
    }

    function move(i, d) {
        var a = LISTS[cur].slice(), j = i + d;
        if (j < 0 || j >= a.length) return;
        var t = a[i]; a[i] = a[j]; a[j] = t;
        api({action: 'reorder', ids: a.map(function (x) { return x.id; }).join(',')}).then(handle);
    }

    function render() {
        pills.innerHTML = '';
        Object.keys(META).forEach(function (k) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm ' + (k === cur ? 'btn-primary' : 'btn-outline-primary');
            b.textContent = META[k].label;
            b.addEventListener('click', function () { cur = k; render(); });
            pills.appendChild(b);
        });

        document.getElementById('lsImport').style.display = META[cur].import ? '' : 'none';
        document.getElementById('lsNote').textContent =
            'Changes here do not alter existing resident records. ' +
            ((PROT[cur] || []).length ? 'Locked values are used by system logic. ' : '') +
            (META[cur].import ? 'This is a suggestion list; users can still type any value.' : '');

        items.innerHTML = '';
        var list = LISTS[cur];
        if (!list.length) {
            var e = document.createElement('div');
            e.className = 'text-center text-muted p-4';
            e.textContent = 'No items yet.';
            items.appendChild(e);
            return;
        }

        list.forEach(function (it, i) {
            var locked = isProt(it.value);
            var row = document.createElement('div');
            row.className = 'ls-row';

            var v = document.createElement('span');
            v.className = 'ls-val';
            v.textContent = it.value;
            row.appendChild(v);

            if (locked) {
                var l = document.createElement('i');
                l.className = 'bi bi-lock-fill text-warning';
                l.title = 'Required by system';
                row.appendChild(l);
            }

            row.appendChild(mk('btn-outline-secondary', 'arrow-up', 'Move up', function () { move(i, -1); }, i === 0));
            row.appendChild(mk('btn-outline-secondary', 'arrow-down', 'Move down', function () { move(i, 1); }, i === list.length - 1));
            row.appendChild(mk('btn-outline-warning', 'pen', 'Rename', function () {
                Swal.fire({title: 'Rename', input: 'text', inputValue: it.value, showCancelButton: true})
                    .then(function (r) {
                        if (r.isConfirmed) api({action: 'rename', id: it.id, value: r.value}).then(handle);
                    });
            }, locked));
            row.appendChild(mk('btn-outline-danger', 'trash3', 'Delete', function () {
                Swal.fire({icon: 'warning', spImage: 'warning-delete', title: 'Delete item?', html: '"<strong>' + escList(it.value) + '</strong>" will be removed from this list.', showCancelButton: true, confirmButtonColor: '#dc3545'})
                    .then(function (r) {
                        if (r.isConfirmed) api({action: 'delete', id: it.id}).then(handle);
                    });
            }, locked));

            items.appendChild(row);
        });
    }

    function add() {
        var v = inp.value.trim();
        if (!v) return;
        api({action: 'add', value: v}).then(function (res) {
            if (handle(res)) { inp.value = ''; inp.focus(); }
        });
    }

    document.getElementById('lsAdd').addEventListener('click', add);
    inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') add(); });
    document.getElementById('lsImport').addEventListener('click', function () {
        api({action: 'import_existing'}).then(handle);
    });

    render();
})();
</script>

<!-- ══════════════ ASSISTANCE TABS JS ══════════════ -->
<script>
(function () {
    /* Loads a fragment page into its tab the first time the tab is shown.
       The X-Requested-With header makes assistance.php / assistance_type.php
       return only their fragment (no header, no second jQuery).
       jQuery's .html() runs the fragment's own <script>, so add / rename /
       delete work exactly as in the navbar modal. */
    function wire(tabBtnId, hostId) {
        var btn  = document.getElementById(tabBtnId);
        var host = document.getElementById(hostId);
        if (!btn || !host) return;
        var loaded = false;

        function load() {
            host.innerHTML = '<div class="text-center text-muted py-5"><div class="spinner-border spinner-border-sm text-primary"></div></div>';
            $.ajax({
                url: host.dataset.src,
                type: 'GET',
                cache: false,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).done(function (html) {
                loaded = true;
                $(host).html(html);
                addMoving(host, host.dataset.order);
            }).fail(function (xhr) {
                loaded = false;   // try again next time the tab opens
                host.innerHTML =
                    '<div class="text-center text-danger py-5">' +
                        '<i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>' +
                        'Could not load this section (HTTP ' + xhr.status + ').' +
                    '</div>';
            });
        }

        btn.addEventListener('shown.bs.tab', function () { if (!loaded) load(); });
    }

    /* ── Move up / down for Assistance and Assistance Type ──
       The rows come from the fragment; the arrows, the saved order and the
       save request live here (?order_api=…), so the fragments stay as they are. */
    var ORDER_CSRF = <?= json_encode($_SESSION['csrf_token']) ?>;
    var ARROWS = '<button type="button" class="asst-btn move" data-act="up" title="Move up" aria-label="Move up"><i class="bi bi-arrow-up"></i></button>' +
                 '<button type="button" class="asst-btn move" data-act="down" title="Move down" aria-label="Move down"><i class="bi bi-arrow-down"></i></button>';

    function addMoving(host, which) {
        var list = host.querySelector('.asst-list');
        if (!list || !which) return;
        if (host.querySelector('[data-act="up"]')) return;   // the fragment already has its own arrows
        var search = host.querySelector('input[type="text"]:not(.asst-input)');
        var hint = host.querySelector('.asst-hint');
        var note = document.createElement('span');
        note.className = 'dm-order';
        if (hint) {
            hint.insertAdjacentHTML('beforeend', ' <i class="bi bi-arrow-up"></i><i class="bi bi-arrow-down"></i> moves an item; the order is saved automatically.');
            hint.appendChild(note);
        }
        function say(t, cls) { note.textContent = t ? ' ' + t : ''; note.className = 'dm-order' + (cls ? ' ' + cls : ''); }

        var rows = function () { return Array.prototype.slice.call(list.querySelectorAll('.asst-item:not(.is-new)')); };
        function searching() { return !!(search && search.value.trim()); }
        // Fragment's own numbering runs on its search input
        function renumber() { if (search) search.dispatchEvent(new Event('input', { bubbles: true })); }

        function addArrows() {
            rows().forEach(function (it) {
                if (it.querySelector('[data-act="up"]')) return;
                var save = it.querySelector('[data-act="save"]');
                if (save) save.insertAdjacentHTML('beforebegin', ARROWS);
            });
            buttons();
        }
        function buttons() {
            var r = rows(), s = searching();
            r.forEach(function (it, i) {
                var up = it.querySelector('[data-act="up"]'), dn = it.querySelector('[data-act="down"]');
                if (up) { up.disabled = s || i === 0;            up.title = s ? 'Clear the search to move' : 'Move up'; }
                if (dn) { dn.disabled = s || i === r.length - 1; dn.title = s ? 'Clear the search to move' : 'Move down'; }
            });
        }

        // Show the saved order (the fragment lists newest first)
        $.getJSON(location.pathname, { order_api: which, _: Date.now() }).done(function (d) {
            if (!d || !d.ok || !d.ids) return;
            d.ids.forEach(function (id) {
                var el = list.querySelector('.asst-item[data-id="' + id + '"]');
                if (el) list.appendChild(el);
            });
            renumber(); buttons();
        });
        addArrows();

        // New rows saved by the fragment get arrows too; deleted rows update the ends
        new MutationObserver(function () { addArrows(); }).observe(list, { childList: true, subtree: true });
        if (search) search.addEventListener('input', buttons);

        var t = null, seq = 0;
        function save() {
            clearTimeout(t);
            say('Saving order…');
            t = setTimeout(function () {
                var my = ++seq;
                var ids = rows().map(function (it) { return it.dataset.id; }).filter(function (id) { return /^\d+$/.test(id); });
                $.ajax({ url: location.pathname + '?order_api=' + encodeURIComponent(which), type: 'POST', dataType: 'json',
                         data: { ids: ids.join(','), csrf_token: ORDER_CSRF } })
                    .done(function (d) {
                        if (my !== seq) return;
                        if (!d || !d.ok) { say('Order not saved.', 'bad'); Swal.fire({ icon: 'error', title: 'Order not saved', text: (d && d.msg) || 'Please try again.' }); return; }
                        say('Order saved.', 'ok');
                        setTimeout(function () { if (my === seq) say(''); }, 2000);
                    })
                    .fail(function (xhr) {
                        if (my !== seq) return;
                        say('Order not saved.', 'bad');
                        var msg = xhr.responseJSON && xhr.responseJSON.msg;
                        Swal.fire({ icon: 'error', spImage: msg ? 'error-failed' : 'error-network', title: 'Order not saved', text: msg || 'Could not reach the server. Please try again.' });
                    });
            }, 500);
        }

        function move(it, dir) {
            if (searching()) return;
            var r = rows(), i = r.indexOf(it), j = i + dir;
            if (i < 0 || j < 0 || j >= r.length) return;
            if (dir < 0) list.insertBefore(it, r[j]); else list.insertBefore(r[j], it);
            it.classList.remove('moved'); void it.offsetWidth; it.classList.add('moved');
            renumber(); buttons();
            if (it.scrollIntoView) it.scrollIntoView({ block: 'nearest' });
            save();
        }
        host.addEventListener('click', function (e) {
            var b = e.target.closest('[data-act="up"],[data-act="down"]');
            if (!b || b.disabled) return;
            move(b.closest('.asst-item'), b.dataset.act === 'up' ? -1 : 1);
            if (!b.disabled) b.focus();
        });
        // Alt + ↑ / ↓ while editing a name
        host.addEventListener('keydown', function (e) {
            if (!e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
            var it = e.target.closest('.asst-item');
            if (!it || it.classList.contains('is-new')) return;
            e.preventDefault();
            move(it, e.key === 'ArrowUp' ? -1 : 1);
            e.target.focus();
        });
    }

    wire('tab-btn-assistance',      'assistanceHost');
    wire('tab-btn-assistance-type', 'assistanceTypeHost');

    /* Assistance dropdown: opened by hand instead of data-bs-toggle="dropdown".
       Bootstrap's JS is on this page twice (header.php + this page), so its
       own dropdown handler fires twice per click — open, then straight back
       closed. This toggle doesn't depend on that. */
    var toggle = document.getElementById('tab-btn-assistance-menu');
    var menu   = toggle ? toggle.nextElementSibling : null;
    if (toggle && menu) {
        function setOpen(open) {
            menu.classList.toggle('show', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            setOpen(!menu.classList.contains('show'));
        });
        // Picking Assistance / Assistance Type closes the menu (the tab still opens)
        menu.addEventListener('click', function (e) {
            if (e.target.closest('.dropdown-item')) setOpen(false);
        });
        document.addEventListener('click', function (e) {
            if (!menu.contains(e.target) && e.target !== toggle) setOpen(false);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') setOpen(false);
        });
        // Another tab chosen: the Assistance toggle is no longer the active one
        document.querySelectorAll('#dashTabNav > li > .nav-link:not(.dropdown-toggle)').forEach(function (b) {
            b.addEventListener('shown.bs.tab', function () { toggle.classList.remove('active'); });
        });
        ['tab-btn-assistance', 'tab-btn-assistance-type'].forEach(function (id) {
            var item = document.getElementById(id);
            if (item) item.addEventListener('shown.bs.tab', function () { toggle.classList.add('active'); });
        });
    }
})();
</script>

<script>
if (window.history.replaceState) {
    window.history.replaceState(null, null, window.location.href);
}
</script>

</body>
</html>