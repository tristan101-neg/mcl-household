<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* ── Voter ID picture proxy: ?img=<file>&w=<px> ─────────────────────── */
if (isset($_GET['img'])) {
    session_write_close();
    $file = basename(trim((string)$_GET['img']));
    if ($file === '' || !preg_match('/^[\w\-. ]+\.(jpe?g|png|gif|webp)$/i', $file)) { http_response_code(400); exit; }
    $data = null;
    if (is_readable(SC_ID_PIC_DIR . $file)) {
        $data = @file_get_contents(SC_ID_PIC_DIR . $file);
    } elseif (function_exists('curl_init')) {
        $ch = curl_init(SC_ID_PIC_URL . rawurlencode($file));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'MCLCares-Scanner/1.0']);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code < 200 || $code >= 300) $data = null;
    }
    if (!$data || !($info = @getimagesizefromstring($data))) { http_response_code(404); exit; }
    $mime = $info['mime'];
    // Shrink big ID photos for the phone (needs GD; otherwise sent as is)
    $w = max(0, min(1400, (int)($_GET['w'] ?? 0)));
    if ($w && function_exists('imagecreatefromstring') && $info[0] > $w * 1.3 && ($src = @imagecreatefromstring($data))) {
        $h = (int)round($info[1] * $w / $info[0]);
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start(); imagejpeg($dst, null, 82); $data = ob_get_clean();
        $mime = 'image/jpeg';
        imagedestroy($src); imagedestroy($dst);
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}
