<?php
ob_start();
date_default_timezone_set('Asia/Manila');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';

$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';

// Send a JSON reply (AJAX) or redirect (normal form post)
function respond(bool $isAjax, array $json, string $redirect): void {
    if ($isAjax) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        echo json_encode($json);
    } else {
        header('Location: ' . $redirect);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

// Empty fields
if ($username === '' || $password === '') {
    $fieldErrors = [];
    if ($username === '') $fieldErrors['username'] = 'Please enter your username';
    if ($password === '') $fieldErrors['password'] = 'Please enter your password';
    $_SESSION['field_errors'] = $fieldErrors;
    $_SESSION['old_username'] = $username;
    respond($isAjax, ['success' => false, 'fieldErrors' => $fieldErrors], 'login.php');
}

try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");

    $db->exec("
        UPDATE persons
        SET age = TIMESTAMPDIFF(YEAR, birthday, CURDATE())
        WHERE birthday IS NOT NULL
          AND birthday != '0000-00-00'
          AND age != TIMESTAMPDIFF(YEAR, birthday, CURDATE())
    ");

    $stmt = $db->prepare("SELECT * FROM users WHERE BINARY username = ? LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password'])) {
        $fieldErrors = [
            'username' => 'Invalid username or password.',
            'password' => 'Invalid username or password.',
        ];
        $_SESSION['field_errors'] = $fieldErrors;
        $_SESSION['old_username'] = $username;
        respond($isAjax, ['success' => false, 'fieldErrors' => $fieldErrors], 'login.php');
    }

    session_regenerate_id(true);

    $displayName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    if ($displayName === '') {
        $displayName = $user['username'];
    }

    $_SESSION['user_id']       = $user['id'];
    $_SESSION['username']      = $user['username'];
    $_SESSION['role']          = $user['role'] ?? 'user';
    $_SESSION['logged_in']     = true;
    $_SESSION['first_name']    = $user['first_name'] ?? '';
    $_SESSION['last_name']     = $user['last_name'] ?? '';
    $_SESSION['profile_image'] = $user['profile_image'] ?? '';
    $_SESSION['device_name']   = $displayName;

    $db->prepare("UPDATE users SET login_time = NOW() WHERE id = ?")->execute([$user['id']]);

    respond($isAjax, ['success' => true, 'redirect' => '/backend/pages/index.php'], 'backend/pages/index.php');

} catch (Throwable $e) {
    error_log('Login error: ' . $e->getMessage());
    $_SESSION['login_error']  = 'Something went wrong. Please try again.';
    $_SESSION['old_username'] = $username;
    respond($isAjax, ['success' => false, 'error' => 'Something went wrong. Please try again.'], 'login.php');
}