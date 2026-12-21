<?php
// backend/data_mngt/view_code.php — admin-only viewer for the list-management source files
if (session_status() === PHP_SESSION_NONE) session_start();

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

// Whitelist: label => path. Only these files can be viewed.
$files = [
    'lists_api.php' => __DIR__ . '/lists_api.php',
    'lists.php'     => __DIR__ . '/../../includes/lists.php',
];

$sel = $_GET['f'] ?? 'lists_api.php';
if (!isset($files[$sel])) $sel = 'lists_api.php';

$path = $files[$sel];
$code = is_readable($path) ? file_get_contents($path) : null;

// Download
if ($code !== null && isset($_GET['download'])) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $sel . '"');
    echo $code;
    exit;
}

$lines = $code !== null ? substr_count($code, "\n") + 1 : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>View Code — <?= htmlspecialchars($sel) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
body { background:#f6f7fb; }
.hdr { background:#0073ea; color:#fff; padding:12px 18px; font-weight:700; }
.code-wrap { background:#1e1e2e; color:#cdd6f4; border-radius:0 0 6px 6px; overflow:auto; max-height:75vh; }
.code-wrap pre { margin:0; padding:14px 0; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.82rem; line-height:1.5; counter-reset:ln; }
.code-wrap .ln { display:block; padding:0 16px 0 0; white-space:pre; }
.code-wrap .ln::before { counter-increment:ln; content:counter(ln); display:inline-block; width:3.2em; margin-right:14px; text-align:right; color:#6c7086; user-select:none; }
</style>
</head>
<body>
<div class="container py-4" style="max-width:1000px;">
    <div class="hdr rounded-top d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span><i class="bi bi-file-earmark-code me-2"></i><?= htmlspecialchars($sel) ?><?php if ($code !== null): ?> <small class="fw-normal opacity-75">(<?= $lines ?> lines)</small><?php endif; ?></span>
        <div class="d-flex gap-2">
            <?php foreach ($files as $label => $_): ?>
            <a href="?f=<?= urlencode($label) ?>" class="btn btn-sm <?= $label === $sel ? 'btn-light' : 'btn-outline-light' ?>"><?= htmlspecialchars($label) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($code === null): ?>
        <div class="alert alert-danger rounded-0 mb-0">File not found: <code><?= htmlspecialchars($sel) ?></code>. Check the path in <code>$files</code>.</div>
    <?php else: ?>
        <div class="bg-white border border-top-0 p-2 d-flex gap-2">
            <button type="button" id="copyBtn" class="btn btn-sm btn-primary"><i class="bi bi-clipboard me-1"></i>Copy code</button>
            <a href="?f=<?= urlencode($sel) ?>&download=1" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Download</a>
        </div>
        <div class="code-wrap"><pre id="codeBlock"><?php
            foreach (explode("\n", $code) as $line) {
                echo '<span class="ln">' . htmlspecialchars($line) . "</span>";
            }
        ?></pre></div>
        <textarea id="rawCode" style="position:absolute;left:-9999px;" readonly><?= htmlspecialchars($code) ?></textarea>
    <?php endif; ?>
</div>

<script>
var copyBtn = document.getElementById('copyBtn');
if (copyBtn) {
    copyBtn.addEventListener('click', function () {
        var raw = document.getElementById('rawCode');
        var done = function () {
            copyBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Copied';
            setTimeout(function () { copyBtn.innerHTML = '<i class="bi bi-clipboard me-1"></i>Copy code'; }, 1600);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(raw.value).then(done);
        } else {
            raw.select(); document.execCommand('copy'); done();
        }
    });
}
</script>
</body>
</html>