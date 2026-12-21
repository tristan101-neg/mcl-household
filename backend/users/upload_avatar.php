<?php
// /backend/users/upload_avatar.php
// Saves the logged-in user's own profile photo to users.profile_image.

require_once __DIR__ . '/../../includes/config.php';

header('Content-Type: application/json');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

if (empty($_SESSION['user_id'])) fail('Not authorized.', 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Invalid request.', 405);

$userId = (int) $_SESSION['user_id'];
$file   = $_FILES['profile_image'] ?? null;

if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) fail('No file uploaded.');
if ($file['error'] !== UPLOAD_ERR_OK)                fail('Upload failed. Error code: ' . $file['error']);
if ($file['size'] > 2 * 1024 * 1024)                 fail('Image must be less than 2MB.');

$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) fail('Only JPG, PNG, and WEBP allowed.');

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime  = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) fail('Invalid file content detected.');

$uploadDir = __DIR__ . '/../../assets/account-img/';
if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

try {
    $pdo = getDB();

    // Current image (so the old file can be removed afterwards)
    $stmt = $pdo->prepare("SELECT profile_image FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) fail('User not found.', 404);
    $oldImage = $row['profile_image'] ?? '';

    $newFilename = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $uploadDir . $newFilename)) {
        fail('Failed to save uploaded file.', 500);
    }

    $pdo->prepare("UPDATE users SET profile_image = ? WHERE id = ?")
        ->execute([$newFilename, $userId]);

    // Remove the previous photo
    if (!empty($oldImage)) {
        $oldPath = $uploadDir . basename($oldImage);
        if (is_file($oldPath)) @unlink($oldPath);
    }

    $_SESSION['profile_image'] = $newFilename;

    echo json_encode(['success' => true, 'filename' => $newFilename]);
} catch (Throwable $e) {
    error_log('upload_avatar: ' . $e->getMessage());
    fail('Could not save the photo. Please try again.', 500);
}