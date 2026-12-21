<?php
date_default_timezone_set('Asia/Manila');

// Secrets are kept in secrets.php, which is NOT in Git.
// Local:  includes/secrets.php
// Server: one folder above public_html
$secretsFile = __DIR__ . '/secrets.php';
if (!file_exists($secretsFile)) {
    $secretsFile = dirname(__DIR__, 2) . '/secrets.php';
}
if (!file_exists($secretsFile)) {
    http_response_code(500);
    exit('Configuration error: secrets.php not found.');
}
$secrets = require $secretsFile;

define('DB_HOST', $secrets['DB_HOST'] ?? 'localhost');
define('DB_USER', $secrets['DB_USER'] ?? '');
define('DB_PASS', $secrets['DB_PASS'] ?? '');
define('DB_NAME', $secrets['DB_NAME'] ?? '');

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }
    return $pdo;
}

// Voter database (citizens_master_list)
define('VOTER_DB_DSN',  $secrets['VOTER_DB_DSN']  ?? '');
define('VOTER_DB_USER', $secrets['VOTER_DB_USER'] ?? '');
define('VOTER_DB_PASS', $secrets['VOTER_DB_PASS'] ?? '');

// Anthropic API (server-side only; never put these in JavaScript)
define('ANTHROPIC_API_KEY',      $secrets['ANTHROPIC_API_KEY']      ?? '');
define('ANTHROPIC_WORKSPACE_ID', $secrets['ANTHROPIC_WORKSPACE_ID'] ?? '');

unset($secrets, $secretsFile);