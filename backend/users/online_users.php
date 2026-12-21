<?php
//Check all active sessions
date_default_timezone_set('Asia/Manila');
session_start();
require_once __DIR__ . '/../../includes/config.php';
header('Content-Type: application/json');
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([]);
    exit;
}
try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");
    // ── Heal this session's own is_active before reading ──
    // is_active can get flipped to 0 by logout_beacon.php firing on a
    // reload (client JS can't reliably tell reload apart from a real
    // close before unload happens). Since this endpoint is being hit at
    // all with a valid session, that proves this device is genuinely
    // active — heal it here so this fetch never shows the caller's own
    // session as "offline" right after a reload. last_seen is
    // login-driven only (see key_login.php/resumeExistingSession()) and
    // is deliberately NOT touched here.
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['session_token'])) {
        $db->prepare("
            UPDATE user_sessions
            SET is_active = 1
            WHERE user_id = ? AND session_token = ?
              AND revoked = 0
        ")->execute([$_SESSION['user_id'], $_SESSION['session_token']]);
    }
    $stmt = $db->prepare("
        SELECT
            u.id,
            u.username,
            u.first_name,
            u.last_name,
            u.role,
            us.profile_image,
            us.session_token,
            us.device_name,
            us.login_time,
            us.last_seen,
            us.is_active,
            us.revoked,
            us.revoked_at,
            us.owner_decision
        FROM user_sessions us
        JOIN users u ON u.id = us.user_id
        WHERE us.is_active = 1
        ORDER BY us.last_seen DESC
    ");
    $stmt->execute();
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([]);
}