<?php
// public_html/backend/residents/upload_photo.php
// Receives ONE photo + municipality + barangay. Finds the resident by the
// file name inside that barangay (no search_api.php needed), then saves it.
session_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

function out(array $a, int $code = 200) {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    echo json_encode($a);
    exit;
}
function fail(string $m, int $code = 400) { out(['success' => false, 'message' => $m], $code); }
function ignore(string $m)               { out(['success' => false, 'ignored' => true, 'message' => $m]); }

// Sorted set of words: ignores case, punctuation, word order.
// $stripExt = true only for FILE names.
function nameKey(string $s, bool $stripExt = false): string {
    $s = strtoupper($s);
    if ($stripExt) $s = preg_replace('/\.[A-Z0-9]{2,5}$/', '', $s);
    $s = preg_replace('/[_\-]+/', ' ', $s);
    $s = preg_replace('/[^A-Z0-9 ]/', '', $s);
    $w = array_values(array_filter(explode(' ', trim(preg_replace('/\s+/', ' ', $s)))));
    sort($w);
    return implode(' ', $w);
}

// ── Request checks ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only', 405);
if (empty($_SESSION['user_id']))           fail('Not logged in', 401);

$muni = strtoupper(trim($_POST['municipality'] ?? ''));
$brgy = strtoupper(trim($_POST['barangay'] ?? ''));
if ($muni === '' || $brgy === '') fail('Municipality and Barangay are required');

if (!isset($_FILES['profile_image'])) fail('No file received (larger than post_max_size?)');
$f = $_FILES['profile_image'];

if ($f['error'] !== UPLOAD_ERR_OK) {
    $map = [
        UPLOAD_ERR_INI_SIZE   => 'File exceeds upload_max_filesize in php.ini',
        UPLOAD_ERR_FORM_SIZE  => 'File exceeds form limit',
        UPLOAD_ERR_PARTIAL    => 'File only partially uploaded',
        UPLOAD_ERR_NO_FILE    => 'No file uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'Server temp folder missing',
        UPLOAD_ERR_CANT_WRITE => 'Server cannot write temp file',
    ];
    fail($map[$f['error']] ?? 'Upload error ' . $f['error'], 500);
}
if ($f['size'] > 5 * 1024 * 1024) fail('File is over 5MB');

$info    = @getimagesize($f['tmp_name']);
$allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
if (!$info || !isset($allowed[$info[2]])) fail('Not a valid image');

// ── Find the resident by name, inside the selected barangay ──────────────────
$fileKey = nameKey($f['name'], true);
if ($fileKey === '') ignore('File name is empty after cleaning');

$db = getDB();
// Same address rule as search_api.php: the household's address first, then the
// person's own. (Residents added by hand may have an empty address on `persons`
// and only get it from their household.)
$st = $db->prepare("
    SELECT p.id, p.last_name, p.first_name, p.middle_name, p.name_ext, p.profile_image
    FROM persons p
    LEFT JOIN households h ON h.id = p.household_id
    WHERE UPPER(COALESCE(NULLIF(TRIM(h.city_municipality),''), NULLIF(TRIM(p.city_municipality),''), '')) = ?
      AND UPPER(COALESCE(NULLIF(TRIM(h.barangay),''),          NULLIF(TRIM(p.barangay),''),          '')) = ?
");
$st->execute([$muni, $brgy]);
$residents = $st->fetchAll(PDO::FETCH_ASSOC);

if (!$residents) ignore("No residents in database for $brgy, $muni (check the spelling of the barangay/municipality stored in persons)");

$fullHits = [];
$shortHits = [];
foreach ($residents as $r) {
    $full  = nameKey(implode(' ', array_filter([$r['last_name'], $r['first_name'], $r['middle_name'], $r['name_ext']])));
    $short = nameKey(implode(' ', array_filter([$r['last_name'], $r['first_name'], $r['name_ext']])));
    if ($full  === $fileKey) $fullHits[]  = $r;
    if ($short === $fileKey) $shortHits[] = $r;
}

if (count($fullHits) === 1)       $p = $fullHits[0];
elseif (count($fullHits) > 1)     ignore('More than one resident has this exact name — rename the file to be unique');
elseif (count($shortHits) === 1)  $p = $shortHits[0];
elseif (count($shortHits) > 1)    ignore('More than one resident has this last + first name — include the middle name in the file name');
else                              ignore('No resident named "' . $fileKey . '" in ' . $brgy . ', ' . $muni . ' (' . count($residents) . ' residents checked)');

$id = (int)$p['id'];

// ── Folder: public_html/assets/res-img ───────────────────────────────────────
$dir = dirname(__DIR__, 2) . '/assets/res-img';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail('Cannot create folder: ' . $dir, 500);
if (!is_writable($dir))                        fail('Folder is not writable: ' . $dir, 500);

// ── Save file ────────────────────────────────────────────────────────────────
$newName = 'res_' . $id . '_' . time() . '.' . $allowed[$info[2]];
$target  = $dir . '/' . $newName;

if (!move_uploaded_file($f['tmp_name'], $target) || !is_file($target)) {
    error_log('upload_photo: could not write ' . $target);
    fail('Could not save the file to: ' . $target, 500);
}

// ── Update database ──────────────────────────────────────────────────────────
$oldName = (string)($p['profile_image'] ?? '');
try {
    $db->prepare("UPDATE persons SET profile_image = ? WHERE id = ?")->execute([$newName, $id]);
} catch (PDOException $e) {
    @unlink($target);
    error_log('upload_photo DB: ' . $e->getMessage());
    fail('Database update failed', 500);
}

if ($oldName !== '' && $oldName !== $newName && is_file($dir . '/' . basename($oldName))) {
    @unlink($dir . '/' . basename($oldName));
}

try {
    $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);
    $audit->logUpdate('persons', $id, ['profile_image' => $oldName], ['profile_image' => $newName]);
} catch (Throwable $e) {
    error_log('upload_photo audit: ' . $e->getMessage());
}

out([
    'success'  => true,
    'message'  => 'Uploaded',
    'file'     => $newName,
    'resident' => trim($p['last_name'] . ', ' . $p['first_name'] . ' ' . $p['middle_name']),
]);