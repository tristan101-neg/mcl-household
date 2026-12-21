<?php
date_default_timezone_set('Asia/Manila');
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../includes/config.php';
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}
// ── Real idle time reported by the browser (ms since last click/scroll/
// keypress/etc — tracked client-side in header.php's keepAlive() IIFE) ──
// Without this, last_activity was being refreshed on every 20s ping
// regardless of whether the user actually touched the page, which meant
// the 1hr SESSION_TIMEOUT check in header.php could never fire while a
// tab was simply left open. Idle sessions now get force-logged-out here
// instead, the same way the JS-side 30min IDLE_LIMIT already does.
define('SERVER_IDLE_LIMIT_MS', 3600 * 1000); // 1 hour
$idleMs = isset($_GET['idle']) ? (int)$_GET['idle'] : 0;
if ($idleMs >= SERVER_IDLE_LIMIT_MS) {
    session_unset();
    session_destroy();
    http_response_code(401);
    exit;
}
$_SESSION['last_activity'] = time();
try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");
    $nowManila = date('Y-m-d H:i:s');
    // ── Update user_sessions table ──
    // last_ping_at — the ONLY thing keep_alive.php updates on
    // user_sessions now. Unconditional, every single 20s call.
    //
    // Matched by session_id, NOT session_token. session_token rotates
    // when a -01 key-login takeover resumes this same row from another
    // device (see key_login.php's resumeExistingSession()). Only a
    // normal page load through header.php resyncs
    // $_SESSION['session_token'] from the DB after that happens — this
    // AJAX endpoint never goes through that resync, so matching on
    // session_token here would silently stop updating last_ping_at the
    // moment a takeover rotates the token out from under this browser's
    // session. session_id is stable for the row's whole lifetime and
    // never rotates, so it's the safe key to match on.
    //
    // user_sessions.last_seen is deliberately NOT updated here —
    // that column is now login-driven only, refreshed at most once
    // a month, and only when an actual login/key-resume happens
    // (see key_login.php's resumeExistingSession(), which already
    // handles this). A 20s heartbeat ping must never touch it.
    if (!empty($_SESSION['session_id'])) {
        $db->prepare("
            UPDATE user_sessions
            SET last_ping_at = ?
            WHERE id = ? AND user_id = ?
        ")->execute([$nowManila, $_SESSION['session_id'], $_SESSION['user_id']]);
    }
    http_response_code(200);
} catch (Exception $e) {
    http_response_code(500);
}