<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* JSON for the app (?api=…). Each request has its own file in api/ (api/<name>.php).
   Saving residents / assistance still goes through the website's own handlers. */
function apk_api(string $what): void {
    if (empty($_SESSION['user_id'])) apk_json(['ok' => false, 'msg' => 'Your session has ended. Please sign in again.'], 401);
    session_write_close();
    $db = getDB();
    $lim = 30;
    $off = max(0, (int)($_GET['offset'] ?? 0));

    if ($what === 'ping') apk_json(['ok' => true]);   // keeps the session alive
    $file = APK_ROOT . '/api/' . $what . '.php';
    if (!preg_match('/^[a-z]+$/', $what) || !is_file($file)) apk_json(['ok' => false, 'msg' => 'Unknown request.'], 400);
    try {
        require $file;
        apk_json(['ok' => false, 'msg' => 'Unknown request.'], 400);
    } catch (Throwable $e) {
        error_log('household_apk api ' . $what . ': ' . $e->getMessage());
        apk_json(['ok' => false, 'msg' => 'Something went wrong. Please try again.'], 500);
    }
}
