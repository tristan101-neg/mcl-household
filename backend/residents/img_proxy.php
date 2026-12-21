<?php
// Nothing must precede this <?php tag — no BOM, no blank line, no whitespace.
// If this file was ever saved with "UTF-8 with BOM" encoding, re-save it as
// plain UTF-8 (no BOM) — a BOM here silently corrupts every image response.

if (headers_sent($hsFile, $hsLine)) {
    error_log("img_proxy.php: headers already sent before script ran — output started in $hsFile:$hsLine");
    http_response_code(500);
    exit;
}

$file = basename($_GET['f'] ?? '');
if (!$file || strpos($file, '..') !== false || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $file)) {
    http_response_code(400);
    exit;
}

$path = '/home/u562908097/domains/mclcares.com/public_html/sub_domain_office/assets/img/id-picture/' . $file;

if (!file_exists($path) || !is_readable($path)) {
    http_response_code(404);
    exit;
}

// Validate it's actually a decodable image before serving — if the file on
// disk is corrupted/truncated, fail with a clean 415 instead of streaming
// garbage bytes that the browser can't render (and that <img onerror> may
// not reliably catch).
$info = @getimagesize($path);
if ($info === false) {
    error_log('img_proxy.php: file exists but is not a valid image — ' . $path);
    http_response_code(415);
    exit;
}

$mime = $info['mime'];

while (ob_get_level() > 0) {
    ob_end_clean();
}

$filesize = filesize($path);

header('Content-Type: ' . $mime);
header('Content-Length: ' . $filesize);
header('Cache-Control: public, max-age=86400');
header('Accept-Ranges: none');
header('X-Content-Type-Options: nosniff');

$success = readfile($path);

if ($success === false) {
    error_log('img_proxy.php: readfile failed for ' . $path);
}
exit;