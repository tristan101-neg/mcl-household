<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../../includes/config.php';
header('Content-Type: application/json');

function jsonFail(string $msg): void {
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

if (empty($_SESSION['user_id'])) {
    jsonFail('Not authorized.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonFail('Invalid request method.');
}

$personId = filter_input(INPUT_POST, 'person_id', FILTER_VALIDATE_INT);
if (!$personId) {
    jsonFail('Invalid person.');
}

// Physical folder resident photos are actually saved to — same folder
// used for staff/user account photos, one level up from this file's
// backend/residents/ directory: backend/users/uploads/
define('PROFILE_IMG_DIR', dirname(__DIR__) . '/users/uploads/');

try {
    $db = getDB();

    $stmt = $db->prepare("SELECT profile_image FROM persons WHERE id = ?");
    $stmt->execute([$personId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        jsonFail('Person not found.');
    }

    $currentImg = trim($row['profile_image'] ?? '');
    if ($currentImg === '') {
        // Nothing to delete — treat as success (already in the desired state)
        echo json_encode(['ok' => true, 'msg' => 'No photo to remove.']);
        exit;
    }

    // Delete the DB reference first
    $upd = $db->prepare("UPDATE persons SET profile_image = NULL WHERE id = ?");
    $upd->execute([$personId]);

    // Then delete the physical file — sanitize with basename() the same
    // way img_proxy.php and upload flows do, to prevent path traversal
    $filename = basename($currentImg);
    $filePath = PROFILE_IMG_DIR . $filename;

    if ($filename !== '' && file_exists($filePath)) {
        @unlink($filePath);
        // Deliberately not treating unlink failure as a request failure —
        // the DB is already updated, so the UI shouldn't show an error
        // for a leftover orphaned file (permissions, etc.). Log it instead.
        if (file_exists($filePath)) {
            error_log("delete_profile_image.php: failed to unlink $filePath for person_id=$personId");
        }
    }

    require_once __DIR__ . '/../audit/AuditLogger.php';
    $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);
    $audit->logUpdate('persons', $personId,
        ['profile_image' => $currentImg],
        ['profile_image' => null]
    );

    echo json_encode(['ok' => true, 'msg' => 'Photo removed.']);

} catch (Throwable $e) {
    jsonFail('Server error: ' . $e->getMessage());
}