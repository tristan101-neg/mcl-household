<?php
defined('APK_ROOT') || exit;   // part of household_apk/index.php — not opened on its own
/* ══════════════════════════════════════════════════════════════════════
   JSON API for the app  (?api=…)  — read only.
   Saving goes through the website's own handlers, so every rule and the
   audit log stay the same:
     add / edit person  → /backend/residents/add.php      (AJAX)
     give assistance    → /backend/assistance/received.php?id=<person>
══════════════════════════════════════════════════════════════════════ */
function apk_json($data, int $code = 200): void {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-LiteSpeed-Cache-Control: no-cache');   // Hostinger / LiteSpeed page cache
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function apk_age($birthday, $age): string {
    $b = trim((string)$birthday);
    if ($b !== '' && strncmp($b, '0000-00-00', 10) !== 0) {
        $d = preg_split('/[ T]/', $b)[0];
        if (strpos($d, '/') !== false) {                       // MM/DD/YYYY
            $p = explode('/', $d);
            if (count($p) === 3) $d = sprintf('%04d-%02d-%02d', (int)$p[2], (int)$p[0], (int)$p[1]);
        }
        try { return (string)(new DateTime($d))->diff(new DateTime('today'))->y; } catch (Throwable $e) {}
    }
    return ((int)$age > 0) ? (string)(int)$age : '';
}
// Birthday as YYYY-MM-DD (for the date field), '' if unknown
function apk_ymd($birthday): string {
    $b = trim((string)$birthday);
    if ($b === '' || strncmp($b, '0000-00-00', 10) === 0) return '';
    $d = preg_split('/[ T]/', $b)[0];
    if (strpos($d, '/') !== false) {
        $p = explode('/', $d);
        return count($p) === 3 ? sprintf('%04d-%02d-%02d', (int)$p[2], (int)$p[0], (int)$p[1]) : '';
    }
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
}
function apk_date($d): string {
    $d = trim((string)$d);
    if ($d === '' || strncmp($d, '0000-00-00', 10) === 0) return '';
    $t = strtotime($d);
    return $t ? date('M j, Y', $t) : $d;
}
function apk_name(array $p): string {
    $first = trim(preg_replace('/\s+/', ' ', ($p['first_name'] ?? '') . ' ' . ($p['middle_name'] ?? '') . ' ' . ($p['name_ext'] ?? '')));
    return trim(($p['last_name'] ?? '') . ($first !== '' ? ', ' . $first : ''), ' ,') ?: '—';
}
function apk_photo(array $p): array {
    $alt = '/assets/icon/' . (strtoupper(trim((string)($p['sex'] ?? ''))) === 'FEMALE' ? 'female' : 'male') . '.png';
    $list = [];
    if (!empty($p['voter_picture'])) $list[] = '/backend/residents/img_proxy.php?f=' . rawurlencode(basename($p['voter_picture']));
    if (!empty($p['profile_image'])) $list[] = '/assets/res-img/' . rawurlencode(basename((string)$p['profile_image']));
    return [$list, $alt];
}
function apk_isHead($rel): bool {
    return in_array(strtolower(trim((string)$rel)), ['household head', 'family head'], true);
}
// Voter ID pictures + voting status (citizens_master_list) for a list at once, one query per surname.
// Same name/address match as add.php. Sets 'voter_picture' and 'vote' (Y / N / U) on each matched row.
// $fill: values used when a row has no address of its own (e.g. members take the household's address).
function apk_pics(array $rows, array $fill = []): array {
    if (!$rows || !defined('VOTER_DB_DSN')) return $rows;
    static $vdb = null, $cache = [];
    $norm   = fn($s) => preg_replace('/\s+/', ' ', strtoupper(trim((string)$s)));
    $isSuf  = fn($w) => (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV|V)$/i', $w);
    $blobOf = fn($f, $m) => preg_replace('/\s+/', '', $norm($f) . $norm($m));
    try {
        if (!$vdb) $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $st = $vdb->prepare("SELECT fullname, barangay, municipality, id_picture, voting_status FROM citizens_master_list
                             WHERE voting_status IN ('Y','N','U') AND fullname LIKE ?");
        foreach ($rows as &$p) {
            foreach ($fill as $k => $v) if (empty($p[$k])) $p[$k] = $v;
            $last = $norm($p['last_name'] ?? '');
            if ($last === '' || isset($p['vote'])) continue;
            if (!isset($cache[$last])) { $st->execute([$last . ',%']); $cache[$last] = $st->fetchAll(); }
            $blob = $blobOf($p['first_name'] ?? '', $p['middle_name'] ?? '');
            foreach ($cache[$last] as $v) {
                if ($norm($v['barangay']) !== $norm($p['barangay'] ?? '') || $norm($v['municipality']) !== $norm($p['city_municipality'] ?? '')) continue;
                [$vl, $rest] = array_pad(array_map('trim', explode(',', $norm($v['fullname']), 2)), 2, '');
                if ($vl !== $last) continue;
                $tok = array_values(array_filter(explode(' ', $rest)));
                while (count($tok) > 1 && $isSuf(end($tok))) array_pop($tok);
                $a = $blobOf($tok[0] ?? '', implode(' ', array_slice($tok, 1)));
                $b = count($tok) >= 2 ? $blobOf($tok[0] . ' ' . $tok[1], implode(' ', array_slice($tok, 2))) : null;
                if ($blob === $a || ($b !== null && $blob === $b)) {
                    if (!isset($p['vote'])) $p['vote'] = strtoupper((string)$v['voting_status']);   // Y / N / U
                    if (!empty($v['id_picture'])) { $p['voter_picture'] = (string)$v['id_picture']; break; }
                }
            }
        }
        unset($p);
    } catch (Throwable $e) {
        error_log('apk voter pictures: ' . $e->getMessage());
    }
    return $rows;
}
// Shared WHERE for name search on persons (alias p)
function apk_nameWhere(string $q, array &$args, string $alias = 'p'): string {
    $q = trim(preg_replace('/\s+/', ' ', str_replace(',', ' ', $q)));
    if ($q === '') return '1=1';
    $parts = [];
    foreach (array_slice(explode(' ', $q), 0, 5) as $w) {
        $like = '%' . addcslashes($w, '%_\\') . '%';
        if (ctype_digit($w)) {
            $parts[] = "($alias.id = ? OR $alias.last_name LIKE ? OR $alias.first_name LIKE ? OR $alias.res_id LIKE ?)";
            array_push($args, (int)$w, $like, $like, $like);
        } else {
            $parts[] = "($alias.last_name LIKE ? OR $alias.first_name LIKE ? OR $alias.middle_name LIKE ?)";
            array_push($args, $like, $like, $like);
        }
    }
    return implode(' AND ', $parts);
}

/* QR scan: the code may be a link (…?id=123) — keep the value only */
function apk_qrValue(string $code): string {
    $code = trim($code);
    if (preg_match('~[?&](?:id|res|res_id|code)=([^&#]+)~i', $code, $m)) $code = urldecode($m[1]);
    return trim($code);
}
/* MCL Cares fallback for a scanned code that is not in the household list:
   find the record in citizens_master_list (code columns, then id), then the household
   resident with the same name + barangay + town. Returns [person row|null, MCL info|null]. */
function apk_mclMatch(PDO $db, string $code): array {
    if (!defined('VOTER_DB_DSN')) return [null, null];
    $norm   = fn($s) => preg_replace('/\s+/', ' ', strtoupper(trim((string)$s)));
    $isSuf  = fn($w) => (bool)preg_match('/^(JR\.?|SR\.?|II|III|IV|V)$/i', $w);
    $blobOf = fn($f, $m) => preg_replace('/\s+/', '', $norm($f) . $norm($m));
    $vdb = new PDO(VOTER_DB_DSN, VOTER_DB_USER, VOTER_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $cols = [];
    foreach ($vdb->query('SHOW COLUMNS FROM citizens_master_list') as $c) $cols[strtolower($c['Field'])] = $c['Field'];
    $q = fn($c) => '`' . str_replace('`', '', $c) . '`';
    $row = null;
    foreach (['qr_code', 'qr', 'code', 'mcl_id', 'control_no', 'control_number', 'id_no', 'id_number', 'card_no',
              'voter_id', 'vin', 'uid', 'uuid', 'reference_no', 'ref_no'] as $c) {
        if (!isset($cols[$c])) continue;
        $st = $vdb->prepare('SELECT * FROM citizens_master_list WHERE TRIM(' . $q($cols[$c]) . ') = ? LIMIT 1');
        $st->execute([$code]);
        if ($row = $st->fetch() ?: null) break;
    }
    if (!$row && ctype_digit($code) && isset($cols['id'])) {
        $st = $vdb->prepare('SELECT * FROM citizens_master_list WHERE ' . $q($cols['id']) . ' = ? LIMIT 1');
        $st->execute([(int)$code]);
        $row = $st->fetch() ?: null;
    }
    if (!$row) return [null, null];
    $row = array_change_key_case($row, CASE_LOWER);
    // Name: separate columns, else "LAST, First Middle"
    $last = $norm($row['last_name'] ?? ''); $first = $norm($row['first_name'] ?? ''); $middle = $norm($row['middle_name'] ?? '');
    $alts = [];
    if ($last !== '' && $first !== '') {
        $alts[] = $blobOf($first, $middle);
    } elseif (!empty($row['fullname'])) {
        $raw = $norm($row['fullname']);
        if (strpos($raw, ',') !== false) [$last, $rest] = array_map('trim', explode(',', $raw, 2));
        else { $t = array_values(array_filter(explode(' ', $raw))); $last = array_pop($t) ?? ''; $rest = implode(' ', $t); }
        $tok = array_values(array_filter(explode(' ', $rest)));
        while (count($tok) > 1 && $isSuf(end($tok))) array_pop($tok);
        $alts[] = $blobOf($tok[0] ?? '', implode(' ', array_slice($tok, 1)));
        if (count($tok) >= 2) $alts[] = $blobOf($tok[0] . ' ' . $tok[1], implode(' ', array_slice($tok, 2)));
    }
    $brgy = $norm($row['barangay'] ?? '');
    $town = $norm($row['municipality'] ?? ($row['city_municipality'] ?? ''));
    $info = ['name' => $first !== '' ? trim($last . ', ' . trim($first . ' ' . $middle), ' ,') : $norm($row['fullname'] ?? ''),
             'address' => implode(', ', array_filter([$brgy, $town]))];
    if ($last === '' || !$alts) return [null, $info];
    $st = $db->prepare('SELECT * FROM persons WHERE UPPER(TRIM(last_name)) = ?');
    $st->execute([$last]);
    foreach ($st->fetchAll() as $p) {
        if ($norm($p['barangay'] ?? '') !== $brgy || $norm($p['city_municipality'] ?? '') !== $town) continue;
        if (in_array($blobOf($p['first_name'] ?? '', $p['middle_name'] ?? ''), $alts, true)) return [$p, $info];
    }
    return [null, $info];
}

/* Resident photo → /assets/res-img/<file>, saved in persons.profile_image
   POST ?api=photo  id=<person id>, image=<file>   (or remove=1 to clear the photo) */
const APK_IMG_DIR = APK_SITE . '/assets/res-img/';
function apk_photoUpload(PDO $db): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest')
        apk_json(['ok' => false, 'msg' => 'Invalid request.'], 400);
    if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true))
        apk_json(['ok' => false, 'msg' => 'Your account cannot change photos.'], 403);
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare("SELECT id, profile_image FROM persons WHERE id = ?");
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) apk_json(['ok' => false, 'msg' => 'This resident was not found.'], 404);
    $old = basename((string)($p['profile_image'] ?? ''));

    // Delete the old file only when no other record uses it
    $dropOld = function () use ($db, $old, $id) {
        if ($old === '' || !is_file(APK_IMG_DIR . $old)) return;
        $c = $db->prepare("SELECT COUNT(*) FROM persons WHERE profile_image = ? AND id <> ?");
        $c->execute([$old, $id]);
        if (!(int)$c->fetchColumn()) @unlink(APK_IMG_DIR . $old);
    };

    if (!empty($_POST['remove'])) {
        $db->prepare("UPDATE persons SET profile_image = NULL WHERE id = ?")->execute([$id]);
        $dropOld();
        apk_json(['ok' => true, 'msg' => 'Photo removed.']);
    }

    $f = $_FILES['image'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $big = in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        apk_json(['ok' => false, 'msg' => $big ? 'The photo is too large.' : 'No photo was received. Please try again.'], 400);
    }
    if ($f['size'] > 10 * 1024 * 1024) apk_json(['ok' => false, 'msg' => 'The photo is too large (max 10 MB).'], 400);
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) apk_json(['ok' => false, 'msg' => 'Please choose a JPG, PNG or WEBP photo.'], 400);

    if (!is_dir(APK_IMG_DIR) && !@mkdir(APK_IMG_DIR, 0755, true)) apk_json(['ok' => false, 'msg' => 'The photo folder is missing on the server.'], 500);
    $name = 'res_' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));

    // Re-save through GD (max 1024 px, JPG) — strips anything hidden in the file; falls back to the original
    $saved = '';
    if (function_exists('imagecreatefromstring') && $info[0] > 0 && $info[1] > 0) {
        $src = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
        if ($src) {
            $k = min(1, 1024 / max($info[0], $info[1]));
            $w = max(1, (int)round($info[0] * $k)); $h = max(1, (int)round($info[1] * $k));
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
            if (imagejpeg($dst, APK_IMG_DIR . $name . '.jpg', 85)) $saved = $name . '.jpg';
            imagedestroy($src); imagedestroy($dst);
        }
    }
    if ($saved === '') {
        $saved = $name . '.' . $types[$info[2]];
        if (!move_uploaded_file($f['tmp_name'], APK_IMG_DIR . $saved)) apk_json(['ok' => false, 'msg' => 'Could not save the photo on the server.'], 500);
    }
    @chmod(APK_IMG_DIR . $saved, 0644);
    $db->prepare("UPDATE persons SET profile_image = ? WHERE id = ?")->execute([$saved, $id]);
    if ($old !== $saved) $dropOld();
    apk_json(['ok' => true, 'msg' => 'Photo saved.', 'file' => $saved, 'url' => '/assets/res-img/' . rawurlencode($saved)]);
}
