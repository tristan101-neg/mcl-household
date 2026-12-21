<?php
date_default_timezone_set('Asia/Manila');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';
try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");

    if (isset($_SESSION['user_id'])) {
        if (!empty($_SESSION['session_token'])) {
            // Normal case: deactivate exactly this session's row
            $db->prepare("
                UPDATE user_sessions
                SET is_active = 0
                WHERE user_id = ? AND session_token = ?
            ")->execute([$_SESSION['user_id'], $_SESSION['session_token']]);
        } else {
            // Safety net: an older/stale session without a token shouldn't
            // leave its row stuck on is_active = 1 forever. Deactivate the
            // most recently touched active row for this user instead.
            $db->prepare("
                UPDATE user_sessions
                SET is_active = 0
                WHERE user_id = ? AND is_active = 1
                ORDER BY last_seen DESC
                LIMIT 1
            ")->execute([$_SESSION['user_id']]);
        }
    }
} catch (Exception $e) {
    // non-fatal, continue to destroy session regardless
}
session_unset();
session_destroy();
header('Location: /login.php?reason=logged_out');
exit;