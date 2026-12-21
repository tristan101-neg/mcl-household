<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

header('Content-Type: application/json');

function reply(array $a, int $code = 200) {
    http_response_code($code);
    echo json_encode($a);
    exit;
}

if (!isset($_SESSION['user_id'])) reply(['ok' => false, 'msg' => 'Not authenticated.'], 401);

$personId = intval($_POST['person_id'] ?? 0);
if (!$personId) reply(['ok' => false, 'msg' => 'Missing person_id.']);

if (empty($_FILES['profile_image']) || $_FILES['profile_image']['error'] !== UPLOAD_ERR_OK) {
    reply(['ok' => false, 'msg' => 'No file uploaded or upload error.']);
}

$file = $_FILES['profile_image'];
if ($file['size'] > 5 * 1024 * 1024) reply(['ok' => false, 'msg' => 'File is too large (max 5MB).']);

// Real image check + extension from the actual image type
$imageInfo = @getimagesize($file['tmp_name']);
$types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
if ($imageInfo === false || !isset($types[$imageInfo[2]])) {
    reply(['ok' => false, 'msg' => 'Only JPG, PNG, or WEBP images are allowed.']);
}
$ext = $types[$imageInfo[2]];

try {
    $db = getDB();

    $stmt = $db->prepare("SELECT profile_image FROM persons WHERE id = ?");
    $stmt->execute([$personId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existing === false) reply(['ok' => false, 'msg' => 'Person not found.']);

    // public_html/assets/res-img  (this file is in public_html/backend/pages/residents/)
    $uploadDir = dirname(__DIR__, 3) . '/assets/res-img/';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        reply(['ok' => false, 'msg' => 'Cannot create folder: ' . $uploadDir], 500);
    }
    if (!is_writable($uploadDir)) {
        reply(['ok' => false, 'msg' => 'Folder is not writable: ' . $uploadDir], 500);
    }

    $filename = 'person_' . $personId . '_' . time() . '.' . $ext;
    $destPath = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath) || !is_file($destPath)) {
        reply(['ok' => false, 'msg' => 'Failed to save file to: ' . $destPath], 500);
    }

    $oldImage = basename((string)($existing['profile_image'] ?? ''));

    $db->prepare("UPDATE persons SET profile_image = ? WHERE id = ?")
       ->execute([$filename, $personId]);

    if ($oldImage !== '' && $oldImage !== $filename && is_file($uploadDir . $oldImage)) {
        @unlink($uploadDir . $oldImage);
    }

    $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);
    $audit->logUpdate('persons', $personId,
        ['profile_image' => $oldImage],
        ['profile_image' => $filename]
    );

    reply([
        'ok'       => true,
        'filename' => $filename,
        'url'      => '/assets/res-img/' . $filename,
    ]);

} catch (Throwable $e) {
    reply(['ok' => false, 'msg' => 'Server error: ' . $e->getMessage()], 500);
}