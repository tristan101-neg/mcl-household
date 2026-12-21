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

// ── Access checks ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(['ok' => false, 'msg' => 'POST only.'], 405);
if (!isset($_SESSION['user_id']))          reply(['ok' => false, 'msg' => 'Not authenticated.'], 401);

// Same rule as the page: only encoder and admin may change photos
if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true)) {
    reply(['ok' => false, 'msg' => 'You do not have permission to delete photos.'], 403);
}

$personId = intval($_POST['person_id'] ?? 0);
if (!$personId) reply(['ok' => false, 'msg' => 'Missing person_id.']);

try {
    $db = getDB();

    // ── Find the current photo ───────────────────────────────────────────────
    $stmt = $db->prepare("SELECT profile_image FROM persons WHERE id = ?");
    $stmt->execute([$personId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) reply(['ok' => false, 'msg' => 'Person not found.']);

    // basename() prevents any path tricks stored in the column
    $oldImage = basename((string)($row['profile_image'] ?? ''));
    if ($oldImage === '') reply(['ok' => false, 'msg' => 'This resident has no uploaded photo.']);

    // ── Clear the database record ────────────────────────────────────────────
    $db->prepare("UPDATE persons SET profile_image = '' WHERE id = ?")
       ->execute([$personId]);

    // ── Remove the file (checks both possible res-img locations) ─────────────
    $dirs = [
        dirname(__DIR__, 3) . '/assets/res-img/',   // public_html/assets/res-img  (correct)
        __DIR__ . '/../../assets/res-img/',          // backend/assets/res-img      (old path)
    ];
    foreach ($dirs as $d) {
        $path = $d . $oldImage;
        if (is_file($path)) @unlink($path);
    }

    // ── Audit log ────────────────────────────────────────────────────────────
    try {
        $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);
        $audit->logUpdate('persons', $personId,
            ['profile_image' => $oldImage],
            ['profile_image' => '']
        );
    } catch (Throwable $e) {
        error_log('delete_photo audit: ' . $e->getMessage());
    }

    reply(['ok' => true]);

} catch (Throwable $e) {
    reply(['ok' => false, 'msg' => 'Server error: ' . $e->getMessage()], 500);
}